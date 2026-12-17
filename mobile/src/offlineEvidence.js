import * as Crypto from 'expo-crypto'
import * as SecureStore from 'expo-secure-store'
import NetInfo from '@react-native-community/netinfo'
import { Directory, File, Paths } from 'expo-file-system'
import * as EvidenceCrypto from './evidenceCrypto'
import { Platform } from 'react-native'
import { API_BASE } from './config'
import {
  deleteOfflineEvidenceFile,
  deleteOfflineEvidenceFiles,
  getOfflineEvidenceFile,
  listOfflineEvidenceFiles,
  saveOfflineEvidenceFile,
} from './db'
import { evidenceIdentity, isEvidenceFileValid, matchesEvidenceMime, syncEvidenceRecords } from './evidenceSync.mjs'
import {
  decryptEvidenceBytes,
  encryptEvidenceBytes,
  EvidenceCorruptedError,
  EvidenceKeyUnavailableError,
  isEncryptedEvidenceBytes,
} from './evidenceEncryption.mjs'
import { persistVerifiedEvidence } from './evidenceFileLifecycle.mjs'

const toHex = (buffer) => Array.from(new Uint8Array(buffer), (byte) => byte.toString(16).padStart(2, '0')).join('')
const SECURE_STORE_OPTIONS = { keychainAccessible: SecureStore.WHEN_UNLOCKED_THIS_DEVICE_ONLY }
const EVIDENCE_KEY_PREFIX = 'retd_lra.evidence.key.'
const VIEW_DIRECTORY = 'retd-evidence-view'
let evidenceSyncQueue = Promise.resolve()
let evidenceKeyQueue = Promise.resolve()
let evidenceMigrationQueue = Promise.resolve()
const activeEncryptedStages = new Set()

function routeUrl(sourceType, id, discoveryId) {
  const route = sourceType === 'property_discovery_evidence'
    ? `/api/v1/discoveries/${discoveryId}/evidence/${id}/file`
    : `/api/v1/evidence/photos/${id}/download`
  return `${API_BASE.replace(/\/$/, '')}${route}`
}

async function ensureUserDirectory(userId) {
  const accountHash = await Crypto.digestStringAsync(Crypto.CryptoDigestAlgorithm.SHA256, String(userId))
  const directory = new Directory(Paths.document, 'retd-evidence', accountHash)
  if (!directory.exists) directory.create({ intermediates: true, idempotent: true })
  return directory
}

async function ensureEvidenceKey(userId, create = true) {
  if (userId == null) throw new Error('Evidence encryption requires an authenticated user.')
  const identity = await Crypto.digestStringAsync(Crypto.CryptoDigestAlgorithm.SHA256, String(userId))
  const keyName = `${EVIDENCE_KEY_PREFIX}${identity}`
  let current
  try {
    current = await SecureStore.getItemAsync(keyName, SECURE_STORE_OPTIONS)
  } catch {
    throw new EvidenceKeyUnavailableError()
  }
  if (current) {
    if (!/^[a-f0-9]{64}$/i.test(current)) throw new EvidenceKeyUnavailableError()
    return Uint8Array.from(current.match(/.{2}/g), (byte) => Number.parseInt(byte, 16))
  }
  if (!create) throw new EvidenceKeyUnavailableError()

  const createKey = evidenceKeyQueue.then(async () => {
    let previous
    try {
      previous = await SecureStore.getItemAsync(keyName, SECURE_STORE_OPTIONS)
    } catch {
      throw new EvidenceKeyUnavailableError()
    }
    if (previous) {
      if (!/^[a-f0-9]{64}$/i.test(previous)) throw new EvidenceKeyUnavailableError()
      return Uint8Array.from(previous.match(/.{2}/g), (byte) => Number.parseInt(byte, 16))
    }
    try {
      const cachedFiles = await listOfflineEvidenceFiles(userId)
      const directory = await ensureUserDirectory(userId)
      const allowedPrefix = `${directory.uri.replace(/\/$/, '')}/`
      for (const row of cachedFiles) {
        if (!row.local_uri.startsWith(allowedPrefix)) throw new EvidenceKeyUnavailableError()
        const cachedFile = new File(row.local_uri)
        if (cachedFile.exists && isEncryptedEvidenceBytes(await cachedFile.arrayBuffer())) {
          throw new EvidenceKeyUnavailableError()
        }
      }
    } catch (error) {
      if (error?.code === 'EVIDENCE_KEY_UNAVAILABLE') throw error
      throw new EvidenceKeyUnavailableError()
    }
    const key = EvidenceCrypto.randomBytes(32)
    try {
      await SecureStore.setItemAsync(keyName, toHex(key), SECURE_STORE_OPTIONS)
    } catch {
      throw new EvidenceKeyUnavailableError()
    }
    return key
  })
  evidenceKeyQueue = createKey.catch(() => {})
  return createKey
}

async function ensureStagingDirectory(userId) {
  const identity = await Crypto.digestStringAsync(Crypto.CryptoDigestAlgorithm.SHA256, String(userId))
  const directory = new Directory(Paths.cache, VIEW_DIRECTORY, identity, 'downloads')
  if (!directory.exists) directory.create({ intermediates: true, idempotent: true })
  return directory
}

async function ensureViewDirectory(userId) {
  const identity = await Crypto.digestStringAsync(Crypto.CryptoDigestAlgorithm.SHA256, String(userId))
  const directory = new Directory(Paths.cache, VIEW_DIRECTORY, identity, 'open')
  if (!directory.exists) directory.create({ intermediates: true, idempotent: true })
  return directory
}

async function removeDecryptedEvidenceView(userId, sourceType, evidenceId) {
  const identity = await Crypto.digestStringAsync(Crypto.CryptoDigestAlgorithm.SHA256, String(userId))
  const directory = new Directory(Paths.cache, VIEW_DIRECTORY, identity, 'open')
  if (!directory.exists) return
  for (const extension of ['jpg', 'png', 'gif', 'webp', 'pdf']) {
    const file = new File(directory, `${sourceType}_${evidenceId}.${extension}`)
    if (file.exists) file.delete()
  }
}

function bytesForDigest(bytes) {
  return bytes.buffer.slice(bytes.byteOffset, bytes.byteOffset + bytes.byteLength)
}

async function verifyEncryptedEvidenceFile(uri, userId, metadata) {
  const file = new File(uri)
  if (!file.exists) throw new EvidenceCorruptedError()
  const encrypted = await file.arrayBuffer()
  if (!isEncryptedEvidenceBytes(encrypted)) throw new EvidenceCorruptedError()
  const key = await ensureEvidenceKey(userId, false)
  let plaintext
  try {
    plaintext = decryptEvidenceBytes(encrypted, key, EvidenceCrypto)
  } catch {
    throw new EvidenceCorruptedError()
  }
  const checksum = toHex(await Crypto.digest(Crypto.CryptoDigestAlgorithm.SHA256, bytesForDigest(plaintext)))
  if (!isEvidenceFileValid({
    bytes: plaintext,
    mimeType: metadata.mime_type,
    sizeBytes: Number(metadata.size_bytes),
    checksum,
    expectedChecksum: metadata.local_checksum,
  }) || (metadata.server_checksum && checksum.toLowerCase() !== String(metadata.server_checksum).toLowerCase())) {
    throw new EvidenceCorruptedError()
  }
  return {
    local_checksum: checksum,
    size_bytes: plaintext.byteLength,
    encrypted_size_bytes: file.size,
  }
}

async function isStoredEvidenceFileValid(uri, metadata, userId) {
  if (!uri || !metadata?.local_checksum || userId == null) throw new EvidenceCorruptedError()
  const directory = await ensureUserDirectory(userId)
  const allowedPrefix = `${directory.uri.replace(/\/$/, '')}/`
  if (!uri.startsWith(allowedPrefix)) throw new EvidenceCorruptedError()
  await verifyEncryptedEvidenceFile(uri, userId, metadata)
  return true
}

async function downloadAndValidate({ record, userId, sourceType, id, extension, mimeType, token }) {
  if (!token) throw new Error('An authenticated session is required to download evidence.')
  const directory = await ensureUserDirectory(userId)
  const stagingDirectory = await ensureStagingDirectory(userId)
  const version = (record.sha256 || `${record.updated_at || 'unknown'}-${record.size_bytes}`)
    .replace(/[^a-zA-Z0-9_-]/g, '_')
    .slice(0, 40)
  const prefix = `${sourceType}_${id}_${version}_${toHex(EvidenceCrypto.randomBytes(8))}`
  const encryptedStage = new File(directory, `${prefix}.enc.part`)
  const plaintextStaging = new File(stagingDirectory, `${prefix}.${extension}.part`)
  activeEncryptedStages.add(encryptedStage.uri)
  let handedOff = false
  try {
    if (plaintextStaging.exists) plaintextStaging.delete()
    const downloaded = await File.downloadFileAsync(routeUrl(sourceType, id, record.discovery_id), plaintextStaging, {
      headers: { Authorization: `Bearer ${token}`, Accept: mimeType },
      idempotent: true,
    })
    const size = downloaded.size
    if (size !== Number(record.size_bytes)) {
      throw new Error('Downloaded evidence size does not match the server metadata.')
    }
    const bytes = await downloaded.arrayBuffer()
    if (!matchesEvidenceMime(bytes, mimeType)) {
      throw new Error('Downloaded evidence does not match its declared file type.')
    }
    const localChecksum = toHex(await Crypto.digest(Crypto.CryptoDigestAlgorithm.SHA256, bytes))
    if (record.sha256 && localChecksum.toLowerCase() !== String(record.sha256).toLowerCase()) {
      throw new Error('Downloaded evidence checksum does not match the server.')
    }
    const key = await ensureEvidenceKey(userId)
    const encrypted = encryptEvidenceBytes(bytes, key, EvidenceCrypto)
    encryptedStage.write(new Uint8Array(encrypted))
    const fileMetadata = {
      local_checksum: localChecksum,
      size_bytes: size,
      mime_type: mimeType,
      server_checksum: record.sha256 || null,
    }
    await verifyEncryptedEvidenceFile(encryptedStage.uri, userId, fileMetadata)
    const destination = new File(directory, `${prefix}.enc`)
    handedOff = true
    return {
      local_uri: encryptedStage.uri,
      staged_final_uri: destination.uri,
      local_checksum: localChecksum,
      size_bytes: size,
      encrypted_size_bytes: encryptedStage.size,
    }
  } catch (error) {
    if (encryptedStage.exists) encryptedStage.delete()
    throw error
  } finally {
    if (!handedOff) activeEncryptedStages.delete(encryptedStage.uri)
    if (plaintextStaging.exists) plaintextStaging.delete()
  }
}

async function removeEvidenceFile(uri) {
  const file = new File(uri)
  if (file.exists) file.delete()
  activeEncryptedStages.delete(uri)
}

async function cleanupStaleEncryptedStages(userId) {
  const directory = await ensureUserDirectory(userId)
  for (const entry of directory.list()) {
    if (entry instanceof File && entry.name.endsWith('.enc.part') && !activeEncryptedStages.has(entry.uri)) {
      await removeEvidenceFile(entry.uri)
    }
  }
}

async function removeMigratedPlaintext(directory, metadata, sourceType, evidenceId, exceptUri) {
  const mimeType = String(metadata.mime_type || '').toLowerCase()
  const extension = mimeType === 'application/pdf'
    ? 'pdf'
    : mimeType === 'image/jpeg' ? 'jpg' : mimeType.split('/')[1]
  if (!extension) return
  const legacyFile = new File(directory, `${sourceType}_${evidenceId}.${extension}`)
  if (!legacyFile.exists || legacyFile.uri === exceptUri || isEncryptedEvidenceBytes(await legacyFile.arrayBuffer())) return
  const checksum = toHex(await Crypto.digest(Crypto.CryptoDigestAlgorithm.SHA256, await legacyFile.arrayBuffer()))
  if (checksum.toLowerCase() === String(metadata.local_checksum).toLowerCase()) legacyFile.delete()
}

async function migrateLegacyEvidenceFilesNow(userId) {
  if (userId == null) throw new Error('Migrating offline evidence requires an authenticated user.')
  const directory = await ensureUserDirectory(userId)
  const allowedPrefix = `${directory.uri.replace(/\/$/, '')}/`
  const rows = await listOfflineEvidenceFiles(userId)
  const result = { migrated: 0, failed: 0, failures: [] }

  for (const row of rows) {
    try {
      if (!row.local_uri.startsWith(allowedPrefix)) {
        throw new Error('Refusing to migrate an offline evidence file outside this account storage.')
      }
      const metadata = await getOfflineEvidenceFile(userId, row.source_type, row.evidence_id)
      const source = new File(row.local_uri)
      if (!source.exists) {
        throw new EvidenceCorruptedError()
      }
      const sourceBytes = await source.arrayBuffer()
      if (isEncryptedEvidenceBytes(sourceBytes)) {
        const key = await ensureEvidenceKey(userId, false)
        const plaintext = decryptEvidenceBytes(sourceBytes, key, EvidenceCrypto)
        const checksum = toHex(await Crypto.digest(Crypto.CryptoDigestAlgorithm.SHA256, bytesForDigest(plaintext)))
        if (!isEvidenceFileValid({
          bytes: plaintext,
          mimeType: metadata.mime_type,
          sizeBytes: Number(metadata.size_bytes),
          checksum,
          expectedChecksum: metadata.local_checksum,
        })) {
          throw new Error('Stored encrypted evidence failed its integrity verification.')
        }
        await removeMigratedPlaintext(directory, metadata, row.source_type, row.evidence_id, row.local_uri)
        continue
      }
      const checksum = toHex(await Crypto.digest(Crypto.CryptoDigestAlgorithm.SHA256, sourceBytes))
      if (!isEvidenceFileValid({
        bytes: sourceBytes,
        mimeType: metadata.mime_type,
        sizeBytes: Number(metadata.size_bytes),
        checksum,
        expectedChecksum: metadata.local_checksum,
      })) {
        throw new Error('Legacy evidence failed its size, type, or checksum verification.')
      }

      const key = await ensureEvidenceKey(userId)
      const encrypted = encryptEvidenceBytes(sourceBytes, key, EvidenceCrypto)
      const name = `migrated_${row.source_type}_${row.evidence_id}_${toHex(EvidenceCrypto.randomBytes(8))}.enc`
      const destination = new File(directory, name)
      const staging = new File(directory, `${name}.part`)
      const encryptedMetadata = await persistVerifiedEvidence({
        previous: metadata,
        stage: async () => {
          activeEncryptedStages.add(staging.uri)
          try {
            staging.write(new Uint8Array(encrypted))
            return { uri: staging.uri }
          } catch (error) {
            await removeEvidenceFile(staging.uri)
            throw error
          }
        },
        verify: (uri) => verifyEncryptedEvidenceFile(uri, userId, {
          ...metadata,
          local_checksum: checksum,
        }),
        promote: async (uri) => {
          await new File(uri).move(destination)
          return destination.uri
        },
        save: (file) => saveOfflineEvidenceFile(userId, row.source_type, row.evidence_id, {
          ...metadata,
          ...file,
          local_uri: file.local_uri,
          local_checksum: checksum,
          encrypted_size_bytes: file.encrypted_size_bytes,
        }),
        readSaved: () => getOfflineEvidenceFile(userId, row.source_type, row.evidence_id),
        restoreSaved: (previous) => saveOfflineEvidenceFile(userId, row.source_type, row.evidence_id, previous),
        removeSaved: () => deleteOfflineEvidenceFile(userId, row.source_type, row.evidence_id),
        removeFile: removeEvidenceFile,
      })
      if (!encryptedMetadata?.local_uri) throw new Error('Legacy evidence migration was not verified.')
      if (encryptedMetadata.cleanupPending) {
        const error = new Error('Legacy plaintext cleanup is pending.')
        error.code = 'EVIDENCE_MIGRATION_FAILED'
        throw error
      }
      result.migrated += 1
    } catch (error) {
      result.failed += 1
      result.failures.push({
        id: row.evidence_id,
        source_type: row.source_type,
        code: error?.code || 'EVIDENCE_MIGRATION_FAILED',
      })
    }
  }
  return result
}

export function migrateLegacyEvidenceFiles(userId) {
  const migration = evidenceMigrationQueue.then(() => migrateLegacyEvidenceFilesNow(userId))
  evidenceMigrationQueue = migration.catch(() => {})
  return migration
}

export async function synchronizeEvidenceFiles(records, userId, token, completedMigration = null) {
  const migration = completedMigration || await migrateLegacyEvidenceFiles(userId)
  const operation = evidenceSyncQueue.then(async () => {
    await cleanupStaleEncryptedStages(userId)
    return syncEvidenceRecords({
    records,
    userId,
    find: getOfflineEvidenceFile,
    persist: async (accountId, sourceType, id, file, previous) => {
      const directory = await ensureUserDirectory(accountId)
      const allowedPrefix = `${directory.uri.replace(/\/$/, '')}/`
      if (previous?.local_uri && previous.local_uri !== file.local_uri
        && !previous.local_uri.startsWith(allowedPrefix)) {
        throw new Error('Refusing to remove an offline evidence file outside this account storage.')
      }
      if (!file.local_uri.startsWith(allowedPrefix) || !file.staged_final_uri?.startsWith(allowedPrefix)) {
        throw new Error('Refusing to persist offline evidence outside this account storage.')
      }
      const destination = new File(file.staged_final_uri)
      const persisted = await persistVerifiedEvidence({
        previous,
        stage: async () => ({ uri: file.local_uri }),
        verify: (uri) => verifyEncryptedEvidenceFile(uri, accountId, file),
        promote: async (uri) => {
          await new File(uri).move(destination)
          return destination.uri
        },
        save: (verified) => {
          const { staged_final_uri, ...stored } = file
          return saveOfflineEvidenceFile(accountId, sourceType, id, {
            ...stored,
            ...verified,
            local_uri: verified.local_uri,
          })
        },
        readSaved: () => getOfflineEvidenceFile(accountId, sourceType, id),
        restoreSaved: (oldFile) => saveOfflineEvidenceFile(accountId, sourceType, id, oldFile),
        removeSaved: () => deleteOfflineEvidenceFile(accountId, sourceType, id),
        removeFile: removeEvidenceFile,
      })
      if (previous?.local_uri && previous.local_uri !== file.local_uri) {
        await removeDecryptedEvidenceView(accountId, sourceType, id)
      }
      return persisted
    },
    discard: (file) => removeEvidenceFile(file.local_uri),
    fileExists: (uri, metadata) => isStoredEvidenceFileValid(uri, metadata, userId),
    download: (details) => downloadAndValidate({ ...details, token }),
    })
  })
  evidenceSyncQueue = operation.catch(() => {})
  const result = await operation
  result.migrationFailures = migration.failures.map((failure) => ({
    id: String(failure.id),
    source_type: failure.source_type,
    code: failure.code || 'EVIDENCE_MIGRATION_FAILED',
  }))
  result.migrationFailed += migration.failed
  for (const failure of result.migrationFailures) {
    if (failure.code === 'EVIDENCE_KEY_UNAVAILABLE') result.keyUnavailable += 1
    if (failure.code === 'EVIDENCE_CORRUPTED') result.corrupted += 1
  }
  return result
}

export async function reconcileOfflineEvidence(records, userId) {
  if (userId == null) throw new Error('Reconciling offline evidence requires an authenticated user.')
  const authorized = new Set((records || []).map((record) => evidenceIdentity(record).key))
  const rows = await listOfflineEvidenceFiles(userId)
  const stale = rows.filter((row) => !authorized.has(`${row.source_type}:${row.evidence_id}`))
  if (!stale.length) return 0

  const directory = await ensureUserDirectory(userId)
  const allowedPrefix = `${directory.uri.replace(/\/$/, '')}/`
  for (const row of stale) {
    if (!row.local_uri.startsWith(allowedPrefix)) {
      throw new Error('Refusing to remove an offline evidence file outside this account storage.')
    }
    const file = new File(row.local_uri)
    if (file.exists) file.delete()
    await removeDecryptedEvidenceView(userId, row.source_type, row.evidence_id)
  }
  await deleteOfflineEvidenceFiles(userId, stale.map(({ source_type, evidence_id }) => ({ source_type, evidence_id })))
  return stale.length
}

export async function loadEvidenceFileUris(records, userId, token) {
  if (userId == null) throw new Error('Loading offline evidence requires an authenticated user.')
  const migration = await migrateLegacyEvidenceFiles(userId)
  const network = await NetInfo.fetch()
  const online = network.isConnected === true && network.isInternetReachable !== false
  const result = online
    ? await synchronizeEvidenceFiles(records, userId, token, migration)
    : {
        available: (records || []).length,
        stored: 0,
        downloaded: 0,
        updated: 0,
        unchanged: 0,
        pending: 0,
        failed: 0,
        keyUnavailable: 0,
        migrationFailed: migration.failed,
        corrupted: 0,
        cleanupPending: 0,
        failures: [],
        migrationFailures: migration.failures.map((failure) => ({
          id: String(failure.id),
          source_type: failure.source_type,
          code: failure.code || 'EVIDENCE_MIGRATION_FAILED',
        })),
      }
  const uris = {}
  const statusByKey = {}
  let stored = 0
  let storageBytes = 0
  for (const record of records || []) {
    let key = null
    try {
      const identity = evidenceIdentity(record)
      const { sourceType, id } = identity
      key = identity.key
      const cached = await getOfflineEvidenceFile(userId, sourceType, id)
      if (!cached?.local_uri) {
        statusByKey[key] = online ? 'download_failed' : 'not_downloaded'
        continue
      }
      if (await isStoredEvidenceFileValid(cached.local_uri, cached, userId)) {
        const encrypted = new File(cached.local_uri)
        const plaintext = decryptEvidenceBytes(await encrypted.arrayBuffer(), await ensureEvidenceKey(userId, false), EvidenceCrypto)
        const viewDirectory = await ensureViewDirectory(userId)
        const mimeType = String(cached.mime_type || '').toLowerCase()
        const extension = mimeType === 'application/pdf'
          ? 'pdf'
          : mimeType === 'image/jpeg' ? 'jpg' : mimeType.split('/')[1]
        const viewFile = new File(viewDirectory, `${sourceType}_${id}.${extension}`)
        if (viewFile.exists) viewFile.delete()
        viewFile.write(new Uint8Array(plaintext))
        uris[key] = viewFile.uri
        statusByKey[key] = 'available_offline'
        stored += 1
        storageBytes += Number(cached.encrypted_size_bytes) || encrypted.size
      }
    } catch (error) {
      if (key) {
        statusByKey[key] = error?.code === 'EVIDENCE_KEY_UNAVAILABLE'
          ? 'key_unavailable'
          : 'corrupted'
      }
    }
  }
  if (!online) {
    result.stored = stored
    result.storageBytes = storageBytes
    result.pending = Math.max(0, result.available - stored)
  } else {
    result.stored = Math.max(result.stored, stored)
    result.storageBytes = storageBytes
    result.pending = Math.max(result.failed, result.available - stored)
  }
  for (const failure of result.failures || []) {
    const key = failure.source_type && failure.id != null ? `${failure.source_type}:${failure.id}` : null
    if (!key) continue
    statusByKey[key] = failure.code === 'EVIDENCE_KEY_UNAVAILABLE'
      ? 'key_unavailable'
      : failure.code === 'EVIDENCE_MIGRATION_FAILED'
        ? 'migration_failed'
        : failure.code === 'EVIDENCE_CORRUPTED'
          ? 'corrupted'
          : 'download_failed'
  }
  for (const failure of result.migrationFailures || []) {
    const key = `${failure.source_type}:${failure.id}`
    statusByKey[key] = failure.code === 'EVIDENCE_KEY_UNAVAILABLE' ? 'key_unavailable' : 'migration_failed'
  }
  result.statusByKey = statusByKey
  result.message = evidenceStatusMessage(result)
  return { uris, result }
}

export function evidenceStatusMessage(result) {
  if (result.keyUnavailable) {
    return 'Some saved evidence cannot be unlocked on this device. Reconnect and contact an authorized administrator for recovery.'
  }
  if (result.migrationFailed) {
    return 'Some older evidence could not be secured. The original copy was preserved; reconnect and retry synchronization.'
  }
  if (result.corrupted) {
    return 'Some saved evidence failed an integrity check. Reconnect and synchronize to restore an authorized copy.'
  }
  if (result.failed) return 'Some evidence downloads failed. Reconnect and retry synchronization.'
  if (result.pending) return 'Some evidence is pending download. Synchronize while connected.'
  return ''
}

export async function clearDecryptedEvidenceFiles(userId = null) {
  if (Platform.OS === 'web') return
  const root = new Directory(Paths.cache, VIEW_DIRECTORY)
  if (!root.exists) return
  const removeContents = (directory) => {
    for (const child of directory.list()) {
      if (child instanceof Directory) {
        removeContents(child)
        child.delete()
      } else if (child instanceof File) {
        child.delete()
      }
    }
  }
  if (userId == null) {
    removeContents(root)
    root.delete()
    return
  }
  const identity = await Crypto.digestStringAsync(Crypto.CryptoDigestAlgorithm.SHA256, String(userId))
  const accountDirectory = new Directory(root, identity)
  if (!accountDirectory.exists) return
  removeContents(accountDirectory)
  accountDirectory.delete()
}

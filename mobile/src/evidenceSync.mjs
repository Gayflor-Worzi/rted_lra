export const MAX_EVIDENCE_FILE_BYTES = 10 * 1024 * 1024

const MIME_EXTENSIONS = new Map([
  ['image/jpeg', 'jpg'],
  ['image/png', 'png'],
  ['image/gif', 'gif'],
  ['image/webp', 'webp'],
  ['application/pdf', 'pdf'],
])

export function evidenceIdentity(record) {
  const sourceType = record?.source_type
    || (String(record?.download_url || record?.url || '').includes('/discoveries/')
      ? 'property_discovery_evidence'
      : 'evidence_photo')
  if (!['evidence_photo', 'property_discovery_evidence'].includes(sourceType)) {
    throw new Error('Unsupported evidence source.')
  }
  const id = String(record?.id ?? '')
  if (!/^\d+$/.test(id)) throw new Error('Evidence identifier is invalid.')
  const discoveryId = sourceType === 'property_discovery_evidence' ? String(record?.discovery_id ?? '') : null
  if (discoveryId !== null && !/^\d+$/.test(discoveryId)) {
    throw new Error('Discovery evidence parent identifier is invalid.')
  }
  return { sourceType, id, discoveryId, key: `${sourceType}:${id}` }
}

export function evidenceKey(record) {
  return evidenceIdentity(record).key
}

export function evidenceMimeExtension(record) {
  const mimeType = String(record?.mime || record?.mime_type || '').split(';')[0].trim().toLowerCase()
  const extension = MIME_EXTENSIONS.get(mimeType)
  if (!extension) throw new Error(`Unsupported evidence file type: ${mimeType || 'unknown'}.`)
  return { mimeType, extension }
}

export function matchesEvidenceMime(bytes, mimeType) {
  const data = bytes instanceof Uint8Array ? bytes : new Uint8Array(bytes)
  if (mimeType === 'image/jpeg') {
    return data.length >= 3 && data[0] === 0xff && data[1] === 0xd8 && data[2] === 0xff
  }
  if (mimeType === 'image/png') {
    return data.length >= 8
      && data[0] === 0x89 && data[1] === 0x50 && data[2] === 0x4e && data[3] === 0x47
      && data[4] === 0x0d && data[5] === 0x0a && data[6] === 0x1a && data[7] === 0x0a
  }
  if (mimeType === 'image/gif') {
    return data.length >= 6
      && data[0] === 0x47 && data[1] === 0x49 && data[2] === 0x46
      && data[3] === 0x38 && (data[4] === 0x37 || data[4] === 0x39) && data[5] === 0x61
  }
  if (mimeType === 'image/webp') {
    return data.length >= 12
      && data[0] === 0x52 && data[1] === 0x49 && data[2] === 0x46 && data[3] === 0x46
      && data[8] === 0x57 && data[9] === 0x45 && data[10] === 0x42 && data[11] === 0x50
  }
  if (mimeType === 'application/pdf') {
    return data.length >= 5
      && data[0] === 0x25 && data[1] === 0x50 && data[2] === 0x44 && data[3] === 0x46 && data[4] === 0x2d
  }
  return false
}

export function isEvidenceFileValid({ bytes, mimeType, sizeBytes, checksum, expectedChecksum }) {
  const data = bytes instanceof Uint8Array ? bytes : new Uint8Array(bytes)
  return Number.isSafeInteger(sizeBytes)
    && sizeBytes > 0
    && data.byteLength === sizeBytes
    && matchesEvidenceMime(data, mimeType)
    && typeof checksum === 'string'
    && /^[a-f0-9]{64}$/i.test(checksum)
    && typeof expectedChecksum === 'string'
    && /^[a-f0-9]{64}$/i.test(expectedChecksum)
    && checksum.toLowerCase() === expectedChecksum.toLowerCase()
}

function isUnchanged(existing, record, localFileExists) {
  return Boolean(existing
    && existing.local_uri
    && localFileExists
    && (record.sha256 == null || existing.server_checksum === record.sha256)
    && (record.updated_at == null || existing.server_updated_at === record.updated_at)
    && Number(existing.size_bytes) === Number(record.size_bytes))
}

export async function syncEvidenceRecords({
  records,
  userId,
  find,
  save,
  persist,
  discard,
  fileExists,
  download,
  now = () => new Date().toISOString(),
}) {
  if (userId == null) throw new Error('An authenticated user is required to download evidence.')
  const result = {
    available: 0,
    stored: 0,
    downloaded: 0,
    updated: 0,
    unchanged: 0,
    pending: 0,
    failed: 0,
    cleanupPending: 0,
    keyUnavailable: 0,
    migrationFailed: 0,
    corrupted: 0,
    failures: [],
  }

  for (const record of records || []) {
    result.available += 1
    let downloadedFile = null
    let persisted = false
    try {
      const { sourceType, id } = evidenceIdentity(record)
      const { mimeType, extension } = evidenceMimeExtension(record)
      const sizeBytes = Number(record.size_bytes)
      if (!Number.isSafeInteger(sizeBytes) || sizeBytes < 1 || sizeBytes > MAX_EVIDENCE_FILE_BYTES) {
        throw new Error('Evidence file size is missing or exceeds the 10 MB limit.')
      }
      if (record.sha256 != null && !/^[a-f0-9]{64}$/i.test(String(record.sha256))) {
        throw new Error('Evidence checksum metadata is invalid.')
      }
      if (record.file_available === false) throw new Error('The server evidence file is unavailable.')
      if (typeof (record.download_url || record.url) !== 'string') {
        throw new Error('Evidence download URL is missing.')
      }

      const existing = await find(userId, sourceType, id)
      const exists = existing?.local_uri ? await fileExists(existing.local_uri, existing) : false
      if (isUnchanged(existing, record, exists)) {
        result.stored += 1
        result.unchanged += 1
        continue
      }

      const file = await download({
        record,
        userId: String(userId),
        sourceType,
        id,
        extension,
        mimeType,
      })
      downloadedFile = file
      if (!file?.local_uri || !file?.local_checksum || file.size_bytes !== sizeBytes) {
        throw new Error('Downloaded evidence failed its size or integrity check.')
      }
      if (record.sha256 && file.local_checksum.toLowerCase() !== String(record.sha256).toLowerCase()) {
        throw new Error('Downloaded evidence checksum does not match the server.')
      }
      const metadata = {
        ...file,
        server_checksum: record.sha256 || null,
        mime_type: mimeType,
        size_bytes: sizeBytes,
        parent_record_type: record.parent_record_type || null,
        parent_record_id: record.parent_record_id ?? record.discovery_id ?? null,
        original_name: record.original_name || null,
        category: record.evidence_type || record.photo_type || null,
        uploaded_at: record.uploaded_at || null,
        download_status: 'downloaded',
        server_updated_at: record.updated_at || null,
        downloaded_at: now(),
      }
      const persistResult = persist
        ? await persist(userId, sourceType, id, metadata, existing)
        : await save(userId, sourceType, id, metadata)
      if (persistResult?.cleanupPending) result.cleanupPending += 1
      persisted = true
      if (existing && exists) {
        result.stored += 1
        result.updated += 1
      } else {
        result.downloaded += 1
        result.stored += 1
      }
    } catch (error) {
      if (downloadedFile && !persisted && discard) await discard(downloadedFile).catch(() => {})
      result.failed += 1
      result.pending += 1
      const code = error?.code
      if (code === 'EVIDENCE_KEY_UNAVAILABLE') result.keyUnavailable += 1
      if (code === 'EVIDENCE_MIGRATION_FAILED') result.migrationFailed += 1
      if (code === 'EVIDENCE_CORRUPTED') result.corrupted += 1
      result.failures.push({
        id: record?.id == null ? null : String(record.id),
        source_type: record?.source_type || null,
        code: code || 'EVIDENCE_DOWNLOAD_FAILED',
      })
    }
  }

  return result
}

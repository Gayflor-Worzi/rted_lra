import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { evidenceIdentity, isEvidenceFileValid, matchesEvidenceMime, syncEvidenceRecords } from './evidenceSync.mjs'

const record = {
  id: 41,
  source_type: 'evidence_photo',
  mime: 'image/jpeg',
  size_bytes: 12,
  parent_record_type: 'task',
  parent_record_id: 7,
  original_name: 'property.jpg',
  photo_type: 'PROPERTY_FULL_VIEW',
  uploaded_at: '2026-03-10T12:00:00Z',
  updated_at: '2026-03-10T12:00:00Z',
  sha256: 'a'.repeat(64),
  file_available: true,
  download_url: '/evidence/photos/41/download',
}

describe('offline evidence synchronization', () => {
  it('uses a source-qualified key to prevent IDs from different stores colliding', () => {
    assert.equal(evidenceIdentity(record).key, 'evidence_photo:41')
    assert.equal(evidenceIdentity({
      ...record,
      source_type: 'property_discovery_evidence',
      discovery_id: 8,
      download_url: '/api/v1/discoveries/8/evidence/41/file',
    }).key, 'property_discovery_evidence:41')
  })

  it('validates supported file signatures against declared MIME types', () => {
    assert.equal(matchesEvidenceMime(Uint8Array.from([0xff, 0xd8, 0xff, 0x00]), 'image/jpeg'), true)
    assert.equal(matchesEvidenceMime(Uint8Array.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]), 'image/png'), true)
    assert.equal(matchesEvidenceMime(Uint8Array.from([0x25, 0x50, 0x44, 0x46, 0x2d]), 'application/pdf'), true)
    assert.equal(matchesEvidenceMime(Uint8Array.from([0x00, 0x00, 0x00]), 'image/jpeg'), false)
  })

  it('rejects locally stored evidence with changed bytes, size, type, or checksum', () => {
    const bytes = Uint8Array.from([0xff, 0xd8, 0xff, 0x00])
    const checksum = 'a'.repeat(64)
    const metadata = {
      bytes,
      mimeType: 'image/jpeg',
      sizeBytes: bytes.byteLength,
      checksum,
      expectedChecksum: checksum,
    }

    assert.equal(isEvidenceFileValid(metadata), true)
    assert.equal(isEvidenceFileValid({ ...metadata, sizeBytes: 5 }), false)
    assert.equal(isEvidenceFileValid({ ...metadata, mimeType: 'image/png' }), false)
    assert.equal(isEvidenceFileValid({ ...metadata, checksum: 'b'.repeat(64) }), false)
    assert.equal(isEvidenceFileValid({ ...metadata, expectedChecksum: null }), false)
  })

  it('persists authenticated downloads once and skips unchanged verified files', async () => {
    const saved = new Map()
    const files = new Set()
    let downloadCount = 0
    const dependencies = {
      userId: 'officer-1',
      records: [record],
      find: async (userId, sourceType, id) => saved.get(`${userId}:${sourceType}:${id}`),
      save: async (userId, sourceType, id, file) => saved.set(`${userId}:${sourceType}:${id}`, file),
      fileExists: async (uri) => files.has(uri),
      download: async () => {
        downloadCount += 1
        const uri = `file://${downloadCount}`
        files.add(uri)
        return { local_uri: uri, local_checksum: record.sha256, size_bytes: record.size_bytes }
      },
    }

    const first = await syncEvidenceRecords(dependencies)
    const second = await syncEvidenceRecords(dependencies)

    assert.equal(first.downloaded, 1)
    assert.equal(second.unchanged, 1)
    assert.equal(second.stored, 1)
    assert.equal(second.pending, 0)
    assert.equal(downloadCount, 1)
    assert.equal(saved.get('officer-1:evidence_photo:41').server_checksum, record.sha256)
    assert.equal(saved.get('officer-1:evidence_photo:41').parent_record_type, 'task')
    assert.equal(saved.get('officer-1:evidence_photo:41').original_name, 'property.jpg')
    assert.equal(saved.get('officer-1:evidence_photo:41').download_status, 'downloaded')
  })

  it('replaces stale file metadata when the server checksum or version changes', async () => {
    const saved = new Map()
    const files = new Set()
    let downloadCount = 0
    const save = async (userId, sourceType, id, file) => saved.set(`${userId}:${sourceType}:${id}`, file)
    const find = async (userId, sourceType, id) => saved.get(`${userId}:${sourceType}:${id}`)
    const download = async ({ record: item }) => {
      downloadCount += 1
      const uri = `file://version-${downloadCount}`
      files.add(uri)
      return { local_uri: uri, local_checksum: item.sha256, size_bytes: item.size_bytes }
    }

    await syncEvidenceRecords({ userId: 'officer-1', records: [record], find, save, fileExists: async (uri) => files.has(uri), download })
    const changed = {
      ...record,
      sha256: 'b'.repeat(64),
      updated_at: '2026-03-11T12:00:00Z',
    }
    const updated = await syncEvidenceRecords({
      userId: 'officer-1',
      records: [changed],
      find,
      save,
      fileExists: async (uri) => files.has(uri),
      download,
    })

    assert.equal(updated.updated, 1)
    assert.equal(updated.downloaded, 0)
    assert.equal(downloadCount, 2)
    assert.equal(saved.get('officer-1:evidence_photo:41').server_checksum, changed.sha256)
  })

  it('keeps accounts isolated and refuses to save corrupt or failed downloads', async () => {
    const saved = new Map()
    let downloadCount = 0
    const deps = {
      userId: 'officer-2',
      records: [record],
      find: async (userId, sourceType, id) => saved.get(`${userId}:${sourceType}:${id}`),
      save: async (userId, sourceType, id, file) => saved.set(`${userId}:${sourceType}:${id}`, file),
      fileExists: async () => false,
      download: async () => {
        downloadCount += 1
        return { local_uri: 'file://corrupt', local_checksum: 'b'.repeat(64), size_bytes: record.size_bytes }
      },
    }

    const result = await syncEvidenceRecords(deps)
    assert.equal(result.failed, 1)
    assert.equal(result.downloaded, 0)
    assert.equal(saved.size, 0)
    assert.equal(downloadCount, 1)

    await assert.rejects(() => syncEvidenceRecords({ ...deps, userId: null }), /authenticated user/)
  })

  it('reports unsupported types, absent server files, and oversized downloads as failures', async () => {
    const rows = [
      { ...record, id: 1, mime: 'application/zip' },
      { ...record, id: 2, file_available: false },
      { ...record, id: 3, size_bytes: 11 * 1024 * 1024 },
    ]
    const result = await syncEvidenceRecords({
      records: rows,
      userId: 'officer-1',
      find: async () => null,
      save: async () => assert.fail('Invalid evidence must not be persisted.'),
      fileExists: async () => false,
      download: async () => assert.fail('Invalid metadata must not trigger a download.'),
    })

    assert.equal(result.available, 3)
    assert.equal(result.failed, 3)
    assert.equal(result.failures.length, 3)
  })

  it('distinguishes unavailable keys, migration failures, and corrupted evidence', async () => {
    const keyError = Object.assign(new Error('no key'), { code: 'EVIDENCE_KEY_UNAVAILABLE' })
    const migrationError = Object.assign(new Error('migration failed'), { code: 'EVIDENCE_MIGRATION_FAILED' })
    const corruptedError = Object.assign(new Error('bad tag'), { code: 'EVIDENCE_CORRUPTED' })
    const rows = [
      { ...record, id: 1 },
      { ...record, id: 2 },
      { ...record, id: 3 },
    ]
    let index = 0
    const result = await syncEvidenceRecords({
      records: rows,
      userId: 'officer-1',
      find: async () => null,
      save: async () => assert.fail('failure must not persist'),
      fileExists: async () => false,
      download: async () => {
        const error = [keyError, migrationError, corruptedError][index++]
        throw error
      },
    })
    assert.equal(result.keyUnavailable, 1)
    assert.equal(result.migrationFailed, 1)
    assert.equal(result.corrupted, 1)
    assert.deepEqual(result.failures.map((failure) => failure.code), [
      'EVIDENCE_KEY_UNAVAILABLE',
      'EVIDENCE_MIGRATION_FAILED',
      'EVIDENCE_CORRUPTED',
    ])
  })
})

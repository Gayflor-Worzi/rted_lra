import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { persistVerifiedEvidence } from './evidenceFileLifecycle.mjs'

const original = { local_uri: 'file://old', local_checksum: 'old-checksum' }
const candidate = { local_uri: 'file://new', local_checksum: 'new-checksum' }

function harness(failure = null) {
  const files = new Set(['file://old'])
  let saved = original
  const events = []
  const fail = (operation) => {
    if (failure === operation) throw new Error(`${operation} failed`)
  }
  return {
    files,
    events,
    get saved() { return saved },
    run: () => persistVerifiedEvidence({
      previous: original,
      stage: async () => {
        events.push('stage')
        fail('write')
        files.add('file://stage')
        return { uri: 'file://stage' }
      },
      verify: async (uri) => {
        events.push(`verify:${uri}`)
        fail(uri === 'file://stage' ? 'stage-verify' : 'final-verify')
        if (!files.has(uri)) throw new Error('missing file')
        fail('authentication')
        return uri === 'file://stage' || uri === 'file://new' ? candidate : original
      },
      promote: async () => {
        events.push('promote')
        fail('promote')
        files.add('file://new')
        return 'file://new'
      },
      save: async (metadata) => {
        events.push('save')
        fail('database')
        saved = metadata
      },
      readSaved: async () => saved,
      restoreSaved: async (metadata) => {
        events.push('rollback')
        saved = metadata
      },
      removeSaved: async () => { saved = null },
      removeFile: async (uri) => {
        events.push(`remove:${uri}`)
        files.delete(uri)
      },
    }),
  }
}

describe('verified evidence replacement', () => {
  it('replaces an old file only after verification and metadata persistence', async () => {
    const state = harness()
    const metadata = await state.run()
    assert.equal(metadata.local_uri, 'file://new')
    assert.equal(state.saved.local_uri, 'file://new')
    assert.equal(state.files.has('file://old'), false)
    assert.equal(state.files.has('file://new'), true)
    assert.ok(state.events.indexOf('save') < state.events.indexOf('remove:file://old'))
  })

  for (const failure of ['write', 'stage-verify', 'authentication', 'promote', 'final-verify', 'database']) {
    it(`preserves the previous file when ${failure} fails`, async () => {
      const state = harness(failure)
      await assert.rejects(state.run())
      assert.equal(state.files.has('file://old'), true)
      assert.equal(state.saved.local_uri, 'file://old')
    })
  }

  it('restores previous metadata if verification after saving fails', async () => {
    const state = harness()
    let saved = original
    let verifies = 0
    const run = persistVerifiedEvidence({
      previous: original,
      stage: async () => { state.files.add('file://stage'); return { uri: 'file://stage' } },
      verify: async (uri) => {
        verifies += 1
        if (uri === 'file://new' && verifies === 3) throw new Error('post-save verification failed')
        return candidate
      },
      promote: async () => { state.files.add('file://new'); return 'file://new' },
      save: async (metadata) => { saved = metadata },
      readSaved: async () => saved,
      restoreSaved: async (metadata) => { saved = metadata },
      removeSaved: async () => { saved = null },
      removeFile: async (uri) => state.files.delete(uri),
    })
    await assert.rejects(run)
    assert.equal(saved.local_uri, original.local_uri)
    assert.equal(state.files.has(original.local_uri), true)
  })

  it('completes legacy migration only after encrypted replacement is verified and persisted', async () => {
    const files = new Set(['file://legacy'])
    let saved = original
    const result = await persistVerifiedEvidence({
      previous: { ...original, local_uri: 'file://legacy' },
      stage: async () => { files.add('file://migrated.part'); return { uri: 'file://migrated.part' } },
      verify: async (uri) => {
        if (!files.has(uri)) throw new Error('missing staged or migrated file')
        return candidate
      },
      promote: async (uri) => { files.delete(uri); files.add('file://migrated.enc'); return 'file://migrated.enc' },
      save: async (metadata) => { saved = metadata },
      readSaved: async () => saved,
      restoreSaved: async (metadata) => { saved = metadata },
      removeSaved: async () => { saved = null },
      removeFile: async (uri) => files.delete(uri),
    })
    assert.equal(result.local_uri, 'file://migrated.enc')
    assert.equal(saved.local_uri, 'file://migrated.enc')
    assert.equal(files.has('file://legacy'), false)
  })

  it('preserves the legacy plaintext file when migration is interrupted', async () => {
    const files = new Set(['file://legacy'])
    let saved = original
    await assert.rejects(persistVerifiedEvidence({
      previous: original,
      stage: async () => {
        files.add('file://migrated.part')
        throw new Error('interrupted encryption')
      },
      verify: async () => candidate,
      promote: async () => 'file://migrated.enc',
      save: async (metadata) => { saved = metadata },
      readSaved: async () => saved,
      restoreSaved: async (metadata) => { saved = metadata },
      removeSaved: async () => { saved = null },
      removeFile: async (uri) => files.delete(uri),
    }))
    assert.equal(files.has('file://legacy'), true)
    assert.equal(saved.local_uri, 'file://old')
  })
})

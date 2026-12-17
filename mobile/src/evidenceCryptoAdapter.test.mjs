import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { createEvidenceCryptoAdapter } from './evidenceCryptoAdapter.mjs'

describe('evidence crypto platform adapter', () => {
  it('does not load native crypto in Expo Go and fails encrypted operations closed', () => {
    const adapter = createEvidenceCryptoAdapter({
      isExpoGo: true,
      loadNativeCrypto: () => {
        throw new Error('Expo Go must not load this native module')
      },
    })

    assert.throws(() => adapter.randomBytes(32), /requires the installed RETD app/)
    assert.throws(() => adapter.createCipheriv('aes-256-gcm'), /requires the installed RETD app/)
    assert.throws(() => adapter.createDecipheriv('aes-256-gcm'), /requires the installed RETD app/)
  })

  it('uses the native crypto implementation outside Expo Go', () => {
    const crypto = {
      createCipheriv: () => 'cipher',
      createDecipheriv: () => 'decipher',
      randomBytes: () => 'random',
    }
    const adapter = createEvidenceCryptoAdapter({
      isExpoGo: false,
      loadNativeCrypto: () => crypto,
    })

    assert.equal(adapter.createCipheriv(), 'cipher')
    assert.equal(adapter.createDecipheriv(), 'decipher')
    assert.equal(adapter.randomBytes(), 'random')
  })
})

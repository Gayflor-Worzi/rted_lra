import { createCipheriv, createDecipheriv, randomBytes } from 'node:crypto'
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { decryptEvidenceBytes, encryptEvidenceBytes, isEncryptedEvidenceBytes } from './evidenceEncryption.mjs'

const crypto = { createCipheriv, createDecipheriv, randomBytes }

describe('offline evidence encryption', () => {
  it('encrypts and decrypts evidence using authenticated AES-256-GCM', () => {
    const key = randomBytes(32)
    const original = Buffer.from([0xff, 0xd8, 0xff, 0x00, 0x52, 0x45, 0x54, 0x44])
    const encrypted = encryptEvidenceBytes(original, key, crypto)

    assert.notDeepEqual(encrypted, original)
    assert.equal(isEncryptedEvidenceBytes(encrypted), true)
    assert.notDeepEqual(encryptEvidenceBytes(original, key, crypto), encrypted)
    assert.deepEqual(decryptEvidenceBytes(encrypted, key, crypto), original)
    assert.equal(isEncryptedEvidenceBytes(original), false)
  })

  it('rejects altered ciphertext, wrong keys, and unsupported formats', () => {
    const key = randomBytes(32)
    const encrypted = encryptEvidenceBytes(Buffer.from('sensitive evidence'), key, crypto)
    const altered = Buffer.from(encrypted)
    altered[altered.length - 1] ^= 0x01

    assert.throws(() => decryptEvidenceBytes(altered, key, crypto))
    assert.throws(() => decryptEvidenceBytes(encrypted, randomBytes(32), crypto))
    assert.throws(() => decryptEvidenceBytes(Buffer.from('not encrypted'), key, crypto), /invalid or unsupported format/)
    assert.throws(() => encryptEvidenceBytes(Buffer.from('data'), randomBytes(16), crypto), /key is invalid/)
  })
})

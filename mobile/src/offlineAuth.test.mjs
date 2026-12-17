import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { createHash } from 'node:crypto'
import { pbkdf2Async } from '@noble/hashes/pbkdf2.js'
import { sha256 } from '@noble/hashes/sha2.js'
import { bytesToHex } from '@noble/hashes/utils.js'
import {
  createOfflinePasswordVerifier,
  normalizeOfflineEmail,
  offlineCredentialNeedsUpgrade,
  verifyOfflinePassword,
} from './offlineAuth.mjs'

const legacyDigestString = async (_algorithm, value) => createHash('sha256').update(value).digest('hex')

describe('controlled offline authentication', () => {
  it('uses the RFC 8018 PBKDF2-HMAC-SHA256 derivation', async () => {
    const derived = await pbkdf2Async(sha256, 'password', 'salt', { c: 1, dkLen: 32 })
    assert.equal(bytesToHex(derived), '120fb6cffcf8b32c43e7225256c4f837a86548c92ccc35480805987cb70be17b')
  })

  it('stores a versioned salted PBKDF2 verifier using normalized email', async () => {
    const credential = await createOfflinePasswordVerifier({
      email: ' Officer@Example.COM ',
      password: 'field-password',
      saltBytes: new Uint8Array(16).fill(7),
    })
    assert.equal(normalizeOfflineEmail(' Officer@Example.COM '), 'officer@example.com')
    assert.equal(credential.version, 2)
    assert.equal(credential.algorithm, 'PBKDF2-SHA256')
    assert.equal(credential.iterations, 210_000)
    assert.match(credential.salt, /^[a-f0-9]{32}$/)
    assert.match(credential.verifier, /^[a-f0-9]{64}$/)
    assert.equal(offlineCredentialNeedsUpgrade(credential), false)
  })

  it('accepts the correct password and rejects a wrong password', async () => {
    const credential = await createOfflinePasswordVerifier({
      email: 'officer@example.com',
      password: 'field-password',
      saltBytes: new Uint8Array(16).fill(3),
    })
    assert.equal(await verifyOfflinePassword({
      email: 'OFFICER@example.com',
      password: 'field-password',
      credential,
      legacyDigestString,
    }), true)
    assert.equal(await verifyOfflinePassword({
      email: 'officer@example.com',
      password: 'wrong-password',
      credential,
      legacyDigestString,
    }), false)
  })

  it('accepts existing SHA-256 credentials for upgrade after successful offline login', async () => {
    const salt = '03030303030303030303030303030303'
    const verifier = await legacyDigestString('SHA-256', `officer@example.com\0${salt}\0field-password`)
    const credential = { salt, verifier }

    assert.equal(await verifyOfflinePassword({
      email: 'OFFICER@example.com',
      password: 'field-password',
      credential,
      legacyDigestString,
    }), true)
    assert.equal(offlineCredentialNeedsUpgrade(credential), true)
    assert.equal(await verifyOfflinePassword({
      email: 'officer@example.com',
      password: 'wrong-password',
      credential,
      legacyDigestString,
    }), false)
  })

  it('rejects malformed or unsafe credential parameters', async () => {
    for (const credential of [
      { version: 2, algorithm: 'PBKDF2-SHA256', iterations: 210_000, salt: 'bad', verifier: 'bad' },
      { version: 2, algorithm: 'PBKDF2-SHA256', iterations: 1_000_001, salt: '03'.repeat(16), verifier: '03'.repeat(32) },
      { version: 2, algorithm: 'unknown', iterations: 210_000, salt: '03'.repeat(16), verifier: '03'.repeat(32) },
    ]) {
      assert.equal(await verifyOfflinePassword({
        email: 'officer@example.com',
        password: 'field-password',
        credential,
        legacyDigestString,
      }), false)
    }
  })
})

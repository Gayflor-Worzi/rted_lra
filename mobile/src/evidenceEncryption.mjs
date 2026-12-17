import { Buffer } from 'buffer'

const MAGIC = Buffer.from([0x52, 0x45, 0x54, 0x44, 0x45, 0x56, 0x01, 0x00])
const KEY_BYTES = 32
const IV_BYTES = 12
const TAG_BYTES = 16

export class EvidenceKeyUnavailableError extends Error {
  constructor() {
    super('Evidence encryption key is unavailable.')
    this.code = 'EVIDENCE_KEY_UNAVAILABLE'
  }
}

export class EvidenceCorruptedError extends Error {
  constructor() {
    super('Encrypted evidence failed authentication or integrity verification.')
    this.code = 'EVIDENCE_CORRUPTED'
  }
}

export function isEncryptedEvidenceBytes(encrypted) {
  const data = Buffer.from(encrypted)
  return data.length >= MAGIC.length
    && data.subarray(0, MAGIC.length).equals(MAGIC)
}

export function encryptEvidenceBytes(plaintext, key, crypto) {
  const data = Buffer.from(plaintext)
  const secret = Buffer.from(key)
  if (secret.length !== KEY_BYTES) throw new Error('Evidence encryption key is invalid.')

  const iv = crypto.randomBytes(IV_BYTES)
  const cipher = crypto.createCipheriv('aes-256-gcm', secret, iv)
  const ciphertext = Buffer.concat([cipher.update(data), cipher.final()])
  const tag = cipher.getAuthTag()
  return Buffer.concat([MAGIC, iv, tag, ciphertext])
}

export function decryptEvidenceBytes(encrypted, key, crypto) {
  const data = Buffer.from(encrypted)
  const secret = Buffer.from(key)
  const headerBytes = MAGIC.length + IV_BYTES + TAG_BYTES
  if (secret.length !== KEY_BYTES) throw new Error('Evidence encryption key is invalid.')
  if (data.length < headerBytes || !isEncryptedEvidenceBytes(data)) {
    throw new Error('Encrypted evidence has an invalid or unsupported format.')
  }

  const iv = data.subarray(MAGIC.length, MAGIC.length + IV_BYTES)
  const tag = data.subarray(MAGIC.length + IV_BYTES, headerBytes)
  const ciphertext = data.subarray(headerBytes)
  const decipher = crypto.createDecipheriv('aes-256-gcm', secret, iv)
  decipher.setAuthTag(tag)
  return Buffer.concat([decipher.update(ciphertext), decipher.final()])
}

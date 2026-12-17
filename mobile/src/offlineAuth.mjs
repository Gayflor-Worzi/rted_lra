import { pbkdf2Async } from '@noble/hashes/pbkdf2.js'
import { sha256 } from '@noble/hashes/sha2.js'
import { bytesToHex, utf8ToBytes } from '@noble/hashes/utils.js'

const OFFLINE_CREDENTIAL_VERSION = 2
const OFFLINE_KDF_ALGORITHM = 'PBKDF2-SHA256'
const OFFLINE_KDF_ITERATIONS = 210_000
const MAX_OFFLINE_KDF_ITERATIONS = 1_000_000
const OFFLINE_KEY_LENGTH = 32

export function normalizeOfflineEmail(email) {
  return String(email || '').trim().toLowerCase()
}

export function toOfflineHex(bytes) {
  return Array.from(new Uint8Array(bytes), (byte) => byte.toString(16).padStart(2, '0')).join('')
}

export function fromOfflineHex(hex, expectedLength = 16) {
  const value = String(hex || '')
  if (!new RegExp(`^[a-f0-9]{${expectedLength * 2}}$`, 'i').test(value)) {
    throw new Error('Offline authentication credential is invalid.')
  }
  return Uint8Array.from(value.match(/.{2}/g), (byte) => Number.parseInt(byte, 16))
}

function equalHex(left, right) {
  if (!/^[a-f0-9]{64}$/i.test(left) || !/^[a-f0-9]{64}$/i.test(right)) return false
  let difference = 0
  for (let index = 0; index < left.length; index += 1) {
    difference |= left.charCodeAt(index) ^ right.charCodeAt(index)
  }
  return difference === 0
}

async function deriveVerifier(email, password, saltBytes, iterations = OFFLINE_KDF_ITERATIONS) {
  const passwordBytes = utf8ToBytes(`${normalizeOfflineEmail(email)}\0${password}`)
  try {
    const derived = await pbkdf2Async(sha256, passwordBytes, saltBytes, {
      c: iterations,
      dkLen: OFFLINE_KEY_LENGTH,
      asyncTick: 1_000,
    })
    try {
      return bytesToHex(derived)
    } finally {
      derived.fill(0)
    }
  } finally {
    passwordBytes.fill(0)
  }
}

export async function createOfflinePasswordVerifier({ email, password, saltBytes }) {
  if (typeof password !== 'string' || password.length === 0) throw new Error('Password is required.')
  const salt = new Uint8Array(saltBytes)
  if (salt.length !== 16) throw new Error('Offline authentication salt is invalid.')
  const verifier = await deriveVerifier(email, password, salt)
  return {
    version: OFFLINE_CREDENTIAL_VERSION,
    algorithm: OFFLINE_KDF_ALGORITHM,
    iterations: OFFLINE_KDF_ITERATIONS,
    salt: bytesToHex(salt),
    verifier,
  }
}

async function verifyLegacyOfflinePassword({ email, password, credential, digestString }) {
  if (typeof digestString !== 'function') return false
  if (!/^[a-f0-9]{32}$/i.test(String(credential.salt))) return false
  const verifier = String(await digestString(
    'SHA-256',
    `${normalizeOfflineEmail(email)}\0${String(credential.salt).toLowerCase()}\0${password}`,
  )).toLowerCase()
  return equalHex(verifier, String(credential.verifier))
}

export function offlineCredentialNeedsUpgrade(credential) {
  return credential?.version !== OFFLINE_CREDENTIAL_VERSION
    || credential?.algorithm !== OFFLINE_KDF_ALGORITHM
    || credential?.iterations !== OFFLINE_KDF_ITERATIONS
}

export async function verifyOfflinePassword({ email, password, credential, legacyDigestString }) {
  if (typeof password !== 'string' || password.length === 0 || !credential?.salt || !credential?.verifier) return false
  if (credential.version == null || credential.version === 1) {
    return verifyLegacyOfflinePassword({ email, password, credential, digestString: legacyDigestString })
  }
  if (credential.version !== OFFLINE_CREDENTIAL_VERSION
    || credential.algorithm !== OFFLINE_KDF_ALGORITHM
    || !Number.isSafeInteger(credential.iterations)
    || credential.iterations < OFFLINE_KDF_ITERATIONS
    || credential.iterations > MAX_OFFLINE_KDF_ITERATIONS) {
    return false
  }
  try {
    const saltBytes = fromOfflineHex(credential.salt)
    const candidate = await deriveVerifier(email, password, saltBytes, credential.iterations)
    return equalHex(candidate, String(credential.verifier))
  } catch {
    return false
  }
}

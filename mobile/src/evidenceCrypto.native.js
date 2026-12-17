import Constants from 'expo-constants'
import { createEvidenceCryptoAdapter } from './evidenceCryptoAdapter.mjs'

const crypto = createEvidenceCryptoAdapter({
  isExpoGo: Constants.appOwnership === 'expo',
  loadNativeCrypto: () => require('react-native-quick-crypto'),
})

export const createCipheriv = crypto.createCipheriv
export const createDecipheriv = crypto.createDecipheriv
export const randomBytes = crypto.randomBytes

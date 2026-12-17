const UNAVAILABLE_MESSAGE = 'Offline evidence encryption requires the installed RETD app with native crypto support.'

export function createEvidenceCryptoAdapter({ isExpoGo, loadNativeCrypto }) {
  const crypto = isExpoGo ? null : loadNativeCrypto()

  function getMethod(name) {
    if (!crypto) {
      return () => {
        throw new Error(UNAVAILABLE_MESSAGE)
      }
    }

    return crypto[name].bind(crypto)
  }

  return {
    createCipheriv: getMethod('createCipheriv'),
    createDecipheriv: getMethod('createDecipheriv'),
    randomBytes: getMethod('randomBytes'),
  }
}

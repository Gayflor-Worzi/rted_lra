function unavailable() {
  throw new Error('Offline evidence encryption is unavailable on this platform.')
}

export const createCipheriv = unavailable
export const createDecipheriv = unavailable
export const randomBytes = unavailable

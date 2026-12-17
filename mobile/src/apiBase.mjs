const PRODUCTION_API_BASE = 'https://retd.saraafrica.org'

export function resolveApiBase(configuredApiBase) {
  const apiBase = String(configuredApiBase || '').trim() || PRODUCTION_API_BASE
  return apiBase.replace(/\/+$/, '')
}

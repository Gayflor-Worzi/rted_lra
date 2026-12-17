export function authorizationFailureMessage(status, message) {
  if (status === 401 || status === 403) {
    return `Authorization rejected (HTTP ${status}): ${message || 'The server denied this operation.'}`
  }
  return message || 'Sync failed'
}

export function outboxStatusLabel(status, lastError) {
  if (status === 'failed' && typeof lastError === 'string' && lastError.startsWith('Authorization rejected')) {
    return 'Authorization Rejected'
  }
  return null
}

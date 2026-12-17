import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { isNetworkDisconnected } from './offlineReadPolicy.mjs'

describe('offline read connectivity policy', () => {
  it('recognizes an explicitly disconnected or unreachable network', () => {
    assert.equal(isNetworkDisconnected({ isConnected: false, isInternetReachable: false }), true)
    assert.equal(isNetworkDisconnected({ isConnected: true, isInternetReachable: false }), true)
    assert.equal(isNetworkDisconnected({ isConnected: false, isInternetReachable: true }), true)
  })

  it('keeps server-first reads when connectivity is online or unknown', () => {
    assert.equal(isNetworkDisconnected({ isConnected: true, isInternetReachable: true }), false)
    assert.equal(isNetworkDisconnected({ isConnected: true, isInternetReachable: null }), false)
    assert.equal(isNetworkDisconnected(null), false)
  })
})

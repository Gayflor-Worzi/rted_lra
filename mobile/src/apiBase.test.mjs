import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { resolveApiBase } from './apiBase.mjs'

describe('mobile API base configuration', () => {
  it('uses the EAS environment endpoint and removes trailing slashes', () => {
    assert.equal(resolveApiBase('https://staging.example.test/'), 'https://staging.example.test')
  })

  it('uses the production endpoint when no local override is configured', () => {
    assert.equal(resolveApiBase(''), 'https://retd.saraafrica.org')
    assert.equal(resolveApiBase(undefined), 'https://retd.saraafrica.org')
  })
})

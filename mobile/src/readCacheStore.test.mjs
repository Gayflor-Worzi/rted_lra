import assert from 'node:assert/strict'
import { afterEach, beforeEach, describe, it } from 'node:test'
import { DatabaseSync } from 'node:sqlite'
import { deleteModuleReadCaches } from './readCacheStore.mjs'

describe('offline read cache invalidation', () => {
  let connection
  let db

  beforeEach(() => {
    connection = new DatabaseSync(':memory:')
    connection.exec(`
      CREATE TABLE read_cache (
        module TEXT NOT NULL,
        cache_key TEXT NOT NULL,
        user_id TEXT NOT NULL,
        payload TEXT,
        synced_at TEXT NOT NULL,
        PRIMARY KEY (module, cache_key, user_id)
      );
    `)
    db = {
      runAsync: async (sql, ...args) => connection.prepare(sql).run(...args),
    }
    const insert = connection.prepare(
      'INSERT INTO read_cache (module, cache_key, user_id, payload, synced_at) VALUES (?, ?, ?, ?, ?)',
    )
    insert.run('tasks', 'workspace', 'user-a', '[]', '2026-12-09T10:00:00Z')
    insert.run('tasks', 'status_group:all', 'user-a', '[]', '2026-12-09T10:00:00Z')
    insert.run('task_detail', 'role:detail:1', 'user-a', '{}', '2026-12-09T10:00:00Z')
    insert.run('tasks', 'workspace', 'user-b', '[]', '2026-12-09T10:00:00Z')
  })

  afterEach(() => connection.close())

  it('clears task list and detail snapshots for only the denied account', async () => {
    await deleteModuleReadCaches(db, 'task_detail', 'user-a')
    assert.equal(connection.prepare('SELECT COUNT(*) AS count FROM read_cache WHERE user_id = ?').get('user-a').count, 0)
    assert.equal(connection.prepare('SELECT COUNT(*) AS count FROM read_cache WHERE user_id = ?').get('user-b').count, 1)
  })

  it('clears all query keys for a denied module', async () => {
    await deleteModuleReadCaches(db, 'tasks', 'user-a')
    assert.equal(connection.prepare('SELECT COUNT(*) AS count FROM read_cache WHERE module = ? AND user_id = ?').get('tasks', 'user-a').count, 0)
    assert.equal(connection.prepare('SELECT COUNT(*) AS count FROM read_cache WHERE module = ? AND user_id = ?').get('task_detail', 'user-a').count, 0)
    assert.equal(connection.prepare('SELECT COUNT(*) AS count FROM read_cache WHERE user_id = ?').get('user-b').count, 1)
  })
})

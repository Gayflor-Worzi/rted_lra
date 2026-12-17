import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { mergeWorkspaceRecords, selectWorkspaceRead } from './workspaceRead.mjs'

describe('workspace read adapters', () => {
  const records = [
    { id: 1, bill_id: 14, property_id: 'P-1', account_staff_id: 8, captured_by: 8 },
    { id: 2, bill_id: 15, property_id: 'P-2', account_staff_id: 9, captured_by: 9 },
  ]

  it('resolves details from the synchronized module records', () => {
    assert.equal(selectWorkspaceRead('tasks', 'Enforcement:detail:2', records, 8).id, 2)
    assert.equal(selectWorkspaceRead('task_detail', 'Enforcement:detail:2', records, 8).id, 2)
    assert.equal(selectWorkspaceRead('valuations', 'Valuation:detail:9', records, 8), null)
  })

  it('filters bill and GPS history using the screen record key', () => {
    assert.deepEqual(selectWorkspaceRead('visits', 'Enforcement:bill:15:50', records, 8), [records[1]])
    assert.deepEqual(selectWorkspaceRead('gps', 'Officer:submissions:P-1', records, 8), [records[0]])
  })

  it('restricts the logged-bill screen to the authenticated account', () => {
    assert.deepEqual(selectWorkspaceRead('bills', 'Account:logged-by:8:50', records, 8), [records[0]])
    assert.equal(selectWorkspaceRead('tasks', 'Manager:queue:50', records, 8), null)
  })

  it('adapts assigned task lists and status groups to their screen filters', () => {
    const tasks = [
      { id: 1, task_type: 'Bill Delivery', assigned_to_id: 8, status: 'Assigned' },
      { id: 2, task_type: 'Valuation', assigned_to_id: 8, status: 'Closed' },
      { id: 3, task_type: 'Bill Delivery', assigned_to_id: 9, status: 'Assigned' },
      { id: 4, task_type: 'Bill Delivery', assigned_to_id: 8, status: 'Assigned', deadline_status: { is_overdue: true } },
    ]

    assert.deepEqual(selectWorkspaceRead('tasks', 'Officer:enforcement:assigned:50', tasks, 8), [tasks[0], tasks[3]])
    assert.deepEqual(selectWorkspaceRead('tasks', 'Officer:status_group:completed', tasks, 8), [tasks[1]])
    assert.deepEqual(selectWorkspaceRead('tasks', 'Officer:status_group:overdue', tasks, 8), [tasks[3]])
  })

  it('limits offline bill lookups to the requested property and period', () => {
    const bills = [
      { id: 1, property_id: 'P-1', tax_period: '2024' },
      { id: 2, property_id: 'P-1', tax_period: '2025' },
      { id: 3, property_id: 'P-2', tax_period: '2024' },
    ]

    assert.deepEqual(selectWorkspaceRead('bills', 'Account:lookup:P-1:2024', bills, 8), [bills[0]])
    assert.equal(selectWorkspaceRead('bills', 'Account:lookup:P-9:2024', bills, 8), null)
  })

  it('uses the valuation screen stage and search semantics', () => {
    const valuations = [
      { id: 1, status: 'Under Manager Review', document_number: 'DOC-1' },
      { id: 2, status: 'Completed', document_number: 'DOC-2' },
    ]

    assert.deepEqual(
      selectWorkspaceRead('valuations', 'Valuation:status:Awaiting Review:query:doc-1', valuations, 8),
      [valuations[0]],
    )
  })

  it('merges incremental updates by ID, deduplicates replayed rows, and drops revoked IDs', () => {
    const previous = [{ id: 1, status: 'old' }, { id: 2, status: 'assigned' }]
    const incoming = [{ id: 1, status: 'updated' }, { id: 1, status: 'updated' }, { id: 3, status: 'new' }]

    assert.deepEqual(
      mergeWorkspaceRecords(previous, incoming, [1, 3]),
      [{ id: 1, status: 'updated' }, { id: 3, status: 'new' }],
    )
  })
})

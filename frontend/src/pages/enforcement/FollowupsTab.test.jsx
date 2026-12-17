// @vitest-environment jsdom

import React, { act } from 'react'
import { createRoot } from 'react-dom/client'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import FollowupsTab from './FollowupsTab'

const { mockApiGet } = vi.hoisted(() => ({ mockApiGet: vi.fn() }))

vi.mock('../../api', () => ({
  default: { get: mockApiGet },
  unwrap: (response) => response.data,
  errMsg: (error) => error.message,
}))
vi.mock('../../auth', () => ({ useAuth: () => ({ user: { role: 'Enforcement Officer' }, can: () => true }) }))
vi.mock('../../components/BillDrawer', () => ({ default: () => null }))

let root
let mount

beforeEach(() => {
  globalThis.IS_REACT_ACT_ENVIRONMENT = true
  mockApiGet.mockResolvedValue({
    data: {
      data: {
        data: [{
          id: 41,
          task_reference: 'TASK-FOLLOW-41',
          status: 'Payment Follow-up',
          reference_id: 77,
          bill: { id: 77, property_id: 'P-FOLLOW-77' },
          engagements: [{
            engagement_type: 'follow_up',
            officer: 'Field Officer',
            outcome: 'Contacted',
            notes: 'Promised payment',
            occurred_at: '2026-11-30T10:00:00Z',
          }, {
            engagement_type: 'reminder_30_day',
            formal_action_request_id: 91,
            officer: 'Field Officer',
            outcome: null,
            notes: 'Reminder service recorded',
            occurred_at: '2026-12-01T10:00:00Z',
          }],
        }],
        current_page: 1,
        last_page: 1,
        total: 1,
      },
    },
  })
  mount = document.createElement('div')
  document.body.append(mount)
  root = createRoot(mount)
})

afterEach(async () => {
  await act(async () => root?.unmount())
  document.body.replaceChildren()
  vi.clearAllMocks()
})

describe('Enforcement follow-ups tab', () => {
  it('requests the personal task list scoped to the Enforcement workspace', async () => {
    await act(async () => root.render(<FollowupsTab />))
    await act(async () => new Promise((resolve) => setTimeout(resolve, 0)))

    expect(mockApiGet).toHaveBeenCalledWith('/tasks/my', {
      params: { per_page: 200, workspace: 'enforcement' },
    })
    expect(mount.textContent).toContain('Follow-ups')
    expect(mount.textContent).toContain('P-FOLLOW-77')
    expect(mount.textContent).toContain('30-Day Reminder Notice execution')
    expect(mount.textContent).toContain('Approved action #91')
  })
})

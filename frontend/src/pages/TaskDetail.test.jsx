// @vitest-environment jsdom

import React, { act } from 'react'
import { createRoot } from 'react-dom/client'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import TaskDetail from './TaskDetail'

const { mockApiGet } = vi.hoisted(() => ({ mockApiGet: vi.fn() }))

vi.mock('../api', () => ({
  default: { get: mockApiGet },
  unwrap: (response) => response.data,
  errMsg: (error) => error?.message || 'Request failed',
}))

let root
let mount

beforeEach(() => {
  globalThis.IS_REACT_ACT_ENVIRONMENT = true
  mockApiGet.mockResolvedValue({
    data: {
      data: {
        id: 17,
        task_reference: 'TASK-DETAIL-17',
        task_type: 'Bill Delivery',
        section: 'Enforcement',
        status: 'Delivered',
        stage: 'Delivery',
        assigned_to: 'Example Officer',
        assigned_by: 'Example Supervisor',
        due_date: '2026-11-06',
        completed_at: null,
        remarks: 'Deliver the logged bill.',
        bill: { document_number: 'BILL-17', property_id: 'PROP-17', case_status: 'Delivered', payment_status: 'Unpaid' },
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

describe('task operational detail page', () => {
  it('loads the authorized task record and preserves drill filters on return', async () => {
    await act(async () => {
      root.render(
        <MemoryRouter initialEntries={[{
          pathname: '/tasks/17',
          state: { from: '/drill/tasks?status_group=completed&from=2026-11-01' },
        }]}>
          <Routes>
            <Route path="/tasks/:id" element={<TaskDetail />} />
          </Routes>
        </MemoryRouter>,
      )
      await new Promise((resolve) => setTimeout(resolve, 0))
    })

    expect(mockApiGet).toHaveBeenCalledWith('/tasks/17')
    expect(mount.textContent).toContain('TASK-DETAIL-17')
    expect(mount.textContent).toContain('Example Officer')
    expect(mount.textContent).toContain('Example Supervisor')
    expect(mount.textContent).toContain('Task completion and bill payment are separate workflow measures.')
    expect(mount.querySelector('a[href="/drill/tasks?status_group=completed&from=2026-11-01"]')).not.toBeNull()
  })
})

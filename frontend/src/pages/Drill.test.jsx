// @vitest-environment jsdom

import React, { act } from 'react'
import { createRoot } from 'react-dom/client'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import Drill from './Drill'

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
  mockApiGet.mockImplementation((endpoint) => Promise.resolve(
    endpoint === '/users'
      ? { data: { data: { data: [] } } }
      : {
          data: {
            data: {
              data: [{
                id: 17,
                task_reference: 'TASK-DRILL-17',
                task_type: 'Other',
                status: 'Closed',
                assigned_to: 'Example Officer',
                due_date: '2026-11-06',
                completed_at: '2026-11-06T14:00:00Z',
                created_at: '2026-11-01T10:00:00Z',
              }],
              total: 1,
            },
          },
        },
  ))
  mount = document.createElement('div')
  document.body.append(mount)
  root = createRoot(mount)
})

afterEach(async () => {
  await act(async () => root?.unmount())
  document.body.replaceChildren()
  vi.clearAllMocks()
})

describe('task drill page', () => {
  it('loads records on direct navigation and links to the operational task detail route', async () => {
    await act(async () => {
      root.render(
        <MemoryRouter initialEntries={['/drill/tasks?status_group=completed&date_col=completed_at&from=2026-11-01']}>
          <Routes>
            <Route path="/drill/:table" element={<Drill />} />
          </Routes>
        </MemoryRouter>,
      )
      await new Promise((resolve) => setTimeout(resolve, 0))
    })

    expect(mockApiGet).toHaveBeenCalledWith('/dashboard/drill', {
      params: expect.objectContaining({
        table: 'tasks',
        status_group: 'completed',
        date_col: 'completed_at',
        from: '2026-11-01',
        per_page: 25,
        page: 1,
      }),
    })
    expect(mount.textContent).toContain('TASK-DRILL-17')
    expect(mount.textContent).toContain('Example Officer')
    expect(mount.querySelector('a[href="/tasks/17"]')).not.toBeNull()
  })
})

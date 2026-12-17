// @vitest-environment jsdom

import React, { act } from 'react'
import { createRoot } from 'react-dom/client'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import Reports from './Reports'

const { mockUseAuth, mockApiGet } = vi.hoisted(() => ({
  mockUseAuth: vi.fn(),
  mockApiGet: vi.fn(),
}))

vi.mock('../auth', () => ({ useAuth: mockUseAuth }))
vi.mock('../api', () => ({
  default: { get: mockApiGet },
  unwrap: (response) => response.data,
  errMsg: () => 'Request failed',
}))

let root
let mount

beforeEach(() => {
  globalThis.IS_REACT_ACT_ENVIRONMENT = true
  mockUseAuth.mockReturnValue({
    user: { role: 'Enforcement Officer' },
    can: (...permissions) => permissions.includes('tasks.view_own'),
  })
  mockApiGet.mockImplementation((endpoint) => Promise.resolve(
    endpoint === '/reports/saved'
      ? { data: { data: [] } }
      : { data: { data: { rows: { data: [], total: 0 } } } },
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

describe('Reports dashboard consolidation', () => {
  it.each(['Enforcement Officer', 'Valuation Officer'])('does not present a second dashboard to %s', async (role) => {
    mockUseAuth.mockReturnValue({
      user: { role },
      can: (...permissions) => permissions.includes('tasks.view_own'),
    })

    await act(async () => root.render(<Reports />))
    await act(async () => new Promise((resolve) => setTimeout(resolve, 0)))

    expect(mount.textContent).not.toContain('Officer Dashboard Export')
    expect(mount.textContent).not.toContain('Valuation Dashboard Export')
  })

  it('paginates personal task results while showing the matching total', async () => {
    mockApiGet.mockImplementation((endpoint, { params } = {}) => Promise.resolve({
      data: {
        data: {
          rows: {
            data: [{ id: params.page, task_reference: `TASK-${params.page}`, task_type: 'Other', status: 'Assigned' }],
            total: 81,
            current_page: params.page,
            last_page: 2,
          },
        },
      },
    }))

    await act(async () => root.render(<Reports />))
    await act(async () => new Promise((resolve) => setTimeout(resolve, 0)))

    expect(mount.textContent).toContain('Showing 1 of 81 matching task(s)')
    expect(mount.textContent).toContain('TASK-1')

    const next = [...mount.querySelectorAll('button')].find((button) => button.textContent === 'Next')
    await act(async () => next.click())
    await act(async () => new Promise((resolve) => setTimeout(resolve, 0)))

    expect(mockApiGet).toHaveBeenLastCalledWith('/reports/my/tasks', {
      params: expect.objectContaining({ page: 2, per_page: 50 }),
    })
    expect(mount.textContent).toContain('TASK-2')
    expect(mount.textContent).toContain('Page 2 / 2')
  })

  it('renders personal performance by metric and preserves unavailable versus zero achievement', async () => {
    mockUseAuth.mockReturnValue({
      user: { role: 'Valuation Officer' },
      can: () => false,
    })
    mockApiGet.mockImplementation((endpoint) => Promise.resolve(
      endpoint === '/reports/my/performance'
        ? {
            data: {
              data: {
                targets: [
                  {
                    id: 1,
                    metric: 'valuation_corrections',
                    target_value: 5,
                    achieved_value: null,
                    completion_rate: null,
                    calculation_status: 'unsupported',
                    measurement_unit: 'Cases',
                    frequency: 'Monthly',
                    start_date: '2026-01-01',
                    end_date: '2026-01-31',
                  },
                  {
                    id: 2,
                    metric: 'visits',
                    target_value: 10,
                    achieved_value: 0,
                    completion_rate: 0,
                    calculation_status: 'calculated',
                    measurement_unit: 'Visits',
                    frequency: 'Monthly',
                    start_date: '2026-01-01',
                    end_date: '2026-01-31',
                  },
                ],
                overall: {
                  target_value: null,
                  achieved_value: null,
                  completion_rate: null,
                  targets_count: 2,
                  calculation_status: 'grouped',
                  metric_groups: [
                    {
                      metric: 'valuation_corrections',
                      measurement_unit: 'Cases',
                      targets_count: 1,
                      target_value: 5,
                      achieved_value: null,
                      completion_rate: null,
                      calculation_status: 'unsupported',
                    },
                    {
                      metric: 'visits',
                      measurement_unit: 'Visits',
                      targets_count: 1,
                      target_value: 10,
                      achieved_value: 0,
                      completion_rate: 0,
                      calculation_status: 'calculated',
                    },
                  ],
                },
              },
            },
          }
        : { data: { data: [] } },
    ))

    await act(async () => root.render(<Reports />))
    await act(async () => new Promise((resolve) => setTimeout(resolve, 0)))

    expect(mockApiGet).toHaveBeenCalledWith('/reports/my/performance')
    expect(mount.textContent.match(/1 approved target\(s\)/g)).toHaveLength(2)
    expect(mount.textContent).toContain('Valuation corrections (Cases)')
    expect(mount.textContent).toContain('Field visits (Visits)')
    expect(mount.textContent).toContain('Unavailable')
    expect(mount.textContent).toContain('0')
    expect(mount.textContent).not.toContain('Overall progress')
    expect(mount.textContent).not.toContain('NaN')
  })

  it('sends the current-quarter preset to the register API', async () => {
    mockUseAuth.mockReturnValue({
      user: { role: 'Account Manager' },
      can: (...permissions) => permissions.includes('tasks.view_own') || permissions.includes('reports.view'),
    })

    await act(async () => root.render(<Reports />))
    await act(async () => new Promise((resolve) => setTimeout(resolve, 0)))

    const registers = [...mount.querySelectorAll('button')].find((button) => button.textContent === 'Registers')
    await act(async () => registers.click())
    await act(async () => new Promise((resolve) => setTimeout(resolve, 0)))

    const currentQuarter = [...mount.querySelectorAll('button')].find((button) => button.textContent === 'Current quarter')
    await act(async () => currentQuarter.click())
    await act(async () => new Promise((resolve) => setTimeout(resolve, 0)))

    expect(mockApiGet).toHaveBeenLastCalledWith('/reports/bills', {
      params: expect.objectContaining({ filter: 'quarter', page: 1, per_page: 20 }),
    })
  })

  it('hides operational exports when reports.export is not granted', async () => {
    mockUseAuth.mockReturnValue({
      user: { role: 'Account Supervisor' },
      can: (...permissions) => permissions.includes('reports.view'),
    })

    await act(async () => root.render(<Reports />))
    await act(async () => new Promise((resolve) => setTimeout(resolve, 0)))

    const registers = [...mount.querySelectorAll('button')].find((button) => button.textContent === 'Registers')
    await act(async () => registers.click())
    await act(async () => new Promise((resolve) => setTimeout(resolve, 0)))

    expect(mount.textContent).not.toContain('⬇ CSV')
    expect(mount.textContent).not.toContain('⬇ A4 PDF')
    expect(mount.textContent).not.toContain('⬇ Excel')
  })

  it('sorts operational registers and allows choosing visible columns', async () => {
    mockUseAuth.mockReturnValue({
      user: { role: 'Account Supervisor' },
      can: (...permissions) => permissions.includes('reports.view'),
    })

    await act(async () => root.render(<Reports />))
    await act(async () => new Promise((resolve) => setTimeout(resolve, 0)))

    const registers = [...mount.querySelectorAll('button')].find((button) => button.textContent === 'Registers')
    await act(async () => registers.click())
    await act(async () => new Promise((resolve) => setTimeout(resolve, 0)))

    const sortButton = [...mount.querySelectorAll('button')].find((button) => button.textContent === 'Total due')
    await act(async () => sortButton.click())
    await act(async () => new Promise((resolve) => setTimeout(resolve, 0)))
    expect(mockApiGet).toHaveBeenLastCalledWith('/reports/bills', {
      params: expect.objectContaining({ sort_by: 'total_tax_due', sort_direction: 'asc' }),
    })

    const tinCheckbox = [...mount.querySelectorAll('label')]
      .find((label) => label.textContent.trim() === 'TIN')
      .querySelector('input[type="checkbox"]')
    await act(async () => tinCheckbox.click())
    expect([...mount.querySelectorAll('th')].some((header) => header.textContent.trim() === 'TIN')).toBe(false)
  })

  it('opens the authorized management analytics overview by default', async () => {
    mockUseAuth.mockReturnValue({
      user: { role: 'Account Manager' },
      can: (...permissions) => permissions.includes('tasks.view_own') || permissions.includes('dashboard.view_section'),
    })
    mockApiGet.mockImplementation((endpoint) => {
      if (endpoint === '/dashboard/analytics') return new Promise(() => {})
      return Promise.resolve({ data: { data: { rows: { data: [], total: 0 } } } })
    })

    await act(async () => root.render(<Reports />))

    expect(mockApiGet).toHaveBeenCalledWith('/dashboard/analytics', expect.objectContaining({
      params: expect.objectContaining({ metric: 'tasks', range: 'month' }),
    }))
  })
})

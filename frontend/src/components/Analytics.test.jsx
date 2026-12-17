// @vitest-environment jsdom

import React, { act } from 'react'
import { createRoot } from 'react-dom/client'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { MemoryRouter } from 'react-router-dom'
import Analytics from './Analytics'

const { mockApiGet } = vi.hoisted(() => ({ mockApiGet: vi.fn() }))

vi.mock('../auth', () => ({
  useAuth: () => ({ can: (...permissions) => permissions.some((permission) => ['bills.view', 'reports.view', 'reports.export'].includes(permission)) }),
}))
vi.mock('../api', () => ({
  default: { get: mockApiGet },
  unwrap: (response) => response.data,
  errMsg: () => 'Request failed',
}))

let root
let mount

beforeEach(() => {
  globalThis.IS_REACT_ACT_ENVIRONMENT = true
  mockApiGet.mockResolvedValue({
    data: {
      data: {
        meta: {
          metric: 'bills',
          label: 'Bills',
          as_of: '2026-11-07T12:00:00Z',
          range: { start: '2026-11-01', end: '2026-11-07' },
          available_metrics: { bills: 'Bills' },
          group_options: { district: 'Tax district' },
          pie_options: { payment_status: 'Payment status' },
          group_by: 'district',
          pie: 'payment_status',
          staff_options: [],
          section_options: [],
          drill: '/drill/bills',
        },
        kpis: [{ key: 'total', label: 'Bills (range)', value: 4, tone: 'navy' }],
        comparison: {
          label: 'Previous same-length period',
          range: { start: '2026-10-25', end: '2026-10-31' },
          kpis: [{ key: 'total', label: 'Bills (range)', value: 2, tone: 'navy' }],
        },
        bar: { shape: 'simple', metric_label: 'Count', data: [{ label: 'Reporting Test District', value: 4 }] },
        pie: { data: [] },
        records: {
          columns: ['Document #', 'Property ID'],
          rows: [['BILL-1', 'PROPERTY-1']],
          total: 1,
          current_page: 1,
          last_page: 1,
          per_page: 10,
        },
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

describe('Analytics comparisons and chart controls', () => {
  it('shows Excel export when the user has report export permission', async () => {
    await act(async () => root.render(<MemoryRouter><Analytics /></MemoryRouter>))
    await act(async () => new Promise((resolve) => setTimeout(resolve, 0)))

    expect([...mount.querySelectorAll('button')].some((button) => button.textContent === 'Excel')).toBe(true)
  })

  it('requests a comparison and preserves district drill-down in ranked-bar mode', async () => {
    await act(async () => root.render(<MemoryRouter><Analytics /></MemoryRouter>))
    await act(async () => new Promise((resolve) => setTimeout(resolve, 0)))

    expect(mount.textContent).toContain('Change: 2 (100.0%)')

    const compareCheckbox = [...mount.querySelectorAll('label')]
      .find((label) => label.textContent.includes('Compare previous same-length period'))
      .querySelector('input[type="checkbox"]')
    await act(async () => compareCheckbox.click())
    await act(async () => new Promise((resolve) => setTimeout(resolve, 0)))
    expect(mockApiGet).toHaveBeenLastCalledWith('/dashboard/analytics', {
      params: expect.objectContaining({ compare: 'previous' }),
    })

    const chartType = [...mount.querySelectorAll('select')]
      .find((select) => [...select.options].some((option) => option.value === 'ranked'))
    await act(async () => {
      chartType.value = 'ranked'
      chartType.dispatchEvent(new Event('change', { bubbles: true }))
    })

    const district = [...mount.querySelectorAll('li[role="button"]')]
      .find((item) => item.textContent.includes('Reporting Test District'))
    await act(async () => district.click())
    await act(async () => new Promise((resolve) => setTimeout(resolve, 0)))
    expect(mockApiGet).toHaveBeenLastCalledWith('/dashboard/analytics', {
      params: expect.objectContaining({
        compare: 'previous',
        record_dim: 'district',
        record_value: 'Reporting Test District',
      }),
    })
  })
})

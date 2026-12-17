// @vitest-environment jsdom

import React, { act } from 'react'
import { createRoot } from 'react-dom/client'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import Performance from './Performance'

const { mockUseAuth, mockApiGet, mockApiPost } = vi.hoisted(() => ({
  mockUseAuth: vi.fn(),
  mockApiGet: vi.fn(),
  mockApiPost: vi.fn(),
}))

vi.mock('../auth', () => ({ useAuth: mockUseAuth }))
vi.mock('../api', () => ({
  default: { get: mockApiGet, post: mockApiPost },
  unwrap: (response) => response.data,
  errMsg: (error, fallback) => error.message || fallback,
}))

vi.mock('../components/ManagementPerformance', () => ({ default: () => <div>Management performance test</div> }))
vi.mock('../components/PerformanceTargets', () => ({ default: () => <div>Personal performance test</div> }))
vi.mock('../components/SectionPerformance', () => ({ default: () => <div>Section performance test</div> }))
vi.mock('./Targets', () => ({ default: () => <div>Staff target management test</div> }))

let root
let mount

beforeEach(() => {
  globalThis.IS_REACT_ACT_ENVIRONMENT = true
  mount = document.createElement('div')
  document.body.append(mount)
  root = createRoot(mount)
  mockUseAuth.mockReturnValue({
    user: { role: 'System Administrator', full_name: 'Administrator' },
    can: (...permissions) => permissions.includes('performance.view')
      || permissions.includes('targets.view'),
  })
})

afterEach(async () => {
  await act(async () => root?.unmount())
  document.body.replaceChildren()
  vi.clearAllMocks()
})

describe('Unified Performance page', () => {
  it('renders one Performance Targets section with staff and section views, without sessions', async () => {
    mockApiGet.mockResolvedValue({ data: { data: [] } })
    await act(async () => root.render(
      <MemoryRouter initialEntries={['/performance?tab=staff']}>
        <Performance />
      </MemoryRouter>,
    ))

    expect(mount.textContent).toContain('Staff Performance')
    expect(mount.textContent).toContain('Revenue Performance')
    expect(mount.textContent).not.toContain('Performance Session')
    expect(mount.textContent).toContain('Management performance test')

    const headings = Array.from(mount.querySelectorAll('h2')).filter((heading) => heading.textContent.trim() === 'Performance Targets')
    expect(headings).toHaveLength(1)
    expect(mount.textContent).toContain('Staff target management test')
    expect(mount.textContent).not.toContain('Section performance test')
    expect(headings[0].closest('section').textContent).not.toContain('Management performance test')

    const sectionTab = Array.from(mount.querySelectorAll('[role="tab"]')).find((tab) => tab.textContent.includes('Section Targets'))
    expect(sectionTab).toBeTruthy()
    await act(async () => sectionTab.click())

    expect(mount.textContent).toContain('Section performance test')
    expect(mount.textContent).not.toContain('Staff target management test')
  })

  it('shows separate revenue and target measures to a System Administrator', async () => {
    mockUseAuth.mockReturnValue({
      user: { role: 'System Administrator', full_name: 'Administrator' },
      can: (...permissions) => permissions.includes('performance.view')
        || permissions.includes('targets.view'),
    })
    mockApiGet.mockResolvedValue({
      data: {
        data: {
          period: { start_date: '2026-12-01', end_date: '2026-12-31', timezone: 'Africa/Monrovia' },
          totals: {
            approved_target: 1000,
            verified_collections: 400,
            achievement_percent: 40,
            remaining_target: 600,
          },
          division: {
            level: 'division',
            label: 'Whole department',
            approved_target: 1000,
            verified_collections: 400,
            achievement_percent: 40,
            remaining_target: 600,
            assessed_obligations: 700,
            current_outstanding: 300,
            pending_claims: 50,
            bill_count: 2,
            property_count: 2,
          },
          sections: [],
        },
      },
    })

    await act(async () => root.render(
      <MemoryRouter initialEntries={['/performance?tab=revenue']}>
        <Performance />
      </MemoryRouter>,
    ))
    await act(async () => new Promise((resolve) => setTimeout(resolve, 0)))

    expect(mount.textContent).toContain('Verified collections')
    expect(mount.textContent).toContain('$400.00')
    expect(mount.textContent).toContain('Assessed obligations')
    expect(mount.textContent).toContain('$700.00')
    expect(mount.textContent).toContain('Current outstanding')
  })

  it('lets an Account Manager open Revenue Performance and loads their authorized scope', async () => {
    mockUseAuth.mockReturnValue({
      user: { role: 'Account Manager', full_name: 'Account Manager' },
      can: (...permissions) => permissions.includes('performance.view')
        || permissions.includes('targets.view')
        || permissions.includes('performance.revenue_target.manage'),
    })
    mockApiGet.mockImplementation((endpoint) => Promise.resolve(
      endpoint === '/performance/revenue'
        ? {
            data: {
              data: {
                scope: 'division',
                scope_label: 'Whole department',
                period: { start_date: '2026-12-01', end_date: '2026-12-31', timezone: 'Africa/Monrovia' },
                totals: { approved_target: 1000, verified_collections: 400, achievement_percent: 40, remaining_target: 600 },
                division: { level: 'division', label: 'Whole department', approved_target: 1000, verified_collections: 400 },
                sections: [{ level: 'section', section_id: 1, label: 'Account & Records', approved_target: 1000, verified_collections: 400 }],
              },
            },
          }
        : { data: { data: { data: [] } } },
    ))

    await act(async () => root.render(
      <MemoryRouter initialEntries={['/performance?tab=staff']}>
        <Performance />
      </MemoryRouter>,
    ))

    const revenueTab = Array.from(mount.querySelectorAll('button'))
      .find((button) => button.textContent.trim() === 'Revenue Performance')
    expect(revenueTab).toBeTruthy()
    await act(async () => revenueTab.click())
    await act(async () => new Promise((resolve) => setTimeout(resolve, 0)))

    expect(mockApiGet).toHaveBeenCalledWith('/performance/revenue', { params: {} })
    expect(mount.textContent).toContain('Account & Records')
    expect(mount.textContent).toContain('$400.00')
  })

  it('shows the Payment Register with filtered summary figures to an Account Manager', async () => {
    mockUseAuth.mockReturnValue({
      user: { role: 'Account Manager', full_name: 'Account Manager' },
      can: (...permissions) => permissions.includes('performance.view')
        || permissions.includes('targets.view'),
    })
    mockApiGet.mockImplementation((endpoint) => Promise.resolve(
      endpoint === '/performance/revenue/payment-register'
        ? {
            data: {
              data: {
                rows: {
                  data: [{
                    id: 1,
                    receipt_number: 'RCPT-350',
                    source_reference: 'PAYREF-1',
                    tin: 'TIN-A',
                    property_id: 'PROP-A',
                    document_number: 'DOC-A',
                    taxpayer_name: 'Register Taxpayer',
                    property_address: 'Register Address',
                    tax_period: '2025',
                    amount_claimed: 460,
                    verified_payment_amount: 350,
                    payment_status: 'Partially Paid',
                    verification_status: 'Confirmed',
                    submitted_by: 'Enforcement Officer',
                    verified_by: 'Account Manager',
                    date_submitted: '2026-12-10 09:00:00',
                    date_verified: '2026-12-11 15:22:30',
                    bill_outstanding_balance: 450.64,
                    bill_id: 7,
                  }],
                  total: 1,
                  current_page: 1,
                  last_page: 1,
                  per_page: 25,
                },
                summary: {
                  total_claims: 0,
                  pending_claims: 0,
                  confirmed_claims: 0,
                  rejected_claims: 0,
                  total_amount_claimed: 0,
                  total_verified_payments: 0,
                },
                filters: {
                  staff: [{ id: 3, full_name: 'Enforcement Officer' }],
                  statuses: ['Pending', 'Confirmed', 'Rejected'],
                },
              },
            },
          }
        : { data: { data: { data: [] } } },
    ))

    await act(async () => root.render(
      <MemoryRouter initialEntries={['/performance?tab=payment-register']}>
        <Performance />
      </MemoryRouter>,
    ))
    await act(async () => new Promise((resolve) => setTimeout(resolve, 0)))

    expect(mockApiGet).toHaveBeenCalledWith('/performance/revenue/payment-register', {
      params: { page: 1, per_page: 25 },
    })
    expect(mount.textContent).toContain('Total Payment Claims')
    expect(mount.textContent).toContain('Total Verified Payments')
    expect(mount.querySelectorAll('thead th')).toHaveLength(17)
    expect(mount.textContent).toContain('$460.00')
    expect(mount.textContent).toContain('$350.00')
    expect(mount.textContent).toContain('Open bill')
  })

  it.each([
    'Assistant Commissioner',
    'Account Supervisor',
    'Account & Records Officer',
    'Enforcement Manager',
    'Enforcement Supervisor',
    'Enforcement Officer',
    'M&E Officer',
    'Valuation Manager',
    'Valuation Supervisor',
    'Valuation Officer',
  ])('hides Revenue Performance from %s even when they have performance.view', async (role) => {
    mockUseAuth.mockReturnValue({
      user: { role, full_name: role },
      can: (...permissions) => permissions.includes('targets.view')
        || permissions.includes('performance.view'),
    })
    mockApiGet.mockResolvedValue({ data: { data: [] } })

    await act(async () => root.render(
      <MemoryRouter initialEntries={['/performance?tab=revenue']}>
        <Performance />
      </MemoryRouter>,
    ))

    expect(mount.textContent).not.toContain('Revenue Performance')
    expect(mount.textContent).not.toContain('Payment Register')
    expect(mockApiGet).not.toHaveBeenCalledWith('/performance/revenue', expect.anything())
    expect(mockApiGet).not.toHaveBeenCalledWith('/performance/revenue/payment-register', expect.anything())
  })
})

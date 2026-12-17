// @vitest-environment jsdom

import React, { act } from 'react'
import { createRoot } from 'react-dom/client'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import Performance from '../pages/Performance'

const { mockUseAuth, mockApiGet, mockApiPost, mockApiPut } = vi.hoisted(() => ({
  mockUseAuth: vi.fn(),
  mockApiGet: vi.fn(),
  mockApiPost: vi.fn(),
  mockApiPut: vi.fn(),
}))

vi.mock('../api', () => ({
  default: { get: mockApiGet, post: mockApiPost, put: mockApiPut },
  unwrap: (response) => response.data,
  errMsg: (error, fallback = 'Something went wrong.') =>
    error?.response?.data?.message || error?.message || fallback,
}))

vi.mock('../auth', () => ({ useAuth: mockUseAuth }))

// Unrelated dashboard panes are not part of this behaviour.
vi.mock('../components/ManagementPerformance', () => ({ default: () => <div>Management performance test</div> }))
vi.mock('../components/PerformanceTargets', () => ({ default: () => <div>Personal performance test</div> }))

const USERS = [{ id: 7, full_name: 'Amina Staff', email: 'amina@example.test' }]
const SECTIONS = [{
  id: 3,
  name: 'Account & Record',
  code: 'ACCT',
  supported_metrics: ['bills_logged', 'bills_processed', 'payment_verifications', 'records_amended', 'data_quality_completed', 'collections_amount'],
}]

const sectionData = (targets = []) => ({ data: { data: { sections: SECTIONS, targets, division_rollup: [] } } })
const staffData = (rows = []) => ({ data: { data: { data: rows, total: rows.length } } })

const staffRow = (overrides = {}) => ({
  id: 1,
  staff: 'Amina Staff',
  section: 'Account & Record',
  frequency: 'Monthly',
  metric: 'bills_logged',
  period: '2026',
  start_date: '2026-01-01',
  end_date: '2026-12-31',
  target_value: 100,
  achieved_value: 40,
  achievement_pct: 40,
  status: 'Draft',
  ...overrides,
})

const sectionTarget = (overrides = {}) => ({
  id: 5,
  section: 'Account & Record',
  section_id: 3,
  metric: 'bills_logged',
  target_value: 100,
  measurement_unit: 'bills',
  start_date: '2026-01-01',
  end_date: '2026-12-31',
  status: 'Approved',
  achieved_value: 80,
  achievement_pct: 80,
  variance: -20,
  remaining_target: 20,
  ...overrides,
})

let root
let mount

beforeEach(() => {
  globalThis.IS_REACT_ACT_ENVIRONMENT = true
  mount = document.createElement('div')
  document.body.append(mount)
  root = createRoot(mount)
  mockUseAuth.mockReturnValue({
    user: { id: 1, role: 'Account Manager' },
    can: () => true,
  })

  mockApiGet.mockImplementation((url) => {
    if (url === '/targets') return Promise.resolve(staffData())
    if (url === '/users') return Promise.resolve({ data: { data: { data: USERS } } })
    if (url === '/performance/sections') return Promise.resolve(sectionData())
    return Promise.resolve({ data: { data: {} } })
  })
})

afterEach(async () => {
  await act(async () => root?.unmount())
  document.body.replaceChildren()
  mockUseAuth.mockReset()
  mockApiGet.mockReset()
  mockApiPost.mockReset()
  mockApiPut.mockReset()
})

const flush = () => act(async () => { await new Promise((resolve) => setTimeout(resolve, 0)) })

const renderPerformance = async () => {
  await act(async () => {
    root.render(
      <MemoryRouter initialEntries={['/performance?tab=staff']}>
        <Performance />
      </MemoryRouter>,
    )
  })
  await flush()
}

const clickButton = async (label) => {
  const button = Array.from(mount.querySelectorAll('button')).find((item) => item.textContent.includes(label))
  if (!button) {
    throw new Error(`Could not find button: ${label}. Available: ${Array.from(mount.querySelectorAll('button')).map((item) => item.textContent.trim()).join(' | ')}`)
  }
  await act(async () => button.click())
  await flush()
}

const tab = (label) => Array.from(mount.querySelectorAll('[role="tab"]')).find((item) => item.textContent.includes(label))

const switchToSectionView = async () => {
  const sectionTab = tab('Section Targets')
  if (!sectionTab) throw new Error('Section Targets view is not available.')
  await act(async () => sectionTab.click())
  await flush()
}

const dialogs = () => mount.querySelectorAll('[role="dialog"][aria-label="Set Performance Target"]')
const dialog = () => dialogs()[0] || null
const radio = (value) => dialog().querySelector(`input[name="target-type"][value="${value}"]`)
const newTargetButtons = () => Array.from(mount.querySelectorAll('button')).filter((item) => item.textContent.includes('+ New target'))
const targetsHeading = () => Array.from(mount.querySelectorAll('h2')).filter((heading) => heading.textContent.trim() === 'Performance Targets')

const setInputValue = async (input, value) => {
  const setValue = Object.getOwnPropertyDescriptor(window.HTMLInputElement.prototype, 'value').set
  await act(async () => {
    setValue.call(input, value)
    input.dispatchEvent(new Event('input', { bubbles: true }))
  })
}

const setSelectValue = async (select, value) => {
  await act(async () => {
    select.value = value
    select.dispatchEvent(new Event('change', { bubbles: true }))
  })
}

const submitDialog = async () => {
  const form = dialog()
  await act(async () => {
    form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await new Promise((resolve) => setTimeout(resolve, 0))
  })
}

describe('Performance page target management', () => {
  it('renders one Performance Targets section with Staff and Section views', async () => {
    await renderPerformance()

    expect(targetsHeading()).toHaveLength(1)
    expect(tab('Staff Targets')).toBeTruthy()
    expect(tab('Section Targets')).toBeTruthy()
    expect(tab('Staff Targets').getAttribute('aria-selected')).toBe('true')

    expect(mount.textContent).toContain('No targets found.')
    expect(mount.textContent).toContain('Status')
    expect(mount.textContent).not.toContain('All authorized sections')
    expect(mockApiGet.mock.calls.some(([url]) => url === '/performance/sections')).toBe(false)

    await switchToSectionView()

    expect(targetsHeading()).toHaveLength(1)
    expect(mount.textContent).not.toContain('No targets found.')
    expect(mount.textContent).toContain('All authorized sections')
    expect(mockApiGet.mock.calls.some(([url]) => url === '/performance/sections')).toBe(true)
  })

  it('opens the shared dialog in staff mode and never duplicates it across views', async () => {
    await renderPerformance()

    expect(newTargetButtons()).toHaveLength(1)
    await clickButton('+ New target')

    expect(dialogs()).toHaveLength(1)
    expect(radio('staff').checked).toBe(true)
    expect(dialog().querySelector('select[name="user_id"]')).not.toBeNull()

    const openDialog = dialog()
    await act(async () => tab('Section Targets').click())
    await flush()

    expect(dialogs()).toHaveLength(1)
    expect(dialog()).toBe(openDialog)

    await clickButton('Cancel')
    expect(dialogs()).toHaveLength(0)

    await clickButton('+ New target')
    expect(dialogs()).toHaveLength(1)
    expect(radio('section').checked).toBe(true)
    expect(dialog().querySelector('select[name="section_id"]')).not.toBeNull()
    expect(dialog().querySelector('select[name="user_id"]')).toBeNull()
  })

  it('opens the shared dialog in section mode from the Section Targets view', async () => {
    await renderPerformance()
    await switchToSectionView()

    expect(newTargetButtons()).toHaveLength(1)
    await clickButton('+ New target')

    expect(dialogs()).toHaveLength(1)
    expect(radio('section').checked).toBe(true)
    expect(dialog().querySelector('select[name="user_id"]')).toBeNull()
  })

  it('reuses the same dialog for a section draft with values populated and the type locked', async () => {
    const draft = sectionTarget({ status: 'Draft', achievement_percent: null, achieved_value: null, variance: null, remaining_target: null })
    mockApiGet.mockImplementation((url) => {
      if (url === '/targets') return Promise.resolve(staffData())
      if (url === '/users') return Promise.resolve({ data: { data: { data: USERS } } })
      if (url === '/performance/sections') return Promise.resolve(sectionData([draft]))
      return Promise.resolve({ data: { data: {} } })
    })
    await renderPerformance()
    await switchToSectionView()

    await clickButton('Edit draft')

    expect(dialogs()).toHaveLength(1)
    expect(radio('section').checked).toBe(true)
    expect(radio('staff').disabled).toBe(true)
    expect(radio('section').disabled).toBe(true)
    expect(dialog().querySelector('select[name="section_id"]').value).toBe('3')
    expect(dialog().querySelector('input[name="target_value"]').value).toBe('100')
    expect(dialog().querySelector('input[name="measurement_unit"]').value).toBe('bills')
  })

  it('keeps staff and section filters and requests independent', async () => {
    await renderPerformance()

    const staffStatus = Array.from(mount.querySelectorAll('select')).find((select) =>
      Array.from(select.options).some((option) => option.textContent === 'Draft'))
    await setSelectValue(staffStatus, 'Draft')
    await flush()

    expect(mockApiGet.mock.calls.some(([url, options]) =>
      url === '/targets' && options?.params?.status === 'Draft')).toBe(true)

    await switchToSectionView()

    const sectionSelect = Array.from(mount.querySelectorAll('select')).find((select) =>
      Array.from(select.options).some((option) => option.textContent === 'All authorized sections'))
    await setSelectValue(sectionSelect, '3')
    await flush()

    expect(mockApiGet.mock.calls.some(([url, options]) =>
      url === '/performance/sections' && options?.params?.section_id === '3')).toBe(true)
    expect(mockApiGet.mock.calls.some(([url, options]) =>
      url === '/targets' && options?.params?.section_id === '3')).toBe(false)
  })

  it('keeps staff refresh and approval actions working', async () => {
    mockApiGet.mockImplementation((url) => {
      if (url === '/targets') return Promise.resolve(staffData([staffRow()]))
      if (url === '/users') return Promise.resolve({ data: { data: { data: USERS } } })
      if (url === '/performance/sections') return Promise.resolve(sectionData())
      return Promise.resolve({ data: { data: {} } })
    })
    mockApiPost.mockResolvedValue({ data: { data: { refreshed: 2 } } })
    await renderPerformance()

    await clickButton('Approve')
    expect(mockApiPost).toHaveBeenCalledWith('/targets/1/approve')

    await clickButton('🔄 Refresh achieved values')
    expect(mockApiPost).toHaveBeenCalledWith('/targets/refresh')
  })

  it('keeps section approval and archive actions working', async () => {
    mockApiGet.mockImplementation((url) => {
      if (url === '/targets') return Promise.resolve(staffData())
      if (url === '/users') return Promise.resolve({ data: { data: { data: USERS } } })
      if (url === '/performance/sections') return Promise.resolve(sectionData([sectionTarget()]))
      return Promise.resolve({ data: { data: {} } })
    })
    mockApiPost.mockResolvedValue({ data: { data: {} } })
    await renderPerformance()
    await switchToSectionView()

    await clickButton('Archive target')
    expect(mockApiPost).toHaveBeenCalledWith('/performance/section-targets/5/archive')

    const sectionsCallsBefore = mockApiGet.mock.calls.filter(([url]) => url === '/performance/sections').length
    await clickButton('Refresh')
    const sectionsCallsAfter = mockApiGet.mock.calls.filter(([url]) => url === '/performance/sections').length
    expect(sectionsCallsAfter).toBeGreaterThan(sectionsCallsBefore)
  })

  it('saves through the shared dialog and refreshes the active view', async () => {
    mockApiPost.mockResolvedValue({ data: { data: { id: 12 } } })
    await renderPerformance()

    const targetsCallsBefore = mockApiGet.mock.calls.filter(([url]) => url === '/targets').length
    await clickButton('+ New target')

    await setSelectValue(dialog().querySelector('select[name="user_id"]'), '7')
    await setSelectValue(dialog().querySelector('select[name="metric"]'), 'bills_logged')
    await setInputValue(dialog().querySelector('input[name="target_value"]'), '40')
    await submitDialog()
    await flush()

    expect(mockApiPost).toHaveBeenCalledWith('/targets', expect.objectContaining({
      user_id: 7,
      metric: 'bills_logged',
      target_value: 40,
    }))
    expect(dialogs()).toHaveLength(0)
    expect(mount.textContent).toContain('Target created and pending approval.')
    const targetsCallsAfter = mockApiGet.mock.calls.filter(([url]) => url === '/targets').length
    expect(targetsCallsAfter).toBeGreaterThan(targetsCallsBefore)
  })

  it('keeps aggregated Management Performance separate from the target section', async () => {
    await renderPerformance()

    expect(mount.textContent).toContain('Management performance test')
    expect(mount.textContent).not.toContain('Personal performance test')
    expect(targetsHeading()).toHaveLength(1)
    expect(targetsHeading()[0].closest('section').textContent).not.toContain('Management performance test')
  })

  it('hides the Section Targets view for roles without section-target management', async () => {
    mockUseAuth.mockReturnValue({ user: { id: 1, role: 'Account Supervisor' }, can: () => true })
    await renderPerformance()

    expect(targetsHeading()).toHaveLength(1)
    expect(tab('Staff Targets')).toBeUndefined()
    expect(mount.textContent).toContain('Staff performance indicators')
    expect(mount.textContent).not.toContain('Approved section targets are compared')
    expect(mount.textContent).not.toContain('All authorized sections')
  })

  it('hides target creation without targets.create and staff view without targets.view', async () => {
    mockUseAuth.mockReturnValue({
      user: { id: 1, role: 'Account Manager' },
      can: (...permissions) => ['performance.view', 'targets.view'].some((permission) => permissions.includes(permission)),
    })
    await renderPerformance()
    expect(newTargetButtons()).toHaveLength(0)

    await act(async () => root.unmount())
    mount.replaceChildren()
    document.body.replaceChildren()
    mount = document.createElement('div')
    document.body.append(mount)
    root = createRoot(mount)

    mockUseAuth.mockReturnValue({
      user: { id: 1, role: 'Account Manager' },
      can: (...permissions) => permissions.includes('performance.view'),
    })
    await act(async () => {
      root.render(
        <MemoryRouter initialEntries={['/performance?tab=staff']}>
          <Performance />
        </MemoryRouter>,
      )
    })
    await flush()

    expect(targetsHeading()).toHaveLength(1)
    expect(tab('Staff Targets')).toBeUndefined()
    expect(tab('Section Targets')).toBeUndefined()
    expect(mount.textContent).not.toContain('Staff performance indicators')
    expect(mount.textContent).toContain('Approved section targets are compared')
    expect(newTargetButtons()).toHaveLength(0)
  })
})

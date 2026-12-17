// @vitest-environment jsdom

import React, { act } from 'react'
import { createRoot } from 'react-dom/client'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import SetPerformanceTargetDialog from './SetPerformanceTargetDialog'
import { TARGET_METRICS } from '../lib/constants'

const { mockApiGet, mockApiPost, mockApiPut } = vi.hoisted(() => ({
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

const USERS = [
  { id: 7, full_name: 'Amina Staff', email: 'amina@example.test' },
  { id: 8, full_name: 'Bashir Staff', email: 'bashir@example.test' },
]

const ACCT_METRICS = ['bills_logged', 'bills_processed', 'payment_verifications', 'records_amended', 'data_quality_completed', 'collections_amount']
const ENF_METRICS = ['bills_delivered', 'visits', 'payment_followups', 'reminder_notices', 'hour_72_demands', 'enforcement_cases', 'completed_tasks']
const VAL_METRICS = ['valuations', 'reassessments', 'approved_valuations']

const SECTIONS = [
  { id: 3, name: 'Account & Record', code: 'ACCT', supported_metrics: ACCT_METRICS },
  { id: 4, name: 'Enforcement', code: 'ENF', supported_metrics: ENF_METRICS },
  { id: 5, name: 'Valuation', code: 'VAL', supported_metrics: VAL_METRICS },
]

let root
let mount

beforeEach(() => {
  globalThis.IS_REACT_ACT_ENVIRONMENT = true
  mount = document.createElement('div')
  document.body.append(mount)
  root = createRoot(mount)

  mockApiGet.mockImplementation((url) => {
    if (url === '/users') return Promise.resolve({ data: { data: { data: USERS } } })
    if (url === '/performance/sections') return Promise.resolve({ data: { data: { sections: SECTIONS } } })
    return Promise.resolve({ data: { data: {} } })
  })
})

afterEach(async () => {
  await act(async () => root?.unmount())
  document.body.replaceChildren()
  mockApiGet.mockReset()
  mockApiPost.mockReset()
  mockApiPut.mockReset()
})

const flush = () => act(async () => { await new Promise((resolve) => setTimeout(resolve, 0)) })

const render = async (props = {}) => {
  await act(async () => {
    root.render(<SetPerformanceTargetDialog onClose={() => {}} {...props} />)
  })
  await flush()
}

const radio = (value) => mount.querySelector(`input[name="target-type"][value="${value}"]`)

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

const submit = async () => {
  const form = mount.querySelector('form[role="dialog"]')
  await act(async () => {
    form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await new Promise((resolve) => setTimeout(resolve, 0))
  })
}

const fillSectionTarget = async () => {
  await setSelectValue(mount.querySelector('select[name="section_id"]'), '3')
  await setSelectValue(mount.querySelector('select[name="metric"]'), 'bills_logged')
  await setInputValue(mount.querySelector('input[name="target_value"]'), '100')
  await setInputValue(mount.querySelector('input[name="measurement_unit"]'), 'bills')
  await setInputValue(mount.querySelector('input[name="start_date"]'), '2026-01-01')
  await setInputValue(mount.querySelector('input[name="end_date"]'), '2026-03-31')
}

const metricOptions = () => Array.from(mount.querySelectorAll('select[name="metric"] option'))
  .filter((option) => option.value)
  .map((option) => ({ value: option.value, label: option.textContent }))

const sharedMetricOptions = () => Object.values(TARGET_METRICS)
  .flatMap((items) => items.map((metric) => ({ value: metric.value, label: metric.label })))

describe('SetPerformanceTargetDialog', () => {
  it('opens on Individual Staff Target by default and shows the staff fields', async () => {
    await render({ initialType: 'staff', allowStaff: true, allowSection: true })

    expect(mount.querySelector('[role="dialog"]')?.getAttribute('aria-label')).toBe('Set Performance Target')
    expect(radio('staff').checked).toBe(true)
    expect(radio('section').checked).toBe(false)
    expect(mount.querySelector('select[name="user_id"]')).not.toBeNull()
    expect(mount.querySelector('select[name="section_id"]')).toBeNull()
  })

  it('populates the Staff Member dropdown from the paginated staff lookup', async () => {
    await render({ initialType: 'staff', allowStaff: true, allowSection: true })

    const calls = mockApiGet.mock.calls.filter(([url]) => url === '/users')
    expect(calls).toHaveLength(1)
    const [, config] = calls[0]
    expect(config.params.per_page).toBeLessThanOrEqual(100)
    expect(config.params.page).toBe(1)

    const options = Array.from(mount.querySelectorAll('select[name="user_id"] option'))
    expect(options.map((option) => option.value)).toEqual(['', '7', '8'])
    expect(options[1].textContent).toContain('Amina Staff')
    expect(options[2].textContent).toContain('Bashir Staff')
    expect(mount.textContent).not.toContain('Could not load the staff lookup.')
  })

  it('loads every staff page without exceeding 100 rows per request', async () => {
    mockApiGet.mockImplementation((url, config) => {
      if (url === '/users') {
        const page = config.params.page
        return Promise.resolve({
          data: {
            data: {
              data: page === 1
                ? [{ id: 7, full_name: 'Amina Staff', email: 'amina@example.test' }]
                : [{ id: 8, full_name: 'Bashir Staff', email: 'bashir@example.test' }],
              current_page: page,
              last_page: 2,
            },
          },
        })
      }
      return Promise.resolve({ data: { data: { sections: SECTIONS } } })
    })

    await render({ initialType: 'staff', allowStaff: true, allowSection: true })
    await flush()

    const calls = mockApiGet.mock.calls
      .filter(([url]) => url === '/users')
      .map(([, config]) => config.params)
    expect(calls.map((params) => params.page)).toEqual([1, 2])
    expect(calls.every((params) => params.per_page <= 100)).toBe(true)

    const staffSelect = mount.querySelector('select[name="user_id"]')
    expect(Array.from(staffSelect.options).map((option) => option.textContent)).toEqual([
      'Select staff…',
      'Amina Staff — amina@example.test',
      'Bashir Staff — bashir@example.test',
    ])
  })

  it('shows a genuine empty staff state instead of a loading failure', async () => {
    mockApiGet.mockImplementation((url) => {
      if (url === '/users') {
        return Promise.resolve({ data: { data: { data: [], current_page: 1, last_page: 1 } } })
      }
      return Promise.resolve({ data: { data: { sections: SECTIONS } } })
    })

    await render({ initialType: 'staff', allowStaff: true, allowSection: true })

    const staffSelect = mount.querySelector('select[name="user_id"]')
    expect(staffSelect.disabled).toBe(false)
    expect(staffSelect.options).toHaveLength(1)
    expect(staffSelect.options[0].textContent).toBe('Select staff…')
    expect(mount.textContent).not.toContain('Loading staff…')
    expect(mount.textContent).not.toContain('Could not load the staff lookup.')
  })

  it('keeps the selected staff member when switching target types and back', async () => {
    await render({ initialType: 'staff', allowStaff: true, allowSection: true })

    await setSelectValue(mount.querySelector('select[name="user_id"]'), '8')
    expect(mount.querySelector('select[name="user_id"]').value).toBe('8')

    await act(async () => radio('section').click())
    await act(async () => radio('staff').click())

    expect(mount.querySelector('select[name="user_id"]').value).toBe('8')
  })

  it('opens on Section Target by default and shows the section fields', async () => {
    await render({ initialType: 'section', allowStaff: true, allowSection: true })

    expect(radio('section').checked).toBe(true)
    expect(radio('staff').checked).toBe(false)
    expect(mount.querySelector('select[name="section_id"]')).not.toBeNull()
    expect(mount.querySelector('select[name="user_id"]')).toBeNull()
  })

  it('switches the visible fields when the target type changes', async () => {
    await render({ initialType: 'staff', allowStaff: true, allowSection: true })

    await act(async () => radio('section').click())
    expect(radio('section').checked).toBe(true)
    expect(mount.querySelector('select[name="section_id"]')).not.toBeNull()
    expect(mount.querySelector('select[name="user_id"]')).toBeNull()

    await act(async () => radio('staff').click())
    expect(radio('staff').checked).toBe(true)
    expect(mount.querySelector('select[name="user_id"]')).not.toBeNull()
    expect(mount.querySelector('select[name="section_id"]')).toBeNull()
  })

  it('keeps the staff and section field values independent when switching types', async () => {
    await render({ initialType: 'staff', allowStaff: true, allowSection: true })

    await setInputValue(mount.querySelector('input[name="section"]'), 'Enforcement')

    await act(async () => radio('section').click())
    expect(mount.querySelector('input[name="section"]')).toBeNull()

    await act(async () => radio('staff').click())
    expect(mount.querySelector('input[name="section"]').value).toBe('Enforcement')
  })

  it('offers the shared staff metrics and only calculable section metrics', async () => {
    await render({ initialType: 'staff', allowStaff: true, allowSection: true })

    expect(sharedMetricOptions()).toHaveLength(24)
    expect(new Set(sharedMetricOptions().map((metric) => metric.value)).size).toBe(24)
    expect(metricOptions()).toEqual(sharedMetricOptions())

    await act(async () => radio('section').click())

    // Populated before a section is chosen: the union of every section's
    // supported metrics, in shared-catalogue order.
    const supported = new Set([...ACCT_METRICS, ...ENF_METRICS, ...VAL_METRICS])
    const expected = sharedMetricOptions().filter((metric) => supported.has(metric.value))
    expect(mount.querySelector('select[name="section_id"]').value).toBe('')
    expect(metricOptions()).toEqual(expected)
    expect(metricOptions().map((metric) => metric.value)).not.toContain('reports_completed')
    expect(metricOptions().map((metric) => metric.value)).not.toContain('valuation_corrections')
    expect(metricOptions().map((metric) => metric.value)).not.toContain('custom')

    await act(async () => radio('staff').click())
    expect(metricOptions()).toEqual(sharedMetricOptions())
  })

  it('filters section metric options to the selected section and clears an unsupported selection', async () => {
    await render({ initialType: 'section', allowStaff: true, allowSection: true })

    const labelsFor = (values) => sharedMetricOptions().filter((metric) => values.includes(metric.value))

    await setSelectValue(mount.querySelector('select[name="section_id"]'), '3')
    expect(metricOptions()).toEqual(labelsFor(ACCT_METRICS))

    await setSelectValue(mount.querySelector('select[name="metric"]'), 'bills_logged')
    expect(mount.querySelector('select[name="metric"]').value).toBe('bills_logged')

    await setSelectValue(mount.querySelector('select[name="section_id"]'), '4')
    expect(metricOptions()).toEqual(labelsFor(ENF_METRICS))
    expect(mount.querySelector('select[name="metric"]').value).toBe('')

    await setSelectValue(mount.querySelector('select[name="metric"]'), 'visits')
    await setSelectValue(mount.querySelector('select[name="section_id"]'), '5')
    expect(metricOptions()).toEqual(labelsFor(VAL_METRICS))
    expect(mount.querySelector('select[name="metric"]').value).toBe('')

    await setSelectValue(mount.querySelector('select[name="metric"]'), 'approved_valuations')
    expect(metricOptions()).toContainEqual({ value: 'approved_valuations', label: 'Valuations approved' })
  })

  it('keeps the selected metric independent per target type', async () => {
    await render({ initialType: 'staff', allowStaff: true, allowSection: true })

    await setSelectValue(mount.querySelector('select[name="metric"]'), 'bills_logged')
    expect(mount.querySelector('select[name="metric"]').value).toBe('bills_logged')

    await act(async () => radio('section').click())
    expect(mount.querySelector('select[name="metric"]').value).toBe('')

    await setSelectValue(mount.querySelector('select[name="metric"]'), 'visits')
    expect(mount.querySelector('select[name="metric"]').value).toBe('visits')

    await act(async () => radio('staff').click())
    expect(mount.querySelector('select[name="metric"]').value).toBe('bills_logged')
  })

  it('submits the selected section metric and leaves the measurement unit manual', async () => {
    mockApiPost.mockResolvedValue({ data: { data: { id: 13 } } })
    await render({ initialType: 'section', allowStaff: true, allowSection: true })

    await setSelectValue(mount.querySelector('select[name="section_id"]'), '3')
    await setSelectValue(mount.querySelector('select[name="metric"]'), 'collections_amount')

    // No metric carries an automatic unit, so the field stays user-entered.
    expect(mount.querySelector('input[name="measurement_unit"]').value).toBe('')

    await setInputValue(mount.querySelector('input[name="measurement_unit"]'), 'USD')
    await setInputValue(mount.querySelector('input[name="target_value"]'), '5000')
    await setInputValue(mount.querySelector('input[name="start_date"]'), '2026-01-01')
    await setInputValue(mount.querySelector('input[name="end_date"]'), '2026-03-31')
    await submit()

    const [url, payload] = mockApiPost.mock.calls[0]
    expect(url).toBe('/performance/section-targets')
    expect(payload).toMatchObject({
      section_id: 3,
      metric: 'collections_amount',
      measurement_unit: 'USD',
    })
  })

  it('retains a section draft metric from the shared list when editing', async () => {
    mockApiPut.mockResolvedValue({ data: { data: { id: 14 } } })
    await render({
      initialType: 'section',
      allowStaff: true,
      allowSection: true,
      editTarget: {
        id: 14,
        section_id: 5,
        metric: 'approved_valuations',
        target_value: 12,
        measurement_unit: 'valuations',
        start_date: '2026-01-01',
        end_date: '2026-03-31',
        frequency: 'Monthly',
      },
    })

    expect(mount.querySelector('select[name="metric"]').value).toBe('approved_valuations')
    expect(metricOptions()).toContainEqual({ value: 'approved_valuations', label: 'Valuations approved' })

    await submit()

    const [url, payload] = mockApiPut.mock.calls[0]
    expect(url).toBe('/performance/section-targets/14')
    expect(payload).toMatchObject({ metric: 'approved_valuations' })
  })

  it('does not require a staff member for a section target and posts to the section endpoint', async () => {
    mockApiPost.mockResolvedValue({ data: { data: { id: 11 } } })
    const saved = vi.fn()
    await render({ initialType: 'section', allowStaff: true, allowSection: true, onSaved: saved })

    expect(mount.querySelector('select[name="user_id"]')).toBeNull()
    await fillSectionTarget()
    await submit()

    expect(mockApiPost).toHaveBeenCalledTimes(1)
    const [url, payload] = mockApiPost.mock.calls[0]
    expect(url).toBe('/performance/section-targets')
    expect(payload).toMatchObject({
      section_id: 3,
      metric: 'bills_logged',
      target_value: 100,
      measurement_unit: 'bills',
      start_date: '2026-01-01',
      end_date: '2026-03-31',
      frequency: 'Monthly',
    })
    expect(payload).not.toHaveProperty('user_id')
    expect(payload).not.toHaveProperty('section')
    expect(saved).toHaveBeenCalledWith('section')
  })

  it('posts an individual staff target to the staff endpoint without section-target fields', async () => {
    mockApiPost.mockResolvedValue({ data: { data: { id: 12 } } })
    const saved = vi.fn()
    await render({ initialType: 'staff', allowStaff: true, allowSection: true, onSaved: saved })

    await setSelectValue(mount.querySelector('select[name="user_id"]'), '7')
    await setSelectValue(mount.querySelector('select[name="metric"]'), 'bills_logged')
    await setInputValue(mount.querySelector('input[name="target_value"]'), '40')
    await submit()

    expect(mockApiPost).toHaveBeenCalledTimes(1)
    const [url, payload] = mockApiPost.mock.calls[0]
    expect(url).toBe('/targets')
    expect(payload).toMatchObject({
      user_id: 7,
      metric: 'bills_logged',
      target_value: 40,
      frequency: 'Monthly',
    })
    expect(payload).not.toHaveProperty('section_id')
    expect(saved).toHaveBeenCalledWith('staff')
  })

  it('prevents selecting an unauthorized target type', async () => {
    await render({ initialType: 'staff', allowStaff: true, allowSection: false })

    expect(radio('section').disabled).toBe(true)
    await act(async () => radio('section').click())

    expect(radio('staff').checked).toBe(true)
    expect(radio('section').checked).toBe(false)
    expect(mount.querySelector('select[name="user_id"]')).not.toBeNull()
    expect(mount.querySelector('select[name="section_id"]')).toBeNull()
    expect(mockApiGet).not.toHaveBeenCalledWith('/performance/sections')
  })

  it('falls back to an authorized type when the requested type is unavailable', async () => {
    await render({ initialType: 'section', allowStaff: true, allowSection: false })

    expect(radio('staff').checked).toBe(true)
    expect(mount.querySelector('select[name="user_id"]')).not.toBeNull()
  })

  it('does not load the staff lookup when staff targets are unauthorized', async () => {
    await render({ initialType: 'section', allowStaff: false, allowSection: true })

    expect(radio('staff').disabled).toBe(true)
    expect(mockApiGet).not.toHaveBeenCalledWith('/users', expect.anything())
  })

  it('locks the type and section while editing an existing draft and updates via PUT', async () => {
    mockApiPut.mockResolvedValue({ data: { data: { id: 9 } } })
    const saved = vi.fn()
    await render({
      initialType: 'section',
      allowStaff: true,
      allowSection: true,
      editTarget: {
        id: 9,
        section_id: 3,
        metric: 'bills_logged',
        target_value: 50,
        measurement_unit: 'bills',
        start_date: '2026-01-01',
        end_date: '2026-03-31',
        frequency: 'Monthly',
        period: '2026',
      },
      onSaved: saved,
    })

    expect(radio('section').checked).toBe(true)
    expect(radio('staff').disabled).toBe(true)
    expect(radio('section').disabled).toBe(true)
    expect(mount.querySelector('select[name="section_id"]').disabled).toBe(true)

    await submit()

    expect(mockApiPut).toHaveBeenCalledTimes(1)
    expect(mockApiPost).not.toHaveBeenCalled()
    const [url, payload] = mockApiPut.mock.calls[0]
    expect(url).toBe('/performance/section-targets/9')
    expect(payload).toMatchObject({
      metric: 'bills_logged',
      target_value: 50,
      measurement_unit: 'bills',
      start_date: '2026-01-01',
      end_date: '2026-03-31',
      frequency: 'Monthly',
      period: '2026',
    })
    expect(payload).not.toHaveProperty('section_id')
    expect(saved).toHaveBeenCalledWith('section')
  })

  it('displays a submission failure without closing the dialog', async () => {
    mockApiPost.mockRejectedValueOnce({ response: { data: { message: 'Section target overlaps an existing period.' } } })
    const saved = vi.fn()
    await render({ initialType: 'section', allowStaff: true, allowSection: true, onSaved: saved })

    await fillSectionTarget()
    await submit()

    expect(mount.textContent).toContain('Section target overlaps an existing period.')
    expect(mount.querySelector('[role="dialog"]')).not.toBeNull()
    expect(saved).not.toHaveBeenCalled()
  })

  it('displays a staff lookup failure and retries the lookup', async () => {
    mockApiGet.mockImplementation((url) => {
      if (url === '/users') return Promise.reject(new Error('Staff lookup unavailable.'))
      if (url === '/performance/sections') return Promise.resolve({ data: { data: { sections: SECTIONS } } })
      return Promise.resolve({ data: { data: {} } })
    })

    await render({ initialType: 'staff', allowStaff: true, allowSection: false })
    expect(mount.textContent).toContain('Staff lookup unavailable.')

    mockApiGet.mockImplementation((url) => {
      if (url === '/users') return Promise.resolve({ data: { data: { data: USERS } } })
      return Promise.resolve({ data: { data: {} } })
    })
    const retry = Array.from(mount.querySelectorAll('button')).find((button) => button.textContent.includes('Retry'))
    expect(retry).toBeTruthy()
    await act(async () => retry.click())
    await flush()

    const staffSelect = mount.querySelector('select[name="user_id"]')
    expect(Array.from(staffSelect.options).some((option) => option.textContent.includes('Amina Staff'))).toBe(true)
    expect(mount.textContent).not.toContain('Staff lookup unavailable.')
  })
})

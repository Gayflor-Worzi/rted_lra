// @vitest-environment jsdom

import React, { act } from 'react'
import { createRoot } from 'react-dom/client'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { MemoryRouter } from 'react-router-dom'
import BillDrawer from './BillDrawer'

const { mockApiGet } = vi.hoisted(() => ({ mockApiGet: vi.fn() }))

vi.mock('../auth', () => ({
  useAuth: () => ({
    user: { id: 8, role: 'Enforcement Officer' },
    can: (...permissions) => permissions.includes('enforcement.record_visit'),
  }),
}))

vi.mock('../api', () => ({
  default: { get: mockApiGet },
  unwrap: (response) => response.data,
  errMsg: (error, fallback = 'Request failed') => error?.response?.data?.message || error?.message || fallback,
}))

vi.mock('./TaskUi', async () => {
  const { createElement } = await import('react')
  return {
    TaskLadder: () => null,
    TaskNextAction: ({ task, onRecordActivity }) => createElement(
      'button',
      { onClick: () => onRecordActivity(task) },
      'Record Enforcement Activity',
    ),
    RecordEnforcementActivityModal: () => createElement('div', null, 'Unified record activity form'),
    SubmitReceiptModal: () => null,
    engagementOutcomeTone: () => 'slate',
    fmtWhen: () => '',
  }
})

vi.mock('./PropertyDetail', () => ({ default: () => null }))

let root
let mount

const bill = (id, taxpayerName = `Taxpayer ${id}`) => ({
  id,
  document_number: `BILL-${id}`,
  taxpayer_name: taxpayerName,
  property_address: `Address ${id}`,
  tasks: [],
  payments: [],
  verifications: [],
})

const task = (id, billId, taxpayerName) => ({
  id,
  reference_type: 'property_bill',
  reference_id: billId,
  task_type: 'Bill Delivery',
  status: 'Assigned',
  assigned_to: 'Officer',
  bill: bill(billId, taxpayerName),
  payments: [],
  verifications: [],
  engagements: [],
  next_action: { kind: 'manual', verb: 'Record activity' },
  timeline: [],
  deadline: {},
})

const forbidden = () => Object.assign(new Error('Forbidden'), {
  response: { status: 403, data: { message: 'Task outside your data scope.' } },
})

const response = (data) => ({ data: { data } })

async function flush() {
  await act(async () => new Promise((resolve) => setTimeout(resolve, 0)))
}

beforeEach(() => {
  globalThis.IS_REACT_ACT_ENVIRONMENT = true
  mockApiGet.mockImplementation((path) => {
    if (path.startsWith('/property-bills/')) return Promise.reject(forbidden())
    if (path === '/evidence/photos') return Promise.resolve(response([]))
    return Promise.reject(new Error(`Unexpected request: ${path}`))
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

function renderDrawer(taskId = 44, billId = 9) {
  return root.render(
    <MemoryRouter>
      <BillDrawer taskId={taskId} billId={billId} onClose={vi.fn()} />
    </MemoryRouter>,
  )
}

describe('BillDrawer task-scoped property-bill loading', () => {
  it('loads the authorized task bill snapshot for an officer and keeps unified activity available', async () => {
    mockApiGet.mockImplementation((path) => {
      if (path.startsWith('/property-bills/')) return Promise.reject(forbidden())
      if (path === '/tasks/44') return Promise.resolve(response(task(44, 9, 'Assigned Taxpayer')))
      if (path === '/evidence/photos') return Promise.resolve(response([]))
      return Promise.reject(new Error(`Unexpected request: ${path}`))
    })

    await act(async () => renderDrawer())
    await flush()

    expect(mount.textContent).toContain('Assigned Taxpayer')
    const activityButton = [...mount.querySelectorAll('button')]
      .find((button) => button.textContent.includes('Record Enforcement Activity'))
    expect(activityButton).toBeTruthy()
    await act(async () => activityButton.click())
    expect(mount.textContent).toContain('Unified record activity form')
  })

  it('shows a retryable error when the task response has no bill details', async () => {
    mockApiGet.mockImplementation((path) => {
      if (path.startsWith('/property-bills/')) return Promise.reject(forbidden())
      if (path === '/tasks/44') return Promise.resolve(response({ ...task(44, 9, 'Unavailable'), bill: null }))
      return Promise.resolve(response([]))
    })

    await act(async () => renderDrawer())
    await flush()

    expect(mount.querySelector('[role="alert"]')?.textContent).toContain('property-bill details were not returned')
    expect([...mount.querySelectorAll('button')].some((button) => button.textContent === 'Retry')).toBe(true)
    expect(mount.textContent).not.toContain('Loading bill')
    expect(mount.textContent).not.toContain('Unavailable')
  })

  it('does not expose bill data or close the drawer when task authorization fails', async () => {
    const onClose = vi.fn()
    mockApiGet.mockImplementation((path) => {
      if (path.startsWith('/property-bills/')) return Promise.reject(forbidden())
      if (path === '/tasks/44') return Promise.reject(forbidden())
      return Promise.resolve(response([]))
    })

    await act(async () => root.render(
      <MemoryRouter><BillDrawer taskId={44} billId={9} onClose={onClose} /></MemoryRouter>,
    ))
    await flush()

    expect(mount.querySelector('[role="alert"]')?.textContent).toBe('Task outside your data scope.')
    expect(mount.textContent).not.toContain('BILL-9')
    expect(onClose).not.toHaveBeenCalled()
  })

  it('clears loading after a failed request and retries successfully', async () => {
    let taskRequests = 0
    mockApiGet.mockImplementation((path) => {
      if (path.startsWith('/property-bills/')) return Promise.reject(forbidden())
      if (path === '/tasks/44') {
        taskRequests += 1
        return taskRequests === 1
          ? Promise.reject(new Error('Temporary service error'))
          : Promise.resolve(response(task(44, 9, 'Recovered Taxpayer')))
      }
      if (path === '/evidence/photos') return Promise.resolve(response([]))
      return Promise.reject(new Error(`Unexpected request: ${path}`))
    })

    await act(async () => renderDrawer())
    await flush()
    expect(mount.querySelector('[role="alert"]')?.textContent).toBe('Temporary service error')
    expect(mount.textContent).not.toContain('Loading bill')

    await act(async () => [...mount.querySelectorAll('button')].find((button) => button.textContent === 'Retry').click())
    await flush()
    expect(mount.textContent).toContain('Recovered Taxpayer')
    expect(taskRequests).toBe(2)
  })

  it('ignores a stale response after switching to another task', async () => {
    let resolveOldTask
    mockApiGet.mockImplementation((path) => {
      if (path.startsWith('/property-bills/')) return Promise.reject(forbidden())
      if (path === '/tasks/44') return new Promise((resolve) => { resolveOldTask = resolve })
      if (path === '/tasks/45') return Promise.resolve(response(task(45, 10, 'Current Taxpayer')))
      if (path === '/evidence/photos') return Promise.resolve(response([]))
      return Promise.reject(new Error(`Unexpected request: ${path}`))
    })

    await act(async () => renderDrawer(44, 9))
    await act(async () => root.render(
      <MemoryRouter><BillDrawer taskId={45} billId={10} onClose={vi.fn()} /></MemoryRouter>,
    ))
    await flush()
    expect(mount.textContent).toContain('Current Taxpayer')

    await act(async () => resolveOldTask(response(task(44, 9, 'Stale Taxpayer'))))
    await flush()
    expect(mount.textContent).toContain('Current Taxpayer')
    expect(mount.textContent).not.toContain('Stale Taxpayer')
  })
})

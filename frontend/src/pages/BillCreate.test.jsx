// @vitest-environment jsdom

import React, { act } from 'react'
import { createRoot } from 'react-dom/client'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import BillCreate from './BillCreate'

const { mockUseAuth, mockApiGet, mockApiPost } = vi.hoisted(() => ({
  mockUseAuth: vi.fn(),
  mockApiGet: vi.fn(),
  mockApiPost: vi.fn(),
}))

vi.mock('../auth', () => ({ useAuth: mockUseAuth }))
vi.mock('../api', () => ({
  default: { get: mockApiGet, post: mockApiPost },
  unwrap: (response) => response.data,
  errMsg: (error) => error?.message || 'Request failed',
}))

let root
let mount

beforeEach(() => {
  globalThis.IS_REACT_ACT_ENVIRONMENT = true
  mockUseAuth.mockReturnValue({ user: { role: 'Account & Records Officer' } })
  mockApiGet.mockResolvedValue({
    data: { data: [{ id: 42, full_name: 'Eligible Officer', staff_id: 'ENF-42' }] },
  })
  mockApiPost.mockResolvedValue({
    data: { data: { document_number: 'BILL-42', case_status: 'Assigned' } },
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

describe('bill lodging direct assignment', () => {
  it('lets an Account & Records Officer select an eligible officer and submits the selected ID', async () => {
    await act(async () => {
      root.render(<BillCreate />)
      await new Promise((resolve) => setTimeout(resolve, 0))
    })

    expect(mockApiGet).toHaveBeenCalledWith('/lookup/enforcement-officers', {
      params: { bill_lodging: true },
    })
    expect(mount.textContent).toContain('Direct assignment to officer')
    const select = [...mount.querySelectorAll('select')].find((item) =>
      item.parentElement?.textContent.includes('Direct assignment to officer'))
    expect(select).toBeTruthy()
    expect(select.querySelector('option[value="42"]')?.textContent).toContain('Eligible Officer')

    await act(async () => {
      select.value = '42'
      select.dispatchEvent(new Event('change', { bubbles: true }))
    })
    const form = mount.querySelector('form')
    await act(async () => {
      form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
      await new Promise((resolve) => setTimeout(resolve, 0))
    })

    expect(mockApiPost).toHaveBeenCalledWith('/property-bills', expect.objectContaining({
      assigned_enforcement_officer_id: 42,
    }))
  })

  it('does not expose the initial assignment field to an Enforcement Manager', async () => {
    mockUseAuth.mockReturnValue({ user: { role: 'Enforcement Manager' } })

    await act(async () => root.render(<BillCreate />))

    expect(mount.textContent).not.toContain('Direct assignment to officer')
    expect(mockApiGet).not.toHaveBeenCalled()
  })

  it('keeps the initial assignment field available to a System Administrator', async () => {
    mockUseAuth.mockReturnValue({ user: { role: 'System Administrator' } })

    await act(async () => {
      root.render(<BillCreate />)
      await new Promise((resolve) => setTimeout(resolve, 0))
    })

    expect(mount.textContent).toContain('Direct assignment to officer')
    expect(mockApiGet).toHaveBeenCalledWith('/lookup/enforcement-officers', {
      params: { bill_lodging: true },
    })
  })

  it('distinguishes an officer lookup failure from an empty eligible list', async () => {
    mockApiGet.mockResolvedValueOnce({ data: { data: [] } })
    await act(async () => {
      root.render(<BillCreate />)
      await new Promise((resolve) => setTimeout(resolve, 0))
    })
    expect(mount.textContent).toContain('No eligible Enforcement Officers are currently available.')

    await act(async () => root.unmount())
    root = createRoot(mount)
    mockApiGet.mockRejectedValueOnce(new Error('Lookup unavailable'))
    await act(async () => {
      root.render(<BillCreate />)
      await new Promise((resolve) => setTimeout(resolve, 0))
    })
    expect(mount.textContent).toContain('Lookup unavailable')
    expect(mount.textContent).not.toContain('No eligible Enforcement Officers are currently available.')
  })
})

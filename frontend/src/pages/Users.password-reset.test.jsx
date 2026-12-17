// @vitest-environment jsdom

import React, { act } from 'react'
import { createRoot } from 'react-dom/client'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import Users from './Users'

const { mockUseAuth, mockApiGet, mockApiPost, mockApiPut, mockConfirm } = vi.hoisted(() => ({
  mockUseAuth: vi.fn(),
  mockApiGet: vi.fn(),
  mockApiPost: vi.fn(),
  mockApiPut: vi.fn(),
  mockConfirm: vi.fn(),
}))

vi.mock('../auth', () => ({ useAuth: mockUseAuth }))
vi.mock('../api', () => ({
  default: { get: mockApiGet, post: mockApiPost, put: mockApiPut },
  unwrap: (response) => response.data,
  errMsg: () => 'Request failed',
}))

let root
let mount

const account = {
  id: 21,
  full_name: 'Test Staff',
  email: 'staff@example.test',
  phone: '',
  staff_id: 'STAFF-21',
  section_id: 2,
  role_id: 3,
  supervisor_id: '',
  role: 'Account & Records Officer',
  section: 'Account & Records',
  is_active: true,
}

beforeEach(() => {
  globalThis.IS_REACT_ACT_ENVIRONMENT = true
  mockUseAuth.mockReturnValue({
    user: { role: 'System Administrator' },
    can: (...permissions) => permissions.includes('staff.edit') || permissions.includes('staff.view'),
  })
  mockApiGet.mockImplementation((endpoint) => {
    if (endpoint === '/users') return Promise.resolve({ data: { data: { data: [account], total: 1 } } })
    if (endpoint === '/lookup/supervisors') return Promise.resolve({ data: { data: [] } })
    if (endpoint === '/sections') return Promise.resolve({ data: { data: [{ id: 2, name: 'Account & Records' }] } })
    if (endpoint === '/lookup/roles') return Promise.resolve({ data: { data: [{ id: 3, name: 'Account & Records Officer' }] } })
    return Promise.resolve({ data: { data: [] } })
  })
  mockApiPut.mockResolvedValue({ data: { data: account } })
  mockConfirm.mockReturnValue(true)
  vi.stubGlobal('confirm', mockConfirm)
  mount = document.createElement('div')
  document.body.append(mount)
  root = createRoot(mount)
})

afterEach(async () => {
  await act(async () => root?.unmount())
  document.body.replaceChildren()
  vi.unstubAllGlobals()
  vi.clearAllMocks()
})

async function renderUsers() {
  await act(async () => root.render(<Users />))
  await act(async () => new Promise((resolve) => setTimeout(resolve, 0)))
}

async function clickButton(label) {
  const button = [...mount.querySelectorAll('button')].find((item) => item.textContent.trim() === label)
  expect(button).toBeTruthy()
  await act(async () => {
    button.click()
    await new Promise((resolve) => setTimeout(resolve, 0))
  })
}

describe('System Administrator account password reset', () => {
  it('offers an optional masked Temporary Password field and submits it with account changes', async () => {
    await renderUsers()
    await clickButton('Edit')

    expect(mount.textContent).toContain('Temporary Password')
    expect(mount.textContent).toContain('Optional. Enter a temporary password for this staff member.')
    expect(mount.textContent).not.toContain('Password recovery')
    expect(mount.textContent).not.toContain('Reset to Default Password')
    expect(mount.querySelector('input[placeholder="Enter temporary password"]').type).toBe('password')
    await clickButton('Show password')
    expect(mount.querySelector('input[placeholder="Enter temporary password"]').type).toBe('text')
    await fillInput('Enter temporary password', 'AdminEntered-Temp123!')
    await clickButton('Save changes')

    expect(mockApiPut).toHaveBeenCalledWith('/users/21', expect.objectContaining({
      temporary_password: 'AdminEntered-Temp123!',
    }))
    expect(mount.textContent).toContain('temporary password is assigned and must be changed at next login')
    expect(mount.querySelector('input[placeholder="Enter temporary password"]')).toBeNull()
  })

  it('does not expose the Temporary Password field to Account Manager', async () => {
    mockUseAuth.mockReturnValue({
      user: { role: 'Account Manager' },
      can: (...permissions) => permissions.includes('staff.edit') || permissions.includes('staff.view'),
    })
    await renderUsers()
    await clickButton('Edit')

    expect(mount.textContent).not.toContain('Temporary Password')
  })

  it('restores the roster Force reset action with its own confirmation and success feedback', async () => {
    mockUseAuth.mockReturnValue({
      user: { role: 'Account Manager' },
      can: (...permissions) => permissions.includes('staff.edit') || permissions.includes('staff.view'),
    })
    await renderUsers()

    await clickButton('Force reset')

    expect(mockConfirm).toHaveBeenCalledWith(expect.stringContaining('Force Test Staff to set a new password'))
    expect(mockApiPost).toHaveBeenCalledWith('/users/21/force-password-reset')
    expect(mount.textContent).toContain('Password reset forced for Test Staff.')
  })

  it('shows an error when the roster force-reset request fails', async () => {
    mockApiPost.mockRejectedValueOnce(new Error('request failed'))
    await renderUsers()

    await clickButton('Force reset')

    expect(mount.textContent).toContain('Request failed')
  })

  it('saves ordinary account edits without submitting a password field', async () => {
    await renderUsers()
    await clickButton('Edit')
    await clickButton('Save changes')

    expect(mockApiPut).toHaveBeenCalledWith('/users/21', expect.not.objectContaining({
      password: expect.anything(),
      temporary_password: expect.anything(),
    }))
  })
})

async function fillInput(placeholder, value) {
  const input = mount.querySelector(`input[placeholder="${placeholder}"]`)
  expect(input).toBeTruthy()
  await act(async () => {
    const setter = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set
    setter.call(input, value)
    input.dispatchEvent(new Event('input', { bubbles: true }))
  })
}

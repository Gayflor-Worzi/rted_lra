// @vitest-environment jsdom

import React, { act } from 'react'
import { createRoot } from 'react-dom/client'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import SavedReportControls from './SavedReportControls'

const { mockGet, mockPost, mockDelete } = vi.hoisted(() => ({
  mockGet: vi.fn(),
  mockPost: vi.fn(),
  mockDelete: vi.fn(),
}))

vi.mock('../api', () => ({
  default: { get: mockGet, post: mockPost, delete: mockDelete },
  unwrap: (response) => response.data,
  errMsg: () => 'Request failed',
}))

let root
let mount

beforeEach(() => {
  globalThis.IS_REACT_ACT_ENVIRONMENT = true
  mockGet.mockResolvedValue({
    data: { data: [{ id: 8, name: 'Quarterly view', configuration: { quick: 'quarter' } }] },
  })
  mockPost.mockResolvedValue({
    data: { data: { id: 9, name: 'Saved view', configuration: { quick: 'month' } } },
  })
  mockDelete.mockResolvedValue({ data: { message: 'deleted' } })
  mount = document.createElement('div')
  document.body.append(mount)
  root = createRoot(mount)
})

afterEach(async () => {
  await act(async () => root?.unmount())
  document.body.replaceChildren()
  vi.clearAllMocks()
})

describe('Saved report controls', () => {
  it('loads an owned configuration and restores its saved filter state', async () => {
    const onApply = vi.fn()
    await act(async () => root.render(
      <SavedReportControls
        reportType="register"
        reportKey="bills"
        configuration={{ quick: 'today' }}
        onApply={onApply}
      />,
    ))
    await act(async () => new Promise((resolve) => setTimeout(resolve, 0)))

    const savedSelect = mount.querySelector('select[aria-label="Saved reports"]')
    await act(async () => {
      savedSelect.value = '8'
      savedSelect.dispatchEvent(new Event('change', { bubbles: true }))
    })
    const load = [...mount.querySelectorAll('button')].find((button) => button.textContent === 'Load')
    await act(async () => load.click())
    expect(onApply).toHaveBeenCalledWith({ quick: 'quarter' })
  })

  it('saves the current configuration with the requested report identity', async () => {
    await act(async () => root.render(
      <SavedReportControls
        reportType="analytics"
        reportKey="bills"
        configuration={{ range: 'quarter', groupBy: 'district' }}
        onApply={vi.fn()}
      />,
    ))
    await act(async () => new Promise((resolve) => setTimeout(resolve, 0)))

    const nameInput = mount.querySelector('input[aria-label="Saved report name"]')
    await act(async () => {
      const setValue = Object.getOwnPropertyDescriptor(window.HTMLInputElement.prototype, 'value').set
      setValue.call(nameInput, 'District review')
      nameInput.dispatchEvent(new Event('input', { bubbles: true }))
      nameInput.dispatchEvent(new Event('change', { bubbles: true }))
    })
    const save = [...mount.querySelectorAll('button')].find((button) => button.textContent === 'Save view')
    expect(save.disabled).toBe(false)
    await act(async () => save.click())

    expect(mockPost).toHaveBeenCalledWith('/reports/saved', {
      name: 'District review',
      report_type: 'analytics',
      report_key: 'bills',
      configuration: { range: 'quarter', groupBy: 'district' },
    })
  })
})

// @vitest-environment jsdom

import React, { act } from 'react'
import { createRoot } from 'react-dom/client'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { RecordEnforcementActivityModal } from './TaskUi'

const { mockApiPost } = vi.hoisted(() => ({ mockApiPost: vi.fn() }))

vi.mock('../api', () => ({
  default: { post: mockApiPost },
  unwrap: (response) => response.data,
  errMsg: (error, fallback) => error?.message || fallback,
}))

let root
let mount

beforeEach(() => {
  globalThis.IS_REACT_ACT_ENVIRONMENT = true
  mockApiPost.mockResolvedValue({ data: { data: { id: 21 } } })
  mount = document.createElement('div')
  document.body.append(mount)
  root = createRoot(mount)
})

afterEach(async () => {
  await act(async () => root?.unmount())
  document.body.replaceChildren()
  vi.clearAllMocks()
})

function fieldControl(labelText) {
  const label = [...mount.querySelectorAll('label')].find((item) => item.textContent.includes(labelText))
  return label?.parentElement?.querySelector('input, select, textarea')
}

async function change(control, value) {
  await act(async () => {
    const prototype = control instanceof HTMLSelectElement ? HTMLSelectElement.prototype : HTMLInputElement.prototype
    Object.getOwnPropertyDescriptor(prototype, 'value').set.call(control, value)
    control.dispatchEvent(new Event('change', { bubbles: true }))
    control.dispatchEvent(new Event('input', { bubbles: true }))
  })
}

describe('record enforcement activity modal', () => {
  it('shows one category-driven form and submits delivery through the unified endpoint', async () => {
    const onSaved = vi.fn()
    await act(async () => {
      root.render(
        <RecordEnforcementActivityModal
          task={{ id: 12, task_reference: 'TASK-12', bill: { id: 44, document_number: 'BILL-44' } }}
          onClose={vi.fn()}
          onSaved={onSaved}
        />,
      )
    })

    expect(mount.textContent).toContain('Record Enforcement Activity')
    const category = fieldControl('Activity category')
    expect([...category.options].map((option) => option.value)).toEqual([
      'bill_delivery',
      'physical_visit',
      'telephone_engagement',
      'message_engagement',
      'payment_follow_up',
      'follow_up',
      'note',
    ])

    await change(fieldControl('Delivery outcome'), 'Delivered')
    expect(fieldControl('Recipient name')).not.toBeNull()
    await change(fieldControl('Recipient name'), 'Taxpayer Name')

    await act(async () => {
      mount.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
      await Promise.resolve()
    })

    expect(mockApiPost).toHaveBeenCalledWith(
      '/tasks/12/enforcement-activities',
      expect.objectContaining({
        activity_category: 'bill_delivery',
        delivery_outcome: 'Delivered',
        recipient_name: 'Taxpayer Name',
        local_transaction_id: expect.any(String),
      }),
    )
    expect(onSaved).toHaveBeenCalledTimes(1)
  })

  it('only offers returned authorized notices and submits the selected request reference', async () => {
    mockApiPost.mockResolvedValue({ data: { data: { id: 22 } } })
    await act(async () => {
      root.render(
        <RecordEnforcementActivityModal
          task={{ id: 12, task_reference: 'TASK-12', bill: { id: 44, document_number: 'BILL-44' } }}
          formalActions={[{
            id: 91,
            requested_action: 'issue_thirty_day',
            label: '30-Day Reminder Notice',
            decided_by: 'Authorized Manager',
            initiated_at: '2026-12-01T10:00:00Z',
          }]}
          onClose={vi.fn()}
          onSaved={vi.fn()}
        />,
      )
    })

    const category = fieldControl('Activity category')
    expect([...category.options].map((option) => option.value)).toContain('formal_action_execution:91')
    expect([...category.options].map((option) => option.value)).not.toContain('formal_action_execution:92')
    await change(category, 'formal_action_execution:91')
    await change(fieldControl('Notes / observations'), 'Notice service activity documented.')
    await act(async () => {
      mount.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
      await Promise.resolve()
    })

    expect(mockApiPost).toHaveBeenCalledWith(
      '/tasks/12/enforcement-activities',
      expect.objectContaining({
        activity_category: 'formal_action_execution',
        formal_action_request_id: 91,
        notes: 'Notice service activity documented.',
      }),
    )
  })

  it('requires warning evidence when a taxpayer refuses service', async () => {
    await act(async () => {
      root.render(
        <RecordEnforcementActivityModal
          task={{ id: 12, task_reference: 'TASK-12', bill: { id: 44, document_number: 'BILL-44' } }}
          onClose={vi.fn()}
          onSaved={vi.fn()}
        />,
      )
    })

    await change(fieldControl('Taxpayer response (if provided)'), 'refuse')
    await act(async () => {
      mount.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    })

    expect(mockApiPost).not.toHaveBeenCalled()
    expect(mount.querySelector('[role="alert"]').textContent).toContain('premises photograph')
  })

  it('shows category-specific payment commitment fields', async () => {
    await act(async () => {
      root.render(
        <RecordEnforcementActivityModal
          task={{ id: 12, task_reference: 'TASK-12', bill: { id: 44, document_number: 'BILL-44' } }}
          onClose={vi.fn()}
          onSaved={vi.fn()}
        />,
      )
    })

    await change(fieldControl('Activity category'), 'payment_follow_up')
    expect(fieldControl('Payment discussion outcome')).not.toBeNull()
    expect(fieldControl('Promised payment date')).toBeUndefined()
  })
})

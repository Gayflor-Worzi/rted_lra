// @vitest-environment jsdom

import React, { act } from 'react'
import { createRoot } from 'react-dom/client'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import App from './App'

const { mockUseAuth } = vi.hoisted(() => ({ mockUseAuth: vi.fn() }))

vi.mock('./auth', () => ({ useAuth: mockUseAuth }))
vi.mock('./components/Layout', async () => {
  const { Outlet } = await import('react-router-dom')
  return { default: () => <Outlet /> }
})
vi.mock('./components/IdleGuard', () => ({ default: ({ children }) => children }))
vi.mock('./components/ErrorBoundary', () => ({ default: ({ children }) => children }))
vi.mock('./components/DialogMaximize', () => ({ default: () => null }))
vi.mock('./pages/Drill', () => ({ default: () => <div data-testid="task-drill">Task drill</div> }))

let root
let mount

beforeEach(() => {
  globalThis.IS_REACT_ACT_ENVIRONMENT = true
  mockUseAuth.mockReturnValue({
    user: { role: 'Account Manager', must_reset_password: false },
    loading: false,
    can: (...permissions) => permissions.includes('tasks.view_section'),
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

describe('task drill route access', () => {
  it('renders direct task drill navigation for a section-scoped task viewer', async () => {
    await act(async () => {
      root.render(
        <MemoryRouter initialEntries={['/drill/tasks']}>
          <App />
        </MemoryRouter>,
      )
      await new Promise((resolve) => setTimeout(resolve, 0))
    })

    expect(mount.querySelector('[data-testid="task-drill"]')).not.toBeNull()
    expect(mount.textContent).not.toContain('Access Restricted')
  })
})

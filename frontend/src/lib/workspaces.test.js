import { describe, expect, it } from 'vitest'
import {
  canEnterEnforcementWorkspace,
  canViewStaffRoster,
  isEnforcementOperator,
  isEnforcementTeamLead,
  isEnforcementViewer,
  tasksWorkspacePath,
} from './workspaces'

const canFor = (...granted) => (...requested) => requested.some((permission) => granted.includes(permission))

describe('Enforcement workspace detection', () => {
  it.each([
    'Enforcement Officer',
    'Enforcement Supervisor',
    'Enforcement Manager',
    'System Administrator',
  ])('treats %s as an Enforcement operator', (role) => {
    expect(isEnforcementOperator({ role })).toBe(true)
    expect(canEnterEnforcementWorkspace(() => false, { role })).toBe(true)
  })

  it.each([
    'M&E Officer',
    'Account Manager',
    'Account & Records Officer',
    'Valuation Manager',
    'Valuation Officer',
  ])('does not treat %s as an Enforcement operator or viewer', (role) => {
    expect(isEnforcementOperator({ role })).toBe(false)
    expect(isEnforcementViewer(canFor('enforcement.view_assignments'), { role })).toBe(false)
    expect(canEnterEnforcementWorkspace(canFor('enforcement.view_assignments'), { role })).toBe(false)
  })

  it('keeps the Assistant Commissioner as a read-only oversight viewer only', () => {
    const user = { role: 'Assistant Commissioner' }

    expect(isEnforcementOperator(user)).toBe(false)
    expect(canEnterEnforcementWorkspace(canFor(), user)).toBe(false)
    expect(isEnforcementViewer(canFor('enforcement.view_assignments'), user)).toBe(true)
    expect(canEnterEnforcementWorkspace(canFor('enforcement.view_assignments'), user)).toBe(true)
  })
})

describe('Staff roster visibility', () => {
  it.each([
    'Assistant Commissioner',
    'Account Manager',
    'Valuation Manager',
    'Enforcement Manager',
    'Enforcement Supervisor',
    'System Administrator',
  ])('offers the read-only roster to %s', (role) => {
    expect(canViewStaffRoster({ role })).toBe(true)
  })

  it('offers the roster to an active Enforcement Team Lead only', () => {
    expect(isEnforcementTeamLead({ role: 'Enforcement Officer', is_team_lead: true })).toBe(true)
    expect(canViewStaffRoster({ role: 'Enforcement Officer', is_team_lead: true })).toBe(true)
    expect(canViewStaffRoster({ role: 'Enforcement Officer', is_team_lead: false })).toBe(false)
    expect(isEnforcementTeamLead({ role: 'Enforcement Supervisor', is_team_lead: true })).toBe(false)
  })

  it.each([
    'Enforcement Officer',
    'Account & Records Officer',
    'Valuation Officer',
  ])('does not offer the roster to %s', (role) => {
    expect(canViewStaffRoster({ role })).toBe(false)
  })
})

describe('Legacy /tasks landing', () => {
  it.each([
    ['Account & Records Officer', '/account/my-tasks'],
    ['Account Supervisor', '/account/my-tasks'],
    ['Account Manager', '/account/my-tasks'],
    ['Valuation Officer', '/valuation/tasks'],
    ['Valuation Supervisor', '/valuation/tasks'],
    ['Valuation Manager', '/valuation/tasks'],
    ['Assistant Commissioner', '/ac/tasks'],
    ['Enforcement Officer', '/enforcement?tab=tasks'],
    ['Enforcement Supervisor', '/enforcement?tab=tasks'],
    ['Enforcement Manager', '/enforcement?tab=tasks'],
    ['M&E Officer', '/dashboard'],
  ])('sends %s to %s', (role, expected) => {
    expect(tasksWorkspacePath({ role })).toBe(expected)
  })

  it('sends a System Administrator to the dashboard rather than a section workspace', () => {
    expect(tasksWorkspacePath({ role: 'System Administrator' })).toBe('/dashboard')
  })

  it('falls back to the dashboard for an unknown role', () => {
    expect(tasksWorkspacePath({ role: 'Staff member' })).toBe('/dashboard')
  })
})

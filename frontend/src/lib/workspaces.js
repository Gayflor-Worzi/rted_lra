// Shared frontend role/workspace detection.
//
// These helpers mirror the section workspaces and read-only roster scopes on the
// backend. They only decide which navigation, tabs and route guards are offered;
// every request is still authorized server-side.
//
// The operational Enforcement workspace is limited to EFM, EFS, EO and SYS. The
// Assistant Commissioner keeps the existing read-only oversight view. M&E keeps
// its backend monitoring/report authority, but is not offered the operational
// Enforcement workspace or its navigation.

export const ENFORCEMENT_OPERATOR_ROLES = [
  'Enforcement Officer',
  'Enforcement Supervisor',
  'Enforcement Manager',
  'System Administrator',
]

export const ACCOUNT_ROLES = [
  'Account & Records Officer',
  'Account Supervisor',
  'Account Manager',
]

export const VALUATION_ROLES = [
  'Valuation Officer',
  'Valuation Supervisor',
  'Valuation Manager',
]

// The roster endpoint additionally authorizes an Enforcement Officer who is a
// current Team Lead (assigned team + members only).
export const ROSTER_ROLES = [
  'Assistant Commissioner',
  'Account Manager',
  'Valuation Manager',
  'Enforcement Manager',
  'Enforcement Supervisor',
  'System Administrator',
]

export const isEnforcementOperator = (user) =>
  ENFORCEMENT_OPERATOR_ROLES.includes(user?.role)

// The Assistant Commissioner keeps the existing chartered oversight view of the
// Enforcement register (enforcement.view_assignments + backend view_roles). This
// is read-only oversight, never operational workspace access.
export const isEnforcementViewer = (can, user) =>
  user?.role === 'Assistant Commissioner' &&
  typeof can === 'function' &&
  can('enforcement.view_assignments')

export const canEnterEnforcementWorkspace = (can, user) =>
  isEnforcementOperator(user) || isEnforcementViewer(can, user)

export const isEnforcementTeamLead = (user) =>
  user?.role === 'Enforcement Officer' && Boolean(user?.is_team_lead)

export const canViewStaffRoster = (user) =>
  ROSTER_ROLES.includes(user?.role) || isEnforcementTeamLead(user)

// Role-aware landing for the legacy /tasks URL. Each role is sent to its own
// authorized workspace rather than being forced into Enforcement.
export const tasksWorkspacePath = (user) => {
  if (ACCOUNT_ROLES.includes(user?.role)) return '/account/my-tasks'
  if (VALUATION_ROLES.includes(user?.role)) return '/valuation/tasks'
  if (user?.role === 'Assistant Commissioner') return '/ac/tasks'
  if (isEnforcementOperator(user) && user?.role !== 'System Administrator') {
    return '/enforcement?tab=tasks'
  }

  return '/dashboard'
}

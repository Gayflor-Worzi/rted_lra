import { Outlet, useNavigate, Link, Navigate, useLocation } from 'react-router-dom'
import { useAuth } from '../auth'
import api from '../api'
import { useEffect, useState } from 'react'
import { BRAND } from '../lib/brand'
import { canViewStaffRoster, isEnforcementOperator } from '../lib/workspaces'

const NAV_BREAKPOINT = 1024 // lg; below this the sidebar becomes a drawer

// Roles that genuinely operate the field enforcement pipeline. The operational
// Enforcement workspace is limited to EFM, EFS, EO and SYS; the Assistant
// Commissioner keeps a separate read-only oversight surface. M&E keeps its own
// monitoring desk rather than the operational Enforcement navigation.
const IS_ENF = (can, user) => isEnforcementOperator(user)

// Account & Records staff operate the Account workspace — the Enforcement group
// must never render for them (enforcement isolation on the web nav). The Account
// Manager joins the same workspace rather than crossing into Enforcement.
const IS_ACCT_USER = (user) =>
  user?.role === 'Account & Records Officer' || user?.role === 'Account Supervisor' || user?.role === 'Account Manager'

// Valuation staff operate the Valuation workspace (incl. their own My Tasks).
const IS_VAL_USER = (user) =>
  user?.role === 'Valuation Officer' || user?.role === 'Valuation Supervisor' || user?.role === 'Valuation Manager'

// The Assistant Commissioner has their own section workspace for approvals.
const IS_AC_USER = (user) => user?.role === 'Assistant Commissioner'

/**
 * Information-architecture grouped navigation. Leaves map to the same route
 * URLs as before (no duplicate pages); Enforcement is a parent workspace whose
 * sub-pages are query-string tabs on /enforcement. Groups only render when at
 * least one of their items survives RBAC + first-wins de-duplication.
 */
const GROUPS = (can, user) => [
  {
    key: 'performance',
    label: 'Performance',
    items: [
      { to: '/performance?tab=staff', label: 'Staff Performance', icon: '📈', show: can('performance.view') || can('targets.view') },
      { to: '/performance?tab=revenue', label: 'Revenue Performance', icon: '💰', show: can('performance.view') },
    ],
  },
  {
    key: 'reports',
    label: 'Reports',
    items: [
      { to: '/reports', label: 'Reports', icon: '📑', show: true },
    ],
  },
  {
    key: 'acct',
    label: 'Account & Records',
    items: [
      { to: '/account/my-tasks', label: 'My Tasks', icon: '📋', show: IS_ACCT_USER(user) && can('tasks.view_own') },
      { to: '/staff/roster', label: 'Team Leads & Officers', icon: '👥', show: user?.role === 'Account Manager' && can('staff.view') },
      { to: '/discoveries', label: 'Property Discoveries', icon: '📡', show: IS_ACCT_USER(user) && can('discovery.view', 'discovery.create', 'discovery.aarm_review', 'discovery.property_registration') },
      { to: '/bills', label: 'Bill Register', icon: '🧾', show: can('bills.create', 'bills.edit', 'bills.assign', 'bills.reassign') },
      { to: '/amendments', label: 'Bill Amendment', icon: '✏️', show: can('bills.amend_document', 'bills.amend_penalty_interest') },
      { to: '/drill/flags', label: 'Data Quality', icon: '🔎', show: can('dashboard.view_division', 'dashboard.view_section', 'dashboard.view_own') },
      { to: '/payments', label: 'Payment Verification', icon: '💳', show: can('payments.view_queue', 'payments.view_history') },
      { to: '/drill/bills', label: 'Records', icon: '🗂️', show: can('bills.view', 'records.view') },
    ],
  },
  {
    key: 'enf',
    label: 'Enforcement',
    items: [
      { to: '/enforcement?tab=overview', label: 'Operational Overview', icon: '🚔', show: IS_ENF(can, user) && user?.role !== 'Enforcement Officer' && user?.role !== 'Account & Records Officer' && can('tasks.view_section', 'tasks.view_division', 'discovery.view', 'discovery.create', 'discovery.review', 'enforcement.view_assignments', 'enforcement.record_visit') },
      { to: '/enforcement?tab=tasks', label: 'My Tasks', icon: '📋', show: IS_ENF(can, user) && can('tasks.view_own') },
      { to: '/enforcement?tab=awaiting-assignment', label: 'Awaiting Assignment', icon: '📥', show: IS_ENF(can, user) && user?.role !== 'Assistant Commissioner' && can('enforcement.view_assignments') },
      { to: '/enforcement?tab=tasks&scope=team', label: 'Team Tasks', icon: '👥', show: IS_ENF(can, user) && can('tasks.view_section', 'tasks.view_division') },
      { to: '/enforcement?tab=tasks&group=escalated', label: 'Escalated', icon: '🚨', show: IS_ENF(can, user) && can('tasks.view_own') },
      { to: '/enforcement?tab=discoveries', label: 'Property Discoveries', icon: '📡', show: IS_ENF(can, user) && can('discovery.view', 'discovery.create', 'discovery.review') },
      { to: '/enforcement?tab=followups', label: 'Follow-ups', icon: '📞', show: IS_ENF(can, user) && can('enforcement.record_visit', 'enforcement.view_assignments', 'enforcement.bill_delivery') },
      { to: '/enforcement?tab=records', label: 'Records', icon: '🗂️', show: IS_ENF(can, user) && can('tasks.view_own', 'tasks.view_section', 'tasks.view_division') },
      { to: '/enforcement?tab=organization', label: 'Team Management', icon: '👥', show: IS_ENF(can, user) && can('enforcement.org.manage', 'enforcement.org.recommend') },
      { to: '/staff/roster', label: 'Team Leads & Officers', icon: '👥', show: IS_ENF(can, user) && canViewStaffRoster(user) },
    ],
  },
  {
    key: 'valuation',
    label: 'Valuation',
    items: [
      { to: '/valuation/tasks', label: 'My Tasks', icon: '📋', show: IS_VAL_USER(user) && can('tasks.view_own') },
      { to: '/staff/roster', label: 'Team Leads & Officers', icon: '👥', show: user?.role === 'Valuation Manager' && can('staff.view') },
      { to: '/discoveries', label: 'Property Discoveries', icon: '📡', show: IS_VAL_USER(user) && can('discovery.view', 'discovery.review', 'discovery.classify', 'discovery.route_to_valuation') },
      { to: '/valuations', label: 'Valuations', icon: '🏷️', show: can('valuation.create', 'valuation.review', 'valuation.approve', 'valuation.submit', 'valuation.view_history') },
      { to: '/drill/valuations', label: 'Valuation Records', icon: '🗂️', show: can('valuation.view_history', 'valuation.review', 'valuation.approve') },
    ],
  },
  {
    key: 'gps',
    label: 'Field GPS',
    items: [
      { to: '/gps', label: 'GPS Registry', icon: '📍', show: can('gps.view') },
      { to: '/gps?tab=reviews', label: 'Certification Reviews', icon: '📝', show: can('gps.review', 'gps.approve') },
    ],
  },
  {
    key: 'me',
    label: 'Monitoring & Evaluation',
    items: [
      { to: '/monitoring', label: 'Monitor & Review', icon: '📋', show: can('me.assign_walkin', 'me.reassign', 'me.revise', 'me.flag_data_quality', 'me.review', 'me.close', 'me.respond') },
    ],
  },
  {
    key: 'admin',
    label: 'Administration',
    items: [
      { to: '/users', label: 'Staff', icon: '👥', show: can('staff.create', 'staff.edit', 'staff.activate', 'staff.assign_role') },
      { to: '/roles', label: 'Roles & Permissions', icon: '🔐', show: can('rbac.assign_permissions', 'rbac.create_role', 'rbac.edit_role') },
      { to: '/audit', label: 'Audit Logs', icon: '🗂️', show: can('audit.view') },
    ],
  },
  {
    key: 'ac',
    label: 'Assistant Commissioner',
    items: [
      { to: '/ac/tasks', label: 'My Tasks', icon: '📋', show: IS_AC_USER(user) && can('tasks.view_own') },
      { to: '/enforcement?tab=organization', label: 'Enforcement Team Management', icon: '👥', show: IS_AC_USER(user) && can('enforcement.org.review') },
      { to: '/staff/roster', label: 'Team Leads & Officers', icon: '👥', show: IS_AC_USER(user) },
    ],
  },
  {
    key: 'division',
    label: 'Division / AC',
    items: [
      { to: '/bills', label: 'Account & Records', icon: '🧾', show: can('dashboard.view_division') },
      { to: '/enforcement?tab=overview', label: 'Enforcement', icon: '🚔', show: can('dashboard.view_division') },
      { to: '/valuations', label: 'Valuation', icon: '🏷️', show: can('dashboard.view_division', 'valuation.approve') },
      { to: '/discoveries', label: 'Property Discoveries', icon: '📡', show: can('dashboard.view_division', 'discovery.approve') },
      { to: '/payments', label: 'Payments', icon: '💳', show: can('dashboard.view_division') },
      { to: '/performance?tab=revenue', label: 'Revenue Performance', icon: '🎯', show: can('performance.view') },
    ],
  },
]

function SideLink({ to, icon, label, sub, badge }) {
  const { pathname, search } = useLocation()
  const [path, q] = to.split('?')
  const active = pathname === path && (q === undefined ? true : search === `?${q}`)
  return (
    <Link
      to={to}
      onClick={() => window.__lraCloseNav?.()}
      className={`flex items-center gap-3 px-3 py-2 rounded-xl text-sm transition ${sub ? 'ml-3' : ''} ${active ? 'bg-brand-500 text-white font-semibold shadow-lg shadow-brand-500/20' : 'hover:bg-navy-700 text-slate-300'}`}>
      <span className="text-base">{icon}</span>{label}
      {badge > 0 && <span className="ml-auto min-w-[18px] h-[18px] px-1 rounded-full bg-brand-500 text-white text-[10px] font-bold grid place-items-center">{badge}</span>}
    </Link>
  )
}

// Sidebar body — shared by the static desktop rail and the mobile drawer.
function SidebarBody({ user, initial, badges = {}, showDashboard = true }) {
  const { logout, can } = useAuth()
  const nav = useNavigate()

  const seen = new Set()
  const visible = GROUPS(can, user)
    .map((g) => {
      const items = g.items.filter((n) => n.show && (!seen.has(n.to) ? (seen.add(n.to), true) : false))
      return { ...g, items }
    })
    .filter((g) => g.items.length > 0)

  return (
    <div className="flex flex-col h-full min-h-0">
      <div className="px-5 py-5 border-b border-navy-700">
        <div className="flex items-center gap-2">
          <div className="w-10 h-10 rounded-md bg-white/95 grid place-items-center overflow-hidden">
            <img src="/assets/lra-logo.png" alt="LRA" className="max-w-full max-h-full object-contain" />
          </div>
          <div>
            <div className="font-bold text-white leading-tight">{BRAND.short}</div>
            <div className="text-[11px] text-slate-400">{BRAND.dept}</div>
          </div>
        </div>
      </div>
      <nav aria-label="Primary navigation" className="flex-1 min-h-0 p-3 space-y-4 overflow-y-auto">
        {showDashboard && can('dashboard.view_own') && <SideLink to="/dashboard" icon="📊" label="Dashboard" />}
        {visible.map((g) => (
          <div key={g.key}>
            <div className="px-3 pb-1 text-[10px] uppercase tracking-widest text-slate-500 font-bold">{g.label}</div>
            <div className="space-y-1">
              {g.items.map((n) => (
                <SideLink key={n.to} to={n.to} icon={n.icon} label={n.label} badge={badges[n.to]} />
              ))}
            </div>
          </div>
        ))}
      </nav>
      <footer className="shrink-0 p-4 border-t border-navy-700">
        <div className="flex items-center gap-3 mb-3">
          <div className="w-9 h-9 rounded-full bg-navy-600 grid place-items-center font-bold text-white text-sm">{initial}</div>
          <div className="min-w-0">
            <div className="font-semibold text-white text-sm truncate">{user?.full_name}</div>
            <div className="text-[11px] text-brand-200">{user?.role}</div>
          </div>
        </div>
        <button onClick={async () => { await logout(); nav('/login') }}
          className="mt-1 w-full py-2 rounded-xl bg-navy-700 hover:bg-navy-600 text-white text-sm transition">
          Log out
        </button>
      </footer>
    </div>
  )
}

// Compact bottom navigation for small screens (uses the same RBAC-filtered items).
function BottomNav({ items }) {
  const nav = useNavigate()
  const { pathname } = useLocation()
  return (
    <nav className="fixed bottom-0 left-0 right-0 z-40 lg:hidden bg-white border-t border-slate-200 shadow-[0_-2px_10px_rgba(0,0,0,0.06)] pb-[env(safe-area-inset-bottom)]">
      <ul className="flex overflow-x-auto">
        {items.map((n) => {
          const [path] = n.to.split('?')
          const active = pathname === path
          return (
            <li key={n.to} className="flex-1 min-w-[64px]">
              <button onClick={() => nav(n.to)}
                className={`w-full flex flex-col items-center gap-0.5 py-2 px-1 text-[10px] ${active ? 'text-brand-500 font-bold' : 'text-slate-400'}`}>
                <span className="text-lg leading-none">{n.icon}</span>
                <span className="truncate">{n.label}</span>
              </button>
            </li>
          )
        })}
      </ul>
    </nav>
  )
}

export default function Layout() {
  const { user, logout, can } = useAuth()
  const nav = useNavigate()
  const location = useLocation()
  const [unread, setUnread] = useState(0)
  const [acctBadge, setAcctBadge] = useState(0)
  const [acBadge, setAcBadge] = useState(0)
  const [valBadge, setValBadge] = useState(0)
  const [navOpen, setNavOpen] = useState(false)

  // If the account still needs a forced reset, force the screen.
  if (user?.must_reset_password) return <Navigate to="/force-reset" replace />

  useEffect(() => {
    const load = () => {
      api.get('/notifications/unread-count')
        .then((r) => setUnread(r.data.data.unread_count))
        .catch(() => {})
      if (IS_ACCT_USER(user)) {
        api.get('/account/my-tasks/badge')
          .then((r) => setAcctBadge(r.data.data.unread ?? 0))
          .catch(() => {})
      }
      if (IS_AC_USER(user)) {
        api.get('/ac/tasks/badge')
          .then((r) => setAcBadge(r.data.data.unread ?? 0))
          .catch(() => {})
      }
      if (IS_VAL_USER(user)) {
        api.get('/valuation/tasks/badge')
          .then((r) => setValBadge(r.data.data.unread ?? 0))
          .catch(() => {})
      }
    }
    load()
    const iv = setInterval(load, 30000)
    return () => clearInterval(iv)
  }, [user])

  useEffect(() => {
    // Tap a nav link -> close the mobile drawer; also close on route change.
    window.__lraCloseNav = () => setNavOpen(false)
    return () => { window.__lraCloseNav = undefined }
  }, [])

  useEffect(() => { setNavOpen(false) }, [location.pathname, location.search])

  useEffect(() => {
    if (location.pathname === '/account/my-tasks') setAcctBadge(0)
    if (location.pathname === '/ac/tasks') setAcBadge(0)
    if (location.pathname === '/valuation/tasks') setValBadge(0)
  }, [location.pathname])

  const initial = (user?.full_name || '?').charAt(0).toUpperCase()

  // First-wins de-dupe across groups (e.g. /dashboard or /reports appear once).
  const seen = new Set()
  const visible = GROUPS(can, user)
    .map((g) => {
      const items = g.items.filter((n) => n.show && (!seen.has(n.to) ? (seen.add(n.to), true) : false))
      return { ...g, items }
    })
    .filter((g) => g.items.length > 0)

  // Bottom nav = Dashboard + one representative item per visible group.
  const bottomItems = [
    ...(can('dashboard.view_own') ? [{ to: '/dashboard', icon: '📊', label: 'Home' }] : []),
    ...visible.map((g) => g.items[0]),
  ].filter(Boolean).slice(0, 5)

  return (
    <div className="h-screen min-h-0 flex overflow-hidden">
      {/* Desktop/tablet static sidebar (lg and up) */}
      <aside className="hidden lg:sticky lg:top-0 lg:flex lg:h-screen w-64 bg-navy-800 text-slate-300 flex-col shrink-0">
        <SidebarBody user={user} initial={initial} badges={{ '/account/my-tasks': acctBadge, '/ac/tasks': acBadge, '/valuation/tasks': valBadge }} />
      </aside>

      {/* Mobile drawer + backdrop (below lg) */}
      {navOpen && (
        <div className="fixed inset-0 z-50 lg:hidden">
          <div className="absolute inset-0 bg-black/50" onClick={() => setNavOpen(false)} />
          <aside className="absolute inset-y-0 left-0 w-72 max-w-[85vw] bg-navy-800 text-slate-300 shadow-xl">
            <SidebarBody user={user} initial={initial} showDashboard={false} badges={{ '/account/my-tasks': acctBadge, '/ac/tasks': acBadge, '/valuation/tasks': valBadge }} />
            <button onClick={() => setNavOpen(false)}
              className="lg:hidden absolute top-3 right-3 w-9 h-9 grid place-items-center rounded-lg bg-navy-700 text-white text-lg">
              ✕
            </button>
          </aside>
        </div>
      )}

      <main className="min-h-0 flex-1 flex flex-col overflow-hidden">
        <header className="min-h-14 bg-white border-b border-slate-200 flex flex-wrap items-center justify-between gap-x-4 gap-y-2 px-4 py-2 sm:px-6 shrink-0">
          <div className="flex items-center gap-2 min-w-0">
            <button onClick={() => setNavOpen(true)}
              className="lg:hidden w-9 h-9 grid place-items-center rounded-xl text-navy-800 hover:bg-slate-100 text-xl shrink-0"
              aria-label="Open menu">
              ☰
            </button>
            <div className="min-w-0 flex flex-wrap items-center gap-x-1 gap-y-0.5 text-sm text-slate-500">
              <span>Welcome back,</span>
              <span className="font-semibold text-navy-800">{user?.full_name?.split(' ')[0]}</span>
              {' · '}<span className="text-brand-500 font-medium">{user?.role}</span>
              {user?.role === 'Enforcement Officer' && (
                <>
                  {' · '}<span>Tax Region: {user.organizational_assignment?.tax_region || 'Not Assigned'}</span>
                  {' · '}<span>Tax District: {user.organizational_assignment?.tax_district || 'Not Assigned'}</span>
                </>
              )}
            </div>
          </div>
          <div className="flex items-center gap-3 shrink-0">
            <a href={BRAND.apkUrl}
              className="hidden sm:inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-white border border-slate-200 shadow-sm hover:bg-slate-50 text-sm"
              title="Download the Android field app">
              📲<span className="hidden md:inline">Field App</span>
            </a>
            <Link to="/notifications"
              className="relative px-3 py-1.5 rounded-xl bg-white border border-slate-200 shadow-sm hover:bg-slate-50 text-sm">
              🔔<span className="hidden sm:inline"> Notifications</span>
              {unread > 0 && <span className="ml-1 absolute -top-1.5 -right-1.5 px-1.5 py-0.5 rounded-full bg-brand-500 text-white text-[10px] font-bold">{unread}</span>}
            </Link>
          </div>
        </header>
        <div className="p-4 sm:p-6 pb-24 lg:pb-6 overflow-y-auto flex-1 max-w-[1400px] w-full mx-auto">
          <Outlet />
        </div>
      </main>

      <BottomNav items={bottomItems} />
    </div>
  )
}
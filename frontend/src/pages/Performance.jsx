import { useEffect, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import api, { errMsg, unwrap } from '../api'
import { useAuth } from '../auth'
import { Btn, ErrorBox, Input, PageTitle, Spinner } from '../ui'
import ManagementPerformance from '../components/ManagementPerformance'
import PerformanceTargets from '../components/PerformanceTargets'
import SectionPerformance from '../components/SectionPerformance'
import SetPerformanceTargetDialog from '../components/SetPerformanceTargetDialog'
import Targets from './Targets'

const TABS = [
  { key: 'staff', label: 'Staff Performance' },
  { key: 'revenue', label: 'Revenue Performance' },
  { key: 'payment-register', label: 'Payment Register' },
]

const money = (value) => Number(value || 0).toLocaleString('en-US', {
  style: 'currency',
  currency: 'USD',
  maximumFractionDigits: 2,
})

export default function Performance() {
  const { user, can } = useAuth()
  const [params, setParams] = useSearchParams()
  const requested = params.get('tab')
  const canViewRevenue = ['Account Manager', 'System Administrator'].includes(user?.role)
  const revenueTabs = new Set(['revenue', 'payment-register'])
  const visibleTabs = TABS.filter((item) => !revenueTabs.has(item.key) || canViewRevenue)
  const [tab, setTab] = useState(visibleTabs.some((item) => item.key === requested) ? requested : 'staff')
  const [revenue, setRevenue] = useState(null)
  const [targets, setTargets] = useState(null)
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')
  const [startDate, setStartDate] = useState('')
  const [endDate, setEndDate] = useState('')
  // Payment Register state
  const [prRows, setPrRows] = useState(null)
  const [prSummary, setPrSummary] = useState(null)
  const [prFiltersMeta, setPrFiltersMeta] = useState({ staff: [], statuses: [] })
  const [prLoading, setPrLoading] = useState(false)
  const [prError, setPrError] = useState('')
  const [prStaff, setPrStaff] = useState('')
  const [prTin, setPrTin] = useState('')
  const [prPropertyId, setPrPropertyId] = useState('')
  const [prStatus, setPrStatus] = useState('')
  const [prSubmittedFrom, setPrSubmittedFrom] = useState('')
  const [prSubmittedTo, setPrSubmittedTo] = useState('')
  const [prVerifiedFrom, setPrVerifiedFrom] = useState('')
  const [prVerifiedTo, setPrVerifiedTo] = useState('')
  const [prPage, setPrPage] = useState(1)
  // One dialog instance for the whole page. Both dashboards only request it
  // through callbacks; the dialog itself owns type switching and editing.
  const [targetDialog, setTargetDialog] = useState(null)
  const [savedTarget, setSavedTarget] = useState(null)
  const [requestedTargetView, setRequestedTargetView] = useState('staff')

  useEffect(() => {
    const next = params.get('tab')
    if (TABS.some((item) => item.key === next) && (!revenueTabs.has(next) || canViewRevenue)) {
      setTab(next)
    } else if (revenueTabs.has(tab) && !canViewRevenue) {
      setTab('staff')
    }
  }, [params, canViewRevenue, tab])

  const chooseTab = (key) => {
    setTab(key)
    const next = new URLSearchParams(params)
    next.set('tab', key)
    setParams(next)
  }

  useEffect(() => {
    if (tab !== 'revenue') return
    setLoading(true)
    setError('')
    const query = {}
    if (startDate) query.start_date = startDate
    if (endDate) query.end_date = endDate
    api.get('/performance/revenue', { params: query })
      .then((response) => setRevenue(unwrap(response).data))
      .catch((cause) => setError(errMsg(cause, 'Could not load revenue performance.')))
      .finally(() => setLoading(false))
  }, [tab, startDate, endDate])

  useEffect(() => {
    if (tab !== 'revenue' || !can('performance.revenue_target.manage', 'performance.revenue_target.approve')) return
    api.get('/revenue-targets')
      .then((response) => setTargets(unwrap(response).data))
      .catch(() => {})
  }, [tab, can])

  useEffect(() => {
    if (tab !== 'payment-register') return
    setPrLoading(true)
    setPrError('')
    const query = { page: prPage, per_page: 25 }
    if (prStaff) query.staff_id = prStaff
    if (prTin) query.tin = prTin
    if (prPropertyId) query.property_id = prPropertyId
    if (prStatus) query.verification_status = prStatus
    if (prSubmittedFrom) query.submitted_from = prSubmittedFrom
    if (prSubmittedTo) query.submitted_to = prSubmittedTo
    if (prVerifiedFrom) query.verified_from = prVerifiedFrom
    if (prVerifiedTo) query.verified_to = prVerifiedTo
    api.get('/performance/revenue/payment-register', { params: query })
      .then((response) => {
        const body = unwrap(response)
        setPrRows(body.data.rows)
        setPrSummary(body.data.summary || null)
        setPrFiltersMeta(body.data.filters || { staff: [], statuses: [] })
      })
      .catch((cause) => setPrError(errMsg(cause, 'Could not load payment register.')))
      .finally(() => setPrLoading(false))
  }, [tab, prPage, prStaff, prTin, prPropertyId, prStatus, prSubmittedFrom, prSubmittedTo, prVerifiedFrom, prVerifiedTo])

  const isManagement = ['Account Manager', 'Valuation Manager', 'Enforcement Manager', 'Account Supervisor', 'Valuation Supervisor', 'Enforcement Supervisor', 'Assistant Commissioner', 'System Administrator'].includes(user?.role)
  const isSectionTargetManager = ['Account Manager', 'Valuation Manager', 'Enforcement Manager', 'Assistant Commissioner', 'System Administrator'].includes(user?.role)

  const targetViews = [
    ...(can('targets.view') ? [{ key: 'staff', label: 'Staff Targets' }] : []),
    ...(isSectionTargetManager && can('performance.view') ? [{ key: 'section', label: 'Section Targets' }] : []),
  ]
  const targetView = targetViews.some((view) => view.key === requestedTargetView)
    ? requestedTargetView
    : targetViews[0]?.key

  return (
    <div className="space-y-5 pb-8">
      <PageTitle sub="Staff and organizational revenue performance, including approved section targets.">Performance</PageTitle>

      <div className="flex flex-wrap gap-2 rounded-2xl border border-slate-200 bg-white p-2">
        {visibleTabs.map((item) => (
          <button
            key={item.key}
            type="button"
            onClick={() => chooseTab(item.key)}
            className={`rounded-xl px-4 py-2 text-sm font-semibold transition ${tab === item.key ? 'bg-navy-800 text-white shadow-sm' : 'text-slate-600 hover:bg-slate-100'}`}
          >
            {item.label}
          </button>
        ))}
      </div>

      <ErrorBox error={error} />

      {tab === 'staff' && (
        <div className="space-y-5">
          {isManagement ? <ManagementPerformance /> : <PerformanceTargets />}

          {targetView && (
            <section className="space-y-4 rounded-2xl border border-slate-200 bg-white p-4">
              <div className="flex flex-wrap items-start justify-between gap-3">
                <div>
                  <h2 className="font-extrabold text-navy-800">Performance Targets</h2>
                  <p className="mt-1 text-xs text-slate-500">Manage individual staff and organizational section targets, monitor achievement against approved targets, and refresh performance results.</p>
                </div>
                {can('targets.create') && (
                  <Btn onClick={() => setTargetDialog({ type: targetView })}>+ New target</Btn>
                )}
              </div>

              {targetViews.length > 1 && (
                <div role="tablist" aria-label="Performance target views" className="flex flex-wrap gap-1 rounded-xl border border-slate-200 bg-slate-50 p-1">
                  {targetViews.map((view) => (
                    <button
                      key={view.key}
                      type="button"
                      role="tab"
                      aria-selected={targetView === view.key}
                      onClick={() => setRequestedTargetView(view.key)}
                      className={`rounded-lg px-4 py-2 text-sm font-semibold transition ${targetView === view.key ? 'bg-white text-navy-800 shadow-sm' : 'text-slate-500 hover:bg-white/70'}`}
                    >
                      {view.label}
                    </button>
                  ))}
                </div>
              )}

              {targetView === 'staff' && (
                <>
                  <p className="text-xs text-slate-500">Staff performance indicators — set targets, then refresh achieved values from the operational records.</p>
                  <Targets savedTarget={savedTarget} />
                </>
              )}

              {targetView === 'section' && (
                <>
                  <p className="text-xs text-slate-500">Approved section targets are compared with verified operational activity attributed to the section during the same dates. Staff targets are not summed to create section targets.</p>
                  <SectionPerformance
                    onOpenTargetDialog={(editTarget = null) => setTargetDialog({ type: 'section', editTarget })}
                    savedTarget={savedTarget}
                  />
                </>
              )}
            </section>
          )}
        </div>
      )}

      {tab === 'revenue' && (
        <div className="space-y-4">
          <div className="flex flex-wrap items-end gap-3 rounded-2xl border border-slate-200 bg-white p-4">
            <div>
              <label className="mb-1 block text-xs font-semibold text-slate-600">Start date</label>
              <Input type="date" value={startDate} onChange={(event) => setStartDate(event.target.value)} />
            </div>
            <div>
              <label className="mb-1 block text-xs font-semibold text-slate-600">End date</label>
              <Input type="date" value={endDate} onChange={(event) => setEndDate(event.target.value)} />
            </div>
            {(startDate || endDate) && (
              <Btn tone="white" onClick={() => { setStartDate(''); setEndDate('') }}>Reset period</Btn>
            )}
          </div>

          {loading ? <Spinner label="Loading revenue performance…" /> : revenue && (
            <>
              <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <MetricCard label="Approved target" value={money(revenue.totals?.approved_target)} />
                <MetricCard label="Verified collections" value={money(revenue.totals?.verified_collections)} />
                <MetricCard label="Revenue achievement" value={revenue.totals?.achievement_percent == null ? 'No target' : `${revenue.totals.achievement_percent}%`} />
                <MetricCard label="Remaining target" value={money(revenue.totals?.remaining_target)} />
              </div>

              {revenue.totals && (
                <p className="text-xs text-slate-500">
                  Active period: {revenue.period?.start_date} to {revenue.period?.end_date} ({revenue.period?.timezone}). Verified collections use verified payment ledger dates (canonical, counted once at department level). Section attribution uses actual workflow actors: bill origination/lodging, payment-claim submission, and payment verification/approval. Records with no reliably attributable actor section remain unattributed.
                </p>
              )}

              <div className="grid gap-3 xl:grid-cols-2">
                {revenue.division && <RevenueCard title="Division Performance against Target" card={revenue.division} />}
                {revenue.sections?.map((card) => (
                  <RevenueCard key={`${card.level}-${card.section_id}`} title="Section Performance against Target" card={card} />
                ))}
                {revenue.unattributed && (Number(revenue.unattributed.verified_collections) > 0 || Number(revenue.unattributed.bills_originated) > 0 || Number(revenue.unattributed.claims_submitted) > 0 || Number(revenue.unattributed.pending_claims) > 0) && (
                  <RevenueCard title="Attribution (explicit)" card={revenue.unattributed} />
                )}
              </div>

              {targets?.data?.length > 0 && (
                <div className="rounded-2xl border border-slate-200 bg-white p-4">
                  <h3 className="font-extrabold text-navy-800">Revenue targets</h3>
                  <div className="mt-3 divide-y divide-slate-100">
                    {targets.data.map((target) => (
                      <div key={target.id} className="flex flex-wrap items-center justify-between gap-2 py-3 text-sm">
                        <span><strong>{target.name}</strong> · {target.level}{target.section ? ` · ${target.section.name}` : ''}</span>
                        <span>{money(target.amount)} · {target.status}</span>
                      </div>
                    ))}
                  </div>
                </div>
              )}
            </>
          )}
        </div>
      )}

      {tab === 'payment-register' && (
        <PaymentRegister
          rows={prRows}
          summary={prSummary}
          filtersMeta={prFiltersMeta}
          loading={prLoading}
          error={prError}
          values={{ prStaff, prTin, prPropertyId, prStatus, prSubmittedFrom, prSubmittedTo, prVerifiedFrom, prVerifiedTo }}
          setters={{ setPrStaff, setPrTin, setPrPropertyId, setPrStatus, setPrSubmittedFrom, setPrSubmittedTo, setPrVerifiedFrom, setPrVerifiedTo, setPrPage }}
        />
      )}

      {targetDialog && (
        <SetPerformanceTargetDialog
          initialType={targetDialog.type}
          editTarget={targetDialog.editTarget || null}
          allowStaff={can('targets.create')}
          allowSection={can('targets.create') && can('performance.view')}
          onClose={() => setTargetDialog(null)}
          onSaved={(savedType) => {
            setTargetDialog(null)
            setSavedTarget({ type: savedType })
          }}
        />
      )}
    </div>
  )
}

function MetricCard({ label, value }) {
  return (
    <article className="rounded-2xl border border-slate-200 bg-white p-4">
      <p className="text-xs font-semibold uppercase tracking-wide text-slate-500">{label}</p>
      <p className="mt-2 text-2xl font-extrabold text-navy-800">{value}</p>
    </article>
  )
}

function RevenueCard({ title, card }) {
  return (
    <article className="rounded-2xl border border-slate-200 bg-white p-4">
      <p className="text-[11px] font-bold uppercase tracking-wide text-brand-600">{title}</p>
      <h3 className="mt-1 font-extrabold text-navy-800">{card.label}</h3>
      <div className="mt-3 grid grid-cols-2 gap-3 text-sm">
        <Measure label="Approved target" value={money(card.approved_target)} />
        <Measure label="Verified collections (approved)" value={money(card.verified_collections)} />
        <Measure label="Achievement" value={card.achievement_percent == null ? 'No target' : `${card.achievement_percent}%`} />
        <Measure label="Remaining target" value={money(card.remaining_target)} />
        <Measure label="Bills originated/lodged" value={`${card.bills_originated ?? card.bill_count ?? 0} (${money(card.bills_originated_amount ?? card.assessed_obligations)})`} />
        <Measure label="Claims submitted (activity)" value={`${card.claims_submitted ?? 0} (${money(card.claims_submitted_amount)})`} />
        <Measure label="Assessed obligations" value={money(card.assessed_obligations)} />
        <Measure label="Current outstanding" value={money(card.current_outstanding)} />
        <Measure label="Pending claims" value={money(card.pending_claims)} />
        <Measure label="Bills / properties" value={`${card.bill_count} / ${card.property_count}`} />
      </div>
    </article>
  )
}

function Measure({ label, value }) {
  return (
    <div className="rounded-xl bg-slate-50 p-3">
      <p className="text-xs text-slate-500">{label}</p>
      <p className="mt-1 font-bold text-slate-800">{value}</p>
    </div>
  )
}

function PaymentRegister({ rows, summary, filtersMeta, loading, error, values, setters }) {
  const clear = () => {
    setters.setPrStaff('')
    setters.setPrTin('')
    setters.setPrPropertyId('')
    setters.setPrStatus('')
    setters.setPrSubmittedFrom('')
    setters.setPrSubmittedTo('')
    setters.setPrVerifiedFrom('')
    setters.setPrVerifiedTo('')
    setters.setPrPage(1)
  }
  const setPage = (page) => setters.setPrPage(page)
  const set = (setter) => (event) => { setter(event.target.value); setters.setPrPage(1) }
  const summaryCards = [
    ['Total Payment Claims', summary?.total_claims ?? 0],
    ['Pending Verification Claims', summary?.pending_claims ?? 0],
    ['Confirmed Claims', summary?.confirmed_claims ?? 0],
    ['Rejected Claims', summary?.rejected_claims ?? 0],
    ['Total Amount Claimed', money(summary?.total_amount_claimed)],
    ['Total Verified Payments', money(summary?.total_verified_payments)],
  ]

  return (
    <div className="space-y-4">
      <ErrorBox error={error} />

      <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
        {summaryCards.map(([label, value]) => (
          <MetricCard key={label} label={label} value={value} />
        ))}
      </div>

      <div className="rounded-2xl border border-slate-200 bg-white p-4">
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <div>
            <label className="mb-1 block text-xs font-semibold text-slate-600">Submitted by (Enforcement Officer)</label>
            <select value={values.prStaff} onChange={set(setters.setPrStaff)} className="w-full px-3 py-2 border border-slate-300 rounded-xl text-sm bg-white">
              <option value="">All staff</option>
              {(filtersMeta.staff || []).map((s) => <option key={s.id} value={s.id}>{s.full_name}</option>)}
            </select>
          </div>
          <div>
            <label className="mb-1 block text-xs font-semibold text-slate-600">TIN</label>
            <Input value={values.prTin} onChange={set(setters.setPrTin)} placeholder="Exact TIN" />
          </div>
          <div>
            <label className="mb-1 block text-xs font-semibold text-slate-600">Property ID</label>
            <Input value={values.prPropertyId} onChange={set(setters.setPrPropertyId)} placeholder="Exact Property ID" />
          </div>
          <div>
            <label className="mb-1 block text-xs font-semibold text-slate-600">Verification / Approval Status</label>
            <select value={values.prStatus} onChange={set(setters.setPrStatus)} className="w-full px-3 py-2 border border-slate-300 rounded-xl text-sm bg-white">
              <option value="">All statuses</option>
              {(filtersMeta.statuses || []).map((s) => <option key={s} value={s}>{s}</option>)}
            </select>
          </div>
          <div>
            <label className="mb-1 block text-xs font-semibold text-slate-600">Submitted from</label>
            <Input type="date" value={values.prSubmittedFrom} onChange={set(setters.setPrSubmittedFrom)} />
          </div>
          <div>
            <label className="mb-1 block text-xs font-semibold text-slate-600">Submitted to</label>
            <Input type="date" value={values.prSubmittedTo} onChange={set(setters.setPrSubmittedTo)} />
          </div>
          <div>
            <label className="mb-1 block text-xs font-semibold text-slate-600">Verified / approved from</label>
            <Input type="date" value={values.prVerifiedFrom} onChange={set(setters.setPrVerifiedFrom)} />
          </div>
          <div>
            <label className="mb-1 block text-xs font-semibold text-slate-600">Verified / approved to</label>
            <Input type="date" value={values.prVerifiedTo} onChange={set(setters.setPrVerifiedTo)} />
          </div>
        </div>
        <div className="mt-3 flex items-center justify-between">
          <span className="text-xs text-slate-500">
            {rows ? `${rows.total ?? 0} claim${rows.total === 1 ? '' : 's'}` : ''}
          </span>
          <Btn tone="white" onClick={clear}>Reset filters</Btn>
        </div>
      </div>

      <div className="rounded-2xl border border-slate-200 bg-white p-4 overflow-x-auto">
        {loading ? <Spinner label="Loading payment register." /> : error ? null : rows && rows.data?.length > 0 ? (
          <table className="w-full text-xs">
            <thead>
              <tr className="text-left text-[11px] uppercase tracking-wide text-slate-400 border-b border-slate-100">
                <th className="py-2 pr-3">Receipt / Payment Reference</th>
                <th className="py-2 pr-3">TIN</th>
                <th className="py-2 pr-3">Property ID</th>
                <th className="py-2 pr-3">Document #</th>
                <th className="py-2 pr-3">Taxpayer</th>
                <th className="py-2 pr-3">Address</th>
                <th className="py-2 pr-3">Tax Period</th>
                <th className="py-2 pr-3">Claimed Amount</th>
                <th className="py-2 pr-3">Verified Payment Amount</th>
                <th className="py-2 pr-3">Payment Status</th>
                <th className="py-2 pr-3">Approval / Verification Status</th>
                <th className="py-2 pr-3">Submitted by (Enforcement Officer)</th>
                <th className="py-2 pr-3">Verified / Approved by</th>
                <th className="py-2 pr-3">Date Submitted</th>
                <th className="py-2 pr-3">Date Verified / Approved</th>
                <th className="py-2 pr-3">Bill Outstanding Balance</th>
                <th className="py-2 pr-3">Bill Detail</th>
              </tr>
            </thead>
            <tbody>
              {rows.data.map((r) => (
                <tr key={r.id} className="border-b border-slate-50">
                  <td className="py-2 pr-3 font-mono">{r.receipt_number || '—'}{r.source_reference ? <span className="block text-slate-400">{r.source_reference}</span> : null}</td>
                  <td className="py-2 pr-3 font-mono">{r.tin || '—'}</td>
                  <td className="py-2 pr-3 font-mono">{r.property_id || '—'}</td>
                  <td className="py-2 pr-3">{r.document_number || '—'}</td>
                  <td className="py-2 pr-3">{r.taxpayer_name || '—'}</td>
                  <td className="py-2 pr-3 text-slate-500 max-w-[200px] truncate">{r.property_address || '—'}</td>
                  <td className="py-2 pr-3">{r.tax_period || '—'}</td>
                  <td className="py-2 pr-3">{money(r.amount_claimed)}</td>
                  <td className="py-2 pr-3 font-semibold">
                    {money(r.verified_payment_amount)}
                    {r.reconciliation_status === 'Ledger link missing' ? (
                      <span className="mt-1 block text-[10px] font-normal text-rose-500">Ledger link missing</span>
                    ) : null}
                  </td>
                  <td className="py-2 pr-3">{r.payment_status || '—'}</td>
                  <td className="py-2 pr-3">{r.verification_status}</td>
                  <td className="py-2 pr-3">{r.submitted_by || '—'}</td>
                  <td className="py-2 pr-3">{r.verified_by || '—'}</td>
                  <td className="py-2 pr-3">{r.date_submitted || '—'}</td>
                  <td className="py-2 pr-3">{r.date_verified || '—'}</td>
                  <td className="py-2 pr-3">{r.bill_outstanding_balance == null ? '—' : money(r.bill_outstanding_balance)}</td>
                  <td className="py-2 pr-3">
                    {r.bill_id ? <Link className="font-semibold text-brand-500 hover:underline" to={`/bills/${r.bill_id}`}>Open bill</Link> : '—'}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        ) : rows ? (
          <p className="py-10 text-center text-slate-400">No payment claims match these filters.</p>
        ) : null}
      </div>

      {rows?.last_page > 1 && (
        <div className="flex items-center justify-between text-sm">
          <span className="text-slate-400">Page {rows.current_page} of {rows.last_page}</span>
          <div className="flex gap-2">
            <Btn tone="white" disabled={!rows.prev_page_url} onClick={() => setPage(rows.current_page - 1)}>Prev</Btn>
            <Btn tone="white" disabled={!rows.next_page_url} onClick={() => setPage(rows.current_page + 1)}>Next</Btn>
          </div>
        </div>
      )}
    </div>
  )
}

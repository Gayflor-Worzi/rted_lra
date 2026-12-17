import { useCallback, useEffect, useState } from 'react'
import api, { unwrap, errMsg } from '../api'
import { useAuth } from '../auth'
import { Card, Badge, Spinner, ErrorBox, Btn, SuccessBox, fmtDate, fmtMoney } from '../ui'
import { targetMetricLabel } from '../lib/constants'

const STATUS_TONE = { Approved: 'green', Draft: 'slate', Archived: 'slate' }

export default function Targets({ savedTarget }) {
  const { can } = useAuth()
  const [rows, setRows] = useState(null)
  const [err, setErr] = useState('')
  const [loading, setLoading] = useState(true)
  const [notice, setNotice] = useState('')
  const [filters, setFilters] = useState({ section: '', status: '' })

  const canApprove = can('targets.approve')
  const canRefresh = can('targets.refresh')

  const load = useCallback(() => {
    const params = {}
    if (filters.section) params.section = filters.section
    if (filters.status) params.status = filters.status
    setErr('')
    setLoading(true)
    return api.get('/targets', { params })
      .then((r) => setRows(unwrap(r).data))
      .catch((ex) => setErr(errMsg(ex)))
      .finally(() => setLoading(false))
  }, [filters])
  useEffect(() => { load() }, [load, savedTarget])

  useEffect(() => {
    if (savedTarget?.type === 'staff') setNotice('Target created and pending approval.')
  }, [savedTarget])

  const act = async (fn, msg) => {
    setErr(''); setNotice('')
    try {
      await fn()
      setNotice(msg)
      load()
    } catch (ex) { setErr(errMsg(ex)) }
  }

  const list = rows?.data || []

  return (
    <div className="space-y-4">
      <ErrorBox error={err} />
      <SuccessBox>{notice}</SuccessBox>

      {/* Filters + bulk refresh */}
      <div className="flex flex-wrap items-end gap-3">
        <div>
          <label className="block text-xs font-semibold text-slate-600 mb-1">Section</label>
          <select className="px-3 py-2 border border-slate-300 rounded-xl text-sm bg-white"
            value={filters.section} onChange={(e) => setFilters({ ...filters, section: e.target.value })}>
            <option value="">All sections</option>
            {['Enforcement', 'Valuation', 'Account & Record', 'M&E'].map((s) => <option key={s} value={s}>{s}</option>)}
          </select>
        </div>
        <div>
          <label className="block text-xs font-semibold text-slate-600 mb-1">Status</label>
          <select className="px-3 py-2 border border-slate-300 rounded-xl text-sm bg-white"
            value={filters.status} onChange={(e) => setFilters({ ...filters, status: e.target.value })}>
            <option value="">All</option>
            <option>Draft</option>
            <option>Approved</option>
            <option>Archived</option>
          </select>
        </div>
        {canRefresh && (
          <Btn tone="navy" onClick={() => act(async () => { const r = await api.post('/targets/refresh'); setNotice((unwrap(r).data?.refreshed ?? 0) + ' target(s) refreshed.') }, '')}>
            🔄 Refresh achieved values
          </Btn>
        )}
      </div>

      {loading ? <Spinner label="Loading targets…" /> : !rows && err ? (
        <Card title="Targets">
          <p className="text-sm text-slate-500">Targets could not be loaded.</p>
          <div className="mt-3"><Btn onClick={() => load()}>Retry</Btn></div>
        </Card>
      ) : list.length === 0 ? (
        <Card title="Targets"><p className="text-sm text-slate-400">No targets found.</p></Card>
      ) : (
        <Card title={`Targets (${rows.total})`}>
          <div className="-mx-5 overflow-x-auto">
            <table className="w-full text-sm">
              <thead>
                <tr className="text-left text-[11px] uppercase tracking-wide text-slate-400 border-b border-slate-100">
                  <th className="px-5 py-2">Staff</th>
                  <th className="px-2 py-2">Metric</th>
                  <th className="px-2 py-2">Period</th>
                  <th className="px-2 py-2 text-right">Target</th>
                  <th className="px-2 py-2 text-right">Achieved</th>
                  <th className="px-2 py-2">Progress</th>
                  <th className="px-2 py-2">Status</th>
                  <th className="px-5 py-2 text-right">Actions</th>
                </tr>
              </thead>
              <tbody>
                {list.map((t) => {
                  const pct = Math.min(t.achievement_pct, 100)
                  const pctTone = t.achievement_pct >= 100 ? 'green' : t.achievement_pct >= 60 ? 'amber' : 'red'
                  return (
                    <tr key={t.id} className="border-b border-slate-50 hover:bg-slate-50/60">
                      <td className="px-5 py-2.5">
                        <div className="font-semibold text-navy-800">{t.staff}</div>
                        <div className="text-[11px] text-slate-400">{t.section || '—'} · {t.frequency}</div>
                      </td>
                      <td className="px-2 py-2.5">{targetMetricLabel(t.metric)}{t.measurement_unit ? <span className="text-[11px] text-slate-400"> ({t.measurement_unit})</span> : null}</td>
                      <td className="px-2 py-2.5 text-slate-500">{t.period}{t.start_date ? <div className="text-[11px] text-slate-400">{fmtDate(t.start_date)} → {fmtDate(t.end_date)}</div> : null}</td>
                      <td className="px-2 py-2.5 text-right font-semibold">{t.metric === 'collections_amount' ? fmtMoney(t.target_value) : t.target_value}</td>
                      <td className="px-2 py-2.5 text-right">{t.metric === 'collections_amount' ? fmtMoney(t.achieved_value) : t.achieved_value}</td>
                      <td className="px-2 py-2.5">
                        <div className="flex items-center gap-2">
                          <div className="w-24 h-2 rounded-full bg-slate-100 overflow-hidden">
                            <div className={`h-full rounded-full ${pctTone === 'green' ? 'bg-emerald-500' : pctTone === 'amber' ? 'bg-amber-400' : 'bg-red-500'}`} style={{ width: `${pct}%` }} />
                          </div>
                          <Badge tone={pctTone}>{t.achievement_pct}%</Badge>
                        </div>
                      </td>
                      <td className="px-2 py-2.5"><Badge tone={STATUS_TONE[t.status] || 'slate'}>{t.status}</Badge></td>
                      <td className="px-5 py-2.5 text-right">
                        <div className="flex justify-end gap-2">
                          {canApprove && t.status === 'Draft' && (
                            <Btn tone="success" onClick={() => act(() => api.post(`/targets/${t.id}/approve`), 'Target approved.')}>Approve</Btn>
                          )}
                          {canRefresh && t.status === 'Approved' && (
                            <Btn tone="white" onClick={() => act(() => api.post(`/targets/refresh/${t.id}`), 'Achieved value refreshed.')}>Refresh</Btn>
                          )}
                        </div>
                      </td>
                    </tr>
                  )
                })}
              </tbody>
            </table>
          </div>
        </Card>
      )}
    </div>
  )
}
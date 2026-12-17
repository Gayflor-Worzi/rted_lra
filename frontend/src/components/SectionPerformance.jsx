import { useCallback, useEffect, useState } from 'react'
import api, { errMsg, unwrap } from '../api'
import { useAuth } from '../auth'
import { Btn, ErrorBox, Input, Spinner } from '../ui'
import { targetMetricLabel } from '../lib/constants'

const number = (value) => Number(value ?? 0).toLocaleString('en-US', { maximumFractionDigits: 2 })

export default function SectionPerformance({ onOpenTargetDialog, savedTarget }) {
  const { can } = useAuth()
  const [data, setData] = useState(null)
  const [error, setError] = useState('')
  const [loading, setLoading] = useState(true)
  const [sectionFilter, setSectionFilter] = useState('')
  const [startDate, setStartDate] = useState('')
  const [endDate, setEndDate] = useState('')

  const load = useCallback(() => {
    setLoading(true)
    setError('')
    const params = {}
    if (sectionFilter) params.section_id = sectionFilter
    if (startDate && endDate) {
      params.start_date = startDate
      params.end_date = endDate
    }
    api.get('/performance/sections', { params })
      .then((response) => setData(unwrap(response).data))
      .catch((cause) => setError(errMsg(cause, 'Could not load section performance.')))
      .finally(() => setLoading(false))
  }, [sectionFilter, startDate, endDate])

  useEffect(() => { load() }, [load, savedTarget])

  const approve = async (target) => {
    setError('')
    try {
      await api.post(`/performance/section-targets/${target.id}/approve`)
      load()
    } catch (cause) {
      setError(errMsg(cause, 'Could not approve the section target.'))
    }
  }

  const archive = async (target) => {
    setError('')
    try {
      await api.post(`/performance/section-targets/${target.id}/archive`)
      load()
    } catch (cause) {
      setError(errMsg(cause, 'Could not archive the section target.'))
    }
  }

  return (
    <div className="space-y-4">
      <ErrorBox error={error} />

      <div className="flex flex-wrap items-end gap-3 rounded-xl border border-slate-200 bg-white p-3">
        <label className="text-xs font-semibold text-slate-600">
          Section
          <select value={sectionFilter} onChange={(event) => setSectionFilter(event.target.value)} className="mt-1 block rounded-lg border border-slate-300 px-3 py-2 text-sm">
            <option value="">All authorized sections</option>
            {(data?.sections || []).map((section) => <option key={section.id} value={section.id}>{section.name}</option>)}
          </select>
        </label>
        <label className="text-xs font-semibold text-slate-600">Target period start<Input type="date" value={startDate} onChange={(event) => setStartDate(event.target.value)} /></label>
        <label className="text-xs font-semibold text-slate-600">Target period end<Input type="date" value={endDate} onChange={(event) => setEndDate(event.target.value)} /></label>
        {(startDate || endDate) && <Btn tone="white" onClick={() => { setStartDate(''); setEndDate('') }}>Clear period</Btn>}
        <Btn tone="white" onClick={() => load()}>Refresh</Btn>
      </div>

      {loading ? <Spinner label="Loading section performance…" /> : (
        <>
          {data?.division_rollup?.length > 0 && (
            <div className="grid gap-3 md:grid-cols-2">
              {data.division_rollup.map((rollup) => (
                <article key={`${rollup.metric}-${rollup.measurement_unit}-${rollup.start_date}`} className="rounded-xl border border-brand-200 bg-white p-4">
                  <p className="text-[11px] font-bold uppercase tracking-wide text-brand-700">Division roll-up from approved section targets</p>
                  <h3 className="mt-1 font-bold text-navy-800">{targetMetricLabel(rollup.metric)} ({rollup.measurement_unit})</h3>
                  <p className="text-xs text-slate-500">{rollup.start_date} — {rollup.end_date} · {rollup.contributing_sections_count} section(s)</p>
                  <div className="mt-3 grid grid-cols-2 gap-3 text-sm">
                    <Measure label="Combined section targets" value={number(rollup.target_value)} />
                    <Measure label="Verified actual" value={rollup.achieved_value == null ? 'Unavailable' : number(rollup.achieved_value)} />
                    <Measure label="Achievement" value={rollup.achievement_percent == null ? 'N/A' : `${rollup.achievement_percent}%`} />
                    <Measure label="Remaining target" value={rollup.remaining_target == null ? 'Unavailable' : number(rollup.remaining_target)} />
                  </div>
                </article>
              ))}
            </div>
          )}

          <div className="grid gap-3 xl:grid-cols-2">
            {(data?.targets || []).map((target) => (
              <article key={target.id} className="rounded-xl border border-slate-200 bg-white p-4">
                <div className="flex flex-wrap items-start justify-between gap-2">
                  <div>
                    <p className="text-[11px] font-bold uppercase tracking-wide text-brand-600">{target.section} · {target.status}</p>
                    <h3 className="mt-1 font-bold text-navy-800">{targetMetricLabel(target.metric)} ({target.measurement_unit})</h3>
                    <p className="text-xs text-slate-500">{target.start_date} — {target.end_date}</p>
                  </div>
                  <strong className="text-lg text-navy-800">{target.achievement_percent == null ? 'N/A' : `${target.achievement_percent}%`}</strong>
                </div>
                <div className="mt-3 grid grid-cols-2 gap-3 text-sm md:grid-cols-4">
                  <Measure label="Approved target" value={number(target.target_value)} />
                  <Measure label="Verified actual" value={target.achieved_value == null ? 'Awaiting approval/data' : number(target.achieved_value)} />
                  <Measure label="Variance" value={target.variance == null ? 'N/A' : number(target.variance)} />
                  <Measure label="Remaining target" value={target.remaining_target == null ? 'N/A' : number(target.remaining_target)} />
                </div>
                {target.attribution_limited && target.status === 'Approved' && <p className="mt-2 text-xs text-amber-700">Historical organization assignments do not cover the entire target period; actuals include only recorded section attribution.</p>}
                {target.status === 'Draft' && (
                  <div className="mt-3 flex justify-end gap-2">
                    {can('targets.create') && <Btn tone="white" onClick={() => onOpenTargetDialog?.(target)}>Edit draft</Btn>}
                    {can('targets.approve') && <Btn onClick={() => approve(target)}>Approve</Btn>}
                  </div>
                )}
                {target.status === 'Approved' && can('targets.approve') && <div className="mt-3 flex justify-end"><Btn tone="white" onClick={() => archive(target)}>Archive target</Btn></div>}
                {target.staff_contributions?.length > 0 && (
                  <details className="mt-3 border-t border-slate-100 pt-3">
                    <summary className="cursor-pointer text-xs font-semibold text-slate-600">Individual staff contribution ({target.staff_contributions.length})</summary>
                    <div className="mt-2 divide-y divide-slate-100">
                      {target.staff_contributions.map((contribution) => (
                        <div key={contribution.user_id} className="flex justify-between gap-3 py-2 text-xs">
                          <span>{contribution.staff || contribution.staff_id || `User ${contribution.user_id}`}</span>
                          <strong>{number(contribution.achieved_value)} {target.measurement_unit}</strong>
                        </div>
                      ))}
                    </div>
                  </details>
                )}
              </article>
            ))}
            {(data?.targets || []).length === 0 && <p className="rounded-xl border border-dashed border-slate-300 p-6 text-center text-sm text-slate-500 xl:col-span-2">No section targets match the selected filters.</p>}
          </div>
        </>
      )}
    </div>
  )
}

function Measure({ label, value }) {
  return (
    <div className="rounded-lg bg-slate-50 p-3">
      <p className="text-xs text-slate-500">{label}</p>
      <p className="mt-1 font-bold text-slate-800">{value}</p>
    </div>
  )
}

import { useCallback, useEffect, useState } from 'react'
import api, { errMsg, unwrap } from '../api'
import { Btn, ErrorBox, Input } from '../ui'
import { TARGET_FREQUENCIES, TARGET_METRICS } from '../lib/constants'

/**
 * One dialog for setting a performance target, mounted once by the Performance
 * page. The unified Performance Targets section only opens it through callbacks:
 *
 *   - Staff Targets view   → "+ New target" (opens on Individual Staff Target)
 *   - Section Targets view → "+ New target" (opens on Section Target)
 *   - Edit draft           → same dialog, type locked to Section Target
 *
 * The two target types remain separate records on the backend. This component
 * only consolidates the input experience; each type keeps its own form state
 * and submits to its existing endpoint, so switching types can never leak a
 * field from one payload into the other. Both types also share one metric
 * definition (TARGET_METRICS), so their dropdowns can never diverge.
 */

// The staff lookup is paginated by the API and capped at 100 rows per request;
// ask for the maximum page size and walk any remaining pages.
const STAFF_LOOKUP_PAGE_SIZE = 100

const emptyStaffForm = {
  section: '',
  user_id: '',
  metric: '',
  target_value: '',
  measurement_unit: '',
  start_date: '',
  end_date: '',
  frequency: 'Monthly',
  period: '',
}

const emptySectionForm = {
  section_id: '',
  metric: '',
  target_value: '',
  measurement_unit: '',
  start_date: '',
  end_date: '',
  frequency: 'Monthly',
  period: '',
}

const Field = ({ label, required, children }) => (
  <label className="block text-xs font-semibold text-slate-600">
    <span>{label}{required ? ' *' : ''}</span>
    <div className="mt-1">{children}</div>
  </label>
)

const LookupError = ({ message, onRetry }) => (
  <div className="flex flex-wrap items-center gap-2 rounded-xl border border-red-100 bg-red-50 px-3 py-2 text-xs text-red-700">
    <span>{message}</span>
    <Btn tone="white" type="button" onClick={onRetry}>Retry</Btn>
  </div>
)

export default function SetPerformanceTargetDialog({
  initialType = 'staff',
  allowStaff = true,
  allowSection = false,
  editTarget = null,
  onClose,
  onSaved,
}) {
  const editing = Boolean(editTarget)

  const [type, setType] = useState(() => {
    if (editing) return 'section'
    if (initialType === 'staff' && allowStaff) return 'staff'
    if (initialType === 'section' && allowSection) return 'section'
    return allowStaff ? 'staff' : 'section'
  })
  const [staffForm, setStaffForm] = useState(emptyStaffForm)
  const [sectionForm, setSectionForm] = useState(() => (
    editTarget
      ? {
          section_id: String(editTarget.section_id ?? ''),
          metric: editTarget.metric || '',
          target_value: String(editTarget.target_value ?? ''),
          measurement_unit: editTarget.measurement_unit || '',
          start_date: editTarget.start_date || '',
          end_date: editTarget.end_date || '',
          frequency: editTarget.frequency || 'Monthly',
          period: editTarget.period || '',
        }
      : emptySectionForm
  ))
  const [users, setUsers] = useState(allowStaff ? null : [])
  const [sections, setSections] = useState(allowSection ? null : [])
  const [usersError, setUsersError] = useState('')
  const [sectionsError, setSectionsError] = useState('')
  const [error, setError] = useState('')
  const [submitting, setSubmitting] = useState(false)

  const loadUsers = useCallback(() => {
    if (!allowStaff) return
    setUsersError('')
    setUsers(null)
    // GET /users returns a paginator under `data`, so the records are
    // unwrap(response).data.data. Never ask for more than the API cap (100)
    // and pull the remaining pages so the whole authorized roster is offered.
    const fetchPage = (page) => api.get('/users', {
      params: { per_page: STAFF_LOOKUP_PAGE_SIZE, page },
    }).then((response) => {
      const payload = unwrap(response)?.data
      if (Array.isArray(payload)) return { rows: payload, lastPage: 1 }
      return { rows: payload?.data || [], lastPage: Number(payload?.last_page || 1) }
    })

    const collect = async () => {
      const rows = []
      let page = 1
      let lastPage = 1
      do {
        const result = await fetchPage(page)
        rows.push(...result.rows)
        lastPage = result.lastPage
        page += 1
      } while (page <= lastPage)
      return rows
    }

    collect()
      .then((rows) => setUsers(rows))
      .catch((cause) => {
        setUsers([])
        setUsersError(errMsg(cause, 'Could not load the staff lookup.'))
      })
  }, [allowStaff])

  const loadSections = useCallback(() => {
    if (!allowSection) return
    setSectionsError('')
    setSections(null)
    api.get('/performance/sections')
      .then((response) => setSections(unwrap(response).data.sections || []))
      .catch((cause) => {
        setSections([])
        setSectionsError(errMsg(cause, 'Could not load your authorized sections.'))
      })
  }, [allowSection])

  useEffect(() => { loadUsers() }, [loadUsers])
  useEffect(() => { loadSections() }, [loadSections])

  const switchType = (next) => {
    if (editing) return
    if (next === 'staff' && !allowStaff) return
    if (next === 'section' && !allowSection) return
    setError('')
    setType(next)
  }

  const setStaff = (key) => (event) => setStaffForm((current) => ({ ...current, [key]: event.target.value }))
  const setSection = (key) => (event) => setSectionForm((current) => ({ ...current, [key]: event.target.value }))

  // Section targets may only use metrics the backend can actually measure for
  // the chosen section. The backend declares that set per section (from
  // StaffTarget::SECTION_METRICS), and it is applied to the same shared
  // TARGET_METRICS catalogue the staff form uses — never a second list.
  const sectionMetricValues = (sectionId) => {
    const list = sections || []
    if (!sectionId) return new Set(list.flatMap((section) => section.supported_metrics || []))
    const section = list.find((item) => String(item.id) === String(sectionId))
    return new Set(section?.supported_metrics || [])
  }

  const allowedSectionMetrics = sectionMetricValues(sectionForm.section_id)
  const sectionMetricGroups = Object.entries(TARGET_METRICS)
    .map(([group, items]) => [group, items.filter((metric) => allowedSectionMetrics.has(metric.value))])
    .filter(([, items]) => items.length > 0)

  const changeSection = (event) => {
    const sectionId = event.target.value
    const allowed = sectionMetricValues(sectionId)
    setSectionForm((current) => ({
      ...current,
      section_id: sectionId,
      metric: allowed.has(current.metric) ? current.metric : '',
    }))
  }

  const activeAllowed = type === 'staff' ? allowStaff : allowSection
  const lookupBlocked = type === 'staff'
    ? (users === null || Boolean(usersError))
    : (sections === null || Boolean(sectionsError))

  const submit = async (event) => {
    event.preventDefault()
    if (!activeAllowed) return
    setError('')
    setSubmitting(true)
    try {
      if (type === 'staff') {
        const payload = {
          user_id: Number(staffForm.user_id),
          metric: staffForm.metric,
          target_value: Number(staffForm.target_value),
          frequency: staffForm.frequency,
        }
        if (staffForm.section.trim()) payload.section = staffForm.section.trim()
        if (staffForm.measurement_unit.trim()) payload.measurement_unit = staffForm.measurement_unit.trim()
        if (staffForm.start_date) payload.start_date = staffForm.start_date
        if (staffForm.end_date) payload.end_date = staffForm.end_date
        if (staffForm.period.trim()) payload.period = staffForm.period.trim()
        await api.post('/targets', payload)
        onSaved && onSaved('staff')
      } else if (editing) {
        const payload = {
          metric: sectionForm.metric,
          target_value: Number(sectionForm.target_value),
          measurement_unit: sectionForm.measurement_unit.trim(),
          start_date: sectionForm.start_date,
          end_date: sectionForm.end_date,
          frequency: sectionForm.frequency,
        }
        if (sectionForm.period.trim()) payload.period = sectionForm.period.trim()
        await api.put(`/performance/section-targets/${editTarget.id}`, payload)
        onSaved && onSaved('section')
      } else {
        const payload = {
          section_id: Number(sectionForm.section_id),
          metric: sectionForm.metric,
          target_value: Number(sectionForm.target_value),
          measurement_unit: sectionForm.measurement_unit.trim(),
          start_date: sectionForm.start_date,
          end_date: sectionForm.end_date,
          frequency: sectionForm.frequency,
        }
        if (sectionForm.period.trim()) payload.period = sectionForm.period.trim()
        await api.post('/performance/section-targets', payload)
        onSaved && onSaved('section')
      }
    } catch (cause) {
      setError(errMsg(cause, type === 'staff' ? 'Could not create the staff target.' : 'Could not save the section target.'))
    } finally {
      setSubmitting(false)
    }
  }

  return (
    <div className="fixed inset-0 z-50 overflow-y-auto bg-black/40" onClick={onClose}>
      <div className="grid min-h-full place-items-center p-4" onClick={(event) => event.stopPropagation()}>
        <form
          onSubmit={submit}
          role="dialog"
          aria-modal="true"
          aria-label="Set Performance Target"
          className="w-full max-w-2xl overflow-hidden rounded-2xl bg-white shadow-xl"
        >
          <div className="flex items-center justify-between border-b border-slate-100 px-5 py-4">
            <div>
              <h2 className="font-bold text-navy-800">Set Performance Target</h2>
              <p className="text-xs text-slate-400">Choose whether this target belongs to an individual staff member or to a section.</p>
            </div>
            <button type="button" onClick={onClose} aria-label="Close dialog" className="px-2 text-2xl leading-none text-slate-400 hover:text-slate-600">×</button>
          </div>

          <div className="max-h-[70vh] space-y-4 overflow-y-auto px-5 py-4">
            {error && <ErrorBox error={{ message: error }} />}

            <fieldset className="rounded-xl border border-slate-200 bg-slate-50 p-3">
              <legend className="px-1 text-xs font-semibold text-slate-600">Target type</legend>
              <div className="grid gap-2 sm:grid-cols-2">
                <label className={`flex items-center gap-2 rounded-lg border px-3 py-2 text-sm ${type === 'staff' ? 'border-brand-400 bg-white font-semibold text-navy-800' : 'border-slate-200 bg-white text-slate-600'} ${allowStaff ? '' : 'opacity-50'}`}>
                  <input
                    type="radio"
                    name="target-type"
                    value="staff"
                    checked={type === 'staff'}
                    disabled={!allowStaff || editing}
                    onChange={() => switchType('staff')}
                  />
                  Individual Staff Target
                </label>
                <label className={`flex items-center gap-2 rounded-lg border px-3 py-2 text-sm ${type === 'section' ? 'border-brand-400 bg-white font-semibold text-navy-800' : 'border-slate-200 bg-white text-slate-600'} ${allowSection ? '' : 'opacity-50'}`}>
                  <input
                    type="radio"
                    name="target-type"
                    value="section"
                    checked={type === 'section'}
                    disabled={!allowSection || editing}
                    onChange={() => switchType('section')}
                  />
                  Section Target
                </label>
              </div>
            </fieldset>

            {type === 'staff' && (
              <>
                {usersError && <LookupError message={usersError} onRetry={loadUsers} />}
                <div className="grid gap-3 sm:grid-cols-2">
                  <Field label="Section">
                    <Input name="section" className="w-full" value={staffForm.section} onChange={setStaff('section')} placeholder="Optional — e.g. Enforcement" maxLength={60} />
                  </Field>
                  <Field label="Staff member" required>
                    <select
                      name="user_id"
                      required
                      disabled={users === null}
                      value={staffForm.user_id}
                      onChange={setStaff('user_id')}
                      className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"
                    >
                      <option value="">{users === null ? 'Loading staff…' : 'Select staff…'}</option>
                      {(users || []).map((user) => (
                        <option key={user.id} value={user.id}>{user.full_name}{user.email ? ` — ${user.email}` : ''}</option>
                      ))}
                    </select>
                  </Field>
                  <Field label="Performance metric" required>
                    <select
                      name="metric"
                      required
                      value={staffForm.metric}
                      onChange={setStaff('metric')}
                      className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"
                    >
                      <option value="">Select metric…</option>
                      {Object.entries(TARGET_METRICS).map(([group, items]) => (
                        <optgroup key={group} label={group}>
                          {items.map((metric) => <option key={metric.value} value={metric.value}>{metric.label}</option>)}
                        </optgroup>
                      ))}
                    </select>
                  </Field>
                  <Field label="Target value" required>
                    <Input name="target_value" className="w-full" type="number" min="0" step="0.01" required value={staffForm.target_value} onChange={setStaff('target_value')} placeholder="e.g. 40" />
                  </Field>
                  <Field label="Measurement unit">
                    <Input name="measurement_unit" className="w-full" value={staffForm.measurement_unit} onChange={setStaff('measurement_unit')} placeholder="e.g. bills / visits / USD" maxLength={50} />
                  </Field>
                  <Field label="Frequency">
                    <select name="frequency" value={staffForm.frequency} onChange={setStaff('frequency')} className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                      {TARGET_FREQUENCIES.map((frequency) => <option key={frequency}>{frequency}</option>)}
                    </select>
                  </Field>
                  <Field label="Target period start">
                    <Input name="start_date" className="w-full" type="date" value={staffForm.start_date} onChange={setStaff('start_date')} />
                  </Field>
                  <Field label="Target period end">
                    <Input name="end_date" className="w-full" type="date" value={staffForm.end_date} onChange={setStaff('end_date')} />
                  </Field>
                  <Field label="Period label">
                    <Input name="period" className="w-full" value={staffForm.period} onChange={setStaff('period')} placeholder="e.g. 2026 or 2026-03" maxLength={20} />
                  </Field>
                </div>
              </>
            )}

            {type === 'section' && (
              <>
                {sectionsError && <LookupError message={sectionsError} onRetry={loadSections} />}
                <div className="grid gap-3 sm:grid-cols-2">
                  <Field label="Section" required>
                    <select
                      name="section_id"
                      required
                      disabled={editing || sections === null}
                      value={sectionForm.section_id}
                      onChange={changeSection}
                      className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"
                    >
                      <option value="">{sections === null ? 'Loading sections…' : 'Select section'}</option>
                      {(sections || []).map((section) => <option key={section.id} value={section.id}>{section.name}</option>)}
                    </select>
                  </Field>
                  <Field label="Performance metric" required>
                    <select
                      name="metric"
                      required
                      value={sectionForm.metric}
                      onChange={setSection('metric')}
                      className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"
                    >
                      <option value="">{sectionForm.section_id ? 'Select metric…' : 'Select a section first'}</option>
                      {sectionMetricGroups.map(([group, items]) => (
                        <optgroup key={group} label={group}>
                          {items.map((metric) => <option key={metric.value} value={metric.value}>{metric.label}</option>)}
                        </optgroup>
                      ))}
                    </select>
                  </Field>
                  <Field label="Target value" required>
                    <Input name="target_value" className="w-full" type="number" min="0" step="0.01" required value={sectionForm.target_value} onChange={setSection('target_value')} />
                  </Field>
                  <Field label="Measurement unit" required>
                    <Input name="measurement_unit" className="w-full" required maxLength={50} value={sectionForm.measurement_unit} onChange={setSection('measurement_unit')} placeholder="e.g. bills" />
                  </Field>
                  <Field label="Target period start" required>
                    <Input name="start_date" className="w-full" type="date" required value={sectionForm.start_date} onChange={setSection('start_date')} />
                  </Field>
                  <Field label="Target period end" required>
                    <Input name="end_date" className="w-full" type="date" required value={sectionForm.end_date} onChange={setSection('end_date')} />
                  </Field>
                  <Field label="Frequency">
                    <select name="frequency" value={sectionForm.frequency} onChange={setSection('frequency')} className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                      {TARGET_FREQUENCIES.map((frequency) => <option key={frequency}>{frequency}</option>)}
                    </select>
                  </Field>
                  <Field label="Period label">
                    <Input name="period" className="w-full" maxLength={20} value={sectionForm.period} onChange={setSection('period')} placeholder="Optional" />
                  </Field>
                </div>
                <p className="text-[11px] text-slate-400">
                  Section metrics are limited to indicators with a verified section-level achievement calculation for the selected section.
                </p>
              </>
            )}
          </div>

          <div className="flex flex-wrap items-center justify-between gap-2 border-t border-slate-100 bg-slate-50/60 px-5 py-4">
            <p className="text-[11px] text-slate-400">
              {type === 'staff'
                ? 'The target is attributed to the selected staff member and awaits approval.'
                : 'The section target is recorded as a draft and awaits approval.'}
            </p>
            <div className="flex gap-2">
              <Btn type="button" tone="white" onClick={onClose}>Cancel</Btn>
              <Btn type="submit" disabled={submitting || !activeAllowed || lookupBlocked}>
                {submitting ? 'Saving…' : 'Save target'}
              </Btn>
            </div>
          </div>
        </form>
      </div>
    </div>
  )
}

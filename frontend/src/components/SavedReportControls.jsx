import { useEffect, useState } from 'react'
import api, { unwrap, errMsg } from '../api'
import { Btn, ErrorBox, Input } from '../ui'

export default function SavedReportControls({ reportType, reportKey, configuration, onApply }) {
  const [savedReports, setSavedReports] = useState([])
  const [name, setName] = useState('')
  const [selectedId, setSelectedId] = useState('')
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)

  const refresh = () => api.get('/reports/saved', { params: { report_type: reportType, report_key: reportKey } })
    .then((response) => setSavedReports(unwrap(response).data))
    .catch((cause) => setError(errMsg(cause, 'Unable to load saved reports.')))

  useEffect(() => {
    let active = true
    api.get('/reports/saved', { params: { report_type: reportType, report_key: reportKey } })
      .then((response) => {
        if (active) setSavedReports(unwrap(response).data)
      })
      .catch((cause) => {
        if (active) setError(errMsg(cause, 'Unable to load saved reports.'))
      })

    return () => { active = false }
  }, [reportType, reportKey])

  const save = async () => {
    setBusy(true)
    setError('')
    try {
      const response = await api.post('/reports/saved', {
        name: name.trim(),
        report_type: reportType,
        report_key: reportKey,
        configuration,
      })
      const item = unwrap(response).data
      await refresh()
      setSelectedId(String(item.id))
      setName('')
    } catch (cause) {
      setError(errMsg(cause, 'Unable to save this report.'))
    } finally {
      setBusy(false)
    }
  }

  const remove = async () => {
    if (!selectedId) return
    setBusy(true)
    setError('')
    try {
      await api.delete(`/reports/saved/${selectedId}`)
      setSavedReports((current) => current.filter((item) => String(item.id) !== selectedId))
      setSelectedId('')
    } catch (cause) {
      setError(errMsg(cause, 'Unable to delete this saved report.'))
    } finally {
      setBusy(false)
    }
  }

  const selected = savedReports.find((item) => String(item.id) === selectedId)

  return (
    <div className="flex flex-wrap items-center gap-2">
      <Input aria-label="Saved report name" className="w-40" maxLength={100}
        placeholder="Name this view" value={name} onChange={(event) => setName(event.target.value)} />
      <Btn tone="white" onClick={save} disabled={busy || !name.trim()}>
        {busy ? 'Saving…' : 'Save view'}
      </Btn>
      <select aria-label="Saved reports" value={selectedId} onChange={(event) => setSelectedId(event.target.value)}
        className="px-3 py-2 border border-slate-300 rounded-xl text-sm bg-white max-w-48">
        <option value="">Saved views…</option>
        {savedReports.map((item) => <option key={item.id} value={item.id}>{item.name}</option>)}
      </select>
      <Btn tone="white" onClick={() => selected && onApply(selected.configuration)} disabled={!selected || busy}>
        Load
      </Btn>
      <Btn tone="white" onClick={remove} disabled={!selected || busy}>
        Delete
      </Btn>
      {error && <div className="w-full"><ErrorBox error={error} /></div>}
    </div>
  )
}

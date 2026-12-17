import { useEffect, useState } from 'react'
import { Link, useLocation, useParams } from 'react-router-dom'
import api, { unwrap, errMsg } from '../api'
import { Badge, Card, ErrorBox, PageTitle, Spinner, fmtDate, fmtTime } from '../ui'

function Field({ label, value }) {
  return (
    <div className="min-w-0">
      <div className="text-[11px] uppercase tracking-wider text-slate-400">{label}</div>
      <div className="mt-1 text-sm font-medium text-slate-700 break-words">{value || '—'}</div>
    </div>
  )
}

export default function TaskDetail() {
  const { id } = useParams()
  const location = useLocation()
  const [task, setTask] = useState(null)
  const [error, setError] = useState(null)
  const backTo = typeof location.state?.from === 'string'
    && location.state.from.startsWith('/')
    && !location.state.from.startsWith('//')
    ? location.state.from
    : '/drill/tasks'

  useEffect(() => {
    let active = true
    setTask(null)
    setError(null)
    api.get(`/tasks/${id}`)
      .then((response) => {
        if (active) setTask(unwrap(response).data)
      })
      .catch((ex) => {
        if (active) setError({ message: errMsg(ex, 'Could not load this task.') })
      })

    return () => { active = false }
  }, [id])

  if (error) {
    return (
      <div className="space-y-4">
        <Link to={backTo} className="text-sm font-semibold text-brand-700 hover:text-brand-900">← Back to task results</Link>
        <ErrorBox error={error} />
      </div>
    )
  }
  if (!task) return <Spinner label="Loading task…" />

  return (
    <div className="space-y-4">
      <Link to={backTo} className="text-sm font-semibold text-brand-700 hover:text-brand-900">← Back to task results</Link>
      <PageTitle sub={`${task.task_type || 'Task'} · ${task.section || 'No section'}`}>
        {task.task_reference || `Task ${task.id}`}
      </PageTitle>

      <Card title="Task and workflow">
        <div className="grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
          <Field label="Task type" value={task.task_type} />
          <Field label="Section" value={task.section} />
          <div>
            <div className="text-[11px] uppercase tracking-wider text-slate-400">Status</div>
            <div className="mt-1"><Badge>{task.status || 'Unknown'}</Badge></div>
          </div>
          <Field label="Workflow stage" value={task.stage} />
          <Field label="Assigned officer" value={task.assigned_to} />
          <Field label="Assigned by" value={task.assigned_by} />
          <Field label="Due date" value={fmtDate(task.due_date)} />
          <Field label="Started" value={fmtTime(task.started_at)} />
          <Field label="Completed" value={fmtTime(task.completed_at)} />
          <Field label="Created" value={fmtTime(task.created_at)} />
          <Field label="Record type" value={task.reference_type} />
          <Field label="Record ID" value={task.reference_id} />
        </div>
        {task.remarks && (
          <div className="mt-5 border-t border-slate-100 pt-4">
            <div className="text-[11px] uppercase tracking-wider text-slate-400">Task description / remarks</div>
            <p className="mt-1 text-sm text-slate-700 whitespace-pre-wrap">{task.remarks}</p>
          </div>
        )}
      </Card>

      {task.bill && (
        <Card title="Linked RETD bill record">
          <div className="grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
            <Field label="Document number" value={task.bill.document_number} />
            <Field label="Property ID" value={task.bill.property_id} />
            <Field label="Taxpayer" value={task.bill.taxpayer_name} />
            <Field label="Property address" value={task.bill.property_address} />
            <Field label="Bill case status" value={task.bill.case_status} />
            <Field label="Bill payment status" value={task.bill.payment_status} />
          </div>
          <p className="mt-4 text-xs text-slate-500">
            Task completion and bill payment are separate workflow measures.
          </p>
        </Card>
      )}
    </div>
  )
}

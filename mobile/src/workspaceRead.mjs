function recordIdFromKey(cacheKey, marker) {
  const match = new RegExp(`(?:^|:)${marker}:(\\d+)(?:$|:)`).exec(String(cacheKey || ''))
  return match?.[1] || null
}

export function mergeWorkspaceRecords(previous, incoming, authorizedIds = null) {
  const records = new Map((previous || []).map((record) => [String(record?.id), record]))
  for (const record of incoming || []) records.set(String(record?.id), record)
  const allowed = authorizedIds == null ? null : new Set(authorizedIds.map(String))
  return [...records.values()].filter((record) => allowed === null || allowed.has(String(record?.id)))
}

export function selectWorkspaceRead(module, cacheKey, payload, userId) {
  if (module === 'organization') return payload && typeof payload === 'object' ? payload : null
  if (!Array.isArray(payload)) return null

  const detailId = recordIdFromKey(cacheKey, 'detail')
  if (detailId) return payload.find((record) => String(record?.id) === detailId) || null

  if (module === 'tasks' && String(cacheKey).includes(':queue:')) return null
  if (module === 'tasks') {
    const key = String(cacheKey)
    const sectionWorkspace = /:(enforcement|account|valuation):assigned:/.exec(key)?.[1]
    const workspaceTypes = {
      enforcement: new Set(['Bill Delivery', 'Payment Follow-up', 'Enforcement Visit']),
      account: new Set(['Account & Record Processing', 'Account & Record Manager Review', 'Discovery Review']),
      valuation: new Set(['Valuation', 'Valuation Review', 'Valuation Manager Review']),
    }
    const accountList = key.includes(':account-tasks:')
    let rows = sectionWorkspace
      ? payload.filter((record) => workspaceTypes[sectionWorkspace].has(record?.task_type))
      : accountList
        ? payload.filter((record) => workspaceTypes.account.has(record?.task_type)
          && String(record?.assigned_to_id) === String(userId))
      : payload
    if (sectionWorkspace || key.includes(':status_group:')) {
      rows = rows.filter((record) => String(record?.assigned_to_id) === String(userId))
    }
    const group = /:status_group:([^:]+)$/.exec(key)?.[1]
    if (group) {
      const completed = new Set(['Resolved', 'Closed', 'Paid', 'Partially Paid'])
      rows = rows.filter((record) => {
        const status = String(record?.status || '')
        if (group === 'all') return true
        if (group === 'completed') return completed.has(status)
        if (group === 'active') return !completed.has(status)
        if (group === 'pending') return !completed.has(status) && status !== 'Escalated'
        if (group === 'escalated') return status === 'Escalated'
        if (group === 'overdue') {
          const deadlineStatus = record?.deadline_status
          return !completed.has(status)
            && (deadlineStatus?.is_overdue === true
              || String(deadlineStatus?.status || deadlineStatus || '').toLowerCase() === 'overdue')
        }
        return false
      })
    }
    return rows
  }
  if (module === 'valuations') {
    const match = /:status:([^:]+):query:(.*)$/.exec(String(cacheKey))
    if (!match) return payload
    const [, status, query] = match
    const stages = {
      'Assigned': ['Assigned'],
      'Assessment in Progress': ['Assessment in Progress'],
      'Awaiting Review': ['Submitted to Manager', 'Under Manager Review'],
      'Awaiting AC': ['Submitted to AC', 'Awaiting AC Approval'],
      'Awaiting Account & Record': ['AC Approved', 'Sent to Account & Record', 'Registered'],
      'Returned for Correction': ['Returned for Correction', 'AC Returned', 'AC Rejected'],
      'Completed': ['Completed'],
    }
    return payload.filter((record) => (status === 'All' || (stages[status] || [status]).includes(record?.status))
      && (!query || [record?.valuation_reference, record?.document_number, record?.source_reference, record?.property_address, record?.owner_name, record?.tin, record?.property_id]
        .some((value) => String(value || '').toLowerCase().includes(query.toLowerCase()))))
  }
  if (module === 'visits') {
    const billId = recordIdFromKey(cacheKey, 'bill')
    return billId ? payload.filter((record) => String(record?.bill_id) === billId) : null
  }
  if (module === 'gps') {
    const match = /:submissions:([^:]+)$/.exec(String(cacheKey || ''))
    if (match) return payload.filter((record) =>
      String(record?.property_id) === match[1] && String(record?.captured_by) === String(userId))
    if (String(cacheKey).includes(':context:')) return null
    return null
  }
  if (module === 'bills' && String(cacheKey).includes(':logged-by:')) {
    return payload.filter((record) => String(record?.account_staff_id) === String(userId))
  }
  if (module === 'bills' && String(cacheKey).includes(':lookup:')) {
    const [, propertyId, taxPeriod] = /:lookup:([^:]+):([^:]+)$/.exec(String(cacheKey)) || []
    if (!propertyId) return null
    const matches = payload.filter((record) =>
        [record?.property_id, record?.source_reference, record?.source_reference_id].some((value) => String(value || '').toUpperCase() === propertyId.toUpperCase())
        && (!taxPeriod || String(record?.tax_period) === taxPeriod))
    return matches.length ? matches : null
  }

  return payload
}

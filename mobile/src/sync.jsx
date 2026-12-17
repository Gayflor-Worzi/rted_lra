import { createContext, useContext, useEffect, useState, useCallback, useRef } from 'react'
import NetInfo from '@react-native-community/netinfo'
import api from './api'
import {
  getDb,
  outboxById,
  outboxAll,
  outboxUnsolved,
  outboxStatusCounts,
  outboxMarkSyncing,
  outboxMarkPending,
  outboxMarkSynced,
  outboxMarkFailed,
  outboxPruneSynced,
  enqueue,
  enqueueBundle,
  enqueueDependent,
  kvGet,
  kvSet,
  readReadCache,
  persistWorkspaceSync,
  getOfflineEvidenceFileStats,
} from './db'
import { hasSyncIdentity } from './outboxStore.mjs'
import { authorizationFailureMessage } from './outboxStatus.mjs'
import { mergeWorkspaceRecords } from './workspaceRead.mjs'
import { reconcileOfflineEvidence, synchronizeEvidenceFiles } from './offlineEvidence'
import { useAuth } from './auth'

const SyncCtx = createContext(null)

// Module-level re-entry lock. React state (`syncing`) lags a beat behind the
// actual loop, so two rapid processOutbox calls could otherwise both pass the
// `if (syncing) return` guard and interleave. Combined with the serialized DB
// mutex in db.js this guarantees a single outbox flush at a time.
let flushing = false

const KIND_URL = {
  visit: () => '/enforcement-visits',
  activity: (payload) => `/tasks/${payload.task_id}/enforcement-activities`,
  discovery: () => '/discoveries',
  valuation: () => '/valuations',
  receipt: () => '/enforcement/submit-receipt',
  action: (payload) => `/enforcement-assignments/${payload.assignment_id}/action`,
  evidence: () => '/evidence/photos',
  gps_certify: () => '/gps/certify',
  engagement: (payload) => `/tasks/${payload.task_id}/engagements`,
  notification_read: (payload) => `/notifications/${payload.notification_id}/read`,
  notification_read_all: () => '/notifications/read-all',
  bill_amendment: (payload) => `/property-bills/${payload.bill_id}/amend`,
  discovery_update: (payload) => `/discoveries/${payload.discovery_id}`,
}

const KIND_METHOD = {
  discovery_update: 'put',
}

// Rows stuck mid-flush for longer than this (a crash right after a row was
// marked syncing, before its response could be written) are treated as
// never-sent and revived instead of being skipped forever.
const STALE_SYNCING_MS = 5 * 60 * 1000

function syncingIsStale(updatedAt) {
  if (!updatedAt) return true
  const t = Date.parse(String(updatedAt).replace(' ', 'T') + (String(updatedAt).endsWith('Z') ? '' : 'Z'))
  if (Number.isNaN(t)) return true
  return Date.now() - t > STALE_SYNCING_MS
}

/**
 * Push one queued row to the server. Returns { ok } on success (including a
 * server-side idempotent replay) or { ok:false, offline, message } on failure.
 * Failed rows are kept locally with attempts + last_error so retries are
 * possible and data is never silently lost.
 */
async function attemptRow(row, ownerUserId, authToken, isCurrentSession) {
  if (String(row.owner_user_id) !== String(ownerUserId)) {
    return { ok: false, offline: false, message: 'Submission belongs to a different account and was not sent.' }
  }
  if (!isCurrentSession()) {
    return { ok: false, offline: false, message: 'Account changed; submission was not sent.' }
  }

  let payload = {}
  try {
    payload = JSON.parse(row.payload)
  } catch {}

  // Children (evidence photos) must wait for their parent's server id. Defer
  // without touching retry counts — the next flush resolves the parent first.
  if (row.parent_transaction_id) {
    const serverId = await kvGet(`svc:${ownerUserId}:${row.parent_transaction_id}`)
    if (!serverId) {
      await outboxMarkPending(row.id, ownerUserId)
      return { ok: true, deferred: true }
    }
    payload[payload._parent_field || 'discovery_id'] = Number(serverId)
    delete payload._parent_field
  }

  const attempts = (row.attempts || 0) + 1
  if (!(await outboxMarkSyncing(row.id, attempts, ownerUserId))) {
    return { ok: false, offline: false, message: 'Submission is no longer available for this account.' }
  }
  if (!isCurrentSession()) {
    await outboxMarkPending(row.id, ownerUserId)
    return { ok: false, offline: false, message: 'Account changed; submission was not sent.' }
  }

  const url = KIND_URL[row.kind] ? KIND_URL[row.kind](payload) : null
  if (row.kind === 'action') {
    const message = 'Workflow and assignment decisions require live server authorization and were not replayed offline.'
    await outboxMarkFailed(row.id, message, ownerUserId)
    return { ok: false, offline: false, message }
  }
  if (!url) {
    await outboxMarkFailed(row.id, `Unknown sync kind: ${row.kind}`, ownerUserId)
    // Terminal for this row, but NOT a transport failure — the queue must keep
    // flushing so a single unrecognized kind can never stall later records.
    return { ok: false, offline: false, message: `Unknown sync kind: ${row.kind}` }
  }

  try {
    const method = KIND_METHOD[row.kind] || 'post'
    const res = await api[method](url, payload, {
      headers: { Authorization: `Bearer ${authToken}` },
      authUserId: ownerUserId,
    })
    const responseData = res?.data?.data
    const serverId = row.kind === 'activity'
      ? (responseData?.visit_id || responseData?.id)
      : responseData?.id
    if (['discovery', 'valuation', 'visit', 'activity'].includes(row.kind) && serverId) {
      await kvSet(`svc:${ownerUserId}:${row.local_transaction_id}`, String(serverId))
    }
    await outboxMarkSynced(row.id, ownerUserId, serverId, responseData || null)
    return { ok: true }
  } catch (err) {
    const status = err?.response?.status
    const responseMessage = err?.response?.data?.message || err?.message || 'Sync failed'
    const message = authorizationFailureMessage(status, responseMessage)
    await outboxMarkFailed(row.id, message, ownerUserId)
    // A server rejection (validation/business rule) is terminal for this row but
    // the rest of the queue should still flush. A transport failure means the
    // device is offline — stop the loop rather than hammering the network.
    return { ok: false, offline: !status, message }
  }
}

export function SyncProvider({ children }) {
  const { user, token, sessionVersion, isSessionCurrent, validateSession } = useAuth()
  const userId = user?.id == null ? null : String(user.id)
  const sessionRef = useRef(null)
  sessionRef.current = { userId, token, sessionVersion }
  const [countsState, setCountsState] = useState({ userId: null, counts: { pending: 0, syncing: 0, synced: 0, failed: 0, total: 0 } })
  const [syncing, setSyncing] = useState(false)
  const [workspaceStatus, setWorkspaceStatus] = useState({ status: 'idle', downloaded: 0, available: 0, conflicts: null, lastSuccess: null })

  useEffect(() => {
    let active = true
    if (userId == null) {
      setWorkspaceStatus({ status: 'idle', downloaded: 0, available: 0, conflicts: null, lastSuccess: null })
      return () => { active = false }
    }
    kvGet(`workspace_status:${userId}`).then((stored) => {
      if (!active || !stored) return
      let status = JSON.parse(stored)
      if (status?.status === 'in_progress') {
        status = {
          ...status,
          status: 'partial',
          message: 'The previous synchronization was interrupted; retry to complete it.',
        }
        kvSet(`workspace_status:${userId}`, JSON.stringify(status)).catch((error) => {
          console.warn('Could not persist the interrupted workspace synchronization status.', error)
        })
      }
      if (status && typeof status === 'object') setWorkspaceStatus(status)
    }).catch((error) => {
      console.warn('Could not restore the last workspace synchronization status.', error)
    })
    return () => { active = false }
  }, [userId])

  const refreshCounts = useCallback(async () => {
    if (userId == null) {
      setCountsState({ userId: null, counts: { pending: 0, syncing: 0, synced: 0, failed: 0, total: 0 } })
      return
    }
    await getDb()
    setCountsState({ userId, counts: await outboxStatusCounts(userId) })
  }, [userId])

  useEffect(() => {
    refreshCounts()
    if (userId != null) outboxPruneSynced(userId, 30)
  }, [refreshCounts, userId])

  const downloadWorkspace = useCallback(async (accountId, accountToken) => {
    await getDb()
    const cursorKey = `workspace_cursor:${accountId}`
    let cursor = await kvGet(cursorKey)
    const cacheModules = ['tasks', 'task_detail', 'discoveries', 'valuations', 'visits', 'bills', 'gps', 'notices', 'evidence', 'organization']
    const priorCache = {}
    if (cursor) {
      const cached = await Promise.all(cacheModules.map((module) => readReadCache(module, 'workspace', accountId)))
      cacheModules.forEach((module, index) => { priorCache[module] = cached[index] })
      if (cached.some((item) => item?.status !== 'cached')) cursor = null
    }
    setWorkspaceStatus((state) => ({ ...state, status: 'in_progress', message: null }))
    let page = 1
    let snapshot = null
    let latest = null
    const records = {
      tasks: [],
      discoveries: [],
      valuations: [],
      visits: [],
      bills: [],
      gps: [],
      notices: [],
      evidence: [],
    }
    let activeTaskIds = new Set()
    let hasMore = true
    let authorizedIds = null
    let authorizationHash = null
    while (hasMore) {
      if (page > 10000) throw new Error('Workspace pagination exceeded the safety limit.')
      const response = await api.get('/sync/workspace', {
        params: { ...(cursor ? { cursor } : {}), ...(snapshot ? { snapshot } : {}), page, per_page: 100 },
        headers: { Authorization: `Bearer ${accountToken}` },
        authUserId: accountId,
      })
      const data = response?.data?.data
      if (!data?.cursor
        || data.page !== page
        || !data.has_more
        || !data.authorization_hash
        || !Array.isArray(data.active_task_ids)
        || (page === 1 && (!data.authorized_ids
          || typeof data.authorized_ids !== 'object'
          || Object.values(data.authorized_ids).some((ids) => !Array.isArray(ids))))) {
        throw new Error('Workspace synchronization response was incomplete.')
      }
      if (Object.keys(records).some((module) => !Array.isArray(data[module]) || typeof data.has_more[module] !== 'boolean')) {
        throw new Error('Workspace synchronization response contained an invalid page.')
      }
      if (snapshot && data.cursor !== snapshot) throw new Error('Workspace snapshot changed during pagination.')
      if (authorizationHash && authorizationHash !== data.authorization_hash) {
        throw new Error('Workspace assignments changed during synchronization. Retry to refresh the authorized workspace.')
      }
      authorizationHash = data.authorization_hash
      snapshot = data.cursor
      latest = data
      if (page === 1) authorizedIds = data.authorized_ids
      for (const module of Object.keys(records)) {
        const rows = module === 'notices'
          ? (data[module] || []).filter((item) => !String(item?.type || '').toLowerCase().includes('payment'))
          : (data[module] || [])
        records[module].push(...rows)
      }
      activeTaskIds = new Set((data.active_task_ids || []).map(String))
      hasMore = Object.values(data.has_more).some(Boolean)
      page += 1
    }

    const mergedModules = {}
    for (const [module, incoming] of Object.entries(records)) {
      const prior = cursor ? priorCache[module] : null
      const previous = prior?.status === 'cached' && Array.isArray(prior.data) ? prior.data : []
      mergedModules[module] = mergeWorkspaceRecords(previous, incoming, authorizedIds?.[module])
    }
    mergedModules.tasks = mergedModules.tasks.filter((record) => activeTaskIds.has(String(record?.id)))
    const priorTaskDetails = cursor && priorCache.task_detail?.status === 'cached' && Array.isArray(priorCache.task_detail.data)
      ? priorCache.task_detail.data
      : []
    mergedModules.task_detail = mergeWorkspaceRecords(priorTaskDetails, records.tasks, authorizedIds?.tasks)
      .filter((record) => activeTaskIds.has(String(record?.id)))
    const priorLookups = cursor ? priorCache.organization : null
    mergedModules.organization = {
      ...(priorLookups?.status === 'cached' && priorLookups.data && typeof priorLookups.data === 'object' ? priorLookups.data : {}),
      ...(latest.lookups || {}),
    }
    const downloaded = Object.values(records).reduce((sum, rows) => sum + rows.length, 0)
    const available = Object.values(mergedModules).reduce((sum, value) => sum + (Array.isArray(value) ? value.length : 0), 0)
    const lastSuccess = await kvGet(`workspace_last_success:${accountId}`)
    const previousEvidenceSuccess = await kvGet(`workspace_evidence_last_success:${accountId}`)
    const status = {
      status: 'in_progress',
      downloaded,
      available,
      conflicts: null,
      lastSuccess,
      mode: latest.mode,
      evidence: records.evidence.length,
      evidenceFiles: { available: 0, downloaded: 0, unchanged: 0, failed: 0, failures: [] },
      uploaded: 0,
      failed: 0,
      pending: 0,
    }
    await persistWorkspaceSync(accountId, mergedModules, snapshot, lastSuccess, status)
    const evidenceRecords = [
      ...mergedModules.evidence,
      ...mergedModules.discoveries.flatMap((discovery) => discovery?.evidence || []),
    ]
    await reconcileOfflineEvidence(evidenceRecords, accountId)
    status.evidenceFiles = await synchronizeEvidenceFiles(evidenceRecords, accountId, accountToken)
    const fileStats = await getOfflineEvidenceFileStats(accountId)
    status.evidenceFiles.stored = Number(fileStats?.stored_files || 0)
    status.evidenceFiles.storageBytes = Number(fileStats?.storage_bytes || 0)
    status.evidenceFiles.pending = Math.max(
      status.evidenceFiles.failed,
      status.evidenceFiles.available - status.evidenceFiles.stored,
    )
    status.evidenceFiles.lastSuccess = status.evidenceFiles.pending === 0
      ? new Date().toISOString()
      : previousEvidenceSuccess
    if (status.evidenceFiles.pending === 0) {
      await kvSet(`workspace_evidence_last_success:${accountId}`, status.evidenceFiles.lastSuccess)
    }
    setWorkspaceStatus(status)
    return status
  }, [])

  const processOutbox = useCallback(async ({ quiet } = {}) => {
    if (flushing) return
    const accountId = userId
    const accountToken = token
    const accountVersion = sessionVersion
    if (!hasSyncIdentity(accountId, accountToken)) {
      return { ok: false, offline: false, message: 'An authenticated account is required to synchronize submissions.' }
    }
    const isCurrentSession = () => {
      const current = sessionRef.current
      return isSessionCurrent(accountId, accountToken, accountVersion)
        && current?.userId === accountId
        && current?.token === accountToken
        && current?.sessionVersion === accountVersion
    }
    flushing = true
    setSyncing(true)
    let result = { ok: true }
    let downloadStatus = null
    let uploaded = 0
    let failed = 0
    try {
      const network = await NetInfo.fetch()
      if (network.isConnected !== true || network.isInternetReachable === false) {
        const status = { ...workspaceStatus, status: 'failed', message: 'Device is offline.' }
        setWorkspaceStatus(status)
        await kvSet(`workspace_status:${accountId}`, JSON.stringify(status))
        return { ok: false, offline: true, message: 'Device is offline.' }
      }
      if (!(await validateSession())) {
        const message = 'Session could not be revalidated; queued records were not sent.'
        const status = { ...workspaceStatus, status: 'failed', message }
        setWorkspaceStatus(status)
        await kvSet(`workspace_status:${accountId}`, JSON.stringify(status))
        return { ok: false, offline: false, message }
      }
      if (!isCurrentSession()) {
        return { ok: false, offline: false, message: 'Account changed; queued records were not sent.' }
      }

      try {
        downloadStatus = await downloadWorkspace(accountId, accountToken)
      } catch (err) {
        const message = err?.response?.data?.message || err?.message || 'Workspace download failed'
        const stored = await kvGet(`workspace_status:${accountId}`)
        const previous = stored ? JSON.parse(stored) : workspaceStatus
        const failedStatus = { ...previous, status: 'failed', message }
        setWorkspaceStatus(failedStatus)
        await kvSet(`workspace_status:${accountId}`, JSON.stringify(failedStatus))
        result = { ok: false, offline: !err?.response?.status, message }
        if (!err?.response?.status) return result
      }

      const rows = await outboxUnsolved(accountId)
      for (const row of rows) {
        if (!isCurrentSession()) {
          result = { ok: false, offline: false, message: 'Account changed; queued records were not sent.' }
          break
        }
        if (row.status === 'syncing') {
          if (!syncingIsStale(row.updated_at)) continue
          // Marooned mid-flight (app/device died between marking syncing and the
          // response). Revive so the next flush gives it another try.
          await outboxMarkPending(row.id, accountId)
        }
        const res = await attemptRow(row, accountId, accountToken, isCurrentSession)
        if (res.ok && !res.deferred) uploaded += 1
        if (!res.ok) failed += 1
        if (!res.ok) {
          result = res
          if (res.offline || !isCurrentSession()) break
        }
      }
    } finally {
      flushing = false
      setSyncing(false)
      await refreshCounts()
    }
    const remaining = userId == null ? { pending: 0, syncing: 0, failed: 0 } : await outboxStatusCounts(userId)
    const pendingTransactions = remaining.pending + remaining.syncing + remaining.failed
    const evidenceFailed = Number(downloadStatus?.evidenceFiles?.failed || 0)
    const evidencePending = Number(downloadStatus?.evidenceFiles?.pending || 0)
    const fullySuccessful = result.ok && pendingTransactions === 0 && evidencePending === 0
    const lastSuccess = fullySuccessful
      ? new Date().toISOString()
      : downloadStatus?.lastSuccess || workspaceStatus.lastSuccess || null
    const finalStatus = {
      ...(downloadStatus || workspaceStatus),
      status: !result.ok && !downloadStatus ? 'failed' : fullySuccessful ? 'successful' : 'partial',
      uploaded,
      failed,
      pending: pendingTransactions,
      lastSuccess,
      message: result.ok
        ? evidencePending > 0
          ? `${evidencePending} evidence file${evidencePending === 1 ? '' : 's'} remain pending; ${evidenceFailed} failed verification or download. Retry synchronization.`
          : pendingTransactions > 0 ? 'Some transactions remain pending synchronization.' : null
        : result.message || downloadStatus?.message || null,
    }
    setWorkspaceStatus(finalStatus)
    if (userId != null) {
      await kvSet(`workspace_status:${userId}`, JSON.stringify(finalStatus))
      if (fullySuccessful) await kvSet(`workspace_last_success:${userId}`, lastSuccess)
    }
    const finalResult = fullySuccessful
      ? { ok: true }
      : result.ok ? { ok: false, offline: false, message: finalStatus.message } : result
    if (finalResult.ok && !quiet) return { ok: true }
    return finalResult
  }, [downloadWorkspace, isSessionCurrent, refreshCounts, sessionVersion, token, userId, validateSession, workspaceStatus])

  useEffect(() => {
    const unsub = NetInfo.addEventListener((state) => {
      if (state.isConnected) processOutbox({ quiet: true })
    })
    return unsub
  }, [processOutbox])

  /** Push a single row (per-record "Sync Now" / retry) without touching the rest. */
  const retryRow = useCallback(async (id) => {
    if (flushing) { await refreshCounts(); return { ok: false, message: 'Sync already in progress.' } }
    const accountId = userId
    const accountToken = token
    const accountVersion = sessionVersion
    if (!hasSyncIdentity(accountId, accountToken)) {
      return { ok: false, message: 'An authenticated account is required to synchronize submissions.' }
    }
    const isCurrentSession = () => {
      const current = sessionRef.current
      return isSessionCurrent(accountId, accountToken, accountVersion)
        && current?.userId === accountId
        && current?.token === accountToken
        && current?.sessionVersion === accountVersion
    }
    flushing = true
    setSyncing(true)
    try {
      const network = await NetInfo.fetch()
      if (network.isConnected !== true || network.isInternetReachable === false) {
        return { ok: false, offline: true, message: 'Device is offline.' }
      }
      if (!(await validateSession())) {
        return { ok: false, offline: false, message: 'Session could not be revalidated; queued records were not sent.' }
      }
      if (!isCurrentSession()) return { ok: false, message: 'Account changed; queued record was not sent.' }
      const row = await outboxById(id, accountId)
      if (!row) return { ok: false, message: 'Record no longer queued.' }
      return await attemptRow(row, accountId, accountToken, isCurrentSession)
    } finally {
      flushing = false
      setSyncing(false)
      await refreshCounts()
    }
  }, [isSessionCurrent, refreshCounts, sessionVersion, token, userId, validateSession])

  const queueAndFlush = async (kind, payload) => {
    if (userId == null) throw new Error('Sign in before saving an offline submission.')
    await getDb()
    const localTransactionId = await enqueue(userId, kind, payload)
    await refreshCounts()
    const net = await NetInfo.fetch()
    const syncResult = net.isConnected
      ? await processOutbox({ quiet: true })
      : { ok: false, offline: true }
    const rows = await outboxAll(userId)
    const row = rows.find((item) => item.local_transaction_id === localTransactionId)
    let serverResponse = null
    try { serverResponse = row?.server_response_json ? JSON.parse(row.server_response_json) : null } catch {}
    return {
      localTransactionId,
      outboxId: row?.id ?? null,
      status: row?.status ?? 'pending',
      serverEntityId: row?.server_entity_id ?? null,
      serverResponse,
      lastError: row?.last_error ?? null,
      syncResult,
    }
  }

  const queueBundleAndFlush = async (kind, payload, children = []) => {
    if (userId == null) throw new Error('Sign in before saving an offline submission.')
    await getDb()
    const localTransactionId = await enqueueBundle(userId, kind, payload, children)
    await refreshCounts()
    const net = await NetInfo.fetch()
    const syncResult = net.isConnected
      ? await processOutbox({ quiet: true })
      : { ok: false, offline: true }
    const rows = await outboxAll(userId)
    const relatedRows = rows.filter((item) =>
      item.local_transaction_id === localTransactionId || item.parent_transaction_id === localTransactionId,
    )
    const row = relatedRows.find((item) => item.local_transaction_id === localTransactionId)
    let serverResponse = null
    try { serverResponse = row?.server_response_json ? JSON.parse(row.server_response_json) : null } catch {}
    return {
      localTransactionId,
      outboxId: row?.id ?? null,
      status: row?.status ?? 'pending',
      serverEntityId: row?.server_entity_id ?? null,
      serverResponse,
      allSynced: relatedRows.length === children.length + 1 && relatedRows.every((item) => item.status === 'synced'),
      lastError: relatedRows.find((item) => item.last_error)?.last_error ?? null,
      syncResult,
    }
  }

  const enqueueForUser = useCallback((kind, payload) => {
    if (userId == null) throw new Error('Sign in before saving an offline submission.')
    return enqueue(userId, kind, payload)
  }, [userId])
  const enqueueDependentForUser = useCallback((kind, payload, parentTransactionId) => {
    if (userId == null) throw new Error('Sign in before saving an offline submission.')
    return enqueueDependent(userId, kind, payload, parentTransactionId)
  }, [userId])
  const counts = countsState.userId === userId
    ? countsState.counts
    : { pending: 0, syncing: 0, synced: 0, failed: 0, total: 0 }

  return (
    <SyncCtx.Provider value={{ counts, pending: counts.pending + counts.syncing + counts.failed, syncing, workspaceStatus, processOutbox, retryRow, queueAndFlush, queueBundleAndFlush, enqueue: enqueueForUser, enqueueDependent: enqueueDependentForUser }}>
      {children}
    </SyncCtx.Provider>
  )
}

export const useSync = () => useContext(SyncCtx)
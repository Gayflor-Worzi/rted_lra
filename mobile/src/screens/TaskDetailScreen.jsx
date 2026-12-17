import { useState, useCallback } from 'react'
import { View, Text, TouchableOpacity, StyleSheet, Alert, ActivityIndicator, RefreshControl, Image, Modal } from 'react-native'
import { useFocusEffect } from '@react-navigation/native'
import api from '../api'
import { useAuth } from '../auth'
import { fetchOfflineRead } from '../offline'
import { can, serverMessage, isOnlineRejection } from '../rbac'
import { loadEvidenceFileUris } from '../offlineEvidence'
import { evidenceKey } from '../evidenceSync.mjs'
import { theme } from '../theme'
import { Screen, Card, Badge, InfoRow, Btn, Field, Input, OfflineReadStatus } from '../components'

const fm = (v) => (v === null || v === undefined ? '—' : 'US$ ' + Number(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }))
const fd = (v) => (v ? String(v).slice(0, 10) : '—')
const ENG = {
  delivery_attempt: 'Delivery attempt',
  bill_delivered: 'Bill delivered',
  follow_up: 'Follow-up',
  physical_visit: 'Physical visit / follow-up',
  telephone_engagement: 'Telephone engagement',
  message_engagement: 'Message engagement',
  payment_follow_up: 'Payment follow-up',
  reminder_30_day: '30-Day Reminder',
  demand_72_hour: '72-Hour Demand',
  final_enforcement: 'Final enforcement',
  closure: 'Closure',
  payment_claim: 'Payment claim',
  verification: 'Payment verification',
  payment_confirmed: 'Payment confirmed',
  assignment: 'Assignment',
  note: 'Note',
}
const evidenceStatusText = (status) => ({
  key_unavailable: 'Evidence cannot be unlocked. Reconnect and contact an authorized administrator.',
  migration_failed: 'Older evidence migration failed. Reconnect and retry synchronization.',
  corrupted: 'Evidence failed integrity verification. Reconnect and synchronize again.',
  download_failed: 'Evidence download failed. Reconnect and retry synchronization.',
  not_downloaded: 'Evidence has not been downloaded.',
  download_pending: 'Evidence download is pending.',
}[status] || 'Sync online to save photo')

export default function TaskDetailScreen({ navigation, route }) {
  const { user, token, canUseOfflineCache } = useAuth()
  const { taskId, assignment } = route.params || {}
  const [detail, setDetail] = useState(null)
  const [err, setErr] = useState('')
  const [refreshing, setRefreshing] = useState(false)
  const [photoUris, setPhotoUris] = useState({})
  const [activePhoto, setActivePhoto] = useState(null)
  const [readStatus, setReadStatus] = useState(null)
  const [syncedAt, setSyncedAt] = useState(null)
  const [photoStatuses, setPhotoStatuses] = useState({})
  const [escalationRequests, setEscalationRequests] = useState([])
  const [escalationReason, setEscalationReason] = useState('')
  const [decisionRemarks, setDecisionRemarks] = useState('')
  const [escalationBusy, setEscalationBusy] = useState(false)
  const photoKey = (photo) => `${user?.id}:${evidenceKey(photo)}`
  const loadPhotoUris = useCallback(async (evidence) => {
    if (!evidence || evidence.length === 0 || user?.id == null) return
    try {
      const result = await loadEvidenceFileUris(evidence, user.id, token)
      const scopedUris = Object.fromEntries(Object.entries(result.uris).map(([key, uri]) => [`${user.id}:${key}`, uri]))
      setPhotoStatuses(result.result.statusByKey || {})
      setPhotoUris((current) => ({ ...current, ...scopedUris }))
    } catch (error) {
      console.warn('Could not load task evidence files.', error)
    }
  }, [token, user?.id])

  const evidence = detail?.evidence || []

  useFocusEffect(useCallback(() => {
    loadPhotoUris(evidence)
  }, [loadPhotoUris, evidence]))

  const load = useCallback(async () => {
    if (!taskId) { setErr('No task selected.'); return }
    try {
      const result = await fetchOfflineRead({
        module: 'task_detail',
        cacheKey: `${user?.role}:detail:${taskId}`,
        user,
        allowCache: canUseOfflineCache,
        request: () => api.get(`/tasks/${taskId}`),
        select: (response) => response.data?.data,
        cacheCondition: (task) => task?.workspace_authorized === true
          || String(task?.assigned_to_id) === String(user?.id),
      })
      if (result.status === 'expired') {
        setDetail(null)
        setErr('This task detail has expired from offline storage. Connect to refresh it.')
      } else {
        setDetail(result.data)
        setErr('')
      }
      setReadStatus(result.status)
      setSyncedAt(result.syncedAt)
    } catch (e) { setErr(serverMessage(e, 'Could not load task detail.')) }
  }, [taskId, user, canUseOfflineCache])

  const loadEscalationRequests = useCallback(async () => {
    if (!can(user, 'enforcement.escalate') && !can(user, 'enforcement.escalation.approve')) {
      setEscalationRequests([])
      return
    }

    try {
      const response = await api.get('/enforcement/escalation-requests')
      const requests = response.data?.data || []
      setEscalationRequests(requests.filter((item) => String(item.task_id) === String(taskId)))
    } catch (error) {
      console.warn('Could not load enforcement escalation requests.', error)
    }
  }, [taskId, user])

  useFocusEffect(useCallback(() => {
    load()
    loadEscalationRequests()
  }, [load, loadEscalationRequests]))
  const refresh = async () => {
    setRefreshing(true)
    await Promise.all([load(), loadEscalationRequests()])
    setRefreshing(false)
  }

  const t = detail
  const bill = t?.bill || assignment?.property_bill || null

  const canClaim = can(user, 'payments.claim')
  const isEnforcementTask = t?.reference_type === 'property_bill'
    && ['Bill Delivery', 'Payment Follow-up'].includes(t?.task_type)
  const canLogActivity = isEnforcementTask && can(user, 'enforcement.record_visit')
  const canEscalate = can(user, 'enforcement.escalate')
    && isEnforcementTask
    && t?.next_action?.verb === 'Request escalation review'
  const canReviewEscalation = can(user, 'enforcement.escalation.approve')
  const escalate = async () => {
    const reason = escalationReason.trim()
    if (!taskId || !reason) {
      return Alert.alert('Reason required', 'Enter a reason before submitting an escalation request.')
    }

    setEscalationBusy(true)
    try {
      await api.post(`/tasks/${taskId}/escalation-requests`, { reason })
      setEscalationReason('')
      await loadEscalationRequests()
      Alert.alert('Request submitted', 'The escalation request is pending Enforcement Manager review.')
    } catch (error) {
      Alert.alert(
        isOnlineRejection(error) ? 'Request not submitted' : 'Request not confirmed',
        isOnlineRejection(error)
          ? serverMessage(error, 'The server rejected the escalation request.')
          : 'Escalation requests require an online server decision. No offline request was queued; reconnect and check the task status before retrying.',
      )
    } finally {
      setEscalationBusy(false)
    }
  }

  const decideEscalation = async (request, decision) => {
    const remarks = decisionRemarks.trim()
    if (decision === 'reject' && !remarks) {
      return Alert.alert('Reason required', 'Enter decision remarks before rejecting this request.')
    }

    setEscalationBusy(true)
    try {
      await api.post(`/enforcement/escalation-requests/${request.id}/${decision}`, { remarks: remarks || undefined })
      setDecisionRemarks('')
      await Promise.all([load(), loadEscalationRequests()])
      Alert.alert(decision === 'approve' ? 'Request approved' : 'Request rejected', decision === 'approve'
        ? 'The eligible escalation workflow action was completed.'
        : 'The request was rejected and no escalation action was performed.')
    } catch (error) {
      Alert.alert('Decision not completed', serverMessage(error, 'The escalation request could not be decided.'))
    } finally {
      setEscalationBusy(false)
    }
  }

  const openVisit = () => {
    const payload = t || assignment || {}
    const b = bill || { id: payload.property_bill_id, bill_number: `#${payload.property_bill_id}` }
    navigation.navigate('VisitForm', { assignment: payload, bill: b })
  }

  const openReceipt = () => {
    const b = bill || { id: t?.property_bill?.id, bill_number: t?.bill_name }
    navigation.navigate('SubmitReceipt', { bill: b })
  }

  if (err && !detail) {
    return (
      <Screen>
        <Card style={{ marginTop: 20 }}>
          <Text style={{ color: theme.colors.danger, fontWeight: '700', marginBottom: 8 }}>⚠ Unable to load task</Text>
          <Text style={{ color: theme.colors.textMuted, fontSize: 13, marginBottom: 12 }}>{err}</Text>
          <Btn label="⟳ Retry" onPress={refresh} loading={refreshing} />
        </Card>
      </Screen>
    )
  }

  if (!detail) {
    return (
      <Screen>
        <ActivityIndicator color={theme.colors.primary} style={{ marginTop: 60 }} />
      </Screen>
    )
  }

  const na = typeof t.next_action === 'object' && t.next_action ? t.next_action : (t.next_action ? String(t.next_action) : {})
  const nextVerb = typeof na === 'string' ? na : (na.verb || na.notes || '—')
  const nextNotes = typeof na === 'object' ? (na.notes && na.notes !== nextVerb ? na.notes : null) : null

  const dl = typeof t.deadline === 'object' && t.deadline ? t.deadline : {}
  const dueDate = dl.due_date || t.due_date
  const milestone = dl.milestone

  return (
    <Screen scroll refreshControl={<RefreshControl refreshing={refreshing} onRefresh={refresh} tintColor={theme.colors.primary} />}>
      <OfflineReadStatus status={readStatus} syncedAt={syncedAt} />
      {/* TASK INFORMATION */}
      <Card>
        <View style={{ flexDirection: 'row', alignItems: 'center', gap: 8, marginBottom: 8 }}>
          <Text style={s.ref}>{t.task_reference}</Text>
          <Badge status={t.status} label={t.status} />
        </View>
        <InfoRow label="Task type" value={t.task_type?.replace(/_/g, ' ')} />
        <InfoRow label="Priority" value={t.priority} />
        <InfoRow label="Due date" value={fd(t.due_date)} />
        <InfoRow label="Assigned officer" value={t.assigned_to || '—'} />
        <InfoRow label="Assigned by" value={t.assigned_by || '—'} />
        {t.assignment_status && <InfoRow label="Assignment status" value={t.assignment_status} />}
        {t.stage && <InfoRow label="Stage" value={t.stage} />}
        {t.sync_status ? <InfoRow label="Sync status" value={`${String(t.sync_status).replace(/_/g, ' ')}${t.sync_source ? ` · via ${t.sync_source}` : ''}`} /> : null}
        {t.last_sync_at ? <InfoRow label="Last synced" value={new Date(t.last_sync_at).toLocaleString()} /> : null}
        {t.start && <InfoRow label="Started" value={fd(t.started_at)} />}
        {t.completed_at && <InfoRow label="Completed" value={fd(t.completed_at)} />}
        {t.remarks ? <InfoRow label="Remarks" value={t.remarks} /> : null}
      </Card>

      {/* CURRENT WORKFLOW */}
      <Text style={s.sectionLabel}>CURRENT WORKFLOW</Text>
      <Card>
        <InfoRow label="Previous status" value={t.previous_status || '—'} />
        <InfoRow label="Current status" value={t.status} bold />
        <InfoRow label="Next action" value={nextVerb} bold />
        {nextNotes ? <Text style={s.naNotes}>{nextNotes}</Text> : null}
        {dueDate ? <InfoRow label="Due date" value={fd(dueDate)} /> : null}
        {milestone ? <InfoRow label="Milestone" value={`${milestone.label} · ${fd(milestone.date)}${milestone.overdue ? ' (overdue)' : ''}`} /> : null}
      </Card>

      {/* PROPERTY / BILL */}
      {bill && (
        <>
          <Text style={s.sectionLabel}>PROPERTY / BILL</Text>
          <Card>
            <InfoRow label="Document #" value={bill.document_number || '—'} bold />
            <InfoRow label="Property ID" value={bill.property_id || '—'} bold />
            <InfoRow label="TIN" value={bill.tin || '—'} />
            <InfoRow label="Taxpayer" value={bill.taxpayer_name || '—'} />
            <InfoRow label="Address" value={bill.property_address || '—'} />
            <InfoRow label="Classification" value={bill.property_classification || '—'} />
            <InfoRow label="Property type" value={bill.property_type || '—'} />
            <InfoRow label="Tax period" value={bill.tax_period || '—'} />
            <InfoRow label="Recipient" value={[bill.recipient_name, bill.recipient_type].filter(Boolean).join(' · ') || '—'} />
            {bill.recipient_contact ? <InfoRow label="Recipient contact" value={bill.recipient_contact} /> : null}
          </Card>

          <Card>
            <InfoRow label="Assessed value" value={fm(bill.assessed_value)} />
            <InfoRow label="Tax amount" value={fm(bill.tax_amount)} />
            <InfoRow label="Interest" value={fm(bill.interest_charged)} />
            <InfoRow label="Penalty" value={fm(bill.penalty_charged)} />
            <InfoRow label="Total tax due" value={fm(bill.total_tax_due)} bold />
            <InfoRow label="Outstanding balance" value={fm(bill.outstanding_balance)} bold />
            <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 6, marginTop: 8 }}>
              {bill.payment_status ? <Badge label={`Payment: ${bill.payment_status}`} status={bill.payment_status} /> : null}
              {bill.delivery_status ? <Badge label={`Delivery: ${bill.delivery_status}`} status={bill.delivery_status} /> : null}
              {bill.case_status ? <Badge label={`Case: ${bill.case_status}`} status={bill.case_status} /> : null}
              {bill.escalation_stage ? <Badge label={bill.escalation_stage} status="escalated" /> : null}
            </View>
          </Card>

          <Card>
            <InfoRow label="Logged" value={fd(bill.date_logged)} />
            <InfoRow label="Delivered" value={fd(bill.delivery_date)} />
            <InfoRow label="30-day notice" value={fd(bill.thirty_day_notice_date)} />
            <InfoRow label="Final notice" value={fd(bill.final_notice_date)} />
            {bill.gps_coordinate ? <InfoRow label="GPS coordinate" value={bill.gps_coordinate} /> : null}
            {bill.gps_accuracy != null ? <InfoRow label="GPS accuracy" value={`${bill.gps_accuracy} m`} /> : null}
            {(bill.account_staff || bill.enforcement_officer) ? (
              <>
                <InfoRow label="Account staff" value={bill.account_staff || '—'} />
                <InfoRow label="Enforcement officer" value={bill.enforcement_officer || '—'} />
              </>
            ) : null}
          </Card>
        </>
      )}

      {/* ENGAGEMENT HISTORY */}
      <Text style={s.sectionLabel}>ENGAGEMENT HISTORY</Text>
      {!t.engagements || t.engagements.length === 0 ? (
        <Card><Text style={{ color: theme.colors.textMuted, fontSize: 13 }}>No engagement activity recorded yet.</Text></Card>
      ) : t.engagements.map((e) => (
        <Card key={e.id}>
          <View style={{ flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', marginBottom: 4 }}>
            <Text style={s.engType}>{ENG[e.engagement_type] || e.engagement_type?.replace(/_/g, ' ')}</Text>
            {e.outcome ? <Badge label={e.outcome} /> : null}
          </View>
          {e.notes ? <Text style={s.engNote}>{e.notes}</Text> : null}
          {e.meta?.failure_reason ? <Text style={[s.engNote, { color: theme.colors.danger }]}>Delivery reason: {e.meta.failure_reason}</Text> : null}
          {e.meta?.payment_commitment && e.meta?.promised_payment_date ? <Text style={s.engMeta}>Promised payment: {fd(e.meta.promised_payment_date)}</Text> : null}
          {e.meta?.next_action ? <Text style={s.engMeta}>Next: {e.meta.next_action}{e.meta.next_followup_date ? ` · ${fd(e.meta.next_followup_date)}` : ''}</Text> : null}
          {e.visit ? <Text style={s.engMeta}>{e.visit.visit_reference} · {e.visit.visit_status}{e.visit.delivery_status ? ` · ${e.visit.delivery_status}` : ''}{e.visit.recipient_name ? ` · Recipient: ${e.visit.recipient_name}` : ''}{e.visit.gps_coordinate ? ` · GPS: ${e.visit.gps_coordinate}` : ''}</Text> : null}
          {e.visit?.evidence_photos?.length > 0 ? <Text style={s.engMeta}>Evidence: {e.visit.evidence_photos.map((photo) => photo.photo_reference).filter(Boolean).join(', ') || `${e.visit.evidence_photos.length} photo(s)`}</Text> : null}
          <Text style={s.engMeta}>{e.officer || '—'} · {e.occurred_at ? new Date(e.occurred_at).toLocaleString() : ''}</Text>
        </Card>
      ))}

      {/* PAYMENTS & VERIFICATIONS */}
      {(t.payments && t.payments.length > 0) || (t.verifications && t.verifications.length > 0) ? (
        <>
          <Text style={s.sectionLabel}>PAYMENTS & VERIFICATIONS</Text>
          {t.payments && t.payments.length > 0 && (
            <Card header="Verified payments">
              {t.payments.map((p) => (
                <View key={p.id} style={s.entry}>
                  <InfoRow label="Amount" value={fm(p.amount)} bold />
                  <InfoRow label="Period" value={p.payment_period || '—'} />
                  {p.receipt_number ? <InfoRow label="Receipt #" value={p.receipt_number} /> : null}
                  {p.source_reference ? <InfoRow label="Source ref" value={p.source_reference} /> : null}
                  <Text style={s.engMeta}>{p.verified_by || '—'} · {p.verified_at ? new Date(p.verified_at).toLocaleString() : ''}</Text>
                </View>
              ))}
            </Card>
          )}
          {t.verifications && t.verifications.length > 0 && (
            <Card header="Claims & verification">
              {t.verifications.map((v) => (
                <View key={v.id} style={s.entry}>
                  <View style={{ flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center' }}>
                    <Text style={s.engType}>Claim {fm(v.amount_claimed)}</Text>
                    <Badge label={v.verification_status} status={v.verification_status} />
                  </View>
                  <InfoRow label="Receipt #" value={v.receipt_number || '—'} />
                  {v.receipt_bill_number ? <InfoRow label="Bill on receipt" value={v.receipt_bill_number} /> : null}
                  {v.match_status ? <InfoRow label="Match" value={v.match_status} /> : null}
                  {v.rejection_reason ? <InfoRow label="Rejection reason" value={v.rejection_reason} /> : null}
                  <Text style={s.engMeta}>{v.verified_by || '—'} · {v.created_at ? new Date(v.created_at).toLocaleString() : ''}</Text>
                </View>
              ))}
            </Card>
          )}
        </>
      ) : bill ? (
        <>
          <Text style={s.sectionLabel}>PAYMENTS & VERIFICATIONS</Text>
          <Card><Text style={{ color: theme.colors.textMuted, fontSize: 13 }}>No payment claims or verifications recorded for this bill.</Text></Card>
        </>
      ) : null}

      {/* EVIDENCE */}
      {evidence.length > 0 && (
        <>
          <Text style={s.sectionLabel}>EVIDENCE PHOTOS</Text>
          <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 10, paddingHorizontal: 16 }}>
            {evidence.map((p) => (
              <TouchableOpacity key={p.id} style={s.thumbWrap} onPress={() => setActivePhoto(p)}>
                {photoUris[photoKey(p)]
                  ? <Image source={{ uri: photoUris[photoKey(p)] }} style={s.thumb} />
                  : <View style={[s.thumb, { alignItems: 'center', justifyContent: 'center', padding: 5 }]}>
                      <Text style={{ color: theme.colors.textMuted, fontSize: 10, textAlign: 'center' }}>
                        {evidenceStatusText(photoStatuses[evidenceKey(p)])}
                      </Text>
                    </View>}
                <Text style={s.thumbCap} numberOfLines={1}>{p.photo_reference}</Text>
              </TouchableOpacity>
            ))}
          </View>
        </>
      )}

      {/* STATUS HISTORY */}
      {t.history && t.history.length > 0 ? (
        <>
          <Text style={s.sectionLabel}>STATUS HISTORY</Text>
          {t.history.map((h, i) => (
            <Card key={i}>
              <Text style={s.engType}>{h.from_status || '—'} → {h.to_status}</Text>
              <Text style={s.engNote}>{h.action || h.remarks || ''}{h.remarks && h.action ? ` — ${h.remarks}` : ''}</Text>
              <Text style={s.engMeta}>{h.performed_by || '—'} · {h.created_at ? new Date(h.created_at).toLocaleString() : ''}</Text>
            </Card>
          ))}
        </>
      ) : null}

      {/* ACTIONS */}
      <View style={{ flexDirection: 'row', gap: 8, paddingHorizontal: 16, marginTop: 4 }}>
        {canLogActivity && (
          <TouchableOpacity style={[s.actionBtn, { backgroundColor: theme.colors.primary }]} onPress={openVisit}>
            <Text style={s.actionText}>Record Enforcement Activity</Text>
          </TouchableOpacity>
        )}
        {canClaim && (
          <TouchableOpacity style={[s.actionBtn, { backgroundColor: theme.colors.navy }]} onPress={openReceipt}>
            <Text style={s.actionText}>Submit Receipt</Text>
          </TouchableOpacity>
        )}
      </View>
      {(canEscalate || canReviewEscalation || escalationRequests.length > 0) && (
        <Card style={{ marginTop: 10 }}>
          <Text style={s.panelTitle}>Escalation review</Text>
          {canEscalate && !['Resolved', 'Closed', 'Paid', 'Escalated'].includes(t.status) && (
            <>
              <Field label="Reason for escalation">
                <Input value={escalationReason} onChangeText={setEscalationReason} multiline style={{ minHeight: 64, textAlignVertical: 'top' }} placeholder="Explain why manager review is requested…" />
              </Field>
              <Btn tone="danger" label="Submit escalation request" onPress={escalate} loading={escalationBusy} disabled={!escalationReason.trim()} />
            </>
          )}
          {escalationRequests.map((request) => (
            <View key={request.id} style={{ borderTopWidth: 1, borderTopColor: theme.colors.border, paddingTop: 10, marginTop: 10 }}>
              <InfoRow label="Request status" value={request.status} />
              <InfoRow label="Requested action" value={request.target_status} />
              <InfoRow label="Reason" value={request.reason} />
              {request.supporting_information ? <InfoRow label="Supporting information" value={request.supporting_information} /> : null}
              {request.decider?.full_name ? <InfoRow label="Decision by" value={request.decider.full_name} /> : null}
              {request.decision_remarks ? <InfoRow label="Decision remarks" value={request.decision_remarks} /> : null}
              {canReviewEscalation && request.status === 'pending' && (
                <>
                  <Field label="Decision remarks">
                    <Input value={decisionRemarks} onChangeText={setDecisionRemarks} multiline style={{ minHeight: 54, textAlignVertical: 'top' }} placeholder="Required to reject; optional to approve…" />
                  </Field>
                  <View style={{ flexDirection: 'row', gap: 8 }}>
                    <Btn style={{ flex: 1 }} label="Approve" onPress={() => decideEscalation(request, 'approve')} loading={escalationBusy} />
                    <Btn style={{ flex: 1 }} tone="danger" label="Reject" onPress={() => decideEscalation(request, 'reject')} loading={escalationBusy} disabled={!decisionRemarks.trim()} />
                  </View>
                </>
              )}
            </View>
          ))}
        </Card>
      )}

      {/* PHOTO LIGHTBOX */}
      <Modal visible={!!activePhoto} transparent animationType="fade" onRequestClose={() => setActivePhoto(null)}>
        <View style={s.lightbox}>
          {activePhoto && photoUris[photoKey(activePhoto)]
            ? <Image source={{ uri: photoUris[photoKey(activePhoto)] }} style={s.lightboxImg} resizeMode="contain" />
            : <Text style={{ color: '#fff' }}>This photo is not available offline. Synchronize while connected to download it.</Text>}
          {activePhoto && <Text style={s.lightboxCap}>{activePhoto.photo_reference} · {activePhoto.photo_type?.replace(/_/g, ' ')}</Text>}
          <TouchableOpacity style={s.lightboxClose} onPress={() => setActivePhoto(null)}>
            <Text style={{ color: '#fff', fontWeight: '800', fontSize: 15 }}>✕ Close</Text>
          </TouchableOpacity>
        </View>
      </Modal>
    </Screen>
  )
}

const s = StyleSheet.create({
  ref: { fontSize: 16, fontWeight: '800', color: theme.colors.navy, flexShrink: 1 },
  sectionLabel: { fontSize: 13, fontWeight: '800', color: theme.colors.navy, letterSpacing: 0.8, marginLeft: 16, marginTop: 20, marginBottom: 10 },
  naNotes: { fontSize: 13, color: theme.colors.textMuted, marginTop: 6, lineHeight: 18 },
  engType: { fontSize: 14, fontWeight: '700', color: theme.colors.navy, flexShrink: 1 },
  engNote: { fontSize: 13, color: theme.colors.text, marginTop: 4, lineHeight: 18 },
  engMeta: { fontSize: 11, color: theme.colors.textLight, marginTop: 4 },
  actionBtn: { flex: 1, borderRadius: 10, paddingVertical: 14, alignItems: 'center', minHeight: 48, justifyContent: 'center' },
  actionText: { color: '#fff', fontWeight: '800', fontSize: 13 },
  entry: { paddingBottom: 12, marginBottom: 12, borderBottomWidth: 1, borderBottomColor: theme.colors.border || '#eee' },
  panelTitle: { fontSize: 14, fontWeight: '800', color: theme.colors.navy, marginBottom: 4 },
  panelSub: { fontSize: 12, color: theme.colors.textMuted, marginBottom: 12 },
  thumbWrap: { width: 96, marginBottom: 8 },
  thumb: { width: 96, height: 96, borderRadius: 10, backgroundColor: theme.colors.surface || '#eef1f5' },
  thumbCap: { fontSize: 10, color: theme.colors.textMuted, marginTop: 4, width: 96 },
  lightbox: { flex: 1, backgroundColor: 'rgba(0,0,0,0.93)', alignItems: 'center', justifyContent: 'center', padding: 24 },
  lightboxImg: { width: '100%', height: '70%' },
  lightboxCap: { color: '#fff', fontSize: 13, marginTop: 14, textAlign: 'center' },
  lightboxClose: { position: 'absolute', top: 60, right: 20, padding: 10 },
})
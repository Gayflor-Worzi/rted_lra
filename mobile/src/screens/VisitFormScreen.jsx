import { useState, useCallback, useEffect } from 'react'
import { View, Text, TouchableOpacity, StyleSheet, Alert, Image, ActivityIndicator, TextInput, Modal } from 'react-native'
import { useFocusEffect } from '@react-navigation/native'
import * as Location from 'expo-location'
import * as ImagePicker from 'expo-image-picker'
import api from '../api'
import { useSync } from '../sync'
import { useAuth } from '../auth'
import { can, serverMessage, isOnlineRejection } from '../rbac'
import { theme } from '../theme'
import { Screen, Field, Btn, ChipRow, Card, InfoRow, OfflineReadStatus } from '../components'
import { FIELD_EVIDENCE_LIMITS, photoToSubmission } from '../image'
import { fetchOfflineRead } from '../offline'
import { useOfflineDraft } from '../useOfflineDraft'
import { loadEvidenceFileUris } from '../offlineEvidence'
import { evidenceKey } from '../evidenceSync.mjs'

const VISIT_STATUSES = ['Visited - Delivered', 'Visited - Payment Follow-up', 'Premises Locked', 'Business Closed', 'Subject Not Found', 'Refused Service', 'Follow-up Scheduled']
const evidenceStatusText = (status) => ({
  key_unavailable: 'Evidence cannot be unlocked. Reconnect and contact an authorized administrator.',
  migration_failed: 'Older evidence migration failed. Reconnect and retry synchronization.',
  corrupted: 'Evidence failed integrity verification. Reconnect and synchronize again.',
  download_failed: 'Evidence download failed. Reconnect and retry synchronization.',
  not_downloaded: 'Evidence has not been downloaded.',
}[status] || 'This photo is not available offline. Synchronize while connected.')
const DELIVERY_FAILURES = ['Returned', 'Undelivered', 'Not Mailable']
const ACTIVITY_CATEGORIES = [
  { value: 'bill_delivery', label: 'Bill Delivery' },
  { value: 'physical_visit', label: 'Physical Visit / Follow-up' },
  { value: 'telephone_engagement', label: 'Telephone Engagement' },
  { value: 'message_engagement', label: 'Message Engagement' },
  { value: 'payment_follow_up', label: 'Payment Follow-up' },
  { value: 'follow_up', label: 'Follow-up' },
  { value: 'note', label: 'General Note' },
]
const TAXPAYER_RESPONSES = [
  { value: 'refuse', label: 'Refuse' },
  { value: 'object', label: 'Object' },
  { value: 'accept', label: 'Accept' },
  { value: 'full_payment', label: 'Full payment' },
  { value: 'part_payment', label: 'Part payment' },
  { value: 'installment_request', label: 'Request installment arrangement' },
]

export default function VisitFormScreen({ route, navigation }) {
  const { assignment, bill } = route.params || {}
  const { user, token, canUseOfflineCache } = useAuth()
  const { queueBundleAndFlush } = useSync()
  const [activityCategory, setActivityCategory] = useState('bill_delivery')
  const [formalActionRequestId, setFormalActionRequestId] = useState(null)
  const [formalActions, setFormalActions] = useState([])
  const [taxpayerResponse, setTaxpayerResponse] = useState('')
  const [status, setStatus] = useState('')
  const [delivery, setDelivery] = useState('')
  const [deliveryFailureCode, setDeliveryFailureCode] = useState('')
  const [failureReason, setFailureReason] = useState('')
  const [contactOutcome, setContactOutcome] = useState('')
  const [paymentCommitment, setPaymentCommitment] = useState(false)
  const [promisedPaymentDate, setPromisedPaymentDate] = useState('')
  const [nextAction, setNextAction] = useState('')
  const [nextFollowupDate, setNextFollowupDate] = useState('')
  const [occurredAt, setOccurredAt] = useState(new Date().toISOString())
  const [recipientName, setRecipientName] = useState('')
  const [recipientCapacity, setRecipientCapacity] = useState('')
  const [recipientContact, setRecipientContact] = useState('')
  const [notes, setNotes] = useState('')
  const [gps, setGps] = useState(null)
  const [locating, setLocating] = useState(false)
  const [photos, setPhotos] = useState([])
  const [busy, setBusy] = useState(false)
  const [history, setHistory] = useState(null)
  const [historyError, setHistoryError] = useState('')
  const [historyStatus, setHistoryStatus] = useState(null)
  const [historySyncedAt, setHistorySyncedAt] = useState(null)
  const [historyCacheError, setHistoryCacheError] = useState(null)
  const [historyEvidenceUris, setHistoryEvidenceUris] = useState({})
  const [historyEvidenceStatuses, setHistoryEvidenceStatuses] = useState({})
  const [activeHistoryEvidence, setActiveHistoryEvidence] = useState(null)
  const historyEvidenceKey = (photo) => `${user?.id}:${evidenceKey(photo)}`
  const draftValue = {
    activityCategory, formalActionRequestId, taxpayerResponse, status, delivery, deliveryFailureCode, failureReason, contactOutcome,
    paymentCommitment, promisedPaymentDate, nextAction, nextFollowupDate, occurredAt,
    recipientName, recipientCapacity, recipientContact, notes, gps, photos,
  }
  const { ready: draftReady, error: draftError, clear: clearDraft } = useOfflineDraft(
    `activity:${assignment?.id}:${bill?.id}`,
    user?.id,
    draftValue,
    (draft) => {
      for (const [key, setter] of Object.entries({
        activityCategory: setActivityCategory, formalActionRequestId: setFormalActionRequestId,
        taxpayerResponse: setTaxpayerResponse, status: setStatus, delivery: setDelivery,
        deliveryFailureCode: setDeliveryFailureCode, failureReason: setFailureReason,
        contactOutcome: setContactOutcome, paymentCommitment: setPaymentCommitment,
        promisedPaymentDate: setPromisedPaymentDate, nextAction: setNextAction,
        nextFollowupDate: setNextFollowupDate, occurredAt: setOccurredAt,
        recipientName: setRecipientName, recipientCapacity: setRecipientCapacity,
        recipientContact: setRecipientContact,
        notes: setNotes, gps: setGps, photos: setPhotos,
      })) {
        if (draft[key] !== undefined) setter(draft[key])
      }
    },
    Boolean(recipientName || recipientCapacity || recipientContact || notes || gps || photos.length
      || activityCategory !== 'bill_delivery' || status || delivery || deliveryFailureCode
      || formalActionRequestId || taxpayerResponse || failureReason || contactOutcome || paymentCommitment || promisedPaymentDate
      || nextAction || nextFollowupDate),
  )

  useEffect(() => {
    let active = true
    if (!assignment?.id) {
      setFormalActions([])
      return () => { active = false }
    }

    fetchOfflineRead({
      module: 'task_detail',
      cacheKey: `${user?.role}:detail:${assignment.id}`,
      user,
      allowCache: canUseOfflineCache,
      request: () => api.get(`/tasks/${assignment.id}`),
      select: (response) => response.data?.data,
      cacheCondition: (detail) => detail?.workspace_authorized === true
        || String(detail?.assigned_to_id) === String(user?.id),
    }).then((result) => {
      if (active) setFormalActions(result.status === 'expired' ? [] : result.data?.available_formal_actions || [])
    }).catch((error) => {
      if (active) setFormalActions([])
      console.warn('Could not load authorized formal notice actions.', error)
    })

    return () => { active = false }
  }, [assignment?.id, canUseOfflineCache, user])

  const loadHistory = useCallback(async () => {
    try {
      const result = await fetchOfflineRead({
        module: 'visits',
        cacheKey: `${user?.role}:bill:${bill?.id}:50`,
        user,
        allowCache: canUseOfflineCache,
        request: () => api.get('/enforcement-visits', { params: { bill_id: bill?.id, per_page: 50 } }),
        select: (response) => response.data?.data?.data || response.data?.data || [],
        cacheSelect: (visits) => Array.isArray(visits) ? visits.map((visit) => ({
          id: visit.id,
          visit_reference: visit.visit_reference,
          visit_date: visit.visit_date,
          gps_coordinate: visit.gps_coordinate,
          gps_accuracy: visit.gps_accuracy,
          visit_status: visit.visit_status,
          delivery_status: visit.delivery_status,
          remarks: visit.remarks,
          recipient_name: visit.recipient_name,
          snapshot_case_status: visit.snapshot_case_status,
          next_action: visit.next_action,
          next_followup_date: visit.next_followup_date,
          evidence_photos: Array.isArray(visit.evidence_photos) ? visit.evidence_photos : [],
        })) : [],
      })
      setHistory(result.status === 'expired' ? [] : result.data)
      setHistoryStatus(result.status)
      setHistorySyncedAt(result.syncedAt)
      setHistoryCacheError(result.cacheError || null)
      setHistoryError(result.status === 'expired' ? 'Offline visit history has expired. Connect to refresh it.' : '')
    } catch (error) {
      setHistory([])
      setHistoryError(serverMessage(error, 'Unable to load visit history.'))
    }
  }, [bill?.id, canUseOfflineCache, user])

  useFocusEffect(useCallback(() => { loadHistory() }, [loadHistory]))

  useEffect(() => {
    const evidence = (history || []).flatMap((visit) => visit.evidence_photos || [])
    if (!evidence.length || user?.id == null) return
    loadEvidenceFileUris(evidence, user.id, token)
      .then(({ uris, result }) => {
        const scopedUris = Object.fromEntries(Object.entries(uris).map(([key, uri]) => [`${user.id}:${key}`, uri]))
        setHistoryEvidenceStatuses(Object.fromEntries(
          Object.entries(result.statusByKey || {}).map(([key, status]) => [`${user.id}:${key}`, status])
        ))
        setHistoryEvidenceUris((current) => ({ ...current, ...scopedUris }))
      })
      .catch((error) => console.warn('Could not load offline visit evidence.', error))
  }, [history, token, user?.id])

  // A visit must always be recorded against a specific assignment & bill.
  if (!bill || !assignment) {
    return (
      <Screen>
        {draftError ? <Text style={{ color: theme.colors.danger, paddingHorizontal: 16 }}>{draftError}</Text> : null}
        {!draftReady ? <Text style={{ color: theme.colors.textMuted, paddingHorizontal: 16 }}>Restoring encrypted visit draft…</Text> : null}
        <Card style={{ marginTop: 14 }}>
          <Text style={s.billNo}>Field visits</Text>
          <Text style={{ color: theme.colors.textMuted, fontSize: 13, marginTop: 6 }}>
            Select an assignment first — a visit is always recorded against one of your assigned cases.
          </Text>
          <View style={{ marginTop: 14 }}>
            <Btn label="📋 Choose an assignment" onPress={() => navigation.navigate('Tasks')} />
          </View>
        </Card>
      </Screen>
    )
  }

  const canComplete = can(user, 'enforcement.record_visit')
  const canEscalate = can(user, 'enforcement.escalate')
    && assignment?.next_action?.verb === 'Request escalation review'
  const selectedFormalAction = formalActions.find((action) => String(action.id) === String(formalActionRequestId))
  const formalActionChoiceLabel = (action) => `${action.label} (#${action.id})`
  const activityLabel = selectedFormalAction
    ? formalActionChoiceLabel(selectedFormalAction)
    : ACTIVITY_CATEGORIES.find((item) => item.value === activityCategory)?.label || 'Bill Delivery'
  const physical = ['bill_delivery', 'physical_visit'].includes(activityCategory) || Boolean(selectedFormalAction)

  const getGps = async () => {
    setLocating(true)
    try {
      const { status: perm, canAskAgain } = await Location.requestForegroundPermissionsAsync()
      if (perm !== 'granted') {
        return Alert.alert(
          'Location access needed',
          canAskAgain
            ? 'Grant location permission to capture the visit GPS stamp.'
            : 'Location permission was denied. Enable it in your device settings, then try again.'
        )
      }
      const loc = await Location.getCurrentPositionAsync({ accuracy: Location.Accuracy.High })
      setGps({
        latitude: loc.coords.latitude,
        longitude: loc.coords.longitude,
        accuracy: loc.coords.accuracy != null ? Math.round(loc.coords.accuracy) : null,
        at: new Date().toISOString(),
      })
    } catch (e) {
      Alert.alert('GPS error', 'Could not get a location fix. Move to open sky and try again.')
    } finally { setLocating(false) }
  }

  const pickPhotos = async () => {
    const photoLimit = selectedFormalAction ? 1 : FIELD_EVIDENCE_LIMITS.visitPhotos
    const remaining = photoLimit - photos.length
    if (remaining <= 0) return Alert.alert('Photo limit', `This activity can include at most ${photoLimit} photograph${photoLimit === 1 ? '' : 's'}.`)
    const { status: perm } = await ImagePicker.requestMediaLibraryPermissionsAsync()
    if (perm !== 'granted') return Alert.alert('Permission', 'Gallery access required to attach proof documents.')
    const result = await ImagePicker.launchImageLibraryAsync({ mediaTypes: 'images', allowsMultipleSelection: true, selectionLimit: remaining, quality: 0.6 })
    if (!result.canceled) {
      try {
        const selected = await Promise.all(result.assets.slice(0, remaining).map(async (asset) => {
          const capturedAt = asset.exif?.DateTimeOriginal || new Date().toISOString()
          const dataUri = await photoToSubmission({ uri: asset.uri, fromCamera: false })
          return { uri: dataUri, dataUri, fromCamera: false, capturedAt }
        }))
        setPhotos((current) => [...current, ...selected].slice(0, photoLimit))
      } catch (error) {
        Alert.alert('Photo not added', error.message)
      }
    }
  }

  const takePhoto = async () => {
    const photoLimit = selectedFormalAction ? 1 : FIELD_EVIDENCE_LIMITS.visitPhotos
    if (photos.length >= photoLimit) return Alert.alert('Photo limit', `This activity can include at most ${photoLimit} photograph${photoLimit === 1 ? '' : 's'}.`)
    const { status: perm, canAskAgain } = await ImagePicker.requestCameraPermissionsAsync()
    if (perm !== 'granted') {
      return Alert.alert(
        'Camera access needed',
        canAskAgain
          ? 'Grant camera permission to capture proof documents.'
          : 'Camera permission was denied. Enable it in your device settings, then try again.'
      )
    }
    const result = await ImagePicker.launchCameraAsync({ quality: 0.6 })
    if (!result.canceled) {
      const a = result.assets[0]
      try {
        const capturedAt = new Date().toISOString()
        const dataUri = await photoToSubmission({ uri: a.uri, fromCamera: true })
        setPhotos((current) => [...current, { uri: dataUri, dataUri, fromCamera: true, capturedAt }])
      } catch (error) {
        Alert.alert('Photo not added', error.message)
      }
    }
  }

  const submit = async () => {
    if (!draftReady) return Alert.alert('Please wait', 'The encrypted offline draft is still loading.')
    if (activityCategory === 'formal_action_execution' && !selectedFormalAction) return Alert.alert('Authorized notice unavailable', 'Refresh the task while online and select an available authorized notice action.')
    if (activityCategory === 'bill_delivery' && !delivery) return Alert.alert('Delivery outcome required', 'Select Delivered or Not Delivered.')
    if (activityCategory === 'bill_delivery' && delivery === 'Delivered' && !recipientName.trim()) return Alert.alert('Recipient required', 'Enter the name of the person who received the bill.')
    if (activityCategory === 'bill_delivery' && delivery === 'Not Delivered' && (!deliveryFailureCode || !failureReason.trim())) return Alert.alert('Failure reason required', 'Select a failure category and describe why delivery was unsuccessful.')
    if (taxpayerResponse === 'refuse' && photos.length === 0) return Alert.alert('Warning evidence required', 'Attach a premises photograph showing the warning posted when service is refused.')
    if (activityCategory === 'physical_visit' && !status) return Alert.alert('Visit outcome required', 'Select the physical visit outcome.')
    if (activityCategory === 'physical_visit' && status === 'Refused Service' && photos.length === 0) return Alert.alert('Warning evidence required', 'Attach a premises photograph showing the warning posted when service is refused.')
    if (['telephone_engagement', 'message_engagement', 'payment_follow_up'].includes(activityCategory) && !contactOutcome) return Alert.alert('Outcome required', 'Select the activity outcome.')
    if (nextAction.trim() && !nextFollowupDate) return Alert.alert('Follow-up date required', 'A next follow-up date is required when you schedule a dated follow-up.')
    if (activityCategory === 'payment_follow_up' && paymentCommitment && !promisedPaymentDate) {
      return Alert.alert('Commitment date required', 'Enter the promised payment date.')
    }
    if (activityCategory === 'payment_follow_up' && paymentCommitment && contactOutcome !== 'promised_payment') {
      return Alert.alert('Outcome mismatch', 'Select promised payment as the payment discussion outcome.')
    }
    if (activityCategory === 'payment_follow_up' && contactOutcome === 'promised_payment' && (!paymentCommitment || !promisedPaymentDate)) {
      return Alert.alert('Commitment date required', 'Record the commitment and promised payment date.')
    }
    setBusy(true)
    try {
      const hasVisit = ['bill_delivery', 'physical_visit'].includes(activityCategory)
      const physical = hasVisit || Boolean(selectedFormalAction)
      const preparedPhotos = physical ? await Promise.all(photos.map((photo) => photoToSubmission(photo))) : []
      const payload = {
        task_id: assignment.id,
        activity_category: activityCategory,
        formal_action_request_id: selectedFormalAction?.id,
        taxpayer_response: taxpayerResponse || undefined,
        occurred_at: occurredAt || new Date().toISOString(),
        notes: notes.trim() || undefined,
        next_action: nextAction.trim() || undefined,
        next_followup_date: nextAction.trim() ? nextFollowupDate : undefined,
        gps_lat: physical ? gps?.latitude : undefined,
        gps_lng: physical ? gps?.longitude : undefined,
        gps_accuracy: physical ? gps?.accuracy : undefined,
        gps_captured_at: physical ? gps?.at : undefined,
        photo_type: activityCategory === 'bill_delivery' ? 'BILL_DELIVERY' : 'PROPERTY_FULL_VIEW',
        proof_photo: preparedPhotos[0],
      }
      if (activityCategory === 'bill_delivery') Object.assign(payload, {
        delivery_outcome: delivery,
        delivery_failure_code: delivery === 'Not Delivered' ? deliveryFailureCode : undefined,
        failure_reason: delivery === 'Not Delivered' ? failureReason.trim() : undefined,
        recipient_name: delivery === 'Delivered' ? recipientName.trim() : undefined,
        recipient_capacity: recipientCapacity.trim() || undefined,
        recipient_contact: recipientContact.trim() || undefined,
      })
      if (activityCategory === 'physical_visit') Object.assign(payload, {
        visit_outcome: status,
        recipient_name: recipientName.trim() || undefined,
        recipient_capacity: recipientCapacity.trim() || undefined,
        recipient_contact: recipientContact.trim() || undefined,
      })
      if (selectedFormalAction) Object.assign(payload, {
        recipient_name: recipientName.trim() || undefined,
        recipient_capacity: recipientCapacity.trim() || undefined,
        recipient_contact: recipientContact.trim() || undefined,
      })
      if (['telephone_engagement', 'message_engagement', 'payment_follow_up'].includes(activityCategory)) {
        payload.contact_outcome = contactOutcome
      }
      if (activityCategory === 'payment_follow_up') Object.assign(payload, {
        payment_commitment: paymentCommitment,
        promised_payment_date: paymentCommitment ? promisedPaymentDate : undefined,
      })
      const children = (hasVisit ? preparedPhotos.slice(1) : []).map((dataUri, index) => ({
        kind: 'evidence',
        parentField: 'visit_id',
        payload: {
          photo_type: activityCategory === 'bill_delivery' ? 'BILL_DELIVERY' : 'PROPERTY_FULL_VIEW',
          data_uri: dataUri,
          bill_id: bill.id,
          task_id: assignment.id,
          property_id: bill.property_id || undefined,
          gps_coordinate: gps ? `${gps.latitude.toFixed(6)},${gps.longitude.toFixed(6)}` : undefined,
          captured_at: photos[index + 1]?.capturedAt,
        },
      }))
      const result = await queueBundleAndFlush('activity', payload, children)
      if (result.status !== 'failed') await clearDraft()
      const synced = result.allSynced
      Alert.alert(
        result.status === 'failed' ? 'Activity needs correction' : synced ? 'Activity submitted' : 'Activity saved for synchronization',
        result.status === 'failed'
          ? `${result.lastError || 'The server rejected this activity.'} The encrypted form draft remains available for correction.`
          : synced
          ? 'The activity and any visit evidence were confirmed by RETD. Payment commitments are not payment claims or verified payments.'
          : 'The activity and evidence are retained in encrypted offline storage and will retry when connected.',
        [
          { text: 'Done', onPress: () => navigation.goBack() },
          { text: 'Record another activity', onPress: () => {
            setActivityCategory('bill_delivery'); setStatus(''); setDelivery(''); setDeliveryFailureCode('')
            setFormalActionRequestId(null); setTaxpayerResponse('')
            setFailureReason(''); setContactOutcome(''); setPaymentCommitment(false); setPromisedPaymentDate('')
            setNextAction(''); setNextFollowupDate(''); setOccurredAt(new Date().toISOString())
            setRecipientName(''); setRecipientCapacity(''); setRecipientContact('')
            setNotes(''); setGps(null); setPhotos([])
          } },
        ],
      )
    } catch (error) {
      Alert.alert('Activity not saved', isOnlineRejection(error)
        ? serverMessage(error, 'The server rejected the activity. The encrypted draft remains available.')
        : error?.message || 'The activity remains in the encrypted draft and was not discarded.')
    } finally { setBusy(false) }
  }

  const escalate = async () => {
    const reason = notes.trim()
    if (!assignment?.id || !reason) {
      return Alert.alert('Reason required', 'Enter a reason in the notes field before requesting escalation review.')
    }

    setBusy(true)
    try {
      await api.post(`/tasks/${assignment.id}/escalation-requests`, { reason, supporting_information: `Activity context: ${activityCategory}; outcome: ${status || delivery || contactOutcome}.` })
      Alert.alert('Request submitted', 'The escalation request is pending Enforcement Manager review.', [{ text: 'OK', onPress: () => navigation.goBack() }])
    } catch (e) {
      if (isOnlineRejection(e)) {
        Alert.alert('Request not submitted', serverMessage(e, 'The server rejected the escalation request.'))
      } else {
        Alert.alert('Request not confirmed', 'Escalation requests require an online server decision. No offline request was queued; reconnect and check the task status before retrying.')
      }
    } finally { setBusy(false) }
  }

  return (
    <Screen>
      {draftError ? <Text style={{ color: theme.colors.danger, paddingHorizontal: 16 }}>{draftError}</Text> : null}
      {!draftReady ? <Text style={{ color: theme.colors.textMuted, paddingHorizontal: 16 }}>Restoring encrypted activity draft…</Text> : null}
      <Card style={{ marginTop: 14 }}>
        <View style={s.billHeader}>
          <View style={{ flex: 1 }}>
            <Text style={s.billNo}>{bill.bill_number}</Text>
            <Text style={s.addr}>{bill.property_address}</Text>
          </View>
          {bill.outstanding_balance != null && (
            <View style={s.dueBadge}>
              <Text style={s.dueLabel}>Outstanding</Text>
              <Text style={s.dueValue}>US$ {Number(bill.outstanding_balance || 0).toLocaleString()}</Text>
            </View>
          )}
        </View>
        <View style={{ marginTop: 8, borderTopWidth: 1, borderTopColor: theme.colors.border, paddingTop: 4 }}>
          {bill.property_id ? <InfoRow label="Property ID" value={bill.property_id} /> : null}
          {bill.tin ? <InfoRow label="TIN" value={bill.tin} /> : null}
          {bill.taxpayer_name ? <InfoRow label="Taxpayer" value={bill.taxpayer_name} /> : null}
          {bill.property_classification ? <InfoRow label="Classification" value={bill.property_classification} /> : null}
          {bill.property_type ? <InfoRow label="Type" value={bill.property_type} /> : null}
          {bill.tax_period ? <InfoRow label="Tax period" value={bill.tax_period} /> : null}
          {bill.assessed_value != null ? <InfoRow label="Assessed value" value={`US$ ${Number(bill.assessed_value).toLocaleString()}`} /> : null}
          {bill.total_tax_due != null ? <InfoRow label="Total tax due" value={`US$ ${Number(bill.total_tax_due).toLocaleString()}`} /> : null}
          {bill.case_status ? <InfoRow label="Case status" value={bill.case_status} /> : null}
          {bill.payment_status ? <InfoRow label="Payment status" value={bill.payment_status} /> : null}
          {assignment.status && <InfoRow label="Task status" value={assignment.status} />}
          {assignment.assigned_to && <InfoRow label="Assigned staff" value={assignment.assignedTo?.full_name || `#${assignment.assigned_to}`} />}
        </View>
      </Card>

      <Text style={s.sectionLabel}>1 · ACTIVITY CATEGORY</Text>
      <ChipRow
        options={[
          ...ACTIVITY_CATEGORIES.map((item) => item.label),
          ...formalActions.map(formalActionChoiceLabel),
        ]}
        value={activityLabel}
        onChange={(label) => {
          const formalAction = formalActions.find((item) => formalActionChoiceLabel(item) === label)
          setFormalActionRequestId(formalAction?.id ?? null)
          setActivityCategory(formalAction
            ? 'formal_action_execution'
            : ACTIVITY_CATEGORIES.find((item) => item.label === label)?.value || 'bill_delivery')
          setTaxpayerResponse('')
          setStatus(''); setDelivery(''); setDeliveryFailureCode(''); setFailureReason(''); setContactOutcome('')
        }}
      />
      {selectedFormalAction ? (
        <Text style={{ color: theme.colors.warning, marginHorizontal: 16, marginTop: 6 }}>
          Linked to approved {selectedFormalAction.label} request #{selectedFormalAction.id}. Recording activity does not issue another notice or advance the enforcement stage.
        </Text>
      ) : null}
      <Field label="Activity date and time (ISO 8601)">
        <TextInput style={[s.input, { marginHorizontal: 0 }]} value={occurredAt} onChangeText={setOccurredAt} placeholder="2026-12-15T12:00:00Z" placeholderTextColor={theme.colors.textLight} />
      </Field>

      {activityCategory === 'bill_delivery' && (
        <>
          <Text style={s.sectionLabel}>2 · DELIVERY OUTCOME</Text>
          <ChipRow options={['Delivered', 'Not Delivered']} value={delivery} onChange={setDelivery} />
          {delivery === 'Delivered' ? (
            <>
              <Field label="Recipient name (required)">
                <TextInput style={[s.input, { marginHorizontal: 0 }]} value={recipientName} onChangeText={setRecipientName} placeholder="Who received the bill…" placeholderTextColor={theme.colors.textLight} />
              </Field>
              <Field label="Recipient capacity / relationship (optional)">
                <TextInput style={[s.input, { marginHorizontal: 0 }]} value={recipientCapacity} onChangeText={setRecipientCapacity} placeholder="Owner, agent, employee…" placeholderTextColor={theme.colors.textLight} />
              </Field>
              <Field label="Recipient contact (optional)">
                <TextInput style={[s.input, { marginHorizontal: 0 }]} value={recipientContact} onChangeText={setRecipientContact} placeholder="Phone / email…" placeholderTextColor={theme.colors.textLight} />
              </Field>
            </>
          ) : null}
          {delivery === 'Not Delivered' && (
            <>
              <Text style={s.sectionLabel}>DELIVERY FAILURE CATEGORY</Text>
              <ChipRow options={DELIVERY_FAILURES} value={deliveryFailureCode} onChange={setDeliveryFailureCode} />
              <Field label="Failure reason (required)">
                <TextInput style={[s.input, { marginHorizontal: 0 }]} value={failureReason} onChangeText={setFailureReason} multiline placeholder="Explain why delivery was unsuccessful…" placeholderTextColor={theme.colors.textLight} />
              </Field>
            </>
          )}

          <Text style={s.sectionLabel}>TAXPAYER RESPONSE (IF PROVIDED)</Text>
          <ChipRow
            options={TAXPAYER_RESPONSES.map((item) => item.label)}
            value={TAXPAYER_RESPONSES.find((item) => item.value === taxpayerResponse)?.label || ''}
            onChange={(label) => setTaxpayerResponse(TAXPAYER_RESPONSES.find((item) => item.label === label)?.value || '')}
          />
          {taxpayerResponse === 'refuse' ? (
            <Text style={{ color: theme.colors.warning, paddingHorizontal: 16 }}>
              Attach a premises photograph showing the warning posted. Refusal alone does not initiate another enforcement stage.
            </Text>
          ) : null}
        </>
      )}

      {activityCategory === 'formal_action_execution' ? (
        <>
          <Text style={s.sectionLabel}>TAXPAYER RESPONSE (IF PROVIDED)</Text>
          <ChipRow
            options={TAXPAYER_RESPONSES.map((item) => item.label)}
            value={TAXPAYER_RESPONSES.find((item) => item.value === taxpayerResponse)?.label || ''}
            onChange={(label) => setTaxpayerResponse(TAXPAYER_RESPONSES.find((item) => item.label === label)?.value || '')}
          />
          {taxpayerResponse === 'refuse' ? (
            <Text style={{ color: theme.colors.warning, paddingHorizontal: 16 }}>
              Attach a premises photograph showing the warning posted when service is refused.
            </Text>
          ) : null}
          <Field label="Person served / contacted (optional)">
            <TextInput style={[s.input, { marginHorizontal: 0 }]} value={recipientName} onChangeText={setRecipientName} placeholder="Person contacted…" placeholderTextColor={theme.colors.textLight} />
          </Field>
          <Field label="Recipient capacity / relationship (optional)">
            <TextInput style={[s.input, { marginHorizontal: 0 }]} value={recipientCapacity} onChangeText={setRecipientCapacity} placeholder="Owner, agent, employee…" placeholderTextColor={theme.colors.textLight} />
          </Field>
          <Field label="Recipient contact (optional)">
            <TextInput style={[s.input, { marginHorizontal: 0 }]} value={recipientContact} onChangeText={setRecipientContact} placeholder="Phone / email…" placeholderTextColor={theme.colors.textLight} />
          </Field>
        </>
      ) : null}

      {activityCategory === 'physical_visit' && (
        <>
          <Text style={s.sectionLabel}>2 · VISIT OUTCOME</Text>
          <ChipRow options={VISIT_STATUSES.filter((value) => value !== 'Visited - Delivered')} value={status} onChange={setStatus} />
          <Field label="Recipient name (optional)">
            <TextInput style={[s.input, { marginHorizontal: 0 }]} value={recipientName} onChangeText={setRecipientName} placeholder="Person contacted…" placeholderTextColor={theme.colors.textLight} />
          </Field>
          <Field label="Recipient capacity / relationship (optional)">
            <TextInput style={[s.input, { marginHorizontal: 0 }]} value={recipientCapacity} onChangeText={setRecipientCapacity} placeholder="Owner, agent, employee…" placeholderTextColor={theme.colors.textLight} />
          </Field>
          {status === 'Refused Service' ? (
            <Text style={{ color: theme.colors.warning, paddingHorizontal: 16 }}>
              A premises photograph showing the warning posted is required when service is refused.
            </Text>
          ) : null}
        </>
      )}

      {['telephone_engagement', 'message_engagement', 'payment_follow_up'].includes(activityCategory) && (
        <>
          <Text style={s.sectionLabel}>2 · {activityCategory === 'payment_follow_up' ? 'PAYMENT DISCUSSION OUTCOME' : 'CONTACT OUTCOME'}</Text>
          <ChipRow
            options={activityCategory === 'payment_follow_up'
              ? ['contact_made', 'promised_payment', 'no_contact']
              : ['contact_made', 'no_answer', 'left_message', 'number_unavailable']}
            value={contactOutcome}
            onChange={setContactOutcome}
          />
        </>
      )}
      {activityCategory === 'payment_follow_up' && (
        <>
          <TouchableOpacity style={{ paddingHorizontal: 16, minHeight: 44, justifyContent: 'center' }} onPress={() => setPaymentCommitment(!paymentCommitment)}>
            <Text style={{ color: paymentCommitment ? theme.colors.success : theme.colors.primary, fontWeight: '700' }}>
              {paymentCommitment ? '✓ Payment commitment recorded' : 'Record a payment commitment'}
            </Text>
          </TouchableOpacity>
          {paymentCommitment && (
            <Field label="Promised payment date (required)">
              <TextInput style={[s.input, { marginHorizontal: 0 }]} value={promisedPaymentDate} onChangeText={setPromisedPaymentDate} placeholder="YYYY-MM-DD" placeholderTextColor={theme.colors.textLight} />
            </Field>
          )}
        </>
      )}

      {physical && (
        <>
          <Text style={s.sectionLabel}>3 · GPS LOCATION (OPTIONAL)</Text>
          <View style={{ paddingHorizontal: 16 }}>
            <Btn tone={gps ? 'success' : 'navy'} label={gps ? `✓ ${gps.latitude.toFixed(5)}, ${gps.longitude.toFixed(5)}${gps.accuracy ? ` (±${gps.accuracy}m)` : ''}` : '📡 Capture GPS'} onPress={getGps} loading={locating} />
          </View>
          <Text style={s.sectionLabel}>4 · PHOTO EVIDENCE (OPTIONAL)</Text>
          <View style={{ flexDirection: 'row', gap: 10, paddingHorizontal: 16, marginBottom: 10 }}>
            <Btn tone="outline" label="📷 Take Photo" onPress={takePhoto} style={{ flex: 1 }} />
            <Btn tone="ghost" label="🖼 Gallery" onPress={pickPhotos} style={{ flex: 1 }} />
          </View>
          {photos.length > 0 && (
            <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 8, paddingHorizontal: 16, marginBottom: 8 }}>
              {photos.map((shot, i) => (
                <TouchableOpacity key={i} onPress={() => setPhotos(photos.filter((_, ix) => ix !== i))} hitSlop={8}>
                  <Image source={{ uri: shot.uri }} style={{ width: 76, height: 76, borderRadius: 10, borderWidth: 1, borderColor: theme.colors.success }} />
                </TouchableOpacity>
              ))}
            </View>
          )}
        </>
      )}

      <Field label="Next action (optional)">
        <TextInput style={[s.input, { marginHorizontal: 0 }]} value={nextAction} onChangeText={setNextAction} placeholder="Describe the planned follow-up…" placeholderTextColor={theme.colors.textLight} />
      </Field>
      {nextAction.trim() !== '' && (
        <Field label="Next follow-up date (required)">
          <TextInput style={[s.input, { marginHorizontal: 0 }]} value={nextFollowupDate} onChangeText={setNextFollowupDate} placeholder="YYYY-MM-DD" placeholderTextColor={theme.colors.textLight} />
        </Field>
      )}

      <Text style={s.sectionLabel}>5 · NOTES</Text>
      <Field label="">
        <TextInput
          style={[s.input, { textAlignVertical: 'top', minHeight: 84 }]}
          multiline
          placeholder="Optional notes or observations…"
          value={notes} onChangeText={setNotes} placeholderTextColor={theme.colors.textLight}
        />
      </Field>

      <View style={{ paddingHorizontal: 16, gap: 10, marginTop: 8 }}>
        {canComplete && <Btn label="Record Enforcement Activity" onPress={submit} loading={busy} disabled={!draftReady} />}
        {canEscalate && <Btn tone="danger" label="⚠ Request escalation review" onPress={escalate} disabled={busy} />}
      </View>

      <OfflineReadStatus status={historyStatus} syncedAt={historySyncedAt} cacheError={historyCacheError} />
      {historyError ? <Text style={{ color: theme.colors.danger, marginHorizontal: 16 }}>{historyError}</Text> : null}
      {history === null ? (
        <ActivityIndicator color={theme.colors.primary} style={{ marginTop: 24 }} />
      ) : history.length > 0 ? (
        <>
          <Text style={s.sectionLabel}>6 · PHYSICAL VISIT HISTORY</Text>
          {history.map((v) => (
            <Card key={v.id}>
              <View style={{ flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', marginBottom: 4 }}>
                <Text style={s.histRef}>{v.visit_reference}</Text>
                <Text style={s.histDate}>{String(v.visit_date || '').slice(0, 10)}</Text>
              </View>
              <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 6, marginBottom: 6 }}>
                <Text style={s.histPill}>{v.visit_status}</Text>
                {v.delivery_status ? <Text style={s.histPill}>{v.delivery_status}</Text> : null}
              </View>
              {v.remarks ? <Text style={s.histNote}>{v.remarks}</Text> : null}
              {v.recipient_name ? <Text style={s.histMeta}>Recipient: {v.recipient_name}</Text> : null}
              {v.snapshot_outstanding != null ? <Text style={s.histMeta}>Outstanding at visit: US$ {Number(v.snapshot_outstanding).toLocaleString()}</Text> : null}
              {v.snapshot_payment_status ? <Text style={s.histMeta}>Payment: {v.snapshot_payment_status}</Text> : null}
              {v.snapshot_case_status ? <Text style={s.histMeta}>Case: {v.snapshot_case_status}</Text> : null}
              {v.next_action ? <Text style={s.histMeta}>Next: {v.next_action}{v.next_followup_date ? ` · ${String(v.next_followup_date).slice(0, 10)}` : ''}</Text> : null}
              {v.gps_coordinate ? <Text style={s.histMeta}>📍 {v.gps_coordinate}</Text> : null}
              {v.evidence_photos?.length > 0 ? (
                <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 8, marginTop: 8 }}>
                  {v.evidence_photos.map((photo) => (
                    <TouchableOpacity key={photo.id} onPress={() => setActiveHistoryEvidence(photo)}>
                      {historyEvidenceUris[historyEvidenceKey(photo)]
                        ? <Image source={{ uri: historyEvidenceUris[historyEvidenceKey(photo)] }} style={{ width: 72, height: 72, borderRadius: 8 }} />
                        : <View style={{ width: 72, height: 72, borderRadius: 8, backgroundColor: theme.colors.bg, alignItems: 'center', justifyContent: 'center', padding: 4 }}>
                            <Text style={s.histMeta}>{evidenceStatusText(historyEvidenceStatuses[historyEvidenceKey(photo)])}</Text>
                          </View>}
                    </TouchableOpacity>
                  ))}
                </View>
              ) : null}
            </Card>
          ))}
        </>
      ) : null}
      <Modal visible={!!activeHistoryEvidence} transparent animationType="fade" onRequestClose={() => setActiveHistoryEvidence(null)}>
        <View style={s.lightbox}>
          {activeHistoryEvidence && historyEvidenceUris[historyEvidenceKey(activeHistoryEvidence)]
            ? <Image source={{ uri: historyEvidenceUris[historyEvidenceKey(activeHistoryEvidence)] }} style={s.lightboxImg} resizeMode="contain" />
            : <Text style={{ color: '#fff' }}>{evidenceStatusText(historyEvidenceStatuses[historyEvidenceKey(activeHistoryEvidence)])}</Text>}
          <TouchableOpacity style={s.lightboxClose} onPress={() => setActiveHistoryEvidence(null)}>
            <Text style={{ color: '#fff', fontWeight: '800', fontSize: 15 }}>Close</Text>
          </TouchableOpacity>
        </View>
      </Modal>
    </Screen>
  )
}

const s = StyleSheet.create({
  billHeader: { flexDirection: 'row', alignItems: 'center' },
  billNo: { fontSize: 18, fontWeight: '900', color: theme.colors.navy },
  addr: { fontSize: 13, color: theme.colors.textMuted, marginTop: 3, flexShrink: 1 },
  dueBadge: { backgroundColor: theme.colors.warningBg, borderRadius: 10, paddingHorizontal: 12, paddingVertical: 8, marginLeft: 12, alignItems: 'center' },
  dueLabel: { fontSize: 10, color: theme.colors.warning, fontWeight: '700' },
  dueValue: { fontSize: 14, color: theme.colors.warning, fontWeight: '900' },
  sectionLabel: { fontSize: 12, fontWeight: '800', color: theme.colors.navy, letterSpacing: 0.8, marginLeft: 16, marginTop: 20, marginBottom: 10, textTransform: 'uppercase' },
  input: { backgroundColor: '#fff', borderRadius: 12, paddingHorizontal: 14, paddingVertical: 12, fontSize: 15, borderWidth: 1.5, borderColor: theme.colors.border, marginHorizontal: 16, color: theme.colors.text },
  histRef: { fontSize: 13, fontWeight: '800', color: theme.colors.navy },
  histDate: { fontSize: 12, color: theme.colors.textLight },
  histPill: { backgroundColor: theme.colors.bg, borderRadius: 8, paddingHorizontal: 8, paddingVertical: 3, fontSize: 11, color: theme.colors.textMuted, fontWeight: '700', overflow: 'hidden' },
  histNote: { fontSize: 13, color: theme.colors.text, marginTop: 4, lineHeight: 18 },
  histMeta: { fontSize: 11, color: theme.colors.textLight, marginTop: 3 },
  lightbox: { flex: 1, backgroundColor: 'rgba(0,0,0,0.94)', justifyContent: 'center', alignItems: 'center', padding: 20 },
  lightboxImg: { width: '100%', height: '78%' },
  lightboxClose: { marginTop: 16, paddingHorizontal: 20, paddingVertical: 10 },
})
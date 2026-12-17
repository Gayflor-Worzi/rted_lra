import { useCallback, useEffect, useRef, useState } from 'react'
import { getOfflineDraft, saveOfflineDraft, deleteOfflineDraft } from './db'
import { shouldRestoreDraft } from './offlineDraftStore.mjs'

export function useOfflineDraft(draftKey, userId, value, restore, shouldSave = true) {
  const restoreRef = useRef(restore)
  restoreRef.current = restore
  const serializedValue = JSON.stringify(value)
  const serializedValueRef = useRef(serializedValue)
  serializedValueRef.current = serializedValue
  const [ready, setReady] = useState(false)
  const [error, setError] = useState('')
  const suppressedValue = useRef(null)
  const identity = JSON.stringify([userId, draftKey])
  const hydrationRef = useRef({ identity, initialValue: serializedValue, hasUserEdited: false })
  if (hydrationRef.current.identity !== identity) {
    hydrationRef.current = { identity, initialValue: serializedValue, hasUserEdited: false }
  } else if (!ready && serializedValue !== hydrationRef.current.initialValue) {
    hydrationRef.current.hasUserEdited = true
  }

  useEffect(() => {
    let active = true
    setReady(false)
    if (userId == null) {
      setReady(true)
      return () => { active = false }
    }
    getOfflineDraft(userId, draftKey).then((draft) => {
      if (!active) return
      const hydration = hydrationRef.current
      if (draft && hydration.identity === identity && shouldRestoreDraft({
        hasUserEdited: hydration.hasUserEdited,
        currentValue: serializedValueRef.current,
        initialValue: hydration.initialValue,
      })) {
        restoreRef.current(draft)
      }
      setError('')
      setReady(true)
    }).catch((cause) => {
      if (!active) return
      setError(cause?.message || 'The offline draft could not be loaded.')
      setReady(true)
    })
    return () => { active = false }
  }, [draftKey, identity, userId])

  useEffect(() => {
    if (!ready || userId == null || !shouldSave) return undefined
    const timer = setTimeout(() => {
      if (suppressedValue.current !== null) {
        if (suppressedValue.current === serializedValue) return
        suppressedValue.current = null
      }
      saveOfflineDraft(userId, draftKey, JSON.parse(serializedValue))
        .then(() => setError(''))
        .catch((cause) => setError(cause?.message || 'The offline draft could not be saved.'))
    }, 250)
    return () => clearTimeout(timer)
  }, [draftKey, ready, serializedValue, shouldSave, userId])

  const clear = useCallback(async () => {
    if (userId == null) throw new Error('An authenticated account is required to clear an offline draft.')
    suppressedValue.current = serializedValue
    await deleteOfflineDraft(userId, draftKey)
    setError('')
  }, [draftKey, serializedValue, userId])

  return { ready, error, clear }
}

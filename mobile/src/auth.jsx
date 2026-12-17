import { createContext, useContext, useState, useEffect, useCallback, useRef } from 'react'
import NetInfo from '@react-native-community/netinfo'
import * as SecureStore from 'expo-secure-store'
import * as Crypto from 'expo-crypto'
import api, { configureAuth } from './api'
import {
  getDb,
  getAuthToken,
  setAuthToken,
  deleteAuthToken,
  kvGet,
  kvSet,
  kvDel,
} from './db'
import { clearDecryptedEvidenceFiles } from './offlineEvidence'
import {
  normalizeOfflineEmail,
  createOfflinePasswordVerifier,
  offlineCredentialNeedsUpgrade,
  verifyOfflinePassword,
} from './offlineAuth.mjs'

const AuthCtx = createContext(null)
const SECURE_STORE_OPTIONS = { keychainAccessible: SecureStore.WHEN_UNLOCKED_THIS_DEVICE_ONLY }
const OFFLINE_AUTH_PREFIX = 'retd_lra.offline.auth.'
const OFFLINE_ACCOUNT_TOKEN_PREFIX = 'retd_lra.offline.token.'

async function accountIdentity(userId) {
  return Crypto.digestStringAsync(Crypto.CryptoDigestAlgorithm.SHA256, String(userId))
}

async function saveOfflineAccount(email, password, u, t) {
  const accountId = String(u.id)
  const identity = await accountIdentity(accountId)
  const saltBytes = Crypto.getRandomBytes(16)
  const credential = await createOfflinePasswordVerifier({
    email,
    password,
    saltBytes,
  })
  await SecureStore.setItemAsync(`${OFFLINE_AUTH_PREFIX}${identity}`, JSON.stringify(credential), SECURE_STORE_OPTIONS)
  await SecureStore.setItemAsync(`${OFFLINE_ACCOUNT_TOKEN_PREFIX}${identity}`, t, SECURE_STORE_OPTIONS)
  await kvSet(`offline_account:${normalizeOfflineEmail(email)}`, JSON.stringify({
    userId: accountId,
    user: u,
  }))
  await kvSet('offline:last_user', JSON.stringify(u))
}

async function loginOfflineAccount(email, password) {
  const mappingText = await kvGet(`offline_account:${normalizeOfflineEmail(email)}`)
  if (!mappingText) throw new Error('This account has not authenticated online on this device.')
  let mapping
  try {
    mapping = JSON.parse(mappingText)
  } catch {
    throw new Error('The saved offline account is invalid.')
  }
  if (!mapping?.userId || !mapping?.user) throw new Error('The saved offline account is invalid.')
  const identity = await accountIdentity(mapping.userId)
  const credentialText = await SecureStore.getItemAsync(`${OFFLINE_AUTH_PREFIX}${identity}`, SECURE_STORE_OPTIONS)
  if (!credentialText) throw new Error('The offline credential is unavailable. Connect and sign in online.')
  let credential
  try {
    credential = JSON.parse(credentialText)
  } catch {
    throw new Error('The offline credential is invalid.')
  }
  const valid = await verifyOfflinePassword({
    email,
    password,
    credential,
    legacyDigestString: (_algorithm, value) => Crypto.digestStringAsync(Crypto.CryptoDigestAlgorithm.SHA256, value),
  })
  if (!valid) throw new Error('Email or password is incorrect.')
  if (offlineCredentialNeedsUpgrade(credential)) {
    const upgradedCredential = await createOfflinePasswordVerifier({
      email,
      password,
      saltBytes: Crypto.getRandomBytes(16),
    })
    await SecureStore.setItemAsync(
      `${OFFLINE_AUTH_PREFIX}${identity}`,
      JSON.stringify(upgradedCredential),
      SECURE_STORE_OPTIONS,
    )
  }
  const token = await SecureStore.getItemAsync(`${OFFLINE_ACCOUNT_TOKEN_PREFIX}${identity}`, SECURE_STORE_OPTIONS)
  if (!token) throw new Error('The saved account session is unavailable. Connect and sign in online.')
  return { user: mapping.user, token }
}

async function revokeOfflineAccount(userId, email) {
  if (userId == null) return
  const identity = await accountIdentity(userId)
  await SecureStore.deleteItemAsync(`${OFFLINE_AUTH_PREFIX}${identity}`, SECURE_STORE_OPTIONS)
  await SecureStore.deleteItemAsync(`${OFFLINE_ACCOUNT_TOKEN_PREFIX}${identity}`, SECURE_STORE_OPTIONS)
  if (email) await kvDel(`offline_account:${normalizeOfflineEmail(email)}`)
}

export function AuthProvider({ children }) {
  const [user, setUser] = useState(null)
  const [token, setToken] = useState(null)
  const [loading, setLoading] = useState(true)
  const [initError, setInitError] = useState('')
  const [online, setOnline] = useState(null)
  const [sessionValidated, setSessionValidated] = useState(false)
  const [sessionVersion, setSessionVersion] = useState(0)
  const sessionRef = useRef({ userId: null, token: null, version: 0 })
  const sessionVersionRef = useRef(0)
  const logoutPromiseRef = useRef(null)

  useEffect(() => {
    ;(async () => {
      try {
        await getDb()
        await clearDecryptedEvidenceFiles()
        const t = await getAuthToken()
        const u = await kvGet('user')
        const restoredUser = u ? JSON.parse(u) : null
        if (t && restoredUser?.id !== null && restoredUser?.id !== undefined) {
          const version = sessionVersionRef.current + 1
          sessionVersionRef.current = version
          sessionRef.current = { userId: String(restoredUser.id), token: t, version }
          setSessionVersion(version)
          setToken(t)
          setUser(restoredUser)
        }
      } catch (error) {
        setInitError(error.message || 'Secure offline storage could not be initialized.')
      } finally {
        setLoading(false)
      }
    })()
  }, [])

  const logout = useCallback(async (requestedUserId = null) => {
    const currentSession = sessionRef.current
    if (requestedUserId != null && String(requestedUserId) !== String(currentSession.userId)) return
    if (logoutPromiseRef.current) return logoutPromiseRef.current
    const userId = currentSession.userId
    if (userId == null) return
    const version = currentSession.version + 1
    sessionVersionRef.current = version
    sessionRef.current = { userId: null, token: null, version }
    setSessionVersion(version)
    setToken(null)
    setUser(null)
    setSessionValidated(false)
    const cleanup = (async () => {
      await deleteAuthToken()
      await kvDel('user')
      await clearDecryptedEvidenceFiles(userId)
    })()
    logoutPromiseRef.current = cleanup
    try {
      await cleanup
    } finally {
      if (logoutPromiseRef.current === cleanup) logoutPromiseRef.current = null
    }
  }, [])

  const isSessionCurrent = useCallback((userId, authToken, version) => {
    const current = sessionRef.current
    return current.userId === String(userId)
      && current.token === authToken
      && current.version === version
  }, [])

  const validateSession = useCallback(async () => {
    const session = sessionRef.current
    if (!session.token || session.userId == null) return false
    setSessionValidated(false)
    try {
      const response = await api.get('/auth/me', {
        headers: { Authorization: `Bearer ${session.token}` },
        authUserId: session.userId,
      })
      const currentUser = response.data?.data
      const stillCurrent = sessionRef.current.version === session.version
        && String(sessionRef.current.userId) === session.userId
        && sessionRef.current.token === session.token
      if (!stillCurrent) return false
      if (currentUser?.id == null || String(currentUser.id) !== session.userId) {
        await revokeOfflineAccount(session.userId, user?.email)
        await logout(session.userId)
        return false
      }
      await kvSet('user', JSON.stringify(currentUser))
      setUser(currentUser)
      setSessionValidated(true)
      return true
    } catch (error) {
      const stillCurrent = sessionRef.current.version === session.version
        && String(sessionRef.current.userId) === session.userId
      if (stillCurrent && (error.response?.status === 401 || error.response?.status === 403)) {
        await revokeOfflineAccount(session.userId, user?.email)
        await logout(session.userId)
      }
      return false
    }
  }, [logout, user?.email])

  useEffect(() => {
    configureAuth(
      () => sessionRef.current.token,
      (requestConfig) => {
        const requestUserId = requestConfig?.authUserId
        if (requestUserId != null && String(requestUserId) !== String(sessionRef.current.userId)) return
        if (sessionRef.current.userId != null) {
          revokeOfflineAccount(sessionRef.current.userId, user?.email).catch(() => {})
        }
        return logout(requestUserId)
      },
      () => sessionRef.current.userId,
    )
  }, [logout, user?.email])

  useEffect(() => {
    let previousConnection = null
    const unsubscribe = NetInfo.addEventListener((state) => {
      const connected = state.isConnected === true && state.isInternetReachable !== false
      setOnline(connected)
      if (connected && token && previousConnection !== true) {
        validateSession()
      }
      previousConnection = connected
    })
    return unsubscribe
  }, [token, validateSession])

  const login = async (email, password) => {
    if (sessionRef.current.userId != null) await logout(sessionRef.current.userId)
    if (logoutPromiseRef.current) await logoutPromiseRef.current
    try {
      const r = await api.post('/auth/login', { email, password })
      const { user: u, token: t } = r.data.data
      if (!t || !u || u.id == null) throw Object.assign(new Error('Login response missing token or stable account ID.'), { response: r })
      await setAuthToken(t)
      await saveOfflineAccount(email, password, u, t)
      await kvSet('user', JSON.stringify(u))
      const version = sessionVersionRef.current + 1
      sessionVersionRef.current = version
      sessionRef.current = { userId: String(u.id), token: t, version }
      setSessionVersion(version)
      setToken(t)
      setUser(u)
      setSessionValidated(true)
    } catch (error) {
      const network = await NetInfo.fetch()
      const offline = network.isConnected !== true || network.isInternetReachable === false
      if (!offline && error?.response) throw error
      if (offline) {
        const { user: u, token: t } = await loginOfflineAccount(email, password)
        await setAuthToken(t)
        await kvSet('user', JSON.stringify(u))
        const version = sessionVersionRef.current + 1
        sessionVersionRef.current = version
        sessionRef.current = { userId: String(u.id), token: t, version }
        setSessionVersion(version)
        setToken(t)
        setUser(u)
        setSessionValidated(false)
        return
      }
      throw error
    }
  }

  const updateUser = async (patch) => {
    setUser((prev) => {
      const next = { ...(prev || {}), ...patch }
      kvSet('user', JSON.stringify(next))
      return next
    })
  }

  return (
    <AuthCtx.Provider value={{
      user,
      token,
      loading,
      initError,
      online,
      sessionValidated,
      sessionVersion,
      canUseOfflineCache: online === false || sessionValidated,
      isSessionCurrent,
      validateSession,
      login,
      logout,
      updateUser,
    }}>
      {children}
    </AuthCtx.Provider>
  )
}

export const useAuth = () => useContext(AuthCtx)

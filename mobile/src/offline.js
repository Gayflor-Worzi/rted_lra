import NetInfo from '@react-native-community/netinfo'
import { deleteReadCaches, readReadCache, writeReadCache } from './db'
import { Platform } from 'react-native'
import { selectWorkspaceRead } from './workspaceRead.mjs'
import { isNetworkDisconnected } from './offlineReadPolicy.mjs'

function canUseFallback(error) {
  const status = error?.response?.status
  return !status || [408, 425, 429].includes(status) || status >= 500
}

async function readFallbackCache({ module, cacheKey, user, cacheSelect, cacheCondition }, requestError) {
  const [cached, workspace, taskWorkspace] = await Promise.all([
    readReadCache(module, cacheKey, user.id),
    readReadCache(module, 'workspace', user.id),
    module === 'task_detail' ? readReadCache('tasks', 'workspace', user.id) : Promise.resolve(null),
  ])
  const workspaceCache = workspace?.status === 'cached' ? workspace : taskWorkspace?.status === 'cached' ? taskWorkspace : null
  const workspaceData = workspaceCache
    ? selectWorkspaceRead(module, cacheKey, workspaceCache.data, user.id)
    : null
  if (workspaceData !== null) {
    if (!cacheCondition(workspaceData)) {
      await deleteReadCaches(module, user.id)
      throw requestError
    }
    return {
      status: 'cached',
      data: cacheSelect ? cacheSelect(workspaceData) : workspaceData,
      syncedAt: workspaceCache.syncedAt,
    }
  }
  if (cached?.status === 'cached') {
    if (!cacheCondition(cached.data)) {
      await deleteReadCaches(module, user.id)
      throw requestError
    }
    return cached
  }
  if (cached?.status === 'expired') return cached
  throw requestError
}

export async function fetchOfflineRead({
  module,
  cacheKey,
  user,
  request,
  select = (response) => response?.data?.data,
  cacheSelect,
  cacheCondition = () => true,
  allowCache,
}) {
  if (!user?.id) throw new Error('Offline reads require an authenticated user.')

  const cacheAvailable = Platform.OS !== 'web'
  if (cacheAvailable && allowCache && isNetworkDisconnected(await NetInfo.fetch())) {
    return readFallbackCache(
      { module, cacheKey, user, cacheSelect, cacheCondition },
      new Error('Device is offline and no usable cached data is available.'),
    )
  }

  let response
  try {
    response = await request()
  } catch (requestError) {
    if ([401, 403].includes(requestError?.response?.status)) {
      await deleteReadCaches(module, user.id)
      throw requestError
    }
    if (!cacheAvailable || !allowCache || !canUseFallback(requestError)) throw requestError

    return readFallbackCache(
      { module, cacheKey, user, cacheSelect, cacheCondition },
      requestError,
    )
  }

  const data = select(response)
  if (!cacheAvailable) {
    return { status: 'live-cache-unavailable', data, syncedAt: new Date().toISOString() }
  }
  if (!cacheCondition(data)) {
    await deleteReadCaches(module, user.id)
    return { status: 'live-not-cached', data, syncedAt: new Date().toISOString() }
  }
  let cacheError = null
  try {
    await writeReadCache(module, cacheKey, user.id, cacheSelect ? cacheSelect(data) : data)
  } catch (error) {
    cacheError = error
  }
  return {
    status: cacheError ? 'live-cache-failed' : 'live',
    data,
    syncedAt: new Date().toISOString(),
    cacheError,
  }
}

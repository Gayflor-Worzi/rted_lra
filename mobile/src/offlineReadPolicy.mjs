export function isNetworkDisconnected(state) {
  return state?.isConnected === false || state?.isInternetReachable === false
}

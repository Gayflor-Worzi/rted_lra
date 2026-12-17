import { resolveApiBase } from './apiBase.mjs'

export const API_BASE = resolveApiBase(process.env.EXPO_PUBLIC_API_BASE)

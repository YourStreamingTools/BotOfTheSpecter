// Beta mirrors of the live Bot Control endpoints (public/api/bot/*.php).
export type BotType = 'stable' | 'beta' | 'v6' | 'kick'

export type Overview = {
  is_technical: boolean; is_acting_as: boolean
  has_verified_custom_bot: boolean; custom_bot_username: string | null
  kick_connected: boolean; kick_channel_name: string
  use_custom: number; use_self: number; use_custom_module: number
}
export type ListStatus = {
  success: boolean; beta_access: boolean; tier: string
  bot_is_mod: boolean; bot_mod_unknown?: boolean; bot_is_banned: boolean; bot_ban_reason: string; bot_mod_message: string
  stream: { db: string | null; ssh: string | null; twitch: string | null; final: string | null }
  stream_labels: Record<'db' | 'ssh' | 'twitch' | 'final', string>
  tooltips: Record<string, string>
}
export type BotStatus = {
  success: boolean; running: boolean; pid: number; version: string; latestVersion: string
  updateAvailable: boolean; codeUpdateAvailable: boolean; versionOutdated: boolean
  lastModified: string; lastRun: string; customModuleAvailable: boolean; message?: string
  v6Joined?: boolean; v6Status?: string | null
}
export type Limit = { requests_remaining: number | null; requests_limit: number; last_updated: string | null }
export type Limits = Record<'shazam' | 'exchangerate' | 'weather', Limit>
export type Service = { status: string; message?: string; latency_ms?: number; pid?: number; pid_running?: boolean }

async function getOnce<T>(url: string, timeoutMs: number): Promise<T> {
  const ctrl = new AbortController()
  const t = setTimeout(() => ctrl.abort(), timeoutMs)
  try {
    const r = await fetch(url, { credentials: 'same-origin', signal: ctrl.signal })
    if (!r.ok && r.status !== 200) throw new Error(`http_${r.status}`)
    return (await r.json()) as T
  } finally { clearTimeout(t) }
}

// A GET that waits up to 30s, tries once more if it timed out or the network dropped (not for polls: the next tick is the retry), and fails with plain words.
export async function get<T>(url: string, timeoutMs = 30000, retry = true): Promise<T> {
  const timedOut = (e: unknown) => e instanceof DOMException && e.name === 'AbortError'
  const dropped = (e: unknown) => e instanceof TypeError
  const plain = (e: unknown) => {
    if (timedOut(e)) return new Error('The server took too long to answer. Please try again.')
    if (dropped(e)) return new Error('Could not reach the server. Check your connection and try again.')
    if (e instanceof SyntaxError) return new Error('The server sent an unexpected answer. Please try again.')
    return e
  }
  try {
    return await getOnce<T>(url, timeoutMs)
  } catch (e) {
    if (!retry || (!timedOut(e) && !dropped(e))) throw plain(e)
    try {
      return await getOnce<T>(url, timeoutMs)
    } catch (e2) { throw plain(e2) }
  }
}

// Wraps a poll so a tick is skipped while the previous one is still waiting on the server.
export function skipIfBusy(fn: () => Promise<void>): () => Promise<void> {
  let busy = false
  return async () => {
    if (busy) return
    busy = true
    try { await fn() } finally { busy = false }
  }
}

// Plain words for a failed request; a POST may have reached the server before it timed out, so say to check first.
export function plainError(e: unknown, isPost = false): unknown {
  if (e instanceof DOMException && e.name === 'AbortError') return new Error(isPost ? 'The server took too long to answer. If you were saving something, check whether it went through before trying again.' : 'The server took too long to answer. Please try again.')
  if (e instanceof TypeError) return new Error('Could not reach the server. Check your connection and try again.')
  if (e instanceof SyntaxError) return new Error('The server sent an unexpected answer. Please try again.')
  return e
}

// One fetch that gives up after timeoutMs (no retry), failing with plainError.
export async function fetchTimed(url: string, init: RequestInit = {}, timeoutMs = 30000): Promise<Response> {
  const ctrl = new AbortController()
  const t = setTimeout(() => ctrl.abort(), timeoutMs)
  try { return await fetch(url, { ...init, signal: ctrl.signal }) }
  catch (e) { throw plainError(e, init.method === 'POST') }
  finally { clearTimeout(t) }
}

export async function readJson<T>(r: Response): Promise<T> {
  try { return (await r.json()) as T } catch (e) { throw plainError(e) }
}

export async function post<T>(url: string, body: Record<string, string>, timeoutMs = 30000): Promise<T> {
  const r = await fetchTimed(url, {
    method: 'POST', credentials: 'same-origin',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
    body: new URLSearchParams(body).toString(),
  }, timeoutMs)
  return readJson<T>(r)
}

export const fetchOverview = () => get<Overview>('/api/bot/overview.php')
export const fetchList = () => get<ListStatus>('/api/bot/overview.php?ajax_action=list', 20000)
export const fetchBotStatus = (bot: BotType) => get<BotStatus>(`/api/bot/check_bot_status.php?bot=${bot}&_t=${Date.now()}`)
export const fetchLimits = () => get<Limits>('/api/bot/api_limits.php')
export const fetchService = (svc: string) => get<Service>(`/api/bot/api_status.php?service=${svc}`)

export function botAction(action: 'run' | 'stop' | 'join' | 'leave', bot: BotType, opts: { useCustom: boolean; useSelf: boolean; loadModule: boolean }) {
  return post<{ success: boolean; message?: string }>('/api/bot/bot_action.php', {
    action, bot,
    use_custom_bot: opts.useCustom ? '1' : '0',
    use_self: opts.useSelf ? '1' : '0',
    load_custom_module: opts.loadModule ? '1' : '0',
  })
}

export const saveUseCustom = (body: Record<string, string>) =>
  post<{ success: boolean; use_self?: number; use_custom?: number; message?: string }>('/api/bot/update_use_custom.php', body)
export const saveUseCustomModule = (on: boolean) =>
  post<{ success: boolean; message?: string }>('/api/bot/update_use_custom_module.php', { use_custom_module: on ? '1' : '0' })

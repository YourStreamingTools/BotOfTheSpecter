export type Onboarding = { ok: boolean; has_run: boolean | null; is_demo: boolean }

export async function fetchOnboarding(): Promise<Onboarding> {
  const r = await fetch('/api/onboarding.php', { credentials: 'same-origin' })
  if (!r.ok) throw new Error(`http_${r.status}`)
  return (await r.json()) as Onboarding
}

const k = (name: string, userId: string | number | null | undefined) => `specter.welcome.${name}.${userId ?? 'me'}`
const SESSION_KEY = 'specter.welcome.hidden.session'

function read(store: Storage, key: string): boolean {
  try { return store.getItem(key) === '1' } catch { return false }
}
function write(store: Storage, key: string) {
  try { store.setItem(key, '1') } catch { /* storage blocked: the guide returns next visit */ }
}

export const guideDismissedNow = () => read(sessionStorage, SESSION_KEY)
export const dismissGuideNow = () => write(sessionStorage, SESSION_KEY)
export const guideDismissedForever = (id: string | number | null | undefined) => read(localStorage, k('never', id))
export const dismissGuideForever = (id: string | number | null | undefined) => write(localStorage, k('never', id))
export const guideStarted = (id: string | number | null | undefined) => read(localStorage, k('started', id))
export const markGuideStarted = (id: string | number | null | undefined) => write(localStorage, k('started', id))

export type ModState = { success: boolean; is_mod?: boolean | null; message?: string }

export async function fetchBotMod(): Promise<ModState> {
  const r = await fetch('/api/bot/make_mod.php', { credentials: 'same-origin' })
  return (await r.json()) as ModState
}

export async function makeBotMod(): Promise<ModState> {
  const r = await fetch('/api/bot/make_mod.php', { method: 'POST', credentials: 'same-origin' })
  return (await r.json()) as ModState
}

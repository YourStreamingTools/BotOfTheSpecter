export type Onboarding = { ok: boolean; show: boolean }

export async function fetchOnboarding(): Promise<Onboarding> {
  const r = await fetch('/api/onboarding.php', { credentials: 'same-origin' })
  if (!r.ok) throw new Error(`http_${r.status}`)
  return (await r.json()) as Onboarding
}

export async function dismissGuideForever(): Promise<void> {
  await fetch('/api/onboarding.php', { method: 'POST', credentials: 'same-origin' })
}

const SESSION_KEY = 'specter.welcome.hidden.session'

export function guideDismissedNow(): boolean {
  try { return sessionStorage.getItem(SESSION_KEY) === '1' } catch { return false }
}
export function dismissGuideNow() {
  try { sessionStorage.setItem(SESSION_KEY, '1') } catch { /* storage blocked: the guide returns next visit */ }
}

export type ModState = { success: boolean; is_mod?: boolean | null; message?: string }

export async function fetchBotMod(): Promise<ModState> {
  const r = await fetch('/api/bot/make_mod.php', { credentials: 'same-origin' })
  return (await r.json()) as ModState
}

export async function makeBotMod(): Promise<ModState> {
  const r = await fetch('/api/bot/make_mod.php', { method: 'POST', credentials: 'same-origin' })
  return (await r.json()) as ModState
}

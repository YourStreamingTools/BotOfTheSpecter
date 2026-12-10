export type Onboarding = { ok: boolean; has_run: boolean | null; is_demo: boolean }

export async function fetchOnboarding(): Promise<Onboarding> {
  const r = await fetch('/api/onboarding.php', { credentials: 'same-origin' })
  if (!r.ok) throw new Error(`http_${r.status}`)
  return (await r.json()) as Onboarding
}

const key = (userId: string | number | null | undefined) => `specter.welcome.hidden.${userId ?? 'me'}`
export const welcomeHidden = (userId: string | number | null | undefined) => {
  try { return localStorage.getItem(key(userId)) === '1' } catch { return false }
}
export const hideWelcome = (userId: string | number | null | undefined) => {
  try { localStorage.setItem(key(userId), '1') } catch { /* storage blocked: card returns next visit */ }
}

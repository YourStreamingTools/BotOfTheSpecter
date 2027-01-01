// Account connects: api/connect/start.php sends the browser to the provider, which returns through the registered PHP page and then back here.
export type ConnectService = 'youtube' | 'spotify' | 'discord' | 'kick' | 'streamelements' | 'streamlabs'

const NAMES: Record<ConnectService, string> = { youtube: 'YouTube', spotify: 'Spotify', discord: 'Discord', kick: 'Kick', streamelements: 'StreamElements', streamlabs: 'StreamLabs' }

export const connectUrl = (s: ConnectService, from?: 'profile' | 'bot') => `/api/connect/start.php?service=${s}${from ? `&from=${from}` : ''}`

export function connectResult(search: string): { kind: 'ok' | 'warn' | 'error'; text: string } | null {
  const q = new URLSearchParams(search), s = q.get('connect') || '', r = q.get('result') || ''
  if (!r || !Object.prototype.hasOwnProperty.call(NAMES, s)) return null
  const n = NAMES[s as ConnectService]
  switch (r) {
    case 'ok': return { kind: 'ok', text: `Your ${n} account is connected.` }
    case 'readonly': return { kind: 'warn', text: `${n} is connected, but without permission to upload videos. Connect it again and allow uploads if you want Specter to upload your VODs.` }
    case 'denied': return { kind: 'warn', text: `${n} was not connected because the request was cancelled.` }
    case 'actas': return { kind: 'warn', text: `You can't connect ${n} while acting as another channel.` }
    case 'demo': return { kind: 'warn', text: `A demo account can't connect ${n}.` }
    case 'signin': return { kind: 'warn', text: `Sign in first, then connect ${n} again.` }
    case 'expired': return { kind: 'error', text: `That ${n} connect took too long or was already used. Try connecting again.` }
    case 'no_channel': return { kind: 'error', text: 'That Google account has no YouTube channel. Try again with the account that owns your channel.' }
    case 'missing_scope': return { kind: 'error', text: `${n} was not connected because a permission was left unticked. Try again and allow all of them.` }
    case 'no_refresh': return { kind: 'error', text: `${n} did not give Specter lasting access. Remove Specter from your Google account's connected apps, then try again.` }
    case 'bad_keys': return { kind: 'error', text: `${n} rejected your Client ID or Client Secret. Check the keys saved on the Media Player page, then connect again.` }
    default: return { kind: 'error', text: `${n} could not be connected. Try again, and contact support if it keeps happening.` }
  }
}

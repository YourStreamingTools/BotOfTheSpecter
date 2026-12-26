import { useEffect, useRef, useState } from 'react'
import Modal from '../../components/Modal'
import { openStream, startStream, stripAnsi } from '../termStream'
import { Confirm, getJson, LoadErr, Loading, post, ToastBar, useLoad, type Ask, type Res, type Toast } from '../ui'

// Moves channels from the retired per-channel bots onto SpecterSystems, the one shared bot service.
// Shows who has moved, why a channel could not join, the memory each side uses, tokens and mod status.
// Like the old page, every user's token is validated on load and an invalid one is renewed straight
// away, because that token is what the mod status lookup uses. Mod status follows each token check.
type U = { id: number; username: string; twitch_user_id: string; display_name: string; profile_image: string; custom_enabled: boolean }
type Inv = { username: string; bot_type?: string; pid?: number | string; uptime_seconds?: number | string | null; uptime_human?: string; custom?: boolean; last_seen_ago_seconds?: number; last_seen_at?: string; currently_running?: boolean; was_running?: boolean; host?: boolean }
type Running = { success: boolean; message?: string; bots: Inv[]; snapshot: { missing?: Inv[] } | null }
type Tok = { state: 'idle' | 'busy' | 'ok' | 'bad' | 'renewing' | 'renewed' | 'failed' | 'err'; text?: string }
type Mod = { state: 'busy' | 'mod' | 'banned' | 'not' | 'skip' | 'err'; reason?: string }
type Move = { success: boolean; message?: string; channels: Record<string, { joined: boolean; status: string }>; reachable: boolean; service_up: boolean; memory: Memory | null }
type Memory = { server: { ram_total: number; ram_used: number; swap_total: number; swap_used: number }; service: { ram: number; swap: number } | null; old_bots: { channels: number; ram: number; swap: number } }
const API = '/api/start_bots.php', MOVE = '/api/move_bots.php', BOT_ID = '971436498', BATCH = 5
const STATE: Record<string, [string, string]> = {
  joined: ['ok', 'In the channel'], joining: ['info', 'Joining'], checking: ['info', 'Checking moderator'], restarting: ['info', 'Restarting'], host_stopped: ['info', 'Waiting for the service'],
  not_mod: ['err', 'Not a moderator'], reauth_needed: ['err', 'Streamer must log in again'], custom_bot_unverified: ['err', 'Custom bot not verified'], chat_lost: ['err', 'Cannot read chat'], error: ['err', 'Could not join, retrying'],
}
const mb = (n: number) => n >= 1024 ? `${(n / 1024).toFixed(1)} GB` : `${Math.round(n)} MB`
const fmt = (s: string, ...v: (string | number)[]) => { let i = 0; return s.replace(/%s/g, () => String(v[i++] ?? '')) }
const lower = (s?: string) => String(s || '').toLowerCase()

export default function StartBots() {
  const { data, err, reload } = useLoad<{ users: U[]; L: Record<string, string> }>(API)
  const [inv, setInv] = useState<Running | null>(null), [invErr, setInvErr] = useState('')
  const [tok, setTok] = useState<Record<string, Tok>>({}), [mod, setMod] = useState<Record<string, Mod>>({})
  const [busy, setBusy] = useState<Record<string, string>>({}), [mv, setMv] = useState<Move | null>(null), [mvErr, setMvErr] = useState('')
  const [q, setQ] = useState(''), [toast, setToast] = useState<Toast | null>(null), [ask, setAsk] = useState<Ask>(null)
  const [con, setCon] = useState<{ user: string; status: string; tone: string; text: string } | null>(null), closeCon = useRef<() => void>(() => {}), conOut = useRef<HTMLPreElement>(null)
  const [moving, setMoving] = useState(''), [failed, setFailed] = useState<Record<string, string>>({}), halt = useRef(false)
  const ready = !!data

  const loadInv = async () => {
    setInvErr('')
    try { const r = await getJson<Running>(`${API}?get_running_bots=1`); if (!r.success) throw new Error(r.message || 'Error'); setInv(r); return r }
    catch (e) { setInvErr((e as Error).message); return null }
  }
  const loadMove = async () => {
    try { const r = await getJson<Move>(MOVE); if (!r.success) throw new Error(r.message || 'Error'); setMv(r); setMvErr('') }
    catch (e) { setMvErr((e as Error).message) }
  }
  const checkMod = async (id: string) => {
    if (id === BOT_ID) { setMod((m) => ({ ...m, [id]: { state: 'skip' } })); return }
    setMod((m) => ({ ...m, [id]: { state: 'busy' } }))
    try { const r = await post<Res & { is_mod?: boolean; is_banned?: boolean; ban_reason?: string }>(API, { check_bot_mod_status: 1, twitch_user_id: id }); setMod((m) => ({ ...m, [id]: !r.success ? { state: 'err' } : r.is_mod ? { state: 'mod' } : r.is_banned ? { state: 'banned', reason: r.ban_reason } : { state: 'not' } })) }
    catch { setMod((m) => ({ ...m, [id]: { state: 'err' } })) }
  }
  const allMods = async (users: U[]) => { const queue = users.filter((u) => u.twitch_user_id).map((u) => u.twitch_user_id); await Promise.all([0, 1, 2].map(async () => { while (queue.length) await checkMod(queue.shift()!) })) }
  useEffect(() => { if (!ready) return; loadInv(); loadMove(); allTokens(data!.users); const t = window.setInterval(() => { if (!document.hidden) void loadMove() }, 10000); return () => { window.clearInterval(t); halt.current = true; closeCon.current() } }, [ready]) // eslint-disable-line react-hooks/exhaustive-deps
  // validate() is declared after the early returns; it only reads state setters and L, which exist by then
  const allTokens = async (users: U[]) => { const queue = users.filter((u) => u.twitch_user_id).map((u) => u.twitch_user_id); await Promise.all([0, 1, 2].map(async () => { while (queue.length) await validateRef.current(queue.shift()!) })) }
  const validateRef = useRef<(id: string) => Promise<void>>(async () => {})
  useEffect(() => { if (conOut.current) conOut.current.scrollTop = conOut.current.scrollHeight }, [con?.text])

  if (err) return <LoadErr err={err} retry={reload} />
  if (!data) return <Loading />
  const L = data.L, l = (k: string, ...v: (string | number)[]) => fmt(L[k] ?? k, ...v)
  const typeLabel = (t?: string) => ({ beta: l('type_beta'), stable: l('type_stable'), custom: l('type_custom'), v6: l('type_v6') } as Record<string, string>)[lower(t)] || l('label_unknown')
  const typeTone = (t?: string) => ({ beta: 'info', stable: 'ok', custom: 'accent', v6: '' } as Record<string, string>)[lower(t)] ?? 'warn'
  const upt = (sec: number) => { if (!Number.isFinite(sec) || sec < 0) return l('label_unknown'); const t = Math.floor(sec); if (t < 60) return `${t}s`; const d = Math.floor(t / 86400), h = Math.floor((t % 86400) / 3600), m = Math.floor((t % 3600) / 60); return d ? `${d}d ${h}h ${m}m` : h ? `${h}h ${m}m` : `${m}m` }
  const ago = (sec?: number) => Number(sec) < 10 ? '<10s' : upt(Number(sec))
  const find = (u: string): Inv | null => {
    if (!inv) return null
    const live = inv.bots.find((b) => lower(b.username) === lower(u)); if (live) return { ...live, currently_running: true }
    const miss = (inv.snapshot?.missing || []).find((b) => lower(b.username) === lower(u)); return miss ? { ...miss, currently_running: false, was_running: true } : null
  }
  const missing = inv?.snapshot?.missing || []
  const onService = (u: U) => !!mv?.channels[u.twitch_user_id]?.joined
  const stateOf = (u: U) => mv?.channels[u.twitch_user_id]
  // Channels still on an old bot, or that were on one when the server went down
  const waiting = inv && mv ? data.users.filter((u) => { const i = find(u.username); return !!i && !i.host && lower(i.bot_type) !== 'kick' && !onService(u) }) : []
  const needsHelp = mv ? data.users.filter((u) => { const s = stateOf(u); return !!s && STATE[s.status]?.[0] === 'err' && (s.joined || s.status === 'not_mod') }) : []
  const joinedN = mv ? data.users.filter((u) => onService(u) && stateOf(u)?.status === 'joined').length : 0
  const totalN = new Set([...data.users.filter(onService), ...waiting, ...needsHelp].map((u) => u.id)).size
  const setB = (u: string, v: string) => setBusy((b) => ({ ...b, [u]: v }))

  const validate = async (id: string) => {
    setTok((t) => ({ ...t, [id]: { state: 'busy' } }))
    try {
      const r = await post<Res & { valid?: boolean; expires_in?: number; is_mod?: boolean; is_banned?: boolean; ban_reason?: string }>(API, { validate_user_token: 1, twitch_user_id: id })
      if (r.success && r.valid) {
        setTok((t) => ({ ...t, [id]: { state: 'ok', text: l('token_valid', Math.floor((r.expires_in || 0) / 3600)) } }))
        // validate_user_token reports is_mod false when its mod lookup fails, so only trust a yes or a ban here and recheck the rest.
        if (typeof r.is_mod !== 'undefined' && id !== BOT_ID) { if (r.is_mod) setMod((m) => ({ ...m, [id]: { state: 'mod' } })); else if (r.is_banned) setMod((m) => ({ ...m, [id]: { state: 'banned', reason: r.ban_reason } })); else checkMod(id) } else checkMod(id)
        return
      }
      setTok((t) => ({ ...t, [id]: { state: 'renewing' } }))
      const n = await post<Res & { expires_in?: number }>(API, { renew_user_token: 1, twitch_user_id: id })
      setTok((t) => ({ ...t, [id]: n.success ? { state: 'renewed', text: n.expires_in ? l('token_renewed_hours', Math.floor(n.expires_in / 3600)) : l('token_renewed') } : { state: 'failed', text: n.message } }))
      checkMod(id)
    } catch { setTok((t) => ({ ...t, [id]: { state: 'err' } })) }
  }
  validateRef.current = validate
  const refreshTokens = () => setAsk({ title: l('btn_refresh_token_status'), ok: l('btn_refresh_token_status'), text: <>This validates every user's tokens. Expired or invalid tokens are renewed automatically, the same as the old page. Continue for {data.users.length} user(s)?</>, run: async () => {
    setToast({ kind: 'ok', text: l('toast_refreshing_tokens', data.users.length) })
    await allTokens(data.users)
    setToast({ kind: 'ok', text: l('toast_token_refresh_complete') })
  } })
  const refreshStatus = async () => { setToast({ kind: 'ok', text: l('toast_refreshing_status') }); const r = await loadInv(); if (r) setToast({ kind: 'ok', text: l('toast_status_refreshed') }) }
  const refreshMods = async () => { setToast({ kind: 'ok', text: l('toast_refreshing_mods', data.users.length) }); await allMods(data.users); setToast({ kind: 'ok', text: l('toast_mod_refresh_complete') }) }
  const refreshAll = async () => { setToast({ kind: 'ok', text: l('toast_refreshing_all') }); await Promise.all([loadInv(), loadMove()]); await allTokens(data.users) }

  const moveOne = async (u: U): Promise<string> => {
    setB(u.username, 'move')
    try {
      const r = await post(MOVE, { move_channel: 1, twitch_user_id: u.twitch_user_id })
      setFailed((f) => { const n = { ...f }; if (r.success) delete n[u.username]; else n[u.username] = r.message || 'The move failed.'; return n })
      return r.success ? '' : r.message || 'The move failed.'
    } catch (e) { const m = (e as Error).message; setFailed((f) => ({ ...f, [u.username]: m })); return m } finally { setB(u.username, '') }
  }
  const move = (u: U, old: boolean) => setAsk({ title: old ? 'Move to SpecterSystems' : 'Join with SpecterSystems', ok: old ? 'Move channel' : 'Join channel',
    text: old ? <>This stops the old bot in <strong>{u.username}</strong> and SpecterSystems joins in its place.</> : <>SpecterSystems joins <strong>{u.username}</strong>. No bot is running there now.</>,
    run: async () => { const e = await moveOne(u); setToast(e ? { kind: 'err', text: `${u.username}: ${e}` } : { kind: 'ok', text: `${u.username} is joining SpecterSystems.` }); await Promise.all([loadMove(), loadInv()]) } })
  const moveMany = (list: U[]) => setAsk({ title: `Move ${list.length} channel${list.length === 1 ? '' : 's'}`, ok: `Move ${list.length}`, danger: true,
    text: <><p>Each old bot is stopped and SpecterSystems joins in its place, one channel at a time. Keep this page open until it finishes.</p><p className="muted">{list.map((u) => u.username).join(', ')}</p></>,
    run: async () => {
      let ok = 0, bad = 0; halt.current = false
      for (let n = 0; n < list.length && !halt.current; n++) {
        setMoving(`Moving ${list[n].username} (${n + 1} of ${list.length})`)
        if (await moveOne(list[n])) bad++; else ok++
        if (n % BATCH === BATCH - 1) void loadMove()
      }
      const left = list.length - ok - bad
      setMoving(''); await Promise.all([loadMove(), loadInv()])
      setToast({ kind: bad ? 'err' : 'ok', text: `${ok} moved${bad ? `, ${bad} failed (the reason is on each row)` : ''}${left ? `, ${left} not started` : ''}.` })
    } })
  const leave = (u: U) => setAsk({ title: 'Leave channel', ok: 'Leave channel', danger: true, text: <>SpecterSystems leaves <strong>{u.username}</strong>, and the channel has no bot until it joins again.</>, run: async () => {
    setB(u.username, 'leave')
    try { const r = await post(MOVE, { leave_channel: 1, twitch_user_id: u.twitch_user_id }); setToast({ kind: r.success ? 'ok' : 'err', text: `${u.username}: ${r.message || 'The change could not be saved.'}` }) }
    catch (e) { setToast({ kind: 'err', text: `${u.username}: ${(e as Error).message}` }) } finally { setB(u.username, ''); await loadMove() }
  } })
  const stop = (u: U, i: Inv) => setAsk({ title: l('stop_confirm_title'), ok: l('stop_confirm_btn'), danger: true, text: l('stop_confirm_text', u.username), run: async () => {
    setB(u.username, 'stop'); setToast({ kind: 'ok', text: l('toast_stopping', u.username) })
    try { const r = await post(API, { stop_bot: 1, username: u.username, bot_type: lower(i.bot_type) || 'stable', pid: i.was_running ? 0 : Number(i.pid) || 0 }); setToast({ kind: r.success ? 'ok' : 'err', text: r.message || l(r.success ? 'stop_success' : 'stop_failed_default') }); await loadInv() }
    catch { setToast({ kind: 'err', text: l('network_error_stop', u.username) }) } finally { setB(u.username, '') }
  } })
  const makeMod = (u: U) => setAsk({ title: l('btn_make_mod'), ok: l('btn_make_mod'), text: <>{l('btn_make_mod_title')} in <strong>{u.username}</strong>'s channel?</>, run: async () => {
    setMod((m) => ({ ...m, [u.twitch_user_id]: { state: 'busy' } }))
    try { const r = await post(API, { make_bot_mod: 1, twitch_user_id: u.twitch_user_id }); setToast({ kind: r.success ? 'ok' : 'err', text: r.success ? l('make_mod_success_text') : `${l('make_mod_failed_title')}: ${r.message || l('make_mod_failed_html')}` }) }
    catch { setToast({ kind: 'err', text: l('make_mod_error_text') }) }
    await checkMod(u.twitch_user_id)
  } })
  const attach = async (u: U) => {
    closeCon.current()
    setCon({ user: u.username, status: l('console_connecting'), tone: 'info', text: '' })
    try {
      const r = await startStream('bots', `tail -n 200 -f /home/botofthespecter/logs/crash/${u.username.replace(/[^A-Za-z0-9_]/g, '')}.log 2>/dev/null`, { safe: false })
      if (!r.ok || !r.stream) throw new Error(r.error || l('console_stream_disconnected'))
      setCon((c) => c && { ...c, status: l('console_live'), tone: 'ok' })
      closeCon.current = openStream(r.stream, {
        out: (t) => { if (!t.startsWith('Executing on ')) setCon((c) => c && { ...c, text: c.text + stripAnsi(t) + '\n' }) },
        done: () => setCon((c) => c && { ...c, status: l('console_stream_ended'), tone: 'warn' }),
        lost: () => setCon((c) => c && { ...c, status: l('console_stream_disconnected'), tone: 'err' }),
      })
    } catch (e) { setCon((c) => c && { ...c, status: (e as Error).message, tone: 'err' }) }
  }
  const closeConsole = () => { closeCon.current(); closeCon.current = () => {}; setCon(null) }

  const term = q.trim().toLowerCase()
  const rows = data.users.filter((u) => !term || u.username.toLowerCase().includes(term) || u.display_name.toLowerCase().includes(term) || u.twitch_user_id.includes(term))
  const tokPill = (t?: Tok) => !t || t.state === 'idle' ? <span className="pill" title="Use Refresh Token Status to check">Not checked</span>
    : t.state === 'busy' ? <span className="pill">{l('token_validating')}</span> : t.state === 'renewing' ? <span className="pill pill-warn">{l('token_invalid_renewing')}</span>
    : t.state === 'ok' || t.state === 'renewed' ? <span className="pill pill-ok"><i className="fas fa-check-circle" /> {t.text}</span>
    : t.state === 'failed' ? <span className="pill pill-err" title={t.text}>{l('token_renewal_failed')}</span> : <span className="pill pill-err">{l('error')}</span>
  const modPill = (id: string, running: boolean) => { const m = mod[id]; return !m || m.state === 'busy' ? <span className="bp-skel adm-skel-pill" aria-label={l('status_checking')} />
    : m.state === 'skip' ? <span className="pill pill-info">{l('mod_skipped')}</span> : m.state === 'mod' ? <span className="pill pill-ok"><i className="fas fa-check-circle" /> {l('mod_is_moderator')}</span>
    : m.state === 'banned' ? <span className="pill pill-err" title={l('mod_reason_prefix') + (m.reason || l('mod_no_reason'))}><i className="fas fa-ban" /> {l('mod_banned')}</span>
    : m.state === 'not' ? <span className="pill pill-warn"><i className="fas fa-exclamation-triangle" /> {running ? l('mod_running_without_mod') : l('mod_not_a_moderator')}</span> : <span className="pill pill-err">{l('mod_check_failed')}</span> }

  const mem = mv?.memory, memNote = mv?.reachable ? 'Shows after the bot server restarts' : 'Not available'

  return (
    <div className="cmds adm">
      <section className="card">
        <h2 className="card-h"><i className="fas fa-play-circle" /> {l('page_title')}</h2>
        <p className="muted adm-gap">SpecterSystems runs every channel from one service. Move the channels that are still on an old bot, or join a channel that has none.</p>
        <div className="adm-stats adm-gap">
          <div className="adm-stat adm-stat-accent"><span className="adm-stat-label">Moved to SpecterSystems</span><span className="adm-stat-val">{inv && mv ? `${joinedN} of ${totalN}` : '-'}</span><span className="muted small">{waiting.length} still to move{needsHelp.length ? `, ${needsHelp.length} need attention` : ''}</span></div>
          <div className={`adm-stat ${mv && mv.reachable && !mv.service_up ? 'adm-stat-err' : 'adm-stat-ok'}`}><span className="adm-stat-label">SpecterSystems memory</span><span className="adm-stat-val">{mem?.service ? mb(mem.service.ram + mem.service.swap) : '-'}</span><span className="muted small">{mv && mv.reachable && !mv.service_up ? 'The service is not running' : mem?.service ? `${mb(mem.service.ram)} RAM, ${mb(mem.service.swap)} swap` : memNote}</span></div>
          <div className="adm-stat adm-stat-warn"><span className="adm-stat-label">Old bots memory</span><span className="adm-stat-val">{mem ? mb(mem.old_bots.ram + mem.old_bots.swap) : '-'}</span><span className="muted small">{mem ? `${mem.old_bots.channels} channel${mem.old_bots.channels === 1 ? '' : 's'}, ${mb(mem.old_bots.swap)} of it in swap` : memNote}</span></div>
          <div className="adm-stat"><span className="adm-stat-label">Bot server RAM</span><span className="adm-stat-val">{mem ? `${mb(mem.server.ram_used)} of ${mb(mem.server.ram_total)}` : '-'}</span><span className="muted small">{mem ? `${mb(mem.server.swap_used)} of ${mb(mem.server.swap_total)} swap used` : memNote}</span></div>
        </div>
        {mvErr && <div className="notice notice-error adm-gap">{mvErr}</div>}
        {mv && !mv.reachable && <div className="notice notice-error adm-gap">The bot server did not answer, so running bots and memory are unknown.</div>}
        <div className="adm-inline adm-gap">
          <button type="button" className="btn btn-ok" disabled={!waiting.length || !!moving} onClick={() => moveMany(waiting)}><i className={`fas ${moving ? 'fa-spinner fa-spin' : 'fa-right-left'}`} /> {moving || `Move all (${waiting.length})`}</button>
          <button type="button" className="btn" disabled={waiting.length <= BATCH || !!moving} onClick={() => moveMany(waiting.slice(0, BATCH))}><i className="fas fa-arrow-right" /> Move next {BATCH}</button>
          {moving && <button type="button" className="btn btn-danger" onClick={() => { halt.current = true }}><i className="fas fa-stop" /> Stop after this one</button>}
        </div>
        {missing.length > 0 && <div className="notice notice-warn adm-gap adm-banner" role="status">
          <div><strong><i className="fas fa-exclamation-triangle" /> {l('snapshot_banner_title')}</strong>
            <p>{missing.length} old bot{missing.length === 1 ? ' was' : 's were'} running before and {missing.length === 1 ? 'is' : 'are'} not now, for example after a reboot. Use Move all to bring {missing.length === 1 ? 'it' : 'them'} back on SpecterSystems.</p>
            <p className="muted">{missing.slice(0, 12).map((m) => l('snapshot_list_item', m.username || '?', typeLabel(m.bot_type), ago(m.last_seen_ago_seconds))).join(' \u00b7 ')}{missing.length > 12 ? ` \u00b7 +${missing.length - 12}` : ''}</p></div>
          <button type="button" className="btn btn-warn" onClick={refreshStatus}><i className="fas fa-tasks" /> {l('btn_refresh_status')}</button>
        </div>}
        {invErr && <div className="notice notice-error adm-gap">{invErr}</div>}
        <div className="adm-inline adm-gap">
          <button type="button" className="btn btn-ghost" onClick={refreshAll}><i className="fas fa-sync-alt" /> {l('btn_refresh_all')}</button>
          <button type="button" className="btn" onClick={refreshStatus}><i className="fas fa-tasks" /> {l('btn_refresh_status')}</button>
          <button type="button" className="btn btn-ghost" onClick={refreshTokens}><i className="fas fa-key" /> {l('btn_refresh_token_status')}</button>
          <button type="button" className="btn btn-ghost" onClick={refreshMods}><i className="fas fa-user-shield" /> {l('btn_refresh_mod_status')}</button>
        </div>
        <div className="adm-inline adm-gap"><input className="input" type="search" value={q} placeholder={l('search_placeholder')} aria-label={l('search_placeholder')} onChange={(e) => setQ(e.target.value)} /></div>
        <div className="bp-table adm-left adm-sb"><table>
          <thead><tr><th>{l('th_user')}</th><th>{l('th_twitch_id')}</th><th>{l('th_bot_status')}</th><th>{l('th_bot_type')}</th><th>{l('th_running_for')}</th><th>{l('th_token_status')}</th><th>{l('th_mod_status')}</th><th>{l('th_actions')}</th></tr></thead>
          <tbody>{rows.map((u) => {
            const st = stateOf(u), on = onService(u), seen = find(u.username), i = on || seen?.host ? null : seen, live = !!i?.currently_running, was = !!i?.was_running, b = busy[u.username], m = mod[u.twitch_user_id]
            const up = i && live ? (i.uptime_seconds !== null && i.uptime_seconds !== undefined && i.uptime_seconds !== '' && Number.isFinite(Number(i.uptime_seconds)) ? upt(Number(i.uptime_seconds)) : (i.uptime_human || l('label_unknown'))) : ''
            return (
              <tr key={u.id}>
                <td><div className="adm-user">{u.profile_image && <img src={u.profile_image} alt="" width={32} height={32} loading="lazy" />}<span>{u.username}</span></div></td>
                <td>{u.twitch_user_id}</td>
                <td>{on ? <span className={`pill pill-${(STATE[st!.status] ?? ['info'])[0]}`}>{(STATE[st!.status] ?? ['', st!.status || 'Joining'])[1]}</span> : !inv ? (invErr ? <span className="pill pill-err">{l('error')}</span> : <span className="bp-skel adm-skel-pill" aria-label={l('status_checking')} />)
                  : live ? <span className="pill pill-ok"><i className="fas fa-check-circle" /> {l('status_running_pid', String(i!.pid))}</span>
                  : was ? <span className="pill pill-warn" title={l('status_last_seen_ago', ago(i!.last_seen_ago_seconds))}><i className="fas fa-exclamation-triangle" /> {l('status_was_running', ago(i!.last_seen_ago_seconds))}</span>
                  : <span className="pill pill-err"><i className="fas fa-times-circle" /> {l('status_not_running')}</span>}</td>
                <td>{on ? <span className="pill pill-accent">SpecterSystems</span> : inv && (live || was ? <span className={`pill pill-${typeTone(i!.bot_type)}`}>{typeLabel(i!.bot_type || 'stable')}</span> : <span className="pill">{l('status_bot_not_running')}</span>)}</td>
                <td>{inv && (live ? <span className="pill pill-info">{up}</span> : was ? <span className="pill pill-warn" title={i!.last_seen_at || ''}>{l('status_last_seen_ago', ago(i!.last_seen_ago_seconds))}</span> : <span className="pill">-</span>)}</td>
                <td>{tokPill(tok[u.twitch_user_id])}</td>
                <td>{modPill(u.twitch_user_id, live || on)}</td>
                <td><div className="adm-sb-acts">
                  {m?.state === 'not' && <button type="button" className="btn btn-warn" title={l('btn_make_mod_title')} onClick={() => makeMod(u)}><i className="fas fa-user-shield" /> <span className="lbl">{l('btn_make_mod')}</span></button>}
                  {on && <button type="button" className="btn btn-danger" title="Leave channel" disabled={!!b || !!moving} onClick={() => leave(u)}><i className={`fas ${b === 'leave' ? 'fa-spinner fa-spin' : 'fa-right-from-bracket'}`} /> <span className="lbl">Leave channel</span></button>}
                  {!on && inv && mv && <button type="button" className={`btn ${live || was ? 'btn-ok' : ''}`} title={live || was ? 'Move to SpecterSystems' : 'Join with SpecterSystems'} disabled={!!b || !!moving} onClick={() => move(u, live || was)}><i className={`fas ${b === 'move' ? 'fa-spinner fa-spin' : live || was ? 'fa-right-left' : 'fa-right-to-bracket'}`} /> {live || was ? 'Move' : 'Join'}</button>}
                  {(live || was) && <button type="button" className="btn btn-danger" disabled={!!b || !!moving} onClick={() => stop(u, i!)}><i className={`fas ${b === 'stop' ? 'fa-spinner fa-spin' : 'fa-stop'}`} /> <span className="lbl">{l('btn_stop')}</span></button>}
                  {(live || on) && <button type="button" className="btn btn-ghost" title={l('btn_attach_console_title')} onClick={() => attach(u)}><i className="fas fa-terminal" /> <span className="lbl">{l('btn_attach_console')}</span></button>}
                  {!on && (failed[u.username] || st?.status === 'not_mod') && <span className="pill pill-err" title={failed[u.username]}>{failed[u.username] || 'Left: Specter lost moderator'}</span>}
                </div></td>
              </tr>)
          })}</tbody>
        </table></div>
      </section>
      {con && <Modal title={l('console_title_prefix', con.user)} icon="fas fa-terminal" wide onClose={closeConsole}>
        <p><span className={`pill pill-${con.tone}`}>{con.status}</span></p>
        <pre ref={conOut} className="adm-log adm-out adm-console">{con.text}</pre>
        <div className="modal-acts"><button type="button" className="btn btn-danger" title={l('console_close_title')} onClick={closeConsole}><i className="fas fa-times" /> {l('console_close')}</button></div>
      </Modal>}
      <Confirm ask={ask} onClose={() => setAsk(null)} />
      {toast && <ToastBar t={toast} onClose={() => setToast(null)} />}
    </div>
  )
}

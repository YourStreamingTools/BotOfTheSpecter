import { useEffect, useMemo, useRef, useState, type ReactNode } from 'react'
import { fetchChannel, type ChannelData } from '../api'
import { formatDateTime, formatLurkDuration, formatWatchTime, PERMISSION_LABELS } from '../format'
import { Avatar, Empty, Loading, LongList, SearchField } from '../ui'
import ChannelNotes from './ChannelNotes'
import MemorialPage from './MemorialPage'

// One line of a list. Bars and rank numbers only show on ranked lists.
type Row = { key: string; find: string; rank?: number; share?: number; body: ReactNode }
type Section = { id: string; label: string; title: string; about: string; find: string; empty: string; ranked?: boolean; rows: Row[] }

const count = (n: number, one: string, many = one + 's') => `${n.toLocaleString()} ${n === 1 ? one : many}`

function linked(text: string): ReactNode {
  return text.split(/(https?:\/\/[^\s<>"]+)/g).map((part, i) => {
    if (i % 2 === 0) return part
    const url = part.replace(/[.,!?;:)]+$/, '')
    return <span key={i}><a href={url} target="_blank" rel="noopener noreferrer nofollow">{url.replace(/^https?:\/\/(www\.)?/, '')}</a>{part.slice(url.length)}</span>
  })
}

function Copy({ text }: { text: string }) {
  const [done, setDone] = useState(false)
  useEffect(() => {
    if (!done) return
    const t = window.setTimeout(() => setDone(false), 1500)
    return () => window.clearTimeout(t)
  }, [done])
  return (
    <button type="button" className="m-copy" title={done ? 'Copied' : 'Copy'} aria-label={done ? `Copied ${text}` : `Copy ${text}`} onClick={() => navigator.clipboard?.writeText(text).then(() => setDone(true), () => undefined)}>
      <i className={done ? 'fa-solid fa-check' : 'fa-regular fa-copy'} aria-hidden="true" />
    </button>
  )
}

function command(name: string, text: ReactNode, permission: string, cooldown: string): ReactNode {
  return (
    <div className="m-cmd">
      <strong className="m-cmd-name">!{name}</strong>
      <div className="m-cmd-text">{text}</div>
      <div className="m-cmd-end">{permission !== 'everyone' && <span className="m-pill">{PERMISSION_LABELS[permission] || permission}</span>}<span>{cooldown}</span><Copy text={'!' + name} /></div>
    </div>
  )
}

function builtinCooldown(c: { cooldown_rate: number; cooldown_time: number; cooldown_bucket: string }): string {
  if (c.cooldown_rate <= 0 || c.cooldown_time <= 0) return 'No cooldown'
  const base = c.cooldown_rate === 1 ? `${c.cooldown_time}s cooldown` : `${c.cooldown_rate} uses per ${c.cooldown_time}s`
  const bucket = (c.cooldown_bucket || 'default').toLowerCase()
  return base + (bucket === 'user' ? ' per viewer' : bucket.startsWith('mod') ? ' (mods share)' : ' (shared)')
}

type Score = { name: string; detail?: string; value: number; shown?: string }

function ranked(items: Score[]): Row[] {
  const sorted = [...items].sort((a, b) => b.value - a.value)
  const top = Math.max(1, sorted[0]?.value || 0)
  return sorted.map((s, i) => ({
    key: `${i}-${s.name}`, find: `${s.name} ${s.detail || ''}`, rank: i + 1, share: Math.max(0, s.value / top) * 100,
    body: <><span><strong>{s.name}</strong>{s.detail && <small> {s.detail}</small>}</span><span>{s.shown ?? s.value.toLocaleString()}</span></>,
  }))
}

function sections(d: ChannelData, reward: string): Array<{ group: string; items: Section[] }> {
  const all = d.commands || [], on = all.filter((c) => c.status === 'Enabled'), off = all.length - on.length
  const builtin = d.builtin_commands || [], rewards = d.reward_counts || []
  const cats = new Map((d.todo_categories || []).map((c) => [String(c.id), c.category]))
  const people = (id: string, label: string, thing: string, items: Score[]): Section =>
    ({ id, label, title: label, about: `${count(items.length, 'person', 'people')}, most ${thing} first`, find: 'Search people', empty: `No ${thing} counted yet.`, ranked: true, rows: ranked(items) })

  return [
    { group: 'Commands', items: [
      { id: 'customCommands', label: 'Custom', title: 'Custom commands', about: `${count(on.length, 'command')} made for this channel${off ? `, ${off} turned off` : ''}`, find: 'Search commands', empty: 'This channel has no custom commands.',
        rows: on.map((c) => ({ key: c.command, find: `!${c.command} ${c.response}`, body: command(c.command, linked((c.response || '').replace(/^\/me\s+(-\s+)?/i, '')), c.permission, Number(c.cooldown) > 0 ? `${c.cooldown}s cooldown` : 'No cooldown') })) },
      { id: 'builtinCommands', label: 'Built-in', title: 'Built-in commands', about: `${count(builtin.length, 'command')} turned on in this channel`, find: 'Search commands', empty: 'No built-in commands are turned on.',
        rows: builtin.map((c) => ({ key: c.command, find: `!${c.command} ${c.aliases.map((a) => '!' + a).join(' ')} ${c.description}`,
          body: command(c.command, <>{c.description}<small>Use: {c.syntax.join(' or ')}</small>{c.aliases.length > 0 && <small>Also: {c.aliases.map((a) => '!' + a).join(', ')}</small>}</>, c.permission, builtinCooldown(c)) })) },
    ] },
    { group: 'Leaderboards', items: [
      { ...people('watchTime', 'Watch time', 'watch time', (d.watch_time || []).map((w) => {
        const live = Number(w.total_watch_time_live) || 0, offline = Number(w.total_watch_time_offline) || 0
        return { name: w.username, value: live, shown: formatWatchTime(live), detail: offline > 0 ? `${formatWatchTime(offline)} offline` : '' }
      })) },
      { id: 'deaths', label: 'Deaths', title: 'Deaths', about: `${count((d.game_deaths || []).length, 'game')}, most deaths first`, find: 'Search games', empty: 'No deaths counted yet.', ranked: true, rows: ranked((d.game_deaths || []).map((g) => ({ name: g.game_name, value: Number(g.death_count) }))) },
      people('hugs', 'Hugs', 'hugs', (d.hug_counts || []).map((r) => ({ name: r.username, value: Number(r.hug_count) }))),
      people('highfives', 'High fives', 'high fives', (d.highfive_counts || []).map((r) => ({ name: r.username, value: Number(r.highfive_count) }))),
      people('kisses', 'Kisses', 'kisses', (d.kiss_counts || []).map((r) => ({ name: r.username, value: Number(r.kiss_count) }))),
      people('typos', 'Typos', 'typos', (d.typos || []).map((r) => ({ name: r.username, value: Number(r.typo_count) }))),
    ] },
    { group: 'Counts', items: [
      { id: 'rewardCounts', label: 'Rewards', title: 'Rewards', about: 'How often each person used a channel point reward', find: 'Search rewards or people', empty: 'No rewards used yet.', ranked: true,
        rows: ranked(rewards.filter((r) => !reward || r.reward_title === reward).map((r) => ({ name: r.user, detail: reward ? '' : r.reward_title || 'Deleted reward', value: Number(r.count) }))) },
      { id: 'custom', label: 'Custom counts', title: 'Custom counts', about: 'How often each counting command was used', find: 'Search commands', empty: 'Nothing counted yet.', ranked: true, rows: ranked((d.custom_counts || []).map((r) => ({ name: r.command, value: Number(r.count) }))) },
      { id: 'userCounts', label: 'User counts', title: 'User counts', about: 'How often each person used a counting command', find: 'Search people or commands', empty: 'Nothing counted yet.', ranked: true, rows: ranked((d.user_counts || []).map((r) => ({ name: r.user, detail: r.command, value: Number(r.count) }))) },
    ] },
    { group: 'Community', items: [
      { id: 'lurkers', label: 'Lurking now', title: 'Lurking now', about: `${count((d.lurkers || []).length, 'person', 'people')} lurking, longest first`, find: 'Search people', empty: 'Nobody is lurking right now.',
        rows: [...(d.lurkers || [])].sort((a, b) => new Date(a.start_time).getTime() - new Date(b.start_time).getTime()).map((l) => ({ key: l.user_id, find: l.display_name || l.user_id, body: <div className="m-plain"><strong>{l.display_name || l.user_id}</strong><span>{formatLurkDuration(l.start_time)}</span></div> })) },
      { id: 'quotes', label: 'Quotes', title: 'Quotes', about: `${count((d.quotes || []).length, 'quote')}, newest first`, find: 'Search quotes', empty: 'No quotes saved yet.',
        rows: (d.quotes || []).map((q) => ({ key: String(q.id), find: `${q.id} ${q.quote}`, body: <div className="m-quote"><span>#{q.id}</span><p>{q.quote}</p></div> })) },
      { id: 'todos', label: 'To-do', title: 'To-do list', about: `${count((d.todos || []).length, 'public task')}, newest first`, find: 'Search tasks', empty: 'No public tasks.',
        rows: (d.todos || []).map((t) => {
          const done = String(t.completed).toLowerCase() === 'yes' || Number(t.completed) === 1, cat = cats.get(String(t.category)) || String(t.category || '')
          return { key: String(t.id), find: `${t.objective} ${cat}`, body: <div className={'m-todo' + (done ? ' done' : '')}><i className={done ? 'fa-solid fa-circle-check' : 'fa-regular fa-circle'} aria-hidden="true" /><div><strong>{t.objective}</strong><small>#{t.id}, {done ? 'done' : 'not done'}{cat && `, ${cat}`}. Added {formatDateTime(t.created_at)}, updated {formatDateTime(t.updated_at)}</small></div></div> }
        }) },
      { id: 'notes', label: 'Notes', title: 'Notes', about: '', find: '', empty: '', rows: [] },
    ] },
  ]
}

export default function ChannelPage({ username, builtin }: { username: string; builtin: boolean }) {
  const [data, setData] = useState<ChannelData | null>(null)
  const [failed, setFailed] = useState(false)
  // The open section sits after the # so a list can be linked to
  const [tab, setTab] = useState(() => window.location.hash.slice(1) || (builtin ? 'builtinCommands' : 'customCommands'))
  const [query, setQuery] = useState('')
  const [reward, setReward] = useState('')
  const side = useRef<HTMLElement>(null)

  useEffect(() => { fetchChannel(username).then((d) => { if (!d.ok && !d.status) throw new Error(); setData(d) }).catch(() => setFailed(true)) }, [username])
  useEffect(() => { if (data?.display_name) document.title = `${data.display_name} - BotOfTheSpecter Members` }, [data])

  // On phones the sections are one sideways row, so bring the open one into view
  useEffect(() => {
    const row = side.current, on = row?.querySelector<HTMLElement>('.on')
    if (row && on) row.scrollLeft = on.offsetLeft - row.offsetLeft - 16
  }, [data, tab])

  const groups = useMemo(() => data?.status === 'ok' ? sections(data, reward) : [], [data, reward])
  const list = groups.flatMap((g) => g.items)
  const open = list.find((s) => s.id === tab) || list[0]
  const rows = useMemo(() => {
    const q = query.trim().toLowerCase()
    return !open ? [] : q ? open.rows.filter((r) => (r.find || '').toLowerCase().includes(q)) : open.rows
  }, [open, query])

  if (failed) return <div className="m-wrap"><Empty icon="fa-triangle-exclamation" title="This channel did not load">Refresh the page to try again.</Empty></div>
  if (!data) return <div className="m-wrap"><Loading /></div>
  if (data.status === 'not_found' || data.status === 'invalid') return <div className="m-wrap"><Empty icon="fa-magnifying-glass" title="Channel not found">We couldn&rsquo;t find <strong>{username}</strong> on BotOfTheSpecter. Check the spelling, or it may not have signed up yet.</Empty></div>
  if (data.status === 'restricted') return <div className="m-wrap"><Empty icon="fa-user-lock" title="Channel restricted"><strong>{username}</strong> cannot be viewed. An administrator has suspended access to it.</Empty></div>
  if (data.status === 'deceased') {
    return <div className="m-memorial"><MemorialPage username={username} displayName={data.display_name || username} profileImage={data.profile_image} memorial={data.memorial || { lurkers: [], typos: [], deaths: [], hugs: [], watchtime: [] }} /></div>
  }

  const size = (s: Section) => s.id === 'notes' ? (data.notes || []).length : s.id === 'rewardCounts' ? (data.reward_counts || []).length : s.rows.length
  const rewardNames = [...new Set((data.reward_counts || []).map((r) => r.reward_title).filter(Boolean))].sort()
  const commands = (data.builtin_commands || []).length + (data.commands || []).filter((c) => c.status === 'Enabled').length
  const deaths = (data.game_deaths || []).length, lurking = (data.lurkers || []).length
  const facts = [count(commands, 'command'), deaths > 0 && `${count(deaths, 'game')} with deaths`, lurking > 0 && `${count(lurking, 'person', 'people')} lurking`].filter(Boolean).join(', ')

  function pick(id: string) {
    setTab(id); setQuery(''); setReward('')
    window.history.replaceState(null, '', '#' + id)
  }

  return (
    <div className="m-wrap">
      <section className="m-card m-channel">
        <Avatar src={data.profile_image} name={data.display_name} size={76} />
        <div className="m-channel-name"><h1>{data.display_name}</h1><p>{facts}</p></div>
        <div className="m-channel-go">
          <a className="m-btn m-btn-quiet" href={'https://www.twitch.tv/' + encodeURIComponent(username)} target="_blank" rel="noopener noreferrer"><i className="fa-brands fa-twitch" aria-hidden="true" /> Watch on Twitch</a>
          <a className="m-btn" href={'/' + encodeURIComponent(username) + '/store'}><i className="fa-solid fa-store" aria-hidden="true" /> Point store</a>
        </div>
      </section>
      <div className="m-split">
        <nav ref={side} className="m-card m-side" aria-label="Channel sections">
          {groups.map((g) => (
            <div key={g.group}>
              <h2>{g.group}</h2>
              {g.items.map((s) => <button key={s.id} type="button" aria-current={s === open ? 'true' : undefined} className={s === open ? 'on' : size(s) ? '' : 'zero'} onClick={() => pick(s.id)}>{s.label}<span>{size(s).toLocaleString()}</span></button>)}
            </div>
          ))}
        </nav>
        {open.id === 'notes' ? <ChannelNotes data={data} /> : (
          <section className="m-card m-panel">
            <div className="m-panel-head">
              <div><h2>{open.title}</h2><p>{open.about}</p></div>
              {size(open) > 0 && <SearchField key={open.id} value={query} onChange={setQuery} label={open.find} />}
            </div>
            {open.id === 'rewardCounts' && rewardNames.length > 1 && (
              <div className="m-chips" role="group" aria-label="Show one reward">
                {['', ...rewardNames].map((n) => <button key={n} type="button" aria-pressed={reward === n} className={'m-chip' + (reward === n ? ' on' : '')} onClick={() => setReward(n)}>{n || 'All rewards'}</button>)}
              </div>
            )}
            <LongList items={rows} ordered={open.ranked} empty={query ? `Nothing matches "${query}".` : open.empty}>
              {(r) => <li key={r.key}>{r.rank ? (
                <div className="m-rank">
                  <span className={'m-rank-no' + (r.rank <= 3 ? ' top' : '')}>{r.rank}</span>
                  <div className="m-rank-body"><div className="m-rank-line">{r.body}</div><div className="m-bar"><i className={r.rank <= 3 ? 'top' : ''} style={{ width: r.share + '%' }} /></div></div>
                </div>
              ) : r.body}</li>}
            </LongList>
          </section>
        )}
      </div>
    </div>
  )
}

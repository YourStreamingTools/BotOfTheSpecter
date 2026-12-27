import { useEffect, useRef, useState, type FormEvent, type KeyboardEvent, type ReactNode } from 'react'
import { fetchSuggestions, type SuggestItem } from './api'

export function Empty({ icon, title, children, back = true }: { icon: string; title: string; children?: ReactNode; back?: boolean }) {
  return (
    <div className="m-card m-empty">
      <i className={'fa-solid ' + icon} aria-hidden="true" />
      <h1>{title}</h1>
      {children && <p>{children}</p>}
      {back && <a href="/" className="m-btn m-btn-quiet">Search for a channel</a>}
    </div>
  )
}

export function Loading() {
  return (
    <div className="m-loading" role="status" aria-label="Loading">
      <span className="m-skel m-skel-head" />
      <span className="m-skel m-skel-body" />
    </div>
  )
}

export function Avatar({ src, name, size }: { src?: string | null; name: string; size: number }) {
  const [failed, setFailed] = useState(false)
  const box = { width: size, height: size }
  return src && !failed
    ? <img className="m-avatar" src={src} alt="" style={box} onError={() => setFailed(true)} />
    : <span className="m-avatar m-avatar-letter" style={{ ...box, fontSize: size * 0.42 }} aria-hidden="true">{(name[0] || '?').toUpperCase()}</span>
}

export function SearchField({ value, onChange, label }: { value: string; onChange: (v: string) => void; label: string }) {
  return (
    <label className="m-field">
      <i className="fa-solid fa-magnifying-glass" aria-hidden="true" />
      <input type="search" value={value} placeholder={label} aria-label={label} onChange={(e) => onChange(e.target.value)} />
    </label>
  )
}

// Accepts a name, an @name or a pasted twitch.tv address
function channelName(raw: string): string {
  return raw.trim().replace(/^(https?:\/\/)?(www\.)?twitch\.tv\//i, '').replace(/^@/, '').split(/[/?#]/)[0].toLowerCase()
}

// Channel search with suggestions. The large one is the home page, the small one sits in the header.
export function ChannelSearch({ large = false }: { large?: boolean }) {
  const [query, setQuery] = useState('')
  const [found, setFound] = useState<SuggestItem[]>([])
  const [open, setOpen] = useState(false)
  const [active, setActive] = useState(-1)
  const [note, setNote] = useState('')
  const wrap = useRef<HTMLFormElement>(null)
  const latest = useRef(0)
  const listId = large ? 'channel-matches' : 'channel-matches-top'

  useEffect(() => {
    const close = (e: MouseEvent) => { if (!wrap.current?.contains(e.target as Node)) setOpen(false) }
    document.addEventListener('click', close)
    return () => document.removeEventListener('click', close)
  }, [])

  useEffect(() => {
    const q = channelName(query), id = ++latest.current
    setActive(-1)
    if (!q) { setFound([]); setOpen(false); return }
    const timer = window.setTimeout(() => {
      fetchSuggestions(q)
        .then((items) => { if (id === latest.current) { setFound(items); setOpen(items.length > 0) } })
        .catch(() => { if (id === latest.current) { setFound([]); setOpen(false) } })
    }, 200)
    return () => window.clearTimeout(timer)
  }, [query])

  function submit(e: FormEvent) {
    e.preventDefault()
    const name = active >= 0 && found[active] ? found[active].username : channelName(query)
    if (/^[a-z0-9_]{1,64}$/i.test(name)) window.location.href = '/' + name
    else setNote(name ? 'Channel names only use letters, numbers and underscores.' : 'Type a channel name first.')
  }

  function keys(e: KeyboardEvent<HTMLInputElement>) {
    if (e.key === 'Escape') setOpen(false)
    if (!open || (e.key !== 'ArrowDown' && e.key !== 'ArrowUp')) return
    e.preventDefault()
    setActive((i) => e.key === 'ArrowDown' ? Math.min(i + 1, found.length - 1) : Math.max(i - 1, -1))
  }

  return (
    <form ref={wrap} className={'m-search' + (large ? ' m-search-lg' : '')} onSubmit={submit} role="search">
      <label className="m-field">
        <i className="fa-solid fa-magnifying-glass" aria-hidden="true" />
        <input
          type="search" autoComplete="off" spellCheck={false} autoFocus={large} value={query}
          placeholder={large ? 'Twitch channel name' : 'Find another channel'} aria-label="Twitch channel name"
          role="combobox" aria-expanded={open} aria-controls={listId} aria-autocomplete="list" aria-activedescendant={active >= 0 ? `${listId}-${active}` : undefined}
          onChange={(e) => { setQuery(e.target.value); setNote('') }} onFocus={() => setOpen(found.length > 0)} onKeyDown={keys}
        />
      </label>
      {large && <button type="submit" className="m-btn">Search</button>}
      {note && <p className="m-search-note" role="alert">{note}</p>}
      <ul id={listId} role="listbox" aria-label="Matching channels" className="m-card m-matches" hidden={!open}>
        {found.map((c, i) => (
          <li key={c.username} id={`${listId}-${i}`} role="option" aria-selected={i === active}>
            <a href={'/' + encodeURIComponent(c.username)} tabIndex={-1} className={i === active ? 'on' : ''}>
              <Avatar src={c.avatar} name={c.display_name} size={36} />
              <strong>{c.display_name}</strong>
              <span>@{c.username}</span>
            </a>
          </li>
        ))}
      </ul>
    </form>
  )
}

const STEP = 60

// Long lists draw a part at a time, adding more as the end comes into view
export function LongList<T>({ items, ordered = false, empty, children }: { items: T[]; ordered?: boolean; empty: string; children: (item: T, i: number) => ReactNode }) {
  const [shown, setShown] = useState(STEP)
  const end = useRef<HTMLButtonElement>(null)
  useEffect(() => setShown(STEP), [items])
  useEffect(() => {
    if (!end.current) return
    const seen = new IntersectionObserver((e) => { if (e[0].isIntersecting) setShown((n) => n + STEP) }, { rootMargin: '400px' })
    seen.observe(end.current)
    return () => seen.disconnect()
  }, [shown, items])
  if (!items.length) return <p className="m-none">{empty}</p>
  const List = ordered ? 'ol' : 'ul'
  return (
    <>
      <List className="m-list">{items.slice(0, shown).map(children)}</List>
      {shown < items.length && <button ref={end} type="button" className="m-more" onClick={() => setShown((n) => n + STEP)}>Showing {shown.toLocaleString()} of {items.length.toLocaleString()}. Show more</button>}
    </>
  )
}

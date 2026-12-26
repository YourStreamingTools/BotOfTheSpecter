import { useEffect, useState } from 'react'

type Item = { id: number; message: string; level: 'info' | 'success' | 'warning' | 'danger' }
const ICONS: Record<Item['level'], string> = { info: 'fa-circle-info', success: 'fa-circle-check', warning: 'fa-triangle-exclamation', danger: 'fa-circle-exclamation' }

// Admin-written bars shown at the top of the dashboard. Fails quietly: no bars is a fine answer.
export default function AnnouncementBars() {
  const [items, setItems] = useState<Item[]>([])
  useEffect(() => {
    let live = true
    const load = () => fetch('/api/announcements.php', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then((r) => (r.ok ? r.json() : null))
      .then((j) => { if (live && j?.ok && Array.isArray(j.announcements)) setItems(j.announcements) })
      .catch(() => {})
    void load()
    const t = window.setInterval(() => { if (!document.hidden) void load() }, 5 * 60 * 1000)
    return () => { live = false; window.clearInterval(t) }
  }, [])
  return <>{items.map((a) => (
    <div key={a.id} className={`ann-bar ann-${a.level}`} role="note">
      <i className={`fa-solid ${ICONS[a.level] ?? ICONS.info}`} aria-hidden="true" />
      <span>{a.message}</span>
    </div>
  ))}</>
}

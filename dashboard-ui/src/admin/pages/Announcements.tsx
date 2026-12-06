import { useState } from 'react'
import Modal from '../../components/Modal'
import { Confirm, LoadErr, Loading, post, ToastBar, useLoad, type Ask, type Toast } from '../ui'

type Level = 'info' | 'success' | 'warning' | 'danger'
type Ann = { id: number; message: string; level: Level; is_active: number; expires_at: string | null; expired: number; created_by: string; created_at: string }
type R = { success: boolean; msg?: string; is_active?: number }
const API = '/api/announcements.php'
const LEVELS: { id: Level; label: string; icon: string }[] = [
  { id: 'info', label: 'Info', icon: 'fa-circle-info' },
  { id: 'success', label: 'Good news', icon: 'fa-circle-check' },
  { id: 'warning', label: 'Warning', icon: 'fa-triangle-exclamation' },
  { id: 'danger', label: 'Urgent', icon: 'fa-circle-exclamation' },
]
const toLocalInput = (s: string | null) => (s ? s.replace(' ', 'T').slice(0, 16) : '')

export default function Announcements() {
  const { data, err, reload, setData } = useLoad<{ announcements: Ann[]; table_ready: boolean }>(API)
  const [form, setForm] = useState<{ id: number; message: string; level: Level; expires: string } | null>(null)
  const [saving, setSaving] = useState(false), [busy, setBusy] = useState(0)
  const [toast, setToast] = useState<Toast>(null), [ask, setAsk] = useState<Ask>(null)
  const fail = (x: unknown) => setToast({ kind: 'err', text: (x as Error).message })

  const save = async (e: React.FormEvent) => {
    e.preventDefault(); if (!form) return; setSaving(true)
    try {
      const r = await post<R>(API, { save_announcement: 1, id: form.id, message: form.message.trim(), level: form.level, expires_at: form.expires })
      if (!r.success) return setToast({ kind: 'err', text: r.msg || 'Something went wrong.' })
      setForm(null); setToast({ kind: 'ok', text: r.msg || 'Saved' }); await reload()
    } catch (x) { fail(x) } finally { setSaving(false) }
  }
  const toggle = async (a: Ann) => {
    setBusy(a.id)
    try {
      const r = await post<R>(API, { toggle_announcement: 1, id: a.id })
      if (!r.success) return setToast({ kind: 'err', text: 'Could not change the status.' })
      setData((d) => ({ ...d, announcements: d.announcements.map((x) => (x.id === a.id ? { ...x, is_active: r.is_active ?? 0 } : x)) }))
    } catch (x) { fail(x) } finally { setBusy(0) }
  }
  const del = (a: Ann) => setAsk({
    title: 'Delete Announcement', text: <p>Delete this announcement? It disappears from the dashboard straight away.</p>, ok: 'Yes, delete', danger: true,
    run: async () => {
      try {
        const r = await post<R>(API, { delete_announcement: 1, id: a.id })
        if (!r.success) return setToast({ kind: 'err', text: r.msg || 'Delete failed.' })
        setToast({ kind: 'ok', text: r.msg || 'Deleted' }); await reload()
      } catch (x) { fail(x) }
    },
  })
  const lvl = (l: Level) => LEVELS.find((x) => x.id === l) ?? LEVELS[0]

  return (
    <div className="cmds adm">
      <ToastBar t={toast} onClose={() => setToast(null)} />
      <Confirm ask={ask} onClose={() => setAsk(null)} />
      {form && (
        <Modal title={form.id ? 'Edit Announcement' : 'New Announcement'} icon="fa-solid fa-bullhorn" onClose={() => setForm(null)}>
          <form className="adm-form" onSubmit={save}>
            <label className="fld"><span className="fld-label">Message <small className="muted">(plain text, up to 500 characters)</small></span>
              <textarea className="input" data-autofocus required rows={3} maxLength={500} value={form.message} onChange={(e) => setForm({ ...form, message: e.target.value })} /></label>
            <label className="fld"><span className="fld-label">Style</span>
              <select className="input" value={form.level} onChange={(e) => setForm({ ...form, level: e.target.value as Level })}>
                {LEVELS.map((l) => <option key={l.id} value={l.id}>{l.label}</option>)}
              </select></label>
            <label className="fld"><span className="fld-label">Hide automatically at <small className="muted">(optional, server time)</small></span>
              <input className="input" type="datetime-local" value={form.expires} onChange={(e) => setForm({ ...form, expires: e.target.value })} /></label>
            {form.message.trim() && <div className={`ann-bar ann-${form.level}`} role="note"><i className={`fa-solid ${lvl(form.level).icon}`} aria-hidden="true" /><span>{form.message}</span></div>}
            <div className="modal-acts">
              <button type="button" className="btn btn-ghost" onClick={() => setForm(null)}>Cancel</button>
              <button type="submit" className="btn" disabled={saving}>Save</button>
            </div>
          </form>
        </Modal>
      )}
      <section className="card">
        <div className="card-head">
          <h2 className="card-h"><i className="fa-solid fa-bullhorn" /> Announcements</h2>
          <button type="button" className="btn" onClick={() => setForm({ id: 0, message: '', level: 'info', expires: '' })}><i className="fa-solid fa-plus" /> New Announcement</button>
        </div>
        <p className="muted adm-gap">Messages shown on the beta dashboard under the Version 6 notice, for everyone including signed-out visitors. Active ones appear newest first, and the five newest are shown. Changes go live within a minute.</p>
        {err && <LoadErr err={err} retry={reload} />}
        {!data && !err && <Loading />}
        {data && !data.table_ready && <div className="notice notice-error"><i className="fas fa-triangle-exclamation" /> <span>The announcements table does not exist yet. Apply the <code>beta_announcements</code> migration first.</span></div>}
        {data && data.table_ready && (data.announcements.length === 0 ? <div className="notice notice-info">No announcements yet.</div> : (
          <div className="bp-table adm-left"><table>
            <thead><tr><th>Message</th><th>Style</th><th>Status</th><th>Expires</th><th>Added</th><th>Actions</th></tr></thead>
            <tbody>{data.announcements.map((a) => (
              <tr key={a.id}>
                <td className="adm-desc">{a.message}</td>
                <td><i className={`fa-solid ${lvl(a.level).icon}`} /> {lvl(a.level).label}</td>
                <td><span className={`pill ${a.is_active && !a.expired ? 'pill-ok' : 'pill-err'}`}>{a.expired ? 'Expired' : a.is_active ? 'Live' : 'Hidden'}</span></td>
                <td>{a.expires_at ?? 'Never'}</td>
                <td>{a.created_at.slice(0, 10)}{a.created_by ? ` by ${a.created_by}` : ''}</td>
                <td><div className="bp-acts">
                  <button type="button" className="btn btn-ghost" title="Edit" aria-label="Edit announcement" onClick={() => setForm({ id: a.id, message: a.message, level: a.level, expires: toLocalInput(a.expires_at) })}><i className="fa-solid fa-pen" /></button>
                  <button type="button" className="btn btn-ghost" title="Show or hide" aria-label="Show or hide announcement" disabled={busy === a.id} onClick={() => toggle(a)}><i className={`fa-solid ${a.is_active ? 'fa-eye-slash' : 'fa-eye'}`} /></button>
                  <button type="button" className="btn btn-danger" title="Delete" aria-label="Delete announcement" onClick={() => del(a)}><i className="fa-solid fa-trash" /></button>
                </div></td>
              </tr>))}</tbody>
          </table></div>
        ))}
      </section>
    </div>
  )
}

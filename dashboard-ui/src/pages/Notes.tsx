import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import Combobox from '../components/Combobox'
import Modal from '../components/Modal'
import { UrlReveal } from '../components/UrlReveal'
import { get } from '../bot'
import { useVisibleInterval } from '../useVisibleInterval'
import { markdownSnippet, renderMarkdown, toggleMarkdownTask } from '../utils/markdown'
import { send, ToastBar, type Toast } from './commands/shared'

const API = '/api/notes/notes.php'
const MASK = '••••••••••••'

type Visibility = 'private' | 'mod' | 'public'
type PageTab = 'notes' | 'overlay'
type EditorMode = 'write' | 'split' | 'preview'
type SaveState = 'idle' | 'dirty' | 'saving' | 'saved' | 'error'
type SmartView = 'all' | 'pinned' | 'public' | 'overlay' | 'archived' | 'unfiled'

type Folder = {
  id: number
  name: string
  color: string | null
  sort_order: number
  note_count: number
  created_at: number
  updated_at: number
}

type Note = {
  id: number
  folder_id: number | null
  folder_name: string | null
  title: string
  content: string
  tags: string
  color: string | null
  visibility: Visibility
  pinned: boolean
  archived: boolean
  show_on_overlay: boolean
  author_name: string
  author_source: string
  created_at: number
  updated_at: number
}

type OverlaySettings = {
  font: string
  font_size: number
  text_color: string
  bg_color: string
  bg_opacity: number
  accent_color: string
  max_width: number
  shadow: boolean
  bold: boolean
  show_title: boolean
  show_tags: boolean
  cycle_seconds: number
}

type TodoCategory = { id: number; name: string }

type NotesData = {
  success: boolean
  error?: string
  is_mod_view: boolean
  actor_name: string
  folders: Folder[]
  notes: Note[]
  overlay_settings: OverlaySettings
  todo_categories?: TodoCategory[]
}

type MutationRes = {
  success: boolean
  message?: string
  error?: string
  note?: Note | null
  folder?: Folder | null
  settings?: OverlaySettings
  deleted_id?: number
  todo_id?: number
}

type Draft = {
  title: string
  content: string
  folder_id: number | null
  tags: string[]
  color: string
  visibility: Visibility
  pinned: boolean
  archived: boolean
  show_on_overlay: boolean
}

const OBS_FONTS = [
  'Arial',
  'Arial Narrow',
  'Verdana',
  'Georgia',
  'Tahoma',
  'Trebuchet MS',
  'Times New Roman',
  'Courier New',
  'Inter',
  'Roboto',
  'Open Sans',
  'Lato',
  'Montserrat',
  'Poppins',
  'JetBrains Mono',
  'Fira Code',
  'Segoe UI',
  'Helvetica',
  'sans-serif',
  'serif',
  'monospace',
  'system-ui',
].map((f) => ({ value: f, label: f }))

const ACCENT_SWATCHES = ['#6366f1', '#9b6bff', '#3ccf8e', '#f5c518', '#ff5d6c', '#38bdf8', '#f97316']
const HEX_RE = /^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/
const HEX6_RE = /^#[0-9a-fA-F]{6}$/

function ago(unix: number): string {
  if (!unix) return 'just now'
  const s = Math.max(0, Math.floor(Date.now() / 1000) - unix)
  if (s < 60) return 'just now'
  if (s < 3600) {
    const m = Math.floor(s / 60)
    return `${m}m ago`
  }
  if (s < 86400) {
    const h = Math.floor(s / 3600)
    return `${h}h ago`
  }
  const d = Math.floor(s / 86400)
  return `${d}d ago`
}

function parseTags(raw: string): string[] {
  if (!raw) return []
  const seen = new Set<string>()
  const out: string[] = []
  for (const part of raw.split(',')) {
    const t = part.trim().toLowerCase()
    if (t && !seen.has(t)) {
      seen.add(t)
      out.push(t)
    }
  }
  return out.slice(0, 10)
}

function toDraft(n: Note): Draft {
  return {
    title: n.title,
    content: n.content,
    folder_id: n.folder_id,
    tags: parseTags(n.tags),
    color: n.color ?? '',
    visibility: n.visibility,
    pinned: n.pinned,
    archived: n.archived,
    show_on_overlay: n.show_on_overlay,
  }
}

function visMeta(v: Visibility): { label: string; icon: string; cls: string } {
  if (v === 'public') return { label: 'Public', icon: 'fas fa-globe', cls: 'pill-ok' }
  if (v === 'mod') return { label: 'Mod', icon: 'fas fa-shield-halved', cls: 'pill-info' }
  return { label: 'Private', icon: 'fas fa-lock', cls: 'pill-off' }
}

async function fetchNotesOverlayUrl(): Promise<string> {
  const r = await get<{ success: boolean; url?: string; message?: string }>(
    `/api/overlays/overlays.php?${new URLSearchParams({ beta: 'url', o: 'notes' })}`,
  )
  if (!r.success || !r.url) throw new Error(r.message || 'Could not get the overlay URL.')
  return r.url
}

function ColorInput({
  id,
  label,
  value,
  onChange,
}: {
  id: string
  label: string
  value: string
  onChange: (v: string) => void
}) {
  const pickerVal = HEX6_RE.test(value) ? value : '#6366f1'
  const bad = value.trim() !== '' && !HEX_RE.test(value.trim())
  return (
    <div className="fld">
      <label className="fld-label" htmlFor={id}>
        {label}
      </label>
      <div className="cr-colrow">
        <input
          type="color"
          aria-label={`Pick ${label.toLowerCase()}`}
          value={pickerVal}
          onChange={(e) => onChange(e.target.value.toLowerCase())}
        />
        <input
          id={id}
          className={`input${bad ? ' input-err' : ''}`}
          maxLength={9}
          value={value}
          onChange={(e) => onChange(e.target.value.trim())}
        />
      </div>
      {bad && <small className="mp-bad">Use a hex colour like #6366f1.</small>}
    </div>
  )
}

function ObsSettingsForm({
  initial,
  busy,
  onSave,
}: {
  initial: OverlaySettings
  busy: boolean
  onSave: (s: OverlaySettings) => Promise<void>
}) {
  const [s, setS] = useState<OverlaySettings>(initial)
  useEffect(() => {
    setS(initial)
  }, [initial])

  const set = <K extends keyof OverlaySettings>(k: K, v: OverlaySettings[K]) =>
    setS((prev) => ({ ...prev, [k]: v }))

  const bad =
    !HEX_RE.test(s.text_color) ||
    !HEX_RE.test(s.bg_color) ||
    !HEX_RE.test(s.accent_color) ||
    !(Number.isInteger(s.font_size) && s.font_size >= 10 && s.font_size <= 64) ||
    !(Number.isInteger(s.bg_opacity) && s.bg_opacity >= 0 && s.bg_opacity <= 100) ||
    !(Number.isInteger(s.max_width) && s.max_width >= 240 && s.max_width <= 1200) ||
    !(Number.isInteger(s.cycle_seconds) && s.cycle_seconds >= 0 && s.cycle_seconds <= 3600)

  return (
    <form
      className="cr-form"
      onSubmit={(e) => {
        e.preventDefault()
        if (!bad) void onSave(s)
      }}
    >
      <div className="notes-obs-grid">
        <div className="fld">
          <span className="fld-label">Font</span>
          <Combobox
            label="Font"
            searchable
            value={s.font}
            onChange={(v) => set('font', v)}
            options={OBS_FONTS}
          />
        </div>
        <label className="fld">
          <span className="fld-label">Font size (10–64 px)</span>
          <input
            className="input"
            type="number"
            inputMode="numeric"
            min={10}
            max={64}
            value={Number.isNaN(s.font_size) ? '' : s.font_size}
            onChange={(e) => set('font_size', parseInt(e.target.value, 10))}
          />
        </label>
        <label className="fld">
          <span className="fld-label">Max width (240–1200 px)</span>
          <input
            className="input"
            type="number"
            inputMode="numeric"
            min={240}
            max={1200}
            value={Number.isNaN(s.max_width) ? '' : s.max_width}
            onChange={(e) => set('max_width', parseInt(e.target.value, 10))}
          />
        </label>
        <label className="fld">
          <span className="fld-label">Background opacity ({Number.isNaN(s.bg_opacity) ? 0 : s.bg_opacity}%)</span>
          <div className="notes-range-row">
            <input
              type="range"
              min={0}
              max={100}
              value={Number.isNaN(s.bg_opacity) ? 0 : s.bg_opacity}
              onChange={(e) => set('bg_opacity', parseInt(e.target.value, 10))}
            />
            <input
              className="input"
              type="number"
              inputMode="numeric"
              min={0}
              max={100}
              aria-label="Background opacity percent"
              value={Number.isNaN(s.bg_opacity) ? '' : s.bg_opacity}
              onChange={(e) => set('bg_opacity', parseInt(e.target.value, 10))}
            />
          </div>
        </label>
        <ColorInput id="notes-obs-text" label="Text colour" value={s.text_color} onChange={(v) => set('text_color', v)} />
        <ColorInput id="notes-obs-bg" label="Background colour" value={s.bg_color} onChange={(v) => set('bg_color', v)} />
        <ColorInput id="notes-obs-accent" label="Accent colour" value={s.accent_color} onChange={(v) => set('accent_color', v)} />
        <label className="fld">
          <span className="fld-label">Rotation interval (seconds)</span>
          <input
            className="input"
            type="number"
            inputMode="numeric"
            min={0}
            max={3600}
            value={Number.isNaN(s.cycle_seconds) ? '' : s.cycle_seconds}
            onChange={(e) => set('cycle_seconds', parseInt(e.target.value, 10))}
          />
          <small className="muted">0 stacks all active overlay notes; &gt; 0 rotates through them.</small>
        </label>
      </div>
      <div className="cr-sws">
        <label className="cr-chk">
          <input type="checkbox" checked={s.show_title} onChange={(e) => set('show_title', e.target.checked)} />
          <span>Show note titles</span>
        </label>
        <label className="cr-chk">
          <input type="checkbox" checked={s.show_tags} onChange={(e) => set('show_tags', e.target.checked)} />
          <span>Show tag pills</span>
        </label>
        <label className="cr-chk">
          <input type="checkbox" checked={s.shadow} onChange={(e) => set('shadow', e.target.checked)} />
          <span>Card &amp; text shadow</span>
        </label>
        <label className="cr-chk">
          <input type="checkbox" checked={s.bold} onChange={(e) => set('bold', e.target.checked)} />
          <span>Bold body text</span>
        </label>
      </div>
      {bad && (
        <p className="mp-bad small" role="alert">
          Check the numeric ranges and hex colours above before saving.
        </p>
      )}
      <div className="rf-acts">
        <button className="btn" type="submit" disabled={busy || bad}>
          <i className={busy ? 'fas fa-spinner fa-spin' : 'fas fa-save'} /> Save overlay settings
        </button>
      </div>
    </form>
  )
}

export default function Notes() {
  const [data, setData] = useState<NotesData | null>(null)
  const [err, setErr] = useState('')
  const [tab, setTab] = useState<PageTab>('notes')
  const [toast, setToast] = useState<Toast>(null)
  const [busy, setBusy] = useState('')

  // Filtering state
  const [view, setView] = useState<SmartView>('all')
  const [selectedFolderId, setSelectedFolderId] = useState<number | null>(null)
  const [activeTag, setActiveTag] = useState('')
  const [q, setQ] = useState('')

  // Editor state
  const [selectedId, setSelectedId] = useState<number | null>(null)
  const [draft, setDraft] = useState<Draft | null>(null)
  const [editorMode, setEditorMode] = useState<EditorMode>('split')
  const [saveState, setSaveState] = useState<SaveState>('idle')
  const [saveErr, setSaveErr] = useState('')
  const [tagInput, setTagInput] = useState('')
  const [mobilePane, setMobilePane] = useState<'list' | 'editor'>('list')

  // Folder CRUD state
  const [newFolderName, setNewFolderName] = useState('')
  const [editingFolder, setEditingFolder] = useState<Folder | null>(null)
  const [editFolderName, setEditFolderName] = useState('')
  const [editFolderColor, setEditFolderColor] = useState('')
  const [editFolderSort, setEditFolderSort] = useState('0')
  const [deletingFolder, setDeletingFolder] = useState<Folder | null>(null)

  // Note action modals
  const [deletingNote, setDeletingNote] = useState<Note | null>(null)
  const [todoNote, setTodoNote] = useState<Note | null>(null)
  const [todoObj, setTodoObj] = useState('')
  const [todoCat, setTodoCat] = useState('')
  const [todoPrivate, setTodoPrivate] = useState(true)

  const textareaRef = useRef<HTMLTextAreaElement | null>(null)
  const titleInputRef = useRef<HTMLInputElement | null>(null)
  const debounceRef = useRef<number | null>(null)
  const saveSeqRef = useRef(0)
  const dirtyRef = useRef(false)
  const draftRef = useRef<Draft | null>(null)
  const selectedIdRef = useRef<number | null>(null)

  dirtyRef.current = saveState === 'dirty' || saveState === 'saving'
  draftRef.current = draft
  selectedIdRef.current = selectedId

  const load = useCallback(async (quiet = false) => {
    try {
      const r = await get<NotesData>(API)
      if (!r.success) throw new Error(r.error || 'Could not load your notes.')
      setData(r)
      setErr('')
      const curId = selectedIdRef.current
      if (curId !== null) {
        const fresh = r.notes.find((n) => n.id === curId)
        if (!fresh) {
          setSelectedId(null)
          setDraft(null)
          setSaveState('idle')
        } else if (!dirtyRef.current) {
          setDraft(toDraft(fresh))
        }
      }
    } catch (x) {
      if (!quiet) {
        setErr((x as Error).message || 'Could not load your notes.')
      }
    }
  }, [])

  useEffect(() => {
    void load()
  }, [load])

  useVisibleInterval(() => {
    if (tab === 'notes' && !dirtyRef.current && !busy) {
      void load(true)
    }
  }, 30000, tab === 'notes')

  useEffect(() => {
    const onFocus = () => {
      if (tab === 'notes' && !dirtyRef.current && !busy) {
        void load(true)
      }
    }
    window.addEventListener('focus', onFocus)
    return () => window.removeEventListener('focus', onFocus)
  }, [tab, busy, load])

  const folders = data?.folders ?? []
  const notes = data?.notes ?? []
  const isModView = !!data?.is_mod_view

  const activeNote = useMemo(
    () => (selectedId !== null ? notes.find((n) => n.id === selectedId) ?? null : null),
    [notes, selectedId],
  )

  const counts = useMemo(() => {
    let all = 0
    let pinned = 0
    let pub = 0
    let overlay = 0
    let archived = 0
    let unfiled = 0
    const tagMap = new Map<string, number>()

    for (const n of notes) {
      if (n.archived) {
        archived++
        continue
      }
      all++
      if (n.pinned) pinned++
      if (n.visibility === 'public') pub++
      if (n.show_on_overlay) overlay++
      if (n.folder_id === null) unfiled++
      for (const t of parseTags(n.tags)) {
        tagMap.set(t, (tagMap.get(t) ?? 0) + 1)
      }
    }

    const tags = [...tagMap.entries()].sort((a, b) => b[1] - a[1] || a[0].localeCompare(b[0]))
    return { all, pinned, pub, overlay, archived, unfiled, tags }
  }, [notes])

  const filteredNotes = useMemo(() => {
    const needle = q.trim().toLowerCase()
    return notes
      .filter((n) => {
        if (selectedFolderId !== null) {
          if (n.archived || n.folder_id !== selectedFolderId) return false
        } else if (view === 'archived') {
          if (!n.archived) return false
        } else {
          if (n.archived) return false
          if (view === 'pinned' && !n.pinned) return false
          if (view === 'public' && n.visibility !== 'public') return false
          if (view === 'overlay' && !n.show_on_overlay) return false
          if (view === 'unfiled' && n.folder_id !== null) return false
        }
        if (activeTag && !parseTags(n.tags).includes(activeTag)) return false
        if (needle) {
          const hay = `${n.title}\n${n.content}\n${n.tags}\n${n.folder_name ?? ''}`.toLowerCase()
          if (!hay.includes(needle)) return false
        }
        return true
      })
      .sort((a, b) => {
        if (a.pinned !== b.pinned) return a.pinned ? -1 : 1
        if (a.updated_at !== b.updated_at) return b.updated_at - a.updated_at
        return b.id - a.id
      })
  }, [notes, selectedFolderId, view, activeTag, q])

  const saveDraftNow = useCallback(
    async (noteId: number, d: Draft, quietToast = true): Promise<boolean> => {
      const cleanTitle = d.title.trim()
      if (!cleanTitle || cleanTitle.length > 160) {
        setSaveState('error')
        setSaveErr('Title must be 1 to 160 characters.')
        return false
      }
      if (d.content.length > 50000) {
        setSaveState('error')
        setSaveErr('Note body cannot exceed 50,000 characters.')
        return false
      }
      if (d.color && !HEX_RE.test(d.color)) {
        setSaveState('error')
        setSaveErr('Accent colour must be a hex code like #6366f1.')
        return false
      }

      const seq = ++saveSeqRef.current
      setSaveState('saving')
      setSaveErr('')

      try {
        const res = await send<MutationRes>(
          API,
          {
            action: 'edit',
            id: String(noteId),
            title: cleanTitle,
            content: d.content,
            folder_id: d.folder_id === null ? '' : String(d.folder_id),
            tags: d.tags.join(','),
            color: d.color,
            visibility: d.visibility,
            pinned: d.pinned ? '1' : '0',
            archived: d.archived ? '1' : '0',
            show_on_overlay: d.show_on_overlay ? '1' : '0',
          },
          true,
        )
        if (!res.success) {
          throw new Error(res.error || 'Failed to save note.')
        }
        if (saveSeqRef.current === seq) {
          setSaveState('saved')
        }
        if (res.note) {
          const savedNote = res.note
          setData((prev) =>
            prev
              ? {
                  ...prev,
                  notes: prev.notes.map((n) => (n.id === savedNote.id ? savedNote : n)),
                }
              : prev,
          )
        }
        if (!quietToast) {
          setToast({ kind: 'ok', text: 'Note saved.' })
        }
        return true
      } catch (x) {
        const msg = (x as Error).message || 'Could not save note.'
        if (saveSeqRef.current === seq) {
          setSaveState('error')
          setSaveErr(msg)
        }
        if (!quietToast) {
          setToast({ kind: 'err', text: msg })
        }
        return false
      }
    },
    [],
  )

  const flushSave = useCallback(async () => {
    if (debounceRef.current !== null) {
      window.clearTimeout(debounceRef.current)
      debounceRef.current = null
    }
    if (selectedIdRef.current !== null && draftRef.current && saveState === 'dirty') {
      await saveDraftNow(selectedIdRef.current, draftRef.current, true)
    }
  }, [saveState, saveDraftNow])

  useEffect(() => {
    return () => {
      if (debounceRef.current !== null) {
        window.clearTimeout(debounceRef.current)
      }
    }
  }, [])

  function updateDraft(patch: Partial<Draft>, immediate = false) {
    if (!draft || selectedId === null) return
    const next: Draft = { ...draft, ...patch }
    setDraft(next)
    setSaveState('dirty')
    setSaveErr('')
    if (debounceRef.current !== null) {
      window.clearTimeout(debounceRef.current)
      debounceRef.current = null
    }
    if (immediate) {
      void saveDraftNow(selectedId, next, true)
    } else {
      const targetId = selectedId
      debounceRef.current = window.setTimeout(() => {
        debounceRef.current = null
        void saveDraftNow(targetId, next, true)
      }, 800)
    }
  }

  async function selectNote(n: Note) {
    await flushSave()
    setSelectedId(n.id)
    setDraft(toDraft(n))
    setTagInput('')
    setSaveState('idle')
    setSaveErr('')
    setMobilePane('editor')
  }

  async function createNote() {
    await flushSave()
    setBusy('new-note')
    try {
      const defaultVis: Visibility = isModView ? 'mod' : 'private'
      const res = await send<MutationRes>(
        API,
        {
          action: 'add',
          title: 'Untitled note',
          content: '',
          folder_id: selectedFolderId !== null ? String(selectedFolderId) : '',
          tags: activeTag,
          visibility: defaultVis,
          show_on_overlay: view === 'overlay' ? '1' : '0',
          pinned: view === 'pinned' ? '1' : '0',
        },
        true,
      )
      if (!res.success || !res.note) {
        throw new Error(res.error || 'Could not create note.')
      }
      if (view === 'archived') {
        setView('all')
      }
      await load(true)
      setSelectedId(res.note.id)
      setDraft(toDraft(res.note))
      setTagInput('')
      setSaveState('saved')
      setSaveErr('')
      setMobilePane('editor')
      requestAnimationFrame(() => {
        titleInputRef.current?.focus()
        titleInputRef.current?.select()
      })
    } catch (x) {
      setToast({ kind: 'err', text: (x as Error).message })
    } finally {
      setBusy('')
    }
  }

  async function quickToggle(action: 'toggle_pin' | 'toggle_archive' | 'toggle_overlay', note: Note) {
    await flushSave()
    setBusy(`${action}-${note.id}`)
    try {
      const res = await send<MutationRes>(API, { action, id: String(note.id) }, true)
      if (!res.success) throw new Error(res.error || 'Could not update note.')
      setToast({ kind: 'ok', text: res.message || 'Updated.' })
      await load(true)
      if (res.note && selectedId === res.note.id) {
        setDraft(toDraft(res.note))
        setSaveState('saved')
      }
    } catch (x) {
      setToast({ kind: 'err', text: (x as Error).message })
    } finally {
      setBusy('')
    }
  }

  async function confirmDeleteNote(note: Note) {
    setBusy('del-note')
    try {
      const res = await send<MutationRes>(API, { action: 'delete', id: String(note.id) }, true)
      if (!res.success) throw new Error(res.error || 'Could not delete note.')
      setDeletingNote(null)
      if (selectedId === note.id) {
        setSelectedId(null)
        setDraft(null)
        setSaveState('idle')
        setMobilePane('list')
      }
      setToast({ kind: 'ok', text: res.message || 'Note deleted.' })
      await load(true)
    } catch (x) {
      setToast({ kind: 'err', text: (x as Error).message })
    } finally {
      setBusy('')
    }
  }

  async function addFolder(e: React.FormEvent) {
    e.preventDefault()
    const name = newFolderName.trim()
    if (!name) return
    setBusy('add-folder')
    try {
      const res = await send<MutationRes>(API, { action: 'add_folder', name }, true)
      if (!res.success) throw new Error(res.error || 'Could not add folder.')
      setNewFolderName('')
      setToast({ kind: 'ok', text: res.message || 'Folder added.' })
      await load(true)
    } catch (x) {
      setToast({ kind: 'err', text: (x as Error).message })
    } finally {
      setBusy('')
    }
  }

  async function saveFolderEdit(e: React.FormEvent) {
    e.preventDefault()
    if (!editingFolder) return
    setBusy('edit-folder')
    try {
      const res = await send<MutationRes>(
        API,
        {
          action: 'edit_folder',
          id: String(editingFolder.id),
          name: editFolderName.trim(),
          color: editFolderColor.trim(),
          sort_order: editFolderSort.trim() || '0',
        },
        true,
      )
      if (!res.success) throw new Error(res.error || 'Could not update folder.')
      setEditingFolder(null)
      setToast({ kind: 'ok', text: res.message || 'Folder updated.' })
      await load(true)
    } catch (x) {
      setToast({ kind: 'err', text: (x as Error).message })
    } finally {
      setBusy('')
    }
  }

  async function confirmDeleteFolder(f: Folder) {
    setBusy('del-folder')
    try {
      const res = await send<MutationRes>(API, { action: 'delete_folder', id: String(f.id) }, true)
      if (!res.success) throw new Error(res.error || 'Could not delete folder.')
      setDeletingFolder(null)
      if (selectedFolderId === f.id) {
        setSelectedFolderId(null)
        setView('all')
      }
      setToast({ kind: 'ok', text: res.message || 'Folder removed.' })
      await load(true)
    } catch (x) {
      setToast({ kind: 'err', text: (x as Error).message })
    } finally {
      setBusy('')
    }
  }

  function openSendToTodo(note: Note) {
    let initialText = draft?.title ?? note.title
    const ta = textareaRef.current
    if (ta && ta.selectionStart !== ta.selectionEnd) {
      const sel = ta.value.slice(ta.selectionStart, ta.selectionEnd).replace(/\s+/g, ' ').trim()
      if (sel) initialText = sel
    }
    setTodoObj(initialText.slice(0, 255))
    setTodoCat(String(data?.todo_categories?.[0]?.id ?? 1))
    setTodoPrivate((draft?.visibility ?? note.visibility) !== 'public')
    setTodoNote(note)
  }

  async function submitSendToTodo(e: React.FormEvent) {
    e.preventDefault()
    if (!todoNote) return
    setBusy('send-todo')
    try {
      const res = await send<MutationRes>(
        API,
        {
          action: 'send_to_todo',
          id: String(todoNote.id),
          objective: todoObj.trim(),
          category: todoCat || '1',
          private: todoPrivate ? '1' : '0',
        },
        true,
      )
      if (!res.success) throw new Error(res.error || 'Could not add to To-Do List.')
      setTodoNote(null)
      setToast({ kind: 'ok', text: res.message || 'Added to To-Do List.' })
    } catch (x) {
      setToast({ kind: 'err', text: (x as Error).message })
    } finally {
      setBusy('')
    }
  }

  function addTagToken(raw: string) {
    if (!draft) return
    const tokens = parseTags(raw)
    if (!tokens.length) {
      setTagInput('')
      return
    }
    const next = [...draft.tags]
    for (const t of tokens) {
      if (!next.includes(t) && next.length < 10) {
        next.push(t)
      }
    }
    setTagInput('')
    if (next.length !== draft.tags.length || next.some((v, i) => v !== draft.tags[i])) {
      updateDraft({ tags: next })
    }
  }

  function handlePreviewClick(e: React.MouseEvent<HTMLDivElement>) {
    const target = e.target as HTMLElement | null
    if (!target || target.tagName !== 'INPUT') return
    const input = target as HTMLInputElement
    if (input.type !== 'checkbox') return
    const idxAttr = input.getAttribute('data-task-idx')
    if (idxAttr === null || !draft) return
    const idx = Number(idxAttr)
    if (!Number.isInteger(idx) || idx < 0) return
    const updatedMd = toggleMarkdownTask(draft.content, idx)
    if (updatedMd !== draft.content) {
      updateDraft({ content: updatedMd }, true)
    }
  }

  const previewHtml = useMemo(() => (draft ? renderMarkdown(draft.content) : ''), [draft?.content])

  const folderOptions = useMemo(
    () => [{ value: '', label: 'Unfiled' }, ...folders.map((f) => ({ value: String(f.id), label: f.name }))],
    [folders],
  )

  const visibilityOptions = useMemo(
    () =>
      isModView
        ? [
            { value: 'mod', label: 'Mod (broadcaster & mods)' },
            { value: 'public', label: 'Public (members & extension)' },
          ]
        : [
            { value: 'private', label: 'Private (broadcaster only)' },
            { value: 'mod', label: 'Mod (broadcaster & mods)' },
            { value: 'public', label: 'Public (members & extension)' },
          ],
    [isModView],
  )

  return (
    <div className="page cmds mp notes-page">
      <div className="pg-head notes-head">
        <h2>
          <i className="fas fa-note-sticky" /> Notes
        </h2>
        <div className="notes-head-acts">
          <div className="seg mp-tabs" role="tablist" aria-label="Notes sections">
            <button
              type="button"
              role="tab"
              aria-selected={tab === 'notes'}
              className={tab === 'notes' ? 'on' : ''}
              onClick={() => setTab('notes')}
            >
              <i className="fas fa-note-sticky" /> Workspace
            </button>
            <button
              type="button"
              role="tab"
              aria-selected={tab === 'overlay'}
              className={tab === 'overlay' ? 'on' : ''}
              onClick={() => setTab('overlay')}
            >
              <i className="fas fa-display" /> Overlay Settings
            </button>
          </div>
          <button
            type="button"
            className="btn btn-ghost"
            disabled={!!busy}
            title="Refresh notes"
            onClick={() => void load()}
          >
            <i className="fas fa-rotate" /> Refresh
          </button>
        </div>
      </div>

      {isModView && (
        <div className="notice notice-info" role="status">
          <i className="fas fa-user-shield" />
          <span>
            Moderator view active: broadcaster-only <b>Private</b> notes are hidden, and new notes default to <b>Mod</b>{' '}
            visibility.
          </span>
        </div>
      )}

      {err && (
        <div className="notice notice-err" role="alert">
          <i className="fas fa-triangle-exclamation" /> <span>{err}</span>
        </div>
      )}

      {tab === 'notes' && (
        <div className={`notes-shell${mobilePane === 'editor' && draft ? ' is-editing' : ''}`}>
          {/* Left Library Pane */}
          <aside className="card notes-sidebar" aria-label="Notes library">
            <button
              type="button"
              className="btn btn-block"
              disabled={!data || busy === 'new-note'}
              onClick={() => void createNote()}
            >
              <i className={busy === 'new-note' ? 'fas fa-spinner fa-spin' : 'fas fa-plus'} /> New note
            </button>

            <label className="notes-search">
              <i className="fas fa-magnifying-glass" aria-hidden="true" />
              <input
                type="search"
                className="input"
                placeholder="Search title, body, tags..."
                aria-label="Search notes"
                value={q}
                onChange={(e) => setQ(e.target.value)}
              />
            </label>

            <div className="notes-nav-sec">
              <span className="notes-sec-lbl">Views</span>
              <ul className="notes-nav-list">
                {(
                  [
                    ['all', 'All Notes', 'fas fa-layer-group', counts.all],
                    ['pinned', 'Pinned', 'fas fa-thumbtack', counts.pinned],
                    ['public', 'Public', 'fas fa-globe', counts.pub],
                    ['overlay', 'On Overlay', 'fas fa-display', counts.overlay],
                    ['unfiled', 'Unfiled', 'fas fa-inbox', counts.unfiled],
                    ['archived', 'Archived', 'fas fa-box-archive', counts.archived],
                  ] as [SmartView, string, string, number][]
                ).map(([id, label, icon, count]) => {
                  const active = selectedFolderId === null && view === id
                  return (
                    <li key={id}>
                      <button
                        type="button"
                        className={`notes-nav-btn${active ? ' on' : ''}`}
                        onClick={() => {
                          setSelectedFolderId(null)
                          setView(id)
                          setMobilePane('list')
                        }}
                      >
                        <i className={icon} aria-hidden="true" />
                        <span>{label}</span>
                        <small>{count}</small>
                      </button>
                    </li>
                  )
                })}
              </ul>
            </div>

            <div className="notes-nav-sec">
              <span className="notes-sec-lbl">Folders</span>
              <ul className="notes-nav-list">
                {folders.length === 0 ? (
                  <li className="muted small notes-empty-hint">No folders yet.</li>
                ) : (
                  folders.map((f) => {
                    const active = selectedFolderId === f.id
                    return (
                      <li key={f.id} className="notes-folder-row">
                        <button
                          type="button"
                          className={`notes-nav-btn${active ? ' on' : ''}`}
                          onClick={() => {
                            setSelectedFolderId(f.id)
                            setMobilePane('list')
                          }}
                        >
                          <span
                            className="notes-dot"
                            style={f.color ? { backgroundColor: f.color } : undefined}
                            aria-hidden="true"
                          />
                          <span>{f.name}</span>
                          <small>{f.note_count}</small>
                        </button>
                        <span className="notes-folder-acts">
                          <button
                            type="button"
                            className="notes-ico-btn"
                            aria-label={`Rename ${f.name}`}
                            title="Edit folder"
                            onClick={() => {
                              setEditingFolder(f)
                              setEditFolderName(f.name)
                              setEditFolderColor(f.color ?? '')
                              setEditFolderSort(String(f.sort_order))
                            }}
                          >
                            <i className="fas fa-pen" />
                          </button>
                          <button
                            type="button"
                            className="notes-ico-btn"
                            aria-label={`Delete ${f.name}`}
                            title="Delete folder"
                            onClick={() => setDeletingFolder(f)}
                          >
                            <i className="fas fa-trash" />
                          </button>
                        </span>
                      </li>
                    )
                  })
                )}
              </ul>
              <form className="notes-folder-add" onSubmit={(e) => void addFolder(e)}>
                <input
                  className="input"
                  maxLength={100}
                  placeholder="New folder..."
                  aria-label="New folder name"
                  value={newFolderName}
                  onChange={(e) => setNewFolderName(e.target.value.replace(/[\r\n]/g, ''))}
                />
                <button
                  type="submit"
                  className="btn btn-ghost"
                  aria-label="Add folder"
                  disabled={!newFolderName.trim() || busy === 'add-folder'}
                >
                  <i className={busy === 'add-folder' ? 'fas fa-spinner fa-spin' : 'fas fa-plus'} />
                </button>
              </form>
            </div>

            {counts.tags.length > 0 && (
              <div className="notes-nav-sec">
                <div className="notes-sec-row">
                  <span className="notes-sec-lbl">Tags</span>
                  {activeTag && (
                    <button type="button" className="notes-clear-btn" onClick={() => setActiveTag('')}>
                      Clear
                    </button>
                  )}
                </div>
                <div className="notes-tag-chips">
                  {counts.tags.map(([tag, cnt]) => (
                    <button
                      key={tag}
                      type="button"
                      className={`notes-tag-chip${activeTag === tag ? ' on' : ''}`}
                      onClick={() => setActiveTag((cur) => (cur === tag ? '' : tag))}
                    >
                      #{tag} <span>{cnt}</span>
                    </button>
                  ))}
                </div>
              </div>
            )}
          </aside>

          {/* Middle Note List Pane */}
          <section className="card notes-list-pane" aria-label="Note list">
            <div className="notes-list-head">
              <strong>
                {selectedFolderId !== null
                  ? folders.find((f) => f.id === selectedFolderId)?.name ?? 'Folder'
                  : view === 'all'
                    ? 'All Notes'
                    : view === 'pinned'
                      ? 'Pinned'
                      : view === 'public'
                        ? 'Public'
                        : view === 'overlay'
                          ? 'On Overlay'
                          : view === 'unfiled'
                            ? 'Unfiled'
                            : 'Archived'}
              </strong>
              <span className="muted small">{filteredNotes.length}</span>
            </div>

            {!data ? (
              <div className="notes-list-items">
                {[1, 2, 3].map((k) => (
                  <div key={k} className="notes-item-skel" aria-hidden="true">
                    <span className="bp-skel" style={{ width: '75%' }} />
                    <span className="bp-skel" style={{ width: '50%' }} />
                  </div>
                ))}
              </div>
            ) : filteredNotes.length === 0 ? (
              <div className="notes-empty">
                <i className="fas fa-note-sticky" aria-hidden="true" />
                <p className="muted">
                  {notes.length === 0 ? 'No notes yet. Create your first note!' : 'No notes match the current filter.'}
                </p>
                {notes.length === 0 ? (
                  <button type="button" className="btn" onClick={() => void createNote()}>
                    <i className="fas fa-plus" /> Create note
                  </button>
                ) : (
                  <button
                    type="button"
                    className="btn btn-ghost"
                    onClick={() => {
                      setSelectedFolderId(null)
                      setView('all')
                      setActiveTag('')
                      setQ('')
                    }}
                  >
                    Reset filters
                  </button>
                )}
              </div>
            ) : (
              <ul className="notes-list-items">
                {filteredNotes.map((n) => {
                  const active = selectedId === n.id
                  const vm = visMeta(n.visibility)
                  const snip = markdownSnippet(n.content, 95)
                  return (
                    <li key={n.id}>
                      <button
                        type="button"
                        className={`notes-card-btn${active ? ' on' : ''}`}
                        style={n.color ? { borderLeftColor: n.color } : undefined}
                        onClick={() => void selectNote(n)}
                      >
                        <div className="notes-card-top">
                          <span className="notes-card-title">
                            {n.pinned && <i className="fas fa-thumbtack notes-pin-ic" title="Pinned" />}
                            {n.title || 'Untitled note'}
                          </span>
                          <time className="muted small">{ago(n.updated_at)}</time>
                        </div>
                        {snip && <p className="notes-card-snip">{snip}</p>}
                        <div className="notes-card-meta">
                          <span className={`pill ${vm.cls}`}>
                            <i className={vm.icon} /> {vm.label}
                          </span>
                          {n.folder_name && <span className="pill pill-off">{n.folder_name}</span>}
                          {n.show_on_overlay && (
                            <span className="pill pill-warn" title="Shown on OBS overlay">
                              <i className="fas fa-display" /> Overlay
                            </span>
                          )}
                        </div>
                      </button>
                    </li>
                  )
                })}
              </ul>
            )}
          </section>

          {/* Right Editor Pane */}
          <section className="card notes-editor-pane" aria-label="Note editor">
            {!draft || !activeNote ? (
              <div className="notes-empty notes-editor-empty">
                <i className="fas fa-file-lines" aria-hidden="true" />
                <h3>Select a note or create a new one</h3>
                <p className="muted">
                  Keep stream run-sheets, moderator handoff notes, game scratchpads, and viewer FAQs in Markdown.
                </p>
                <button
                  type="button"
                  className="btn"
                  disabled={!data || busy === 'new-note'}
                  onClick={() => void createNote()}
                >
                  <i className="fas fa-plus" /> New note
                </button>
              </div>
            ) : (
              <>
                <div className="notes-ed-toolbar">
                  <button
                    type="button"
                    className="btn btn-ghost notes-back-btn"
                    onClick={() => {
                      void flushSave()
                      setMobilePane('list')
                    }}
                  >
                    <i className="fas fa-arrow-left" /> Notes
                  </button>

                  <div className="notes-save-status" role="status">
                    {saveState === 'saving' && (
                      <span className="muted small">
                        <i className="fas fa-spinner fa-spin" /> Saving…
                      </span>
                    )}
                    {saveState === 'saved' && (
                      <span className="notes-st-ok small">
                        <i className="fas fa-check" /> Saved
                      </span>
                    )}
                    {saveState === 'dirty' && (
                      <span className="notes-st-warn small">
                        <i className="fas fa-circle-dot" /> Unsaved
                      </span>
                    )}
                    {saveState === 'error' && (
                      <span className="mp-bad small">
                        <i className="fas fa-triangle-exclamation" /> {saveErr || 'Save failed'}
                      </span>
                    )}
                    {(saveState === 'dirty' || saveState === 'error') && (
                      <button
                        type="button"
                        className="btn btn-ghost notes-sm-btn"
                        onClick={() => void saveDraftNow(activeNote.id, draft, false)}
                      >
                        Save now
                      </button>
                    )}
                  </div>

                  <div className="notes-ed-acts">
                    <button
                      type="button"
                      className={`btn btn-ghost notes-sm-btn${activeNote.pinned ? ' is-active' : ''}`}
                      disabled={busy === `toggle_pin-${activeNote.id}`}
                      onClick={() => void quickToggle('toggle_pin', activeNote)}
                      title={activeNote.pinned ? 'Unpin note' : 'Pin note'}
                    >
                      <i className="fas fa-thumbtack" /> {activeNote.pinned ? 'Pinned' : 'Pin'}
                    </button>
                    <button
                      type="button"
                      className={`btn btn-ghost notes-sm-btn${activeNote.show_on_overlay ? ' is-active-warn' : ''}`}
                      disabled={busy === `toggle_overlay-${activeNote.id}`}
                      onClick={() => void quickToggle('toggle_overlay', activeNote)}
                      title="Toggle OBS overlay visibility"
                    >
                      <i className="fas fa-display" /> {activeNote.show_on_overlay ? 'On Overlay' : 'Overlay'}
                    </button>
                    <button
                      type="button"
                      className="btn btn-ghost notes-sm-btn"
                      onClick={() => openSendToTodo(activeNote)}
                      title="Copy title or selection to To-Do List"
                    >
                      <i className="fas fa-list-check" /> Send to To-Do
                    </button>
                    <button
                      type="button"
                      className="btn btn-ghost notes-sm-btn"
                      disabled={busy === `toggle_archive-${activeNote.id}`}
                      onClick={() => void quickToggle('toggle_archive', activeNote)}
                    >
                      <i className="fas fa-box-archive" /> {activeNote.archived ? 'Unarchive' : 'Archive'}
                    </button>
                    <button
                      type="button"
                      className="btn btn-danger notes-sm-btn"
                      onClick={() => setDeletingNote(activeNote)}
                    >
                      <i className="fas fa-trash" /> Delete
                    </button>
                  </div>
                </div>

                {activeNote.show_on_overlay && draft.visibility !== 'public' && (
                  <div className="notice notice-warn" role="alert">
                    <i className="fas fa-eye" />
                    <span>
                      <strong>Overlay visibility notice:</strong> This note is set to{' '}
                      <b>{draft.visibility === 'private' ? 'Private' : 'Mod'}</b>, but <b>Show on Overlay</b> is
                      enabled. Anything displayed by your OBS browser source will be visible to stream viewers.
                    </span>
                  </div>
                )}

                <input
                  ref={titleInputRef}
                  className="input notes-title-input"
                  maxLength={160}
                  placeholder="Note title..."
                  aria-label="Note title"
                  value={draft.title}
                  onChange={(e) => updateDraft({ title: e.target.value.replace(/[\r\n]/g, '') })}
                  onKeyDown={(e) => {
                    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
                      e.preventDefault()
                      void saveDraftNow(activeNote.id, draft, false)
                    }
                  }}
                />

                <div className="notes-meta-row">
                  <div className="fld">
                    <span className="fld-label">Folder</span>
                    <Combobox
                      label="Folder"
                      searchable={folders.length > 8}
                      value={draft.folder_id === null ? '' : String(draft.folder_id)}
                      onChange={(v) => updateDraft({ folder_id: v ? Number(v) : null }, true)}
                      options={folderOptions}
                    />
                  </div>
                  <div className="fld">
                    <span className="fld-label">Visibility</span>
                    <Combobox
                      label="Visibility"
                      searchable={false}
                      value={draft.visibility}
                      onChange={(v) => updateDraft({ visibility: v as Visibility }, true)}
                      options={visibilityOptions}
                    />
                  </div>
                  <div className="fld">
                    <span className="fld-label">Accent</span>
                    <div className="notes-swatches" role="group" aria-label="Note accent colour">
                      <button
                        type="button"
                        className={`notes-sw notes-sw-none${draft.color === '' ? ' on' : ''}`}
                        title="No colour"
                        aria-label="No accent colour"
                        onClick={() => updateDraft({ color: '' }, true)}
                      >
                        <i className="fas fa-ban" />
                      </button>
                      {ACCENT_SWATCHES.map((sw) => (
                        <button
                          key={sw}
                          type="button"
                          className={`notes-sw${draft.color.toLowerCase() === sw ? ' on' : ''}`}
                          style={{ backgroundColor: sw }}
                          aria-label={`Accent ${sw}`}
                          onClick={() => updateDraft({ color: sw }, true)}
                        />
                      ))}
                    </div>
                  </div>
                </div>

                <div className="notes-tags-editor">
                  <div className="notes-tag-chips">
                    {draft.tags.map((t) => (
                      <span key={t} className="notes-tag-pill">
                        #{t}
                        <button
                          type="button"
                          aria-label={`Remove tag ${t}`}
                          onClick={() => updateDraft({ tags: draft.tags.filter((x) => x !== t) }, true)}
                        >
                          <i className="fas fa-xmark" />
                        </button>
                      </span>
                    ))}
                    {draft.tags.length < 10 && (
                      <input
                        className="notes-tag-in"
                        placeholder={draft.tags.length ? 'Add tag...' : 'Add tags (Enter or comma, max 10)...'}
                        aria-label="Add tag"
                        value={tagInput}
                        onChange={(e) => {
                          const v = e.target.value
                          if (v.includes(',')) {
                            addTagToken(v)
                          } else {
                            setTagInput(v)
                          }
                        }}
                        onKeyDown={(e) => {
                          if (e.key === 'Enter') {
                            e.preventDefault()
                            addTagToken(tagInput)
                          } else if (e.key === 'Backspace' && tagInput === '' && draft.tags.length > 0) {
                            updateDraft({ tags: draft.tags.slice(0, -1) })
                          }
                        }}
                        onBlur={() => {
                          if (tagInput.trim()) addTagToken(tagInput)
                        }}
                      />
                    )}
                  </div>
                </div>

                <div className="notes-mode-bar">
                  <div className="seg" role="group" aria-label="Editor view mode">
                    {(
                      [
                        ['write', 'Write', 'fas fa-pen'],
                        ['split', 'Split', 'fas fa-columns'],
                        ['preview', 'Preview', 'fas fa-eye'],
                      ] as [EditorMode, string, string][]
                    ).map(([m, label, icon]) => (
                      <button
                        key={m}
                        type="button"
                        className={editorMode === m ? 'on' : ''}
                        onClick={() => setEditorMode(m)}
                      >
                        <i className={icon} /> {label}
                      </button>
                    ))}
                  </div>
                  <small className={`muted${draft.content.length > 48000 ? ' mp-bad' : ''}`}>
                    {draft.content.length.toLocaleString()} / 50,000 chars
                  </small>
                </div>

                <div className={`notes-ed-panes mode-${editorMode}`}>
                  {editorMode !== 'preview' && (
                    <textarea
                      ref={textareaRef}
                      className="input notes-textarea"
                      maxLength={50000}
                      placeholder="Write Markdown here... Tip: use - [ ] for interactive checklists."
                      aria-label="Note content in Markdown"
                      value={draft.content}
                      onChange={(e) => updateDraft({ content: e.target.value })}
                      onKeyDown={(e) => {
                        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
                          e.preventDefault()
                          void saveDraftNow(activeNote.id, draft, false)
                        }
                      }}
                    />
                  )}
                  {editorMode !== 'write' && (
                    <div
                      className="notes-preview"
                      onClick={handlePreviewClick}
                      dangerouslySetInnerHTML={{
                        __html: previewHtml || '<p class="muted">Nothing to preview yet.</p>',
                      }}
                    />
                  )}
                </div>

                <div className="notes-ed-foot muted small">
                  <span>
                    ID #{activeNote.id}
                    {activeNote.author_name ? ` • by ${activeNote.author_name}` : ''}
                    {activeNote.author_source ? ` (${activeNote.author_source})` : ''}
                  </span>
                  <span>
                    Updated {ago(activeNote.updated_at)} • Created{' '}
                    {activeNote.created_at ? new Date(activeNote.created_at * 1000).toLocaleDateString() : '-'}
                  </span>
                </div>
              </>
            )}
          </section>
        </div>
      )}

      {tab === 'overlay' && (
        <div className="notes-overlay-tab">
          <section className="card" aria-label="Overlay settings">
            <div className="card-title-row">
              <h3 className="card-h">
                <i className="fas fa-palette" /> Overlay settings
              </h3>
            </div>
            {!data ? (
              <span className="bp-skel" style={{ width: '60%' }} />
            ) : (
              <ObsSettingsForm
                initial={data.overlay_settings}
                busy={busy === 'save-obs'}
                onSave={async (s) => {
                  setBusy('save-obs')
                  try {
                    const res = await send<MutationRes>(
                      API,
                      {
                        action: 'save_obs',
                        font: s.font,
                        font_size: String(s.font_size),
                        text_color: s.text_color,
                        bg_color: s.bg_color,
                        bg_opacity: String(s.bg_opacity),
                        accent_color: s.accent_color,
                        max_width: String(s.max_width),
                        shadow: s.shadow ? '1' : '0',
                        bold: s.bold ? '1' : '0',
                        show_title: s.show_title ? '1' : '0',
                        show_tags: s.show_tags ? '1' : '0',
                        cycle_seconds: String(s.cycle_seconds),
                      },
                      true,
                    )
                    if (!res.success) throw new Error(res.error || 'Could not save overlay settings.')
                    setToast({ kind: 'ok', text: res.message || 'Overlay settings saved.' })
                    await load(true)
                  } catch (x) {
                    setToast({ kind: 'err', text: (x as Error).message })
                  } finally {
                    setBusy('')
                  }
                }}
              />
            )}
          </section>

          <section className="card" aria-label="Add to OBS">
            <div className="card-title-row">
              <h3 className="card-h">
                <i className="fas fa-display" /> Add to OBS
              </h3>
            </div>
            <p className="muted">
              Add a Browser Source in OBS with this URL. Only notes marked <b>Show on Overlay</b> (and not archived) are
              displayed.
            </p>
            <UrlReveal
              name="Notes overlay"
              mask={`https://overlay.botofthespecter.com/notes.php?code=${MASK}`}
              toast={setToast}
              fetchUrl={fetchNotesOverlayUrl}
            />
            <ul className="muted small">
              <li>
                Add <code>&amp;id=12</code> to lock the browser source to one specific note (IDs are shown in the note
                footer).
              </li>
              <li>
                Add <code>&amp;folder=3</code> to display only active overlay notes inside a specific folder.
              </li>
              <li>
                Add <code>&amp;theme=true</code> to apply the overlay&apos;s built-in preview framing.
              </li>
            </ul>
          </section>
        </div>
      )}

      {editingFolder && (
        <Modal title="Edit folder" icon="fas fa-folder" onClose={() => setEditingFolder(null)}>
          <form className="cr-form" onSubmit={(e) => void saveFolderEdit(e)}>
            <label className="fld">
              <span className="fld-label">Folder name</span>
              <input
                className="input"
                maxLength={100}
                data-autofocus
                value={editFolderName}
                onChange={(e) => setEditFolderName(e.target.value.replace(/[\r\n]/g, ''))}
              />
            </label>
            <ColorInput
              id="notes-ef-color"
              label="Colour (optional)"
              value={editFolderColor}
              onChange={setEditFolderColor}
            />
            <label className="fld rf-num">
              <span className="fld-label">Sort order</span>
              <input
                className="input"
                type="number"
                inputMode="numeric"
                value={editFolderSort}
                onChange={(e) => setEditFolderSort(e.target.value)}
              />
            </label>
            <div className="modal-acts">
              <button type="button" className="btn btn-ghost" onClick={() => setEditingFolder(null)}>
                Cancel
              </button>
              <button
                type="submit"
                className="btn"
                disabled={
                  busy === 'edit-folder' ||
                  !editFolderName.trim() ||
                  (editFolderColor.trim() !== '' && !HEX_RE.test(editFolderColor.trim()))
                }
              >
                <i className={busy === 'edit-folder' ? 'fas fa-spinner fa-spin' : 'fas fa-save'} /> Save folder
              </button>
            </div>
          </form>
        </Modal>
      )}

      {deletingFolder && (
        <Modal title="Delete folder" icon="fas fa-trash" onClose={() => setDeletingFolder(null)}>
          <p>
            Remove folder <b>{deletingFolder.name}</b>? Notes inside it will not be deleted — they will become unfiled.
          </p>
          <div className="modal-acts">
            <button type="button" className="btn btn-ghost" data-autofocus onClick={() => setDeletingFolder(null)}>
              Cancel
            </button>
            <button
              type="button"
              className="btn btn-danger"
              disabled={busy === 'del-folder'}
              onClick={() => void confirmDeleteFolder(deletingFolder)}
            >
              <i className={busy === 'del-folder' ? 'fas fa-spinner fa-spin' : 'fas fa-trash'} /> Delete folder
            </button>
          </div>
        </Modal>
      )}

      {deletingNote && (
        <Modal title="Delete note" icon="fas fa-trash" onClose={() => setDeletingNote(null)}>
          <p>
            Permanently delete <b>{deletingNote.title || 'Untitled note'}</b>? This cannot be undone. (Use Archive if
            you just want to hide it.)
          </p>
          <div className="modal-acts">
            <button type="button" className="btn btn-ghost" data-autofocus onClick={() => setDeletingNote(null)}>
              Cancel
            </button>
            <button
              type="button"
              className="btn btn-danger"
              disabled={busy === 'del-note'}
              onClick={() => void confirmDeleteNote(deletingNote)}
            >
              <i className={busy === 'del-note' ? 'fas fa-spinner fa-spin' : 'fas fa-trash'} /> Delete note
            </button>
          </div>
        </Modal>
      )}

      {todoNote && (
        <Modal title="Send to To-Do List" icon="fas fa-list-check" onClose={() => setTodoNote(null)}>
          <form className="cr-form" onSubmit={(e) => void submitSendToTodo(e)}>
            <label className="fld">
              <span className="fld-label">Task objective (max 255 chars)</span>
              <input
                className="input"
                maxLength={255}
                data-autofocus
                value={todoObj}
                onChange={(e) => setTodoObj(e.target.value.replace(/[\r\n]/g, ' '))}
              />
            </label>
            {(data?.todo_categories?.length ?? 0) > 0 && (
              <div className="fld">
                <span className="fld-label">To-Do Category</span>
                <Combobox
                  label="To-Do Category"
                  searchable={(data?.todo_categories?.length ?? 0) > 8}
                  value={todoCat}
                  onChange={setTodoCat}
                  options={(data?.todo_categories ?? []).map((c) => ({ value: String(c.id), label: c.name }))}
                />
              </div>
            )}
            <label className="cr-chk">
              <input type="checkbox" checked={todoPrivate} onChange={(e) => setTodoPrivate(e.target.checked)} />
              <span>Private task (hidden from the To-Do overlay)</span>
            </label>
            <div className="modal-acts">
              <button type="button" className="btn btn-ghost" onClick={() => setTodoNote(null)}>
                Cancel
              </button>
              <button type="submit" className="btn" disabled={busy === 'send-todo' || !todoObj.trim()}>
                <i className={busy === 'send-todo' ? 'fas fa-spinner fa-spin' : 'fas fa-plus'} /> Add to To-Do List
              </button>
            </div>
          </form>
        </Modal>
      )}

      <ToastBar t={toast} onClose={() => setToast(null)} />
    </div>
  )
}

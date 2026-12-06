import { Fragment, useEffect, useMemo, useState } from 'react'
import '../index.css'
import { fetchChannel, type ChannelData, type ChannelNoteFolder } from '../api'
import MemorialPage from './MemorialPage'
import { cooldownColor, formatDateTime, formatLurkDuration, formatWatchTime, PERMISSION_LABELS } from '../format'
import { parseMarkdown, sanitizeHexColor, type InlineToken, type MarkdownBlock } from '../utils/markdown'

export type TabId =
  | 'customCommands'
  | 'builtinCommands'
  | 'lurkers'
  | 'typos'
  | 'deaths'
  | 'hugs'
  | 'kisses'
  | 'highfives'
  | 'custom'
  | 'userCounts'
  | 'rewardCounts'
  | 'watchTime'
  | 'quotes'
  | 'todos'
  | 'notes'

const TABS: Array<{ id: TabId; icon: string; label: string }> = [
  { id: 'customCommands', icon: 'fa-terminal', label: 'Custom Commands' },
  { id: 'builtinCommands', icon: 'fa-robot', label: 'Built-in Commands' },
  { id: 'lurkers', icon: 'fa-eye-slash', label: 'Lurkers' },
  { id: 'typos', icon: 'fa-keyboard', label: 'Typo Counts' },
  { id: 'deaths', icon: 'fa-skull', label: 'Deaths' },
  { id: 'hugs', icon: 'fa-heart', label: 'Hugs' },
  { id: 'kisses', icon: 'fa-kiss', label: 'Kisses' },
  { id: 'highfives', icon: 'fa-hand', label: 'High-Fives' },
  { id: 'custom', icon: 'fa-hashtag', label: 'Custom Counts' },
  { id: 'userCounts', icon: 'fa-users', label: 'User Counts' },
  { id: 'rewardCounts', icon: 'fa-gift', label: 'Rewards' },
  { id: 'watchTime', icon: 'fa-clock', label: 'Watch Time' },
  { id: 'quotes', icon: 'fa-quote-left', label: 'Quotes' },
  { id: 'todos', icon: 'fa-check-square', label: 'To-Do' },
  { id: 'notes', icon: 'fa-note-sticky', label: 'Notes' },
]

export default function ChannelPage({ username, initialTab = 'customCommands' }: { username: string; initialTab?: TabId }) {
  const [data, setData] = useState<ChannelData | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [tab, setTab] = useState<TabId>(initialTab)
  const [rewardFilter, setRewardFilter] = useState('All')

  useEffect(() => {
    setData(null)
    setError(null)
    setTab(initialTab)
    setRewardFilter('All')
    fetchChannel(username)
      .then((d) => setData(d))
      .catch(() => setError('Unable to load this channel.'))
  }, [username, initialTab])

  if (error) {
    return (
      <div className="sp-empty">
        <i className="fa-solid fa-triangle-exclamation" />
        <h3>Unable to load</h3>
        <p>{error}</p>
        <a href="/" className="sp-btn sp-btn-secondary"><i className="fa-solid fa-arrow-left" /> Search Again</a>
      </div>
    )
  }

  if (!data) {
    return <p style={{ color: 'var(--text-secondary)' }}>Loading…</p>
  }

  if (data.status === 'not_found' || data.status === 'invalid') {
    return (
      <div className="sp-empty">
        <i className="fa-solid fa-magnifying-glass" />
        <h3>Channel Not Found</h3>
        <p>
          We couldn&rsquo;t find a channel named <strong>{username}</strong> on BotOfTheSpecter.
          <br />
          The channel may not have signed up yet, or the username may be spelled incorrectly.
        </p>
        <a href="/" className="sp-btn sp-btn-secondary"><i className="fa-solid fa-arrow-left" /> Search Again</a>
      </div>
    )
  }

  if (data.status === 'restricted') {
    return (
      <div className="sp-empty">
        <i className="fa-solid fa-user-lock" style={{ color: 'var(--amber)' }} />
        <h3>Channel Restricted</h3>
        <p>
          The channel <strong>{username}</strong> is currently restricted and cannot be viewed. Access has been suspended by an administrator.
        </p>
        <a href="/" className="sp-btn sp-btn-secondary"><i className="fa-solid fa-arrow-left" /> Back to Search</a>
      </div>
    )
  }

  if (data.status === 'deceased') {
    return (
      <MemorialPage
        username={username}
        displayName={data.display_name || username}
        profileImage={data.profile_image}
        memorial={data.memorial || { lurkers: [], typos: [], deaths: [], hugs: [], watchtime: [] }}
      />
    )
  }

  return (
    <>
      <div className="sp-alert sp-alert-info" style={{ display: 'flex', flexWrap: 'wrap', alignItems: 'center', justifyContent: 'space-between', gap: '0.75rem' }}>
        <span>
          Welcome {data.viewer_display_name}. You&rsquo;re viewing information for: {data.channel}
        </span>
        <a href={'/' + encodeURIComponent(username) + '/store'} className="sp-btn sp-btn-primary sp-btn-sm">
          <i className="fa-solid fa-store" /> Point Store
        </a>
      </div>
      <div className="ms-tabs-container">
        <div className="ms-tabs-wrap">
          <div className="data-tabs">
            {TABS.map((t) => (
              <div
                key={t.id}
                className={'tab-item' + (tab === t.id ? ' active' : '')}
                onClick={() => {
                  setTab(t.id)
                  setRewardFilter('All')
                }}
              >
                <i className={'fas ' + t.icon} />
                <span>{t.label}</span>
              </div>
            ))}
          </div>
        </div>
      </div>
      {tab === 'notes' ? (
        <ChannelNotes data={data} />
      ) : (
        <ChannelTable data={data} tab={tab} rewardFilter={rewardFilter} onRewardFilter={setRewardFilter} />
      )}
    </>
  )
}

type TableTabId = Exclude<TabId, 'notes'>

function parseTags(raw: string | null | undefined): string[] {
  if (!raw) return []
  const seen = new Set<string>()
  const out: string[] = []
  for (const part of raw.split(',')) {
    const tag = part.trim().toLowerCase()
    if (tag && !seen.has(tag)) {
      seen.add(tag)
      out.push(tag)
    }
  }
  return out
}

function isPinnedNote(val: number | string | boolean | undefined): boolean {
  if (typeof val === 'boolean') return val
  return Number(val) === 1
}

function normalizeFolderId(val: number | string | null | undefined): number | null {
  if (val === null || val === undefined || String(val).trim() === '') return null
  const n = Number(val)
  return Number.isFinite(n) && n > 0 ? n : null
}

function ChannelNotes({ data }: { data: ChannelData }) {
  const [folderFilter, setFolderFilter] = useState<'all' | 'unfiled' | number>('all')
  const [tagFilter, setTagFilter] = useState<string | null>(null)
  const [search, setSearch] = useState('')

  useEffect(() => {
    setFolderFilter('all')
    setTagFilter(null)
    setSearch('')
  }, [data.channel])

  const notes = data.notes || []
  const folders = data.note_folders || []

  const folderMap = useMemo(() => {
    const map = new Map<number, ChannelNoteFolder>()
    for (const f of folders) {
      map.set(Number(f.id), f)
    }
    return map
  }, [folders])

  const folderCounts = useMemo(() => {
    const counts = new Map<number, number>()
    let unfiled = 0
    for (const note of notes) {
      const fid = normalizeFolderId(note.folder_id)
      if (fid !== null && folderMap.has(fid)) {
        counts.set(fid, (counts.get(fid) || 0) + 1)
      } else {
        unfiled++
      }
    }
    return { counts, unfiled }
  }, [notes, folderMap])

  const filteredNotes = useMemo(() => {
    const query = search.trim().toLowerCase()
    return notes.filter((note) => {
      const fid = normalizeFolderId(note.folder_id)
      const folder = fid !== null ? folderMap.get(fid) : undefined

      if (folderFilter === 'unfiled') {
        if (folder !== undefined) return false
      } else if (typeof folderFilter === 'number') {
        if (fid !== folderFilter) return false
      }

      const tags = parseTags(note.tags)
      if (tagFilter !== null && !tags.includes(tagFilter)) {
        return false
      }

      if (query) {
        const haystack = [
          note.title || '',
          note.content || '',
          tags.join(' '),
          folder?.name || '',
        ]
          .join('\n')
          .toLowerCase()
        if (!haystack.includes(query)) return false
      }

      return true
    })
  }, [notes, folderMap, folderFilter, tagFilter, search])

  const hasActiveFilter = folderFilter !== 'all' || tagFilter !== null || search.trim() !== ''

  return (
    <div className="sp-card">
      <h3 id="table-title">Public Notes</h3>
      <p id="command-totals">
        {notes.length === 0
          ? 'No public notes shared in this channel'
          : hasActiveFilter
            ? `Showing ${filteredNotes.length} of ${notes.length} public ${notes.length === 1 ? 'note' : 'notes'}`
            : `${notes.length} public ${notes.length === 1 ? 'note' : 'notes'}`}
      </p>

      {notes.length > 0 && (
        <div className="ms-notes-toolbar">
          <div className="ms-notes-search-wrap">
            <i className="fa-solid fa-magnifying-glass ms-notes-search-icon" aria-hidden="true" />
            <input
              type="search"
              className="sp-input ms-notes-search-input"
              placeholder="Search notes by title, content, or tags…"
              aria-label="Search public notes"
              value={search}
              onChange={(e) => setSearch(e.target.value)}
            />
            {search && (
              <button
                type="button"
                className="ms-notes-search-clear"
                aria-label="Clear search"
                onClick={() => setSearch('')}
              >
                <i className="fa-solid fa-xmark" />
              </button>
            )}
          </div>

          {(folders.length > 0 || tagFilter !== null) && (
            <div className="ms-notes-filters">
              {folders.length > 0 && (
                <>
                  <button
                    type="button"
                    className={'reward-filter-btn' + (folderFilter === 'all' ? ' active' : '')}
                    onClick={() => setFolderFilter('all')}
                  >
                    All ({notes.length})
                  </button>
                  {folders.map((folder) => {
                    const fid = Number(folder.id)
                    const dotColor = sanitizeHexColor(folder.color)
                    const count = folderCounts.counts.get(fid) || 0
                    return (
                      <button
                        key={fid}
                        type="button"
                        className={'reward-filter-btn' + (folderFilter === fid ? ' active' : '')}
                        onClick={() => setFolderFilter(fid)}
                      >
                        {dotColor && (
                          <span className="ms-notes-folder-dot" style={{ backgroundColor: dotColor }} />
                        )}
                        {folder.name} ({count})
                      </button>
                    )
                  })}
                  {folderCounts.unfiled > 0 && (
                    <button
                      type="button"
                      className={'reward-filter-btn' + (folderFilter === 'unfiled' ? ' active' : '')}
                      onClick={() => setFolderFilter('unfiled')}
                    >
                      Unfiled ({folderCounts.unfiled})
                    </button>
                  )}
                </>
              )}

              {tagFilter !== null && (
                <button
                  type="button"
                  className="ms-note-tag active"
                  onClick={() => setTagFilter(null)}
                  title="Clear tag filter"
                >
                  <span>#{tagFilter}</span>
                  <i className="fa-solid fa-xmark" />
                </button>
              )}
            </div>
          )}
        </div>
      )}

      {notes.length === 0 ? (
        <div className="sp-empty ms-notes-empty">
          <i className="fa-regular fa-note-sticky" />
          <h3>No public notes</h3>
          <p>This channel hasn&rsquo;t published any notes to the Members Portal yet.</p>
        </div>
      ) : filteredNotes.length === 0 ? (
        <div className="sp-empty ms-notes-empty">
          <i className="fa-solid fa-filter" />
          <h3>No matching notes</h3>
          <p>Try clearing your search query or switching folders.</p>
          <button
            type="button"
            className="sp-btn sp-btn-secondary sp-btn-sm"
            onClick={() => {
              setFolderFilter('all')
              setTagFilter(null)
              setSearch('')
            }}
          >
            Reset Filters
          </button>
        </div>
      ) : (
        <div className="ms-notes-list">
          {filteredNotes.map((note) => {
            const fid = normalizeFolderId(note.folder_id)
            const folder = fid !== null ? folderMap.get(fid) : undefined
            const pinned = isPinnedNote(note.pinned)
            const tags = parseTags(note.tags)
            const accentColor = sanitizeHexColor(note.color) || sanitizeHexColor(folder?.color)
            const folderDot = sanitizeHexColor(folder?.color)

            return (
              <article
                key={note.id}
                className="ms-note-card"
                style={accentColor ? { borderLeftColor: accentColor } : undefined}
              >
                <div className="ms-note-card-head">
                  <h4 className="ms-note-title">{note.title || 'Untitled Note'}</h4>
                  <div className="ms-note-badges">
                    {pinned && (
                      <span className="sp-badge ms-note-pinned">
                        <i className="fa-solid fa-thumbtack" /> Pinned
                      </span>
                    )}
                    {folder && (
                      <span className="ms-note-folder-pill">
                        {folderDot && (
                          <span className="ms-notes-folder-dot" style={{ backgroundColor: folderDot }} />
                        )}
                        {folder.name}
                      </span>
                    )}
                  </div>
                </div>

                {note.content && <MarkdownView content={note.content} />}

                <div className="ms-note-card-footer">
                  {tags.length > 0 && (
                    <div className="ms-note-tags">
                      {tags.map((tag) => (
                        <button
                          key={tag}
                          type="button"
                          className={'ms-note-tag' + (tagFilter === tag ? ' active' : '')}
                          onClick={() => setTagFilter((prev) => (prev === tag ? null : tag))}
                        >
                          #{tag}
                        </button>
                      ))}
                    </div>
                  )}
                  <span className="ms-note-time">
                    Updated {formatDateTime(note.updated_at || note.created_at)}
                  </span>
                </div>
              </article>
            )
          })}
        </div>
      )}
    </div>
  )
}

function MarkdownView({ content }: { content: string }) {
  const blocks = useMemo(() => parseMarkdown(content), [content])
  if (blocks.length === 0) return null
  return <div className="ms-note-md">{renderBlocks(blocks, 'md')}</div>
}

function renderBlocks(blocks: MarkdownBlock[], keyPrefix: string) {
  return blocks.map((block, idx) => {
    const key = `${keyPrefix}-${idx}`
    switch (block.type) {
      case 'heading': {
        const HeadingTag = (`h${block.level}`) as 'h1' | 'h2' | 'h3' | 'h4' | 'h5' | 'h6'
        return <HeadingTag key={key}>{renderInline(block.tokens, key)}</HeadingTag>
      }
      case 'paragraph':
        return <p key={key}>{renderInline(block.tokens, key)}</p>
      case 'code':
        return (
          <pre key={key}>
            <code>{block.code}</code>
          </pre>
        )
      case 'blockquote':
        return <blockquote key={key}>{renderBlocks(block.blocks, key)}</blockquote>
      case 'hr':
        return <hr key={key} />
      case 'list': {
        const ListTag = block.ordered ? 'ol' : 'ul'
        return (
          <ListTag key={key}>
            {block.items.map((item, itemIdx) => {
              const itemKey = `${key}-i${itemIdx}`
              if (item.checked !== null) {
                return (
                  <li key={itemKey} className="ms-note-task-item">
                    <span
                      className={'ms-note-task-box' + (item.checked ? ' is-checked' : '')}
                      aria-label={item.checked ? 'Completed' : 'Not completed'}
                    >
                      {item.checked && <i className="fa-solid fa-check" />}
                    </span>
                    <span className={'ms-note-task-text' + (item.checked ? ' is-checked' : '')}>
                      {renderInline(item.tokens, itemKey)}
                    </span>
                  </li>
                )
              }
              return <li key={itemKey}>{renderInline(item.tokens, itemKey)}</li>
            })}
          </ListTag>
        )
      }
    }
  })
}

function renderInline(tokens: InlineToken[], keyPrefix: string) {
  return tokens.map((tok, idx) => {
    const key = `${keyPrefix}-${idx}`
    switch (tok.type) {
      case 'text':
        return <Fragment key={key}>{tok.text}</Fragment>
      case 'strong':
        return <strong key={key}>{renderInline(tok.children, key)}</strong>
      case 'em':
        return <em key={key}>{renderInline(tok.children, key)}</em>
      case 'strike':
        return <del key={key}>{renderInline(tok.children, key)}</del>
      case 'code':
        return <code key={key}>{tok.text}</code>
      case 'link':
        return (
          <a key={key} href={tok.href} target="_blank" rel="noopener noreferrer nofollow">
            {renderInline(tok.children, key)}
          </a>
        )
      case 'break':
        return <br key={key} />
    }
  })
}

function ChannelTable({
  data,
  tab,
  rewardFilter,
  onRewardFilter,
}: {
  data: ChannelData
  tab: TableTabId
  rewardFilter: string
  onRewardFilter: (v: string) => void
}) {
  const view = useMemo(() => buildTable(data, tab, rewardFilter), [data, tab, rewardFilter])
  const uniqueRewards = tab === 'rewardCounts'
    ? [...new Set((data.reward_counts || []).map((r) => r.reward_title).filter(Boolean))]
    : []

  return (
    <div className="sp-card">
      <h3 id="table-title">{view.title}</h3>
      {view.totals && <p id="command-totals">{view.totals}</p>}
      {tab === 'rewardCounts' && uniqueRewards.length > 0 && (
        <div className="reward-filters">
          <button
            type="button"
            className={'reward-filter-btn' + (rewardFilter === 'All' ? ' active' : '')}
            onClick={() => onRewardFilter('All')}
          >
            All
          </button>
          {uniqueRewards.map((name) => (
            <button
              key={name}
              type="button"
              className={'reward-filter-btn' + (rewardFilter === name ? ' active' : '')}
              onClick={() => onRewardFilter(name)}
            >
              {name}
            </button>
          ))}
        </div>
      )}
      <div className="sp-table-wrap" id="members-table-wrap">
        <table className="sp-table">
          <thead>
            <tr>
              {view.headers.map((h) => (
                <th key={h} style={h === 'Reward Name' && rewardFilter !== 'All' ? { display: 'none' } : undefined}>{h}</th>
              ))}
            </tr>
          </thead>
          <tbody>
            {view.rows.length === 0 ? (
              <tr><td colSpan={view.headers.length}>No rows to display.</td></tr>
            ) : (
              view.rows.map((row, i) => (
                <tr key={i}>
                  {row.map((cell, j) => (
                    <td
                      key={j}
                      className={cellClass(tab, j, cell)}
                      style={{
                        ...(j === 0 && tab === 'rewardCounts' && rewardFilter !== 'All' ? { display: 'none' } : {}),
                        ...cellStyle(tab, j, cell),
                      }}
                    >
                      {cell}
                    </td>
                  ))}
                </tr>
              ))
            )}
          </tbody>
        </table>
      </div>
    </div>
  )
}

type TableView = { title: string; headers: string[]; rows: Array<Array<string | number>>; totals?: string }

function buildTable(data: ChannelData, tab: TableTabId, rewardFilter: string): TableView {
  switch (tab) {
    case 'customCommands': {
      const all = data.commands || []
      const enabled = all.filter((c) => c.status === 'Enabled')
      const disabledCount = all.length - enabled.length
      return {
        title: 'Custom Commands',
        totals: `Command Totals: ${enabled.length} Enabled / ${disabledCount} Disabled`,
        headers: ['Command', 'Response', 'Status', 'Cooldown', 'Permission'],
        rows: enabled.map((item) => {
          const [permLabel] = PERMISSION_LABELS[item.permission] || [item.permission, '']
          return ['!' + item.command, item.response, item.status, String(item.cooldown) + 's', permLabel]
        }),
      }
    }
    case 'builtinCommands': {
      const rows = data.builtin_commands || []
      return {
        title: 'Built-in Commands',
        totals: `${rows.length} built-in commands enabled in this channel`,
        headers: ['Command', 'Description', 'Usage', 'Permission', 'Cooldown'],
        rows: rows.map((item) => {
          const [permLabel] = PERMISSION_LABELS[item.permission] || [item.permission, '']
          const aliases = item.aliases.length ? ' (also ' + item.aliases.map((a) => '!' + a).join(', ') + ')' : ''
          return ['!' + item.command + aliases, item.description, item.syntax.join('  ·  '), permLabel, formatBuiltinCooldown(item)]
        }),
      }
    }
    case 'lurkers': {
      const rows = [...(data.lurkers || [])].sort(
        (a, b) => new Date(a.start_time).getTime() - new Date(b.start_time).getTime(),
      )
      return {
        title: 'Currently Lurking Users',
        headers: ['Username', 'Time'],
        rows: rows.map((item) => [item.display_name || item.user_id, formatLurkDuration(item.start_time)]),
      }
    }
    case 'typos':
      return {
        title: 'Typo Counts',
        headers: ['Username', 'Typo Count'],
        rows: (data.typos || []).map((i) => [i.username, i.typo_count]),
      }
    case 'deaths':
      return {
        title: 'Deaths Overview',
        headers: ['Game', 'Death Count'],
        rows: (data.game_deaths || []).map((i) => [i.game_name, i.death_count]),
      }
    case 'hugs':
      return {
        title: 'Hug Counts',
        headers: ['Username', 'Hug Count'],
        rows: (data.hug_counts || []).map((i) => [i.username, i.hug_count]),
      }
    case 'kisses':
      return {
        title: 'Kiss Counts',
        headers: ['Username', 'Kiss Count'],
        rows: (data.kiss_counts || []).map((i) => [i.username, i.kiss_count]),
      }
    case 'highfives':
      return {
        title: 'High-Five Counts',
        headers: ['Username', 'High-Five Count'],
        rows: (data.highfive_counts || []).map((i) => [i.username, i.highfive_count]),
      }
    case 'custom':
      return {
        title: 'Custom Counts',
        headers: ['Command', 'Used'],
        rows: (data.custom_counts || []).map((i) => [i.command, i.count]),
      }
    case 'userCounts':
      return {
        title: 'User Counts for Commands',
        headers: ['User', 'Command', 'Count'],
        rows: (data.user_counts || []).map((i) => [i.user, i.command, i.count]),
      }
    case 'rewardCounts': {
      const all = data.reward_counts || []
      const filtered = rewardFilter === 'All' ? all : all.filter((i) => i.reward_title === rewardFilter)
      return {
        title: 'Reward Counts',
        headers: ['Reward Name', 'Username', 'Count'],
        rows: filtered.map((i) => [i.reward_title, i.user, i.count]),
      }
    }
    case 'watchTime': {
      const rows = [...(data.watch_time || [])].sort(
        (a, b) => (b.total_watch_time_live - a.total_watch_time_live) || (b.total_watch_time_offline - a.total_watch_time_offline),
      )
      return {
        title: 'Watch Time',
        headers: ['Username', 'Online Watch Time', 'Offline Watch Time'],
        rows: rows.map((i) => [i.username, formatWatchTime(Number(i.total_watch_time_live)), formatWatchTime(Number(i.total_watch_time_offline))]),
      }
    }
    case 'quotes':
      return {
        title: 'Quotes',
        headers: ['ID', 'What was said'],
        rows: (data.quotes || []).map((i) => [i.id, i.quote]),
      }
    case 'todos': {
      const cats = data.todo_categories || []
      return {
        title: 'To-Do Items',
        headers: ['ID', 'Task', 'Category', 'Completed', 'Created At', 'Updated At'],
        rows: (data.todos || []).map((item) => {
          const cat = cats.find((c) => c.id === parseInt(String(item.category), 10))
          return [
            item.id,
            item.objective,
            cat?.category || String(item.category),
            String(item.completed),
            formatDateTime(item.created_at),
            formatDateTime(item.updated_at),
          ]
        }),
      }
    }
  }
}

function formatBuiltinCooldown(item: { cooldown_rate: number; cooldown_time: number; cooldown_bucket: string }): string {
  if (item.cooldown_rate <= 0 || item.cooldown_time <= 0) return 'None'
  const base = item.cooldown_rate === 1 ? `${item.cooldown_time}s` : `${item.cooldown_rate} uses per ${item.cooldown_time}s`
  const bucket = (item.cooldown_bucket || 'default').toLowerCase()
  if (bucket === 'user') return base + ' per viewer'
  if (bucket === 'mod' || bucket === 'mods') return base + ' (mods share)'
  return base + ' (shared)'
}

function cellClass(tab: TableTabId, col: number, value: string | number): string | undefined {
  if (tab === 'customCommands' && col === 2) return String(value) === 'Enabled' ? 'text-success' : 'text-danger'
  if (tab === 'lurkers' && col === 1) return 'text-success'
  if (['typos', 'deaths', 'hugs', 'kisses', 'highfives', 'custom'].includes(tab) && col === 1) return 'text-success'
  if (tab === 'userCounts' && col >= 1) return 'text-success'
  if (tab === 'rewardCounts' && col === 2) return 'text-success'
  if (tab === 'quotes' && col === 1) return 'text-success'
  return undefined
}

function cellStyle(tab: TableTabId, col: number, value: string | number): { color?: string; fontWeight?: number } {
  if (tab === 'customCommands' && col === 3) {
    const n = parseInt(String(value), 10)
    return { color: cooldownColor(Number.isNaN(n) ? 0 : n), fontWeight: 600 }
  }
  if ((tab === 'customCommands' && col === 4) || (tab === 'builtinCommands' && col === 3)) {
    const found = Object.values(PERMISSION_LABELS).find(([label]) => label === String(value))
    return found ? { color: found[1], fontWeight: 600 } : {}
  }
  return {}
}

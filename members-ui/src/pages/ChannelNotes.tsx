import { Fragment, useEffect, useMemo, useState } from 'react'
import type { ChannelData, ChannelNoteFolder } from '../api'
import { formatDateTime } from '../format'
import { SearchField } from '../ui'
import { parseMarkdown, sanitizeHexColor, type InlineToken, type MarkdownBlock } from '../utils/markdown'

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

export default function ChannelNotes({ data }: { data: ChannelData }) {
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
    <section className="m-card m-panel">
      <div className="m-panel-head">
        <div>
          <h2>Notes</h2>
          <p>
        {notes.length === 0
          ? 'No public notes yet'
          : hasActiveFilter
            ? `Showing ${filteredNotes.length} of ${notes.length} public ${notes.length === 1 ? 'note' : 'notes'}`
            : `${notes.length} public ${notes.length === 1 ? 'note' : 'notes'}`}
          </p>
        </div>
        {notes.length > 0 && <SearchField value={search} onChange={setSearch} label="Search notes" />}
      </div>

      {(folders.length > 0 || tagFilter !== null) && (
        <div className="ms-notes-toolbar">
            <div className="ms-notes-filters">
              {folders.length > 0 && (
                <>
                  <button
                    type="button"
                    className={'m-chip' + (folderFilter === 'all' ? ' on' : '')}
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
                        className={'m-chip' + (folderFilter === fid ? ' on' : '')}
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
                      className={'m-chip' + (folderFilter === 'unfiled' ? ' on' : '')}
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
        </div>
      )}

      {notes.length === 0 ? (
        <p className="m-none">This channel has not shared any notes.</p>
      ) : filteredNotes.length === 0 ? (
        <div className="m-none">
          <p>No notes match.</p>
          <button
            type="button"
            className="m-btn m-btn-quiet"
            onClick={() => {
              setFolderFilter('all')
              setTagFilter(null)
              setSearch('')
            }}
          >
            Show all notes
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
                  <h3 className="ms-note-title">{note.title || 'Untitled note'}</h3>
                  <div className="ms-note-badges">
                    {pinned && (
                      <span className="ms-note-folder-pill ms-note-pinned">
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
                          className={'ms-note-tag' + (tagFilter === tag ? ' on' : '')}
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
    </section>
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

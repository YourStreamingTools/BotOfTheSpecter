const HTML_ESC: Record<string, string> = {
  '&': '&amp;',
  '<': '&lt;',
  '>': '&gt;',
  '"': '&quot;',
  "'": '&#39;',
}

export function escapeHtml(raw: string): string {
  return raw.replace(/[&<>"']/g, (ch) => HTML_ESC[ch] || ch)
}

/**
 * Validates that a link target uses http:// or https:// only.
 * Rejects javascript:, data:, vbscript:, relative/protocol-relative paths, and control chars.
 */
export function isSafeHttpUrl(rawUrl: string): boolean {
  const decoded = rawUrl
    .replace(/&amp;/gi, '&')
    .replace(/&#(\d+);?/g, (_, d) => String.fromCharCode(Number(d)))
    .replace(/&#x([0-9a-f]+);?/gi, (_, h) => String.fromCharCode(parseInt(h, 16)))
    .replace(/[\s\x00-\x1F\x7F]+/g, '')
    .toLowerCase()
  return decoded.startsWith('https://') || decoded.startsWith('http://')
}

function renderInline(raw: string): string {
  // 1. Escape all raw HTML first so user tags can never execute.
  let s = escapeHtml(raw)

  // 2. Stash inline code spans so their contents are never parsed as links/emphasis.
  const codeTokens: string[] = []
  s = s.replace(/`([^`\n]+)`/g, (_, code: string) => {
    const idx = codeTokens.length
    codeTokens.push(`<code>${code}</code>`)
    return `\x00CODE${idx}\x00`
  })

  // 3. Stash safe [label](url) links; unsafe protocols stay plain escaped text.
  const linkTokens: string[] = []
  s = s.replace(/\[([^\]]+)\]\(([^)\s]+)\)/g, (whole: string, label: string, url: string) => {
    if (!isSafeHttpUrl(url)) {
      return whole
    }
    const idx = linkTokens.length
    // url is already HTML-escaped from step 1; label gets basic inline emphasis.
    linkTokens.push(`<a href="${url}" target="_blank" rel="noopener noreferrer">${formatEmphasis(label)}</a>`)
    return `\x00LINK${idx}\x00`
  })

  // 4. Inline emphasis on remaining text.
  s = formatEmphasis(s)

  // 5. Restore stashed links and code spans.
  s = s.replace(/\x00LINK(\d+)\x00/g, (_, i) => linkTokens[Number(i)] || '')
  s = s.replace(/\x00CODE(\d+)\x00/g, (_, i) => codeTokens[Number(i)] || '')
  return s
}

function formatEmphasis(s: string): string {
  return s
    .replace(/~~([^~\n]+)~~/g, '<del>$1</del>')
    .replace(/\*\*([^*\n]+)\*\*/g, '<strong>$1</strong>')
    .replace(/__([^_\n]+)__/g, '<strong>$1</strong>')
    .replace(/(^|[^\w*])\*([^*\n]+)\*(?!\*)/g, '$1<em>$2</em>')
    .replace(/(^|[^\w_])_([^_\n]+)_(?!_)/g, '$1<em>$2</em>')
}

const TASK_RE = /^\s*[-*]\s+\[([ xX])\]\s+(.*)$/
const UL_RE = /^\s*[-*]\s+(.*)$/
const OL_RE = /^\s*\d+\.\s+(.*)$/
const HEADING_RE = /^(#{1,3})\s+(.*)$/
const FENCE_RE = /^```([a-zA-Z0-9_-]*)\s*$/

/**
 * Dependency-free, XSS-safe Markdown to HTML renderer.
 * Emits `data-task-idx="N"` on task list checkboxes for interactive toggling.
 */
export function renderMarkdown(markdown: string): string {
  const lines = markdown.replace(/\r\n?/g, '\n').split('\n')
  const out: string[] = []
  let i = 0
  let taskIdx = 0

  while (i < lines.length) {
    const line = lines[i]
    const trimmed = line.trim()

    if (trimmed === '') {
      i++
      continue
    }

    // Fenced code block
    const fence = trimmed.match(FENCE_RE)
    if (fence) {
      const lang = fence[1] ? escapeHtml(fence[1]) : ''
      const codeLines: string[] = []
      i++
      while (i < lines.length && !lines[i].trim().startsWith('```')) {
        codeLines.push(escapeHtml(lines[i]))
        i++
      }
      if (i < lines.length) i++ // consume closing fence
      out.push(`<pre><code${lang ? ` class="language-${lang}"` : ''}>${codeLines.join('\n')}</code></pre>`)
      continue
    }

    // Horizontal rule
    if (/^(?:---+|\*\*\*+|___+)$/.test(trimmed)) {
      out.push('<hr />')
      i++
      continue
    }

    // Headings (# - ###)
    const heading = line.match(HEADING_RE)
    if (heading) {
      const level = heading[1].length
      out.push(`<h${level}>${renderInline(heading[2].trim())}</h${level}>`)
      i++
      continue
    }

    // Blockquote
    if (line.startsWith('>')) {
      const quoteLines: string[] = []
      while (i < lines.length && lines[i].startsWith('>')) {
        quoteLines.push(renderInline(lines[i].replace(/^>\s?/, '')))
        i++
      }
      out.push(`<blockquote><p>${quoteLines.join('<br />')}</p></blockquote>`)
      continue
    }

    // Unordered / Task list
    if (TASK_RE.test(line) || UL_RE.test(line)) {
      const items: string[] = []
      let hasTasks = false
      while (i < lines.length) {
        const tm = lines[i].match(TASK_RE)
        if (tm) {
          hasTasks = true
          const checked = tm[1].toLowerCase() === 'x'
          const idx = taskIdx++
          items.push(
            `<li class="notes-md-task${checked ? ' is-done' : ''}"><label><input type="checkbox" data-task-idx="${idx}"${checked ? ' checked' : ''} /> <span>${renderInline(tm[2])}</span></label></li>`,
          )
          i++
          continue
        }
        const um = lines[i].match(UL_RE)
        if (um) {
          items.push(`<li>${renderInline(um[1])}</li>`)
          i++
          continue
        }
        break
      }
      out.push(`<ul${hasTasks ? ' class="notes-md-tasks"' : ''}>${items.join('')}</ul>`)
      continue
    }

    // Ordered list
    if (OL_RE.test(line)) {
      const items: string[] = []
      while (i < lines.length) {
        const om = lines[i].match(OL_RE)
        if (!om) break
        items.push(`<li>${renderInline(om[1])}</li>`)
        i++
      }
      out.push(`<ol>${items.join('')}</ol>`)
      continue
    }

    // Paragraph (coalesce consecutive plain lines)
    const paraLines: string[] = []
    while (i < lines.length) {
      const cur = lines[i]
      const curTrim = cur.trim()
      if (
        curTrim === '' ||
        FENCE_RE.test(curTrim) ||
        /^(?:---+|\*\*\*+|___+)$/.test(curTrim) ||
        HEADING_RE.test(cur) ||
        cur.startsWith('>') ||
        TASK_RE.test(cur) ||
        UL_RE.test(cur) ||
        OL_RE.test(cur)
      ) {
        break
      }
      paraLines.push(renderInline(cur))
      i++
    }
    if (paraLines.length > 0) {
      out.push(`<p>${paraLines.join('<br />')}</p>`)
    }
  }

  return out.join('\n')
}

/**
 * Toggles the Nth task checkbox (`- [ ]` <-> `- [x]`) in Markdown source,
 * skipping fenced code blocks so indices match `renderMarkdown`.
 */
export function toggleMarkdownTask(markdown: string, targetIdx: number): string {
  const lines = markdown.replace(/\r\n?/g, '\n').split('\n')
  let inFence = false
  let taskIdx = 0

  for (let i = 0; i < lines.length; i++) {
    const trimmed = lines[i].trim()
    if (inFence) {
      if (trimmed.startsWith('```')) inFence = false
      continue
    }
    if (FENCE_RE.test(trimmed)) {
      inFence = true
      continue
    }
    const m = lines[i].match(/^(\s*[-*]\s+\[)([ xX])(\]\s+.*)$/)
    if (m) {
      if (taskIdx === targetIdx) {
        const nextMark = m[2].toLowerCase() === 'x' ? ' ' : 'x'
        lines[i] = `${m[1]}${nextMark}${m[3]}`
        return lines.join('\n')
      }
      taskIdx++
    }
  }
  return markdown
}

/**
 * Extracts a short plain-text preview snippet from Markdown for note list cards.
 */
export function markdownSnippet(markdown: string, maxLen = 110): string {
  const plain = markdown
    .replace(/```[\s\S]*?```/g, ' ')
    .replace(/`([^`]+)`/g, '$1')
    .replace(/\[([^\]]+)\]\([^)]+\)/g, '$1')
    .replace(/^#{1,6}\s+/gm, '')
    .replace(/^>\s?/gm, '')
    .replace(/^[-*]\s+\[[ xX]\]\s+/gm, '')
    .replace(/^[-*]\s+/gm, '')
    .replace(/^\d+\.\s+/gm, '')
    .replace(/[*_~]+/g, '')
    .replace(/\s+/g, ' ')
    .trim()
  if (!plain) return ''
  return plain.length > maxLen ? `${plain.slice(0, maxLen - 1).trimEnd()}…` : plain
}

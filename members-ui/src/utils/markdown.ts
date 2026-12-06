export type InlineToken =
  | { type: 'text'; text: string }
  | { type: 'strong'; children: InlineToken[] }
  | { type: 'em'; children: InlineToken[] }
  | { type: 'strike'; children: InlineToken[] }
  | { type: 'code'; text: string }
  | { type: 'link'; href: string; children: InlineToken[] }
  | { type: 'break' }

export type ListItem = {
  checked: boolean | null
  tokens: InlineToken[]
}

export type MarkdownBlock =
  | { type: 'heading'; level: 1 | 2 | 3 | 4 | 5 | 6; tokens: InlineToken[] }
  | { type: 'paragraph'; tokens: InlineToken[] }
  | { type: 'code'; language: string; code: string }
  | { type: 'blockquote'; blocks: MarkdownBlock[] }
  | { type: 'list'; ordered: boolean; items: ListItem[] }
  | { type: 'hr' }

const SAFE_HEX_COLOR_RE = /^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/

export function sanitizeHexColor(raw: string | null | undefined): string | undefined {
  if (!raw) return undefined
  const trimmed = raw.trim()
  return SAFE_HEX_COLOR_RE.test(trimmed) ? trimmed : undefined
}

/**
 * Validate link targets against an explicit protocol allowlist.
 * Rejects javascript:, data:, vbscript:, file:, and obfuscated control chars.
 */
export function sanitizeUrl(raw: string): string | null {
  let target = raw.trim()
  if (!target) return null

  if (target.startsWith('<') && target.includes('>')) {
    target = target.slice(1, target.indexOf('>')).trim()
  } else {
    // Strip optional Markdown link title: (https://example.com "title")
    const titleMatch = target.match(/^(\S+)\s+(?:"[^"]*"|'[^']*')\s*$/)
    if (titleMatch) {
      target = titleMatch[1]
    }
  }

  // Strip ASCII control characters and whitespace when checking the scheme.
  const normalized = target.replace(/[\u0000-\u0020\u007F]+/g, '')
  if (!normalized) return null

  if (/^(https?:\/\/|mailto:)/i.test(normalized)) {
    return target.replace(/[\u0000-\u001F\u007F]/g, '')
  }

  return null
}

function pushText(out: InlineToken[], text: string): void {
  if (!text) return
  const prev = out[out.length - 1]
  if (prev && prev.type === 'text') {
    prev.text += text
  } else {
    out.push({ type: 'text', text })
  }
}

function isWordChar(ch: string | undefined): boolean {
  return !!ch && /[a-zA-Z0-9]/.test(ch)
}

function findClosingBracket(src: string, openIdx: number): number {
  let depth = 0
  for (let i = openIdx; i < src.length; i++) {
    const ch = src[i]
    if (ch === '\\' && i + 1 < src.length) {
      i++
      continue
    }
    if (ch === '[') depth++
    else if (ch === ']') {
      depth--
      if (depth === 0) return i
    }
  }
  return -1
}

function findClosingParen(src: string, openIdx: number): number {
  let depth = 0
  for (let i = openIdx; i < src.length; i++) {
    const ch = src[i]
    if (ch === '\\' && i + 1 < src.length) {
      i++
      continue
    }
    if (ch === '(') depth++
    else if (ch === ')') {
      depth--
      if (depth === 0) return i
    }
  }
  return -1
}

export function parseInline(input: string, depth = 0): InlineToken[] {
  const tokens: InlineToken[] = []
  if (!input) return tokens
  if (depth > 8) {
    return [{ type: 'text', text: input }]
  }

  let i = 0
  while (i < input.length) {
    const ch = input[i]

    // Hard line break marker inserted during paragraph joining
    if (ch === '\n') {
      tokens.push({ type: 'break' })
      i++
      continue
    }

    // Backslash escape for ASCII punctuation
    if (ch === '\\' && i + 1 < input.length && /[\\`*_{}[\]()#+\-.!~|>]/.test(input[i + 1])) {
      pushText(tokens, input[i + 1])
      i += 2
      continue
    }

    // Inline code span (`...` or ``...``)
    if (ch === '`') {
      let tickCount = 1
      while (i + tickCount < input.length && input[i + tickCount] === '`') {
        tickCount++
      }
      const closer = '`'.repeat(tickCount)
      const end = input.indexOf(closer, i + tickCount)
      if (end !== -1) {
        let code = input.slice(i + tickCount, end)
        if (code.length >= 2 && code.startsWith(' ') && code.endsWith(' ') && code.trim().length > 0) {
          code = code.slice(1, -1)
        }
        tokens.push({ type: 'code', text: code })
        i = end + tickCount
        continue
      }
    }

    // Markdown image ![alt](url) -> rendered safely as link or plain text (no tracking <img>)
    if (ch === '!' && input[i + 1] === '[') {
      const closeBracket = findClosingBracket(input, i + 1)
      if (closeBracket !== -1 && input[closeBracket + 1] === '(') {
        const closeParen = findClosingParen(input, closeBracket + 1)
        if (closeParen !== -1) {
          const alt = input.slice(i + 2, closeBracket).trim()
          const rawUrl = input.slice(closeBracket + 2, closeParen)
          const safe = sanitizeUrl(rawUrl)
          if (safe) {
            tokens.push({
              type: 'link',
              href: safe,
              children: [{ type: 'text', text: alt ? `[Image: ${alt}]` : '[Image]' }],
            })
          } else {
            pushText(tokens, alt || '[Image]')
          }
          i = closeParen + 1
          continue
        }
      }
    }

    // Markdown link [label](url)
    if (ch === '[') {
      const closeBracket = findClosingBracket(input, i)
      if (closeBracket !== -1 && input[closeBracket + 1] === '(') {
        const closeParen = findClosingParen(input, closeBracket + 1)
        if (closeParen !== -1) {
          const label = input.slice(i + 1, closeBracket)
          const rawUrl = input.slice(closeBracket + 2, closeParen)
          const safe = sanitizeUrl(rawUrl)
          const labelTokens = parseInline(label, depth + 1)
          if (safe) {
            tokens.push({ type: 'link', href: safe, children: labelTokens })
          } else {
            tokens.push(...labelTokens)
          }
          i = closeParen + 1
          continue
        }
      }
    }

    // Bold+Italic *** or ___
    if (
      (input.startsWith('***', i) || input.startsWith('___', i)) &&
      input[i + 3] !== ' '
    ) {
      const marker = input.slice(i, i + 3)
      const end = input.indexOf(marker, i + 3)
      if (end !== -1 && end > i + 3 && input[end - 1] !== ' ') {
        tokens.push({
          type: 'strong',
          children: [{ type: 'em', children: parseInline(input.slice(i + 3, end), depth + 1) }],
        })
        i = end + 3
        continue
      }
    }

    // Bold ** or __
    if (
      (input.startsWith('**', i) || input.startsWith('__', i)) &&
      input[i + 2] !== ' '
    ) {
      const marker = input.slice(i, i + 2)
      const end = input.indexOf(marker, i + 2)
      if (end !== -1 && end > i + 2 && input[end - 1] !== ' ') {
        tokens.push({
          type: 'strong',
          children: parseInline(input.slice(i + 2, end), depth + 1),
        })
        i = end + 2
        continue
      }
    }

    // Strikethrough ~~
    if (input.startsWith('~~', i) && input[i + 2] !== ' ') {
      const end = input.indexOf('~~', i + 2)
      if (end !== -1 && end > i + 2 && input[end - 1] !== ' ') {
        tokens.push({
          type: 'strike',
          children: parseInline(input.slice(i + 2, end), depth + 1),
        })
        i = end + 2
        continue
      }
    }

    // Italic * or _ (avoid splitting snake_case identifiers on _)
    if (
      (ch === '*' || ch === '_') &&
      input[i + 1] !== ch &&
      input[i + 1] !== ' ' &&
      !(ch === '_' && isWordChar(input[i - 1]) && isWordChar(input[i + 1]))
    ) {
      let end = -1
      for (let j = i + 1; j < input.length; j++) {
        if (input[j] === '\\' && j + 1 < input.length) {
          j++
          continue
        }
        if (input[j] === ch && input[j - 1] !== ' ') {
          if (ch === '_' && isWordChar(input[j - 1]) && isWordChar(input[j + 1])) {
            continue
          }
          end = j
          break
        }
      }
      if (end !== -1 && end > i + 1) {
        tokens.push({
          type: 'em',
          children: parseInline(input.slice(i + 1, end), depth + 1),
        })
        i = end + 1
        continue
      }
    }

    // Bare https:// or http:// URL
    if (
      (input.startsWith('https://', i) || input.startsWith('http://', i)) &&
      (i === 0 || /[\s(]/.test(input[i - 1]))
    ) {
      const slice = input.slice(i)
      const m = slice.match(/^https?:\/\/[^\s<>()]+/)
      if (m) {
        let url = m[0]
        while (url.length > 0 && /[.,;:!?\]'"]$/.test(url)) {
          url = url.slice(0, -1)
        }
        const safe = sanitizeUrl(url)
        if (safe) {
          tokens.push({ type: 'link', href: safe, children: [{ type: 'text', text: url }] })
          i += url.length
          continue
        }
      }
    }

    pushText(tokens, ch)
    i++
  }

  return tokens
}

function isBlockStart(line: string): boolean {
  const trimmed = line.trimStart()
  if (/^#{1,6}\s+/.test(trimmed)) return true
  if (/^(`{3,}|~{3,})/.test(trimmed)) return true
  if (/^>\s?/.test(trimmed)) return true
  if (/^(\*{3,}|-{3,}|_{3,})\s*$/.test(trimmed)) return true
  if (/^[-*+]\s+/.test(trimmed)) return true
  if (/^\d+\.\s+/.test(trimmed)) return true
  return false
}

export function parseMarkdown(source: string): MarkdownBlock[] {
  const lines = source.replace(/\r\n?/g, '\n').split('\n')
  const blocks: MarkdownBlock[] = []
  let i = 0

  while (i < lines.length) {
    const line = lines[i]
    const trimmed = line.trim()

    if (!trimmed) {
      i++
      continue
    }

    // Fenced code block (``` or ~~~)
    const fenceMatch = line.match(/^\s*(`{3,}|~{3,})\s*([a-zA-Z0-9_-]*)\s*$/)
    if (fenceMatch) {
      const fenceChar = fenceMatch[1][0]
      const fenceLen = fenceMatch[1].length
      const language = fenceMatch[2] || ''
      const codeLines: string[] = []
      i++
      while (i < lines.length) {
        const closeMatch = lines[i].match(/^\s*(`{3,}|~{3,})\s*$/)
        if (closeMatch && closeMatch[1][0] === fenceChar && closeMatch[1].length >= fenceLen) {
          i++
          break
        }
        codeLines.push(lines[i])
        i++
      }
      blocks.push({ type: 'code', language, code: codeLines.join('\n') })
      continue
    }

    // Horizontal rule
    if (/^\s*(\*{3,}|-{3,}|_{3,})\s*$/.test(line)) {
      blocks.push({ type: 'hr' })
      i++
      continue
    }

    // ATX Heading (# .. ######)
    const headingMatch = line.match(/^\s*(#{1,6})\s+(.+?)\s*#*\s*$/)
    if (headingMatch) {
      const level = headingMatch[1].length as 1 | 2 | 3 | 4 | 5 | 6
      blocks.push({ type: 'heading', level, tokens: parseInline(headingMatch[2]) })
      i++
      continue
    }

    // Blockquote
    if (/^\s*>\s?/.test(line)) {
      const quoteLines: string[] = []
      while (i < lines.length && /^\s*>\s?/.test(lines[i])) {
        quoteLines.push(lines[i].replace(/^\s*>\s?/, ''))
        i++
      }
      blocks.push({ type: 'blockquote', blocks: parseMarkdown(quoteLines.join('\n')) })
      continue
    }

    // Unordered or task list (-, *, +)
    if (/^\s*[-*+]\s+/.test(line)) {
      const items: ListItem[] = []
      while (i < lines.length && /^\s*[-*+]\s+/.test(lines[i])) {
        let text = lines[i].replace(/^\s*[-*+]\s+/, '')
        let checked: boolean | null = null
        const taskMatch = text.match(/^\[( |x|X)\](?:\s+(.*))?$/)
        if (taskMatch) {
          checked = taskMatch[1].toLowerCase() === 'x'
          text = taskMatch[2] ?? ''
        }
        items.push({ checked, tokens: parseInline(text) })
        i++
      }
      blocks.push({ type: 'list', ordered: false, items })
      continue
    }

    // Ordered list (1. ...)
    if (/^\s*\d+\.\s+/.test(line)) {
      const items: ListItem[] = []
      while (i < lines.length && /^\s*\d+\.\s+/.test(lines[i])) {
        const text = lines[i].replace(/^\s*\d+\.\s+/, '')
        items.push({ checked: null, tokens: parseInline(text) })
        i++
      }
      blocks.push({ type: 'list', ordered: true, items })
      continue
    }

    // Paragraph (preserve intentional line breaks with \n inside paragraph)
    const paraLines: string[] = []
    while (i < lines.length && lines[i].trim() !== '' && !isBlockStart(lines[i])) {
      paraLines.push(lines[i].replace(/\s+$/, ''))
      i++
    }
    if (paraLines.length > 0) {
      blocks.push({ type: 'paragraph', tokens: parseInline(paraLines.join('\n')) })
    } else {
      i++
    }
  }

  return blocks
}

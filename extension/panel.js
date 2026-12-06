console.log('panel.js loaded: v3');
window.Twitch.ext.onAuthorized((auth) => {
    const channelId = auth.channelId;
    const API_BASE = 'https://api.botofthespecter.com';
    function apiUrl(path) {
        return `${API_BASE}/extension/${path}?channel_id=${encodeURIComponent(channelId)}`;
    }
    function escapeHtml(value) {
        return String(value ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;')
            .replace(/`/g, '&#96;');
    }
    function safeHexColor(value) {
        if (typeof value !== 'string') return null;
        const trimmed = value.trim();
        return /^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/.test(trimmed)
            ? trimmed
            : null;
    }
    function sanitizeUrl(rawUrl) {
        if (typeof rawUrl !== 'string') return null;
        const cleaned = rawUrl.replace(/[\u0000-\u001F\u007F]+/g, '').trim();
        if (!cleaned) return null;
        const lower = cleaned.toLowerCase();
        if (/^(javascript|data|vbscript|file|blob):/i.test(lower)) return null;
        if (!/^(https?:\/\/|mailto:)/i.test(lower)) return null;
        try {
            if (/^https?:/i.test(lower)) {
                const parsed = new URL(cleaned);
                if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') return null;
                return parsed.href;
            }
            return cleaned;
        } catch {
            return null;
        }
    }
    function formatStyledText(raw) {
        let s = escapeHtml(raw);
        s = s.replace(/\*\*([^\s*](?:[^*\n]*?[^\s*])?)\*\*/g, '<strong>$1</strong>');
        s = s.replace(/(^|[\s(])__([^\s_](?:[^_\n]*?[^\s_])?)__(?=[\s).,!?:;]|$)/g, '$1<strong>$2</strong>');
        s = s.replace(/~~([^\s~](?:[^~\n]*?[^\s~])?)~~/g, '<del>$1</del>');
        s = s.replace(/(^|[^*])\*([^\s*](?:[^*\n]*?[^\s*])?)\*(?!\*)/g, '$1<em>$2</em>');
        s = s.replace(/(^|[\s(])_([^\s_](?:[^_\n]*?[^\s_])?)_(?=[\s).,!?:;]|$)/g, '$1<em>$2</em>');
        return s;
    }
    function formatNonCodeInline(raw) {
        const linkOrUrlRe = /\[([^\]\n]+)\]\(((?:[^\s()\n]+|\([^\s()\n]*\))+)\)|(https?:\/\/[^\s<>"'`)\]]+)/g;
        let out = '';
        let last = 0;
        let match;
        while ((match = linkOrUrlRe.exec(raw)) !== null) {
            if (match.index > last) {
                out += formatStyledText(raw.slice(last, match.index));
            }
            if (match[1] !== undefined && match[2] !== undefined) {
                const safeUrl = sanitizeUrl(match[2]);
                if (safeUrl) {
                    out += `<a class="ext-md-link" href="${escapeHtml(safeUrl)}" target="_blank" rel="noopener noreferrer">${formatStyledText(match[1])}</a>`;
                } else {
                    out += formatStyledText(match[1]);
                }
            } else if (match[3] !== undefined) {
                let bareUrl = match[3];
                let trailing = '';
                const punctMatch = bareUrl.match(/([.,!?;:]+)$/);
                if (punctMatch) {
                    trailing = punctMatch[1];
                    bareUrl = bareUrl.slice(0, -trailing.length);
                }
                const safeUrl = sanitizeUrl(bareUrl);
                if (safeUrl) {
                    out += `<a class="ext-md-link" href="${escapeHtml(safeUrl)}" target="_blank" rel="noopener noreferrer">${escapeHtml(bareUrl)}</a>${escapeHtml(trailing)}`;
                } else {
                    out += formatStyledText(match[3]);
                }
            }
            last = match.index + match[0].length;
        }
        if (last < raw.length) {
            out += formatStyledText(raw.slice(last));
        }
        return out;
    }
    function renderInlineMarkdown(text) {
        const parts = [];
        const codeRe = /`([^`\n]+)`/g;
        let last = 0;
        let match;
        while ((match = codeRe.exec(text)) !== null) {
            if (match.index > last) {
                parts.push({ type: 'text', value: text.slice(last, match.index) });
            }
            parts.push({ type: 'code', value: match[1] });
            last = match.index + match[0].length;
        }
        if (last < text.length) {
            parts.push({ type: 'text', value: text.slice(last) });
        }
        return parts.map(part => {
            if (part.type === 'code') {
                return `<code class="ext-md-code">${escapeHtml(part.value)}</code>`;
            }
            return formatNonCodeInline(part.value);
        }).join('');
    }
    function renderSafeMarkdown(markdown) {
        const normalized = String(markdown ?? '').replace(/\r\n?/g, '\n').trim();
        if (!normalized) return '';
        const lines = normalized.split('\n');
        const htmlBlocks = [];
        let i = 0;
        while (i < lines.length) {
            const line = lines[i];
            if (!line.trim()) {
                i += 1;
                continue;
            }
            if (/^```/.test(line.trim())) {
                i += 1;
                const codeLines = [];
                while (i < lines.length && !/^```/.test(lines[i].trim())) {
                    codeLines.push(lines[i]);
                    i += 1;
                }
                if (i < lines.length && /^```/.test(lines[i].trim())) {
                    i += 1;
                }
                htmlBlocks.push(`<pre class="ext-md-pre"><code>${escapeHtml(codeLines.join('\n'))}</code></pre>`);
                continue;
            }
            if (/^\s*(?:---+|___+|\*\*\*+)\s*$/.test(line)) {
                htmlBlocks.push('<hr class="ext-md-hr">');
                i += 1;
                continue;
            }
            const headingMatch = line.match(/^(#{1,6})\s+(.+)$/);
            if (headingMatch) {
                const level = Math.min(headingMatch[1].length, 3);
                htmlBlocks.push(`<div class="ext-md-h ext-md-h${level}">${renderInlineMarkdown(headingMatch[2])}</div>`);
                i += 1;
                continue;
            }
            if (/^\s*>\s?/.test(line)) {
                const quoteLines = [];
                while (i < lines.length && /^\s*>\s?/.test(lines[i])) {
                    quoteLines.push(lines[i].replace(/^\s*>\s?/, ''));
                    i += 1;
                }
                htmlBlocks.push(`<blockquote class="ext-md-quote">${quoteLines.map(renderInlineMarkdown).join('<br>')}</blockquote>`);
                continue;
            }
            if (/^\s*[-*+]\s+/.test(line)) {
                const items = [];
                while (i < lines.length && /^\s*[-*+]\s+/.test(lines[i])) {
                    const itemText = lines[i].replace(/^\s*[-*+]\s+/, '');
                    const taskMatch = itemText.match(/^\[([ xX])\]\s*(.*)$/);
                    if (taskMatch) {
                        const checked = taskMatch[1].toLowerCase() === 'x';
                        const cls = checked ? 'ext-md-task ext-md-task-done' : 'ext-md-task';
                        const mark = checked ? '&#9745;' : '&#9744;';
                        items.push(`<li class="${cls}"><span class="ext-md-check" aria-hidden="true">${mark}</span><span>${renderInlineMarkdown(taskMatch[2])}</span></li>`);
                    } else {
                        items.push(`<li>${renderInlineMarkdown(itemText)}</li>`);
                    }
                    i += 1;
                }
                htmlBlocks.push(`<ul class="ext-md-list">${items.join('')}</ul>`);
                continue;
            }
            if (/^\s*\d+\.\s+/.test(line)) {
                const items = [];
                while (i < lines.length && /^\s*\d+\.\s+/.test(lines[i])) {
                    const itemText = lines[i].replace(/^\s*\d+\.\s+/, '');
                    items.push(`<li>${renderInlineMarkdown(itemText)}</li>`);
                    i += 1;
                }
                htmlBlocks.push(`<ol class="ext-md-list">${items.join('')}</ol>`);
                continue;
            }
            const paraLines = [];
            while (
                i < lines.length &&
                lines[i].trim() &&
                !/^```/.test(lines[i].trim()) &&
                !/^\s*(?:---+|___+|\*\*\*+)\s*$/.test(lines[i]) &&
                !/^#{1,6}\s+/.test(lines[i]) &&
                !/^\s*>\s?/.test(lines[i]) &&
                !/^\s*[-*+]\s+/.test(lines[i]) &&
                !/^\s*\d+\.\s+/.test(lines[i])
            ) {
                paraLines.push(lines[i]);
                i += 1;
            }
            htmlBlocks.push(`<p class="ext-md-p">${paraLines.map(renderInlineMarkdown).join('<br>')}</p>`);
        }
        return htmlBlocks.join('');
    }
    function formatNoteDate(isoString) {
        if (!isoString) return '';
        const d = new Date(isoString);
        if (Number.isNaN(d.getTime())) return '';
        return d.toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' });
    }
    function ensureNotesStyles() {
        if (document.getElementById('ext-notes-styles')) return;
        const style = document.createElement('style');
        style.id = 'ext-notes-styles';
        style.textContent = `
            .ext-notes-filters { display: flex; flex-wrap: wrap; gap: 0.35rem; margin: 0.45rem 0 0.65rem; }
            .ext-notes-filter-btn {
                background: var(--bg-surface);
                color: var(--text-secondary);
                border: 1px solid var(--border);
                border-radius: 999px;
                padding: 0.2rem 0.6rem;
                font-size: 0.72rem;
                font-weight: 600;
                font-family: inherit;
                cursor: pointer;
                transition: background var(--transition), border-color var(--transition), color var(--transition);
            }
            .ext-notes-filter-btn:hover { color: var(--text-primary); border-color: var(--border-hover); }
            .ext-notes-filter-btn.is-active { background: var(--accent); color: #fff; border-color: var(--accent); }
            .ext-notes-list { display: flex; flex-direction: column; gap: 0.6rem; margin-top: 0.45rem; }
            .ext-note-card {
                background: var(--bg-card);
                border: 1px solid var(--border);
                border-left: 3px solid var(--accent);
                border-radius: var(--radius);
                padding: 0.65rem 0.75rem;
                transition: background var(--transition), border-color var(--transition);
            }
            .ext-note-card:hover { background: var(--bg-card-hover); border-color: var(--border-hover); }
            .ext-note-card[hidden] { display: none; }
            .ext-note-header { display: flex; align-items: flex-start; justify-content: space-between; gap: 0.45rem; flex-wrap: wrap; margin-bottom: 0.35rem; }
            .ext-note-title { font-size: 0.88rem; font-weight: 700; color: var(--text-primary); line-height: 1.3; word-break: break-word; }
            .ext-note-badges { display: inline-flex; align-items: center; gap: 0.3rem; flex-wrap: wrap; }
            .ext-note-badge {
                display: inline-flex;
                align-items: center;
                font-size: 0.65rem;
                font-weight: 700;
                text-transform: uppercase;
                letter-spacing: 0.04em;
                padding: 0.12rem 0.42rem;
                border-radius: 999px;
                border: 1px solid var(--border);
            }
            .ext-note-badge-pin { background: var(--accent-light); color: var(--accent-hover); border-color: rgba(124, 92, 191, 0.35); }
            .ext-note-badge-folder { background: var(--bg-surface); color: var(--text-secondary); }
            .ext-note-body { font-size: 0.8rem; color: var(--text-secondary); line-height: 1.48; word-break: break-word; }
            .ext-md-p { margin: 0 0 0.4rem; }
            .ext-md-p:last-child { margin-bottom: 0; }
            .ext-md-h { color: var(--text-primary); font-weight: 700; margin: 0.45rem 0 0.25rem; line-height: 1.3; }
            .ext-md-h:first-child { margin-top: 0; }
            .ext-md-h1 { font-size: 0.94rem; }
            .ext-md-h2 { font-size: 0.88rem; }
            .ext-md-h3 { font-size: 0.83rem; }
            .ext-md-list { margin: 0.25rem 0 0.4rem; padding-left: 1.15rem; }
            .ext-md-list:last-child { margin-bottom: 0; }
            .ext-md-list li { margin-bottom: 0.18rem; }
            .ext-md-task { list-style: none; margin-left: -1.15rem; display: flex; align-items: flex-start; gap: 0.35rem; }
            .ext-md-task-done { color: var(--text-muted); text-decoration: line-through; }
            .ext-md-check { color: var(--accent-hover); font-size: 0.82rem; line-height: 1.35; flex-shrink: 0; }
            .ext-md-quote {
                margin: 0.35rem 0;
                padding: 0.25rem 0.55rem;
                border-left: 2px solid var(--accent);
                background: rgba(255, 255, 255, 0.03);
                color: var(--text-secondary);
                border-radius: 0 var(--radius) var(--radius) 0;
            }
            .ext-md-code {
                font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
                font-size: 0.74rem;
                background: var(--bg-surface);
                color: var(--text-primary);
                padding: 0.08rem 0.3rem;
                border-radius: 4px;
                border: 1px solid var(--border);
            }
            .ext-md-pre {
                margin: 0.35rem 0;
                padding: 0.45rem 0.55rem;
                background: var(--bg-surface);
                border: 1px solid var(--border);
                border-radius: var(--radius);
                overflow-x: auto;
                font-size: 0.74rem;
                line-height: 1.4;
            }
            .ext-md-pre code { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; color: var(--text-primary); }
            .ext-md-link { color: var(--blue); text-decoration: underline; word-break: break-all; }
            .ext-md-link:hover { color: var(--text-primary); }
            .ext-md-hr { border: none; border-top: 1px solid var(--border); margin: 0.45rem 0; }
            .ext-note-footer {
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 0.4rem;
                flex-wrap: wrap;
                margin-top: 0.45rem;
                padding-top: 0.35rem;
                border-top: 1px solid var(--border);
            }
            .ext-note-tags { display: flex; flex-wrap: wrap; gap: 0.25rem; }
            .ext-note-tag {
                font-size: 0.68rem;
                color: var(--text-secondary);
                background: rgba(255, 255, 255, 0.04);
                border: 1px solid var(--border);
                border-radius: 4px;
                padding: 0.08rem 0.36rem;
            }
            .ext-note-updated { font-size: 0.68rem; color: var(--text-muted); margin-left: auto; }
        `;
        document.head.appendChild(style);
    }
    function renderNotesView(data) {
        ensureNotesStyles();
        const notes = Array.isArray(data && data.notes) ? data.notes : [];
        if (!notes.length) {
            return '<p class="ext-muted">No public notes yet.</p>';
        }
        const folders = Array.isArray(data && data.folders) ? data.folders : [];
        const folderMap = Object.create(null);
        folders.forEach(f => {
            if (f && f.id != null) {
                folderMap[String(f.id)] = f;
            }
        });
        let filtersHtml = '';
        if (folders.length > 0) {
            const hasUnfiled = notes.some(n => n && n.folder_id == null);
            const filterBtns = [
                `<button type="button" class="ext-notes-filter-btn is-active" data-folder-filter="all">All (${notes.length})</button>`
            ];
            folders.forEach(f => {
                if (!f || f.id == null) return;
                const count = Number.isFinite(Number(f.note_count)) ? ` (${Number(f.note_count)})` : '';
                filterBtns.push(
                    `<button type="button" class="ext-notes-filter-btn" data-folder-filter="${escapeHtml(String(f.id))}">${escapeHtml(f.name || 'Folder')}${escapeHtml(count)}</button>`
                );
            });
            if (hasUnfiled) {
                filterBtns.push('<button type="button" class="ext-notes-filter-btn" data-folder-filter="unfiled">Unfiled</button>');
            }
            filtersHtml = `<div class="ext-notes-filters">${filterBtns.join('')}</div>`;
        }
        const cardsHtml = notes.map(note => {
            if (!note) return '';
            const folderKey = note.folder_id != null && Number.isFinite(Number(note.folder_id))
                ? String(Number(note.folder_id))
                : 'unfiled';
            const folderName = note.folder_name || (folderKey !== 'unfiled' && folderMap[folderKey] ? folderMap[folderKey].name : '');
            const safeColor = safeHexColor(note.color);
            const borderStyle = safeColor ? ` style="border-left-color: ${escapeHtml(safeColor)}"` : '';
            const badges = [];
            if (note.pinned) {
                badges.push('<span class="ext-note-badge ext-note-badge-pin">Pinned</span>');
            }
            if (folderName) {
                badges.push(`<span class="ext-note-badge ext-note-badge-folder">${escapeHtml(folderName)}</span>`);
            }
            const badgesHtml = badges.length ? `<div class="ext-note-badges">${badges.join('')}</div>` : '';
            const bodyHtml = renderSafeMarkdown(note.content);
            const bodySection = bodyHtml ? `<div class="ext-note-body">${bodyHtml}</div>` : '';
            const rawTags = Array.isArray(note.tags) ? note.tags : String(note.tags || '').split(',');
            const tags = rawTags.map(t => String(t).trim()).filter(Boolean).slice(0, 10);
            const updatedText = formatNoteDate(note.updated_at || note.created_at);
            let footerHtml = '';
            if (tags.length || updatedText) {
                const tagsHtml = tags.length
                    ? `<div class="ext-note-tags">${tags.map(t => `<span class="ext-note-tag">#${escapeHtml(t)}</span>`).join('')}</div>`
                    : '';
                const dateHtml = updatedText
                    ? `<span class="ext-note-updated">${escapeHtml(updatedText)}</span>`
                    : '';
                footerHtml = `<div class="ext-note-footer">${tagsHtml}${dateHtml}</div>`;
            }
            return `
                <article class="ext-note-card" data-folder-id="${escapeHtml(folderKey)}"${borderStyle}>
                    <div class="ext-note-header">
                        <div class="ext-note-title">${escapeHtml(note.title || 'Untitled')}</div>
                        ${badgesHtml}
                    </div>
                    ${bodySection}
                    ${footerHtml}
                </article>
            `;
        }).join('');
        return `${filtersHtml}<div class="ext-notes-list">${cardsHtml}</div>`;
    }
    function attachNotesFilters(root) {
        const buttons = root.querySelectorAll('.ext-notes-filter-btn');
        if (!buttons.length) return;
        const cards = root.querySelectorAll('.ext-note-card');
        buttons.forEach(btn => {
            btn.addEventListener('click', () => {
                const target = btn.getAttribute('data-folder-filter') || 'all';
                buttons.forEach(b => b.classList.toggle('is-active', b === btn));
                cards.forEach(card => {
                    const cardFolder = card.getAttribute('data-folder-id') || 'unfiled';
                    card.hidden = target !== 'all' && cardFolder !== target;
                });
            });
        });
    }
    function formatSeconds(s) {
        s = parseInt(s) || 0;
        if (s <= 0) return 'None';
        const units = [['year', 31536000], ['month', 2592000], ['day', 86400], ['hour', 3600], ['minute', 60]];
        const parts = [];
        for (const [name, div] of units) {
            const q = Math.floor(s / div);
            if (q > 0) { parts.push(`${q} ${name}${q !== 1 ? 's' : ''}`); s -= q * div; }
        }
        return parts.slice(0, 2).join(', ') || 'Less than a minute';
    }
    function showLoading(container, title) {
        container.innerHTML = `<h3 class="ext-section-title">${title}</h3><p class="ext-muted">Loading...</p>`;
    }
    function showError(container, title) {
        container.innerHTML = `<h3 class="ext-section-title">${title}</h3><p class="ext-danger">Could not load data.</p>`;
    }
    function makeTable(headers, rows) {
        if (!rows.length) return '<p class="ext-muted">No data yet.</p>';
        const ths = headers.map(h => `<th>${h}</th>`).join('');
        const trs = rows.map(r => `<tr>${r.map(c => `<td>${c ?? ''}</td>`).join('')}</tr>`).join('');
        return `<div class="ext-table-wrap"><table class="ext-table"><thead><tr>${ths}</tr></thead><tbody>${trs}</tbody></table></div>`;
    }
    const container = document.querySelector('.ext-container') || document.body;
    const dynamicContainer = document.createElement('div');
    dynamicContainer.id = 'dynamic-content';
    container.appendChild(dynamicContainer);
    const options = [
        { key: 'commands',     label: 'Commands',      endpoint: 'commands' },
        { key: 'lurkers',      label: 'Lurkers',        endpoint: 'lurkers' },
        { key: 'typos',        label: 'Typos',          endpoint: 'typos' },
        { key: 'deaths',       label: 'Deaths',         endpoint: 'deaths' },
        { key: 'hugs',         label: 'Hugs',           endpoint: 'hugs' },
        { key: 'kisses',       label: 'Kisses',         endpoint: 'kisses' },
        { key: 'highfives',    label: 'High-Fives',     endpoint: 'highfives' },
        { key: 'custom',       label: 'Custom Counts',  endpoint: 'custom-counts' },
        { key: 'userCounts',   label: 'User Counts',    endpoint: 'user-counts' },
        { key: 'rewardCounts', label: 'Rewards',        endpoint: 'reward-counts' },
        { key: 'watchTime',    label: 'Watch Time',     endpoint: 'watch-time' },
        { key: 'quotes',       label: 'Quotes',         endpoint: 'quotes' },
        { key: 'todos',        label: 'To-Do',          endpoint: 'todos' },
        { key: 'notes',        label: 'Notes',          endpoint: 'notes' }
    ];
    const btnContainer = document.createElement('div');
    btnContainer.className = 'ext-button-row';
    options.forEach(opt => {
        const btn = document.createElement('button');
        btn.className = 'ext-btn ext-btn-primary';
        btn.textContent = opt.label;
        btn.onclick = () => {
            dynamicContainer.innerHTML = '';
            showLoading(dynamicContainer, opt.label);
            fetch(apiUrl(opt.endpoint))
                .then(r => r.ok ? r.json() : Promise.reject(r.status))
                .then(data => {
                    dynamicContainer.innerHTML = '';
                    const title = document.createElement('h3');
                    title.className = 'ext-section-title';
                    title.textContent = opt.label;
                    dynamicContainer.appendChild(title);
                    let html = '';
                    switch (opt.key) {
                        case 'commands':
                            html = makeTable(['Command', 'Response'], (data.commands || []).map(r => [`!${r.command}`, r.response]));
                            break;
                        case 'lurkers':
                            html = makeTable(['User ID', 'Since'], (data.lurkers || []).map(r => [r.user_id, r.start_time]));
                            break;
                        case 'typos':
                            html = makeTable(['User', 'Typos'], (data.typos || []).map(r => [r.username, r.typo_count]));
                            break;
                        case 'deaths':
                            html = `<p>Total deaths: <span class="ext-meta">${data.total_deaths ?? 0}</span></p>`;
                            html += makeTable(['Game', 'Deaths'], (data.game_deaths || []).map(r => [r.game_name, r.death_count]));
                            break;
                        case 'hugs':
                            html = `<p>Total hugs: <span class="ext-meta">${data.total_hugs ?? 0}</span></p>`;
                            html += makeTable(['User', 'Hugs'], (data.hug_counts || []).map(r => [r.username, r.hug_count]));
                            break;
                        case 'kisses':
                            html = `<p>Total kisses: <span class="ext-meta">${data.total_kisses ?? 0}</span></p>`;
                            html += makeTable(['User', 'Kisses'], (data.kiss_counts || []).map(r => [r.username, r.kiss_count]));
                            break;
                        case 'highfives':
                            html = makeTable(['User', 'High-Fives'], (data.highfive_counts || []).map(r => [r.username, r.highfive_count]));
                            break;
                        case 'custom':
                            html = makeTable(['Command', 'Count'], (data.custom_counts || []).map(r => [r.command, r.count]));
                            break;
                        case 'userCounts':
                            html = makeTable(['Command', 'User', 'Count'], (data.user_counts || []).map(r => [r.command, r.user, r.count]));
                            break;
                        case 'rewardCounts':
                            html = makeTable(['Reward', 'User', 'Count'], (data.reward_counts || []).map(r => [r.reward_title || r.reward_id, r.user, r.count]));
                            break;
                        case 'watchTime':
                            html = makeTable(['User', 'Live', 'Offline'], (data.watch_time || []).map(r => [r.username, formatSeconds(r.total_watch_time_live), formatSeconds(r.total_watch_time_offline)]));
                            break;
                        case 'quotes':
                            html = makeTable(['#', 'Author', 'Quote'], (data.quotes || []).map(r => [r.id, r.author, r.quote]));
                            break;
                        case 'todos':
                            html = makeTable(['Task', 'Status'], (data.todos || []).map(r => [r.task, r.status]));
                            break;
                        case 'notes':
                            html = renderNotesView(data);
                            break;
                    }
                    dynamicContainer.insertAdjacentHTML('beforeend', html);
                    if (opt.key === 'notes') {
                        attachNotesFilters(dynamicContainer);
                    }
                })
                .catch(() => showError(dynamicContainer, opt.label));
        };
        btnContainer.appendChild(btn);
    });
    container.appendChild(btnContainer);
    const membersBtn = document.createElement('a');
    membersBtn.href = 'https://members.botofthespecter.com/';
    membersBtn.className = 'ext-btn ext-btn-link';
    membersBtn.textContent = 'Members Page';
    membersBtn.target = '_blank';
    membersBtn.rel = 'noopener noreferrer';
    container.appendChild(membersBtn);
});

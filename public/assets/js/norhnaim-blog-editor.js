(() => {
    'use strict';
    const form = document.querySelector('[data-blog-editor-form]');
    if (!form) return;

    const content = form.querySelector('[data-blog-content]');
    const title = form.querySelector('[data-blog-title]');
    const description = form.querySelector('[data-blog-description]');
    const category = form.querySelector('[data-blog-category]');
    const preview = form.querySelector('[data-blog-rendered-preview]');
    const frame = form.querySelector('[data-blog-editor-frame]');
    const saveState = form.querySelector('[data-blog-save-state]');
    const banner = form.querySelector('[data-blog-draft-banner]');
    const fields = [title, description, content, category].filter(Boolean);
    const storageKey = form.dataset.blogDraftKey;
    const draftMaxAge = 30 * 24 * 60 * 60 * 1000;
    let saveTimer;
    let changedSinceSave = false;
    let submitting = false;
    let activeTab = 'edit';
    let history = [content.value];
    let historyPos = 0;
    let lastRecordAt = 0;

    const getState = () => ({ title: title.value, description: description.value, content: content.value, category: category.value });
    const currentWordCount = () => (content.value.match(/[\p{L}\p{N}]+/gu) || []).length;
    const updateText = (node, value) => { if (node) node.textContent = value; };
    const setStatus = message => {
        if (saveState) saveState.textContent = message;
    };
    const categoryLabel = () => category.selectedOptions.length && category.value ? category.selectedOptions[0].textContent : 'Категория не выбрана';

    function updateSummary() {
        updateText(document.querySelector('[data-blog-title-length]'), title.value.length);
        updateText(document.querySelector('[data-blog-description-length]'), description.value.length);
        updateText(document.querySelector('[data-blog-length]'), content.value.length);
        updateText(document.querySelector('[data-blog-word-count]'), currentWordCount());
        updateText(document.querySelector('[data-blog-read-time]'), content.value.trim() ? Math.max(1, Math.ceil(currentWordCount() / 180)) : 0);
        updateText(document.querySelector('[data-blog-preview-title]'), title.value.trim() || 'Название вашей темы');
        updateText(document.querySelector('[data-blog-preview-description]'), description.value.trim() || 'Здесь появится краткое описание, которое увидят участники сообщества.');
        updateText(document.querySelector('[data-blog-preview-category]'), categoryLabel());
        if (activeTab === 'preview') renderPreview();
    }

    function saveDraft(manual = false) {
        if (!storageKey) return;
        try {
            window.localStorage.setItem(storageKey, JSON.stringify({ ...getState(), time: Date.now() }));
            changedSinceSave = false;
            const time = new Intl.DateTimeFormat('ru-RU', {hour:'2-digit', minute:'2-digit'}).format(new Date());
            setStatus(`Черновик сохранён на этом устройстве · ${time}`);
            if (manual && banner) banner.hidden = true;
        } catch (_error) {
            setStatus('Не удалось сохранить черновик в этом браузере');
        }
    }
    function scheduleSave() {
        changedSinceSave = true;
        setStatus('Есть несохранённые изменения…');
        clearTimeout(saveTimer);
        saveTimer = setTimeout(() => saveDraft(), 1100);
    }
    function loadDraft() {
        try {
            const saved = JSON.parse(window.localStorage.getItem(storageKey) || 'null');
            if (!saved || !saved.time || Date.now() - saved.time > draftMaxAge) return;
            if (['title','description','content','category'].every(k => String(saved[k] || '') === String(getState()[k] || ''))) return;
            if (banner) {
                banner.hidden = false;
                const stamp = new Intl.DateTimeFormat('ru-RU', {dateStyle:'short', timeStyle:'short'}).format(new Date(saved.time));
                updateText(banner.querySelector('[data-blog-draft-time]'), 'Сохранён ' + stamp + ' · только в этом браузере');
            }
        } catch (_error) { /* storage disabled, editor still works */ }
    }
    if (banner) {
        banner.querySelector('[data-blog-restore-draft]')?.addEventListener('click', () => {
            try {
                const saved = JSON.parse(window.localStorage.getItem(storageKey) || 'null');
                if (!saved) return;
                title.value = String(saved.title || '').slice(0, 180);
                description.value = String(saved.description || '').slice(0, 700);
                content.value = String(saved.content || '').slice(0, 25000);
                if ([...category.options].some(o => o.value === String(saved.category))) category.value = String(saved.category);
                history = [content.value]; historyPos = 0;
                content.dispatchEvent(new Event('input', {bubbles:true}));
                updateSummary();
                saveDraft();
                banner.hidden = true;
            } catch (_error) { setStatus('Не удалось восстановить черновик'); }
        });
        banner.querySelector('[data-blog-discard-draft]')?.addEventListener('click', () => {
            try { window.localStorage.removeItem(storageKey); } catch (_error) { /* ignore */ }
            banner.hidden = true;
            setStatus('Локальный черновик удалён');
        });
    }

    function recordHistory(force = false) {
        const now = Date.now();
        const value = content.value;
        if (history[historyPos] === value) return;
        if (!force && now - lastRecordAt < 500 && historyPos === history.length - 1) {
            history[historyPos] = value;
        } else {
            history = history.slice(0, historyPos + 1);
            history.push(value);
            if (history.length > 100) history.shift();
            historyPos = history.length - 1;
        }
        lastRecordAt = now;
    }
    function doUndo(direction) {
        const next = historyPos + direction;
        if (next < 0 || next >= history.length) return;
        historyPos = next;
        content.value = history[next];
        window.NHBlogInlineMedia?.refresh?.();
        content.focus();
        updateSummary(); scheduleSave();
    }
    function applyEdit(replacement, start = content.selectionStart, end = content.selectionEnd) {
        content.setRangeText(replacement, start, end, 'select');
        content.focus();
        recordHistory(true); updateSummary(); scheduleSave();
    }
    function wrap(left, right = left, placeholder = 'текст') {
        const a = content.selectionStart, b = content.selectionEnd;
        const selected = content.value.slice(a, b) || placeholder;
        content.setRangeText(left + selected + right, a, b, 'end');
        content.setSelectionRange(a + left.length, a + left.length + selected.length);
        content.focus(); recordHistory(true); updateSummary(); scheduleSave();
    }
    function transformLines(prefix, numbered = false) {
        const a = content.selectionStart, b = content.selectionEnd;
        const start = content.value.lastIndexOf('\n', Math.max(0, a - 1)) + 1;
        const lineEnd = content.value.indexOf('\n', b);
        const end = lineEnd < 0 ? content.value.length : lineEnd;
        const fragment = content.value.slice(start, end) || 'Текст';
        const replacement = fragment.split('\n').map((line, i) => (numbered ? `${i + 1}. ` : prefix) + line).join('\n');
        applyEdit(replacement, start, end);
    }
    function insertBlock(text) {
        const start = content.selectionStart;
        const head = content.value.slice(0, start);
        const tail = content.value.slice(content.selectionEnd);
        const before = head && !head.endsWith('\n\n') ? (head.endsWith('\n') ? '\n' : '\n\n') : '';
        const after = tail && !tail.startsWith('\n') ? '\n\n' : '\n';
        applyEdit(before + text + after);
    }
    const templateMap = {
        question: '## Контекст\n\nОпишите ситуацию без персональных данных пациентов.\n\n## Вопрос к коллегам\n\nЧто вы порекомендуете?\n',
        experience: '## Задача\n\nС какой проблемой столкнулись?\n\n## Что попробовали\n\nОпишите рабочий подход.\n\n## Итог и выводы\n\nКакие выводы можно сделать?\n',
        review: '## Что произошло\n\nКратко опишите новость или материал.\n\n## Основные факты\n\n- Факт 1\n- Факт 2\n\n## Что обсудим\n\nСформулируйте вопрос.\n'
    };
    document.querySelectorAll('[data-blog-template]').forEach(button => button.addEventListener('click', () => {
        const value = templateMap[button.dataset.blogTemplate];
        if (value) insertBlock(value);
    }));

    const actions = {
        bold: () => wrap('**'), italic: () => wrap('*'), strike: () => wrap('~~'), underline: () => wrap('<u>', '</u>'),
        h2: () => transformLines('## '), h3: () => transformLines('### '),
        quote: () => transformLines('> '), bullet: () => transformLines('- '),
        numbered: () => transformLines('', true), checklist: () => transformLines('- [ ] '),
        link: () => wrap('[', '](https://example.com)', 'название ссылки'),
        code: () => wrap('`', '`', 'код'),
        codeblock: () => wrap('```\n', '\n```', 'код'),
        separator: () => insertBlock('---'),
        undo: () => doUndo(-1), redo: () => doUndo(1),
        fullscreen: () => {
            const active = frame.classList.toggle('is-fullscreen');
            document.body.classList.toggle('nh-composer-is-fullscreen', active);
            form.querySelector('[data-action="fullscreen"]')?.setAttribute('aria-pressed', String(active));
            form.querySelector('[data-action="fullscreen"]')?.setAttribute('title', active ? 'Свернуть (Esc)' : 'На весь экран');
        }
    };
    form.querySelectorAll('[data-action]').forEach(button => button.addEventListener('click', () => {
        actions[button.dataset.action]?.();
    }));

    function safePreviewHref(value) {
        if (!value || /[\x00-\x20\x7f\\]/.test(value)) return null;
        if (value.startsWith('#') || /^\/(?!\/)/.test(value)) return value;
        if (!/^https?:\/\//i.test(value)) return null;
        try {
            const parsed = new URL(value);
            return parsed.hostname && ['https:', 'http:'].includes(parsed.protocol) ? parsed.href : null;
        } catch (_) { return null; }
    }
    function makeNode(tag, text) {
        const node = document.createElement(tag);
        if (text !== undefined) node.textContent = text;
        return node;
    }
    // Limited Markdown preview, not an HTML parser. Text is always a text node.
    function appendInline(parent, source, depth = 0) {
        if (depth >= 8) { parent.append(document.createTextNode(source)); return; }
        const pattern = /`([^`\n]+)`|\[([^\]\n]{1,160})\]\(([^\s<>()]{1,2048})\)|<u>([^\n]*?)<\/u>|\*\*([^*\n]+)\*\*|~~([^\n]+?)~~|(?<!\*)\*([^*\n]+)\*(?!\*)/gi;
        let cursor = 0;
        for (const match of source.matchAll(pattern)) {
            if (match.index > cursor) parent.append(document.createTextNode(source.slice(cursor, match.index)));
            let node;
            if (match[1] !== undefined) {
                node = makeNode('code', match[1]);
            } else if (match[2] !== undefined) {
                const href = safePreviewHref(match[3]);
                if (!href) {
                    parent.append(document.createTextNode(match[0]));
                } else {
                    node = makeNode('a');
                    node.setAttribute('href', href);
                    node.rel = 'nofollow noopener noreferrer';
                    node.target = '_blank';
                    appendInline(node, match[2], depth + 1);
                }
            } else {
                const tags = ['u','strong','del','em'];
                const index = [match[4],match[5],match[6],match[7]].findIndex(v => v !== undefined);
                node = makeNode(tags[index]);
                appendInline(node, match[index + 4], depth + 1);
            }
            if (node) parent.append(node);
            cursor = match.index + match[0].length;
        }
        if (cursor < source.length) parent.append(document.createTextNode(source.slice(cursor)));
    }
    function renderPreview() {
        const lines = content.value.replace(/\r\n?/g, '\n').split('\n');
        const out = document.createDocumentFragment();
        let code = false, codeLines = [], list = null;
        const closeList = () => { list = null; };
        const block = (tag, text) => {
            const node = makeNode(tag);
            appendInline(node, text);
            out.append(node);
        };
        const emitCode = () => {
            const pre = makeNode('pre');
            pre.append(makeNode('code', codeLines.join('\n')));
            out.append(pre); codeLines = [];
        };
        for (const rawLine of lines) {
            const line = rawLine.trimEnd();
            if (/^\s*```/.test(line)) {
                closeList();
                if (code) emitCode();
                code = !code; continue;
            }
            if (code) { codeLines.push(line); continue; }
            if (!line.trim()) { closeList(); continue; }
            const inlineBlock = line.match(/^\s*\[\[nh-(image|carousel):([^\]\r\n]+)\]\]\s*$/);
            if (inlineBlock) {
                closeList();
                const node = window.NHBlogInlineMedia?.previewBlock(inlineBlock[1], inlineBlock[2]);
                out.append(node instanceof HTMLElement ? node : makeNode('p', line));
                continue;
            }
            const h = line.match(/^(#{2,3})\s+(.+)$/);
            if (h) { closeList(); block('h'+h[1].length,h[2]); continue; }
            if (/^\s*---+\s*$/.test(line)) { closeList(); out.append(makeNode('hr')); continue; }
            if (/^>\s?/.test(line)) { closeList(); block('blockquote', line.replace(/^>\s?/,'')); continue; }
            let item = line.match(/^\s*[-*]\s+(.*)$/), ordered = false;
            if (!item) { item = line.match(/^\s*\d+[.)]\s+(.*)$/); ordered = Boolean(item); }
            if (item) {
                const desired = ordered ? 'ol' : 'ul';
                if (!list || list.localName !== desired) { list = makeNode(desired); out.append(list); }
                const li = makeNode('li');
                const check = item[1].match(/^\[([ xX])\]\s*(.*)$/);
                if (check) li.append(document.createTextNode(check[1] !== ' ' ? '☑ ' : '☐ '));
                appendInline(li, check ? check[2] : item[1]);
                list.append(li); continue;
            }
            closeList(); block('p', line);
        }
        if (code) emitCode();
        if (!out.childNodes.length) {
            const empty = makeNode('p','Напишите текст — и здесь появится предпросмотр.');
            empty.className = 'nh-composer-preview__empty'; out.append(empty);
        }
        preview.replaceChildren(out);
    }
    function selectView(view) {
        activeTab = view === 'preview' ? 'preview' : 'edit';
        const isPreview = activeTab === 'preview';
        content.hidden = isPreview;
        preview.hidden = !isPreview;
        if (isPreview) renderPreview();
        form.querySelectorAll('[data-view]').forEach(button => {
            const active = button.dataset.view === activeTab;
            button.classList.toggle('is-active', active);
            button.setAttribute('aria-selected', String(active));
        });
    }
    form.querySelectorAll('[data-view]').forEach(button => button.addEventListener('click', () => selectView(button.dataset.view)));
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && frame.classList.contains('is-fullscreen')) {
            actions.fullscreen(); return;
        }
        if (document.activeElement !== content) return;
        if ((event.ctrlKey || event.metaKey) && !event.altKey) {
            const key = event.key.toLowerCase();
            if (key === 'b' || key === 'i') { event.preventDefault(); actions[key === 'b' ? 'bold' : 'italic'](); }
            if (key === 'z') { event.preventDefault(); doUndo(event.shiftKey ? 1 : -1); }
            if (key === 'y') { event.preventDefault(); doUndo(1); }
        }
        if (event.key === 'Tab' && !event.shiftKey && !(event.ctrlKey || event.metaKey)) {
            // Normal Tab navigation is more accessible than inserting spaces.
        }
    });
    form.querySelector('[data-blog-save-draft]')?.addEventListener('click', () => { clearTimeout(saveTimer); saveDraft(true); });
    fields.forEach(field => {
        field.addEventListener(field === category ? 'change' : 'input', () => {
            if (field === content) recordHistory();
            updateSummary(); scheduleSave();
        });
    });
    content.addEventListener('invalid', () => selectView('edit'), true);
    form.addEventListener('submit', event => {
        if (!form.checkValidity()) {
            if (!content.checkValidity()) selectView('edit');
            form.reportValidity(); event.preventDefault(); return;
        }
        submitting = true;
        clearTimeout(saveTimer);
        saveDraft(); // Preserve a local copy if server validation fails.
    });
    window.addEventListener('beforeunload', event => {
        if (!submitting && changedSinceSave) { event.preventDefault(); event.returnValue = ''; }
    });
    form.querySelector('[data-blog-cancel]')?.addEventListener('click', event => {
        if (changedSinceSave && !window.confirm('Есть несохранённые изменения. Выйти?')) event.preventDefault();
    });
    updateSummary(); loadDraft();
})();

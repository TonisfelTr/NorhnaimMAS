(() => {
  'use strict';
  const imagePrepareUrl = new URL('nh-blog-image-prepare.js?v=1', document.currentScript.src).href;
  const imagePrepare = () => import(imagePrepareUrl);
  const form = document.querySelector('[data-blog-editor-form]');
  if (!form) return;
  const editor = form.querySelector('[data-blog-content]');
  const picker = form.querySelector('[data-blog-inline-picker]');
  const uploaded = form.querySelector('[data-blog-inline-file-inputs]');
  const tray = form.querySelector('[data-blog-inline-tray]');
  const notice = form.querySelector('[data-blog-inline-message]');
  const saved = document.querySelector('[data-blog-inline-existing]');
  if (!editor || !picker || !uploaded || !tray) return;
  let mediaIndex = [];
  try { mediaIndex = JSON.parse(saved?.textContent || '[]'); } catch (_) { mediaIndex = []; }
  const safeStoredImageUrl = value => {
    if (typeof value !== 'string' || /[\x00-\x20\x7f\\]/.test(value)) return null;
    if (!/^https?:\/\//i.test(value) && !/^\/(?!\/)/.test(value)) return null;
    try {
      const url = new URL(value, location.href);
      return ['https:', 'http:'].includes(url.protocol) && url.hostname ? url.href : null;
    } catch (_) { return null; }
  };
  const media = new Map();
  if (Array.isArray(mediaIndex)) for (const item of mediaIndex) {
    if (!item || !/^[1-9][0-9]{0,17}$/.test(String(item.id))) continue;
    const url = safeStoredImageUrl(item.url);
    if (url) media.set(String(item.id), {url, name: String(item.name || 'Фото к публикации'), permanent: true});
  }
  let preparing = false;
  let replacementKey = null;
  const newKeyRx = /^new-[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
  let mode = 'image';
  let selection = {start: 0, end: 0};
  // Recognize complete markers even if pasted next to text. The server still
  // accepts complete markers regardless of line boundaries and validates every ID and upload.
  const markerRx = /\[\[nh-(image|carousel):([^\]\r\n]{1,420})\]\]/g;
  const validKeyRx = /^(?:[1-9][0-9]{0,17}|new-[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$/;

  function validMarker(type, raw) {
    const keys = raw.split(',').map(key => key.trim());
    return (type === 'image' ? keys.length === 1 : keys.length >= 2 && keys.length <= 10)
      && keys.every(key => validKeyRx.test(key)) && new Set(keys).size === keys.length;
  }
  function normalizeMarkers(value) {
    const text = value.replace(/\r\n?/g, '\n');
    return text.replace(markerRx, (whole, type, raw, offset) => {
      if (!validMarker(type, raw)) return whole;
      const end = offset + whole.length;
      const head = offset > 0 && text[offset - 1] !== '\n' ? '\n\n' : '';
      const tail = end < text.length && text[end] !== '\n' ? '\n\n' : '';
      return head + whole + tail;
    });
  }
  function normalizeEditor() {
    const normalized = normalizeMarkers(editor.value);
    if (normalized !== editor.value) {
      editor.value = normalized;
      markSelection();
      editor.dispatchEvent(new Event('input', {bubbles:true}));
    }
  }

  function announce(message, error = false) {
    if (!notice) return;
    notice.textContent = message;
    notice.classList.toggle('is-error', error);
  }
  function blocks() {
    return [...editor.value.matchAll(markerRx)].map(match => ({type: match[1], keys: match[2].split(',').map(s => s.trim())}));
  }
  function usedKeys() {
    return new Set(blocks().flatMap(block => block.keys));
  }
  function updateTray() {
    const used = usedKeys();
    const keys = [...used].filter(key => media.has(key));
    tray.replaceChildren();
    for (const key of keys) {
      const entry = media.get(key);
      const row = document.createElement('div');
      row.className = 'nh-inline-media-item';
      const thumb = document.createElement('img');
      thumb.src = entry.url;
      thumb.alt = '';
      const text = document.createElement('span');
      text.textContent = entry.name || 'Фото к публикации';
      const remove = document.createElement('button');
      remove.type = 'button';
      remove.textContent = 'Убрать';
      remove.title = 'Удалить эту фотографию из текста';
      remove.addEventListener('click', () => removeMedia(key));
      row.append(thumb, text, remove);
      tray.append(row);
    }
    const missing = [...used].filter(key => !media.has(key));
    for (const key of missing) {
      const row = document.createElement('div');
      row.className = 'nh-inline-media-item';
      const label = document.createElement('span');
      label.textContent = 'Файл не прикреплён';
      row.append(label);
      if (newKeyRx.test(key)) {
        const attach = document.createElement('button');
        attach.type = 'button';
        attach.textContent = 'Прикрепить заново';
        attach.title = 'Выбрать файл для этой позиции, не меняя текст';
        attach.disabled = preparing;
        attach.addEventListener('click', () => {
          if (preparing) return;
          replacementKey = key;
          mode = 'image';
          picker.multiple = false;
          picker.value = '';
          picker.click();
        });
        row.append(attach);
      }
      const remove = document.createElement('button');
      remove.type = 'button';
      remove.textContent = 'Убрать';
      remove.disabled = preparing;
      remove.addEventListener('click', () => removeMedia(key));
      row.append(remove);
      tray.append(row);
    }
    if (preparing) {
      announce('Подготавливаем изображения…');
    } else if (missing.length) {
      announce('Некоторые файлы не сохранились после обновления страницы. Прикрепите их заново в нужных позициях или удалите маркеры.', true);
    } else if (keys.length) {
      announce(`В тексте ${keys.length} изображений. Перемещайте маркеры между абзацами, чтобы изменить их положение.`);
    } else {
      announce('Поставьте курсор в нужное место статьи и выберите «Фото» или «Карусель».');
    }
  }
  function removeMedia(key) {
    normalizeEditor();
    editor.value = editor.value.replace(markerRx, (whole, type, raw) => {
      const keys = raw.split(',').map(v => v.trim()).filter(v => v !== key);
      if (keys.length === raw.split(',').length) return whole;
      if (!keys.length) return '';
      return keys.length === 1 ? `[[nh-image:${keys[0]}]]` : `[[nh-carousel:${keys.join(',')}]]`;
    });
    const entry = media.get(key);
    if (entry && !entry.permanent) {
      entry.node?.remove();
      URL.revokeObjectURL(entry.url);
      media.delete(key);
    }
    editor.dispatchEvent(new Event('input', {bubbles:true}));
    updateTray();
  }
  function markSelection() {
    selection = {start: editor.selectionStart, end: editor.selectionEnd};
  }
  ['keyup', 'mouseup', 'click', 'select'].forEach(event => editor.addEventListener(event, markSelection));

  function insertBlock(text) {
    const a = Math.min(selection.start, editor.value.length);
    const b = Math.min(selection.end, editor.value.length);
    const before = editor.value.slice(0, a);
    const after = editor.value.slice(b);
    const head = before && !before.endsWith('\n\n') ? (before.endsWith('\n') ? '\n' : '\n\n') : '';
    const tail = after && !after.startsWith('\n') ? '\n\n' : '\n';
    editor.setRangeText(head+text+tail, a, b, 'end');
    markSelection();
    editor.dispatchEvent(new Event('input', {bubbles:true}));
    editor.focus();
  }
  const mediaButtons = [...form.querySelectorAll('[data-blog-inline-insert]')];
  mediaButtons.forEach(button => button.addEventListener('click', () => {
    if (preparing) return;
    replacementKey = null;
    markSelection();
    mode = button.dataset.blogInlineInsert;
    picker.multiple = mode === 'carousel';
    picker.value = '';
    picker.click();
  }));
  picker.addEventListener('change', async () => {
    const files = [...picker.files];
    picker.value = '';
    if (!files.length || preparing) return;
    const target = replacementKey;
    replacementKey = null;
    const selectedMode = mode;
    const savedSelection = {...selection};
    const originalText = editor.value;
    if (selectedMode === 'image' && files.length !== 1) return announce('Выберите одну фотографию.', true);
    if (selectedMode === 'carousel' && (files.length < 2 || files.length > 10)) return announce('Выберите от 2 до 10 изображений для карусели.', true);
    if (!target && usedKeys().size + files.length > 20) return announce('В статье не может быть больше 20 разных изображений.', true);
    if (!window.DataTransfer || (!target && !window.crypto?.randomUUID)) return announce('Браузер не поддерживает прикрепление файлов этим способом.', true);
    preparing = true;
    mediaButtons.forEach(button => button.disabled = true);
    updateTray();
    let resultMessage = '';
    let failed = false;
    const staged = [];
    try {
      const {prepareImage, preparedLabel} = await imagePrepare();
      const readyFiles = [];
      // Sequential decoding: do not hold several huge bitmaps in memory.
      for (const file of files) readyFiles.push(await prepareImage(file));
      if (target ? !usedKeys().has(target) || media.has(target) : editor.value !== originalText) {
        throw new Error('Текст изменился во время подготовки. Выберите нужное место и прикрепите фото ещё раз.');
      }
      for (const result of readyFiles) {
        const file = result.file;
        const uuid = target ? target.slice(4) : window.crypto.randomUUID();
        const key = 'new-'+uuid;
        const input = document.createElement('input');
        input.type = 'file';
        input.name = `inline_media[${uuid}]`;
        input.hidden = true;
        const dt = new DataTransfer();
        dt.items.add(file);
        input.files = dt.files;
        staged.push({key, input, entry: {url: URL.createObjectURL(file), name: file.name, permanent: false, node: input}});
      }
      staged.forEach(item => { uploaded.append(item.input); media.set(item.key, item.entry); });
      if (!target) {
        selection = savedSelection;
        const keys = staged.map(item => item.key);
        insertBlock(selectedMode === 'image' ? `[[nh-image:${keys[0]}]]` : `[[nh-carousel:${keys.join(',')}]]`);
      }
      const resized = readyFiles.filter(item => item.changed);
      resultMessage = resized.length === 1 ? 'Фото уменьшено автоматически: '+preparedLabel(resized[0])+'.' : resized.length ? `Автоматически уменьшено изображений: ${resized.length}.` : (target ? 'Фото прикреплено заново. Его позиция в тексте сохранена.' : 'Изображения готовы к публикации.');
    } catch (error) {
      for (const item of staged) {
        item.input.remove();
        URL.revokeObjectURL(item.entry.url);
        media.delete(item.key);
      }
      failed = true;
      resultMessage = error instanceof Error ? error.message : 'Не удалось подготовить фотографию.';
    } finally {
      preparing = false;
      mediaButtons.forEach(button => button.disabled = false);
      updateTray();
      if (failed || [...usedKeys()].every(key => media.has(key))) announce(resultMessage, failed);
    }
  });

  function previewBlock(type, raw) {
    const keys = String(raw).split(',').map(v => v.trim());
    const images = validMarker(type, String(raw)) ? keys.map(key => media.get(key)).filter(Boolean) : [];
    const node = (tag, cls, text) => {
      const element = document.createElement(tag);
      if (cls) element.className = cls;
      if (text !== undefined) element.textContent = text;
      return element;
    };
    const photo = (entry, alt) => {
      const img = node('img'); img.src = entry.url; img.alt = alt;
      return img;
    };
    if (!images.length || images.length !== keys.length) return node('div', 'nh-inline-preview-warning', 'Файл изображения нужно выбрать заново.');
    if (type === 'image') {
      const figure = node('figure', 'nh-inline-preview-image');
      figure.append(photo(images[0], 'Иллюстрация к статье'), node('figcaption', '', 'Фото внутри статьи'));
      return figure;
    }
    const gallery = node('section', 'nh-inline-preview-carousel');
    gallery.setAttribute('aria-label', 'Предпросмотр карусели');
    const slides = node('div', 'nh-inline-preview-images');
    images.forEach((img, i) => slides.append(photo(img, `Слайд ${i+1}`)));
    gallery.append(slides, node('small', '', `Карусель: ${images.length} изображений. После публикации появятся стрелки и миниатюры.`));
    return gallery;
  }
  window.NHBlogInlineMedia = {previewBlock, refresh: updateTray};
  editor.addEventListener('input', event => {
    // Normalize pasted/restored content, not every keystroke.
    if (event.inputType === 'insertFromPaste' || event.inputType === 'insertFromDrop') normalizeEditor();
    updateTray();
  }, {passive:true});
  form.addEventListener('submit', event => {
    if (preparing) {
      event.preventDefault();
      event.stopImmediatePropagation();
      announce('Дождитесь окончания подготовки изображений.', true);
      return;
    }
    normalizeEditor();
    const malformed = [...editor.value.matchAll(markerRx)].some(m => !validMarker(m[1], m[2]))
      || /\[\[nh-(?:image|carousel):/i.test(editor.value.replace(markerRx, ''));
    if (malformed || editor.value.length > 25000 || blocks().length > 40 || usedKeys().size > 20) {
      event.preventDefault();
      event.stopImmediatePropagation();
      announce(malformed ? 'Некорректная вставка фотографии или карусели. Исправьте или удалите повреждённый маркер.' : 'Превышен лимит текста или встроенных изображений.', true);
      editor.focus();
      return;
    }
    const used = usedKeys();
    for (const key of used) {
      if (!media.has(key)) {
        event.preventDefault();
        event.stopImmediatePropagation();
        announce('Не все изображения прикреплены. Вставьте их заново или уберите маркеры.', true);
        editor.focus();
        return;
      }
    }
    for (const [key, entry] of media) {
      if (!entry.permanent && !used.has(key)) {
        entry.node?.remove();
        URL.revokeObjectURL(entry.url);
        media.delete(key);
      }
    }
  }, true);
  // Laravel returns JSON validation errors for Accept: application/json.
  // Keep the live form (including all selected File objects) until publication succeeds.
  let sending = false;
  let navigating = false;
  const showSubmitError = (messages, heading = 'Проверьте поля публикации') => {
    let alert = form.previousElementSibling;
    if (!alert?.classList.contains('nh-composer-alert')) {
      alert = document.createElement('div');
      alert.className = 'nh-composer-alert';
      form.before(alert);
    }
    alert.setAttribute('role', 'alert');
    const body = document.createElement('div');
    const title = document.createElement('strong');
    title.textContent = heading;
    const list = document.createElement('ul');
    for (const message of messages.slice(0, 20)) {
      const li = document.createElement('li');
      li.textContent = String(message).slice(0, 500);
      list.append(li);
    }
    body.append(title, list);
    alert.replaceChildren(body);
    alert.hidden = false;
    alert.scrollIntoView({block:'center', behavior:'auto'});
  };
  form.addEventListener('submit', async event => {
    // Existing capture-phase checks for preparation and marker ownership run first.
    if (event.defaultPrevented) return;
    if (sending) { event.preventDefault(); return; }
    const action = new URL(form.action, location.href);
    if (action.origin !== location.origin || form.method.toLowerCase() !== 'post' || !window.fetch) return;
    event.preventDefault();
    const data = new FormData(form);
    // Laravel's CSRF token and _method (for PUT) remain in the native multipart body.
    const base = action.pathname.replace(/\/$/, '').replace(/\/\d+$/, '');
    const oldInert = form.inert;
    const button = event.submitter || form.querySelector('[type="submit"]');
    const buttonWasDisabled = button?.disabled;
    sending = true;
    form.inert = true;
    form.setAttribute('aria-busy', 'true');
    if (button) button.disabled = true;
    announce('Публикация отправляется. Не закрывайте страницу.');
    try {
      const response = await fetch(action.href, {
        method:'POST', body:data, credentials:'same-origin',
        headers:{'Accept':'application/json'}, redirect:'follow', cache:'no-store'
      });
      if (response.status === 422) {
        const body = await response.json();
        const messages = Object.values(body.errors || {}).flat().filter(message => typeof message === 'string');
        showSubmitError(messages.length ? messages : ['Проверьте заполнение полей.']);
        announce('Публикация не сохранена. Исправьте ошибки; прикреплённые фотографии остались в форме.', true);
        return;
      }
      // Both existing controllers redirect to the published topic. Do not follow
      // a login redirect, an external URL or a redirect back to the editor as success.
      const destination = new URL(response.url, location.href);
      const suffix = destination.pathname.slice(base.length + 1).replace(/\/$/, '');
      if (response.ok && response.redirected && destination.origin === location.origin &&
          destination.pathname.startsWith(base + '/') && /^[1-9]\d*$/.test(suffix)) {
        navigating = true;
        location.assign(destination.href);
        return;
      }
      const message = response.status === 419 || response.status === 401 || response.status === 403
        ? 'Сессия истекла или доступ ограничен. Сохраните черновик, проверьте вход в другой вкладке.'
        : response.status === 413 ? 'Суммарный размер файлов превышает лимит сервера. Уменьшите изображения.'
        : 'Не удалось подтвердить сохранение. Проверьте блог в другой вкладке, прежде чем отправлять повторно.';
      showSubmitError([message], 'Публикация не подтверждена');
      announce('Фотографии остались в форме.', true);
    } catch (_) {
      showSubmitError(['Связь с сервером прервалась. Проверьте, не появилась ли тема в блоге, прежде чем отправлять повторно.'], 'Публикация не подтверждена');
      announce('Фотографии остались в форме.', true);
    } finally {
      if (!navigating) {
        sending = false;
        form.inert = oldInert;
        form.removeAttribute('aria-busy');
        if (button) button.disabled = buttonWasDisabled;
      }
    }
  });
  window.addEventListener('beforeunload', event => {
    if (navigating) return;
    if (sending || [...form.querySelectorAll('input[type="file"]')].some(input => input.files?.length)) {
      event.preventDefault();
      event.returnValue = '';
    }
  });

  window.addEventListener('pagehide', () => {
    for (const entry of media.values()) if (!entry.permanent) URL.revokeObjectURL(entry.url);
  }, {once:true});
  normalizeEditor();
  updateTray();
})();

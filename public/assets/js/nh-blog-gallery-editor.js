(() => {
  'use strict';
  const imagePrepareUrl = new URL('nh-blog-image-prepare.js?v=1', document.currentScript.src).href;
  const imagePrepare = () => import(imagePrepareUrl);
  function boot() {
    const root = document.querySelector('[data-blog-gallery-field]');
    if (!root) return;
    const input = root.querySelector('[data-blog-gallery-input]');
    const list = root.querySelector('[data-blog-gallery-items]');
    const drop = root.querySelector('[data-blog-gallery-drop]');
    const removed = root.querySelector('[data-blog-gallery-remove-inputs]');
    const order = root.querySelector('[data-blog-gallery-sort]');
    const message = root.querySelector('[data-blog-gallery-message]');
    if (!input || !list || !drop || !removed || !order || !message) return;
    const files = new Map();
    const MAX_COUNT = 10;
    let preparing = false;
    const form = root.closest('form');
    form?.addEventListener('submit', event => {
      if (!preparing) return;
      event.preventDefault();
      event.stopImmediatePropagation();
      notice('Дождитесь окончания подготовки слайдов.', true);
    }, true);
    let nextKey = 1;
    const items = () => [...list.querySelectorAll('[data-blog-gallery-item]')];
    function notice(text, error = false) {
      message.textContent = text;
      message.classList.toggle('is-error', error);
    }
    function sync() {
      const dt = new DataTransfer();
      const orderTokens = [];
      let newIndex = 0;
      items().forEach(node => {
        const existing = node.dataset.existingId;
        if (existing) { orderTokens.push('e' + existing); return; }
        const file = files.get(node.dataset.newKey);
        if (!file) return;
        dt.items.add(file);
        orderTokens.push('n' + newIndex++);
      });
      input.files = dt.files;
      order.value = orderTokens.join(',');
      root.querySelectorAll('[data-gallery-up]').forEach(button => button.disabled = !button.closest('[data-blog-gallery-item]')?.previousElementSibling);
      root.querySelectorAll('[data-gallery-down]').forEach(button => button.disabled = !button.closest('[data-blog-gallery-item]')?.nextElementSibling);
    }
    function template(url, key, fileName) {
      const figure = document.createElement('figure');
      figure.className = 'nh-composer-gallery__item';
      figure.dataset.blogGalleryItem = '';
      figure.dataset.newKey = key;
      const img = document.createElement('img');
      img.src = url;
      img.alt = 'Новый слайд: ' + fileName;
      const actions = document.createElement('figcaption');
      actions.className = 'nh-composer-gallery__actions';
      for (const [attr, label, icon] of [
        ['data-gallery-up', 'Переместить выше', 'bi-arrow-left'],
        ['data-gallery-down', 'Переместить ниже', 'bi-arrow-right'],
        ['data-gallery-remove', 'Удалить слайд', 'bi-trash3']
      ]) {
        const button = document.createElement('button');
        button.type = 'button';
        button.setAttribute(attr, '');
        button.setAttribute('aria-label', label);
        button.title = label;
        const glyph = document.createElement('i');
        glyph.className = 'bi ' + icon;
        glyph.setAttribute('aria-hidden', 'true');
        button.append(glyph);
        actions.append(button);
      }
      figure.append(img, actions);
      return figure;
    }
    async function add(incoming) {
      const candidates = [...incoming];
      if (!candidates.length || preparing) return;
      if (items().length + candidates.length > MAX_COUNT) {
        notice('Максимум 10 изображений в карусели. Удалите лишние слайды.', true);
        sync();
        return;
      }
      preparing = true;
      input.disabled = true;
      notice('Подготавливаем слайды…');
      try {
        const {prepareImage} = await imagePrepare();
        const ready = [];
        for (const file of candidates) ready.push(await prepareImage(file));
        ready.forEach(result => {
          const file = result.file;
          const key = String(nextKey++);
          files.set(key, file);
          const url = URL.createObjectURL(file);
          const item = template(url, key, file.name);
          item.dataset.objectUrl = url;
          list.append(item);
        });
        const resized = ready.filter(item => item.changed).length;
        notice('Слайдов в карусели: ' + items().length + '. ' + (resized ? `Уменьшено автоматически: ${resized}.` : 'Изображения готовы к сохранению.'));
      } catch (error) {
        notice(error instanceof Error ? error.message : 'Не удалось подготовить слайды.', true);
      } finally {
        preparing = false;
        input.disabled = false;
        sync();
      }
    }
    input.addEventListener('change', () => {
      // Cache selected files before rebuilding FileList; browsers replace it on each selection.
      const selected = [...input.files];
      add(selected);
    });
    list.addEventListener('click', event => {
      if (preparing) return;
      const button = event.target.closest('button');
      if (!button) return;
      const item = button.closest('[data-blog-gallery-item]');
      if (!item) return;
      if (button.hasAttribute('data-gallery-remove')) {
        if (item.dataset.existingId) {
          const hidden = document.createElement('input');
          hidden.type = 'hidden';
          hidden.name = 'remove_gallery[]';
          hidden.value = item.dataset.existingId;
          removed.append(hidden);
        }
        if (item.dataset.newKey) files.delete(item.dataset.newKey);
        if (item.dataset.objectUrl) URL.revokeObjectURL(item.dataset.objectUrl);
        item.remove();
      } else if (button.hasAttribute('data-gallery-up') && item.previousElementSibling) {
        list.insertBefore(item, item.previousElementSibling);
      } else if (button.hasAttribute('data-gallery-down') && item.nextElementSibling) {
        list.insertBefore(item.nextElementSibling, item);
      }
      sync();
      notice('Слайдов в карусели: ' + items().length + '. Изменения применятся при сохранении публикации.');
    });
    ['dragenter', 'dragover'].forEach(name => drop.addEventListener(name, event => {
      if (![...(event.dataTransfer?.types || [])].includes('Files')) return;
      event.preventDefault();
      drop.classList.add('is-dragging');
    }));
    drop.addEventListener('dragleave', () => drop.classList.remove('is-dragging'));
    drop.addEventListener('drop', event => {
      if (!event.dataTransfer?.files?.length) return;
      event.preventDefault();
      drop.classList.remove('is-dragging');
      add(event.dataTransfer.files);
    });
    window.addEventListener('pagehide', () => {
      items().forEach(item => { if (item.dataset.objectUrl) URL.revokeObjectURL(item.dataset.objectUrl); });
    }, { once: true });
    sync();
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
  else boot();
})();

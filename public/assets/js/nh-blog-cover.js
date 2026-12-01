(() => {
    'use strict';
  const imagePrepareUrl = new URL('nh-blog-image-prepare.js?v=1', document.currentScript.src).href;
  const imagePrepare = () => import(imagePrepareUrl);
    const init = () => {
        const root = document.querySelector('[data-blog-cover-field]');
        if (!root) return;
        const input = root.querySelector('[data-blog-cover-input]');
        const drop = root.querySelector('[data-blog-cover-drop]');
        const preview = root.querySelector('[data-blog-cover-preview]');
        const image = root.querySelector('[data-blog-cover-image]');
        const clear = root.querySelector('[data-blog-cover-clear]');
        const removeField = root.querySelector('[data-blog-cover-remove]');
        const message = root.querySelector('[data-blog-cover-message]');
        if (!input || !drop || !preview || !image || !clear || !removeField || !message) return;
        const initialUrl = image.getAttribute('src') || '';
        let objectUrl = null;
        let preparing = false;
        let currentFile = null;
        const form = root.closest('form');
        form?.addEventListener('submit', event => {
            if (!preparing) return;
            event.preventDefault();
            event.stopImmediatePropagation();
            message.textContent = 'Дождитесь окончания подготовки обложки.';
            message.classList.add('is-error');
        }, true);

        function revoke() {
            if (objectUrl) URL.revokeObjectURL(objectUrl);
            objectUrl = null;
        }
        function show(url) {
            image.src = url;
            preview.hidden = false;
            drop.classList.add('is-selected');
        }
        function hide() {
            image.removeAttribute('src');
            preview.hidden = true;
            drop.classList.remove('is-selected');
        }
        async function choose(file) {
            if (!file || preparing) return;
            const previousFile = currentFile;
            preparing = true;
            input.disabled = true;
            clear.disabled = true;
            message.textContent = 'Подготавливаем обложку…';
            message.classList.remove('is-error');
            try {
                const {prepareImage, preparedLabel} = await imagePrepare();
                const result = await prepareImage(file);
                const transfer = new DataTransfer();
                transfer.items.add(result.file);
                input.files = transfer.files;
                currentFile = result.file;
                revoke();
                objectUrl = URL.createObjectURL(currentFile);
                show(objectUrl);
                removeField.value = '0';
                message.textContent = (result.changed ? 'Уменьшено автоматически · ' : '') + preparedLabel(result);
                message.classList.remove('is-error');
            } catch (error) {
                input.value = '';
                if (previousFile) {
                    const transfer = new DataTransfer();
                    transfer.items.add(previousFile);
                    input.files = transfer.files;
                }
                message.textContent = error instanceof Error ? error.message : 'Не удалось подготовить обложку.';
                message.classList.add('is-error');
            } finally {
                preparing = false;
                input.disabled = false;
                clear.disabled = false;
            }
        }
        input.addEventListener('change', () => {
            if (input.files && input.files[0]) choose(input.files[0]);
        });
        clear.addEventListener('click', () => {
            if (preparing) return;
            currentFile = null;
            revoke();
            input.value = '';
            removeField.value = initialUrl ? '1' : '0';
            hide();
            message.textContent = initialUrl ? 'Обложка будет удалена после сохранения темы.' : 'Обложка не выбрана.';
            message.classList.remove('is-error');
        });
        ['dragenter', 'dragover'].forEach(eventName => drop.addEventListener(eventName, event => {
            if (!(Array.from(event.dataTransfer?.types || []).includes('Files'))) return;
            event.preventDefault();
            drop.classList.add('is-dragging');
        }));
        ['dragleave','drop'].forEach(eventName => drop.addEventListener(eventName, () => drop.classList.remove('is-dragging')));
        drop.addEventListener('drop', event => {
            const files = event.dataTransfer?.files;
            if (!files || !files.length) return;
            event.preventDefault();
            if (preparing) return;
            choose(files[0]);
        });
        window.addEventListener('pagehide', revoke, { once: true });
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})();

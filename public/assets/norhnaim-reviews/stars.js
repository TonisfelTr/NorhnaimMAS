(() => {
    'use strict';

    const pickerSelector = '[data-review-picker]';
    const starSelector = '[data-review-star]';
    const radioSelector = 'input[type="radio"][name="mark"]';

    function paint(picker, preview) {
        const checked = picker.querySelector(radioSelector + ':checked');
        const selected = checked ? Number(checked.value) : 0;
        const fill = preview || selected;

        for (const star of picker.querySelectorAll(starSelector)) {
            const radio = star.querySelector(radioSelector);
            star.classList.toggle('is-filled', !!radio && Number(radio.value) <= fill);
        }

        const output = picker.querySelector('[data-review-value]');
        const value = selected ? selected + ' из 5' : 'Выберите оценку';
        if (output && output.textContent.trim() !== value) {
            output.textContent = value;
        }
    }

    function bind(picker) {
        paint(picker);
        if (picker.dataset.reviewPickerReady) return;
        picker.dataset.reviewPickerReady = 'true';
        picker.addEventListener('change', () => paint(picker));
        picker.addEventListener('keydown', () => paint(picker));
        picker.addEventListener('pointerover', event => {
            if (event.pointerType !== 'mouse') return;
            const star = event.target.closest(starSelector);
            const radio = star && star.querySelector(radioSelector);
            paint(picker, radio ? Number(radio.value) : 0);
        });
        picker.addEventListener('pointerleave', () => paint(picker));
        if (picker.form) {
            picker.form.addEventListener('reset', () => {
                // The browser restores the original radio after it dispatches reset.
                requestAnimationFrame(() => paint(picker));
            });
        }
    }

    function start() {
        for (const picker of document.querySelectorAll(pickerSelector)) bind(picker);
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
    else start();
    window.addEventListener('pageshow', start);
})();

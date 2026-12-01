(() => {
    'use strict';
    const pending = document.querySelector('[data-wallet-status-url]');
    if (pending) {
        const url = new URL(pending.dataset.walletStatusUrl, window.location.href);
        let attempts = 0;
        async function poll() {
            if (url.origin !== window.location.origin || attempts++ >= 24) return;
            try {
                const response = await fetch(url.href, {credentials: 'same-origin', cache: 'no-store', headers: {'Accept': 'application/json'}});
                if (response.status === 401 || response.status === 403 || response.status === 404) return;
                if (response.ok && (await response.json()).final === true) { window.location.reload(); return; }
            } catch (_) { /* Retry without creating or changing any payments. */ }
            window.setTimeout(poll, 5000);
        }
        window.setTimeout(poll, 3500);
    }
    const form = document.querySelector('[data-wallet-topup]');
    if (!form) return;
    const input = form.querySelector('input[name="amount"]');
    const presets = [...form.querySelectorAll('[data-wallet-amount]')];
    const submit = form.querySelector('button[type="submit"]');
    if (!input || !submit || input.disabled) return;
    function update() {
        for (const button of presets) {
            const selected = input.value === button.dataset.walletAmount;
            button.classList.toggle('is-current', selected);
            button.setAttribute('aria-pressed', String(selected));
        }
    }
    for (const button of presets) button.addEventListener('click', () => {
        input.value = button.dataset.walletAmount;
        input.setCustomValidity('');
        update(); input.focus();
    });
    input.addEventListener('input', update);
    update();
    form.addEventListener('submit', event => {
        if (!/^[0-9]{1,6}(?:[.,][0-9]{1,2})?$/.test(input.value.trim())) {
            event.preventDefault(); input.setCustomValidity('Введите сумму цифрами, например 1000 или 1000,50.'); input.reportValidity(); return;
        }
        const amount = Number(input.value.replace(',', '.'));
        if (amount < 100 || amount > 100000) {
            event.preventDefault(); input.setCustomValidity('Введите сумму от 100 до 100 000 ₽.'); input.reportValidity(); return;
        }
        submit.disabled = true;
        submit.textContent = 'Создаём платёж…';
    });
    input.addEventListener('input', () => input.setCustomValidity(''));
    window.addEventListener('pageshow', event => {
        if (event.persisted) { submit.disabled = false; submit.textContent = 'Перейти к оплате'; }
    });
})();

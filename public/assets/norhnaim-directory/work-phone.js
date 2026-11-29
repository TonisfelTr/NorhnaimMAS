(() => {
    'use strict';

    const areaCodes = JSON.parse(document.currentScript.dataset.areaCodes);
    const extensionAtEnd = /(?:;ext=|(?:доб(?:авочный)?\.?|доп\.?|вн\.?|ext(?:ension)?\.?|[xх#])\s*[:.]?\s*)([0-9]{1,10})\s*$/iu;
    const phoneCharacters = /^\+?[0-9\s().\p{Pd}]+$/u;

    function displayNumber(value, partial = false) {
        const text = value.trim();
        const extension = text.match(extensionAtEnd);
        const main = extension ? text.slice(0, extension.index).trimEnd() : text;
        if (!phoneCharacters.test(main)) return value;

        const digits = main.replace(/\D/g, '');
        if (digits.length < 3 || digits.length > 15) return value;
        const national = (!main.startsWith('+') && digits.length === 10) ||
            (digits.length === 11 && (digits[0] === '7' || (!main.startsWith('+') && digits[0] === '8')));
        const typingNational = partial && !extension && main.startsWith('+7') && digits.length < 11;
        let result = main;

        if (national || typingNational) {
            const hasCountry = digits.length === 11 || typingNational;
            const local = hasCountry ? digits.slice(1) : digits;
            const written = hasCountry ? main.replace(/^\+?[78][\s.\p{Pd}]*/u, '') : main;
            const explicit = written.match(/^(?:\(\s*([0-9]{3,5})\s*\)|([0-9]{3,5})[\s.\p{Pd}]+)/u);
            const code = local.startsWith('9') ? local.slice(0, 3)
                : (explicit?.[1] || explicit?.[2] || (national && areaCodes.find(prefix => local.startsWith(prefix))));

            // Let an explicitly typed geographic code finish before supplying punctuation.
            if (code && code.length >= 3 && local.length > code.length) {
                const subscriber = local.slice(code.length);
                const firstLength = 6 - code.length;
                const groups = [subscriber.slice(0, firstLength), subscriber.slice(firstLength, firstLength + 2), subscriber.slice(firstLength + 2)];
                result = '+7 (' + code + ') ' + groups[0] +
                    (groups[1] ? (firstLength === 3 ? ' ' : '-') + groups[1] : '') +
                    (groups[2] ? '-' + groups[2] : '');
            }
        }

        return result + (extension ? ' доб. ' + extension[1] : '');
    }

    function applyDisplay(field, partial = false) {
        const raw = field.value;
        const formatted = displayNumber(raw, partial);
        if (formatted === raw) return;
        const position = field.selectionStart;
        const digitsBefore = position === null ? 0 : raw.slice(0, position).replace(/\D/g, '').length;
        const addedDigits = formatted.replace(/\D/g, '').length - raw.replace(/\D/g, '').length;
        field.value = formatted;
        if (position === null || document.activeElement !== field) return;
        const digitsToKeep = Math.max(0, digitsBefore + addedDigits);
        let offset = 0, digits = 0;
        while (offset < formatted.length && digits < digitsToKeep) {
            if (/\d/.test(formatted[offset])) digits++;
            offset++;
        }
        field.setSelectionRange(offset, offset);
    }

    function formValue(field, original) {
        const shown = displayNumber(field.value);
        if (shown === original.display) return original.raw;
        const limit = Number(field.dataset.workPhoneLimit);
        if (!limit || shown.length <= limit) return shown;
        // The office column accepts 32 characters. Keep the explicit area code and the entire extension.
        const extension = shown.match(extensionAtEnd);
        if (extension) {
            const main = shown.slice(0, extension.index).trim();
            if (phoneCharacters.test(main)) {
                const compact = main.replace(/[\s.\p{Pd}]/gu, '') + ';ext=' + extension[1];
                if (compact.length <= limit) return compact;
            }
        }
        return shown;
    }

    for (const field of document.querySelectorAll('[data-work-phone-input]')) {
        let original;
        function load() {
            original = {raw: field.value, display: displayNumber(field.value)};
            applyDisplay(field);
        }
        load();
        field.addEventListener('norhnaim:work-phone-loaded', load);
        field.addEventListener('input', event => {
            // Native deletion keeps selection and punctuation editable. Normalize again on blur.
            if (event.isComposing || event.inputType?.startsWith('delete')) return;
            if (event.data && !/\d$/.test(event.data)) return;
            applyDisplay(field, true);
        });
        field.addEventListener('focus', () => applyDisplay(field));
        field.addEventListener('blur', () => applyDisplay(field));
        field.form?.addEventListener('formdata', event => {
            if (event.formData.has(field.name)) event.formData.set(field.name, formValue(field, original));
        });
    }
})();

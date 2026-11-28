            const registrationFields = modalElement.querySelector('[data-registration-fields]');
            if (registrationFields) {
                const form = registrationFields.closest('form');
                const steps = Array.from(registrationFields.querySelectorAll('[data-reg-step]'));
                const progress = registrationFields.querySelector('.nr-progress');
                const progressItems = Array.from(progress.querySelectorAll('[data-reg-progress]'));
                const counter = registrationFields.querySelector('[data-reg-counter]');
                const railKicker = registrationFields.querySelector('.nr-rail-kicker');
                const next = registrationFields.querySelector('[data-reg-next]');
                const back = registrationFields.querySelector('[data-reg-back]');
                const submit = registrationFields.querySelector('[data-reg-submit]');
                const confirmation = form.elements.namedItem('password_confirmation');
                let route = [];
                let current = 0;
                const roleInputs = registrationFields.querySelectorAll('input[name="request_type"]');
                const groups = registrationFields.querySelectorAll('fieldset[data-registration-for]');
                const description = registrationFields.querySelector('[data-registration-description]');
                const clinic = registrationFields.querySelector('#reg-clinic');
                const laboratory = registrationFields.querySelector('#reg-laboratory');
                const laboratoryGroup = registrationFields.querySelector('[data-registration-laboratory]');
                const status = registrationFields.querySelector('[data-registration-options-message]');
                const retry = registrationFields.querySelector('[data-registration-retry]');
                const rolesWithClinic = ['doctor', 'laborant', 'registrar'];
                const descriptions = {
                    patient: 'Привязка к медицинской карте выполняется после подтверждения личности.',
                    doctor: 'Платформа проверит квалификацию, а клиника подтвердит место работы.',
                    private_doctor: 'Платформа проверит квалификацию и необходимые разрешения для частной практики.',
                    clinic: 'После подтверждения почты вы сможете заполнить реквизиты клиники и загрузить лицензию.',
                    laborant: 'После подтверждения почты заявку рассмотрит администратор выбранной клиники.',
                    registrar: 'После подтверждения почты заявку рассмотрит администратор выбранной клиники.'
                };
                let catalog = null;
                let loading = false;
                let loadFailed = false;

                function selectedRole() {
                    return registrationFields.querySelector('input[name="request_type"]:checked')?.value || 'patient';
                }

                function updateLaboratories() {
                    if (!catalog) return;
                    const previous = laboratory.value || laboratory.dataset.old || '';
                    laboratory.options.length = 1;
                    for (const lab of catalog.laboratories) {
                        if (String(lab.clinic_id) === clinic.value) {
                            laboratory.add(new Option(lab.name, String(lab.id)));
                        }
                    }
                    laboratory.value = previous;
                    if (laboratory.selectedIndex < 0) laboratory.value = '';
                    delete laboratory.dataset.old;
                }

                function updateStatus() {
                    const needsClinic = rolesWithClinic.includes(selectedRole());
                    let message = '';
                    if (needsClinic) {
                        if (loading) message = 'Загружаем список клиник…';
                        else if (loadFailed) message = 'Не удалось загрузить список клиник.';
                        else if (catalog && !catalog.clinics.length) message = 'Пока нет доступных клиник.';
                    }
                    status.textContent = message;
                    retry.hidden = !needsClinic || !loadFailed;
                    clinic.setAttribute('aria-busy', String(loading && needsClinic));
                    laboratory.disabled = selectedRole() !== 'laborant' || !clinic.value;
                }

                async function loadOptions() {
                    if (loading || catalog || !rolesWithClinic.includes(selectedRole())) return;
                    loading = true;
                    loadFailed = false;
                    updateStatus();
                    try {
                        const response = await fetch(registrationFields.dataset.optionsUrl, {
                            headers: { Accept: 'application/json' }
                        });
                        if (!response.ok) throw new Error();
                        const data = await response.json();
                        if (!Array.isArray(data?.clinics) || !Array.isArray(data?.laboratories)) throw new Error();

                        const previous = clinic.value || clinic.dataset.old || '';
                        clinic.options.length = 1;
                        for (const item of data.clinics) {
                            const label = item.city ? item.name + ' — ' + item.city : item.name;
                            clinic.add(new Option(label, String(item.id)));
                        }
                        clinic.value = previous;
                        if (clinic.selectedIndex < 0) clinic.value = '';
                        delete clinic.dataset.old;
                        catalog = data;
                        updateLaboratories();
                    } catch {
                        loadFailed = true;
                    } finally {
                        loading = false;
                        updateStatus();
                    }
                }

                function showStep(index, moveFocus = true) {
                    current = index;
                    const active = route[current];
                    const last = current === route.length - 1;
                    for (const step of steps) step.hidden = step !== active;
                    registrationFields.dataset.regCurrent = active.dataset.regStep;
                    back.hidden = current === 0;
                    next.hidden = last;
                    submit.hidden = !last;
                    const selected = registrationFields.querySelector('input[name="request_type"]:checked');
                    const roleLabel = selected.closest('.nr-role').querySelector('strong').textContent;
                    railKicker.textContent = current === 0 ? 'Регистрация' : roleLabel;
                    counter.textContent = 'Шаг ' + (current + 1) + ' из ' + route.length;
                    for (const item of progressItems) {
                        const position = route.findIndex(step => step.dataset.regStep === item.dataset.regProgress);
                        item.hidden = position < 0;
                        item.classList.toggle('is-complete', position >= 0 && position < current);
                        if (position === current) item.setAttribute('aria-current', 'step');
                        else item.removeAttribute('aria-current');
                        item.querySelector('.nr-progress-dot').textContent = position < 0 ? '' : String(position + 1);
                    }
                    if (moveFocus) {
                        modalElement.querySelector('.modal-body').scrollTop = 0;
                        active.querySelector('.nr-step-title').focus({ preventScroll: true });
                    }
                }

                function showRole() {
                    const role = selectedRole();
                    for (const group of groups) {
                        const applies = group.dataset.registrationFor.split(' ').includes(role);
                        group.hidden = !applies;
                        group.disabled = !applies;
                    }
                    route = steps.filter(step => !step.disabled);
                    if (description) description.textContent = descriptions[role] || '';
                    laboratoryGroup.hidden = role !== 'laborant';
                    updateStatus();
                    showStep(0, false);
                    if (rolesWithClinic.includes(role) && !loadFailed) loadOptions();
                }

                function syncPasswords() {
                    const mismatch = confirmation.value && confirmation.value !== form.elements.namedItem('password').value;
                    confirmation.setCustomValidity(mismatch ? 'Пароли должны совпадать.' : '');
                }

                function firstInvalid(step) {
                    return Array.from(step.querySelectorAll('input, select, textarea'))
                        .find(control => control.willValidate && !control.validity.valid);
                }

                function advance() {
                    const invalid = firstInvalid(route[current]);
                    if (invalid) {
                        invalid.reportValidity();
                        return;
                    }
                    if (current < route.length - 1) showStep(current + 1);
                }

                // Hidden steps keep their successful form controls. Validate explicitly so
                // the relevant page is visible before the browser focuses an invalid field.
                form.noValidate = true;
                progress.hidden = false;
                next.addEventListener('click', advance);
                back.addEventListener('click', () => showStep(Math.max(0, current - 1)));
                form.addEventListener('input', function (event) {
                    if (['password', 'password_confirmation'].includes(event.target.name)) syncPasswords();
                });
                form.addEventListener('keydown', function (event) {
                    if (event.key !== 'Enter' || event.isComposing) return;
                    if (event.repeat) {
                        event.preventDefault();
                        return;
                    }
                    if (event.target.matches('input:not([type="date"])') && current < route.length - 1) {
                        event.preventDefault();
                        advance();
                    }
                });
                form.addEventListener('submit', function (event) {
                    if (current < route.length - 1) {
                        event.preventDefault();
                        event.stopImmediatePropagation();
                        advance();
                        return;
                    }
                    syncPasswords();
                    for (const [index, step] of route.entries()) {
                        const invalid = firstInvalid(step);
                        if (!invalid) continue;
                        event.preventDefault();
                        event.stopImmediatePropagation();
                        if (index !== current) showStep(index);
                        invalid.reportValidity();
                        return;
                    }
                    // The site's existing reCAPTCHA listener handles a valid final submit.
                }, true);

                for (const input of roleInputs) input.addEventListener('change', showRole);
                clinic.addEventListener('change', function () {
                    laboratory.value = '';
                    delete laboratory.dataset.old;
                    updateLaboratories();
                    updateStatus();
                });
                retry.addEventListener('click', loadOptions);
                showRole();
                if (modalElement.dataset.nrMode === 'register' && modalElement.querySelector('.alert-danger')) {
                    const invalid = registrationFields.querySelector('[aria-invalid="true"]:not(:disabled)');
                    const errorStep = invalid && invalid.closest('[data-reg-step]');
                    const position = route.indexOf(errorStep);
                    // CAPTCHA errors have no visible field; reopen the first data-entry step.
                    showStep(position < 0 ? 1 : position, false);
                }
            }

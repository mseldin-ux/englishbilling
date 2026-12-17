'use strict';

(() => {
    const snapshots = new WeakMap();
    const planPreviews = new WeakMap();
    const csrf = () => document.querySelector('meta[name="csrf-token"]').content;
    const values = form => {
        const data = new Map(new FormData(form).entries());
        if (data.get('transactiontype') === '__other__') data.set('transactiontype', data.get('transactiontype_other')?.trim() || '');
        data.delete('transactiontype_other');
        return data;
    };
    const ignored = new Set(['_token', '_method', 'version']);

    function initialize(root = document) {
        root.querySelectorAll('form[data-certificate-values]').forEach(form => {
            const certificates = JSON.parse(form.dataset.certificateValues);
            const selector = form.elements.certificate_program_id;
            const inputs = [...form.querySelectorAll('[data-certificate-field]')];
            const local = new Map(inputs.map(input => [input.name, input.dataset.localValue]));
            const update = () => {
                const linked = Boolean(selector.value);
                inputs.forEach(input => {
                    input.readOnly = linked;
                    input.value = linked ? (certificates[selector.value]?.[input.name] ?? '') : local.get(input.name);
                });
                form.querySelector('[data-certificate-hint]').hidden = !linked;
            };
            inputs.forEach(input => input.addEventListener('input', () => {
                if (!selector.value) local.set(input.name, input.value);
            }));
            selector.addEventListener('change', update);
            update();
        });
        root.querySelectorAll('[data-transaction-type]').forEach(select => toggleTransactionType(select));
        root.querySelectorAll('form[data-dirty]').forEach(form => snapshots.set(form, values(form)));
        root.querySelectorAll('[name="email_invoice"]').forEach(input => toggleInvoiceEmail(input));
        const newTransaction = root.querySelector('#new-transactions');
        if (newTransaction) updateTransactionDateWarning(newTransaction);
        const generator = root.querySelector('#schedule-generator');
        if (generator) queuePlanPreview(generator);
        updateRemaining();
    }

    function updateTransactionDateWarning(form) {
        const customer = form.elements.transactiondate;
        const processed = form.elements.processeddate;
        const warning = form.closest('tr').querySelector('[data-transaction-date-warning]');
        const day = 86400000;
        const difference = customer.value && processed.value && customer.validity.valid && processed.validity.valid
            ? Math.abs(Date.parse(`${customer.value}T00:00:00Z`) - Date.parse(`${processed.value}T00:00:00Z`)) / day
            : 0;
        warning.textContent = difference > 45
            ? 'Warning: Customer Date and Our Date are more than 45 days apart. You can still save.'
            : '';
    }

    function toggleTransactionType(select) {
        const input = select.parentElement.querySelector('[data-transaction-type-other]');
        const custom = select.value === '__other__';
        input.hidden = !custom;
        input.disabled = select.disabled || !custom;
        input.required = custom && !select.disabled;
    }

    function toggleInvoiceEmail(input) {
        input.form.querySelector('[data-invoice-email-fields]').hidden = !input.checked;
        input.form.elements.email_message.required = input.checked;
        input.form.elements.email_subject.required = input.checked;
        input.form.elements.invoice_template_id.required = input.checked;
    }

    function status(form, text, error = false) {
        const element = form.querySelector('.form-status');
        if (element) {
            element.textContent = text;
            element.setAttribute('role', error ? 'alert' : 'status');
        }
    }

    function dirty(form) {
        form.classList.add('dirty');
        status(form, 'Unsaved changes');
    }

    function lockControls(controls) {
        const disabled = controls.map(control => control.disabled);
        controls.forEach(control => control.disabled = true);
        return () => controls.forEach((control, index) => control.disabled = disabled[index]);
    }

    async function request(url, data, method = 'POST', signal = undefined) {
        const response = await fetch(url, {
            method, credentials: 'same-origin', signal,
            headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf(),
                'X-Student-Lock': document.getElementById('student-detail')?.dataset.lockToken || '' },
            body: JSON.stringify(data),
        });
        if (response.redirected && new URL(response.url).pathname === '/login') {
            throw new Error('Your session expired. Log in again before saving. Your changes are still shown here.');
        }
        if (!(response.headers.get('content-type') || '').includes('application/json')) {
            throw new Error(`Unexpected server response (${response.status}). Changes have not been confirmed saved.`);
        }
        const result = await response.json();
        if (!response.ok) {
            const messages = result.errors ? Object.entries(result.errors).map(([field, errors]) => `${field}: ${errors.join(' ')}`) : [result.message || `Request failed (${response.status}).`];
            throw new Error(messages.join('\n'));
        }
        return result;
    }

    async function prepareInvoiceEmail(form, switching = false) {
        if (form.dataset.saving) return;
        const selector = form.elements.invoice_template_id;
        const previous = form.dataset.emailTemplateId;
        if (form.dataset.emailEdited && !confirm('Replace your edited email with a fresh preview from the template?')) {
            if (switching && previous) selector.value = previous;
            return;
        }
        const data = form.dataset.invoiceId ? { invoice_id: form.dataset.invoiceId } : changedData(form);
        data.invoice_template_id = selector.value;
        const restore = lockControls([...form.elements]);
        form.dataset.saving = '1';
        status(form, 'Preparing email preview...');
        try {
            const preview = await request(form.dataset.emailPreviewUrl, data);
            form.elements.email_subject.value = preview.subject;
            form.elements.email_message.value = preview.source;
            form.elements.email_is_html.value = preview.is_html ? '1' : '0';
            form.querySelector('[data-email-format]').textContent = preview.is_html
                ? 'Message uses HTML source; edit tags and links directly.' : 'Message uses plain text.';
            form.querySelector('[data-email-from]').textContent = preview.from || 'No email in your user profile';
            form.querySelector('[data-email-to]').textContent = preview.to || 'No recipient email recorded';
            form.dataset.emailPreviewReady = '1';
            form.dataset.emailTemplateId = selector.value;
            delete form.dataset.emailEdited;
            delete form.dataset.emailPreviewStale;
            status(form, 'Email preview ready. You can edit the subject and message.');
            if (preview.sponsor_missing) {
                const dialog = document.getElementById('sponsor-email-dialog');
                dialog.querySelector('[name="sponsor_email"]').value = document.getElementById('student-form').elements.sponsor_email.value;
                dialog.showModal();
            }
        } catch (error) {
            if (switching && previous) selector.value = previous;
            status(form, `Unable to prepare the email preview. ${error.message}`, true);
        } finally {
            delete form.dataset.saving;
            restore();
        }
    }

    function invoicePreviewChanged(form) {
        if (!form.dataset.emailPreviewReady) return;
        form.dataset.emailPreviewStale = '1';
        if (form.elements.email_invoice.checked) {
            status(form, 'Invoice details changed. Your email text was kept; refresh from the template or update the message to match.');
        }
    }

    async function loadSection(section, confirmChanges = true) {
        const message = section.querySelector('.section-status');
        if (section.dataset.loading || section.querySelector('form[data-saving]')) {
            message.textContent = 'Please wait for the current request to finish before reloading.';
            return false;
        }
        if (confirmChanges && section.querySelector('form.dirty') && !confirm('Discard unsaved changes in this section and reload?')) return false;
        section.dataset.loading = '1';
        const restore = lockControls([...section.querySelectorAll('input, select, textarea, button')]);
        message.textContent = 'Loading...';
        message.setAttribute('role', 'status');
        try {
            const response = await fetch(section.dataset.load, { credentials: 'same-origin' });
            if (response.redirected || !response.ok) throw new Error('Unable to load records. Check your session and try again.');
            section.querySelector('.section-content').innerHTML = await response.text();
            initialize(section);
            message.textContent = '';
            if (section.id === 'transactions') {
                const generator = document.getElementById('schedule-generator');
                if (generator) queuePlanPreview(generator);
                updateRemaining();
            }
            return true;
        } catch (error) {
            message.textContent = error.message;
            message.setAttribute('role', 'alert');
            throw error;
        } finally {
            delete section.dataset.loading;
            restore();
        }
    }

    function changedData(form) {
        const current = values(form);
        const original = snapshots.get(form);
        const partial = form.hasAttribute('data-partial');
        if (partial && !original) throw new Error('Form state is unavailable. Reload before saving.');
        const data = Object.fromEntries([...current].filter(([key, value]) => !partial || ignored.has(key) || value !== original.get(key)));
        const allocationEntries = [...current].filter(([key]) => key.startsWith('stage_allocation_'));
        const allocationChanged = allocationEntries.some(([key, value]) => !partial || value !== original.get(key));
        allocationEntries.forEach(([key]) => delete data[key]);
        if (allocationChanged) {
            const allocations = allocationEntries.filter(([, value]) => value.trim() !== '')
                .map(([key, amount]) => ({ stage_enrollment_id: Number(key.slice('stage_allocation_'.length)), amount }));
            if (partial || allocations.length) data.allocations = allocations;
        }
        return data;
    }

    function cents(value) {
        const text = String(value);
        if (!/^-?\d{1,13}(?:\.\d{1,2})?$/.test(text)) return null;
        const [whole, fractional = ''] = text.replace('-', '').split('.');
        const amount = BigInt(whole) * 100n + BigInt(fractional.padEnd(2, '0'));
        return text.startsWith('-') ? -amount : amount;
    }

    function money(amount) {
        const sign = amount < 0n ? '-' : '';
        const absolute = amount < 0n ? -amount : amount;
        return `${sign}${absolute / 100n}.${String(absolute % 100n).padStart(2, '0')}`;
    }

    function updateRemaining() {
        const editor = document.querySelector('.schedule-editor');
        if (!editor) return;
        let total = 0n;
        let valid = true;
        document.querySelectorAll('#schedule-rows [data-payment-field="paymentamount"]').forEach(input => {
            const amount = cents(input.value);
            if (amount === null) valid = false;
            else total += amount;
        });
        const generated = editor.dataset.planTarget !== undefined ? cents(editor.dataset.planTarget) : null;
        editor.querySelector('.remaining-amount').textContent = valid
            ? `Scheduled: ${money(total)}${generated === null ? '' : ` | Remaining amount: ${money(generated - total)}`}`
            : 'Remaining amount: enter valid amounts with at most two decimal places.';
    }

    function cancelPlanPreview(form) {
        const state = planPreviews.get(form) || { version: 0 };
        clearTimeout(state.timer);
        state.version++;
        planPreviews.set(form, state);
        return state.version;
    }

    function applyPlanAmounts(form, result) {
        const editor = form.closest('.schedule-editor');
        editor.dataset.planTarget = result.total;
        editor.querySelector('[data-schedule-fees]').textContent = result.fees;
        const total = editor.querySelector('[data-schedule-total]');
        total.setAttribute('role', 'status');
        total.textContent = result.total;
        updateRemaining();
    }

    function queuePlanPreview(form) {
        const version = cancelPlanPreview(form);
        const state = planPreviews.get(form);
        const editor = form.closest('.schedule-editor');
        delete editor.dataset.planTarget;
        const total = editor.querySelector('[data-schedule-total]');
        total.setAttribute('role', 'status');
        total.textContent = 'Calculating...';
        updateRemaining();
        state.timer = setTimeout(async () => {
            if (!form.isConnected || form.dataset.saving) return;
            const data = {
                as_of_date: form.elements.as_of_date.value,
                app_fee: form.elements.app_fee.value,
                exclude_app_fee: form.elements.exclude_app_fee.checked,
            };
            if (form.elements.billing_period) data.billing_period = form.elements.billing_period.value;
            const controller = new AbortController();
            const timeout = setTimeout(() => controller.abort(), 15000);
            try {
                const result = await request(form.dataset.previewUrl, data, 'POST', controller.signal);
                if (form.isConnected && state.version === version) applyPlanAmounts(form, result);
            } catch (error) {
                if (form.isConnected && state.version === version) {
                    total.setAttribute('role', 'alert');
                    total.textContent = controller.signal.aborted
                        ? 'Unable to calculate: the request timed out. Check your connection and reload.'
                        : `Unable to calculate: ${error.message}`;
                }
            } finally {
                clearTimeout(timeout);
            }
        }, 250);
    }

    function renumberPayments() {
        document.querySelectorAll('#schedule-rows tr').forEach((row, index) => row.querySelector('.payment-number').textContent = index + 1);
        updateRemaining();
    }

    function addPayment(payment = {}, before = null) {
        const row = document.getElementById('payment-row-template').content.cloneNode(true);
        row.querySelector('tr').dataset.paymentId = payment.id || '';
        row.querySelectorAll('[data-payment-field]').forEach(input => input.value = payment[input.dataset.paymentField] ?? '');
        document.getElementById('schedule-rows').insertBefore(row, before);
        renumberPayments();
    }

    function scheduleData(form) {
        const payments = [...document.querySelectorAll('#schedule-rows tr')].map(row => {
            const entry = {};
            if (row.dataset.paymentId) entry.id = Number(row.dataset.paymentId);
            row.querySelectorAll('[data-payment-field]').forEach(input => entry[input.dataset.paymentField] = input.value);
            return entry;
        });
        return { ...Object.fromEntries(values(form)), payments };
    }

    async function saveSchedule(form, data) {
        const result = await request(form.action, data);
        delete form.dataset.saving;
        form.classList.remove('dirty');
        form.dataset.saved = '1';
        try {
            await loadSection(document.getElementById('schedule'), false);
        } catch (error) {
            throw new Error(`${result.message} Reload the payment plan before editing again. ${error.message}`);
        }
        document.querySelector('#schedule .section-status').textContent = result.message;
    }

    document.addEventListener('input', event => {
        const form = event.target.form;
        if (form?.id === 'new-transactions' && ['transactiondate', 'processeddate'].includes(event.target.name)) {
            updateTransactionDateWarning(form);
        }
        if (form?.id === 'schedule-generator' && ['as_of_date', 'app_fee'].includes(event.target.name)) queuePlanPreview(form);
        if (form?.dataset.emailPreviewUrl && ['email_subject', 'email_message'].includes(event.target.name)) {
            form.dataset.emailEdited = '1';
        }
        if (form?.hasAttribute('data-dirty')) dirty(form);
        updateRemaining();
    });

    document.addEventListener('change', event => {
        const input = event.target;
        if (input.form?.id === 'new-transactions' && ['transactiondate', 'processeddate'].includes(input.name)) {
            updateTransactionDateWarning(input.form);
        }
        if (input.matches('[data-transaction-type]')) toggleTransactionType(input);
        if (input.form?.id === 'schedule-generator' && ['as_of_date', 'app_fee', 'exclude_app_fee'].includes(input.name)) queuePlanPreview(input.form);
        if (input.name === 'invoice_template_id' && input.form?.dataset.emailPreviewUrl) {
            if (input.form.dataset.emailPreviewReady) prepareInvoiceEmail(input.form, true);
        }
        if (input.name === 'email_invoice') {
            toggleInvoiceEmail(input);
            if (input.checked && !input.form.dataset.emailEdited
                && (!input.form.dataset.emailPreviewReady || input.form.dataset.emailPreviewStale)) prepareInvoiceEmail(input.form);
        }
        if (input.type === 'checkbox' && input.form) {
            const hidden = [...input.form.elements].find(other => other.type === 'hidden' && other.name === input.name);
            if (hidden) hidden.value = '0';
        }
        if (input.form?.hasAttribute('data-dirty')) dirty(input.form);
        if (input.closest('[data-invoice-fields]') || (input.name === 'email_invoice' && input.form.dataset.emailPreviewStale)) invoicePreviewChanged(input.form);
        updateRemaining();
    });

    document.addEventListener('toggle', event => {
        if (!event.target.matches('details[data-invoice-email]') || !event.target.open) return;
        const form = event.target.querySelector('form');
        if (!form.dataset.emailPreviewReady && !form.dataset.emailEdited) prepareInvoiceEmail(form);
    }, true);

    document.addEventListener('cancel', event => {
        if (event.target.querySelector('form[data-saving]')) event.preventDefault();
    }, true);

    document.addEventListener('submit', async event => {
        const form = event.target;
        if (form.id === 'sponsor-email-form') {
            event.preventDefault();
            if (form.dataset.saving) return;
            const studentForm = document.getElementById('student-form');
            if (studentForm.dataset.saving) {
                status(form, 'Wait for the learner record save to finish.', true);
                return;
            }
            const restore = lockControls([...form.elements]);
            form.dataset.saving = '1';
            try {
                const result = await request(form.action, {
                    version: studentForm.elements.version.value, sponsor_email: form.elements.sponsor_email.value,
                }, 'PATCH');
                studentForm.elements.version.value = result.version;
                studentForm.elements.sponsor_email.value = result.sponsor_email;
                snapshots.get(studentForm).set('sponsor_email', result.sponsor_email);
                document.querySelectorAll('[data-email-to]').forEach(element => element.textContent = result.sponsor_email);
                form.closest('dialog').close();
            } catch (error) {
                status(form, error.message, true);
            } finally {
                delete form.dataset.saving;
                restore();
            }
            return;
        }
        if (form.dataset.confirm && !confirm(form.dataset.confirm)) {
            event.preventDefault();
            return;
        }
        if (form.id === 'schedule-generator') {
            event.preventDefault();
            if (form.closest('section').querySelector('form[data-saving]')) return;
            if (document.querySelector('#schedule-rows tr') && !confirm('Replace the current schedule draft? It will not be saved until you click Save Payment Plan.')) return;
            const data = Object.fromEntries(values(form));
            const previewVersion = cancelPlanPreview(form);
            const restore = lockControls([...form.closest('.schedule-editor').querySelectorAll('input, select, textarea, button')]);
            form.dataset.saving = '1';
            let failed = false;
            try {
                const result = await request(form.action, data);
                if (planPreviews.get(form).version === previewVersion) applyPlanAmounts(form, result);
                document.getElementById('schedule-rows').replaceChildren();
                result.payments.forEach(payment => addPayment(payment));
                document.getElementById('schedule-form').elements.paymentplandesc.value = result.description || '';
                dirty(document.getElementById('schedule-form'));
                status(form, result.message);
            } catch (error) {
                status(form, error.message, true);
                failed = true;
            } finally {
                restore();
                delete form.dataset.saving;
                if (failed || planPreviews.get(form).version !== previewVersion) queuePlanPreview(form);
            }
            return;
        }
        if (!form.hasAttribute('data-ajax') && form.id !== 'schedule-form') {
            // Native form navigation should not trigger the unsaved-change warning.
            form.classList.remove('dirty');
            return;
        }
        event.preventDefault();
        if (form.dataset.saving) return;
        if (form.dataset.saved) {
            status(form, 'This plan was saved. Reload the payment plan before making further changes.', true);
            return;
        }
        let restore = () => {};
        let savedMessage = '';
        let emailing = false;
        let invoiceTab = null;
        try {
            const old = (form.dataset.oldDates || '').split(',').some(date => date && (Date.now() - new Date(`${date}T00:00:00`).getTime()) > 30 * 86400000);
            if (old && !confirm('This record references events over 30 days old, which may have been reconciled. Really save changes?')) return;
            if (form.id === 'schedule-form') {
                const data = scheduleData(form);
                restore = lockControls([...form.closest('.schedule-editor').querySelectorAll('input, select, textarea, button')]);
                form.dataset.saving = '1';
                await saveSchedule(form, data);
                return;
            }
            const data = changedData(form);
            if (form.id === 'student-form' && Object.hasOwn(data, 'graddate')
                && !confirm('Changing the expected graduation date may alter report calculations. Consider changing the actual graduation date instead. Continue?')) return;
            if (form.id === 'new-invoices' && data.open_invoice === '1' && !form.dataset.invoiceEmailUrl) {
                invoiceTab = window.open('about:blank', '_blank');
                if (invoiceTab) invoiceTab.opener = null;
            }
            restore = lockControls([...form.elements]);
            form.dataset.saving = '1';
            const result = form.dataset.invoiceEmailUrl
                ? { message: form.dataset.invoiceCreatedMessage }
                : await request(form.action, data);
            savedMessage = result.message;
            if (result.html_url && data.open_invoice === '1') {
                if (invoiceTab) {
                    invoiceTab.location.href = result.html_url;
                } else {
                    const section = document.getElementById('invoices');
                    const link = document.createElement('a');
                    link.href = result.html_url;
                    link.target = '_blank';
                    link.rel = 'noopener';
                    link.textContent = 'Open the new invoice (your browser blocked the new tab)';
                    section.insertBefore(link, section.querySelector('.section-content'));
                }
            }
            if (form.id === 'new-invoices' && (data.email_invoice === '1' || form.dataset.invoiceEmailUrl)) {
                form.dataset.invoiceEmailUrl ||= result.email_url;
                form.dataset.invoiceCreatedMessage ||= result.message;
                if (result.invoice_id) form.dataset.invoiceId = String(result.invoice_id);
                if (!form.dataset.invoiceEmailed) {
                    emailing = true;
                    form.elements.email_subject.value = data.email_subject.replaceAll('{invoice_id}', form.dataset.invoiceId);
                    form.elements.email_message.value = data.email_message.replaceAll('{invoice_id}', form.dataset.invoiceId);
                    const emailed = await request(form.dataset.invoiceEmailUrl, {
                        email_previewed: data.email_previewed, email_subject: data.email_subject, email_message: data.email_message,
                        email_is_html: data.email_is_html,
                    });
                    form.dataset.invoiceEmailed = '1';
                    result.message += ` ${emailed.message}`;
                    emailing = false;
                }
            }
            delete form.dataset.saving;
            restore();
            form.classList.remove('dirty');
            if (form.hasAttribute('data-invoice-email')) form.dataset.confirm = 'This invoice has already been emailed. Send it again?';
            if (!form.hasAttribute('data-partial') && form.dataset.refresh) {
                if (form.elements._method?.value === 'DELETE') {
                    form.closest('tr')?.remove();
                    if (form.dataset.refresh === 'invoices') {
                        const id = new URL(form.action).pathname.split('/').pop();
                        document.getElementById(`invoice-dialog-${id}`)?.remove();
                    }
                }
                else if (!form.dataset.invoiceEmailUrl && !form.hasAttribute('data-invoice-email')) {
                    form.reset();
                    if (form.id === 'new-transactions') updateTransactionDateWarning(form);
                    if (form.dataset.emailPreviewUrl) {
                        delete form.dataset.emailPreviewReady;
                        delete form.dataset.emailEdited;
                        delete form.dataset.emailPreviewStale;
                        delete form.dataset.emailTemplateId;
                        toggleInvoiceEmail(form.elements.email_invoice);
                    }
                }
            }
            snapshots.set(form, values(form));
            if (result.version) form.elements.version.value = result.version;
            if (result.historyHtml) {
                const history = document.getElementById('student-history');
                if (history) {
                    const template = document.createElement('template');
                    template.innerHTML = result.historyHtml;
                    history.replaceWith(template.content.firstElementChild);
                }
            }
            if (result.enrollmentHtml) {
                const history = document.getElementById('enrollment-history');
                if (history && !history.querySelector('form.dirty')) {
                    const template = document.createElement('template');
                    template.innerHTML = result.enrollmentHtml;
                    const replacement = template.content.firstElementChild;
                    history.replaceWith(replacement);
                    initialize(replacement);
                } else if (history) {
                    let warning = history.querySelector('.enrollment-refresh-warning');
                    if (!warning) {
                        warning = document.createElement('p');
                        warning.className = 'enrollment-refresh-warning';
                        warning.setAttribute('role', 'alert');
                        history.prepend(warning);
                    }
                    warning.textContent = 'Learner details saved. Your unsaved enrollment edits were preserved, but these controls are now out of date. Copy your edits and reload before changing enrollment history.';
                }
            }
            status(form, result.message);
            form.closest('dialog')?.close();
            if (form.dataset.refresh) {
                const section = document.getElementById(form.dataset.refresh);
                if (section.querySelector('form.dirty')) {
                    section.querySelector('.section-status').textContent = `${result.message} Other unsaved changes were kept; refresh after saving them to see all updated totals.`;
                } else {
                    await loadSection(section, false);
                    section.querySelector('.section-status').textContent = result.message;
                }
            }
        } catch (error) {
            if (invoiceTab && !savedMessage) invoiceTab.close();
            const text = savedMessage
                ? `${savedMessage} ${emailing ? 'Email not confirmed. Retry email only, or close and use Edit Invoice to email the saved PDF later.' : 'Display refresh failed. Reload the section.'} ${error.message}`
                : error.message;
            status(form, text, true);
            if (form.dataset.refresh) {
                const message = document.querySelector(`#${form.dataset.refresh} .section-status`);
                message.textContent = text;
                message.setAttribute('role', 'alert');
            }
        } finally {
            delete form.dataset.saving;
            restore();
            if (form.dataset.invoiceEmailUrl) {
                form.querySelector('[data-invoice-fields]').disabled = true;
                form.elements.email_invoice.disabled = true;
                form.querySelector('button:not([type="button"])').textContent = form.dataset.invoiceEmailed ? 'Reload invoice list' : 'Retry email only';
            }
        }
    });

    document.addEventListener('click', async event => {
        const target = event.target.closest('button, a');
        if (target?.hasAttribute('data-refresh-email-preview')) prepareInvoiceEmail(target.form);
        if (target?.dataset.open) document.getElementById(target.dataset.open).showModal();
        if (target?.hasAttribute('data-close-dialog')) target.closest('dialog').close();
        if (target?.hasAttribute('data-load-section')) {
            try { await loadSection(target.closest('section')); } catch { /* The section displays the error. */ }
        }
        if (target?.hasAttribute('data-select-schedule')) {
            const section = target.closest('section');
            const selected = section.querySelector('[data-schedule-stage]').value;
            if (!selected) {
                section.querySelector('.section-status').textContent = 'Choose a stage first.';
                return;
            }
            const previous = section.dataset.load;
            const url = new URL(previous, window.location.href);
            url.searchParams.set('billing_period', selected);
            section.dataset.load = url.toString();
            try {
                if (!await loadSection(section)) section.dataset.load = previous;
            } catch {
                section.dataset.load = previous;
            }
        }
        if (target?.hasAttribute('data-create-invoice')) {
            try {
                const section = document.getElementById('invoices');
                if (!document.getElementById('new-invoices') && !await loadSection(section)) return;
                const form = document.getElementById('new-invoices');
                if (form.classList.contains('dirty')) {
                    document.getElementById('new-invoice-dialog').showModal();
                    return;
                }
                const studentForm = document.getElementById('student-form');
                for (const [invoiceField, studentField] of Object.entries({
                    amount: 'payment_amount_due', nextdate: 'next_due_date',
                    invoicereference: 'invoicenumber', notes: 'invoice_notes',
                })) {
                    form.elements[invoiceField].value = studentForm.elements[studentField].value;
                }
                if (studentForm.classList.contains('dirty')) {
                    status(form, 'Invoice defaults include current learner form values. Save the learner record separately.');
                }
                document.getElementById('new-invoice-dialog').showModal();
            } catch (error) {
                document.querySelector('#invoices .section-status').textContent = error.message;
            }
        }
        if (target?.hasAttribute('data-add-payment')) {
            addPayment();
            dirty(document.getElementById('schedule-form'));
        }
        if (target?.hasAttribute('data-insert-payment')) {
            addPayment({}, target.closest('tr'));
            dirty(document.getElementById('schedule-form'));
        }
        if (target?.hasAttribute('data-move-payment')) {
            const row = target.closest('tr');
            const direction = Number(target.dataset.movePayment);
            if (direction < 0 && row.previousElementSibling) row.parentNode.insertBefore(row, row.previousElementSibling);
            if (direction > 0 && row.nextElementSibling) row.parentNode.insertBefore(row.nextElementSibling, row);
            renumberPayments();
            dirty(document.getElementById('schedule-form'));
        }
        if (target?.hasAttribute('data-remove-payment') && confirm('Really delete this scheduled payment?')) {
            target.closest('tr').remove();
            renumberPayments();
            dirty(document.getElementById('schedule-form'));
        }
        if (target?.hasAttribute('data-clear-plan') && confirm('Erase this schedule draft? Save to persist the removal.')) {
            document.getElementById('schedule-rows').replaceChildren();
            document.getElementById('schedule-form').elements.paymentplandesc.value = '';
            dirty(document.getElementById('schedule-form'));
            updateRemaining();
        }
        if (target?.dataset.payInvoice) {
            const form = document.getElementById('new-transactions');
            if (form.classList.contains('dirty') && !confirm('Replace the unsaved new transaction values?')) return;
            const amount = cents(target.dataset.payAmount);
            const date = new Intl.DateTimeFormat('en-CA', { timeZone: 'America/New_York', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date());
            form.elements.invoice_id.value = target.dataset.payInvoice;
            form.elements.processeddate.value = date;
            updateTransactionDateWarning(form);
            form.elements.transactiontype.value = 'Payment';
            toggleTransactionType(form.elements.transactiontype);
            form.elements.transactionamount.value = amount === null ? ''
                : money(-(amount < 0n ? -amount : amount));
            form.elements.transactiondate.focus();
            form.scrollIntoView({ block: 'center' });
            dirty(form);
        }
        if (target?.dataset.plannedAmount) {
            try {
                const section = document.getElementById('invoices');
                if (!document.getElementById('new-invoices') && !await loadSection(section)) return;
                const form = document.getElementById('new-invoices');
                if (form.classList.contains('dirty') && !confirm('Replace the unsaved new invoice values?')) return;
                form.elements.amount.value = target.dataset.plannedAmount;
                form.elements.nextdate.value = target.dataset.plannedDate;
                form.elements.notes.value = target.dataset.plannedNotes;
                if (target.dataset.plannedPeriod && form.elements.billing_period) {
                    form.elements.billing_period.value = target.dataset.plannedPeriod;
                }
                document.getElementById('new-invoice-dialog').showModal();
                form.elements.invoicereference.focus();
                dirty(form);
                invoicePreviewChanged(form);
            } catch (error) {
                document.querySelector('#invoices .section-status').textContent = error.message;
            }
        }
        const row = event.target.closest('tr[data-href]');
        if (row && !event.target.closest('a, button, input, form')) location.href = row.dataset.href;
    });

    document.addEventListener('keydown', event => {
        if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'i' && document.getElementById('find-invoices-dialog')) {
            event.preventDefault();
            const dialog = document.getElementById('find-invoices-dialog');
            if (!dialog.open) dialog.showModal();
            return;
        }
        if (!document.getElementById('student-detail') || !event.ctrlKey) return;
        const key = event.key.toLowerCase();
        const link = { p: 'previous-record', n: 'next-record', l: 'list-records' }[key];
        if (key === 'r') {
            event.preventDefault();
            document.getElementById('find-dialog').showModal();
        } else if (link && document.getElementById(link)) {
            event.preventDefault();
            document.getElementById(link).click();
        }
    });

    window.addEventListener('beforeunload', event => {
        if (document.querySelector('form.dirty')) {
            event.preventDefault();
            event.returnValue = '';
        }
    });

    initialize();
})();

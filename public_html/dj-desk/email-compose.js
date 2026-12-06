export function composeEmail(api, draft, options = {}) {
    const dialog = document.createElement('dialog');
    dialog.setAttribute('aria-label', 'Review customer email');
    dialog.innerHTML = `<h2>Review customer email</h2><form>
        <label>To <input name="to" type="email" required></label>
        <label>Subject <input name="subject" required maxlength="300"></label>
        <label>Message <textarea name="body" required rows="10" maxlength="8000"></textarea></label>
        <label>PDF attachment <input name="attachment" type="file" accept=".pdf,application/pdf"></label>
        <label class="send-confirmation"><input name="sendConfirmed" type="checkbox"> Send this email to the address above</label>
        <p role="status"></p>
        <button type="submit">Send with Resend</button>
        <button type="button" class="secondary" data-copy>Copy for manual sending</button>
        <button type="button" class="secondary" data-close>Close</button>
    </form>`;
    const form = dialog.querySelector('form');
    const status = form.querySelector('[role=status]');
    const controls = Array.from(form.elements);
    const submit = form.querySelector('[type=submit]');
    const values = () => Object.fromEntries(['to', 'subject', 'body'].map(
        name => [name, form.elements[name].value.trim()]
    ));
    for (const [name, value] of Object.entries(draft)) {
        form.elements[name].value = value ?? '';
    }
    if (options.requireAttachment) form.elements.attachment.required = true;
    let requestId = crypto.randomUUID();
    let lastPayload = '';
    let sending = false;
    form.querySelector('[data-copy]').onclick = async () => {
        const {to, subject, body} = values();
        try {
            await navigator.clipboard.writeText(
                'To: ' + to + '\nSubject: ' + subject + '\n\n' + body
            );
            status.textContent = 'Draft copied. Attach any files in your email app before sending.';
        } catch {
            status.textContent = 'Clipboard unavailable. Select and copy the draft fields.';
        }
    };
    form.onsubmit = async event => {
        event.preventDefault();
        if (!form.elements.sendConfirmed.checked) {
            status.textContent = 'Not sent. Check “Send this email to the address above” to send it.';
            return;
        }
        if (sending) return;
        sending = true;
        controls.forEach(control => { control.disabled = true; });
        let accepted = false;
        try {
            const payload = {...values(), sendConfirmed: true};
            const file = form.elements.attachment.files[0];
            if (file) {
                if (file.size > 2 * 1024 * 1024) throw new Error('Choose a PDF under 2 MB.');
                const bytes = new Uint8Array(await file.arrayBuffer());
                let binary = '';
                for (const byte of bytes) binary += String.fromCharCode(byte);
                payload.attachment = {filename: file.name, content: btoa(binary)};
            }
            const serialized = JSON.stringify(payload);
            if (lastPayload && lastPayload !== serialized) requestId = crypto.randomUUID();
            lastPayload = serialized;
            status.textContent = 'Sending with Resend…';
            const result = await api('admin/email/compose', 'POST', {...payload, requestId});
            accepted = true;
            status.textContent = result.message;
            await options.onSent?.(payload, result);
        } catch (error) {
            status.textContent = accepted
                ? 'Resend accepted the email. The Desk could not update the related history.'
                : error.message;
        } finally {
            sending = false;
            controls.forEach(control => { control.disabled = accepted; });
            form.querySelector('[data-close]').disabled = false;
            submit.disabled = accepted;
        }
    };
    form.querySelector('[data-close]').onclick = () => dialog.close();
    dialog.addEventListener('cancel', event => { if (sending) event.preventDefault(); });
    dialog.addEventListener('close', () => dialog.remove(), {once: true});
    document.body.append(dialog);
    dialog.showModal();
}

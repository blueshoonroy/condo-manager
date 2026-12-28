document.querySelectorAll('form').forEach(form => {
    form.addEventListener('submit', event => {
        const message = event.submitter?.dataset.confirm || form.dataset.confirm;
        if (message && !window.confirm(message)) event.preventDefault();
    });
});
document.querySelector('[data-print]')?.addEventListener('click', () => window.print());
document.querySelector('#bank-credit')?.addEventListener('change', event => {
    const option = event.target.selectedOptions[0];
    if (option.dataset.amount) {
        document.querySelector('#payment-amount').value = option.dataset.amount;
        document.querySelector('#payment-date').value = option.dataset.date;
    }
});
// Choosing a bank deposit locks the payment date to the day it posted.
document.querySelectorAll('[data-deposit-date]').forEach(select => {
    const date = document.getElementById(select.dataset.depositDate);
    if (!date) return;
    const original = date.value;
    select.addEventListener('change', () => {
        const option = select.selectedOptions[0];
        date.value = option.dataset.date || original;
        date.readOnly = Boolean(option.dataset.date);
    });
});

const plaidPanel = document.querySelector('#plaid-connect');
if (plaidPanel) {
    const message = document.querySelector('#plaid-message');
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const post = async (url, body) => {
        const response = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify(body) });
        const data = await response.json();
        if (!response.ok) throw new Error(data.message || 'The bank request failed. Please try again.');
        return data;
    };
    const sdk = new Promise((resolve, reject) => {
        const script = document.createElement('script');
        script.src = 'https://cdn.plaid.com/link/v2/stable/link-initialize.js';
        script.onload = resolve;
        script.onerror = () => reject(new Error('Plaid could not load. Please refresh and try again.'));
        document.head.appendChild(script);
    });
    // Attach an error handler immediately, including when no connect button is clicked.
    sdk.catch(error => { message.textContent = error.message; });
    const open = async (update, resumeToken = null) => {
        const buttons = plaidPanel.querySelectorAll('[data-plaid-open]');
        buttons.forEach(button => { button.disabled = true; });
        try {
            await sdk;
            message.textContent = 'Opening secure bank sign-in...';
            const token = resumeToken || (await post(plaidPanel.dataset.linkUrl, { update })).link_token;
            const handler = window.Plaid.create({
                token,
                ...(resumeToken ? { receivedRedirectUri: window.location.href } : {}),
                onSuccess: async publicToken => {
                    try {
                        message.textContent = 'Saving bank connection...';
                        const result = await post(update ? plaidPanel.dataset.syncUrl : plaidPanel.dataset.exchangeUrl, update ? {} : { public_token: publicToken });
                        window.location.assign(result.redirect);
                    } catch (error) { message.textContent = error.message; buttons.forEach(button => { button.disabled = false; }); }
                },
                onExit: () => { message.textContent = 'Bank sign-in closed. You can try again whenever you are ready.'; buttons.forEach(button => { button.disabled = false; }); handler.destroy(); },
            });
            handler.open();
        } catch (error) { message.textContent = error.message; buttons.forEach(button => { button.disabled = false; }); }
    };
    plaidPanel.querySelectorAll('[data-plaid-open]').forEach(button => button.addEventListener('click', () => open(button.dataset.update === '1')));
    if (plaidPanel.dataset.resumeToken) open(plaidPanel.dataset.resumeUpdate === '1', plaidPanel.dataset.resumeToken);
}

const invoiceSelection = document.querySelector('[data-invoice-selection]');
if (invoiceSelection) {
    const boxes = [...invoiceSelection.querySelectorAll('input[name="invoice_ids[]"]:not(:disabled)')];
    const all = invoiceSelection.querySelector('[data-select-invoices]');
    const update = () => {
        const count = boxes.filter(box => box.checked).length;
        invoiceSelection.querySelector('[data-invoice-count]').textContent = count + ' selected' + (count > 200 ? ' (maximum 200 per batch)' : '');
        invoiceSelection.querySelectorAll('[data-invoice-submit]').forEach(button => { button.disabled = count === 0 || count > 200; });
        all.checked = boxes.length > 0 && count === boxes.length;
        all.indeterminate = count > 0 && count < boxes.length;
    };
    all.addEventListener('change', () => { boxes.forEach(box => { box.checked = all.checked; }); update(); });
    boxes.forEach(box => box.addEventListener('change', update));
    update();
}

// Building assistant: a chat panel that asks Claude about the portal's records.
const assistant = document.querySelector('#assistant');
if (assistant) {
    const toggle = assistant.querySelector('.assistant-toggle');
    const panel = assistant.querySelector('.assistant-panel');
    const log = assistant.querySelector('.assistant-log');
    const form = assistant.querySelector('.assistant-form');
    const input = form.querySelector('textarea');
    const submit = form.querySelector('button');
    const hint = log.querySelector('.assistant-hint');
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const headers = { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf };
    let loaded = false;

    const add = (role, text) => {
        hint.hidden = true;
        const bubble = document.createElement('p');
        bubble.className = `assistant-message ${role.split(" ").map(name => `is-${name}`).join(" ")}`;
        bubble.textContent = text;
        log.append(bubble);
        log.scrollTop = log.scrollHeight;
        return bubble;
    };
    const clear = () => { log.querySelectorAll('.assistant-message').forEach(bubble => bubble.remove()); hint.hidden = false; };
    const setOpen = open => {
        panel.hidden = !open;
        toggle.setAttribute('aria-expanded', String(open));
        if (open) input.focus(); else toggle.focus();
    };

    toggle.addEventListener('click', async () => {
        setOpen(true);
        if (loaded) return;
        loaded = true;
        try {
            const response = await fetch(assistant.dataset.url, { headers });
            const data = await response.json();
            data.messages.forEach(message => add(message.role, message.text));
            if (!data.configured) add('error', 'The assistant isn\u2019t set up yet. An administrator needs to add an Anthropic API key.');
        } catch {
            loaded = false;
        }
    });
    assistant.querySelector('.assistant-close').addEventListener('click', () => setOpen(false));
    panel.addEventListener('keydown', event => { if (event.key === 'Escape') setOpen(false); });
    assistant.querySelector('[data-assistant-reset]').addEventListener('click', async () => {
        await fetch(assistant.dataset.url, { method: 'DELETE', headers });
        clear();
        input.focus();
    });
    input.addEventListener('keydown', event => {
        if (event.key === 'Enter' && !event.shiftKey) { event.preventDefault(); form.requestSubmit(); }
    });
    form.addEventListener('submit', async event => {
        event.preventDefault();
        const question = input.value.trim();
        if (!question || submit.disabled) return;
        add('user', question);
        input.value = '';
        submit.disabled = true;
        const pending = add('assistant pending', 'Looking that up\u2026');
        try {
            const response = await fetch(assistant.dataset.url, { method: 'POST', headers, body: JSON.stringify({ question }) });
            const data = await response.json().catch(() => ({}));
            pending.remove();
            if (response.ok) add('assistant', data.answer);
            else add('error', response.status === 429 ? 'Too many questions in a short time. Please wait a few minutes.' : (data.message || 'Something went wrong. Please try again.'));
        } catch {
            pending.remove();
            add('error', 'Couldn\u2019t reach the portal. Check your connection and try again.');
        } finally {
            submit.disabled = false;
            input.focus();
        }
    });
}

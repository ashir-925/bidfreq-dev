document.querySelectorAll('[data-stripe-payment]').forEach((form) => {
    const prepare = form.querySelector('[data-prepare-payment]');
    const confirm = form.querySelector('[data-confirm-payment]');
    const check = form.querySelector('[data-check-payment]');
    const feedback = form.querySelector('[data-payment-feedback]');
    const fields = form.querySelector('[data-payment-fields]');
    const amount = form.elements.amount;
    let stripe, card, secret, busy = false;

    function message(text, tone = 'info') {
        feedback.textContent = text;
        feedback.className = 'alert alert--' + tone;
        feedback.hidden = !text;
    }

    async function run(button, label, action) {
        if (busy) return;
        busy = true;
        const spinner = window.bidFreqFeedback?.start(button, label);
        if (!spinner) button.disabled = true;
        try {
            await action();
        } finally {
            busy = false;
            if (spinner) window.bidFreqFeedback.stop(button);
            else button.disabled = false;
        }
    }

    async function request(url) {
        const response = await fetch(url, {
            method: 'POST',
            headers: { Accept: 'application/json' },
            body: new FormData(form),
            credentials: 'same-origin',
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(data.errors?.amount?.[0] || data.message || 'Payment is temporarily unavailable.');
        return data;
    }

    async function verify() {
        try {
            const result = await request(form.dataset.verifyUrl);
            if (result.status === 'completed' || result.status === 'cancelled') {
                const invoice = form.closest('article');
                if (invoice?.id) history.replaceState(null, '', '#' + invoice.id);
                window.location.reload();
                return;
            }
            if (result.status === 'failed') {
                confirm.hidden = false;
                message('The card payment failed. Check the card details or try another card.', 'danger');
                return;
            }
            if (result.status === 'none') {
                message('There is no card payment to check. Use Pay Now to start a payment.');
                return;
            }
            confirm.hidden = true;
            message('Payment pending. Check the status before trying again.');
        } catch {
            confirm.hidden = true;
            message('Payment pending. BidFreq could not confirm the result. Check the status before trying again.', 'warning');
        }
    }

    prepare.addEventListener('click', () => {
        if (!form.reportValidity() || secret) return;
        run(prepare, 'Opening card form…', async () => {
            try {
                if (!window.Stripe) throw new Error('The secure card form could not load. Refresh and try again.');
                const session = await request(form.action);
                stripe = window.Stripe(form.dataset.key);
                card = stripe.elements().create('card', { hidePostalCode: false });
                fields.hidden = false;
                card.mount(form.querySelector('[data-stripe-card]'));
                secret = session.client_secret;
                amount.readOnly = true;
                prepare.hidden = true;
                message('');
                card.focus();
            } catch (error) {
                fields.hidden = true;
                message(error.message, 'danger');
            }
        });
    });

    check?.addEventListener('click', () => run(check, 'Checking status…', verify));

    form.addEventListener('submit', (event) => {
        event.preventDefault();
        if (!secret || confirm.hidden) return;
        run(confirm, 'Confirming payment…', async () => {
            try {
                const result = await stripe.confirmCardPayment(secret, { payment_method: { card } });
                if (result.error?.type === 'validation_error') {
                    message(result.error.message || 'Check the card details and try again.', 'danger');
                    return;
                }
            } catch {
                // An interrupted browser request can still reach Stripe. Verify the intent on the server.
            }
            await verify();
        });
    });
});

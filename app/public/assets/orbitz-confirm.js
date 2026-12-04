(() => {
    if (window.OrbitzConfirm) return;

    let activeDialog = null;

    function closeDialog(result) {
        if (!activeDialog) return;
        const dialog = activeDialog;
        activeDialog = null;
        document.removeEventListener('keydown', dialog.keyHandler);
        dialog.overlay.remove();
        dialog.resolve(result);
    }

    function ask(message, title = 'Konfirmasi') {
        if (activeDialog) return Promise.resolve(false);

        return new Promise(resolve => {
            const overlay = document.createElement('div');
            overlay.className = 'orbitz-confirm-overlay';

            const box = document.createElement('div');
            box.className = 'orbitz-confirm-box';
            box.setAttribute('role', 'dialog');
            box.setAttribute('aria-modal', 'true');
            box.setAttribute('aria-labelledby', 'orbitz-confirm-title');

            const heading = document.createElement('div');
            heading.className = 'orbitz-confirm-heading';

            const icon = document.createElement('div');
            icon.className = 'orbitz-confirm-icon';
            icon.textContent = '!';
            heading.appendChild(icon);

            const titleEl = document.createElement('div');
            titleEl.className = 'orbitz-confirm-title';
            titleEl.id = 'orbitz-confirm-title';
            titleEl.textContent = title;
            heading.appendChild(titleEl);

            const messageEl = document.createElement('div');
            messageEl.className = 'orbitz-confirm-message';
            messageEl.textContent = message;

            const actions = document.createElement('div');
            actions.className = 'orbitz-confirm-actions';

            const cancel = document.createElement('button');
            cancel.type = 'button';
            cancel.className = 'orbitz-confirm-cancel';
            cancel.textContent = 'Batal';

            const ok = document.createElement('button');
            ok.type = 'button';
            ok.className = 'orbitz-confirm-ok';
            ok.textContent = 'Ya, Lanjutkan';

            actions.append(cancel, ok);
            box.append(heading, messageEl, actions);
            overlay.appendChild(box);
            document.body.appendChild(overlay);

            activeDialog = {
                overlay,
                resolve,
                keyHandler: null
            };

            cancel.addEventListener('click', () => closeDialog(false));
            ok.addEventListener('click', () => closeDialog(true));

            overlay.addEventListener('click', event => {
                if (event.target === overlay) closeDialog(false);
            });

            const keyHandler = event => {
                if (event.key === 'Escape') closeDialog(false);
                if (event.key === 'Enter' && activeDialog) {
                    closeDialog(true);
                }
            };

            activeDialog.keyHandler = keyHandler;
            document.addEventListener('keydown', keyHandler);
            cancel.focus();
        });
    }

    window.OrbitzConfirm = { ask };

    // Konfirmasi terpusat untuk form dan tombol submit.
    const bypass = new WeakSet();

    document.addEventListener('submit', async event => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement)) return;

        if (bypass.has(form)) {
            bypass.delete(form);
            return;
        }

        const submitter = event.submitter;
        const message =
            (submitter && submitter.dataset.orbitzConfirm) ||
            form.dataset.orbitzConfirm;

        if (!message) return;

        event.preventDefault();

        const accepted = await ask(message, 'Konfirmasi Tindakan');
        if (!accepted) return;

        bypass.add(form);
        if (form.requestSubmit) {
            if (submitter) form.requestSubmit(submitter);
            else form.requestSubmit();
        } else {
            bypass.delete(form);
            form.submit();
        }
    }, true);
})();

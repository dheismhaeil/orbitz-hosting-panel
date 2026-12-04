(() => {
    if (window.OrbitzToast) return;

    const icons = {
        success: '✓',
        error: '×',
        info: 'i'
    };

    function detectType(message) {
        const value = String(message).toLowerCase();

        if (/(gagal|error|tidak valid|tidak dapat|belum berhasil|failed|invalid)/i.test(value)) {
            return 'error';
        }

        if (/(berhasil|sukses|success|tersimpan|terhapus|dibuat|diperbarui|diubah)/i.test(value)) {
            return 'success';
        }

        return 'info';
    }

    function show(message, type = 'info', duration = 4500) {
        if (message === null || message === undefined || String(message).trim() === '') {
            return null;
        }

        type = ['success', 'error', 'info'].includes(type) ? type : 'info';

        let container = document.querySelector('.orbitz-toast-container');

        if (!container) {
            container = document.createElement('div');
            container.className = 'orbitz-toast-container';
            container.setAttribute('aria-live', 'polite');
            container.setAttribute('aria-atomic', 'false');
            document.body.appendChild(container);
        }

        const toast = document.createElement('div');
        toast.className = 'orbitz-toast orbitz-toast-' + type;
        toast.setAttribute('role', type === 'error' ? 'alert' : 'status');

        const icon = document.createElement('span');
        icon.className = 'orbitz-toast-icon';
        icon.textContent = icons[type];

        const content = document.createElement('div');
        content.className = 'orbitz-toast-content';
        content.textContent = String(message);

        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'orbitz-toast-close';
        close.setAttribute('aria-label', 'Tutup notifikasi');
        close.textContent = '×';

        toast.append(icon, content, close);
        container.appendChild(toast);

        let removed = false;
        let timer;

        function dismiss() {
            if (removed) return;
            removed = true;
            clearTimeout(timer);
            toast.classList.add('orbitz-toast-leave');
            toast.addEventListener('transitionend', () => toast.remove(), { once: true });
            setTimeout(() => toast.remove(), 350);
        }

        close.addEventListener('click', dismiss);

        if (duration > 0) {
            timer = setTimeout(dismiss, duration);
        }

        return { dismiss, element: toast };
    }

    window.OrbitzToast = { show };

    // Ambil pesan PHP yang dirender setelah redirect.
    document.querySelectorAll('[data-orbitz-toast]').forEach(element => {
        const message = element.getAttribute('data-orbitz-toast');
        show(message, detectType(message));
        element.remove();
    });
})();

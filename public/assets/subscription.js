(() => {
    const status = document.querySelector('[data-copy-status]');

    const renderQr = (container, value) => {
        if (typeof window.QRCode !== 'function') throw new Error('QRCode library is unavailable');
        const source = document.createElement('div');
        const qr = new window.QRCode(source, {
            text: value,
            width: 256,
            height: 256,
            colorDark: '#0b1421',
            colorLight: '#ffffff',
            correctLevel: window.QRCode.CorrectLevel.M,
        });
        const matrix = qr._oQRCode;
        const moduleCount = matrix.getModuleCount();
        const quietZone = 4;
        const moduleSize = 10;
        const canvas = document.createElement('canvas');
        canvas.width = (moduleCount + quietZone * 2) * moduleSize;
        canvas.height = canvas.width;
        canvas.setAttribute('aria-label', 'QR-код персональной ссылки подписки');
        const context = canvas.getContext('2d');
        context.fillStyle = '#ffffff';
        context.fillRect(0, 0, canvas.width, canvas.height);
        context.fillStyle = '#0b1421';
        for (let row = 0; row < moduleCount; row += 1) {
            for (let column = 0; column < moduleCount; column += 1) {
                if (matrix.isDark(row, column)) {
                    context.fillRect((column + quietZone) * moduleSize, (row + quietZone) * moduleSize, moduleSize, moduleSize);
                }
            }
        }
        const image = new Image();
        image.alt = 'QR-код персональной ссылки подписки';
        image.width = canvas.width;
        image.height = canvas.height;
        image.src = canvas.toDataURL('image/png');
        container.replaceChildren(image);
    };

    const fallbackCopy = (text) => {
        const input = document.createElement('textarea');
        input.value = text;
        input.setAttribute('readonly', '');
        input.style.position = 'fixed';
        input.style.opacity = '0';
        document.body.appendChild(input);
        input.select();
        const copied = document.execCommand('copy');
        input.remove();
        if (!copied) throw new Error('copy failed');
    };

    const copy = async (text) => {
        if (navigator.clipboard && window.isSecureContext) {
            await navigator.clipboard.writeText(text);
        } else {
            fallbackCopy(text);
        }
    };

    document.addEventListener('click', async (event) => {
        const target = event.target.closest('[data-copy-text]');
        if (!target) return;
        const label = target.querySelector('[data-copy-label]');
        try {
            await copy(target.dataset.copyText || '');
            target.classList.add('is-copied');
            const isKey = target.dataset.copyKind === 'key';
            if (label) label.textContent = 'Скопировано';
            if (status) status.textContent = isKey ? 'Ключ скопирован' : 'Доступ скопирован';
            window.setTimeout(() => {
                target.classList.remove('is-copied');
                if (label) label.textContent = 'Скопировать';
            }, 1600);
        } catch (_) {
            if (label) {
                label.textContent = 'Ошибка копирования';
                window.setTimeout(() => label.textContent = 'Скопировать', 1800);
            }
            if (status) status.textContent = 'Не удалось скопировать — выделите ссылку вручную';
        }
    });

    const dialog = document.querySelector('[data-qr-dialog]');
    const qrContainer = dialog?.querySelector('[data-qr-canvas]');
    document.querySelector('[data-qr-open]')?.addEventListener('click', (event) => {
        try {
            if (qrContainer && !qrContainer.hasChildNodes()) renderQr(qrContainer, event.currentTarget.dataset.qrText || '');
            dialog?.showModal();
        } catch (_) {
            if (qrContainer) qrContainer.textContent = 'Не удалось построить QR-код. Скопируйте ссылку вручную.';
            dialog?.showModal();
        }
    });
    dialog?.querySelector('[data-qr-close]')?.addEventListener('click', () => dialog.close());
    dialog?.addEventListener('click', (event) => {
        if (event.target === dialog) dialog.close();
    });
})();

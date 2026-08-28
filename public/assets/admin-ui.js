(() => {
    const body = document.body;
    const toggle = document.querySelector('[data-admin-nav-toggle]');
    const close = document.querySelector('[data-admin-nav-close]');
    if (!toggle) return;

    const setOpen = (open) => {
        body.classList.toggle('admin-nav-open', open);
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    };

    toggle.addEventListener('click', () => setOpen(!body.classList.contains('admin-nav-open')));
    close?.addEventListener('click', () => setOpen(false));
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') setOpen(false);
    });
    document.querySelectorAll('#admin-sidebar a').forEach((link) => link.addEventListener('click', () => setOpen(false)));
})();

(() => {
    const zone = document.querySelector('[data-update-dropzone]');
    const input = zone?.querySelector('[data-update-file]');
    const filename = zone?.querySelector('[data-update-filename]');
    if (!zone || !input || !filename) return;

    const showFile = () => {
        const file = input.files?.[0];
        zone.classList.toggle('has-file', Boolean(file));
        filename.textContent = file ? `${file.name} · ${(file.size / 1024 / 1024).toFixed(2)} МБ` : 'Файл ещё не выбран';
    };
    for (const eventName of ['dragenter', 'dragover']) {
        zone.addEventListener(eventName, (event) => {
            event.preventDefault();
            zone.classList.add('is-dragover');
        });
    }
    for (const eventName of ['dragleave', 'drop']) {
        zone.addEventListener(eventName, (event) => {
            event.preventDefault();
            zone.classList.remove('is-dragover');
        });
    }
    zone.addEventListener('drop', (event) => {
        const files = event.dataTransfer?.files;
        if (!files?.length) return;
        const transfer = new DataTransfer();
        transfer.items.add(files[0]);
        input.files = transfer.files;
        showFile();
    });
    input.addEventListener('change', showFile);
})();

(() => {
    const form = document.querySelector('[data-bulk-users-form]');
    if (!form) return;
    const rows = [...document.querySelectorAll('[data-bulk-user-checkbox]')];
    const selectAll = [...document.querySelectorAll('[data-bulk-users-select-all]')];
    const action = form.querySelector('[data-bulk-users-action]');
    const count = form.querySelector('[data-bulk-users-count]');
    const fields = [...form.querySelectorAll('[data-bulk-users-field]')];

    const updateSelection = () => {
        const selected = rows.filter((checkbox) => checkbox.checked).length;
        if (count) count.textContent = `Выбрано: ${selected}`;
        selectAll.forEach((checkbox) => {
            checkbox.checked = rows.length > 0 && selected === rows.length;
            checkbox.indeterminate = selected > 0 && selected < rows.length;
        });
    };
    const updateAction = () => {
        const selectedAction = action?.value || '';
        fields.forEach((field) => {
            const visible = field.dataset.bulkUsersField === selectedAction;
            field.hidden = !visible;
            field.querySelectorAll('input,select').forEach((input) => {
                input.disabled = !visible;
            });
        });
    };

    selectAll.forEach((checkbox) => checkbox.addEventListener('change', () => {
        rows.forEach((row) => {
            row.checked = checkbox.checked;
        });
        updateSelection();
    }));
    rows.forEach((checkbox) => checkbox.addEventListener('change', updateSelection));
    action?.addEventListener('change', updateAction);
    form.addEventListener('submit', (event) => {
        const selected = rows.filter((checkbox) => checkbox.checked).length;
        if (selected < 1 || !action?.value) {
            event.preventDefault();
            window.alert('Выберите клиентов и массовое действие.');
            return;
        }
        if (action.value === 'change_plan' && !window.confirm(`Изменить тариф для ${selected} клиентов? Старые доступы будут отозваны, а ключи созданы заново на узлах нового тарифа.`)) {
            event.preventDefault();
        }
    });
    updateSelection();
    updateAction();
})();

(() => {
    const input = document.querySelector('[data-broadcast-media-input]');
    const picker = document.querySelector('[data-broadcast-media-picker]');
    const name = document.querySelector('[data-broadcast-media-name]');
    const meta = document.querySelector('[data-broadcast-media-meta]');
    if (!input || !picker || !name || !meta) return;

    input.addEventListener('change', () => {
        const file = input.files?.[0];
        picker.classList.toggle('has-file', Boolean(file));
        name.textContent = file?.name || 'Выбрать файл';
        meta.textContent = file ? `${file.type || 'файл'} · ${(file.size / 1024 / 1024).toFixed(2)} МБ` : 'JPG, PNG, WEBP до 10 МБ или MP4 до 50 МБ';
    });
})();

(() => {
    const editor = document.querySelector('[data-broadcast-buttons-editor]');
    const list = editor?.querySelector('[data-broadcast-link-list]');
    const add = editor?.querySelector('[data-broadcast-link-add]');
    if (editor && list && add) {
        const rows = () => [...list.querySelectorAll('[data-broadcast-link-row]')];
        const syncRows = () => {
            rows().forEach((row) => {
                const remove = row.querySelector('[data-broadcast-link-remove]');
                if (remove) remove.disabled = rows().length === 1;
            });
            add.disabled = rows().length >= 8;
        };
        add.addEventListener('click', () => {
            const source = rows()[0];
            if (!source || rows().length >= 8) return;
            const row = source.cloneNode(true);
            row.querySelectorAll('input').forEach((input) => { input.value = ''; });
            list.appendChild(row);
            syncRows();
            row.querySelector('input')?.focus();
        });
        list.addEventListener('click', (event) => {
            const remove = event.target.closest('[data-broadcast-link-remove]');
            if (!remove) return;
            const row = remove.closest('[data-broadcast-link-row]');
            if (!row) return;
            if (rows().length === 1) {
                row.querySelectorAll('input').forEach((input) => { input.value = ''; });
            } else {
                row.remove();
            }
            syncRows();
        });
        syncRows();
    }

    document.querySelectorAll('[data-broadcast-action-toggle]').forEach((toggle) => {
        const fields = document.querySelector(`[data-broadcast-action-fields="${toggle.dataset.broadcastActionToggle}"]`);
        const sync = () => {
            fields?.classList.toggle('is-disabled', !toggle.checked);
            fields?.querySelectorAll('input,select').forEach((input) => { input.disabled = !toggle.checked; });
        };
        toggle.addEventListener('change', sync);
        sync();
    });

    const repeat = document.querySelector('[data-broadcast-repeat-toggle]');
    const repeatControls = document.querySelector('[data-broadcast-repeat-controls]');
    const mainAudience = document.querySelector('[data-broadcast-main-audience]');
    const channelToggle = document.querySelector('[data-broadcast-channel-toggle]');
    const channelFields = document.querySelector('[data-broadcast-channel-fields]');
    const channelInput = channelFields?.querySelector('input[name="channel_chat_id"]');
    const syncChannel = () => {
        const repeating = Boolean(repeat?.checked);
        if (repeating && channelToggle) channelToggle.checked = false;
        if (channelToggle) channelToggle.disabled = repeating;
        if (channelInput) channelInput.disabled = repeating || !channelToggle?.checked;
        channelFields?.classList.toggle('is-disabled', repeating);
    };
    const syncRepeat = () => {
        const enabled = Boolean(repeat?.checked);
        if (mainAudience) mainAudience.disabled = enabled;
        repeatControls?.classList.toggle('is-disabled', !enabled);
        repeatControls?.querySelectorAll('input,select').forEach((input) => { input.disabled = !enabled; });
        syncChannel();
    };
    repeat?.addEventListener('change', syncRepeat);
    channelToggle?.addEventListener('change', syncChannel);
    syncRepeat();
})();

(() => {
    const fallbackCopy = (text) => {
        const area = document.createElement('textarea');
        area.value = text;
        area.setAttribute('readonly', '');
        area.style.position = 'fixed';
        area.style.opacity = '0';
        document.body.appendChild(area);
        area.select();
        const copied = document.execCommand('copy');
        area.remove();
        if (!copied) throw new Error('copy failed');
    };
    const copy = async (text) => {
        if (navigator.clipboard && window.isSecureContext) {
            await navigator.clipboard.writeText(text);
            return;
        }
        fallbackCopy(text);
    };

    document.addEventListener('click', async (event) => {
        const button = event.target.closest('[data-admin-copy-text],[data-admin-copy-all]');
        if (!button) return;
        const group = button.closest('[data-admin-key-group]');
        const copyAll = button.hasAttribute('data-admin-copy-all');
        const text = copyAll
            ? [...(group?.querySelectorAll('[data-admin-copy-text]') ?? [])].map((item) => item.dataset.adminCopyText || '').filter(Boolean).join('\n')
            : button.dataset.adminCopyText || '';
        if (!text) return;

        const label = button.querySelector('[data-admin-copy-label]');
        const status = group?.querySelector('[data-admin-copy-status]');
        const originalLabel = label?.textContent || (copyAll ? 'Скопировать все ключи' : 'Скопировать');
        button.disabled = true;
        try {
            await copy(text);
            if (label) label.textContent = copyAll ? 'Все ключи скопированы' : 'Скопировано';
            if (status) status.textContent = copyAll ? 'Все ключи подписки скопированы.' : 'Ключ сервера скопирован.';
            window.setTimeout(() => {
                if (label) label.textContent = originalLabel;
                if (status) status.textContent = '';
            }, 1800);
        } catch (_) {
            if (label) label.textContent = 'Не удалось скопировать';
            if (status) status.textContent = 'Браузер запретил доступ к буферу обмена.';
            window.setTimeout(() => {
                if (label) label.textContent = originalLabel;
                if (status) status.textContent = '';
            }, 2400);
        } finally {
            button.disabled = false;
        }
    });
})();

(() => {
    document.querySelectorAll('[data-server-sort-list]').forEach((list) => {
        let dragged = null;
        const items = () => [...list.querySelectorAll('[data-server-sort-item]')];
        const clearTargets = () => items().forEach((item) => item.classList.remove('is-drag-target'));

        list.addEventListener('dragstart', (event) => {
            const item = event.target.closest('[data-server-sort-item]');
            if (!item) return;
            dragged = item;
            item.classList.add('is-dragging');
            event.dataTransfer.effectAllowed = 'move';
            event.dataTransfer.setData('text/plain', item.dataset.inboundId || '');
        });
        list.addEventListener('dragover', (event) => {
            if (!dragged) return;
            event.preventDefault();
            const target = event.target.closest('[data-server-sort-item]');
            if (!target || target === dragged) return;
            clearTargets();
            target.classList.add('is-drag-target');
            const rect = target.getBoundingClientRect();
            list.insertBefore(dragged, event.clientY < rect.top + rect.height / 2 ? target : target.nextSibling);
        });
        list.addEventListener('drop', (event) => event.preventDefault());
        list.addEventListener('dragend', () => {
            dragged?.classList.remove('is-dragging');
            dragged = null;
            clearTargets();
        });

        list.querySelectorAll('.server-drag-handle').forEach((handle) => {
            let touchItem = null;
            handle.addEventListener('pointerdown', (event) => {
                if (event.pointerType === 'mouse') return;
                touchItem = handle.closest('[data-server-sort-item]');
                if (!touchItem) return;
                event.preventDefault();
                handle.setPointerCapture(event.pointerId);
                touchItem.classList.add('is-dragging');
            });
            handle.addEventListener('pointermove', (event) => {
                if (!touchItem) return;
                event.preventDefault();
                const target = document.elementFromPoint(event.clientX, event.clientY)?.closest('[data-server-sort-item]');
                if (!target || target.parentElement !== list || target === touchItem) return;
                const rect = target.getBoundingClientRect();
                list.insertBefore(touchItem, event.clientY < rect.top + rect.height / 2 ? target : target.nextSibling);
            });
            const finishTouch = () => {
                touchItem?.classList.remove('is-dragging');
                touchItem = null;
                clearTargets();
            };
            handle.addEventListener('pointerup', finishTouch);
            handle.addEventListener('pointercancel', finishTouch);
            handle.addEventListener('keydown', (event) => {
                if (!['ArrowUp', 'ArrowDown'].includes(event.key)) return;
                const item = handle.closest('[data-server-sort-item]');
                if (!item) return;
                event.preventDefault();
                if (event.key === 'ArrowUp' && item.previousElementSibling) {
                    list.insertBefore(item, item.previousElementSibling);
                } else if (event.key === 'ArrowDown' && item.nextElementSibling) {
                    list.insertBefore(item.nextElementSibling, item);
                }
                handle.focus();
            });
        });
    });
})();

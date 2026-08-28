(() => {
    'use strict';

    const chat = document.querySelector('[data-ticket-chat]');
    if (!chat) return;

    const role = chat.dataset.role || 'user';
    const feedUrl = chat.dataset.feedUrl || '';
    const form = document.querySelector('[data-ticket-chat-form]');
    const input = form?.querySelector('[data-ticket-message]');
    const replyInput = form?.querySelector('[data-reply-input]');
    const replyPreview = form?.querySelector('[data-reply-preview]');
    const replySender = form?.querySelector('[data-reply-preview-sender]');
    const replyBody = form?.querySelector('[data-reply-preview-body]');
    const errorBox = form?.querySelector('[data-ticket-error]');
    const statusNode = document.querySelector('[data-ticket-status]');
    const loadOlderButton = chat.querySelector('[data-ticket-load-older]');
    let loading = false;
    let loadingOlder = false;
    let lastId = 0;
    let beforeCursor = Number(chat.dataset.beforeCursor || 0);

    const messageNodes = () => Array.from(chat.querySelectorAll('[data-message-id]'));
    const syncLastId = () => {
        for (const node of messageNodes()) lastId = Math.max(lastId, Number(node.dataset.messageId || 0));
    };
    const nearBottom = () => chat.scrollHeight - chat.scrollTop - chat.clientHeight < 140;
    const scrollBottom = (smooth = false) => chat.scrollTo({top: chat.scrollHeight, behavior: smooth ? 'smooth' : 'auto'});
    const labelFor = (type, fallback) => {
        if (role === 'user' && type === 'user') return 'Вы';
        return fallback || (type === 'operator' ? 'Поддержка' : type === 'system' ? 'Система' : 'Клиент');
    };
    const formatDate = (value) => {
        const date = new Date(String(value || '').replace(' ', 'T'));
        return Number.isNaN(date.getTime())
            ? String(value || '')
            : new Intl.DateTimeFormat('ru-RU', {day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit'}).format(date);
    };
    const truncate = (value, size = 180) => String(value || '').length > size ? `${String(value).slice(0, size)}…` : String(value || '');

    const syncVersion = (version) => {
        const normalized = Number(version);
        if (!Number.isInteger(normalized) || normalized < 0) return;
        document.querySelectorAll('[data-ticket-version-input]').forEach((node) => { node.value = String(normalized); });
        const label = document.querySelector('[data-ticket-version-label]');
        if (label) label.textContent = String(normalized);
    };

    const renderMessage = (message, prepend = false) => {
        if (chat.querySelector(`[data-message-id="${Number(message.id)}"]`)) return null;
        const mine = role === 'admin' ? message.sender_type === 'operator' : message.sender_type === 'user';
        const system = message.sender_type === 'system';
        const article = document.createElement('article');
        article.className = `ticket-chat-message ${mine ? 'ticket-chat-message--mine' : system ? 'ticket-chat-message--system' : 'ticket-chat-message--other'}`;
        article.dataset.messageId = String(message.id);
        article.dataset.messageBody = String(message.body || '');
        article.dataset.messageSender = labelFor(message.sender_type, message.sender_label);

        const bubble = document.createElement('div');
        bubble.className = 'ticket-bubble';
        if (message.reply_to_message_id) {
            const quote = document.createElement('button');
            quote.type = 'button';
            quote.className = 'ticket-quote';
            quote.dataset.scrollMessage = String(message.reply_to_message_id);
            const strong = document.createElement('strong');
            strong.textContent = labelFor(message.reply_sender_type, message.reply_sender_label);
            const span = document.createElement('span');
            span.textContent = truncate(message.reply_body);
            quote.append(strong, span);
            bubble.append(quote);
        }
        const meta = document.createElement('div');
        meta.className = 'ticket-message-meta';
        meta.textContent = `${labelFor(message.sender_type, message.sender_label)} · ${formatDate(message.created_at)}`;
        const body = document.createElement('div');
        body.className = 'ticket-message-body';
        body.textContent = String(message.body || '');
        bubble.append(meta, body);
        if (!system && form && !form.hidden) {
            const reply = document.createElement('button');
            reply.type = 'button';
            reply.className = 'ticket-reply-button';
            reply.dataset.replyMessage = String(message.id);
            reply.textContent = '↩ Ответить';
            bubble.append(reply);
        }
        article.append(bubble);
        if (prepend) {
            const firstMessage = chat.querySelector('[data-message-id]');
            if (firstMessage) chat.insertBefore(article, firstMessage);
            else chat.append(article);
        } else {
            chat.append(article);
        }
        return article;
    };

    const clearReply = () => {
        if (replyInput) replyInput.value = '0';
        if (replyPreview) replyPreview.hidden = true;
        if (replySender) replySender.textContent = '';
        if (replyBody) replyBody.textContent = '';
    };
    const selectReply = (id) => {
        const target = chat.querySelector(`[data-message-id="${Number(id)}"]`);
        if (!target || !replyInput || !replyPreview) return;
        replyInput.value = String(id);
        replySender.textContent = target.dataset.messageSender || 'Сообщение';
        replyBody.textContent = truncate(target.dataset.messageBody, 220);
        replyPreview.hidden = false;
        input?.focus();
    };
    const showError = (message = '') => {
        if (!errorBox) return;
        errorBox.textContent = message;
        errorBox.hidden = message === '';
    };
    const handleClosed = (status) => {
        if (status !== 'closed' || !form) return;
        form.hidden = true;
        const closeForm = document.querySelector('.ticket-close-form');
        if (closeForm) closeForm.hidden = true;
        chat.querySelectorAll('[data-reply-message]').forEach((button) => button.remove());
        if (!document.querySelector('.ticket-closed-note')) {
            const note = document.createElement('div');
            note.className = 'ticket-closed-note';
            note.textContent = '✅ Диалог закрыт';
            chat.parentElement?.append(note);
        }
    };

    const refresh = async () => {
        if (loading || !feedUrl || document.hidden) return;
        loading = true;
        try {
            const keepBottom = nearBottom();
            const response = await fetch(`${feedUrl}?after=${lastId}`, {headers: {'Accept': 'application/json'}, credentials: 'same-origin'});
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.error || 'Не удалось обновить чат');
            for (const message of data.messages || []) {
                renderMessage(message);
                lastId = Math.max(lastId, Number(message.id || 0));
            }
            if (statusNode) {
                statusNode.textContent = data.status_label || data.status;
                statusNode.className = `status ${data.status || ''}`;
            }
            syncVersion(data.version);
            handleClosed(data.status);
            if (keepBottom && (data.messages || []).length) scrollBottom(true);
            showError();
        } catch (error) {
            showError(error instanceof Error ? error.message : 'Ошибка обновления чата');
        } finally {
            loading = false;
        }
    };

    const loadOlder = async () => {
        if (loadingOlder || !feedUrl || beforeCursor < 1) return;
        loadingOlder = true;
        if (loadOlderButton) loadOlderButton.disabled = true;
        showError();
        try {
            const oldHeight = chat.scrollHeight;
            const response = await fetch(`${feedUrl}?before=${beforeCursor}`, {headers: {'Accept': 'application/json'}, credentials: 'same-origin'});
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.error || 'Не удалось загрузить историю');
            const older = Array.from(data.messages || []).reverse();
            for (const message of older) renderMessage(message, true);
            beforeCursor = Number(data.before_cursor || beforeCursor);
            chat.dataset.beforeCursor = String(beforeCursor);
            chat.dataset.hasOlder = data.has_older ? '1' : '0';
            if (loadOlderButton) loadOlderButton.hidden = !data.has_older;
            chat.scrollTop += chat.scrollHeight - oldHeight;
            syncVersion(data.version);
        } catch (error) {
            showError(error instanceof Error ? error.message : 'Ошибка загрузки истории');
        } finally {
            loadingOlder = false;
            if (loadOlderButton) loadOlderButton.disabled = false;
        }
    };

    chat.addEventListener('click', (event) => {
        const reply = event.target.closest('[data-reply-message]');
        if (reply) selectReply(reply.dataset.replyMessage);
        const quote = event.target.closest('[data-scroll-message]');
        if (quote) {
            const target = chat.querySelector(`[data-message-id="${Number(quote.dataset.scrollMessage)}"]`);
            target?.scrollIntoView({behavior: 'smooth', block: 'center'});
            target?.classList.add('ticket-message-highlight');
            window.setTimeout(() => target?.classList.remove('ticket-message-highlight'), 1300);
        }
    });
    form?.querySelector('[data-reply-clear]')?.addEventListener('click', clearReply);
    loadOlderButton?.addEventListener('click', loadOlder);
    form?.querySelector('[data-ticket-template]')?.addEventListener('change', (event) => {
        const option = event.target.selectedOptions?.[0];
        if (input && option?.dataset.body) {
            input.value = option.dataset.body;
            input.focus();
        }
    });
    form?.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (form.dataset.sending === '1') return;
        form.dataset.sending = '1';
        showError();
        const button = form.querySelector('[type="submit"]');
        if (button) button.disabled = true;
        try {
            const response = await fetch(form.action, {
                method: 'POST',
                body: new FormData(form),
                headers: {'Accept': 'application/json'},
                credentials: 'same-origin',
            });
            const data = await response.json();
            syncVersion(data.version);
            if (!response.ok || !data.ok) throw new Error(data.error || 'Не удалось отправить сообщение');
            if (input) input.value = '';
            const template = form.querySelector('[data-ticket-template]');
            if (template) template.value = '0';
            clearReply();
            await refresh();
            scrollBottom(true);
        } catch (error) {
            showError(error instanceof Error ? error.message : 'Ошибка отправки');
        } finally {
            form.dataset.sending = '0';
            if (button) button.disabled = false;
        }
    });

    syncLastId();
    scrollBottom();
    window.setInterval(refresh, 3000);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });
})();

<?php use Vpn\Cabinet\Core\Web; ?>
<section class="page"><div class="container auth-grid">
    <div class="card auth-card">
        <div class="eyebrow">Одноразовая ссылка</div>
        <h1>Подтвердите вход</h1>
        <?php if ($preview !== null): ?>
            <p class="muted">Браузер войдёт в профиль <?= Web::escape($preview['display']) ?>. Продолжайте, только если вы сами запросили ссылку в Telegram-боте.</p>
            <form class="stack" method="post" action="/auth/tg/<?= rawurlencode((string) $token) ?>">
                <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
                <button class="button" type="submit">Войти в кабинет</button>
                <a class="button secondary" href="/login">Отмена</a>
            </form>
        <?php else: ?>
            <p class="muted">Ссылка недействительна, истекла или уже была использована.</p>
            <a class="button secondary" href="/login">Вернуться ко входу</a>
        <?php endif; ?>
    </div>
</div></section>

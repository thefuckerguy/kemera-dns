<?php use Vpn\Cabinet\Core\Web; ?>
<section class="page"><div class="container auth-grid">
    <div class="card auth-card">
        <div class="eyebrow">Личный кабинет</div>
        <h1>Войти по email</h1>
        <form class="stack" method="post" action="/login/email">
            <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
            <label>Email<input class="field" type="email" name="email" value="<?= Web::escape(Web::old('email')) ?>" autocomplete="email" required></label>
            <label>Пароль<input class="field" type="password" name="password" autocomplete="current-password" required></label>
            <button class="button" type="submit">Войти</button>
        </form>
        <div class="auth-links"><a href="/password/forgot">Восстановить пароль</a><span>·</span><a href="/register">Зарегистрироваться</a></div>
    </div>
    <div class="card auth-card auth-telegram-card">
        <div class="eyebrow">Telegram</div>
        <h2>Войти без пароля</h2>
        <p class="muted">Откройте бота, нажмите «Личный кабинет» и перейдите по одноразовой ссылке.</p>
        <?php if ($botUsername): ?><a class="button secondary" href="https://t.me/<?= Web::escape($botUsername) ?>?start=web">Открыть @<?= Web::escape($botUsername) ?></a><?php else: ?><div class="flash warning">Telegram-бот ещё не настроен.</div><?php endif; ?>
    </div>
</div></section>

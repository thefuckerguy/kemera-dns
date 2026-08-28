<?php use Vpn\Cabinet\Core\Config; use Vpn\Cabinet\Core\Web; ?>
<div class="login-card">
    <div class="admin-brand"><i></i><?= Web::escape(Config::get('app.name')) ?></div>
    <h1>Второй фактор</h1>
    <p class="muted">Введите 6-значный код приложения-аутентификатора или один recovery-код для @<?= Web::escape($admin['username']) ?>.</p>
    <form class="stack" method="post" action="/admin/login/2fa">
        <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
        <label>Одноразовый код<input class="field" name="code" inputmode="text" autocomplete="one-time-code" maxlength="32" required autofocus></label>
        <button class="button">Подтвердить вход</button>
    </form>
</div>

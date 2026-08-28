<?php use Vpn\Cabinet\Core\Web; ?>
<section class="page"><div class="container"><div class="card auth-card auth-card-single">
    <div class="eyebrow">Подтверждение</div><h1>Проверьте почту</h1>
    <p class="muted">Код отправлен на <strong><?= Web::escape($email) ?></strong> и действует 15 минут.</p>
    <form class="stack" method="post" action="/register/verify">
        <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
        <label>Код из письма<input class="field verification-code" name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required autofocus></label>
        <button class="button" type="submit">Подтвердить email</button>
    </form>
    <a class="button secondary" href="/register">Изменить email или повторить</a>
</div></div></section>

<?php use Vpn\Cabinet\Core\Web; ?>
<section class="page"><div class="container">
    <div class="card auth-card auth-card-single">
        <div class="eyebrow">Безопасный вход</div>
        <h2>Восстановить пароль</h2>
        <p class="muted">Введите email аккаунта и выберите, куда отправить одноразовый код.</p>
        <form class="stack" method="post" action="/password/forgot">
            <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
            <label>Email<input class="field" type="email" name="email" value="<?= Web::escape(Web::old('email')) ?>" autocomplete="email" required autofocus></label>
            <fieldset class="auth-channel-choice">
                <legend>Получить код</legend>
                <label><input type="radio" name="channel" value="email" <?= Web::old('channel', 'email') === 'email' ? 'checked' : '' ?>><span><strong>На почту</strong><small>На подтверждённый email аккаунта</small></span></label>
                <label><input type="radio" name="channel" value="telegram" <?= Web::old('channel') === 'telegram' ? 'checked' : '' ?>><span><strong>В Telegram</strong><small>Если Telegram привязан к этому аккаунту</small></span></label>
            </fieldset>
            <button class="button" type="submit">Отправить код</button>
        </form>
        <p class="muted auth-back-link"><a href="/login">Вернуться ко входу</a></p>
    </div>
</div></section>

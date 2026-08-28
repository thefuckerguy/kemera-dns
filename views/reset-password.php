<?php use Vpn\Cabinet\Core\Web; ?>
<section class="page"><div class="container">
    <div class="card auth-card auth-card-single">
        <div class="eyebrow">Безопасный вход</div>
        <h2>Задать новый пароль</h2>
        <p class="muted">Введите email, шестизначный код и новый пароль. Код действует 15 минут.</p>
        <form class="stack" method="post" action="/password/reset">
            <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
            <label>Email<input class="field" type="email" name="email" value="<?= Web::escape(Web::old('email', $email)) ?>" autocomplete="email" required></label>
            <label>Код<input class="field verification-code" name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required autofocus></label>
            <label>Новый пароль <small>не менее 10 символов</small><input class="field" type="password" name="password" minlength="10" autocomplete="new-password" required></label>
            <label>Повторите пароль<input class="field" type="password" name="password_confirmation" minlength="10" autocomplete="new-password" required></label>
            <button class="button" type="submit">Сохранить новый пароль</button>
        </form>
        <div class="auth-links"><a href="/password/forgot">Отправить новый код</a><span>·</span><a href="/login">Вернуться ко входу</a></div>
    </div>
</div></section>

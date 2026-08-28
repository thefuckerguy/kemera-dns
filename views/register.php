<?php use Vpn\Cabinet\Core\Web; ?>
<section class="page"><div class="container"><div class="card auth-card auth-card-single">
    <div class="eyebrow">Новый аккаунт</div><h1>Регистрация</h1>
    <p class="muted">Мы отправим на почту код из 6 цифр.</p>
    <form class="stack" method="post" action="/register">
        <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
        <label>Имя<input class="field" name="name" maxlength="120" value="<?= Web::escape(Web::old('name')) ?>" autocomplete="name" required></label>
        <label>Email<input class="field" type="email" name="email" maxlength="190" value="<?= Web::escape(Web::old('email')) ?>" autocomplete="email" required></label>
        <label>Пароль <small>не менее 10 символов</small><input class="field" type="password" name="password" minlength="10" autocomplete="new-password" required></label>
        <label>Повторите пароль<input class="field" type="password" name="password_confirmation" minlength="10" autocomplete="new-password" required></label>
        <button class="button" type="submit">Получить код</button>
    </form>
    <p class="muted">Уже есть аккаунт? <a href="/login"><strong>Войти</strong></a></p>
</div></div></section>

<?php use Vpn\Cabinet\Core\Web; ?>
<div class="panel-head">
    <h1>Новый пользователь</h1>
    <a class="button secondary" href="/admin/users">Назад</a>
</div>
<form class="panel form-grid" method="post">
    <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
    <label>Telegram ID
        <input class="field" inputmode="numeric" pattern="[1-9][0-9]{4,14}" name="telegram_id" value="<?= Web::escape(Web::old('telegram_id')) ?>" required>
    </label>
    <label>Telegram username
        <input class="field" name="username" value="<?= Web::escape(Web::old('username')) ?>" placeholder="username без @">
    </label>
    <label>Имя
        <input class="field" maxlength="120" name="first_name" value="<?= Web::escape(Web::old('first_name')) ?>">
    </label>
    <label>Фамилия
        <input class="field" maxlength="120" name="last_name" value="<?= Web::escape(Web::old('last_name')) ?>">
    </label>
    <label>Email для связи и чека
        <input class="field" type="email" name="email" value="<?= Web::escape(Web::old('email')) ?>">
    </label>
    <label>Тег
        <input class="field" maxlength="120" name="tag" value="<?= Web::escape(Web::old('tag')) ?>" placeholder="Например: VIP, партнер, тест">
    </label>
    <div class="wide help">Telegram ID нужен для связи с ботом и входа пользователя в личный кабинет.</div>
    <div class="wide"><button class="button">Создать пользователя</button></div>
</form>

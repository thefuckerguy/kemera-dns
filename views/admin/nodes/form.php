<?php

use Vpn\Cabinet\Core\Web;

$value = static fn (string $key, mixed $default = ''): string => Web::escape(Web::old($key, $node[$key] ?? $default));
?>
<div class="panel-head">
    <h1><?= $node ? 'Узел ' . $value('name') : 'Новый узел' ?></h1>
    <a class="button secondary" href="/admin/nodes">Назад</a>
</div>

<form class="panel form-grid" method="post">
    <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
    <label>Название
        <input class="field" name="name" value="<?= $value('name') ?>" required>
    </label>
    <label>Режим API
        <select name="api_mode">
            <?php $apiMode = (string) Web::old('api_mode', $node['api_mode'] ?? 'auto'); ?>
            <option value="auto" <?= $apiMode === 'auto' ? 'selected' : '' ?>>Авто</option>
            <option value="token" <?= $apiMode === 'token' ? 'selected' : '' ?>>Bearer API token</option>
            <option value="login" <?= $apiMode === 'login' ? 'selected' : '' ?>>Логин и пароль</option>
        </select>
    </label>
    <label class="wide">URL панели с base path
        <input class="field" type="url" name="base_url" placeholder="https://node.example.com/secret-path" value="<?= $value('base_url') ?>" required>
    </label>
    <?php if (($node['auth_state'] ?? 'ready') === 'reauth_required'): ?>
        <div class="wide help"><strong>Требуется повторная авторизация.</strong> Authority узла изменён, поэтому прежние credentials удалены и узел отключён. Введите новый token или полную пару логин/пароль.</div>
    <?php endif; ?>
    <label class="wide">API token (оставьте пустым, чтобы не менять)
        <input class="field" type="password" name="api_token" autocomplete="new-password">
    </label>
    <label>Логин 3X‑UI
        <input class="field" name="username" autocomplete="off" placeholder="Оставьте пустым, чтобы не менять">
    </label>
    <label>Пароль 3X‑UI
        <input class="field" type="password" name="password" autocomplete="new-password">
    </label>
    <label class="wide">URL подписки 3X‑UI · необязательно
        <input class="field" name="subscription_url_template" value="<?= $value('subscription_url_template') ?>" placeholder="Оставьте пустым для автоопределения">
    </label>
    <div class="wide help">DNS Cabinet автоматически читает из 3X‑UI реальные <code>subURI</code>, <code>subDomain</code>, <code>subPort</code> и <code>subPath</code>. Ручной URL нужен только для reverse proxy или старой версии 3X‑UI; он должен вести на отдельный Subscription server и содержать <code>{subId}</code>. Доступна также переменная <code>{email}</code>.</div>
    <label>Flow для всех клиентов узла
        <?php $vpnFlow = (string) Web::old('vpn_flow', $node['vpn_flow'] ?? ''); ?>
        <select name="vpn_flow">
            <option value="" <?= $vpnFlow === '' ? 'selected' : '' ?>>Не задавать автоматически</option>
            <option value="xtls-rprx-vision" <?= $vpnFlow === 'xtls-rprx-vision' ? 'selected' : '' ?>>xtls-rprx-vision</option>
        </select>
        <small>При сохранении значение сразу применяется ко всем действующим клиентам этого узла. Для Hysteria и других протоколов обычно оставляют пустым.</small>
    </label>
    <input type="hidden" name="verify_tls" value="1">
    <label>Private CA · необязательно
        <input class="field" name="tls_ca_file" value="<?= $value('tls_ca_file') ?>" placeholder="company-root-ca.pem">
        <small>Только имя PEM-файла из <code>resources/certs/private/</code>. SNI и проверка hostname сохраняются.</small>
    </label>
    <div class="help">HTTPS и проверка TLS обязательны. HTTP и отключение проверки сертификата недоступны в production.</div>
    <label class="checkbox"><input type="checkbox" name="is_active" <?= Web::hasOldInput() ? (Web::old('is_active', '') !== '' ? 'checked' : '') : (!isset($node) || (int) $node['is_active'] ? 'checked' : '') ?>> Узел активен</label>
    <div class="wide actions"><button class="button">Сохранить</button></div>
</form>

<?php if ($node): ?>
    <section class="panel">
        <div class="panel-head">
            <div>
                <h2>Соединение и серверы</h2>
                <p class="muted"><?= Web::escape($node['last_check_message']) ?></p>
            </div>
            <div class="actions">
                <form method="post" action="/admin/nodes/<?= (int) $node['id'] ?>/test">
                    <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
                    <button class="button secondary">Проверить API</button>
                </form>
                <form method="post" action="/admin/nodes/<?= (int) $node['id'] ?>/sync-inbounds">
                    <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
                    <button class="button">Загрузить серверы из 3X‑UI</button>
                </form>
            </div>
        </div>
        <div class="help">DNS Cabinet загружает inbound из 3X‑UI. Публичное название изменяет только подпись сервера в выдаваемой подписке и не переименовывает inbound на узле.</div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <div>
                <h2>Серверы из 3X‑UI</h2>
                <p class="muted">Найдено: <?= count($inbounds) ?></p>
            </div>
        </div>
        <?php if ($inbounds === []): ?>
            <div class="help">Список пока пуст. Сначала нажмите «Загрузить серверы из 3X‑UI».</div>
        <?php else: ?>
            <form method="post" action="/admin/nodes/<?= (int) $node['id'] ?>/inbound-names" class="stack">
                <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>ID</th><th>Название в 3X‑UI</th><th>Протокол</th><th>Порт</th><th>Название в подписке</th><th>Статус</th></tr></thead>
                        <tbody>
                        <?php foreach ($inbounds as $inbound): ?>
                            <tr>
                                <td><?= (int) $inbound['inbound_id'] ?></td>
                                <td><strong><?= Web::escape($inbound['source_name']) ?></strong></td>
                                <td><?= Web::escape(strtoupper((string) $inbound['protocol'])) ?></td>
                                <td><?= (int) $inbound['port'] ?></td>
                                <td><input class="field compact" maxlength="255" name="display_names[<?= (int) $inbound['inbound_id'] ?>]" value="<?= Web::escape($inbound['display_name']) ?>" placeholder="<?= Web::escape($inbound['source_name']) ?>"></td>
                                <td><span class="status <?= (int) $inbound['is_available'] ? 'active' : 'canceled' ?>"><?= (int) $inbound['is_available'] ? 'доступен' : 'не найден' ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="actions"><button class="button">Сохранить названия</button></div>
            </form>
        <?php endif; ?>
    </section>
<?php endif; ?>

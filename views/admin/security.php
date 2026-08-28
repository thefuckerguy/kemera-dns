<?php

use Vpn\Cabinet\Core\Web;

$activeOtherSessions = array_values(array_filter($sessions, static fn (array $session): bool => $session['is_active'] && !$session['is_current']));
?>
<div class="panel-head"><div><div class="eyebrow">Admin security platform</div><h1>Безопасность аккаунта</h1><p class="muted">Управляемые сессии, TOTP, recovery и step-up для рискованных действий.</p></div></div>

<?php if ($recoveryCodes !== []): ?>
<section class="panel">
    <h2>Новые recovery-коды</h2>
    <p class="help">Показываются один раз. Сохраните офлайн; каждый код можно использовать только один раз.</p>
    <div class="security-recovery-codes"><?php foreach ($recoveryCodes as $code): ?><code><?= Web::escape($code) ?></code><?php endforeach; ?></div>
</section>
<?php endif; ?>

<section class="panel" id="step-up">
    <div class="panel-head"><div><h2>Step-up authentication</h2><p class="muted">Статус: <span class="status <?= $hasStepUp ? 'active' : 'pending' ?>"><?= $hasStepUp ? 'подтверждено' : 'требуется подтверждение' ?></span></p></div></div>
    <form class="form-grid" method="post" action="/admin/security/step-up">
        <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
        <label>Текущий пароль<input class="field" type="password" name="current_password" autocomplete="current-password" required></label>
        <label>TOTP или recovery-код<?php if (!$mfaEnabled): ?> <span class="muted">(не требуется до включения TOTP)</span><?php endif; ?><input class="field" name="mfa_code" autocomplete="one-time-code" <?= $mfaEnabled ? 'required' : '' ?>></label>
        <div class="actions wide"><button class="button">Подтвердить личность</button></div>
    </form>
</section>

<div class="two-col security-grid">
    <section class="panel">
        <div class="panel-head"><div><h2>Двухфакторная аутентификация</h2><p class="muted">TOTP сегодня; модель MFA уже допускает отдельный WebAuthn method type.</p></div><span class="status <?= $mfaEnabled ? 'active' : 'pending' ?>"><?= $mfaEnabled ? 'включена' : 'не настроена' ?></span></div>
        <?php if ($pendingTotp): ?>
            <div class="stack">
                <div class="help">Добавьте secret в authenticator и подтвердите текущим кодом до <?= Web::escape($pendingTotp['expires_at']) ?>.</div>
                <label>Secret<code class="security-secret"><?= Web::escape($pendingTotp['secret']) ?></code></label>
                <label>Provisioning URI<textarea class="field" readonly><?= Web::escape($pendingTotp['provisioning_uri']) ?></textarea></label>
                <form class="actions" method="post" action="/admin/security/2fa/totp/confirm"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><input class="field" name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" placeholder="000000" required><button class="button">Подтвердить TOTP</button></form>
            </div>
        <?php else: ?>
            <form method="post" action="/admin/security/2fa/totp/start"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><button class="button" <?= !$hasStepUp ? 'disabled' : '' ?>><?= $mfaEnabled ? 'Заменить TOTP' : 'Настроить TOTP' ?></button></form>
        <?php endif; ?>
        <?php if ($mfaEnabled): ?>
            <dl class="preview-details"><div><dt>Доступно recovery-кодов</dt><dd><?= (int) $recoverySummary['available'] ?></dd></div><div><dt>Использовано</dt><dd><?= (int) $recoverySummary['used'] ?></dd></div></dl>
            <div class="actions">
                <form method="post" action="/admin/security/2fa/recovery/regenerate"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><button class="button secondary" <?= !$hasStepUp ? 'disabled' : '' ?>>Заменить recovery-коды</button></form>
                <form method="post" action="/admin/security/2fa/disable" onsubmit="return confirm('Отключить 2FA и отозвать остальные сессии?')"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><button class="button danger" <?= !$hasStepUp ? 'disabled' : '' ?>>Отключить 2FA</button></form>
            </div>
        <?php endif; ?>
    </section>

    <section class="panel">
        <h2>Management API contract</h2>
        <p class="muted">HTTP API не открыт и ключи не выдаются. Зафиксирована только модель для согласования consumers/use cases.</p>
        <dl class="preview-details"><div><dt>Версия</dt><dd><?= Web::escape($apiContract['version']) ?></dd></div><div><dt>Максимальный TTL</dt><dd><?= (int) ($apiContract['max_ttl_seconds'] / 86400) ?> дней</dd></div><div><dt>Rate limit ceiling</dt><dd><?= (int) $apiContract['max_rate_limit'] ?>/мин</dd></div></dl>
        <div class="security-scopes"><?php foreach ($apiContract['scopes'] as $scope): ?><code><?= Web::escape($scope) ?></code><?php endforeach; ?></div>
        <p class="help">Модель хранит только key hash, expiry, scopes, rotation/revocation state, rate-limit buckets и idempotency request hash.</p>
    </section>
</div>

<section class="panel">
    <div class="panel-head"><div><h2>Сессии администратора</h2><p class="muted">IP сокращён до network prefix, User-Agent — до семейства и SHA-256 metadata.</p></div><?php if ($activeOtherSessions !== []): ?><form method="post" action="/admin/security/sessions/revoke-others"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><button class="button danger" <?= !$hasStepUp ? 'disabled' : '' ?>>Отозвать все остальные</button></form><?php endif; ?></div>
    <div class="table-wrap"><table><thead><tr><th>Сессия</th><th>Создана / активность</th><th>Истекает</th><th>Metadata</th><th>Статус</th><th></th></tr></thead><tbody>
    <?php foreach ($sessions as $session): ?><tr>
        <td><code><?= Web::escape(substr((string) $session['id'], 0, 8)) ?></code><?= $session['is_current'] ? '<small class="muted">текущая</small>' : '' ?></td>
        <td><?= Web::escape($session['created_at']) ?><small class="muted">last: <?= Web::escape($session['last_activity_at']) ?></small></td>
        <td><small>idle: <?= Web::escape($session['idle_expires_at']) ?></small><small>absolute: <?= Web::escape($session['absolute_expires_at']) ?></small></td>
        <td><?= Web::escape($session['ip_prefix'] ?: '—') ?><small class="muted"><?= Web::escape($session['user_agent_label'] ?: 'unknown client') ?></small></td>
        <td><span class="status <?= $session['is_active'] ? 'active' : 'canceled' ?>"><?= $session['is_active'] ? 'активна' : ($session['revoked_at'] ? 'отозвана' : 'истекла') ?></span></td>
        <td><?php if ($session['is_active'] && !$session['is_current']): ?><form method="post" action="/admin/security/sessions/<?= Web::escape($session['id']) ?>/revoke"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><button class="button secondary small">Отозвать</button></form><?php endif; ?></td>
    </tr><?php endforeach; ?>
    </tbody></table></div>
</section>

<?php use Vpn\Cabinet\Core\Web; ?>
<div class="panel-head"><div><h1>Обновление системы</h1><p class="muted">Установленная версия <?= Web::escape($version) ?></p></div></div>
<section class="panel">
    <div class="panel-head"><div><h2>Release identity</h2><p class="muted">Application release и bundled schema имеют разные monotonic версии.</p></div><span class="tag">schema <?= Web::escape((string) $release['schema_version']) ?></span></div>
    <dl class="preview-details">
        <div><dt>App version</dt><dd><?= Web::escape((string) $release['app_version']) ?></dd></div>
        <div><dt>Schema version</dt><dd><?= Web::escape((string) $release['schema_version']) ?></dd></div>
        <div><dt>Build</dt><dd><?= Web::escape((string) $release['build_timestamp']) ?></dd></div>
        <div><dt>Commit</dt><dd><code><?= Web::escape((string) ($release['commit_sha'] ?? 'history unavailable')) ?></code></dd></div>
        <div><dt>Git state</dt><dd><?= Web::escape((string) $release['git_state']) ?></dd></div>
        <div><dt>Manifest</dt><dd><code><?= Web::escape((string) $release['manifest_digest']) ?></code></dd></div>
    </dl>
</section>
<section class="panel update-upload-panel">
    <div class="panel-head"><div><h2>Загрузить обновление</h2><p class="muted">Подписанный Ed25519 ZIP‑пакет VPN Cabinet.</p></div><span class="tag">v<?= Web::escape($version) ?></span></div>
    <?php if (!$keyringConfigured): ?>
        <div class="notice error">Внешний public-key keyring не найден. Установка обновлений будет отклонена до его безопасного provisioning вне каталога приложения.</div>
    <?php endif; ?>
    <?php if ($admin['role'] === 'owner'): ?>
        <form class="stack" method="post" enctype="multipart/form-data" data-update-upload-form>
            <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
            <label class="update-dropzone" data-update-dropzone>
                <input type="file" name="update_zip" accept=".zip,application/zip" required data-update-file>
                <span class="update-dropzone-icon"><i class="ph ph-file-zip" aria-hidden="true"></i></span>
                <strong>Перетащите ZIP‑архив сюда</strong>
                <span>или нажмите, чтобы выбрать файл</span>
                <small data-update-filename>Файл ещё не выбран</small>
            </label>
            <div class="help">Архив обязан содержать signed envelope, detached Ed25519 signature и проверяемый payload. До staging применяются ZIP‑лимиты; <code>.env</code>, <code>.env.example</code>, <code>storage</code>, uploads, <code>vendor</code> и Git недоступны обновлению. После начала DB‑фазы автоматический файловый откат не выдается за откат схемы.</div>
            <div><button class="button">Проверить и установить</button></div>
        </form>
    <?php else: ?>
        <div class="help">Устанавливать обновления может только владелец.</div>
    <?php endif; ?>
</section>
<?php if ($history !== []): ?>
<section class="panel">
    <div class="panel-head"><div><h2>Последние установки</h2><p class="muted">Фаза и recovery state являются источником истины при сбое.</p></div></div>
    <div class="table-wrap"><table><thead><tr><th>ID</th><th>App version</th><th>Schema</th><th>Ключ</th><th>Статус</th><th>Фаза</th><th>Recovery</th><th>Дата</th></tr></thead><tbody>
    <?php foreach ($history as $item): ?>
        <tr>
            <td>#<?= (int) $item['id'] ?></td>
            <td><?= Web::escape((string) $item['previous_version']) ?> → <?= Web::escape((string) $item['version']) ?></td>
            <td><?= Web::escape((string) ($item['schema_version'] ?? '—')) ?></td>
            <td><?= Web::escape((string) ($item['release_key_id'] ?: '—')) ?></td>
            <td><?= Web::escape((string) $item['status']) ?></td>
            <td><?= Web::escape((string) ($item['phase'] ?: '—')) ?></td>
            <td><?= Web::escape((string) ($item['recovery_state'] ?: 'none')) ?></td>
            <td><?= Web::escape((string) ($item['installed_at'] ?: $item['created_at'])) ?></td>
        </tr>
        <?php if ((string) $item['recovery_state'] === 'manual_recovery_required'): ?>
            <tr><td colspan="8"><div class="notice error">Mutation lock сохранён. Следуйте <code>docs/UPDATE_RECOVERY.md</code>; не отмечайте установку rolled_back без verified DB restore.</div></td></tr>
        <?php endif; ?>
    <?php endforeach; ?>
    </tbody></table></div>
</section>
<?php endif; ?>

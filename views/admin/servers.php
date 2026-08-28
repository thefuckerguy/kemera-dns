<?php use Vpn\Cabinet\Core\Web; ?>
<div class="panel-head">
    <div>
        <h1>Серверы</h1>
        <p class="muted">Inbound автоматически загружаются из 3X‑UI и сгруппированы по узлам.</p>
    </div>
    <div class="actions">
        <form method="post" action="/admin/servers/sync">
            <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
            <button class="button">Обновить все узлы</button>
        </form>
        <a class="button secondary" href="/admin/nodes/new">Добавить узел</a>
    </div>
</div>

<div class="stats server-stats">
    <div class="stat"><strong><?= count($nodes) ?></strong><span>узлов</span></div>
    <div class="stat"><strong><?= (int) $total ?></strong><span>серверов всего</span></div>
    <div class="stat"><strong><?= (int) $available ?></strong><span>доступно сейчас</span></div>
</div>

<?php if ($nodes === []): ?>
    <section class="panel">
        <div class="help">Узлов пока нет. Добавьте узел 3X‑UI — серверы будут загружены автоматически после сохранения.</div>
    </section>
<?php endif; ?>

<div class="server-node-list">
<?php foreach ($nodes as $node):
    $nodeId = (int) $node['id'];
    $inbounds = $inboundsByNode[$nodeId] ?? [];
    $nodeAvailable = count(array_filter($inbounds, static fn (array $inbound): bool => (int) $inbound['is_available'] === 1));
?>
    <section class="panel server-node-group">
        <div class="panel-head server-node-title">
            <div>
                <div class="server-node-heading">
                    <h2><?= Web::escape($node['name']) ?></h2>
                    <span class="status <?= (int) $node['is_active'] ? 'active' : 'canceled' ?>"><?= (int) $node['is_active'] ? 'узел активен' : 'узел выключен' ?></span>
                </div>
                <p class="muted"><?= $nodeAvailable ?> из <?= count($inbounds) ?> доступны · синхронизация <?= Web::escape($node['last_checked_at'] ?: 'ещё не выполнялась') ?></p>
            </div>
            <div class="actions">
                <form method="post" action="/admin/nodes/<?= $nodeId ?>/sync-inbounds">
                    <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
                    <input type="hidden" name="return_to" value="/admin/servers">
                    <button class="button secondary small">Обновить узел</button>
                </form>
                <a class="button secondary small" href="/admin/nodes/<?= $nodeId ?>">Настройки узла</a>
            </div>
        </div>

        <?php if ($inbounds === []): ?>
            <div class="help">3X‑UI пока не вернул ни одного inbound. Проверьте API узла и его права доступа.</div>
        <?php else: ?>
            <form method="post" action="/admin/nodes/<?= $nodeId ?>/inbound-names" class="stack" data-server-sort-form>
                <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
                <input type="hidden" name="return_to" value="/admin/servers">
                <div class="table-wrap">
                    <table class="servers-table servers-sortable-table">
                        <thead><tr><th aria-label="Порядок"></th><th>ID</th><th>Название в 3X‑UI</th><th>Протокол</th><th>Порт</th><th>Название в подписке</th><th>Статус</th></tr></thead>
                        <tbody data-server-sort-list>
                        <?php foreach ($inbounds as $inbound): ?>
                            <tr draggable="true" data-server-sort-item data-inbound-id="<?= (int) $inbound['inbound_id'] ?>">
                                <td><button class="server-drag-handle" type="button" aria-label="Перетащить сервер" title="Перетащите для сортировки"><i class="ph ph-dots-six-vertical" aria-hidden="true"></i></button><input type="hidden" name="inbound_order[]" value="<?= (int) $inbound['inbound_id'] ?>"></td>
                                <td><strong>#<?= (int) $inbound['inbound_id'] ?></strong></td>
                                <td><?= Web::escape($inbound['source_name']) ?></td>
                                <td><span class="protocol-badge"><?= Web::escape(strtoupper((string) $inbound['protocol'])) ?></span></td>
                                <td><?= (int) $inbound['port'] ?></td>
                                <td><input class="field compact" maxlength="255" name="display_names[<?= (int) $inbound['inbound_id'] ?>]" value="<?= Web::escape($inbound['display_name']) ?>" placeholder="<?= Web::escape($inbound['source_name']) ?>"></td>
                                <td><span class="status <?= (int) $inbound['is_available'] ? 'active' : 'canceled' ?>"><?= (int) $inbound['is_available'] ? 'доступен' : 'не найден' ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="actions"><button class="button small">Сохранить названия и порядок</button><span class="muted server-sort-hint">Перетаскивайте строки за маркер слева. Порядок применяется в подписке.</span></div>
            </form>
        <?php endif; ?>
    </section>
<?php endforeach; ?>
</div>

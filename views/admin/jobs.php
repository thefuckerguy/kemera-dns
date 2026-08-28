<?php
use Vpn\Cabinet\Core\StatusLabel;
use Vpn\Cabinet\Core\Web;
$typeLabels = [
    'provision_order' => 'Выдача доступа',
    'send_broadcast' => 'Рассылка',
    'admin_subscription_action' => 'Массовое действие',
];
$actionLabels = [
    'device_limit' => 'лимит устройств',
    'change_plan' => 'смена тарифа',
    'set_expiration' => 'продление',
];
?>
<h1>Очередь заданий</h1>
<section class="panel"><div class="table-wrap"><table>
    <thead><tr><th>ID</th><th>Тип</th><th>Статус</th><th>Попытки</th><th>Доступно</th><th>Ошибка</th><th></th></tr></thead>
    <tbody><?php foreach ($jobs as $job):
        $payload = json_decode((string) $job['payload'], true);
        $payload = is_array($payload) ? $payload : [];
        $detail = '';
        if ((string) $job['type'] === 'admin_subscription_action') {
            $detail = 'Подписка #' . (int) ($payload['subscription_id'] ?? 0)
                . ' · ' . ($actionLabels[(string) ($payload['action'] ?? '')] ?? 'изменение подписки');
        }
    ?>
        <tr>
            <td><?= (int) $job['id'] ?></td>
            <td><strong><?= Web::escape($typeLabels[(string) $job['type']] ?? $job['type']) ?></strong><?php if ($detail !== ''): ?><br><small class="muted"><?= Web::escape($detail) ?></small><?php endif; ?></td>
            <td><span class="status <?= Web::escape($job['status']) ?>"><?= Web::escape(StatusLabel::get((string) $job['status'])) ?></span></td>
            <td><?= (int) $job['attempts'] ?></td>
            <td><?= Web::escape($job['available_at']) ?></td>
            <td><small><?= Web::escape($job['last_error']) ?></small></td>
            <td><?php if ($job['status'] === 'failed'): ?><form method="post" action="/admin/jobs/<?= (int) $job['id'] ?>/retry"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><button class="button secondary small">Повторить</button></form><?php endif; ?></td>
        </tr>
    <?php endforeach; ?></tbody>
</table></div></section>

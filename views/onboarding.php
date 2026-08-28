<?php
use Vpn\Cabinet\Core\Web;

$subscription = $activation['subscription'];
$steps = $activation['steps'];
$selected = $activation['selected_client'];
$stepClass = static fn (bool $done): string => $done ? 'is-done' : 'is-pending';
?>
<section class="page activation-page">
    <div class="container">
        <header class="page-head activation-head">
            <div><div class="eyebrow">Guided activation</div><h1>Подключите VPN</h1><p class="lead">Подписка «<?= Web::escape($subscription['plan_name']) ?>». Пройдите пять шагов — первый трафик подтвердит сервер, а не кнопка в браузере.</p></div>
            <a class="button secondary" href="/cabinet">Вернуться в кабинет</a>
        </header>

        <ol class="activation-progress" aria-label="Прогресс подключения">
            <li class="<?= $stepClass($steps['created']) ?>"><span>1</span><div><strong>Подписка создана</strong><small><?= Web::escape((string)$subscription['status']) ?></small></div></li>
            <li class="<?= $stepClass($steps['client_selected']) ?>"><span>2</span><div><strong>Клиент выбран</strong><small><?= $selected ? Web::escape($selected['name']) : 'ожидается' ?></small></div></li>
            <li class="<?= $stepClass($steps['instruction_opened']) ?>"><span>3</span><div><strong>Инструкция открыта</strong><small><?= $selected ? 'готово' : 'ожидается' ?></small></div></li>
            <li class="<?= $stepClass($steps['imported']) ?>"><span>4</span><div><strong>Конфигурация импортирована</strong><small><?= $steps['imported'] ? 'клиент запросил подписку' : 'ожидается' ?></small></div></li>
            <li class="<?= $stepClass($steps['first_connection']) ?>"><span>5</span><div><strong>Первое подключение</strong><small><?= $steps['first_connection'] ? 'подтверждено сервером' : 'ожидается' ?></small></div></li>
        </ol>

        <?php if (!$steps['provisioned']): ?>
            <div class="flash warning">Подписка ещё выдаётся. Обновите страницу через минуту; импорт станет доступен после статуса active.</div>
        <?php endif; ?>

        <div class="activation-layout">
            <section class="card activation-client-picker">
                <div class="eyebrow">Шаг 2</div><h2>Выберите устройство и клиент</h2>
                <form method="get" action="/cabinet/onboarding/<?= (int)$subscription['id'] ?>">
                    <label>Приложение
                        <select name="client" required>
                            <option value="">Выберите клиент</option>
                            <?php foreach ($activation['clients'] as $code => $client): ?><option value="<?= Web::escape($code) ?>" <?= $selected && $selected['code']===$code ? 'selected' : '' ?>><?= Web::escape($client['name']) ?> — <?= Web::escape($client['platforms']) ?></option><?php endforeach; ?>
                        </select>
                    </label>
                    <button class="button" type="submit">Показать инструкцию</button>
                </form>
            </section>

            <section class="card activation-instruction">
                <div class="eyebrow">Шаги 3–4</div>
                <?php if ($selected): ?>
                    <h2><?= Web::escape($selected['name']) ?></h2><p class="muted"><?= Web::escape($selected['platforms']) ?></p>
                    <ol><?php foreach ($selected['instructions'] as $instruction): ?><li><?= Web::escape($instruction) ?></li><?php endforeach; ?></ol>
                    <?php if ($steps['provisioned']): ?><a class="button" href="<?= Web::escape($selected['import_url']) ?>">Добавить подписку</a><?php else: ?><button class="button" disabled>Ожидаем выдачу</button><?php endif; ?>
                    <p class="activation-privacy-note">Событие импорта появится, когда приложение безопасно запросит sub‑ссылку. Сам адрес подписки, VPN‑ключ, HWID и IP в product events не записываются.</p>
                <?php else: ?>
                    <h2>Инструкция появится здесь</h2><p class="muted">Сначала выберите приложение слева. Ссылка импорта персональна — не пересылайте её другим людям.</p>
                <?php endif; ?>
            </section>
        </div>

        <section class="card activation-check <?= $steps['first_connection'] ? 'is-connected' : '' ?>">
            <div><div class="eyebrow">Шаг 5</div><h2><?= $steps['first_connection'] ? 'Подключение подтверждено' : 'Ждём первое подключение' ?></h2><p class="muted"><?= $steps['first_connection'] ? 'Сервер уже увидел активность. Настройка завершена.' : 'Включите VPN в приложении. Статус обновляет cron по серверной телеметрии; обычно это занимает до нескольких минут.' ?></p></div>
            <a class="button secondary" href="/cabinet/onboarding/<?= (int)$subscription['id'] ?><?= $selected ? '?client='.rawurlencode($selected['code']) : '' ?>">Обновить статус</a>
        </section>
    </div>
</section>

<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Import;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;
use Throwable;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Id;
use Vpn\Cabinet\Operations\CorrelationContext;
use Vpn\Cabinet\Vpn\ProvisioningService;
use ZipArchive;

final class LegacyImportService
{
    private const MAX_UPLOAD_BYTES = 100 * 1024 * 1024;
    private const MAX_DATABASE_BYTES = 250 * 1024 * 1024;
    private const MAX_USERS = 50000;
    private const PREVIEW_USERS = 1000;
    private const PHASE_USERS = 'users';
    private const PHASE_REFERRALS = 'referrals';
    private const PHASE_ACCRUALS = 'accruals';
    private const PHASE_PROVISION = 'provision';
    private const PHASE_FINALIZE = 'finalize';

    public function __construct(
        private readonly ProvisioningService $provisioning = new ProvisioningService(),
        private readonly mixed $faultInjector = null,
    )
    {
    }

    /** @param array<string,mixed> $upload */
    public function stageUpload(int $adminId, array $upload): array
    {
        if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Архив не загружен или загрузка завершилась ошибкой.');
        }
        $temporary = (string) ($upload['tmp_name'] ?? '');
        if ($temporary === '' || !is_uploaded_file($temporary)) {
            throw new RuntimeException('Не удалось подтвердить загруженный архив.');
        }
        return $this->stageFile($adminId, $temporary, (string) ($upload['name'] ?? 'backup.zip'), true);
    }

    public function stageLocalFile(int $adminId, string $path, string $name = 'backup.zip'): array
    {
        return $this->stageFile($adminId, $path, $name, false);
    }

    /** @param array<string,mixed> $upload */
    public function restageUpload(int $adminId, string $id, array $upload): array
    {
        if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Архив для повторной проверки не загружен или загрузка завершилась ошибкой.');
        }
        $temporary = (string) ($upload['tmp_name'] ?? '');
        if ($temporary === '' || !is_uploaded_file($temporary)) {
            throw new RuntimeException('Не удалось подтвердить загруженный архив.');
        }
        return $this->restageFile($adminId, $id, $temporary, (string) ($upload['name'] ?? 'backup.zip'), true);
    }

    public function restageLocalFile(int $adminId, string $id, string $path, string $name = 'backup.zip'): array
    {
        return $this->restageFile($adminId, $id, $path, $name, false);
    }

    /** @return list<array<string,mixed>> */
    public function imports(int $limit = 20): array
    {
        $limit = max(1, min(100, $limit));
        $rows = Database::connection()->query(
            'SELECT i.*,p.name plan_name FROM legacy_imports i LEFT JOIN plans p ON p.id=i.selected_plan_id ORDER BY i.created_at DESC LIMIT ' . $limit
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['summary'] = $this->decodeJson($row['summary_json'] ?? null);
            $row['result'] = $this->decodeJson($row['result_json'] ?? null);
        }
        unset($row);
        return $rows;
    }

    /** @return array{record:array<string,mixed>,users:list<array<string,mixed>>} */
    public function preview(string $id): array
    {
        $record = $this->record($id);
        $path = (string) ($record['database_path'] ?? '');
        if (!in_array((string) $record['status'], ['analyzed', 'failed', 'recheck_ready'], true) || $path === '' || !is_file($path)) {
            return ['record' => $record, 'users' => []];
        }
        $source = $this->openSource($path);
        $users = $source->query(
            'SELECT telegram_id,username,real_username,email,user_tag,is_blocked,created_at,subscription_end_date,is_active,limit_ip,total_bytes,invited_by,partner_balance_rub,partner_ref_code,partner_percent_rub
             FROM users ORDER BY created_at,telegram_id LIMIT ' . min(self::PREVIEW_USERS, $this->maxUsers())
        )->fetchAll(PDO::FETCH_ASSOC);
        $previous = Database::connection()->prepare(
            'SELECT li.telegram_id,li.plan_id,li.subscription_id,s.status target_subscription_status,s.expires_at target_expires_at,
                    (SELECT COUNT(*) FROM vpn_accesses a WHERE a.subscription_id=li.subscription_id AND a.status="active") target_active_accesses
             FROM legacy_import_users li LEFT JOIN subscriptions s ON s.id=li.subscription_id WHERE li.import_id=?'
        );
        $previous->execute([$id]);
        $previousByTelegram = [];
        foreach ($previous->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $previousByTelegram[(string) $row['telegram_id']] = $row;
        }
        foreach ($users as &$user) {
            $expiresAt = $this->normalizeDate($user['subscription_end_date'] ?? null);
            $user['source_subscription_active'] = $expiresAt !== null && strtotime($expiresAt) > time();
            $prior = $previousByTelegram[(string) $user['telegram_id']] ?? [];
            $user['previous_plan_id'] = isset($prior['plan_id']) ? (int) $prior['plan_id'] : null;
            $user['target_subscription_status'] = $prior['target_subscription_status'] ?? null;
            $user['target_expires_at'] = $prior['target_expires_at'] ?? null;
            $user['target_active_accesses'] = (int) ($prior['target_active_accesses'] ?? 0);
        }
        unset($user);
        return ['record' => $record, 'users' => $users];
    }

    /**
     * @param array<string|int,int|string> $userPlanMap
     * @return array<string,mixed>
     */
    public function import(string $id, int $defaultPlanId, array $userPlanMap = [], bool $provisionAccesses = false): array
    {
        $target = Database::connection();
        $plans = [];
        foreach ($target->query('SELECT * FROM plans')->fetchAll(PDO::FETCH_ASSOC) as $plan) {
            $plans[(int) $plan['id']] = $plan;
        }
        if (!isset($plans[$defaultPlanId])) {
            throw new RuntimeException('Выбранный тариф не найден.');
        }
        $normalizedPlanMap = [];
        foreach ($userPlanMap as $telegramId => $planId) {
            $telegramId = (string) $telegramId;
            $planId = (int) $planId;
            if ($planId < 1) {
                continue;
            }
            if (!isset($plans[$planId])) {
                throw new RuntimeException('Один из индивидуально выбранных тарифов больше не существует.');
            }
            $normalizedPlanMap[$telegramId] = $planId;
        }

        $leaseToken = Id::token(32);
        $claim = $this->claimImport($id, $defaultPlanId, $normalizedPlanMap, $provisionAccesses, $leaseToken);
        $record = $claim['record'];
        $parameters = $claim['parameters'];
        $checkpoint = $claim['checkpoint'];
        $result = $claim['result'];
        $defaultPlanId = (int) $parameters['default_plan_id'];
        $normalizedPlanMap = is_array($parameters['user_plan_map'] ?? null) ? $parameters['user_plan_map'] : [];
        $provisionAccesses = !empty($parameters['provision_accesses']);
        if (!isset($plans[$defaultPlanId])) {
            $this->failClaim($id, $leaseToken, 'Сохранённый тариф импорта больше не существует.');
            throw new RuntimeException('Сохранённый тариф импорта больше не существует.');
        }

        $sourcePath = (string) ($record['database_path'] ?? '');
        if ($sourcePath === '' || !is_file($sourcePath) || is_link($sourcePath)) {
            $this->failClaim($id, $leaseToken, 'Временная база импорта не найдена. Загрузите архив заново.');
            throw new RuntimeException('Временная база импорта не найдена. Загрузите архив заново.');
        }
        $source = $this->openSource($sourcePath);
        $deadline = microtime(true) + max(1, min(300, (int) Config::get('legacy_import.time_budget_seconds', 20)));
        $batchSize = max(1, min(1000, (int) Config::get('legacy_import.batch_rows', 250)));

        try {
            while (microtime(true) < $deadline) {
                $phase = (string) ($record['phase'] ?? self::PHASE_USERS);
                if ($phase === self::PHASE_USERS) {
                    $rows = $this->sourceBatch($source, 'users', (int) ($checkpoint['users_rowid'] ?? 0), $batchSize);
                    if ($rows === []) {
                        $record = $this->advancePhase($id, $leaseToken, self::PHASE_REFERRALS, $checkpoint, $result);
                        continue;
                    }
                    [$checkpoint, $result] = $this->processUserBatch(
                        $id,
                        $leaseToken,
                        $record,
                        $rows,
                        $plans,
                        $defaultPlanId,
                        $normalizedPlanMap,
                        $provisionAccesses,
                        $checkpoint,
                        $result,
                    );
                    $this->injectFault('after_users_batch');
                } elseif ($phase === self::PHASE_REFERRALS) {
                    $rows = $this->sourceBatch($source, 'users', (int) ($checkpoint['referrals_rowid'] ?? 0), $batchSize);
                    if ($rows === []) {
                        $record = $this->advancePhase($id, $leaseToken, self::PHASE_ACCRUALS, $checkpoint, $result);
                        continue;
                    }
                    [$checkpoint, $result] = $this->processReferralBatch($id, $leaseToken, $rows, $checkpoint, $result);
                    $this->injectFault('after_referrals_batch');
                } elseif ($phase === self::PHASE_ACCRUALS) {
                    if (!$this->sourceTableExists($source, 'partner_accruals')) {
                        $record = $this->advancePhase($id, $leaseToken, self::PHASE_PROVISION, $checkpoint, $result);
                        continue;
                    }
                    $rows = $this->sourceBatch($source, 'partner_accruals', (int) ($checkpoint['accruals_rowid'] ?? 0), $batchSize);
                    if ($rows === []) {
                        $record = $this->advancePhase($id, $leaseToken, self::PHASE_PROVISION, $checkpoint, $result);
                        continue;
                    }
                    [$checkpoint, $result] = $this->processAccrualBatch($id, $leaseToken, $rows, $checkpoint, $result);
                    $this->injectFault('after_accruals_batch');
                } elseif ($phase === self::PHASE_PROVISION) {
                    if (!$provisionAccesses) {
                        $record = $this->advancePhase($id, $leaseToken, self::PHASE_FINALIZE, $checkpoint, $result);
                        continue;
                    }
                    $rows = $this->provisionBatch($id, (int) ($checkpoint['provision_telegram_id'] ?? 0), $batchSize);
                    if ($rows === []) {
                        $record = $this->advancePhase($id, $leaseToken, self::PHASE_FINALIZE, $checkpoint, $result);
                        continue;
                    }
                    foreach ($rows as $row) {
                        $subscriptionId = (int) ($row['subscription_id'] ?? 0);
                        if ($subscriptionId > 0 && !$this->hasActiveAccess($target, $subscriptionId)) {
                            try {
                                $this->provisioning->retrySubscription($subscriptionId);
                                $result['provisioned']++;
                                $result['subscriptions_waiting_access'] = max(0, (int) $result['subscriptions_waiting_access'] - 1);
                                if (($result['mode'] ?? '') === 'recheck') {
                                    $result['subscriptions_repaired']++;
                                }
                            } catch (Throwable $exception) {
                                $result['provision_failed']++;
                                if (count($result['provision_errors']) < 100) {
                                    $result['provision_errors'][] = 'Подписка #' . $subscriptionId . ': ' . mb_substr($exception->getMessage(), 0, 500);
                                }
                            }
                        }
                        $checkpoint['provision_telegram_id'] = (int) $row['telegram_id'];
                        $this->saveProgress($id, $leaseToken, $checkpoint, $result);
                        if (microtime(true) >= $deadline) {
                            break;
                        }
                    }
                    $this->injectFault('after_provision_batch');
                } elseif ($phase === self::PHASE_FINALIZE) {
                    $now = Database::now();
                    $stmt = $target->prepare(
                        'UPDATE legacy_imports SET status="completed",lease_token=NULL,lease_until=NULL,result_json=?,error_message=NULL,completed_at=?,updated_at=?
                         WHERE id=? AND status="importing" AND lease_token=?'
                    );
                    $stmt->execute([$this->encode($result), $now, $now, $id, $leaseToken]);
                    if ($stmt->rowCount() !== 1) {
                        throw new RuntimeException('Lease импорта потерян перед finalize.');
                    }
                    $this->cleanupRecordFiles($this->record($id));
                    $result['status'] = 'completed';
                    return $result;
                } else {
                    throw new RuntimeException('Неизвестная фаза legacy import.');
                }
                $record = $this->record($id);
            }

            $target->prepare(
                'UPDATE legacy_imports SET status="paused",lease_token=NULL,lease_until=NULL,result_json=?,checkpoint_json=?,updated_at=?
                 WHERE id=? AND status="importing" AND lease_token=?'
            )->execute([$this->encode($result), $this->encode($checkpoint), Database::now(), $id, $leaseToken]);
            $result['status'] = 'paused';
            return $result;
        } catch (Throwable $exception) {
            $this->failClaim($id, $leaseToken, $exception->getMessage());
            throw $exception;
        }
    }

    /** @deprecated Kept unreachable for one release as forward-recovery reference. */
    private function importLegacyMonolithic(string $id, int $defaultPlanId, array $userPlanMap = [], bool $provisionAccesses = false): array
    {
        $record = $this->record($id);
        if ((string) $record['status'] === 'completed') {
            throw new RuntimeException('Этот архив уже был импортирован. Загрузите его в карточке импорта через «Повторно проверить».');
        }
        if (!in_array((string) $record['status'], ['analyzed', 'failed', 'recheck_ready'], true)) {
            throw new RuntimeException('Импорт уже запущен или находится в состоянии, из которого его нельзя повторить.');
        }
        $sourcePath = (string) ($record['database_path'] ?? '');
        if ($sourcePath === '' || !is_file($sourcePath)) {
            throw new RuntimeException('Временная база импорта не найдена. Загрузите архив заново.');
        }
        $target = Database::connection();
        $plans = [];
        foreach ($target->query('SELECT * FROM plans')->fetchAll(PDO::FETCH_ASSOC) as $plan) {
            $plans[(int) $plan['id']] = $plan;
        }
        if (!isset($plans[$defaultPlanId])) {
            throw new RuntimeException('Выбранный тариф не найден.');
        }
        $normalizedPlanMap = [];
        foreach ($userPlanMap as $telegramId => $planId) {
            $telegramId = (string) $telegramId;
            $planId = (int) $planId;
            if ($planId > 0) {
                if (!isset($plans[$planId])) {
                    throw new RuntimeException('Один из индивидуально выбранных тарифов больше не существует.');
                }
                $normalizedPlanMap[$telegramId] = $planId;
            }
        }

        $source = $this->openSource($sourcePath);
        $sourceUsers = $source->query('SELECT * FROM users ORDER BY created_at,telegram_id')->fetchAll(PDO::FETCH_ASSOC);
        if (count($sourceUsers) > self::MAX_USERS) {
            throw new RuntimeException('В архиве слишком много пользователей для одного импорта.');
        }
        $referrerIds = [];
        foreach ($sourceUsers as $row) {
            if ((int) ($row['invited_by'] ?? 0) > 0) {
                $referrerIds[(string) (int) $row['invited_by']] = true;
            }
        }

        $isRecheck = (string) $record['status'] === 'recheck_ready';
        $result = [
            'mode' => $isRecheck ? 'recheck' : 'initial',
            'new_users' => 0,
            'merged_users' => 0,
            'new_subscriptions' => 0,
            'extended_subscriptions' => 0,
            'referral_links' => 0,
            'referral_conflicts' => 0,
            'balance_imported_rub' => 0.0,
            'accruals_imported' => 0,
            'provisioned' => 0,
            'provision_failed' => 0,
            'provision_errors' => [],
            'source_active_subscriptions' => 0,
            'source_expired_subscriptions' => 0,
            'source_missing_expiry' => 0,
            'subscriptions_already_active' => 0,
            'subscriptions_waiting_access' => 0,
            'subscriptions_repaired' => 0,
        ];
        $targetUsers = [];
        $subscriptionsToProvision = [];
        $now = Database::now();
        $target->prepare('UPDATE legacy_imports SET status="importing",selected_plan_id=?,error_message=NULL WHERE id=?')
            ->execute([$defaultPlanId, $id]);

        try {
            Database::transaction(function (PDO $pdo) use (
                $id,
                $record,
                $source,
                $sourceUsers,
                $referrerIds,
                $plans,
                $defaultPlanId,
                $normalizedPlanMap,
                $provisionAccesses,
                $now,
                &$result,
                &$targetUsers,
                &$subscriptionsToProvision,
            ): void {
                foreach ($sourceUsers as $sourceUser) {
                    $telegramId = (int) ($sourceUser['telegram_id'] ?? 0);
                    if ($telegramId < 1) {
                        continue;
                    }
                    [$user, $created] = $this->upsertUser($pdo, $sourceUser);
                    $userId = (int) $user['id'];
                    $targetUsers[(string) $telegramId] = $userId;
                    $created ? $result['new_users']++ : $result['merged_users']++;

                    $sourceBalance = max(0, round((float) ($sourceUser['partner_balance_rub'] ?? 0), 2));
                    $alreadyImportedBalance = $pdo->prepare('SELECT COALESCE(SUM(balance_imported),0) FROM legacy_import_users WHERE user_id=?');
                    $alreadyImportedBalance->execute([$userId]);
                    $balanceToImport = max(0, round($sourceBalance - (float) $alreadyImportedBalance->fetchColumn(), 2));
                    $needsProfile = $sourceBalance > 0
                        || trim((string) ($sourceUser['partner_ref_code'] ?? '')) !== ''
                        || isset($referrerIds[(string) $telegramId]);
                    if ($needsProfile) {
                        $this->ensureReferralProfile($pdo, $userId, $sourceUser);
                    }
                    if ($balanceToImport > 0) {
                        $pdo->prepare('UPDATE referral_profiles SET balance_rub=balance_rub+?,updated_at=? WHERE user_id=?')
                            ->execute([$balanceToImport, $now, $userId]);
                        $pdo->prepare(
                            'INSERT INTO referral_balance_transactions (id,user_id,transaction_type,amount_rub,note,created_at) VALUES (?,?,?,?,?,?)'
                        )->execute([
                            Id::uuid(),
                            $userId,
                            'legacy_import',
                            $balanceToImport,
                            'Импорт реферального баланса из ' . mb_substr((string) $record['archive_name'], 0, 350),
                            $now,
                        ]);
                        $result['balance_imported_rub'] = round((float) $result['balance_imported_rub'] + $balanceToImport, 2);
                    }

                    $planId = $normalizedPlanMap[(string) $telegramId] ?? $defaultPlanId;
                    $sourceExpiry = $this->normalizeDate($sourceUser['subscription_end_date'] ?? null);
                    $sourceSubscriptionActive = $sourceExpiry !== null && strtotime($sourceExpiry) > time();
                    if ($sourceExpiry === null) {
                        $result['source_missing_expiry']++;
                    } elseif ($sourceSubscriptionActive) {
                        $result['source_active_subscriptions']++;
                    } else {
                        $result['source_expired_subscriptions']++;
                    }
                    [$subscriptionId, $subscriptionOutcome, $shouldProvision, $hasActiveAccess] = $this->mergeSubscription(
                        $pdo,
                        $id,
                        $userId,
                        $telegramId,
                        $sourceUser,
                        $plans[$planId],
                        $provisionAccesses,
                    );
                    if ($subscriptionOutcome === 'created') {
                        $result['new_subscriptions']++;
                    } elseif ($subscriptionOutcome === 'extended') {
                        $result['extended_subscriptions']++;
                    }
                    if ($shouldProvision && $subscriptionId !== null) {
                        $subscriptionsToProvision[$subscriptionId] = $subscriptionId;
                    }
                    if ($sourceSubscriptionActive) {
                        if ($hasActiveAccess) {
                            $result['subscriptions_already_active']++;
                        } else {
                            $result['subscriptions_waiting_access']++;
                        }
                    }
                    $this->recordImportedUser($pdo, [
                        $id,
                        $telegramId,
                        $userId,
                        $planId,
                        $subscriptionId,
                        $created ? 'created' : 'merged',
                        $balanceToImport,
                        $now,
                    ]);
                }

                foreach ($sourceUsers as $sourceUser) {
                    $telegramId = (int) ($sourceUser['telegram_id'] ?? 0);
                    $referrerTelegramId = (int) ($sourceUser['invited_by'] ?? 0);
                    $userId = $targetUsers[(string) $telegramId] ?? 0;
                    $referrerUserId = $targetUsers[(string) $referrerTelegramId] ?? 0;
                    if ($referrerUserId < 1 && $referrerTelegramId > 0) {
                        $lookup = $pdo->prepare('SELECT id FROM users WHERE telegram_id=?');
                        $lookup->execute([$referrerTelegramId]);
                        $referrerUserId = (int) ($lookup->fetchColumn() ?: 0);
                    }
                    if ($userId < 1 || $referrerUserId < 1 || $userId === $referrerUserId) {
                        continue;
                    }
                    $this->ensureReferralProfile($pdo, $referrerUserId, []);
                    if ($this->importAttribution($pdo, $userId, $referrerUserId, $this->normalizeDate($sourceUser['created_at'] ?? null))) {
                        $result['referral_links']++;
                    } else {
                        $result['referral_conflicts']++;
                    }
                }

                if ($this->sourceTableExists($source, 'partner_accruals')) {
                    foreach ($source->query('SELECT * FROM partner_accruals ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $accrual) {
                        $sourceRowDuplicate = $pdo->prepare(
                            'SELECT 1 FROM legacy_referral_accruals WHERE import_id=? AND source_row_id=? LIMIT 1'
                        );
                        $sourceRowDuplicate->execute([$id, (int) $accrual['id']]);
                        if ($sourceRowDuplicate->fetchColumn() !== false) {
                            continue;
                        }
                        $partnerTelegramId = (int) ($accrual['partner_id'] ?? 0);
                        $payerTelegramId = (int) ($accrual['payer_id'] ?? 0);
                        $partnerUserId = $targetUsers[(string) $partnerTelegramId] ?? 0;
                        $payerUserId = $targetUsers[(string) $payerTelegramId] ?? null;
                        if ($partnerUserId < 1 && $partnerTelegramId > 0) {
                            $lookup = $pdo->prepare('SELECT id FROM users WHERE telegram_id=?');
                            $lookup->execute([$partnerTelegramId]);
                            $partnerUserId = (int) ($lookup->fetchColumn() ?: 0);
                        }
                        if (!$payerUserId && $payerTelegramId > 0) {
                            $lookup = $pdo->prepare('SELECT id FROM users WHERE telegram_id=?');
                            $lookup->execute([$payerTelegramId]);
                            $payerUserId = (int) ($lookup->fetchColumn() ?: 0);
                        }
                        if ($partnerUserId < 1) {
                            continue;
                        }
                        $this->ensureReferralProfile($pdo, $partnerUserId, []);
                        $paymentId = mb_substr(trim((string) ($accrual['payment_id'] ?? '')), 0, 190) ?: null;
                        $accruedAt = $this->normalizeDate($accrual['created_at'] ?? null);
                        $amount = round((float) ($accrual['amount'] ?? 0), 2);
                        $bonus = round((float) ($accrual['bonus'] ?? 0), 2);
                        if ($paymentId !== null && strtoupper($paymentId) !== 'MANUAL_ADJUST') {
                            $duplicate = $pdo->prepare(
                                'SELECT 1 FROM legacy_referral_accruals WHERE partner_user_id=? AND payment_id=? LIMIT 1'
                            );
                            $duplicate->execute([$partnerUserId, $paymentId]);
                        } else {
                            $duplicate = $pdo->prepare(
                                'SELECT 1 FROM legacy_referral_accruals
                                 WHERE partner_user_id=? AND COALESCE(payment_id,"")=COALESCE(?,"")
                                   AND COALESCE(payer_telegram_id,0)=? AND amount_rub=? AND bonus_rub=?
                                   AND COALESCE(accrued_at,"")=COALESCE(?,"") LIMIT 1'
                            );
                            $duplicate->execute([$partnerUserId, $paymentId, $payerTelegramId, $amount, $bonus, $accruedAt]);
                        }
                        if ($duplicate->fetchColumn() !== false) {
                            continue;
                        }
                        $pdo->prepare(
                            'INSERT INTO legacy_referral_accruals
                             (import_id,source_row_id,partner_user_id,payer_user_id,payer_telegram_id,payment_id,amount_rub,commission_percent,bonus_rub,comment,accrued_at)
                             VALUES (?,?,?,?,?,?,?,?,?,?,?)'
                        )->execute([
                            $id,
                            (int) $accrual['id'],
                            $partnerUserId,
                            $payerUserId ?: null,
                            $payerTelegramId > 0 ? $payerTelegramId : null,
                            $paymentId,
                            $amount,
                            max(0, min(100, (float) ($accrual['percent'] ?? 0))),
                            $bonus,
                            mb_substr(trim((string) ($accrual['comment'] ?? '')), 0, 5000) ?: null,
                            $accruedAt,
                        ]);
                        $result['accruals_imported']++;
                    }
                }

                $pdo->prepare('UPDATE legacy_imports SET status="completed",result_json=?,error_message=NULL,completed_at=? WHERE id=?')
                    ->execute([
                        json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                        $now,
                        $id,
                    ]);
            });

            if ($provisionAccesses) {
                foreach ($subscriptionsToProvision as $subscriptionId) {
                    try {
                        $this->provisioning->retrySubscription((int) $subscriptionId);
                        $result['provisioned']++;
                        $result['subscriptions_waiting_access'] = max(0, (int) $result['subscriptions_waiting_access'] - 1);
                        if ($isRecheck) {
                            $result['subscriptions_repaired']++;
                        }
                    } catch (Throwable $exception) {
                        $result['provision_failed']++;
                        $result['provision_errors'][] = 'Подписка #' . $subscriptionId . ': ' . mb_substr($exception->getMessage(), 0, 500);
                    }
                }
                $target->prepare('UPDATE legacy_imports SET result_json=? WHERE id=?')->execute([
                    json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                    $id,
                ]);
            }
            $this->removeStagedFiles($record);
            $target->prepare('UPDATE legacy_imports SET archive_path=NULL,database_path=NULL WHERE id=?')->execute([$id]);
            return $result;
        } catch (Throwable $exception) {
            $target->prepare('UPDATE legacy_imports SET status="failed",error_message=? WHERE id=?')
                ->execute([mb_substr($exception->getMessage(), 0, 5000), $id]);
            throw $exception;
        }
    }

    /** @return array{record:array<string,mixed>,parameters:array<string,mixed>,checkpoint:array<string,mixed>,result:array<string,mixed>} */
    private function claimImport(
        string $id,
        int $defaultPlanId,
        array $userPlanMap,
        bool $provisionAccesses,
        string $leaseToken,
    ): array {
        return Database::transaction(function (PDO $pdo) use ($id, $defaultPlanId, $userPlanMap, $provisionAccesses, $leaseToken): array {
            $stmt = $pdo->prepare(Database::forUpdate('SELECT * FROM legacy_imports WHERE id=?'));
            $stmt->execute([$id]);
            $record = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$record) {
                throw new RuntimeException('Импорт не найден.');
            }
            $status = (string) $record['status'];
            if ($status === 'completed') {
                throw new RuntimeException('Этот архив уже был импортирован. Загрузите его в карточке импорта через «Повторно проверить».');
            }
            $now = Database::now();
            if ($status === 'importing' && (string) ($record['lease_until'] ?? '') >= $now) {
                throw new RuntimeException('Импорт уже выполняется другим процессом.');
            }
            if (!in_array($status, ['analyzed', 'failed', 'recheck_ready', 'paused', 'importing'], true)) {
                throw new RuntimeException('Импорт находится в состоянии, из которого его нельзя запустить.');
            }

            $phase = trim((string) ($record['phase'] ?? ''));
            if ($phase === '') {
                $mode = $status === 'recheck_ready' ? 'recheck' : 'initial';
                $phase = self::PHASE_USERS;
                $parameters = [
                    'default_plan_id' => $defaultPlanId,
                    'user_plan_map' => $userPlanMap,
                    'provision_accesses' => $provisionAccesses,
                ];
                $checkpoint = [
                    'users_rowid' => 0,
                    'referrals_rowid' => 0,
                    'accruals_rowid' => 0,
                    'provision_telegram_id' => 0,
                ];
                $result = $this->initialResult($mode);
            } else {
                $parameters = $this->decodeJson($record['parameters_json'] ?? null);
                $checkpoint = $this->decodeJson($record['checkpoint_json'] ?? null);
                $result = array_replace($this->initialResult((string) ($record['import_mode'] ?? 'initial')), $this->decodeJson($record['result_json'] ?? null));
                if ((int) ($parameters['default_plan_id'] ?? 0) < 1) {
                    throw new RuntimeException('Checkpoint импорта не содержит тариф по умолчанию.');
                }
            }
            $leaseUntil = date('Y-m-d H:i:s', time() + max(15, (int) Config::get('legacy_import.lease_seconds', 60)));
            $pdo->prepare(
                'UPDATE legacy_imports
                 SET status="importing",import_mode=?,phase=?,checkpoint_json=?,parameters_json=?,result_json=?,selected_plan_id=?,
                     lease_token=?,lease_until=?,attempts=attempts+1,started_at=COALESCE(started_at,?),updated_at=?,error_message=NULL
                 WHERE id=?'
            )->execute([
                (string) $result['mode'],
                $phase,
                $this->encode($checkpoint),
                $this->encode($parameters),
                $this->encode($result),
                (int) $parameters['default_plan_id'],
                $leaseToken,
                $leaseUntil,
                $now,
                $now,
                $id,
            ]);
            $record['status'] = 'importing';
            $record['phase'] = $phase;
            $record['lease_token'] = $leaseToken;
            $record['lease_until'] = $leaseUntil;
            $record['parameters_json'] = $this->encode($parameters);
            $record['checkpoint_json'] = $this->encode($checkpoint);
            $record['result_json'] = $this->encode($result);
            return compact('record', 'parameters', 'checkpoint', 'result');
        });
    }

    /** @return array<string,mixed> */
    private function initialResult(string $mode): array
    {
        return [
            'mode' => $mode === 'recheck' ? 'recheck' : 'initial',
            'new_users' => 0,
            'merged_users' => 0,
            'new_subscriptions' => 0,
            'extended_subscriptions' => 0,
            'referral_links' => 0,
            'referral_conflicts' => 0,
            'balance_imported_rub' => 0.0,
            'accruals_imported' => 0,
            'provisioned' => 0,
            'provision_failed' => 0,
            'provision_errors' => [],
            'source_active_subscriptions' => 0,
            'source_expired_subscriptions' => 0,
            'source_missing_expiry' => 0,
            'subscriptions_already_active' => 0,
            'subscriptions_waiting_access' => 0,
            'subscriptions_repaired' => 0,
        ];
    }

    /** @return list<array<string,mixed>> */
    private function sourceBatch(PDO $source, string $table, int $afterRowId, int $limit): array
    {
        if (!in_array($table, ['users', 'partner_accruals'], true)) {
            throw new RuntimeException('Некорректная source table импорта.');
        }
        $stmt = $source->prepare('SELECT rowid AS __source_rowid,* FROM ' . $table . ' WHERE rowid>? ORDER BY rowid LIMIT ' . $limit);
        $stmt->execute([$afterRowId]);
        $rows = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $this->assertRowCells($row);
            $rows[] = $row;
        }
        return $rows;
    }

    /** @return array{0:array<string,mixed>,1:array<string,mixed>} */
    private function processUserBatch(
        string $id,
        string $leaseToken,
        array $record,
        array $sourceUsers,
        array $plans,
        int $defaultPlanId,
        array $normalizedPlanMap,
        bool $provisionAccesses,
        array $checkpoint,
        array $result,
    ): array {
        return Database::transaction(function (PDO $pdo) use ($id, $leaseToken, $record, $sourceUsers, $plans, $defaultPlanId, $normalizedPlanMap, $provisionAccesses, $checkpoint, $result): array {
            $now = Database::now();
            foreach ($sourceUsers as $sourceUser) {
                $telegramId = (int) ($sourceUser['telegram_id'] ?? 0);
                if ($telegramId > 0) {
                    [$user, $created] = $this->upsertUser($pdo, $sourceUser);
                    $userId = (int) $user['id'];
                    $created ? $result['new_users']++ : $result['merged_users']++;
                    $sourceBalance = max(0, round((float) ($sourceUser['partner_balance_rub'] ?? 0), 2));
                    $alreadyImportedBalance = $pdo->prepare('SELECT COALESCE(SUM(balance_imported),0) FROM legacy_import_users WHERE user_id=?');
                    $alreadyImportedBalance->execute([$userId]);
                    $balanceToImport = max(0, round($sourceBalance - (float) $alreadyImportedBalance->fetchColumn(), 2));
                    if ($sourceBalance > 0 || trim((string) ($sourceUser['partner_ref_code'] ?? '')) !== '') {
                        $this->ensureReferralProfile($pdo, $userId, $sourceUser);
                    }
                    if ($balanceToImport > 0) {
                        $this->ensureReferralProfile($pdo, $userId, $sourceUser);
                        $pdo->prepare('UPDATE referral_profiles SET balance_rub=balance_rub+?,updated_at=? WHERE user_id=?')
                            ->execute([$balanceToImport, $now, $userId]);
                        $pdo->prepare(
                            'INSERT INTO referral_balance_transactions (id,user_id,transaction_type,amount_rub,note,created_at) VALUES (?,?,?,?,?,?)'
                        )->execute([
                            Id::uuid(),
                            $userId,
                            'legacy_import',
                            $balanceToImport,
                            'Импорт реферального баланса из ' . mb_substr((string) $record['archive_name'], 0, 350),
                            $now,
                        ]);
                        $result['balance_imported_rub'] = round((float) $result['balance_imported_rub'] + $balanceToImport, 2);
                    }

                    $planId = (int) ($normalizedPlanMap[(string) $telegramId] ?? $defaultPlanId);
                    $sourceExpiry = $this->normalizeDate($sourceUser['subscription_end_date'] ?? null);
                    $sourceActive = $sourceExpiry !== null && strtotime($sourceExpiry) > time();
                    if ($sourceExpiry === null) {
                        $result['source_missing_expiry']++;
                    } elseif ($sourceActive) {
                        $result['source_active_subscriptions']++;
                    } else {
                        $result['source_expired_subscriptions']++;
                    }
                    [$subscriptionId, $outcome, $shouldProvision, $hasActiveAccess] = $this->mergeSubscription(
                        $pdo,
                        $id,
                        $userId,
                        $telegramId,
                        $sourceUser,
                        $plans[$planId],
                        $provisionAccesses,
                    );
                    if ($outcome === 'created') {
                        $result['new_subscriptions']++;
                    } elseif ($outcome === 'extended') {
                        $result['extended_subscriptions']++;
                    }
                    if ($sourceActive) {
                        if ($hasActiveAccess) {
                            $result['subscriptions_already_active']++;
                        } elseif ($shouldProvision) {
                            $result['subscriptions_waiting_access']++;
                        }
                    }
                    $this->recordImportedUser($pdo, [
                        $id,
                        $telegramId,
                        $userId,
                        $planId,
                        $subscriptionId,
                        $created ? 'created' : 'merged',
                        $balanceToImport,
                        $now,
                    ]);
                }
                $checkpoint['users_rowid'] = max((int) ($checkpoint['users_rowid'] ?? 0), (int) $sourceUser['__source_rowid']);
            }
            $this->saveProgressInTransaction($pdo, $id, $leaseToken, $checkpoint, $result);
            return [$checkpoint, $result];
        });
    }

    /** @return array{0:array<string,mixed>,1:array<string,mixed>} */
    private function processReferralBatch(string $id, string $leaseToken, array $sourceUsers, array $checkpoint, array $result): array
    {
        return Database::transaction(function (PDO $pdo) use ($id, $leaseToken, $sourceUsers, $checkpoint, $result): array {
            foreach ($sourceUsers as $sourceUser) {
                $telegramId = (int) ($sourceUser['telegram_id'] ?? 0);
                $referrerTelegramId = (int) ($sourceUser['invited_by'] ?? 0);
                if ($telegramId > 0 && $referrerTelegramId > 0 && $telegramId !== $referrerTelegramId) {
                    $lookup = $pdo->prepare('SELECT id FROM users WHERE telegram_id=?');
                    $lookup->execute([$telegramId]);
                    $userId = (int) ($lookup->fetchColumn() ?: 0);
                    $lookup->execute([$referrerTelegramId]);
                    $referrerUserId = (int) ($lookup->fetchColumn() ?: 0);
                    if ($userId > 0 && $referrerUserId > 0 && $userId !== $referrerUserId) {
                        $this->ensureReferralProfile($pdo, $referrerUserId, []);
                        if ($this->importAttribution($pdo, $userId, $referrerUserId, $this->normalizeDate($sourceUser['created_at'] ?? null))) {
                            $result['referral_links']++;
                        } else {
                            $result['referral_conflicts']++;
                        }
                    }
                }
                $checkpoint['referrals_rowid'] = max((int) ($checkpoint['referrals_rowid'] ?? 0), (int) $sourceUser['__source_rowid']);
            }
            $this->saveProgressInTransaction($pdo, $id, $leaseToken, $checkpoint, $result);
            return [$checkpoint, $result];
        });
    }

    /** @return array{0:array<string,mixed>,1:array<string,mixed>} */
    private function processAccrualBatch(string $id, string $leaseToken, array $accruals, array $checkpoint, array $result): array
    {
        return Database::transaction(function (PDO $pdo) use ($id, $leaseToken, $accruals, $checkpoint, $result): array {
            foreach ($accruals as $accrual) {
                $sourceRowId = (int) ($accrual['id'] ?? $accrual['__source_rowid']);
                $duplicateRow = $pdo->prepare('SELECT 1 FROM legacy_referral_accruals WHERE import_id=? AND source_row_id=? LIMIT 1');
                $duplicateRow->execute([$id, $sourceRowId]);
                if ($duplicateRow->fetchColumn() === false) {
                    $partnerTelegramId = (int) ($accrual['partner_id'] ?? 0);
                    $payerTelegramId = (int) ($accrual['payer_id'] ?? 0);
                    $lookup = $pdo->prepare('SELECT id FROM users WHERE telegram_id=?');
                    $lookup->execute([$partnerTelegramId]);
                    $partnerUserId = (int) ($lookup->fetchColumn() ?: 0);
                    $lookup->execute([$payerTelegramId]);
                    $payerUserId = (int) ($lookup->fetchColumn() ?: 0);
                    if ($partnerUserId > 0) {
                        $this->ensureReferralProfile($pdo, $partnerUserId, []);
                        $paymentId = mb_substr(trim((string) ($accrual['payment_id'] ?? '')), 0, 190) ?: null;
                        $accruedAt = $this->normalizeDate($accrual['created_at'] ?? null);
                        $amount = round((float) ($accrual['amount'] ?? 0), 2);
                        $bonus = round((float) ($accrual['bonus'] ?? 0), 2);
                        if ($paymentId !== null && strtoupper($paymentId) !== 'MANUAL_ADJUST') {
                            $duplicate = $pdo->prepare('SELECT 1 FROM legacy_referral_accruals WHERE partner_user_id=? AND payment_id=? LIMIT 1');
                            $duplicate->execute([$partnerUserId, $paymentId]);
                        } else {
                            $duplicate = $pdo->prepare(
                                'SELECT 1 FROM legacy_referral_accruals
                                 WHERE partner_user_id=? AND COALESCE(payment_id,"")=COALESCE(?,"")
                                   AND COALESCE(payer_telegram_id,0)=? AND amount_rub=? AND bonus_rub=?
                                   AND COALESCE(accrued_at,"")=COALESCE(?,"") LIMIT 1'
                            );
                            $duplicate->execute([$partnerUserId, $paymentId, $payerTelegramId, $amount, $bonus, $accruedAt]);
                        }
                        if ($duplicate->fetchColumn() === false) {
                            $pdo->prepare(
                                'INSERT INTO legacy_referral_accruals
                                 (import_id,source_row_id,partner_user_id,payer_user_id,payer_telegram_id,payment_id,amount_rub,commission_percent,bonus_rub,comment,accrued_at)
                                 VALUES (?,?,?,?,?,?,?,?,?,?,?)'
                            )->execute([
                                $id,
                                $sourceRowId,
                                $partnerUserId,
                                $payerUserId ?: null,
                                $payerTelegramId > 0 ? $payerTelegramId : null,
                                $paymentId,
                                $amount,
                                max(0, min(100, (float) ($accrual['percent'] ?? 0))),
                                $bonus,
                                mb_substr(trim((string) ($accrual['comment'] ?? '')), 0, 5000) ?: null,
                                $accruedAt,
                            ]);
                            $result['accruals_imported']++;
                        }
                    }
                }
                $checkpoint['accruals_rowid'] = max((int) ($checkpoint['accruals_rowid'] ?? 0), (int) $accrual['__source_rowid']);
            }
            $this->saveProgressInTransaction($pdo, $id, $leaseToken, $checkpoint, $result);
            return [$checkpoint, $result];
        });
    }

    /** @return list<array<string,mixed>> */
    private function provisionBatch(string $id, int $afterTelegramId, int $limit): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT li.telegram_id,li.subscription_id
             FROM legacy_import_users li JOIN subscriptions s ON s.id=li.subscription_id
             WHERE li.import_id=? AND li.telegram_id>? AND li.subscription_id IS NOT NULL
               AND s.status IN ("active","provisioning") AND s.expires_at>?
             ORDER BY li.telegram_id LIMIT ' . $limit
        );
        $stmt->execute([$id, $afterTelegramId, Database::now()]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function advancePhase(string $id, string $leaseToken, string $phase, array $checkpoint, array $result): array
    {
        $stmt = Database::connection()->prepare(
            'UPDATE legacy_imports SET phase=?,checkpoint_json=?,result_json=?,lease_until=?,updated_at=?
             WHERE id=? AND status="importing" AND lease_token=?'
        );
        $now = Database::now();
        $stmt->execute([
            $phase,
            $this->encode($checkpoint),
            $this->encode($result),
            date('Y-m-d H:i:s', time() + max(15, (int) Config::get('legacy_import.lease_seconds', 60))),
            $now,
            $id,
            $leaseToken,
        ]);
        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('Lease импорта потерян при смене фазы.');
        }
        return $this->record($id);
    }

    private function saveProgress(string $id, string $leaseToken, array $checkpoint, array $result): void
    {
        $this->saveProgressInTransaction(Database::connection(), $id, $leaseToken, $checkpoint, $result);
    }

    private function saveProgressInTransaction(PDO $pdo, string $id, string $leaseToken, array $checkpoint, array $result): void
    {
        $stmt = $pdo->prepare(
            'UPDATE legacy_imports SET checkpoint_json=?,result_json=?,lease_until=?,updated_at=?
             WHERE id=? AND status="importing" AND lease_token=?'
        );
        $stmt->execute([
            $this->encode($checkpoint),
            $this->encode($result),
            date('Y-m-d H:i:s', time() + max(15, (int) Config::get('legacy_import.lease_seconds', 60))),
            Database::now(),
            $id,
            $leaseToken,
        ]);
        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('Lease импорта потерян при сохранении checkpoint.');
        }
    }

    private function failClaim(string $id, string $leaseToken, string $message): void
    {
        Database::connection()->prepare(
            'UPDATE legacy_imports SET status="failed",lease_token=NULL,lease_until=NULL,error_message=?,updated_at=?
             WHERE id=? AND lease_token=?'
        )->execute([mb_substr($message, 0, 5000), Database::now(), $id, $leaseToken]);
    }

    public function cleanupStagedImports(int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));
        $rows = Database::connection()->query(
            'SELECT * FROM legacy_imports
             WHERE status="completed" AND (archive_path IS NOT NULL OR database_path IS NOT NULL)
             ORDER BY completed_at LIMIT ' . $limit
        )->fetchAll(PDO::FETCH_ASSOC);
        $completed = 0;
        $failed = 0;
        foreach ($rows as $row) {
            $this->cleanupRecordFiles($row) ? $completed++ : $failed++;
        }
        return compact('completed', 'failed');
    }

    private function cleanupRecordFiles(array $record): bool
    {
        $base = realpath(BASE_PATH . '/storage/imports');
        $paths = ['archive_path' => $record['archive_path'] ?? null, 'database_path' => $record['database_path'] ?? null];
        $errors = [];
        foreach ($paths as $key => $pathValue) {
            $path = (string) $pathValue;
            if ($path === '' || !file_exists($path)) {
                $paths[$key] = null;
                continue;
            }
            $real = realpath($path);
            if ($base === false || $real === false || is_link($path) || !str_starts_with($real, $base . DIRECTORY_SEPARATOR)) {
                $errors[] = 'Refused unsafe cleanup path for ' . $key;
                continue;
            }
            if (!unlink($real)) {
                $errors[] = 'Не удалось удалить ' . $key;
                continue;
            }
            $paths[$key] = null;
        }
        Database::connection()->prepare(
            'UPDATE legacy_imports SET archive_path=?,database_path=?,cleanup_status=?,cleanup_attempts=cleanup_attempts+1,cleanup_error=?,updated_at=? WHERE id=?'
        )->execute([
            $paths['archive_path'],
            $paths['database_path'],
            $errors === [] ? 'completed' : 'failed',
            $errors === [] ? null : mb_substr(implode('; ', $errors), 0, 2000),
            Database::now(),
            $record['id'],
        ]);
        return $errors === [];
    }

    private function assertLogicalBudget(PDO $source): void
    {
        $maxRows = max(1, (int) Config::get('legacy_import.max_rows', 100000));
        $maxBytes = max(1, (int) Config::get('legacy_import.max_total_bytes', 67108864));
        $deadline = microtime(true) + max(1, min(300, (int) Config::get('legacy_import.time_budget_seconds', 20)));
        $rows = 0;
        $bytes = 0;
        foreach (['users', 'partner_accruals'] as $table) {
            if (!$this->sourceTableExists($source, $table)) {
                continue;
            }
            $statement = $source->query('SELECT * FROM ' . $table);
            while ($row = $statement->fetch(PDO::FETCH_ASSOC)) {
                $rows++;
                if ($rows > $maxRows) {
                    throw new RuntimeException('Legacy import превышает общий row limit.');
                }
                foreach ($row as $value) {
                    $cellBytes = strlen((string) ($value ?? ''));
                    if ($cellBytes > max(1, (int) Config::get('legacy_import.max_cell_bytes', 65536))) {
                        throw new RuntimeException('Legacy import содержит ячейку больше допустимого cell limit.');
                    }
                    $bytes += $cellBytes;
                    if ($bytes > $maxBytes) {
                        throw new RuntimeException('Legacy import превышает общий logical byte limit.');
                    }
                }
                if (microtime(true) >= $deadline) {
                    throw new RuntimeException('Legacy import не уложился в time budget анализа.');
                }
            }
        }
    }

    private function assertRowCells(array $row): void
    {
        $maxCell = max(1, (int) Config::get('legacy_import.max_cell_bytes', 65536));
        foreach ($row as $value) {
            if (strlen((string) ($value ?? '')) > $maxCell) {
                throw new RuntimeException('Legacy import содержит ячейку больше допустимого cell limit.');
            }
        }
    }

    private function maxUsers(): int
    {
        return max(1, min(self::MAX_USERS, (int) Config::get('legacy_import.max_users', self::MAX_USERS)));
    }

    private function encode(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function injectFault(string $point): void
    {
        if (is_callable($this->faultInjector)) {
            ($this->faultInjector)($point);
        }
    }

    /** @return array{0:array<string,mixed>,1:bool} */
    private function upsertUser(PDO $pdo, array $source): array
    {
        $telegramId = (int) $source['telegram_id'];
        $stmt = $pdo->prepare('SELECT * FROM users WHERE telegram_id=?');
        $stmt->execute([$telegramId]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        [$firstName, $lastName] = $this->splitName((string) ($source['real_username'] ?? ''));
        $username = mb_substr(ltrim(trim((string) ($source['username'] ?? '')), '@'), 0, 64) ?: null;
        $email = mb_strtolower(trim((string) ($source['email'] ?? '')));
        $email = filter_var($email, FILTER_VALIDATE_EMAIL) ? mb_substr($email, 0, 190) : null;
        $tag = mb_substr(trim((string) ($source['user_tag'] ?? '')), 0, 120) ?: null;
        $createdAt = $this->normalizeDate($source['created_at'] ?? null) ?? Database::now();
        $lastSeenAt = $this->normalizeDate($source['online_at'] ?? null);
        $blocked = !empty($source['is_blocked']) ? 1 : 0;
        if ($existing === null) {
            $pdo->prepare(
                'INSERT INTO users (telegram_id,username,first_name,last_name,receipt_email,tag,language_code,is_blocked,last_seen_at,created_at,updated_at)
                 VALUES (?,?,?,?,?,?,"ru",?,?,?,?)'
            )->execute([$telegramId, $username, $firstName, $lastName, $email, $tag, $blocked, $lastSeenAt, $createdAt, Database::now()]);
            $stmt->execute([$telegramId]);
            return [$stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Не удалось создать импортированного пользователя.'), true];
        }
        $existingCreated = $this->normalizeDate($existing['created_at'] ?? null) ?? $createdAt;
        if ($createdAt < $existingCreated) {
            $existingCreated = $createdAt;
        }
        $existingLastSeen = $this->normalizeDate($existing['last_seen_at'] ?? null);
        if ($lastSeenAt !== null && ($existingLastSeen === null || $lastSeenAt > $existingLastSeen)) {
            $existingLastSeen = $lastSeenAt;
        }
        $pdo->prepare(
            'UPDATE users SET username=?,first_name=?,last_name=?,receipt_email=?,tag=?,is_blocked=?,last_seen_at=?,created_at=?,updated_at=? WHERE id=?'
        )->execute([
            trim((string) ($existing['username'] ?? '')) !== '' ? $existing['username'] : $username,
            trim((string) ($existing['first_name'] ?? '')) !== '' ? $existing['first_name'] : $firstName,
            trim((string) ($existing['last_name'] ?? '')) !== '' ? $existing['last_name'] : $lastName,
            trim((string) ($existing['receipt_email'] ?? '')) !== '' ? $existing['receipt_email'] : $email,
            trim((string) ($existing['tag'] ?? '')) !== '' ? $existing['tag'] : $tag,
            ((int) ($existing['is_blocked'] ?? 0) === 1 || $blocked === 1) ? 1 : 0,
            $existingLastSeen,
            $existingCreated,
            Database::now(),
            $existing['id'],
        ]);
        $stmt->execute([$telegramId]);
        return [$stmt->fetch(PDO::FETCH_ASSOC) ?: $existing, false];
    }

    private function ensureReferralProfile(PDO $pdo, int $userId, array $source): array
    {
        $stmt = $pdo->prepare('SELECT * FROM referral_profiles WHERE user_id=?');
        $stmt->execute([$userId]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            return $existing;
        }
        $desired = trim((string) ($source['partner_ref_code'] ?? ''));
        if (preg_match('/^[A-Za-z0-9_-]{3,32}$/', $desired) !== 1) {
            $desired = 'p' . bin2hex(random_bytes(6));
        }
        $used = $pdo->prepare('SELECT user_id FROM referral_profiles WHERE referral_code=?');
        $used->execute([$desired]);
        if ($used->fetchColumn() !== false) {
            $desired = 'p' . bin2hex(random_bytes(6));
        }
        $percent = array_key_exists('partner_percent_rub', $source) && $source['partner_percent_rub'] !== null
            ? max(0, min(100, (float) $source['partner_percent_rub']))
            : max(0, min(100, (float) Config::get('referrals.default_percent', 10)));
        $pdo->prepare(
            'INSERT INTO referral_profiles (user_id,commission_percent,balance_rub,referral_code,is_enabled,created_at,updated_at)
             VALUES (?,?,0,?,1,?,?)'
        )->execute([$userId, $percent, $desired, Database::now(), Database::now()]);
        $stmt->execute([$userId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Не удалось создать реферальный профиль при импорте.');
    }

    /**
     * @param array{0:string,1:int,2:int,3:int,4:?int,5:string,6:float,7:string} $values
     */
    private function recordImportedUser(PDO $pdo, array $values): void
    {
        [$importId, $telegramId, $userId, $planId, $subscriptionId, $outcome, $balanceImported, $createdAt] = $values;
        $existing = $pdo->prepare('SELECT balance_imported FROM legacy_import_users WHERE import_id=? AND telegram_id=?');
        $existing->execute([$importId, $telegramId]);
        $previousBalance = $existing->fetchColumn();
        if ($previousBalance !== false) {
            $pdo->prepare(
                'UPDATE legacy_import_users
                 SET user_id=?,plan_id=?,subscription_id=?,outcome="rechecked",balance_imported=?
                 WHERE import_id=? AND telegram_id=?'
            )->execute([
                $userId,
                $planId,
                $subscriptionId,
                round((float) $previousBalance + $balanceImported, 2),
                $importId,
                $telegramId,
            ]);
            return;
        }
        $pdo->prepare(
            'INSERT INTO legacy_import_users (import_id,telegram_id,user_id,plan_id,subscription_id,outcome,balance_imported,created_at)
             VALUES (?,?,?,?,?,?,?,?)'
        )->execute([$importId, $telegramId, $userId, $planId, $subscriptionId, $outcome, $balanceImported, $createdAt]);
    }

    /** @return array{0:?int,1:string,2:bool,3:bool} */
    private function mergeSubscription(PDO $pdo, string $importId, int $userId, int $telegramId, array $source, array $plan, bool $provision): array
    {
        $expiresAt = $this->normalizeDate($source['subscription_end_date'] ?? null);
        if ($expiresAt === null) {
            return [null, 'none', false, false];
        }
        $planId = (int) $plan['id'];
        $stmt = $pdo->prepare('SELECT * FROM subscriptions WHERE user_id=? AND plan_id=? ORDER BY expires_at DESC,id DESC LIMIT 1');
        $stmt->execute([$userId, $planId]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        // The legacy is_active flag is known to become stale. A future paid-until date
        // is the authoritative entitlement signal; an expired date never becomes active.
        $sourceActive = strtotime($expiresAt) > time();
        if ($existing !== null) {
            $hasActiveAccess = $this->hasActiveAccess($pdo, (int) $existing['id']);
            if ($sourceActive) {
                $desiredStatus = $hasActiveAccess ? 'active' : 'provisioning';
                if ((string) $existing['status'] !== $desiredStatus) {
                    $pdo->prepare('UPDATE subscriptions SET status=?,last_error=NULL,updated_at=? WHERE id=?')
                        ->execute([$desiredStatus, Database::now(), $existing['id']]);
                }
            }
            if (strtotime($expiresAt) <= strtotime((string) $existing['expires_at'])) {
                return [(int) $existing['id'], 'kept', $provision && $sourceActive && !$hasActiveAccess, $hasActiveAccess];
            }
            $status = $sourceActive
                ? ($hasActiveAccess ? 'active' : 'provisioning')
                : ((string) $existing['status'] === 'active' ? 'active' : 'expired');
            $pdo->prepare('UPDATE subscriptions SET expires_at=?,status=?,device_limit=?,traffic_gb=?,show_keys=?,updated_at=? WHERE id=?')
                ->execute([
                    $expiresAt,
                    $status,
                    (int) $plan['device_limit'],
                    (int) $plan['traffic_gb'],
                    (int) $plan['show_keys'],
                    Database::now(),
                    $existing['id'],
                ]);
            return [(int) $existing['id'], 'extended', $provision && $sourceActive && !$hasActiveAccess, $hasActiveAccess];
        }
        $createdAt = $this->normalizeDate($source['created_at'] ?? null) ?? Database::now();
        if (strtotime($createdAt) > strtotime($expiresAt)) {
            $createdAt = $expiresAt;
        }
        $payload = json_encode([
            'manual' => true,
            'kind' => 'legacy_import',
            'legacy_import_id' => $importId,
            'legacy_telegram_id' => $telegramId,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $pdo->prepare(
            'INSERT INTO orders (public_id,user_id,plan_id,provider,amount,currency,status,idempotency_key,correlation_id,provider_payload,paid_at,created_at,updated_at)
             VALUES (?,?,?,"yookassa",0,"RUB","paid",?,?,?,?,?,?)'
        )->execute([Id::uuid(), $userId, $planId, Id::uuid(), CorrelationContext::ensure(), $payload, $createdAt, $createdAt, Database::now()]);
        $orderId = (int) $pdo->lastInsertId();
        $status = $sourceActive ? 'provisioning' : 'expired';
        $pdo->prepare(
            'INSERT INTO subscriptions
             (user_id,plan_id,source_order_id,status,subscription_token,device_limit,traffic_gb,show_keys,starts_at,expires_at,created_at,updated_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?)'
        )->execute([
            $userId,
            $planId,
            $orderId,
            $status,
            Id::token(16),
            (int) $plan['device_limit'],
            (int) $plan['traffic_gb'],
            (int) $plan['show_keys'],
            $createdAt,
            $expiresAt,
            $createdAt,
            Database::now(),
        ]);
        return [(int) $pdo->lastInsertId(), 'created', $provision && $sourceActive, false];
    }

    private function hasActiveAccess(PDO $pdo, int $subscriptionId): bool
    {
        $stmt = $pdo->prepare('SELECT 1 FROM vpn_accesses WHERE subscription_id=? AND status="active" LIMIT 1');
        $stmt->execute([$subscriptionId]);
        return $stmt->fetchColumn() !== false;
    }

    private function importAttribution(PDO $pdo, int $userId, int $referrerUserId, ?string $createdAt): bool
    {
        $existing = $pdo->prepare(
            'SELECT c.owner_user_id FROM referral_attributions a JOIN referral_campaigns c ON c.id=a.campaign_id WHERE a.user_id=?'
        );
        $existing->execute([$userId]);
        $owner = $existing->fetchColumn();
        if ($owner !== false) {
            return (int) $owner === $referrerUserId;
        }
        $profile = $pdo->prepare('SELECT referral_code FROM referral_profiles WHERE user_id=?');
        $profile->execute([$referrerUserId]);
        $code = (string) ($profile->fetchColumn() ?: '');
        if ($code === '') {
            return false;
        }
        $campaign = $pdo->prepare('SELECT id FROM referral_campaigns WHERE owner_user_id=? AND code=? LIMIT 1');
        $campaign->execute([$referrerUserId, $code]);
        $campaignId = (string) ($campaign->fetchColumn() ?: '');
        if ($campaignId === '') {
            $campaignId = Id::uuid();
            $pdo->prepare(
                'INSERT INTO referral_campaigns (id,owner_user_id,name,code,is_active,created_at,updated_at) VALUES (?,?,"Персональная ссылка",?,1,?,?)'
            )->execute([$campaignId, $referrerUserId, $code, $createdAt ?? Database::now(), Database::now()]);
        }
        $pdo->prepare('INSERT INTO referral_attributions (user_id,campaign_id,created_at) VALUES (?,?,?)')
            ->execute([$userId, $campaignId, $createdAt ?? Database::now()]);
        return true;
    }

    private function stageFile(int $adminId, string $sourcePath, string $originalName, bool $uploaded): array
    {
        if (!is_file($sourcePath) || is_link($sourcePath)) {
            throw new RuntimeException('Файл импорта не найден.');
        }
        $size = (int) filesize($sourcePath);
        if ($size < 1 || $size > self::MAX_UPLOAD_BYTES) {
            throw new RuntimeException('Размер архива импорта должен быть от 1 байта до 100 МБ.');
        }
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (!in_array($extension, ['zip', 'db', 'sqlite', 'sqlite3'], true)) {
            throw new RuntimeException('Разрешены ZIP-архивы и файлы SQLite.');
        }
        $hash = hash_file('sha256', $sourcePath);
        $existing = Database::connection()->prepare('SELECT * FROM legacy_imports WHERE source_hash=?');
        $existing->execute([$hash]);
        $existingRow = $existing->fetch(PDO::FETCH_ASSOC);
        if ($existingRow) {
            if ((string) $existingRow['status'] === 'completed') {
                throw new RuntimeException('Этот архив уже перенесён. Для сверки и восстановления подписок используйте «Повторно проверить» в его карточке.');
            }
            return $existingRow;
        }
        $id = Id::uuid();
        $directory = BASE_PATH . '/storage/imports';
        $this->ensureDirectory($directory);
        $safeName = preg_replace('/[^A-Za-z0-9._-]+/', '-', basename($originalName)) ?: 'backup.' . $extension;
        $archivePath = $directory . '/' . $id . '-' . $safeName;
        $stored = $uploaded ? move_uploaded_file($sourcePath, $archivePath) : copy($sourcePath, $archivePath);
        if (!$stored) {
            throw new RuntimeException('Не удалось сохранить архив импорта.');
        }
        if (!chmod($archivePath, 0600)) {
            @unlink($archivePath);
            throw new RuntimeException('Не удалось ограничить права архива импорта.');
        }
        $databasePath = $directory . '/' . $id . '.sqlite';
        try {
            if ($extension === 'zip') {
                $this->extractDatabase($archivePath, $databasePath);
            } elseif (!copy($archivePath, $databasePath) || !chmod($databasePath, 0600)) {
                throw new RuntimeException('Не удалось безопасно подготовить SQLite-базу импорта.');
            }
            $summary = $this->analyzeDatabase($databasePath);
            Database::connection()->prepare(
                'INSERT INTO legacy_imports
                 (id,admin_id,source_hash,archive_name,archive_path,database_path,status,summary_json,created_at)
                 VALUES (?,?,?,?,?,?,"analyzed",?,?)'
            )->execute([
                $id,
                $adminId,
                $hash,
                mb_substr(basename($originalName), 0, 255),
                $archivePath,
                $databasePath,
                json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                Database::now(),
            ]);
            return $this->record($id);
        } catch (Throwable $exception) {
            @unlink($archivePath);
            @unlink($databasePath);
            throw $exception;
        }
    }

    private function restageFile(int $adminId, string $id, string $sourcePath, string $originalName, bool $uploaded): array
    {
        $record = $this->record($id);
        if ((string) $record['status'] !== 'completed') {
            throw new RuntimeException('Повторная загрузка доступна только после завершённого импорта.');
        }
        if (!is_file($sourcePath) || is_link($sourcePath)) {
            throw new RuntimeException('Файл для повторной проверки не найден.');
        }
        $size = (int) filesize($sourcePath);
        if ($size < 1 || $size > self::MAX_UPLOAD_BYTES) {
            throw new RuntimeException('Размер архива импорта должен быть от 1 байта до 100 МБ.');
        }
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (!in_array($extension, ['zip', 'db', 'sqlite', 'sqlite3'], true)) {
            throw new RuntimeException('Разрешены ZIP-архивы и файлы SQLite.');
        }
        $hash = (string) hash_file('sha256', $sourcePath);
        if (!hash_equals((string) $record['source_hash'], $hash)) {
            throw new RuntimeException('Для повторной проверки нужно загрузить тот же файл: SHA-256 не совпадает. Другую базу проверьте как новый импорт.');
        }
        $directory = BASE_PATH . '/storage/imports';
        $this->ensureDirectory($directory);
        $safeName = preg_replace('/[^A-Za-z0-9._-]+/', '-', basename($originalName)) ?: 'backup.' . $extension;
        $suffix = bin2hex(random_bytes(5));
        $archivePath = $directory . '/' . $id . '-recheck-' . $suffix . '-' . $safeName;
        $databasePath = $directory . '/' . $id . '-recheck-' . $suffix . '.sqlite';
        $stored = $uploaded ? move_uploaded_file($sourcePath, $archivePath) : copy($sourcePath, $archivePath);
        if (!$stored) {
            throw new RuntimeException('Не удалось сохранить архив для повторной проверки.');
        }
        if (!chmod($archivePath, 0600)) {
            @unlink($archivePath);
            throw new RuntimeException('Не удалось ограничить права архива повторной проверки.');
        }
        try {
            if ($extension === 'zip') {
                $this->extractDatabase($archivePath, $databasePath);
            } elseif (!copy($archivePath, $databasePath) || !chmod($databasePath, 0600)) {
                throw new RuntimeException('Не удалось безопасно подготовить SQLite-базу для повторной проверки.');
            }
            $summary = $this->analyzeDatabase($databasePath);
            Database::connection()->prepare(
                'UPDATE legacy_imports
                 SET admin_id=?,archive_name=?,archive_path=?,database_path=?,status="recheck_ready",summary_json=?,result_json=NULL,error_message=NULL,completed_at=NULL,
                     import_mode=NULL,phase=NULL,checkpoint_json=NULL,parameters_json=NULL,lease_token=NULL,lease_until=NULL,started_at=NULL,updated_at=?,
                     cleanup_status="pending",cleanup_error=NULL
                 WHERE id=?'
            )->execute([
                $adminId,
                mb_substr(basename($originalName), 0, 255),
                $archivePath,
                $databasePath,
                json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                Database::now(),
                $id,
            ]);
            $this->removeStagedFiles($record);
            return $this->record($id);
        } catch (Throwable $exception) {
            @unlink($archivePath);
            @unlink($databasePath);
            throw $exception;
        }
    }

    private function extractDatabase(string $archivePath, string $databasePath): void
    {
        $zip = new ZipArchive();
        if ($zip->open($archivePath) !== true) {
            throw new RuntimeException('ZIP-архив повреждён или не поддерживается.');
        }
        try {
            $candidate = null;
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $name = (string) $zip->getNameIndex($index);
                $normalized = str_replace('\\', '/', $name);
                if ($normalized === '' || str_starts_with($normalized, '/') || preg_match('#(^|/)\.\.(/|$)#', $normalized)) {
                    throw new RuntimeException('В архиве обнаружен опасный путь.');
                }
                if (basename($normalized) === 'vpn_bot.db') {
                    if ($candidate !== null) {
                        throw new RuntimeException('В архиве найдено несколько файлов vpn_bot.db.');
                    }
                    $stat = $zip->statIndex($index);
                    if (!is_array($stat) || (int) ($stat['size'] ?? 0) < 1 || (int) $stat['size'] > self::MAX_DATABASE_BYTES) {
                        throw new RuntimeException('Некорректный размер базы vpn_bot.db.');
                    }
                    $candidate = $name;
                }
            }
            if ($candidate === null) {
                throw new RuntimeException('В архиве отсутствует vpn_bot.db.');
            }
            $input = $zip->getStream($candidate);
            $output = fopen($databasePath, 'xb');
            if ($input === false || $output === false) {
                if (is_resource($input)) {
                    fclose($input);
                }
                throw new RuntimeException('Не удалось извлечь базу из архива.');
            }
            $copied = stream_copy_to_stream($input, $output, self::MAX_DATABASE_BYTES + 1);
            fclose($input);
            fclose($output);
            if ($copied === false || $copied < 1 || $copied > self::MAX_DATABASE_BYTES) {
                @unlink($databasePath);
                throw new RuntimeException('База в архиве повреждена или превышает лимит.');
            }
            if (!chmod($databasePath, 0600)) {
                @unlink($databasePath);
                throw new RuntimeException('Не удалось ограничить права извлечённой базы импорта.');
            }
        } finally {
            $zip->close();
        }
    }

    /** @return array<string,mixed> */
    private function analyzeDatabase(string $path): array
    {
        $source = $this->openSource($path);
        $quickCheck = (string) $source->query('PRAGMA quick_check')->fetchColumn();
        if (strtolower($quickCheck) !== 'ok') {
            throw new RuntimeException('SQLite-база не прошла проверку целостности: ' . mb_substr($quickCheck, 0, 300));
        }
        if (!$this->sourceTableExists($source, 'users')) {
            throw new RuntimeException('В базе отсутствует таблица users.');
        }
        $columns = array_column($source->query('PRAGMA table_info(users)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        foreach (['telegram_id', 'subscription_end_date', 'is_active', 'invited_by', 'partner_balance_rub'] as $required) {
            if (!in_array($required, $columns, true)) {
                throw new RuntimeException('Неподдерживаемая структура старой базы: отсутствует users.' . $required . '.');
            }
        }
        $this->assertLogicalBudget($source);
        $users = (int) $source->query('SELECT COUNT(*) FROM users')->fetchColumn();
        if ($users > $this->maxUsers()) {
            throw new RuntimeException('В одном архиве поддерживается не более ' . $this->maxUsers() . ' пользователей.');
        }
        $active = (int) $source->query(
            "SELECT COUNT(*) FROM users WHERE subscription_end_date IS NOT NULL AND datetime(subscription_end_date)>datetime('now')"
        )->fetchColumn();
        $flagActive = (int) $source->query('SELECT COUNT(*) FROM users WHERE is_active=1')->fetchColumn();
        $flagMismatch = (int) $source->query(
            "SELECT COUNT(*) FROM users
             WHERE (is_active=1 AND (subscription_end_date IS NULL OR datetime(subscription_end_date)<=datetime('now')))
                OR (COALESCE(is_active,0)<>1 AND subscription_end_date IS NOT NULL AND datetime(subscription_end_date)>datetime('now'))"
        )->fetchColumn();
        $expired = (int) $source->query(
            "SELECT COUNT(*) FROM users WHERE subscription_end_date IS NOT NULL AND datetime(subscription_end_date)<=datetime('now')"
        )->fetchColumn();
        $missingExpiry = (int) $source->query(
            "SELECT COUNT(*) FROM users WHERE subscription_end_date IS NULL OR trim(subscription_end_date)=''"
        )->fetchColumn();
        $referrals = (int) $source->query('SELECT COUNT(*) FROM users WHERE invited_by IS NOT NULL AND invited_by>0')->fetchColumn();
        $partners = (int) $source->query('SELECT COUNT(*) FROM users WHERE COALESCE(partner_balance_rub,0)<>0')->fetchColumn();
        $balance = round((float) $source->query('SELECT COALESCE(SUM(partner_balance_rub),0) FROM users')->fetchColumn(), 2);
        $accruals = $this->sourceTableExists($source, 'partner_accruals')
            ? (int) $source->query('SELECT COUNT(*) FROM partner_accruals')->fetchColumn()
            : 0;
        return compact('users', 'active', 'flagActive', 'flagMismatch', 'expired', 'missingExpiry', 'referrals', 'partners', 'balance', 'accruals');
    }

    private function openSource(string $path): PDO
    {
        if (!is_file($path) || is_link($path) || filesize($path) < 16) {
            throw new RuntimeException('SQLite-база импорта не найдена или пуста.');
        }
        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA query_only = ON');
        $pdo->exec('PRAGMA busy_timeout = 5000');
        return $pdo;
    }

    private function sourceTableExists(PDO $source, string $table): bool
    {
        $stmt = $source->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name=?");
        $stmt->execute([$table]);
        return $stmt->fetchColumn() !== false;
    }

    private function record(string $id): array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM legacy_imports WHERE id=?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new RuntimeException('Импорт не найден.');
        }
        $row['summary'] = $this->decodeJson($row['summary_json'] ?? null);
        $row['result'] = $this->decodeJson($row['result_json'] ?? null);
        return $row;
    }

    /** @return array<string,mixed> */
    private function decodeJson(mixed $value): array
    {
        $decoded = json_decode((string) $value, true);
        return is_array($decoded) ? $decoded : [];
    }

    /** @return array{0:?string,1:?string} */
    private function splitName(string $name): array
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($name === '') {
            return [null, null];
        }
        $parts = explode(' ', $name, 2);
        return [mb_substr($parts[0], 0, 120), isset($parts[1]) ? mb_substr($parts[1], 0, 120) : null];
    }

    private function normalizeDate(mixed $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        try {
            return (new DateTimeImmutable($value))
                ->setTimezone(new DateTimeZone((string) Config::get('app.timezone', 'Europe/Moscow')))
                ->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return null;
        }
    }

    private function removeStagedFiles(array $record): void
    {
        foreach (['archive_path', 'database_path'] as $key) {
            $path = (string) ($record[$key] ?? '');
            if ($path !== '' && is_file($path)) {
                @unlink($path);
            }
        }
    }

    private function ensureDirectory(string $directory): void
    {
        if (is_link($directory)) {
            throw new RuntimeException('Каталог импорта не может быть symlink.');
        }
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Не удалось создать каталог импорта.');
        }
        if (!chmod($directory, 0700)) {
            throw new RuntimeException('Не удалось ограничить права каталога импорта.');
        }
    }
}

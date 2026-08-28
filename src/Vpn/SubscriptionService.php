<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Vpn;

use PDO;
use RuntimeException;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\HttpClient;
use Vpn\Cabinet\Core\Id;
use Vpn\Cabinet\Core\Logger;
use Vpn\Cabinet\Core\OutboundRequestOptions;
use Vpn\Cabinet\Core\Web;
use Vpn\Cabinet\Release\ReleaseIdentity;
use Vpn\Cabinet\Vpn\Subscription\NormalizedSubscription;
use Vpn\Cabinet\Vpn\Subscription\SubscriptionNormalizer;
use Throwable;

final class SubscriptionService
{
    public function __construct(
        private readonly HttpClient $http = new HttpClient(),
        private readonly SubscriptionNormalizer $normalizer = new SubscriptionNormalizer(),
    ) {
    }

    public function find(string $token): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT s.*, p.name AS plan_name, p.description AS plan_description, p.show_keys AS plan_show_keys,
                    u.first_name, sn.display_name AS subscription_name
             FROM subscriptions s
             JOIN plans p ON p.id=s.plan_id
             JOIN users u ON u.id=s.user_id
             LEFT JOIN subscription_names sn ON sn.subscription_id=s.id AND sn.user_id=s.user_id
             WHERE s.subscription_token=?'
        );
        $stmt->execute([$token]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function findTombstone(string $token): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT subscription_token,plan_name,deleted_at FROM subscription_tombstones WHERE subscription_token=?'
        );
        $stmt->execute([$token]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function noticeText(string $reason): string
    {
        $settings = [
            'expired' => ['subscriptions.notice_expired', 'Срок подписки закончился. Продлите доступ в личном кабинете.'],
            'inactive' => ['subscriptions.notice_expired', 'Подписка пока неактивна. Обновите её через несколько минут.'],
            'deleted' => ['subscriptions.notice_deleted', 'Подписка удалена. Получите новую подписку в личном кабинете или обратитесь в поддержку.'],
            SubscriptionAccessException::DEVICE_LIMIT => ['subscriptions.notice_device_limit', 'Превышено количество устройств. Удалите ненужное устройство в личном кабинете или расширьте лимит.'],
            SubscriptionAccessException::HWID_MISSING => ['subscriptions.notice_hwid_missing', 'Приложение не передаёт HWID. Используйте поддерживаемое приложение или обратитесь в поддержку.'],
        ];
        [$key, $fallback] = $settings[$reason] ?? ['subscriptions.notice_expired', 'Доступ временно недоступен. Обратитесь в поддержку.'];
        $configured = trim((string) Config::get($key, ''));
        return mb_substr($configured !== '' ? $configured : $fallback, 0, 1000);
    }

    public function noticePayload(string $reason): string
    {
        $notice = $this->noticeText($reason);
        $placeholder = 'vless://00000000-0000-4000-8000-000000000000@127.0.0.1:1?encryption=none&type=tcp#' . rawurlencode($notice);
        return base64_encode($placeholder . "\n");
    }

    /** @return list<array<string,mixed>> */
    public function customNoticesForPlan(?int $planId): array
    {
        $sql = 'SELECT n.*,p.name plan_name
                FROM subscription_notes n
                LEFT JOIN plans p ON p.id=n.plan_id
                WHERE n.is_active=1 AND ';
        $params = [];
        if ($planId !== null && $planId > 0) {
            $sql .= '(n.plan_id IS NULL OR n.plan_id=?)';
            $params[] = $planId;
        } else {
            $sql .= 'n.plan_id IS NULL';
        }
        $sql .= ' ORDER BY n.sort_order,n.created_at,n.id';
        $stmt = Database::connection()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string,mixed>> */
    public function allCustomNotices(): array
    {
        return Database::connection()->query(
            'SELECT n.*,p.name plan_name
             FROM subscription_notes n
             LEFT JOIN plans p ON p.id=n.plan_id
             ORDER BY n.sort_order,n.created_at,n.id'
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string,mixed> */
    public function saveCustomNotice(?string $id, string $title, string $body, ?int $planId, bool $isActive, int $sortOrder): array
    {
        $title = trim($title);
        $body = trim($body);
        if ($title === '' || $body === '') {
            throw new RuntimeException('Укажите заголовок и текст постоянного примечания.');
        }
        if (mb_strlen($title) > 160) {
            throw new RuntimeException('Заголовок не должен превышать 160 символов.');
        }
        if (mb_strlen($body) > 2000) {
            throw new RuntimeException('Текст примечания не должен превышать 2000 символов.');
        }
        if ($planId !== null && $planId > 0) {
            $plan = Database::connection()->prepare('SELECT id FROM plans WHERE id=?');
            $plan->execute([$planId]);
            if (!$plan->fetchColumn()) {
                throw new RuntimeException('Выбранный тариф не найден.');
            }
        } else {
            $planId = null;
        }
        $sortOrder = max(-10000, min(10000, $sortOrder));
        $now = Database::now();
        if ($id !== null && $id !== '') {
            $exists = Database::connection()->prepare('SELECT id FROM subscription_notes WHERE id=?');
            $exists->execute([$id]);
            if (!$exists->fetchColumn()) {
                throw new RuntimeException('Постоянное примечание не найдено.');
            }
            Database::connection()->prepare(
                'UPDATE subscription_notes SET title=?,body=?,plan_id=?,is_active=?,sort_order=?,updated_at=? WHERE id=?'
            )->execute([$title, $body, $planId, $isActive ? 1 : 0, $sortOrder, $now, $id]);
        } else {
            $id = Id::uuid();
            Database::connection()->prepare(
                'INSERT INTO subscription_notes (id,title,body,plan_id,is_active,sort_order,created_at,updated_at)
                 VALUES (?,?,?,?,?,?,?,?)'
            )->execute([$id, $title, $body, $planId, $isActive ? 1 : 0, $sortOrder, $now, $now]);
        }
        $stmt = Database::connection()->prepare(
            'SELECT n.*,p.name plan_name FROM subscription_notes n LEFT JOIN plans p ON p.id=n.plan_id WHERE n.id=?'
        );
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Не удалось сохранить примечание.');
    }

    public function deleteCustomNotice(string $id): bool
    {
        $stmt = Database::connection()->prepare('DELETE FROM subscription_notes WHERE id=?');
        $stmt->execute([$id]);
        return $stmt->rowCount() > 0;
    }

    public function clientPayload(array $subscription): string
    {
        $this->assertActive($subscription);
        $this->registerDevice($subscription);
        $cacheFile = BASE_PATH . '/storage/cache/subscription-' . (int) $subscription['id'] . '.txt';
        $cacheSeconds = max(0, (int) Config::get('subscriptions.cache_seconds', 30));
        if ($cacheSeconds > 0 && is_file($cacheFile) && filemtime($cacheFile) !== false && filemtime($cacheFile) >= time() - $cacheSeconds) {
            $cached = file_get_contents($cacheFile);
            if ($cached !== false && $cached !== '') {
                return $cached;
            }
        }
        $links = $this->clientLinks($subscription);
        // Завершающий перевод строки устраняет ошибки строгих парсеров подписок.
        $payload = base64_encode(implode("\n", $links) . "\n");
        @file_put_contents($cacheFile, $payload, LOCK_EX);
        return $payload;
    }

    public function normalizedModel(array $subscription): NormalizedSubscription
    {
        $this->assertActive($subscription);
        $this->registerDevice($subscription);
        return $this->normalizer->normalize($subscription, $this->clientLinks($subscription));
    }

    /** @return list<string> */
    private function clientLinks(array $subscription): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT a.id, a.node_id, a.remote_subscription_url, a.raw_links, n.verify_tls, n.tls_ca_file FROM vpn_accesses a JOIN vpn_nodes n ON n.id=a.node_id
             WHERE a.subscription_id=? AND a.status="active" ORDER BY a.id'
        );
        $stmt->execute([$subscription['id']]);
        $links = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $access) {
            // Ключи сохраняются во время выдачи доступа. Отдаём их сразу, чтобы
            // публичная sub-ссылка не зависела от скорости и доступности каждого
            // внутреннего subscription endpoint 3X-UI. Иначе несколько медленных
            // узлов последовательно задерживают ответ и VPN-клиент отменяет импорт.
            $nodeLinks = $this->decodeStoredLinks((string) ($access['raw_links'] ?? ''));
            $remoteUrl = trim((string) ($access['remote_subscription_url'] ?? ''));
            if ($nodeLinks === [] && $remoteUrl !== '') {
                try {
                    $response = $this->remoteRequest($remoteUrl, $this->upstreamHeaders(), $access);
                    if ($response['status'] >= 200 && $response['status'] < 300) {
                        $nodeLinks = ProvisioningService::extractLinks($response['body']);
                        if ($nodeLinks !== []) {
                            Database::connection()->prepare('UPDATE vpn_accesses SET raw_links=?, last_error=NULL WHERE id=?')->execute([
                                json_encode($nodeLinks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                                $access['id'],
                            ]);
                        }
                    } else {
                        Logger::warning('Upstream subscription returned an error; using stored links', [
                            'access_id' => $access['id'],
                            'status' => $response['status'],
                        ]);
                    }
                } catch (Throwable $exception) {
                    Logger::warning('Upstream subscription is unavailable; using stored links', [
                        'access_id' => $access['id'],
                        'error' => $exception->getMessage(),
                    ]);
                }
            }
            $links = array_merge($links, $this->applyNodeNames((int) $access['node_id'], $nodeLinks));
        }
        $links = array_values(array_unique($links));
        if ($links === []) {
            throw new RuntimeException('На узлах временно нет доступных конфигураций');
        }
        return $links;
    }

    /** @return list<string> */
    public function storedLinks(int $subscriptionId): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT node_id,raw_links FROM vpn_accesses WHERE subscription_id=? AND status="active" ORDER BY id'
        );
        $stmt->execute([$subscriptionId]);
        $links = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $access) {
            $stored = $this->decodeStoredLinks((string) $access['raw_links']);
            $links = array_merge($links, $this->applyNodeNames((int) $access['node_id'], $stored));
        }
        return array_values(array_unique($links));
    }

    /**
     * Возвращает ключи для разрешённого публичного показа. Если старый доступ ещё
     * не сохранил raw_links, один раз получает их с узла без регистрации устройства.
     *
     * @return list<string>
     */
    public function visibleLinks(int $subscriptionId): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT a.id,a.node_id,a.remote_subscription_url,a.raw_links,n.verify_tls,n.tls_ca_file
             FROM vpn_accesses a JOIN vpn_nodes n ON n.id=a.node_id
             WHERE a.subscription_id=? AND a.status="active" ORDER BY a.id'
        );
        $stmt->execute([$subscriptionId]);
        $links = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $access) {
            $nodeLinks = $this->decodeStoredLinks((string) ($access['raw_links'] ?? ''));
            $remoteUrl = trim((string) ($access['remote_subscription_url'] ?? ''));
            if ($nodeLinks === [] && $remoteUrl !== '') {
                try {
                    $response = $this->remoteRequest(
                        $remoteUrl,
                        ['User-Agent' => ReleaseIdentity::current()->userAgent('VPN-Cabinet-Key-Preview'), 'Accept' => 'text/plain, */*'],
                        $access,
                    );
                    if ($response['status'] >= 200 && $response['status'] < 300) {
                        $nodeLinks = ProvisioningService::extractLinks((string) $response['body']);
                        if ($nodeLinks !== []) {
                            Database::connection()->prepare('UPDATE vpn_accesses SET raw_links=?,last_error=NULL WHERE id=?')->execute([
                                json_encode($nodeLinks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                                $access['id'],
                            ]);
                        }
                    }
                } catch (Throwable $exception) {
                    Logger::warning('Failed to load visible subscription keys', [
                        'access_id' => $access['id'],
                        'error' => $exception->getMessage(),
                    ]);
                }
            }
            $links = array_merge($links, $this->applyNodeNames((int) $access['node_id'], $nodeLinks));
        }
        return array_values(array_unique($links));
    }

    public function deviceCount(int $subscriptionId): int
    {
        $stmt = Database::connection()->prepare('SELECT COUNT(*) FROM device_registrations WHERE subscription_id=? AND label NOT LIKE "ua:%"');
        $stmt->execute([$subscriptionId]);
        return (int) $stmt->fetchColumn();
    }

    /** @return list<array<string,mixed>> */
    public function devices(int $subscriptionId): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT id,subscription_id,fingerprint_hash,label,user_agent,first_seen_at,last_seen_at
             FROM device_registrations WHERE subscription_id=? AND label NOT LIKE "ua:%" ORDER BY last_seen_at DESC,id DESC'
        );
        $stmt->execute([$subscriptionId]);
        $devices = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($devices as &$device) {
            $device['display_name'] = self::deviceDisplayName($device);
            $device['short_id'] = strtoupper(substr((string) $device['fingerprint_hash'], 0, 6));
        }
        unset($device);
        return $devices;
    }

    public function removeDevice(int $subscriptionId, int $deviceId): bool
    {
        $stmt = Database::connection()->prepare(
            'DELETE FROM device_registrations WHERE id=? AND subscription_id=? AND label NOT LIKE "ua:%"'
        );
        $stmt->execute([$deviceId, $subscriptionId]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Проверяет фактический источник и итоговый формат подписки, не занимая слот устройства.
     *
     * @return array{link_count:int,payload_bytes:int,schemes:array<string,int>,accesses:list<array<string,mixed>>,public_http_status:?int,public_content_type:string}
     */
    public function diagnose(int $subscriptionId, bool $checkPublicUrl = true): array
    {
        $stmt = Database::connection()->prepare('SELECT id,status,expires_at,subscription_token FROM subscriptions WHERE id=?');
        $stmt->execute([$subscriptionId]);
        $subscription = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$subscription) {
            throw new RuntimeException('Подписка не найдена');
        }
        if ($subscription['status'] !== 'active' || strtotime((string) $subscription['expires_at']) <= time()) {
            throw new RuntimeException('Подписка неактивна или истекла');
        }

        $stmt = Database::connection()->prepare(
            'SELECT a.id,a.node_id,a.status,a.remote_subscription_url,a.raw_links,a.last_error,n.name node_name,n.verify_tls,n.tls_ca_file
             FROM vpn_accesses a JOIN vpn_nodes n ON n.id=a.node_id WHERE a.subscription_id=? ORDER BY a.id'
        );
        $stmt->execute([$subscriptionId]);
        $links = [];
        $accesses = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $access) {
            $storedLinks = $this->decodeStoredLinks((string) ($access['raw_links'] ?? ''));
            $liveLinks = [];
            $httpStatus = null;
            $error = trim((string) ($access['last_error'] ?? ''));
            $remoteUrl = trim((string) ($access['remote_subscription_url'] ?? ''));
            if ($access['status'] === 'active' && $remoteUrl !== '') {
                try {
                    $response = $this->remoteRequest(
                        $remoteUrl,
                        ['User-Agent' => ReleaseIdentity::current()->userAgent('VPN-Cabinet-Diagnostics'), 'Accept' => 'text/plain, */*'],
                        $access,
                    );
                    $httpStatus = (int) $response['status'];
                    if ($httpStatus >= 200 && $httpStatus < 300) {
                        $liveLinks = ProvisioningService::extractLinks((string) $response['body']);
                        if ($liveLinks === []) {
                            $error = 'HTTP ' . $httpStatus . ': ответ не содержит поддерживаемых DNS-ключей';
                        } else {
                            $error = '';
                        }
                    } else {
                        $error = 'HTTP ' . $httpStatus;
                    }
                } catch (Throwable $exception) {
                    $error = $exception->getMessage();
                }
            }
            $effectiveLinks = $liveLinks !== [] ? $liveLinks : $storedLinks;
            if ($access['status'] === 'active') {
                $links = array_merge($links, $this->applyNodeNames((int) $access['node_id'], $effectiveLinks));
            }
            $accesses[] = [
                'node_name' => (string) $access['node_name'],
                'status' => (string) $access['status'],
                'http_status' => $httpStatus,
                'live_links' => count($liveLinks),
                'stored_links' => count($storedLinks),
                'effective_links' => count($effectiveLinks),
                'error' => $error,
            ];
        }

        $links = array_values(array_unique($links));
        if ($links === []) {
            $details = array_values(array_filter(array_map(
                static fn (array $access): string => $access['error'] !== '' ? $access['node_name'] . ': ' . $access['error'] : '',
                $accesses
            )));
            throw new RuntimeException('В подписке нет доступных конфигураций' . ($details !== [] ? '. ' . implode('; ', $details) : ''));
        }
        $schemes = [];
        foreach ($links as $link) {
            if (preg_match('#^([a-z0-9]+)://#i', $link, $matches) === 1) {
                $scheme = strtolower($matches[1]);
                $schemes[$scheme] = ($schemes[$scheme] ?? 0) + 1;
            }
        }
        ksort($schemes);
        $payload = base64_encode(implode("\n", $links));
        if (base64_decode($payload, true) === false) {
            throw new RuntimeException('Не удалось сформировать корректный Base64-ответ');
        }
        $publicHttpStatus = null;
        $publicContentType = '';
        if ($checkPublicUrl) {
            $publicUrl = rtrim((string) Config::get('app.subscription_url'), '/') . '/s/' . $subscription['subscription_token'];
            try {
                $response = $this->http->requestSecure(
                    'GET',
                    $publicUrl,
                    ['User-Agent' => 'Karing/1.2 ' . ReleaseIdentity::current()->userAgent('VPN-Cabinet-Diagnostics'), 'Accept' => 'text/plain, */*'],
                    null,
                    null,
                    new OutboundRequestOptions(timeout: 20, maxResponseBytes: 1048576, maxRedirects: 3),
                );
            } catch (Throwable $exception) {
                throw new RuntimeException('Публичный адрес подписки недоступен: ' . $exception->getMessage(), 0, $exception);
            }
            $publicHttpStatus = (int) $response['status'];
            $publicContentType = (string) ($response['headers']['content-type'] ?? 'не указан');
            if ($publicHttpStatus < 200 || $publicHttpStatus >= 300) {
                throw new RuntimeException('Публичный адрес подписки вернул HTTP ' . $publicHttpStatus);
            }
            $publicLinks = ProvisioningService::extractLinks((string) $response['body']);
            if ($publicLinks === []) {
                throw new RuntimeException('Публичный адрес вернул ответ без DNS-ключей (Content-Type: ' . $publicContentType . ')');
            }
            if (count($publicLinks) !== count($links)) {
                throw new RuntimeException('Публичный адрес вернул ' . count($publicLinks) . ' ключей вместо ожидаемых ' . count($links));
            }
        }
        return [
            'link_count' => count($links),
            'payload_bytes' => strlen($payload),
            'schemes' => $schemes,
            'accesses' => $accesses,
            'public_http_status' => $publicHttpStatus,
            'public_content_type' => $publicContentType,
        ];
    }

    /**
     * @param array<string,string> $headers
     * @param array<string,mixed> $access
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed}
     */
    private function remoteRequest(string $url, array $headers, array $access): array
    {
        $caFile = null;
        $caName = trim((string) ($access['tls_ca_file'] ?? ''));
        if ($caName !== '') {
            if (basename($caName) !== $caName || preg_match('/^[A-Za-z0-9._-]+\.pem$/', $caName) !== 1) {
                throw new RuntimeException('Некорректная настройка private CA узла.');
            }
            $caFile = BASE_PATH . '/resources/certs/private/' . $caName;
        }
        return $this->http->requestSecure(
            'GET',
            $url,
            $headers,
            null,
            null,
            new OutboundRequestOptions(
                verifyTls: (bool) ($access['verify_tls'] ?? true),
                caFile: $caFile,
                timeout: 20,
                maxResponseBytes: 1048576,
                maxRedirects: 3,
            ),
        );
    }

    private function assertActive(array $subscription): void
    {
        if (($subscription['status'] ?? null) !== 'active' || strtotime((string) ($subscription['expires_at'] ?? '')) <= time()) {
            throw new RuntimeException('Подписка неактивна или истекла');
        }
    }

    private function registerDevice(array $subscription): void
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = trim((string) $value);
            }
        }
        $identifier = '';
        foreach ((array) Config::get('subscriptions.device_id_headers', []) as $header) {
            $candidate = trim((string) ($headers[strtolower((string) $header)] ?? ''));
            if ($candidate !== '') {
                $identifier = strtolower((string) $header) . ':' . $candidate;
                break;
            }
        }
        if ($identifier === '') {
            throw new SubscriptionAccessException(
                SubscriptionAccessException::HWID_MISSING,
                'Приложение не передало стабильный HWID'
            );
        }
        $ua = mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? 'unknown-client'), 0, 500);
        $fingerprint = hash('sha256', (string) $subscription['subscription_token'] . '|' . $identifier);

        Database::transaction(static function (PDO $pdo) use ($subscription, $fingerprint, $identifier, $ua): void {
            $lock = $pdo->prepare(Database::forUpdate('SELECT id FROM subscriptions WHERE id=?'));
            $lock->execute([$subscription['id']]);
            if (!$lock->fetchColumn()) {
                throw new RuntimeException('Подписка не найдена');
            }
            $stmt = $pdo->prepare('SELECT id FROM device_registrations WHERE subscription_id=? AND fingerprint_hash=?');
            $stmt->execute([$subscription['id'], $fingerprint]);
            $id = $stmt->fetchColumn();
            if ($id) {
                $pdo->prepare('UPDATE device_registrations SET last_seen_at=?, ip_address=? WHERE id=?')->execute([Database::now(), Web::ip(), $id]);
                return;
            }
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM device_registrations WHERE subscription_id=? AND label NOT LIKE "ua:%"');
            $stmt->execute([$subscription['id']]);
            if ((int) $stmt->fetchColumn() >= (int) $subscription['device_limit']) {
                throw new SubscriptionAccessException(
                    SubscriptionAccessException::DEVICE_LIMIT,
                    'Достигнут лимит устройств для этого тарифа'
                );
            }
            $pdo->prepare(
                'INSERT INTO device_registrations (subscription_id, fingerprint_hash, label, user_agent, ip_address)
                 VALUES (?, ?, ?, ?, ?)'
            )->execute([$subscription['id'], $fingerprint, mb_substr($identifier, 0, 190), $ua, Web::ip()]);
        });
    }

    private static function deviceDisplayName(array $device): string
    {
        $userAgent = mb_strtolower(trim((string) ($device['user_agent'] ?? '')));
        $application = match (true) {
            str_contains($userAgent, 'karing') => 'Karing',
            str_contains($userAgent, 'hiddify') => 'Hiddify',
            str_contains($userAgent, 'v2rayng') => 'v2rayNG',
            str_contains($userAgent, 'incy') => 'INCY',
            str_contains($userAgent, 'streisand') => 'Streisand',
            str_contains($userAgent, 'nekobox') => 'NekoBox',
            default => 'DNS-клиент',
        };
        $platform = match (true) {
            str_contains($userAgent, 'android') => 'Android',
            str_contains($userAgent, 'iphone'), str_contains($userAgent, 'ipad'), str_contains($userAgent, 'ios') => 'iOS',
            str_contains($userAgent, 'windows') => 'Windows',
            str_contains($userAgent, 'macintosh'), str_contains($userAgent, 'macos') => 'macOS',
            str_contains($userAgent, 'linux') => 'Linux',
            default => '',
        };
        return $application . ($platform !== '' ? ' · ' . $platform : '');
    }

    private function upstreamHeaders(): array
    {
        $headers = [
            'User-Agent' => (string) ($_SERVER['HTTP_USER_AGENT'] ?? ReleaseIdentity::current()->userAgent()),
            'Accept' => 'text/plain, */*',
        ];
        foreach ((array) Config::get('subscriptions.device_id_headers', []) as $header) {
            $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', (string) $header));
            $value = trim((string) ($_SERVER[$serverKey] ?? ''));
            if ($value !== '') {
                $headers[(string) $header] = $value;
            }
        }
        return $headers;
    }

    /** @return list<string> */
    private function decodeStoredLinks(string $payload): array
    {
        $stored = json_decode($payload, true);
        if (!is_array($stored)) {
            return [];
        }
        return array_values(array_filter($stored, static fn (mixed $link): bool => is_string($link) && $link !== ''));
    }

    /** @param list<string> $links @return list<string> */
    private function applyNodeNames(int $nodeId, array $links): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT i.protocol,i.port,i.source_name,i.display_name,COALESCE(o.sort_order,100000+i.inbound_id) sort_order
             FROM vpn_inbounds i LEFT JOIN vpn_inbound_order o ON o.node_id=i.node_id AND o.inbound_id=i.inbound_id
             WHERE i.node_id=? ORDER BY sort_order,i.inbound_id'
        );
        $stmt->execute([$nodeId]);
        return SubscriptionLinkNamer::apply($links, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }
}

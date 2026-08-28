<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Vpn\Subscription;

use PDO;
use PDOException;
use RuntimeException;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Id;
use Vpn\Cabinet\Operations\CorrelationContext;

final class SubscriptionTemplateService
{
    public function __construct(
        private readonly TemplateValidator $validator = new TemplateValidator(),
        private readonly SubscriptionOutputRenderer $renderer = new SubscriptionOutputRenderer(),
    ) {
    }

    /** @return list<array<string,mixed>> */
    public function all(): array
    {
        $sets = Database::connection()->query(
            'SELECT * FROM subscription_template_sets ORDER BY format,template_key'
        )->fetchAll(PDO::FETCH_ASSOC);
        $statement = Database::connection()->prepare(
            'SELECT * FROM subscription_template_versions WHERE template_key=? ORDER BY version DESC'
        );
        foreach ($sets as &$set) {
            $statement->execute([$set['template_key']]);
            $set['versions'] = $statement->fetchAll(PDO::FETCH_ASSOC);
        }
        unset($set);
        return $sets;
    }

    /** @return array<string,mixed> */
    public function active(string $templateKey, ?string $expectedFormat = null): array
    {
        $statement = Database::connection()->prepare(
            'SELECT s.template_key,s.name,s.format,s.active_version,s.revision,v.id version_id,v.version,v.config_json,v.created_by_admin_id,v.created_at
             FROM subscription_template_sets s
             JOIN subscription_template_versions v ON v.template_key=s.template_key AND v.version=s.active_version
             WHERE s.template_key=?'
        );
        $statement->execute([$templateKey]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new RuntimeException('Активный шаблон не найден: ' . $templateKey);
        }
        if ($expectedFormat !== null && (string) $row['format'] !== $expectedFormat) {
            throw new RuntimeException('Формат активного шаблона не совпадает с генератором.');
        }
        $row['config'] = $this->validator->decode((string) $row['format'], (string) $row['config_json']);
        return $row;
    }

    /** @return array{changed:bool,template_key:string,format:string,version:int,active_version:?int} */
    public function saveVersion(
        string $templateKey,
        string $name,
        string $format,
        string $configJson,
        bool $activate,
        int $adminId,
        string $ipAddress,
    ): array {
        $templateKey = self::key($templateKey, 'Код шаблона');
        $name = self::name($name);
        $config = $this->validator->decode($format, $configJson);
        $canonical = TemplateValidator::canonicalJson($config);

        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                $result = Database::transaction(function (PDO $pdo) use ($templateKey, $name, $format, $canonical, $activate, $adminId, $ipAddress): ?array {
                    $statement = $pdo->prepare(Database::forUpdate('SELECT * FROM subscription_template_sets WHERE template_key=?'));
                    $statement->execute([$templateKey]);
                    $set = $statement->fetch(PDO::FETCH_ASSOC);
                    $now = Database::now();
                    if (!$set) {
                        $version = 1;
                        $pdo->prepare(
                            'INSERT INTO subscription_template_sets (template_key,name,format,active_version,version_counter,revision,created_at,updated_at)
                             VALUES (?,?,?,?,1,1,?,?)'
                        )->execute([$templateKey, $name, $format, $activate ? 1 : null, $now, $now]);
                        $pdo->prepare(
                            'INSERT INTO subscription_template_versions (id,template_key,version,config_json,created_by_admin_id,created_at) VALUES (?,?,?,?,?,?)'
                        )->execute([Id::uuid(), $templateKey, $version, $canonical, $adminId, $now]);
                        self::audit($pdo, $adminId, 'subscription_template.version.create', 'subscription_template', $templateKey, [
                            'format' => $format,
                            'version' => $version,
                            'active' => $activate,
                            'config_sha256' => hash('sha256', $canonical),
                        ], $ipAddress);
                        return ['changed' => true, 'template_key' => $templateKey, 'format' => $format, 'version' => $version, 'active_version' => $activate ? 1 : null];
                    }
                    if ((string) $set['format'] !== $format) {
                        throw new RuntimeException('Формат существующего набора шаблонов менять нельзя.');
                    }
                    $latest = $pdo->prepare('SELECT version,config_json FROM subscription_template_versions WHERE template_key=? ORDER BY version DESC LIMIT 1');
                    $latest->execute([$templateKey]);
                    $latestRow = $latest->fetch(PDO::FETCH_ASSOC);
                    if ($latestRow && hash_equals((string) $latestRow['config_json'], $canonical) && (string) $set['name'] === $name) {
                        $version = (int) $latestRow['version'];
                        if (!$activate || (int) ($set['active_version'] ?? 0) === $version) {
                            return ['changed' => false, 'template_key' => $templateKey, 'format' => $format, 'version' => $version, 'active_version' => $set['active_version'] !== null ? (int) $set['active_version'] : null];
                        }
                        $updated = $pdo->prepare('UPDATE subscription_template_sets SET active_version=?,revision=revision+1,updated_at=? WHERE template_key=? AND revision=?');
                        $updated->execute([$version, $now, $templateKey, (int) $set['revision']]);
                        if ($updated->rowCount() !== 1) {
                            return null;
                        }
                        self::audit($pdo, $adminId, 'subscription_template.version.activate', 'subscription_template', $templateKey, [
                            'format' => $format,
                            'version' => $version,
                            'previous_version' => $set['active_version'] !== null ? (int) $set['active_version'] : null,
                        ], $ipAddress);
                        return ['changed' => true, 'template_key' => $templateKey, 'format' => $format, 'version' => $version, 'active_version' => $version];
                    }

                    $version = (int) $set['version_counter'] + 1;
                    $updated = $pdo->prepare(
                        'UPDATE subscription_template_sets
                         SET name=?,version_counter=?,active_version=?,revision=revision+1,updated_at=?
                         WHERE template_key=? AND revision=?'
                    );
                    $updated->execute([
                        $name,
                        $version,
                        $activate ? $version : $set['active_version'],
                        $now,
                        $templateKey,
                        (int) $set['revision'],
                    ]);
                    if ($updated->rowCount() !== 1) {
                        return null;
                    }
                    $pdo->prepare(
                        'INSERT INTO subscription_template_versions (id,template_key,version,config_json,created_by_admin_id,created_at) VALUES (?,?,?,?,?,?)'
                    )->execute([Id::uuid(), $templateKey, $version, $canonical, $adminId, $now]);
                    self::audit($pdo, $adminId, 'subscription_template.version.create', 'subscription_template', $templateKey, [
                        'format' => $format,
                        'version' => $version,
                        'active' => $activate,
                        'config_sha256' => hash('sha256', $canonical),
                    ], $ipAddress);
                    return [
                        'changed' => true,
                        'template_key' => $templateKey,
                        'format' => $format,
                        'version' => $version,
                        'active_version' => $activate ? $version : ($set['active_version'] !== null ? (int) $set['active_version'] : null),
                    ];
                });
                if ($result !== null) {
                    return $result;
                }
            } catch (PDOException $exception) {
                if (!self::isUniqueConflict($exception) || $attempt === 2) {
                    throw $exception;
                }
            }
        }
        throw new RuntimeException('Не удалось сохранить версию шаблона из-за конкурентного изменения.');
    }

    /** @return array{changed:bool,template_key:string,format:string,version:int,active_version:int} */
    public function activate(string $templateKey, int $version, int $adminId, string $ipAddress): array
    {
        $templateKey = self::key($templateKey, 'Код шаблона');
        if ($version < 1) {
            throw new RuntimeException('Некорректная версия шаблона.');
        }
        return Database::transaction(function (PDO $pdo) use ($templateKey, $version, $adminId, $ipAddress): array {
            $statement = $pdo->prepare(Database::forUpdate('SELECT * FROM subscription_template_sets WHERE template_key=?'));
            $statement->execute([$templateKey]);
            $set = $statement->fetch(PDO::FETCH_ASSOC);
            if (!$set) {
                throw new RuntimeException('Набор шаблонов не найден.');
            }
            $exists = $pdo->prepare('SELECT id FROM subscription_template_versions WHERE template_key=? AND version=?');
            $exists->execute([$templateKey, $version]);
            if (!$exists->fetchColumn()) {
                throw new RuntimeException('Версия шаблона не найдена.');
            }
            if ((int) ($set['active_version'] ?? 0) === $version) {
                return ['changed' => false, 'template_key' => $templateKey, 'format' => (string) $set['format'], 'version' => $version, 'active_version' => $version];
            }
            $updated = $pdo->prepare('UPDATE subscription_template_sets SET active_version=?,revision=revision+1,updated_at=? WHERE template_key=? AND revision=?');
            $updated->execute([$version, Database::now(), $templateKey, (int) $set['revision']]);
            if ($updated->rowCount() !== 1) {
                throw new RuntimeException('Шаблон изменён параллельно. Повторите rollback.');
            }
            self::audit($pdo, $adminId, 'subscription_template.rollback', 'subscription_template', $templateKey, [
                'format' => (string) $set['format'],
                'from_version' => $set['active_version'] !== null ? (int) $set['active_version'] : null,
                'to_version' => $version,
            ], $ipAddress);
            return ['changed' => true, 'template_key' => $templateKey, 'format' => (string) $set['format'], 'version' => $version, 'active_version' => $version];
        });
    }

    public function preview(string $format, string $configJson): GeneratedSubscription
    {
        $config = $this->validator->decode($format, $configJson);
        $uuid = '00000000-0000-4000-8000-000000000018';
        $vmess = base64_encode(json_encode([
            'v' => '2', 'ps' => 'Preview VMess', 'add' => 'vmess.example.test', 'port' => '8443',
            'id' => $uuid, 'aid' => '0', 'scy' => 'auto', 'net' => 'ws', 'host' => 'cdn.example.test',
            'path' => '/preview', 'tls' => 'tls', 'sni' => 'vmess.example.test',
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $links = [
            'vless://' . $uuid . '@vless.example.test:443?encryption=none&security=reality&sni=www.example.test&fp=chrome&pbk=preview-public-key&sid=0123456789abcdef&type=tcp#Preview%20VLESS',
            'trojan://preview-password@trojan.example.test:443?security=tls&sni=trojan.example.test&type=grpc&serviceName=preview#Preview%20Trojan',
            'vmess://' . $vmess,
        ];
        $model = (new SubscriptionNormalizer())->normalize([
            'id' => 0,
            'plan_name' => 'Template preview',
            'expires_at' => '2030-01-01 00:00:00',
            'traffic_gb' => 100,
        ], $links);
        return $this->renderer->render($model, $format, $config);
    }

    public static function defaultJson(string $format): string
    {
        return json_encode(TemplateValidator::defaults($format), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private static function key(string $value, string $label): string
    {
        $value = strtolower(trim($value));
        if (preg_match('/^[a-z0-9][a-z0-9_-]{1,63}$/', $value) !== 1) {
            throw new RuntimeException($label . ' должен содержать 2–64 латинских символа, цифры, _ или -.');
        }
        return $value;
    }

    private static function name(string $name): string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 120 || preg_match('/[\x00-\x1F\x7F]/u', $name) === 1) {
            throw new RuntimeException('Название шаблона должно содержать 1–120 безопасных символов.');
        }
        return $name;
    }

    private static function isUniqueConflict(PDOException $exception): bool
    {
        return in_array((string) $exception->getCode(), ['19', '23000'], true)
            || str_contains(strtolower($exception->getMessage()), 'unique');
    }

    /** @param array<string,mixed> $context */
    private static function audit(PDO $pdo, int $adminId, string $action, string $entityType, string $entityId, array $context, string $ipAddress): void
    {
        $pdo->prepare('INSERT INTO audit_log (admin_id,action,entity_type,entity_id,context,ip_address,result,correlation_id) VALUES (?,?,?,?,?,?,"success",?)')
            ->execute([
                $adminId,
                $action,
                $entityType,
                $entityId,
                json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                mb_substr($ipAddress, 0, 64),
                CorrelationContext::ensure(),
            ]);
    }
}

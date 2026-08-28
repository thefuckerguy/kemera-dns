<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Vpn\Subscription;

use JsonException;
use PDO;
use RuntimeException;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Id;
use Vpn\Cabinet\Operations\CorrelationContext;

final class SubscriptionResponseRuleService
{
    public const FORMATS = ['legacy', 'mihomo', 'singbox', 'xray'];
    public const STATES = ['active', 'inactive', 'expired', 'deleted'];
    public const CLIENT_FAMILIES = ['mihomo', 'singbox', 'xray', 'v2rayng', 'karing', 'hiddify', 'incy', 'nekobox', 'streisand', 'other'];
    public const OS_FAMILIES = ['android', 'ios', 'windows', 'macos', 'linux', 'other'];
    public const USER_AGENT_TOKENS = ['clash', 'mihomo', 'sing-box', 'singbox', 'xray', 'v2ray', 'v2rayng', 'karing', 'hiddify', 'incy', 'nekobox', 'streisand'];
    public const RESPONSE_HEADERS = ['Profile-Update-Interval', 'X-Subscription-Format'];
    public const REDIRECT_DESTINATIONS = ['website', 'support', 'cabinet', 'subscription_view'];

    public function __construct(private readonly SubscriptionTemplateService $templates = new SubscriptionTemplateService())
    {
    }

    /** @return list<array<string,mixed>> */
    public function all(): array
    {
        $rows = Database::connection()->query(
            'SELECT * FROM subscription_response_rules ORDER BY priority,id'
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['match'] = $this->decodeObject((string) $row['match_json'], 'Условие');
            $row['action'] = $this->decodeObject((string) $row['action_json'], 'Действие');
        }
        unset($row);
        return $rows;
    }

    public function resolve(?string $explicitFormat, string $userAgent, string $subscriptionState): SubscriptionResponseDecision
    {
        $explicitFormat = $explicitFormat === null || trim($explicitFormat) === '' ? 'none' : strtolower(trim($explicitFormat));
        if (!in_array($explicitFormat, array_merge(self::FORMATS, ['none']), true)) {
            throw new InvalidSubscriptionFormat('Неизвестный формат подписки.');
        }
        if (!in_array($subscriptionState, self::STATES, true)) {
            throw new RuntimeException('Неизвестное состояние подписки.');
        }
        $context = [
            'user_agent' => mb_strtolower(mb_substr($userAgent, 0, 500)),
            'client_family' => self::clientFamily($userAgent),
            'os_family' => self::osFamily($userAgent),
            'explicit_format' => $explicitFormat,
            'subscription_state' => $subscriptionState,
        ];
        $statement = Database::connection()->query(
            'SELECT * FROM subscription_response_rules WHERE is_active=1 ORDER BY priority,id'
        );
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $match = $this->validateMatch($this->decodeObject((string) $row['match_json'], 'Условие'));
            if (!$this->matches($match, $context)) {
                continue;
            }
            $action = $this->validateAction($this->decodeObject((string) $row['action_json'], 'Действие'), false);
            $format = (string) ($action['generator'] ?? 'legacy');
            $templateKey = isset($action['template_key']) ? (string) $action['template_key'] : null;
            $template = null;
            $templateVersion = null;
            if ($format !== 'legacy') {
                if ($subscriptionState !== 'active') {
                    throw new RuntimeException('Генератор response rule разрешён только для активной подписки.');
                }
                $active = $this->templates->active((string) $templateKey, $format);
                $template = (array) $active['config'];
                $templateVersion = (int) $active['version'];
            }
            return new SubscriptionResponseDecision(
                format: $format,
                templateKey: $templateKey,
                templateVersion: $templateVersion,
                template: $template,
                headers: (array) ($action['headers'] ?? []),
                status: (int) ($action['status'] ?? 200),
                redirectDestination: isset($action['redirect_destination']) ? (string) $action['redirect_destination'] : null,
                ruleId: (string) $row['id'],
                ruleKey: (string) $row['rule_key'],
            );
        }
        return new SubscriptionResponseDecision(status: $subscriptionState === 'active' ? 200 : 410);
    }

    /** @return array{changed:bool,id:string,rule_key:string,revision:int} */
    public function save(
        ?string $id,
        string $ruleKey,
        string $name,
        int $priority,
        bool $isActive,
        string $matchJson,
        string $actionJson,
        ?int $expectedRevision,
        int $adminId,
        string $ipAddress,
    ): array {
        $id = $id !== null && trim($id) !== '' ? trim($id) : null;
        if ($id !== null && preg_match('/^[a-f0-9-]{36}$/i', $id) !== 1) {
            throw new RuntimeException('Некорректный ID правила.');
        }
        $ruleKey = self::key($ruleKey);
        $name = self::name($name);
        $priority = max(-10000, min(10000, $priority));
        $match = $this->validateMatch($this->decodeObject($matchJson, 'Условие'));
        $action = $this->validateAction($this->decodeObject($actionJson, 'Действие'), true);
        if (($action['generator'] ?? 'legacy') !== 'legacy'
            && (($match['subscription_state'] ?? []) !== ['active'])) {
            throw new RuntimeException('Rule с генератором должен явно совпадать только с subscription_state=active.');
        }
        $canonicalMatch = self::canonicalJson($match);
        $canonicalAction = self::canonicalJson($action);
        $now = Database::now();

        return Database::transaction(function (PDO $pdo) use ($id, $ruleKey, $name, $priority, $isActive, $canonicalMatch, $canonicalAction, $expectedRevision, $adminId, $ipAddress, $now): array {
            $statement = $pdo->prepare(Database::forUpdate('SELECT * FROM subscription_response_rules WHERE ' . ($id !== null ? 'id=?' : 'rule_key=?')));
            $statement->execute([$id ?? $ruleKey]);
            $existing = $statement->fetch(PDO::FETCH_ASSOC);
            if (!$existing) {
                if ($id !== null) {
                    throw new RuntimeException('Правило ответа не найдено.');
                }
                $id = Id::uuid();
                $pdo->prepare(
                    'INSERT INTO subscription_response_rules
                     (id,rule_key,name,priority,is_active,match_json,action_json,revision,created_by_admin_id,updated_by_admin_id,created_at,updated_at)
                     VALUES (?,?,?,?,?,?,?,1,?,?,?,?)'
                )->execute([$id, $ruleKey, $name, $priority, $isActive ? 1 : 0, $canonicalMatch, $canonicalAction, $adminId, $adminId, $now, $now]);
                self::audit($pdo, $adminId, 'subscription_response_rule.create', $id, [
                    'rule_key' => $ruleKey,
                    'priority' => $priority,
                    'active' => $isActive,
                    'match_sha256' => hash('sha256', $canonicalMatch),
                    'action_sha256' => hash('sha256', $canonicalAction),
                ], $ipAddress);
                return ['changed' => true, 'id' => $id, 'rule_key' => $ruleKey, 'revision' => 1];
            }
            $same = (string) $existing['rule_key'] === $ruleKey
                && (string) $existing['name'] === $name
                && (int) $existing['priority'] === $priority
                && (int) $existing['is_active'] === ($isActive ? 1 : 0)
                && (string) $existing['match_json'] === $canonicalMatch
                && (string) $existing['action_json'] === $canonicalAction;
            if ($same) {
                return ['changed' => false, 'id' => (string) $existing['id'], 'rule_key' => $ruleKey, 'revision' => (int) $existing['revision']];
            }
            if ($expectedRevision === null || $expectedRevision !== (int) $existing['revision']) {
                throw new RuntimeException('Правило уже изменено другим запросом. Обновите страницу.');
            }
            $updated = $pdo->prepare(
                'UPDATE subscription_response_rules
                 SET rule_key=?,name=?,priority=?,is_active=?,match_json=?,action_json=?,revision=revision+1,updated_by_admin_id=?,updated_at=?
                 WHERE id=? AND revision=?'
            );
            $updated->execute([
                $ruleKey, $name, $priority, $isActive ? 1 : 0, $canonicalMatch, $canonicalAction,
                $adminId, $now, (string) $existing['id'], (int) $existing['revision'],
            ]);
            if ($updated->rowCount() !== 1) {
                throw new RuntimeException('Правило изменено параллельно. Повторите запрос.');
            }
            $revision = (int) $existing['revision'] + 1;
            self::audit($pdo, $adminId, 'subscription_response_rule.update', (string) $existing['id'], [
                'rule_key' => $ruleKey,
                'revision' => $revision,
                'priority' => $priority,
                'active' => $isActive,
                'match_sha256' => hash('sha256', $canonicalMatch),
                'action_sha256' => hash('sha256', $canonicalAction),
            ], $ipAddress);
            return ['changed' => true, 'id' => (string) $existing['id'], 'rule_key' => $ruleKey, 'revision' => $revision];
        });
    }

    /** @param array<string,mixed> $match @return array<string,list<string>> */
    public function validateMatch(array $match): array
    {
        $allowed = ['user_agent', 'client_family', 'os_family', 'explicit_format', 'subscription_state'];
        $unknown = array_diff(array_keys($match), $allowed);
        if ($unknown !== []) {
            throw new RuntimeException('Неизвестные условия response rule: ' . implode(', ', $unknown));
        }
        if ($match === []) {
            throw new RuntimeException('Response rule должен содержать хотя бы одно условие.');
        }
        $valueAllowlists = [
            'user_agent' => self::USER_AGENT_TOKENS,
            'client_family' => self::CLIENT_FAMILIES,
            'os_family' => self::OS_FAMILIES,
            'explicit_format' => array_merge(self::FORMATS, ['none']),
            'subscription_state' => self::STATES,
        ];
        $validated = [];
        foreach ($match as $field => $values) {
            if (!is_array($values) || !array_is_list($values) || $values === [] || count($values) > 10) {
                throw new RuntimeException('Условие ' . $field . ' должно быть непустым списком до 10 значений.');
            }
            $normalized = array_values(array_unique(array_map(static fn (mixed $value): string => strtolower(trim((string) $value)), $values)));
            foreach ($normalized as $value) {
                if (!in_array($value, $valueAllowlists[$field], true)) {
                    throw new RuntimeException('Недопустимое значение условия ' . $field . ': ' . $value);
                }
            }
            $validated[$field] = $normalized;
        }
        ksort($validated);
        return $validated;
    }

    /** @param array<string,mixed> $action @return array<string,mixed> */
    public function validateAction(array $action, bool $verifyTemplate): array
    {
        $allowed = ['generator', 'template_key', 'headers', 'status', 'redirect_destination'];
        $unknown = array_diff(array_keys($action), $allowed);
        if ($unknown !== []) {
            throw new RuntimeException('Неизвестные действия response rule: ' . implode(', ', $unknown));
        }
        if ($action === []) {
            throw new RuntimeException('Response rule должен содержать хотя бы одно действие.');
        }
        $validated = [];
        if (array_key_exists('generator', $action)) {
            $generator = strtolower(trim((string) $action['generator']));
            if (!in_array($generator, self::FORMATS, true)) {
                throw new RuntimeException('Недопустимый generator response rule.');
            }
            $validated['generator'] = $generator;
            if ($generator !== 'legacy') {
                $templateKey = self::templateKey((string) ($action['template_key'] ?? ''));
                if ($verifyTemplate) {
                    $this->templates->active($templateKey, $generator);
                }
                $validated['template_key'] = $templateKey;
            } elseif (isset($action['template_key']) && trim((string) $action['template_key']) !== '') {
                throw new RuntimeException('Legacy generator не использует template_key.');
            }
        } elseif (isset($action['template_key'])) {
            throw new RuntimeException('template_key требует явный generator.');
        }
        if (array_key_exists('headers', $action)) {
            if (!is_array($action['headers']) || array_is_list($action['headers']) || count($action['headers']) > count(self::RESPONSE_HEADERS)) {
                throw new RuntimeException('headers должен быть JSON-объектом разрешённых заголовков.');
            }
            $headers = [];
            foreach ($action['headers'] as $name => $value) {
                $name = (string) $name;
                $value = trim((string) $value);
                if (!in_array($name, self::RESPONSE_HEADERS, true)) {
                    throw new RuntimeException('Заголовок response rule не разрешён: ' . $name);
                }
                if ($value === '' || strlen($value) > 190 || preg_match('/[\r\n\x00-\x1F\x7F]/', $value) === 1) {
                    throw new RuntimeException('Недопустимое значение заголовка: ' . $name);
                }
                if ($name === 'Profile-Update-Interval'
                    && (preg_match('/^[1-9][0-9]{0,2}$/', $value) !== 1 || (int) $value > 168)) {
                    throw new RuntimeException('Profile-Update-Interval должен быть целым числом часов от 1 до 168.');
                }
                if ($name === 'X-Subscription-Format'
                    && !in_array(strtolower($value), array_merge(self::FORMATS, ['notice']), true)) {
                    throw new RuntimeException('X-Subscription-Format содержит недопустимый формат.');
                }
                $headers[$name] = $value;
            }
            ksort($headers);
            $validated['headers'] = $headers;
        }
        if (isset($validated['generator'], $validated['headers']['X-Subscription-Format'])
            && strtolower((string) $validated['headers']['X-Subscription-Format']) !== $validated['generator']) {
            throw new RuntimeException('X-Subscription-Format должен совпадать с generator.');
        }
        if (array_key_exists('status', $action)) {
            if (!is_int($action['status']) || !in_array($action['status'], [200, 204, 302, 307, 410, 429, 503], true)) {
                throw new RuntimeException('HTTP status response rule не разрешён.');
            }
            $validated['status'] = $action['status'];
        }
        if (array_key_exists('redirect_destination', $action)) {
            $destination = strtolower(trim((string) $action['redirect_destination']));
            if (!in_array($destination, self::REDIRECT_DESTINATIONS, true)) {
                throw new RuntimeException('Redirect destination не разрешён.');
            }
            $status = (int) ($validated['status'] ?? 0);
            if (!in_array($status, [302, 307], true)) {
                throw new RuntimeException('Redirect response rule требует status 302 или 307.');
            }
            if (isset($validated['generator'])) {
                throw new RuntimeException('Redirect response rule не может одновременно запускать generator.');
            }
            $validated['redirect_destination'] = $destination;
        } elseif (isset($validated['status']) && in_array($validated['status'], [302, 307], true)) {
            throw new RuntimeException('Status 302/307 требует allowlisted redirect_destination.');
        }
        ksort($validated);
        return $validated;
    }

    /** @param array<string,list<string>> $match @param array<string,string> $context */
    private function matches(array $match, array $context): bool
    {
        foreach ($match as $field => $allowed) {
            if ($field === 'user_agent') {
                $matched = false;
                foreach ($allowed as $token) {
                    if (str_contains($context['user_agent'], $token)) {
                        $matched = true;
                        break;
                    }
                }
                if (!$matched) {
                    return false;
                }
                continue;
            }
            if (!in_array($context[$field], $allowed, true)) {
                return false;
            }
        }
        return true;
    }

    public static function clientFamily(string $userAgent): string
    {
        $userAgent = mb_strtolower($userAgent);
        return match (true) {
            str_contains($userAgent, 'mihomo'), str_contains($userAgent, 'clash') => 'mihomo',
            str_contains($userAgent, 'sing-box'), str_contains($userAgent, 'singbox') => 'singbox',
            str_contains($userAgent, 'v2rayng') => 'v2rayng',
            str_contains($userAgent, 'xray') => 'xray',
            str_contains($userAgent, 'karing') => 'karing',
            str_contains($userAgent, 'hiddify') => 'hiddify',
            str_contains($userAgent, 'incy') => 'incy',
            str_contains($userAgent, 'nekobox') => 'nekobox',
            str_contains($userAgent, 'streisand') => 'streisand',
            default => 'other',
        };
    }

    public static function osFamily(string $userAgent): string
    {
        $userAgent = mb_strtolower($userAgent);
        return match (true) {
            str_contains($userAgent, 'android') => 'android',
            str_contains($userAgent, 'iphone'), str_contains($userAgent, 'ipad'), str_contains($userAgent, 'ios') => 'ios',
            str_contains($userAgent, 'windows') => 'windows',
            str_contains($userAgent, 'macintosh'), str_contains($userAgent, 'macos') => 'macos',
            str_contains($userAgent, 'linux') => 'linux',
            default => 'other',
        };
    }

    /** @return array<string,mixed> */
    private function decodeObject(string $json, string $label): array
    {
        if (strlen($json) > 16384) {
            throw new RuntimeException($label . ' response rule не должно превышать 16 КБ.');
        }
        try {
            $decoded = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException($label . ' response rule должно быть корректным JSON.', 0, $exception);
        }
        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new RuntimeException($label . ' response rule должно быть JSON-объектом.');
        }
        return $decoded;
    }

    /** @param array<string,mixed> $value */
    private static function canonicalJson(array $value): string
    {
        ksort($value);
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private static function key(string $value): string
    {
        $value = strtolower(trim($value));
        if (preg_match('/^[a-z0-9][a-z0-9_-]{1,63}$/', $value) !== 1) {
            throw new RuntimeException('Код правила должен содержать 2–64 латинских символа, цифры, _ или -.');
        }
        return $value;
    }

    private static function templateKey(string $value): string
    {
        $value = strtolower(trim($value));
        if (preg_match('/^[a-z0-9][a-z0-9_-]{1,63}$/', $value) !== 1) {
            throw new RuntimeException('Некорректный template_key response rule.');
        }
        return $value;
    }

    private static function name(string $value): string
    {
        $value = trim($value);
        if ($value === '' || mb_strlen($value) > 120 || preg_match('/[\x00-\x1F\x7F]/u', $value) === 1) {
            throw new RuntimeException('Название правила должно содержать 1–120 безопасных символов.');
        }
        return $value;
    }

    /** @param array<string,mixed> $context */
    private static function audit(PDO $pdo, int $adminId, string $action, string $entityId, array $context, string $ipAddress): void
    {
        $pdo->prepare('INSERT INTO audit_log (admin_id,action,entity_type,entity_id,context,ip_address,result,correlation_id) VALUES (?,?,?,?,?,?,"success",?)')
            ->execute([
                $adminId,
                $action,
                'subscription_response_rule',
                $entityId,
                json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                mb_substr($ipAddress, 0, 64),
                CorrelationContext::ensure(),
            ]);
    }
}

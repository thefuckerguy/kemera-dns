<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Vpn\Subscription;

use JsonException;
use RuntimeException;

final class TemplateValidator
{
    public const FORMATS = ['mihomo', 'singbox', 'xray'];

    /** @return array<string,mixed> */
    public function decode(string $format, string $json): array
    {
        if (strlen($json) > 16384) {
            throw new RuntimeException('Шаблон не должен превышать 16 КБ.');
        }
        try {
            $decoded = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Шаблон должен быть корректным JSON: ' . $exception->getMessage(), 0, $exception);
        }
        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new RuntimeException('Корень шаблона должен быть JSON-объектом.');
        }
        return $this->validate($format, $decoded);
    }

    /** @param array<string,mixed> $config @return array<string,mixed> */
    public function validate(string $format, array $config): array
    {
        if (!in_array($format, self::FORMATS, true)) {
            throw new RuntimeException('Неизвестный формат шаблона.');
        }
        self::rejectExecutable($config);
        $defaults = self::defaults($format);
        $unknown = array_diff(array_keys($config), array_keys($defaults));
        if ($unknown !== []) {
            throw new RuntimeException('Неизвестные поля шаблона: ' . implode(', ', $unknown));
        }
        $config = array_replace($defaults, $config);

        return match ($format) {
            'mihomo' => $this->mihomo($config),
            'singbox' => $this->singbox($config),
            'xray' => $this->xray($config),
        };
    }

    /** @return array<string,mixed> */
    public static function defaults(string $format): array
    {
        return match ($format) {
            'mihomo' => [
                'mixed_port' => 7890,
                'allow_lan' => false,
                'mode' => 'rule',
                'log_level' => 'info',
                'proxy_group' => 'PROXY',
            ],
            'singbox' => [
                'listen' => '127.0.0.1',
                'listen_port' => 2080,
                'log_level' => 'warn',
                'selector_tag' => 'proxy',
                'route_final' => 'proxy',
            ],
            'xray' => [
                'socks_listen' => '127.0.0.1',
                'socks_port' => 10808,
                'loglevel' => 'warning',
                'routing_domain_strategy' => 'AsIs',
            ],
            default => throw new RuntimeException('Неизвестный формат шаблона.'),
        };
    }

    /** @param array<string,mixed> $config */
    public static function canonicalJson(array $config): string
    {
        ksort($config);
        return json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** @param array<string,mixed> $config @return array<string,mixed> */
    private function mihomo(array $config): array
    {
        $config['mixed_port'] = self::port($config['mixed_port'], 'mixed_port');
        if (!is_bool($config['allow_lan'])) {
            throw new RuntimeException('allow_lan должен быть boolean.');
        }
        $config['mode'] = self::choice($config['mode'], ['rule', 'global', 'direct'], 'mode');
        $config['log_level'] = self::choice($config['log_level'], ['silent', 'error', 'warning', 'info', 'debug'], 'log_level');
        $config['proxy_group'] = self::label($config['proxy_group'], 'proxy_group');
        return $config;
    }

    /** @param array<string,mixed> $config @return array<string,mixed> */
    private function singbox(array $config): array
    {
        $config['listen'] = self::loopback($config['listen'], 'listen');
        $config['listen_port'] = self::port($config['listen_port'], 'listen_port');
        $config['log_level'] = self::choice($config['log_level'], ['trace', 'debug', 'info', 'warn', 'error', 'fatal', 'panic'], 'log_level');
        $config['selector_tag'] = self::label($config['selector_tag'], 'selector_tag');
        $config['route_final'] = self::label($config['route_final'], 'route_final');
        if ($config['route_final'] !== $config['selector_tag']) {
            throw new RuntimeException('route_final v1 должен совпадать с selector_tag.');
        }
        return $config;
    }

    /** @param array<string,mixed> $config @return array<string,mixed> */
    private function xray(array $config): array
    {
        $config['socks_listen'] = self::loopback($config['socks_listen'], 'socks_listen');
        $config['socks_port'] = self::port($config['socks_port'], 'socks_port');
        $config['loglevel'] = self::choice($config['loglevel'], ['debug', 'info', 'warning', 'error', 'none'], 'loglevel');
        $config['routing_domain_strategy'] = self::choice($config['routing_domain_strategy'], ['AsIs', 'IPIfNonMatch', 'IPOnDemand'], 'routing_domain_strategy');
        return $config;
    }

    private static function rejectExecutable(mixed $value): void
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                self::rejectExecutable($item);
            }
            return;
        }
        if (!is_string($value)) {
            return;
        }
        $lower = strtolower($value);
        foreach (['<?', '<script', '</script', 'javascript:', '${', '{{', '<%'] as $marker) {
            if (str_contains($lower, $marker)) {
                throw new RuntimeException('Исполняемые конструкции и выражения в шаблонах запрещены.');
            }
        }
    }

    private static function port(mixed $value, string $field): int
    {
        if (!is_int($value) || $value < 1 || $value > 65535) {
            throw new RuntimeException($field . ' должен быть целым портом от 1 до 65535.');
        }
        return $value;
    }

    private static function choice(mixed $value, array $allowed, string $field): string
    {
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            throw new RuntimeException('Недопустимое значение ' . $field . '.');
        }
        return $value;
    }

    private static function label(mixed $value, string $field): string
    {
        $value = is_string($value) ? trim($value) : '';
        if ($value === '' || mb_strlen($value) > 40 || preg_match('/[\x00-\x1F\x7F,]/u', $value) === 1) {
            throw new RuntimeException($field . ' должен быть коротким безопасным названием без запятых.');
        }
        return $value;
    }

    private static function loopback(mixed $value, string $field): string
    {
        if (!is_string($value) || !in_array($value, ['127.0.0.1', '::1'], true)) {
            throw new RuntimeException($field . ' v1 разрешает только loopback-адрес.');
        }
        return $value;
    }
}

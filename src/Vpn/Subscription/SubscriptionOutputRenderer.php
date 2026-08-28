<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Vpn\Subscription;

use RuntimeException;

final class SubscriptionOutputRenderer
{
    /** @var array<string,SubscriptionGenerator> */
    private array $generators;

    public function __construct(
        private readonly TemplateValidator $validator = new TemplateValidator(),
        ?array $generators = null,
    ) {
        $this->generators = $generators ?? [
            'mihomo' => new MihomoGenerator(),
            'singbox' => new SingBoxGenerator(),
            'xray' => new XrayGenerator(),
        ];
    }

    /** @param array<string,mixed> $template */
    public function render(
        NormalizedSubscription $subscription,
        string $format,
        array $template,
        ?string $templateKey = null,
        ?int $templateVersion = null,
    ): GeneratedSubscription {
        if (!isset($this->generators[$format])) {
            throw new RuntimeException('Неизвестный генератор подписки.');
        }
        $template = $this->validator->validate($format, $template);
        return new GeneratedSubscription(
            $format,
            $this->generators[$format]->generate($subscription, $template),
            self::contentType($format),
            self::filename($format),
            $templateKey,
            $templateVersion,
        );
    }

    public static function contentType(string $format): string
    {
        return match ($format) {
            'legacy' => 'text/plain; charset=utf-8',
            'mihomo' => 'text/yaml; charset=utf-8',
            'singbox', 'xray' => 'application/json; charset=utf-8',
            default => throw new RuntimeException('Неизвестный формат подписки.'),
        };
    }

    public static function filename(string $format): string
    {
        return match ($format) {
            'legacy' => 'dns-subscription.txt',
            'mihomo' => 'dns-mihomo.yaml',
            'singbox' => 'dns-sing-box.json',
            'xray' => 'dns-xray.json',
            default => throw new RuntimeException('Неизвестный формат подписки.'),
        };
    }
}

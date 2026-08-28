<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Core;

final class AdminRoutePolicy
{
    public const SECTION_LABELS = [
        'dashboard' => 'Обзор',
        'users' => 'Клиенты',
        'payments' => 'Платежи',
        'finance' => 'Финансы и выгрузки',
        'vpn' => 'DNS и узлы',
        'support' => 'Поддержка',
        'content' => 'Контент и меню бота',
        'marketing' => 'Маркетинг',
        'system' => 'Настройки и обновления',
        'staff' => 'Сотрудники',
        'audit' => 'Журнал безопасности',
        'audit_export' => 'Экспорт журнала безопасности',
    ];

    private const ROUTE_SECTIONS = [
        '/admin/users' => 'users',
        '/admin/orders' => 'payments',
        '/admin/finance' => 'finance',
        '/admin/product-funnel' => 'dashboard',
        '/admin/jobs' => 'payments',
        '/admin/plans' => 'vpn',
        '/admin/servers' => 'vpn',
        '/admin/nodes' => 'vpn',
        '/admin/subscription-notices' => 'vpn',
        '/admin/subscription-formats' => 'vpn',
        '/admin/subscriptions' => 'vpn',
        '/admin/tickets' => 'support',
        '/admin/templates' => 'support',
        '/admin/support-faq' => 'support',
        '/admin/instructions' => 'content',
        '/admin/broadcasts' => 'content',
        '/admin/bot-menu' => 'content',
        '/admin/bot-settings' => 'content',
        '/admin/promotions' => 'marketing',
        '/admin/referral-withdrawals' => 'marketing',
        '/admin/promo-codes' => 'marketing',
        '/admin/catalog' => 'marketing',
        '/admin/staff' => 'staff',
        '/admin/audit' => 'audit',
    ];

    public static function isAdminPath(string $path): bool
    {
        return $path === '/admin' || str_starts_with($path, '/admin/');
    }

    public static function isPublicPath(string $path): bool
    {
        return in_array($path, ['/admin/login', '/admin/login/2fa', '/admin/logout'], true);
    }

    public static function isKnownSection(string $section): bool
    {
        return array_key_exists($section, self::SECTION_LABELS);
    }

    public static function sectionFor(string $path): ?string
    {
        if (!self::isAdminPath($path)) {
            return null;
        }
        if ($path === '/admin') {
            return 'dashboard';
        }
        foreach (self::ROUTE_SECTIONS as $prefix => $section) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                return $section;
            }
        }

        return 'system';
    }
}

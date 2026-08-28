<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Product;

final class ProductEventTaxonomy
{
    public const VERSION = 'v1';

    public const REGISTERED = 'REGISTERED';
    public const EMAIL_VERIFIED = 'EMAIL_VERIFIED';
    public const CHECKOUT_STARTED = 'CHECKOUT_STARTED';
    public const PAYMENT_CREATED = 'PAYMENT_CREATED';
    public const PAID = 'PAID';
    public const PROVISIONING_STARTED = 'PROVISIONING_STARTED';
    public const PROVISIONED = 'PROVISIONED';
    public const SUBSCRIPTION_PAGE_OPENED = 'SUBSCRIPTION_PAGE_OPENED';
    public const CONFIG_IMPORTED = 'CONFIG_IMPORTED';
    public const FIRST_CONNECTION = 'FIRST_CONNECTION';

    public const ONBOARDING_STARTED = 'ONBOARDING_STARTED';
    public const ONBOARDING_CLIENT_SELECTED = 'ONBOARDING_CLIENT_SELECTED';
    public const ONBOARDING_INSTRUCTION_OPENED = 'ONBOARDING_INSTRUCTION_OPENED';

    /** @var list<string> */
    public const MINIMUM = [
        self::REGISTERED,
        self::EMAIL_VERIFIED,
        self::CHECKOUT_STARTED,
        self::PAYMENT_CREATED,
        self::PAID,
        self::PROVISIONING_STARTED,
        self::PROVISIONED,
        self::SUBSCRIPTION_PAGE_OPENED,
        self::CONFIG_IMPORTED,
        self::FIRST_CONNECTION,
    ];

    /** @var list<string> */
    public const ALL = [
        ...self::MINIMUM,
        self::ONBOARDING_STARTED,
        self::ONBOARDING_CLIENT_SELECTED,
        self::ONBOARDING_INSTRUCTION_OPENED,
    ];

    /** @var array<string,string> */
    public const ADMIN_FUNNEL = [
        self::REGISTERED => 'Регистрация',
        self::CHECKOUT_STARTED => 'Checkout',
        self::PAID => 'Оплата',
        self::PROVISIONED => 'Выдача',
        self::FIRST_CONNECTION => 'Первое подключение',
    ];

    public static function isKnown(string $event): bool
    {
        return in_array($event, self::ALL, true);
    }
}

<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Core;

use PDO;
use RuntimeException;

final class SettingsService
{
    /** @var array<string,bool> */
    public const FIELDS = [
        'app.name' => false,
        'subscriptions.announcement' => false,
        'subscriptions.website_url' => false,
        'subscriptions.support_url' => false,
        'subscriptions.notice_expired' => false,
        'subscriptions.notice_deleted' => false,
        'subscriptions.notice_device_limit' => false,
        'subscriptions.notice_hwid_missing' => false,
        'subscriptions.expired_cleanup_enabled' => false,
        'subscriptions.reminders_enabled' => false,
        'subscriptions.reminder_send_hour' => false,
        'subscriptions.reminder_7_text' => false,
        'subscriptions.reminder_3_text' => false,
        'subscriptions.reminder_1_text' => false,
        'subscriptions.reminder_0_text' => false,
        'about.enabled' => false,
        'about.title' => false,
        'about.text' => false,
        'about.privacy_url' => false,
        'about.terms_url' => false,
        'pricing.sber_usdt_enabled' => false,
        'pricing.sber_remote_refresh_enabled' => false,
        'pricing.sber_usd_sell_rate' => false,
        'pricing.sber_rate_updated_at' => false,
        'pricing.sber_rate_error' => false,
        'pricing.sber_rate_source' => false,
        'telegram.token' => true,
        'telegram.username' => false,
        'telegram.webhook_secret' => true,
        'telegram.support_forum_id' => false,
        'telegram.detected_support_forum_id' => false,
        'telegram.detected_support_forum_title' => false,
        'telegram.detected_support_forum_status' => false,
        'telegram.detected_support_forum_at' => false,
        'telegram.gate_captcha_enabled' => false,
        'telegram.gate_subscription_enabled' => false,
        'telegram.gate_channels' => false,
        'referrals.default_percent' => false,
        'referrals.enabled' => false,
        'referrals.minimum_order_rub' => false,
        'referrals.description' => false,
        'referrals.balance_payments_enabled' => false,
        'referrals.withdrawals_enabled' => false,
        'referrals.minimum_withdrawal_rub' => false,
        'cryptopay.token' => true,
        'yookassa.shop_id' => false,
        'yookassa.secret_key' => true,
        'yookassa.vat_code' => false,
        'yookassa.tax_system_code' => false,
        'yookassa.receipt_description' => false,
        'yookassa.receipt_enabled' => false,
        'mail.from_email' => false,
        'mail.from_name' => false,
        'mail.smtp_host' => false,
        'mail.smtp_port' => false,
        'mail.smtp_encryption' => false,
        'mail.smtp_username' => false,
        'mail.smtp_password' => true,
        'backups.auto_enabled' => false,
        'backups.interval_hours' => false,
        'backups.telegram_chat_id' => false,
        'backups.encryption_password' => true,
        'backups.retention_days' => false,
        'backups.last_run_at' => false,
        'backups.last_sent_at' => false,
        'backups.last_error' => false,
    ];

    public function loadIntoConfig(): void
    {
        foreach ($this->all() as $key => $value) {
            if (in_array($key, ['yookassa.vat_code', 'yookassa.tax_system_code', 'mail.smtp_port', 'backups.interval_hours', 'backups.retention_days', 'subscriptions.reminder_send_hour'], true)) {
                $value = (int) $value;
            } elseif ($key === 'pricing.sber_usd_sell_rate') {
                $value = (float) $value;
            } elseif (in_array($key, ['yookassa.receipt_enabled', 'referrals.enabled', 'referrals.balance_payments_enabled', 'referrals.withdrawals_enabled', 'subscriptions.expired_cleanup_enabled', 'subscriptions.reminders_enabled', 'pricing.sber_usdt_enabled', 'pricing.sber_remote_refresh_enabled', 'about.enabled', 'backups.auto_enabled', 'telegram.gate_captcha_enabled', 'telegram.gate_subscription_enabled'], true)) {
                $value = $value === '1';
            }
            Config::set($key, $value);
        }
    }

    /** @return array<string,string> */
    public function all(): array
    {
        $rows = Database::connection()->query('SELECT setting_key,value_encrypted FROM system_settings')->fetchAll(PDO::FETCH_ASSOC);
        $settings = [];
        foreach ($rows as $row) {
            $key = (string) $row['setting_key'];
            if (!array_key_exists($key, self::FIELDS)) {
                continue;
            }
            $settings[$key] = Crypto::decrypt((string) $row['value_encrypted']) ?? '';
        }
        return $settings;
    }

    /** @param array<string,string|int|bool> $values */
    public function saveMany(array $values): void
    {
        Database::transaction(static function (PDO $pdo) use ($values): void {
            foreach ($values as $key => $value) {
                if (!array_key_exists($key, self::FIELDS)) {
                    throw new RuntimeException('Неизвестная настройка: ' . $key);
                }
                $plain = is_bool($value) ? ($value ? '1' : '0') : trim((string) $value);
                $encrypted = Crypto::encrypt($plain);
                if (Database::isSqlite()) {
                    $stmt = $pdo->prepare(
                        'INSERT INTO system_settings (setting_key,value_encrypted,is_secret,updated_at) VALUES (?,?,?,?)
                         ON CONFLICT(setting_key) DO UPDATE SET value_encrypted=excluded.value_encrypted,
                           is_secret=excluded.is_secret,updated_at=excluded.updated_at'
                    );
                } else {
                    $stmt = $pdo->prepare(
                        'INSERT INTO system_settings (setting_key,value_encrypted,is_secret,updated_at) VALUES (?,?,?,?)
                         ON DUPLICATE KEY UPDATE value_encrypted=VALUES(value_encrypted),is_secret=VALUES(is_secret),updated_at=VALUES(updated_at)'
                    );
                }
                $stmt->execute([$key, $encrypted, self::FIELDS[$key] ? 1 : 0, Database::now()]);
            }
        });
    }

    public function configured(string $key): bool
    {
        return trim((string) ($this->all()[$key] ?? Config::get($key, ''))) !== '';
    }
}

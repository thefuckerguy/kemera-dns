<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Telegram;

use PDO;
use RuntimeException;
use Throwable;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Logger;
use Vpn\Cabinet\Domain\BotTextService;

final class BotAccessGate
{
    public const CAPTCHA_CALLBACK_PREFIX = 'gate:captcha:';
    public const SUBSCRIPTION_CALLBACK = 'gate:check';

    private const CAPTCHA_LIFETIME_MINUTES = 10;
    private const CAPTCHA_MAX_ATTEMPTS = 5;
    private const CAPTCHA_LOCK_MINUTES = 5;
    private const MEMBERSHIP_CACHE_SECONDS = 300;
    private const MAX_CHANNELS = 5;

    public function __construct(
        private readonly TelegramApi $telegram,
        private readonly BotTextService $texts,
    ) {
    }

    public function enabled(): bool
    {
        return $this->captchaEnabled() || $this->subscriptionEnabled();
    }

    public function ensure(array $user, ?array $callbackMessage = null, bool $forceSubscriptionCheck = false): bool
    {
        if (!$this->enabled()) {
            return true;
        }

        $record = $this->record((int) $user['id']);
        if ($this->captchaEnabled() && empty($record['captcha_passed_at'])) {
            $this->promptCaptcha($user, $record, $callbackMessage);
            return false;
        }

        if (!$this->subscriptionEnabled()) {
            return true;
        }

        if (!$forceSubscriptionCheck && $this->membershipCacheIsFresh($record)) {
            return true;
        }

        try {
            $channels = self::parseChannels((string) Config::get('telegram.gate_channels', ''));
            if ($channels === []) {
                throw new RuntimeException('Не настроены обязательные Telegram-каналы.');
            }
            $missing = $this->missingChannels((int) $user['telegram_id'], $channels);
        } catch (Throwable $exception) {
            Logger::warning('Telegram access gate membership check failed', [
                'user_id' => $user['id'] ?? null,
                'type' => $exception::class,
            ]);
            $this->show(
                $user,
                $this->texts->render('gate_subscription_error'),
                ['inline_keyboard' => [[['text' => $this->texts->render('button_check_subscription'), 'callback_data' => self::SUBSCRIPTION_CALLBACK]]]],
                $callbackMessage,
            );
            return false;
        }

        if ($missing !== []) {
            $this->markSubscriptionMissing((int) $user['id']);
            $this->promptSubscription($user, $missing, $callbackMessage);
            return false;
        }

        $this->markSubscriptionPassed((int) $user['id']);
        return true;
    }

    /** @return 'passed'|'wrong'|'expired'|'locked' */
    public function answerCaptcha(array $user, string $token, int $choice, ?array $callbackMessage = null): string
    {
        if (!$this->captchaEnabled()) {
            return 'passed';
        }

        $record = $this->record((int) $user['id']);
        if (!empty($record['captcha_passed_at'])) {
            return 'passed';
        }
        if ($this->isLocked($record)) {
            $this->promptCaptcha($user, $record, $callbackMessage);
            return 'locked';
        }

        $storedToken = (string) ($record['captcha_token'] ?? '');
        $expiresAt = strtotime((string) ($record['captcha_expires_at'] ?? '')) ?: 0;
        if ($storedToken === '' || !hash_equals($storedToken, $token) || $expiresAt < time() || $choice < 0 || $choice > 3) {
            $this->clearChallenge((int) $user['id']);
            $record = $this->record((int) $user['id']);
            $this->promptCaptcha($user, $record, $callbackMessage, 'gate_captcha_expired');
            return 'expired';
        }

        $expected = (string) ($record['captcha_answer_hash'] ?? '');
        $provided = $this->captchaChoiceHash((int) $user['id'], $token, $choice);
        if ($expected !== '' && hash_equals($expected, $provided)) {
            $stmt = Database::connection()->prepare(
                'UPDATE bot_access_checks SET captcha_passed_at=?,captcha_token=NULL,captcha_answer_hash=NULL,captcha_question=NULL,
                 captcha_options_json=NULL,captcha_expires_at=NULL,captcha_failed_attempts=0,captcha_locked_until=NULL,updated_at=? WHERE user_id=?'
            );
            $stmt->execute([Database::now(), Database::now(), (int) $user['id']]);
            return 'passed';
        }

        $attempts = (int) ($record['captcha_failed_attempts'] ?? 0) + 1;
        $lockedUntil = $attempts >= self::CAPTCHA_MAX_ATTEMPTS
            ? Database::after('+' . self::CAPTCHA_LOCK_MINUTES . ' minutes')
            : null;
        $stmt = Database::connection()->prepare(
            'UPDATE bot_access_checks SET captcha_failed_attempts=?,captcha_locked_until=?,captcha_token=NULL,captcha_answer_hash=NULL,
             captcha_question=NULL,captcha_options_json=NULL,captcha_expires_at=NULL,updated_at=? WHERE user_id=?'
        );
        $stmt->execute([$attempts, $lockedUntil, Database::now(), (int) $user['id']]);
        $record = $this->record((int) $user['id']);
        $this->promptCaptcha($user, $record, $callbackMessage, $lockedUntil === null ? 'gate_captcha_wrong' : null);
        return $lockedUntil === null ? 'wrong' : 'locked';
    }

    /**
     * One line per channel: "Name | @username | https://t.me/username".
     * For a public channel, just "@username" or "Name | @username" is enough.
     *
     * @return list<array{label:string,chat_id:string,url:string}>
     */
    public static function parseChannels(string $raw): array
    {
        $channels = [];
        $seen = [];
        foreach (preg_split('/\R/u', trim($raw)) ?: [] as $lineNumber => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $parts = array_map('trim', explode('|', $line));
            if (count($parts) > 3 || in_array('', $parts, true)) {
                throw new RuntimeException('Канал в строке ' . ($lineNumber + 1) . ' заполнен неверно.');
            }
            if (count($parts) === 1) {
                [$chatId] = $parts;
                $label = ltrim($chatId, '@');
                $url = '';
            } else {
                [$label, $chatId] = $parts;
                $url = (string) ($parts[2] ?? '');
            }
            if (preg_match('/^@[A-Za-z0-9_]{5,32}$/', $chatId) !== 1 && preg_match('/^-100\d+$/', $chatId) !== 1) {
                throw new RuntimeException('В строке ' . ($lineNumber + 1) . ' укажите @username или ID канала вида -100…');
            }
            if ($url === '' && str_starts_with($chatId, '@')) {
                $url = 'https://t.me/' . substr($chatId, 1);
            }
            $urlHost = strtolower((string) parse_url($url, PHP_URL_HOST));
            if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https' || !in_array($urlHost, ['t.me', 'telegram.me', 'www.t.me', 'www.telegram.me'], true)) {
                throw new RuntimeException('В строке ' . ($lineNumber + 1) . ' нужна HTTPS-ссылка t.me для вступления.');
            }
            $label = mb_substr(trim($label), 0, 80);
            if ($label === '') {
                throw new RuntimeException('В строке ' . ($lineNumber + 1) . ' не указано название канала.');
            }
            if (isset($seen[$chatId])) {
                throw new RuntimeException('Канал ' . $chatId . ' указан несколько раз.');
            }
            $seen[$chatId] = true;
            $channels[] = ['label' => $label, 'chat_id' => $chatId, 'url' => $url];
        }
        if (count($channels) > self::MAX_CHANNELS) {
            throw new RuntimeException('Можно указать не более ' . self::MAX_CHANNELS . ' обязательных каналов.');
        }
        return $channels;
    }

    public static function normalizeChannels(string $raw): string
    {
        return implode("\n", array_map(
            static fn (array $channel): string => implode(' | ', [$channel['label'], $channel['chat_id'], $channel['url']]),
            self::parseChannels($raw),
        ));
    }

    private function captchaEnabled(): bool
    {
        return (bool) Config::get('telegram.gate_captcha_enabled', false);
    }

    private function subscriptionEnabled(): bool
    {
        return (bool) Config::get('telegram.gate_subscription_enabled', false);
    }

    private function configHash(): string
    {
        $channels = '';
        try {
            $channels = self::normalizeChannels((string) Config::get('telegram.gate_channels', ''));
        } catch (Throwable) {
            $channels = trim((string) Config::get('telegram.gate_channels', ''));
        }
        return hash('sha256', json_encode([
            'captcha' => $this->captchaEnabled(),
            'subscription' => $this->subscriptionEnabled(),
            'channels' => $channels,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function record(int $userId): array
    {
        $pdo = Database::connection();
        $stmt = $pdo->prepare('SELECT * FROM bot_access_checks WHERE user_id=?');
        $stmt->execute([$userId]);
        $record = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        $hash = $this->configHash();
        if ($record === null) {
            try {
                $pdo->prepare('INSERT INTO bot_access_checks (user_id,gate_hash,updated_at) VALUES (?,?,?)')
                    ->execute([$userId, $hash, Database::now()]);
            } catch (Throwable) {
                // A concurrent webhook may have created the same per-user row.
            }
        } elseif (!hash_equals((string) $record['gate_hash'], $hash)) {
            $pdo->prepare(
                'UPDATE bot_access_checks SET gate_hash=?,captcha_token=NULL,captcha_answer_hash=NULL,captcha_question=NULL,
                 captcha_options_json=NULL,captcha_expires_at=NULL,captcha_failed_attempts=0,captcha_locked_until=NULL,
                 captcha_passed_at=NULL,subscription_passed_at=NULL,updated_at=? WHERE user_id=?'
            )->execute([$hash, Database::now(), $userId]);
        }
        $stmt->execute([$userId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Не удалось сохранить проверку доступа.');
    }

    private function promptCaptcha(array $user, array $record, ?array $callbackMessage, ?string $noticeKey = null): void
    {
        if ($this->isLocked($record)) {
            $seconds = max(1, (strtotime((string) $record['captcha_locked_until']) ?: time()) - time());
            $minutes = max(1, (int) ceil($seconds / 60));
            $this->show($user, $this->texts->render('gate_captcha_locked', ['minutes' => $minutes]), [
                'inline_keyboard' => [[['text' => $this->texts->render('button_retry_captcha'), 'callback_data' => self::SUBSCRIPTION_CALLBACK]]],
            ], $callbackMessage);
            return;
        }

        if (!empty($record['captcha_locked_until'])) {
            Database::connection()->prepare('UPDATE bot_access_checks SET captcha_failed_attempts=0,captcha_locked_until=NULL,updated_at=? WHERE user_id=?')
                ->execute([Database::now(), (int) $user['id']]);
            $record['captcha_failed_attempts'] = 0;
            $record['captcha_locked_until'] = null;
        }

        $token = (string) ($record['captcha_token'] ?? '');
        $question = (string) ($record['captcha_question'] ?? '');
        $options = json_decode((string) ($record['captcha_options_json'] ?? ''), true);
        $expiresAt = strtotime((string) ($record['captcha_expires_at'] ?? '')) ?: 0;
        if ($token === '' || $question === '' || !is_array($options) || count($options) !== 4 || $expiresAt < time()) {
            [$token, $question, $options] = $this->createChallenge((int) $user['id']);
        }

        $rows = [];
        foreach (array_chunk($options, 2, true) as $chunk) {
            $row = [];
            foreach ($chunk as $index => $answer) {
                $row[] = ['text' => (string) $answer, 'callback_data' => self::CAPTCHA_CALLBACK_PREFIX . $token . ':' . $index];
            }
            $rows[] = $row;
        }
        $text = $this->texts->render('gate_captcha', ['question' => $question]);
        if ($noticeKey !== null) {
            $text = $this->texts->render($noticeKey) . "\n\n" . $text;
        }
        $this->show($user, $text, ['inline_keyboard' => $rows], $callbackMessage);
    }

    /** @return array{string,string,list<int>} */
    private function createChallenge(int $userId): array
    {
        $left = random_int(4, 18);
        $right = random_int(2, 12);
        $useAddition = random_int(0, 1) === 1;
        if (!$useAddition && $right > $left) {
            [$left, $right] = [$right, $left];
        }
        $answer = $useAddition ? $left + $right : $left - $right;
        $question = $left . ($useAddition ? ' + ' : ' − ') . $right . ' = ?';
        $options = [$answer];
        foreach ([-3, -2, -1, 1, 2, 3, 4] as $offset) {
            $candidate = max(0, $answer + $offset);
            if (!in_array($candidate, $options, true)) {
                $options[] = $candidate;
            }
            if (count($options) === 4) {
                break;
            }
        }
        for ($index = count($options) - 1; $index > 0; $index--) {
            $swap = random_int(0, $index);
            [$options[$index], $options[$swap]] = [$options[$swap], $options[$index]];
        }
        $correctIndex = array_search($answer, $options, true);
        $token = bin2hex(random_bytes(6));
        $stmt = Database::connection()->prepare(
            'UPDATE bot_access_checks SET captcha_token=?,captcha_answer_hash=?,captcha_question=?,captcha_options_json=?,
             captcha_expires_at=?,updated_at=? WHERE user_id=?'
        );
        $stmt->execute([
            $token,
            $this->captchaChoiceHash($userId, $token, (int) $correctIndex),
            $question,
            json_encode($options, JSON_THROW_ON_ERROR),
            Database::after('+' . self::CAPTCHA_LIFETIME_MINUTES . ' minutes'),
            Database::now(),
            $userId,
        ]);
        return [$token, $question, $options];
    }

    private function captchaChoiceHash(int $userId, string $token, int $choice): string
    {
        return hash_hmac('sha256', $userId . '|' . $token . '|' . $choice, (string) Config::get('app.key'));
    }

    private function isLocked(array $record): bool
    {
        return (strtotime((string) ($record['captcha_locked_until'] ?? '')) ?: 0) > time();
    }

    private function clearChallenge(int $userId): void
    {
        Database::connection()->prepare(
            'UPDATE bot_access_checks SET captcha_token=NULL,captcha_answer_hash=NULL,captcha_question=NULL,captcha_options_json=NULL,
             captcha_expires_at=NULL,updated_at=? WHERE user_id=?'
        )->execute([Database::now(), $userId]);
    }

    /** @param list<array{label:string,chat_id:string,url:string}> $channels @return list<array{label:string,chat_id:string,url:string}> */
    private function missingChannels(int $telegramId, array $channels): array
    {
        $missing = [];
        foreach ($channels as $channel) {
            $member = $this->telegram->getChatMember($channel['chat_id'], $telegramId);
            $status = (string) ($member['status'] ?? '');
            $isMember = in_array($status, ['creator', 'administrator', 'member'], true)
                || ($status === 'restricted' && ($member['is_member'] ?? false) === true);
            if (!$isMember) {
                $missing[] = $channel;
            }
        }
        return $missing;
    }

    /** @param list<array{label:string,chat_id:string,url:string}> $channels */
    private function promptSubscription(array $user, array $channels, ?array $callbackMessage): void
    {
        $rows = [];
        foreach ($channels as $channel) {
            $rows[] = [[
                'text' => mb_substr($this->texts->render('button_join_channel', ['channel' => $channel['label']]), 0, 64),
                'url' => $channel['url'],
            ]];
        }
        $rows[] = [['text' => $this->texts->render('button_check_subscription'), 'callback_data' => self::SUBSCRIPTION_CALLBACK]];
        $this->show($user, $this->texts->render('gate_subscribe'), ['inline_keyboard' => $rows], $callbackMessage);
    }

    private function membershipCacheIsFresh(array $record): bool
    {
        $passedAt = strtotime((string) ($record['subscription_passed_at'] ?? '')) ?: 0;
        return $passedAt > 0 && $passedAt >= time() - self::MEMBERSHIP_CACHE_SECONDS;
    }

    private function markSubscriptionPassed(int $userId): void
    {
        Database::connection()->prepare('UPDATE bot_access_checks SET subscription_passed_at=?,updated_at=? WHERE user_id=?')
            ->execute([Database::now(), Database::now(), $userId]);
    }

    private function markSubscriptionMissing(int $userId): void
    {
        Database::connection()->prepare('UPDATE bot_access_checks SET subscription_passed_at=NULL,updated_at=? WHERE user_id=?')
            ->execute([Database::now(), $userId]);
    }

    private function show(array $user, string $text, array $replyMarkup, ?array $callbackMessage): void
    {
        if ($callbackMessage !== null) {
            try {
                $this->telegram->editMessageText($callbackMessage['chat_id'], $callbackMessage['message_id'], $text, $replyMarkup);
                return;
            } catch (Throwable $exception) {
                if (str_contains(mb_strtolower($exception->getMessage()), 'message is not modified')) {
                    return;
                }
                Logger::warning('Telegram access gate screen edit failed', [
                    'chat_id' => $callbackMessage['chat_id'],
                    'message_id' => $callbackMessage['message_id'],
                    'type' => $exception::class,
                ]);
            }
        }
        $this->telegram->sendMessage((int) $user['telegram_id'], $text, $replyMarkup);
    }
}

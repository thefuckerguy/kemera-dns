<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Telegram;

use RuntimeException;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\HttpClient;

final class TelegramApi
{
    private readonly string $token;
    private readonly HttpClient $http;

    public function __construct(?string $token = null, ?HttpClient $http = null)
    {
        $this->token = $token ?? (string) Config::get('telegram.token');
        $this->http = $http ?? new HttpClient();
    }

    public function call(string $method, array $parameters = [], int $timeout = 25): mixed
    {
        if ($this->token === '') {
            throw new RuntimeException('TELEGRAM_BOT_TOKEN не задан');
        }
        $response = $this->http->request(
            'POST',
            'https://api.telegram.org/bot' . $this->token . '/' . $method,
            [],
            $parameters,
            true,
            null,
            max(5, min(300, $timeout))
        );
        $json = $response['json'];
        if ($response['status'] < 200 || $response['status'] >= 300 || !is_array($json) || ($json['ok'] ?? false) !== true) {
            $description = is_array($json) ? (string) ($json['description'] ?? '') : $response['body'];
            throw new RuntimeException(sprintf('Telegram API %s: HTTP %d %s', $method, $response['status'], $description));
        }
        return $json['result'] ?? true;
    }

    public function sendMessage(
        int|string $chatId,
        string $text,
        ?array $replyMarkup = null,
        ?int $threadId = null,
        ?int $replyToMessageId = null,
    ): array
    {
        if ($text === '' && $replyMarkup === null) {
            return [];
        }
        if ($text === '') {
            // Bot API требует непустой text у сообщения с клавиатурой. Невидимый
            // разделитель оставляет только кнопки, когда текст отключён в админке.
            $text = "\u{2063}";
        }
        $payload = [
            'chat_id' => $chatId,
            'text' => $text,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
        ];
        if ($replyMarkup !== null) {
            $payload['reply_markup'] = $replyMarkup;
        }
        if ($threadId !== null) {
            $payload['message_thread_id'] = $threadId;
        }
        if ($replyToMessageId !== null && $replyToMessageId > 0) {
            $payload['reply_parameters'] = [
                'message_id' => $replyToMessageId,
                'allow_sending_without_reply' => true,
            ];
        }
        return (array) $this->call('sendMessage', $payload);
    }

    public function editMessageText(
        int|string $chatId,
        int $messageId,
        string $text,
        ?array $replyMarkup = null,
    ): array
    {
        if ($text === '' && $replyMarkup === null) {
            return [];
        }
        if ($text === '') {
            $text = "\u{2063}";
        }
        $payload = [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => $text,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
        ];
        if ($replyMarkup !== null) {
            $payload['reply_markup'] = $replyMarkup;
        }
        return (array) $this->call('editMessageText', $payload);
    }

    public function sendPhoto(int|string $chatId, string $photoUrl, string $caption, ?array $replyMarkup = null): array
    {
        $payload = [
            'chat_id' => $chatId,
            'photo' => $photoUrl,
            'caption' => $caption,
            'parse_mode' => 'HTML',
        ];
        if ($replyMarkup !== null) {
            $payload['reply_markup'] = $replyMarkup;
        }
        return (array) $this->call('sendPhoto', $payload);
    }

    public function sendVideo(int|string $chatId, string $videoUrl, string $caption, ?array $replyMarkup = null): array
    {
        $payload = [
            'chat_id' => $chatId,
            'video' => $videoUrl,
            'caption' => $caption,
            'parse_mode' => 'HTML',
            'supports_streaming' => true,
        ];
        if ($replyMarkup !== null) {
            $payload['reply_markup'] = $replyMarkup;
        }
        return (array) $this->call('sendVideo', $payload);
    }

    public function sendDocument(int|string $chatId, string $path, string $caption = ''): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException('Файл для отправки в Telegram не найден.');
        }
        $payload = [
            'chat_id' => (string) $chatId,
            'document' => new \CURLFile($path, 'application/zip', basename($path)),
        ];
        if ($caption !== '') {
            $payload['caption'] = mb_substr($caption, 0, 1024);
            $payload['parse_mode'] = 'HTML';
        }
        return (array) $this->call('sendDocument', $payload, 180);
    }

    public function answerCallback(string $callbackId, string $text = ''): void
    {
        $payload = ['callback_query_id' => $callbackId];
        if ($text !== '') {
            $payload['text'] = $text;
        }
        $this->call('answerCallbackQuery', $payload);
    }

    public function createForumTopic(int|string $chatId, string $name): array
    {
        return (array) $this->call('createForumTopic', ['chat_id' => $chatId, 'name' => mb_substr($name, 0, 128)]);
    }

    public function closeForumTopic(int|string $chatId, int $threadId): void
    {
        $this->call('closeForumTopic', ['chat_id' => $chatId, 'message_thread_id' => $threadId]);
    }

    public function editForumTopic(int|string $chatId, int $threadId, string $name): void
    {
        $this->call('editForumTopic', [
            'chat_id' => $chatId,
            'message_thread_id' => $threadId,
            'name' => mb_substr($name, 0, 128),
        ]);
    }

    public function copyMessage(
        int|string $toChatId,
        int|string $fromChatId,
        int $messageId,
        ?int $threadId = null,
        ?int $replyToMessageId = null,
        ?array $replyMarkup = null,
    ): array
    {
        $payload = [
            'chat_id' => $toChatId,
            'from_chat_id' => $fromChatId,
            'message_id' => $messageId,
        ];
        if ($threadId !== null) {
            $payload['message_thread_id'] = $threadId;
        }
        if ($replyToMessageId !== null && $replyToMessageId > 0) {
            $payload['reply_parameters'] = [
                'message_id' => $replyToMessageId,
                'allow_sending_without_reply' => true,
            ];
        }
        if ($replyMarkup !== null) {
            $payload['reply_markup'] = $replyMarkup;
        }
        return (array) $this->call('copyMessage', $payload);
    }

    public function forwardMessage(int|string $toChatId, int|string $fromChatId, int $messageId, ?int $threadId = null): array
    {
        $payload = [
            'chat_id' => $toChatId,
            'from_chat_id' => $fromChatId,
            'message_id' => $messageId,
        ];
        if ($threadId !== null) {
            $payload['message_thread_id'] = $threadId;
        }
        return (array) $this->call('forwardMessage', $payload);
    }

    public function setWebhook(string $url, string $secret): array
    {
        return (array) $this->call('setWebhook', [
            'url' => $url,
            'secret_token' => $secret,
            'allowed_updates' => ['message', 'callback_query', 'my_chat_member'],
            'drop_pending_updates' => false,
        ]);
    }

    public function getChat(int|string $chatId): array
    {
        return (array) $this->call('getChat', ['chat_id' => $chatId]);
    }

    public function getChatMember(int|string $chatId, int $userId): array
    {
        return (array) $this->call('getChatMember', ['chat_id' => $chatId, 'user_id' => $userId], 10);
    }

    public function deleteWebhook(): bool
    {
        return (bool) $this->call('deleteWebhook', ['drop_pending_updates' => false]);
    }
}

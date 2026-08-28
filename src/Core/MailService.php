<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Core;

use RuntimeException;

final class MailService
{
    public function send(string $to, string $subject, string $body): void
    {
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Некорректный email получателя.');
        }
        $from = mb_strtolower(trim((string) Config::get('mail.from_email', '')));
        if (!filter_var($from, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('В админке не настроен email отправителя.');
        }
        $fromName = trim((string) Config::get('mail.from_name', Config::get('app.name', 'DNS Cabinet')));
        $host = trim((string) Config::get('mail.smtp_host', ''));
        if ($host !== '') {
            $this->sendSmtp($host, $from, $fromName, $to, $subject, $body);
            return;
        }
        if (!function_exists('mail')) {
            throw new RuntimeException('Функция PHP mail() отключена. Укажите SMTP в админке.');
        }
        $headers = [
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: 8bit',
            'From: ' . self::mailbox($fromName, $from),
        ];
        if (!mail($to, self::encodeHeader($subject), $body, implode("\r\n", $headers))) {
            throw new RuntimeException('Почтовый сервер не принял письмо.');
        }
    }

    private function sendSmtp(string $host, string $from, string $fromName, string $to, string $subject, string $body): void
    {
        $port = max(1, min(65535, (int) Config::get('mail.smtp_port', 587)));
        $encryption = (string) Config::get('mail.smtp_encryption', 'tls');
        $target = ($encryption === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $socket = @stream_socket_client($target, $errorCode, $errorMessage, 15, STREAM_CLIENT_CONNECT);
        if (!is_resource($socket)) {
            throw new RuntimeException('SMTP недоступен: ' . ($errorMessage ?: 'connection failed') . ' (' . $errorCode . ')');
        }
        stream_set_timeout($socket, 15);
        try {
            $this->expect($socket, [220]);
            $hostname = preg_replace('/[^a-z0-9.-]/i', '', (string) ($_SERVER['SERVER_NAME'] ?? 'localhost')) ?: 'localhost';
            $this->command($socket, 'EHLO ' . $hostname, [250]);
            if ($encryption === 'tls') {
                $this->command($socket, 'STARTTLS', [220]);
                if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new RuntimeException('Не удалось включить TLS для SMTP.');
                }
                $this->command($socket, 'EHLO ' . $hostname, [250]);
            }
            $username = trim((string) Config::get('mail.smtp_username', ''));
            $password = (string) Config::get('mail.smtp_password', '');
            if ($username !== '') {
                $this->command($socket, 'AUTH LOGIN', [334]);
                $this->command($socket, base64_encode($username), [334]);
                $this->command($socket, base64_encode($password), [235]);
            }
            $this->command($socket, 'MAIL FROM:<' . $from . '>', [250]);
            $this->command($socket, 'RCPT TO:<' . $to . '>', [250, 251]);
            $this->command($socket, 'DATA', [354]);
            $headers = [
                'Date: ' . date(DATE_RFC2822),
                'From: ' . self::mailbox($fromName, $from),
                'To: <' . $to . '>',
                'Subject: ' . self::encodeHeader($subject),
                'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $hostname . '>',
                'MIME-Version: 1.0',
                'Content-Type: text/plain; charset=UTF-8',
                'Content-Transfer-Encoding: 8bit',
            ];
            $normalizedBody = preg_replace('/\r?\n/', "\r\n", $body) ?? $body;
            $normalizedBody = preg_replace('/(^|\r\n)\./', '$1..', $normalizedBody) ?? $normalizedBody;
            fwrite($socket, implode("\r\n", $headers) . "\r\n\r\n" . $normalizedBody . "\r\n.\r\n");
            $this->expect($socket, [250]);
            $this->command($socket, 'QUIT', [221]);
        } finally {
            fclose($socket);
        }
    }

    private function command($socket, string $command, array $expected): string
    {
        if (fwrite($socket, $command . "\r\n") === false) {
            throw new RuntimeException('Ошибка записи в SMTP.');
        }
        return $this->expect($socket, $expected);
    }

    private function expect($socket, array $expected): string
    {
        $response = '';
        while (($line = fgets($socket, 4096)) !== false) {
            $response .= $line;
            if (strlen($line) >= 4 && $line[3] === ' ') {
                break;
            }
        }
        $code = (int) substr($response, 0, 3);
        if (!in_array($code, $expected, true)) {
            throw new RuntimeException('SMTP: ' . trim($response));
        }
        return $response;
    }

    private static function mailbox(string $name, string $email): string
    {
        return ($name !== '' ? self::encodeHeader(str_replace(["\r", "\n"], '', $name)) . ' ' : '') . '<' . $email . '>';
    }

    private static function encodeHeader(string $value): string
    {
        return '=?UTF-8?B?' . base64_encode(str_replace(["\r", "\n"], '', $value)) . '?=';
    }
}

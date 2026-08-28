<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Core;

use RuntimeException;

class HttpClient
{
    private const MAX_HEADER_BYTES = 65536;

    private readonly OutboundUrlPolicy $policy;
    private readonly ?\Closure $transport;

    /**
     * The optional transport is a test seam. Validation and response limits run
     * before/after it, so a fake transport cannot accidentally bypass policy.
     */
    public function __construct(?OutboundUrlPolicy $policy = null, ?callable $transport = null)
    {
        $this->policy = $policy ?? OutboundUrlPolicy::fromConfig();
        $this->transport = $transport !== null ? \Closure::fromCallable($transport) : null;
    }

    /**
     * @param array<string, string> $headers
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed}
     */
    public function request(
        string $method,
        string $url,
        array $headers = [],
        array|string|null $body = null,
        bool $verifyTls = true,
        ?string $basicAuth = null,
        int $timeout = 20
    ): array {
        return $this->requestSecure(
            $method,
            $url,
            $headers,
            $body,
            $basicAuth,
            new OutboundRequestOptions(verifyTls: $verifyTls, timeout: $timeout),
        );
    }

    /**
     * @param array<string, string> $headers
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed}
     */
    public function requestSecure(
        string $method,
        string $url,
        array $headers = [],
        array|string|null $body = null,
        ?string $basicAuth = null,
        ?OutboundRequestOptions $options = null,
    ): array {
        $options ??= new OutboundRequestOptions();
        if ($options->timeout < 1 || $options->timeout > 120) {
            throw new RuntimeException('Outbound request отклонён: timeout вне допустимого диапазона.');
        }
        if ($options->maxResponseBytes < 1 || $options->maxResponseBytes > 20 * 1024 * 1024) {
            throw new RuntimeException('Outbound request отклонён: некорректный лимит ответа.');
        }
        if ($options->maxRedirects < 0 || $options->maxRedirects > 5) {
            throw new RuntimeException('Outbound request отклонён: некорректный лимит redirects.');
        }
        $sensitiveHeaders = false;
        foreach (array_keys($headers) as $headerName) {
            if (in_array(strtolower((string) $headerName), ['authorization', 'cookie'], true)) {
                $sensitiveHeaders = true;
                break;
            }
        }
        if (($basicAuth !== null || $sensitiveHeaders) && $options->credentialAuthority === null) {
            $options = new OutboundRequestOptions(
                verifyTls: $options->verifyTls,
                caFile: $options->caFile,
                timeout: $options->timeout,
                maxResponseBytes: $options->maxResponseBytes,
                maxRedirects: $options->maxRedirects,
                credentialAuthority: OutboundUrlPolicy::canonicalAuthority($url),
                allowedSchemes: $options->allowedSchemes,
                allowedPorts: $options->allowedPorts,
            );
        }

        $method = strtoupper(trim($method));
        if (preg_match('/^[A-Z]+$/', $method) !== 1) {
            throw new RuntimeException('Outbound request отклонён: некорректный HTTP method.');
        }
        $payload = $body;
        if (is_array($body) && !$this->containsUpload($body)) {
            $headers['Content-Type'] ??= 'application/json';
        }
        $headers['Accept'] ??= 'application/json';
        foreach ($headers as $name => $value) {
            $normalizedName = strtolower((string) $name);
            if (
                preg_match('/^[A-Za-z0-9-]+$/', (string) $name) !== 1
                || preg_match('/[\r\n]/', (string) $value) === 1
                || in_array($normalizedName, ['host', 'proxy-authorization', 'proxy-connection'], true)
            ) {
                throw new RuntimeException('Outbound request отклонён: некорректный HTTP header.');
            }
        }

        $currentUrl = $url;
        $currentMethod = $method;
        $currentPayload = $payload;
        for ($redirect = 0; ; $redirect++) {
            $prepared = $this->policy->prepare($currentUrl, $options);
            $response = $this->transport !== null
                ? $this->callTransport($currentMethod, $prepared, $headers, $currentPayload, $basicAuth, $options)
                : $this->curlRequest($currentMethod, $prepared, $headers, $currentPayload, $basicAuth, $options);
            $response = $this->normalizeResponse($response, $options->maxResponseBytes);

            $location = trim((string) ($response['headers']['location'] ?? ''));
            if (!in_array($response['status'], [301, 302, 303, 307, 308], true) || $location === '' || $redirect >= $options->maxRedirects) {
                return $response;
            }
            $currentUrl = $this->policy->redirectUrl($prepared->url, $location);
            if ($response['status'] === 303) {
                $currentMethod = 'GET';
                $currentPayload = null;
                unset($headers['Content-Type'], $headers['content-type']);
            }
        }
    }

    /**
     * @param array<string,string> $headers
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed}
     */
    private function callTransport(
        string $method,
        PreparedOutboundUrl $prepared,
        array $headers,
        array|string|null $body,
        ?string $basicAuth,
        OutboundRequestOptions $options,
    ): array {
        $response = ($this->transport)(
            $method,
            $prepared->url,
            $headers,
            $body,
            $options->verifyTls,
            $basicAuth,
            $options->timeout,
            $prepared,
        );
        if (!is_array($response)) {
            throw new RuntimeException('Fake outbound transport вернул некорректный ответ.');
        }
        return $response;
    }

    /**
     * @param array<string,string> $headers
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed}
     */
    private function curlRequest(
        string $method,
        PreparedOutboundUrl $prepared,
        array $headers,
        array|string|null $body,
        ?string $basicAuth,
        OutboundRequestOptions $options,
    ): array {
        $responseHeaders = [];
        $responseBody = '';
        $headerBytes = 0;
        $bodyTooLarge = false;
        $headersTooLarge = false;
        $curl = curl_init($prepared->url);
        if ($curl === false) {
            throw new RuntimeException('Не удалось инициализировать cURL');
        }

        $headerLines = [];
        foreach ($headers as $name => $value) {
            $normalizedName = strtolower((string) $name);
            if (
                preg_match('/^[A-Za-z0-9-]+$/', (string) $name) !== 1
                || preg_match('/[\r\n]/', (string) $value) === 1
                || in_array($normalizedName, ['host', 'proxy-authorization', 'proxy-connection'], true)
            ) {
                curl_close($curl);
                throw new RuntimeException('Outbound request отклонён: некорректный HTTP header.');
            }
            $headerLines[] = $name . ': ' . $value;
        }

        $curlOptions = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => min($options->timeout, 10),
            CURLOPT_TIMEOUT => $options->timeout,
            CURLOPT_SSL_VERIFYPEER => $options->verifyTls,
            CURLOPT_SSL_VERIFYHOST => $options->verifyTls ? 2 : 0,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_ENCODING => '',
            CURLOPT_NOSIGNAL => true,
            CURLOPT_PROXY => '',
            CURLOPT_DNS_CACHE_TIMEOUT => 0,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$responseHeaders, &$headerBytes, &$headersTooLarge): int {
                $length = strlen($line);
                $headerBytes += $length;
                if ($headerBytes > self::MAX_HEADER_BYTES) {
                    $headersTooLarge = true;
                    return 0;
                }
                if (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $responseHeaders[strtolower(trim($name))] = trim($value);
                }
                return $length;
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$responseBody, &$bodyTooLarge, $options): int {
                if (strlen($responseBody) + strlen($chunk) > $options->maxResponseBytes) {
                    $bodyTooLarge = true;
                    return 0;
                }
                $responseBody .= $chunk;
                return strlen($chunk);
            },
        ];
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $curlOptions[constant('CURLOPT_PROTOCOLS_STR')] = 'http,https';
        } elseif (defined('CURLOPT_PROTOCOLS')) {
            $curlOptions[constant('CURLOPT_PROTOCOLS')] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }
        if (defined('CURLOPT_MAXFILESIZE_LARGE')) {
            $curlOptions[constant('CURLOPT_MAXFILESIZE_LARGE')] = $options->maxResponseBytes;
        }
        $resolveEntries = $prepared->curlResolveEntries();
        if ($resolveEntries !== []) {
            $curlOptions[CURLOPT_RESOLVE] = $resolveEntries;
        }
        if ($prepared->caFile !== null) {
            $curlOptions[CURLOPT_CAINFO] = $prepared->caFile;
        } else {
            $russianTrustedCa = defined('BASE_PATH') ? BASE_PATH . '/resources/certs/russian-trusted-root-ca.pem' : '';
            if ($options->verifyTls && in_array($prepared->host, ['www.sberbank.ru', 'sberbank.ru', 'www.sberbank.com', 'sberbank.com'], true) && is_file($russianTrustedCa)) {
                $curlOptions[CURLOPT_CAINFO] = $russianTrustedCa;
            }
        }
        curl_setopt_array($curl, $curlOptions);
        if ($body !== null) {
            $curlBody = is_array($body) && !$this->containsUpload($body)
                ? json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
                : $body;
            curl_setopt($curl, CURLOPT_POSTFIELDS, $curlBody);
        }
        if ($basicAuth !== null) {
            curl_setopt($curl, CURLOPT_USERPWD, $basicAuth);
        }

        $executed = curl_exec($curl);
        $error = curl_error($curl);
        $errorNumber = curl_errno($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);

        if ($bodyTooLarge || (defined('CURLE_FILESIZE_EXCEEDED') && $errorNumber === CURLE_FILESIZE_EXCEEDED)) {
            throw new RuntimeException('Outbound response отклонён: превышен лимит ' . $options->maxResponseBytes . ' байт.');
        }
        if ($headersTooLarge) {
            throw new RuntimeException('Outbound response отклонён: заголовки превышают лимит.');
        }
        if ($executed === false) {
            throw new RuntimeException('Ошибка HTTP-запроса: ' . $error);
        }

        return ['status' => $status, 'headers' => $responseHeaders, 'body' => $responseBody, 'json' => null];
    }

    /**
     * @param array<mixed> $response
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed}
     */
    private function normalizeResponse(array $response, int $maxResponseBytes): array
    {
        $body = (string) ($response['body'] ?? '');
        if (strlen($body) > $maxResponseBytes) {
            throw new RuntimeException('Outbound response отклонён: превышен лимит ' . $maxResponseBytes . ' байт.');
        }
        $headers = [];
        foreach ((array) ($response['headers'] ?? []) as $name => $value) {
            $headers[strtolower(trim((string) $name))] = trim((string) $value);
        }
        $json = $response['json'] ?? null;
        if ($json === null && $body !== '') {
            try {
                $json = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $json = null;
            }
        }
        return ['status' => (int) ($response['status'] ?? 0), 'headers' => $headers, 'body' => $body, 'json' => $json];
    }

    private function containsUpload(array $values): bool
    {
        foreach ($values as $value) {
            if ($value instanceof \CURLFile || (is_array($value) && $this->containsUpload($value))) {
                return true;
            }
        }
        return false;
    }
}

<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Vpn;

use RuntimeException;
use Vpn\Cabinet\Core\Crypto;
use Vpn\Cabinet\Core\OutboundUrlPolicy;

final class NodeCredentialBinding
{
    public const STATE_READY = 'ready';
    public const STATE_REAUTH_REQUIRED = 'reauth_required';

    /**
     * @return array{
     *   api_token_encrypted:?string,username_encrypted:?string,password_encrypted:?string,
     *   credential_authority:?string,auth_state:string,authority_changed:bool
     * }
     */
    public function bind(
        ?array $existing,
        string $baseUrl,
        string $apiMode,
        string $token,
        string $username,
        string $password,
    ): array {
        $newAuthority = OutboundUrlPolicy::canonicalAuthority($baseUrl);
        $oldAuthority = null;
        $authorityChanged = false;
        if ($existing !== null) {
            $storedAuthority = trim((string) ($existing['credential_authority'] ?? ''));
            try {
                $oldAuthority = OutboundUrlPolicy::canonicalAuthority(
                    $storedAuthority !== '' ? $storedAuthority : (string) $existing['base_url'],
                );
            } catch (RuntimeException) {
                // An invalid legacy endpoint must remain recoverable. Treat it
                // as an authority change so no old secret can survive repair.
                $authorityChanged = true;
            }
        }
        if ($oldAuthority !== null) {
            $authorityChanged = !hash_equals($oldAuthority, $newAuthority);
        }

        $token = trim((string) preg_replace('/^Bearer\s+/i', '', trim($token)));
        $username = trim($username);
        $encryptedToken = $token !== ''
            ? Crypto::encrypt($token)
            : ($authorityChanged ? null : ($existing['api_token_encrypted'] ?? null));
        $encryptedUsername = $username !== ''
            ? Crypto::encrypt($username)
            : ($authorityChanged ? null : ($existing['username_encrypted'] ?? null));
        $encryptedPassword = $password !== ''
            ? Crypto::encrypt($password)
            : ($authorityChanged ? null : ($existing['password_encrypted'] ?? null));

        // After an authority change a login pair must be re-entered together;
        // carrying either half would create an unusable and ambiguous binding.
        if ($authorityChanged && ($encryptedUsername === null xor $encryptedPassword === null)) {
            $encryptedUsername = null;
            $encryptedPassword = null;
        }
        $hasLogin = $encryptedUsername !== null && $encryptedPassword !== null;
        $ready = match ($apiMode) {
            'token' => $encryptedToken !== null,
            'login' => $hasLogin,
            'auto' => $encryptedToken !== null || $hasLogin,
            default => throw new RuntimeException('Неизвестный режим API 3X-UI.'),
        };

        if (!$ready && ($existing === null || !$authorityChanged)) {
            throw new RuntimeException('Задайте API token или полную пару логин/пароль в соответствии с режимом API.');
        }

        return [
            'api_token_encrypted' => $encryptedToken,
            'username_encrypted' => $encryptedUsername,
            'password_encrypted' => $encryptedPassword,
            'credential_authority' => $ready ? $newAuthority : null,
            'auth_state' => $ready ? self::STATE_READY : self::STATE_REAUTH_REQUIRED,
            'authority_changed' => $authorityChanged,
        ];
    }
}

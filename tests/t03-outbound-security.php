<?php

declare(strict_types=1);

use Vpn\Cabinet\Core\Crypto;
use Vpn\Cabinet\Core\HttpClient;
use Vpn\Cabinet\Core\OutboundRequestOptions;
use Vpn\Cabinet\Core\OutboundUrlPolicy;
use Vpn\Cabinet\Core\PreparedOutboundUrl;
use Vpn\Cabinet\Vpn\NodeCredentialBinding;
use Vpn\Cabinet\Vpn\SubscriptionService;
use Vpn\Cabinet\Vpn\ThreeXUiClient;

$resolverCounts = [];
$resolver = static function (string $host) use (&$resolverCounts): array {
    $resolverCounts[$host] = ($resolverCounts[$host] ?? 0) + 1;
    return match ($host) {
        'public.test', 'redirect.test', 'old.test', 'new.test', 'mixed.test', 'large.test' => ['93.184.216.34'],
        'dualstack.test' => ['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946'],
        'private.test' => ['10.0.0.9'],
        'mixed-answer.test' => ['93.184.216.34', '192.168.10.20'],
        'rebind.test' => $resolverCounts[$host] === 1 ? ['93.184.216.34'] : ['127.0.0.1'],
        default => [],
    };
};
$policy = new OutboundUrlPolicy(
    resolver: $resolver,
    allowedHttpsPorts: [443, 8443],
);
$transportCalls = [];
$transport = static function (
    string $method,
    string $url,
    array $headers,
    array|string|null $body,
    bool $verifyTls,
    ?string $basicAuth,
    int $timeout,
    PreparedOutboundUrl $prepared,
) use (&$transportCalls): array {
    $transportCalls[] = compact('method', 'url', 'headers', 'body', 'verifyTls', 'basicAuth', 'timeout', 'prepared');
    if ($prepared->host === 'redirect.test') {
        return ['status' => 302, 'headers' => ['Location' => 'https://private.test/admin'], 'body' => '', 'json' => null];
    }
    if ($prepared->host === 'large.test') {
        $bytes = str_contains($prepared->url, 'remote-oversize') ? 1048577 : 65;
        return ['status' => 200, 'headers' => [], 'body' => str_repeat('x', $bytes), 'json' => null];
    }
    return ['status' => 200, 'headers' => [], 'body' => '{"ok":true}', 'json' => ['ok' => true]];
};
$secureHttp = new HttpClient($policy, $transport);

$rejectedCorpus = [
    'http://public.test/' => 'production HTTP',
    'https://localhost/' => 'localhost',
    'https://api.local/' => 'local hostname',
    'https://127.0.0.1/' => 'IPv4 loopback',
    'https://127.1/' => 'short IPv4 notation',
    'https://2130706433/' => 'decimal IPv4 notation',
    'https://0x7f000001/' => 'hex IPv4 notation',
    'https://0177.0.0.1/' => 'octal IPv4 notation',
    'https://0.0.0.0/' => 'IPv4 unspecified',
    'https://10.0.0.1/' => 'RFC1918 10/8',
    'https://172.16.0.1/' => 'RFC1918 172.16/12',
    'https://192.168.1.1/' => 'RFC1918 192.168/16',
    'https://169.254.169.254/' => 'IPv4 link-local',
    'https://192.0.2.1/' => 'IPv4 documentation/reserved',
    'https://203.0.113.1/' => 'IPv4 documentation/reserved 203/24',
    'https://224.0.0.1/' => 'IPv4 multicast',
    'https://[::1]/' => 'IPv6 loopback',
    'https://[::]/' => 'IPv6 unspecified',
    'https://[fc00::1]/' => 'IPv6 ULA',
    'https://[fe80::1]/' => 'IPv6 link-local',
    'https://[ff02::1]/' => 'IPv6 multicast',
    'https://[2001:db8::1]/' => 'IPv6 documentation/reserved',
    'https://[2001:20::1]/' => 'IPv6 special-purpose reserved',
    'https://[2002:a00:1::]/' => 'IPv6 6to4 transition range',
    'https://[3fff::1]/' => 'IPv6 documentation range 3fff/20',
    'https://[::ffff:127.0.0.1]/' => 'IPv4-mapped IPv6',
    'https://user:pass@public.test/' => 'userinfo',
    'https://public.test:22/' => 'port outside allowlist',
    'https://mixed-answer.test/' => 'mixed public/private DNS answers',
];
foreach ($rejectedCorpus as $url => $label) {
    $before = count($transportCalls);
    $rejected = false;
    try {
        $secureHttp->request('GET', $url);
    } catch (RuntimeException) {
        $rejected = true;
    }
    $assert($rejected && count($transportCalls) === $before, 'T03 rejects ' . $label . ' before transport');
}

$publicResponse = $secureHttp->request('GET', 'https://dualstack.test/resource');
$publicPrepared = $transportCalls[array_key_last($transportCalls)]['prepared'] ?? null;
$assert(
    $publicResponse['status'] === 200
    && $publicPrepared instanceof PreparedOutboundUrl
    && $publicPrepared->host === 'dualstack.test'
    && $publicPrepared->pinnedIp === '93.184.216.34'
    && $publicPrepared->curlResolveEntries() === ['dualstack.test:443:93.184.216.34']
    && str_starts_with($publicPrepared->url, 'https://dualstack.test/'),
    'T03 validates every A/AAAA answer and pins a checked IP without replacing the SNI hostname',
);

$secureHttp->request('GET', 'https://rebind.test/first');
$beforeRebind = count($transportCalls);
$rebindRejected = false;
try {
    $secureHttp->request('GET', 'https://rebind.test/second');
} catch (RuntimeException) {
    $rebindRejected = true;
}
$assert(
    $rebindRejected && count($transportCalls) === $beforeRebind && ($resolverCounts['rebind.test'] ?? 0) === 2,
    'T03 re-resolves every request and rejects a public-to-loopback DNS answer change before transport',
);

$beforeRedirect = count($transportCalls);
$redirectRejected = false;
try {
    $secureHttp->requestSecure(
        'GET',
        'https://redirect.test/start',
        options: new OutboundRequestOptions(maxRedirects: 3),
    );
} catch (RuntimeException) {
    $redirectRejected = true;
}
$redirectSlice = array_slice($transportCalls, $beforeRedirect);
$assert(
    $redirectRejected
    && count($redirectSlice) === 1
    && ($redirectSlice[0]['prepared']->host ?? '') === 'redirect.test',
    'T03 checks every redirect destination and never sends public-to-private redirects to transport',
);

$beforeOversize = count($transportCalls);
$oversizeRejected = false;
try {
    $secureHttp->requestSecure(
        'GET',
        'https://large.test/body',
        options: new OutboundRequestOptions(maxResponseBytes: 64),
    );
} catch (RuntimeException $exception) {
    $oversizeRejected = str_contains($exception->getMessage(), 'лимит');
}
$assert($oversizeRejected && count($transportCalls) === $beforeOversize + 1, 'T03 rejects an oversized fake response at the configured byte limit');

$beforeTls = count($transportCalls);
$tlsRejected = false;
try {
    $secureHttp->request('GET', 'https://public.test/', verifyTls: false);
} catch (RuntimeException) {
    $tlsRejected = true;
}
$assert($tlsRejected && count($transportCalls) === $beforeTls, 'T03 rejects verify_tls=false before transport');

$remoteFetchMethod = new ReflectionMethod(SubscriptionService::class, 'remoteRequest');
$remoteFetchMethod->setAccessible(true);
$beforeRemoteFetch = count($transportCalls);
$remoteFetchRejected = false;
try {
    $remoteFetchMethod->invoke(
        new SubscriptionService($secureHttp),
        'https://private.test/sub/client',
        ['Accept' => 'text/plain'],
        ['verify_tls' => 1, 'tls_ca_file' => null],
    );
} catch (RuntimeException) {
    $remoteFetchRejected = true;
}
$assert(
    $remoteFetchRejected && count($transportCalls) === $beforeRemoteFetch,
    'T03 applies the same pre-transport policy to stored remote subscription URLs',
);
$remoteOversizeRejected = false;
try {
    $remoteFetchMethod->invoke(
        new SubscriptionService($secureHttp),
        'https://large.test/remote-oversize',
        ['Accept' => 'text/plain'],
        ['verify_tls' => 1, 'tls_ca_file' => null],
    );
} catch (RuntimeException $exception) {
    $remoteOversizeRejected = str_contains($exception->getMessage(), 'лимит');
}
$assert($remoteOversizeRejected, 'T03 enforces the one-megabyte response limit on stored remote subscription fetches');

$threeXSubscriptionOversize = false;
try {
    (new ThreeXUiClient([
        'name' => 'Public subscription limit',
        'base_url' => 'https://public.test/panel',
        'api_mode' => 'token',
        'api_token_encrypted' => Crypto::encrypt('test-token'),
        'credential_authority' => 'https://public.test:443',
        'auth_state' => NodeCredentialBinding::STATE_READY,
        'verify_tls' => 1,
    ], http: $secureHttp))->fetchPublicSubscription('https://large.test/remote-oversize');
} catch (RuntimeException $exception) {
    $threeXSubscriptionOversize = str_contains($exception->getMessage(), 'лимит');
}
$assert($threeXSubscriptionOversize, 'T03 enforces the one-megabyte response limit in ThreeXUiClient public subscription fetches');

$beforeTimeout = count($transportCalls);
$timeoutRejected = false;
try {
    $secureHttp->requestSecure('GET', 'https://public.test/', options: new OutboundRequestOptions(timeout: 0));
} catch (RuntimeException) {
    $timeoutRejected = true;
}
$assert($timeoutRejected && count($transportCalls) === $beforeTimeout, 'T03 rejects an invalid timeout before transport');

$caPrepared = $policy->prepare(
    'https://public.test/',
    new OutboundRequestOptions(caFile: BASE_PATH . '/resources/certs/russian-trusted-root-ca.pem'),
);
$assert($caPrepared->caFile !== null && is_file($caPrepared->caFile), 'T03 accepts an owner-managed CA only from resources/certs');
$privatePolicy = new OutboundUrlPolicy(
    resolver: static fn (string $host): array => $host === 'private-node.test' ? ['10.23.4.5'] : ['127.0.0.1'],
    allowedPrivateCidrs: ['10.23.4.0/24', '127.0.0.0/8'],
);
$privatePrepared = $privatePolicy->prepare('https://private-node.test/');
$allowlistedLoopbackRejected = false;
try {
    $privatePolicy->prepare('https://loopback-node.test/');
} catch (RuntimeException) {
    $allowlistedLoopbackRejected = true;
}
$assert(
    $privatePrepared->pinnedIp === '10.23.4.5' && $allowlistedLoopbackRejected,
    'T03 permits only explicit private CIDRs and never permits loopback through the private allowlist',
);

$bindingPolicy = new NodeCredentialBinding();
$oldNode = [
    'base_url' => 'https://old.test/panel',
    'credential_authority' => 'https://old.test:443',
    'api_token_encrypted' => Crypto::encrypt('old-token'),
    'username_encrypted' => Crypto::encrypt('old-user'),
    'password_encrypted' => Crypto::encrypt('old-password'),
];
$unchanged = $bindingPolicy->bind($oldNode, 'https://old.test/new-panel-path', 'token', '', '', '');
$changedWithoutSecrets = $bindingPolicy->bind($oldNode, 'https://new.test/panel', 'token', '', '', '');
$changedWithFreshToken = $bindingPolicy->bind($oldNode, 'https://new.test/panel', 'token', 'fresh-token', '', '');
$invalidLegacy = $oldNode;
$invalidLegacy['base_url'] = 'http://127.1/panel';
$invalidLegacy['credential_authority'] = 'http://127.1';
$recoveredInvalidLegacy = $bindingPolicy->bind($invalidLegacy, 'https://new.test/panel', 'token', '', '', '');
$assert(
    $unchanged['auth_state'] === NodeCredentialBinding::STATE_READY
    && $unchanged['api_token_encrypted'] === $oldNode['api_token_encrypted']
    && $unchanged['authority_changed'] === false,
    'T03 keeps credentials when only the path or display settings change',
);
$assert(
    $changedWithoutSecrets['auth_state'] === NodeCredentialBinding::STATE_REAUTH_REQUIRED
    && $changedWithoutSecrets['api_token_encrypted'] === null
    && $changedWithoutSecrets['username_encrypted'] === null
    && $changedWithoutSecrets['password_encrypted'] === null
    && $changedWithoutSecrets['credential_authority'] === null,
    'T03 clears every old credential and requires re-authentication after scheme/host/port change',
);
$assert(
    $changedWithFreshToken['auth_state'] === NodeCredentialBinding::STATE_READY
    && $changedWithFreshToken['credential_authority'] === 'https://new.test:443'
    && Crypto::decrypt($changedWithFreshToken['api_token_encrypted']) === 'fresh-token',
    'T03 binds freshly entered credentials to the new canonical authority',
);
$assert(
    $recoveredInvalidLegacy['auth_state'] === NodeCredentialBinding::STATE_REAUTH_REQUIRED
    && $recoveredInvalidLegacy['api_token_encrypted'] === null,
    'T03 lets an invalid legacy endpoint be repaired while clearing all legacy credentials',
);

$boundTransportCalls = 0;
$boundTransport = static function () use (&$boundTransportCalls): array {
    $boundTransportCalls++;
    return ['status' => 200, 'headers' => [], 'body' => '{"success":true}', 'json' => ['success' => true]];
};
$mismatchedNode = [
    'name' => 'Mismatched authority',
    'base_url' => 'https://new.test/panel',
    'api_mode' => 'token',
    'api_token_encrypted' => Crypto::encrypt('must-not-leak'),
    'credential_authority' => 'https://old.test:443',
    'auth_state' => NodeCredentialBinding::STATE_READY,
    'verify_tls' => 1,
];
$authorityRejected = false;
try {
    (new ThreeXUiClient($mismatchedNode, transport: $boundTransport, outboundPolicy: $policy))->test();
} catch (RuntimeException) {
    $authorityRejected = true;
}
$assert($authorityRejected && $boundTransportCalls === 0, 'T03 never sends 3X-UI credentials to an authority different from their binding');

$reauthRejected = false;
$mismatchedNode['base_url'] = 'https://old.test/panel';
$mismatchedNode['auth_state'] = NodeCredentialBinding::STATE_REAUTH_REQUIRED;
try {
    (new ThreeXUiClient($mismatchedNode, transport: $boundTransport, outboundPolicy: $policy))->test();
} catch (RuntimeException) {
    $reauthRejected = true;
}
$assert($reauthRejected && $boundTransportCalls === 0, 'T03 rejects a re-authentication-required node before transport');

if (in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    $t03MigrationPdo = new PDO('sqlite::memory:');
    $t03MigrationPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $t03MigrationPdo->exec('CREATE TABLE vpn_nodes (id INTEGER PRIMARY KEY,base_url TEXT NOT NULL,api_token_encrypted TEXT NULL,username_encrypted TEXT NULL,password_encrypted TEXT NULL,verify_tls INTEGER NOT NULL DEFAULT 1)');
    $t03MigrationPdo->exec("INSERT INTO vpn_nodes (id,base_url,api_token_encrypted,verify_tls) VALUES (1,'https://old.test/panel','encrypted',0)");
    $t03MigrationPdo->exec((string) file_get_contents(BASE_PATH . '/database/migrations/0.3.44_outbound_security.sql'));
    $t03Columns = array_column($t03MigrationPdo->query('PRAGMA table_info(vpn_nodes)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    $t03Migrated = $t03MigrationPdo->query('SELECT credential_authority,auth_state,security_revision,tls_ca_file,verify_tls FROM vpn_nodes WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    $assert(
        in_array('credential_authority', $t03Columns, true)
        && in_array('auth_state', $t03Columns, true)
        && in_array('security_revision', $t03Columns, true)
        && in_array('tls_ca_file', $t03Columns, true)
        && ($t03Migrated['credential_authority'] ?? '') === 'https://old.test/panel'
        && ($t03Migrated['auth_state'] ?? '') === NodeCredentialBinding::STATE_READY
        && (int) ($t03Migrated['security_revision'] ?? -1) === 0
        && (int) ($t03Migrated['verify_tls'] ?? 0) === 1,
        'T03 migration runs on an existing SQLite vpn_nodes table and binds legacy credentials to the current endpoint',
    );

    $firstSecurityUpdate = $t03MigrationPdo->prepare(
        'UPDATE vpn_nodes SET base_url=?,api_token_encrypted=NULL,credential_authority=NULL,auth_state=?,security_revision=security_revision+1 WHERE id=? AND security_revision=?'
    );
    $firstSecurityUpdate->execute(['https://new.test/panel', NodeCredentialBinding::STATE_REAUTH_REQUIRED, 1, 0]);
    $staleSecurityUpdate = $t03MigrationPdo->prepare(
        'UPDATE vpn_nodes SET api_token_encrypted=?,security_revision=security_revision+1 WHERE id=? AND security_revision=?'
    );
    $staleSecurityUpdate->execute(['stale-encrypted-token', 1, 0]);
    $afterRace = $t03MigrationPdo->query('SELECT base_url,api_token_encrypted,auth_state,security_revision FROM vpn_nodes WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    $assert(
        $firstSecurityUpdate->rowCount() === 1
        && $staleSecurityUpdate->rowCount() === 0
        && ($afterRace['base_url'] ?? '') === 'https://new.test/panel'
        && ($afterRace['api_token_encrypted'] ?? null) === null
        && ($afterRace['auth_state'] ?? '') === NodeCredentialBinding::STATE_REAUTH_REQUIRED
        && (int) ($afterRace['security_revision'] ?? 0) === 1,
        'T03 conditional security revision prevents a stale concurrent request from restoring cleared credentials',
    );
}

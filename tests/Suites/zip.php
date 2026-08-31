<?php

declare(strict_types=1);

use Vpn\Cabinet\Backup\BackupService;
use Vpn\Cabinet\Backup\PrivateOutputFile;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\SettingsService;
use Vpn\Cabinet\Database\SchemaComparator;
use Vpn\Cabinet\Domain\NewsMediaStorage;
use Vpn\Cabinet\Import\LegacyImportService;
use Vpn\Cabinet\Release\ReleaseIdentity;
use Vpn\Cabinet\Tests\Framework\TestContext;
use Vpn\Cabinet\Tests\Framework\TestSuite;
use Vpn\Cabinet\Tests\Support\LegacyReleaseFixture;
use Vpn\Cabinet\Tests\Support\Process;
use Vpn\Cabinet\Tests\Support\SignedUpdateFixture;
use Vpn\Cabinet\Tests\Support\TestDatabase;
use Vpn\Cabinet\Update\CanonicalJson;
use Vpn\Cabinet\Update\MaintenanceMode;
use Vpn\Cabinet\Update\UpdateService;
use Vpn\Cabinet\Update\UpdateValidationException;

return static function (TestSuite $suite): void {
    $configure = static function (array $fixture, array $overrides = []): void {
        Config::set('updates', array_replace([
            'max_zip_mb' => 16,
            'max_entries' => 2000,
            'max_file_mb' => 16,
            'max_uncompressed_mb' => 128,
            'max_compression_ratio' => 100,
            'max_manifest_bytes' => 1048576,
            'install_claim_seconds' => 900,
            'signature_clock_skew_seconds' => 300,
            'trust_level' => 'test',
            'keyring_path' => $fixture['keyring'],
        ], $overrides));
    };

    $installFixture = static function (TestContext $test, string $version, array $files, array $options = []) use ($configure): array {
        $root = $test->tempDir('vpn-update-root');
        mkdir($root . '/storage', 0700, true);
        mkdir($root . '/src', 0700, true);
        file_put_contents($root . '/VERSION', "0.3.42\n", LOCK_EX);
        file_put_contents($root . '/SCHEMA_VERSION', "0.3.61\n", LOCK_EX);
        file_put_contents($root . '/src/Existing.php', "<?php\nreturn 'old';\n", LOCK_EX);
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES ('owner','fixture','Owner','owner',1)");
        $fixture = SignedUpdateFixture::create($test, $files, $version, $options);
        $configure($fixture);
        return ['root' => $root, 'pdo' => $pdo, 'fixture' => $fixture];
    };

    $expectRejected = static function (
        TestContext $test,
        string $root,
        string $package,
        string $message,
        ?string $category = null,
    ): Throwable {
        $before = glob(sys_get_temp_dir() . '/vpn-update-payload-*') ?: [];
        sort($before, SORT_STRING);
        $exception = $test->expectException(
            RuntimeException::class,
            static fn () => (new UpdateService($root))->validateArchive($package),
            $message,
        );
        $after = glob(sys_get_temp_dir() . '/vpn-update-payload-*') ?: [];
        sort($after, SORT_STRING);
        $test->assertSame($before, $after, 'Rejected package left a staged payload temp file');
        if ($category !== null) {
            $test->assertTrue(
                $exception instanceof UpdateValidationException,
                'Expected categorized updater validation failure, got ' . $exception::class,
            );
            /** @var UpdateValidationException $exception */
            $test->assertSame($category, $exception->category(), 'Unexpected updater validation category');
        }
        return $exception;
    };

    $suite->test('T11-SIGNATURE trusted active key validates canonical manifest and payload digest', static function (TestContext $test) use ($configure): void {
        $fixture = SignedUpdateFixture::createValidSignedPackage($test, ['src/Fixture.php' => "<?php\nreturn true;\n"]);
        $configure($fixture);
        $manifest = (new UpdateService($test->tempDir('vpn-validator-root')))->validateArchive($fixture['package']);
        $test->assertSame('vpn-cabinet', $manifest['product']);
        $test->assertSame('9.9.9-test', $manifest['app_version']);
        $test->assertSame('0.3.61', $manifest['schema_version']);
    });

    $suite->test('REG-FINAL-03 production updater accepts only a production trust key', static function (TestContext $test) use ($configure): void {
        $fixture = SignedUpdateFixture::createValidSignedPackage(
            $test,
            ['src/Fixture.php' => "<?php\nreturn true;\n"],
            '0.4.0',
            ['trust_level' => 'production'],
        );
        $configure($fixture, ['trust_level' => 'production']);
        $manifest = (new UpdateService($test->tempDir('production-trust-root')))->validateArchive($fixture['package']);
        $test->assertSame('production', $manifest['trust_level']);
        $test->assertSame('v0.4.0-prod', $manifest['tag']);
    });

    foreach (['test', 'rc'] as $rejectedTrustLevel) {
        $suite->test('REG-FINAL-03 production updater rejects ' . $rejectedTrustLevel . ' publisher trust', static function (TestContext $test) use ($configure, $expectRejected, $rejectedTrustLevel): void {
            $fixture = SignedUpdateFixture::createValidSignedPackage(
                $test,
                ['src/Fixture.php' => "<?php\nreturn true;\n"],
                '0.4.0',
                ['trust_level' => $rejectedTrustLevel],
            );
            $configure($fixture, ['trust_level' => 'production']);
            $expectRejected(
                $test,
                $test->tempDir('rejected-' . $rejectedTrustLevel . '-trust-root'),
                $fixture['package'],
                'не разрешен в окружении production',
            );
        });
    }

    $suite->test('RB-02 signed manifest schema version must equal the latest packaged migration', static function (TestContext $test) use ($configure, $expectRejected): void {
        $migration = 'database/migrations/0.3.62_contract.sql';
        $fixture = SignedUpdateFixture::createValidSignedPackage(
            $test,
            [$migration => "-- fixture\nSELECT 1;\n"],
            '0.4.0',
            ['schema_version' => '0.3.63', 'migrations' => [$migration]],
        );
        $configure($fixture);
        $expectRejected(
            $test,
            $test->tempDir('rb02-schema-mismatch-root'),
            $fixture['package'],
            'Signed schema_version 0.3.63 не совпадает с latest package migration 0.3.62',
        );

        $unlisted = SignedUpdateFixture::createValidSignedPackage(
            $test,
            [$migration => "-- fixture\nSELECT 1;\n"],
            '0.4.0',
            ['schema_version' => '0.3.62'],
        );
        $configure($unlisted);
        $expectRejected(
            $test,
            $test->tempDir('rb02-unlisted-migration-root'),
            $unlisted['package'],
            'Manifest migrations не совпадают с canonical package migration set',
        );
    });

    $suite->test('T11-KEYRING public verification keys inside update paths are rejected', static function (TestContext $test) use ($configure): void {
        $fixture = SignedUpdateFixture::create($test, ['src/Fixture.php' => 'ok']);
        $root = $test->tempDir('vpn-validator-root');
        $inside = $root . '/update-keys.json';
        file_put_contents($inside, (string) file_get_contents($fixture['keyring']), LOCK_EX);
        $configure(['keyring' => $inside]);
        $test->expectException(RuntimeException::class, static fn () => (new UpdateService($root))->validateArchive($fixture['package']), 'вне update paths');
    });

    $suite->test('T11-STREAM maximum bound exact size digest and partial cleanup are independent', static function (TestContext $test): void {
        $directory = $test->tempDir('vpn-stream-entry');
        $archive = $directory . '/stream.zip';
        $contents = random_bytes(70000);
        $zip = new ZipArchive();
        if ($zip->open($archive, ZipArchive::CREATE | ZipArchive::EXCL) !== true || !$zip->addFromString('entry.bin', $contents) || !$zip->close()) {
            throw new RuntimeException('Cannot create streaming fixture');
        }
        if ($zip->open($archive) !== true) {
            throw new RuntimeException('Cannot reopen streaming fixture');
        }
        try {
            $method = new ReflectionMethod(UpdateService::class, 'streamEntryToFile');
            $service = new UpdateService($directory . '/root');

            $boundedTarget = $directory . '/bounded.bin';
            $test->expectException(
                RuntimeException::class,
                static fn () => $method->invoke($service, $zip, 'entry.bin', $boundedTarget, 1024, null),
                'превышает лимит',
            );
            $test->assertFalse(file_exists($boundedTarget), 'Limit failure left a partial file');

            $exactTarget = $directory . '/exact.bin';
            $test->expectException(
                RuntimeException::class,
                static fn () => $method->invoke($service, $zip, 'entry.bin', $exactTarget, 80000, strlen($contents) + 1),
                'не совпадает с manifest',
            );
            $test->assertFalse(file_exists($exactTarget), 'Exact-size failure left a partial file');

            $successTarget = $directory . '/success.bin';
            $streamed = $method->invoke($service, $zip, 'entry.bin', $successTarget, 80000, strlen($contents));
            $test->assertSame(strlen($contents), (int) $streamed['bytes']);
            $test->assertSame(hash('sha256', $contents), (string) $streamed['sha256']);
            $test->assertSame($contents, (string) file_get_contents($successTarget));
        } finally {
            $zip->close();
        }
    });

    $suite->test('T11-SIGNATURE unsigned package is rejected by the required envelope entries branch', static function (TestContext $test) use ($configure, $expectRejected): void {
        $root = $test->tempDir('vpn-validator-root');
        $unsigned = $test->tempDir('vpn-unsigned') . '/unsigned.zip';
        $zip = new ZipArchive();
        if ($zip->open($unsigned, ZipArchive::CREATE | ZipArchive::EXCL) !== true
            || !$zip->addFromString('release.json', '{}')
            || !$zip->addFromString('payload.zip', 'unsigned-payload')
            || !$zip->close()) {
            throw new RuntimeException('Cannot create unsigned package fixture');
        }
        $placeholder = SignedUpdateFixture::create($test, ['src/Fixture.php' => 'ok']);
        $configure($placeholder);
        $expectRejected($test, $root, $unsigned, 'отсутствующие или незаявленные entries');
    });

    $suite->test('T11-SIGNATURE wrong Ed25519 key reaches detached signature verification', static function (TestContext $test) use ($configure, $expectRejected): void {
        $root = $test->tempDir('vpn-validator-root');
        $trusted = SignedUpdateFixture::create($test, ['src/Fixture.php' => 'ok']);
        $wrong = SignedUpdateFixture::create($test, ['src/Fixture.php' => 'ok']);
        $manifest = $trusted['manifest'];
        $wrongFingerprint = \Vpn\Cabinet\Update\ReleaseSignature::fingerprint($wrong['public_key']);
        $manifest['signing_key_fingerprint'] = $wrongFingerprint;
        $manifest['build']['signing_key_fingerprint'] = $wrongFingerprint;
        SignedUpdateFixture::replaceManifestAndRebuildPackage($trusted, $manifest);
        $configure($wrong);
        $expectRejected(
            $test,
            $root,
            $trusted['package'],
            'Ed25519 подпись обновления недействительна',
            UpdateValidationException::SIGNATURE_INVALID,
        );
    });

    $suite->test('T11-SIGNATURE unknown key ID reaches keyring selection and fails closed', static function (TestContext $test) use ($configure, $expectRejected): void {
        $fixture = SignedUpdateFixture::create($test, ['src/Fixture.php' => 'ok']);
        $manifest = $fixture['manifest'];
        $manifest['signing_key_id'] = 'unknown-test-key';
        $manifest['build']['signing_key_id'] = 'unknown-test-key';
        SignedUpdateFixture::replaceManifestAndRebuildPackage($fixture, $manifest);
        $configure($fixture);
        $expectRejected($test, $test->tempDir('vpn-validator-root'), $fixture['package'], 'Неизвестный key ID');
    });

    $suite->test('T11-SIGNATURE modified envelope manifest reaches Ed25519 verification', static function (TestContext $test) use ($configure, $expectRejected): void {
        $fixture = SignedUpdateFixture::create($test, ['src/Fixture.php' => 'ok']);
        $manifest = $fixture['manifest'];
        $manifest['files']['src/Fixture.php']['mode'] = 0600;
        SignedUpdateFixture::tamperSignedEnvelopeManifest($fixture, $manifest);
        $configure($fixture);
        $expectRejected(
            $test,
            $test->tempDir('vpn-validator-root'),
            $fixture['package'],
            'Ed25519 подпись обновления недействительна',
            UpdateValidationException::SIGNATURE_INVALID,
        );
    });

    $suite->test('T11-MANIFEST stale envelope digest reaches manifest digest verification', static function (TestContext $test) use ($configure, $expectRejected): void {
        $fixture = SignedUpdateFixture::createValidSignedPackage($test, ['src/Fixture.php' => 'ok']);
        $manifest = $fixture['manifest'];
        $manifest['files']['src/Fixture.php']['mode'] = 0600;
        SignedUpdateFixture::replaceManifestWithoutEnvelopeRebuild($fixture, $manifest);
        $configure($fixture);
        $expectRejected(
            $test,
            $test->tempDir('vpn-validator-root'),
            $fixture['package'],
            'Manifest digest не соответствует canonical file manifest',
            UpdateValidationException::MANIFEST_DIGEST_MISMATCH,
        );
    });

    $suite->test('T11-MANIFEST trusted signed envelope differing from payload reaches manifest consistency check', static function (TestContext $test) use ($configure, $expectRejected): void {
        $fixture = SignedUpdateFixture::create($test, ['src/Fixture.php' => 'ok']);
        $manifest = $fixture['manifest'];
        $manifest['files']['src/Fixture.php']['mode'] = 0600;
        SignedUpdateFixture::replaceSignedEnvelopeManifest($fixture, $manifest);
        $configure($fixture);
        $expectRejected(
            $test,
            $test->tempDir('vpn-validator-root'),
            $fixture['package'],
            'Manifest в payload.zip не совпадает',
            UpdateValidationException::PAYLOAD_MANIFEST_MISMATCH,
        );
    });

    $suite->test('T11-PAYLOAD modified file with a newly signed archive reaches per-file SHA-256 verification', static function (TestContext $test) use ($configure, $expectRejected): void {
        $fixture = SignedUpdateFixture::create($test, ['src/Fixture.php' => 'original']);
        SignedUpdateFixture::replaceEntry($fixture['payload'], 'src/Fixture.php', 'modified', false);
        SignedUpdateFixture::resignPayload($fixture);
        $configure($fixture);
        $expectRejected($test, $test->tempDir('vpn-validator-root'), $fixture['package'], 'Не совпадает SHA-256 файла src/Fixture.php');
    });

    $suite->test('T11-DIGEST incorrect signed archive digest reaches payload digest comparison', static function (TestContext $test) use ($configure, $expectRejected): void {
        $fixture = SignedUpdateFixture::create($test, ['src/Fixture.php' => 'ok']);
        $fixture['release']['archive_sha256'] = str_repeat('0', 64);
        $fixture['release']['payload_sha256'] = str_repeat('0', 64);
        SignedUpdateFixture::resignEnvelope($fixture);
        $configure($fixture);
        $expectRejected(
            $test,
            $test->tempDir('vpn-validator-root'),
            $fixture['package'],
            'Archive digest payload.zip не совпадает',
            UpdateValidationException::PAYLOAD_DIGEST_MISMATCH,
        );
    });

    $suite->test('T11-PAYLOAD truncated but correctly signed payload reaches inner ZIP open check', static function (TestContext $test) use ($configure, $expectRejected): void {
        $fixture = SignedUpdateFixture::create($test, ['src/Fixture.php' => 'ok']);
        $payload = file_get_contents($fixture['payload']);
        if ($payload === false || file_put_contents($fixture['payload'], substr($payload, 0, max(1, intdiv(strlen($payload), 2))), LOCK_EX) === false) {
            throw new RuntimeException('Cannot truncate payload fixture');
        }
        SignedUpdateFixture::resignPayload($fixture);
        $configure($fixture);
        $expectRejected($test, $test->tempDir('vpn-validator-root'), $fixture['package'], 'Подписанный payload.zip поврежден');
    });

    $suite->test('T11-MANIFEST declared size smaller than actual reaches exact-size comparison', static function (TestContext $test) use ($configure, $expectRejected): void {
        $fixture = SignedUpdateFixture::create($test, ['src/Fixture.php' => 'actual-bytes']);
        $manifest = $fixture['manifest'];
        $manifest['files']['src/Fixture.php']['size'] = strlen('actual-bytes') - 1;
        SignedUpdateFixture::replaceManifestAndRebuildPackage($fixture, $manifest);
        $configure($fixture);
        $expectRejected(
            $test,
            $test->tempDir('vpn-validator-root'),
            $fixture['package'],
            'Размер ZIP entry не совпадает с manifest: src/Fixture.php',
            UpdateValidationException::PAYLOAD_SIZE_MISMATCH,
        );
    });

    $suite->test('T11-MANIFEST declared size larger than actual reaches exact-size comparison', static function (TestContext $test) use ($configure, $expectRejected): void {
        $fixture = SignedUpdateFixture::create($test, ['src/Fixture.php' => 'actual-bytes']);
        $manifest = $fixture['manifest'];
        $manifest['files']['src/Fixture.php']['size'] = strlen('actual-bytes') + 1;
        SignedUpdateFixture::replaceManifestAndRebuildPackage($fixture, $manifest);
        $configure($fixture);
        $expectRejected(
            $test,
            $test->tempDir('vpn-validator-root'),
            $fixture['package'],
            'Размер ZIP entry не совпадает с manifest: src/Fixture.php',
            UpdateValidationException::PAYLOAD_SIZE_MISMATCH,
        );
    });

    $suite->test('T11-MANIFEST legacy hash-only file spec is rejected explicitly', static function (TestContext $test) use ($configure, $expectRejected): void {
        $fixture = SignedUpdateFixture::create($test, ['src/Fixture.php' => 'actual-bytes']);
        $manifest = $fixture['manifest'];
        $manifest['files']['src/Fixture.php'] = $manifest['files']['src/Fixture.php']['sha256'];
        SignedUpdateFixture::replaceManifestAndRebuildPackage($fixture, $manifest);
        $configure($fixture);
        $expectRejected(
            $test,
            $test->tempDir('vpn-validator-root'),
            $fixture['package'],
            'Legacy hash-only file specification не поддерживается: src/Fixture.php',
            UpdateValidationException::UNSUPPORTED_LEGACY_PACKAGE,
        );

        $arrayFixture = SignedUpdateFixture::createValidSignedPackage($test, ['src/Fixture.php' => 'actual-bytes']);
        $arrayManifest = $arrayFixture['manifest'];
        unset(
            $arrayManifest['files']['src/Fixture.php']['size'],
            $arrayManifest['files']['src/Fixture.php']['mode'],
        );
        SignedUpdateFixture::replaceManifestAndRebuildPackage($arrayFixture, $arrayManifest);
        $configure($arrayFixture);
        $expectRejected(
            $test,
            $test->tempDir('vpn-validator-root'),
            $arrayFixture['package'],
            'Legacy hash-only file specification не поддерживается: src/Fixture.php',
            UpdateValidationException::UNSUPPORTED_LEGACY_PACKAGE,
        );
    });

    $suite->test('T11-SIGNATURE revoked retired and not-yet-active keys reach lifecycle checks', static function (TestContext $test) use ($configure, $expectRejected): void {
        $root = $test->tempDir('vpn-validator-root');

        $revoked = SignedUpdateFixture::create($test, ['src/Fixture.php' => 'ok'], '9.9.9-test', ['revoked_at' => gmdate(DATE_ATOM)]);
        $configure($revoked);
        $expectRejected($test, $root, $revoked['package'], 'отозван');

        $retired = SignedUpdateFixture::create($test, ['src/Fixture.php' => 'ok'], '9.9.9-test', [
            'issued_at' => '2026-08-15T00:00:00Z',
            'retired_at' => '2026-08-01T00:00:00Z',
        ]);
        $configure($retired);
        $expectRejected($test, $root, $retired['package'], 'ротации');

        $backdatedRetired = SignedUpdateFixture::create($test, ['src/Fixture.php' => 'ok'], '9.9.9-test', [
            'issued_at' => gmdate(DATE_ATOM, time() - 172800),
            'retired_at' => gmdate(DATE_ATOM, time() - 86400),
        ]);
        $configure($backdatedRetired);
        $expectRejected($test, $root, $backdatedRetired['package'], 'ротации');

        $notActive = SignedUpdateFixture::create($test, ['src/Fixture.php' => 'ok'], '9.9.9-test', [
            'active_from' => gmdate(DATE_ATOM, time() + 3600),
        ]);
        $configure($notActive);
        $expectRejected($test, $root, $notActive['package'], 'еще не действовал');
    });

    $suite->test('T11-ZIP traversal absolute backslash forbidden and case-duplicate paths are rejected', static function (TestContext $test) use ($configure): void {
        $root = $test->tempDir('vpn-validator-root');
        foreach (['../escape.php', '/absolute.php', 'C:/windows.php', '..\\escape.php', 'storage/runtime.php', '.env', '.env.example', 'public/uploads/user.bin'] as $unsafe) {
            $fixture = SignedUpdateFixture::create($test, [$unsafe => 'malicious']);
            $configure($fixture);
            $test->expectException(RuntimeException::class, static fn () => (new UpdateService($root))->validateArchive($fixture['package']));
        }
        $duplicate = SignedUpdateFixture::create($test, ['src/Case.php' => 'one', 'src/case.php' => 'two']);
        $configure($duplicate);
        $test->expectException(RuntimeException::class, static fn () => (new UpdateService($root))->validateArchive($duplicate['package']), 'Дублирующийся');
    });

    $suite->test('T11-ZIP symlink entry is rejected before staging', static function (TestContext $test) use ($configure): void {
        $fixture = SignedUpdateFixture::create($test, ['src/link.php' => '../outside']);
        $payload = new ZipArchive();
        if ($payload->open($fixture['payload']) !== true || !$payload->setExternalAttributesName('src/link.php', ZipArchive::OPSYS_UNIX, 0120777 << 16) || !$payload->close()) {
            throw new RuntimeException('Cannot create symlink ZIP fixture');
        }
        SignedUpdateFixture::resignPayload($fixture);
        $configure($fixture);
        $test->expectException(
            RuntimeException::class,
            static fn () => (new UpdateService($test->tempDir('vpn-validator-root')))->validateArchive($fixture['package']),
            'symlink',
        );
    });

    $suite->test('T11-ZIP entry individual total and compression-ratio budgets reject limit-plus-one corpus', static function (TestContext $test) use ($configure): void {
        $root = $test->tempDir('vpn-validator-root');

        $individual = SignedUpdateFixture::create($test, ['resources/large.bin' => random_bytes(1024 * 1024 + 1)]);
        $configure($individual, ['max_file_mb' => 1, 'max_uncompressed_mb' => 8, 'max_compression_ratio' => 200]);
        $test->expectException(RuntimeException::class, static fn () => (new UpdateService($root))->validateArchive($individual['package']), 'individual');

        $total = SignedUpdateFixture::create($test, [
            'resources/a.bin' => random_bytes(700000),
            'resources/b.bin' => random_bytes(700000),
        ]);
        $configure($total, ['max_file_mb' => 2, 'max_uncompressed_mb' => 1, 'max_compression_ratio' => 200]);
        $test->expectException(RuntimeException::class, static fn () => (new UpdateService($root))->validateArchive($total['package']), 'total');

        $ratio = SignedUpdateFixture::create($test, ['resources/compressible.txt' => str_repeat('A', 512 * 1024)]);
        $configure($ratio, ['max_file_mb' => 2, 'max_uncompressed_mb' => 4, 'max_compression_ratio' => 2]);
        $test->expectException(RuntimeException::class, static fn () => (new UpdateService($root))->validateArchive($ratio['package']), 'compression ratio');

        $entries = SignedUpdateFixture::create($test, ['src/A.php' => 'a', 'src/B.php' => 'b']);
        $configure($entries, ['max_entries' => 3]);
        $test->expectException(RuntimeException::class, static fn () => (new UpdateService($root))->validateArchive($entries['package']), 'entry count');
    });

    $suite->test('T11-ZIP signed package exceeding maximum upload size is rejected before staging', static function (TestContext $test) use ($configure, $expectRejected): void {
        $fixture = SignedUpdateFixture::create($test, ['resources/package-limit.bin' => random_bytes(1024 * 1024 + 65536)]);
        $configure($fixture, ['max_zip_mb' => 1, 'max_file_mb' => 2, 'max_uncompressed_mb' => 4, 'max_compression_ratio' => 200]);
        $test->assertTrue((int) filesize($fixture['package']) > 1024 * 1024, 'Oversized package fixture did not exceed max_zip_mb');
        $expectRejected(
            $test,
            $test->tempDir('vpn-validator-root'),
            $fixture['package'],
            'Размер signed update package превышает лимит',
            UpdateValidationException::PACKAGE_TOO_LARGE,
        );
    });

    $suite->test('T11-BUILDER rejects source symlink and leaves no release artifact', static function (TestContext $test): void {
        if (!function_exists('symlink')) {
            throw new \Vpn\Cabinet\Tests\Framework\SkipTest('Required symlink function is unavailable.');
        }
        $test->requireExtension('sodium');
        $directory = $test->tempDir('vpn-zip-builder');
        $source = $directory . '/source';
        $outputDirectory = $directory . '/release';
        mkdir($source . '/src', 0700, true);
        mkdir($outputDirectory, 0700, true);
        file_put_contents($source . '/VERSION', "9.9.9\n", LOCK_EX);
        file_put_contents($source . '/SCHEMA_VERSION', "0.3.61\n", LOCK_EX);
        $outside = $directory . '/outside-marker.txt';
        file_put_contents($outside, 'outside-secret-marker', LOCK_EX);
        if (!symlink($outside, $source . '/src/leak.txt')) {
            throw new RuntimeException('Cannot create symlink fixture.');
        }
        $key = $directory . '/signing.key';
        file_put_contents($key, base64_encode(random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES)), LOCK_EX);
        chmod($key, 0600);
        $output = $outputDirectory . '/update.zip';
        $result = Process::run(
            [PHP_BINARY, BASE_PATH . '/bin/make-update.php', $source, $output, '0.3.42', 'test-key', $key],
            ['VPN_CABINET_RELEASE_TEST_MODE' => '1'],
        );
        $test->assertTrue($result['exit_code'] !== 0, 'Update builder accepted a source symlink');
        $test->assertFalse(is_file($output), 'Rejected symlink build left a release archive');
        $test->assertTrue(!str_contains($result['stdout'] . $result['stderr'], 'outside-secret-marker'), 'Builder leaked outside file contents');
    });

    $suite->test('T11-BUILDER publishes a self-validating signed package from canonical source bytes', static function (TestContext $test) use ($configure): void {
        $test->requireExtension('sodium');
        $directory = $test->tempDir('vpn-zip-builder-valid');
        $source = $directory . '/source';
        $outputDirectory = $directory . '/release';
        mkdir($source . '/src', 0700, true);
        mkdir($source . '/database/migrations', 0700, true);
        mkdir($outputDirectory, 0700, true);
        file_put_contents($source . '/VERSION', "9.9.8\n", LOCK_EX);
        file_put_contents($source . '/SCHEMA_VERSION', "0.3.61\n", LOCK_EX);
        file_put_contents($source . '/src/BuilderFixture.php', "<?php\nreturn true;\n", LOCK_EX);
        file_put_contents($source . '/database/migrations/0.3.61_fixture.sql', "-- fixture\nSELECT 1;\n", LOCK_EX);
        $seed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
        $key = $directory . '/signing.key';
        file_put_contents($key, base64_encode($seed), LOCK_EX);
        chmod($key, 0600);
        $output = $outputDirectory . '/update.zip';
        $result = Process::run(
            [PHP_BINARY, BASE_PATH . '/bin/make-update.php', $source, $output, '0.3.42', 'builder-test-key', $key],
            ['VPN_CABINET_RELEASE_TEST_MODE' => '1'],
        );
        $test->assertSame(0, $result['exit_code'], 'Builder failed: ' . trim($result['stderr']));
        $test->assertTrue(is_file($output));

        $keypair = sodium_crypto_sign_seed_keypair($seed);
        $keyring = $directory . '/keyring.json';
        file_put_contents($keyring, CanonicalJson::encode([
            'product' => 'vpn-cabinet',
            'keys' => [[
                'key_id' => 'builder-test-key',
                'trust_level' => 'test',
                'public_key' => 'base64:' . base64_encode(sodium_crypto_sign_publickey($keypair)),
                'active_from' => '2026-01-01T00:00:00Z',
                'retired_at' => null,
                'revoked_at' => null,
            ]],
        ]), LOCK_EX);
        $configure(['keyring' => $keyring]);
        $manifest = (new UpdateService($test->tempDir('vpn-validator-root')))->validateArchive($output);
        $test->assertSame('9.9.8', (string) $manifest['app_version']);
        $test->assertSame('0.3.61', (string) $manifest['schema_version']);
        $test->assertSame((string) $manifest['manifest_digest'], (string) $manifest['build']['manifest_digest']);
        $test->assertSame(['database/migrations/0.3.61_fixture.sql'], $manifest['migrations']);
        $test->assertTrue(isset($manifest['files'][ReleaseIdentity::METADATA_FILE]));
        $test->assertTrue(isset($manifest['files']['src/BuilderFixture.php']));
    });

    $suite->test('RB-02 builder rejects migrations above or below the declared schema ceiling', static function (TestContext $test): void {
        $test->requireExtension('sodium');
        $directory = $test->tempDir('rb02-builder-reject');
        $key = $directory . '/signing.key';
        file_put_contents($key, base64_encode(random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES)), LOCK_EX);
        chmod($key, 0600);

        foreach ([
            ['declared' => '0.3.61', 'migration' => '0.3.62', 'message' => 'Migration новее SCHEMA_VERSION'],
            ['declared' => '0.3.62', 'migration' => '0.3.61', 'message' => 'SCHEMA_VERSION 0.3.62 не совпадает с latest migration 0.3.61'],
        ] as $index => $case) {
            $source = $directory . '/source-' . $index;
            $outputDirectory = $directory . '/release-' . $index;
            mkdir($source . '/database/migrations', 0700, true);
            mkdir($outputDirectory, 0700, true);
            file_put_contents($source . '/VERSION', "0.4.0\n", LOCK_EX);
            file_put_contents($source . '/SCHEMA_VERSION', $case['declared'] . "\n", LOCK_EX);
            file_put_contents(
                $source . '/database/migrations/' . $case['migration'] . '_fixture.sql',
                "-- fixture\nSELECT 1;\n",
                LOCK_EX,
            );
            $output = $outputDirectory . '/update.zip';
            $result = Process::run([
                PHP_BINARY,
                BASE_PATH . '/bin/make-update.php',
                $source,
                $output,
                '0.3.42',
                'rb02-builder-key',
                $key,
            ], ['VPN_CABINET_RELEASE_TEST_MODE' => '1']);
            $test->assertTrue($result['exit_code'] !== 0, 'Builder accepted inconsistent schema/migration case ' . $index);
            $test->assertContains($case['message'], $result['stderr']);
            $test->assertFalse(is_file($output), 'Rejected builder case published an artifact');
        }
    });

    $suite->test('UPGRADE-REAL-0.3.42-SQLITE signed production path preserves data and reaches exact latest schema', static function (TestContext $test) use ($configure): void {
        $test->requireExtension('sodium');
        $fixtureProvenance = LegacyReleaseFixture::verifyFixtures();
        $test->assertSame(4, count($fixtureProvenance));
        $sourceArchive = trim((string) getenv('TEST_LEGACY_RELEASE_ARCHIVE'));
        if ($sourceArchive !== '') {
            $test->assertSame(
                $fixtureProvenance,
                LegacyReleaseFixture::verifyArchive($sourceArchive),
                'Immutable legacy fixtures differ from the original release archive',
            );
        }
        $directory = $test->tempDir('rb02-official-package');
        $outputDirectory = $directory . '/release';
        mkdir($outputDirectory, 0700, true);
        $seed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
        $key = $directory . '/signing.key';
        file_put_contents($key, base64_encode($seed), LOCK_EX);
        chmod($key, 0600);
        $output = $outputDirectory . '/vpn-cabinet-update-0.4.0.zip';
        $result = Process::run(
            [
                PHP_BINARY,
                BASE_PATH . '/bin/make-update.php',
                BASE_PATH,
                $output,
                '0.3.42',
                'rb02-test-release-key',
                $key,
            ],
            ['SOURCE_DATE_EPOCH' => '1787932800', 'VPN_CABINET_RELEASE_TEST_MODE' => '1'],
            120,
        );
        $test->assertSame(0, $result['exit_code'], 'Canonical builder failed: ' . trim($result['stderr']));
        $test->assertContains('App 0.4.0; schema 0.3.62;', $result['stdout']);

        $keypair = sodium_crypto_sign_seed_keypair($seed);
        $keyring = $directory . '/keyring.json';
        file_put_contents($keyring, CanonicalJson::encode([
            'product' => 'vpn-cabinet',
            'keys' => [[
                'key_id' => 'rb02-test-release-key',
                'trust_level' => 'test',
                'public_key' => 'base64:' . base64_encode(sodium_crypto_sign_publickey($keypair)),
                'active_from' => '2026-01-01T00:00:00Z',
                'retired_at' => null,
                'revoked_at' => null,
            ]],
        ]), LOCK_EX);
        $configure(['keyring' => $keyring]);
        $service = new UpdateService($test->tempDir('rb02-validation-root'));
        $manifest = $service->validateArchive($output);
        $test->assertSame('0.4.0', (string) $manifest['app_version']);
        $test->assertSame('0.3.62', (string) $manifest['schema_version']);
        $test->assertTrue(in_array('database/migrations/0.3.62_broadcast_delivery_leases.sql', $manifest['migrations'], true));

        $tail = [];
        foreach ($manifest['migrations'] as $migration) {
            if (preg_match('#^database/migrations/0\.3\.(\d+)_#D', (string) $migration, $matches) === 1) {
                $patch = (int) $matches[1];
                if ($patch >= 43) {
                    $tail[] = '0.3.' . $patch;
                }
            }
        }
        $expectedTail = array_map(static fn (int $patch): string => '0.3.' . $patch, range(43, 62));
        $test->assertSame($expectedTail, $tail, 'Release migration tail from 0.3.42 is not contiguous/unambiguous');

        $root = $test->tempDir('rb02-upgrade-root');
        mkdir($root . '/database', 0700, true);
        mkdir($root . '/storage', 0700, true);
        file_put_contents($root . '/VERSION', "0.3.42\n", LOCK_EX);
        file_put_contents($root . '/SCHEMA_VERSION', "0.3.42\n", LOCK_EX);
        copy(BASE_PATH . '/tests/Fixtures/releases/0.3.42/schema.sql', $root . '/database/schema.sql');
        copy(BASE_PATH . '/tests/Fixtures/releases/0.3.42/schema.sqlite.sql', $root . '/database/schema.sqlite.sql');

        $pdo = TestDatabase::sqliteFromSchema(
            $test,
            BASE_PATH . '/tests/Fixtures/releases/0.3.42/schema.sqlite.sql',
            BASE_PATH . '/tests/Fixtures/releases/0.3.42/seed.sqlite.sql',
        );
        $pdo->exec("INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES ('owner','fixture','Owner','owner',1)");
        $pdo->exec("INSERT INTO users (telegram_id,username,first_name) VALUES (903420001,'upgrade_real','Upgrade Real')");
        $pdo->exec("INSERT INTO orders (public_id,user_id,plan_id,provider,amount,currency,status,idempotency_key,paid_at) VALUES ('upgrade-real-order',1,1,'yookassa',299,'RUB','paid','upgrade-real-idempotency','2026-08-31 10:00:00')");
        $pdo->exec("INSERT INTO subscriptions (user_id,plan_id,source_order_id,status,subscription_token,device_limit,traffic_gb,starts_at,expires_at) VALUES (1,1,1,'active','upgrade-real-token',1,0,'2026-08-31 10:00:00','2026-09-30 10:00:00')");
        $configure(['keyring' => $keyring]);
        $updateId = (new UpdateService($root))->installPackage(1, $output, basename($output));

        $test->assertSame('0.4.0', trim((string) file_get_contents($root . '/VERSION')));
        $test->assertSame('0.3.62', trim((string) file_get_contents($root . '/SCHEMA_VERSION')));
        $row = $pdo->query('SELECT version,status,phase,recovery_state FROM app_updates WHERE id=' . $updateId)->fetch(PDO::FETCH_ASSOC);
        $test->assertSame('0.4.0', (string) $row['version']);
        $test->assertSame('installed', (string) $row['status']);
        $test->assertSame('installed', (string) $row['phase']);
        $test->assertSame('none', (string) $row['recovery_state']);
        $test->assertFalse((new MaintenanceMode($root))->isEnabled(), 'Successful real-release upgrade left maintenance enabled');
        $test->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM update_install_claims')->fetchColumn());
        $test->assertSame([], $pdo->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC));
        $test->assertSame('ok', (string) $pdo->query('PRAGMA integrity_check')->fetchColumn());
        $test->assertSame(92, (int) $pdo->query(
            "SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'"
        )->fetchColumn());
        $businessRow = $pdo->query(
            "SELECT u.telegram_id,o.public_id,o.amount,o.currency,s.subscription_token,s.status
             FROM users u JOIN orders o ON o.user_id=u.id JOIN subscriptions s ON s.source_order_id=o.id
             WHERE u.telegram_id=903420001"
        )->fetch(PDO::FETCH_ASSOC);
        $test->assertSame('upgrade-real-order', (string) $businessRow['public_id']);
        $test->assertSame('299', (string) $businessRow['amount']);
        $test->assertSame('RUB', (string) $businessRow['currency']);
        $test->assertSame('upgrade-real-token', (string) $businessRow['subscription_token']);
        $test->assertSame('active', (string) $businessRow['status']);

        $fresh = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $fresh->exec('PRAGMA foreign_keys=ON');
        $fresh->exec((string) file_get_contents(BASE_PATH . '/database/schema.sqlite.sql'));
        $test->assertSame(
            [],
            SchemaComparator::differences(SchemaComparator::capture($pdo), SchemaComparator::capture($fresh)),
            'Real-release updater result differs from canonical 0.3.62 schema',
        );
        $broadcastColumns = array_column($pdo->query('PRAGMA table_info(broadcast_deliveries)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        foreach (['delivery_state', 'attempt_count', 'lease_token', 'lease_until', 'processing_started_at', 'last_error'] as $column) {
            $test->assertTrue(in_array($column, $broadcastColumns, true), 'Official package missed 0.3.62 column ' . $column);
        }
        $test->assertSame(
            1,
            (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='index' AND name='idx_broadcast_delivery_claim'")->fetchColumn(),
        );
    });

    $suite->test('UPGRADE-REAL-0.3.42-RECOVERY faults never claim rollback after the DB phase starts', static function (TestContext $test) use ($configure): void {
        $test->requireExtension('sodium');
        LegacyReleaseFixture::verifyFixtures();
        $directory = $test->tempDir('upgrade-real-recovery');
        $seed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
        $key = $directory . '/signing.key';
        file_put_contents($key, base64_encode($seed), LOCK_EX);
        chmod($key, 0600);
        $package = $directory . '/vpn-cabinet-update-0.4.0.zip';
        $build = Process::run(
            [
                PHP_BINARY,
                BASE_PATH . '/bin/make-update.php',
                BASE_PATH,
                $package,
                '0.3.42',
                'upgrade-real-recovery-key',
                $key,
            ],
            ['SOURCE_DATE_EPOCH' => '1787932800', 'VPN_CABINET_RELEASE_TEST_MODE' => '1'],
            120,
        );
        $test->assertSame(0, $build['exit_code'], 'Recovery package builder failed: ' . trim($build['stderr']));
        $keyring = $directory . '/keyring.json';
        $keypair = sodium_crypto_sign_seed_keypair($seed);
        file_put_contents($keyring, CanonicalJson::encode([
            'product' => 'vpn-cabinet',
            'keys' => [[
                'key_id' => 'upgrade-real-recovery-key',
                'trust_level' => 'test',
                'public_key' => 'base64:' . base64_encode(sodium_crypto_sign_publickey($keypair)),
                'active_from' => '2026-01-01T00:00:00Z',
                'retired_at' => null,
                'revoked_at' => null,
            ]],
        ]), LOCK_EX);

        $faultPoints = [
            'before_migration:0.3.43_rbac_deny_default.sql',
            'after_migration_applied:0.3.48_economic_actions.sql',
            'before_migration:0.3.61_schema_parity_repair.sql',
            'after_schema_index_drop:idx_bot_menu_order',
            'after_migrations_complete',
        ];
        foreach ($faultPoints as $index => $faultPoint) {
            $root = $test->tempDir('upgrade-real-recovery-root-' . $index);
            mkdir($root . '/database', 0700, true);
            mkdir($root . '/storage', 0700, true);
            file_put_contents($root . '/VERSION', "0.3.42\n", LOCK_EX);
            file_put_contents($root . '/SCHEMA_VERSION', "0.3.42\n", LOCK_EX);
            copy(LegacyReleaseFixture::directory() . '/schema.sql', $root . '/database/schema.sql');
            copy(LegacyReleaseFixture::directory() . '/schema.sqlite.sql', $root . '/database/schema.sqlite.sql');
            $pdo = TestDatabase::sqliteFromSchema(
                $test,
                LegacyReleaseFixture::directory() . '/schema.sqlite.sql',
                LegacyReleaseFixture::directory() . '/seed.sqlite.sql',
            );
            $pdo->exec("INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES ('owner','fixture','Owner','owner',1)");
            $pdo->exec("INSERT INTO users (telegram_id,username,first_name) VALUES (903421000,'recovery','Recovery')");
            $configure(['keyring' => $keyring]);
            $visited = [];
            $service = new UpdateService($root, static function (string $point) use ($faultPoint, &$visited): void {
                $visited[] = $point;
                if ($point === $faultPoint) {
                    throw new RuntimeException('fault:' . $point);
                }
            });
            $exception = $test->expectException(
                RuntimeException::class,
                static fn () => $service->installPackage(1, $package, basename($package)),
                'manual recovery',
            );
            $test->assertContains('fault:' . $faultPoint, $exception->getMessage());
            $test->assertTrue(in_array($faultPoint, $visited, true), 'Fault point was not reached: ' . $faultPoint);
            $row = $pdo->query(
                'SELECT status,phase,recovery_state,recovery_artifact FROM app_updates ORDER BY id DESC LIMIT 1'
            )->fetch(PDO::FETCH_ASSOC);
            $test->assertSame('failed', (string) $row['status']);
            $test->assertSame('manual_recovery_required', (string) $row['recovery_state']);
            $test->assertTrue((string) $row['phase'] !== 'rolled_back');
            $test->assertContains('"phase"', (string) $row['recovery_artifact']);
            $test->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM update_install_claims')->fetchColumn());
            $test->assertTrue((new MaintenanceMode($root))->isEnabled());
            $test->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM users WHERE telegram_id=903421000')->fetchColumn());
            if ($faultPoint === 'after_schema_index_drop:idx_bot_menu_order') {
                $indexSql = (string) $pdo->query(
                    "SELECT sql FROM sqlite_master WHERE type='index' AND name='idx_bot_menu_order'"
                )->fetchColumn();
                $test->assertContains('row_number', $indexSql);
                $test->assertFalse(str_contains($indexSql, '`row_number`'), 'Failed index repair was not rolled back atomically');
            }
        }
    });

    $suite->test('REG-03 canonical VERSION and SCHEMA_VERSION drive runtime identity without source literals', static function (TestContext $test): void {
        $identity = ReleaseIdentity::current();
        $test->assertSame(trim((string) file_get_contents(BASE_PATH . '/VERSION')), $identity->appVersion());
        $test->assertSame(trim((string) file_get_contents(BASE_PATH . '/SCHEMA_VERSION')), $identity->schemaVersion());
        $test->assertSame('VPN-Cabinet/' . $identity->appVersion(), $identity->userAgent());
        $metadata = $identity->summary();
        $test->assertSame($identity->appVersion(), (string) $metadata['app_version']);
        $test->assertSame($identity->schemaVersion(), (string) $metadata['schema_version']);
        foreach ([
            BASE_PATH . '/src/Payment/SberUsdtPricingService.php',
            BASE_PATH . '/src/Vpn/SubscriptionService.php',
            BASE_PATH . '/src/Vpn/ThreeXUiClient.php',
        ] as $sourceFile) {
            $source = (string) file_get_contents($sourceFile);
            $test->assertFalse(preg_match('/VPN-Cabinet(?:-[A-Za-z-]+)?\/\d+\.\d+/D', $source) === 1, 'Hardcoded release User-Agent in ' . basename($sourceFile));
        }
        foreach ([
            BASE_PATH . '/views/layouts/admin.php',
            BASE_PATH . '/views/layouts/admin-auth.php',
            BASE_PATH . '/views/layouts/app.php',
            BASE_PATH . '/views/layouts/subscription.php',
            BASE_PATH . '/views/admin/backups.php',
        ] as $viewFile) {
            $source = (string) file_get_contents($viewFile);
            $test->assertFalse(str_contains($source, "file_get_contents(BASE_PATH . '/VERSION')"), 'UI bypasses ReleaseIdentity in ' . basename($viewFile));
        }
    });

    $suite->test('REG-03 malformed canonical app version is rejected before updater mutation', static function (TestContext $test) use ($configure): void {
        $fixture = SignedUpdateFixture::create($test, ['src/Fixture.php' => 'ok']);
        $manifest = $fixture['manifest'];
        $manifest['app_version'] = 'not-a-version';
        SignedUpdateFixture::replaceManifest($fixture, $manifest, true);
        $configure($fixture);
        $test->expectException(
            RuntimeException::class,
            static fn () => (new UpdateService($test->tempDir('reg03-malformed-root')))->validateArchive($fixture['package']),
            'Некорректный app_version',
        );
    });

    $suite->test('REG-03 package metadata mismatch is rejected even when package is re-signed', static function (TestContext $test) use ($configure): void {
        $fixture = SignedUpdateFixture::create($test, ['src/Fixture.php' => 'ok']);
        $metadata = $fixture['manifest']['build'];
        $metadata['git_state'] = 'dirty';
        SignedUpdateFixture::replacePayloadBuildMetadataAndResign($fixture, $metadata);
        $configure($fixture);
        $test->expectException(
            RuntimeException::class,
            static fn () => (new UpdateService($test->tempDir('reg03-metadata-root')))->validateArchive($fixture['package']),
            'Package release metadata не совпадает',
        );
    });

    $suite->test('REG-03 schema newer does not permit an older app release past anti-rollback', static function (TestContext $test) use ($installFixture): void {
        $setup = $installFixture(
            $test,
            '0.3.41',
            ['src/Existing.php' => 'older-app-newer-schema'],
            ['schema_version' => '9.9.9'],
        );
        $exception = $test->expectException(
            RuntimeException::class,
            static fn () => (new UpdateService($setup['root']))->installPackage(1, $setup['fixture']['package']),
            'Anti-rollback',
        );
        $test->assertTrue($exception instanceof UpdateValidationException);
        /** @var UpdateValidationException $exception */
        $test->assertSame(UpdateValidationException::ANTI_ROLLBACK, $exception->category());
        $test->assertSame('0.3.42', trim((string) file_get_contents($setup['root'] . '/VERSION')));
        $test->assertSame('0.3.61', trim((string) file_get_contents($setup['root'] . '/SCHEMA_VERSION')));
        $test->assertSame(0, (int) $setup['pdo']->query('SELECT COUNT(*) FROM app_updates')->fetchColumn());
    });

    $suite->test('RB-02 anti-rollback allows 0.3.x app and 0.3.61 schema to advance to 0.4.0 and 0.3.62', static function (TestContext $test) use ($installFixture): void {
        $setup = $installFixture(
            $test,
            '0.4.0',
            ['src/Existing.php' => "<?php\nreturn 'rb02-upgraded';\n"],
            ['schema_version' => '0.3.62'],
        );
        $updateId = (new UpdateService($setup['root']))->installPackage(1, $setup['fixture']['package']);
        $test->assertTrue($updateId > 0);
        $test->assertSame('0.4.0', trim((string) file_get_contents($setup['root'] . '/VERSION')));
        $test->assertSame('0.3.62', trim((string) file_get_contents($setup['root'] . '/SCHEMA_VERSION')));
        $test->assertSame('installed', (string) $setup['pdo']->query('SELECT status FROM app_updates WHERE id=' . $updateId)->fetchColumn());
    });

    $suite->test('RB-02 anti-rollback rejects a package schema below the installed schema', static function (TestContext $test) use ($installFixture): void {
        $setup = $installFixture(
            $test,
            '0.4.0',
            ['src/Existing.php' => "<?php\nreturn 'schema-downgrade';\n"],
            ['schema_version' => '0.3.60'],
        );
        $exception = $test->expectException(
            RuntimeException::class,
            static fn () => (new UpdateService($setup['root']))->installPackage(1, $setup['fixture']['package']),
            'Schema rollback запрещен',
        );
        $test->assertTrue($exception instanceof UpdateValidationException);
        /** @var UpdateValidationException $exception */
        $test->assertSame(UpdateValidationException::ANTI_ROLLBACK, $exception->category());
        $test->assertSame('0.3.42', trim((string) file_get_contents($setup['root'] . '/VERSION')));
        $test->assertSame('0.3.61', trim((string) file_get_contents($setup['root'] . '/SCHEMA_VERSION')));
        $test->assertSame(0, (int) $setup['pdo']->query('SELECT COUNT(*) FROM app_updates')->fetchColumn());
    });

    $suite->test('T11-INSTALL positive signed package reaches validation staging install replay and downgrade branches', static function (TestContext $test) use ($installFixture, $configure): void {
        $setup = $installFixture($test, '9.9.1', ['src/Existing.php' => "<?php\nreturn 'new';\n"]);
        $visited = [];
        $service = new UpdateService($setup['root'], static function (string $point) use (&$visited): void {
            $visited[] = $point;
        });
        $updateId = $service->installPackage(1, $setup['fixture']['package']);
        $row = $setup['pdo']->query('SELECT * FROM app_updates WHERE id=' . $updateId)->fetch(PDO::FETCH_ASSOC);
        foreach ([
            'manifest_parsed',
            'payload_digest_verified',
            'publisher_signature_verified',
            'package_validated',
            'signature_verified',
            'after_claimed',
            'after_archive_stored',
            'after_staged',
            'after_backup_verified',
            'after_maintenance_enabled',
            'after_files_committed',
            'after_smoke_passed',
            'after_installed_pending_release',
            'after_maintenance_disabled',
        ] as $point) {
            $test->assertTrue(in_array($point, $visited, true), 'Positive package did not reach ' . $point);
        }
        $test->assertSame('installed', (string) $row['status']);
        $test->assertSame('installed', (string) $row['phase']);
        $test->assertSame('test-release-key', (string) $row['release_key_id']);
        $test->assertSame((string) $setup['fixture']['release']['archive_sha256'], (string) $row['payload_sha256']);
        $test->assertSame(
            CanonicalJson::encode($setup['fixture']['manifest']),
            CanonicalJson::encode(json_decode((string) $row['manifest'], true, 128, JSON_THROW_ON_ERROR)),
        );
        $test->assertSame('none', (string) $row['recovery_state']);
        $test->assertTrue(is_file((string) $row['backup_path']), 'Verified backup artifact is missing');
        $test->assertSame(0, ((int) fileperms((string) $row['backup_path'])) & 0077, 'Backup permissions are not private');
        $test->assertSame('9.9.1', trim((string) file_get_contents($setup['root'] . '/VERSION')));
        $test->assertContains("return 'new'", (string) file_get_contents($setup['root'] . '/src/Existing.php'));
        $test->assertSame(0, (int) $setup['pdo']->query('SELECT COUNT(*) FROM update_install_claims')->fetchColumn());
        $test->assertFalse((new MaintenanceMode($setup['root']))->isEnabled());
        $test->assertSame([], glob($setup['root'] . '/storage/updates/staged/*') ?: [], 'Installed release left staged files');

        $before = (int) $setup['pdo']->query('SELECT COUNT(*) FROM app_updates')->fetchColumn();
        $test->expectException(RuntimeException::class, static fn () => $service->installPackage(1, $setup['fixture']['package']), 'Anti-rollback');
        $test->assertSame($before, (int) $setup['pdo']->query('SELECT COUNT(*) FROM app_updates')->fetchColumn());

        $downgrade = SignedUpdateFixture::create($test, ['src/Existing.php' => 'older'], '9.9.0');
        $configure($downgrade);
        $test->expectException(RuntimeException::class, static fn () => $service->installPackage(1, $downgrade['package']), 'Anti-rollback');
        $test->assertSame($before, (int) $setup['pdo']->query('SELECT COUNT(*) FROM app_updates')->fetchColumn());
    });

    $suite->test('T11-LOCK OS flock and active DB claim block a second install before update side effects', static function (TestContext $test) use ($installFixture): void {
        $setup = $installFixture($test, '9.9.2', ['src/Existing.php' => 'new']);
        $lockPath = $setup['root'] . '/storage/update-install.lock';
        $handle = fopen($lockPath, 'c+b');
        if ($handle === false || !flock($handle, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Cannot hold OS lock fixture');
        }
        try {
            $test->expectException(RuntimeException::class, static fn () => (new UpdateService($setup['root']))->installPackage(1, $setup['fixture']['package']), 'update_in_progress');
            $test->assertSame(0, (int) $setup['pdo']->query('SELECT COUNT(*) FROM app_updates')->fetchColumn());
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        $setup['pdo']->prepare(
            'INSERT INTO update_install_claims (lock_name,owner_token,update_id,phase,lease_until,acquired_at,updated_at) VALUES ("global","other",0,"claimed",?,?,?)'
        )->execute([date('Y-m-d H:i:s', time() + 600), Database::now(), Database::now()]);
        $visited = [];
        $service = new UpdateService($setup['root'], static function (string $point) use (&$visited): void {
            $visited[] = $point;
        });
        $test->expectException(RuntimeException::class, static fn () => $service->installPackage(1, $setup['fixture']['package']), 'update_in_progress');
        foreach (['manifest_parsed', 'payload_digest_verified', 'publisher_signature_verified', 'package_validated', 'signature_verified'] as $point) {
            $test->assertTrue(in_array($point, $visited, true), 'DB claim test did not reach ' . $point);
        }
        $test->assertFalse(in_array('after_claimed', $visited, true), 'Blocked DB claim reached install side effects');
        $test->assertSame(0, (int) $setup['pdo']->query('SELECT COUNT(*) FROM app_updates')->fetchColumn());
    });

    $suite->test('T11-CONCURRENCY separate updater processes serialize before install side effects', static function (TestContext $test) use ($installFixture): void {
        $setup = $installFixture($test, '9.9.4', ['src/Existing.php' => "<?php\nreturn 'concurrent-winner';\n"]);
        $barrier = $test->tempDir('vpn-update-barrier');
        $databasePath = (string) Config::get('database.path', '');
        $command = static fn (string $role): array => [
            PHP_BINARY,
            BASE_PATH . '/tests/Probes/updater-worker.php',
            $role,
            $setup['root'],
            $setup['fixture']['package'],
            $databasePath,
            $setup['fixture']['keyring'],
            $barrier,
        ];
        $results = Process::runConcurrent([$command('leader'), $command('contender')], 30);
        $decoded = [];
        foreach ($results as $result) {
            $test->assertSame(0, $result['exit_code'], 'Updater worker failed: ' . trim($result['stderr']));
            $payload = json_decode(trim($result['stdout']), true, 32, JSON_THROW_ON_ERROR);
            $decoded[(string) $payload['role']] = (string) $payload['result'];
        }
        $test->assertSame('installed', $decoded['leader'] ?? null);
        $test->assertSame('update_in_progress', $decoded['contender'] ?? null);
        $test->assertSame(1, (int) $setup['pdo']->query('SELECT COUNT(*) FROM app_updates')->fetchColumn());
        $test->assertSame(0, (int) $setup['pdo']->query('SELECT COUNT(*) FROM update_install_claims')->fetchColumn());
        $test->assertSame('9.9.4', trim((string) file_get_contents($setup['root'] . '/VERSION')));
        $test->assertContains('concurrent-winner', (string) file_get_contents($setup['root'] . '/src/Existing.php'));
    });

    $suite->test('T11-RECOVERY stale claim after mutation fails closed and restores maintenance mode', static function (TestContext $test) use ($installFixture): void {
        $setup = $installFixture($test, '9.9.3', ['src/Existing.php' => 'new']);
        $setup['pdo']->exec(
            'INSERT INTO app_updates
             (admin_id,version,previous_version,archive_name,archive_sha256,status,phase,recovery_state)
             VALUES (1,"9.9.0","0.3.42","stale.zip","fixture","installing","files_committed","none")'
        );
        $staleUpdateId = (int) $setup['pdo']->lastInsertId();
        $setup['pdo']->prepare(
            'INSERT INTO update_install_claims (lock_name,owner_token,update_id,phase,lease_until,acquired_at,updated_at)
             VALUES ("global","stale-owner",?,"files_committed",?,?,?)'
        )->execute([$staleUpdateId, date('Y-m-d H:i:s', time() - 600), Database::now(), Database::now()]);

        $test->expectException(
            RuntimeException::class,
            static fn () => (new UpdateService($setup['root']))->installPackage(1, $setup['fixture']['package']),
            'manual_recovery_required',
        );
        $row = $setup['pdo']->query('SELECT status,recovery_state FROM app_updates WHERE id=' . $staleUpdateId)->fetch(PDO::FETCH_ASSOC);
        $test->assertSame('failed', (string) $row['status']);
        $test->assertSame('manual_recovery_required', (string) $row['recovery_state']);
        $test->assertSame(1, (int) $setup['pdo']->query('SELECT COUNT(*) FROM app_updates')->fetchColumn());
        $test->assertSame(1, (int) $setup['pdo']->query('SELECT COUNT(*) FROM update_install_claims')->fetchColumn());
        $test->assertTrue((new MaintenanceMode($setup['root']))->isEnabled());
        $test->expectException(
            RuntimeException::class,
            static fn () => (new UpdateService($setup['root']))->installPackage(1, $setup['fixture']['package']),
            'manual_recovery_required',
        );
        $test->assertSame(1, (int) $setup['pdo']->query('SELECT COUNT(*) FROM app_updates')->fetchColumn());
    });

    $suite->test('T11-MAINTENANCE blocks mutating admin webhook and cabinet requests while health remains available', static function (TestContext $test): void {
        $root = $test->tempDir('vpn-maintenance');
        mkdir($root . '/storage', 0700, true);
        $mode = new MaintenanceMode($root);
        $mode->enable(17, 'fixture-token', 'maintenance_enabled');
        $test->assertTrue($mode->blocks('/admin/settings', 'POST', true, false));
        $test->assertTrue($mode->blocks('/webhooks/yookassa', 'POST', false, false));
        $test->assertTrue($mode->blocks('/cabinet', 'GET', false, false));
        $test->assertFalse($mode->blocks('/admin/updates', 'GET', true, false));
        $test->assertFalse($mode->blocks('/health/ready', 'GET', false, true));
        $cronSource = (string) file_get_contents(BASE_PATH . '/bin/cron.php');
        $test->assertContains('(new MaintenanceMode())->isEnabled()', $cronSource, 'CLI cron must honor updater maintenance');
        $maintenanceSource = (string) file_get_contents(BASE_PATH . '/src/Update/MaintenanceMode.php');
        $test->assertContains('update_install_claims', $maintenanceSource, 'Runtime maintenance must fall back to the DB claim');
        $test->assertContains('manual_recovery_required', $maintenanceSource, 'Runtime maintenance must honor DB recovery state');
    });

    $suite->test('T11-PERMISSION update mutation remains owner-only and CSRF-protected', static function (TestContext $test): void {
        $source = (string) file_get_contents(BASE_PATH . '/src/Http/AdminController.php');
        $methodStart = strpos($source, 'public function uploadUpdate(): void');
        $methodEnd = strpos($source, 'public function backups(): void', $methodStart === false ? 0 : $methodStart);
        $test->assertTrue($methodStart !== false && $methodEnd !== false, 'Update controller method not found');
        $method = substr($source, (int) $methodStart, (int) $methodEnd - (int) $methodStart);
        $test->assertContains("\$admin['role'] !== 'owner'", $method);
        $test->assertContains('Web::requireCsrf()', $method);
        $test->assertTrue(strpos($method, 'Web::requireCsrf()') < strpos($method, 'installUpload('), 'CSRF must run before updater side effects');
    });

    $suite->test('T11-FAULT every install checkpoint has truthful rollback or manual recovery invariants', static function (TestContext $test) use ($installFixture): void {
        $points = [
            'manifest_parsed' => 'none',
            'payload_digest_verified' => 'none',
            'publisher_signature_verified' => 'none',
            'package_validated' => 'none',
            'signature_verified' => 'none',
            'after_claimed' => 'failed',
            'after_archive_stored' => 'failed',
            'after_staged' => 'failed',
            'after_backup_verified' => 'failed',
            'after_maintenance_enabled' => 'verified_file_rollback',
            'after_files_committed' => 'verified_file_rollback',
            'after_migrations_started' => 'manual_recovery_required',
            'after_migration_applied:0.3.99_fault.sql' => 'manual_recovery_required',
            'after_smoke_passed' => 'manual_recovery_required',
            'after_installed_pending_release' => 'manual_recovery_required',
            'after_maintenance_disabled' => 'manual_recovery_required',
        ];
        $index = 0;
        foreach ($points as $faultPoint => $expectedRecovery) {
            $index++;
            $migration = 'database/migrations/0.3.99_fault.sql';
            $probe = 'update_fault_probe_' . $index;
            $setup = $installFixture($test, '9.8.' . $index, [
                'src/Existing.php' => "<?php\nreturn 'new-{$index}';\n",
                $migration => 'CREATE TABLE ' . $probe . ' (id INTEGER PRIMARY KEY);',
            ], ['migrations' => [$migration]]);
            $visited = [];
            $service = new UpdateService($setup['root'], static function (string $point) use ($faultPoint, &$visited): void {
                $visited[] = $point;
                if ($point === $faultPoint) {
                    throw new RuntimeException('fault:' . $point);
                }
            });
            $exception = $test->expectException(
                RuntimeException::class,
                static fn () => $service->installPackage(1, $setup['fixture']['package']),
                'fault:' . $faultPoint,
            );
            $test->assertTrue(in_array($faultPoint, $visited, true), 'Fault test did not reach ' . $faultPoint);
            $test->assertContains('fault:' . $faultPoint, $exception->getMessage(), 'Fault surfaced from a different branch');
            $count = (int) $setup['pdo']->query('SELECT COUNT(*) FROM app_updates')->fetchColumn();
            if (in_array($faultPoint, [
                'manifest_parsed',
                'payload_digest_verified',
                'publisher_signature_verified',
                'package_validated',
                'signature_verified',
            ], true)) {
                $test->assertSame(0, $count, 'Pre-claim signature fault wrote DB history');
                $test->assertSame('0.3.42', trim((string) file_get_contents($setup['root'] . '/VERSION')));
                $test->assertSame(0, (int) $setup['pdo']->query('SELECT COUNT(*) FROM update_install_claims')->fetchColumn());
                $test->assertFalse((new MaintenanceMode($setup['root']))->isEnabled());
                continue;
            }
            $test->assertSame(1, $count);
            $row = $setup['pdo']->query('SELECT status,recovery_state FROM app_updates ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
            if ($expectedRecovery === 'failed') {
                $test->assertSame('failed', (string) $row['status']);
                $test->assertSame('none', (string) $row['recovery_state']);
            } else {
                $test->assertSame($expectedRecovery, (string) $row['recovery_state'], 'Wrong recovery state at ' . $faultPoint);
            }
            if ($expectedRecovery === 'manual_recovery_required') {
                $test->assertTrue((new MaintenanceMode($setup['root']))->isEnabled(), 'Manual recovery did not preserve maintenance marker');
                $test->assertSame(1, (int) $setup['pdo']->query('SELECT COUNT(*) FROM update_install_claims')->fetchColumn());
                $test->assertContains("return 'new-{$index}'", (string) file_get_contents($setup['root'] . '/src/Existing.php'));
                $schemaChanged = str_contains($faultPoint, 'migration_applied') || in_array($faultPoint, [
                    'after_smoke_passed',
                    'after_installed_pending_release',
                    'after_maintenance_disabled',
                ], true);
                $probeExists = (int) $setup['pdo']->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='" . $probe . "'")->fetchColumn() === 1;
                $test->assertSame($schemaChanged, $probeExists, 'DB phase invariant mismatch at ' . $faultPoint);
                $test->assertSame('9.8.' . $index, trim((string) file_get_contents($setup['root'] . '/VERSION')));
            } else {
                $test->assertFalse((new MaintenanceMode($setup['root']))->isEnabled());
                $test->assertSame(0, (int) $setup['pdo']->query('SELECT COUNT(*) FROM update_install_claims')->fetchColumn());
                $test->assertSame('0.3.42', trim((string) file_get_contents($setup['root'] . '/VERSION')));
                $test->assertContains("return 'old'", (string) file_get_contents($setup['root'] . '/src/Existing.php'));
                $test->assertSame(0, (int) $setup['pdo']->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='" . $probe . "'")->fetchColumn());
                $test->assertSame([], glob($setup['root'] . '/storage/updates/staged/*') ?: [], 'Failed/rolled-back install left staged files');
            }
        }
    });

    $suite->test('T13-BACKUP settings export excludes bearer promo codes while keeping non-secret manifest truthful', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES ('owner','fixture','Owner','owner',1)");
        $pdo->exec("INSERT INTO plans (code,name,duration_days,device_limit,traffic_gb,is_active) VALUES ('t13-plan','T13',30,2,50,1)");
        $marker = 'T13-PROMO-BEARER-MUST-NOT-LEAK';
        $stmt = $pdo->prepare('INSERT INTO promo_codes (code,plan_id,duration_days,max_uses,is_active,created_at) VALUES (?,1,30,10,1,CURRENT_TIMESTAMP)');
        $stmt->execute([$marker]);
        $settings = new SettingsService();
        $record = (new BackupService(settings: $settings))->createSettings(1);
        $path = (string) $record['storage_path'];
        try {
            $zip = new ZipArchive();
            $test->assertSame(true, $zip->open($path));
            $manifest = json_decode((string) $zip->getFromName('manifest.json'), true, 64, JSON_THROW_ON_ERROR);
            $contents = '';
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $contents .= (string) $zip->getFromIndex($index);
            }
            $zip->close();
            $test->assertFalse(str_contains($contents, $marker), 'Promo bearer marker leaked to non-secret settings export');
            $test->assertFalse(isset($manifest['tables']['promo_codes']));
            $test->assertSame(false, $manifest['contains_secrets'] ?? null);
            $test->assertTrue(in_array('promo_codes', $manifest['excluded_bearer_tables'] ?? [], true));
            $test->assertSame(0, ((int) fileperms($path)) & 0077, 'Settings export mode is not private');
        } finally {
            @unlink($path);
        }
    });

    $suite->test('T13-BACKUP full backup keeps plaintext in 0700 per-run temp and cleans normal fault and stale runs', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES ('owner','fixture','Owner','owner',1)");
        $tempRoot = $test->tempDir('vpn-t13-backup-temp');
        Config::set('backups', [
            'encryption_password' => 't13-backup-password-fixture',
            'retention_days' => 14,
            'temp_root' => $tempRoot,
            'temp_stale_seconds' => 60,
        ]);
        Config::set('media.storage_path', $test->tempDir('vpn-t13-backup-media'));
        $settings = new SettingsService();
        $settings->saveMany(['backups.encryption_password' => 't13-backup-password-fixture', 'backups.retention_days' => 14]);
        $record = (new BackupService(settings: $settings))->createFull(1);
        $path = (string) $record['storage_path'];
        try {
            $test->assertTrue(is_file($path));
            $test->assertSame(0, ((int) fileperms($path)) & 0077);
            $test->assertSame([], glob($tempRoot . '/run-*') ?: [], 'Successful backup left plaintext temp runs');
            $backupRootEntries = glob(BASE_PATH . '/storage/backups/system/.*') ?: [];
            $plaintext = array_values(array_filter($backupRootEntries, static fn (string $entry): bool => preg_match('/\.(?:sqlite|inner\.zip|payload)$/', $entry) === 1));
            $test->assertSame([], $plaintext, 'Persistent backup root contains plaintext intermediate');

            $faulting = new BackupService(settings: $settings, faultInjector: static function (string $point): void {
                if ($point === 'plaintext_ready') {
                    throw new RuntimeException('synthetic backup crash');
                }
            });
            $test->expectException(RuntimeException::class, static fn () => $faulting->createFull(1), 'synthetic backup crash');
            $test->assertSame([], glob($tempRoot . '/run-*') ?: [], 'Faulted backup left plaintext temp runs');

            $stale = $tempRoot . '/run-stale-fixture';
            mkdir($stale, 0700);
            file_put_contents($stale . '/database.sqlite', 'plaintext-marker', LOCK_EX);
            touch($stale, time() - 3600);
            touch($stale . '/database.sqlite', time() - 3600);
            $test->assertSame(1, (new BackupService(settings: $settings))->cleanupTemporaryRuns());
            $test->assertFalse(file_exists($stale));

            $unsafeRoot = BASE_PATH . '/storage/backups/system/t13-unsafe-temp-' . bin2hex(random_bytes(4));
            mkdir($unsafeRoot, 0700);
            Config::set('backups.temp_root', $unsafeRoot);
            try {
                $test->expectException(RuntimeException::class, static fn () => (new BackupService(settings: $settings))->cleanupTemporaryRuns(), 'persistent backup root');
            } finally {
                @rmdir($unsafeRoot);
                Config::set('backups.temp_root', $tempRoot);
            }
        } finally {
            @unlink($path);
        }
    });

    $suite->test('T13-CLEANUP backup and import deletion failures keep paths and retry evidence until a safe retry succeeds', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES ('owner','fixture','Owner','owner',1)");
        $outsideDirectory = $test->tempDir('vpn-t13-cleanup-outside');

        $backupService = new BackupService(settings: new SettingsService());
        $backup = $backupService->createSettings(1);
        $backupPath = (string) $backup['storage_path'];
        $unsafeBackupPath = $outsideDirectory . '/unsafe-backup.zip';
        file_put_contents($unsafeBackupPath, 'outside-marker', LOCK_EX);
        $pdo->prepare('UPDATE backup_records SET created_at=?,storage_path=? WHERE id=?')
            ->execute([Database::after('-10 days'), $unsafeBackupPath, $backup['id']]);
        $test->assertSame(0, $backupService->cleanupRetention(1));
        $failedBackup = $pdo->query('SELECT status,storage_path,cleanup_attempts,cleanup_error FROM backup_records')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame('cleanup_failed', (string) $failedBackup['status']);
        $test->assertSame($unsafeBackupPath, (string) $failedBackup['storage_path']);
        $test->assertSame(1, (int) $failedBackup['cleanup_attempts']);
        $test->assertTrue(trim((string) $failedBackup['cleanup_error']) !== '');
        $test->assertSame('outside-marker', (string) file_get_contents($unsafeBackupPath));
        $pdo->prepare('UPDATE backup_records SET storage_path=? WHERE id=?')->execute([$backupPath, $backup['id']]);
        $test->assertSame(1, $backupService->cleanupRetention(1));
        $test->assertFalse(file_exists($backupPath));
        $test->assertSame(null, $pdo->query('SELECT storage_path FROM backup_records')->fetchColumn());

        $source = $outsideDirectory . '/legacy.sqlite';
        $legacy = new PDO('sqlite:' . $source);
        $legacy->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $legacy->exec('CREATE TABLE users (telegram_id INTEGER PRIMARY KEY,username TEXT,real_username TEXT,email TEXT,user_tag TEXT,is_blocked INTEGER,created_at TEXT,online_at TEXT,subscription_end_date TEXT,is_active INTEGER,limit_ip INTEGER,total_bytes INTEGER,invited_by INTEGER,partner_balance_rub REAL,partner_ref_code TEXT,partner_percent_rub REAL)');
        $legacy->exec("INSERT INTO users (telegram_id,username,subscription_end_date,is_active,invited_by,partner_balance_rub) VALUES (815001,'cleanup','2030-01-01',1,0,0)");
        $legacy = null;
        Config::set('legacy_import', ['max_users' => 50, 'max_rows' => 50, 'max_cell_bytes' => 65536, 'max_total_bytes' => 1048576, 'time_budget_seconds' => 10, 'batch_rows' => 1, 'lease_seconds' => 60]);
        $importService = new LegacyImportService();
        $import = $importService->stageLocalFile(1, $source, 'legacy.sqlite');
        $originalArchive = (string) $import['archive_path'];
        $unsafeImportPath = $outsideDirectory . '/unsafe-import.sqlite';
        file_put_contents($unsafeImportPath, 'outside-import-marker', LOCK_EX);
        $pdo->prepare('UPDATE legacy_imports SET status="completed",completed_at=?,archive_path=? WHERE id=?')
            ->execute([Database::after('-10 days'), $unsafeImportPath, $import['id']]);
        $cleanup = $importService->cleanupStagedImports();
        $test->assertSame(0, $cleanup['completed']);
        $test->assertSame(1, $cleanup['failed']);
        $failedImport = $pdo->query('SELECT archive_path,database_path,cleanup_status,cleanup_attempts,cleanup_error FROM legacy_imports')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame($unsafeImportPath, (string) $failedImport['archive_path']);
        $test->assertSame(null, $failedImport['database_path']);
        $test->assertSame('failed', (string) $failedImport['cleanup_status']);
        $test->assertSame(1, (int) $failedImport['cleanup_attempts']);
        $test->assertTrue(trim((string) $failedImport['cleanup_error']) !== '');
        $test->assertSame('outside-import-marker', (string) file_get_contents($unsafeImportPath));
        $pdo->prepare('UPDATE legacy_imports SET archive_path=? WHERE id=?')->execute([$originalArchive, $import['id']]);
        $retry = $importService->cleanupStagedImports();
        $test->assertSame(1, $retry['completed']);
        $test->assertSame(0, $retry['failed']);
        $test->assertFalse(file_exists($originalArchive));
        $test->assertSame('completed', (string) $pdo->query('SELECT cleanup_status FROM legacy_imports')->fetchColumn());
    });

    $suite->test('T13-PERMISSION system-granted operator is denied before backup or import side effects', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES ('operator','fixture','Operator','operator',1)");
        $pdo->exec("INSERT INTO admin_permissions (admin_id,section_key) VALUES (1,'system')");
        $databasePath = (string) $pdo->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file'];
        foreach (['backup' => 'Полный бекап может создавать только владелец.', 'import' => 'Импорт пользователей доступен только владельцу.'] as $action => $denial) {
            $result = Process::run([PHP_BINARY, BASE_PATH . '/tests/Probes/t13-permission.php', $databasePath, '1', $action]);
            $test->assertSame(0, $result['exit_code'], 'Permission probe process failed: ' . trim($result['stderr']));
            $test->assertSame($denial, trim($result['stdout']));
        }
        $test->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM backup_records')->fetchColumn());
        $test->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM legacy_imports')->fetchColumn());
        $test->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
    });

    $suite->test('T13-DECRYPT CLI writes 0600 and refuses existing or symlink destinations while partial output is cleaned', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES ('owner','fixture','Owner','owner',1)");
        $directory = $test->tempDir('vpn-t13-decrypt');
        $tempRoot = $test->tempDir('vpn-t13-decrypt-backup-temp');
        Config::set('backups', [
            'encryption_password' => 't13-cli-password-fixture',
            'retention_days' => 14,
            'temp_root' => $tempRoot,
            'temp_stale_seconds' => 60,
        ]);
        Config::set('media.storage_path', $test->tempDir('vpn-t13-decrypt-media'));
        $settings = new SettingsService();
        $settings->saveMany(['backups.encryption_password' => 't13-cli-password-fixture', 'backups.retention_days' => 14]);
        $backup = (new BackupService(settings: $settings))->createFull(1);
        $archive = (string) $backup['storage_path'];
        $output = $directory . '/plain.zip';
        try {
            $success = Process::run([PHP_BINARY, BASE_PATH . '/bin/decrypt-backup.php', $archive, $output], [], 30, "t13-cli-password-fixture\n");
            $test->assertSame(0, $success['exit_code'], 'Decrypt CLI failed: ' . trim($success['stderr']));
            $test->assertSame(0, ((int) fileperms($output)) & 0077);
            $test->assertFalse(str_contains($success['stdout'] . $success['stderr'], 't13-cli-password-fixture'), 'CLI leaked password');
            $inner = new ZipArchive();
            $test->assertSame(true, $inner->open($output));
            $test->assertTrue($inner->locateName('database/database.sqlite') !== false);
            $inner->close();

            $existing = Process::run([PHP_BINARY, BASE_PATH . '/bin/decrypt-backup.php', $archive, $output], [], 30, "t13-cli-password-fixture\n");
            $test->assertTrue($existing['exit_code'] !== 0, 'CLI overwrote an existing destination');

            $wrongOutput = $directory . '/wrong-password.zip';
            $wrong = Process::run([PHP_BINARY, BASE_PATH . '/bin/decrypt-backup.php', $archive, $wrongOutput], [], 30, "wrong-password-fixture\n");
            $test->assertTrue($wrong['exit_code'] !== 0, 'CLI accepted a wrong password');
            $test->assertFalse(file_exists($wrongOutput), 'Wrong password left decrypted output');

            $archiveLink = $directory . '/linked-input.zip';
            symlink($archive, $archiveLink);
            $linkedInputOutput = $directory . '/linked-input-output.zip';
            $linkedInput = Process::run([PHP_BINARY, BASE_PATH . '/bin/decrypt-backup.php', $archiveLink, $linkedInputOutput], [], 30, "t13-cli-password-fixture\n");
            $test->assertTrue($linkedInput['exit_code'] !== 0, 'CLI accepted a symlink input archive');
            $test->assertFalse(file_exists($linkedInputOutput));

            $target = $directory . '/target.txt';
            file_put_contents($target, 'target-marker', LOCK_EX);
            $link = $directory . '/linked.zip';
            symlink($target, $link);
            $symlink = Process::run([PHP_BINARY, BASE_PATH . '/bin/decrypt-backup.php', $archive, $link], [], 30, "t13-cli-password-fixture\n");
            $test->assertTrue($symlink['exit_code'] !== 0, 'CLI accepted a symlink destination');
            $test->assertContains('symlink', $symlink['stderr']);
            $test->assertSame('target-marker', (string) file_get_contents($target));
        } finally {
            @unlink($archive);
        }

        $partial = $directory . '/partial.zip';
        $test->expectException(RuntimeException::class, static fn () => PrivateOutputFile::write(
            $partial,
            str_repeat('x', 2 * 1024 * 1024),
            static function (): void { throw new RuntimeException('synthetic partial write'); },
        ), 'synthetic partial write');
        $test->assertFalse(file_exists($partial), 'Partial decrypted output was not cleaned');
    });

    $suite->test('T13-IMPORT rejects row cell and logical byte limits before target mutation', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES ('owner','fixture','Owner','owner',1)");
        $pdo->exec("INSERT INTO plans (code,name,duration_days,device_limit,traffic_gb,is_active) VALUES ('t13-import','T13 import',30,2,50,1)");
        $directory = $test->tempDir('vpn-t13-import-limits');
        $source = $directory . '/legacy.sqlite';
        $legacy = new PDO('sqlite:' . $source);
        $legacy->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $legacy->exec('CREATE TABLE users (telegram_id INTEGER PRIMARY KEY,username TEXT,real_username TEXT,email TEXT,user_tag TEXT,is_blocked INTEGER,created_at TEXT,online_at TEXT,subscription_end_date TEXT,is_active INTEGER,limit_ip INTEGER,total_bytes INTEGER,invited_by INTEGER,partner_balance_rub REAL,partner_ref_code TEXT,partner_percent_rub REAL)');
        $legacy->exec("INSERT INTO users (telegram_id,username,real_username,subscription_end_date,is_active,invited_by,partner_balance_rub) VALUES (810001,'first','CELL-LIMIT-MARKER','2030-01-01',1,0,0),(810002,'second','ok','2030-01-01',1,0,0)");
        $legacy = null;
        $link = $directory . '/legacy-link.sqlite';
        symlink($source, $link);
        $test->expectException(RuntimeException::class, static fn () => (new LegacyImportService())->stageLocalFile(1, $link, 'legacy.sqlite'), 'не найден');
        Config::set('legacy_import', ['max_users' => 50, 'max_rows' => 50, 'max_cell_bytes' => 8, 'max_total_bytes' => 1048576, 'time_budget_seconds' => 10, 'batch_rows' => 1, 'lease_seconds' => 60]);
        $test->expectException(RuntimeException::class, static fn () => (new LegacyImportService())->stageLocalFile(1, $source, 'legacy.sqlite'), 'ячейку');
        Config::set('legacy_import.max_cell_bytes', 65536);
        Config::set('legacy_import.max_rows', 1);
        $test->expectException(RuntimeException::class, static fn () => (new LegacyImportService())->stageLocalFile(1, $source, 'legacy.sqlite'), 'row limit');
        Config::set('legacy_import.max_rows', 50);
        Config::set('legacy_import.max_total_bytes', 16);
        $test->expectException(RuntimeException::class, static fn () => (new LegacyImportService())->stageLocalFile(1, $source, 'legacy.sqlite'), 'logical byte limit');
        $test->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(), 'Rejected import mutated target users');
        $test->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM legacy_imports')->fetchColumn(), 'Rejected import left a staged DB record');
    });

    $suite->test('T13-IMPORT committed batch checkpoint survives a fault and retry resumes without duplicate effects', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES ('owner','fixture','Owner','owner',1)");
        $pdo->exec("INSERT INTO plans (code,name,duration_days,device_limit,traffic_gb,is_active) VALUES ('t13-resume','T13 resume',30,2,50,1)");
        $directory = $test->tempDir('vpn-t13-import-resume');
        $source = $directory . '/legacy.sqlite';
        $legacy = new PDO('sqlite:' . $source);
        $legacy->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $legacy->exec('CREATE TABLE users (telegram_id INTEGER PRIMARY KEY,username TEXT,real_username TEXT,email TEXT,user_tag TEXT,is_blocked INTEGER,created_at TEXT,online_at TEXT,subscription_end_date TEXT,is_active INTEGER,limit_ip INTEGER,total_bytes INTEGER,invited_by INTEGER,partner_balance_rub REAL,partner_ref_code TEXT,partner_percent_rub REAL)');
        $legacy->exec("INSERT INTO users (telegram_id,username,real_username,subscription_end_date,is_active,invited_by,partner_balance_rub) VALUES (820001,'first','First','2030-01-01',1,0,10),(820002,'second','Second','2030-01-01',1,0,20)");
        Config::set('legacy_import', ['max_users' => 50, 'max_rows' => 50, 'max_cell_bytes' => 65536, 'max_total_bytes' => 1048576, 'time_budget_seconds' => 10, 'batch_rows' => 1, 'lease_seconds' => 60]);
        $faulting = new LegacyImportService(faultInjector: static function (string $point): void {
            if ($point === 'after_users_batch') {
                throw new RuntimeException('synthetic import fault');
            }
        });
        $record = $faulting->stageLocalFile(1, $source, 'legacy.sqlite');
        $test->expectException(RuntimeException::class, static fn () => $faulting->import((string) $record['id'], 1), 'synthetic import fault');
        $failed = $pdo->query('SELECT status,checkpoint_json,attempts FROM legacy_imports')->fetch(PDO::FETCH_ASSOC);
        $checkpoint = json_decode((string) $failed['checkpoint_json'], true, 32, JSON_THROW_ON_ERROR);
        $test->assertSame('failed', (string) $failed['status']);
        $test->assertTrue((int) ($checkpoint['users_rowid'] ?? 0) > 0);
        $test->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn());

        $pdo->prepare('UPDATE legacy_imports SET status="importing",lease_token="stale-worker",lease_until=?')->execute([Database::after('-5 minutes')]);
        $result = (new LegacyImportService())->import((string) $record['id'], 1);
        $test->assertSame('completed', (string) $result['status']);
        $test->assertSame(2, (int) $result['new_users']);
        $test->assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn());
        $test->assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM legacy_import_users')->fetchColumn());
        $test->assertSame(30.0, (float) $pdo->query('SELECT COALESCE(SUM(balance_rub),0) FROM referral_profiles')->fetchColumn());
        $finished = $pdo->query('SELECT attempts,cleanup_status,archive_path,database_path FROM legacy_imports')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame(2, (int) $finished['attempts']);
        $test->assertSame('completed', (string) $finished['cleanup_status']);
        $test->assertSame(null, $finished['archive_path']);
        $test->assertSame(null, $finished['database_path']);
    });

    $suite->test('T13-IMPORT time budget pauses after a committed checkpoint and the next run completes without duplicates', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES ('owner','fixture','Owner','owner',1)");
        $pdo->exec("INSERT INTO plans (code,name,duration_days,device_limit,traffic_gb,is_active) VALUES ('t13-budget','T13 budget',30,2,50,1)");
        $directory = $test->tempDir('vpn-t13-import-budget');
        $source = $directory . '/legacy.sqlite';
        $legacy = new PDO('sqlite:' . $source);
        $legacy->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $legacy->exec('CREATE TABLE users (telegram_id INTEGER PRIMARY KEY,username TEXT,real_username TEXT,email TEXT,user_tag TEXT,is_blocked INTEGER,created_at TEXT,online_at TEXT,subscription_end_date TEXT,is_active INTEGER,limit_ip INTEGER,total_bytes INTEGER,invited_by INTEGER,partner_balance_rub REAL,partner_ref_code TEXT,partner_percent_rub REAL)');
        $legacy->exec("INSERT INTO users (telegram_id,username,real_username,subscription_end_date,is_active,invited_by,partner_balance_rub) VALUES (825001,'first','First','2030-01-01',1,0,10),(825002,'second','Second','2030-01-01',1,0,20)");
        $legacy = null;
        Config::set('legacy_import', ['max_users' => 50, 'max_rows' => 50, 'max_cell_bytes' => 65536, 'max_total_bytes' => 1048576, 'time_budget_seconds' => 1, 'batch_rows' => 1, 'lease_seconds' => 60]);
        $slept = false;
        $budgeted = new LegacyImportService(faultInjector: static function (string $point) use (&$slept): void {
            if ($point === 'after_users_batch' && !$slept) {
                $slept = true;
                usleep(1100000);
            }
        });
        $record = $budgeted->stageLocalFile(1, $source, 'legacy.sqlite');
        $paused = $budgeted->import((string) $record['id'], 1);
        $test->assertSame('paused', (string) $paused['status']);
        $row = $pdo->query('SELECT status,checkpoint_json,lease_token,attempts FROM legacy_imports')->fetch(PDO::FETCH_ASSOC);
        $checkpoint = json_decode((string) $row['checkpoint_json'], true, 32, JSON_THROW_ON_ERROR);
        $test->assertSame('paused', (string) $row['status']);
        $test->assertTrue((int) ($checkpoint['users_rowid'] ?? 0) > 0);
        $test->assertSame(null, $row['lease_token']);
        $test->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn());

        $completed = (new LegacyImportService())->import((string) $record['id'], 1);
        $test->assertSame('completed', (string) $completed['status']);
        $test->assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn());
        $test->assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM legacy_import_users')->fetchColumn());
        $test->assertSame(30.0, (float) $pdo->query('SELECT COALESCE(SUM(balance_rub),0) FROM referral_profiles')->fetchColumn());
        $test->assertSame(2, (int) $pdo->query('SELECT attempts FROM legacy_imports')->fetchColumn());
    });

    $suite->test('T13-MEDIA enforces global per-admin count byte and free-space quotas without orphan files', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES ('owner','fixture','Owner','owner',1),('content','fixture','Content','content',1)");
        $directory = $test->tempDir('vpn-t13-media-quota');
        $fixture = $directory . '/fixture.png';
        file_put_contents($fixture, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true), LOCK_EX);
        $fixtureBytes = (int) filesize($fixture);
        $storage = $directory . '/storage';
        Config::set('media', ['storage_path' => $storage, 'global_max_bytes' => $fixtureBytes - 1, 'global_max_count' => 2, 'admin_max_bytes' => $fixtureBytes, 'admin_max_count' => 1, 'free_space_reserve_bytes' => 0, 'retention_days' => 1, 'reservation_lease_seconds' => 60]);
        $service = new NewsMediaStorage();
        $test->expectException(RuntimeException::class, static fn () => $service->storeLocalFile(1, $fixture), 'глобальная квота');
        $test->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM news_media')->fetchColumn());
        Config::set('media.global_max_bytes', $fixtureBytes * 2);
        Config::set('media.admin_max_bytes', $fixtureBytes - 1);
        $test->expectException(RuntimeException::class, static fn () => $service->storeLocalFile(1, $fixture), 'администратора');
        $test->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM news_media')->fetchColumn());
        Config::set('media.admin_max_bytes', $fixtureBytes);
        $first = $service->storeLocalFile(1, $fixture);
        $test->expectException(RuntimeException::class, static fn () => $service->storeLocalFile(1, $fixture), 'администратора');
        $second = $service->storeLocalFile(2, $fixture);
        $test->assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM news_media')->fetchColumn());
        $test->assertSame(2, count(glob($storage . '/*') ?: []));
        $test->assertTrue(is_file($service->pathForServing($first['filename'])) && is_file($service->pathForServing($second['filename'])));

        Config::set('media.global_max_count', 3);
        Config::set('media.admin_max_count', 2);
        Config::set('media.global_max_bytes', $fixtureBytes * 3);
        Config::set('media.admin_max_bytes', $fixtureBytes * 2);
        Config::set('media.free_space_reserve_bytes', PHP_INT_MAX);
        $test->expectException(RuntimeException::class, static fn () => $service->storeLocalFile(2, $fixture), 'свободного места');
        $test->assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM news_media')->fetchColumn());
        $test->assertSame(2, count(glob($storage . '/*') ?: []));
    });

    $suite->test('T13-MEDIA fault cleanup and reference-aware retention remove only unreferenced media', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES ('owner','fixture','Owner','owner',1)");
        $directory = $test->tempDir('vpn-t13-media-cleanup');
        $fixture = $directory . '/fixture.png';
        file_put_contents($fixture, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true), LOCK_EX);
        $storage = $directory . '/storage';
        Config::set('media', ['storage_path' => $storage, 'global_max_bytes' => 100000, 'global_max_count' => 10, 'admin_max_bytes' => 100000, 'admin_max_count' => 10, 'free_space_reserve_bytes' => 0, 'retention_days' => 1, 'reservation_lease_seconds' => 60]);
        $faulting = new NewsMediaStorage(static function (string $point): void {
            if ($point === 'after_media_file_written') {
                throw new RuntimeException('synthetic media fault');
            }
        });
        $test->expectException(RuntimeException::class, static fn () => $faulting->storeLocalFile(1, $fixture), 'synthetic media fault');
        $test->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM news_media')->fetchColumn());
        $test->assertSame([], glob($storage . '/*') ?: [], 'Faulted upload left an orphan file');

        $crashFilename = 'abcdefghijklmnopqrstuvwx.png';
        copy($fixture, $storage . '/' . $crashFilename);
        $pdo->prepare(
            'INSERT INTO news_media (filename,admin_id,media_type,size_bytes,status,lease_token,lease_until,created_at,updated_at)
             VALUES (?,1,"photo",?,"reserved","crashed-worker",?,?,?)'
        )->execute([$crashFilename, (int) filesize($fixture), Database::after('-10 minutes'), Database::after('-10 minutes'), Database::after('-10 minutes')]);
        $crashCleanup = (new NewsMediaStorage())->cleanup();
        $test->assertSame(1, $crashCleanup['removed']);
        $test->assertFalse(file_exists($storage . '/' . $crashFilename), 'Expired crash reservation kept its file');
        $test->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM news_media')->fetchColumn());

        $service = new NewsMediaStorage();
        $media = $service->storeLocalFile(1, $fixture);
        $pdo->prepare("INSERT INTO broadcasts (admin_id,title,message,media_type,media_filename,audience,status,scheduled_at) VALUES (1,'T13','T13','photo',?,'all','sent',CURRENT_TIMESTAMP)")
            ->execute([$media['filename']]);
        $broadcastId = (int) $pdo->lastInsertId();
        Database::transaction(static function (PDO $transaction) use ($service, $media, $broadcastId): void {
            $service->attach($transaction, $media['filename'], $broadcastId, 1);
        });
        $pdo->prepare('UPDATE news_media SET updated_at=? WHERE filename=?')->execute([Database::after('-10 days'), $media['filename']]);
        $service->cleanup();
        $test->assertTrue(is_file($service->pathForServing($media['filename'])), 'Retention deleted referenced media');

        $expiredMedia = $service->storeLocalFile(1, $fixture);
        $pdo->prepare("INSERT INTO broadcasts (admin_id,title,message,media_type,media_filename,audience,status,scheduled_at,finished_at) VALUES (1,'T13 old','T13 old','photo',?,'all','sent',?,?)")
            ->execute([$expiredMedia['filename'], Database::after('-10 days'), Database::after('-10 days')]);
        $expiredBroadcastId = (int) $pdo->lastInsertId();
        Database::transaction(static function (PDO $transaction) use ($service, $expiredMedia, $expiredBroadcastId): void {
            $service->attach($transaction, $expiredMedia['filename'], $expiredBroadcastId, 1);
        });
        $pdo->prepare('UPDATE news_media SET updated_at=? WHERE filename=?')->execute([Database::after('-10 days'), $expiredMedia['filename']]);
        $expiredCleanup = $service->cleanup();
        $test->assertTrue($expiredCleanup['removed'] >= 1);
        $test->assertFalse(file_exists($service->pathForServing($expiredMedia['filename'])), 'Retention kept media referenced only by an expired terminal broadcast');
        $expiredBroadcast = $pdo->query('SELECT media_type,media_filename FROM broadcasts WHERE id=' . $expiredBroadcastId)->fetch(PDO::FETCH_ASSOC);
        $test->assertSame(null, $expiredBroadcast['media_type']);
        $test->assertSame(null, $expiredBroadcast['media_filename']);

        $pdo->exec('DELETE FROM broadcasts WHERE id=' . $broadcastId);
        $pdo->prepare('UPDATE news_media SET updated_at=? WHERE filename=?')->execute([Database::after('-10 days'), $media['filename']]);

        $legacyOrphan = $storage . '/abcdefghijklmnopqrstuvwx.png';
        file_put_contents($legacyOrphan, (string) file_get_contents($fixture), LOCK_EX);
        touch($legacyOrphan, time() - 10 * 86400);
        $cleanup = $service->cleanup();
        $test->assertTrue($cleanup['removed'] >= 2);
        $test->assertFalse(file_exists($service->pathForServing($media['filename'])));
        $test->assertFalse(file_exists($legacyOrphan));
        $test->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM news_media')->fetchColumn());
    });
};

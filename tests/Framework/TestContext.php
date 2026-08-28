<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Tests\Framework;

use Throwable;

final class TestContext
{
    /** @var list<callable():void> */
    private array $cleanup = [];

    public function assertTrue(bool $condition, string $message = 'Expected true'): void
    {
        if (!$condition) {
            throw new AssertionFailed($message);
        }
    }

    public function assertFalse(bool $condition, string $message = 'Expected false'): void
    {
        $this->assertTrue(!$condition, $message);
    }

    public function assertSame(mixed $expected, mixed $actual, string $message = ''): void
    {
        if ($expected !== $actual) {
            throw new AssertionFailed(($message !== '' ? $message . ': ' : '') . 'expected '
                . var_export($expected, true) . ', got ' . var_export($actual, true));
        }
    }

    public function assertCount(int $expected, array|\Countable $actual, string $message = ''): void
    {
        $this->assertSame($expected, count($actual), $message !== '' ? $message : 'Unexpected count');
    }

    public function assertContains(string $needle, string $haystack, string $message = ''): void
    {
        $this->assertTrue(str_contains($haystack, $needle), $message !== '' ? $message : 'Missing expected text: ' . $needle);
    }

    /** @param class-string<Throwable> $class */
    public function expectException(string $class, callable $callback, ?string $messageContains = null): Throwable
    {
        try {
            $callback();
        } catch (Throwable $exception) {
            if (!$exception instanceof $class) {
                throw new AssertionFailed('Expected ' . $class . ', got ' . $exception::class . ': ' . $exception->getMessage());
            }
            if ($messageContains !== null && !str_contains($exception->getMessage(), $messageContains)) {
                throw new AssertionFailed('Exception does not contain expected text: ' . $messageContains);
            }
            return $exception;
        }
        throw new AssertionFailed('Expected exception ' . $class . ' was not thrown');
    }

    public function requireExtension(string $extension): void
    {
        if (!MandatorySuiteManifest::extensionAvailable($extension)) {
            throw new SkipTest('Required extension is missing: ' . $extension);
        }
    }

    public function tempDir(string $prefix = 'vpn-cabinet-test'): string
    {
        $path = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(8));
        if (!mkdir($path, 0700, true) && !is_dir($path)) {
            throw new AssertionFailed('Cannot create temp directory: ' . $path);
        }
        $this->cleanup[] = static function () use ($path): void {
            self::removeTree($path);
        };
        return $path;
    }

    public function onCleanup(callable $callback): void
    {
        $this->cleanup[] = $callback;
    }

    public function cleanup(): void
    {
        foreach (array_reverse($this->cleanup) as $callback) {
            try {
                $callback();
            } catch (Throwable) {
                // Cleanup failures must not hide the original assertion.
            }
        }
        $this->cleanup = [];
    }

    private static function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            @unlink($path);
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                @rmdir($entry->getPathname());
            } else {
                @unlink($entry->getPathname());
            }
        }
        @rmdir($path);
    }
}

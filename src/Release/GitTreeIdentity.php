<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Release;

use RecursiveDirectoryIterator;
use RecursiveCallbackFilterIterator;
use RecursiveIteratorIterator;
use RuntimeException;

final class GitTreeIdentity
{
    /**
     * @return array{commit_sha:string,tree_hash:string,clean_tree:bool,dirty_paths:list<string>}
     */
    public static function capture(string $root): array
    {
        $root = rtrim($root, '/');
        $commitSha = self::git($root, ['rev-parse', '--verify', 'HEAD']);
        $treeHash = self::git($root, ['rev-parse', '--verify', 'HEAD^{tree}']);
        if (preg_match('/^[a-f0-9]{40,64}$/D', $commitSha) !== 1) {
            throw new RuntimeException('Release gate requires a real Git commit SHA.');
        }
        if (preg_match('/^[a-f0-9]{40,64}$/D', $treeHash) !== 1) {
            throw new RuntimeException('Release gate requires a real Git tree hash.');
        }

        $headEntries = self::parseTree(self::git($root, ['ls-tree', '-r', '-z', 'HEAD'], false));
        $indexEntries = self::parseIndex(self::git($root, ['ls-files', '-s', '-z'], false));
        $dirty = [];
        foreach (array_unique(array_merge(array_keys($headEntries), array_keys($indexEntries))) as $path) {
            if (($headEntries[$path] ?? null) !== ($indexEntries[$path] ?? null)) {
                $dirty[$path] = true;
            }
        }

        foreach ($indexEntries as $path => $entry) {
            $absolute = $root . '/' . $path;
            if (!is_file($absolute) || is_link($absolute) || self::isDataless($absolute)) {
                $dirty[$path] = true;
                continue;
            }
            $contents = file_get_contents($absolute);
            if (!is_string($contents)) {
                $dirty[$path] = true;
                continue;
            }
            $algorithm = strlen($entry['hash']) === 64 ? 'sha256' : 'sha1';
            $worktreeHash = hash($algorithm, 'blob ' . strlen($contents) . "\0" . $contents);
            $permissions = fileperms($absolute);
            $expectedExecutable = $entry['mode'] === '100755';
            $actualExecutable = $permissions !== false && (($permissions & 0111) !== 0);
            if (!hash_equals($entry['hash'], $worktreeHash) || $expectedExecutable !== $actualExecutable) {
                $dirty[$path] = true;
            }
        }

        $directory = new RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS);
        $filter = new RecursiveCallbackFilterIterator(
            $directory,
            static function (\SplFileInfo $current) use ($root): bool {
                $relative = ltrim(str_replace('\\', '/', substr($current->getPathname(), strlen($root))), '/');
                if (!$current->isDir()) {
                    return true;
                }
                $folded = strtolower($relative);
                return !in_array($folded, ['.git', '.idea', 'build', 'storage', 'vendor', 'uploads', 'public/uploads'], true);
            },
        );
        $iterator = new RecursiveIteratorIterator(
            $filter,
            RecursiveIteratorIterator::LEAVES_ONLY,
        );
        foreach ($iterator as $file) {
            $relative = ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($root))), '/');
            if (isset($indexEntries[$relative]) || self::isIgnoredRuntimePath($relative)) {
                continue;
            }
            $dirty[$relative] = true;
        }

        $dirtyPaths = array_keys($dirty);
        sort($dirtyPaths, SORT_STRING);
        return [
            'commit_sha' => $commitSha,
            'tree_hash' => $treeHash,
            'clean_tree' => $dirtyPaths === [],
            'dirty_paths' => $dirtyPaths,
        ];
    }

    public static function assertReleaseTag(string $root, string $tag, string $appVersion): string
    {
        $expectedTag = 'v' . $appVersion;
        if (!in_array($tag, [$expectedTag, $expectedTag . '-prod'], true)) {
            throw new RuntimeException(
                'Production release tag must match VERSION: ' . $expectedTag . ' or ' . $expectedTag . '-prod.'
            );
        }
        $root = rtrim($root, '/');
        if (self::git($root, ['cat-file', '-t', 'refs/tags/' . $tag]) !== 'tag') {
            throw new RuntimeException('Production release tag must be annotated.');
        }
        try {
            self::git($root, ['verify-tag', $tag]);
        } catch (RuntimeException $exception) {
            throw new RuntimeException('Production release tag signature verification failed.', 0, $exception);
        }
        $head = self::git($root, ['rev-parse', '--verify', 'HEAD']);
        $tagCommit = self::git($root, ['rev-parse', '--verify', 'refs/tags/' . $tag . '^{commit}']);
        if (!hash_equals($head, $tagCommit)) {
            throw new RuntimeException('Production release tag does not point to the build commit.');
        }
        return $tagCommit;
    }

    /** @return array<string,array{mode:string,hash:string}> */
    private static function parseTree(string $raw): array
    {
        $entries = [];
        foreach (explode("\0", $raw) as $record) {
            if ($record === '') {
                continue;
            }
            if (preg_match('/^(\d{6}) blob ([a-f0-9]{40,64})\t(.+)$/sD', $record, $matches) !== 1) {
                throw new RuntimeException('Cannot parse Git tree entry.');
            }
            $entries[$matches[3]] = ['mode' => $matches[1], 'hash' => $matches[2]];
        }
        return $entries;
    }

    /** @return array<string,array{mode:string,hash:string}> */
    private static function parseIndex(string $raw): array
    {
        $entries = [];
        foreach (explode("\0", $raw) as $record) {
            if ($record === '') {
                continue;
            }
            if (preg_match('/^(\d{6}) ([a-f0-9]{40,64}) 0\t(.+)$/sD', $record, $matches) !== 1) {
                throw new RuntimeException('Release gate does not support unresolved Git index entries.');
            }
            $entries[$matches[3]] = ['mode' => $matches[1], 'hash' => $matches[2]];
        }
        return $entries;
    }

    private static function isIgnoredRuntimePath(string $path): bool
    {
        $folded = strtolower($path);
        if ($folded === '.ds_store' || str_ends_with($folded, '/.ds_store')) {
            return true;
        }
        if ($folded === '.env' || str_starts_with($folded, '.env.installing')) {
            return true;
        }
        foreach (['.git', '.idea', 'build', 'storage', 'vendor', 'uploads', 'public/uploads'] as $directory) {
            if ($folded === $directory || str_starts_with($folded, $directory . '/')) {
                return true;
            }
        }
        return !str_contains($path, '/') && str_ends_with($folded, '.zip');
    }

    private static function isDataless(string $path): bool
    {
        if (PHP_OS_FAMILY !== 'Darwin') {
            return false;
        }
        $process = proc_open(
            ['stat', '-f', '%Sf', $path],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        if (!is_resource($process)) {
            return false;
        }
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return proc_close($process) === 0 && is_string($stdout) && str_contains($stdout, 'dataless');
    }

    /** @param list<string> $arguments */
    private static function git(string $root, array $arguments, bool $trim = true): string
    {
        if (!function_exists('proc_open')) {
            throw new RuntimeException('proc_open is required to capture Git release identity.');
        }
        $process = proc_open(
            array_merge(['git', '-C', $root], $arguments),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start Git identity command.');
        }
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        if ($exitCode !== 0 || !is_string($stdout)) {
            throw new RuntimeException('Git identity command failed: ' . trim((string) $stderr));
        }
        return $trim ? trim($stdout) : $stdout;
    }
}

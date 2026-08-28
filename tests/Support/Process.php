<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Tests\Support;

use RuntimeException;

final class Process
{
    /** @param list<string> $command @param array<string,string> $environment */
    public static function run(array $command, array $environment = [], int $timeoutSeconds = 30, string $stdin = ''): array
    {
        if (!function_exists('proc_open')) {
            throw new \Vpn\Cabinet\Tests\Framework\SkipTest('Required proc_open function is unavailable.');
        }
        $descriptor = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open($command, $descriptor, $pipes, BASE_PATH, array_replace($_ENV, $environment));
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start process: ' . implode(' ', $command));
        }
        if ($stdin !== '') {
            fwrite($pipes[0], $stdin);
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + $timeoutSeconds;
        do {
            $stdout .= stream_get_contents($pipes[1]) ?: '';
            $stderr .= stream_get_contents($pipes[2]) ?: '';
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            if (microtime(true) >= $deadline) {
                proc_terminate($process, 9);
                throw new RuntimeException('Process timeout: ' . implode(' ', $command));
            }
            usleep(10000);
        } while (true);
        $stdout .= stream_get_contents($pipes[1]) ?: '';
        $stderr .= stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = (int) ($status['exitcode'] ?? -1);
        $closed = proc_close($process);
        if ($exitCode < 0 && $closed >= 0) {
            $exitCode = $closed;
        }
        return ['exit_code' => $exitCode, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    /** @param list<list<string>> $commands @return list<array{exit_code:int,stdout:string,stderr:string}> */
    public static function runConcurrent(array $commands, int $timeoutSeconds = 30): array
    {
        if (!function_exists('proc_open')) {
            throw new \Vpn\Cabinet\Tests\Framework\SkipTest('Required proc_open function is unavailable.');
        }
        $running = [];
        foreach ($commands as $command) {
            $pipes = [];
            $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, BASE_PATH);
            if (!is_resource($process)) {
                throw new RuntimeException('Cannot start concurrent process: ' . implode(' ', $command));
            }
            fclose($pipes[0]);
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);
            $running[] = ['process' => $process, 'pipes' => $pipes, 'stdout' => '', 'stderr' => '', 'status' => null];
        }
        $deadline = microtime(true) + $timeoutSeconds;
        while (true) {
            $active = 0;
            foreach ($running as &$item) {
                $item['stdout'] .= stream_get_contents($item['pipes'][1]) ?: '';
                $item['stderr'] .= stream_get_contents($item['pipes'][2]) ?: '';
                if (is_array($item['status']) && !$item['status']['running']) {
                    continue;
                }
                $status = proc_get_status($item['process']);
                $item['status'] = $status;
                if ($status['running']) {
                    $active++;
                }
            }
            unset($item);
            if ($active === 0) {
                break;
            }
            if (microtime(true) >= $deadline) {
                foreach ($running as $item) {
                    proc_terminate($item['process'], 9);
                }
                throw new RuntimeException('Concurrent process timeout.');
            }
            usleep(10000);
        }
        $results = [];
        foreach ($running as $item) {
            $item['stdout'] .= stream_get_contents($item['pipes'][1]) ?: '';
            $item['stderr'] .= stream_get_contents($item['pipes'][2]) ?: '';
            fclose($item['pipes'][1]);
            fclose($item['pipes'][2]);
            $exitCode = (int) ($item['status']['exitcode'] ?? -1);
            $closed = proc_close($item['process']);
            if ($exitCode < 0 && $closed >= 0) {
                $exitCode = $closed;
            }
            $results[] = ['exit_code' => $exitCode, 'stdout' => $item['stdout'], 'stderr' => $item['stderr']];
        }
        return $results;
    }
}

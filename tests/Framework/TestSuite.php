<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Tests\Framework;

use Throwable;

final class TestSuite
{
    /** @var list<array{name:string,callback:callable(TestContext):void,xfail:?string}> */
    private array $tests = [];
    /** @var list<array{name:string,status:string,duration:float,message:string}> */
    private array $results = [];
    private readonly string $startedAt;
    private ?string $completedAt = null;

    public function __construct(
        private readonly string $name,
        private readonly bool $failOnSkip = true,
        private readonly bool $failOnXfail = false,
        private readonly ?string $testNamePrefix = null,
        /** @var array<string,mixed> */
        private readonly array $reportIdentity = [],
    ) {
        $this->startedAt = gmdate(DATE_ATOM);
    }

    public function test(string $name, callable $callback): void
    {
        if ($this->testNamePrefix !== null && !str_starts_with($name, $this->testNamePrefix)) {
            return;
        }
        $this->tests[] = ['name' => $name, 'callback' => $callback, 'xfail' => null];
    }

    public function knownGap(string $name, string $finding, callable $securityInvariant): void
    {
        if ($this->testNamePrefix !== null && !str_starts_with($name, $this->testNamePrefix)) {
            return;
        }
        $this->tests[] = ['name' => $name, 'callback' => $securityInvariant, 'xfail' => $finding];
    }

    public function run(): int
    {
        printf("SUITE %s PHP=%s\n", $this->name, PHP_VERSION);
        foreach ($this->tests as $test) {
            $context = new TestContext();
            $started = microtime(true);
            try {
                ($test['callback'])($context);
                if ($test['xfail'] !== null) {
                    $this->record($test['name'], 'XPASS', $started, 'Known gap unexpectedly passed: ' . $test['xfail']);
                } else {
                    $this->record($test['name'], 'PASS', $started, '');
                }
            } catch (SkipTest $exception) {
                $this->record($test['name'], 'SKIP', $started, $exception->getMessage());
            } catch (Throwable $exception) {
                if ($test['xfail'] !== null) {
                    $this->record($test['name'], 'XFAIL', $started, $test['xfail'] . ': ' . $exception->getMessage());
                } else {
                    $this->record($test['name'], 'FAIL', $started, $exception::class . ': ' . $exception->getMessage());
                }
            } finally {
                $context->cleanup();
            }
        }
        $this->completedAt = gmdate(DATE_ATOM);

        $counts = $this->statusCounts();
        printf(
            "SUMMARY %s tests=%d pass=%d fail=%d skip=%d xfail=%d xpass=%d\n",
            $this->name,
            count($this->results),
            $counts['PASS'],
            $counts['FAIL'],
            $counts['SKIP'],
            $counts['XFAIL'],
            $counts['XPASS'],
        );
        return ($counts['FAIL'] > 0 || $counts['XPASS'] > 0 || ($this->failOnSkip && $counts['SKIP'] > 0)
            || ($this->failOnXfail && $counts['XFAIL'] > 0)) ? 1 : 0;
    }

    public function writeJunit(string $path): void
    {
        $summary = $this->summary();
        $failures = count(array_filter($this->results, static fn (array $result): bool => in_array($result['status'], ['FAIL', 'XPASS'], true)));
        $skipped = count(array_filter($this->results, static fn (array $result): bool => in_array($result['status'], ['SKIP', 'XFAIL'], true)));
        $time = array_sum(array_column($this->results, 'duration'));
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= sprintf('<testsuite name="%s" tests="%d" failures="%d" skipped="%d" time="%.6f">', self::xml($this->name), count($this->results), $failures, $skipped, $time) . "\n";
        $xml .= "  <properties>\n";
        foreach ($summary as $name => $value) {
            if (is_array($value) || is_object($value)) {
                continue;
            }
            if (is_bool($value)) {
                $value = $value ? 'true' : 'false';
            } elseif ($value === null) {
                $value = '';
            }
            $xml .= sprintf('    <property name="%s" value="%s" />', self::xml((string) $name), self::xml((string) $value)) . "\n";
        }
        $xml .= "  </properties>\n";
        foreach ($this->results as $result) {
            $xml .= sprintf('  <testcase classname="%s" name="%s" time="%.6f">', self::xml($this->name), self::xml($result['name']), $result['duration']);
            if (in_array($result['status'], ['FAIL', 'XPASS'], true)) {
                $xml .= '<failure message="' . self::xml($result['message']) . '" />';
            } elseif (in_array($result['status'], ['SKIP', 'XFAIL'], true)) {
                $xml .= '<skipped message="' . self::xml($result['status'] . ': ' . $result['message']) . '" />';
            }
            $xml .= "</testcase>\n";
        }
        $xml .= "</testsuite>\n";
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new \RuntimeException('Cannot create JUnit directory: ' . $directory);
        }
        if (file_put_contents($path, $xml, LOCK_EX) === false) {
            throw new \RuntimeException('Cannot write JUnit report: ' . $path);
        }
    }

    /**
     * @return array{
     *   suite:string,tests:int,passed:int,failed:int,skipped:int,duration:float,
     *   xfailed:int,xpassed:int,status:string,results:list<array{name:string,status:string,duration:float,message:string}>
     * }
     */
    public function summary(): array
    {
        $counts = $this->statusCounts();
        $failed = $counts['FAIL'] + $counts['XPASS'];
        $strictFailure = $failed > 0
            || ($this->failOnSkip && $counts['SKIP'] > 0)
            || ($this->failOnXfail && $counts['XFAIL'] > 0);
        return $this->reportIdentity + [
            'suite' => $this->name,
            'tests' => count($this->results),
            'passed' => $counts['PASS'],
            'failed' => $failed,
            'skipped' => $counts['SKIP'],
            'duration' => round(array_sum(array_column($this->results, 'duration')), 6),
            'xfailed' => $counts['XFAIL'],
            'xpassed' => $counts['XPASS'],
            'started_at' => $this->startedAt,
            'completed_at' => $this->completedAt ?? gmdate(DATE_ATOM),
            'status' => $strictFailure ? 'FAIL' : 'PASS',
            'results' => $this->results,
        ];
    }

    public function writeSummaryJson(string $path): void
    {
        $json = json_encode($this->summary(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new \RuntimeException('Cannot create JSON summary directory: ' . $directory);
        }
        if (file_put_contents($path, $json, LOCK_EX) === false) {
            throw new \RuntimeException('Cannot write JSON summary report: ' . $path);
        }
    }

    private function record(string $name, string $status, float $started, string $message): void
    {
        $duration = microtime(true) - $started;
        $this->results[] = ['name' => $name, 'status' => $status, 'duration' => $duration, 'message' => $message];
        printf("[%s] %s (%.3fs)%s\n", $status, $name, $duration, $message !== '' ? ' - ' . $message : '');
    }

    /** @return array{PASS:int,FAIL:int,SKIP:int,XFAIL:int,XPASS:int} */
    private function statusCounts(): array
    {
        $counts = array_count_values(array_column($this->results, 'status'));
        foreach (['PASS', 'FAIL', 'SKIP', 'XFAIL', 'XPASS'] as $status) {
            $counts[$status] ??= 0;
        }
        return $counts;
    }

    private static function xml(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
    }
}

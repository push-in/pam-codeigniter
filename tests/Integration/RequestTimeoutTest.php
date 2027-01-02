<?php

declare(strict_types=1);

namespace Pam\CodeIgniter\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * PAM_REQUEST_TIMEOUT_MS sets how long a request may keep its worker before
 * PAM answers 504 and replaces the worker, as in pam-octane.
 */
final class RequestTimeoutTest extends TestCase
{
    public function testARequestPastTheTimeoutIs504AndTheReplacementWorkerServes(): void
    {
        $server = AppServer::start($this->pam(), environment: ['PAM_REQUEST_TIMEOUT_MS' => '200']);
        try {
            $slow = $server->request('GET', '/sleep?ms=500');
            // until its replacement is up, the worker PAM retires answers
            // 503 with Retry-After, and a client retries
            $refused = [];
            $deadline = \microtime(true) + 20;
            while (($fast = $server->request('GET', '/sleep?ms=0'))['status'] === 503 && \microtime(true) < $deadline) {
                $refused[] = $fast;
                \usleep(100_000);
            }
            $log = $server->log();
        } finally {
            $server->stop();
        }

        self::assertSame(504, $slow['status'], $log);
        self::assertSame(200, $fast['status'], $log);
        self::assertSame('{"slept":true}', $fast['body']);
        foreach ($refused as $response) {
            self::assertArrayHasKey('retry-after', $response['headers'], $log);
        }
    }

    public function testWithoutTheVariableTheSameRequestIsServed(): void
    {
        $server = AppServer::start($this->pam());
        try {
            $response = $server->request('GET', '/sleep?ms=500');
            $log = $server->log();
        } finally {
            $server->stop();
        }

        self::assertSame(200, $response['status'], $log);
        self::assertSame('{"slept":true}', $response['body']);
    }

    public function testZeroDisablesTheTimeout(): void
    {
        // listen() wants a positive number: 0 must not reach it as is
        $server = AppServer::start($this->pam(), environment: ['PAM_REQUEST_TIMEOUT_MS' => '0']);
        try {
            $response = $server->request('GET', '/sleep?ms=500');
            $log = $server->log();
        } finally {
            $server->stop();
        }

        self::assertSame(200, $response['status'], $log);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidTimeouts(): iterable
    {
        yield 'not a number' => ['abc', "'abc'"];
        yield 'negative' => ['-1', "'-1'"];
        yield 'fraction' => ['1.5', "'1.5'"];
        yield 'over a year' => ['31536000001', "'31536000001'"];
        yield 'control characters are escaped' => ["1\n2", "'1\\n2'"];
    }

    #[DataProvider('invalidTimeouts')]
    public function testAnInvalidValueStopsTheWorkerWithAMessage(string $value, string $quoted): void
    {
        $result = AppServer::failToBoot($this->pam(), null, environment: ['PAM_REQUEST_TIMEOUT_MS' => $value]);

        self::assertStringContainsString(
            'pam-codeigniter: PAM_REQUEST_TIMEOUT_MS must be a number of milliseconds from 0 to 31536000000 (0 disables the timeout), not '.$quoted.'.',
            $result['log'],
        );
        self::assertMatchesRegularExpression('/exited before readiness with exit status: 78\b/', $result['log']);
        self::assertStringNotContainsString('#0 ', $result['log']);
        self::assertNotSame(0, $result['exitCode'], $result['log']);
    }

    private function pam(): string
    {
        $pam = AppServer::pam();
        if ($pam === null) {
            self::markTestSkipped('PAM is not installed (set PAM_BINARY or put pam on the PATH).');
        }

        return $pam;
    }
}

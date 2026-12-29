<?php

declare(strict_types=1);

namespace Pam\CodeIgniter\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * A real CodeIgniter 4 application served by `vendor/bin/pam-codeigniter
 * start`, over HTTP. One worker, so that every request reaches the
 * application the previous one left behind: what one visitor sets must not
 * reach the next.
 *
 * @phpstan-import-type Response from AppServer
 */
final class ApplicationTest extends TestCase
{
    private static ?AppServer $server = null;

    public static function setUpBeforeClass(): void
    {
        $pam = AppServer::pam();
        if ($pam === null) {
            return;
        }

        self::$server = AppServer::start($pam);
        self::$server->request('GET', '/setup');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server === null) {
            return;
        }

        $log = self::$server->log();
        $free = self::$server->stop();
        self::$server = null;
        // the launcher hands its process to PAM: SIGTERM to it stops the workers
        self::assertTrue($free, "the port is still taken after SIGTERM:\n".$log);
    }

    public function testTheApplicationIsBootedOnceAndServesTheWeb(): void
    {
        $first = $this->json($this->server()->request('GET', '/state'));
        $second = $this->json($this->server()->request('GET', '/state'));

        // `pam` in pam start workers after PAM 2.2.44, `embed` before
        self::assertContains($first['sapi'], ['embed', 'pam']);
        self::assertSame($first['pid'], $second['pid']);
        self::assertSame(1, \is_int($first['visits']) && \is_int($second['visits']) ? $second['visits'] - $first['visits'] : null);
    }

    public function testRouteParametersAndQueryBelongToTheirRequest(): void
    {
        self::assertSame(['id' => 42, 'fields' => 'name'], $this->json($this->server()->request('GET', '/users/42?fields=name')));
        self::assertSame(['id' => 7, 'fields' => null], $this->json($this->server()->request('GET', '/users/7')));

        $this->server()->request('GET', '/state?q=secret', ['X-Token' => 'secret']);
        $state = $this->json($this->server()->request('GET', '/state'));
        self::assertNull($state['q']);
        self::assertSame('', $state['token']);
    }

    public function testUnknownRouteIs404(): void
    {
        $response = $this->server()->request('GET', '/nope');

        self::assertSame(404, $response['status']);
    }

    public function testAnExceptionGetsTheErrorPageAndTheWorkerGoesOn(): void
    {
        $before = $this->json($this->server()->request('GET', '/state'));
        $response = $this->server()->request('GET', '/boom', ['Accept' => 'text/html']);

        self::assertSame(500, $response['status']);
        // CodeIgniter's production page: no message, no trace
        self::assertStringContainsString('Whoops!', $response['body']);
        self::assertStringNotContainsString('boom', \strip_tags($response['body']));

        $after = $this->json($this->server()->request('GET', '/state'));
        self::assertSame($before['pid'], $after['pid']);
    }

    public function testDevelopmentShowsTheDetailedExceptionPage(): void
    {
        // app/Config/Boot/development.php turns display_errors on; PAM turns
        // it off in its workers unless exposeErrors is set
        $pam = AppServer::pam();
        if ($pam === null) {
            self::markTestSkipped('PAM is not installed (set PAM_BINARY or put pam on the PATH).');
        }

        $server = AppServer::start($pam, 1, 'development');
        try {
            $response = $server->request('GET', '/boom', ['Accept' => 'text/html']);
        } finally {
            $server->stop();
        }

        self::assertSame(500, $response['status']);
        self::assertStringContainsString('RuntimeException', $response['body']);
        self::assertStringNotContainsString('Whoops!', $response['body']);
    }

    public function testABootFailureInProductionIsReportedOnStderr(): void
    {
        // in production, CodeIgniter's exception handler, in place once
        // Boot::bootWorker() has run, prints nothing and exits with 0
        $pam = AppServer::pam();
        if ($pam === null) {
            self::markTestSkipped('PAM is not installed (set PAM_BINARY or put pam on the PATH).');
        }

        $result = AppServer::failToBoot($pam, 'app/Config/WorkerMode.php');

        self::assertStringContainsString(
            'pam-codeigniter: the application failed to boot: LogicException: Config\\WorkerMode is missing: copy app/Config/WorkerMode.php',
            $result['log'],
        );
        self::assertMatchesRegularExpression('/exited before readiness with exit status: 70\b/', $result['log']);
        // the message, not the trace, which can hold secrets
        self::assertStringNotContainsString('#0 ', $result['log']);
        self::assertNotSame(0, $result['exitCode'], $result['log']);
    }

    public function testHtmlErrorPagesAreServedAsHtml(): void
    {
        // CodeIgniter echoes its HTML error pages without a Content-Type and
        // relies on PHP's default_mimetype, as every PHP SAPI applies it.
        // PAM labels a body without one text/plain, and a browser would show
        // the page's source.
        foreach (['/boom' => 500, '/no-such-page' => 404] as $target => $status) {
            $response = $this->server()->request('GET', $target, ['Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8']);

            self::assertSame($status, $response['status'], $target);
            self::assertSame(['text/html; charset=UTF-8'], $response['headers']['content-type'] ?? null, $target);
        }

        // a JSON answer keeps the type CodeIgniter gives it
        $json = $this->server()->request('GET', '/no-such-page', ['Accept' => 'application/json']);
        self::assertSame(404, $json['status']);
        self::assertStringStartsWith('application/json', $json['headers']['content-type'][0] ?? '');
    }

    public function testFiltersRunBeforeAndAfterTheController(): void
    {
        $denied = $this->server()->request('GET', '/admin');
        self::assertSame(403, $denied['status']);
        self::assertSame('forbidden', $denied['body']);
        self::assertArrayNotHasKey('x-filtered', $denied['headers']);

        $allowed = $this->server()->request('GET', '/admin', ['X-Token' => 'secret']);
        self::assertSame(200, $allowed['status']);
        self::assertSame('admin area', $allowed['body']);
        self::assertSame(['yes'], $allowed['headers']['x-filtered'] ?? null);

        // the header of the previous request does not open the door
        self::assertSame(403, $this->server()->request('GET', '/admin')['status']);
    }

    public function testDatabaseWritesAreKeptAndAnUnfinishedTransactionIsRolledBack(): void
    {
        $text = 'note '.\bin2hex(\random_bytes(4));
        $created = $this->server()->request('POST', '/notes', ['Content-Type' => 'application/x-www-form-urlencoded'], \http_build_query(['text' => $text]));
        self::assertSame(201, $created['status'], $created['body']);

        $notes = $this->json($this->server()->request('GET', '/notes'))['notes'];
        self::assertIsArray($notes);
        self::assertContains($text, $notes);

        self::assertSame(['open' => 1], $this->json($this->server()->request('GET', '/notes/unfinished')));

        $after = $this->json($this->server()->request('GET', '/notes'))['notes'];
        self::assertSame($notes, $after);
        self::assertNotContains('never committed', $after);
    }

    public function testTheSessionBelongsToItsCookie(): void
    {
        $login = $this->server()->request('GET', '/login/ada');
        self::assertSame(['user' => 'ada'], $this->json($login));
        $cookie = $this->sessionCookie($login);

        self::assertSame(['user' => 'ada'], $this->json($this->server()->request('GET', '/me', ['Cookie' => $cookie])));
        // another visitor, on the same worker, right after
        self::assertSame(['user' => null], $this->json($this->server()->request('GET', '/me')));
        self::assertSame(['user' => 'ada'], $this->json($this->server()->request('GET', '/me', ['Cookie' => $cookie])));
    }

    public function testUploadedFilesReachTheRequestAndNotTheNextOne(): void
    {
        $content = \random_bytes(70_000);
        [$headers, $body] = AppServer::multipart('document', 'report.bin', $content);

        $uploaded = $this->json($this->server()->request('POST', '/upload', $headers, $body));
        self::assertSame(['name' => 'report.bin', 'size' => 70_000, 'sha1' => \sha1($content)], $uploaded);

        $next = $this->server()->request('POST', '/upload');
        self::assertSame(422, $next['status']);
        self::assertSame(['files' => 0], $this->json($next));

        $state = $this->json($this->server()->request('GET', '/state'));
        self::assertSame([], $state['post']);
        self::assertSame(0, $state['files']);
    }

    /**
     * DownloadResponse::send() ends every output buffer, PAM's too.
     */
    public function testADownloadIsSentWhole(): void
    {
        foreach ([1, 2] as $attempt) {
            $response = $this->server()->request('GET', '/download');

            self::assertSame(200, $response['status'], 'attempt '.$attempt);
            self::assertSame("id,name\n1,Ada\n", $response['body']);
            self::assertStringStartsWith('text/csv', $response['headers']['content-type'][0] ?? '');
            self::assertStringContainsString('attachment; filename="report.csv"', $response['headers']['content-disposition'][0] ?? '');
        }

        self::assertSame(200, $this->server()->request('GET', '/users/1')['status']);
        self::assertStringNotContainsString('1,Ada', $this->server()->log());
    }

    public function testAControllerThatEndsEveryBufferStillGetsItsResponseOut(): void
    {
        $response = $this->server()->request('GET', '/buffers/ended');

        self::assertSame(200, $response['status']);
        self::assertSame('sent after the buffers ended', $response['body']);
        self::assertStringNotContainsString('sent after', $this->server()->log());
    }

    public function testARouteCanWaitOnPamsEventLoop(): void
    {
        $response = $this->server()->request('GET', '/wait');

        self::assertSame(200, $response['status']);
        self::assertSame('before the wait,{"waited":true}', $response['body']);
    }

    public function testServicesAreResetBetweenRequests(): void
    {
        self::assertSame(['locale' => 'fr'], $this->json($this->server()->request('GET', '/locale?set=fr')));
        self::assertSame(['locale' => 'en'], $this->json($this->server()->request('GET', '/locale')));
    }

    /**
     * CodeIgniter 4.7.7 leaves them as the previous request set them
     * (fixed in 4.7.8, codeigniter4/CodeIgniter4#10957).
     */
    public function testPhpsDefaultLocaleAndTimezoneComeBackFromTheAppConfig(): void
    {
        $defaults = ['locale' => 'en', 'timezone' => 'UTC'];

        self::assertSame($defaults, $this->json($this->server()->request('GET', '/defaults?change=1')));
        self::assertSame($defaults, $this->json($this->server()->request('GET', '/defaults')));
    }

    private function server(): AppServer
    {
        if (self::$server === null) {
            self::markTestSkipped('PAM is not installed (set PAM_BINARY or put pam on the PATH).');
        }

        return self::$server;
    }

    /**
     * @param Response $response
     * @return array<array-key, mixed>
     */
    private function json(array $response): array
    {
        $decoded = \json_decode($response['body'], true);
        self::assertIsArray($decoded, "not JSON ({$response['status']}): {$response['body']}");

        return $decoded;
    }

    /**
     * @param Response $response
     */
    private function sessionCookie(array $response): string
    {
        foreach ($response['headers']['set-cookie'] ?? [] as $cookie) {
            if (\str_starts_with($cookie, 'ci_session=')) {
                return \explode(';', $cookie, 2)[0];
            }
        }

        self::fail('no ci_session cookie in '.\json_encode($response['headers']));
    }
}

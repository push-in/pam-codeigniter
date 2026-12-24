<?php

declare(strict_types=1);

namespace Pam\CodeIgniter\Tests;

use CodeIgniter\HTTP\DownloadResponse;
use Pam\CodeIgniter\Worker;
use PHPUnit\Framework\TestCase;

/**
 * Worker::handle() repeats the per-request steps of CodeIgniter's own worker
 * entry point. A CodeIgniter release that adds a step to that template must
 * fail here, not leak state in production.
 */
final class TemplateDriftTest extends TestCase
{
    public function testWorkerCallsEveryStepOfTheInstalledWorkerTemplate(): void
    {
        $template = \dirname(__DIR__).'/vendor/codeigniter4/framework/system/Commands/Worker/Views/frankenphp-worker.php.tpl';
        self::assertFileExists($template);

        $source = (string) \file_get_contents($template);
        $loop = \substr($source, (int) \strpos($source, '$handler = static function'));
        $templateCalls = self::calls($loop);
        $workerCalls = self::calls((string) \file_get_contents((string) (new \ReflectionClass(Worker::class))->getFileName()));

        // what FrankenPHP does itself, and PAM does in its place
        $runtimeOnly = ['frankenphp_handle_request'];

        self::assertNotEmpty($templateCalls);
        self::assertSame([], \array_values(\array_diff($templateCalls, $workerCalls, $runtimeOnly)), 'steps of '.$template.' that Worker does not run');
    }

    /**
     * Worker sends a DownloadResponse itself, with the steps of its send()
     * except ending every output buffer, which would end PAM's too.
     */
    public function testWorkerSendsADownloadWithTheStepsOfItsOwnSend(): void
    {
        $method = new \ReflectionMethod(DownloadResponse::class, 'send');
        $file = (string) $method->getFileName();
        $lines = \array_slice((array) \file($file), $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1);

        self::assertSame(
            ['ob_get_level', 'ob_end_clean', '->buildHeaders', '->sendHeaders', '->sendBody'],
            self::calls(\implode('', $lines)),
            'DownloadResponse::send() changed in '.$file.': update Worker::send()',
        );
    }

    /**
     * Function, static method and method names called in PHP code, comments left out.
     *
     * @return list<string>
     */
    private static function calls(string $code): array
    {
        $names = [];
        $tokens = \PhpToken::tokenize("<?php\n".\preg_replace('/^<\?php/', '', $code));
        foreach ($tokens as $index => $token) {
            if (!$token->is([\T_STRING, \T_NAME_FULLY_QUALIFIED])) {
                continue;
            }
            $next = $tokens[$index + 1] ?? null;
            if ($next === null || $next->text !== '(') {
                continue;
            }
            $name = \ltrim($token->text, '\\');
            $declaration = $tokens[$index - 2] ?? null;
            if ($declaration !== null && $declaration->is(\T_FUNCTION)) {
                // `function name(`: a declaration, not a call
                continue;
            }
            $previous = $tokens[$index - 1] ?? null;
            if ($previous !== null && $previous->is(\T_DOUBLE_COLON)) {
                // Worker imports the classes under the template's names
                $name = \ltrim($tokens[$index - 2]->text ?? '', '\\').'::'.$name;
            } elseif ($previous !== null && $previous->is([\T_OBJECT_OPERATOR, \T_NULLSAFE_OBJECT_OPERATOR])) {
                $name = '->'.$name;
            }
            $names[] = $name;
        }

        return \array_values(\array_unique($names));
    }
}

<?php

declare(strict_types=1);

namespace Netresearch\WebConsole\Test;

use Netresearch\WebConsole\Authentication\AuthenticationException;
use Netresearch\WebConsole\Authentication\CredentialVerifier;
use Netresearch\WebConsole\Command\CommandExecutor;
use Netresearch\WebConsole\Config;
use Netresearch\WebConsole\Rpc\InitialEnvironment;
use Netresearch\WebConsole\Rpc\JsonRpcException;
use Netresearch\WebConsole\Rpc\JsonRpcServer;
use Netresearch\WebConsole\Rpc\ParseContext;
use Netresearch\WebConsole\Rpc\RpcServer;
use Netresearch\WebConsole\WebConsole;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Integration tests for the {@see WebConsole} facade. Verifies the
 * dispatch decisions (configured vs. not, GET vs. POST) via the rendered
 * HTML rather than by mocking `$_SERVER` -- the facade only reads the
 * request method, so the tests toggle that variable directly.
 */
#[CoversClass(WebConsole::class)]
#[UsesClass(Config::class)]
#[UsesClass(CredentialVerifier::class)]
#[UsesClass(CommandExecutor::class)]
#[UsesClass(RpcServer::class)]
#[UsesClass(InitialEnvironment::class)]
#[UsesClass(JsonRpcServer::class)]
#[UsesClass(JsonRpcException::class)]
#[UsesClass(ParseContext::class)]
#[UsesClass(AuthenticationException::class)]
final class WebConsoleTest extends TestCase
{
    private const ENV_VARS = [
        'WEBCONSOLE_USER',
        'WEBCONSOLE_PASSWORD_HASH',
        'WEBCONSOLE_HOME_DIRECTORY',
        'WEBCONSOLE_NO_LOGIN',
    ];

    /** @var array<string, string|false> */
    private array $originalEnv = [];

    private ?string $originalRequestMethod = null;

    protected function setUp(): void
    {
        foreach (self::ENV_VARS as $name) {
            $this->originalEnv[$name] = getenv($name);
            putenv($name);
        }

        $previous                    = $_SERVER['REQUEST_METHOD'] ?? null;
        $this->originalRequestMethod = is_string($previous) ? $previous : null;
    }

    protected function tearDown(): void
    {
        foreach ($this->originalEnv as $name => $value) {
            if ($value === false) {
                putenv($name);

                continue;
            }

            putenv($name . '=' . $value);
        }

        if ($this->originalRequestMethod === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $this->originalRequestMethod;
        }
    }

    /**
     * A GET to an unconfigured deployment must render the "must be
     * configured" onboarding page, not the empty terminal shell -- the
     * operator has to know setup is incomplete.
     */
    #[Test]
    public function unconfiguredGetRendersConfigurePage(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';

        $html = $this->render();

        self::assertStringContainsString('must be configured', $html);
        self::assertStringContainsString('WEBCONSOLE_PASSWORD_HASH', $html);
    }

    /**
     * A GET with configured credentials renders the terminal shell
     * (recognisable by the `<body>` on an HTML class="no-js" document
     * that the jquery.terminal script bootstraps from).
     */
    #[Test]
    public function configuredGetRendersTerminalShell(): void
    {
        putenv('WEBCONSOLE_USER=admin');
        putenv('WEBCONSOLE_PASSWORD_HASH=' . password_hash('secret', PASSWORD_ARGON2ID));
        $_SERVER['REQUEST_METHOD'] = 'GET';

        $html = $this->render();

        self::assertStringContainsString('class="no-js"', $html);
        self::assertStringNotContainsString('must be configured', $html);
    }

    /**
     * `noLogin` configuration counts as "configured" and renders the
     * terminal shell even without a password hash.
     */
    #[Test]
    public function noLoginGetRendersTerminalShell(): void
    {
        putenv('WEBCONSOLE_NO_LOGIN=true');
        $_SERVER['REQUEST_METHOD'] = 'GET';

        $html = $this->render();

        self::assertStringContainsString('class="no-js"', $html);
    }

    /**
     * Without a login the script gets no login response, so the page
     * itself has to carry what that response would have told it.
     */
    #[Test]
    public function pageWithoutLoginTellsTheScriptAndStartsInTheHomeDirectory(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $home                      = sys_get_temp_dir();

        $html = $this->render(new WebConsole(new Config(noLogin: true, accounts: [], homeDirectory: $home)));

        self::assertStringContainsString('var __NO_LOGIN__ = true;', $html);
        self::assertStringContainsString('"path":' . json_encode($home, JSON_UNESCAPED_SLASHES), $html);
        self::assertStringContainsString('var __INITIAL_ENVIRONMENT__ = {"path":', $html);
        // The script reads both globals in its document-ready callback. Defining
        // them ahead of the bundle keeps them in place however early that runs.
        self::assertLessThan(
            strpos($html, 'Web-Console terminal bootstrapper'),
            strpos($html, 'var __INITIAL_ENVIRONMENT__ = {'),
        );
    }

    #[Test]
    public function pageWithoutLoginFallsBackToTheWorkingDirectoryForAMissingHome(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';

        $html = $this->render(new WebConsole(new Config(noLogin: true, accounts: [], homeDirectory: '/this/does/not/exist')));

        self::assertStringContainsString('"path":' . json_encode((string) getcwd(), JSON_UNESCAPED_SLASHES), $html);
    }

    #[Test]
    public function homeDirectoryCannotCloseTheScriptElement(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $root                      = sys_get_temp_dir() . '/web-console-' . bin2hex(random_bytes(8));
        $home                      = $root . '/</script>';

        mkdir($home, 0o700, true);

        try {
            $html = $this->render(new WebConsole(new Config(noLogin: true, accounts: [], homeDirectory: $home)));
        } finally {
            rmdir($home);
            rmdir($root . '/<');
            rmdir($root);
        }

        $backslash = chr(92);

        self::assertStringContainsString('/' . $backslash . 'u003C/script' . $backslash . 'u003E"', $html);
        self::assertStringNotContainsString($home, $html);
    }

    #[Test]
    public function pageWithLoginDefinesNeitherGlobal(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';

        $html = $this->render(new WebConsole(new Config(noLogin: false, accounts: ['a' => password_hash('b', PASSWORD_BCRYPT)], homeDirectory: '')));

        self::assertStringContainsString('<script', $html);
        self::assertStringNotContainsString('var __NO_LOGIN__', $html);
        self::assertStringNotContainsString('var __INITIAL_ENVIRONMENT__', $html);
    }

    /**
     * Security guardrail: the login stays on unless it is switched off
     * explicitly.
     */
    #[Test]
    public function loginStaysOnByDefaultAndRefusesACommandWithoutAToken(): void
    {
        putenv('WEBCONSOLE_USER=admin');
        putenv('WEBCONSOLE_PASSWORD_HASH=' . password_hash('secret', PASSWORD_BCRYPT));

        $config = Config::fromEnvironment();
        $server = new RpcServer($config, new CredentialVerifier(), new CommandExecutor());
        $token  = $server->login('admin', 'secret')['token'];

        self::assertFalse($config->noLogin);
        self::assertSame(['output' => 'ok'], $server->run($token, [], 'printf ok'));

        $this->expectException(AuthenticationException::class);

        $server->run('', [], 'printf ok');
    }

    /**
     * The dispatcher exposes the public non-static methods of the RPC target
     * and checks no token itself. The initial environment discloses server
     * details and checks none either, so it must not be one of them.
     */
    #[Test]
    public function initialEnvironmentIsNotAnRpcMethod(): void
    {
        $config     = new Config(noLogin: false, accounts: ['a' => password_hash('b', PASSWORD_BCRYPT)], homeDirectory: '');
        $dispatcher = new JsonRpcServer(new RpcServer($config, new CredentialVerifier(), new CommandExecutor()));

        self::assertStringContainsString(
            '"result":{"token":',
            $dispatcher->execute('{"jsonrpc":"2.0","method":"login","params":["a","b"],"id":1}'),
        );
        self::assertStringContainsString(
            '"code":-32601',
            $dispatcher->execute('{"jsonrpc":"2.0","method":"initialEnvironment","id":2}'),
        );
    }

    /**
     * Security guardrail: a page of another origin which frames the console
     * can steer clicks and keystrokes into it, and the requests that follow
     * come from the console's own origin.
     *
     * @param array<string, string> $environment
     */
    #[Test]
    #[DataProvider('loginModes')]
    public function pageCanOnlyBeFramedByItsOwnOrigin(array $environment): void
    {
        [$headers] = $this->requestOverHttp($environment, dirname(__DIR__) . '/webconsole.php');

        self::assertContains('X-Frame-Options: SAMEORIGIN', $headers);
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function loginModes(): iterable
    {
        yield 'login on' => [['WEBCONSOLE_USER' => 'admin', 'WEBCONSOLE_PASSWORD_HASH' => 'any']];
        yield 'login off' => [['WEBCONSOLE_NO_LOGIN' => '1']];
        yield 'unconfigured' => [[]];
    }

    /**
     * Replacing a header would drop what the embedding entry script has set,
     * a stricter restriction included.
     */
    #[Test]
    public function policiesOfTheEmbeddingScriptSurvive(): void
    {
        [$headers] = $this->requestThroughRouter(
            'header("X-Frame-Options: DENY"); header("Content-Security-Policy: frame-ancestors \'none\'");',
        );

        self::assertContains('X-Frame-Options: DENY', $headers);
        self::assertContains("Content-Security-Policy: frame-ancestors 'none'", $headers);
    }

    /**
     * Security guardrail: a `frame-ancestors` policy makes browsers ignore
     * `X-Frame-Options`. One added by the console would therefore loosen an
     * embedder's `DENY` to the console's own origin.
     */
    #[Test]
    public function noFrameAncestorsPolicyOverridesTheEmbeddersDeny(): void
    {
        [$headers] = $this->requestThroughRouter('header("X-Frame-Options: DENY");');

        self::assertContains('X-Frame-Options: DENY', $headers);
        self::assertSame(
            [],
            array_values(array_filter($headers, static fn (string $header): bool => stripos($header, 'frame-ancestors') !== false)),
        );
    }

    #[Test]
    public function pageRendersWithoutAWarningWhenOutputHasAlreadyStarted(): void
    {
        [, $body] = $this->requestThroughRouter('echo "early output"; flush();');

        self::assertStringStartsWith('early output<!DOCTYPE html>', $body);
        self::assertStringNotContainsString('Cannot modify header information', $body);
    }

    /**
     * Request the console through an entry script which runs `$prelude`
     * before it.
     *
     * @return array{list<string>, string}
     */
    private function requestThroughRouter(string $prelude): array
    {
        $router = (string) tempnam(sys_get_temp_dir(), 'web-console-router');

        file_put_contents($router, '<?php ' . $prelude . ' require ' . var_export(dirname(__DIR__) . '/webconsole.php', true) . ';');

        try {
            return $this->requestOverHttp(['WEBCONSOLE_NO_LOGIN' => '1'], $router);
        } finally {
            unlink($router);
        }
    }

    /**
     * `header()` has no observable effect on the CLI, so the headers are read
     * from a real response of PHP's built-in web server.
     *
     * @param array<string, string> $environment
     *
     * @return array{list<string>, string} response header lines and body
     */
    private function requestOverHttp(array $environment, string $router): array
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($probe);
        $address = (string) stream_socket_get_name($probe, false);
        fclose($probe);

        $server = proc_open(
            [PHP_BINARY, '-d', 'display_errors=1', '-d', 'output_buffering=0', '-S', $address, $router],
            [1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__),
            $environment,
        );
        self::assertIsResource($server);

        try {
            // The server announces itself once it accepts connections.
            self::assertStringContainsString('started', (string) fgets($pipes[2]));

            $response = fopen('http://' . $address . '/webconsole.php', 'r');
            self::assertIsResource($response);

            $headers = stream_get_meta_data($response)['wrapper_data'] ?? [];
            $body    = (string) stream_get_contents($response);
            fclose($response);

            self::assertIsArray($headers);

            return [array_values(array_filter($headers, is_string(...))), $body];
        } finally {
            proc_terminate($server);
            fclose($pipes[2]);
            proc_close($server);
        }
    }

    /**
     * Capture the facade's output rather than letting it stream to stdout
     * during the test run.
     */
    private function render(?WebConsole $console = null): string
    {
        $console ??= WebConsole::fromEnvironment();

        ob_start();
        $console->run();

        return (string) ob_get_clean();
    }
}

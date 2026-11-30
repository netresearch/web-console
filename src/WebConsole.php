<?php

declare(strict_types=1);

namespace Netresearch\WebConsole;

use Composer\InstalledVersions;
use Netresearch\WebConsole\Authentication\CredentialVerifier;
use Netresearch\WebConsole\Command\CommandExecutor;
use Netresearch\WebConsole\Rpc\InitialEnvironment;
use Netresearch\WebConsole\Rpc\JsonRpcServer;
use Netresearch\WebConsole\Rpc\RpcServer;

/**
 * Application facade.
 *
 * Wires the collaborators together (Config / CredentialVerifier /
 * CommandExecutor / RpcServer) and dispatches between the two things a
 * request can want: run the JSON-RPC endpoint (POST) or render the HTML
 * terminal shell (GET).
 *
 * Typical usage from the entry script:
 *
 *     \Netresearch\WebConsole\WebConsole::fromEnvironment()->run();
 */
final readonly class WebConsole
{
    /**
     * Hard cap on the RPC request body the dispatcher will accept. A
     * legitimate JSON-RPC envelope for this console is a few hundred
     * bytes; 1 MiB is comfortably above any real command + environment
     * payload but small enough that a stray / hostile request cannot
     * allocate unbounded memory on the PHP worker.
     */
    private const MAX_RPC_BODY_BYTES = 1_048_576;

    /**
     * @param Config $config runtime configuration snapshot
     */
    public function __construct(
        private Config $config,
    ) {
    }

    /**
     * Build an instance whose config is read from process environment
     * variables. Most callers want this over the raw constructor.
     */
    public static function fromEnvironment(): self
    {
        return new self(Config::fromEnvironment());
    }

    /**
     * Dispatch the current HTTP request:
     *
     *   - POST: JSON-RPC endpoint
     *   - GET (any other method): HTML page (terminal or "configure me")
     *
     * Bails out early when the environment is missing `proc_open()` (some
     * shared-hosting providers disable it via `disable_functions`).
     *
     * Sends output directly; does not return a response object.
     */
    public function run(): void
    {
        if (!function_exists('proc_open')) {
            $this->renderProcOpenMissing();

            return;
        }

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            $this->handleRpc();

            return;
        }

        $this->renderPage();
    }

    /**
     * HTTP adapter: read the POST body (bounded at 1 MiB as a defence-in-
     * depth guard on top of `post_max_size`), hand it to the transport-
     * agnostic {@see JsonRpcServer::execute()} and echo the response with
     * the correct Content-Type.
     *
     * A request that exceeds the size limit is rejected with HTTP 413 and
     * never reaches the dispatcher.
     */
    private function handleRpc(): void
    {
        $rawLength     = $_SERVER['CONTENT_LENGTH'] ?? 0;
        $contentLength = is_numeric($rawLength) ? (int) $rawLength : 0;

        if ($contentLength > self::MAX_RPC_BODY_BYTES) {
            http_response_code(413);

            if (!headers_sent()) {
                header('Content-Type: application/json');
            }

            echo json_encode([
                'jsonrpc' => '2.0',
                'error'   => ['code' => -32600, 'message' => 'Invalid Request', 'data' => 'request body exceeds ' . self::MAX_RPC_BODY_BYTES . ' bytes'],
                'id'      => null,
            ]);

            return;
        }

        $endpoints = new RpcServer(
            $this->config,
            new CredentialVerifier(),
            new CommandExecutor(),
        );
        $dispatcher = new JsonRpcServer($endpoints);

        $response = $dispatcher->execute((string) file_get_contents('php://input', length: self::MAX_RPC_BODY_BYTES));

        if (!headers_sent()) {
            header('Content-Type: application/json');
        }

        echo $response;
    }

    /**
     * Render a 500 page explaining that `proc_open()` is disabled on the
     * host. The script cannot do anything useful without it, so we bail
     * out with an actionable hint instead of the default fatal error.
     */
    private function renderProcOpenMissing(): void
    {
        http_response_code(500);
        require __DIR__ . '/../templates/proc-open-missing.php';
    }

    /**
     * Render the HTML shell for the terminal. When no credentials are
     * configured, render the "Web Console must be configured" page instead
     * so operators know the deploy is incomplete.
     */
    private function renderPage(): void
    {
        $this->restrictFraming();

        $template           = $this->config->isConfigured() ? 'terminal' : 'configure';
        $head               = $this->readHead();
        $css                = $this->bundleCss();
        $js                 = $this->bundleJs();
        $initialEnvironment = $this->config->noLogin ? $this->encodeInitialEnvironment() : null;

        require __DIR__ . '/../templates/' . $template . '.php';
    }

    /**
     * Ask browsers to let only pages of the console's own origin frame it.
     * Another page could steer clicks and keystrokes into the frame, and the
     * resulting requests pass every origin check.
     */
    private function restrictFraming(): void
    {
        if (headers_sent()) {
            return;
        }

        // Appended, to keep a DENY of the embedding script. No frame-ancestors
        // policy: browsers would then ignore X-Frame-Options, that DENY too.
        header('X-Frame-Options: SAMEORIGIN', false);
    }

    /**
     * Encode the initial environment for use inside a `<script>` element.
     * JSON_HEX_TAG keeps a directory name from closing that element.
     */
    private function encodeInitialEnvironment(): string
    {
        return json_encode(
            InitialEnvironment::of($this->config),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG,
        );
    }

    /**
     * Return the `<head>` fragment that both templates share.
     */
    private function readHead(): string
    {
        return trim((string) file_get_contents(__DIR__ . '/../resources/html/head.html'));
    }

    /**
     * Concatenate the CSS assets into a single string ready to be inlined
     * into a `<style>` block: normalize reset + jquery.terminal theme +
     * project-specific styles.
     */
    private function bundleCss(): string
    {
        $normalize      = InstalledVersions::getInstallPath('necolas/normalize.css');
        $jqueryTerminal = InstalledVersions::getInstallPath('jcubic/jquery.terminal');

        return file_get_contents($normalize . '/normalize.css')
            . file_get_contents($jqueryTerminal . '/css/jquery.terminal.min.css')
            . file_get_contents(__DIR__ . '/../resources/css/webconsole.css');
    }

    /**
     * Concatenate the JS assets into a single string ready to be inlined
     * into a `<script>` block: jQuery + jquery.terminal + project-specific
     * behaviour.
     *
     * jquery.mousewheel is no longer needed (jquery.terminal 2.x uses the
     * native `wheel` event).
     */
    private function bundleJs(): string
    {
        $jquery         = InstalledVersions::getInstallPath('jquery/jquery-dist');
        $jqueryTerminal = InstalledVersions::getInstallPath('jcubic/jquery.terminal');

        return file_get_contents($jquery . '/dist/jquery.min.js')
            . file_get_contents($jqueryTerminal . '/js/jquery.terminal.min.js')
            . file_get_contents(__DIR__ . '/../resources/js/webconsole.js');
    }
}

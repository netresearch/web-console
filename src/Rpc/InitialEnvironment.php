<?php

declare(strict_types=1);

namespace Netresearch\WebConsole\Rpc;

use Netresearch\WebConsole\Config;

/**
 * Terminal environment snapshots (cwd + hostname) as the client holds them.
 *
 * Deliberately not part of {@see RpcServer}: every public method declared
 * there is callable over the wire, which would hand out these server
 * details without a token.
 */
final readonly class InitialEnvironment
{
    /**
     * The environment a new session starts in: the configured home
     * directory when it is a directory, otherwise the PHP process' cwd.
     *
     * @return array{path: string, hostname: ?string}
     */
    public static function of(Config $config): array
    {
        $home = $config->homeDirectory;

        return self::at($home !== '' && is_dir($home) ? $home : (string) getcwd());
    }

    /**
     * Build a terminal environment snapshot anchored at `$path`.
     *
     * @return array{path: string, hostname: ?string}
     */
    public static function at(string $path): array
    {
        return [
            'path'     => $path,
            'hostname' => function_exists('gethostname') ? (string) gethostname() : null,
        ];
    }
}

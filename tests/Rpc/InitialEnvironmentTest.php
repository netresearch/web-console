<?php

declare(strict_types=1);

namespace Netresearch\WebConsole\Test\Rpc;

use Netresearch\WebConsole\Config;
use Netresearch\WebConsole\Rpc\InitialEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(InitialEnvironment::class)]
#[UsesClass(Config::class)]
final class InitialEnvironmentTest extends TestCase
{
    /**
     * The terminal's prompt names the machine the commands run on.
     */
    #[Test]
    public function initialEnvironmentNamesTheHost(): void
    {
        $environment = InitialEnvironment::of(new Config(noLogin: true, accounts: [], homeDirectory: ''));

        self::assertSame(gethostname(), $environment['hostname']);
    }
}

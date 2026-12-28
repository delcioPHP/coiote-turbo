<?php

namespace Cabanga\CoioteTurbo;

use Cabanga\CoioteTurbo\Core\CoroutineRuntime;
use Cabanga\CoioteTurbo\Core\DatabaseGuard;
use Illuminate\Contracts\Foundation\Application;
use Mockery;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class DatabaseGuardTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    private function app($db)
    {
        $app = Mockery::mock(Application::class, \ArrayAccess::class);
        $app->shouldReceive('resolved')->with('db')->andReturn(true);
        $app->shouldReceive('offsetGet')->with('db')->andReturn($db);
        $app->shouldReceive('offsetGet')->with('log')->andReturn(Mockery::mock()->shouldIgnoreMissing());

        return $app;
    }

    public function test_it_rolls_back_a_transaction_left_open(): void
    {
        $pdo = Mockery::mock(PDO::class);
        $pdo->shouldReceive('inTransaction')->andReturn(true);
        $pdo->shouldReceive('rollBack')->once();

        $connection = Mockery::mock();
        $connection->shouldReceive('transactionLevel')->andReturn(1);
        $connection->shouldReceive('rollBack')->once()->with(0);
        $connection->shouldReceive('getRawPdo')->andReturn($pdo);

        $db = Mockery::mock();
        $db->shouldReceive('getConnections')->andReturn(['pgsql' => $connection]);
        $db->shouldNotReceive('purge');

        DatabaseGuard::reset($this->app($db));
        $this->addToAssertionCount(1);
    }

    public function test_it_purges_a_connection_that_cannot_roll_back(): void
    {
        $connection = Mockery::mock();
        $connection->shouldReceive('transactionLevel')->andThrow(new RuntimeException('gone'));

        $db = Mockery::mock();
        $db->shouldReceive('getConnections')->andReturn(['pgsql' => $connection]);
        $db->shouldReceive('purge')->once()->with('pgsql');

        DatabaseGuard::reset($this->app($db));
        $this->addToAssertionCount(1);
    }

    public function test_it_resolves_hook_flag_names(): void
    {
        if (! defined('SWOOLE_HOOK_TCP')) {
            define('SWOOLE_HOOK_TCP', 2);
        }
        $pgsql = defined('SWOOLE_HOOK_PDO_PGSQL') ? SWOOLE_HOOK_PDO_PGSQL : 0;

        $this->assertSame(SWOOLE_HOOK_TCP | $pgsql, CoroutineRuntime::hookFlags('SWOOLE_HOOK_TCP'));
        $this->assertSame($pgsql, CoroutineRuntime::hookFlags(0));
    }
}

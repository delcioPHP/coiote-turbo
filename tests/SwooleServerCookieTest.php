<?php

namespace Cabanga\CoioteTurbo;

use Cabanga\CoioteTurbo\Http\SwooleServer;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Response;
use Mockery;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Swoole\Http\Response as SwooleResponse;
use Symfony\Component\HttpFoundation\Cookie;

class SwooleServerCookieTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_it_sends_each_cookie_separately(): void
    {
        $response = new Response('ok');
        $response->headers->setCookie(Cookie::create('session', 'abc'));
        $response->headers->setCookie(Cookie::create('XSRF-TOKEN', 'def'));

        $sent = [];
        $swoole = Mockery::mock(SwooleResponse::class);
        $swoole->shouldReceive('header')->andReturnUsing(function ($name, $value) use (&$sent) {
            $sent[strtolower($name)][] = $value;

            return true;
        });
        $swoole->shouldReceive('status', 'end');

        $server = new SwooleServer(Mockery::mock(Application::class), []);
        (new ReflectionMethod($server, 'sendOptimizedResponse'))->invoke($server, $swoole, $response);

        $this->assertCount(1, $sent['set-cookie']);
        $this->assertCount(2, $sent['set-cookie'][0]);
        $this->assertStringStartsWith('session=abc', $sent['set-cookie'][0][0]);
        $this->assertStringStartsWith('XSRF-TOKEN=def', $sent['set-cookie'][0][1]);
    }
}

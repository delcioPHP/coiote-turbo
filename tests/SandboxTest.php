<?php

namespace Cabanga\CoioteTurbo;

use Cabanga\CoioteTurbo\Http\SwooleServer;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Mockery;
use Orchestra\Testbench\TestCase;
use ReflectionMethod;
use Swoole\Http\Request as SwooleRequest;
use Swoole\Http\Response as SwooleResponse;

/**
 * Sends consecutive requests through the server, as one worker would, and checks
 * that nothing from the first one is visible to the second.
 */
class SandboxTest extends TestCase
{
    private SwooleServer $server;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.key' => 'base64:' . base64_encode(str_repeat('a', 32)), 'app.name' => 'Original']);

        // Registered at boot: these must survive the reset between requests.
        Auth::viaRequest('by-header', fn ($r) => $r->header('x-user') ? new GenericUser(['id' => (int) $r->header('x-user')]) : null);
        config(['auth.guards.header' => ['driver' => 'by-header']]);
        Gate::define('is-one', fn (GenericUser $user) => $user->id === 1);

        Route::get('/probe', function () {
            if ($u = request()->query('u')) {
                Auth::setUser(new GenericUser(['id' => (int) $u]));
                Cookie::queue('secret', "of-$u");
                App::setLocale('pt');
                Config::set('app.name', "of-$u");
                View::share('owner', $u);
                URL::defaults(['tenant' => $u]);
                app()->instance('marker', $u);
                once(fn () => $u);
            }

            return [
                'auth_helper' => auth()->id(),
                'auth_facade' => Auth::id(),
                'guard' => Auth::guard('header')->id(),
                'can' => Gate::forUser(Auth::guard('header')->user() ?? new GenericUser(['id' => 0]))->allows('is-one'),
                'cookie' => Cookie::queued('secret')?->getValue(),
                'locale' => App::getLocale(),
                'name' => Config::get('app.name'),
                'shared' => View::shared('owner'),
                'defaults' => URL::getDefaultParameters(),
                'marker' => app()->bound('marker') ? app('marker') : null,
                'query' => request()->query('u'),
            ];
        });

        $this->server = new SwooleServer($this->app, []);
        \Cabanga\CoioteTurbo\Core\Sandbox::warm($this->app);
    }

    private function send(string $query = '', array $headers = []): array
    {
        $request = Mockery::mock(SwooleRequest::class);
        $request->server = ['request_method' => 'GET', 'request_uri' => '/probe', 'query_string' => $query];
        $request->header = ['host' => 'localhost', 'accept' => 'application/json'] + $headers;
        parse_str($query, $get);
        $request->get = $get;
        $request->shouldReceive('rawContent')->andReturn('');

        $body = null;
        $response = Mockery::mock(SwooleResponse::class);
        $response->shouldReceive('header', 'status');
        $response->shouldReceive('end')->andReturnUsing(function ($content) use (&$body) {
            $body = $content;

            return true;
        });

        (new ReflectionMethod($this->server, 'onRequest'))->invoke($this->server, $request, $response);

        $data = json_decode((string) $body, true);
        $this->assertIsArray($data, (string) $body);

        return $data;
    }

    public function test_nothing_from_one_request_reaches_the_next(): void
    {
        $first = $this->send('u=1', ['x-user' => '1']);
        $this->assertSame(1, $first['auth_facade']);
        $this->assertSame('of-1', $first['cookie']);
        $this->assertSame(1, $first['guard']);
        $this->assertTrue($first['can']);

        $second = $this->send();

        foreach (['auth_helper', 'auth_facade', 'guard', 'cookie', 'shared', 'marker', 'query'] as $key) {
            $this->assertNull($second[$key], $key);
        }
        $this->assertFalse($second['can']);
        $this->assertSame('en', $second['locale']);
        $this->assertSame('Original', $second['name']);
        $this->assertSame([], $second['defaults']);
    }

    public function test_guards_and_gates_registered_at_boot_keep_working(): void
    {
        $this->send('', ['x-user' => '1']);
        $second = $this->send('', ['x-user' => '2']);

        $this->assertSame(2, $second['guard']);
        $this->assertFalse($second['can']);
    }

    public function test_the_worker_application_is_restored_after_a_request(): void
    {
        $this->send('u=1');

        $this->assertSame($this->app, app());
        $this->assertSame('Original', config('app.name'));
    }
}

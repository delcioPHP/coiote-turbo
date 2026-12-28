<?php
namespace Cabanga\CoioteTurbo\Core;

use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Routing\CompiledRouteCollection;
use Illuminate\Support\Facades\Facade;

/**
 * Gives every request its own copy of the application.
 *
 * The copy is shallow: heavy services (router, events, database) are resolved once
 * per worker and pointed at the copy, while everything that holds request state is
 * copied or reset. Only one request at a time may use a worker's application.
 */
class Sandbox
{
    /** Services resolved before the first request, so every copy shares them. */
    private const WARM = [
        'events', 'router', 'url', 'view', 'db', 'log', 'cache', 'cookie',
        'session', 'translator', 'auth', 'queue', Gate::class, HttpKernel::class,
    ];

    /** Entries of the old "flush" list that the sandbox already takes care of. */
    public const HANDLED = [
        'auth', 'translator', 'session', 'session.store', 'view', 'view.finder',
        'events', 'router', 'routes', 'url', 'redirect', 'request', 'blade.compiler',
    ];

    public static function warm(Application $app): void
    {
        foreach (self::WARM as $service) {
            if ($app->bound($service)) {
                $app->make($service);
            }
        }
    }

    public static function create(Application $app): Application
    {
        $sandbox = clone $app;

        $sandbox->instance('app', $sandbox);
        $sandbox->instance(Container::class, $sandbox);
        $sandbox->instance('config', clone $app['config']);

        // These keep per-request values in their own properties.
        foreach (['url', 'view', Gate::class] as $service) {
            if ($app->resolved($service)) {
                $sandbox->instance($service, clone $app->make($service));
            }
        }
        $sandbox->forgetInstance('redirect');

        // Services the user asked to have rebuilt on every request.
        foreach (array_diff($app['config']->get('coioteTurbo.flush', []), self::HANDLED) as $service) {
            $sandbox->forgetInstance($service);
        }
        $sandbox->forgetScopedInstances();

        self::activate($sandbox);
        self::pointAt($sandbox);
        self::flushState($sandbox);

        return $sandbox;
    }

    public static function release(Application $app, Application $sandbox): void
    {
        try {
            self::flushState($sandbox);
        } finally {
            self::activate($app);
            self::pointAt($app);
        }
    }

    /**
     * Clears what Laravel's shared services remember from the last request or job.
     */
    public static function flushState(Application $app): void
    {
        if ($app->resolved('auth')) {
            $app->make('auth')->forgetGuards();
        }
        $app->forgetInstance('auth.driver');

        if ($app->resolved('session')) {
            $app->make('session')->forgetDrivers();
        }
        $app->forgetInstance('session.store');

        if ($app->resolved('cookie')) {
            $app->make('cookie')->flushQueuedCookies();
        }

        if ($app->resolved('translator')) {
            $locale = $app['config']->get('app.locale');
            $translator = $app->make('translator');
            $translator->setLocale($locale);
            $translator->setFallback($app['config']->get('app.fallback_locale'));

            if (class_exists(\Carbon\Carbon::class)) {
                \Carbon\Carbon::setLocale($locale);
            }
        }

        if ($app->resolved('log')) {
            $log = $app->make('log');
            if (method_exists($log, 'flushSharedContext')) {
                $log->flushSharedContext();
            }
            if (method_exists($log, 'withoutContext')) {
                $log->withoutContext();
            }
        }

        if ($app->resolved('cache') && $app['config']->get('cache.stores.array')) {
            $app->make('cache')->store('array')->flush();
        }

        if (class_exists(\Illuminate\Support\Once::class)) {
            \Illuminate\Support\Once::flush();
        }
    }

    /** Makes app() and the facades answer from the given application. */
    private static function activate(Application $app): void
    {
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
    }

    /** Hands the application to the shared services that keep a reference to it. */
    private static function pointAt(Application $app): void
    {
        foreach (['auth', 'db', 'log', 'cache', 'queue', 'mail.manager', HttpKernel::class] as $service) {
            if ($app->resolved($service)) {
                $instance = $app->make($service);
                if (method_exists($instance, 'setApplication')) {
                    $instance->setApplication($app);
                }
            }
        }

        foreach (['session', Gate::class, 'view', 'validator'] as $service) {
            if ($app->resolved($service)) {
                $instance = $app->make($service);
                if (method_exists($instance, 'setContainer')) {
                    $instance->setContainer($app);
                }
            }
        }

        if ($app->resolved('view')) {
            $app->make('view')->share('app', $app);
        }

        if ($app->resolved('router')) {
            $router = $app->make('router');
            $router->setContainer($app);

            $routes = $router->getRoutes();
            if ($routes instanceof CompiledRouteCollection) {
                $routes->setContainer($app);
            }
        }
    }
}

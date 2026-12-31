<?php

namespace Cabanga\CoioteTurbo;

use Cabanga\CoioteTurbo\Queue\TurboWorker;
use Cabanga\CoioteTurbo\Queue\WorkerLoop;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Config;
use Mockery;
use Orchestra\Testbench\TestCase;
use ReflectionMethod;
use RuntimeException;

class WorkerLoopTest extends TestCase
{
    public function test_config_and_locale_are_restored_after_a_job(): void
    {
        config(['app.name' => 'Original', 'app.locale' => 'en']);
        $worker = Mockery::mock(TurboWorker::class)->makePartial();
        $loop = new WorkerLoop($this->app, ['memory' => 128]);
        (new ReflectionMethod($loop, 'configureWorkerCallbacks'))->invoke($loop, $worker);

        foreach (['first', 'second'] as $job) {
            App::setLocale('pt');
            Config::set('app.name', $job);
            ($worker->afterJobProcessedCallback)();

            $this->assertSame('en', App::getLocale());
            $this->assertSame('Original', config('app.name'));
            $this->assertSame('Original', Config::get('app.name'));
        }
    }

    public function test_a_failed_job_is_stored(): void
    {
        $job = Mockery::mock(Job::class);
        $job->shouldReceive('getQueue')->andReturn('emails');
        $job->shouldReceive('getRawBody')->andReturn('{}');
        $error = new RuntimeException('boom');

        $failer = Mockery::mock();
        $failer->shouldReceive('log')->once()->with('database', 'emails', '{}', $error);
        $this->app->instance('queue.failer', $failer);

        $loop = new WorkerLoop($this->app, []);
        (new ReflectionMethod($loop, 'logFailedJobs'))->invoke($loop);
        $this->app['events']->dispatch(new JobFailed('database', $job, $error));
    }
}

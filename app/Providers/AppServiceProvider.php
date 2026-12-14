<?php

namespace App\Providers;

use App\Console\ServeCommand;
use App\Listeners\RecordLoginAttempt;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Console\Application as ConsoleApplication;
use Illuminate\Foundation\Console\ServeCommand as FrameworkServeCommand;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // ArtisanServiceProvider is deferred and rebinds the framework serve
        // command after this provider boots. Replace that binding once Artisan
        // starts, before the command is resolved.
        ConsoleApplication::starting(function () {
            $this->app->singleton(FrameworkServeCommand::class, fn () => new ServeCommand);
        });

        Vite::prefetch(concurrency: 3);

        Event::listen(Login::class, [RecordLoginAttempt::class, 'successful']);
        Event::listen(Failed::class, [RecordLoginAttempt::class, 'failed']);
        Event::listen(Lockout::class, [RecordLoginAttempt::class, 'lockedOut']);
    }
}

<?php

declare(strict_types=1);

namespace Oki\ModuleTest;

use Illuminate\Support\ServiceProvider;
use Oki\ModuleTest\Console\ModuleTestCommand;

/** Puts `module:test` on `php artisan`, and its one setting where `config('module-test')` finds it. */
final class ModuleTestServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/module-test.php', 'module-test');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([ModuleTestCommand::class]);
        }
    }
}

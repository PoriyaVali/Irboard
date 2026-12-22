<?php

namespace App\Providers;

use App\Node\Changes;
use App\Protocols\Mihomo\ProtocolRegistry;
use App\Services\LocalNodePorts;
use App\Support\BootCache;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        // Ignition records every query and log line of a request for its error
        // page, which only exists with APP_DEBUG on. It is therefore not
        // discovered (composer.json) but registered here when it can be seen.
        if (config('app.debug') && class_exists(\Facade\Ignition\IgnitionServiceProvider::class)) {
            $this->app->register(\Facade\Ignition\IgnitionServiceProvider::class);
        }
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        // Only once something renders a view: building the view factory for
        // every API request would be wasted.
        $this->callAfterResolving('view', function ($view) {
            $view->addNamespace('theme', public_path() . '/theme');
        });

        // A node saved or deleted may open or close a port on this server: the
        // server-config agent reconciles every minute, and at once when asked.
        $models = LocalNodePorts::NODE_MODELS;
        foreach (ProtocolRegistry::types() as $type) {
            $models[] = ProtocolRegistry::model($type);
        }
        // By event name rather than $model::saved(): that loads all thirty
        // model classes on every request, almost none of which saves a node.
        $names = [];
        foreach (array_unique($models) as $model) {
            $names[] = "eloquent.saved: {$model}";
            $names[] = "eloquent.deleted: {$model}";
        }
        $this->app['events']->listen($names, static function () { LocalNodePorts::markDirty(); });

        // Answers prepared for the nodes hold until the database changes.
        Changes::watch($this->app['events']);

        // Asked to forget or renew a cache: that includes php-fpm's own.
        $this->app['events']->listen(CommandFinished::class, function ($event) {
            if (in_array($event->command, ['config:clear', 'config:cache', 'route:clear', 'route:cache', 'optimize', 'optimize:clear'], true)) {
                BootCache::forget($this->app->basePath());
            }
        });
    }
}

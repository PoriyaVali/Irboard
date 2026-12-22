<?php

namespace App\Support;

use Illuminate\Foundation\Application as LaravelApplication;

/**
 * Laravel's application with its configuration and route caches taken from
 * BootCache wherever that applies (php-fpm); everywhere else unchanged.
 */
class Application extends LaravelApplication
{
    private ?BootCache $bootCache = null;
    private ?string $bootId = null;

    public function __construct($basePath = null)
    {
        parent::__construct($basePath);

        $cache = $this->bootCache = BootCache::open($this->basePath());
        $this->bootId = $cache === null ? null : $cache->id();
        if ($cache !== null && $cache->begin()) {
            $this->booted(function () use ($cache) {
                $cache->capture($this['config']->all());
            });
            $this->terminating(function () use ($cache) {
                $cache->store($this['router']->getRoutes());
            });
        }
    }

    /**
     * Names the exact settings and code this request runs with, for an answer
     * that is to be given again without starting Laravel (App\Node\FastLane).
     * Null where nobody could check it: outside php-fpm, or without a cache.
     */
    public function bootId(): ?string
    {
        return $this->bootId;
    }

    public function boot()
    {
        parent::boot();
        // Whoever asks for the paths below after this is config:clear or one
        // of its relatives, run by a controller. They are meant for the files
        // that webman, Horizon and artisan read.
        $this->bootCache = null;
    }

    public function getCachedConfigPath()
    {
        return $this->bootCache ? $this->bootCache->configPath() : parent::getCachedConfigPath();
    }

    public function getCachedRoutesPath()
    {
        return $this->bootCache ? $this->bootCache->routesPath() : parent::getCachedRoutesPath();
    }
}

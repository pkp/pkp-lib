<?php

/**
 * @file classes/cache/OpcacheServiceProvider.php
 *
 * @class OpcacheServiceProvider
 *
 * @brief Registers the "opcache" cache driver on pkp's own copy of the store, as
 *  ElcoBvg\Opcache\ServiceProvider did with the package's store.
 */

namespace PKP\cache;

use ElcoBvg\Opcache\Repository;
use Illuminate\Cache\TagSet;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\ServiceProvider;

class OpcacheServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Cache::extend('opcache', function () {
            $store = new OpcacheStore();
            return new Repository($store, new TagSet($store));
        });

        // Extend Collection to implement the __set_state magic method
        if (!Collection::hasMacro('__set_state')) {
            Collection::macro('__set_state', fn (array $array) => new Collection($array['items']));
        }
    }
}

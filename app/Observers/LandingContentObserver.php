<?php

namespace App\Observers;

use App\Support\LandingContentCache;

class LandingContentObserver
{
    public function saved(object $model): void
    {
        LandingContentCache::forget();
    }

    public function deleted(object $model): void
    {
        LandingContentCache::forget();
    }

    public function restored(object $model): void
    {
        LandingContentCache::forget();
    }
}

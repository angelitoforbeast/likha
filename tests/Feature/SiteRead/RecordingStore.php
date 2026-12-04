<?php

namespace Tests\Feature\SiteRead;

use Illuminate\Cache\ArrayStore;

/** An array cache store that remembers every key written (put, add, increment, forever). */
class RecordingStore extends ArrayStore
{
    public static array $written = [];

    public function put($key, $value, $seconds)
    {
        self::$written[] = $key;

        return parent::put($key, $value, $seconds);
    }

    public function increment($key, $value = 1)
    {
        self::$written[] = $key;

        return parent::increment($key, $value);
    }

    public function forever($key, $value)
    {
        self::$written[] = $key;

        return parent::forever($key, $value);
    }
}

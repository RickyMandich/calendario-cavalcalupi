<?php

namespace App\Support;

/**
 * URL delle icone generate nel build (public/build/icons).
 *
 * La versione dell'app in coda (?v=1.2.3) fa cambiare l'URL a ogni release,
 * così browser e proxy riscaricano le icone invece di usare quelle in cache.
 */
class Icons
{
    public static function url(string $file): string
    {
        return asset('build/icons/'.$file).'?v='.rawurlencode((string) config('app.version'));
    }
}

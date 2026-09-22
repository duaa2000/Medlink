<?php

namespace App\Support;

/**
 * Cache-busted URLs for the Blade UIs' plain (non-Vite) static
 * assets under public/css/{patient,staff} and public/js/{patient,staff}.
 *
 * Those files are served with no Cache-Control header (see
 * docker/nginx config), so a browser is free to keep serving an old copy
 * of e.g. queue.js from its HTTP cache after a deploy, indefinitely and
 * silently — no console error, no failed request, just stale behaviour
 * that looks like a backend bug. Appending the file's own mtime forces a
 * new URL, and therefore a fresh fetch, every time the file changes.
 */
final class StaticAsset
{
    public static function url(string $path): string
    {
        $absolute = public_path($path);
        $version = is_file($absolute) ? (string) filemtime($absolute) : (string) time();

        return asset($path).'?v='.$version;
    }
}

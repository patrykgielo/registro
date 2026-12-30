<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Organization;

/**
 * Absolute addresses on a company's own site, independent of the current request.
 *
 * Use it for every link that leaves the request: a queued notification has no request host, so
 * `route()` and `url()` there fall back to APP_URL. The two deployment models disagree on what that is:
 *  - shared stack: APP_URL is the platform's domain and the company lives on `{slug}.{app.domain}`;
 *  - dedicated stack (`TENANT_SLUG` set): APP_URL already IS the company's host, and `app.domain` holds
 *    the same host, so adding the slug would double it.
 *
 * Without a company the platform's address is used.
 */
class TenantUrl
{
    /**
     * Example: TenantUrl::route($org, 'orders.index') → https://demo.registro.app/moje-zamowienia
     *
     * @param  array<string, mixed>  $parameters
     */
    public static function route(?Organization $tenant, string $routeName, array $parameters = []): string
    {
        return static::url($tenant, route($routeName, $parameters, false));
    }

    public static function url(?Organization $tenant, string $path = ''): string
    {
        $appUrl = rtrim((string) config('app.url'), '/');

        if ($tenant === null || filled(config('app.tenant_slug'))) {
            return $appUrl.$path;
        }

        $port = parse_url($appUrl, PHP_URL_PORT);
        $portSuffix = $port && ! in_array($port, [80, 443], true) ? ':'.$port : '';

        return 'https://'.$tenant->slug.'.'.config('app.domain', 'registro.local').$portSuffix.$path;
    }

    /**
     * The company's admin panel. The panel has no tenant segment in its path.
     *
     * Example: TenantUrl::admin($org, '/orders') → https://demo.registro.app/admin/orders
     */
    public static function admin(?Organization $tenant, string $path = ''): string
    {
        return static::url($tenant, '/admin'.$path);
    }
}

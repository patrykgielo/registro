<?php

declare(strict_types=1);

namespace App\Support\Cms;

use App\Models\Organization;

/**
 * Which absolute addresses count as "this tenant's own site" - and how such an address becomes a
 * relative path (offer phase 2, 2.3).
 *
 * Own hosts are decided per tenant, never globally, and by EQUALITY (a host that merely ends with or
 * contains a tenant's host - `x.registro.local.evil.pl`, another tenant's subdomain - is foreign):
 *  - `{slug}.{app.domain}` (the shared stack);
 *  - on a dedicated stack (`TENANT_SLUG` equals this tenant) the whole `TENANT_HOSTS` allowlist, which is
 *    where a client's own domain lives (the organization has no domain column);
 *  - hosts the operator names explicitly (`--host=`), e.g. a domain the site used to have.
 * Scheme and port are not part of a host's identity (`http` / `https`, `:8444` / `:8445` are the same site).
 */
final class OwnHosts
{
    public const SKIP_FOREIGN_HOST = 'foreign_host';

    public const SKIP_PROTOCOL_RELATIVE = 'protocol_relative';

    public const SKIP_UNSAFE = 'unsafe';

    /**
     * @param  array<int, string>  $extra
     * @return array<int, string>
     */
    public static function forOrganization(Organization $organization, array $extra = []): array
    {
        $hosts = [strtolower($organization->slug.'.'.config('app.domain'))];

        $pinned = config('app.tenant_slug');

        if (is_string($pinned) && $pinned !== '' && $pinned === $organization->slug) {
            foreach ((array) config('app.tenant_hosts', []) as $host) {
                $hosts[] = strtolower((string) $host);
            }
        }

        foreach ($extra as $host) {
            $host = strtolower(trim($host));

            if ($host !== '') {
                $hosts[] = $host;
            }
        }

        return array_values(array_unique(array_filter($hosts)));
    }

    /**
     * The relative form of an absolute http(s) address on one of `$hosts`.
     *
     * @param  array<int, string>  $hosts
     * @return array{0: string|null, 1: string|null} [new value, reason it was not rewritten]; both null = not an absolute address at all
     */
    public static function relativise(string $value, array $hosts): array
    {
        $value = trim($value);

        if (preg_match('#\Ahttps?://([^/?\#]*)([^?\#]*)(\?[^\#]*)?(\#.*)?\z#i', $value, $m) !== 1) {
            return [null, null];
        }

        if (! LinkTarget::isSafe($value)) {
            return [null, self::SKIP_UNSAFE];
        }

        $host = strtolower((string) preg_replace('/:[0-9]{1,5}$/', '', $m[1]));

        if (! in_array($host, $hosts, true)) {
            return [null, self::SKIP_FOREIGN_HOST];
        }

        $path = $m[2] === '' ? '/' : $m[2];

        // `https://own.host//evil.pl` would become `//evil.pl` - protocol-relative, an off-site link.
        if (str_starts_with($path, '//') || str_starts_with($path, '/\\')) {
            return [null, self::SKIP_PROTOCOL_RELATIVE];
        }

        $relative = $path.($m[3] ?? '').($m[4] ?? '');

        return LinkTarget::isSafe($relative) ? [$relative, null] : [null, self::SKIP_UNSAFE];
    }
}

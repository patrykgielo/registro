<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\OrganizationLifecycleState;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\Page;
use App\Models\PortfolioItem;
use App\Models\Post;
use App\Models\Promotion;
use App\Models\Service;
use App\Support\Cms\LinkFields;
use App\Support\Cms\LinkRef;
use App\Support\Cms\LinkTarget;
use App\Support\Cms\LinkTargetMatcher;
use App\Support\Cms\OwnHosts;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Shortens the links in CMS blocks that point at a tenant's OWN site (offer phase 2, 2.3): before the
 * link field accepted a path, owners had to type `https://their.domain/wypozyczalnia`, which breaks the
 * moment the site is served from another domain (UAT, a custom domain, a local copy).
 *
 * Dry-run is the default; nothing is written without `--apply`. Idempotent: a second run finds nothing.
 * It touches ONLY the link fields listed in {@see LinkFields} of the block `content` columns (never
 * `video.url`, never the rich-text `body`), decides "own host" per tenant ({@see OwnHosts}) and never
 * produces a protocol-relative `//host` value. With `--references` a path that stands for an existing,
 * reachable page / category / product / promotion / catalogue also gets its pointer
 * ({@see LinkTargetMatcher}), so the link survives later changes of that address.
 *
 * Console safety: no ambient tenant exists here, and the model tenant scope is a no-op - every query
 * names its `organization_id` and removes the scope explicitly.
 */
class RelativizeCmsLinksCommand extends Command
{
    protected $signature = 'cms:relativize-links
        {--tenant= : slug organizacji}
        {--all : wszystkie aktywne i zawieszone organizacje}
        {--host=* : dodatkowy host uznawany za własny (np. dawna domena); można powtarzać}
        {--references : dopisz też wskazania (url_ref) tam, gdzie ścieżka odpowiada istniejącej, widocznej stronie, kategorii, produktowi, promocji lub katalogowi}
        {--apply : zapisz zmiany (bez tego tylko raport)}';

    protected $description = 'Zamienia w blokach CMS adresy bezwzględne własnej domeny tenanta na ścieżki względne (domyślnie tylko raport)';

    /** @var array<int, class-string<Model>> */
    private const MODELS = [Page::class, Post::class, Promotion::class, PortfolioItem::class, Service::class];

    private const SKIP_LABELS = [
        OwnHosts::SKIP_FOREIGN_HOST => 'obcy host (adres zostawiony)',
        OwnHosts::SKIP_PROTOCOL_RELATIVE => 'wynik zaczynałby się od „//" (pominięte)',
        OwnHosts::SKIP_UNSAFE => 'adres niepoprawny (pominięty)',
    ];

    public function handle(LinkTargetMatcher $matcher): int
    {
        $organizations = $this->organizations();

        if ($organizations === null) {
            return self::FAILURE;
        }

        if (! $this->validHosts($organizations)) {
            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $failed = false;

        $this->line($apply ? 'TRYB ZAPISU (--apply)' : 'TRYB RAPORTU (nic nie zostanie zapisane; dodaj --apply, żeby zapisać)');

        foreach ($organizations as $organization) {
            $failed = ! $this->process($organization, $matcher, $apply) || $failed;
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * `--host` names a host that is "own" for ONE tenant: with `--all` it would be own for every tenant
     * (one tenant's link to another tenant's site would be shortened), and a value with a scheme, port or
     * path is not a host at all - both are refused rather than guessed at.
     *
     * @param  array<int, Organization>  $organizations
     */
    private function validHosts(array $organizations): bool
    {
        $hosts = (array) $this->option('host');

        if ($hosts === []) {
            return true;
        }

        if ($this->option('all')) {
            $this->error('--host działa tylko z --tenant: z --all uznałby ten host za własny dla KAŻDEGO tenanta.');

            return false;
        }

        foreach ($hosts as $host) {
            if (! is_string($host) || preg_match('/\A[A-Za-z0-9](?:[A-Za-z0-9.\-]*[A-Za-z0-9])?\z/', $host) !== 1) {
                $this->error("Niepoprawny host w --host: \"{$host}\" — podaj samą nazwę hosta, bez schematu, portu i ścieżki (np. stara-domena.pl).");

                return false;
            }
        }

        return true;
    }

    /**
     * @return array<int, Organization>|null
     */
    private function organizations(): ?array
    {
        $slug = $this->option('tenant');
        $all = (bool) $this->option('all');

        if (($slug === null || $slug === '') === ! $all) {
            $this->error('Podaj dokładnie jedno: --tenant=slug albo --all.');

            return null;
        }

        $query = Organization::query()->withoutGlobalScopes();

        if (! $all) {
            $organization = $query->where('slug', (string) $slug)->first();

            if ($organization === null) {
                $this->error("Organizacja nie znaleziona: {$slug}");

                return null;
            }

            return [$organization];
        }

        return $query
            ->whereIn('lifecycle_state', [OrganizationLifecycleState::Active->value, OrganizationLifecycleState::Suspended->value])
            ->orderBy('slug')
            ->get()
            ->all();
    }

    private function process(Organization $organization, LinkTargetMatcher $matcher, bool $apply): bool
    {
        $hosts = OwnHosts::forOrganization($organization, (array) $this->option('host'));
        $withReferences = (bool) $this->option('references');

        $this->newLine();
        $this->info("Organizacja: {$organization->slug} (hosty własne: ".implode(', ', $hosts).')');

        $rows = [];
        $skipped = [];
        $scanned = 0;
        $changedRecords = 0;
        $ok = true;

        foreach (self::MODELS as $modelClass) {
            $records = $modelClass::withoutGlobalScope('organization')
                ->where((new $modelClass)->getTable().'.organization_id', $organization->id)
                ->whereNotNull('content')
                // Keyset-chunked: a tenant with thousands of rows is never held in memory at once.
                ->lazyById(200, 'id');

            foreach ($records as $record) {
                $scanned++;
                $content = $record->content;

                if (! is_array($content)) {
                    continue;
                }

                $changes = 0;
                $recordChanges = [];
                $label = class_basename($modelClass);

                $updated = LinkFields::each($content, function (array &$container, string $key, string $path) use (
                    $hosts, $withReferences, $matcher, $organization, $record, $label, &$rows, &$skipped, &$changes, &$recordChanges
                ): void {
                    $value = $container[$key] ?? null;

                    if (! is_string($value)) {
                        return;
                    }

                    $refKey = LinkFields::refKey($key);
                    $current = $value;

                    [$relative, $skip] = OwnHosts::relativise($value, $hosts);

                    if ($skip !== null) {
                        $skipped[$skip] = ($skipped[$skip] ?? 0) + 1;

                        if ($skip !== OwnHosts::SKIP_FOREIGN_HOST) {
                            $rows[] = [$label, $record->getKey(), $path, $value, '—', self::SKIP_LABELS[$skip]];
                        }
                    }

                    if ($relative !== null) {
                        $container[$key] = $relative;
                        $current = $relative;
                        $changes++;
                        $recordChanges[$path] = ['before' => $value, 'after' => $relative];
                        $rows[] = [$label, $record->getKey(), $path, $value, $relative, 'ścieżka względna'];
                    }

                    if (
                        $withReferences
                        && str_starts_with($current, '/')
                        && LinkTarget::isSafe($current)
                        && LinkRef::fromMixed($container[$refKey] ?? null) === null
                    ) {
                        $ref = $matcher->match($current, $organization);

                        if ($ref !== null) {
                            $container[$refKey] = $ref->toArray();
                            $changes++;
                            $recordChanges[$path.'_ref'] = ['before' => null, 'after' => $ref->key()];
                            $rows[] = [$label, $record->getKey(), $path, $current, $ref->key(), 'wskazanie (url_ref)'];
                        }
                    }
                });

                if ($changes === 0) {
                    continue;
                }

                $changedRecords++;

                if ($apply && ! $this->save($record, $updated, $organization, $recordChanges)) {
                    $ok = false;
                }
            }
        }

        if ($apply && $changedRecords > 0) {
            // Written without model events, so the observers that forget the sitemap never ran.
            Cache::forget("sitemap:{$organization->id}");
        }

        $this->report($rows, $skipped, $scanned, $changedRecords, $apply);

        return $ok;
    }

    /**
     * Content-only write, in a transaction, without model events: these models carry heavy hooks
     * (price sync, sitemap and navigation caches) that have nothing to do with a link rewrite. None of the
     * five uses the `Auditable` trait, and events are off anyway, so the change is audited EXPLICITLY: one
     * `audit_logs` row per changed record (the project's audit table, `App\Models\AuditLog`), written in the
     * same transaction - old/new values hold only the link fields that changed, nothing else of the record.
     *
     * @param  array<int|string, mixed>  $content
     * @param  array<string, array{before: mixed, after: mixed}>  $recordChanges
     */
    private function save(Model $record, array $content, Organization $organization, array $recordChanges): bool
    {
        try {
            DB::transaction(function () use ($record, $content, $organization, $recordChanges): void {
                Model::withoutEvents(function () use ($record, $content, $organization, $recordChanges): void {
                    // Re-read: the dry-run report may be minutes old, the record may have been edited since.
                    $fresh = $record->newQuery()->withoutGlobalScopes()->whereKey($record->getKey())->lockForUpdate()->firstOrFail();

                    if ($fresh->content !== $record->content) {
                        throw new \RuntimeException('rekord zmieniony w trakcie — uruchom polecenie ponownie');
                    }

                    $fresh->content = $content;
                    $fresh->save();

                    // organization_id explicitly: the console has no ambient tenant (AuditLog::create() would store NULL).
                    AuditLog::withoutGlobalScope('organization')->create([
                        'organization_id' => $organization->id,
                        'auditable_type' => $record::class,
                        'auditable_id' => $record->getKey(),
                        'event' => AuditLog::EVENT_UPDATED,
                        'old_values' => array_map(fn (array $change) => $change['before'], $recordChanges),
                        'new_values' => array_map(fn (array $change) => $change['after'], $recordChanges),
                        'user_id' => null,
                        'ip_address' => null,
                        'user_agent' => 'artisan cms:relativize-links',
                    ]);
                });
            });

            return true;
        } catch (\Throwable $e) {
            $this->error(class_basename($record).' #'.$record->getKey().': '.$e->getMessage());

            return false;
        }
    }

    /**
     * @param  array<int, array<int, mixed>>  $rows
     * @param  array<string, int>  $skipped
     */
    private function report(array $rows, array $skipped, int $scanned, int $changedRecords, bool $apply): void
    {
        if ($rows !== []) {
            $this->table(['Model', 'ID', 'Pole', 'Było', 'Będzie', 'Akcja'], $rows);
        }

        $changes = count(array_filter($rows, fn (array $row) => in_array($row[5], ['ścieżka względna', 'wskazanie (url_ref)'], true)));

        $this->line(sprintf(
            'Przeskanowane rekordy: %d; zmiany w polach: %d (rekordów: %d)%s',
            $scanned,
            $changes,
            $changedRecords,
            $apply ? ' — ZAPISANO' : ($changes > 0 ? ' — niezapisane (dry-run)' : ''),
        ));

        foreach ($skipped as $reason => $count) {
            $this->line("  pominięte: {$count} × ".self::SKIP_LABELS[$reason]);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\InquiryStatus;
use App\Models\Inquiry;
use App\Models\Organization;
use App\Support\Inquiries\InquiryEmailCopies;
use App\Support\Inquiries\InquiryRetention;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Deletes closed inquiries older than each company's retention period. Open ones stay.
 *
 * Runs without a tenant, so every query names the organization.
 */
class PruneInquiriesCommand extends Command
{
    protected $signature = 'inquiries:prune
        {--dry-run : Show what would be deleted without deleting}
        {--force : Skip the confirmation prompt}';

    protected $description = 'Delete closed inquiries past the retention period of their organization';

    public function handle(InquiryRetention $retention): int
    {
        $dryRun = (bool) $this->option('dry-run');

        if (! $dryRun && ! $this->option('force') && $this->input->isInteractive()
            && ! $this->confirm('Delete closed inquiries past their retention period?')) {
            $this->line('Cancelled.');

            return self::SUCCESS;
        }

        $organizationIds = Inquiry::withoutGlobalScope('organization')
            ->where('status', InquiryStatus::Closed->value)
            ->distinct()
            ->pluck('organization_id');

        $total = 0;
        $failed = 0;

        foreach (Organization::withTrashed()->findMany($organizationIds) as $organization) {
            try {
                $months = $retention->monthsFor($organization);
                $expired = $this->expired($organization, $months);
                $count = $dryRun ? $expired->count() : $this->delete($expired);

                $total += $count;

                if ($count > 0) {
                    $this->line(($dryRun ? '[DRY-RUN] ' : '')."Org #{$organization->id}: {$count} inquiries older than {$months} months.");
                }
            } catch (\Throwable $e) {
                $failed++;
                Log::error('inquiries:prune failed for an organization', [
                    'organization_id' => $organization->id,
                    'exception' => $e->getMessage(),
                ]);
                $this->error("Org #{$organization->id}: {$e->getMessage()}");
            }
        }

        Log::info('inquiries:prune completed', ['dry_run' => $dryRun, 'count' => $total, 'failed' => $failed]);
        $this->info(($dryRun ? 'Would delete ' : 'Deleted ')."{$total} inquiries.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function expired(Organization $organization, int $months): Builder
    {
        return Inquiry::withoutGlobalScope('organization')
            ->where('organization_id', $organization->id)
            ->where('status', InquiryStatus::Closed->value)
            ->where('closed_at', '<', now()->subMonthsNoOverflow($months));
    }

    private function delete(Builder $expired): int
    {
        $deleted = 0;

        $expired->select('id')->chunkById(500, function ($chunk) use (&$deleted): void {
            DB::transaction(function () use ($chunk, &$deleted): void {
                app(InquiryEmailCopies::class)->delete($chunk->modelKeys());
                $deleted += Inquiry::withoutGlobalScope('organization')->whereKey($chunk->modelKeys())->delete();
            });
        });

        return $deleted;
    }
}

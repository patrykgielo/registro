<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Service;
use App\Support\Media\CutoutDetector;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Fills `services.featured_image_is_cutout` for photos uploaded before the column existed. The value is
 * derived from the file, so it runs over every organization; it writes that one column only (no model
 * events, `updated_at` untouched).
 */
class DetectProductCutoutsCommand extends Command
{
    protected $signature = 'products:detect-cutouts
        {--force : sprawdź ponownie także produkty już sprawdzone}';

    protected $description = 'Rozpoznaje zdjęcia produktów na białym tle (kadrowanie na kafelku)';

    public function handle(CutoutDetector $detector): int
    {
        $counts = ['cutout' => 0, 'background' => 0, 'unknown' => 0];

        Service::withoutGlobalScope('organization')
            ->select(['id', 'featured_image'])
            ->whereNotNull('featured_image')
            ->where('featured_image', '!=', '')
            ->when(! $this->option('force'), fn ($query) => $query->whereNull('featured_image_is_cutout'))
            ->chunkById(100, function ($services) use ($detector, &$counts): void {
                foreach ($services as $service) {
                    $result = $detector->detect($service->featured_image);

                    // The path condition: a photo replaced meanwhile was judged by its own save.
                    DB::table('services')
                        ->where('id', $service->id)
                        ->where('featured_image', $service->featured_image)
                        ->update(['featured_image_is_cutout' => $result]);

                    $counts[match ($result) {
                        true => 'cutout',
                        false => 'background',
                        null => 'unknown',
                    }]++;
                }
            });

        $this->info(sprintf(
            'Sprawdzone zdjęcia: %d. Na białym tle: %d, z tłem: %d, nierozpoznane: %d.',
            array_sum($counts),
            $counts['cutout'],
            $counts['background'],
            $counts['unknown'],
        ));

        return self::SUCCESS;
    }
}

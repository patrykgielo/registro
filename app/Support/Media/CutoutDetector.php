<?php

declare(strict_types=1);

namespace App\Support\Media;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Is a product photo cut out on white? Looks at the outer ring of a downscaled copy: at least
 * MIN_WHITE_SHARE of it must be near-white and neutral (transparent counts as white), so the machine may
 * touch up to 10% of the edge. Calibrated 2026-12-23 on the 28 distinct real product photos: studio shots
 * score 100%, photos with a background at most 19%.
 */
final class CutoutDetector
{
    private const SAMPLE_SIDE = 128;

    private const RING = 2;

    private const MIN_CHANNEL = 235;

    private const MAX_CHANNEL_SPREAD = 12;

    private const MIN_WHITE_SHARE = 0.90;

    /**
     * The caps are lower than the upload limits on purpose: a PNG a few hundred KB big can need 8 bytes per
     * pixel to decode (25 MP = 200 MB), and running out of memory is fatal - nothing can catch it, and it
     * would take the panel save down with it. 12.5 MP still covers a 4032x3024 phone photo.
     */
    public function __construct(
        private readonly int $maxPixels = 12_500_000,
        private readonly int $maxBytes = 6144 * 1024,
    ) {}

    /** For a model's `saving` hook: judge the photo only when it changed; a flag set by the caller wins. */
    public function judge(Model $model, string $photoColumn, string $flagColumn): void
    {
        if ($model->isDirty($photoColumn) && ! $model->isDirty($flagColumn)) {
            $model->{$flagColumn} = $this->detect($model->{$photoColumn});
        }
    }

    /**
     * Does not throw. null = unknown: no file, not readable, not a JPEG or PNG (GD here has no WebP), or
     * over the caps above.
     *
     * @param  ?string  $path  path on the `public` disk
     */
    public function detect(?string $path): ?bool
    {
        if (blank($path)) {
            return null;
        }

        try {
            $disk = Storage::disk('public');

            if (! $disk->exists($path) || $disk->size($path) > $this->maxBytes) {
                return null;
            }

            $size = @getimagesize($disk->path($path));

            // JPEG and PNG only: their header size is what GD allocates (a GIF frame can exceed its header).
            if ($size === false
                || ! in_array($size[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)
                || $this->maxPixels < $size[0] * $size[1]) {
                return null;
            }

            $image = @imagecreatefromstring((string) $disk->get($path));

            return $image === false ? null : $this->borderIsWhite($image);
        } catch (Throwable) {
            return null;
        }
    }

    private function borderIsWhite(\GdImage $image): bool
    {
        imagepalettetotruecolor($image);

        $scale = min(1, self::SAMPLE_SIDE / max(imagesx($image), imagesy($image)));
        $width = max(1, (int) round(imagesx($image) * $scale));
        $height = max(1, (int) round(imagesy($image) * $scale));

        $sample = imagecreatetruecolor($width, $height);
        imagealphablending($sample, false);
        imagesavealpha($sample, true);
        imagecopyresampled($sample, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));

        $white = 0;
        $total = 0;

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                if ($x >= self::RING && $x < $width - self::RING && $y >= self::RING && $y < $height - self::RING) {
                    continue;
                }

                $total++;
                $white += $this->isNearWhite(imagecolorat($sample, $x, $y)) ? 1 : 0;
            }
        }

        return $white / $total >= self::MIN_WHITE_SHARE;
    }

    /** @param  int  $rgba  GD truecolor value; alpha 0 = opaque, 127 = transparent */
    private function isNearWhite(int $rgba): bool
    {
        $transparency = (($rgba >> 24) & 0x7F) / 127;

        // Seen on a white page: blend the pixel over white.
        $channels = array_map(
            fn (int $shift): float => (($rgba >> $shift) & 0xFF) * (1 - $transparency) + 255 * $transparency,
            [16, 8, 0],
        );

        return min($channels) >= self::MIN_CHANNEL && max($channels) - min($channels) <= self::MAX_CHANNEL_SPREAD;
    }
}

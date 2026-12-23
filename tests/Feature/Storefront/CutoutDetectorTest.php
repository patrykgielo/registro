<?php

declare(strict_types=1);

namespace Tests\Feature\Storefront;

use App\Models\Organization;
use App\Models\Service;
use App\Support\Media\CutoutDetector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * "Is the product photo cut out on white?" - the detector, the save hook that stores the answer and the
 * command for photos that were there before. Panel and importer flows: ProductCutoutFlowsTest.
 */
class CutoutDetectorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
    }

    /**
     * 200x200 image of the given background with dark rectangles [x1, y1, x2, y2].
     *
     * @param  array{int, int, int}  $background
     * @param  list<array{int, int, int, int}>  $objects
     */
    private function photo(string $name, array $background = [255, 255, 255], array $objects = [[60, 60, 140, 140]], bool $transparent = false): string
    {
        $image = imagecreatetruecolor(200, 200);

        if ($transparent) {
            imagealphablending($image, false);
            imagesavealpha($image, true);
            imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        } else {
            imagefill($image, 0, 0, imagecolorallocate($image, ...$background));
        }

        foreach ($objects as $object) {
            imagefilledrectangle($image, ...$object, color: imagecolorallocate($image, 30, 30, 30));
        }

        ob_start();
        str_ends_with($name, '.png') ? imagepng($image) : imagejpeg($image, null, 90);
        Storage::disk('public')->put($path = "services/featured/{$name}", (string) ob_get_clean());

        return $path;
    }

    private function detect(?string $path): ?bool
    {
        return app(CutoutDetector::class)->detect($path);
    }

    public function test_a_product_on_white_is_a_cutout_and_on_a_background_is_not(): void
    {
        $this->assertTrue($this->detect($this->photo('white.jpg')));
        $this->assertTrue($this->detect($this->photo('offwhite.png', [240, 240, 240])));
        $this->assertFalse($this->detect($this->photo('grey.jpg', [190, 190, 190])));
        $this->assertFalse($this->detect($this->photo('cream.jpg', [255, 250, 225])), 'near-white must also be neutral');
    }

    public function test_a_transparent_border_counts_as_white(): void
    {
        $this->assertTrue($this->detect($this->photo('transparent.png', transparent: true)));
    }

    public function test_a_small_part_of_the_object_may_touch_the_edge(): void
    {
        // 40 of the 800 border pixels (5%), then half of the bottom edge (12.5%).
        $this->assertTrue($this->detect($this->photo('touching.png', objects: [[80, 120, 119, 199]])));
        $this->assertFalse($this->detect($this->photo('standing.png', objects: [[50, 120, 149, 199]])));
    }

    public function test_anything_that_cannot_be_judged_is_null(): void
    {
        Storage::disk('public')->put('services/featured/text.jpg', 'x');
        Storage::disk('public')->put('services/featured/broken.jpg', "\xFF\xD8\xFF\xE0broken");

        $this->assertNull($this->detect(null));
        $this->assertNull($this->detect(''));
        $this->assertNull($this->detect('services/featured/missing.jpg'));
        $this->assertNull($this->detect('services/featured/text.jpg'));
        $this->assertNull($this->detect('services/featured/broken.jpg'));
        $this->assertNull($this->detect('../../etc/passwd'));
    }

    public function test_an_image_over_the_pixel_or_byte_cap_is_not_decoded(): void
    {
        $path = $this->photo('big.png');
        $bytes = Storage::disk('public')->size($path);

        $this->assertNull((new CutoutDetector(maxPixels: 200 * 200 - 1))->detect($path));
        $this->assertNull((new CutoutDetector(maxBytes: $bytes - 1))->detect($path));
        $this->assertTrue((new CutoutDetector(maxPixels: 200 * 200, maxBytes: $bytes))->detect($path));
    }

    public function test_the_default_caps_stay_far_enough_below_the_memory_limit(): void
    {
        $defaults = array_column(array_map(
            fn (\ReflectionParameter $p): array => [$p->getName(), $p->getDefaultValue()],
            (new \ReflectionMethod(CutoutDetector::class, '__construct'))->getParameters(),
        ), 1, 0);

        $this->assertLessThanOrEqual(13_000_000, $defaults['maxPixels']);
        $this->assertGreaterThanOrEqual(4032 * 3024, $defaults['maxPixels']);
        $this->assertSame(6144 * 1024, $defaults['maxBytes']);
    }

    public function test_a_format_other_than_jpeg_or_png_is_not_decoded(): void
    {
        $image = imagecreatetruecolor(100, 100);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        ob_start();
        imagegif($image);
        Storage::disk('public')->put('services/featured/white.gif', (string) ob_get_clean());

        $this->assertNull($this->detect('services/featured/white.gif'));
    }

    // Save hook ------------------------------------------------------------------------------------

    private function service(array $attributes = []): Service
    {
        return Service::factory()->create($attributes + ['organization_id' => Organization::factory()->create()->id]);
    }

    private function stored(Service $service): mixed
    {
        return DB::table('services')->where('id', $service->id)->value('featured_image_is_cutout');
    }

    public function test_the_flag_follows_the_photo_on_create_change_and_removal(): void
    {
        $service = $this->service(['featured_image' => $this->photo('white.jpg')]);
        $this->assertTrue($service->fresh()->featured_image_is_cutout);

        $service->update(['featured_image' => $this->photo('grey.jpg', [190, 190, 190])]);
        $this->assertFalse($service->fresh()->featured_image_is_cutout);

        $service->update(['featured_image' => null]);
        $this->assertNull($this->stored($service));
    }

    public function test_a_save_that_does_not_change_the_photo_does_not_read_it_again(): void
    {
        $service = $this->service(['featured_image' => $this->photo('white.jpg')]);
        Storage::disk('public')->delete($service->featured_image);

        $service->update(['name' => 'Nowa nazwa']);

        $this->assertTrue($service->fresh()->featured_image_is_cutout);
    }

    public function test_an_explicitly_set_value_wins(): void
    {
        $service = $this->service(['featured_image' => $this->photo('white.jpg'), 'featured_image_is_cutout' => false]);

        $this->assertFalse($service->fresh()->featured_image_is_cutout);
    }

    public function test_the_flag_is_not_mass_assignable(): void
    {
        $this->assertNotContains('featured_image_is_cutout', (new Service)->getFillable());
    }

    // Command --------------------------------------------------------------------------------------

    /** A row as it looks right after the migration: a photo, no flag. */
    private function unchecked(string $path): Service
    {
        $service = $this->service();
        DB::table('services')->where('id', $service->id)->update(['featured_image' => $path, 'updated_at' => '2026-01-01 10:00:00']);

        return $service;
    }

    public function test_the_command_fills_only_unchecked_rows_of_every_organization_without_touching_them_otherwise(): void
    {
        $white = $this->unchecked($this->photo('white.jpg'));
        $grey = $this->unchecked($this->photo('grey.jpg', [190, 190, 190]));
        $missing = $this->unchecked('services/featured/missing.jpg');
        $judged = $this->unchecked($this->photo('judged.jpg'));
        DB::table('services')->where('id', $judged->id)->update(['featured_image_is_cutout' => false]);

        Event::fake(['eloquent.saving: '.Service::class, 'eloquent.updated: '.Service::class]);

        $this->artisan('products:detect-cutouts')
            ->expectsOutputToContain('Sprawdzone zdjęcia: 3. Na białym tle: 1, z tłem: 1, nierozpoznane: 1.')
            ->assertSuccessful();

        Event::assertNothingDispatched();
        $this->assertTrue($white->fresh()->featured_image_is_cutout);
        $this->assertFalse($grey->fresh()->featured_image_is_cutout);
        $this->assertNull($this->stored($missing));
        $this->assertFalse($judged->fresh()->featured_image_is_cutout, 'already checked rows are left alone');
        $this->assertSame('2026-01-01 10:00:00', (string) DB::table('services')->where('id', $white->id)->value('updated_at'));
    }

    public function test_force_checks_every_photo_again(): void
    {
        $judged = $this->unchecked($this->photo('white.jpg'));
        DB::table('services')->where('id', $judged->id)->update(['featured_image_is_cutout' => false]);

        $this->artisan('products:detect-cutouts', ['--force' => true])->assertSuccessful();

        $this->assertTrue($judged->fresh()->featured_image_is_cutout);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Commands;

use App\Models\Cart;
use App\Models\CartItem;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `carts:delete-expired`: a cart waits for the customer for 7 days from its last use (`carts.updated_at`), then it
 * is deleted with its lines. Carts turned into an order are never touched.
 */
class DeleteExpiredCartsTest extends TestCase
{
    use RefreshDatabase;

    private function cartLastUsed(string $lastUse, string $state = 'active'): Cart
    {
        $cart = Cart::factory()->{$state}()->create();
        CartItem::factory()->create(['cart_id' => $cart->id]);
        DB::table('carts')->where('id', $cart->id)->update(['updated_at' => $lastUse]);

        return $cart;
    }

    public function test_a_cart_not_used_for_more_than_seven_days_is_deleted_with_its_lines(): void
    {
        $this->freezeSecond();
        $expired = $this->cartLastUsed((string) now()->subDays(7)->subSecond());
        $waiting = $this->cartLastUsed((string) now()->subDays(7));

        $this->artisan('carts:delete-expired')
            ->expectsOutputToContain('Deleted 1 expired carts.')
            ->assertSuccessful();

        $this->assertDatabaseMissing('carts', ['id' => $expired->id]);
        $this->assertDatabaseMissing('cart_items', ['cart_id' => $expired->id]);
        $this->assertDatabaseHas('carts', ['id' => $waiting->id]);
        $this->assertDatabaseHas('cart_items', ['cart_id' => $waiting->id]);
    }

    public function test_a_cart_turned_into_an_order_is_kept(): void
    {
        $converted = $this->cartLastUsed((string) now()->subDays(30), 'converted');

        $this->artisan('carts:delete-expired')->assertSuccessful();

        $this->assertDatabaseHas('carts', ['id' => $converted->id]);
    }

    public function test_a_cart_used_after_the_command_read_it_is_kept(): void
    {
        $cart = $this->cartLastUsed((string) now()->subDays(8));

        $used = false;
        DB::listen(function ($query) use ($cart, &$used): void {
            if (! $used && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'carts')) {
                $used = true;
                DB::table('carts')->where('id', $cart->id)->update(['updated_at' => now()]);
            }
        });

        $this->artisan('carts:delete-expired')->assertSuccessful();

        $this->assertTrue($used, 'the command never read the cart, so this test proves nothing');
        $this->assertDatabaseHas('carts', ['id' => $cart->id]);
    }

    public function test_the_command_is_scheduled(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event): bool => str_contains((string) $event->command, 'carts:delete-expired'));

        $this->assertCount(1, $events);
        $this->assertSame('*/5 * * * *', $events->first()->expression);
    }
}

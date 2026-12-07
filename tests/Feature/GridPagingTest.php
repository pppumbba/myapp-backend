<?php

namespace Tests\Feature;

use App\Models\Meta;
use App\Models\User;
use Database\Seeders\ProcurementDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A grid's paging settings (json_config.pagination, page_sizes) set how many records one
 * request may list: 100 by default, a bigger offered page size, or all up to NO_PAGES_MAX.
 */
class GridPagingTest extends TestCase
{
    use RefreshDatabase;

    private Meta $grid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ProcurementDemoSeeder::class);
        Sanctum::actingAs(User::factory()->admin()->create());
        $this->grid = Meta::where('code', 'proc_orders_grid')->firstOrFail();
    }

    /** @param array<string, mixed> $paging */
    private function perPageAllowed(array $paging, int $asked): int
    {
        $this->grid->update(['json_config' => [...($this->grid->json_config ?? []), ...$paging]]);

        return $this->getJson("/api/metas/{$this->grid->id}/data?per_page={$asked}")->assertOk()->json('per_page');
    }

    public function test_a_grid_lists_at_most_100_records_by_default(): void
    {
        $this->assertSame(100, $this->perPageAllowed([], 500));
        $this->assertSame(25, $this->perPageAllowed([], 25));
    }

    public function test_a_bigger_offered_page_size_raises_the_limit_to_it(): void
    {
        $this->assertSame(200, $this->perPageAllowed(['page_sizes' => [10, 200]], 200));
        $this->assertSame(200, $this->perPageAllowed(['page_sizes' => [10, 200]], 500));
    }

    public function test_page_sizes_outside_the_choices_are_ignored(): void
    {
        $this->assertSame(100, $this->perPageAllowed(['page_sizes' => [5000]], 5000));
    }

    public function test_a_grid_without_pages_lists_up_to_the_no_pages_limit(): void
    {
        $this->assertSame(1000, $this->perPageAllowed(['pagination' => false], 1000));
        $this->assertSame(1000, $this->perPageAllowed(['pagination' => false], 99999));
    }
}

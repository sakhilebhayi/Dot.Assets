<?php

namespace Tests\Feature\Register;

use App\Enums\Role;
use App\Models\Asset;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsRegister;
use Tests\TestCase;

/** Round 3 review F6: an amount that cannot be read exactly is refused with a plain message, never silently turned into a different amount. */
class MoneyInputTest extends TestCase
{
    use BuildsRegister;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        $this->tearDownRegister();
        parent::tearDown();
    }

    /** @return array<string, array{0: string}> */
    public static function badAmounts(): array
    {
        return ['minus' => ['-100'], 'brackets' => ['(250.00)'], 'exponent' => ['1e5'], 'three decimals' => ['1500.555'], 'tiny' => ['0.001'], 'words' => ['lots']];
    }

    #[DataProvider('badAmounts')]
    public function test_the_asset_form_refuses_an_amount_it_cannot_read_exactly(string $typed): void
    {
        [$team] = $this->company();
        $creator = $this->member($team, Role::AssetManager);
        $s = $this->structure($team);

        $this->actingAs($creator)->post('/assets', [
            'description' => 'Server rack', 'category_id' => $s['category']->id, 'department_id' => $s['department']->id, 'acquisition_cost' => $typed, 'current_value' => '40000',
            'depreciation_method' => 'straight_line', 'useful_life_months' => 60, 'status' => 'active', 'condition' => 'new', 'ownership' => 'owned', 'lifecycle' => 'in_service',
        ])->assertSessionHasErrors('acquisition_cost');

        $this->assertSame(0, Asset::query()->forOrganisation($team->id)->count(), 'nothing was saved');
    }
}

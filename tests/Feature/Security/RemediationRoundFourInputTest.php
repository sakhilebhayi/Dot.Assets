<?php

namespace Tests\Feature\Security;

use App\Enums\ApprovalKind;
use App\Models\ApprovalRequest;
use App\Models\Asset;
use App\Services\Access\AccessResolver;
use App\Services\Access\ApprovalRefused;
use App\Services\Api\ApiTokens;
use App\Services\Governance\Contracts;
use App\Services\Governance\GovernanceRefused;
use App\Services\Register\ApprovalWorkflow;
use App\Services\Register\AssetChanges;
use App\Support\Cents;
use App\Support\Percent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsGovernance;
use Tests\TestCase;

/**
 * EA round 4: money and identifiers are read strictly and never silently changed, and an old approval cannot overwrite a newer value.
 */
class RemediationRoundFourInputTest extends TestCase
{
    use BuildsGovernance;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGovernance();
    }

    protected function tearDown(): void
    {
        $this->tearDownGovernance();
        parent::tearDown();
    }

    /** @return array<string, array{0: mixed, 1: int|null}> */
    public static function amounts(): array
    {
        return [
            'plain' => ['1500', 150000], 'cents' => ['1500.50', 150050], 'comma decimal' => ['1500,5', 150050], 'space grouping' => ['12 500', 1250000],
            'space grouping with cents' => ['1 234,56', 123456], 'dot grouping' => ['1.234.567,89', 123456789], 'comma grouping' => ['R1,234.50', 123450],
            'integer from json' => [1500, 150000],
            'minus' => ['-100', null], 'brackets' => ['(250.00)', null], 'exponent' => ['1e5', null], 'three decimals' => ['1500.555', null], 'tiny' => ['0.001', null],
            'broken grouping' => ['12,34,567', null], 'interior space typo' => ['12 34', null], 'interior space typo 2' => ['1 2', null], 'letters' => ['abc', null],
            'float from json' => [1500.5, null], 'list' => [['1'], null], 'boolean' => [true, null], 'empty' => ['', null], 'null' => [null, null],
        ];
    }

    #[DataProvider('amounts')]
    public function test_cents_reads_only_what_is_unambiguous(mixed $input, ?int $expected): void
    {
        $this->assertSame($expected, Cents::parse($input));
    }

    /** @return array<string, array{0: mixed, 1: int|null}> */
    public static function percents(): array
    {
        return ['whole' => ['98', 9800], 'decimal' => ['99.5', 9950], 'comma' => ['99,95', 9995], 'percent sign' => ['99%', 9900], 'zero' => ['0', 0], 'exponent' => ['1e2', null], 'minus' => ['-1', null], 'three decimals' => ['99.999', null], 'letters' => ['abc', null], 'list' => [['1'], null]];
    }

    #[DataProvider('percents')]
    public function test_percent_reads_only_a_plain_percentage(mixed $input, ?int $expected): void
    {
        $this->assertSame($expected, Percent::basisPoints($input));
    }

    public function test_a_contract_fee_and_service_levels_use_the_strict_readers(): void
    {
        $this->inOrg(function (): void {
            $svc = app(Contracts::class);
            $make = fn (string $fee) => $svc->create($this->admin, ['vendor' => 'Acme', 'title' => 'Support '.$fee, 'starts_on' => '2026-01-01', 'ends_on' => '2027-01-01', 'renewal_notice_days' => 60, 'monthly_fee' => $fee]);

            $this->assertSame(123456, $make('1 234,56')->monthly_fee_cents);
            $this->assertSame(10000000, $make('100 000')->monthly_fee_cents);

            foreach (['1,234.56x', '1e5', 'abc', '-5', '12 34', '(10)'] as $bad) {
                $this->assertThrows(fn () => $make($bad), GovernanceRefused::class);
            }

            $contract = $make('500');
            $this->assertThrows(fn () => $svc->setLevels($contract, $this->admin, ['availability' => ['target' => '99.9', 'credit' => 'abc', 'cap' => '10']]), GovernanceRefused::class);
            $this->assertThrows(fn () => $svc->setLevels($contract, $this->admin, ['availability' => ['target' => '1e2']]), GovernanceRefused::class);
        });
    }

    private function token(array $permissions): string
    {
        return $this->inOrg(fn () => app(ApiTokens::class)->create($this->admin, 'Test', $permissions, 30)['plain']);
    }

    /** @param  array<string, mixed>  $data */
    private function api(string $method, string $uri, string $plain, array $data = []): TestResponse
    {
        app('auth')->forgetGuards();
        app(AccessResolver::class)->flush();

        return $this->json($method, '/api/v1'.$uri, $data, ['Authorization' => 'Bearer '.$plain]);
    }

    /** @return array<string, mixed> */
    private function body(array $with = []): array
    {
        return $with + ['description' => 'Printer', 'depreciation_method' => 'none', 'status' => 'active', 'condition' => 'good', 'ownership' => 'owned', 'lifecycle' => 'registered'];
    }

    public function test_an_amount_that_is_not_text_is_a_422_not_a_500(): void
    {
        $plain = $this->token(['assets.create']);

        foreach ([1500, 15.5, true, ['1'], ['a' => 'b']] as $bad) {
            $this->api('POST', '/assets', $plain, $this->body(['acquisition_cost' => $bad]))->assertStatus(422)->assertJsonValidationErrors(['acquisition_cost']);
        }

        $this->actingAs($this->admin)->post(route('assets.store'), $this->body(['acquisition_cost' => ['1']]))->assertSessionHasErrors('acquisition_cost');
    }

    public function test_a_put_that_leaves_the_amounts_out_leaves_them_alone(): void
    {
        $asset = $this->approvedAsset($this->team, $this->admin, $this->assetManager, ['description' => 'Switch', 'acquisition_cost_cents' => 500000, 'current_value_cents' => 400000]);
        $plain = $this->token(['assets.update']);

        $r = $this->api('PUT', '/assets/'.$asset->id, $plain, ['description' => 'Switch renamed', 'depreciation_method' => 'none', 'status' => 'active', 'condition' => 'good', 'ownership' => 'owned'])->assertOk();
        $this->assertSame(0, $r->json('meta.approval_requests'), 'no request to set the cost and value to nothing');
        $this->assertSame(500000, (int) $asset->fresh()->acquisition_cost_cents);
        $this->assertSame(400000, (int) $asset->fresh()->current_value_cents);
        $this->assertSame('Switch renamed', $asset->fresh()->description);
    }

    public function test_an_older_approval_cannot_overwrite_a_value_somebody_approved_in_between(): void
    {
        $asset = $this->approvedAsset($this->team, $this->admin, $this->assetManager, ['description' => 'Switch', 'acquisition_cost_cents' => 100000, 'current_value_cents' => 100000]);

        $this->inOrg(function () use ($asset): void {
            $changes = app(AssetChanges::class);
            $changes->update($this->admin, $asset->fresh(), ['current_value_cents' => 200000], 'First change');
            $changes->update($this->admin, $asset->fresh(), ['current_value_cents' => 300000], 'Second change');
            $requests = ApprovalRequest::query()->where('asset_id', $asset->id)->where('kind', '<>', ApprovalKind::Creation->value)->orderBy('id')->get();
            $this->assertCount(2, $requests);

            app(ApprovalWorkflow::class)->decide($this->assetManager, $requests[1], true);
            $this->assertSame(300000, (int) $asset->fresh()->current_value_cents);

            $this->assertThrows(fn () => app(ApprovalWorkflow::class)->decide($this->assetManager, $requests[0], true), ApprovalRefused::class);
            $this->assertSame(300000, (int) $asset->fresh()->current_value_cents, 'the older request did not overwrite the newer value');
            app(ApprovalWorkflow::class)->decide($this->assetManager, $requests[0], false, 'Superseded');
        });
    }

    public function test_numbers_barcodes_and_tags_are_unique_whatever_the_case(): void
    {
        $this->approvedAsset($this->team, $this->admin, $this->assetManager, ['description' => 'First', 'asset_number' => 'ABC-1', 'barcode' => 'Bar-1', 'rfid_tag' => 'Tag-1']);

        foreach (['asset_number' => 'abc-1', 'barcode' => 'BAR-1', 'rfid_tag' => 'tAG-1'] as $field => $value) {
            $this->actingAs($this->admin)->post(route('assets.store'), $this->body([$field => $value]))->assertSessionHasErrors($field);
        }

        $plain = $this->token(['assets.create']);
        $this->api('POST', '/assets', $plain, $this->body(['asset_number' => 'Abc-1']))->assertStatus(422)->assertJsonValidationErrors(['asset_number']);
        $this->api('POST', '/assets', $plain, $this->body(['asset_number' => 'ABC-2']))->assertCreated();
        $this->assertSame(1, Asset::query()->whereRaw('lower(asset_number) = ?', ['abc-2'])->count());
    }

    public function test_an_acquisition_date_in_the_future_is_refused_and_today_is_accepted(): void
    {
        $this->actingAs($this->admin)->post(route('assets.store'), $this->body(['acquisition_date' => now()->addDay()->toDateString()]))->assertSessionHasErrors('acquisition_date');
        $this->actingAs($this->admin)->post(route('assets.store'), $this->body(['acquisition_date' => now()->toDateString()]))->assertSessionDoesntHaveErrors('acquisition_date');
    }
}

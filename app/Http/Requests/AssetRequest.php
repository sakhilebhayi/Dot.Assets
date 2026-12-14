<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\AssetCondition;
use App\Enums\AssetLifecycle;
use App\Enums\AssetOwnership;
use App\Enums\AssetStatus;
use App\Enums\Permission;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\User;
use App\Rules\UniqueInOrganisation;
use App\Services\Access\AccessResolver;
use App\Services\Register\AssetChanges;
use App\Support\Cents;
use App\Support\CurrentOrganisation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Create and edit share these rules. Amounts arrive in rands and leave as cents; every "exists" and "unique" stays inside the organisation. */
class AssetRequest extends FormRequest
{
    /** Authorisation is the route's permission door plus the controller's policy check, so the request itself lets everything through to them. */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * A new asset registered with no useful life takes its category's, as the category form promises ("used as the default for new assets of this category";
     * T7 F7). Only on create, so an edit never changes a life someone left empty. The category is looked up inside the current organisation and must be live,
     * the same as the category_id rule, so another company's category never supplies one.
     */
    protected function prepareForValidation(): void
    {
        if (! $this->isMethod('POST') || ! in_array($this->input('useful_life_months'), [null, ''], true) || ! is_numeric($this->input('category_id'))) {
            return;
        }

        $life = AssetCategory::query()->whereKey((int) $this->input('category_id'))->whereNull('archived_at')->value('useful_life_months');

        if ($life !== null) {
            $this->merge(['useful_life_months' => (int) $life]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $organisation = (int) CurrentOrganisation::id();
        $route = $this->route('asset');
        $ignore = $route instanceof Asset ? $route->getKey() : (is_numeric($route) ? (int) $route : null);
        $pick = fn (string $table) => ['nullable', 'integer', Rule::exists($table, 'id')->where('organisation_id', $organisation)->whereNull('archived_at')];
        // A person whose role covers only part of the register is not told that a number is "already taken" by an asset they cannot see: they get the same plain
        // refusal for any number that cannot be used (EA round 2 F4). An unrestricted role keeps the specific message.
        $user = $this->user();
        $plain = $user instanceof User && ! app(AccessResolver::class)->canAcrossOrganisation($user, Permission::AssetsView);
        $ignoreId = $ignore === null ? null : (int) $ignore;
        $unique = fn (string $column, string $what, int $max) => ['nullable', 'string', 'max:'.$max, new UniqueInOrganisation($column, $organisation, $ignoreId, $plain ? "That {$what} cannot be used. Choose another".($column === 'asset_number' ? ', or leave it blank to have one made.' : '.') : null)];

        return [
            'asset_number' => $unique('asset_number', 'asset number', 40),
            'barcode' => $unique('barcode', 'barcode', 80),
            'rfid_tag' => $unique('rfid_tag', 'RFID tag', 80),
            'serial_number' => ['nullable', 'string', 'max:120'],
            'description' => ['required', 'string', 'max:255'],
            'category_id' => $pick('asset_categories'),
            'manufacturer' => ['nullable', 'string', 'max:120'],
            'model' => ['nullable', 'string', 'max:120'],
            'acquisition_date' => ['nullable', 'date', 'before_or_equal:today'],
            'acquisition_cost' => ['bail', 'nullable', 'string', 'max:30', fn ($a, $v, $fail) => $v === null || Cents::parse($v) !== null || $fail('Enter an amount such as 12500 or 12 500.50.')],
            'current_value' => ['bail', 'nullable', 'string', 'max:30', fn ($a, $v, $fail) => $v === null || Cents::parse($v) !== null || $fail('Enter an amount such as 9000 or 9 000.00.')],
            'salvage_value' => ['bail', 'nullable', 'string', 'max:30', fn ($a, $v, $fail) => $v === null || Cents::parse($v) !== null || $fail('Enter an amount.')],
            'depreciation_method' => ['required', Rule::in(['none', 'straight_line'])],
            'useful_life_months' => ['nullable', 'integer', 'between:1,1200', 'required_if:depreciation_method,straight_line'],
            'financial_reference' => ['nullable', 'string', 'max:80'],
            'gl_account' => ['nullable', 'string', 'max:40'],
            'department_id' => $pick('departments'),
            'cost_centre_id' => $pick('cost_centres'),
            'location_id' => $pick('locations'),
            'custodian_id' => $pick('custodians'),
            'status' => ['required', Rule::enum(AssetStatus::class)],
            'condition' => ['required', Rule::enum(AssetCondition::class)],
            'ownership' => ['required', Rule::enum(AssetOwnership::class)],
            'lifecycle' => [$this->isMethod('POST') ? 'required' : 'prohibited', Rule::in(array_map(fn (AssetLifecycle $s) => $s->value, AssetChanges::ENTRY_STATES))],
            'supplier' => ['nullable', 'string', 'max:160'],
            'purchase_order' => ['nullable', 'string', 'max:80'],
            'invoice_reference' => ['nullable', 'string', 'max:80'],
            'warranty_expires_on' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * The fields the service takes: amounts converted to cents, blanks to null.
     *
     * @return array<string, mixed>
     */
    public function assetFields(): array
    {
        $data = $this->safe()->except(['acquisition_cost', 'current_value', 'salvage_value', 'reason']);

        foreach (['acquisition_cost' => 'acquisition_cost_cents', 'current_value' => 'current_value_cents', 'salvage_value' => 'salvage_value_cents'] as $input => $column) {
            // A new asset with no amount is R0. An EDIT that leaves an amount out leaves it alone (round 4: an API PUT with only a description used to ask for the cost
            // and value to become 0); the web form always sends the box, so a blank box there still means 0.
            if ($this->isMethod('POST') || $this->has($input)) {
                $data[$column] = Cents::parse($this->input($input)) ?? 0;
            }
        }

        return collect($data)->map(fn ($v) => $v === '' ? null : $v)->all();
    }
}

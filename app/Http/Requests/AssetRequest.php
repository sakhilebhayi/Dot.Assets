<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\AssetCondition;
use App\Enums\AssetLifecycle;
use App\Enums\AssetOwnership;
use App\Enums\AssetStatus;
use App\Enums\Permission;
use App\Models\Asset;
use App\Models\User;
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

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $organisation = (int) CurrentOrganisation::id();
        $route = $this->route('asset');
        $ignore = $route instanceof Asset ? $route->getKey() : (is_numeric($route) ? (int) $route : null);
        $pick = fn (string $table) => ['nullable', 'integer', Rule::exists($table, 'id')->where('organisation_id', $organisation)->whereNull('archived_at')];
        $unique = fn (string $column) => ['nullable', 'string', 'max:80', Rule::unique('assets', $column)->where('organisation_id', $organisation)->ignore($ignore)];

        return [
            'asset_number' => ['nullable', 'string', 'max:40', Rule::unique('assets', 'asset_number')->where('organisation_id', $organisation)->ignore($ignore)],
            'barcode' => $unique('barcode'),
            'rfid_tag' => $unique('rfid_tag'),
            'serial_number' => ['nullable', 'string', 'max:120'],
            'description' => ['required', 'string', 'max:255'],
            'category_id' => $pick('asset_categories'),
            'manufacturer' => ['nullable', 'string', 'max:120'],
            'model' => ['nullable', 'string', 'max:120'],
            'acquisition_date' => ['nullable', 'date', 'before_or_equal:today'],
            'acquisition_cost' => ['nullable', 'string', 'max:30', fn ($a, $v, $fail) => $v === null || Cents::parse($v) !== null || $fail('Enter an amount such as 12500 or 12 500.50.')],
            'current_value' => ['nullable', 'string', 'max:30', fn ($a, $v, $fail) => $v === null || Cents::parse($v) !== null || $fail('Enter an amount such as 9000 or 9 000.00.')],
            'salvage_value' => ['nullable', 'string', 'max:30', fn ($a, $v, $fail) => $v === null || Cents::parse($v) !== null || $fail('Enter an amount.')],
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
     * A person whose role covers only part of the register is not told that a number is "already taken" by an asset they cannot see: they get the same
     * plain refusal for any number that cannot be used (EA round 2 F4). An unrestricted role keeps the specific message.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        $user = $this->user();

        if ($user instanceof User && ! app(AccessResolver::class)->canAcrossOrganisation($user, Permission::AssetsView)) {
            return [
                'asset_number.unique' => 'That asset number cannot be used. Choose another, or leave it blank to have one made.',
                'barcode.unique' => 'That barcode cannot be used. Choose another.',
                'rfid_tag.unique' => 'That RFID tag cannot be used. Choose another.',
            ];
        }

        return [];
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
            $data[$column] = Cents::parse($this->input($input)) ?? 0;
        }

        return collect($data)->map(fn ($v) => $v === '' ? null : $v)->all();
    }
}

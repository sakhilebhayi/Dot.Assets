<?php

declare(strict_types=1);

namespace App\Http\Controllers\Register;

use App\Enums\AssetCondition;
use App\Enums\AssetOwnership;
use App\Enums\AssetStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\AssetRequest;
use App\Models\Asset;
use App\Services\Integrations\Finance\DeliveredEquipment;
use App\Services\Integrations\Finance\FinanceRefused;
use App\Services\Register\AssetChanges;
use App\Support\CurrentOrganisation;
use App\Support\RegisterOptions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * "Add to Dot.Assets" from a delivered order in Dot.Finance. The link brings a reference and nothing else, and opening it changes nothing: it shows the register
 * form with what Dot.Finance knows filled in. Saving asks Dot.Finance again, so what is recorded as the source is never taken from the form.
 */
class AssetFromFinanceController extends Controller
{
    public function __construct(private readonly DeliveredEquipment $equipment) {}

    public function create(Request $request, string $uuid): View|Response
    {
        abort_unless(DeliveredEquipment::enabled(), 404);
        Gate::authorize('create', Asset::class);

        try {
            $found = $this->equipment->find($request->user(), $uuid);
            $free = $this->equipment->free($uuid, $found['delivered']);

            if ($free === []) {
                throw new FinanceRefused($this->equipment->full($found['delivered']));
            }
        } catch (FinanceRefused $refused) {
            return response()->view('register.assets.from-finance-refused', ['why' => $refused->getMessage()]);
        }

        // The register works in one currency per company; an order in another one brings no amount.
        $priced = $found['currency'] === CurrentOrganisation::currencyCode() && $found['unit_price_cents'] > 0;

        return view('register.assets.form', [
            'asset' => new Asset([
                'status' => AssetStatus::Active, 'condition' => AssetCondition::Good, 'ownership' => AssetOwnership::Owned, 'depreciation_method' => 'none',
                'description' => $found['description'], 'supplier' => $found['supplier'], 'purchase_order' => $found['order_number'], 'acquisition_date' => $found['delivered_on'],
            ] + ($priced ? ['acquisition_cost_cents' => $found['unit_price_cents']] : [])),
            'options' => RegisterOptions::forForms(), 'entryStates' => AssetChanges::ENTRY_STATES,
            'delivery' => ['uuid' => $uuid, 'company' => (int) CurrentOrganisation::id(), 'unit' => $free[0], 'delivered' => $found['delivered'], 'priced' => $priced, 'price_includes_vat' => $found['price_includes_vat'], 'order' => $found['order_number']],
        ]);
    }

    public function store(AssetRequest $request, string $uuid): RedirectResponse
    {
        abort_unless(DeliveredEquipment::enabled(), 404);
        Gate::authorize('create', Asset::class);

        // The page said which company the asset is for. If the person has switched since, nothing is made.
        if ((int) $request->input('company') !== (int) CurrentOrganisation::id()) {
            return back()->withInput()->withErrors(['company' => 'You have switched company since this page was opened, so nothing was saved. Check the company and try again.']);
        }

        try {
            $made = $this->equipment->register($request->user(), $uuid, (int) $request->input('unit'), $request->assetFields() + ['lifecycle' => $request->input('lifecycle')]);
        } catch (FinanceRefused $refused) {
            return back()->withInput()->withErrors(['company' => $refused->getMessage()]);
        }

        return $made['left'] > 0
            ? redirect()->route('assets.from-finance.create', $uuid)->with('status', $made['asset']->asset_number.' is registered and waits for someone else to approve it. Here is the next one.')
            : redirect()->route('assets.show', $made['asset'])->with('status', 'The asset is registered and waits for someone else to approve it.');
    }
}

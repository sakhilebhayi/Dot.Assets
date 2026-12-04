<?php

declare(strict_types=1);

namespace App\Http\Controllers\Reconciliation;

use App\Http\Controllers\Controller;
use App\Models\ReconciliationRun;
use App\Services\Reconciliation\ReconciliationRules;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class RulesController extends Controller
{
    public function __construct(private readonly ReconciliationRules $rules) {}

    public function edit(): View
    {
        Gate::authorize('configure', ReconciliationRun::class);

        return view('reconciliation.rules', ['rules' => $this->rules->current(), 'defaults' => ReconciliationRules::DEFAULTS]);
    }

    public function update(Request $request): RedirectResponse
    {
        Gate::authorize('configure', ReconciliationRun::class);

        $this->rules->save($request->user(), $request->all());

        return redirect()->route('reconciliation.rules')->with('status', 'The rules are saved. The next run uses them; runs already made keep the rules they were made with.');
    }
}

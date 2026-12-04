<?php

declare(strict_types=1);

namespace App\Http\Controllers\Automation;

use App\Http\Controllers\Controller;
use App\Models\AutomationRule;
use App\Models\AutomationRun;
use App\Services\Automation\Automation;
use App\Services\Automation\AutomationCatalogue;
use App\Services\Automation\AutomationRefused;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

/** The automation rules (spec section 44): switch them on, set when they speak, try one without sending anything, and read what they did. */
class AutomationController extends Controller
{
    public function __construct(private readonly Automation $automation) {}

    public function index(Request $request): View
    {
        $rules = AutomationRule::query()->get()->keyBy('check_key');

        return view('automation.index', [
            'rules' => $rules, 'checks' => AutomationCatalogue::CHECKS, 'manage' => $request->user()->can('automation-manage'),
            'runs' => AutomationRun::query()->orderByDesc('id')->limit(30)->get(), 'labels' => collect(AutomationCatalogue::CHECKS)->map(fn (array $c) => $c['label']),
            'missing' => count(AutomationCatalogue::CHECKS) - $rules->count(),
        ]);
    }

    public function install(Request $request): RedirectResponse
    {
        $made = $this->automation->install($request->user());

        return redirect()->route('automation.index')->with('status', $made === 0 ? 'Every rule already exists.' : "{$made} rules were made. They are all off until you switch them on.");
    }

    public function update(Request $request, AutomationRule $rule): RedirectResponse
    {
        // Every rule has its own form on one page, so a mistake is explained once at the top rather than under every field of the same name.
        $check = Validator::make($request->all(), ['active' => ['nullable', 'boolean'], 'threshold' => ['required', 'integer', 'min:0', 'max:10000'], 'param' => ['nullable', 'integer', 'min:1', 'max:3650']]);

        if ($check->fails()) {
            return back()->withErrors(['automation' => (string) $check->errors()->first()]);
        }

        $data = $check->validated();

        try {
            $this->automation->update($request->user(), $rule, $request->boolean('active'), (int) $data['threshold'], isset($data['param']) ? (int) $data['param'] : null);
        } catch (AutomationRefused $e) {
            return back()->withInput()->withErrors(['automation' => $e->getMessage()]);
        }

        return redirect()->route('automation.index')->with('status', 'Saved.');
    }

    public function dryRun(Request $request, AutomationRule $rule): RedirectResponse
    {
        try {
            $run = $this->automation->dryRun($request->user(), $rule);
        } catch (AutomationRefused $e) {
            return back()->withErrors(['automation' => $e->getMessage()]);
        }

        return redirect()->route('automation.index')->with('status', 'Dry run: '.($run->summary ?? 'nothing to report.').' Nothing was sent or made.');
    }
}

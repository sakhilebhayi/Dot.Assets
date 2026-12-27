<?php

declare(strict_types=1);

namespace App\Http\Controllers\Condition;

use App\Enums\AssetCondition;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\ConditionAssessment;
use App\Models\ConditionPhoto;
use App\Services\Access\AccessResolver;
use App\Services\Condition\ConditionRefused;
use App\Services\Condition\Conditions;
use App\Services\Condition\ConditionScale;
use App\Services\Register\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class ConditionController extends Controller
{
    public function __construct(private readonly Conditions $conditions, private readonly ConditionScale $scale, private readonly Settings $settings, private readonly AccessResolver $access) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', ConditionAssessment::class);

        $user = $request->user();
        $view = in_array($request->query('view'), ['due', 'deteriorated', 'recent'], true) ? (string) $request->query('view') : 'due';
        $per = (int) config('assets.per_page');

        $rows = match ($view) {
            'deteriorated' => $this->conditions->deteriorated($user)->with(['asset:id,asset_number,description,condition', 'assessor:id,name'])->orderByDesc('condition_assessments.assessed_on')->orderByDesc('condition_assessments.id')->paginate($per),
            'recent' => $this->access->limitByAssetColumn(ConditionAssessment::query(), $user, Permission::ConditionsView)->with(['asset:id,asset_number,description,condition', 'assessor:id,name'])->orderByDesc('assessed_on')->orderByDesc('id')->paginate($per),
            default => $this->conditions->due(null, $user)->with('category:id,name,assessment_interval_months')->orderByRaw('assets.last_assessed_on is not null')->orderBy('assets.last_assessed_on')->orderBy('assets.asset_number')->paginate($per),
        };

        return view('conditions.index', [
            'view' => $view, 'rows' => $rows->withQueryString(), 'summary' => $this->conditions->summary(null, $user), 'scale' => $this->scale, 'today' => Carbon::today(),
            'canConfigure' => $user->can('configure', ConditionAssessment::class), 'settings' => $this->settings->peek(),
        ]);
    }

    public function assess(Request $request, Asset $asset): View
    {
        Gate::authorize('create', [ConditionAssessment::class, $asset]);

        $asset->load(['category:id,name', 'location', 'custodian:id,name']);
        $history = ConditionAssessment::query()->where('asset_id', $asset->getKey())->with(['assessor:id,name', 'photos:id,assessment_id'])->orderByDesc('assessed_on')->orderByDesc('id')->limit(30)->get();

        return view('conditions.assess', ['asset' => $asset, 'options' => $this->scale->options(), 'scale' => $this->scale, 'history' => $history, 'maxPhotos' => Conditions::MAX_PHOTOS, 'today' => Carbon::today()->toDateString()]);
    }

    public function store(Request $request, Asset $asset): RedirectResponse
    {
        Gate::authorize('create', [ConditionAssessment::class, $asset]);

        $data = $request->validate([
            'condition' => ['required', 'string', 'max:60'],
            'notes' => ['nullable', 'string', 'max:500'], 'assessed_on' => ['nullable', 'date_format:Y-m-d'],
            'photos' => ['nullable', 'array', 'max:'.Conditions::MAX_PHOTOS], 'photos.*' => ['file'],
        ]);

        // The form offers the fixed conditions and the organisation's own grades ("grade:key"); a grade is recorded as the condition it counts as, with its name kept beside it.
        $grade = null;
        $chosen = $data['condition'];

        if (str_starts_with($chosen, ConditionScale::GRADE_PREFIX)) {
            $grade = $this->scale->grade(substr($chosen, strlen(ConditionScale::GRADE_PREFIX)));
            $chosen = $grade['base'] ?? '';
        }

        $condition = AssetCondition::tryFrom($chosen);

        if ($condition === null) {
            return back()->withInput()->withErrors(['condition' => 'Choose one of the conditions listed.']);
        }

        try {
            $assessment = $this->conditions->assess($request->user(), $asset, $condition, $data['notes'] ?? null, $data['assessed_on'] ?? null, array_values($request->file('photos', [])), 'web', $grade['label'] ?? null);
        } catch (ConditionRefused $e) {
            return back()->withInput()->withErrors(['condition' => $e->getMessage()]);
        }

        return redirect()->route('conditions.assess', $asset)->with('status', $assessment->deteriorated ? 'Recorded. The condition has dropped by more than the organisation allows, so it is flagged.' : 'Recorded.');
    }

    public function photo(ConditionPhoto $photo): Response
    {
        $assessment = ConditionAssessment::query()->findOrFail($photo->assessment_id);
        Gate::authorize('view', $assessment);

        $bytes = $this->conditions->photoContents($photo);
        abort_if($bytes === null, 404);

        return response($bytes, 200, ['Content-Type' => 'image/jpeg', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }

    public function settings(Request $request): View
    {
        Gate::authorize('configure', ConditionAssessment::class);

        return view('conditions.settings', [
            'settings' => $this->settings->current(), 'conditions' => AssetCondition::cases(), 'scale' => $this->scale,
            'categories' => AssetCategory::query()->active()->orderBy('name')->limit(500)->get(['id', 'name', 'assessment_interval_months']),
        ]);
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        Gate::authorize('configure', ConditionAssessment::class);

        $data = $request->validate([
            'labels' => ['nullable', 'array'], 'labels.*' => ['nullable', 'string', 'max:40'],
            'enabled' => ['nullable', 'array'], 'enabled.*' => ['string', 'in:'.implode(',', array_map(fn (AssetCondition $c) => $c->value, AssetCondition::cases()))],
            'deterioration_steps' => ['required', 'integer', 'min:0', 'max:8'], 'default_assessment_months' => ['required', 'integer', 'min:0', 'max:120'],
            'stale_verification_months' => ['required', 'integer', 'min:1', 'max:120'], 'disposal_needs_finance' => ['nullable', 'boolean'],
            'category_months' => ['nullable', 'array'], 'category_months.*' => ['nullable', 'integer', 'min:0', 'max:120'],
            'grades' => ['nullable', 'array', 'max:'.(ConditionScale::MAX_GRADES + 2)], 'grades.*.label' => ['nullable', 'string', 'max:40'], 'grades.*.base' => ['nullable', 'string', 'max:20'],
        ]);

        try {
            $this->scale->configure($request->user(), [
                'labels' => $data['labels'] ?? [], 'enabled' => array_values($data['enabled'] ?? []), 'deterioration_steps' => (int) $data['deterioration_steps'],
                'default_assessment_months' => (int) $data['default_assessment_months'], 'stale_verification_months' => (int) $data['stale_verification_months'],
                'disposal_needs_finance' => (bool) ($data['disposal_needs_finance'] ?? false),
            ] + ($request->has('grades') ? ['grades' => array_values($data['grades'] ?? [])] : []));
        } catch (ConditionRefused $e) {
            return back()->withInput()->withErrors(['settings' => $e->getMessage()]);
        }

        $this->scale->setCategoryIntervals($request->user(), (array) ($data['category_months'] ?? []));

        return back()->with('status', 'Saved.');
    }
}

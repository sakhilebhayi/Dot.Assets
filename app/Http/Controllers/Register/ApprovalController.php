<?php

declare(strict_types=1);

namespace App\Http\Controllers\Register;

use App\Enums\ApprovalStatus;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\ApprovalRequest;
use App\Models\Asset;
use App\Services\Access\AccessResolver;
use App\Services\Access\ApprovalGuard;
use App\Services\Access\ApprovalRefused;
use App\Services\Register\ApprovalWorkflow;
use App\Support\HistoryNames;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class ApprovalController extends Controller
{
    public function index(Request $request, AccessResolver $access, ApprovalGuard $guard): View
    {
        Gate::authorize('viewAny', ApprovalRequest::class);

        $user = $request->user();
        $seeAll = $access->can($user, Permission::ApprovalsView);
        $status = ApprovalStatus::tryFrom((string) $request->query('status')) ?? ApprovalStatus::Pending;

        $query = ApprovalRequest::query()->with(['asset:id,asset_number,description,department_id,cost_centre_id', 'proposer:id,name', 'decider:id,name'])->where('status', $status->value)
            ->where(function (Builder $q) use ($user, $seeAll): void {
                $q->where('proposed_by', $user->getKey());

                if ($seeAll) {
                    $q->orWhereIn('asset_id', Asset::query()->visibleTo($user)->select('assets.id'));
                }
            })
            ->orderByDesc('id');

        $requests = $query->paginate((int) config('assets.per_page'))->withQueryString();

        return view('register.approvals.index', [
            'requests' => $requests, 'status' => $status, 'names' => HistoryNames::for(collect(), collect($requests->items())),
            'decidable' => $requests->getCollection()->mapWithKeys(fn (ApprovalRequest $r) => [$r->getKey() => $guard->canDecide($user, $r)])->all(),
        ]);
    }

    public function decide(Request $request, ApprovalRequest $approvalRequest, ApprovalWorkflow $workflow): RedirectResponse
    {
        $data = $request->validate(['decision' => ['required', 'in:approve,reject'], 'note' => ['nullable', 'string', 'max:500']]);

        try {
            $workflow->decide($request->user(), $approvalRequest, $data['decision'] === 'approve', $data['note'] ?? null);
        } catch (ApprovalRefused $e) {
            return back()->withErrors(['decision' => $e->getMessage()]);
        }

        return back()->with('status', $data['decision'] === 'approve' ? 'Approved and applied.' : 'Rejected. Nothing changed.');
    }
}

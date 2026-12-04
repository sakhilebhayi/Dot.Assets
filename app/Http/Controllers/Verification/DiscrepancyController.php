<?php

declare(strict_types=1);

namespace App\Http\Controllers\Verification;

use App\Http\Controllers\Controller;
use App\Models\VerificationDiscrepancy;
use App\Services\Access\ApprovalRefused;
use App\Services\Verification\VerificationRefused;
use App\Services\Verification\VerificationReview;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class DiscrepancyController extends Controller
{
    public function decide(Request $request, VerificationDiscrepancy $discrepancy, VerificationReview $review): RedirectResponse
    {
        Gate::authorize('decide', $discrepancy);
        $data = $request->validate(['decision' => ['required', 'in:accept,resolve'], 'note' => ['nullable', 'string', 'max:500']]);

        try {
            $review->decide($request->user(), $discrepancy, $data['decision'] === 'accept', $data['note'] ?? null);
        } catch (VerificationRefused|ApprovalRefused $e) {
            return back()->withErrors(['discrepancy_'.$discrepancy->getKey() => $e->getMessage()]);
        }

        return back()->with('status', $data['decision'] === 'accept' ? 'Accepted.' : 'Resolved. The register was not changed.');
    }
}

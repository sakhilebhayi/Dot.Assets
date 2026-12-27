<?php

declare(strict_types=1);

namespace App\Http\Controllers\Governance;

use App\Models\SupportCall;
use App\Services\Governance\SatisfactionRatings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** The requester's rating of a finished call. The service refuses anyone but the requester. */
class RatingController extends GovernanceController
{
    public function store(Request $request, SupportCall $call, SatisfactionRatings $ratings): RedirectResponse
    {
        $data = $request->validate(['score' => ['required', 'integer', 'between:1,5'], 'comment' => ['nullable', 'string', 'max:1000']]);

        return $this->run(fn () => $ratings->rate($call, $request->user(), (int) $data['score'], $data['comment'] ?? null), 'Thank you. Your rating is recorded.');
    }
}

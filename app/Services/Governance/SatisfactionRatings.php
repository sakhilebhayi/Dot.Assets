<?php

declare(strict_types=1);

namespace App\Services\Governance;

use App\Enums\SupportStatus;
use App\Models\SupportCall;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The requester's rating of a call (1 to 5, with an optional comment), given once, only by the person who logged it, only after the call is resolved or closed.
 * It feeds the quarterly SLA review; nothing else reads it.
 */
class SatisfactionRatings
{
    public function __construct(private readonly AuditLog $audit) {}

    /** @throws GovernanceRefused */
    public function rate(SupportCall $call, User $actor, int $score, ?string $comment): SupportCall
    {
        if ($score < 1 || $score > 5) {
            throw new GovernanceRefused('Rate the service from 1 to 5.');
        }

        return DB::transaction(function () use ($call, $actor, $score, $comment): SupportCall {
            $locked = SupportCall::query()->lockForUpdate()->findOrFail($call->getKey());

            if ($locked->requester_id !== $actor->getKey()) {
                throw new GovernanceRefused('Only the person who logged a call can rate it.');
            }

            if (! in_array($locked->status, [SupportStatus::Resolved, SupportStatus::Closed], true)) {
                throw new GovernanceRefused('A call can be rated once it has been resolved.');
            }

            if ($locked->satisfaction !== null) {
                throw new GovernanceRefused('You have already rated this call.');
            }

            $locked->forceFill(['satisfaction' => $score, 'satisfaction_comment' => $comment !== null && trim($comment) !== '' ? mb_substr(trim($comment), 0, 1000) : null, 'satisfaction_at' => CarbonImmutable::now()])->save();
            $this->audit->record('support.call.rated', ['subject' => $locked, 'actor' => $actor, 'after' => ['reference' => $locked->reference, 'score' => $score]]);

            return $locked->refresh();
        });
    }
}

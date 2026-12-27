<?php

declare(strict_types=1);

namespace App\Services\Support;

use App\Enums\IncidentStatus;
use App\Enums\SupportEventKind;
use App\Enums\SupportKind;
use App\Models\Incident;
use App\Models\IncidentUpdate;
use App\Models\SupportCall;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Major incidents (spec section 22): one event that many calls are about. Declared with a severity, worked with a communication log, resolved, reviewed, closed.
 * It cannot be closed until its post-incident review is written and every call linked to it is finished.
 */
class Incidents
{
    public function __construct(private readonly SupportNumbers $numbers, private readonly SupportCalls $calls, private readonly SupportNotices $notices, private readonly SupportLines $lines, private readonly AuditLog $audit) {}

    /**
     * @param  list<int>  $callIds
     *
     * @throws SupportRefused
     */
    public function declare(User $actor, string $title, int $severity, ?string $summary, ?string $impact, array $callIds = []): Incident
    {
        $title = trim($title);

        if ($title === '' || $severity < 1 || $severity > 3) {
            throw new SupportRefused('A major incident needs a title and a severity from 1 to 3.');
        }

        $incident = DB::transaction(function () use ($actor, $title, $severity, $summary, $impact, $callIds): Incident {
            $incident = Incident::query()->create([
                'reference' => $this->numbers->next(SupportNumbers::INCIDENT), 'title' => $title, 'severity' => $severity, 'status' => IncidentStatus::Open,
                'summary' => $summary !== null && trim($summary) !== '' ? trim($summary) : null, 'impact' => $impact !== null && trim($impact) !== '' ? trim($impact) : null,
                'declared_by' => $actor->getKey(), 'declared_at' => CarbonImmutable::now(),
            ]);

            foreach (array_unique(array_map('intval', $callIds)) as $id) {
                $this->linkInside($incident, SupportCall::query()->lockForUpdate()->findOrFail($id), $actor);
            }

            $this->audit->record('incident.declared', ['subject' => $incident, 'actor' => $actor, 'after' => ['reference' => $incident->reference, 'severity' => $severity, 'calls' => count($callIds)]]);

            return $incident;
        });

        $this->notices->to($this->lines->staffOf(1)->merge($this->lines->staffOf(2))->merge($this->lines->staffOf(3)), 'incident.declared', 'A major incident was declared', "{$incident->reference}: {$incident->title} (severity {$incident->severity})", route('incidents.show', $incident), $actor->getKey());

        return $incident;
    }

    /** @throws SupportRefused */
    public function link(Incident $incident, SupportCall $call, User $actor): void
    {
        if (! $incident->status->isOpen()) {
            throw new SupportRefused('This incident is '.$incident->status->value.'. Calls can only be linked while it is open.');
        }

        DB::transaction(fn () => $this->linkInside($incident, SupportCall::query()->lockForUpdate()->findOrFail($call->getKey()), $actor));
    }

    public function unlink(Incident $incident, SupportCall $call, User $actor): void
    {
        DB::transaction(function () use ($incident, $call, $actor): void {
            $locked = SupportCall::query()->lockForUpdate()->findOrFail($call->getKey());

            if ($locked->incident_id !== $incident->getKey()) {
                return;
            }

            $locked->forceFill(['incident_id' => null])->save();
            $this->calls->event($locked, SupportEventKind::Linked, $actor, "Removed from major incident {$incident->reference}.", 'internal');
            $this->audit->record('incident.call_unlinked', ['subject' => $incident, 'actor' => $actor, 'after' => ['call' => $locked->reference]]);
        });
    }

    /** @throws SupportRefused */
    public function update(Incident $incident, User $actor, string $audience, string $body): IncidentUpdate
    {
        $body = trim($body);

        if ($body === '' || ! in_array($audience, ['internal', 'stakeholders'], true)) {
            throw new SupportRefused('Write the update and say who it is for.');
        }

        return DB::transaction(function () use ($incident, $actor, $audience, $body): IncidentUpdate {
            $update = IncidentUpdate::query()->create(['incident_id' => $incident->getKey(), 'author_id' => $actor->getKey(), 'audience' => $audience, 'body' => $body, 'created_at' => CarbonImmutable::now()]);
            $this->audit->record('incident.update_logged', ['subject' => $incident, 'actor' => $actor, 'after' => ['audience' => $audience]]);

            return $update;
        });
    }

    /** @throws SupportRefused */
    public function transition(Incident $incident, User $actor, IncidentStatus $next, ?string $note = null): Incident
    {
        return DB::transaction(function () use ($incident, $actor, $next, $note): Incident {
            $locked = Incident::query()->lockForUpdate()->findOrFail($incident->getKey());

            if (! in_array($next, $locked->status->transitions(), true)) {
                throw new SupportRefused('An incident that is '.$locked->status->value." cannot become {$next->value}.");
            }

            if ($next === IncidentStatus::Closed) {
                if ($locked->review_completed_at === null) {
                    throw new SupportRefused('Write the post-incident review before closing the incident.');
                }

                if ($locked->calls()->whereNotIn('status', ['resolved', 'closed', 'cancelled'])->exists()) {
                    throw new SupportRefused('Some calls linked to this incident are still open. Finish or unlink them first.');
                }
            }

            $before = $locked->status;
            $now = CarbonImmutable::now();
            $locked->status = $next;

            match ($next) {
                IncidentStatus::Mitigated => $locked->mitigated_at = $now,
                IncidentStatus::Resolved => $locked->resolved_at = $now,
                IncidentStatus::Closed => $locked->closed_at = $now,
                IncidentStatus::Open => $locked->forceFill(['resolved_at' => null, 'closed_at' => null]),
            };

            $locked->save();
            $this->audit->record('incident.status', ['subject' => $locked, 'actor' => $actor, 'reason' => $note, 'before' => ['status' => $before->value], 'after' => ['status' => $next->value, 'reference' => $locked->reference]]);

            if ($note !== null && trim($note) !== '') {
                IncidentUpdate::query()->create(['incident_id' => $locked->getKey(), 'author_id' => $actor->getKey(), 'audience' => 'internal', 'body' => 'Status: '.$next->label().'. '.trim($note), 'created_at' => $now]);
            }

            return $locked->refresh();
        });
    }

    /**
     * @param  array{summary: string, cause: string, went_well?: string|null, improvements: string}  $review
     *
     * @throws SupportRefused
     */
    public function completeReview(Incident $incident, User $actor, array $review): Incident
    {
        foreach (['summary', 'cause', 'improvements'] as $field) {
            if (trim($review[$field]) === '') {
                throw new SupportRefused('The review needs a summary, the cause and what will be improved.');
            }
        }

        return DB::transaction(function () use ($incident, $actor, $review): Incident {
            $locked = Incident::query()->lockForUpdate()->findOrFail($incident->getKey());

            if (! in_array($locked->status, [IncidentStatus::Resolved, IncidentStatus::Closed], true)) {
                throw new SupportRefused('The review is written once the incident is resolved.');
            }

            $locked->forceFill([
                'review_summary' => trim($review['summary']), 'review_cause' => trim($review['cause']), 'review_went_well' => trim((string) ($review['went_well'] ?? '')) ?: null,
                'review_improvements' => trim($review['improvements']), 'review_completed_at' => CarbonImmutable::now(), 'review_completed_by' => $actor->getKey(),
            ])->save();
            $this->audit->record('incident.review_completed', ['subject' => $locked, 'actor' => $actor, 'after' => ['reference' => $locked->reference]]);

            return $locked->refresh();
        });
    }

    private function linkInside(Incident $incident, SupportCall $call, User $actor): void
    {
        if ($call->kind !== SupportKind::Incident) {
            throw new SupportRefused("{$call->reference} is not an incident call, so it cannot be linked to a major incident.");
        }

        if ($call->incident_id === $incident->getKey()) {
            return;
        }

        $call->forceFill(['incident_id' => $incident->getKey()])->save();
        $this->calls->event($call, SupportEventKind::Linked, $actor, "Linked to major incident {$incident->reference}: {$incident->title}.", 'public');
        $this->audit->record('incident.call_linked', ['subject' => $incident, 'actor' => $actor, 'after' => ['call' => $call->reference]]);
    }
}

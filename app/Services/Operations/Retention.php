<?php

declare(strict_types=1);

namespace App\Services\Operations;

use App\Models\RegisterDocument;
use App\Models\RetentionSetting;
use App\Services\Audit\AuditLog;
use App\Support\CurrentOrganisation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * How long each kind of record is kept (spec sections 35 and 27). Every period is data per organisation and the default is 0, which means KEEP FOR EVER: nothing is
 * deleted until an owner sets a number of days above 0. A prune deletes only what is finished (closed, applied, rejected, read), writes one audit entry per category with the
 * count, and leaves the records the audit trail itself depends on alone. The audit trail is append-only by design (database triggers), so there is no retention for it,
 * and the audit entries that record exports are part of it.
 */
class Retention
{
    public const CATEGORIES = [
        'import_files' => ['Import files', 'The uploaded file of an import that has been applied, rolled back or rejected. The import, its report and its audit entries stay.'],
        'scan_photos' => ['Scan photographs', 'Photographs taken during verification of a project that is closed. The scan record stays.'],
        'condition_photos' => ['Condition photographs', 'Photographs of a condition assessment. The assessment stays.'],
        'closed_call_attachments' => ['Closed call attachments', 'Files attached to a support call that has been closed. The call and its history stay.'],
        'removed_documents' => ['Removed documents', 'Documents someone removed from the library (every version). The thing they belonged to, and its audit entries, stay.'],
        'notifications' => ['Notices and delivery log', 'Notices people have read, and the log of notice deliveries.'],
        'security_events' => ['Security log', 'Failed sign-ins, refusals and ended sessions.'],
        'api_logs' => ['API request log', 'The one-line record of each API request (method, path, answer, time). Tokens and their audit entries stay.'],
        'webhook_deliveries' => ['Webhook delivery log', 'Deliveries that were sent, gave up or were cancelled, with their payload. The webhooks themselves stay.'],
    ];

    public function __construct(private readonly AuditLog $audit) {}

    public function days(int $organisationId, string $category): int
    {
        return (int) (RetentionSetting::query()->forOrganisation($organisationId)->where('category', $category)->value('days') ?? 0);
    }

    public function set(int $organisationId, string $category, int $days): void
    {
        abort_unless(isset(self::CATEGORIES[$category]), 404);
        CurrentOrganisation::run($organisationId, fn () => RetentionSetting::query()->forOrganisation($organisationId)->updateOrCreate(['organisation_id' => $organisationId, 'category' => $category], ['days' => max(0, min(3650, $days))]));
    }

    /**
     * Delete what has passed its period, for one organisation. With $apply false nothing is deleted and the counts say what would be.
     *
     * @return array<string, int> category => records (or files) affected
     */
    public function prune(int $organisationId, bool $apply, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $result = [];

        foreach (array_keys(self::CATEGORIES) as $category) {
            $days = $this->days($organisationId, $category);

            if ($days <= 0) {
                $result[$category] = 0;

                continue;
            }

            $cutoff = $now->subDays($days);
            $count = CurrentOrganisation::run($organisationId, fn () => $this->{'prune'.str_replace('_', '', ucwords($category, '_'))}($organisationId, $cutoff, $apply));
            $result[$category] = $count;

            if ($apply && $count > 0) {
                $this->audit->record('retention.pruned', ['organisation_id' => $organisationId, 'actor' => null, 'subject_type' => 'retention', 'subject_id' => null, 'after' => ['category' => $category, 'records' => $count, 'older_than_days' => $days], 'source' => 'console']);
            }
        }

        return $result;
    }

    private function pruneImportFiles(int $org, CarbonImmutable $cutoff, bool $apply): int
    {
        $q = DB::table('import_batches')->where('organisation_id', $org)->where('stored_path', '<>', '')->whereIn('status', ['applied', 'rolled_back', 'rejected', 'cancelled', 'failed'])->where('updated_at', '<', $cutoff);

        $count = (clone $q)->count();

        if ($apply) {
            foreach ((clone $q)->get(['id', 'stored_path']) as $batch) {
                Storage::disk('local')->delete($batch->stored_path);
                DB::table('import_batches')->where('id', $batch->id)->update(['stored_path' => '']);
            }
        }

        return $count;
    }

    private function pruneScanPhotos(int $org, CarbonImmutable $cutoff, bool $apply): int
    {
        $ids = DB::table('verification_photos as p')->join('verification_records as r', 'r.id', '=', 'p.record_id')->join('verification_projects as pr', 'pr.id', '=', 'r.project_id')
            ->where('p.organisation_id', $org)->where('pr.status', 'closed')->where('p.created_at', '<', $cutoff)->pluck('p.id');

        return $this->deletePhotos('verification_photos', $ids->all(), $apply);
    }

    private function pruneConditionPhotos(int $org, CarbonImmutable $cutoff, bool $apply): int
    {
        $ids = DB::table('condition_photos')->where('organisation_id', $org)->where('created_at', '<', $cutoff)->pluck('id');

        return $this->deletePhotos('condition_photos', $ids->all(), $apply);
    }

    private function pruneClosedCallAttachments(int $org, CarbonImmutable $cutoff, bool $apply): int
    {
        $table = (new RegisterDocument)->getTable();
        $ids = DB::table($table.' as d')->join('support_calls as c', 'c.id', '=', 'd.subject_id')->where('d.organisation_id', $org)->where('d.subject_type', 'support_call')
            ->where('c.status', 'closed')->where('c.updated_at', '<', $cutoff)->pluck('d.id');

        return $this->deletePhotos($table, $ids->all(), $apply);
    }

    private function pruneRemovedDocuments(int $org, CarbonImmutable $cutoff, bool $apply): int
    {
        $table = (new RegisterDocument)->getTable();
        $ids = DB::table($table)->where('organisation_id', $org)->whereNotNull('removed_at')->where('removed_at', '<', $cutoff)->pluck('id');

        if ($apply) {
            foreach (array_chunk($ids->all(), 200) as $chunk) {
                foreach (DB::table($table)->whereIn('id', $chunk)->pluck('path') as $path) {
                    // A file is only deleted when no row that stays still points at it.
                    if (DB::table($table)->where('path', $path)->whereNotIn('id', $chunk)->doesntExist()) {
                        Storage::disk('local')->delete($path);
                    }
                }

                DB::table($table)->whereIn('id', $chunk)->delete();
            }
        }

        return $ids->count();
    }

    private function pruneApiLogs(int $org, CarbonImmutable $cutoff, bool $apply): int
    {
        $q = DB::table('api_request_logs')->where('organisation_id', $org)->where('created_at', '<', $cutoff);
        $count = (clone $q)->count();

        if ($apply) {
            $q->delete();
        }

        return $count;
    }

    private function pruneWebhookDeliveries(int $org, CarbonImmutable $cutoff, bool $apply): int
    {
        $q = DB::table('webhook_deliveries')->where('organisation_id', $org)->whereIn('status', ['sent', 'failed', 'cancelled'])->where('updated_at', '<', $cutoff);
        $count = (clone $q)->count();

        if ($apply) {
            $q->delete();
        }

        return $count;
    }

    private function pruneNotifications(int $org, CarbonImmutable $cutoff, bool $apply): int
    {
        $deliveries = DB::table('notification_deliveries')->where('organisation_id', $org)->where('created_at', '<', $cutoff);
        $users = DB::table('role_assignments')->where('organisation_id', $org)->pluck('user_id');
        $read = DB::table('notifications')->whereNotNull('read_at')->where('read_at', '<', $cutoff)->where('notifiable_type', 'App\\Models\\User')->whereIn('notifiable_id', $users);
        $count = (clone $deliveries)->count() + (clone $read)->count();

        if ($apply) {
            $deliveries->delete();
            $read->delete();
        }

        return $count;
    }

    private function pruneSecurityEvents(int $org, CarbonImmutable $cutoff, bool $apply): int
    {
        $q = DB::table('security_events')->where('organisation_id', $org)->where('created_at', '<', $cutoff);
        $count = (clone $q)->count();

        if ($apply) {
            $q->delete();
        }

        return $count;
    }

    /** @param  list<int>  $ids */
    private function deletePhotos(string $table, array $ids, bool $apply): int
    {
        if ($apply) {
            foreach (array_chunk($ids, 200) as $chunk) {
                foreach (DB::table($table)->whereIn('id', $chunk)->pluck('path') as $path) {
                    Storage::disk('local')->delete($path);
                }

                DB::table($table)->whereIn('id', $chunk)->delete();
            }
        }

        return count($ids);
    }
}

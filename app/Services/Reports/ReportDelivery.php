<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Mail\ReportDeliveryMail;
use App\Models\NotificationDelivery;
use App\Models\ReportSchedule;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Notifications\NoticePolicy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Scheduled reports (P8 stored the schedules; this delivers them). Inside the organisation only: a report goes to the person who kept the schedule and nobody else,
 * and only while that person still has an address that can receive mail and may still run and export that report; their own role scope decides the rows. A schedule that
 * can no longer be delivered is not retried every hour: it waits for its next period and the failure is in the delivery log. The audit trail records every delivery.
 */
class ReportDelivery
{
    public function __construct(private readonly ReportCatalogue $catalogue, private readonly ReportRunner $runner, private readonly AuditLog $audit, private readonly NoticePolicy $policy) {}

    /** Deliver every schedule of the current organisation that is due. Returns how many were sent. */
    public function deliverDue(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $sent = 0;

        foreach (ReportSchedule::query()->where('active', true)->with('report')->orderBy('id')->get() as $schedule) {
            if (! $this->isDue($schedule, $now)) {
                continue;
            }

            $schedule->forceFill(['last_run_at' => $now])->save();

            try {
                $sent += $this->deliver($schedule) ? 1 : 0;
            } catch (Throwable $e) {
                report($e);
                $this->log($schedule, 'failed', class_basename($e));
            }
        }

        return $sent;
    }

    public function isDue(ReportSchedule $schedule, CarbonImmutable $now): bool
    {
        if ($schedule->last_run_at === null) {
            return true;
        }

        $last = CarbonImmutable::parse($schedule->last_run_at);

        return match ($schedule->frequency) {
            'daily' => $last->lessThanOrEqualTo($now->subHours(23)),
            'weekly' => $last->lessThanOrEqualTo($now->subDays(7)->addHour()),
            'monthly' => $last->lessThanOrEqualTo($now->subMonthNoOverflow()->addHour()),
            default => false,
        };
    }

    private function deliver(ReportSchedule $schedule): bool
    {
        $saved = $schedule->report;
        $user = User::query()->find($schedule->created_by);
        $definition = $saved === null ? null : $this->catalogue->find($saved->report_key);

        if ($saved === null || $user === null || $definition === null || ! $this->policy->canReceiveMail($user) || ! $this->runner->canRun($user, $definition) || ! $this->runner->canExport($user, $definition)) {
            $this->log($schedule, 'failed', 'not_allowed');

            return false;
        }

        $spec = ReportSpec::fromInput($definition, $saved->spec);
        $headers = $this->runner->headers($definition, $spec);
        $limit = (int) config('assets.export_limit');
        $format = $schedule->format === 'xlsx' ? 'xlsx' : 'csv';
        $path = tempnam(sys_get_temp_dir(), 'rep').'.'.$format;
        $rows = 0;

        try {
            if ($format === 'xlsx') {
                XlsxWriter::write($path, $definition->label(), $headers, (function () use ($definition, $spec, $user, $limit, &$rows) {
                    foreach ($this->runner->stream($definition, $spec, $user, $limit) as $cells) {
                        $rows++;

                        yield $cells;
                    }
                })());
            } else {
                $out = fopen($path, 'w');
                fwrite($out, "\xEF\xBB\xBF");
                fputcsv($out, array_map(fn ($h) => XlsxWriter::guard((string) $h), $headers));

                foreach ($this->runner->stream($definition, $spec, $user, $limit) as $cells) {
                    $rows++;
                    fputcsv($out, array_map(fn ($c) => XlsxWriter::guard((string) $c), $cells));
                }

                fclose($out);
            }

            Mail::to($user)->send(new ReportDeliveryMail($saved->name, $rows, $path, 'report-'.$definition->key().'-'.now()->format('Y-m-d').'.'.$format, $format === 'xlsx' ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'text/csv'));
        } finally {
            @unlink($path);
        }

        $this->audit->record('report.delivered', ['actor' => $user, 'subject_type' => 'report', 'after' => ['report' => $definition->key(), 'format' => $format, 'rows' => $rows, 'to' => 'owner of the schedule']]);
        $this->log($schedule, 'sent', null);

        return true;
    }

    private function log(ReportSchedule $schedule, string $status, ?string $error): void
    {
        NotificationDelivery::query()->create(['organisation_id' => $schedule->organisation_id, 'user_id' => $schedule->created_by, 'type' => 'report.delivered', 'channel' => 'mail', 'status' => $status, 'error' => $error]);
    }
}

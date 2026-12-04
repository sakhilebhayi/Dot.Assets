<?php

declare(strict_types=1);

namespace App\Http\Controllers\Register;

use App\Http\Controllers\Controller;
use App\Models\AuditEntry;
use App\Services\Audit\AuditLog;
use App\Services\Register\AssetRegister;
use App\Support\CurrentOrganisation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AuditController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', AuditEntry::class);

        $filters = $this->filters($request);
        $entries = $this->query($filters)->with('actor:id,name')->paginate((int) config('assets.per_page'))->withQueryString();
        $actions = AuditEntry::query()->select('action')->distinct()->orderBy('action')->limit(100)->pluck('action');

        return view('register.audit.index', [
            'entries' => $entries, 'filters' => $filters, 'actions' => $actions, 'verified' => session('audit_verified'),
            'canExport' => $request->user()->can('export', AuditEntry::class), 'canVerify' => $request->user()->can('verify', AuditEntry::class),
        ]);
    }

    public function export(Request $request, AssetRegister $register, AuditLog $audit): StreamedResponse
    {
        Gate::authorize('export', AuditEntry::class);

        $filters = $this->filters($request);
        $limit = (int) config('assets.export_limit');
        $audit->record('audit.exported', ['subject_type' => 'audit_trail', 'after' => ['filters' => $filters]]);

        return response()->streamDownload(function () use ($filters, $register, $limit): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Entry', 'When (UTC)', 'Who', 'Action', 'Subject', 'Before', 'After', 'Why', 'Source', 'Approval', 'Request']);
            $written = 0;

            foreach ($this->query($filters)->with('actor:id,name')->lazyById(2000, 'audit_entries.id', 'id') as $entry) {
                if ($written++ >= $limit) {
                    break;
                }

                fputcsv($out, array_map([$register, 'guard'], [
                    (string) $entry->seq, $entry->created_at, (string) $entry->actor?->name, $entry->action, trim(($entry->subject_type ?? '').' '.($entry->subject_id ?? '')),
                    (string) $entry->before, (string) $entry->after, (string) $entry->reason, $entry->source, (string) $entry->approval_status, (string) $entry->request_id,
                ]));
            }

            fclose($out);
        }, 'audit-trail-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    public function verify(AuditLog $audit): RedirectResponse
    {
        Gate::authorize('verify', AuditEntry::class);

        $result = $audit->verify(CurrentOrganisation::id());
        $audit->record('audit.verified', ['subject_type' => 'audit_trail', 'after' => ['ok' => $result['ok'] ? '1' : '0', 'checked' => (string) $result['checked']]]);

        return redirect()->route('audit.index')->with('audit_verified', $result);
    }

    /** @return array<string, string> */
    private function filters(Request $request): array
    {
        return array_filter($request->only(['action', 'subject_type', 'subject_id', 'actor', 'from', 'to']), fn ($v) => is_string($v) && $v !== '');
    }

    /**
     * @param  array<string, string>  $filters
     * @return Builder<AuditEntry>
     */
    private function query(array $filters): Builder
    {
        $query = AuditEntry::query()->orderByDesc('audit_entries.id');

        foreach (['action', 'subject_type'] as $column) {
            if (isset($filters[$column])) {
                $query->where('audit_entries.'.$column, $filters[$column]);
            }
        }

        if (isset($filters['subject_id']) && ctype_digit($filters['subject_id'])) {
            $query->where('audit_entries.subject_id', (int) $filters['subject_id']);
        }

        if (isset($filters['actor']) && ctype_digit($filters['actor'])) {
            $query->where('audit_entries.actor_id', (int) $filters['actor']);
        }

        foreach (['from' => ['>=', ' 00:00:00.000000'], 'to' => ['<=', ' 23:59:59.999999']] as $key => [$op, $time]) {
            if (isset($filters[$key]) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $filters[$key])) {
                $query->where('audit_entries.created_at', $op, $filters[$key].$time);
            }
        }

        return $query;
    }
}

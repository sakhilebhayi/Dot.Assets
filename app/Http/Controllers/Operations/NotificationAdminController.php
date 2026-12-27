<?php

declare(strict_types=1);

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Models\NotificationDelivery;
use App\Models\NotificationRule;
use App\Services\Audit\AuditLog;
use App\Services\Notifications\NoticeCatalogue;
use App\Support\CurrentOrganisation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/** Which channels each kind of notice uses in this organisation, and whether the notices are arriving (spec section 32). */
class NotificationAdminController extends Controller
{
    public function __construct(private readonly AuditLog $audit) {}

    public function index(Request $request): View
    {
        $org = (int) CurrentOrganisation::id();
        $rules = NotificationRule::query()->get()->keyBy('type');
        $since = now()->subDays(7);
        $counts = NotificationDelivery::query()->where('organisation_id', $org)->where('created_at', '>=', $since)->select('type', 'channel', 'status', DB::raw('count(*) as n'))->groupBy('type', 'channel', 'status')->get();

        return view('operations.notifications', [
            'types' => NoticeCatalogue::TYPES, 'rules' => $rules, 'manage' => $request->user()->can('operations-manage'), 'counts' => $counts,
            'failed' => NotificationDelivery::query()->where('organisation_id', $org)->where('status', 'failed')->orderByDesc('id')->limit(20)->get(),
        ]);
    }

    public function save(Request $request): RedirectResponse
    {
        $data = $request->validate(['rules' => ['nullable', 'array'], 'rules.*' => ['array']]);
        $changed = [];

        foreach (array_keys(NoticeCatalogue::TYPES) as $type) {
            $in = (bool) ($data['rules'][$type]['in_app'] ?? false);
            $mail = (bool) ($data['rules'][$type]['mail'] ?? false);
            $rule = NotificationRule::query()->where('type', $type)->first();

            if ($in && $mail) {
                if ($rule !== null) {
                    $rule->delete();
                    $changed[$type] = 'default';
                }

                continue;
            }

            if ($rule === null || $rule->in_app !== $in || $rule->mail !== $mail) {
                NotificationRule::query()->updateOrCreate(['type' => $type], ['in_app' => $in, 'mail' => $mail]);
                $changed[$type] = ['in_app' => $in, 'mail' => $mail];
            }
        }

        if ($changed !== []) {
            $this->audit->record('notifications.rules_set', ['subject_type' => 'notification_rules', 'after' => $changed]);
        }

        return back()->with('status', $changed === [] ? 'Nothing changed.' : 'The notice rules are saved.');
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Enums\Permission;
use App\Models\Asset;
use App\Models\ChangeRequest;
use App\Models\CostCentre;
use App\Models\Custodian;
use App\Models\Incident;
use App\Models\Location;
use App\Models\Problem;
use App\Models\ReconciliationException;
use App\Models\RegisterDocument;
use App\Models\SlaContract;
use App\Models\SlaReview;
use App\Models\SupportCall;
use App\Models\User;
use App\Models\VerificationProject;
use App\Models\WorkOrder;
use App\Services\Access\AccessResolver;
use App\Services\Documents\DocumentSubjects;
use Illuminate\Contracts\Database\Query\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * One search box over the whole platform (spec section 41). The person types an asset number, barcode, serial number, RFID tag, a word from a description, a location,
 * cost centre or responsible person, a ticket number, an exception number or a verification project, and gets the answers grouped by kind.
 *
 * Permission-aware in two steps: a group is only searched when the person's role covers that area (the same permission that opens the area), and every row is then
 * checked against the area's own policy, so a department manager finds only their own assets and a requester finds only their own support calls. Every query is
 * limited, runs inside the organisation scope, and uses the columns the pages already index; there is no full-text engine to run or to keep in step.
 */
class GlobalSearch
{
    public const MIN = 2;

    public const MAX = 80;

    public const PER_GROUP = 8;

    public function __construct(private readonly AccessResolver $access) {}

    public static function clean(string $term): string
    {
        return trim(preg_replace('/\s+/u', ' ', mb_substr(trim($term), 0, self::MAX)) ?? '');
    }

    /**
     * @return list<array{key: string, label: string, items: list<array{title: string, meta: string, url: string, matched: string|null}>, more: string|null}>
     */
    public function run(User $user, string $term): array
    {
        $term = self::clean($term);

        if (mb_strlen($term) < self::MIN) {
            return [];
        }

        $like = '%'.addcslashes(mb_strtolower($term), '\\%_').'%';
        $groups = [];

        foreach ([
            ['assets', 'Assets', Permission::AssetsView, fn () => $this->assets($user, $term, $like)],
            ['support', 'Support calls', Permission::SupportAccess, fn () => $this->calls($user, $like)],
            ['exceptions', 'Reconciliation cases', Permission::ReconciliationView, fn () => $this->exceptions($user, $term, $like)],
            ['verification', 'Verification projects', Permission::VerificationView, fn () => $this->projects($user, $like)],
            ['incidents', 'Incidents', Permission::SupportView, fn () => $this->simple($user, Incident::class, ['reference', 'title'], $like, 'incidents.show', 'Incident')],
            ['problems', 'Problems', Permission::ProblemsView, fn () => $this->simple($user, Problem::class, ['reference', 'title'], $like, 'problems.show', 'Problem')],
            ['changes', 'Change requests', Permission::ChangesView, fn () => $this->simple($user, ChangeRequest::class, ['reference', 'title'], $like, 'changes.show', 'Change')],
            ['contracts', 'Contracts', Permission::ContractsView, fn () => $this->simple($user, SlaContract::class, ['reference', 'title', 'vendor'], $like, 'contracts.show', 'Contract')],
            ['reviews', 'SLA reviews', Permission::ReviewsView, fn () => $this->simple($user, SlaReview::class, ['reference'], $like, 'reviews.show', 'Review')],
            ['maintenance', 'Work orders', Permission::MaintenanceView, fn () => $this->simple($user, WorkOrder::class, ['reference', 'title'], $like, 'maintenance.show', 'Work order')],
            ['documents', 'Documents', Permission::DocumentsView, fn () => $this->documents($user, $like)],
        ] as [$key, $label, $permission, $find]) {
            if (! $this->access->can($user, $permission)) {
                continue;
            }

            $items = $find();

            if ($items !== []) {
                $groups[] = ['key' => $key, 'label' => $label, 'items' => $items, 'more' => $key === 'assets' ? route('assets.index', ['q' => $term]) : ($key === 'documents' ? route('documents.index', ['q' => $term]) : null)];
            }
        }

        return $groups;
    }

    /** The one asset this exact identifier names, if any (so a scanned or typed asset number opens the asset straight away). */
    public function exactAsset(User $user, string $term): ?Asset
    {
        $term = mb_strtolower(self::clean($term));

        if (mb_strlen($term) < self::MIN || ! $this->access->can($user, Permission::AssetsView)) {
            return null;
        }

        $hits = Asset::query()->visibleTo($user)->where(function (Builder $q) use ($term): void {
            foreach (['asset_number', 'barcode', 'rfid_tag', 'serial_number'] as $column) {
                $q->orWhereRaw('lower(assets.'.$column.') = ?', [$term]);
            }
        })->limit(2)->get();

        return $hits->count() === 1 ? $hits->first() : null;
    }

    /** @return list<array{title: string, meta: string, url: string, matched: string|null}> */
    private function assets(User $user, string $term, string $like): array
    {
        $lower = mb_strtolower($term);
        $query = Asset::query()->visibleTo($user)->notArchived()->with(['location:id,name,parent_id', 'costCentre:id,code,name', 'custodian:id,name']);

        $query->where(function (Builder $q) use ($like): void {
            foreach (['asset_number', 'barcode', 'rfid_tag', 'serial_number', 'description', 'manufacturer', 'model'] as $column) {
                $q->orWhereRaw('lower(assets.'.$column.") like ? escape '\\'", [$like]);
            }

            $q->orWhereIn('assets.location_id', Location::query()->where(fn (Builder $w) => $this->like($w, ['name', 'code'], $like))->select('locations.id'));
            $q->orWhereIn('assets.cost_centre_id', CostCentre::query()->where(fn (Builder $w) => $this->like($w, ['name', 'code'], $like))->select('cost_centres.id'));
            $q->orWhereIn('assets.custodian_id', Custodian::query()->where(fn (Builder $w) => $this->like($w, ['name'], $like))->select('custodians.id'));
        });

        // An exact identifier first, then by asset number.
        $query->orderByRaw('case when lower(assets.asset_number) = ? or lower(assets.barcode) = ? or lower(assets.serial_number) = ? or lower(assets.rfid_tag) = ? then 0 else 1 end', [$lower, $lower, $lower, $lower])->orderBy('assets.asset_number');

        return $query->limit(self::PER_GROUP)->get()->map(function (Asset $a) use ($lower): array {
            $matched = null;

            foreach (['asset_number' => 'Asset number', 'barcode' => 'Barcode', 'rfid_tag' => 'RFID tag', 'serial_number' => 'Serial number'] as $field => $label) {
                if ($a->{$field} !== null && str_contains(mb_strtolower((string) $a->{$field}), $lower)) {
                    $matched = $label.' '.$a->{$field};
                    break;
                }
            }

            $matched ??= match (true) {
                $a->location !== null && str_contains(mb_strtolower($a->location->path()), $lower) => 'Location '.$a->location->path(),
                $a->costCentre !== null && str_contains(mb_strtolower($a->costCentre->code.' '.$a->costCentre->name), $lower) => 'Cost centre '.$a->costCentre->code,
                $a->custodian !== null && str_contains(mb_strtolower($a->custodian->name), $lower) => 'Responsible: '.$a->custodian->name,
                default => null,
            };

            return ['title' => $a->asset_number.' '.$a->description, 'meta' => trim(($a->location?->path() ?? '').($a->custodian ? ', '.$a->custodian->name : ''), ', '), 'url' => route('assets.show', $a), 'matched' => $matched];
        })->all();
    }

    /** @return list<array{title: string, meta: string, url: string, matched: string|null}> */
    private function calls(User $user, string $like): array
    {
        $all = $this->access->can($user, Permission::SupportView);

        return SupportCall::query()->where(fn (Builder $w) => $this->like($w, ['reference', 'title'], $like))
            ->when(! $all, fn (Builder $q) => $q->where('requester_id', $user->getKey()))->orderByDesc('id')->limit(self::PER_GROUP)->get()
            ->filter(fn (SupportCall $c) => Gate::forUser($user)->allows('view', $c))
            ->map(fn (SupportCall $c) => ['title' => $c->reference.' '.$c->title, 'meta' => ucfirst(str_replace('_', ' ', (string) $c->status->value)), 'url' => route('support.show', $c), 'matched' => null])->values()->all();
    }

    /** @return list<array{title: string, meta: string, url: string, matched: string|null}> */
    private function exceptions(User $user, string $term, string $like): array
    {
        $number = preg_match('/^(?:ex-?)?0*(\d{1,12})$/i', $term, $m) === 1 ? (int) $m[1] : null;

        return ReconciliationException::query()->where(function (Builder $w) use ($like, $number): void {
            $w->whereRaw("lower(asset_number) like ? escape '\\'", [$like]);

            if ($number !== null) {
                $w->orWhere('number', $number);
            }
        })->orderByDesc('id')->limit(self::PER_GROUP)->get()->filter(fn (ReconciliationException $e) => Gate::forUser($user)->allows('view', $e))
            ->map(fn (ReconciliationException $e) => ['title' => $e->reference().' '.$e->asset_number, 'meta' => ucfirst((string) $e->status->value), 'url' => route('reconciliation.cases.show', $e), 'matched' => null])->values()->all();
    }

    /** @return list<array{title: string, meta: string, url: string, matched: string|null}> */
    private function projects(User $user, string $like): array
    {
        return VerificationProject::query()->where(fn (Builder $w) => $this->like($w, ['name'], $like))->orderByDesc('id')->limit(self::PER_GROUP * 2)->get()
            ->filter(fn (VerificationProject $p) => Gate::forUser($user)->allows('view', $p))->take(self::PER_GROUP)
            ->map(fn (VerificationProject $p) => ['title' => $p->name, 'meta' => ucfirst((string) $p->status->value), 'url' => route('verification.show', $p), 'matched' => null])->values()->all();
    }

    /**
     * @param  class-string<Model>  $model
     * @param  list<string>  $columns
     * @return list<array{title: string, meta: string, url: string, matched: string|null}>
     */
    private function simple(User $user, string $model, array $columns, string $like, string $route, string $kind): array
    {
        return $model::query()->where(fn (Builder $w) => $this->like($w, $columns, $like))->orderByDesc('id')->limit(self::PER_GROUP * 2)->get()
            ->filter(fn (Model $m) => Gate::forUser($user)->allows('view', $m))->take(self::PER_GROUP)
            ->map(fn (Model $m) => ['title' => $m->getAttribute('reference').' '.($m->getAttribute('title') ?? ''), 'meta' => $kind, 'url' => route($route, $m), 'matched' => null])->values()->all();
    }

    /** @return list<array{title: string, meta: string, url: string, matched: string|null}> */
    private function documents(User $user, string $like): array
    {
        $types = collect(DocumentSubjects::TYPES)->filter(fn (array $t) => $this->access->can($user, $t['permission']))->keys()->all();

        return RegisterDocument::query()->whereIn('subject_type', $types)->whereNull('superseded_at')->whereNull('removed_at')->where(fn (Builder $w) => $this->like($w, ['title', 'original_name'], $like))
            ->orderByDesc('id')->limit(self::PER_GROUP * 3)->get()->filter(fn (RegisterDocument $d) => Gate::forUser($user)->allows('view', $d))->take(self::PER_GROUP)
            ->map(fn (RegisterDocument $d) => ['title' => $d->title ?: $d->original_name, 'meta' => DocumentSubjects::label((string) $d->subject_type), 'url' => route('documents.show', $d), 'matched' => null])->values()->all();
    }

    /**
     * Case-insensitive contains on both engines, with the escape named (SQLite has none by default, PostgreSQL's is a backslash).
     *
     * @param  Builder<*>|BuilderContract  $query
     * @param  list<string>  $columns
     */
    private function like(mixed $query, array $columns, string $like): void
    {
        foreach ($columns as $column) {
            $query->orWhereRaw('lower('.$column.") like ? escape '\\'", [$like]);
        }
    }
}

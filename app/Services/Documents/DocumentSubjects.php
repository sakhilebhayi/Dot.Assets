<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Enums\Permission;
use App\Models\Asset;
use App\Models\ChangeRequest;
use App\Models\Incident;
use App\Models\Problem;
use App\Models\ReconciliationException;
use App\Models\SlaContract;
use App\Models\SlaReview;
use App\Models\User;
use App\Models\VerificationRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * What a document can be attached to (spec section 42), and how each thing is found, named, opened and checked. A document is exactly as visible as the thing it is
 * attached to: the person must hold the document permission AND be allowed to see the subject through the subject's own policy.
 */
final class DocumentSubjects
{
    /** @var array<string, array{label: string, model: class-string<Model>, how: string, permission: Permission, route: string}> */
    public const TYPES = [
        'asset' => ['label' => 'Asset', 'model' => Asset::class, 'how' => 'its asset number', 'permission' => Permission::AssetsView, 'route' => 'assets.show'],
        'verification_record' => ['label' => 'Verification record', 'model' => VerificationRecord::class, 'how' => 'its record number', 'permission' => Permission::VerificationView, 'route' => 'verification.show'],
        'reconciliation_exception' => ['label' => 'Reconciliation case', 'model' => ReconciliationException::class, 'how' => 'its case number, such as EX-000012', 'permission' => Permission::ReconciliationView, 'route' => 'reconciliation.cases.show'],
        'incident' => ['label' => 'Incident', 'model' => Incident::class, 'how' => 'its reference', 'permission' => Permission::SupportView, 'route' => 'incidents.show'],
        'problem' => ['label' => 'Problem', 'model' => Problem::class, 'how' => 'its reference', 'permission' => Permission::ProblemsView, 'route' => 'problems.show'],
        'change' => ['label' => 'Change request', 'model' => ChangeRequest::class, 'how' => 'its reference', 'permission' => Permission::ChangesView, 'route' => 'changes.show'],
        'sla_review' => ['label' => 'SLA meeting or review', 'model' => SlaReview::class, 'how' => 'its reference', 'permission' => Permission::ReviewsView, 'route' => 'reviews.show'],
        'contract' => ['label' => 'Contract', 'model' => SlaContract::class, 'how' => 'its reference', 'permission' => Permission::ContractsView, 'route' => 'contracts.show'],
    ];

    /** @return array<string, string> type => label */
    public static function options(): array
    {
        return array_map(fn (array $t) => $t['label'], self::TYPES);
    }

    public static function known(string $type): bool
    {
        return isset(self::TYPES[$type]);
    }

    public static function label(string $type): string
    {
        return self::TYPES[$type]['label'] ?? $type;
    }

    public static function permission(string $type): ?Permission
    {
        return self::TYPES[$type]['permission'] ?? null;
    }

    /** The type a model is filed under, or null when documents cannot be attached to it. */
    public static function typeOf(Model $subject): ?string
    {
        foreach (self::TYPES as $type => $t) {
            if ($subject instanceof $t['model']) {
                return $type;
            }
        }

        return null;
    }

    public static function find(string $type, int $id): ?Model
    {
        $class = self::TYPES[$type]['model'] ?? null;

        return $class === null ? null : $class::query()->find($id);
    }

    /** Looks a subject up by what a person types: the number or reference. Always inside the current organisation. */
    public static function lookup(string $type, string $reference): ?Model
    {
        $class = self::TYPES[$type]['model'] ?? null;
        $reference = trim($reference);

        if ($class === null || $reference === '') {
            return null;
        }

        return match ($type) {
            'asset' => Asset::query()->where('asset_number', $reference)->first(),
            'verification_record' => ctype_digit(ltrim(strtoupper($reference), 'VR-')) ? VerificationRecord::query()->find((int) ltrim(strtoupper($reference), 'VR-')) : null,
            'reconciliation_exception' => ctype_digit(ltrim(strtoupper($reference), 'EX-')) ? ReconciliationException::query()->where('number', (int) ltrim(strtoupper($reference), 'EX-'))->first() : null,
            default => $class::query()->where('reference', strtoupper($reference))->first(),
        };
    }

    public static function reference(string $type, Model $subject): string
    {
        return match ($type) {
            'asset' => (string) $subject->getAttribute('asset_number'),
            'verification_record' => 'VR-'.$subject->getKey(),
            'reconciliation_exception' => $subject instanceof ReconciliationException ? $subject->reference() : (string) $subject->getKey(),
            default => (string) $subject->getAttribute('reference'),
        };
    }

    public static function url(string $type, Model $subject): string
    {
        $route = self::TYPES[$type]['route'];

        if ($subject instanceof VerificationRecord) {
            return route($route, $subject->project_id);
        }

        return route($route, $subject->getKey());
    }

    /** May this person see the subject at all? The subject's own policy decides (a department manager sees only their own assets, and so on). */
    public static function canSee(User $user, string $type, Model $subject): bool
    {
        if (! self::known($type)) {
            return false;
        }

        $gate = Gate::forUser($user);

        if ($subject instanceof VerificationRecord) {
            $project = $subject->project()->first();

            return $project !== null && $gate->allows('view', $project);
        }

        return $gate->allows('view', $subject);
    }
}

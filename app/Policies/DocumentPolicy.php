<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Permission;
use App\Models\RegisterDocument;
use App\Models\User;
use App\Services\Access\AccessResolver;
use App\Services\Documents\DocumentSubjects;

/**
 * A library document (P10) is exactly as visible as the thing it is attached to. Documents of movements, disposals, support calls and releases (attached before the
 * library existed) are read through their own pages and are not the library's to open.
 */
class DocumentPolicy
{
    public function __construct(private readonly AccessResolver $access) {}

    public function viewAny(User $user): bool
    {
        return $this->access->can($user, Permission::DocumentsView);
    }

    public function view(User $user, RegisterDocument $document): bool
    {
        return $this->access->can($user, Permission::DocumentsView) && $this->canSeeSubject($user, $document);
    }

    public function upload(User $user): bool
    {
        return $this->access->can($user, Permission::DocumentsUpload);
    }

    public function remove(User $user, RegisterDocument $document): bool
    {
        return $this->access->can($user, Permission::DocumentsManage) && $this->canSeeSubject($user, $document);
    }

    private function canSeeSubject(User $user, RegisterDocument $document): bool
    {
        $type = (string) $document->subject_type;
        $subject = DocumentSubjects::known($type) ? DocumentSubjects::find($type, (int) $document->subject_id) : null;

        return $subject !== null && DocumentSubjects::canSee($user, $type, $subject);
    }
}

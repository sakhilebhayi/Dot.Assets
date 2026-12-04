<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\SavedReport;
use App\Models\User;

/** A saved report is its owner's, and others' only when the owner shared it with the organisation. Running it still needs the permission behind its data. */
class SavedReportPolicy
{
    public function view(User $user, SavedReport $saved): bool
    {
        return $saved->user_id === $user->id || $saved->shared;
    }

    public function manage(User $user, SavedReport $saved): bool
    {
        return $saved->user_id === $user->id;
    }
}

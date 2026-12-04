<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Timesheet;
use App\Models\User;
use App\Services\Access\AccessResolver;

class TimesheetPolicy
{
    public function __construct(private readonly AccessResolver $access) {}

    public function viewAny(User $user): bool
    {
        return $this->access->can($user, Permission::TimesheetsView);
    }

    public function view(User $user, Timesheet $sheet): bool
    {
        return $sheet->user_id === $user->getKey() || $this->access->can($user, Permission::TimesheetsView);
    }

    public function keep(User $user, Timesheet $sheet): bool
    {
        return $sheet->user_id === $user->getKey() && $this->access->can($user, Permission::TimesheetsSubmit);
    }

    public function approve(User $user): bool
    {
        return $this->access->can($user, Permission::TimesheetsApprove);
    }

    public function export(User $user): bool
    {
        return $this->access->can($user, Permission::TimesheetsExport);
    }
}

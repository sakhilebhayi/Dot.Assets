<?php

declare(strict_types=1);

namespace App\Services\Register;

use App\Models\RegisterSetting;
use App\Support\CurrentOrganisation;
use LogicException;

/** The organisation's P5 choices (condition scale, assessment and verification intervals, whether a disposal needs finance). One row, made the first time it is read. */
class Settings
{
    /** The settings without making a row: what the organisation has chosen, or the defaults. For pages that only read. */
    public function peek(): RegisterSetting
    {
        return RegisterSetting::query()->first() ?? new RegisterSetting(['deterioration_steps' => 2, 'default_assessment_months' => 12, 'stale_verification_months' => 12, 'disposal_needs_finance' => true]);
    }

    public function current(): RegisterSetting
    {
        $organisation = CurrentOrganisation::id();

        if ($organisation === null) {
            throw new LogicException('There are no register settings without an organisation.');
        }

        return RegisterSetting::query()->firstOrCreate([], [
            'deterioration_steps' => 2, 'default_assessment_months' => 12, 'stale_verification_months' => 12, 'disposal_needs_finance' => true,
        ]);
    }
}

<?php

namespace App\Services\Notifications;

use App\Models\NotificationPreference;
use App\Models\NotificationRule;
use App\Models\SupportCalendar;
use App\Models\User;
use App\Services\Notifications\Sms\Sms;
use Carbon\CarbonImmutable;

/**
 * Which channels a notice uses for one person, in this order of authority:
 *
 *  1. The organisation's rule for that kind of notice (an administrator may switch the app or e-mail off for everyone).
 *  2. The person's own choice for the category (e-mail on or off, the daily digest, quiet hours).
 *  3. The defaults: transactional goes to the app and to e-mail, a heads-up goes to the app and is e-mailed only when the person asked.
 *
 * A transactional notice always reaches the app, so a person who turned their e-mail off still finds what needs them. An address that cannot receive mail (an
 * anonymised account, or one never verified) is never mailed. A heads-up is held back from e-mail during the person's quiet hours and when they chose the digest;
 * the digest command then sends what they missed.
 */
class NoticePolicy
{
    public const IN_APP = 'database';

    public const MAIL = 'mail';

    public const SMS = 'sms';

    /** @return list<string> */
    public function channels(User $user, string $type, ?int $organisationId, ?CarbonImmutable $now = null): array
    {
        $category = NoticeCatalogue::category($type);
        $rule = $organisationId === null ? null : NotificationRule::query()->forOrganisation($organisationId)->where('type', $type)->first();
        $preference = NotificationPreference::query()->where('user_id', $user->getKey())->where('category', $category)->first();

        $app = $rule->in_app ?? true;
        $mail = $rule->mail ?? true;

        if ($category === NoticeCatalogue::ALERTS) {
            $app = $app && ($preference->in_app ?? true);
            $mail = $mail && ($preference->mail ?? false);

            if ($mail && ($preference?->digest === 'daily' || $this->inQuietHours($preference, $organisationId, $now ?? CarbonImmutable::now()))) {
                $mail = false;
            }
        } else {
            $app = true;
            $mail = $mail && ($preference->mail ?? true);
        }

        if ($mail && ! $this->canReceiveMail($user)) {
            $mail = false;
        }

        $sms = in_array($type, NoticeCatalogue::SMS_TYPES, true) && ($preference->sms ?? false) && app(Sms::class)->numberFor($user) !== null;

        return array_values(array_filter([$app ? self::IN_APP : null, $mail ? self::MAIL : null, $sms ? self::SMS : null]));
    }

    public function canReceiveMail(User $user): bool
    {
        return $user->email_verified_at !== null && filter_var($user->email, FILTER_VALIDATE_EMAIL) !== false && ! str_ends_with((string) $user->email, '.invalid');
    }

    public function inQuietHours(?NotificationPreference $preference, ?int $organisationId, CarbonImmutable $now): bool
    {
        if ($preference === null || blank($preference->quiet_from) || blank($preference->quiet_until)) {
            return false;
        }

        $zone = $organisationId === null ? null : SupportCalendar::query()->forOrganisation($organisationId)->value('timezone');
        $local = $now->setTimezone($zone ?: 'Africa/Johannesburg')->format('H:i');

        // A window that crosses midnight (22:00 to 06:00) is "after from, or before until".
        return $preference->quiet_from <= $preference->quiet_until
            ? ($local >= $preference->quiet_from && $local < $preference->quiet_until)
            : ($local >= $preference->quiet_from || $local < $preference->quiet_until);
    }
}

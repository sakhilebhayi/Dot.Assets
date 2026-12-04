<?php

namespace App\Services\Notifications;

use App\Models\NotificationPreference;
use App\Models\User;
use App\Notifications\DigestNotice;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Cache;

/**
 * The daily digest (spec section 32): for each person who chose it, the unread heads-ups of the last 24 hours in one e-mail. Once a day at most, whatever the number of
 * times the command runs, and never an empty digest.
 */
class Digest
{
    public function __construct(private readonly NoticePolicy $policy) {}

    /** Returns how many digests were sent. */
    public function send(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $sent = 0;

        $preferences = NotificationPreference::query()->where('category', NoticeCatalogue::ALERTS)->where('digest', 'daily')->where('mail', true)->get();

        foreach ($preferences as $preference) {
            $user = User::query()->find($preference->user_id);

            if ($user === null || ! $this->policy->canReceiveMail($user)) {
                continue;
            }

            $key = 'digest.sent.'.$user->getKey().'.'.$now->format('Y-m-d');

            if (! Cache::add($key, 1, $now->addDay())) {
                continue;
            }

            $items = DatabaseNotification::query()->where('notifiable_type', User::class)->where('notifiable_id', $user->getKey())->whereNull('read_at')
                ->where('created_at', '>=', $now->subDay())->orderBy('created_at')->limit(50)->get()
                ->filter(fn (DatabaseNotification $n) => NoticeCatalogue::category((string) ($n->data['type'] ?? '')) === NoticeCatalogue::ALERTS)
                ->map(fn (DatabaseNotification $n) => ['title' => (string) ($n->data['title'] ?? ''), 'message' => (string) ($n->data['message'] ?? ''), 'url' => (string) ($n->data['url'] ?? route('dashboard'))])
                ->values()->all();

            if ($items === []) {
                Cache::forget($key);

                continue;
            }

            $user->notify(new DigestNotice($items));
            $sent++;
        }

        return $sent;
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Models\NotificationPreference;
use App\Models\User;
use App\Notifications\AssetsNotification;
use App\Notifications\DigestNotice;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;

/**
 * The held e-mail of heads-ups (spec section 32). A heads-up whose e-mail NoticePolicy held back is kept as a stored row with `mail_pending = 1` (even when the person
 * switched the app copy off), and this class sends those rows:
 *
 *  - send(): once a day, one digest for each person who chose it.
 *  - releaseQuiet(): when a person's quiet hours have ended, what arrived during them, in one mail.
 *
 * Nothing is sent twice and nothing is lost: the rows are marked sent only after the mail has been handed to the queue, so a run that stops half way is repeated by the
 * next one, and a person with nothing waiting gets no mail.
 */
class Digest
{
    public function __construct(private readonly NoticePolicy $policy) {}

    /** Returns how many digests were sent. */
    public function send(?CarbonImmutable $now = null): int
    {
        $sent = 0;

        $preferences = NotificationPreference::query()->where('category', NoticeCatalogue::ALERTS)->where('digest', 'daily')->where('mail', true)->get();

        foreach ($preferences as $preference) {
            $user = User::query()->find($preference->user_id);

            if ($user === null || ! $this->policy->canReceiveMail($user)) {
                continue;
            }

            $sent += $this->deliver($user, $this->pending($user), held: false);
        }

        return $sent;
    }

    /**
     * Returns how many "held" mails were sent. Anyone with a held heads-up is looked at, not only people who have quiet hours today (round 4: a person who cleared their
     * quiet hours, or switched the digest off, left their held notices waiting for ever). A held notice goes out once nothing holds it any more: not in quiet hours and
     * not waiting for a daily digest. If the person has since switched heads-up e-mail off, the notices stay in the app and the hold is lifted without a mail.
     */
    public function releaseQuiet(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $sent = 0;

        $ids = AssetsNotification::whereData(DatabaseNotification::query()->where('notifiable_type', User::class), 'mail_pending', '1')->distinct()->pluck('notifiable_id');

        foreach ($ids as $id) {
            $user = User::query()->find($id);

            if ($user === null) {
                continue;
            }

            $preference = NotificationPreference::query()->where('user_id', $user->getKey())->where('category', NoticeCatalogue::ALERTS)->first();

            if (! ($preference->mail ?? false) || ! $this->policy->canReceiveMail($user)) {
                $this->unhold($this->pending($user));

                continue;
            }

            if ($preference->digest === 'daily') {
                continue;
            }

            // Quiet hours are read in the time zone of the company a notice came from, so each company's notices are released on their own clock.
            $due = $this->pending($user)->filter(fn (DatabaseNotification $n) => ! $this->policy->inQuietHours($preference, ($n->data['organisation_id'] ?? '') === '' ? null : (int) $n->data['organisation_id'], $now));

            $sent += $this->deliver($user, $due, held: true);
        }

        return $sent;
    }

    /** @param  Collection<int, DatabaseNotification>  $rows */
    private function unhold(Collection $rows): void
    {
        foreach ($rows as $row) {
            $row->data = ['mail_pending' => '0'] + $row->data;
            $row->save();
        }
    }

    /** @return Collection<int, DatabaseNotification> the user's heads-ups whose e-mail is still held, oldest first */
    private function pending(User $user): Collection
    {
        return AssetsNotification::whereData(DatabaseNotification::query()->where('notifiable_type', User::class)->where('notifiable_id', $user->getKey()), 'mail_pending', '1')
            ->orderBy('created_at')->limit(50)->get()
            ->filter(fn (DatabaseNotification $n) => NoticeCatalogue::category((string) ($n->data['type'] ?? '')) === NoticeCatalogue::ALERTS)->values();
    }

    /** @param  Collection<int, DatabaseNotification>  $rows */
    private function deliver(User $user, Collection $rows, bool $held): int
    {
        if ($rows->isEmpty()) {
            return 0;
        }

        $items = $rows->map(fn (DatabaseNotification $n) => [
            'title' => (string) ($n->data['title'] ?? ''), 'message' => (string) ($n->data['message'] ?? ''), 'url' => (string) ($n->data['url'] ?? route('dashboard')),
            'company' => AssetsNotification::companyName(($n->data['organisation_id'] ?? '') === '' ? null : (int) $n->data['organisation_id']),
        ])->all();

        $user->notify(new DigestNotice($items, $held));

        // Marked only after the mail has been handed over: if the line above throws, the rows stay pending and the next run sends them.
        $this->unhold($rows);

        return 1;
    }
}

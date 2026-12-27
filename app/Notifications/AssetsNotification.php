<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Team;
use App\Models\User;
use App\Services\Notifications\NoticeCatalogue;
use App\Services\Notifications\NoticePolicy;
use App\Support\CurrentOrganisation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

/**
 * The base of every Dot.Assets notice (P9): an in-app row and an e-mail built from the same payload, so the two can never disagree, on the channels
 * NoticePolicy picks for that person. Queued after the commit that caused it, with retries and a growing wait: the action that raised it never waits on a mail
 * server, and a notice for something that was rolled back is never sent. The row holds a title, one sentence and where to go; never the text of a comment.
 */
abstract class AssetsNotification extends Notification implements ShouldQueueAfterCommit
{
    use Queueable;

    public int $tries = 4;

    /** How long the unsubscribe link in a mail works. A year: long enough for an old mail, not for ever. Only heads-ups carry it; mail that a person needs (transactional) has no List-Unsubscribe by design, as it cannot be switched off. */
    public const UNSUBSCRIBE_DAYS = 365;

    /** The organisation the notice was raised for, kept with it because the worker has no signed-in person. */
    public ?int $organisationId;

    public function __construct()
    {
        $this->organisationId = CurrentOrganisation::id();
    }

    /** @return list<int> seconds to wait before each retry */
    public function backoff(): array
    {
        return [60, 300, 900];
    }

    abstract public function type(): string;

    /** @return array{type: string, title: string, message: string, url: string} */
    abstract public function payload(): array;

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        if (! $notifiable instanceof User) {
            return [NoticePolicy::MAIL];
        }

        $policy = app(NoticePolicy::class);
        $channels = $policy->channels($notifiable, $this->type(), $this->organisationId);

        // A wanted e-mail that is held back (digest or quiet hours) needs the stored row to be built from later, even when the app copy is off.
        if (! in_array(NoticePolicy::IN_APP, $channels, true) && $policy->deferral($notifiable, $this->type(), $this->organisationId) !== null) {
            $channels[] = NoticePolicy::IN_APP;
        }

        return $channels;
    }

    /** The SMS text: the title and where to look, nothing else (no names, values or links), at most 160 characters. */
    public function toSms(): string
    {
        return mb_substr('Dot.Assets: '.self::unescapeMarkdown($this->payload()['title']).'. Open Dot.Assets for details.', 0, 160);
    }

    /**
     * The in-app row: the payload plus the organisation it was raised for (as text, so it compares the same on SQLite and PostgreSQL), so the web page
     * and the API can show a person only the notices of the company they are working in (EA review F3).
     *
     * `mail_pending` marks a notice whose e-mail is held for the digest or the end of quiet hours; `hidden` marks one the person keeps out of the app.
     *
     * @return array<string, string>
     */
    public function toDatabase(object $notifiable): array
    {
        $row = $this->payload() + ['organisation_id' => (string) ($this->organisationId ?? '')];

        if ($notifiable instanceof User) {
            $policy = app(NoticePolicy::class);

            if ($policy->deferral($notifiable, $this->type(), $this->organisationId) !== null) {
                $row['mail_pending'] = '1';
            }

            if ($policy->hiddenInApp($notifiable, $this->type(), $this->organisationId)) {
                $row['hidden'] = '1';
            }
        }

        return $row;
    }

    /**
     * Narrow a person's notification query to one organisation, and to the rows meant for the app. A row with no organisation recorded belongs to no company, so it is never shown.
     *
     * @template T of \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Eloquent\Relations\Relation
     *
     * @param  T  $query
     * @return T
     */
    public static function inOrganisation($query, ?int $organisationId)
    {
        if ($organisationId === null) {
            return $query->whereRaw('1 = 0');
        }

        return self::whereData(self::whereData($query, 'organisation_id', (string) $organisationId), 'hidden', null);
    }

    /**
     * Filter the stored notice rows on one key of their JSON `data` (a text column). `null` means the key is absent. PostgreSQL has no `->>` on text, so it casts
     * to jsonb first; SQLite reads it with its JSON functions through Laravel's path syntax. The key is a fixed word of ours, never user input.
     *
     * @template T of \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Eloquent\Relations\Relation
     *
     * @param  T  $query
     * @return T
     */
    public static function whereData($query, string $key, ?string $value)
    {
        if (DB::getDriverName() === 'pgsql') {
            return $value === null ? $query->whereRaw("(data::jsonb ->> '{$key}') IS NULL") : $query->whereRaw("(data::jsonb ->> '{$key}') = ?", [$value]);
        }

        return $value === null ? $query->whereNull('data->'.$key) : $query->where('data->'.$key, $value);
    }

    /** @return array<string, string> */
    public function toArray(object $notifiable): array
    {
        return $this->payload();
    }

    public function toMail(object $notifiable): MailMessage
    {
        $data = $this->payload();

        // A person can sit in several companies, so the mail says which one it is about, in the subject and in the first line (round 4).
        $company = self::companyName($this->organisationId);

        // The mail layout turns Markdown into HTML. What is in a notice is text, so none of it may become a link, an image or a heading.
        $mail = (new MailMessage)
            ->subject($company === '' ? $data['title'] : $data['title'].' ('.$company.')')
            ->greeting('Hello,');

        if ($company !== '') {
            $mail->line('Company: '.self::plain($company));
        }

        $mail->line(self::plain($data['message']))->action('Open in Dot.Assets', $data['url']);

        if ($notifiable instanceof User && NoticeCatalogue::category($this->type()) !== NoticeCatalogue::ALERTS) {
            // Mail a person needs cannot be switched off by a link, but they can still choose which of it they get, so every mail says where.
            $mail->line('[Choose which e-mails you get]('.route('account.notifications').')');
        }

        if ($notifiable instanceof User && NoticeCatalogue::category($this->type()) === NoticeCatalogue::ALERTS) {
            $unsubscribe = self::unsubscribeUrl($notifiable, NoticeCatalogue::ALERTS);
            // A real link in the HTML part ([text](address)); the plain-text part shows "text: address" (textLinks). No full stop after the address: a mail program
            // that takes it into the link breaks the signature.
            $mail->line('You get this e-mail because you asked for heads-ups. [Stop them with one click]('.$unsubscribe.')');
            $mail->withSymfonyMessage(function ($message) use ($unsubscribe): void {
                $message->getHeaders()->addTextHeader('List-Unsubscribe', '<'.$unsubscribe.'>');
                $message->getHeaders()->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
            });
        }

        return $mail->salutation('Dot.Assets');
    }

    /** The name of the company a notice was raised for (a person can belong to several), or empty when it is not known. */
    public static function companyName(?int $organisationId): string
    {
        static $names = [];

        if ($organisationId === null) {
            return '';
        }

        return $names[$organisationId] ??= (string) Team::query()->whereKey($organisationId)->value('name');
    }

    /** A signed address that switches one category's e-mail off without a sign-in (the link in the mail and the List-Unsubscribe header). */
    public static function unsubscribeUrl(User $user, string $category): string
    {
        return URL::temporarySignedRoute('notifications.unsubscribe', now()->addDays(self::UNSUBSCRIBE_DAYS), ['user' => $user->getKey(), 'category' => $category]);
    }

    /** Text with every Markdown mark escaped, so the mail layout shows it exactly as written. */
    public static function plain(string $text): string
    {
        return (string) preg_replace('/([\\\\`*_{}\[\]()#+\-.!|~])/', '\\\\$1', $text);
    }

    /** Plain-text mail: a Markdown link `[words](address)` becomes `words: address` (or just the address when the words are the address). Escaped brackets are left alone. */
    public static function textLinks(string $text): string
    {
        return (string) preg_replace_callback('/(?<!\\\\)\[([^\]]+)\]\(([^)\s]+)\)/', fn (array $m): string => $m[1] === $m[2] ? $m[2] : $m[1].': '.$m[2], $text);
    }

    /** The reverse of plain(), for the plain-text part of the e-mail: the words as written, without the Markdown backslashes. */
    public static function unescapeMarkdown(string $text): string
    {
        return (string) preg_replace('/\\\\([\\\\`*_{}\[\]()#+\-.!|~])/', '\\1', $text);
    }
}

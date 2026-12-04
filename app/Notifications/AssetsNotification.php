<?php

namespace App\Notifications;

use App\Models\User;
use App\Services\Notifications\NoticeCatalogue;
use App\Services\Notifications\NoticePolicy;
use App\Support\CurrentOrganisation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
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
        return $notifiable instanceof User ? app(NoticePolicy::class)->channels($notifiable, $this->type(), $this->organisationId) : [NoticePolicy::MAIL];
    }

    /** The SMS text: the title and where to look, nothing else (no names, values or links), at most 160 characters. */
    public function toSms(): string
    {
        return mb_substr('Dot.Assets: '.self::unescapeMarkdown($this->payload()['title']).'. Open Dot.Assets for details.', 0, 160);
    }

    /** @return array<string, string> */
    public function toDatabase(object $notifiable): array
    {
        return $this->payload();
    }

    /** @return array<string, string> */
    public function toArray(object $notifiable): array
    {
        return $this->payload();
    }

    public function toMail(object $notifiable): MailMessage
    {
        $data = $this->payload();

        // The mail layout turns Markdown into HTML. What is in a notice is text, so none of it may become a link, an image or a heading.
        $mail = (new MailMessage)
            ->subject($data['title'])
            ->greeting('Hello,')
            ->line(self::plain($data['message']))
            ->action('Open in Dot.Assets', $data['url']);

        if ($notifiable instanceof User && NoticeCatalogue::category($this->type()) === NoticeCatalogue::ALERTS) {
            $unsubscribe = self::unsubscribeUrl($notifiable, NoticeCatalogue::ALERTS);
            $mail->line('You get this e-mail because you asked for heads-ups. Stop them with one click: '.$unsubscribe);
            $mail->withSymfonyMessage(function ($message) use ($unsubscribe): void {
                $message->getHeaders()->addTextHeader('List-Unsubscribe', '<'.$unsubscribe.'>');
                $message->getHeaders()->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
            });
        }

        return $mail->salutation('Dot.Assets');
    }

    /** A signed address that switches one category's e-mail off without a sign-in (the link in the mail and the List-Unsubscribe header). */
    public static function unsubscribeUrl(User $user, string $category): string
    {
        return URL::signedRoute('notifications.unsubscribe', ['user' => $user->getKey(), 'category' => $category]);
    }

    /** Text with every Markdown mark escaped, so the mail layout shows it exactly as written. */
    public static function plain(string $text): string
    {
        return (string) preg_replace('/([\\\\`*_{}\[\]()#+\-.!|~])/', '\\\\$1', $text);
    }

    /** The reverse of plain(), for the plain-text part of the e-mail: the words as written, without the Markdown backslashes. */
    public static function unescapeMarkdown(string $text): string
    {
        return (string) preg_replace('/\\\\([\\\\`*_{}\[\]()#+\-.!|~])/', '\\1', $text);
    }
}

<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\User;
use App\Services\Notifications\NoticePolicy;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * The daily digest: the heads-ups a person chose to receive once a day instead of one by one, in one e-mail. Mail only (the notices are already in the app).
 */
class DigestNotice extends AssetsNotification
{
    /** @param  list<array{title: string, message: string, url: string, company?: string}>  $items */
    public function __construct(public readonly array $items, public readonly bool $held = false)
    {
        parent::__construct();
    }

    public function type(): string
    {
        return 'digest.alerts';
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return [NoticePolicy::MAIL];
    }

    /** @return array{type: string, title: string, message: string, url: string} */
    public function payload(): array
    {
        $n = count($this->items);

        return ['type' => $this->type(), 'title' => ($this->held ? 'Held during your quiet hours: ' : 'Your Dot.Assets digest: ')."{$n} ".($n === 1 ? 'heads-up' : 'heads-ups'), 'message' => $this->held ? 'The heads-ups held back during your quiet hours.' : 'The heads-ups from the last day.', 'url' => route('dashboard')];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $data = $this->payload();
        // The items of one company are listed together under its name (a person can sit in several), and a digest about one company says so in its subject.
        $byCompany = collect($this->items)->groupBy(fn (array $item) => $item['company'] ?? '');
        $subject = $byCompany->count() === 1 && $byCompany->keys()->first() !== '' ? $data['title'].' ('.$byCompany->keys()->first().')' : $data['title'];
        $mail = (new MailMessage)->subject($subject)->greeting('Hello,')->line($this->held ? 'These heads-ups arrived during your quiet hours:' : 'These are the heads-ups waiting for your digest:');

        foreach ($byCompany as $company => $items) {
            if ($byCompany->count() > 1 || $company !== '') {
                $mail->line(self::plain((string) ($company === '' ? 'Other' : $company)).':');
            }

            foreach ($items as $item) {
                $mail->line('• '.self::plain($item['title'].': '.$item['message']).' ['.'Open]('.$item['url'].')');
            }
        }

        if ($notifiable instanceof User) {
            $unsubscribe = self::unsubscribeUrl($notifiable, 'alerts');
            $mail->line(($this->held ? 'You get this when your quiet hours end because you asked for heads-ups. ' : 'You get this once a day because you chose the digest. ').'[Stop it with one click]('.$unsubscribe.')');
            $mail->withSymfonyMessage(function ($message) use ($unsubscribe): void {
                $message->getHeaders()->addTextHeader('List-Unsubscribe', '<'.$unsubscribe.'>');
                $message->getHeaders()->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
            });
        }

        return $mail->action('Open Dot.Assets', $data['url'])->salutation('Dot.Assets');
    }
}

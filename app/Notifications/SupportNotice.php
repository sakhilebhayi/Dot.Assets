<?php

declare(strict_types=1);

namespace App\Notifications;

/**
 * A notice about a support call, problem, incident or change (P6), and the general-purpose notice of the other areas: a type from NoticeCatalogue, a title,
 * one sentence and where to go. Delivery (app, e-mail, digest) is the engine's job (AssetsNotification, NoticePolicy).
 */
class SupportNotice extends AssetsNotification
{
    public function __construct(public readonly string $type, public readonly string $title, public readonly string $message, public readonly string $url)
    {
        parent::__construct();
    }

    public function type(): string
    {
        return $this->type;
    }

    /** @return array{type: string, title: string, message: string, url: string} */
    public function payload(): array
    {
        return ['type' => $this->type, 'title' => $this->title, 'message' => $this->message, 'url' => $this->url];
    }
}

<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** A scheduled report, attached. Branded like every notice; sent only to the person who kept the schedule, and only while they may still export that report. */
class ReportDeliveryMail extends Mailable
{
    public function __construct(public string $reportName, public int $rows, public string $path, public string $filename, public string $mime) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your scheduled report: '.$this->reportName);
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.report-delivery');
    }

    /** @return list<Attachment> */
    public function attachments(): array
    {
        return [Attachment::fromPath($this->path)->as($this->filename)->withMime($this->mime)];
    }
}

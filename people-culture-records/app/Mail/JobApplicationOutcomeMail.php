<?php

namespace App\Mail;

use App\Mail\Concerns\UsesRecruitmentReplyTo;
use App\Models\JobApplication;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class JobApplicationOutcomeMail extends Mailable
{
    use Queueable, SerializesModels, UsesRecruitmentReplyTo;

    public function __construct(public JobApplication $application)
    {
        $this->application->loadMissing('jobOpening');
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Application outcome: '.$this->application->jobOpening?->title,
            replyTo: $this->recruitmentReplyTo($this->application->jobOpening),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.job-applications.outcome-not-progressed',
        );
    }
}

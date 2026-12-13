<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;

class WorkflowNotificationMail extends Mailable
{
    public function __construct(public readonly string $title, public readonly string $body) {}

    public function build(): self
    {
        return $this->subject($this->title)->html(e($this->body));
    }
}

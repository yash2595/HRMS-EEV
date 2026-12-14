<?php

namespace App\Jobs;

use App\Services\Employees\NotificationPublisher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class PublishWorkflowNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(
        public readonly int $recipientId,
        public readonly string $eventKey,
        public readonly string $category,
        public readonly string $referenceType,
        public readonly int $referenceId,
        public readonly string $title,
        public readonly string $body,
        public readonly ?string $occurrenceKey = null,
        public readonly ?string $requiredPermission = null,
    ) {}

    public function backoff(): array
    {
        return [30, 120, 300];
    }

    public function handle(NotificationPublisher $notifications): void
    {
        // publishOrFail, not publish: this job is the async boundary,
        // so a publish failure must throw to engage tries/backoff
        // (and failed_jobs after exhaustion) instead of being
        // swallowed by the synchronous-path guard in publish().
        $notifications->publishOrFail($this->recipientId, $this->eventKey, $this->category, $this->referenceType,
            $this->referenceId, $this->title, $this->body, $this->occurrenceKey, $this->requiredPermission);
    }
}

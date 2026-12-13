<?php

namespace App\Events;

use App\Models\EmployeeInvitation;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

class EmployeeInvitationIssued implements ShouldDispatchAfterCommit
{
    public function __construct(
        public readonly EmployeeInvitation $invitation,
        #[\SensitiveParameter] public readonly string $token,
    ) {}
}

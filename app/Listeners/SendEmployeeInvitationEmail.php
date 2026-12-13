<?php

namespace App\Listeners;

use App\Events\EmployeeInvitationIssued;
use App\Services\Employees\EmployeeInvitationDelivery;

class SendEmployeeInvitationEmail
{
    public function __construct(private readonly EmployeeInvitationDelivery $delivery) {}

    public function handle(EmployeeInvitationIssued $event): void
    {
        $this->delivery->send($event);
    }
}

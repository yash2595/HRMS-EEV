<?php

namespace App\Services\WorkTasks;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Reporting-chain / Director assignment decline attempt. Carries the
 * stable machine code the frontend keys off (TASK_DECLINE_NOT_ALLOWED)
 * alongside the human message.
 */
class WorkTaskDeclineNotAllowed extends HttpException
{
    public const ERROR_CODE = 'TASK_DECLINE_NOT_ALLOWED';

    public function __construct()
    {
        parent::__construct(403, 'This task was assigned by your reporting chain and cannot be declined. You can request a deadline extension or add a comment instead.');
    }
}

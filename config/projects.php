<?php

return [
    'task_statuses' => [
        'not_started',
        'in_progress',
        'pending_review',
        'completed',
        'on_hold',
        'delayed',
    ],

    'task_transitions' => [
        'not_started' => ['in_progress', 'on_hold'],
        'in_progress' => ['pending_review', 'on_hold'],
        'pending_review' => ['completed', 'in_progress', 'on_hold'],
        'on_hold' => ['in_progress'],
        'delayed' => ['in_progress', 'pending_review', 'on_hold'],
        'completed' => [],
    ],

    'task_priorities' => ['low', 'normal', 'high', 'urgent'],

    'project_statuses' => ['planning', 'active', 'on_hold', 'completed', 'cancelled', 'archived'],

    'max_member_allocation_percent' => (int) env('PROJECT_MAX_MEMBER_ALLOCATION_PERCENT', 100),

    'project_code_prefix' => env('PROJECT_CODE_PREFIX', 'PRJ'),

    'due_soon_days' => (int) env('PROJECT_TASK_DUE_SOON_DAYS', 3),
];

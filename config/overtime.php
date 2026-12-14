<?php

return [
    // Outside-shift work is overtime on both sides of the shift (Yash's
    // rule): after office hours and before office hours (e.g. a session
    // crossing midnight into 01:00, or 01:00-03:00 pre-shift work), routed
    // to the Team Lead at logout; approve counts, reject declines.
    'eligible_categories' => ['after_shift', 'before_shift'],
];

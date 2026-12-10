<?php

return [

    /*
     * How long a built workspace snapshot is kept. Readers replay the change
     * log on top of it, so a longer lifetime costs replay work on login, never
     * freshness; it only has to outlive the warm interval.
     */
    'snapshot_ttl' => (int) env('WORKSPACE_SNAPSHOT_TTL', 900),

    /*
     * `workspace:warm` pre-builds snapshots for owners and for users whose
     * token was used within this many hours.
     */
    'warm_hours' => (int) env('WORKSPACE_WARM_HOURS', 24),

];

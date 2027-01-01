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

    /*
     * How many months of sales the workspace snapshot carries. Sales grow
     * with the shop's history and dominate login payload size; older sales
     * stay in the database for server-side reports. 0 keeps every sale.
     */
    'sales_months' => (int) env('WORKSPACE_SALES_MONTHS', 3),

    /*
     * Minimum minutes between rebuilds of a stale warm snapshot, so a busy
     * change log cannot make every warm run rebuild every user's workspace.
     */
    'warm_rebuild_minutes' => (int) env('WORKSPACE_WARM_REBUILD_MINUTES', 180),

];

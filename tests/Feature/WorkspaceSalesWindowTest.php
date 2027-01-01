<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

/** The workspace only carries recent sales so login stays small. */
class WorkspaceSalesWindowTest extends ApiTestCase
{
    public function test_snapshot_drops_sales_older_than_the_window(): void
    {
        $this->actingAsUser('admin021');
        $this->openRegister();
        $recent = $this->sell('MEAT-001', 1)->assertCreated()->json('id');
        $old = $this->sell('MEAT-001', 1)->assertCreated()->json('id');
        DB::table('sales')->where('id', $old)->update(['date' => now()->subMonthsNoOverflow(4)]);

        $snapshot = $this->getJson('/api/v1/frontend/workspace')->assertOk()->json();
        $ids = array_column($snapshot['data']['choronai-sales-v1'], 'id');

        $this->assertContains($recent, $ids);
        $this->assertNotContains($old, $ids);
        $this->assertDatabaseHas('payments', ['sale_id' => $old]);
    }
}

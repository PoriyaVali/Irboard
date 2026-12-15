<?php

namespace Tests\Feature;

use App\Jobs\StatUserJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\InstallSchema;
use Tests\TestCase;

/** The per-user daily statistics a node's traffic report writes. */
class StatUserJobTest extends TestCase
{
    use InstallSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createInstallTables(['v2_stat_user']);
        // InstallSchema drops indexes; the upsert relies on the real unique key.
        Schema::table('v2_stat_user', function ($t) { $t->unique(['server_rate', 'user_id', 'record_at']); });
    }

    private function run_(array $data, $rate = 1.5): void
    {
        (new StatUserJob($data, ['id' => 7, 'rate' => $rate], 'vless'))->handle();
    }

    private function row(int $userId, $rate = 1.5)
    {
        return DB::table('v2_stat_user')->where('user_id', $userId)->where('server_rate', $rate)->first();
    }

    public function testReportsOfOneDayAddUpPerUserAndRate(): void
    {
        $this->run_([1 => [100, 200], 2 => [5, 6]]);
        $this->run_([1 => [10, 20], 3 => [7, 8]]);
        $this->run_([1 => [1, 2]], 2);

        $this->assertSame([110, 220], [(int)$this->row(1)->u, (int)$this->row(1)->d]);
        $this->assertSame([5, 6], [(int)$this->row(2)->u, (int)$this->row(2)->d]);
        $this->assertSame([7, 8], [(int)$this->row(3)->u, (int)$this->row(3)->d]);
        $this->assertSame([1, 2], [(int)$this->row(1, 2)->u, (int)$this->row(1, 2)->d]);
        $this->assertSame(4, DB::table('v2_stat_user')->count());

        $row = $this->row(1);
        $this->assertSame('d', $row->record_type);
        $this->assertSame(strtotime(date('Y-m-d')), (int)$row->record_at);
        $this->assertGreaterThan(0, (int)$row->created_at);
        $this->assertGreaterThan(0, (int)$row->updated_at);
    }

    public function testAReportIsWrittenInBatchesWithoutReadingRowsBack(): void
    {
        $data = [];
        for ($id = 1; $id <= 1200; $id++) $data[$id] = [$id, 2 * $id];
        $this->run_($data);

        $statements = [];
        DB::listen(function ($query) use (&$statements) { $statements[] = strtolower(strtok(ltrim($query->sql), ' ')); });
        $this->run_($data);

        // 1200 users: three INSERT ... ON CONFLICT statements, no SELECT.
        $this->assertSame(['insert', 'insert', 'insert'], $statements);
        $this->assertSame(1200, DB::table('v2_stat_user')->count());
        $this->assertSame([2 * 1200, 4 * 1200], [(int)$this->row(1200)->u, (int)$this->row(1200)->d]);
        $this->assertSame(2 * 1200 * 1201 / 2, (int)DB::table('v2_stat_user')->sum('u'));
    }

    public function testTheIncomingRowIsAddedAsEachDatabaseSpellsIt(): void
    {
        $this->assertSame(['u', 'd'], array_keys(StatUserJob::addToStored(['u', 'd'])));
        $this->assertSame('"u" + "excluded"."u"', (string)StatUserJob::addToStored(['u'])['u']->getValue());
        // The connection is not opened: only its grammar is read.
        config(['database.default' => 'mysql']);
        DB::purge('mysql');
        $this->assertSame('`u` + values(`u`)', (string)StatUserJob::addToStored(['u'])['u']->getValue());
    }
}

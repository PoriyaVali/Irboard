<?php

namespace App\Console\Commands;

use App\Node\Changes;
use App\Utils\SqlScript;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class V2boardUpdate extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'v2board:update';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Apply pending database updates (database/update.sql)';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        // Read .env and config/ afresh, and leave no cache of them behind.
        \Artisan::call('config:cache');
        \Artisan::call('config:clear');
        DB::connection()->getPdo();
        $file = \File::get(base_path() . '/database/update.sql');
        if (!$file) {
            abort(500, 'database/update.sql is missing.');
        }
        // Quote- and comment-aware: see App\Utils\SqlScript.
        $sql = SqlScript::statements($file);
        $this->info('Applying database updates, please wait...');
        $applied = 0;
        $skipped = 0;
        $problems = [];
        foreach ($sql as $item) {
            try {
                // catch \Throwable: on PHP 8 an invalid query raises ValueError,
                // which is an Error rather than an \Exception and would escape.
                DB::select(DB::raw($item));
                $applied++;
            } catch (\Throwable $e) {
                // Re-running this file is normal, so "already exists" is the
                // expected outcome for most statements and stays quiet.
                // Anything else is a real failure and has to be seen: a silent
                // catch here once let a broken statement report success while
                // the column it should have added was never created.
                if ($this->isAlreadyApplied($e)) {
                    $skipped++;
                    continue;
                }
                $problems[] = substr(preg_replace('/\s+/', ' ', $item), 0, 110)
                    . ' -- ' . $e->getMessage();
            }
        }
        \Artisan::call('horizon:terminate');
        // What the previous version prepared for the nodes is not repeated.
        Changes::renew([Changes::NODES, Changes::USERS]);
        if ($problems) {
            $this->error(count($problems) . ' statement(s) failed:');
            foreach ($problems as $p) {
                $this->error('  ' . $p);
            }
            $this->warn("Applied {$applied}, already present {$skipped}. Fix the above and run this again.");
            return 1;
        }
        $this->warnInterimMihomoNodes();
        $this->info("Database is up to date (applied {$applied}, already present {$skipped}). The queue workers were restarted; nothing else is needed.");
        return 0;
    }

    /**
     * Mihomo nodes kept in the October 26 interim table.
     *
     * For about a day (fc33624 to 990d5f4) the new Mihomo protocols lived in
     * one table, v2_server_mihomo. Each protocol has had a table of its own
     * since, and nothing reads that one any more: a node created then is in
     * neither the admin nor any subscription after an update. The update
     * lists them so they can be created again, and leaves the table as it is.
     */
    private function warnInterimMihomoNodes(): void
    {
        try {
            if (!Schema::hasTable('v2_server_mihomo')) {
                return;
            }
            $nodes = DB::table('v2_server_mihomo')->orderBy('id')->get();
        } catch (\Throwable $e) {
            return;
        }
        if ($nodes->isEmpty()) {
            return;
        }
        $this->warn(count($nodes) . ' node(s) from the interim v2_server_mihomo table are no longer shown in the admin or in subscriptions. Create them again under Nodes:');
        foreach ($nodes as $node) {
            $address = trim(($node->host ?? '') . ':' . ($node->port ?? ''), ':');
            $this->warn(sprintf('  #%d %s "%s"%s', $node->id, $node->protocol, $node->name, $address !== '' ? " ({$address})" : ''));
        }
        $this->warn('Their settings are still in v2_server_mihomo (outbound_settings); the table is left as it is.');
    }

    /** Whether the failure just means this statement had already been applied. */
    private function isAlreadyApplied(\Throwable $e): bool
    {
        $m = $e->getMessage();
        foreach (['Duplicate column', 'already exists', 'Duplicate key name', 'Duplicate entry'] as $known) {
            if (stripos($m, $known) !== false) return true;
        }
        return false;
    }
}

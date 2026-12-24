<?php

namespace App\Console\Commands;

use App\Services\Agent\Agent;
use App\Services\MusicFiles;
use Illuminate\Console\Command;

/**
 * Lets the agents work for a while: looks at the sources whose time has come,
 * fetches what they gave. The scheduler starts it every minute there is
 * something to do; only one runs at a time.
 */
class AgentRun extends Command
{
    protected $signature = 'agent:run {--seconds=240 : Stop taking on new work after this long}';

    protected $description = 'Fetch new songs and apps from the sources given to the agents';

    public function handle(): int
    {
        $this->stepDown();
        if (!Agent::ready()) return 0;
        // The system lets go of this lock with the process, however that ends.
        $lock = fopen(MusicFiles::ready(MusicFiles::incoming()) . '/agent.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            $this->line('already running');
            return 0;
        }
        $did = Agent::work(max(1, (int)$this->option('seconds')));
        $this->line("looked at {$did['looked']} sources, did {$did['done']} items");
        return 0;
    }

    /**
     * Cron runs as root on most panels. Files from strangers are not opened
     * with those rights, and what is written has to belong to the web server:
     * so this goes on as the owner of storage/.
     */
    private function stepDown(): void
    {
        if (!function_exists('posix_geteuid') || !function_exists('posix_setuid') || posix_geteuid() !== 0) return;
        $owner = @fileowner(storage_path());
        if (!$owner) return;
        $user = posix_getpwuid($owner);
        $group = $user['gid'] ?? @filegroup(storage_path());
        if ($user && function_exists('posix_initgroups')) @posix_initgroups($user['name'], $group);
        if (!posix_setgid($group) || !posix_setuid($owner)) $this->error('cannot go on as the owner of storage/');
    }
}

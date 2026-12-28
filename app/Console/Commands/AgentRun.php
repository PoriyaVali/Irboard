<?php

namespace App\Console\Commands;

use App\Services\Agent\Agent;
use App\Services\Agent\LocalModel;
use App\Services\MusicFiles;
use App\Services\StoreCatalog;
use App\Services\StoreFiles;
use Illuminate\Console\Command;

/**
 * Lets the agents work for a while: looks at the sources whose time has come,
 * fetches what they gave. The scheduler starts it every minute there is
 * something to do; only one runs at a time.
 */
class AgentRun extends Command
{
    protected $signature = 'agent:run {--model : Process the pending local model operation} {--seconds=240 : Stop taking on new work after this long}';

    protected $description = 'Fetch new songs and apps from the sources given to the agents';

    public function handle(): int
    {
        $this->stepDown();
        // What a command gets by itself is little for the largest apps, or has
        // no end; a file made to eat memory may end this run, not the server.
        @ini_set('memory_limit', '512M');
        if (!Agent::ready()) return 0;
        if ($this->option('model')) {
            LocalModel::work();
            return 0;
        }
        // The system lets go of this lock with the process, however that ends.
        // It is in storage/ itself, which this can always write to: whatever
        // else cannot be written is then noted where an admin sees it.
        $lock = @fopen(storage_path('agent.lock'), 'c') ?: @fopen(storage_path('agent.lock'), 'r');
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
        if (!function_exists('posix_geteuid') || !function_exists('posix_setuid') || posix_geteuid() !== 0 || app()->runningUnitTests()) return;
        $owner = @fileowner(storage_path());
        if (!$owner) return;
        $user = posix_getpwuid($owner);
        $group = $user['gid'] ?? @filegroup(storage_path());
        $this->handOver($owner, $group);
        if ($user && function_exists('posix_initgroups')) @posix_initgroups($user['name'], $group);
        if (!posix_setgid($group) || !posix_setuid($owner)) $this->error('cannot go on as the owner of storage/');
    }

    /**
     * The web server may run as root, too (install.sh sets webman up so), and a
     * folder it made for an admin's upload is root's then. update.sh gives the
     * whole panel to the web server's user; this does so in between for the
     * folders the agents write to, and for those of them that are above others.
     * lchown never follows a link, and is there where aaPanel's list of
     * switched-off functions has taken chown away.
     */
    private function handOver(int $owner, int $group): void
    {
        if (!function_exists('lchown') || !function_exists('lchgrp')) return;
        $ours = [storage_path() . '/', MusicFiles::root(), StoreFiles::root()];
        $store = dirname(StoreCatalog::file());
        $places = ["$store/.lock"];
        foreach ([
            MusicFiles::incoming(), MusicFiles::root() . '/' . MusicFiles::SONGS, MusicFiles::root() . '/' . MusicFiles::PICTURES,
            StoreFiles::root() . '/f', StoreFiles::root() . '/i', $store,
        ] as $folder) {
            if (!is_dir($folder)) @mkdir($folder, 0755, true);
            for (; array_filter($ours, fn ($top) => strpos($folder, $top) === 0); $folder = dirname($folder)) $places[] = $folder;
        }
        foreach (array_unique($places) as $place) {
            if (!is_link($place) && @fileowner($place) === 0 && @lchown($place, $owner)) @lchgrp($place, $group);
        }
    }
}

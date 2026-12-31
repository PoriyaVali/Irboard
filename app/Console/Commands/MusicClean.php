<?php

namespace App\Console\Commands;

use App\Models\MusicSection;
use App\Models\MusicTrack;
use App\Services\MusicFiles;
use App\Services\MusicLibrary;
use App\Services\MusicUploads;
use App\Services\MusicUsage;
use Illuminate\Console\Command;

/**
 * Clears what the music page left behind: uploads nobody went on with, files
 * that belong to no song or section any more, and day counts nobody asks for.
 */
class MusicClean extends Command
{
    protected $signature = 'music:clean';

    protected $description = 'Remove unfinished music uploads, files no song uses and old counts';

    /** A file is written before the song that names it, so a young one is left alone. */
    private const YOUNG = 86400;

    public function handle(): int
    {
        if (!MusicLibrary::ready()) return 0;
        $uploads = MusicUploads::clean();
        MusicUsage::clean();

        $used = [];
        foreach (MusicTrack::get(['hash', 'format', 'cover']) as $track) {
            $used[MusicFiles::songName($track->hash, $track->format)] = true;
            if ($track->cover) $used[$track->cover] = true;
        }
        foreach (MusicSection::whereNotNull('image')->pluck('image') as $image) $used[$image] = true;
        $files = 0;
        foreach ([MusicFiles::SONGS, MusicFiles::PICTURES] as $kind) {
            foreach (glob(MusicFiles::root() . "/$kind/*") ?: [] as $path) {
                $name = $kind . '/' . preg_replace('/(?:-s)?(\.jpg)(?:\.part)?$|\.part$/', '$1', basename($path));
                // Only names this panel gives: whatever else is there is not ours.
                if (!preg_match('#^[tc]/[0-9a-f]{40,64}\.(?:mp3|m4a|jpg)$#', $name)) continue;
                if (isset($used[$name]) && !str_ends_with($path, '.part')) continue;
                if (@filemtime($path) > time() - self::YOUNG) continue;
                if (@unlink($path)) $files++;
            }
        }
        $this->info("music: $uploads unfinished upload(s) and $files unused file(s) removed");
        return 0;
    }
}

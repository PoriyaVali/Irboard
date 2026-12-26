<?php

namespace App\Http\Controllers\V1\Guest;

use App\Http\Controllers\Controller;
use App\Services\MusicFiles;
use Illuminate\Http\Request;

/**
 * Serves external online-streaming tracks (added without uploading audio to our
 * server) at the exact `/music/t/<hash>.<format>` address existing DrMobile
 * Android/Windows clients expect.
 *
 * When a track is stored locally on disk, nginx serves it directly and PHP is
 * never invoked. When no static file is on disk, nginx falls through to Laravel
 * and this controller responds with a lightweight 302 redirect to the external
 * stream URL (zero audio storage and zero streaming bandwidth on our server).
 */
class MusicStreamController extends Controller
{
    public function redirect(Request $request, string $hash, string $format)
    {
        $local = MusicFiles::root() . '/' . MusicFiles::songName($hash, $format);
        if (is_file($local)) {
            return response()->file($local, [
                'Content-Type' => $format === 'm4a' ? 'audio/mp4' : 'audio/mpeg',
                'Accept-Ranges' => 'bytes',
                'Cache-Control' => 'public, max-age=31536000, immutable',
            ]);
        }

        $url = MusicFiles::streamUrl($hash);
        if ($url === null || !preg_match('#^https?://[^\s"\'<>]+$#i', $url)) {
            abort(404);
        }

        return response('', 302, [
            'Location' => $url,
            'Cache-Control' => 'public, max-age=300',
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}

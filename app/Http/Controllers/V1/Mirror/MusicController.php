<?php

namespace App\Http\Controllers\V1\Mirror;

use App\Http\Controllers\Controller;
use App\Services\MusicLibrary;
use Illuminate\Http\Request;

/**
 * What the relay in Iran keeps a copy of, so that people there hear songs
 * from a server in the country and the tunnel carries each song once.
 *
 * A name is the hash of the file (MusicFiles), so the relay can check its
 * copy, and never has to ask whether a file it has is still the same.
 */
class MusicController extends Controller
{
    public function files(Request $request)
    {
        if (!MusicLibrary::ready()) return response()->json(['data' => ['rev' => '', 'files' => (object)[]]]);
        $settings = MusicLibrary::settings();
        // Switched off for a while is no reason to fetch everything again later.
        if ($settings['rev'] === (string)$request->input('rev')) return response()->json(['data' => ['rev' => $settings['rev']]]);
        return response()->json(['data' => ['rev' => $settings['rev'], 'files' => (object)MusicLibrary::files()]], 200, [], JSON_UNESCAPED_SLASHES);
    }
}

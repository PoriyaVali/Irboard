<?php

namespace App\Http\Controllers\V1\Mirror;

use App\Http\Controllers\Controller;
use App\Services\Agent\Agent;
use App\Services\StoreFiles;
use Illuminate\Http\Request;

/**
 * The installers of store apps the relay in Iran keeps a copy of, like the
 * songs (MusicController). Once the relay has seen for itself that it hands
 * them out, it says at which address, and the store's links lead there.
 */
class AppStoreController extends Controller
{
    public function files(Request $request)
    {
        if (!Agent::ready()) return response()->json(['data' => ['rev' => '', 'files' => (object)[]]]);
        StoreFiles::heard($request->header('x-mirror-address'));
        $files = StoreFiles::used();
        ksort($files);
        $rev = sha1((string)json_encode($files));
        if ($rev === (string)$request->input('rev')) return response()->json(['data' => ['rev' => $rev]]);
        return response()->json(['data' => ['rev' => $rev, 'files' => (object)$files]], 200, [], JSON_UNESCAPED_SLASHES);
    }
}

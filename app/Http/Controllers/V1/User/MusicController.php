<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Models\MusicTrack;
use App\Services\MusicLibrary;
use App\Services\MusicUsage;
use Illuminate\Http\Request;

/**
 * The music page of the app, for the signed-in account. Every request here
 * can be repeated without harm: the app may ask the panel's other address
 * when an answer gets lost. See docs/music.md.
 */
class MusicController extends Controller
{
    /** The music page's settings, or an answer that says there is no such page. */
    private function settings(): ?array
    {
        if (!MusicLibrary::ready()) return null;
        $settings = MusicLibrary::settings();
        return $settings['enabled'] ? $settings : null;
    }

    private function open(): array
    {
        $settings = $this->settings();
        if (!$settings) abort(404, 'موزیک در دسترس نیست');
        return $settings;
    }

    /** The list, or only what differs for this account when the app has revision [rev]. */
    public function fetch(Request $request)
    {
        $settings = $this->settings();
        if (!$settings) return response(['data' => ['enabled' => false]]);
        $userId = (int)$request->user['id'];
        $answer = [
            'enabled' => true,
            'rev' => $settings['rev'],
            'hosts' => $settings['hosts'],
            'quota' => MusicUsage::quota($userId, $settings),
            'liked' => MusicUsage::liked($userId),
            'top' => MusicLibrary::top($settings['rev']),
        ];
        if ((string)$request->input('rev', '') !== $settings['rev']) $answer += MusicLibrary::catalogue($settings['rev']);
        return response()->json(['data' => $answer], 200, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function lyrics(Request $request)
    {
        $this->open();
        return response(['data' => MusicLibrary::lyrics((int)$request->input('id'))]);
    }

    /** Asks for one of today's downloads; the app fetches the file only when it is granted. */
    public function download(Request $request)
    {
        $settings = $this->open();
        $track = MusicTrack::where('show', 1)->find((int)$request->input('id'));
        if (!$track) abort(404, 'این آهنگ دیگر در دسترس نیست');
        return response(['data' => MusicUsage::download((int)$request->user['id'], $track, $settings)]);
    }

    public function played(Request $request)
    {
        $this->open();
        return response(['data' => MusicUsage::played((int)$request->user['id'], (array)$request->input('ids', []))]);
    }

    public function like(Request $request)
    {
        $this->open();
        MusicUsage::like((int)$request->user['id'], (int)$request->input('id'), $request->boolean('on'));
        return response(['data' => true]);
    }
}

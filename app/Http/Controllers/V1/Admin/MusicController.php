<?php

namespace App\Http\Controllers\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\MusicLibrary;
use App\Services\MusicUploads;
use App\Services\MusicUsage;
use Illuminate\Http\Request;

/** The music page for admins: sections, songs, uploads, settings, statistics. See MusicLibrary. */
class MusicController extends Controller
{
    private function ready(): void
    {
        if (!MusicLibrary::ready()) abort(503, 'جدول‌های موزیک هنوز ساخته نشده‌اند؛ دستور به‌روزرسانی پنل را اجرا کنید');
    }

    private function json($data)
    {
        return response()->json(['data' => $data], 200, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function fetch()
    {
        $this->ready();
        return $this->json(MusicLibrary::forAdmin());
    }

    public function settings(Request $request)
    {
        $this->ready();
        MusicLibrary::saveSettings($request->only(['enabled', 'daily_limit', 'active_only', 'hosts']));
        return $this->json(true);
    }

    public function sectionSave(Request $request)
    {
        $this->ready();
        return $this->json((int)MusicLibrary::saveSection($request->only(['id', 'name', 'icon', 'show', 'image', 'remove_image']))->id);
    }

    public function sectionDrop(Request $request)
    {
        $this->ready();
        MusicLibrary::dropSection((int)$request->input('id'));
        return $this->json(true);
    }

    public function sectionSort(Request $request)
    {
        $this->ready();
        MusicLibrary::sortSections((array)$request->input('ids', []));
        return $this->json(true);
    }

    public function sectionTracks(Request $request)
    {
        $this->ready();
        $was = $request->input('was');
        return $this->json(MusicLibrary::setSectionTracks((int)$request->input('id'), (array)$request->input('ids', []), is_array($was) ? $was : null));
    }

    public function trackSave(Request $request)
    {
        $this->ready();
        return $this->json(MusicLibrary::trackForAdmin(MusicLibrary::saveTrack(
            $request->only(['id', 'title', 'artist', 'album', 'lyrics', 'show', 'sections', 'cover', 'remove_cover', 'stream_url'])
        )));
    }

    /** Adds an online-streaming song from an external URL without storing the audio file on our server. */
    public function trackStream(Request $request)
    {
        $this->ready();
        $track = MusicLibrary::addStream($request->only([
            'url', 'title', 'artist', 'album', 'lyrics', 'show', 'sections', 'cover', 'cover_url', 'duration', 'bitrate', 'format', 'probe',
        ]));
        return $this->json(MusicLibrary::trackForAdmin($track));
    }

    /** Probes an external MP3/M4A URL or song page and returns detected metadata without storing the audio. */
    public function trackProbe(Request $request)
    {
        $this->ready();
        return $this->json(MusicLibrary::probeStream((string)$request->input('url', '')));
    }

    /** One change to several songs: shown or hidden, put in a section or taken out of it. */
    public function trackChange(Request $request)
    {
        $this->ready();
        return $this->json(MusicLibrary::changeTracks((array)$request->input('ids', []), $request->only(['show', 'add_section', 'remove_section'])));
    }

    public function trackDrop(Request $request)
    {
        $this->ready();
        return $this->json(MusicLibrary::dropTracks((array)$request->input('ids', [])));
    }

    public function uploadBegin(Request $request)
    {
        $this->ready();
        return $this->json(MusicUploads::begin(strtolower((string)$request->input('hash')), (int)$request->input('size'), (string)$request->input('name')));
    }

    public function uploadPiece(Request $request)
    {
        $this->ready();
        return $this->json(['offset' => MusicUploads::piece((string)$request->input('id'), (int)$request->input('offset'), $request->input('data'))]);
    }

    public function uploadFinish(Request $request)
    {
        $this->ready();
        $track = MusicUploads::finish((string)$request->input('id'), (array)$request->input('sections', []), $request->boolean('show', true));
        return $this->json(MusicLibrary::trackForAdmin($track));
    }

    public function uploadCancel(Request $request)
    {
        $this->ready();
        MusicUploads::cancel((string)$request->input('id'));
        return $this->json(true);
    }

    public function stats(Request $request)
    {
        $this->ready();
        return $this->json(MusicUsage::stats((int)$request->input('days', 30)));
    }
}

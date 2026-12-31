<?php

namespace App\Services;

use App\Models\MusicTrack;

/**
 * Songs on their way in from an admin's phone or browser, in small pieces.
 *
 * A song is a few megabytes and an admin's connection to a server abroad can
 * break at any of them. Each piece is a request of its own that says where in
 * the file it belongs; the answer says how much has arrived. A piece sent
 * twice changes nothing, one lost on the way is sent again, and an upload
 * given up yesterday goes on today, because it is known by the hash of the
 * file and not by the attempt.
 *
 * Pieces are base64 in a JSON body, like receipts (see CardReceiptStore):
 * every hop between the app and the panel carries JSON.
 */
final class MusicUploads
{
    /** The largest song file. An hour at 128 kbit/s is 58 MB. */
    public const MAX_BYTES = 100 * 1024 * 1024;

    /** What a piece should hold; one may be up to twice that. */
    public const PIECE_BYTES = 512 * 1024;

    /** An upload nobody went on with. */
    private const FORGOTTEN = 3 * 86400;

    /**
     * Starts an upload, or finds the one this file already has.
     *
     * @return array{id: string, offset: int}|array{track: array} the song itself when the panel has it
     */
    public static function begin(string $hash, int $size, string $name): array
    {
        if (!preg_match('/^[0-9a-f]{64}$/', $hash)) abort(422, 'مشخصات فایل درست نیست');
        if ($size < 1024) abort(422, 'این فایل خالی است');
        if ($size > self::MAX_BYTES) abort(422, 'حجم هر آهنگ حداکثر ' . intdiv(self::MAX_BYTES, 1048576) . ' مگابایت است');
        $track = MusicTrack::where('hash', $hash)->first();
        if ($track) return ['track' => MusicLibrary::trackForAdmin($track)];
        $dir = MusicFiles::ready(MusicFiles::incoming());
        $part = "$dir/$hash.part";
        clearstatcache(true, $part);
        $offset = is_file($part) ? (int)filesize($part) : 0;
        if ($offset > $size) {
            @unlink($part);
            $offset = 0;
        }
        $room = MusicFiles::room();
        if ($room !== null && $room < $size - $offset) abort(507, 'فضای خالی سرور برای این آهنگ کافی نیست');
        if (!is_file($part) && file_put_contents($part, '') === false) abort(500, 'ذخیرهٔ آهنگ ممکن نشد');
        file_put_contents("$dir/$hash.json", json_encode(['size' => $size, 'name' => mb_substr($name, 0, 255)], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
        return ['id' => $hash, 'offset' => $offset];
    }

    /** Adds a piece that belongs at [offset]; returns how much of the file is here. */
    public static function piece(string $id, int $offset, $data): int
    {
        [$part, $about] = self::find($id);
        if (!is_string($data) || $data === '' || strlen($data) > self::PIECE_BYTES * 2 * 4 / 3 + 1024) abort(422, 'این تکهٔ آهنگ خوانا نیست');
        $bytes = base64_decode($data, true);
        if ($bytes === false || $bytes === '') abort(422, 'این تکهٔ آهنگ خوانا نیست');
        $file = fopen($part, 'c+b');
        if (!$file || !flock($file, LOCK_EX)) abort(500, 'ذخیرهٔ آهنگ ممکن نشد');
        try {
            $here = (int)fstat($file)['size'];
            // Not where the file ends: a piece that came twice, or one after a
            // piece that never came. The sender goes on from what is here.
            if ($offset !== $here) return $here;
            if ($here + strlen($bytes) > $about['size']) abort(422, 'این فایل از آنچه اعلام شده بزرگ‌تر است');
            fseek($file, $here);
            if (fwrite($file, $bytes) !== strlen($bytes) || !fflush($file)) {
                ftruncate($file, $here);
                abort(507, 'فضای خالی سرور برای این آهنگ کافی نیست');
            }
            return $here + strlen($bytes);
        } finally {
            flock($file, LOCK_UN);
            fclose($file);
        }
    }

    /** The upload is whole: makes the song out of it. */
    public static function finish(string $id, array $sectionIds, bool $show): MusicTrack
    {
        // The answer to the first "finish" can be lost on the way.
        $track = MusicTrack::where('hash', $id)->first();
        if ($track) {
            self::cancel($id);
            return $track;
        }
        [$part, $about] = self::find($id);
        clearstatcache(true, $part);
        if ((int)filesize($part) !== $about['size']) abort(409, 'بارگذاری این آهنگ کامل نشده است');
        if (hash_file('sha256', $part) !== $id) {
            self::cancel($id);
            abort(422, 'این فایل در راه خراب شد؛ دوباره بفرستید');
        }
        try {
            $track = MusicLibrary::addTrack($part, $id, $about['name'], $sectionIds, $show);
        } finally {
            // Also when it is not a song: sent again it would be refused again.
            self::cancel($id);
        }
        return $track;
    }

    public static function cancel(string $id): void
    {
        if (!preg_match('/^[0-9a-f]{64}$/', $id)) return;
        foreach (['part', 'json'] as $kind) @unlink(MusicFiles::incoming() . "/$id.$kind");
    }

    /** Drops uploads nobody went on with; returns how many. */
    public static function clean(): int
    {
        $count = 0;
        foreach (glob(MusicFiles::incoming() . '/*.part') ?: [] as $part) {
            // The agents keep halves of theirs here, too, and see to them themselves.
            if (@filemtime($part) > time() - self::FORGOTTEN || strncmp(basename($part), 'agent-', 6) === 0) continue;
            self::cancel(basename($part, '.part'));
            $count++;
        }
        return $count;
    }

    /** @return array{0: string, 1: array{size: int, name: string}} */
    private static function find(string $id): array
    {
        $known = preg_match('/^[0-9a-f]{64}$/', $id) ? MusicFiles::incoming() . "/$id" : null;
        $about = $known ? json_decode((string)@file_get_contents("$known.json"), true) : null;
        if (!is_array($about) || !isset($about['size'], $about['name']) || !is_file("$known.part")) abort(410, 'این بارگذاری دیگر نیست؛ دوباره شروع کنید');
        return ["$known.part", $about];
    }
}

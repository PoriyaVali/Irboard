<?php

namespace App\Services\Agent;

use App\Services\MusicFiles;
use Throwable;
use ZipArchive;

/**
 * What an Android app (APK) or a Windows program (EXE, MSI) says about itself:
 * its name, version, picture and who signed it.
 *
 * Read from the file and not from the page it came from: the package name and
 * the certificate decide whether a new file is the next version of an app the
 * store has, or something else under its name.
 */
final class AppPackage
{
    /** Resource numbers of the attributes of an Android manifest. */
    private const LABEL = 0x01010001;
    private const ICON = 0x01010002;
    private const MIN_SDK = 0x0101020C;
    private const VERSION_CODE = 0x0101021B;
    private const VERSION_NAME = 0x0101021C;

    /** Parts of an APK that are read into memory. */
    private const MAX_MANIFEST = 4 * 1024 * 1024;
    private const MAX_RESOURCES = 40 * 1024 * 1024;

    /**
     * What the file at [path] is, or null when it is no app at all.
     *
     * `signer` is the SHA-256 of the certificate for an APK, and for a program
     * the name in its signature, which nobody here checks: only Windows can.
     * `runs` names the processors it is for, in Android's words; empty when
     * any will do.
     *
     * @return array{type: string, id: ?string, name: ?string, version: ?string, build: int, signer: ?string, icon: ?string, needs: int, runs: string[]}|null
     */
    public static function read(string $path): ?array
    {
        $file = @fopen($path, 'rb');
        if (!$file) return null;
        $start = (string)fread($file, 8);
        fclose($file);
        try {
            if (strncmp($start, "PK\x03\x04", 4) === 0) return self::apk($path);
            if (strncmp($start, 'MZ', 2) === 0) return self::program($path);
        } catch (Throwable $e) {
            return null; // cut off or made to confuse: no app either way
        }
        // Windows Installer: a compound file, whose tables are not read here.
        if ($start === "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") {
            return ['type' => 'msi', 'id' => null, 'name' => null, 'version' => null, 'build' => 0, 'signer' => null, 'icon' => null, 'needs' => 0, 'runs' => []];
        }
        return null;
    }

    // ── Android ────────────────────────────────────────────────────────────

    private static function apk(string $path): ?array
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) return null;
        try {
            $manifest = self::entry($zip, 'AndroidManifest.xml', self::MAX_MANIFEST);
            // Bundles of several APKs (XAPK, APKS) have none here: Android does not install them.
            if ($manifest === null) return null;
            $tags = self::manifest($manifest);
            $about = $tags['manifest'] ?? null;
            $app = $tags['application'] ?? [];
            if ($about === null || !isset($about['package']) || !preg_match('/^[A-Za-z][\w]*(?:\.[A-Za-z][\w]*)+$/', (string)$about['package'][1])) return null;
            // One part of an app that is delivered in parts.
            if (isset($about['split']) || isset($about['configForSplit'])) return null;
            $resources = self::entry($zip, 'resources.arsc', self::MAX_RESOURCES);
            $table = $resources === null ? [] : self::resources($resources, array_filter(array_map(
                fn ($value) => $value !== null && $value[0] === 1 ? $value[1] : null,
                [$app[self::LABEL] ?? null, $app[self::ICON] ?? null, $about[self::VERSION_NAME] ?? null]
            )));
            $text = function (?array $value) use ($table): ?string {
                if ($value === null) return null;
                if ($value[0] === 1) $value = [3, $table[$value[1]][0]['text'] ?? null];
                $line = $value[0] === 3 && is_string($value[1]) ? WebPage::line($value[1]) : '';
                return $line === '' ? null : mb_substr($line, 0, 80);
            };
            return [
                'type' => 'apk',
                'id' => (string)$about['package'][1],
                'name' => $text($app[self::LABEL] ?? null),
                'version' => $text($about[self::VERSION_NAME] ?? null),
                'build' => (int)($about[self::VERSION_CODE][1] ?? 0),
                'signer' => self::certificate($path, $zip),
                'icon' => self::icon($zip, $table[$app[self::ICON][1] ?? 0] ?? []),
                'needs' => (int)($tags['uses-sdk'][self::MIN_SDK][1] ?? 0),
                'runs' => self::processors($zip),
            ];
        } finally {
            $zip->close();
        }
    }

    /** The processors an APK has machine code for. */
    private static function processors(ZipArchive $zip): array
    {
        $found = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            if (preg_match('#^lib/([a-z0-9_-]+)/[^/]+\.so$#', (string)$zip->getNameIndex($i), $m)) $found[$m[1]] = true;
        }
        return array_keys($found);
    }

    private static function entry(ZipArchive $zip, string $name, int $max): ?string
    {
        $about = $zip->statName($name);
        if (!$about || $about['size'] > $max) return null;
        $bytes = $zip->getFromName($name);
        return $bytes === false ? null : $bytes;
    }

    /**
     * The first tag of each kind in a compiled manifest, with its attributes
     * by resource number or name: [type, value], type 3 text, 1 a resource.
     */
    private static function manifest(string $bytes): array
    {
        $found = [];
        $strings = [];
        $numbers = [];
        for ($at = 8, $end = strlen($bytes); $at + 8 <= $end; $at += $size) {
            ['type' => $type, 'head' => $head, 'size' => $size] = unpack('vtype/vhead/Vsize', $bytes, $at);
            if ($size < 8 || $at + $size > $end) break;
            if ($type === 0x0001) {
                $strings = self::strings(substr($bytes, $at, $size));
            } elseif ($type === 0x0180) {
                $numbers = array_values(unpack('V*', substr($bytes, $at + $head, $size - $head)) ?: []);
            } elseif ($type === 0x0102) {
                $tag = unpack('Vspace/Vname/vstart/vwidth/vcount', $bytes, $at + $head);
                $name = $strings[$tag['name']] ?? '';
                if ($name === '' || isset($found[$name])) continue;
                $found[$name] = [];
                for ($i = 0; $i < $tag['count']; $i++) {
                    $one = unpack('Vspace/Vname/Vraw/vsize/Czero/Ctype/Vvalue', $bytes, $at + $head + $tag['start'] + $i * $tag['width']);
                    $value = $one['type'] === 3 ? ($strings[$one['value']] ?? null) : $one['value'];
                    // Obfuscated apps leave the names out; the numbers have to be right.
                    $found[$name][$numbers[$one['name']] ?? $strings[$one['name']] ?? ''] = [$one['type'], $value];
                }
                if (isset($found['manifest'], $found['application'], $found['uses-sdk'])) break;
            }
        }
        return $found;
    }

    /** A pool of strings, in UTF-8 or UTF-16. */
    private static function strings(string $pool): array
    {
        $head = unpack('vtype/vhead/Vsize/Vcount/Vstyles/Vflags/Vstart', $pool);
        $eight = (bool)($head['flags'] & 0x100);
        $offsets = array_values(unpack('V*', substr($pool, $head['head'], 4 * $head['count'])) ?: []);
        $found = [];
        foreach ($offsets as $offset) {
            $at = $head['start'] + $offset;
            if ($at + 2 > strlen($pool)) {
                $found[] = '';
            } elseif ($eight) {
                // Two lengths: in letters, then in bytes.
                $at += ord($pool[$at]) & 0x80 ? 2 : 1;
                $length = ord($pool[$at]);
                $at++;
                if ($length & 0x80) $length = (($length & 0x7F) << 8) | ord($pool[$at++]);
                $found[] = substr($pool, $at, $length);
            } else {
                $length = unpack('v', $pool, $at)[1];
                $at += 2;
                if ($length & 0x8000) {
                    $length = (($length & 0x7FFF) << 16) | unpack('v', $pool, $at)[1];
                    $at += 2;
                }
                $found[] = mb_convert_encoding(substr($pool, $at, $length * 2), 'UTF-8', 'UTF-16LE');
            }
        }
        return $found;
    }

    /**
     * The values of the wanted resources, the one an app shows in Persian
     * first for texts, and the finest first for pictures.
     *
     * @param int[] $wanted
     * @return array<int, array<int, array{text: ?string, density: int}>>
     */
    private static function resources(string $bytes, array $wanted): array
    {
        $found = [];
        $ask = array_fill_keys($wanted, true);
        // A resource may only point at another one.
        for ($round = 0; $round < 4 && $ask; $round++) {
            $next = [];
            foreach (self::table($bytes, $ask) as $id => $values) {
                foreach ($values as $value) {
                    if ($value['points'] !== null) {
                        $next[$value['points']] = true;
                        $found[$id][] = $value;
                    } elseif ($value['text'] !== null) {
                        $found[$id][] = $value;
                    }
                }
            }
            $ask = array_diff_key($next, $found);
        }
        $whole = function (int $id, int $depth = 0) use (&$whole, $found): array {
            $all = [];
            foreach ($found[$id] ?? [] as $value) {
                if ($value['points'] === null) $all[] = $value;
                elseif ($depth < 4) $all = array_merge($all, $whole($value['points'], $depth + 1));
            }
            return $all;
        };
        $answer = [];
        foreach ($wanted as $id) {
            $values = $whole($id);
            usort($values, fn ($a, $b) => [$b['language'], $b['density']] <=> [$a['language'], $a['density']]);
            $answer[$id] = $values;
        }
        return $answer;
    }

    private static function table(string $bytes, array $ask): array
    {
        $found = [];
        $strings = [];
        $end = strlen($bytes);
        $head = unpack('vtype/vhead/Vsize', $bytes);
        for ($at = $head['head']; $at + 8 <= $end; $at += $chunk['size']) {
            $chunk = unpack('vtype/vhead/Vsize', $bytes, $at);
            if ($chunk['size'] < 8) break;
            if ($chunk['type'] === 0x0001 && !$strings) $strings = self::strings(substr($bytes, $at, $chunk['size']));
            if ($chunk['type'] !== 0x0200) continue;
            $package = unpack('V', $bytes, $at + 8)[1];
            $stop = min($end, $at + $chunk['size']);
            for ($in = $at + $chunk['head']; $in + 8 <= $stop; $in += $part['size']) {
                $part = unpack('vtype/vhead/Vsize', $bytes, $in);
                if ($part['size'] < 8) break;
                if ($part['type'] !== 0x0201) continue;
                $type = unpack('Cid/Cflags/vzero/Vcount/Vstart', $bytes, $in + 8);
                $config = unpack('Vsize/vmcc/vmnc/a2language/a2region/Corientation/Ctouch/vdensity', $bytes, $in + 20);
                foreach ($ask as $id => $yes) {
                    if ($id >> 24 !== $package || (($id >> 16) & 0xFF) !== $type['id']) continue;
                    $offset = self::offset($bytes, $in + $part['head'], $type, $id & 0xFFFF);
                    if ($offset === null) continue;
                    $entry = $in + $type['start'] + $offset;
                    $about = unpack('vsize/vflags/Vkey', $bytes, $entry);
                    if ($about['flags'] & 0x8) {
                        // The compact form: the type and the value are in the entry itself.
                        $value = ['type' => $about['flags'] >> 8, 'value' => $about['key']];
                    } elseif ($about['flags'] & 0x1) {
                        continue; // a style or list, not a text
                    } else {
                        $value = unpack('vsize/Czero/Ctype/Vvalue', $bytes, $entry + $about['size']);
                    }
                    if ($value['type'] !== 3 && $value['type'] !== 1) continue;
                    $language = rtrim($config['language'], "\0");
                    $found[$id][] = [
                        'text' => $value['type'] === 3 ? ($strings[$value['value']] ?? null) : null,
                        'points' => $value['type'] === 1 ? $value['value'] : null,
                        // Persian names are the ones people in Iran look for, then the app's own language.
                        'language' => ['fa' => 2, '' => 1][$language] ?? 0,
                        'density' => $config['density'] >= 0xFFFE ? 0 : $config['density'],
                    ];
                }
            }
        }
        return $found;
    }

    /** Where the entry of number [index] begins in its type, or null when this configuration has none. */
    private static function offset(string $bytes, int $list, array $type, int $index): ?int
    {
        if ($type['flags'] & 0x01) {
            // Sparse: pairs of number and offset, in order.
            foreach (str_split(substr($bytes, $list, 4 * $type['count']), 4) as $pair) {
                $one = strlen($pair) === 4 ? unpack('vindex/voffset', $pair) : ['index' => -1];
                if ($one['index'] === $index) return $one['offset'] * 4;
            }
            return null;
        }
        if ($index >= $type['count']) return null;
        if ($type['flags'] & 0x02) {
            $offset = unpack('v', $bytes, $list + 2 * $index)[1];
            return $offset === 0xFFFF ? null : $offset * 4;
        }
        $offset = unpack('V', $bytes, $list + 4 * $index)[1];
        return $offset === 0xFFFFFFFF ? null : $offset;
    }

    /** The app's picture as bytes. One made of layers (XML) is left to the page's own picture. */
    private static function icon(ZipArchive $zip, array $values): ?string
    {
        foreach ($values as $value) {
            if (!preg_match('/\.(?:png|webp|jpg)$/i', (string)$value['text'])) continue;
            $bytes = self::entry($zip, $value['text'], 4 * 1024 * 1024);
            if ($bytes !== null && @getimagesizefromstring($bytes)) return $bytes;
        }
        // An app whose icon is layers for new phones keeps a plain one for the old, under the same name.
        foreach ($values as $value) {
            if (!preg_match('#([^/]+)\.xml$#', (string)$value['text'], $m)) continue;
            $best = [0, null];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $about = $zip->statIndex($i);
                if ($about && $about['size'] > $best[0] && $about['size'] < 4194304 && preg_match('#^res/.*' . preg_quote($m[1], '#') . '\.(?:png|webp)$#', $about['name'])) $best = [$about['size'], $about['name']];
            }
            $bytes = $best[1] === null ? null : self::entry($zip, $best[1], 4194304);
            if ($bytes !== null && @getimagesizefromstring($bytes)) return $bytes;
        }
        return null;
    }

    /** SHA-256 of the certificate the APK is signed with, as Android shows it. */
    private static function certificate(string $path, ZipArchive $zip): ?string
    {
        $blocks = self::signingBlocks($path);
        foreach ([0x1B93AD61, 0xF05368C0, 0x7109871A] as $scheme) {
            if (!isset($blocks[$scheme])) continue;
            // signers -> first signer -> signed data -> (digests, certificates) -> first certificate
            $signed = self::part(self::part(self::part($blocks[$scheme])));
            $certificates = self::part($signed, 1);
            $certificate = self::part($certificates);
            if ($certificate !== '') return hash('sha256', $certificate);
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string)$zip->getNameIndex($i);
            if (!preg_match('#^META-INF/[^/]+\.(?:RSA|DSA|EC)$#i', $name)) continue;
            $block = (string)self::entry($zip, $name, 200000);
            $all = [];
            @openssl_pkcs7_read("-----BEGIN PKCS7-----\n" . chunk_split(base64_encode($block), 64, "\n") . "-----END PKCS7-----\n", $all);
            $print = isset($all[0]) ? openssl_x509_fingerprint($all[0], 'sha256') : false;
            if ($print) return $print;
        }
        return null;
    }

    /** Number [skip] of the parts that each begin with their length. */
    private static function part(string $bytes, int $skip = 0): string
    {
        for ($at = 0; $at + 4 <= strlen($bytes); $at += 4 + $length) {
            $length = unpack('V', $bytes, $at)[1];
            if ($skip-- === 0) return $length <= strlen($bytes) - $at - 4 ? substr($bytes, $at + 4, $length) : '';
        }
        return '';
    }

    /** The signatures Android keeps between the files of the archive and its directory. */
    private static function signingBlocks(string $path): array
    {
        $file = fopen($path, 'rb');
        try {
            $size = filesize($path);
            $tail = min($size, 65557);
            fseek($file, $size - $tail);
            $end = (string)stream_get_contents($file, $tail);
            $at = strrpos($end, "PK\x05\x06");
            if ($at === false) return [];
            $directory = unpack('V', $end, $at + 16)[1];
            if ($directory < 32) return [];
            fseek($file, $directory - 24);
            $foot = (string)fread($file, 24);
            if (substr($foot, 8) !== 'APK Sig Block 42') return [];
            $length = unpack('P', $foot)[1];
            if ($length < 24 || $length > 16 * 1048576 || $length + 8 > $directory) return [];
            fseek($file, $directory - $length);
            $pairs = (string)stream_get_contents($file, $length - 24);
            $found = [];
            for ($at = 0; $at + 12 <= strlen($pairs); $at += 8 + $one) {
                $one = unpack('P', $pairs, $at)[1];
                if ($one < 4 || $one > strlen($pairs) - $at - 8) break;
                $found[unpack('V', $pairs, $at + 8)[1]] = substr($pairs, $at + 12, $one - 4);
            }
            return $found;
        } finally {
            fclose($file);
        }
    }

    // ── Windows ────────────────────────────────────────────────────────────

    private static function program(string $path): ?array
    {
        $file = fopen($path, 'rb');
        try {
            $start = (string)fread($file, 4096);
            $at = unpack('V', $start, 60)[1];
            if ($at + 200 > strlen($start) || substr($start, $at, 4) !== "PE\0\0") return null;
            $optional = unpack('v', $start, $at + 20)[1];
            $wide = unpack('v', $start, $at + 24)[1] === 0x20B;
            $directories = $at + 24 + ($wide ? 112 : 96);
            $resources = unpack('Vat/Vsize', $start, $directories + 2 * 8);
            $signed = unpack('Vat/Vsize', $start, $directories + 4 * 8);

            // Where each part of the file will be in memory: resources are named by that place.
            $sections = [];
            for ($i = 0, $count = min(96, unpack('v', $start, $at + 6)[1]); $i < $count; $i++) {
                $row = substr($start, $at + 24 + $optional + $i * 40, 40);
                if (strlen($row) === 40) $sections[] = unpack('Vwide/Vmemory/Vsize/Vat', $row, 8);
            }
            $read = function (int $memory, int $size) use ($file, $sections): string {
                foreach ($sections as $one) {
                    if ($memory < $one['memory'] || $memory >= $one['memory'] + $one['size']) continue;
                    fseek($file, $one['at'] + $memory - $one['memory']);
                    return (string)stream_get_contents($file, max(0, min($size, $one['size'] - ($memory - $one['memory']))));
                }
                return '';
            };
            $resource = fn (int $type, ?int $id = null) => self::resource($read, $resources['at'], $type, $id);

            $words = self::versionWords($resource(16));
            $signer = null;
            if ($signed['at'] && $signed['size'] > 8 && $signed['size'] < 1048576) {
                fseek($file, $signed['at'] + 8);
                $signer = self::signerName((string)stream_get_contents($file, $signed['size'] - 8));
            }
            // "2.4.6.0" and "2, 4, 6, 0" are both how programs write 2.4.6.
            $version = preg_replace('/\s*,\s*/', '.', $words['ProductVersion'] ?? $words['FileVersion'] ?? '');
            $version = preg_match('/^\d+(?:\.\d+)*/', $version, $m) ? preg_replace('/^(\d+\.\d+(?:\.[1-9]\d*)?)(?:\.0)+$/', '$1', $m[0]) : null;
            $name = $words['ProductName'] ?? $words['FileDescription'] ?? null;
            return [
                'type' => 'exe',
                'id' => $words['ProductName'] ?? null,
                // The installer of a program is called after it.
                'name' => $name === null ? null : (preg_replace('/\s*(?:\(?(?:x64|x86|64-bit|32-bit)\)?\s*)?(?:setup|installer)$/i', '', $name) ?: $name),
                'version' => $version === '0.0' || $version === '0' ? null : $version,
                'build' => 0,
                'signer' => $signer,
                'icon' => self::programIcon($resource),
                'needs' => 0,
                'runs' => array_values(array_filter([[0x8664 => 'x64', 0x14C => 'x86', 0xAA64 => 'arm64'][unpack('v', $start, $at + 4)[1]] ?? null])),
            ];
        } finally {
            fclose($file);
        }
    }

    /**
     * The first resource of [type], or the one with number [id]. They hang on
     * a tree of three levels: type, number, language.
     */
    private static function resource(callable $read, int $root, int $type, ?int $id): string
    {
        if (!$root) return '';
        $at = 0;
        foreach ([$type, $id, null] as $wanted) {
            $head = $read($root + $at, 16);
            if (strlen($head) < 16) return '';
            $count = unpack('vnamed/vnumbered', $head, 12);
            $next = null;
            foreach (str_split($read($root + $at + 16, 8 * min(4096, $count['named'] + $count['numbered'])), 8) as $row) {
                if (strlen($row) < 8) break;
                $one = unpack('Vid/Vat', $row);
                if ($wanted !== null && $one['id'] !== $wanted) continue;
                $next = $one['at'];
                break;
            }
            if ($next === null) return '';
            $at = $next & 0x7FFFFFFF;
            if (!($next & 0x80000000)) break; // no level for languages
        }
        $data = $read($root + $at, 16);
        if (strlen($data) < 16) return '';
        $about = unpack('Vmemory/Vsize', $data);
        return $about['size'] > 8 * 1048576 ? '' : $read($about['memory'], $about['size']);
    }

    /** The texts of a version block. */
    private static function versionWords(string $block): array
    {
        $wide = fn (string $text) => implode("\0", str_split($text)) . "\0";
        $found = [];
        foreach (['ProductName', 'ProductVersion', 'FileDescription', 'FileVersion'] as $key) {
            $here = strpos($block, $wide($key) . "\0\0");
            if ($here === false) continue;
            $rest = substr($block, $here + 2 * strlen($key) + 2, 512);
            $rest = preg_replace('/^(?:\0\0)+/', '', $rest);
            $stop = 0;
            while ($stop + 1 < strlen($rest) && substr($rest, $stop, 2) !== "\0\0") $stop += 2;
            $text = WebPage::line(@mb_convert_encoding(substr($rest, 0, $stop), 'UTF-8', 'UTF-16LE'));
            if ($text !== '') $found[$key] = mb_substr($text, 0, 80);
        }
        return $found;
    }

    /** The finest of the pictures Windows shows for the program, as a PNG. */
    private static function programIcon(callable $resource): ?string
    {
        $group = $resource(14);
        $best = null;
        for ($at = 6; $at + 14 <= strlen($group); $at += 14) {
            $one = unpack('Cwidth/Cheight/Ccolors/Czero/vplanes/vbits/Vsize/vid', $group, $at);
            $one['width'] = $one['width'] ?: 256;
            if (!$best || [$one['width'], $one['bits']] > [$best['width'], $best['bits']]) $best = $one;
        }
        $picture = $best ? $resource(3, $best['id']) : '';
        if (strncmp($picture, "\x89PNG", 4) === 0) return $picture;
        // Older ones are a bitmap without the head of a file, from the last line to the first.
        if (strlen($picture) < 40) return null;
        $about = unpack('Vhead/Vwidth/Vheight/vplanes/vbits/Vpacked', $picture);
        [$width, $height] = [$about['width'], intdiv($about['height'], 2)];
        if ($about['bits'] !== 32 || $about['packed'] !== 0 || $width < 32 || $width > 256 || $height !== $width || strlen($picture) < $about['head'] + 4 * $width * $height) return null;
        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        $points = unpack('V*', substr($picture, $about['head'], 4 * $width * $height));
        // Some have no transparency at all, and say so with nothing but zeros.
        $solid = !array_filter($points, fn ($point) => $point >> 24);
        $i = 1;
        for ($y = $height - 1; $y >= 0; $y--) {
            for ($x = 0; $x < $width; $x++, $i++) {
                $alpha = $solid ? 0 : 127 - ($points[$i] >> 25);
                imagesetpixel($image, $x, $y, ($alpha << 24) | ($points[$i] & 0xFFFFFF));
            }
        }
        ob_start();
        imagepng($image);
        imagedestroy($image);
        return (string)ob_get_clean() ?: null;
    }

    private static function signerName(string $signature): ?string
    {
        $all = [];
        @openssl_pkcs7_read("-----BEGIN PKCS7-----\n" . chunk_split(base64_encode($signature), 64, "\n") . "-----END PKCS7-----\n", $all);
        // Among them are the authorities', and the one of whoever set the time stamp.
        foreach ($all as $certificate) {
            $about = openssl_x509_parse($certificate) ?: [];
            $uses = (string)($about['extensions']['extendedKeyUsage'] ?? '');
            if (strpos($uses, 'Code Signing') === false || strpos((string)($about['extensions']['basicConstraints'] ?? ''), 'CA:TRUE') !== false) continue;
            $name = $about['subject']['O'] ?? $about['subject']['CN'] ?? null;
            if (is_array($name)) $name = end($name);
            if ($name) return mb_substr($name, 0, 80);
        }
        return null;
    }
}

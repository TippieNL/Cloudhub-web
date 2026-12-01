<?php
declare(strict_types=1);
namespace CloudHub\Services\Media;

use CloudHub\Services\ThumbnailService;

/**
 * What a photo or video is: image or video, its MIME type, its size as shown,
 * and for a video its length -- read from the file's own headers.
 *
 * No decoder and no external program. The server this is built for (KSWEB on
 * a phone) has no ffmpeg, so each format's header is read directly: GD's
 * getimagesize() for ordinary photos, and small readers here for what it does
 * not know -- HEIC and AVIF, MP4 and MOV, WebM and MKV, AVI, SVG. A probe
 * reads a few kilobytes, never the picture or the frames, and never more than
 * READ_BUDGET whatever the file claims about itself.
 *
 * Which reader is used is decided by the file's first bytes, not its name, so
 * a WebM saved as .mp4 is still measured. Whether it counts as an image or a
 * video is decided by its name, the way the rest of CloudHub decides it.
 *
 * "As shown" means turned the way a viewer turns it: a portrait phone photo
 * stored on its side with an EXIF orientation, a HEIC with a rotation, a
 * portrait phone video with a rotation matrix all report the upright size.
 *
 * A file this cannot measure -- damaged, cut short, or a format with no reader
 * here (MPEG, MPEG-TS, Ogg) -- has a null width, height or duration rather
 * than a guess.
 */
final class Probe
{
    /**
     * Photos: what the web app shows as one (its imageExt), and the formats
     * phones and cameras save that it cannot show yet (HEIC, HEIF, TIFF).
     */
    public const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'avif', 'svg', 'heic', 'heif', 'tif', 'tiff'];

    /** Videos: the same list the thumbnails, the web app and the player use. */
    public const VIDEO_EXTENSIONS = ThumbnailService::VIDEO_EXTENSIONS;

    /** Bytes one probe may read from one file, at most. */
    public const READ_BUDGET = 1048576;

    /** A side longer than this is a broken header, not a picture. */
    private const MAX_EDGE = 1000000;

    /** By extension, as media_mime_type() in the front controller serves them. */
    private const MIME = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif',
        'webp' => 'image/webp', 'bmp' => 'image/bmp', 'avif' => 'image/avif', 'svg' => 'image/svg+xml',
        'heic' => 'image/heic', 'heif' => 'image/heif', 'tif' => 'image/tiff', 'tiff' => 'image/tiff',
        'mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'webm' => 'video/webm', 'ogv' => 'video/ogg', 'ogg' => 'video/ogg',
        'mov' => 'video/quicktime', 'avi' => 'video/x-msvideo', 'mkv' => 'video/x-matroska',
        'mpeg' => 'video/mpeg', 'mpg' => 'video/mpeg', '3gp' => 'video/3gpp', '3g2' => 'video/3gpp2',
        'ts' => 'video/mp2t', 'm2ts' => 'video/mp2t', 'mts' => 'video/mp2t',
    ];

    /** 'image', 'video', or null for a file that is neither. */
    public static function kindOf(string $path): ?string
    {
        $ext = self::extension($path);
        if (in_array($ext, self::IMAGE_EXTENSIONS, true)) return 'image';
        if (in_array($ext, self::VIDEO_EXTENSIONS, true)) return 'video';
        return null;
    }

    public static function mimeFor(string $path): ?string
    {
        return self::MIME[self::extension($path)] ?? null;
    }

    /**
     * @return array{mediaType:string,mimeType:string,width:?int,height:?int,durationMs:?int}|null
     *         null for a file that is not a photo or a video
     */
    public static function inspect(string $file): ?array
    {
        $kind = self::kindOf($file);
        if ($kind === null) return null;
        $result = ['mediaType' => $kind, 'mimeType' => self::mimeFor($file) ?? 'application/octet-stream',
            'width' => null, 'height' => null, 'durationMs' => null];

        try {
            $r = ByteReader::open($file, self::READ_BUDGET);
            if ($r === null) return $result;
            $head = $r->head(16);
            $found = match (true) {
                Matroska::recognises($head) => self::matroska($r),
                Avi::recognises($head) => ['mimeType' => 'video/x-msvideo'] + (new Avi($r))->read(),
                IsoBmff::recognises($head) => self::isoBmff($r, $kind, self::extension($file)),
                self::extension($file) === 'svg' => self::svg($r),
                $kind === 'image' => self::raster($file, $r),
                default => [],
            };
        } catch (\Throwable) {
            $found = [];   // a file this cannot read is one it cannot measure, nothing worse
        }

        if (is_string($found['mimeType'] ?? null) && $found['mimeType'] !== '') $result['mimeType'] = $found['mimeType'];
        $w = $found['width'] ?? null;
        $h = $found['height'] ?? null;
        if (is_int($w) && is_int($h) && $w > 0 && $h > 0 && $w <= self::MAX_EDGE && $h <= self::MAX_EDGE) {
            $result['width'] = $w;
            $result['height'] = $h;
        }
        $ms = $found['durationMs'] ?? null;
        if ($kind === 'video' && is_int($ms) && $ms > 0) $result['durationMs'] = $ms;
        return $result;
    }

    private static function extension(string $path): string
    {
        return strtolower((string)pathinfo($path, PATHINFO_EXTENSION));
    }

    /* ---- the readers ------------------------------------------------------ */

    private static function matroska(ByteReader $r): array
    {
        $m = (new Matroska($r))->read();
        $m['mimeType'] = match ($m['docType']) { 'webm' => 'video/webm', 'matroska' => 'video/x-matroska', default => null };
        return $m;
    }

    private static function isoBmff(ByteReader $r, string $kind, string $ext): array
    {
        $box = new IsoBmff($r);
        $brands = $box->brands();
        $major = $brands[0] ?? '';
        if ($kind === 'image') {
            $mime = match (true) {
                (bool)array_intersect(['avif', 'avis'], $brands) => 'image/avif',
                (bool)array_intersect(['heic', 'heix', 'heim', 'heis', 'hevc', 'hevx'], $brands) => 'image/heic',
                (bool)array_intersect(['mif1', 'msf1'], $brands) => 'image/heif',
                default => null,
            };
            return ['mimeType' => $mime] + $box->image();
        }
        $mime = match (true) {
            $brands === [] => null,                       // an old QuickTime file says nothing; its name does
            $major === 'qt  ' => 'video/quicktime',
            str_starts_with($major, '3g2') => 'video/3gpp2',
            str_starts_with($major, '3g') => 'video/3gpp',
            default => 'video/mp4',
        };
        return ['mimeType' => $mime] + $box->video();
    }

    /**
     * JPEG, PNG, GIF, WebP, BMP and TIFF, by getimagesize(), which reads their
     * headers only. JPEG and TIFF are then turned by their EXIF orientation.
     */
    private static function raster(string $file, ByteReader $r): array
    {
        $info = @getimagesize($file);
        if (!is_array($info) || (int)($info[0] ?? 0) <= 0 || (int)($info[1] ?? 0) <= 0) return [];
        [$w, $h, $type] = [(int)$info[0], (int)$info[1], (int)($info[2] ?? 0)];
        $orientation = match ($type) {
            IMAGETYPE_JPEG => self::jpegOrientation($r),
            IMAGETYPE_TIFF_II, IMAGETYPE_TIFF_MM => self::tiffOrientation($r, 0),
            default => 1,
        };
        // 5 to 8 are stored on their side: shown upright, width and height trade places.
        if ($orientation >= 5 && $orientation <= 8) [$w, $h] = [$h, $w];
        return ['width' => $w, 'height' => $h, 'mimeType' => is_string($info['mime'] ?? null) ? $info['mime'] : null];
    }

    /** The orientation in a JPEG's EXIF block (APP1), or 1 when it has none. */
    private static function jpegOrientation(ByteReader $r): int
    {
        if ($r->read(0, 2) !== "\xFF\xD8") return 1;
        $offset = 2;
        for ($i = 0; $i < 64; $i++) {
            $marker = $r->read($offset, 4);
            if ($marker === null || $marker[0] !== "\xFF") return 1;
            $type = ord($marker[1]);
            // Start of scan, or of a frame: the EXIF block comes before either.
            if ($type === 0xDA || ($type >= 0xC0 && $type <= 0xCF && !in_array($type, [0xC4, 0xC8, 0xCC], true))) return 1;
            $length = unpack('n', substr($marker, 2, 2))[1];
            if ($length < 2) return 1;
            if ($type === 0xE1 && $length >= 16 && $r->read($offset + 4, 6) === "Exif\0\0") {
                return self::tiffOrientation($r, $offset + 10);
            }
            $offset += 2 + $length;
        }
        return 1;
    }

    /** The orientation tag (0x0112) of the first image directory of a TIFF structure at $start. */
    private static function tiffOrientation(ByteReader $r, int $start): int
    {
        $header = $r->read($start, 8);
        if ($header === null) return 1;
        $order = substr($header, 0, 2);
        if ($order !== 'II' && $order !== 'MM') return 1;
        $short = $order === 'II' ? 'v' : 'n';
        $long = $order === 'II' ? 'V' : 'N';
        $ifd = $start + unpack($long, substr($header, 4, 4))[1];
        $count = $r->read($ifd, 2);
        if ($count === null) return 1;
        $entries = min(unpack($short, $count)[1], 512);
        $table = $entries > 0 ? $r->read($ifd + 2, $entries * 12) : null;
        if ($table === null) return 1;
        for ($i = 0; $i < $entries; $i++) {
            $entry = substr($table, $i * 12, 12);
            if (unpack($short, substr($entry, 0, 2))[1] !== 0x0112) continue;
            $value = unpack($short, substr($entry, 8, 2))[1];
            return $value >= 1 && $value <= 8 ? $value : 1;
        }
        return 1;
    }

    /**
     * An SVG's size from its root element: width and height where they are
     * absolute lengths, otherwise its viewBox. Read as text from the first
     * 64 KB -- never parsed as XML, so nothing in it is fetched or expanded.
     */
    private static function svg(ByteReader $r): array
    {
        $text = $r->read(0, min(65536, $r->size));
        if ($text === null || !preg_match('/<svg\b([^>]*)>/i', $text, $m)) return [];
        $attributes = $m[1];
        $w = self::svgLength(self::attribute($attributes, 'width'));
        $h = self::svgLength(self::attribute($attributes, 'height'));
        if ($w === null || $h === null) {
            $box = self::attribute($attributes, 'viewBox');
            $parts = $box === null ? [] : preg_split('/[\s,]+/', trim($box));
            if (count($parts) === 4 && is_numeric($parts[2]) && is_numeric($parts[3]) && (float)$parts[2] > 0 && (float)$parts[3] > 0) {
                [$bw, $bh] = [(float)$parts[2], (float)$parts[3]];
                // One side given: the other follows the viewBox's proportions.
                if ($w !== null) $h = $w * $bh / $bw;
                elseif ($h !== null) $w = $h * $bw / $bh;
                else [$w, $h] = [$bw, $bh];
            }
        }
        if ($w === null || $h === null) return ['mimeType' => 'image/svg+xml'];
        return ['width' => max(1, (int)round($w)), 'height' => max(1, (int)round($h)), 'mimeType' => 'image/svg+xml'];
    }

    private static function attribute(string $attributes, string $name): ?string
    {
        return preg_match('/(?:^|\s)'.preg_quote($name, '/').'\s*=\s*(["\'])(.*?)\1/is', $attributes, $m) ? $m[2] : null;
    }

    /** A length in CSS pixels, or null for a relative one (%, em) that has no size of its own. */
    private static function svgLength(?string $value): ?float
    {
        if ($value === null || !preg_match('/^\s*([0-9]*\.?[0-9]+(?:e[-+]?[0-9]+)?)\s*(px|pt|pc|mm|cm|in)?\s*$/i', $value, $m)) return null;
        $factor = match (strtolower($m[2] ?? '')) { 'pt' => 4 / 3, 'pc' => 16.0, 'mm' => 96 / 25.4, 'cm' => 96 / 2.54, 'in' => 96.0, default => 1.0 };
        $px = (float)$m[1] * $factor;
        return $px > 0 && is_finite($px) ? $px : null;
    }
}

<?php
declare(strict_types=1);
namespace CloudHub\Services\Media;

/**
 * The ISO base media file format: MP4, MOV, M4V and 3GP videos, and HEIC and
 * AVIF photos, which are the same boxes with pictures in them.
 *
 * Only the few boxes that say how large and how long are read -- for a video
 * the movie header (mvhd), each track's header (tkhd) and media header (mdhd)
 * and handler (hdlr); for a photo the primary item (pitm) and its properties
 * (ispe, irot). Everything else, the media data above all, is stepped over by
 * its declared size, so a film whose index sits after gigabytes of frames
 * costs a handful of small reads. Declared sizes are believed only after they
 * are checked against the box that holds them.
 */
final class IsoBmff
{
    /** Boxes looked at in one file, however many it holds. */
    private const MAX_BOXES = 20000;

    /** Longer than this is not a video length but a broken header. */
    private const MAX_DURATION_MS = 100 * 86400 * 1000;

    private int $boxes = 0;

    public function __construct(private readonly ByteReader $r) {}

    /** Whether the first bytes are an ISO-BMFF box this reads: ftyp, or a QuickTime file's first atom. */
    public static function recognises(string $head): bool
    {
        return strlen($head) >= 8 && in_array(substr($head, 4, 4), ['ftyp', 'moov', 'mdat', 'free', 'skip', 'wide', 'pnot'], true);
    }

    /** The major brand and the compatible ones, lowercase: ['qt  ', 'isom', ...]. */
    public function brands(): array
    {
        $ftyp = $this->first(0, $this->r->size, 'ftyp');
        if ($ftyp === null) return [];
        [, $start, $end] = $ftyp;
        $length = min($end - $start, 4 + 4 + 4 * 32);
        $body = $length >= 4 ? $this->r->read($start, $length) : null;
        if ($body === null) return [];
        $brands = [strtolower(substr($body, 0, 4))];
        for ($at = 8; $at + 4 <= strlen($body); $at += 4) $brands[] = strtolower(substr($body, $at, 4));
        return $brands;
    }

    /**
     * A video's size as shown and its length.
     *
     * The size is the video track's own (tkhd), turned when the track's matrix
     * turns it a quarter -- as a phone's portrait recording is stored -- so a
     * portrait video reads as taller than wide, the way every player shows it.
     *
     * @return array{width:?int,height:?int,durationMs:?int}
     */
    public function video(): array
    {
        $none = ['width' => null, 'height' => null, 'durationMs' => null];
        $moov = $this->first(0, $this->r->size, 'moov');
        if ($moov === null) return $none;

        $movie = null; $fragments = null; $tracks = [];
        foreach ($this->boxes($moov[1], $moov[2]) as [$type, $start, $end]) {
            if ($type === 'mvhd') $movie = $this->timing($start, $end);
            elseif ($type === 'trak') $tracks[] = $this->track($start, $end);
            elseif ($type === 'mvex') {
                // A fragmented MP4 -- a recording or a stream saved as it came --
                // can leave the movie header's duration at zero and say it here.
                $mehd = $this->first($start, $end, 'mehd');
                if ($mehd !== null) $fragments = $this->fragmentDuration($mehd[1], $mehd[2]);
            }
        }

        $video = null;
        foreach ($tracks as $t) if ($t['handler'] === 'vide' && $t['width'] > 0 && $t['height'] > 0) { $video = $t; break; }
        if ($video === null) foreach ($tracks as $t) if ($t['handler'] === null && $t['width'] > 0 && $t['height'] > 0) { $video = $t; break; }

        $ms = null;
        if ($movie !== null) $ms = self::milliseconds($movie[1], $movie[0]);
        if ($ms === null && $fragments !== null && $movie !== null) $ms = self::milliseconds($fragments, $movie[0]);
        if ($ms === null && $video !== null && $video['timing'] !== null) $ms = self::milliseconds($video['timing'][1], $video['timing'][0]);
        if ($ms === null) {
            foreach ($tracks as $t) {
                $each = $t['timing'] === null ? null : self::milliseconds($t['timing'][1], $t['timing'][0]);
                if ($each !== null && $each > (int)$ms) $ms = $each;
            }
        }
        if ($ms === null) $ms = $this->fragmentedDuration($tracks, $video);

        if ($video === null) return ['width' => null, 'height' => null, 'durationMs' => $ms];
        [$w, $h] = $video['quarterTurn'] ? [$video['height'], $video['width']] : [$video['width'], $video['height']];
        return ['width' => $w, 'height' => $h, 'durationMs' => $ms];
    }

    /**
     * A HEIC or AVIF photo's size as shown: the primary item's spatial extent
     * (ispe), turned by its rotation (irot). A photo split into tiles has the
     * whole picture's extent on the grid that is its primary item, so that is
     * what is read. With no primary item to go by, the largest extent there is.
     *
     * @return array{width:?int,height:?int}
     */
    public function image(): array
    {
        $none = ['width' => null, 'height' => null];
        $meta = $this->first(0, $this->r->size, 'meta');
        if ($meta === null) return $none;

        $primary = null; $properties = []; $associations = [];
        // meta is a full box: four bytes of version and flags before its children.
        foreach ($this->boxes($meta[1] + 4, $meta[2]) as [$type, $start, $end]) {
            if ($type === 'pitm') {
                $version = $this->r->read($start, 1);
                $id = $version === null ? null : (ord($version) === 0 ? $this->r->read($start + 4, 2) : $this->r->read($start + 4, 4));
                if ($id !== null && $start + 4 + strlen($id) <= $end) $primary = strlen($id) === 2 ? unpack('n', $id)[1] : unpack('N', $id)[1];
            } elseif ($type === 'iprp') {
                foreach ($this->boxes($start, $end) as [$sub, $subStart, $subEnd]) {
                    if ($sub === 'ipco') $properties = $this->properties($subStart, $subEnd);
                    elseif ($sub === 'ipma') $associations = $this->associations($subStart, $subEnd);
                }
            }
        }

        $extent = null; $quarter = false;
        foreach ($primary !== null ? ($associations[$primary] ?? []) : [] as $index) {
            $p = $properties[$index] ?? null;
            if ($p === null) continue;
            if ($p[0] === 'ispe') $extent = [$p[1], $p[2]];
            elseif ($p[0] === 'irot') $quarter = $p[1] % 2 === 1;
        }
        if ($extent === null) {
            foreach ($properties as $p) {
                if ($p[0] === 'ispe' && ($extent === null || $p[1] * $p[2] > $extent[0] * $extent[1])) $extent = [$p[1], $p[2]];
            }
        }
        if ($extent === null) return $none;
        return $quarter ? ['width' => $extent[1], 'height' => $extent[0]] : ['width' => $extent[0], 'height' => $extent[1]];
    }

    /* ---- boxes ------------------------------------------------------------ */

    /**
     * The boxes between $start and $end, as [type, content start, end].
     *
     * Stops, rather than guessing, at the first box whose size does not fit
     * inside its parent: whatever comes after it cannot be found reliably.
     *
     * @return \Generator<int, array{0:string,1:int,2:int}>
     */
    private function boxes(int $start, int $end): \Generator
    {
        $offset = $start;
        while ($offset + 8 <= $end) {
            if (++$this->boxes > self::MAX_BOXES) return;
            $header = $this->r->read($offset, 8);
            if ($header === null) return;
            $size = unpack('N', $header)[1];
            $type = substr($header, 4, 4);
            $content = $offset + 8;
            if ($size === 1) {
                // 64-bit size. One that does not fit a signed integer reads as
                // negative and is refused below with every other impossible size.
                $large = $this->r->read($offset + 8, 8);
                if ($large === null) return;
                $size = unpack('J', $large)[1];
                $content = $offset + 16;
            } elseif ($size === 0) {
                $size = $end - $offset;   // runs to the end of its parent
            }
            if ($size < $content - $offset || $size > $end - $offset) return;
            yield [$type, $content, $offset + $size];
            $offset += $size;
        }
    }

    /** @return array{0:string,1:int,2:int}|null */
    private function first(int $start, int $end, string $type): ?array
    {
        foreach ($this->boxes($start, $end) as $box) if ($box[0] === $type) return $box;
        return null;
    }

    /**
     * One track: its handler ("vide", "soun", ...), its size as stored, whether
     * its matrix turns it a quarter, and its own timescale and duration.
     */
    private function track(int $start, int $end): array
    {
        $track = ['id' => null, 'handler' => null, 'width' => 0, 'height' => 0, 'quarterTurn' => false, 'timing' => null];
        foreach ($this->boxes($start, $end) as [$type, $boxStart, $boxEnd]) {
            if ($type === 'tkhd') {
                $version = $this->r->read($boxStart, 1);
                if ($version === null) continue;
                $id = $this->r->read($boxStart + (ord($version) === 1 ? 20 : 12), 4);
                if ($id !== null) $track['id'] = unpack('N', $id)[1];
                // The matrix, then width and height, sit after the fixed fields,
                // which are wider in version 1.
                $matrix = $boxStart + (ord($version) === 1 ? 52 : 40);
                if ($matrix + 44 > $boxEnd) continue;
                $bytes = $this->r->read($matrix, 44);
                if ($bytes === null) continue;
                $m = array_values(unpack('N9', $bytes));
                // a b / c d in 16.16: a quarter turn puts the weight off the diagonal.
                $track['quarterTurn'] = abs(self::signed($m[1])) + abs(self::signed($m[3])) > abs(self::signed($m[0])) + abs(self::signed($m[4]));
                $track['width'] = unpack('N', substr($bytes, 36, 4))[1] >> 16;
                $track['height'] = unpack('N', substr($bytes, 40, 4))[1] >> 16;
            } elseif ($type === 'mdia') {
                foreach ($this->boxes($boxStart, $boxEnd) as [$sub, $subStart, $subEnd]) {
                    if ($sub === 'hdlr' && $subStart + 12 <= $subEnd) $track['handler'] = $this->r->read($subStart + 8, 4);
                    elseif ($sub === 'mdhd') $track['timing'] = $this->timing($subStart, $subEnd);
                }
            }
        }
        return $track;
    }

    /**
     * [timescale, duration] from a movie or media header (mvhd, mdhd), whose
     * layouts agree up to there; null without a timescale. A duration that is
     * not known -- zero, as a fragmented file leaves it, or all ones -- is 0.
     *
     * @return array{0:int,1:int}|null
     */
    private function timing(int $start, int $end): ?array
    {
        $version = $this->r->read($start, 1);
        if ($version === null) return null;
        if (ord($version) === 1) {
            if ($start + 32 > $end) return null;
            $bytes = $this->r->read($start + 20, 12);
            if ($bytes === null) return null;
            $scale = unpack('N', $bytes)[1];
            $duration = unpack('J', substr($bytes, 4))[1];
        } else {
            if ($start + 20 > $end) return null;
            $bytes = $this->r->read($start + 12, 8);
            if ($bytes === null) return null;
            $scale = unpack('N', $bytes)[1];
            $duration = unpack('N', substr($bytes, 4))[1];
            if ($duration === 0xFFFFFFFF) $duration = 0;   // all ones: not known
        }
        return $scale > 0 ? [$scale, max(0, $duration)] : null;
    }

    /**
     * The length of a fragmented MP4 that does not state it: where its last
     * fragment ends. OBS, a browser's MediaRecorder and screen recorders write
     * the movie header first with no duration and the frames after it in
     * fragments (moof), each saying when it starts (tfdt) and how long its
     * samples last (trun, or the default in tfhd). Only the last fragment's
     * header is read; the others are stepped over by size.
     *
     * @param list<array> $tracks as track() describes them, with their track ids
     */
    private function fragmentedDuration(array $tracks, ?array $video): ?int
    {
        $last = null;
        foreach ($this->boxes(0, $this->r->size) as $box) if ($box[0] === 'moof') $last = $box;
        if ($last === null) return null;

        $scales = [];
        foreach ($tracks as $t) if ($t['id'] !== null && $t['timing'] !== null) $scales[$t['id']] = $t['timing'][0];
        $want = $video['id'] ?? null;

        $best = null;
        foreach ($this->boxes($last[1], $last[2]) as [$type, $start, $end]) {
            if ($type !== 'traf') continue;
            $fragment = $this->fragmentEnd($start, $end);
            if ($fragment === null || !isset($scales[$fragment[0]])) continue;
            $ms = self::milliseconds($fragment[1], $scales[$fragment[0]]);
            if ($ms === null) continue;
            if ($fragment[0] === $want) return $ms;
            $best = max((int)$best, $ms);
        }
        return $best;
    }

    /**
     * [track id, where this track fragment's samples end in its timescale]:
     * its start (tfdt) plus every sample's duration (trun), each sample
     * falling back to the fragment's default (tfhd).
     *
     * @return array{0:int,1:int}|null
     */
    private function fragmentEnd(int $start, int $end): ?array
    {
        $track = null; $default = 0; $base = null; $total = 0; $runs = 0;
        foreach ($this->boxes($start, $end) as [$type, $boxStart, $boxEnd]) {
            if ($type === 'tfhd' && $boxStart + 8 <= $boxEnd) {
                $head = $this->r->read($boxStart, 8);
                if ($head === null) return null;
                $flags = unpack('N', $head)[1] & 0xFFFFFF;
                $track = unpack('N', substr($head, 4))[1];
                // base-data-offset (8) and sample-description-index (4) come first when present.
                $at = $boxStart + 8 + (($flags & 0x01) ? 8 : 0) + (($flags & 0x02) ? 4 : 0);
                if (($flags & 0x08) && $at + 4 <= $boxEnd) {
                    $d = $this->r->read($at, 4);
                    if ($d !== null) $default = unpack('N', $d)[1];
                }
            } elseif ($type === 'tfdt' && $boxStart + 8 <= $boxEnd) {
                $version = $this->r->read($boxStart, 1);
                if ($version === null) return null;
                $wide = ord($version) === 1;
                if ($boxStart + 4 + ($wide ? 8 : 4) > $boxEnd) return null;
                $t = $this->r->read($boxStart + 4, $wide ? 8 : 4);
                if ($t === null) return null;
                $base = $wide ? unpack('J', $t)[1] : unpack('N', $t)[1];
            } elseif ($type === 'trun' && $boxStart + 8 <= $boxEnd) {
                if (++$runs > 64) return null;
                $head = $this->r->read($boxStart, 8);
                if ($head === null) return null;
                $flags = unpack('N', $head)[1] & 0xFFFFFF;
                $count = unpack('N', substr($head, 4))[1];
                if (!($flags & 0x100)) { $total += $count * $default; continue; }
                // Each sample's entry: duration, then size, flags and offset when present.
                $entry = 4 * (1 + (($flags & 0x200) ? 1 : 0) + (($flags & 0x400) ? 1 : 0) + (($flags & 0x800) ? 1 : 0));
                $at = $boxStart + 8 + (($flags & 0x01) ? 4 : 0) + (($flags & 0x04) ? 4 : 0);
                if ($count * $entry > min(262144, $boxEnd - $at)) return null;
                $table = $count > 0 ? $this->r->read($at, $count * $entry) : '';
                if ($table === null) return null;
                for ($i = 0; $i < $count; $i++) $total += unpack('N', substr($table, $i * $entry, 4))[1];
            }
        }
        return $track !== null && $base !== null && $base >= 0 && $base + $total > 0 ? [$track, $base + $total] : null;
    }

    private function fragmentDuration(int $start, int $end): ?int
    {
        $version = $this->r->read($start, 1);
        if ($version === null) return null;
        $wide = ord($version) === 1;
        if ($start + 4 + ($wide ? 8 : 4) > $end) return null;
        $bytes = $this->r->read($start + 4, $wide ? 8 : 4);
        if ($bytes === null) return null;
        $duration = $wide ? unpack('J', $bytes)[1] : unpack('N', $bytes)[1];
        return $duration > 0 && ($wide || $duration !== 0xFFFFFFFF) ? $duration : null;
    }

    /**
     * The item properties, by their one-based place in the container, of the
     * kinds this reads: ['ispe', width, height] and ['irot', quarter turns].
     */
    private function properties(int $start, int $end): array
    {
        $found = [];
        $index = 0;
        foreach ($this->boxes($start, $end) as [$type, $boxStart, $boxEnd]) {
            $index++;
            if ($type === 'ispe' && $boxStart + 12 <= $boxEnd) {
                $bytes = $this->r->read($boxStart + 4, 8);
                if ($bytes === null) continue;
                $w = unpack('N', $bytes)[1];
                $h = unpack('N', substr($bytes, 4))[1];
                if ($w > 0 && $h > 0) $found[$index] = ['ispe', $w, $h];
            } elseif ($type === 'irot' && $boxStart + 1 <= $boxEnd) {
                $byte = $this->r->read($boxStart, 1);
                if ($byte !== null) $found[$index] = ['irot', ord($byte) & 3];
            }
        }
        return $found;
    }

    /**
     * Which properties belong to which item: item id => list of one-based
     * property indexes. Read in one piece -- it is small -- and parsed with
     * every count checked against what is actually there.
     *
     * @return array<int, list<int>>
     */
    private function associations(int $start, int $end): array
    {
        $length = $end - $start;
        if ($length < 8 || $length > 262144) return [];
        $body = $this->r->read($start, $length);
        if ($body === null) return [];
        $version = ord($body[0]);
        $wideIndex = (ord($body[3]) & 1) === 1;
        $count = unpack('N', substr($body, 4, 4))[1];
        $at = 8; $map = [];
        for ($i = 0; $i < $count; $i++) {
            $idLength = $version < 1 ? 2 : 4;
            if ($at + $idLength + 1 > $length) break;
            $id = $idLength === 2 ? unpack('n', substr($body, $at, 2))[1] : unpack('N', substr($body, $at, 4))[1];
            $at += $idLength;
            $n = ord($body[$at]);
            $at++;
            $each = $wideIndex ? 2 : 1;
            if ($at + $n * $each > $length) break;
            $indexes = [];
            for ($j = 0; $j < $n; $j++) {
                $indexes[] = $wideIndex ? unpack('n', substr($body, $at, 2))[1] & 0x7FFF : ord($body[$at]) & 0x7F;
                $at += $each;
            }
            $map[$id] = $indexes;
        }
        return $map;
    }

    private static function milliseconds(int $duration, int $scale): ?int
    {
        if ($duration <= 0 || $scale <= 0) return null;
        $ms = (int)round($duration / $scale * 1000);
        return $ms > 0 && $ms <= self::MAX_DURATION_MS ? $ms : null;
    }

    private static function signed(int $value): int
    {
        return $value >= 0x80000000 ? $value - 0x100000000 : $value;
    }
}

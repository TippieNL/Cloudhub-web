<?php
declare(strict_types=1);
namespace CloudHub\Services\Media;

/**
 * Matroska and WebM: the segment's Info (timecode scale and duration) and its
 * video track's size.
 *
 * Both sit at the front of an ordinary file, before the first cluster of
 * frames, which is where reading stops. A file recorded live -- a browser's
 * MediaRecorder writes WebM this way -- may give the segment and its clusters
 * an unknown size and leave out the duration altogether; then the duration is
 * simply not known, rather than worked out by reading every cluster.
 */
final class Matroska
{
    private const EBML = 0x1A45DFA3;
    private const DOC_TYPE = 0x4282;
    private const SEGMENT = 0x18538067;
    private const INFO = 0x1549A966;
    private const TIMECODE_SCALE = 0x2AD7B1;
    private const DURATION = 0x4489;
    private const TRACKS = 0x1654AE6B;
    private const TRACK_ENTRY = 0xAE;
    private const TRACK_TYPE = 0x83;
    private const VIDEO = 0xE0;
    private const PIXEL_WIDTH = 0xB0;
    private const PIXEL_HEIGHT = 0xBA;
    private const DISPLAY_WIDTH = 0x54B0;
    private const DISPLAY_HEIGHT = 0x54BA;
    private const DISPLAY_UNIT = 0x54B2;
    private const CLUSTER = 0x1F43B675;

    /** A size of all ones: "not known", as a live recording writes it. */
    private const UNKNOWN = -1;

    private const MAX_ELEMENTS = 20000;
    private const MAX_DURATION_MS = 100 * 86400 * 1000;

    private int $elements = 0;

    public function __construct(private readonly ByteReader $r) {}

    public static function recognises(string $head): bool
    {
        return strlen($head) >= 4 && substr($head, 0, 4) === "\x1A\x45\xDF\xA3";
    }

    /** @return array{width:?int,height:?int,durationMs:?int,docType:?string} */
    public function read(): array
    {
        $result = ['width' => null, 'height' => null, 'durationMs' => null, 'docType' => null];
        $segment = null;
        foreach ($this->elements(0, $this->r->size) as [$id, $start, $end]) {
            if ($id === self::EBML) {
                foreach ($this->elements($start, $end) as [$sub, $subStart, $subEnd]) {
                    if ($sub === self::DOC_TYPE && $subEnd - $subStart <= 32) {
                        $type = $this->r->read($subStart, $subEnd - $subStart);
                        if ($type !== null) $result['docType'] = strtolower(rtrim($type, "\0"));
                    }
                }
            } elseif ($id === self::SEGMENT) {
                $segment = [$start, $end];
                break;
            }
        }
        if ($segment === null) return $result;

        $scale = 1000000; $duration = null; $info = false; $tracks = false;
        foreach ($this->elements($segment[0], $segment[1]) as [$id, $start, $end]) {
            if ($id === self::INFO) {
                $info = true;
                foreach ($this->elements($start, $end) as [$sub, $subStart, $subEnd]) {
                    if ($sub === self::TIMECODE_SCALE) $scale = $this->unsigned($subStart, $subEnd) ?: 1000000;
                    elseif ($sub === self::DURATION) $duration = $this->float($subStart, $subEnd);
                }
            } elseif ($id === self::TRACKS) {
                $tracks = true;
                $size = $this->videoSize($start, $end);
                if ($size !== null) [$result['width'], $result['height']] = $size;
            } elseif ($id === self::CLUSTER) {
                break;   // frames from here on; what describes them came first
            }
            if ($info && $tracks) break;
        }
        if ($duration !== null) {
            $ms = (int)round($duration * $scale / 1000000);
            if ($ms > 0 && $ms <= self::MAX_DURATION_MS) $result['durationMs'] = $ms;
        }
        return $result;
    }

    /** The first video track's size as shown: its display size where that is given in pixels. */
    private function videoSize(int $start, int $end): ?array
    {
        foreach ($this->elements($start, $end) as [$id, $entryStart, $entryEnd]) {
            if ($id !== self::TRACK_ENTRY) continue;
            $type = null; $pixel = [0, 0]; $display = [0, 0]; $unit = 0;
            foreach ($this->elements($entryStart, $entryEnd) as [$sub, $subStart, $subEnd]) {
                if ($sub === self::TRACK_TYPE) $type = $this->unsigned($subStart, $subEnd);
                elseif ($sub === self::VIDEO) {
                    foreach ($this->elements($subStart, $subEnd) as [$v, $vStart, $vEnd]) {
                        $value = match ($v) {
                            self::PIXEL_WIDTH, self::PIXEL_HEIGHT, self::DISPLAY_WIDTH, self::DISPLAY_HEIGHT, self::DISPLAY_UNIT => (int)$this->unsigned($vStart, $vEnd),
                            default => null,
                        };
                        if ($value === null) continue;
                        if ($v === self::PIXEL_WIDTH) $pixel[0] = $value;
                        elseif ($v === self::PIXEL_HEIGHT) $pixel[1] = $value;
                        elseif ($v === self::DISPLAY_WIDTH) $display[0] = $value;
                        elseif ($v === self::DISPLAY_HEIGHT) $display[1] = $value;
                        else $unit = $value;
                    }
                }
            }
            if ($type !== 1 || $pixel[0] <= 0 || $pixel[1] <= 0) continue;
            return $unit === 0 && $display[0] > 0 && $display[1] > 0 ? $display : $pixel;
        }
        return null;
    }

    /**
     * The elements between $start and $end, as [id, data start, data end].
     *
     * An element of unknown size runs to the end of its parent, so nothing
     * after it can be found by size: it is the last one given.
     *
     * @return \Generator<int, array{0:int,1:int,2:int}>
     */
    private function elements(int $start, int $end): \Generator
    {
        $offset = $start;
        while ($offset < $end) {
            if (++$this->elements > self::MAX_ELEMENTS) return;
            $head = $this->r->read($offset, min(12, $end - $offset));
            if ($head === null) return;
            $id = self::vint($head, 0, true, 4);
            if ($id === null) return;
            $size = self::vint($head, $id[1], false, 8);
            if ($size === null) return;
            $data = $offset + $id[1] + $size[1];
            $dataEnd = $size[0] === self::UNKNOWN ? $end : $data + $size[0];
            if ($data > $end || $dataEnd > $end) return;
            yield [$id[0], $data, $dataEnd];
            if ($size[0] === self::UNKNOWN) return;
            $offset = $dataEnd;
        }
    }

    /**
     * A variable-length integer at $at: [value, length]. An id keeps its
     * length marker, as ids are written in the specification; a size drops it,
     * and all ones means the size is not known.
     *
     * @return array{0:int,1:int}|null
     */
    private static function vint(string $bytes, int $at, bool $isId, int $maxLength): ?array
    {
        if ($at >= strlen($bytes)) return null;
        $first = ord($bytes[$at]);
        if ($first === 0) return null;
        $length = 1;
        $marker = 0x80;
        while (($first & $marker) === 0) { $marker >>= 1; $length++; }
        if ($length > $maxLength || $at + $length > strlen($bytes)) return null;
        $value = $isId ? $first : $first & ($marker - 1);
        $allOnes = ($first & ($marker - 1)) === $marker - 1;
        for ($i = 1; $i < $length; $i++) {
            $byte = ord($bytes[$at + $i]);
            $value = ($value << 8) | $byte;
            if ($byte !== 0xFF) $allOnes = false;
        }
        if (!$isId && $allOnes) $value = self::UNKNOWN;
        return [$value, $length];
    }

    private function unsigned(int $start, int $end): ?int
    {
        $length = $end - $start;
        if ($length < 1 || $length > 8) return null;
        $bytes = $this->r->read($start, $length);
        if ($bytes === null) return null;
        $value = 0;
        foreach (str_split($bytes) as $byte) $value = ($value << 8) | ord($byte);
        return $value >= 0 ? $value : null;
    }

    private function float(int $start, int $end): ?float
    {
        $length = $end - $start;
        if ($length !== 4 && $length !== 8) return null;
        $bytes = $this->r->read($start, $length);
        if ($bytes === null) return null;
        $value = $length === 4 ? unpack('G', $bytes)[1] : unpack('E', $bytes)[1];
        return is_finite($value) && $value > 0 ? (float)$value : null;
    }
}

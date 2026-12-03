<?php
declare(strict_types=1);
namespace CloudHub\Services\Media;

/**
 * AVI: the header list at the front of the file (hdrl) -- the main header's
 * frame size and frame count, and the video stream's own rate and length,
 * which give the duration exactly where the main header's frame time is
 * rounded to whole microseconds. A file over a gigabyte (OpenDML) keeps its
 * true frame count in its extended header (dmlh), which is used when present.
 */
final class Avi
{
    private const MAX_CHUNKS = 5000;
    private const MAX_DURATION_MS = 100 * 86400 * 1000;

    private int $chunks = 0;

    public function __construct(private readonly ByteReader $r) {}

    public static function recognises(string $head): bool
    {
        return strlen($head) >= 12 && substr($head, 0, 4) === 'RIFF' && substr($head, 8, 4) === 'AVI ';
    }

    /** @return array{width:?int,height:?int,durationMs:?int} */
    public function read(): array
    {
        $none = ['width' => null, 'height' => null, 'durationMs' => null];
        $riff = $this->r->read(0, 12);
        if ($riff === null || !self::recognises($riff)) return $none;
        $end = min($this->r->size, 8 + unpack('V', substr($riff, 4, 4))[1]);

        foreach ($this->chunks(12, $end) as [$id, $start, $chunkEnd]) {
            if ($id !== 'LIST' || $this->r->read($start, 4) !== 'hdrl') continue;
            return $this->headers($start + 4, $chunkEnd);
        }
        return $none;
    }

    private function headers(int $start, int $end): array
    {
        $width = 0; $height = 0; $frames = 0; $frameMicros = 0; $stream = null; $dmlFrames = 0;
        foreach ($this->chunks($start, $end) as [$id, $chunkStart, $chunkEnd]) {
            if ($id === 'avih' && $chunkEnd - $chunkStart >= 40) {
                $h = $this->r->read($chunkStart, 40);
                if ($h === null) continue;
                $v = array_values(unpack('V10', $h));
                [$frameMicros, $frames, $width, $height] = [$v[0], $v[4], $v[8], $v[9]];
            } elseif ($id === 'LIST') {
                $type = $this->r->read($chunkStart, 4);
                if ($type === 'strl' && $stream === null) $stream = $this->videoStream($chunkStart + 4, $chunkEnd);
                elseif ($type === 'odml') {
                    foreach ($this->chunks($chunkStart + 4, $chunkEnd) as [$sub, $subStart, $subEnd]) {
                        $total = $sub === 'dmlh' && $subEnd - $subStart >= 4 ? $this->r->read($subStart, 4) : null;
                        if ($total !== null) $dmlFrames = unpack('V', $total)[1];
                    }
                }
            }
        }

        $ms = null;
        if ($stream !== null && $stream['rate'] > 0 && $stream['scale'] > 0 && $stream['length'] > 0) {
            $ms = (int)round($stream['length'] * $stream['scale'] / $stream['rate'] * 1000);
        } elseif ($frameMicros > 0 && max($frames, $dmlFrames) > 0) {
            $ms = (int)round(max($frames, $dmlFrames) * $frameMicros / 1000);
        }
        if ($ms !== null && ($ms <= 0 || $ms > self::MAX_DURATION_MS)) $ms = null;

        if (($width <= 0 || $height <= 0) && $stream !== null) [$width, $height] = [$stream['width'], $stream['height']];
        $sized = $width > 0 && $height > 0 && $width <= 1000000 && $height <= 1000000;
        return ['width' => $sized ? $width : null, 'height' => $sized ? $height : null, 'durationMs' => $ms];
    }

    /** A stream list: its header (strh) if it is video, with the frame size from its format (strf). */
    private function videoStream(int $start, int $end): ?array
    {
        $stream = null;
        foreach ($this->chunks($start, $end) as [$id, $chunkStart, $chunkEnd]) {
            if ($id === 'strh' && $chunkEnd - $chunkStart >= 36) {
                $h = $this->r->read($chunkStart, 36);
                if ($h === null || substr($h, 0, 4) !== 'vids') return null;
                $stream = ['scale' => unpack('V', substr($h, 20, 4))[1], 'rate' => unpack('V', substr($h, 24, 4))[1],
                    'length' => unpack('V', substr($h, 32, 4))[1], 'width' => 0, 'height' => 0];
            } elseif ($id === 'strf' && $stream !== null && $chunkEnd - $chunkStart >= 12) {
                // BITMAPINFOHEADER: a negative height means top-down rows, not a negative picture.
                $f = $this->r->read($chunkStart + 4, 8);
                if ($f === null) continue;
                $w = unpack('V', substr($f, 0, 4))[1];
                $h = unpack('V', substr($f, 4, 4))[1];
                $stream['width'] = $w >= 0x80000000 ? 0 : $w;
                $stream['height'] = $h >= 0x80000000 ? 0x100000000 - $h : $h;
            }
        }
        return $stream;
    }

    /**
     * RIFF chunks between $start and $end, as [id, data start, data end].
     * Chunks are padded to an even length.
     *
     * @return \Generator<int, array{0:string,1:int,2:int}>
     */
    private function chunks(int $start, int $end): \Generator
    {
        $offset = $start;
        while ($offset + 8 <= $end) {
            if (++$this->chunks > self::MAX_CHUNKS) return;
            $header = $this->r->read($offset, 8);
            if ($header === null) return;
            $id = substr($header, 0, 4);
            $size = unpack('V', substr($header, 4, 4))[1];
            $data = $offset + 8;
            if ($size > $end - $data) return;
            yield [$id, $data, $data + $size];
            $offset = $data + $size + ($size & 1);
        }
    }
}

<?php
declare(strict_types=1);
namespace CloudHub\Services\Media;

/**
 * Reads a file somebody else wrote, believing nothing it says.
 *
 * Every read names an offset and a length, both checked against the file's
 * real size, and is counted against a budget: however the file's structure is
 * laid out -- honestly, badly, or to keep a parser reading for ever -- no more
 * than the budget is read from it. A read that cannot be answered in full is
 * no answer at all (null), never a short string to be misparsed.
 */
final class ByteReader
{
    private int $read = 0;

    /** @param resource $handle */
    private function __construct(private $handle, public readonly int $size, private readonly int $budget) {}

    public static function open(string $file, int $budget): ?self
    {
        $handle = @fopen($file, 'rb');
        if ($handle === false) return null;
        $stat = @fstat($handle);
        return new self($handle, is_array($stat) ? max(0, (int)$stat['size']) : 0, max(0, $budget));
    }

    public function __destruct()
    {
        if (is_resource($this->handle)) fclose($this->handle);
    }

    /** Bytes read so far. Exposed so a test can hold a parser to its budget. */
    public function bytesRead(): int { return $this->read; }

    /** Exactly $length bytes at $offset, or null: outside the file, over the budget, or a failed read. */
    public function read(int $offset, int $length): ?string
    {
        if ($offset < 0 || $length <= 0 || $offset > $this->size - $length) return null;
        if ($this->read + $length > $this->budget) return null;
        if (fseek($this->handle, $offset) !== 0) return null;
        $data = '';
        // A stream may hand back less than was asked for; ask until it is all there.
        while (strlen($data) < $length) {
            $chunk = fread($this->handle, $length - strlen($data));
            if ($chunk === false || $chunk === '') return null;
            $data .= $chunk;
        }
        $this->read += $length;
        return $data;
    }

    /** Up to $length bytes from the start, for recognising what kind of file this is. */
    public function head(int $length): string
    {
        return $this->read(0, min($length, $this->size)) ?? '';
    }
}

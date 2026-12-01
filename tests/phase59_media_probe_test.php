<?php
declare(strict_types=1);

/**
 * Media\Probe: what a photo or video is, read from its own headers.
 *
 * The fixtures in tests/fixtures/media are real files made by ffmpeg (see the
 * README there), so the MP4, MOV, fragmented MP4, WebM, MKV, AVI and AVIF
 * readers are checked against what an encoder actually writes; the photos are
 * made here with GD, and HEIC, TIFF and EXIF by hand, byte for byte. Then the
 * files nobody should trust: cut short, lying about their sizes, nested
 * without end -- each answers null where it cannot know, never throws, and
 * never reads past the budget.
 */
spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'CloudHub\\')) return;
    $file = dirname(__DIR__).'/src/'.str_replace('\\', '/', substr($class, 9)).'.php';
    if (is_file($file)) require $file;
});

use CloudHub\Services\Media\ByteReader;
use CloudHub\Services\Media\IsoBmff;
use CloudHub\Services\Media\Probe;

$fixtures = __DIR__.'/fixtures/media';
$tmp = sys_get_temp_dir().'/cloudhub-p59-'.bin2hex(random_bytes(4));
mkdir($tmp, 0775, true);
$write = static function (string $name, string $bytes) use ($tmp): string {
    file_put_contents($tmp.'/'.$name, $bytes);
    return $tmp.'/'.$name;
};
$box = static fn(string $type, string $body): string => pack('N', 8 + strlen($body)).$type.$body;
$full = static fn(string $type, int $version, int $flags, string $body): string => pack('N', 12 + strlen($body)).$type.chr($version).substr(pack('N', $flags), 1).$body;
$size = static fn(?array $r): ?string => $r === null || $r['width'] === null ? null : $r['width'].'x'.$r['height'];
$checks = [];

// --- what counts --------------------------------------------------------------
$checks['photos and videos are told apart by name, as the app does'] = Probe::kindOf('/a/b.JPG') === 'image'
    && Probe::kindOf('x.heic') === 'image' && Probe::kindOf('x.svg') === 'image' && Probe::kindOf('x.mkv') === 'video'
    && Probe::kindOf('x.m2ts') === 'video' && Probe::kindOf('x.txt') === null && Probe::kindOf('noext') === null;
$checks['and anything else is not described at all'] = Probe::inspect($write('notes.txt', 'hello')) === null;

// --- real videos ------------------------------------------------------------------
$v = static fn(string $name): ?array => Probe::inspect($fixtures.'/'.$name);
$rot = $v('rot90.mp4');
$checks['MP4: length to the millisecond'] = ($rot['durationMs'] ?? null) === 2520 && $rot['mimeType'] === 'video/mp4' && $rot['mediaType'] === 'video';
$checks['MP4: stored 320x240 and turned a quarter, so shown 240x320'] = $size($rot) === '240x320';
$checks['MOV'] = $size($v('clip.mov')) === '160x120' && $v('clip.mov')['durationMs'] === 2000 && $v('clip.mov')['mimeType'] === 'video/quicktime';
$checks['fragmented MP4 (OBS, MediaRecorder): length from the last fragment'] = $size($v('frag.mp4')) === '160x120' && $v('frag.mp4')['durationMs'] === 2000;
$checks['WebM'] = $size($v('clip.webm')) === '160x120' && $v('clip.webm')['durationMs'] === 2000 && $v('clip.webm')['mimeType'] === 'video/webm';
$checks['MKV'] = $size($v('clip.mkv')) === '160x120' && $v('clip.mkv')['durationMs'] === 2000 && $v('clip.mkv')['mimeType'] === 'video/x-matroska';
$checks['AVI'] = $size($v('clip.avi')) === '160x120' && $v('clip.avi')['durationMs'] === 2000 && $v('clip.avi')['mimeType'] === 'video/x-msvideo';
$avif = $v('still.avif');
$checks['AVIF: a photo, from its primary item, with no duration'] = $size($avif) === '400x300' && $avif['mimeType'] === 'image/avif'
    && $avif['mediaType'] === 'image' && $avif['durationMs'] === null;
$checks['the reader follows the bytes, not the name: a WebM saved as .mp4'] =
    $size(Probe::inspect($write('really-webm.mp4', (string)file_get_contents($fixtures.'/clip.webm')))) === '160x120';

// --- photos ----------------------------------------------------------------------------
$gd = static function (string $format, int $w, int $h): string {
    $im = imagecreatetruecolor($w, $h);
    ob_start();
    match ($format) { 'jpeg' => imagejpeg($im), 'png' => imagepng($im), 'gif' => imagegif($im), 'webp' => imagewebp($im), 'bmp' => imagebmp($im) };
    return (string)ob_get_clean();
};
/** A little- or big-endian TIFF directory: [tag, value] pairs as SHORTs. */
$tiff = static function (bool $little, array $entries): string {
    $s = $little ? 'v' : 'n'; $l = $little ? 'V' : 'N';
    $out = ($little ? 'II' : 'MM').pack($s, 42).pack($l, 8).pack($s, count($entries));
    foreach ($entries as [$tag, $value]) $out .= pack($s, $tag).pack($s, 3).pack($l, 1).pack($s, $value)."\0\0";
    return $out.pack($l, 0);
};
$exifJpeg = static function (int $orientation, bool $little = true) use ($gd, $tiff): string {
    $app1 = "Exif\0\0".$tiff($little, [[0x0112, $orientation]]);
    return "\xFF\xD8\xFF\xE1".pack('n', strlen($app1) + 2).$app1.substr($gd('jpeg', 400, 300), 2);
};
$checks['JPEG'] = $size(Probe::inspect($write('a.jpg', $gd('jpeg', 400, 300)))) === '400x300';
$checks['JPEG on its side (EXIF 6) is shown 300x400'] = $size(Probe::inspect($write('six.jpg', $exifJpeg(6)))) === '300x400';
$checks['and so is 8, in big-endian EXIF'] = $size(Probe::inspect($write('eight.jpg', $exifJpeg(8, false)))) === '300x400';
$checks['upside down (3) keeps its shape'] = $size(Probe::inspect($write('three.jpg', $exifJpeg(3)))) === '400x300';
$checks['an orientation that is not one is ignored'] = $size(Probe::inspect($write('nine.jpg', $exifJpeg(9)))) === '400x300';
$checks['PNG, GIF, WebP and BMP'] = $size(Probe::inspect($write('a.png', $gd('png', 31, 17)))) === '31x17'
    && $size(Probe::inspect($write('a.gif', $gd('gif', 31, 17)))) === '31x17'
    && $size(Probe::inspect($write('a.webp', $gd('webp', 31, 17)))) === '31x17'
    && $size(Probe::inspect($write('a.bmp', $gd('bmp', 31, 17)))) === '31x17';
$checks['the MIME type is what the bytes are: a PNG named .jpg'] = (Probe::inspect($write('png.jpg', $gd('png', 5, 5)))['mimeType'] ?? '') === 'image/png';
$checks['TIFF, turned by its own orientation'] = $size(Probe::inspect($write('a.tiff', $tiff(true, [[0x100, 40], [0x101, 30], [0x112, 6]])))) === '30x40';

// HEIC: ftyp, then meta holding the primary item (pitm) and its properties --
// a 4000x3000 extent and a quarter turn -- tied to it by ipma.
$heic = static function (bool $withPrimary, bool $turned) use ($box, $full): string {
    $ipco = $box('ipco', $full('ispe', 0, 0, pack('NN', 512, 512)).$full('ispe', 0, 0, pack('NN', 4000, 3000)).$box('irot', chr($turned ? 1 : 0)));
    $ipma = $full('ipma', 0, 0, pack('N', 2).pack('n', 1).chr(2).chr(0x82).chr(0x03).pack('n', 2).chr(1).chr(0x81));
    $meta = $full('meta', 0, 0, $full('hdlr', 0, 0, "\0\0\0\0pict".str_repeat("\0", 13))
        .($withPrimary ? $full('pitm', 0, 0, pack('n', 1)) : '').$box('iprp', $ipco.$ipma));
    return $box('ftyp', 'heic'.pack('N', 0).'mif1heic').$meta;
};
$h = Probe::inspect($write('photo.heic', $heic(true, true)));
$checks['HEIC: the primary item\'s extent, turned by its rotation'] = $size($h) === '3000x4000' && ($h['mimeType'] ?? '') === 'image/heic';
$checks['HEIC unturned'] = $size(Probe::inspect($write('flat.heic', $heic(true, false)))) === '4000x3000';
$checks['HEIC with no primary item: the largest extent'] = $size(Probe::inspect($write('noprimary.heic', $heic(false, false)))) === '4000x3000';

// SVG, read as text: never parsed as XML, so nothing in it is fetched.
$svg = static fn(string $tag): ?string => $size(Probe::inspect($write('s'.bin2hex(random_bytes(3)).'.svg', '<?xml version="1.0"?><!DOCTYPE svg><!-- x -->'.$tag.'</svg>')));
$checks['SVG width and height, in pixels and in other units'] = $svg('<svg width="120px" height="80" stroke-width="5">') === '120x80'
    && $svg("<svg width='1in' height='2.54cm'>") === '96x96';
$checks['SVG viewBox, and one side scaled by it'] = $svg('<svg viewBox="0 0 640 360">') === '640x360'
    && $svg('<svg width="320" viewBox="0,0,640,360">') === '320x180';
$checks['SVG with only relative sizes has none'] = $svg('<svg width="100%" height="100%">') === null
    && (Probe::inspect($write('none.svg', '<svg width="100%"></svg>'))['mimeType'] ?? '') === 'image/svg+xml';
$checks['an external entity in an SVG is never resolved'] = $svg('<!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]><svg width="10" height="10">&x;') === '10x10';

// --- files nobody should trust ------------------------------------------------------
$quiet = static function (string $name, string $bytes) use ($write): array {
    $file = $write($name, $bytes);
    set_error_handler(static function (int $no, string $msg) { throw new ErrorException($msg, 0, $no); });
    try {
        $r = Probe::inspect($file);
        return ['ok' => true, 'r' => $r];
    } catch (Throwable $e) {
        return ['ok' => false, 'r' => $e->getMessage()];
    } finally {
        restore_error_handler();
    }
};
$empty = $quiet('empty.mp4', '');
$checks['an empty video is a video with nothing known'] = $empty['ok'] && $empty['r']['mediaType'] === 'video' && $empty['r']['width'] === null && $empty['r']['durationMs'] === null;
$cut = $quiet('cut.mp4', substr((string)file_get_contents($fixtures.'/rot90.mp4'), 0, 900));
$checks['an MP4 cut short: no warnings, no guesses'] = $cut['ok'] && $cut['r']['durationMs'] === null;
$liar = $quiet('liar.mp4', $box('ftyp', 'isom'.pack('N', 0)).pack('N', 1).'moov'.pack('J', PHP_INT_MAX).str_repeat("\0", 64));
$checks['a box claiming to be larger than the file is not believed'] = $liar['ok'] && $liar['r']['durationMs'] === null;
$negative = $quiet('negative.mp4', $box('ftyp', 'isom'.pack('N', 0)).pack('N', 1).'moov'."\xFF\xFF\xFF\xFF\xFF\xFF\xFF\xF0".str_repeat("\0", 64));
$checks['nor one whose 64-bit size is negative'] = $negative['ok'] && $negative['r']['durationMs'] === null;
$deep = 'x';
for ($i = 0; $i < 400; $i++) $deep = $box('trak', $deep);
$nested = $quiet('nested.mp4', $box('ftyp', 'isom'.pack('N', 0)).$box('moov', $deep));
$checks['boxes nested four hundred deep end quietly'] = $nested['ok'];
$many = $box('ftyp', 'isom'.pack('N', 0)).str_repeat($box('free', ''), 60000);
$reader = ByteReader::open($write('many.mp4', $many), Probe::READ_BUDGET);
$t = microtime(true);
(new IsoBmff($reader))->video();
$checks['sixty thousand empty boxes: a bounded walk, within the budget'] = microtime(true) - $t < 2.0 && $reader->bytesRead() <= Probe::READ_BUDGET;
$ebml = $quiet('broken.webm', "\x1A\x45\xDF\xA3\x01\xFF\xFF\xFF\xFF\xFF\xFF\xFF".str_repeat("\x00", 32));
$checks['Matroska with a broken header'] = $ebml['ok'] && $ebml['r']['durationMs'] === null;
$riff = $quiet('broken.avi', 'RIFF'.pack('V', 0xFFFFFFF0).'AVI LIST'.pack('V', 0x7FFFFFFF).'hdrl');
$checks['AVI whose lists claim the world'] = $riff['ok'] && $riff['r']['width'] === null;
$jpeg = $quiet('loop.jpg', "\xFF\xD8".str_repeat("\xFF\xE2\x00\x02", 5000)."\xFF\xD9");
$checks['a JPEG of empty segments'] = $jpeg['ok'] && $jpeg['r']['width'] === null;
$huge = $quiet('huge.tiff', "II\x2A\x00\x08\x00\x00\x00\xFF\xFF".str_repeat("\x00", 24));
$checks['a TIFF directory claiming 65535 entries'] = $huge['ok'];
$gone = Probe::inspect($tmp.'/not-there.jpg');
$checks['a file that is not there is described by its name only'] = $gone !== null && $gone['width'] === null && $gone['mimeType'] === 'image/jpeg';

array_map('unlink', glob($tmp.'/*') ?: []);
@rmdir($tmp);

$bad = false;
foreach ($checks as $name => $ok) { echo ($ok ? '[PASS] ' : '[FAIL] ').$name.PHP_EOL; $bad = $bad || !$ok; }
exit($bad ? 1 : 0);

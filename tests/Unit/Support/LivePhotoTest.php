<?php

namespace Tests\Unit\Support;

use App\Support\LivePhoto;
use PHPUnit\Framework\TestCase;

class LivePhotoTest extends TestCase
{
    private const ID = '0A1B2C3D-1111-2222-3333-444455556666';

    /** Apple MakerNote: header, version, byte order, an IFD; offsets from the note start. */
    public static function makerNote(string $contentId, string $order = 'MM'): string
    {
        $u16 = fn (int $v): string => pack($order === 'MM' ? 'n' : 'v', $v);
        $u32 = fn (int $v): string => pack($order === 'MM' ? 'N' : 'V', $v);
        $value = $contentId."\0";

        return "Apple iOS\0".$u16(1).$order.$u16(2)
            .$u16(0x0001).$u16(9).$u32(1).$u32(14)
            .$u16(0x0011).$u16(2).$u32(strlen($value)).$u32(16 + 24 + 4)
            .$u32(0).$value;
    }

    /** A JPEG-ish byte string with Exif before the MakerNote and image data after it. */
    public static function still(string $contentId): string
    {
        return "\xFF\xD8\xFF\xE1".str_repeat("\x00", 40).self::makerNote($contentId).str_repeat("\x55", 4096)."\xFF\xD9";
    }

    private static function box(string $type, string ...$content): string
    {
        $body = implode('', $content);

        return pack('N', strlen($body) + 8).$type.$body;
    }

    /** A movie with an iPhone-layout content identifier and the given duration. */
    public static function clip(?string $contentId, float $seconds, int $mdatBytes = 64): string
    {
        $mvhd = self::box('mvhd', "\0\0\0\0".pack('N4', 0, 0, 600, (int) round($seconds * 600)).str_repeat("\0", 80));
        $moov = [$mvhd];
        if ($contentId !== null) {
            $key = fn (string $name): string => pack('N', strlen($name) + 8).'mdta'.$name;
            $keys = self::box('keys', pack('N2', 0, 2), $key('com.apple.quicktime.make'), $key('com.apple.quicktime.content.identifier'));
            $item = fn (int $index, string $text): string => pack('N', 8 + 16 + strlen($text)).pack('N', $index).self::box('data', pack('N2', 1, 0).$text);
            $moov[] = self::box('meta', self::box('hdlr', str_repeat("\0", 25)), $keys, self::box('ilst', $item(1, 'Apple'), $item(2, $contentId)));
        }

        return self::box('ftyp', 'qt  '.pack('N', 0)).self::box('mdat', str_repeat("\0", $mdatBytes)).self::box('moov', ...$moov);
    }

    /** @return array{content_id: ?string, duration_seconds: ?float}|null */
    private function info(string $bytes): ?array
    {
        return LivePhoto::clipInfo(fn (int $offset, int $length): string => substr($bytes, $offset, $length), strlen($bytes));
    }

    public function test_the_still_identifier_is_read_from_the_maker_note_wherever_it_sits(): void
    {
        $this->assertSame(self::ID, LivePhoto::stillContentId(self::still(strtolower(self::ID))));
        $this->assertSame(self::ID, LivePhoto::stillContentId(self::still(self::ID).'trailing'));
        $this->assertSame(self::ID, LivePhoto::stillContentId("\xFF\xD8".self::makerNote(self::ID, 'II')));
        $this->assertNull(LivePhoto::stillContentId("\xFF\xD8\xFF\xD9"));
        $this->assertNull(LivePhoto::stillContentId(self::still('not-a-uuid')));
        $this->assertNull(LivePhoto::stillContentId(substr(self::makerNote(self::ID), 0, 30)));
    }

    public function test_the_clip_identifier_and_duration_come_from_moov_only(): void
    {
        $this->assertSame(['content_id' => self::ID, 'duration_seconds' => 2.5], $this->info(self::clip(self::ID, 2.5)));
        $this->assertSame(['content_id' => null, 'duration_seconds' => 30.0], $this->info(self::clip(null, 30)));
        $this->assertNull($this->info('not a movie at all'));

        // The media data is skipped by its header, never read.
        $reads = [];
        $bytes = self::clip(self::ID, 2, mdatBytes: 1_000_000);
        LivePhoto::clipInfo(function (int $offset, int $length) use ($bytes, &$reads): string {
            $reads[] = $length;

            return substr($bytes, $offset, $length);
        }, strlen($bytes));
        $this->assertLessThan(1_000_000, array_sum($reads));
    }

    public function test_a_movie_written_by_ffmpeg_with_the_quicktime_key(): void
    {
        $this->assertSame(['content_id' => self::ID, 'duration_seconds' => 2.0], $this->info((string) file_get_contents(__DIR__.'/../../Fixtures/media/ffmpeg-live-clip.mov')));
    }

    public function test_live_clips_are_short(): void
    {
        $this->assertTrue(LivePhoto::isShortEnough(2.9));
        $this->assertTrue(LivePhoto::isShortEnough(5.2));
        $this->assertFalse(LivePhoto::isShortEnough(6.0));
        $this->assertFalse(LivePhoto::isShortEnough(null));
        $this->assertFalse(LivePhoto::isShortEnough(0.0));
    }
}

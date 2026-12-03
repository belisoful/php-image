<?php

use Belisoful\Image\Photoshop8BIM;

class Photoshop8BIMTest extends PHPUnit\Framework\TestCase
{
	public function testIsPhotoshop_String()
	{
		$data = null;
		self::assertFalse(Photoshop8BIM::isPhotoshop($data));
		$data = false;
		self::assertFalse(Photoshop8BIM::isPhotoshop($data));

		$data = "AdobeIllustrator";
		self::assertFalse(Photoshop8BIM::isPhotoshop($data));
		$data = "Photoshop 3.0\0";
		self::assertTrue(Photoshop8BIM::isPhotoshop($data));
	}

	public function testIsPhotoshop_Stream()
	{
		$mem = fopen('php://memory', 'w+b');
		fwrite($mem, "AdobePhotoshop 3.0\0");
		rewind($mem);

		self::assertFalse(Photoshop8BIM::isPhotoshop($mem));
		self::assertEquals(0, ftell($mem));
		fread($mem, 5);
		self::assertTrue(Photoshop8BIM::isPhotoshop($mem));
		self::assertEquals(5, ftell($mem));
		fclose($mem);
	}

	public function testAStreamThatDoesNotSeekIsNotAskedTo()
	{
		// The bytes looked at cannot be given back to a socket or a pipe, and asking was
		// a warning from PHP: the look is refused before a byte is taken, and a reading
		// that finds no payload leaves such a stream where it stopped.
		if (!defined('STREAM_PF_UNIX')) {
			self::markTestSkipped('No socket pair to stand in for a stream that does not seek.');
		}
		$pair = static function (string $bytes): mixed {
			[$near, $far] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
			fwrite($far, $bytes);
			fclose($far);
			return $near;
		};
		set_error_handler(static function (int $severity, string $message): never {
			throw new \ErrorException($message, 0, $severity);
		});
		try {
			$stream = $pair("Photoshop 3.0\0");
			try {
				Photoshop8BIM::isPhotoshop($stream);
				self::fail('a stream that does not seek was looked at');
			} catch (\InvalidArgumentException $e) {
				self::assertSame('Photoshop8BIM cannot look at the start of a stream that does not seek.', $e->getMessage());
			}
			self::assertSame("Photoshop 3.0\0", stream_get_contents($stream), 'nothing was taken from it');
			fclose($stream);

			$stream = $pair("Photoshop 3.0\08BIM\x04\x04\0\0\0\0\0\3XYZ");
			self::assertSame(3, Photoshop8BIM::iptcDecode($stream));
			self::assertSame('XYZ', stream_get_contents($stream));
			fclose($stream);

			$stream = $pair("Photoshop 3.0\08BIM\x04\x05\0\0\0\0\0\3XYZ");
			self::assertFalse(Photoshop8BIM::iptcDecode($stream));
			self::assertSame("\0\0\0\0\0\3XYZ", stream_get_contents($stream), 'left where the reading stopped');
			fclose($stream);
		} finally {
			restore_error_handler();
		}
	}

	public function testIsPhotoshop_NotAStringOrStream()
	{
		$data = 42;
		self::expectException(\InvalidArgumentException::class);
		self::expectExceptionMessage('Photoshop8BIM expects a string or a stream resource.');
		Photoshop8BIM::isPhotoshop($data);
	}

	public function testIPTCEncode()
	{
		$data = '';
		self::assertEquals("Photoshop 3.0\08BIM\x04\x04\0\0\0\0\0\0", Photoshop8BIM::iptcEncode($data));

		$data = 'X';
		self::assertEquals("Photoshop 3.0\08BIM\x04\x04A\0\0\0\0\1X", Photoshop8BIM::iptcEncode($data, 'A'));

		$data = 'XY';
		self::assertEquals("Photoshop 3.0\08BIM\x04\x04AB\0\0\0\0\0\2XY", Photoshop8BIM::iptcEncode($data, 'AB'));

		$data = 'XYZ';
		self::assertEquals("Photoshop 3.0\08BIM\x04\x04ABC\0\0\0\0\3XYZ", Photoshop8BIM::iptcEncode($data, 'ABC'));
	}

	public function testIPTCDecode_String()
	{
		$data = "Photo";
		self::assertNull(Photoshop8BIM::iptcDecode($data));

		$data = "Photoshop 3.0\07BIM";
		self::assertFalse(Photoshop8BIM::iptcDecode($data));

		$data = "Photoshop 3.0\08BIM";
		self::assertFalse(Photoshop8BIM::iptcDecode($data));

		$data = "Photoshop 3.0abcdefghijklmnopqrstuvwxyz\08BIM\x04\x04\0\0\0\0\0\0";
		;
		self::assertFalse(Photoshop8BIM::iptcDecode($data));

		$data = "Photoshop 3.0\08BIM\x04\x04\0\0\0";
		self::assertFalse(Photoshop8BIM::iptcDecode($data));


		$data = "Photoshop 3.0\08BIM\x04\x04\0\0\0\0\0\0";
		self::assertEquals(0, Photoshop8BIM::iptcDecode($data));
		self::assertEquals('', $data);

		$data = "Photoshop 3.0\08BIM\x04\x04A\0\0\0\0\1X";
		self::assertEquals(1, Photoshop8BIM::iptcDecode($data));
		self::assertEquals('X', $data);

		$data = "Photoshop 3.0\08BIM\x04\x04AB\0\0\0\0\0\2XY";
		self::assertEquals(2, Photoshop8BIM::iptcDecode($data));
		self::assertEquals('XY', $data);

		$data = "Photoshop 3.0\08BIM\x04\x04ABC\0\0\0\0\3XYZ";
		self::assertEquals(3, Photoshop8BIM::iptcDecode($data));
		self::assertEquals('XYZ', $data);
	}

	public function testIPTCDecode_StringUnterminatedName()
	{
		// The resource name is never terminated.
		$data = "Photoshop 3.0\08BIM\x04\x04" . str_repeat('N', 300);
		self::assertFalse(Photoshop8BIM::iptcDecode($data));

		// The name terminates, but only past the 256-byte name limit.
		$data = "Photoshop 3.0\08BIM\x04\x04" . str_repeat('N', 300) . "\0\0\0\0\0";
		self::assertFalse(Photoshop8BIM::iptcDecode($data));
	}

	protected static function putDataInStream(mixed $stream, string $data)
	{
		rewind($stream);
		ftruncate($stream, 0);
		fwrite($stream, $data);
		rewind($stream);
	}

	public function testIPTCDecode_Stream()
	{
		$mem = fopen('php://memory', 'w+b');

		self::putDataInStream($mem, "Photo");
		self::assertFalse(Photoshop8BIM::iptcDecode($mem));
		self::assertEquals(0, ftell($mem));

		self::putDataInStream($mem, "Photoshop 3.0abcdefghijklmnopqrstuvwxyz\08BIM\x04\x04\0\0\0\0\0\0");
		self::assertFalse(Photoshop8BIM::iptcDecode($mem));
		self::assertEquals(0, ftell($mem));

		self::putDataInStream($mem, "Photoshop 3.0\07BIM");
		self::assertFalse(Photoshop8BIM::iptcDecode($mem));
		self::assertEquals(0, ftell($mem));

		self::putDataInStream($mem, "Photoshop 3.0\08BIM");
		self::assertFalse(Photoshop8BIM::iptcDecode($mem));
		self::assertEquals(0, ftell($mem));

		self::putDataInStream($mem, "Photoshop 3.0\08BIM\x04\x04\0\0\0");
		self::assertFalse(Photoshop8BIM::iptcDecode($mem));
		self::assertEquals(0, ftell($mem));


		self::putDataInStream($mem, "Photoshop 3.0\08BIM\x04\x04\0\0\0\0\0\0");
		self::assertEquals(0, Photoshop8BIM::iptcDecode($mem));
		self::assertEquals(26, ftell($mem));

		self::putDataInStream($mem, "Photoshop 3.0\08BIM\x04\x04A\0\0\0\0\1X");
		self::assertEquals(1, $size = Photoshop8BIM::iptcDecode($mem));
		self::assertEquals(26, ftell($mem));
		self::assertEquals('X', fread($mem, $size));

		self::putDataInStream($mem, "Photoshop 3.0\08BIM\x04\x04AB\0\0\0\0\0\2XY");
		self::assertEquals(2, $size = Photoshop8BIM::iptcDecode($mem));
		self::assertEquals(28, ftell($mem));
		self::assertEquals('XY', fread($mem, $size));

		self::putDataInStream($mem, "Photoshop 3.0\08BIM\x04\x04\0\0\0\0\0\3XYZ");
		self::assertEquals(3, $size = Photoshop8BIM::iptcDecode($mem));
		self::assertEquals(26, ftell($mem));
		self::assertEquals('XYZ', fread($mem, $size));

		self::putDataInStream($mem, "Photoshop 3.0\08BIM\x04\x04ABC\0\0\0\0\3XYZ");
		self::assertEquals(3, $size = Photoshop8BIM::iptcDecode($mem));
		self::assertEquals(28, ftell($mem));
		self::assertEquals('XYZ', fread($mem, $size));

		fclose($mem);
	}

	public function testIPTCDecode_StreamMalformedName()
	{
		$mem = fopen('php://memory', 'w+b');

		// A resource name running past the 256-byte limit leaves the stream where it was.
		self::putDataInStream($mem, "Photoshop 3.0\08BIM\x04\x04" . str_repeat('N', 300) . "\0\0\0\0\0");
		self::assertFalse(Photoshop8BIM::iptcDecode($mem));
		self::assertEquals(0, ftell($mem));

		// The pad byte after the odd-length empty name is missing.
		self::putDataInStream($mem, "Photoshop 3.0\08BIM\x04\x04\0");
		self::assertFalse(Photoshop8BIM::iptcDecode($mem));
		self::assertEquals(0, ftell($mem));

		fclose($mem);
	}
}

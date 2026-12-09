<?php

use Belisoful\Image\Compression\PackBitsCompressor;

class PackBitsCompressorTest extends PHPUnit\Framework\TestCase
{
	public function testEmpty()
	{
		self::assertSame('', PackBitsCompressor::compress(''));
		self::assertSame('', PackBitsCompressor::decompress(''));
	}

	public function testKnownRepeat()
	{
		// 3x 'A' -> header (257-3)=254 then 'A'
		self::assertSame(chr(254) . 'A', PackBitsCompressor::compress('AAA'));
		self::assertSame('AAA', PackBitsCompressor::decompress(chr(254) . 'A'));
	}

	public function testKnownLiteral()
	{
		self::assertSame(chr(2) . 'ABC', PackBitsCompressor::compress('ABC'));
		self::assertSame('ABC', PackBitsCompressor::decompress(chr(2) . 'ABC'));
	}

	public function testNoOpHeaderSkipped()
	{
		self::assertSame('', PackBitsCompressor::decompress(chr(128)));
	}

	public function testRoundTripMixed()
	{
		$data = 'AAAAABCDEEEEEEFG' . str_repeat('Z', 300) . PseudoRandomBytes::bytes(500, 'packbits-1');
		self::assertSame($data, PackBitsCompressor::decompress(PackBitsCompressor::compress($data)));
	}

	public function testRoundTripAllBytes()
	{
		$data = '';
		for ($i = 0; $i < 256; $i++) {
			$data .= str_repeat(chr($i), $i % 5 + 1);
		}
		self::assertSame($data, PackBitsCompressor::decompress(PackBitsCompressor::compress($data)));
	}

	public function testRunLongerThanMaxSplits()
	{
		$data = str_repeat('Q', 300);   // > 128, must split into multiple repeat packets
		self::assertSame($data, PackBitsCompressor::decompress(PackBitsCompressor::compress($data)));
	}

	public function testDecompressRefusesWhatDecodesPastItsMaximum()
	{
		// The compressor contract: a positive maximum bounds the result and more throws;
		// zero or less is no limit.  A length a format states is decompressUpTo()'s, which cuts.
		$text = 'abc' . str_repeat('Z', 40) . 'defg';
		$data = PackBitsCompressor::compress($text);
		self::assertSame($text, PackBitsCompressor::decompress($data));
		self::assertSame($text, PackBitsCompressor::decompress($data, -1));
		self::assertSame($text, PackBitsCompressor::decompress($data, strlen($text)));
		self::assertSame('abcZZ', PackBitsCompressor::decompressUpTo($data, 5));
		self::assertSame('', PackBitsCompressor::decompressUpTo($data, -1));
		$this->expectException(\UnexpectedValueException::class);
		$this->expectExceptionMessage('PackBits data decodes to more than the 46 bytes it may.');
		PackBitsCompressor::decompress($data, strlen($text) - 1);
	}

	public function testMeasureFindsWhereTheDecodingOfALengthStops()
	{
		// PackBits has no code to end it: the data a strip is decoded from ends with the
		// packet that completes its rows, and what follows is read by no decoder.
		$text = 'abc' . str_repeat('Z', 40) . 'defg';
		$data = PackBitsCompressor::compress($text);
		$length = strlen($text);
		self::assertSame(strlen($data), PackBitsCompressor::measure($data, $length));
		self::assertSame(strlen($data), PackBitsCompressor::measure($data . 'SECRET-after', $length));
		self::assertSame(strlen($data), PackBitsCompressor::measure($data, $length + 100), 'data that runs out is all used');
		$used = PackBitsCompressor::measure($data, 5);
		self::assertLessThan(strlen($data), $used);
		self::assertSame('abcZZ', PackBitsCompressor::decompressUpTo(substr($data, 0, $used), 5));
		self::assertSame(0, PackBitsCompressor::measure($data, 0));
		// The header that stands for nothing is gone past, and a packet cut short is used
		// as far as it goes.
		self::assertSame(4, PackBitsCompressor::measure("\x80\x80\x00a" . 'SECRET', 1));
		self::assertSame(3, PackBitsCompressor::measure("\x05ab", 6));
		self::assertSame(1, PackBitsCompressor::measure("\xFE", 3));
	}

	public function testALiteralPacketIsMeasuredToTheBytesItGivesAndCutToStateThem()
	{
		// A literal packet that completes the rows can carry up to 127 bytes past them.
		// It was measured whole, and those bytes were kept as picture data.
		$data = "\x01ab" . "\x09cdSECRET-X";   // two bytes, then ten of which two are rows
		self::assertSame(6, PackBitsCompressor::measure($data, 4));
		self::assertSame(6, PackBitsCompressor::measure($data . 'more', 4));
		// Cut there, the packet states the two bytes it keeps: left stating ten it was
		// data that ends early, which libtiff gives up on before its bytes.
		$cut = PackBitsCompressor::cut($data, 6);
		self::assertSame("\x01ab\x01cd", $cut);
		self::assertSame('abcd', PackBitsCompressor::decompress($cut));
		// A repeat, a header that stands for nothing and a whole literal are left as they are.
		self::assertSame("\xFDz\x80\x00q", PackBitsCompressor::cut("\xFDz\x80\x00qSECRET", 5));
		self::assertSame('', PackBitsCompressor::cut($data, 0));
		self::assertSame('', PackBitsCompressor::cut($data, -1));
		// A cut that leaves a literal its header alone has nothing to state.
		self::assertSame("\x01ab\x09", PackBitsCompressor::cut($data, 4));
	}
}

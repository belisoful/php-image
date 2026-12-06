<?php

use Belisoful\Image\Util\BitWriter;

/**
 * Unit tests for {@see \Belisoful\Image\Util\BitWriter}, the string-backed bit writer
 * behind the CCITT fax encoder.  Fields are unsigned and most-significant-bit first.
 */
class BitIOTest extends PHPUnit\Framework\TestCase
{
	public function testFieldsAreWrittenAcrossByteBoundaries()
	{
		$w = new BitWriter();
		$w->writeBits(0xA, 4);
		$w->writeBits(0xBCD, 12);
		self::assertSame("\xAB\xCD", $w->getBytes());
	}

	public function testWholeBytesAreWrittenAsTheyAre()
	{
		$w = new BitWriter();
		foreach ([0x00, 0x7F, 0x80, 0xFF] as $byte) {
			$w->writeBits($byte, 8);
		}
		self::assertSame("\x00\x7F\x80\xFF", $w->getBytes());
	}

	public function testAWideFieldIsWrittenMostSignificantByteFirst()
	{
		$w = new BitWriter();
		$w->writeBits(0x0123456789ABCDEF, 64);
		self::assertSame("\x01\x23\x45\x67\x89\xAB\xCD\xEF", $w->getBytes());
	}

	public function testAFullWidthFieldWithItsTopBitSetIsWrittenAsItsBitPattern()
	{
		// PHP has no unsigned int, so a full-width field with the top bit set is a
		// negative number, and is written as the bits it holds.
		$w = new BitWriter();
		$w->writeBits(-1, 64);
		self::assertSame(str_repeat("\xFF", 8), $w->getBytes());
	}

	public function testOnlyTheLowBitsOfAValueAreWritten()
	{
		$w = new BitWriter();
		$w->writeBits(0xFF, 4);     // truncated to 0xF
		$w->writeBits(-1, 4);       // two's-complement low bits, also 0xF
		self::assertSame("\xFF", $w->getBytes());
	}

	public function testZeroWidthIsANoOp()
	{
		$w = new BitWriter();
		$w->writeBits(0xFF, 0);
		self::assertSame('', $w->getBytes());
		self::assertSame(0, $w->getCurrentBitIndex());
	}

	public function testFlushPadsTheTrailingByteWithZeros()
	{
		$w = new BitWriter();
		$w->writeBits(0b101, 3);
		self::assertSame('', $w->getBytes(), 'Pending bits are not emitted until flushed.');
		self::assertSame(1, $w->flush());
		self::assertSame(chr(0b10100000), $w->getBytes());
		self::assertSame(8, $w->getCurrentBitIndex(), 'The padding counts toward the bit index.');
		self::assertSame(0, $w->flush(), 'A second flush has nothing pending.');
	}

	public function testWriterAlign()
	{
		$w = new BitWriter();
		$w->writeBits(0b1, 1);
		$w->align();
		self::assertSame(8, $w->getCurrentBitIndex());
		self::assertSame(chr(0b10000000), $w->getBytes());

		$w->align();
		self::assertSame(8, $w->getCurrentBitIndex(), 'Already on the boundary writes nothing.');

		$w->align(0);
		self::assertSame(8, $w->getCurrentBitIndex(), 'An alignment below 1 writes nothing.');
	}

	public function testWriterAlignToAWideBoundary()
	{
		$w = new BitWriter();
		$w->writeBits(0b1, 1);
		$w->align(128);   // wider than one pass, so the loop runs more than once
		self::assertSame(128, $w->getCurrentBitIndex());
		self::assertSame(16, strlen($w->getBytes()));
	}

	/**
	 * @dataProvider badWidthProvider
	 * @param int $numBits
	 */
	public function testWriterRejectsAnOutOfRangeWidth(int $numBits)
	{
		self::expectException(\InvalidArgumentException::class);
		(new BitWriter())->writeBits(0, $numBits);
	}

	public static function badWidthProvider(): array
	{
		return [
			'negative' => [-1],
			'wider than the platform integer' => [PHP_INT_SIZE * 8 + 1],
		];
	}
}

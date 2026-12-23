<?php

use Belisoful\Image\GIF\GIFBlockType;
use Belisoful\Image\GIF\GIFExtension;
use Belisoful\Image\GIFImage;

/**
 * Unit tests for what {@see GIFExtension} knows of a chain of data sub-blocks: where a
 * reader that goes by their lengths alone ends it, whether a payload written without
 * them is read back as it is, and how a chain is cut to a length of its data.
 */
class GIFExtensionTest extends PHPUnit\Framework\TestCase
{
	public function testAChainEndsAtItsZeroLengthBlock()
	{
		// Two sub-blocks of three and one bytes, then the terminator, then what follows.
		$bytes = "\x03abc\x01d\x00\x2c";
		self::assertSame(7, GIFExtension::chainEnd($bytes));
		// From the second sub-block the walk comes to the same end,
		self::assertSame(7, GIFExtension::chainEnd($bytes, 4));
		// and from inside the first it is another chain: 'a' is 97, and the bytes end first.
		self::assertNull(GIFExtension::chainEnd($bytes, 1));

		self::assertSame(1, GIFExtension::chainEnd("\x00"));
		self::assertNull(GIFExtension::chainEnd(''));
		self::assertNull(GIFExtension::chainEnd("\x05ab"), 'a sub-block cut short has no end');
		self::assertNull(GIFExtension::chainEnd("\x02ab"), 'a chain with no terminator has no end');
	}

	public function testTheWalkThroughAnyTextEndsAtTheLastByteOfTheMagicTrailer()
	{
		// The trailer is built for this: wherever in it the walk lands, the length it
		// reads there takes it to the trailer's last zero.
		mt_srand(20261201);
		for ($length = 0; $length < 600; $length++) {
			$text = '';
			for ($i = 0; $i < $length; $i++) {
				$text .= chr(mt_rand(1, 255));
			}
			self::assertTrue(GIFExtension::canBeRaw($text));
			self::assertSame($length + 258, GIFExtension::chainEnd($text . GIFExtension::MagicTrailer . "\x2c"), "length={$length}");
		}
	}

	public function testAPayloadTheWalkEndsInsideCannotBeWrittenRaw()
	{
		// The walk reads 3, steps over 'abc' and lands on a zero: for every reader of the
		// file the extension ends there, and the rest of the payload is the next block.
		$payload = "\x03abc\x00<the rest>";
		self::assertFalse(GIFExtension::canBeRaw($payload));
		// A zero the walk steps over ends nothing.
		self::assertTrue(GIFExtension::canBeRaw("\x03a\x00c<the rest>"));

		// Written raw it would not be read back, so it is written in sub-blocks, which
		// hold any byte.
		$extension = GIFExtension::rawApplication(GIFImage::XmpIdentity, $payload);
		self::assertTrue($extension->getIsRaw());
		self::assertSame(
			"\x21\xff\x0b" . GIFImage::XmpIdentity . chr(strlen($payload)) . $payload . "\x00",
			$extension->toBinary()
		);

		// In a file, it is read back as the payload it was.
		$gif = GIFImage::Signature89a . pack('vv', 1, 1) . "\x00\x00\x00" . $extension->toBinary()
			. "\x2c" . pack('vvvv', 0, 0, 1, 1) . "\x00\x02\x02\x44\x01\x00" . chr(GIFBlockType::Trailer);
		$read = GIFImage::fromString($gif);
		self::assertSame($payload, $read->getXmpText());
		self::assertSame(1, $read->getFrameCount());
		self::assertSame($gif, $read->toBinary());

		// A payload the walk goes through is written raw, as before.
		$raw = GIFExtension::rawApplication(GIFImage::XmpIdentity, '<x/>');
		self::assertSame("\x21\xff\x0b" . GIFImage::XmpIdentity . '<x/>' . GIFExtension::MagicTrailer, $raw->toBinary());
	}

	public function testSubBlocksAreCutToALengthOfTheirData()
	{
		$blocks = ['abc', 'defg', 'hi'];
		self::assertSame($blocks, GIFExtension::truncateSubBlocks($blocks, 9));
		self::assertSame($blocks, GIFExtension::truncateSubBlocks($blocks, 100));
		self::assertSame(['abc', 'defg', 'h'], GIFExtension::truncateSubBlocks($blocks, 8));
		self::assertSame(['abc', 'defg'], GIFExtension::truncateSubBlocks($blocks, 7));
		self::assertSame(['abc', 'de'], GIFExtension::truncateSubBlocks($blocks, 5));
		self::assertSame(['a'], GIFExtension::truncateSubBlocks($blocks, 1));
		self::assertSame([], GIFExtension::truncateSubBlocks($blocks, 0));
		self::assertSame([], GIFExtension::truncateSubBlocks($blocks, -3));
		self::assertSame([], GIFExtension::truncateSubBlocks([], 4));
	}

	public function testAnExtensionIsRefusedForWhatItCannotBeWrittenWith()
	{
		// A graphic control of fewer than its four bytes was written, and no reader opened
		// the file; a sub-block that is no string was found out only when it was.
		$control = new GIFExtension(GIFBlockType::GraphicControlLabel, ["\x00\x05", "\x00\x00"]);
		$comment = GIFExtension::comment('abc');
		$refused = [];
		foreach ([
			static fn () => new GIFExtension(GIFBlockType::GraphicControlLabel),
			static fn () => new GIFExtension(GIFBlockType::GraphicControlLabel, ["\x04"]),
			static fn () => new GIFExtension(GIFBlockType::CommentLabel, [['no string']]),
			static fn () => $control->setSubBlocks(["\x00\x05", "\x00"]),
			static fn () => $control->setData("\x00\x05"),
			static fn () => $comment->setLabel(GIFBlockType::GraphicControlLabel),
		] as $index => $call) {
			try {
				$call();
			} catch (\InvalidArgumentException $e) {
				$refused[$index] = $e->getMessage();
			}
		}
		self::assertSame([
			'A GIF graphic control extension holds four bytes; 0 were given.',
			'A GIF graphic control extension holds four bytes; 1 were given.',
			'A GIF sub-block list holds a array; every entry must be a string of bytes.',
			'A GIF graphic control extension holds four bytes; 3 were given.',
			'A GIF graphic control extension holds four bytes; 2 were given.',
			'A GIF graphic control extension holds four bytes; 3 were given.',
		], $refused);
		self::assertSame(["\x00\x05", "\x00\x00"], $control->getSubBlocks());
		self::assertSame([GIFBlockType::CommentLabel, 'abc'], [$comment->getLabel(), $comment->getData()]);
		$comment->setData('abcd');
		$comment->setLabel(GIFBlockType::GraphicControlLabel);
		self::assertSame("\x21\xf9\x04abcd\x00", $comment->toBinary());
	}

	public function testOnlyAnApplicationOfElevenBytesIsWrittenRaw()
	{
		// The raw form is told by the eleven bytes of the identity: under any other name, or
		// another label, it is read as sub-blocks, and the payload's bytes as their lengths.
		$long = GIFExtension::rawApplication(GIFImage::XmpIdentity, '<x/>');
		$long->setSubBlocks([GIFImage::XmpIdentity . '!', '<x/>']);
		self::assertSame("\x21\xff\x0c" . GIFImage::XmpIdentity . "!\x04<x/>\x00", $long->toBinary());
		$other = GIFExtension::rawApplication(GIFImage::XmpIdentity, '<x/>');
		$other->setLabel(GIFBlockType::CommentLabel);
		self::assertSame("\x21\xfe\x0b" . GIFImage::XmpIdentity . "\x04<x/>\x00", $other->toBinary());
	}
}

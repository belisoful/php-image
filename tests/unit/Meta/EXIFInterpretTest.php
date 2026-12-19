<?php

use Belisoful\Image\Meta\EXIF;
use Belisoful\Image\Meta\EXIFTags;
use Belisoful\Image\TIFF\TIFFDataType;
use Belisoful\Image\TIFF\TIFFTag;

class EXIFInterpretTest extends PHPUnit\Framework\TestCase
{
	public function testCodedStringUserComment()
	{
		TestExtensions::requireIconv();
		$ascii = new TIFFTag(37510, TIFFDataType::Undefined, "ASCII\x00\x00\x00Hello EXIF\x00");
		self::assertSame('Hello EXIF', EXIFTags::textValue($ascii, EXIFTags::EXIF));

		$unicode = new TIFFTag(37510, TIFFDataType::Undefined, "UNICODE\x00" . mb_convert_encoding('Ünïcode ✓', 'UTF-16BE', 'UTF-8'));
		self::assertSame('Ünïcode ✓', EXIFTags::textValue($unicode, EXIFTags::EXIF));

		$unknown = new TIFFTag(37510, TIFFDataType::Undefined, "\x00\x00\x00\x00\x00\x00\x00\x00raw text\x00");
		self::assertStringContainsString('raw text', (string) EXIFTags::textValue($unknown, EXIFTags::EXIF));
	}

	public function testCodedStringUnicodeByteOrderIsNamedNotGuessed()
	{
		TestExtensions::requireIconv();
		// 'UTF-16' without a byte-order mark is big-endian by the Unicode default, and
		// that is what encodeCodedString() writes -- but iconv's bare 'UTF-16' resolves
		// the default per platform (libiconv big-endian, glibc little-endian), so an
		// unmarked comment must decode the same way everywhere.
		$text = 'Ünïcode ✓';
		$be = new TIFFTag(37510, TIFFDataType::Undefined, "UNICODE\0" . mb_convert_encoding($text, 'UTF-16BE', 'UTF-8'));
		self::assertSame($text, EXIFTags::textValue($be, EXIFTags::EXIF));

		// A writer that left a mark is believed, in either order.
		$markedBe = new TIFFTag(37510, TIFFDataType::Undefined, "UNICODE\0" . "\xFE\xFF" . mb_convert_encoding($text, 'UTF-16BE', 'UTF-8'));
		self::assertSame($text, EXIFTags::textValue($markedBe, EXIFTags::EXIF));

		$markedLe = new TIFFTag(37510, TIFFDataType::Undefined, "UNICODE\0" . "\xFF\xFE" . mb_convert_encoding($text, 'UTF-16LE', 'UTF-8'));
		self::assertSame($text, EXIFTags::textValue($markedLe, EXIFTags::EXIF));

		// The round trip through this library's own writer holds.
		self::assertSame($text, EXIFTags::decodeCodedString(EXIFTags::encodeCodedString($text, 'UNICODE')));
	}

	public function testComponentsConfiguration()
	{
		$tag = new TIFFTag(37121, TIFFDataType::Undefined, "\x01\x02\x03\x00");
		self::assertSame('Y Cb Cr -', EXIFTags::textValue($tag, EXIFTags::EXIF));

		$rgb = new TIFFTag(37121, TIFFDataType::Undefined, "\x04\x05\x06\x00");
		self::assertSame('R G B -', EXIFTags::textValue($rgb, EXIFTags::EXIF));
	}

	public function testYCbCrSubSampling()
	{
		$tag = new TIFFTag(530, TIFFDataType::UShort, [2, 2]);
		self::assertSame('YCbCr 4:2:0', EXIFTags::textValue($tag, EXIFTags::TIFF));
		$tag = new TIFFTag(530, TIFFDataType::UShort, [2, 1]);
		self::assertSame('YCbCr 4:2:2', EXIFTags::textValue($tag, EXIFTags::TIFF));
		$odd = new TIFFTag(530, TIFFDataType::UShort, [3, 3]);
		self::assertSame('3,3', EXIFTags::textValue($odd, EXIFTags::TIFF));
	}

	public function testCfaPattern()
	{
		// 2x2 RGGB grid: columns(2) rows(2) then the color indices.
		$tag = new TIFFTag(41730, TIFFDataType::Undefined, "\x00\x02\x00\x02\x00\x01\x01\x02");
		self::assertSame('RG / GB', EXIFTags::textValue($tag, EXIFTags::EXIF));

		$short = new TIFFTag(41730, TIFFDataType::Undefined, "\x00");
		self::assertNull(EXIFTags::textValue($short, EXIFTags::EXIF));
	}

	public function testNumericFormsAndUnits()
	{
		// A reciprocal rational renders as a fraction with units.
		$exposure = new TIFFTag(33434, TIFFDataType::URational, [[1, 60]]);
		self::assertSame('1/60 seconds', EXIFTags::textValue($exposure, EXIFTags::EXIF));

		// A plain quotient renders decimal (FNumber has no units).
		$fnumber = new TIFFTag(33437, TIFFDataType::URational, [[71, 10]]);
		self::assertSame('7.1', EXIFTags::textValue($fnumber, EXIFTags::EXIF));

		// Division by zero keeps the raw fraction.
		$broken = new TIFFTag(33437, TIFFDataType::URational, [[5, 0]]);
		self::assertSame('5/0', EXIFTags::textValue($broken, EXIFTags::EXIF));

		// Multi-value integers join.
		$bits = new TIFFTag(258, TIFFDataType::UShort, [8, 8, 8]);
		self::assertStringContainsString('8, 8, 8', (string) EXIFTags::textValue($bits, EXIFTags::TIFF));
	}

	public function testUnicodeTextWithNoMarkIsInTheByteOrderOfItsBlock()
	{
		TestExtensions::requireIconv();
		// Exif puts UNICODE text in the byte order of the block.  Read big-endian whatever
		// the block, a comment of a little-endian block came out as other characters.
		$found = [];
		foreach (['big' => true, 'little' => false] as $order => $bigEndian) {
			$exif = new EXIF();
			$exif->getTiff()->setIsBigEndian($bigEndian);
			$exif->setValueByName('UserComment', 'Hi Ü');
			$round = EXIF::fromSegment($exif->toBinary());
			$found[$order] = [bin2hex($round->getExifIfd()->getTag(37510)->getValues()), $round->getTextByName('UserComment')];
		}
		self::assertSame([
			'big' => [bin2hex("UNICODE\0\0H\0i\0 \0\xDC"), 'Hi Ü'],
			'little' => [bin2hex("UNICODE\0H\0i\0 \0\xDC\0"), 'Hi Ü'],
		], $found);

		// A mark says the order whatever the block's; text read from no block is big-endian.
		$marked = new TIFFTag(37510, TIFFDataType::Undefined, "UNICODE\0\xFE\xFF\0H\0i");
		self::assertSame(['Hi', 'Hi', '䠀椀'], [
			EXIFTags::textValue($marked, EXIFTags::EXIF, false),
			EXIFTags::decodeCodedString("UNICODE\0\0H\0i"),
			EXIFTags::decodeCodedString("UNICODE\0H\0i\0", true),
		]);
	}

	public function testANumberThatIsNotFiniteIsTextWithoutAWarning()
	{
		// From PHP 8.5 a NaN made a string is a warning, which the framework's error
		// handler turns into an exception: a field stored as a double holding one failed
		// the file, as a number and as the text of a field of text.
		set_error_handler(static function (int $severity, string $message): never {
			throw new \ErrorException($message, 0, $severity);
		});
		try {
			$found = [
				EXIFTags::textValue(new TIFFTag(282, TIFFDataType::Double, [NAN, INF, -INF, 1.5]), EXIFTags::TIFF),
				EXIFTags::textValue(new TIFFTag(270, TIFFDataType::Double, [NAN]), EXIFTags::TIFF),
			];
		} finally {
			restore_error_handler();
		}
		self::assertSame(["NaN, INF, -INF, 1.5 pixels per 'Resolution Unit'", 'NaN'], $found);
	}

	public function testFloatTextIsTheShortestDecimalThatReadsBack()
	{
		// Read back, a stored 0.1 is 0.10000000149011612: its widening to a double, not
		// what the file holds, so it renders at the fewest digits that pack to the same bytes.
		$stored = TIFFDataType::unpack(TIFFDataType::Float, TIFFDataType::pack(TIFFDataType::Float, [0.1, -2.2, 72.0], true), true);
		self::assertNotSame(0.1, $stored[0]);
		$read = new TIFFTag(0xC000, TIFFDataType::Float, $stored);
		self::assertSame('0.1, -2.2, 72', EXIFTags::textValue($read, EXIFTags::TIFF));

		// A value set but not yet written renders as it will be stored.
		$set = new TIFFTag(0xC000, TIFFDataType::Float, [0.1]);
		self::assertSame('0.1', EXIFTags::textValue($set, EXIFTags::TIFF));

		// Every digit is kept that the value needs: eight for 2^24, nine at the most.
		$wide = new TIFFTag(0xC000, TIFFDataType::Float, [16777216.0]);
		self::assertSame('16777216', EXIFTags::textValue($wide, EXIFTags::TIFF));
		$nine = new TIFFTag(0xC000, TIFFDataType::Float, TIFFDataType::unpack(TIFFDataType::Float, "\x42\xFE\xC7\x46", true));
		self::assertSame('127.389206', EXIFTags::textValue($nine, EXIFTags::TIFF));
		$nan = new TIFFTag(0xC000, TIFFDataType::Float, [NAN]);
		self::assertSame('NaN', EXIFTags::textValue($nan, EXIFTags::TIFF));

		// A Double is not narrowed to single precision.
		$double = new TIFFTag(0xC000, TIFFDataType::Double, [0.1, 1234.5678]);
		self::assertSame('0.1, 1234.5678', EXIFTags::textValue($double, EXIFTags::TIFF));
	}

	public function testLookupUnknownValueAndStringTrim()
	{
		$orientation = new TIFFTag(274, TIFFDataType::UShort, [99]);
		self::assertSame('Unknown (99)', EXIFTags::textValue($orientation, EXIFTags::TIFF));

		$make = new TIFFTag(271, TIFFDataType::Ascii, "  PradoCam \0\0");
		self::assertSame('PradoCam', EXIFTags::textValue($make, EXIFTags::TIFF));
	}

	public function testGpsTimestampAndAltitudeStyleValues()
	{
		$time = new TIFFTag(7, TIFFDataType::URational, [[14, 1], [30, 1], [5, 1]]);
		self::assertSame('14:30:05', EXIFTags::textValue($time, EXIFTags::GPS));

		// A non-composite GPS rational falls back to numeric text with its units.
		$altitude = new TIFFTag(6, TIFFDataType::URational, [[125, 10]]);
		self::assertSame('12.5 Metres with respect to Altitude Reference', EXIFTags::textValue($altitude, EXIFTags::GPS));
	}

	public function testPointerTagsHaveNoText()
	{
		$pointer = new TIFFTag(34665, TIFFDataType::ULong, [1234]);
		self::assertNull(EXIFTags::textValue($pointer, EXIFTags::TIFF));
		$makernote = new TIFFTag(37500, TIFFDataType::Undefined, 'opaque');
		self::assertNull(EXIFTags::textValue($makernote, EXIFTags::EXIF));
	}

	public function testCodedStringJisAndTruncatedUnicode()
	{
		TestExtensions::requireIconv();
		// The JIS (ISO-2022-JP) charset of the coded-string form round trips.
		$coded = EXIFTags::encodeCodedString('日本語', 'JIS');
		self::assertStringStartsWith("JIS\0\0\0\0\0", $coded);
		self::assertSame("\x1B\x24\x42", substr($coded, 8, 3));   // the JIS X 0208 escape
		self::assertSame('日本語', EXIFTags::decodeCodedString($coded));

		$tag = new TIFFTag(37510, TIFFDataType::Undefined, $coded);
		self::assertSame('日本語', EXIFTags::textValue($tag, EXIFTags::EXIF));

		// A UNICODE payload truncated mid-character decodes to nothing rather than
		// raising: neither the BOM-sensing nor the big-endian pass can convert it.
		$odd = new TIFFTag(37510, TIFFDataType::Undefined, "UNICODE\0" . "\x00A\x00B\x00");
		self::assertSame('', EXIFTags::textValue($odd, EXIFTags::EXIF));
	}

	public function testNumericTextOfByteStringValues()
	{
		// A numeric tag a camera wrote as Undefined bytes renders its byte values.
		$width = new TIFFTag(256, TIFFDataType::Undefined, "\x01\x02\xFF");
		self::assertSame('1 2 255 pixels', EXIFTags::textValue($width, EXIFTags::TIFF));

		$empty = new TIFFTag(256, TIFFDataType::Undefined, '');
		self::assertSame(' pixels', EXIFTags::textValue($empty, EXIFTags::TIFF));
	}

	public function testTheTextOfAFieldOfManyValuesSpellsOutTheFirstAndCountsTheRest()
	{
		// The text was made a string for each value: a field of a few hundred thousand
		// numbers, five kilobytes in a compressed chunk, was a fatal memory error.
		$many = EXIFTags::MaxTextValues + 6;
		$iso = new TIFFTag(34855, TIFFDataType::UShort, range(1, $many));
		$orientation = new TIFFTag(274, TIFFDataType::UShort, array_fill(0, $many, 1));
		$components = new TIFFTag(37121, TIFFDataType::Undefined, str_repeat("\1\2\3\0", $many >> 2) . "\1\2");
		$texts = [
			EXIFTags::textValue($iso, EXIFTags::EXIF),
			EXIFTags::textValue($orientation, EXIFTags::TIFF),
			EXIFTags::textValue($components, EXIFTags::EXIF),
		];
		self::assertSame([', 1024, ... (6 more)', ', ... (6 more)', 'Y Cb Cr - ... (6 more)'], [substr($texts[0], -20), substr($texts[1], -14), substr($texts[2], -22)]);
		self::assertSame([1024, 1024, 256], [substr_count($texts[0], ','), substr_count($texts[1], 'No Rotation'), substr_count($texts[2], 'Cb')]);
	}

	public function testCfaPatternGridShorterThanItsDimensions()
	{
		// 4x4 declared but only one colour byte present: no partial grid is invented.
		$tag = new TIFFTag(41730, TIFFDataType::Undefined, "\x00\x04\x00\x04\x00");
		self::assertNull(EXIFTags::textValue($tag, EXIFTags::EXIF));
	}

	public function testJpegInterchangeFormatHasNoNumericText()
	{
		// The IFD1 thumbnail pointer names its payload instead of printing an offset.
		$tag = new TIFFTag(513, TIFFDataType::ULong, [1024]);
		self::assertSame('JPEG thumbnail data', EXIFTags::textValue($tag, EXIFTags::TIFF));
	}

	public function testGpsCompositeFallbacks()
	{
		// A coordinate with a zero-denominator second falls back to the raw fractions.
		$broken = new TIFFTag(2, TIFFDataType::URational, [[34, 1], [3, 1], [30, 0]]);
		self::assertSame('34, 3, 30/0 (Degrees Minutes Seconds North or South)', EXIFTags::textValue($broken, EXIFTags::GPS));

		// A three-rational GPS tag that is not a coordinate or the timestamp keeps its
		// numeric rendering (GPSDestLatitude has no composite decoder).
		$dest = new TIFFTag(20, TIFFDataType::URational, [[10, 1], [20, 1], [30, 1]]);
		self::assertSame('10, 20, 30 (Degrees Minutes Seconds North or South)', EXIFTags::textValue($dest, EXIFTags::GPS));
	}

	public function testSpecialDecodersWithTheOtherValueShape()
	{
		// The same four tags a camera may write either as Undefined bytes or as a
		// numeric array; each decoder reads the shape it is given.
		$components = new TIFFTag(37121, TIFFDataType::UByte, [1, 2, 3, 0]);
		self::assertSame('Y Cb Cr -', EXIFTags::textValue($components, EXIFTags::EXIF));

		$cfa = new TIFFTag(41730, TIFFDataType::UByte, [0, 2, 0, 2, 0, 1, 1, 2]);
		self::assertSame('RG / GB', EXIFTags::textValue($cfa, EXIFTags::EXIF));

		// The subsampling pair is a numeric pair by definition: bytes carry no pair.
		$subSampling = new TIFFTag(530, TIFFDataType::Undefined, "\x00\x02\x00\x01");
		self::assertSame('', EXIFTags::textValue($subSampling, EXIFTags::TIFF));

		// And the learning block is a byte string: an array form carries no sets.
		$learning = new TIFFTag(37511, TIFFDataType::UByte, [0, 1, 0, 0, 0, 2]);
		self::assertNull(EXIFTags::textValue($learning, EXIFTags::EXIF));
	}

	public function testStringTagWrittenWithANumericType()
	{
		// A text tag a camera wrote with a numeric type still renders: the values join
		// rather than being dropped for having the wrong shape.
		$make = new TIFFTag(271, TIFFDataType::UShort, [12, 34]);
		self::assertSame('1234', EXIFTags::textValue($make, EXIFTags::TIFF));
	}

	public function testSignedRationalCoordinate()
	{
		// A coordinate written with the signed rational type decodes the same way the
		// spec's unsigned form does.
		$signed = new TIFFTag(2, TIFFDataType::SRational, [[34, 1], [3, 1], [3000, 100]]);
		self::assertSame('34° 3\' 30"', EXIFTags::textValue($signed, EXIFTags::GPS));

		// A signed rational that is not three long has no composite form.
		$pair = new TIFFTag(2, TIFFDataType::SRational, [[34, 1], [3, 1]]);
		self::assertStringNotContainsString('°', (string) EXIFTags::textValue($pair, EXIFTags::GPS));

		// Nor has a GPS tag that is no rational at all: GPSVersionID is four bytes.
		$version = new TIFFTag(0, TIFFDataType::UByte, [2, 3, 0, 0]);
		self::assertStringStartsWith('2, 3, 0, 0', (string) EXIFTags::textValue($version, EXIFTags::GPS));
	}

	public function testCodedStringThatCannotBeConverted()
	{
		TestExtensions::requireIconv();
		// Text ending mid-character cannot be converted at all (iconv answers false
		// whether or not it is asked to ignore).  It is refused: written, the comment was
		// the charset marker and nothing after it.
		foreach (['UNICODE', 'JIS', null] as $charset) {
			try {
				EXIFTags::encodeCodedString("abc\xE2", $charset);
				self::fail('text that is not UTF-8 was written as ' . ($charset ?? 'the default'));
			} catch (\InvalidArgumentException $e) {
				self::assertStringContainsString('is not UTF-8', $e->getMessage());
			}
		}

		// And a JIS payload that stops inside an escape sequence passes through as the
		// stored bytes instead of decoding to nothing.
		$coded = "JIS\0\0\0\0\0" . "\x1B\x24";
		self::assertSame("\x1B\x24", EXIFTags::decodeCodedString($coded));
		$tag = new TIFFTag(37510, TIFFDataType::Undefined, $coded);
		self::assertSame("\x1B\x24", EXIFTags::textValue($tag, EXIFTags::EXIF));
	}

	public function testACodedStringIsWrittenWholeOrNotAtAll()
	{
		TestExtensions::requireIconv();
		// What the character code cannot hold was left out and nothing said so: "café" as
		// JIS read back "caf", an emoji as JIS read back empty, and bytes that are no
		// UTF-8 were written as UTF-16 without them.
		$refused = [
			['café', 'JIS', 'as JIS'],
			["\u{1F600}", 'JIS', 'as JIS'],
			["bad \xC3\x28 \xFF end", 'UNICODE', 'as UNICODE'],
			["bad \xC3\x28 \xFF end", null, 'as UNICODE'],
			['café', 'ASCII', 'as ASCII'],
			['café', 'Latin1', 'as ASCII'],
		];
		foreach ($refused as [$text, $charset, $how]) {
			try {
				EXIFTags::encodeCodedString($text, $charset);
				self::fail(bin2hex($text) . ' was written ' . $how);
			} catch (\InvalidArgumentException $e) {
				self::assertStringContainsString("cannot be written $how", $e->getMessage());
			}
		}
		// What it can hold is written and reads back as it was.
		$held = [['café', 'UNICODE'], ['café', null], ["\u{1F600}", null], ['日本語', 'JIS'], ['plain', 'JIS'], ['plain', 'ascii'], ['', null], ['', 'JIS']];
		foreach ($held as [$text, $charset]) {
			self::assertSame($text, EXIFTags::decodeCodedString(EXIFTags::encodeCodedString($text, $charset)), bin2hex($text) . ' as ' . ($charset ?? 'the default'));
		}

		// An iconv that writes a mark in place of what it cannot convert, instead of
		// failing, is found out the same way: the bytes do not read back as the text.
		try {
			TEXIFTagsWithALenientIconv::encodeCodedString('café', 'JIS');
			self::fail('a substituted character was written');
		} catch (\InvalidArgumentException $e) {
			self::assertStringContainsString('cannot be written as JIS', $e->getMessage());
		}
		self::assertSame('plain', EXIFTags::decodeCodedString(TEXIFTagsWithALenientIconv::encodeCodedString('plain', 'JIS')));
	}

	public function testFindByNameGroupScoping()
	{
		self::assertSame([EXIFTags::GPS, 2], EXIFTags::findByName('GPSLatitude', EXIFTags::GPS));
		self::assertNull(EXIFTags::findByName('GPSLatitude', EXIFTags::EXIF));
		self::assertSame('ExposureTime', EXIFTags::nameOf(EXIFTags::EXIF, 33434));
	}
	public function testTagStoredInATypeItsDefinitionDoesNotTake()
	{
		// A field can carry any TIFF type whatever its tag defines.  Rendering one that
		// does not fit shows what is stored instead of indexing or casting by its shape.
		set_error_handler(static function (int $no, string $message): never {
			throw new \ErrorException($message, 0, $no);
		});
		try {
			// An enumeration stored as a rational, and as a float: neither keys a lookup.
			$orientation = new TIFFTag(274, TIFFDataType::URational, [[3, 1]]);
			self::assertSame('3', EXIFTags::textValue($orientation, EXIFTags::TIFF));
			$orientation = new TIFFTag(274, TIFFDataType::Float, [1.5]);
			self::assertSame('1.5', EXIFTags::textValue($orientation, EXIFTags::TIFF));
			// Stored as text it still looks up, and reports what it does not know.
			$orientation = new TIFFTag(274, TIFFDataType::Ascii, 'sideways');
			self::assertSame('Unknown (sideways)', EXIFTags::textValue($orientation, EXIFTags::TIFF));

			// A text tag stored as rationals spells no text.
			$make = new TIFFTag(271, TIFFDataType::URational, [[1, 2], [3, 1]]);
			self::assertSame('1/2, 3', EXIFTags::textValue($make, EXIFTags::TIFF));

			// A character-coded comment stored as numbers has no charset signature to read.
			$comment = new TIFFTag(37510, TIFFDataType::UShort, [1, 2]);
			self::assertSame('1, 2', EXIFTags::textValue($comment, EXIFTags::EXIF));
		} finally {
			restore_error_handler();
		}
	}
	public function testCodedStringsWithoutIconv()
	{
		TestExtensions::requireIconv();
		// ext-iconv is only suggested.  Without it ASCII still round-trips; a comment in a
		// charset that needs converting reads as one that does not convert, and writing
		// one is refused, since it would otherwise be written empty.
		self::assertSame("ASCII\0\0\0plain", TEXIFTagsWithoutIconv::encodeCodedString('plain'));
		self::assertSame('plain', TEXIFTagsWithoutIconv::decodeCodedString("ASCII\0\0\0plain"));

		$unicode = EXIFTags::encodeCodedString('Grüße', 'UNICODE');
		self::assertSame('Grüße', EXIFTags::decodeCodedString($unicode));
		self::assertSame('', TEXIFTagsWithoutIconv::decodeCodedString($unicode));
		self::assertSame('raw', TEXIFTagsWithoutIconv::decodeCodedString("JIS\0\0\0\0\0raw"));

		foreach (['UNICODE', 'JIS', null] as $charset) {
			try {
				TEXIFTagsWithoutIconv::encodeCodedString('Grüße', $charset);
				self::fail('encoding ' . ($charset ?? 'non-ASCII text') . ' must be refused without ext-iconv');
			} catch (\RuntimeException) {
			}
		}

		// The text of a Windows field is UTF-16 and is not written without a conversion:
		// refused, it is not written empty; read, it is the numbers its bytes are.
		self::assertSame('', TEXIFTagsWithoutIconv::decodeUtf16String("\0\0"));
		try {
			TEXIFTagsWithoutIconv::encodeUtf16String('Hi');
			self::fail('UTF-16 text must be refused without ext-iconv');
		} catch (\RuntimeException $e) {
			self::assertSame('Encoding UTF-16LE text requires the iconv extension.', $e->getMessage());
		}
		self::assertNull(TEXIFTagsWithoutIconv::decodeUtf16String("H\0i\0\0\0"));
	}
}

/**
 * The tag tables on an installation without ext-iconv: the extension check is the seam
 * the charset conversion routes through, so overriding it stands in for its absence.
 */
class TEXIFTagsWithoutIconv extends EXIFTags
{
	protected static function hasIconv(): bool
	{
		return false;
	}
}

/**
 * The tag tables on an installation whose iconv does not fail on a character the target
 * has no way to write, and writes an asterisk in its place: musl's does.
 */
class TEXIFTagsWithALenientIconv extends EXIFTags
{
	protected static function convertCharset(string $from, string $to, string $text): false|string
	{
		return parent::convertCharset($from, $to, $to === 'ISO-2022-JP' ? preg_replace('/[\x80-\xFF]+/', '*', $text) : $text);
	}
}

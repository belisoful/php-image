<?php

use Belisoful\Image\Util\EscCharsetConverter;
use Belisoful\Image\Util\Utf8Converter;

/**
 * Unit tests for the charset helpers: {@see \Belisoful\Image\Util\EscCharsetConverter}
 * (ISO 2022 escape sequences ⇄ iconv names) and {@see \Belisoful\Image\Util\Utf8Converter}
 * (iconv round trips with the optional embedded locale).
 */
class CharsetConverterTest extends PHPUnit\Framework\TestCase
{
	public function testDecodeEscapeCharset()
	{
		self::assertSame('UTF-8', EscCharsetConverter::decodeEscapeCharset("\x1B\x25\x47"));
		self::assertSame('ISO-8859-1', EscCharsetConverter::decodeEscapeCharset("\x1B\x2C\x41"));
		self::assertNull(EscCharsetConverter::decodeEscapeCharset("\x1B\x7F\x7F"));
	}

	public function testASequenceOfSeveralDesignationsNamesTheOneSetTheyMake()
	{
		// Latin-1 is ASCII in the lower half of the code table and its own upper half,
		// one designation each: read by the first alone, it was ASCII.
		self::assertSame('ISO-8859-1', EscCharsetConverter::decodeEscapeCharset("\x1B(B\x1B-A"));
		self::assertSame('ISO-8859-1', EscCharsetConverter::decodeEscapeCharset("\x1B-A\x1B(@"));
		self::assertSame('ISO-8859-2', EscCharsetConverter::decodeEscapeCharset("\x1B(B\x1B-B\x1B.B"));
		self::assertSame('ASCII.en_US', EscCharsetConverter::decodeEscapeCharset("\x1B(B"));
		self::assertSame('ASCII', EscCharsetConverter::decodeEscapeCharset("\x1B(@\x1B(B"), 'the plain seven bits, twice over');
		// Two sets beyond the plain seven bits are no one set, and a sequence that
		// designates none says nothing.
		self::assertNull(EscCharsetConverter::decodeEscapeCharset("\x1B-A\x1B-B"));
		self::assertNull(EscCharsetConverter::decodeEscapeCharset("\x1B(B\x1B(K\x1B-A"));
		self::assertNull(EscCharsetConverter::decodeEscapeCharset(''));
		// A sequence it does not know beside one it does is passed over, as before.
		self::assertSame('UTF-8', EscCharsetConverter::decodeEscapeCharset("\x1B%G\x1Bnothing"));
	}

	public function testBytesAreDesignationsOnlyWhenEveryOneOfThemIs()
	{
		self::assertTrue(EscCharsetConverter::isEscapeCharset("\x1B%G"));
		self::assertTrue(EscCharsetConverter::isEscapeCharset("\x1B(B\x1B-A"));
		self::assertTrue(EscCharsetConverter::isEscapeCharset("\x1B-A\x1B-B"), 'known, though they name no one set');
		self::assertFalse(EscCharsetConverter::isEscapeCharset("\x1B%G\x1Bnothing"));
		self::assertFalse(EscCharsetConverter::isEscapeCharset("\x1B%Gand more"));
		self::assertFalse(EscCharsetConverter::isEscapeCharset("text\x1B%G"));
		self::assertFalse(EscCharsetConverter::isEscapeCharset("\x1B"));
		self::assertFalse(EscCharsetConverter::isEscapeCharset(''));
		self::assertFalse(EscCharsetConverter::isEscapeCharset('UTF-8'));
	}

	public function testEncodeEscapeCharset()
	{
		self::assertSame("\x1B\x25\x47", EscCharsetConverter::encodeEscapeCharset('UTF-8'));
		self::assertNull(EscCharsetConverter::encodeEscapeCharset('NO-SUCH-CHARSET'));
		// A set of the upper half of the code table is designated there, as ISO 2022 does
		// and other readers expect; one with no such sequence takes the first it has.
		self::assertSame("\x1B\x2D\x41", EscCharsetConverter::encodeEscapeCharset('ISO-8859-1'));
		self::assertSame("\x1B\x28\x42", EscCharsetConverter::encodeEscapeCharset('ASCII.en_US'));
	}

	public function testTheRegisteredPartsOfIso8859AreNamedByTheirDesignations()
	{
		// The register gives each part of ISO 8859 a final byte: those with none here were
		// read as no set and written under none.  ESC - E is the ECMA Cyrillic set, read
		// as ISO 8859-5 still, and never what ISO 8859-5 is written as.
		$named = [];
		foreach (['L' => 'ISO-8859-5', 'M' => 'ISO-8859-9', 'V' => 'ISO-8859-10', 'T' => 'ISO-8859-11', 'Y' => 'ISO-8859-13', '_' => 'ISO-8859-14', 'b' => 'ISO-8859-15', 'f' => 'ISO-8859-16'] as $final => $set) {
			$named[] = [EscCharsetConverter::decodeEscapeCharset("\x1B-$final"), EscCharsetConverter::encodeEscapeCharset($set)];
			$expected[] = [$set, "\x1B-$final"];
		}
		self::assertSame($expected, $named);
		self::assertSame('ISO-8859-5', EscCharsetConverter::decodeEscapeCharset("\x1B-E"));
		self::assertTrue(EscCharsetConverter::isEscapeCharset("\x1B(B\x1B-M"));
	}

	public function testToUTF8PassThroughAndConversion()
	{
		TestExtensions::requireIconv();
		self::assertSame('plain', Utf8Converter::toUTF8('plain', 'UTF-8'));
		self::assertSame("caf\u{E9}", Utf8Converter::toUTF8("caf\xE9", 'ISO-8859-1'));
	}

	public function testFromUTF8PassThroughAndConversion()
	{
		TestExtensions::requireIconv();
		self::assertSame('plain', Utf8Converter::fromUTF8('plain', 'UTF-8'));
		self::assertSame("caf\xE9", Utf8Converter::fromUTF8("caf\u{E9}", 'ISO-8859-1'));
	}

	public function testEmbeddedLanguageIsParsedAndLocaleRestored()
	{
		$before = setlocale(LC_CTYPE, '0');
		self::assertSame('abc', Utf8Converter::toUTF8('abc', 'ASCII.en_US'));
		self::assertSame('abc', Utf8Converter::fromUTF8('abc', 'ASCII.en_US'));
		self::assertSame($before, setlocale(LC_CTYPE, '0'), 'The locale is restored after conversion.');
	}

	public function testConversionFailureReturnsTheOriginalString()
	{
		// iconv returns false for bytes that are invalid in the source charset, and for a
		// character with no representation in the target; both fall back to the input.
		self::assertSame("\xFF", @Utf8Converter::toUTF8("\xFF", 'ASCII'));
		// musl's iconv writes a `*` for such a character and reports no failure.
		$written = function_exists('iconv') ? @iconv('UTF-8', 'ISO-8859-1', "\u{4E2D}") : false;
		self::assertContains($written, [false, '*']);
		self::assertSame($written === false ? "\u{4E2D}" : $written, Utf8Converter::fromUTF8("\u{4E2D}", 'ISO-8859-1'));
	}

	public function testParseEncodingLanguage()
	{
		$encoding = 'ASCII.de';
		$lang = null;
		Utf8Converter::parseEncodingLanguage($encoding, $lang);
		self::assertSame('ASCII', $encoding);
		self::assertSame('de', $lang);

		$plain = 'UTF-8';
		$lang = null;
		Utf8Converter::parseEncodingLanguage($plain, $lang);
		self::assertSame('UTF-8', $plain);
		self::assertNull($lang);
	}

	public function testWithoutIconvTextPassesThroughUnconverted()
	{
		// ext-iconv is only suggested.  Without it nothing can be converted, so a string
		// passes through as the bytes it is, which is what a failed conversion leaves.
		self::assertSame("caf\xE9", Utf8ConverterWithoutIconv::toUTF8("caf\xE9", 'ISO-8859-1'));
		self::assertSame("caf\u{E9}", Utf8ConverterWithoutIconv::fromUTF8("caf\u{E9}", 'ISO-8859-1'));
		self::assertSame('plain', Utf8ConverterWithoutIconv::toUTF8('plain', 'UTF-8'));
	}
}

/**
 * The converter on an installation without ext-iconv: the extension check is the seam the
 * conversion routes through, so overriding it stands in for its absence.
 */
class Utf8ConverterWithoutIconv extends Utf8Converter
{
	protected static function hasIconv(): bool
	{
		return false;
	}
}

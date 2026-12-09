<?php

use Belisoful\Image\Util\MultibyteString;

/**
 * Unit tests for {@see \Belisoful\Image\Util\MultibyteString}: every method on the mbstring
 * path and on the path an installation without mbstring takes, which must agree.
 */
class MultibyteStringTest extends PHPUnit\Framework\TestCase
{
	/**
	 * The class as it is, and the class as it behaves where mbstring is not loaded.
	 * @return array<string, array{class-string<MultibyteString>}>
	 */
	public static function pathProvider(): array
	{
		return ['mbstring' => [MultibyteString::class], 'fallback' => [MultibyteStringWithoutMbstring::class]];
	}

	public function testTheExtensionsAreReportedAsTheyAre()
	{
		self::assertSame(extension_loaded('mbstring'), MultibyteString::hasMbstring());
		self::assertFalse(MultibyteStringWithoutMbstring::hasMbstring());
		self::assertSame(extension_loaded('intl'), MultibyteStringWithoutMbstring::intl());
	}

	/**
	 * @dataProvider pathProvider
	 * @param class-string<MultibyteString> $class
	 */
	public function testLength(string $class)
	{
		self::assertSame(0, $class::length(''));
		self::assertSame(5, $class::length('héllo'));
		self::assertSame(2, $class::length("a\n"));
		self::assertSame(7, $class::length('こんにちは世界'));
	}

	public function testLengthOfInvalidUtf8WithoutMbstringIsBytes()
	{
		self::assertSame(3, MultibyteStringWithoutMbstring::length("\xC3\x28\x41"));
	}

	/**
	 * @dataProvider pathProvider
	 * @param class-string<MultibyteString> $class
	 */
	public function testSubstr(string $class)
	{
		self::assertSame('éll', $class::substr('héllo', 1, 3));
		self::assertSame('éllo', $class::substr('héllo', 1));
		self::assertSame('lo', $class::substr('héllo', -2));
		self::assertSame('éll', $class::substr('héllo', 1, -1));
		self::assertSame('', $class::substr('héllo', 10));
		self::assertSame('', $class::substr('', 0, 2));
		self::assertSame('にち', $class::substr('こんにちは', 2, 2));
	}

	public function testSubstrOfInvalidUtf8WithoutMbstringIsBytes()
	{
		self::assertSame("\x28\x41", MultibyteStringWithoutMbstring::substr("\xC3\x28\x41", 1));
	}

	/**
	 * @dataProvider pathProvider
	 * @param class-string<MultibyteString> $class
	 */
	public function testCutEndsOnACharacterBoundary(string $class)
	{
		// An end on a boundary stays.
		self::assertSame('日本', $class::cut('日本語', 0, 6));
		self::assertSame('aé', $class::cut('aé', 0, 3));
		// An end inside a two-, three- and four-byte character moves back.
		self::assertSame('a', $class::cut('aé', 0, 2));
		self::assertSame('日', $class::cut('日本語', 0, 4));
		self::assertSame('日', $class::cut('日本語', 0, 5));
		self::assertSame('a', $class::cut('a😀b', 0, 2));
		self::assertSame('a', $class::cut('a😀b', 0, 3));
		self::assertSame('a', $class::cut('a😀b', 0, 4));
		self::assertSame('a😀', $class::cut('a😀b', 0, 5));
		self::assertSame('', $class::cut('日本語', 0, 2));
		// A field of 256 bytes holds 85 three-byte characters.
		$cut = $class::cut(str_repeat('日', 100), 0, 256);
		self::assertSame(str_repeat('日', 85), $cut);
		self::assertSame(255, strlen($cut));
	}

	/**
	 * @dataProvider pathProvider
	 * @param class-string<MultibyteString> $class
	 */
	public function testCutStartMovesBackToItsCharacter(string $class)
	{
		self::assertSame('本語', $class::cut('日本語', 3));
		self::assertSame('本語', $class::cut('日本語', 4));
		self::assertSame('本語', $class::cut('日本語', 5));
		self::assertSame('é', $class::cut('aé', 2));
		self::assertSame('😀b', $class::cut('a😀b', 4));
		// The length counts from the moved start.
		self::assertSame('日', $class::cut('日本語', 1, 3));
		self::assertSame('', $class::cut('日本語', 2, 1));
	}

	/**
	 * @dataProvider pathProvider
	 * @param class-string<MultibyteString> $class
	 */
	public function testCutNegativeStartAndLength(string $class)
	{
		self::assertSame('語', $class::cut('日本語', -3));
		self::assertSame('語', $class::cut('日本語', -1));
		self::assertSame('本', $class::cut('日本語', -6, 3));
		self::assertSame('', $class::cut('日本語', -4, 2));
		self::assertSame('日', $class::cut('日本語', -20, 3));
		self::assertSame('日本', $class::cut('日本語', 0, -3));
		self::assertSame('日', $class::cut('日本語', 0, -4));
		self::assertSame('', $class::cut('日本語', 0, -20));
		// A negative length is measured from the start as given, then counts from the moved start.
		self::assertSame('日', $class::cut('日本語', 1, -3));
		self::assertSame('本', $class::cut('日本語', -6, -3));
	}

	/**
	 * @dataProvider pathProvider
	 * @param class-string<MultibyteString> $class
	 */
	public function testCutPastTheEndAndEmpty(string $class)
	{
		self::assertSame('本語', $class::cut('日本語', 3, 100));
		self::assertSame('日本語', $class::cut('日本語', 0, PHP_INT_MAX));
		self::assertSame('日本語', $class::cut('日本語', PHP_INT_MIN));
		self::assertSame('', $class::cut('日本語', 9));
		self::assertSame('', $class::cut('日本語', 10, 1));
		self::assertSame('', $class::cut('日本語', 0, 0));
		self::assertSame('', $class::cut('', 0));
		self::assertSame('', $class::cut('', 0, 2));
		self::assertSame('', $class::cut('', -1, -1));
	}

	/**
	 * @dataProvider pathProvider
	 * @param class-string<MultibyteString> $class
	 */
	public function testCutOfInvalidUtf8IsBytes(string $class)
	{
		self::assertSame("\x28\x41", $class::cut("\xC3\x28\x41", 1));
		self::assertSame("a\xE6", $class::cut("a\xE6bc", 0, 2));
		self::assertSame("\x97", $class::cut("\xE6\x97", 1));
		self::assertSame("\xE6", $class::cut("\xE6\x97", 0, -1));
		self::assertSame("\x97", $class::cut("\xE6\x97", -1));
	}

	public function testCutIsTheSameOnBothPaths()
	{
		foreach (['a', 'abc', 'aé', 'éa', '日本語', 'a😀b', 'é日😀x'] as $string) {
			$reach = strlen($string) + 2;
			$lengths = array_merge([null], range(-$reach, $reach));
			foreach (range(-$reach, $reach) as $start) {
				foreach ($lengths as $length) {
					$expected = MultibyteString::cut($string, $start, $length);
					$case = "cut('$string', $start, " . var_export($length, true) . ')';
					self::assertSame($expected, MultibyteStringWithoutMbstring::cut($string, $start, $length), $case);
					if ($length !== null && $length >= 0) {
						self::assertLessThanOrEqual($length, strlen($expected), $case);
					}
					self::assertSame(1, preg_match('//u', $expected), $case);
				}
			}
		}
	}

	/**
	 * @dataProvider pathProvider
	 * @param class-string<MultibyteString> $class
	 */
	public function testUpperAndLower(string $class)
	{
		if (!$class::hasMbstring()) {
			TestExtensions::requireIntl();   // the full mapping without mbstring is ICU's
		}
		self::assertSame('', $class::upper(''));
		self::assertSame('CAFÉ', $class::upper('café'));
		self::assertSame('STRASSE', $class::upper('straße'));
		self::assertSame('É', $class::upper('é'));
		self::assertSame('café au lait', $class::lower("CAFÉ au Lait"));
		self::assertSame('ß', $class::lower('ß'));
		self::assertSame('i̇', $class::lower('İ'));
		self::assertSame('abc', $class::lower('ABC'));
	}

	public function testCaseWithNeitherExtensionIsMappedForAsciiLetters()
	{
		self::assertSame('CAFé', MultibyteStringWithoutIntl::upper('café'));
		self::assertSame('cafÉ', MultibyteStringWithoutIntl::lower('CAFÉ'));
		// Text that is not UTF-8 has no mapping in ICU either.
		self::assertSame("A\xFF", MultibyteStringWithoutMbstring::upper("a\xFF"));
		self::assertSame("a\xFF", MultibyteStringWithoutMbstring::lower("A\xFF"));
	}

	public function testTransliterateUnknownRuleOrInvalidUtf8IsNull()
	{
		self::assertNull(MultibyteStringWithoutIntl::rule('Any-Lower', 'ABC'));
		TestExtensions::requireIntl();   // the rules are ICU's
		self::assertNull(MultibyteStringWithoutMbstring::rule('No-Such-Rule', 'abc'));
		self::assertNull(MultibyteStringWithoutMbstring::rule('Any-Lower', "\xff"));
		// A rule created on this call, then given invalid UTF-8.
		self::assertNull(MultibyteStringWithoutMbstring::rule('Any-Title', "\xff"));
		self::assertSame('abc', MultibyteStringWithoutMbstring::rule('Any-Lower', 'ABC'));
	}
}

/**
 * The class as it behaves on an installation without mbstring.
 */
class MultibyteStringWithoutMbstring extends MultibyteString
{
	public static function hasMbstring(): bool
	{
		return false;
	}

	public static function intl(): bool
	{
		return parent::hasIntl();
	}

	public static function rule(string $rule, string $string): ?string
	{
		return static::transliterate($rule, $string);
	}
}

/**
 * The class as it behaves on an installation with neither mbstring nor intl.
 */
class MultibyteStringWithoutIntl extends MultibyteStringWithoutMbstring
{
	protected static function hasIntl(): bool
	{
		return false;
	}
}

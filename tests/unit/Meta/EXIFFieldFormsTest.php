<?php

use Belisoful\Image\ICC\ICCProfile;
use Belisoful\Image\Meta\EXIF;
use Belisoful\Image\Meta\EXIFTags;
use Belisoful\Image\Meta\PrintIM;
use Belisoful\Image\PrivacyCategory;
use Belisoful\Image\TIFF\TIFFDataType;
use Belisoful\Image\TIFF\TIFFDocument;
use Belisoful\Image\TIFFImage;

/** An EXIF that shows the forms a scrub holds its kept fields to, and what it makes of each field. */
class TFormsEXIF extends EXIF
{
	public const PictureTags = parent::PictureTags;

	public const MainSpace = parent::MainSpace;

	public const FieldForms = parent::FieldForms;

	public const TypeForms = parent::TypeForms;

	public static function category(string $space, int $id): int
	{
		return static::fieldCategory($space, $id);
	}

	public static function form(string $space, int $id): ?array
	{
		return static::fieldForm($space, $id);
	}

	/** @return array<int, array{0: int, 1: bool}> By tag id, the last of each: what the field is, and whether only for its form. */
	public function classified(): array
	{
		$found = [];
		foreach ($this->classifyFields() as [, $tag, $category, $misheld]) {
			$found[$tag->getId()] = [$category, $misheld];
		}
		return $found;
	}
}

/**
 * A field a scrub keeps for the picture is kept as what its definition makes it: stored in
 * a type and at a length its tag takes, and laid out as that tag is.  In any other form it
 * is whatever was put under its number.
 */
class EXIFFieldFormsTest extends PHPUnit\Framework\TestCase
{
	private const Misheld = 'kept for the picture by their number, and stored in a type, at a length or in a layout that number does not have';

	/** A segment of one quantization table: its number and 64 values. */
	private const Dqt = "\xFF\xDB\x00\x43\x00abcdefghabcdefghabcdefghabcdefghabcdefghabcdefghabcdefghabcdefgh";

	/** A segment of one Huffman table: its number, sixteen counts and one symbol. */
	private const Dht = "\xFF\xC4\x00\x14\x00\1\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0c";

	/**
	 * Builds a block from fields of its first directory.
	 * @param array<int, array{0: int, 1: int, 2: array|string}> $fields Each field: its id, type and values.
	 * @param ?bool $tiff Whether the block is the directory of a TIFF file.
	 */
	private function block(array $fields, ?bool $tiff = null): TFormsEXIF
	{
		$exif = new TFormsEXIF();
		foreach ($fields as [$id, $type, $values]) {
			$exif->getIfd0()->setTagValues($id, $type, $values);
		}
		$exif->setIsTiffFile($tiff);
		return $exif;
	}

	/** Says what a block makes of one of its fields: 'kept', 'misheld', or the category that removes it. */
	private function verdict(array $fields, int $id, ?bool $tiff = null): string
	{
		[$category, $misheld] = $this->block($fields, $tiff)->classified()[$id];
		return $category === 0 ? 'kept' : ($misheld ? 'misheld' : (string) $category);
	}

	public function testEveryFieldAScrubKeepsHasAFormAndEveryFormIsOfSuchAField()
	{
		$runs = [
			TFormsEXIF::MainSpace => [
				...array_keys(EXIFTags::Definitions[EXIFTags::TIFF]), ...array_keys(EXIFTags::Definitions[EXIFTags::EXIF]),
				...array_keys(EXIFTags::Definitions[EXIFTags::Meta]), ...TFormsEXIF::PictureTags, ...TIFFImage::ImageTags,
			],
			EXIFTags::GPS => array_keys(EXIFTags::Definitions[EXIFTags::GPS]),
			EXIFTags::Interoperability => array_keys(EXIFTags::Definitions[EXIFTags::Interoperability]),
		];
		$formless = [];
		foreach ($runs as $run => $ids) {
			foreach ($ids as $id) {
				if (TFormsEXIF::category($run, $id) === 0 && TFormsEXIF::form($run, $id) === null) {
					$formless[] = "$run $id";
				}
			}
		}
		self::assertSame([], $formless, 'a field with no form is kept whatever it holds');

		$known = array_reduce(TFormsEXIF::TypeForms, static fn (int $all, int $form): int => $all | $form, 0);
		$faults = [];
		$seen = [];
		foreach (TFormsEXIF::FieldForms as $run => $groups) {
			foreach ($groups as [$forms, $least, $most, $ids]) {
				if ($forms === 0 || ($forms & ~$known) !== 0 || $least > $most) {
					$faults[] = "$run: a form of no type, or of no length";
				}
				foreach ($ids as $id) {
					if (TFormsEXIF::category($run, $id) !== 0 || isset($seen[$run][$id])) {
						$faults[] = "$run $id is not kept, or has two forms";
					}
					$seen[$run][$id] = true;
				}
			}
		}
		self::assertSame([], $faults);
		self::assertNull(TFormsEXIF::form(TFormsEXIF::MainSpace, 0x7777));
		self::assertNull(TFormsEXIF::form('', 256));
	}

	public function testAFieldKeptForThePictureIsHeldToTheTypeAndTheLengthOfItsDefinition()
	{
		// Text under the width of the picture said nothing of the picture, and stayed
		// through every scrub unreported.
		$exif = $this->block([
			[256, TIFFDataType::Ascii, "the width, they said\0"],            // one whole number
			[257, TIFFDataType::UShort, [480]],
			[274, TIFFDataType::UShort, [1, 6]],                             // one, and here two
			[282, TIFFDataType::URational, [[72, 1]]],
			[283, TIFFDataType::Undefined, 'not a resolution'],              // a number, never bytes
			[0x7777, TIFFDataType::UByte, [1, 2, 3, 4]],
		]);
		$verdicts = array_map(static fn (array $is): string => $is[0] === 0 ? 'kept' : ($is[1] ? 'misheld' : 'unknown'), $exif->classified());
		self::assertSame([256 => 'misheld', 257 => 'kept', 274 => 'misheld', 282 => 'kept', 283 => 'misheld', 0x7777 => 'unknown'], $verdicts);
		self::assertSame([
			'fields of unknown purpose' => '1 field, 4 bytes: not a field this library knows',
			'fields holding other than they are defined to' => '3 fields, 41 bytes: ' . self::Misheld,
		], $exif->getUnreadData());
		self::assertSame([], $exif->getUnreadData(PrivacyCategory::UnreadCarrier | PrivacyCategory::TrailingData));

		// A scrub of one category leaves them, and says so; a scrub of everything does not.
		self::assertSame(0, $exif->clearPrivateData(PrivacyCategory::Location));
		self::assertCount(2, $exif->getUnreadData());
		self::assertSame(4, $exif->clearPrivateData());
		self::assertSame([], $exif->getUnreadData());
		// The orientation held at two values is cut to the one it takes, which is what a
		// reader of the picture reads; the fields in a type their tag does not take go.
		self::assertSame([257, 274, 282], array_keys($exif->getIfd0()->getTags()));
		self::assertSame([1], $exif->getIfd0()->getTag(274)->getValues());
		self::assertSame(0, $exif->clearPrivateData(), 'and a second scrub finds nothing');
	}

	public function testAFieldThatSaysHowImageDataIsReadIsEmptiedOnlyBesideIt()
	{
		// Such a field in a form it does not have stays without what it holds, or its default
		// would be taken for what the file was written with.  That is for a file with strips
		// or tiles alone: in an Exif block it describes the picture of the file around it,
		// whatever offsets the block holds, and goes whole as any other does.
		$fraction = [258, TIFFDataType::URational, [[8, 1]]];
		$found = [];
		foreach (['strips' => 273, 'tiles' => 324] as $what => $id) {
			foreach (['in a TIFF file' => true, 'in an Exif block' => false] as $where => $file) {
				$exif = $this->block([$fraction, [$id, TIFFDataType::ULong, [0]], [$id === 273 ? 279 : 325, TIFFDataType::ULong, [4]]], $file);
				$exif->getIfd0()->getTag($id)->setExternalData(['data']);
				$exif->clearPrivateData();
				$found["$what $where"] = $exif->getIfd0()->getTag(258)?->getValues();
			}
		}
		self::assertSame(['strips in a TIFF file' => [], 'strips in an Exif block' => null, 'tiles in a TIFF file' => [], 'tiles in an Exif block' => null], $found);
	}

	public function testAPictureFieldOfMoreValuesThanItTakesIsCutAndWhatItRulesStays()
	{
		// A Compression field of two values was removed whole, and the picture was no
		// longer JPEG: the next scrub found the JPEG tables misheld and removed them too,
		// and a third found nothing.  It is cut to the value a reader reads, and both stay.
		$tables = "\xFF\xD8" . self::Dqt . self::Dht . "\xFF\xD9";
		$exif = $this->block([
			[259, TIFFDataType::UShort, [7, 7]],
			[262, TIFFDataType::UShort, [6]],
			[347, TIFFDataType::Undefined, $tables],
		], true);
		self::assertSame([259 => 'misheld', 262 => 'kept', 347 => 'kept'], array_map(static fn (array $is): string => $is[0] === 0 ? 'kept' : ($is[1] ? 'misheld' : 'unknown'), $exif->classified()));
		self::assertSame(1, $exif->clearPrivateData());
		self::assertSame([[7], $tables], [$exif->getIfd0()->getTag(259)->getValues(), $exif->getIfd0()->getTagValue(347)]);
		self::assertSame([], $exif->getUnreadData());
		self::assertSame(0, $exif->clearPrivateData(), 'and a second scrub finds nothing');

		// Only a category the scrub asks for cuts it, as only one removes a field.
		$again = $this->block([[259, TIFFDataType::UShort, [7, 7]], [347, TIFFDataType::Undefined, $tables]], true);
		self::assertSame(0, $again->clearPrivateData(PrivacyCategory::Location));
		self::assertSame([7, 7], $again->getIfd0()->getTag(259)->getValues());

		// A whole number stored in a byte is the number, as other readers take it: what it
		// rules is judged by it, and a scrub writes it as a SHORT -- and, once more, nothing.
		// Removed, a BitsPerSample stored so left the picture read as one bit a sample.
		$byte = $this->block([[259, TIFFDataType::UByte, [7]], [347, TIFFDataType::Undefined, $tables]], true);
		self::assertSame([259 => 'misheld', 347 => 'kept'], array_map(static fn (array $is): string => $is[0] === 0 ? 'kept' : ($is[1] ? 'misheld' : 'unknown'), $byte->classified()));
		self::assertSame(1, $byte->clearPrivateData());
		$compression = $byte->getIfd0()->getTag(259);
		self::assertSame([TIFFDataType::UShort, [7], $tables], [$compression->getType(), $compression->getValues(), $byte->getIfd0()->getTagValue(347)]);
		self::assertSame(0, $byte->clearPrivateData());
		$depths = $this->block([[258, TIFFDataType::UByte, [8, 8, 8]], [277, TIFFDataType::UByte, [3]]], true);
		self::assertSame(2, $depths->clearPrivateData());
		$fields = array_map(static fn ($tag): array => [$tag->getType(), $tag->getValues()], $depths->getIfd0()->getTags());
		self::assertSame([258 => [TIFFDataType::UShort, [8, 8, 8]], 277 => [TIFFDataType::UShort, [3]]], $fields);
		self::assertSame(0, $depths->clearPrivateData());
		// A signed byte is written as a signed SHORT; a field of fewer values than its tag
		// takes is no value of it at any length, and goes whole.
		$signed = $this->block([[274, TIFFDataType::SByte, [1]], [530, TIFFDataType::UShort, [2]]], true);
		self::assertSame(2, $signed->clearPrivateData());
		$fields = array_map(static fn ($tag): array => [$tag->getType(), $tag->getValues()], $signed->getIfd0()->getTags());
		self::assertSame([274 => [TIFFDataType::SShort, [1]]], $fields);
	}

	public function testAFieldWithALayoutOfItsOwnIsHeldToThatLayout()
	{
		$u = TIFFDataType::Undefined;
		$opcode = static fn (int $id, string $data): string => pack('NNNN', $id, 0x01030000, 0, strlen($data)) . $data;
		$tables = "\xFF\xD8" . self::Dqt . self::Dht . "\xFF\xDD\x00\x04\x00\x08\xFF\xD9";
		$profile = ICCProfileBuilder::sRgb();
		$private = ICCProfile::parse($profile);
		$private->setTag('zzzz', "data\0\0\0\0SECRET-private");
		$pim = new PrintIM();
		$pim->setEntry(1, 2);
		$cases = [
			// The least and the greatest of the samples: no more of them than the picture has samples.
			'one for each sample' => ['kept', 340, [[277, TIFFDataType::UShort, [3]], [340, TIFFDataType::UShort, [0, 0, 0]]]],
			'more than the samples' => ['misheld', 340, [[277, TIFFDataType::UShort, [3]], [340, TIFFDataType::UShort, [0, 0, 0, 83, 69]]]],
			'a range for each ink' => ['kept', 336, [[277, TIFFDataType::UShort, [1]], [336, TIFFDataType::UByte, [0, 255]]]],
			'more ranges than inks' => ['misheld', 336, [[336, TIFFDataType::UByte, [0, 255, 83, 69]]]],
			// A version is four digits.
			'a version' => ['kept', 36864, [[36864, $u, '0232']]],
			'four bytes that are no version' => ['misheld', 36864, [[36864, $u, 'SECR']]],
			// The colors of a mosaic, each one of seven.
			'component colors' => ['kept', 37121, [[37121, $u, "\1\2\3\0"]]],
			'four bytes that are no colors' => ['misheld', 37121, [[37121, $u, 'SECR']]],
			'a mosaic of DNG' => ['kept', 33422, [[33422, TIFFDataType::UByte, [0, 1, 1, 2]]]],
			'a mosaic of Exif, counted high byte first' => ['kept', 41730, [[41730, $u, "\0\2\0\2\0\1\1\2"]]],
			'a mosaic of Exif, counted low byte first' => ['kept', 41730, [[41730, $u, "\2\0\2\0\0\1\1\2"]]],
			'a mosaic of other than its counts' => ['misheld', 41730, [[41730, $u, "\0\2\0\2\0\1\1\2\1"]]],
			'a mosaic of no colors' => ['misheld', 41730, [[41730, $u, "\0\2\0\2SECR"]]],
			// A count and that many pairs.
			'learning intentions' => ['kept', 37511, [[37511, $u, "\0\2\0\1\0\1\0\2\0\1"]]],
			'intentions of another count' => ['misheld', 37511, [[37511, $u, "\0\1\0\1\0\1SECRET"]]],
			'no intentions at all' => ['misheld', 37511, [[37511, $u, "\0\0SECRET"]]],
			// A list of opcodes a converter runs, to the last byte.
			'an opcode list' => ['kept', 51008, [[51008, $u, pack('N', 2) . $opcode(1, 'abcd') . $opcode(9, '')]]],
			'an empty opcode list' => ['kept', 51009, [[51009, $u, pack('N', 0)]]],
			'an opcode no converter runs' => ['misheld', 51008, [[51008, $u, pack('N', 1) . $opcode(99, 'SECRET')]]],
			'bytes after the last opcode' => ['misheld', 51022, [[51022, $u, pack('N', 1) . $opcode(1, '') . 'SECRET']]],
			'fewer opcodes than it counts' => ['misheld', 51008, [[51008, $u, pack('N', 3) . $opcode(1, '')]]],
			// A PrintIM block that is its entries and nothing else.
			'a PrintIM block' => ['kept', EXIF::PimTag, [[EXIF::PimTag, $u, $pim->toBinary()]]],
			'a PrintIM block with more in it' => ['misheld', EXIF::PimTag, [[EXIF::PimTag, $u, $pim->toBinary() . 'SECRET']]],
			'no PrintIM block' => ['misheld', EXIF::PimTag, [[EXIF::PimTag, $u, 'SECRET']]],
			// A color profile that holds no tag of unknown purpose.
			'a color profile' => ['kept', EXIF::IccTag, [[EXIF::IccTag, $u, $profile]]],
			'a profile with a tag of its own' => ['misheld', EXIF::IccTag, [[EXIF::IccTag, $u, $private->toBinary()]]],
			'no profile' => ['misheld', 50831, [[50831, $u, str_repeat('SECRET', 30)]]],
			// A color map, in a picture that is palette-colored.
			'a color map' => ['kept', 320, [[262, TIFFDataType::UShort, [3]], [258, TIFFDataType::UShort, [2]], [320, TIFFDataType::UShort, array_fill(0, 12, 0)]]],
			'a color map of an indexed picture' => ['kept', 320, [[346, TIFFDataType::UShort, [1]], [320, TIFFDataType::UShort, array_fill(0, 6, 0)]]],
			'a color map of another length' => ['misheld', 320, [[262, TIFFDataType::UShort, [3]], [258, TIFFDataType::UShort, [2]], [320, TIFFDataType::UShort, array_fill(0, 9, 0)]]],
			'a color map no picture uses' => ['misheld', 320, [[262, TIFFDataType::UShort, [2]], [258, TIFFDataType::UShort, [8]], [320, TIFFDataType::UShort, array_fill(0, 768, 0)]]],
			'a color map of a depth no palette has' => ['misheld', 320, [[262, TIFFDataType::UShort, [3]], [258, TIFFDataType::UShort, [0]], [320, TIFFDataType::UShort, [0, 0, 0]]]],
			// The names of the inks, in a separated picture that is not CMYK.
			'ink names' => ['kept', 333, [[262, TIFFDataType::UShort, [5]], [332, TIFFDataType::UShort, [2]], [334, TIFFDataType::UShort, [2]], [333, TIFFDataType::Ascii, "gold\0silver\0"]]],
			'ink names of a CMYK picture' => ['misheld', 333, [[262, TIFFDataType::UShort, [5]], [333, TIFFDataType::Ascii, "c\0m\0y\0k\0"]]],
			'ink names of a picture with no inks' => ['misheld', 333, [[262, TIFFDataType::UShort, [2]], [332, TIFFDataType::UShort, [2]], [333, TIFFDataType::Ascii, "a\0b\0c\0d\0"]]],
			'more names than inks' => ['misheld', 333, [[262, TIFFDataType::UShort, [5]], [332, TIFFDataType::UShort, [2]], [334, TIFFDataType::UShort, [1]], [333, TIFFDataType::Ascii, "gold\0SECRET\0"]]],
			// The tables of a picture stored as JPEG streams.
			'JPEG tables' => ['kept', 347, [[259, TIFFDataType::UShort, [7]], [347, $u, $tables]]],
			'JPEG tables of a picture that is not JPEG' => ['misheld', 347, [[259, TIFFDataType::UShort, [5]], [347, $u, $tables]]],
			'tables with no end' => ['misheld', 347, [[259, TIFFDataType::UShort, [7]], [347, $u, "\xFF\xD8\xFF\xDB\x00\x04ab"]]],
			'a segment that is no table' => ['misheld', 347, [[259, TIFFDataType::UShort, [7]], [347, $u, "\xFF\xD8\xFF\xFE\x00\x08SECRET\xFF\xD9"]]],
			'a table shorter than its length' => ['misheld', 347, [[259, TIFFDataType::UShort, [7]], [347, $u, "\xFF\xD8\xFF\xDB\x00\x01ab\xFF\xD9"]]],
			'bytes between the tables' => ['misheld', 347, [[259, TIFFDataType::UShort, [34892]], [347, $u, "\xFF\xD8\xFF\xDB\x00\x04abSEC\xFF\xD9"]]],
		];
		$wrong = [];
		foreach ($cases as $name => [$expected, $id, $fields]) {
			$verdict = $this->verdict($fields, $id);
			if ($verdict !== $expected) {
				$wrong[] = "$name: $verdict";
			}
		}
		self::assertSame([], $wrong);
	}

	public function testJpegTablesAreKeptWithTheSegmentsADecoderReadsAndCutToThem()
	{
		// Tables beside Adobe's segment were removed whole, and with them the picture: the
		// strips name no tables of their own.  That segment is the picture's, and anything
		// else -- a comment, another application's segment, what follows the end -- is cut
		// away from the tables, which stay.
		$u = TIFFDataType::Undefined;
		$dqt = self::Dqt;
		$dht = self::Dht;
		$adobe = "\xFF\xEE\x00\x0EAdobe\x00\x64\x00\x00\x00\x00\x01";
		$tables = "\xFF\xD8" . $dqt . $adobe . $dht . "\xFF\xD9";
		$kept = $this->block([[259, TIFFDataType::UShort, [7]], [347, $u, $tables]], true);
		self::assertSame([0, $tables], [$kept->clearPrivateData(), $kept->getIfd0()->getTagValue(347)]);

		$cases = [
			'a comment among them' => "\xFF\xD8" . $dqt . "\xFF\xFE\x00\x08SECRET" . $adobe . $dht . "\xFF\xD9",
			'another application segment' => "\xFF\xD8\xFF\xE1\x00\x08SECRET" . $dqt . $adobe . $dht . "\xFF\xD9",
			'zeros after the end' => $tables . str_repeat("\0", 6),
			'fill before a marker' => "\xFF\xD8" . $dqt . "\xFF" . $adobe . $dht . "\xFF\xD9",
			'more in Adobe\'s segment than it has' => "\xFF\xD8" . $dqt . "\xFF\xEE\x00\x14" . substr($adobe, 4) . 'SECRET' . $dht . "\xFF\xD9",
			'more in a table segment than its table' => "\xFF\xD8\xFF\xDB\x00\x49" . substr($dqt, 4) . 'SECRET' . $adobe . $dht . "\xFF\xD9",
			'a table segment of no table' => "\xFF\xD8\xFF\xC4\x00\x08SECRET" . $dqt . $adobe . $dht . "\xFF\xD9",
			'a frame after them' => "\xFF\xD8" . $dqt . $adobe . $dht . "\xFF\xC0\x00\x0BSECRET!!!\xFF\xD9",
		];
		$wrong = [];
		foreach ($cases as $name => $bytes) {
			$exif = $this->block([[259, TIFFDataType::UShort, [7]], [347, $u, $bytes]], true);
			$state = [$exif->clearPrivateData(), $exif->getIfd0()->getTagValue(347), $exif->clearPrivateData()];
			if ($state !== [1, $tables, 0]) {
				$wrong[$name] = $state;
			}
		}
		self::assertSame([], $wrong);

		// A restart interval is two bytes and the conditioning of an arithmetic coder two
		// for each of its tables, and either is kept without what follows it.
		$interval = "\xFF\xDD\x00\x04\x00\x08";
		$conditioning = "\xFF\xCC\x00\x04\x00\x10";
		$long = $this->block([[259, TIFFDataType::UShort, [7]], [347, $u, "\xFF\xD8\xFF\xDD\x00\x0A\x00\x08SECRET\xFF\xCC\x00\x0A\x00\x10SECRET" . $dqt . "\xFF\xD9"]], true);
		$found = [$long->clearPrivateData(), $long->getIfd0()->getTagValue(347), $long->clearPrivateData()];
		self::assertSame([1, "\xFF\xD8" . $interval . $conditioning . $dqt . "\xFF\xD9", 0], $found);

		// A bare JFIF header is the picture's as Adobe's segment is; bytes that begin no
		// JPEG stream are no tables, and go whole.
		$jfif = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x02\x00\x00\x48\x00\x48\x00\x00" . $dqt . $dht . "\xFF\xD9";
		$kept = $this->block([[259, TIFFDataType::UShort, [7]], [347, $u, $jfif]], true);
		self::assertSame([0, $jfif], [$kept->clearPrivateData(), $kept->getIfd0()->getTagValue(347)]);
		$none = $this->block([[259, TIFFDataType::UShort, [7]], [347, $u, 'SECRET-no-tables']], true);
		self::assertSame([1, null], [$none->clearPrivateData(), $none->getIfd0()->getTag(347)]);
	}

	public function testIntentionsAreCountedInTheByteOrderOfTheBlock()
	{
		$exif = new TFormsEXIF();
		$exif->getIfd0()->setTagValues(37511, TIFFDataType::Undefined, "\2\0\0\1\0\1\0\2\0\1");
		$little = TFormsEXIF::fromSegment($exif->toBinary());
		$little->getTiff()->setIsByteOrderFixed(false);   // the field is judged in the order it is told
		$little->getTiff()->setIsBigEndian(false);
		self::assertSame(0, $little->classified()[37511][0]);
		$little->getTiff()->setIsBigEndian(true);
		self::assertSame(PrivacyCategory::UnknownBlock, $little->classified()[37511][0]);
	}

	public function testAJpegStreamNamedByItsOffsetIsThePictureOnlyWhereThePictureIsStoredSo()
	{
		// The offset and length of a JPEG stream in the first directory of an Exif block
		// name a preview: they stayed, with the stream, through a scrub of the thumbnails.
		$fields = [[513, TIFFDataType::ULong, [8]], [514, TIFFDataType::ULong, [4]]];
		$thumbnail = (string) PrivacyCategory::Thumbnail;
		self::assertSame($thumbnail, $this->verdict($fields, 513));
		self::assertSame($thumbnail, $this->verdict($fields, 514));
		self::assertSame($thumbnail, $this->verdict($fields, 513, true), 'nor in a TIFF file that stores its picture another way');
		$old = [...$fields, [259, TIFFDataType::UShort, [6]]];
		self::assertSame('kept', $this->verdict($old, 513, true), 'the old way of storing a JPEG picture in a TIFF file');
		self::assertSame('kept', $this->verdict($old, 514, true));
		self::assertSame($thumbnail, $this->verdict($old, 513), 'which an Exif block has no picture to store by');

		$exif = $this->block($fields);
		self::assertSame(0, $exif->clearPrivateData(PrivacyCategory::Unread));
		self::assertSame(2, $exif->clearPrivateData(PrivacyCategory::Thumbnail));
		self::assertSame([], $exif->getIfd0()->getTags());
	}

	public function testCalibrationsTheSignaturesWithholdFromThePictureAreNoPartOfIt()
	{
		$matrix = [50723, TIFFDataType::SRational, array_fill(0, 9, [1, 1])];
		$camera = static fn (string $text): array => [50931, TIFFDataType::Ascii, $text . "\0"];
		$profile = static fn (string $text): array => [50932, TIFFDataType::Ascii, $text . "\0"];
		$unknown = (string) PrivacyCategory::UnknownBlock;
		// A converter applies a calibration where the two signatures are the same text.
		self::assertSame('kept', $this->verdict([$matrix], 50723), 'neither stated: the same empty text');
		self::assertSame('kept', $this->verdict([$matrix, $camera('one'), $profile('one')], 50723));
		// The signatures are text of the writer's choosing, and of unknown purpose; removed
		// alone, they would bring into use a calibration the picture was developed without.
		self::assertSame($unknown, $this->verdict([$matrix, $camera('one'), $profile('one')], 50931));
		self::assertSame($unknown, $this->verdict([$matrix, $camera('one'), $profile('two')], 50723));
		self::assertSame($unknown, $this->verdict([$matrix, $camera('SECRET')], 50723));

		$exif = $this->block([$matrix, [50724, TIFFDataType::SRational, array_fill(0, 9, [1, 1])], $camera('SECRET'), [256, TIFFDataType::UShort, [640]]]);
		self::assertSame(['fields of unknown purpose' => '3 fields, 151 bytes: not a field this library knows'], $exif->getUnreadData());
		self::assertSame(3, $exif->clearPrivateData());
		self::assertSame([256], array_keys($exif->getIfd0()->getTags()));
	}

	public function testAPointerIsKeptAsTheDirectoriesItLeadsTo()
	{
		$exif = new TFormsEXIF();
		$exif->getIfd0()->setTagValues(256, TIFFDataType::UShort, [640]);
		$exif->getExifIfd(true)->setTagValues(33437, TIFFDataType::URational, [[28, 10]]);
		$read = TFormsEXIF::fromSegment($exif->toBinary());
		self::assertSame([0, false], $read->classified()[TIFFDocument::ExifIfdTag], 'a pointer whose directory was read');
		// One that leads to no directory says nothing of the picture, and written back it
		// names a place in a file that holds something else there.
		self::assertSame('misheld', $this->verdict([[TIFFDocument::ExifIfdTag, TIFFDataType::ULong, [4000]]], TIFFDocument::ExifIfdTag));
		self::assertSame('misheld', $this->verdict([[TIFFDocument::ExifIfdTag, TIFFDataType::Ascii, "SECRET\0"]], TIFFDocument::ExifIfdTag));
	}

	public function testTheProfileFieldOfATiffFileIsItsContainersToJudge()
	{
		// The file reads its color profile from this field, reports on it and cleans it.
		$fields = [[EXIF::IccTag, TIFFDataType::Undefined, str_repeat('no profile ', 20)]];
		self::assertSame('kept', $this->verdict($fields, EXIF::IccTag, true));
		self::assertSame('misheld', $this->verdict($fields, EXIF::IccTag, false));
	}

	public function testAFieldSetByNameIsWrittenInATypeItsTagTakes()
	{
		// Text was written as ASCII and whole numbers as Longs whatever the field took: a
		// version set by name was five bytes of text, and a scrub of everything removed it
		// as a field holding other than it is defined to.
		TestExtensions::requireIconv();
		$exif = new EXIF();
		$exif->getIfd0()->setTagValues(256, TIFFDataType::ULong, [640]);
		$exif->getIfd0()->setTagValues(282, TIFFDataType::Float, [72.0]);
		$values = [
			'ExifVersion' => '0232',                      // bytes of no type, four digits
			'FlashpixVersion' => '0100',
			'Orientation' => 6,                           // a Short where it fits
			'ISOSpeed' => 400,                            // defined as a Long
			'ExposureBiasValue' => 1.5,                   // defined as signed
			'FNumber' => 4,                               // a whole number in a field of rationals
			'FocalLength' => [[50, 1]],
			'GPSAltitudeRef' => 0,                        // defined as a Byte
			'GPSVersionID' => [2, 3, 0, 0],
			'GPSProcessingMethod' => 'GPS',               // character-coded
			'FileSource' => 3,                            // one byte of no type
			'ComponentsConfiguration' => [1, 2, 3, 0],
			'ImageWidth' => 320,                          // the Long it has
			'XResolution' => 96,                          // the float it has
			'Artist' => 'Åse',                            // a field there is no form for: text
			'ImageDescription' => 70000,                  // and a number by its range
			'Copyright' => -2.5,
			'UserComment' => 'Größe',
		];
		foreach ($values as $name => $value) {
			self::assertTrue($exif->setValueByName($name, $value), $name);
		}
		$round = EXIF::fromSegment($exif->toBinary());
		$types = [];
		foreach (array_keys($values) as $name) {
			$types[$name] = $round->getTagByName($name)->getType();
		}
		self::assertSame([
			'ExifVersion' => TIFFDataType::Undefined, 'FlashpixVersion' => TIFFDataType::Undefined,
			'Orientation' => TIFFDataType::UShort, 'ISOSpeed' => TIFFDataType::ULong,
			'ExposureBiasValue' => TIFFDataType::SRational, 'FNumber' => TIFFDataType::URational,
			'FocalLength' => TIFFDataType::URational, 'GPSAltitudeRef' => TIFFDataType::UByte,
			'GPSVersionID' => TIFFDataType::UByte, 'GPSProcessingMethod' => TIFFDataType::Undefined,
			'FileSource' => TIFFDataType::Undefined, 'ComponentsConfiguration' => TIFFDataType::Undefined,
			'ImageWidth' => TIFFDataType::ULong, 'XResolution' => TIFFDataType::Float,
			'Artist' => TIFFDataType::Utf8, 'ImageDescription' => TIFFDataType::ULong,
			'Copyright' => TIFFDataType::SRational, 'UserComment' => TIFFDataType::Undefined,
		], $types);
		self::assertSame(['0232', 'GPS', 'Größe', '96 pixels per \'Resolution Unit\''], [
			$round->getTextByName('ExifVersion'), $round->getTextByName('GPSProcessingMethod'),
			$round->getTextByName('UserComment'), $round->getTextByName('XResolution'),
		]);
		// Every field kept for the picture is in the form a scrub keeps.
		self::assertSame([], $round->getUnreadData());
	}

	public function testTheWindowsFieldsSetByNameAreTheUtf16TextWindowsStores()
	{
		// XPTitle and the other Windows fields are UTF-16LE text, ended by a zero, in
		// bytes.  Set by name they were written as ASCII, which Windows shows as other
		// characters, and read back as numbers.
		TestExtensions::requireIconv();
		$exif = new EXIF();
		$exif->setSignature('');
		$text = ['XPTitle' => 'Größe 😀', 'XPComment' => 'a comment', 'XPAuthor' => 'Jane', 'XPKeywords' => 'one;two', 'XPSubject' => ''];
		foreach ($text as $name => $value) {
			self::assertTrue($exif->setValueByName($name, $value), $name);
		}
		$round = EXIF::fromTiffString($exif->toBinary());
		$read = [];
		foreach (array_keys($text) as $name) {
			$tag = $round->getTagByName($name);
			$read[$name] = [$tag->getType(), $tag->getBytes(), $round->getTextByName($name)];
		}
		self::assertSame(array_map(static fn (string $value): array => [TIFFDataType::UByte, iconv('UTF-8', 'UTF-16LE', $value) . "\0\0", $value], $text), $read);
		// A field holding the bytes is the text they are, and one some writer stored as
		// text is that text; bytes that are no UTF-16 are shown as the numbers they are.
		$ifd0 = $round->getIfd0();
		$ifd0->setTagValues(40091, TIFFDataType::Ascii, "Plain\0");
		$ifd0->setTagValues(40092, TIFFDataType::UByte, [0x48, 0, 0x69, 0]);
		$ifd0->setTagValues(40093, TIFFDataType::UByte, [0x48, 0, 0x69]);
		$ifd0->setTagValues(40094, TIFFDataType::Undefined, "H\0i\0\0\0");
		self::assertSame(['Plain', 'Hi', '72, 0, 105', 'Hi'], [
			$round->getTextByName('XPTitle'), $round->getTextByName('XPComment'),
			$round->getTextByName('XPAuthor'), $round->getTextByName('XPKeywords'),
		]);
		// The bytes themselves may be given, and are kept as the bytes Windows stores.
		self::assertTrue($round->setValueByName('XPSubject', [0x48, 0, 0x69, 0, 0, 0]));
		self::assertSame([TIFFDataType::UByte, 'Hi'], [$round->getTagByName('XPSubject')->getType(), $round->getTextByName('XPSubject')]);
		// Text that does not read back as itself is refused before anything changes.
		foreach (["\xFF\xFE", "ends in a zero\0"] as $value) {
			try {
				$round->setValueByName('XPTitle', $value);
				self::fail('written: ' . bin2hex($value));
			} catch (\InvalidArgumentException $e) {
				self::assertSame('The text cannot be written as UTF-16LE: it holds what that character code has no way to write, or is not UTF-8.', $e->getMessage());
			}
		}
		self::assertSame('Plain', $round->getTextByName('XPTitle'));
		// And the fields go with the categories of what they say.
		self::assertSame(1, $round->clearPrivateData(PrivacyCategory::Author));
		self::assertSame([null, 'Plain'], [$round->getTagByName('XPAuthor'), $round->getTextByName('XPTitle')]);
	}

	public function testTheLeastAndGreatestSampleValuesSetByNameAreInTheTypeOfTheSamples()
	{
		// TIFF 6.0 gives SMinSampleValue and SMaxSampleValue the type of the samples.  They
		// had no name to be set by, and the form they are kept in, asked of whole numbers,
		// chose a rational; a value for each of three samples was refused, the rule being
		// asked of a directory with no samples per pixel.
		$pictures = [
			'no fields: one sample of a bit' => [[], [0, 1], TIFFDataType::UByte],
			'8-bit' => [[258 => [8]], [16, 235], TIFFDataType::UByte],
			'16-bit, three samples' => [[258 => [16, 16, 16], 277 => [3]], [[0, 0, 0], [65535, 65535, 65535]], TIFFDataType::UShort],
			'32-bit' => [[258 => [32]], [0, 70000], TIFFDataType::ULong],
			'8-bit signed' => [[258 => [8], 339 => [2]], [-128, 127], TIFFDataType::SByte],
			'16-bit signed' => [[258 => [16], 339 => [2]], [-300, 300], TIFFDataType::SShort],
			'32-bit signed' => [[258 => [32], 339 => [2]], [-70000, 70000], TIFFDataType::SLong],
			'32-bit floating point' => [[258 => [32], 339 => [3]], [-1.5, 2], TIFFDataType::Float],
			'64-bit floating point' => [[258 => [64], 339 => [3]], [0, 0.25], TIFFDataType::Double],
		];
		$written = [];
		$refused = [];
		foreach ($pictures as $picture => [$fields, [$low, $high], $type]) {
			$exif = new EXIF();
			$exif->setSignature('');
			foreach ($fields as $id => $values) {
				$exif->getIfd0()->setTagValues($id, TIFFDataType::UShort, $values);
			}
			$exif->setValueByName('SMinSampleValue', $low);
			$exif->setValueByName('SMaxSampleValue', $high);
			$round = EXIF::fromTiffString($exif->toBinary());
			$written[$picture] = [$round->getTagByName('SMinSampleValue')->getType(), $round->getTagByName('SMaxSampleValue')->getType()];
			// A value the samples cannot be is no sample value.
			foreach (['past the samples' => 1 << 40, 'a fraction of whole samples' => 0.5, 'more values than samples' => [0, 0, 0, 0]] as $why => $value) {
				try {
					$round->setValueByName('SMinSampleValue', $value);
				} catch (\InvalidArgumentException $e) {
					$refused[$picture][] = $why;
				}
			}
		}
		self::assertSame(array_map(static fn (array $picture): array => [$picture[2], $picture[2]], $pictures), $written);
		$wholeOnly = ['past the samples', 'a fraction of whole samples', 'more values than samples'];
		self::assertSame(array_map(static fn (array $picture): array => in_array($picture[2], [TIFFDataType::Float, TIFFDataType::Double], true)
			? ['more values than samples'] : $wholeOnly, $pictures), $refused);
	}

	public function testAValueAFieldSetByNameCannotHoldIsRefusedBeforeAnythingChanges()
	{
		$refused = [];
		$cases = [
			['ExifVersion', '02320'],                     // five digits where four are
			['ExifVersion', 'abcd'],                      // not digits
			['Orientation', 'six'],                       // text for a number
			['Orientation', 1 << 40],                     // past every whole number of the type
			['FNumber', [[1, 2, 3]]],                     // no rational
			['FNumber', []],                              // nothing
			['FNumber', 'f/4'],
			['GPSLatitudeRef', 5],                        // a number for text
			['GPSLatitude', [1.5, 'x']],
			['GPSDifferential', '1'],                     // text for a field of numbers that takes a Byte
			['Artist', "\xFF\xFE"],                       // text that is not UTF-8
			['ComponentsConfiguration', [1, 2, 3, 0, 4]], // a count the field does not have
		];
		foreach ($cases as [$name, $value]) {
			$exif = new EXIF();
			try {
				$exif->setValueByName($name, $value);
			} catch (\InvalidArgumentException $e) {
				$refused[] = $name;
				self::assertSame([[], null, null], [$exif->getIfd0()->getTags(), $exif->getGpsIfd(), $exif->getExifIfd()], "$name: nothing changed");
			}
		}
		self::assertSame(array_column($cases, 0), $refused);
		self::assertSame('The Exif field \'Orientation\' cannot hold the string given: no type, count or layout the field takes holds it.', (function (): string {
			try {
				(new EXIF())->setValueByName('Orientation', 'six');
			} catch (\InvalidArgumentException $e) {
				return $e->getMessage();
			}
			return '';
		})());
		try {
			(new EXIF())->setValueByName('FNumber', [NAN]);
			self::fail('a float that is no number was written');
		} catch (\InvalidArgumentException $e) {
			self::assertStringContainsString('NAN given', $e->getMessage());
		}
		// Removing a field makes no directory to remove it from.
		$exif = new EXIF();
		self::assertTrue($exif->setValueByName('GPSLatitude', null));
		self::assertNull($exif->getGpsIfd());
	}

	public function testAPositionOrAMeasureThatIsNoNumberIsRefusedBeforeAnythingChanges()
	{
		// Converted to the whole numbers a field holds, a value that is not a number was
		// written as zero, and is a warning of PHP's own from PHP 8.5 on.
		$exif = new EXIF();
		$refused = [];
		$calls = [
			'setLatitude' => [NAN, INF, -INF, 90.5, -91.0],
			'setLongitude' => [NAN, INF, 180.5],
			'setAltitude' => [NAN, -INF, 1.0E+300],
		];
		foreach ($calls as $setter => $values) {
			foreach ($values as $value) {
				try {
					$exif->$setter($value);
				} catch (\InvalidArgumentException $e) {
					$refused[] = $e->getMessage();
				}
			}
		}
		self::assertCount(11, $refused);
		self::assertSame('GPS latitude must be a number from -90 to 90; NAN given.', $refused[0]);
		self::assertSame('GPS altitude must be a number from -4294967.295 to 4294967.295; 1.0E+300 given.', $refused[10]);
		self::assertNull($exif->getGpsIfd(), 'and no directory was made for a position that was refused');

		try {
			$exif->setValueByName('FNumber', NAN);
			self::fail('a float that is no number was written');
		} catch (\InvalidArgumentException $e) {
			self::assertSame('The Exif field \'FNumber\' must be a number from -4294.967295 to 4294.967295; NAN given.', $e->getMessage());
		}
		self::assertNull($exif->getExifIfd());
		self::assertFalse($exif->setValueByName('NoSuchField', NAN), 'a name that is no field is still only that');

		// What is a position is taken as before.
		$exif->setLatitude(-90.0);
		$exif->setLongitude(180.0);
		$exif->setAltitude(-12.5);
		self::assertSame([-90.0, 180.0, -12.5], [$exif->getLatitude(), $exif->getLongitude(), $exif->getAltitude()]);
		$exif->setLatitude(null);
		$exif->setAltitude(null);
		self::assertNull($exif->getLatitude());
	}
}

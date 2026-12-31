<?php

use Belisoful\Image\AVIImage;
use Belisoful\Image\BMFF\BMFFItem;
use Belisoful\Image\BMFFFile;
use Belisoful\Image\Compression\GIFLZWCompressor;
use Belisoful\Image\GIF\GIFFrame;
use Belisoful\Image\GIFImage;
use Belisoful\Image\ImageFile;
use Belisoful\Image\JPEGImage;
use Belisoful\Image\JXLImage;
use Belisoful\Image\Meta\EXIF;
use Belisoful\Image\Meta\EXIFAudio;
use Belisoful\Image\Meta\IPTC;
use Belisoful\Image\Meta\IPTCTags;
use Belisoful\Image\Meta\JFXX;
use Belisoful\Image\Meta\JUMBF\JUMBFBox;
use Belisoful\Image\Meta\XMP;
use Belisoful\Image\PhotoshopIRB;
use Belisoful\Image\PhotoshopResource;
use Belisoful\Image\PNGImage;
use Belisoful\Image\PrivacyCategory;
use Belisoful\Image\RIFFContainer;
use Belisoful\Image\TIFF\TIFFDataType;
use Belisoful\Image\TIFF\TIFFIfd;
use Belisoful\Image\TIFFImage;
use Belisoful\Image\WebPImage;

/** A container with no place of its own for anything: what the base class says of one. */
class TBareImage extends ImageFile
{
	protected function parse(): void
	{
	}

	protected function compose(): string
	{
		return '';
	}

	public function getFormat(): string
	{
		return 'bare';
	}

	public function streamTo(mixed $target): int
	{
		return 0;
	}

	public function getXMP(): ?XMP
	{
		return null;
	}

	public function setXMP(?XMP $xmp): void
	{
	}

	public function getXmpText(): ?string
	{
		return null;
	}

	public function setXmpText(?string $xmp): void
	{
	}
}

/** Stands in for an installation without ext-dom, which is suggested and not required. */
class TNoDomXMP extends XMP
{
	protected static function hasDom(): bool
	{
		return false;
	}
}

/** A JPEG whose packets are read by a class that has no DOM to read them with. */
class TNoDomJPEG extends JPEGImage
{
	public const XmpClass = TNoDomXMP::class;
}

/** Has no room in its budget to make a preview again, nor to read one. */
abstract class TNoRoomImage extends ImageFile
{
	public static function allowsPreviewCut(int $length): bool
	{
		return false;
	}
}

/** Reads its thumbnails beside an image class with no room for them, and lists the queries it makes for them. */
class TNoRoomXMP extends XMP
{
	public const ImageClass = TNoRoomImage::class;

	/** @var string[] The queries made. */
	public static array $queries = [];

	protected function queryNodes(\DOMXPath $xpath, string $expression, \DOMNode $context): \DOMNodeList|false
	{
		self::$queries[] = $expression;
		return parent::queryNodes($xpath, $expression, $context);
	}

	/** @var int The bytes of thumbnail text read. */
	public static int $read = 0;

	protected static function readPiece(\DOMText $piece): string
	{
		$text = parent::readPiece($piece);
		self::$read += strlen($text);
		return $text;
	}
}

/** A JPEG whose scrub is refused part-way, after the file was counted among those gone through. */
class TRefusedScrubJPEG extends JPEGImage
{
	protected function clearFormatPrivateData(int $types): int
	{
		throw new \LogicException('refused');
	}
}

/**
 * What a file holds that the library does not read.  A scrub by category cleans what is
 * read; the rest it cannot look inside, so it is reported ({@see ImageFile::getUnreadData()})
 * and removed whole only when its own flag is asked for, as every flag is by default.
 *
 * Each test plants a marker — `SECRET-` and where it is — in every place its format can
 * hold metadata that the library does not model: a second copy of a carrier, one that
 * does not parse, another tool's form of one, a vendor's block, data after the end of the
 * picture.  A scrub of everything must leave none of them in the file; a scrub of one
 * category must leave them all, and the report must say they are there.
 */
class UnreadDataTest extends PHPUnit\Framework\TestCase
{
	/**
	 * Builds an Exif block that names an artist.
	 * @param string $artist The marker.
	 * @param bool $segment Whether to give it the signature a JPEG segment carries.
	 * @return string The block.
	 */
	private function exif(string $artist, bool $segment = false): string
	{
		$exif = new EXIF();
		$exif->setValueByName('Artist', $artist);
		$exif->setSignature($segment ? EXIF::ExifSignature : '');
		return $exif->toBinary();
	}

	/**
	 * Wraps segments in the smallest JPEG that holds them.
	 * @param string $segments The segments after the start of image.
	 * @param string $trailing Bytes after the end of image.
	 * @return string The JPEG bytes.
	 */
	private function jpeg(string $segments, string $trailing = ''): string
	{
		return "\xFF\xD8" . $segments
			. "\xFF\xDB" . pack('n', 67) . "\0" . str_repeat("\x01", 64)
			. "\xFF\xC0" . pack('nCnnC', 11, 8, 1, 1, 1) . "\x01\x11\x00"
			. "\xFF\xDA" . pack('nC', 8, 1) . "\x01\x00\x00\x3F\x00" . "\x00\xFF\xD9" . $trailing;
	}

	/**
	 * Returns an XMP packet that holds nothing: one the library reads.
	 * @return string The packet text.
	 */
	private function packet(): string
	{
		return (new XMP())->toPacketText();
	}

	private function segment(int $marker, string $payload): string
	{
		return "\xFF" . chr($marker) . pack('n', strlen($payload) + 2) . $payload;
	}

	private function pngChunk(string $type, string $data): string
	{
		return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
	}

	private function png(string $chunks): string
	{
		return "\x89PNG\r\n\x1A\n" . $this->pngChunk('IHDR', pack('NNCCCCC', 1, 1, 8, 0, 0, 0, 0)) . $chunks
			. $this->pngChunk('IDAT', (string) gzcompress("\0\0")) . $this->pngChunk('IEND', '');
	}

	/**
	 * Asserts the three behaviours every container owes its unread data: a scrub of one
	 * category leaves it and the report names it, each flag removes its own kind, and a
	 * scrub of everything leaves no marker.
	 * @param string $bytes The file.
	 * @param array<string, int> $expected The names the report gives, each with its flag.
	 * @param string[] $kept Markers a scrub of everything must leave: what is the picture's.
	 * @param ?callable(string): (EXIFAudio|ImageFile) $open Reads the file; null for {@see ImageFile::fromString()}.
	 * @return EXIFAudio|ImageFile The file after a scrub of everything, read back.
	 */
	private function assertUnread(string $bytes, array $expected, array $kept = [], ?callable $open = null): ImageFile|EXIFAudio
	{
		$open ??= ImageFile::fromString(...);
		$markers = static function (string $data): array {
			preg_match_all('/(?:SECRET|KEEP)-[A-Za-z0-9]+/', $data, $found);
			$found = array_values(array_unique($found[0]));
			sort($found);
			return $found;
		};
		$planted = $markers($bytes);

		// One category: nothing unread is touched, and the report says what is there.
		$file = $open($bytes);
		$file->clearPrivateData(PrivacyCategory::Interoperability);
		self::assertSame($planted, $markers($file->toBinary()), 'a scrub of one category leaves what is not read');
		$file = $open($bytes);
		$report = $file->getUnreadData();
		self::assertSame(array_keys($expected), array_keys($report));
		foreach ($expected as $name => $flag) {
			self::assertSame($report[$name], $file->getUnreadData($flag)[$name] ?? null, "$name is reported under its flag");
			self::assertSame([], array_intersect_key($file->getUnreadData(PrivacyCategory::Unread & ~$flag), [$name => 1]), "$name is under no other flag");
		}
		self::assertSame($file->toBinary(), $open($bytes)->toBinary(), 'the report changes nothing');

		// Each flag removes its own kinds and no others.
		foreach (array_unique($expected) as $flag) {
			$file = $open($bytes);
			// At least one for each kind.
			self::assertGreaterThanOrEqual(count(array_keys($expected, $flag, true)), $file->clearPrivateData($flag));
			$left = array_keys($open($file->toBinary())->getUnreadData());
			self::assertSame(array_keys(array_filter($expected, static fn (int $each): bool => $each !== $flag)), $left);
		}

		// Everything: no marker of a person is left, the file still reads, and a second scrub finds nothing.
		$file = $open($bytes);
		// A preview goes whole, and is one whatever it holds.
		$things = array_unique(preg_replace('/ holding .*/', '', array_keys($expected)));
		self::assertGreaterThanOrEqual(count($things), $file->clearPrivateData());
		$out = $file->toBinary();
		self::assertSame($kept, $markers($out));
		$round = $open($out);
		self::assertSame([], $round->getUnreadData());
		self::assertSame(0, $round->clearPrivateData());
		return $round;
	}

	public function testAPacketThatDoesNotReadIsToldFromNone(): void
	{
		// Both answer null to `getXMP()`, and a packet set in the place of the one that did
		// not read took the rest of what it held with it.
		$sound = XMP::blank()->toPacketText();
		$chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
		$png = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNC5', 1, 1, 8, 0, 0, 0, 0));
		$files = [
			'none' => new JPEGImage(),
			'PNG, none' => PNGImage::fromString($png . $chunk('tEXt', "Comment\0text")),
			'PNG, compressed and no zlib stream' => PNGImage::fromString($png . $chunk('iTXt', "XML:com.adobe.xmp\0\x01\0\0\0no stream")),
			'JPEG XL, none' => JXLImage::fromString(ContainerFixtures::jxl()),
			'JPEG XL, compressed and not opened' => JXLImage::fromString(ContainerFixtures::jxl() . ContainerFixtures::box('brob', 'xml no stream')),
			'JPEG XL, Exif compressed' => JXLImage::fromString(ContainerFixtures::jxl() . ContainerFixtures::box('brob', 'Exifno stream')),
		];
		$seen = array_map(static fn (ImageFile $file): array => [$file->hasUnreadXMP(), $file->hasXMP()], $files);
		self::assertSame([[false, false], [false, false], [true, false], [false, false], [true, false], [false, false]], array_values($seen));
		foreach (['JPEG' => new JPEGImage(), 'PNG' => $files['PNG, none'], 'JPEG XL' => $files['JPEG XL, none']] as $case => $file) {
			$file->setXmpText('<x:xmpmeta>&nbsp;');
			self::assertSame([true, false], [$file->hasUnreadXMP(), $file->hasXMP()], $case);
			$file->setXmpText($sound);
			self::assertSame([false, true], [$file->hasUnreadXMP(), $file->hasXMP()], $case);
		}

		// Of a TIFF, one too long to be read out of its source as well.
		$tiff = new TIFFImage();
		self::assertFalse($tiff->hasUnreadXMP());
		$tiff->setXmpText($sound . str_repeat(' ', 5000));
		self::assertFalse($tiff->hasUnreadXMP());
		$source = fopen('php://memory', 'w+b');
		fwrite($source, $tiff->toBinary());
		ImageFile::setMaxFileSize(4000);
		try {
			$lazy = TIFFImage::fromStreamLazy($source);
			self::assertSame([true, null], [$lazy->hasUnreadXMP(), $lazy->getXmpText()]);
		} finally {
			ImageFile::setMaxFileSize(null);
			fclose($source);
		}
	}

	public function testTheUnreadFlagsAreThreeKindsAndPartOfEverything()
	{
		self::assertSame(PrivacyCategory::TrailingData | PrivacyCategory::UnreadCarrier | PrivacyCategory::UnknownBlock, PrivacyCategory::Unread);
		self::assertSame(PrivacyCategory::Unread, PrivacyCategory::All & PrivacyCategory::Unread);
		self::assertSame(0, PrivacyCategory::Unread & (PrivacyCategory::Identity | PrivacyCategory::Provenance | PrivacyCategory::Thumbnail));
		self::assertSame([], (new XMP())->getUnreadData());
	}

	public function testJpegSegmentsThatAreNotRead()
	{
		$jpeg = $this->jpeg(
			$this->segment(0xE1, $this->exif('first', true))
			. $this->segment(0xE1, $this->exif('SECRET-exif2', true))
			. $this->segment(0xE1, EXIF::ExifSignature . 'SECRET-badexif')
			. $this->segment(0xE1, JPEGImage::XMP_IDENTIFIER . $this->packet())
			. $this->segment(0xE1, JPEGImage::XMP_IDENTIFIER . '<x:xmpmeta xmlns:x="adobe:ns:meta/">SECRET-xmp2</x:xmpmeta>')
			. $this->segment(0xE3, EXIF::MetaSignature . 'SECRET-badmeta')
			. $this->segment(0xE6, "GoPro\0SECRET-vendor")
			. $this->segment(0xED, 'Adobe_CM SECRET-app13')
			. $this->segment(0xEE, "Adobe\0\x64\0\0\0\0\0SECRET-adobetail"),
			'SECRET-trailing',
		);
		// Adobe's APP14 is twelve bytes that say how the colors are stored, and stays;
		// what the segment holds after them is nobody's.
		$round = $this->assertUnread($jpeg, [
			'data after the end of the image' => PrivacyCategory::TrailingData,
			'Exif segments not read' => PrivacyCategory::UnreadCarrier,
			'XMP segments not read' => PrivacyCategory::UnreadCarrier,
			'Meta segments not read' => PrivacyCategory::UnreadCarrier,
			'application segments of unknown purpose' => PrivacyCategory::UnknownBlock,
			'bytes past the end of a segment' => PrivacyCategory::UnknownBlock,
		]);
		self::assertInstanceOf(JPEGImage::class, $round);
		self::assertStringContainsString($this->segment(0xEE, "Adobe\0\x64\0\0\0\0\0"), $round->toBinary());
		self::assertSame([1, 1], [$round->getWidth(), $round->getHeight()]);

		$report = JPEGImage::fromString($jpeg)->getUnreadData();
		self::assertStringStartsWith('15 bytes and 0 index segments:', $report['data after the end of the image']);
		self::assertStringStartsWith('2 segments, ', $report['application segments of unknown purpose']);
		self::assertStringStartsWith('1 segment, ', $report['Exif segments not read']);
	}

	public function testJpegSegmentsOfAKindReadOnceAreNotReadASecondTime()
	{
		$jfif = "JFIF\0\x01\x02\x00\x00\x01\x00\x01\x00\x00";
		$iptc = fn (string $caption): string => "Photoshop 2.5\0" . $this->resource(0x0404, "\x1C\x02\x78" . pack('n', strlen($caption)) . $caption);
		$jpeg = $this->jpeg(
			$this->segment(0xE0, $jfif)
			. $this->segment(0xE0, $jfif . 'SECRET-jfif2')
			. $this->segment(0xE0, "JFXX\0\x13\x01\x01\x10\x20\x30")
			. $this->segment(0xE0, "JFXX\0\x13\x01\x01SECRET-jfxx2")
			. $this->segment(0xE0, "AVI1\0SECRET-app0")
			. $this->segment(0xE1, "http://ns.example.com/\0SECRET-app1")
			. $this->segment(0xEC, "[picture info]\r\nResolution=1\r\n")
			. $this->segment(0xEC, "[picture info]\r\nSECRET-info2=1\r\n")
			. $this->segment(0xEC, "Ducky\0SECRET-ducky")
			. $this->segment(0xED, $iptc('first'))
			. $this->segment(0xED, $iptc('SECRET-iptc2')),
		);
		$this->assertUnread($jpeg, [
			'JFIF segments not read' => PrivacyCategory::UnreadCarrier,
			'application segments of unknown purpose' => PrivacyCategory::UnknownBlock,
			'picture information segments not read' => PrivacyCategory::UnreadCarrier,
			'IPTC segments not read' => PrivacyCategory::UnreadCarrier,
			'picture information' => PrivacyCategory::UnreadCarrier,
		]);

		$report = JPEGImage::fromString($jpeg)->getUnreadData();
		self::assertStringStartsWith('2 segments, ', $report['JFIF segments not read']);
		self::assertStringStartsWith('3 segments, ', $report['application segments of unknown purpose']);
		self::assertStringStartsWith('1 segment, ', $report['picture information segments not read']);
		self::assertStringStartsWith('1 segment, ', $report['IPTC segments not read']);
	}

	public function testJpegCopiesOfAKindReadOnceAreCleanedWithTheFirst()
	{
		// A copy of a thumbnail or of the picture information beside the first was kept
		// by a scrub that removed the first: read again, the copy was the first, and a
		// second scrub of the same categories removed it.
		$jfif = static fn (string $pixels): string => "JFIF\0\x01\x02\x00\x00\x01\x00\x01\x02\x02" . $pixels;
		$jpeg = $this->jpeg(
			$this->segment(0xE0, $jfif('SECRET-jfif1'))
			. $this->segment(0xE0, $jfif('SECRET-jfif2') . 'KEEP-after')
			. $this->segment(0xE0, "JFXX\0\x13\x02\x02SECRET-jfxx1")
			. $this->segment(0xE0, "JFXX\0\x13\x02\x02SECRET-jfxx2")
			. $this->segment(0xEC, "[picture info]\r\nType=SECRET-info1\r\n")
			. $this->segment(0xEC, "[picture info]\r\nType=SECRET-info2\r\n"),
		);
		foreach ([PrivacyCategory::Thumbnail => ['jfif', 'jfxx'], PrivacyCategory::CameraModel => ['info']] as $flag => $kinds) {
			$file = JPEGImage::fromString($jpeg);
			self::assertSame(2 * count($kinds), $file->clearPrivateData($flag));
			$out = $file->toBinary();
			foreach ($kinds as $kind) {
				self::assertStringNotContainsString("SECRET-$kind", $out);
			}
			self::assertStringContainsString('KEEP-after', $out, 'what follows the pixels of a JFIF copy stays');
			$again = JPEGImage::fromString($out);
			self::assertSame(0, $again->clearPrivateData($flag), 'a second scrub finds nothing');
			self::assertSame($out, $again->toBinary());
		}
		// The second JFIF segment keeps its densities, and is a copy still.
		$file = JPEGImage::fromString($jpeg);
		$file->clearPrivateData(PrivacyCategory::Thumbnail);
		self::assertStringContainsString($this->segment(0xE0, "JFIF\0\x01\x02\x00\x00\x01\x00\x01\x00\x00" . 'KEEP-after'), $file->toBinary());
		self::assertArrayHasKey('JFIF segments not read', $file->getUnreadData());
	}

	public function testJpegCarriersUnderAnotherToolsIdentifierAreReadAndCleaned()
	{
		// An Exif block or an XMP packet under an identifier another tool writes was a
		// segment of unknown purpose: removed whole by a scrub of everything, kept whole by
		// a scrub of a category, though ExifTool reads each as the carrier.  They are read
		// and cleaned where they lie, and written back under the identifier they had.
		$exif = static function (string $artist): string {
			$block = new EXIF();
			$block->setValueByName('Artist', $artist);
			$block->setValueByName('Orientation', 1);
			$block->setSignature('');
			return $block->toBinary();
		};
		$xmp = new XMP();
		$xmp->setProperty(XMP::NS_DC, 'creator', 'SECRET-xmp');
		foreach (array_keys(JPEGImage::OtherCarrierIdentifiers) as $identifier) {
			$payload = $identifier . (JPEGImage::OtherCarrierIdentifiers[$identifier] === 'XMP' ? $xmp->toPacketText() : $exif('SECRET-exif'));
			$jpeg = $this->jpeg($this->segment(0xE1, $payload));
			$file = JPEGImage::fromString($jpeg);
			self::assertSame([], $file->getUnreadData(), bin2hex($identifier));
			self::assertGreaterThan(0, $file->clearPrivateData(PrivacyCategory::Author), bin2hex($identifier));
			$out = $file->toBinary();
			self::assertStringNotContainsString('SECRET-', $out, bin2hex($identifier));
			self::assertStringContainsString("\xFF\xE1", $out, bin2hex($identifier));
			self::assertStringContainsString($identifier, $out, bin2hex($identifier));
			self::assertSame(0, JPEGImage::fromString($out)->clearPrivateData(PrivacyCategory::Author), bin2hex($identifier));
		}

		// One that does not read as its carrier is one not read, and goes with them.
		$this->assertUnread($this->jpeg($this->segment(0xE1, "exif\0\0SECRET-notablock")), ['Exif segments not read' => PrivacyCategory::UnreadCarrier]);

		// The TIFF header in the place of the second zero is where no reader looks.
		$this->assertUnread($this->jpeg($this->segment(0xE1, "Exif\0" . $exif('SECRET-onezero'))), ['application segments of unknown purpose' => PrivacyCategory::UnknownBlock]);
	}

	public function testAJpegPhotoshopBlockThatDoesNotReadIsWrittenBackAndReported()
	{
		// A block that read as absent was a block the first write dropped.
		$jpeg = $this->jpeg($this->segment(0xED, PhotoshopIRB::Signature . 'XXXX SECRET-notablock'));
		$file = JPEGImage::fromString($jpeg);
		self::assertNull($file->getPhotoshopIRB());
		self::assertSame($jpeg, $file->toBinary());
		$this->assertUnread($jpeg, ['Photoshop segments not read' => PrivacyCategory::UnreadCarrier]);

		// So was a block whose IPTC resource did not read as a record set: with no set to
		// write into it, the writer removed the resource, and the block with it.
		$jpeg = $this->jpeg($this->segment(0xED, PhotoshopIRB::Signature . $this->resource(0x0404, 'SECRET-notiptc')));
		$file = JPEGImage::fromString($jpeg);
		self::assertNull($file->getIPTC());
		self::assertTrue($file->getPhotoshopIRB()->getHasUnreadIptc());
		self::assertSame($jpeg, $file->toBinary());
		$file->setIPTC(null);
		self::assertSame($jpeg, $file->toBinary(), 'there being no set to write is no reason to remove it');
		$this->assertUnread($jpeg, ['IPTC resource not read' => PrivacyCategory::UnreadCarrier]);

		// A set the caller gives takes its place.
		$iptc = new IPTC();
		$iptc[IPTCTags::City] = 'Oslo';
		$file->setIPTC($iptc);
		$round = JPEGImage::fromString($file->toBinary());
		self::assertSame('Oslo', $round->getIPTC()[IPTCTags::City]);
		self::assertStringNotContainsString('SECRET-notiptc', $round->toBinary());
	}

	public function testPlacesNoReaderInUseLooksAreReportedAndCleaned()
	{
		// A JPEG segment under a marker the standard reserves, or longer than its marker
		// allows, and an APP14 that is not Adobe's.
		$jpeg = $this->jpeg(
			$this->segment(0xC8, 'SECRET-jpg')
			. $this->segment(0xF7, 'SECRET-jpg7')
			. $this->segment(0x4F, 'SECRET-low')
			. $this->segment(0xDF, 'SECRET-exp')
			. $this->segment(0xDF, "\x11")
			. $this->segment(0xDD, "\x00\x00")
			. $this->segment(0xEE, 'Vendor SECRET-app14')
			. $this->segment(0xEE, "Adobe\0\x64\0\0\0\0\0SECRET-adobetail"),
		);
		$round = $this->assertUnread($jpeg, [
			'segments under a reserved marker' => PrivacyCategory::UnknownBlock,
			'application segments of unknown purpose' => PrivacyCategory::UnknownBlock,
			'bytes past the end of a segment' => PrivacyCategory::UnknownBlock,
		]);
		self::assertStringContainsString($this->segment(0xEE, "Adobe\0\x64\0\0\0\0\0"), $round->toBinary(), 'the twelve bytes that are Adobe\'s stay');
		self::assertStringStartsWith('4 segments, ', JPEGImage::fromString($jpeg)->getUnreadData()['segments under a reserved marker']);
		self::assertStringContainsString("\xFF\xDF\x00\x03\x11\xFF\xDD\x00\x04\x00\x00", $round->toBinary(), 'the segments of the picture stay');

		// A GIF's plain text extension, which the format would draw and no reader does,
		// and an extension under a label the format does not define.
		$gif = 'GIF89a' . pack('vvCCC', 1, 1, 0x80, 1, 0) . "\0\0\0\xFF\xFF\xFF"
			. "!\x01\x0C" . str_repeat("\0", 12) . "\x0CSECRET-plain\0"
			. "!\x77\x0CSECRET-label\0"
			. "!\xFE\x04keep\0"
			. ',' . pack('vvvvC', 0, 0, 1, 1, 0) . "\x02\x02\x44\x01\x00" . ';';
		$round = $this->assertUnread($gif, [
			'plain text extensions' => PrivacyCategory::UnknownBlock,
			'extensions of unknown purpose' => PrivacyCategory::UnknownBlock,
		]);
		self::assertInstanceOf(GIFImage::class, $round);

		// A chunk inside a frame of a WebP animation that is no part of the frame's picture.
		$chunk = [ContainerFixtures::class, 'chunk'];
		$frame = static fn (string $inside): string => $chunk('ANMF', str_repeat("\0", 16) . $chunk('VP8L', 'KEEP-pictures') . $inside);
		$body = $chunk('VP8X', "\x02" . str_repeat("\0", 9)) . $chunk('ANIM', str_repeat("\0", 6))
			. $frame($chunk('EXIF', 'SECRET-frameexif') . $chunk('XMP ', 'SECRET-framexmp') . "\x01\x02\x03\x04")
			. $frame("\0\0");
		$webp = 'RIFF' . pack('V', 4 + strlen($body)) . 'WEBP' . $body;
		$round = $this->assertUnread($webp, ['chunks of unknown purpose in animation frames' => PrivacyCategory::UnknownBlock], ['KEEP-pictures']);
		self::assertStringStartsWith('3 chunks, ', WebPImage::fromString($webp)->getUnreadData()['chunks of unknown purpose in animation frames']);
		self::assertSame($frame('') . $frame("\0\0"), substr($round->toBinary(), -strlen($frame('') . $frame("\0\0"))), 'the frames stay, and padding with them');
		// A frame opened lazily is left in its source and gone through there: the two
		// readers say the same of a file, and clean it to the same bytes.
		$lazy = WebPImage::fromStreamLazy(TestIOHelper::dataResource($webp));
		self::assertSame(WebPImage::fromString($webp)->getUnreadData(), $lazy->getUnreadData());
		self::assertSame(1, $lazy->clearPrivateData(PrivacyCategory::UnknownBlock));
		self::assertSame($round->toBinary(), $lazy->toBinary());
		self::assertSame([], $lazy->getUnreadData());
	}

	public function testANamedPngChunkKeepsOnlyTheNameOfWhatItIs()
	{
		TestExtensions::requireZlib();
		// A profile is as often named for the screen it was measured on as for what it is.
		$png = $this->png(
			$this->pngChunk('iCCP', "SECRET-screen\0\0" . gzcompress(ICCProfileBuilder::sRgb()))
			. $this->pngChunk('sPLT', "SECRET-first\0\x08")
			. $this->pngChunk('sPLT', "SECRET-second\0\x08")
			. $this->pngChunk('pCAL', "SECRET-scale\0" . str_repeat("\0", 10) . "mm\0"),
		);
		$names = static fn (PNGImage $image): array => array_values(array_filter(array_map(
			static fn ($chunk): ?string => in_array($chunk->getType(), ['iCCP', 'sPLT', 'pCAL'], true) ? strstr($chunk->getData(), "\0", true) : null,
			$image->getChunks(),
		)));
		$image = PNGImage::fromString($png);
		self::assertSame(0, $image->clearPrivateData(PrivacyCategory::All & ~PrivacyCategory::Description));
		self::assertSame(['SECRET-screen', 'SECRET-first', 'SECRET-second', 'SECRET-scale'], $names($image));
		self::assertSame(4, $image->clearPrivateData(PrivacyCategory::Description));
		self::assertSame(['ICC Profile', 'palette', 'palette 2', 'calibration'], $names($image));
		$round = PNGImage::fromString($image->toBinary());
		self::assertSame(ICCProfileBuilder::sRgb(), $round->getICCProfile(), 'the profile itself is the picture\'s');
		self::assertSame(0, $round->clearPrivateData());
		self::assertStringNotContainsString('SECRET-', $round->toBinary());
	}

	public function testBytesAfterTheLastChunkAreKeptReportedAndRemovedWhenAsked()
	{
		TestExtensions::requireZlib();
		$chunk = [ContainerFixtures::class, 'chunk'];
		$riff = static fn (string $form, string $chunks): string => 'RIFF' . pack('V', 4 + strlen($chunks)) . $form . $chunks;
		$source = static fn (string $bytes) => TestIOHelper::dataResource($bytes);
		$streamed = static function (object $file): string {
			$target = TestIOHelper::memoryResource();
			$file->streamTo($target);
			rewind($target);
			return (string) stream_get_contents($target);
		};

		// A PNG: what follows the last chunk.  Dropped, a write lost an appended file
		// without a word, and a scrub never saw it.
		$png = $this->png('') . 'SECRET-afterpng';
		self::assertSame($png, PNGImage::fromString($png)->toBinary());
		self::assertSame('SECRET-afterpng', PNGImage::fromString($png)->getTrailingData());
		$this->assertUnread($png, ['data after the end of the image' => PrivacyCategory::TrailingData]);
		$lazy = PNGImage::fromStreamLazy($source($png));
		self::assertSame(15, $lazy->getTrailingLength());
		self::assertSame('SECRET-afterpng', $lazy->getTrailingData());
		self::assertSame($png, $streamed($lazy));
		self::assertSame($png, $lazy->toBinary());
		self::assertTrue($lazy->removeTrailingData());
		self::assertFalse($lazy->removeTrailingData());
		self::assertSame($this->png(''), $streamed($lazy));
		// One that ends with no IEND chunk, on bytes too few to be a chunk.
		$cut = substr($this->png(''), 0, -12) . 'abc';
		self::assertSame($cut, PNGImage::fromString($cut)->toBinary());
		self::assertSame($cut, $streamed(PNGImage::fromStreamLazy($source($cut))));

		// A RIFF container ends where its size says.  The few bytes it counts as its own
		// after its last chunk, the RIFF chunks of one form that follow it, and the rest
		// are each kept where they stood.
		$body = $riff('WAVE', $chunk('data', 'dddd') . 'wxyz');
		$second = $riff('WAVX', $chunk('data', 'eeee'));
		$bytes = $body . $second . $second . $riff('OTHR', '') . 'tail';
		$padded = $riff('WAVE', $chunk('data', 'dddd') . "\0\0\0\0");
		foreach ([RIFFContainer::fromString($bytes), RIFFContainer::fromStreamLazy($source($bytes), ['data'])] as $container) {
			self::assertCount(1, $container->getChunks());
			self::assertSame('WAVX', $container->getSegmentForm());
			self::assertSame(2 * strlen($second), $container->getSegmentsLength());
			self::assertSame('wxyz' . $riff('OTHR', '') . 'tail', $container->getTrailingData());
			self::assertSame(20, $container->getTrailingLength());
			self::assertSame($bytes, $container->toBinary());
			self::assertSame($bytes, $streamed($container));
			// Removed, the bytes inside the container become padding where chunks follow
			// it: taken out, those chunks would move.
			self::assertTrue($container->removeTrailingData());
			self::assertSame(0, $container->getTrailingLength());
			self::assertSame('', $container->getTrailingData());
			self::assertSame($padded . $second . $second, $container->toBinary());
			self::assertTrue($container->removeSegments());
			self::assertFalse($container->removeSegments());
			self::assertNull($container->getSegmentForm());
			self::assertFalse($container->removeTrailingData());
			self::assertSame($padded, $streamed($container));
		}
		$container = RIFFContainer::fromString($body);
		self::assertSame('wxyz', $container->getTrailingData());
		self::assertTrue($container->removeTrailingData());
		self::assertSame($riff('WAVE', $chunk('data', 'dddd')), $container->toBinary());
		// A size that reaches past the file, or cannot hold the form type, says nothing:
		// the container then runs to the end of the file.
		foreach ([0, 3, 5000] as $stated) {
			$bytes = 'RIFF' . pack('V', $stated) . 'WAVE' . $chunk('data', 'dddd');
			self::assertCount(1, RIFFContainer::fromString($bytes)->getChunks());
			self::assertCount(1, RIFFContainer::fromStreamLazy($source($bytes), [])->getChunks());
		}
		$wave = $riff('WAVE', $chunk('fmt ', str_repeat("\0", 16)) . $chunk('data', 'dddd')) . 'abc';
		self::assertSame($wave, EXIFAudio::fromString($wave)->toBinary());

		// A WebP: a second RIFF file after the picture's is an appended file, like any
		// other bytes there.
		$webp = $riff('WEBP', $chunk('VP8X', str_repeat("\0", 10)));
		$bytes = $webp . $riff('WEBP', $chunk('EXIF', 'SECRET-second')) . 'SECRET-afterwebp';
		self::assertSame($bytes, WebPImage::fromString($bytes)->toBinary());
		$round = $this->assertUnread($bytes, ['data after the end of the image' => PrivacyCategory::TrailingData]);
		self::assertSame($webp, $round->toBinary());
		$lazy = WebPImage::fromStreamLazy($source($bytes));
		self::assertSame($bytes, $streamed($lazy));
		self::assertSame(['data after the end of the image'], array_keys($lazy->getUnreadData()));
		self::assertSame(1, $lazy->clearPrivateData(PrivacyCategory::TrailingData));
		self::assertSame($webp, $streamed($lazy));
	}

	public function testTheFurtherChunksOfAnOpenDmlMovieAreTheMovie()
	{
		$chunk = [ContainerFixtures::class, 'chunk'];
		$riff = static fn (string $form, string $chunks): string => 'RIFF' . pack('V', 4 + strlen($chunks)) . $form . $chunks;
		// A movie longer than its first RIFF chunk may be continues in chunks of the form
		// AVIX.  Read as chunks of no known purpose, a scrub of everything removed them:
		// the rest of the video.
		$segment = $riff('AVIX', $chunk('LIST', 'movi' . $chunk('00dc', 'KEEP-more')));
		$avi = ContainerFixtures::avi();
		$movie = $avi . $segment . $segment;
		$file = AVIImage::fromString($movie . 'SECRET-afteravi');
		self::assertTrue($file->getHasMovieSegments());
		self::assertFalse($file->getCanRearrange());
		self::assertSame($movie . 'SECRET-afteravi', $file->toBinary());
		$round = $this->assertUnread($movie . 'SECRET-afteravi', ['data after the end of the movie' => PrivacyCategory::TrailingData], ['KEEP-more']);
		self::assertSame(strlen($movie), strlen($round->toBinary()));
		self::assertStringEndsWith($segment . $segment, $round->toBinary());
		self::assertSame([], AVIImage::fromString($movie)->getUnreadData());

		// After a movie that does not continue, a RIFF chunk is an appended file.
		$bytes = $avi . $riff('WEBP', $chunk('EXIF', 'SECRET-appended'));
		self::assertFalse(AVIImage::fromString($bytes)->getHasMovieSegments());
		$round = $this->assertUnread($bytes, ['data after the end of the movie' => PrivacyCategory::TrailingData]);
		self::assertSame(strlen($avi), strlen($round->toBinary()));

		// The first chunk keeps its length ahead of the others, which an index addresses
		// by where they lie: a write that no padding can hold is refused, and the file
		// left as it was ...
		$refuse = function (AVIImage $file, string $before): void {
			try {
				$file->setXmpText($this->packet());
				self::fail('a longer first chunk would move the ones after it');
			} catch (\RuntimeException $refused) {
				self::assertStringContainsString('further RIFF chunks', $refused->getMessage());
			}
			self::assertSame($before, $file->toBinary());
		};
		$refuse(AVIImage::fromString($movie), $movie);
		$small = ContainerFixtures::avi($chunk('_PMX', '<x/>')) . $segment;
		$refuse(AVIImage::fromString($small), $small);
		// ... one that padding can hold is made there, and one that is shorter where it stood.
		$roomy = ContainerFixtures::avi($chunk('JUNK', str_repeat("\0", 4000))) . $segment;
		$file = AVIImage::fromString($roomy);
		$file->setXmpText($this->packet());
		self::assertSame(strlen($roomy), strlen($file->toBinary()));
		self::assertStringEndsWith($segment, $file->toBinary());
		self::assertSame($this->packet(), AVIImage::fromString($file->toBinary())->getXmpText());
		$file->setXmpText('<x/>');
		self::assertSame(strlen($roomy), strlen($file->toBinary()));
		self::assertSame('<x/>', AVIImage::fromString($file->toBinary())->getXmpText());

		// A chunk after the media, which leaves a movie of one chunk when it is removed,
		// becomes padding here, and one written there keeps to the room it had.
		$tail = $chunk('vndr', 'SECRET-vendor') . $chunk('_PMX', str_pad($this->packet(), 3000));
		$grown = 'RIFF' . pack('V', strlen($avi) - 8 + strlen($tail)) . substr($avi, 8) . $tail;
		$file = AVIImage::fromString($grown . $segment);
		self::assertGreaterThan(0, $file->clearPrivateData(PrivacyCategory::UnknownBlock));
		$file->setXmpText('<x/>');
		$out = $file->toBinary();
		self::assertSame(strlen($grown . $segment), strlen($out));
		self::assertStringEndsWith($segment, $out);
		self::assertStringNotContainsString('SECRET-vendor', $out);
		self::assertSame('<x/>', AVIImage::fromString($out)->getXmpText());
		$file = AVIImage::fromString($grown);
		$file->clearPrivateData(PrivacyCategory::UnknownBlock);
		self::assertSame(strlen($grown) - strlen($chunk('vndr', 'SECRET-vendor')), strlen($file->toBinary()));
	}

	/**
	 * Builds a Photoshop resource with no name.
	 * @param int $id The resource id.
	 * @param string $data The resource bytes.
	 * @return string The resource.
	 */
	private function resource(int $id, string $data): string
	{
		return '8BIM' . pack('n', $id) . "\0\0" . pack('N', strlen($data)) . $data . (strlen($data) & 1 ? "\0" : '');
	}

	/**
	 * Builds an XMP packet that names a creator and states an orientation.
	 * @param string $creator The marker.
	 * @return XMP The packet.
	 */
	private function creditedPacket(string $creator): XMP
	{
		$xmp = new XMP();
		$xmp->setProperty(XMP::NS_DC, 'creator', [$creator]);
		$xmp->setProperty(XMP::NS_TIFF, 'Orientation', '1');
		return $xmp;
	}

	public function testAnExifBlockInAJpegHoldsCarriersThatAreCleanedByCategory()
	{
		// An XMP packet, an IPTC record set and a Photoshop block as fields of the Exif
		// block: in a TIFF file they are the file's carriers, here the block answers for them.
		$exif = new EXIF();
		$exif->setValueByName('Artist', 'SECRET-artist');
		$exif->setXMP($this->creditedPacket('SECRET-xmpauthor'));
		$exif->getIfd0()->setTagValues(EXIF::IptcTag, TIFFDataType::Undefined, "\x1C\x02\x50\x00\x11SECRET-iptcauthor" . "\x1C\x02\x83\x00\x01L");
		$exif->setIrbData($this->resource(PhotoshopResource::Url, 'SECRET-irburl') . $this->resource(PhotoshopResource::ResolutionInfo, str_repeat("\0", 16)));
		$jpeg = $this->jpeg($this->segment(0xE1, $exif->toBinary()));

		// Each reads, so nothing is reported, and a scrub of another category finds nothing.
		self::assertSame([], JPEGImage::fromString($jpeg)->getUnreadData());
		$file = JPEGImage::fromString($jpeg);
		self::assertSame(0, $file->clearPrivateData(PrivacyCategory::Location));
		self::assertSame($jpeg, $file->toBinary());

		// The category asked for is taken out of each, and what describes the picture stays.
		$file = JPEGImage::fromString($jpeg);
		self::assertSame(4, $file->clearPrivateData(PrivacyCategory::Author));
		$out = $file->toBinary();
		self::assertStringNotContainsString('SECRET', $out);
		$read = JPEGImage::fromString($out)->getEXIF();
		self::assertNull($read->getXMP()->getProperty(XMP::NS_DC, 'creator'));
		self::assertSame('1', $read->getXMP()->getProperty(XMP::NS_TIFF, 'Orientation'));
		self::assertSame(['2#131'], $read->getIPTC()->getKeys());
		self::assertNull($read->getIRB()->getResource(PhotoshopResource::Url));
		self::assertNotNull($read->getIRB()->getResource(PhotoshopResource::ResolutionInfo));
		$this->assertUnread($jpeg, []);

		// A record set or a resource block left holding nothing is no field at all.
		$exif = new EXIF();
		$exif->getIfd0()->setTagValues(EXIF::IptcTag, TIFFDataType::Undefined, "\x1C\x02\x50\x00\x06author");
		$exif->setIrbData($this->resource(PhotoshopResource::Url, 'https://example.org/'));
		self::assertSame(2, $exif->clearPrivateData(PrivacyCategory::Author));
		self::assertFalse($exif->getIfd0()->hasTag(EXIF::IptcTag));
		self::assertFalse($exif->getIfd0()->hasTag(EXIF::IrbTag));

		// What a carrier that reads holds unread is reported under the name of its field.
		$exif = new EXIF();
		$exif->getIfd0()->setTagValues(EXIF::IptcTag, TIFFDataType::Undefined, "\x1C\x02\x83\x00\x01L" . "\x1C\x02\x63\x00\x0ESECRET-dataset");
		$exif->setIrbData($this->resource(PhotoshopResource::ResolutionInfo, str_repeat("\0", 16)) . $this->resource(0x0FA5, 'SECRET-plugin'));
		$this->assertUnread($this->jpeg($this->segment(0xE1, $exif->toBinary())), [
			'EXIF field holding an IPTC record set: datasets with no definition' => PrivacyCategory::UnknownBlock,
			'EXIF field holding a Photoshop resource block: resources with no known purpose' => PrivacyCategory::UnknownBlock,
		]);
	}

	public function testAnExifBlockInAJpegHoldsCarriersThatDoNotRead()
	{
		// Bytes where a packet, a record set and a resource block belong: nothing in them
		// can be cleaned by category, so each is reported, and removed whole when asked.
		$exif = new EXIF();
		$exif->setValueByName('Artist', 'someone');
		$ifd0 = $exif->getIfd0();
		$ifd0->setTagValues(EXIF::XmpTag, TIFFDataType::UByte, array_values(unpack('C*', '<x>SECRET-xmp</x>')));
		$ifd0->setTagValues(EXIF::IptcTag, TIFFDataType::Undefined, 'SECRET-iptc is no record set');
		$ifd0->setTagValues(EXIF::IrbTag, TIFFDataType::Undefined, 'SECRET-irb is no resource block');
		self::assertSame(
			['field holding an XMP packet', 'field holding an IPTC record set', 'field holding a Photoshop resource block'],
			array_keys($exif->getUnreadData()),
		);
		self::assertSame(
			'17 bytes held as a field of the Exif block, which do not read as one or lie too deep to be read',
			$exif->getUnreadData()['field holding an XMP packet'],
		);
		self::assertSame([], $exif->getUnreadData(PrivacyCategory::UnknownBlock | PrivacyCategory::TrailingData));
		$this->assertUnread($this->jpeg($this->segment(0xE1, $exif->toBinary())), [
			'EXIF field holding an XMP packet' => PrivacyCategory::UnreadCarrier,
			'EXIF field holding an IPTC record set' => PrivacyCategory::UnreadCarrier,
			'EXIF field holding a Photoshop resource block' => PrivacyCategory::UnreadCarrier,
		]);

		// The same fields in a TIFF file are read by the file, and are not reported.
		$tiff = new TIFFImage();
		$tiff->setXmpText('<x>not a packet</x>');
		self::assertSame([], $tiff->getEXIF()->getUnreadData());
		self::assertSame(0, $tiff->getEXIF()->clearPrivateData());
		$directory = $tiff->getEXIF();
		$directory->setIsTiffFile(null);   // told by nobody, it has no strips to tell by
		self::assertSame(['field holding an XMP packet'], array_keys($directory->getUnreadData()));
	}

	public function testCarriersInsideCarriersAreReadOnlySoDeep()
	{
		// A resource block can hold an Exif block that holds a resource block, and so on
		// for as long as the file is: the third is not opened, and is reported instead.
		$inner = new EXIF();
		$inner->setValueByName('Artist', 'SECRET-innerartist');
		$inner->setIrbData($this->resource(PhotoshopResource::Url, 'SECRET-deepurl'));
		$inner->setSignature('');
		$outer = new EXIF();
		$outer->setIrbData($this->resource(PhotoshopResource::ExifData, $inner->toBinary()));
		$bytes = $outer->toBinary();

		$exif = EXIF::fromSegment($bytes);
		self::assertSame([0, 1, 2], [$exif->getNestingDepth(), $exif->getIRB()->getNestingDepth(), $exif->getIRB()->getEXIF()->getNestingDepth()]);
		$name = 'field holding a Photoshop resource block: copy of Exif: field holding a Photoshop resource block';
		self::assertSame([$name], array_keys($exif->getUnreadData()));
		self::assertSame([], $exif->getUnreadData(PrivacyCategory::UnknownBlock));
		self::assertSame(1, $exif->clearPrivateData(PrivacyCategory::Author));
		self::assertStringNotContainsString('SECRET-innerartist', $exif->toBinary());
		self::assertStringContainsString('SECRET-deepurl', $exif->toBinary());
		self::assertSame(1, $exif->clearPrivateData(PrivacyCategory::UnreadCarrier));
		self::assertStringNotContainsString('SECRET', $exif->toBinary());
		self::assertSame([], $exif->getUnreadData());
		$this->assertUnread($this->jpeg($this->segment(0xE1, $bytes)), ['EXIF ' . $name => PrivacyCategory::UnreadCarrier]);

		// The same from the other end: a block, an Exif block, a block, and a copy too deep.
		$deep = new EXIF();
		$deep->setValueByName('Artist', 'SECRET-deepartist');
		$deep->setSignature('');
		$middle = new EXIF();
		$middle->setIrbData($this->resource(PhotoshopResource::ExifData, $deep->toBinary()) . $this->resource(PhotoshopResource::Url, 'SECRET-midurl'));
		$middle->setSignature('');
		$block = $this->resource(PhotoshopResource::ExifData, $middle->toBinary());
		$irb = PhotoshopIRB::parse($block);
		$name = 'copy of Exif: field holding a Photoshop resource block: copies of Exif and XMP';
		self::assertSame([$name], array_keys($irb->getUnreadData()));
		self::assertSame(1, $irb->clearPrivateData(PrivacyCategory::Author));
		self::assertStringNotContainsString('SECRET-midurl', $irb->toBinary());
		self::assertStringContainsString('SECRET-deepartist', $irb->toBinary());
		self::assertSame(1, $irb->clearPrivateData(PrivacyCategory::UnreadCarrier));
		self::assertStringNotContainsString('SECRET', $irb->toBinary());
		$this->assertUnread($this->jpeg($this->segment(0xED, PhotoshopIRB::Signature . $block)), ['PhotoshopIRB ' . $name => PrivacyCategory::UnreadCarrier]);

		// A depth below none is none.
		$irb->setNestingDepth(-3);
		$exif->setNestingDepth(-3);
		self::assertSame([0, 0], [$irb->getNestingDepth(), $exif->getNestingDepth()]);
	}

	public function testCopiesOfExifAndXmpInAPhotoshopBlockAreCleanedByCategory()
	{
		$copy = new EXIF();
		$copy->setValueByName('Artist', 'SECRET-exifcopy');
		$copy->setValueByName('Orientation', 1);
		$copy->setSignature('');
		$block = $this->resource(PhotoshopResource::ExifData, $copy->toBinary())
			. $this->resource(PhotoshopResource::XmpPacket, $this->creditedPacket('SECRET-xmpcopy')->toPacketText())
			. $this->resource(PhotoshopResource::ExifData3, 'SECRET-exif3');
		$irb = PhotoshopIRB::parse($block);

		// The two that read are not reported; the third has no form to read.
		self::assertSame(['copies of Exif and XMP'], array_keys($irb->getUnreadData()));
		self::assertStringStartsWith('1 of them, 12 bytes:', $irb->getUnreadData()['copies of Exif and XMP']);
		self::assertSame('SECRET-exifcopy', $irb->getEXIF()->getValueByName('Artist'));
		self::assertSame(['SECRET-xmpcopy'], $irb->getXMP()->getProperty(XMP::NS_DC, 'creator'));
		self::assertSame(0, $irb->clearPrivateData(PrivacyCategory::Location));
		self::assertSame($block, $irb->toBinary());
		self::assertSame(2, $irb->clearPrivateData(PrivacyCategory::Author));
		self::assertStringNotContainsString('SECRET-exifcopy', $irb->toBinary());
		self::assertStringNotContainsString('SECRET-xmpcopy', $irb->toBinary());
		self::assertStringContainsString('SECRET-exif3', $irb->toBinary());
		self::assertSame(1, $irb->getEXIF()->getValueByName('Orientation'));
		self::assertSame('1', $irb->getXMP()->getProperty(XMP::NS_TIFF, 'Orientation'));
		$this->assertUnread($this->jpeg($this->segment(0xED, PhotoshopIRB::Signature . $block)), [
			'PhotoshopIRB copies of Exif and XMP' => PrivacyCategory::UnreadCarrier,
		]);

		// The copies are set and removed like any other carrier: the Exif block as its
		// TIFF structure alone, and a resource that had a name keeps it.
		$irb = PhotoshopIRB::parse($this->resource(PhotoshopResource::ResolutionInfo, str_repeat("\0", 16)));
		self::assertNull($irb->getEXIF());
		self::assertNull($irb->getXMP());
		$exif = new EXIF();
		$exif->setValueByName('Artist', 'someone');
		$irb->setEXIF($exif);
		self::assertSame(EXIF::ExifSignature, $exif->getSignature());
		self::assertMatchesRegularExpression('/^(II\*\0|MM\0\*)/', $irb->getResource(PhotoshopResource::ExifData)->getData());
		self::assertSame('someone', $irb->getEXIF()->getValueByName('Artist'));
		$irb->setXMP($this->creditedPacket('someone'));
		self::assertSame(['someone'], $irb->getXMP()->getProperty(XMP::NS_DC, 'creator'));
		$irb->setEXIF(null);
		$irb->setXMP(null);
		self::assertNull($irb->getEXIF());
		self::assertNull($irb->getXMP());
		self::assertCount(1, $irb->getResources());

		$packet = $this->packet();
		$named = '8BIM' . pack('n', PhotoshopResource::XmpPacket) . "\x04name\0" . pack('N', strlen($packet)) . $packet . (strlen($packet) & 1 ? "\0" : '');
		$irb = PhotoshopIRB::parse($named);
		$irb->setXMP($this->creditedPacket('someone'));
		self::assertSame('name', $irb->getResource(PhotoshopResource::XmpPacket)->getName());

		// Bytes that are no TIFF structure and no packet are no carrier.
		$irb = PhotoshopIRB::parse($this->resource(PhotoshopResource::ExifData, 'not a TIFF') . $this->resource(PhotoshopResource::XmpPacket, 'not a packet'));
		self::assertNull($irb->getEXIF());
		self::assertNull($irb->getXMP());
		self::assertStringStartsWith('2 of them, 22 bytes:', $irb->getUnreadData()['copies of Exif and XMP']);
	}

	public function testResourcesOfAPhotoshopBlockThatAreNotRead()
	{
		$resource = static fn (int $id, string $data): string => '8BIM' . pack('n', $id) . "\0\0" . pack('N', strlen($data)) . $data . (strlen($data) & 1 ? "\0" : '');
		$block = $resource(0x03ED, str_repeat("\0", 16))   // resolution: the picture's
			. $resource(PhotoshopResource::IptcNaa, "\x1C\x02\x69\x00\x04kept")
			. $resource(PhotoshopResource::IptcNaa, "\x1C\x02\x50\x00\x0CSECRET-iptc2")
			. $resource(0x0422, 'SECRET-exifcopy')
			. $resource(0x0424, 'SECRET-xmpcopy')
			. $resource(0x0FA5, 'SECRET-plugin');
		$irb = PhotoshopIRB::parse($block);

		self::assertSame(
			['copies of Exif and XMP', 'resources that repeat an id', 'resources with no known purpose'],
			array_keys($irb->getUnreadData()),
		);
		self::assertStringStartsWith('2 of them, 29 bytes:', $irb->getUnreadData()['copies of Exif and XMP']);
		self::assertSame(['resources with no known purpose'], array_keys($irb->getUnreadData(PrivacyCategory::UnknownBlock)));
		self::assertSame(0, $irb->clearPrivateData(PrivacyCategory::Interoperability));
		self::assertCount(6, $irb->getResources());
		self::assertSame(1, $irb->clearPrivateData(PrivacyCategory::UnknownBlock));
		self::assertSame(2, $irb->clearPrivateData(PrivacyCategory::UnreadCarrier));
		self::assertStringNotContainsString('SECRET', $irb->toBinary());
		self::assertCount(2, $irb->getResources());

		// In a file, the block's report is named for the block, and its record set's for IPTC.
		$read = "\x1C\x02\x69\x00\x04kept" . "\x1C\x02\x63\x00\x0ESECRET-dataset";
		$block = $resource(PhotoshopResource::IptcNaa, $read . "\0")
			. $resource(PhotoshopResource::IptcNaa, "\x1C\x02\x50\x00\x0CSECRET-iptc2")
			. $resource(0x0422, 'SECRET-exifcopy')
			. $resource(0x0FA5, 'SECRET-plugin');
		self::assertSame(
			['resources with no known purpose', 'IPTC datasets with no definition'],
			array_keys(PhotoshopIRB::parse($block)->getUnreadData(PrivacyCategory::UnknownBlock)),
		);
		$this->assertUnread($this->jpeg($this->segment(0xED, PhotoshopIRB::Signature . $block)), [
			'PhotoshopIRB copies of Exif and XMP' => PrivacyCategory::UnreadCarrier,
			'PhotoshopIRB resources that repeat an id' => PrivacyCategory::UnreadCarrier,
			'PhotoshopIRB resources with no known purpose' => PrivacyCategory::UnknownBlock,
			'IPTC datasets with no definition' => PrivacyCategory::UnknownBlock,
		]);
	}

	public function testAPreviewIsAJpegWhoseOwnSegmentsAreNotRead()
	{
		// Each carrier that keeps a picture of the file keeps it as a JPEG, which holds an
		// Exif block and a comment of its own: a scrub by category reports them, and a
		// scrub of unread carriers takes them out of the preview, which stays.
		$preview = fn (string $tag): string => "\xFF\xD8\xFF" . $this->segment(0xE0, "JFIF\0\1\1\0\0\1\0\1\0\0")
			. $this->segment(0xE1, "Exif\0\0SECRET-{$tag}exif") . $this->segment(0xFE, "SECRET-{$tag}comment") . "\xFF\xD9";
		$jpeg = JPEGImage::fromString($this->jpeg(''));
		$exif = new EXIF();
		$exif->setThumbnail($preview('exif'));
		$jpeg->setEXIF($exif);
		$jfxx = new JFXX();
		$jfxx->setFormat(JFXX::JPEG_THUMB);
		$jfxx->setThumbnail($preview('jfxx'));
		$jpeg->setJFXX($jfxx);
		$irb = new PhotoshopIRB();
		$irb->setResource(new PhotoshopResource(PhotoshopResource::Thumbnail5, pack('N6nn', 1, 1, 1, 3, 3, 77, 24, 1) . $preview('irb')));
		$jpeg->setPhotoshopIRB($irb);
		$iptc = new IPTC();
		$iptc[IPTCTags::ObjectPreviewData] = $preview('iptc');
		$jpeg->setIPTC($iptc);
		$xmp = new XMP();
		$xmp->registerNamespace('http://ns.adobe.com/xap/1.0/g/img/', 'xmpGImg');
		$xmp->setProperty(XMP::NS_XMP, 'Thumbnails', [['xmpGImg:format' => 'JPEG', 'xmpGImg:image' => base64_encode($preview('xmp'))]]);
		$jpeg->setXMP($xmp);
		$round = $this->assertUnread($jpeg->toBinary(), [
			'EXIF thumbnail holding metadata' => PrivacyCategory::UnreadCarrier,
			'XMP thumbnail holding metadata' => PrivacyCategory::UnreadCarrier,
			'PhotoshopIRB previews holding metadata' => PrivacyCategory::UnreadCarrier,
			'IPTC preview holding metadata' => PrivacyCategory::UnreadCarrier,
			'JFXX thumbnail holding metadata' => PrivacyCategory::UnreadCarrier,
		]);
		self::assertNull($round->getEXIF()?->getThumbnail());

		// Only what is not the picture's goes, and the previews stay: the JFIF header of
		// each is kept, and the header of the Photoshop thumbnail states its new length.
		$file = JPEGImage::fromString($jpeg->toBinary());
		self::assertSame(5, $file->clearPrivateData(PrivacyCategory::UnreadCarrier));   // the record set is counted once, in its block
		$file = JPEGImage::fromString($file->toBinary());
		$bare = "\xFF\xD8\xFF" . $this->segment(0xE0, "JFIF\0\1\1\0\0\1\0\1\0\0") . "\xFF\xD9";   // the fill before a marker is kept
		$resource = $file->getPhotoshopIRB()->getResource(PhotoshopResource::Thumbnail5)->getData();
		self::assertSame(
			[$bare, $bare, $bare, $bare, [strlen($bare)], 1],
			[$file->getEXIF()->getThumbnail(), $file->getJFXX()->getThumbnail(), $file->getIPTC()[IPTCTags::ObjectPreviewData],
				$file->getPhotoshopIRB()->getThumbnail(), array_values(unpack('N', $resource, 20)), substr_count((string) $file->getXmpText(), '>' . base64_encode($bare) . '<')],
		);
		self::assertSame([], $file->getUnreadData());
	}

	public function testWhatAPreviewKeepsAsItsPictureIsHeldToTheRulesOfTheFile()
	{
		// A preview as Photoshop writes it -- its JFIF header, Adobe_CM, Adobe's segment --
		// with what a camera leaves after the end of it, in each carrier that keeps one.
		// The JFIF header holds more than its fourteen bytes, Adobe_CM more than its ten
		// and Adobe's segment more than its twelve, and a color-profile segment holds no
		// profile: each is reported under its category and taken out where it is asked
		// for, and what is the picture's stays, the zeros after it with it.
		$picture = "\xFF\xD8" . $this->segment(0xE0, "JFIF\0\1\1\0\0\1\0\1\0\0") . $this->segment(0xED, "Adobe_CM\0\1");
		$adobe = 'Adobe' . str_repeat("\0", 7);
		$end = "\xFF\xD9" . str_repeat("\0", 16);
		$preview = fn (string $tag): string => "\xFF\xD8" . $this->segment(0xE0, "JFIF\0\1\1\0\0\1\0\1\0\0SECRET-{$tag}jfif") . $this->segment(0xED, "Adobe_CM\0\1SECRET-{$tag}cm")
			. $this->segment(0xEE, $adobe . "SECRET-{$tag}tail")
			. $this->segment(0xE2, "ICC_PROFILE\0\1\1SECRET-{$tag}icc") . $end;
		$jpeg = JPEGImage::fromString($this->jpeg(''));
		$exif = new EXIF();
		$exif->setThumbnail($preview('exif'));
		$jpeg->setEXIF($exif);
		$jfxx = new JFXX();
		$jfxx->setFormat(JFXX::JPEG_THUMB);
		$jfxx->setThumbnail($preview('jfxx'));
		$jpeg->setJFXX($jfxx);
		$irb = new PhotoshopIRB();
		$irb->setResource(new PhotoshopResource(PhotoshopResource::Thumbnail5, pack('N6nn', 1, 1, 1, 3, 3, 77, 24, 1) . $preview('irb')));
		$jpeg->setPhotoshopIRB($irb);
		$iptc = new IPTC();
		$iptc[IPTCTags::ObjectPreviewData] = $preview('iptc');
		$jpeg->setIPTC($iptc);
		$xmp = new XMP();
		$xmp->registerNamespace('http://ns.adobe.com/xap/1.0/g/img/', 'xmpGImg');
		$xmp->setProperty(XMP::NS_XMP, 'Thumbnails', [['xmpGImg:format' => 'JPEG', 'xmpGImg:image' => base64_encode($preview('xmp'))]]);
		$jpeg->setXMP($xmp);
		$this->assertUnread($jpeg->toBinary(), [
			'EXIF thumbnail holding metadata' => PrivacyCategory::UnreadCarrier,
			'EXIF thumbnail holding bytes past the end of a segment' => PrivacyCategory::UnknownBlock,
			'XMP thumbnail holding metadata' => PrivacyCategory::UnreadCarrier,
			'XMP thumbnail holding bytes past the end of a segment' => PrivacyCategory::UnknownBlock,
			'PhotoshopIRB previews holding metadata' => PrivacyCategory::UnreadCarrier,
			'PhotoshopIRB previews holding bytes past the end of a segment' => PrivacyCategory::UnknownBlock,
			'IPTC preview holding metadata' => PrivacyCategory::UnreadCarrier,
			'IPTC preview holding bytes past the end of a segment' => PrivacyCategory::UnknownBlock,
			'JFXX thumbnail holding metadata' => PrivacyCategory::UnreadCarrier,
			'JFXX thumbnail holding bytes past the end of a segment' => PrivacyCategory::UnknownBlock,
		]);

		// Each kind is counted once in each preview; the previews stay, each segment that
		// was cut stating its length, and the header of the Photoshop thumbnail its own.
		$file = JPEGImage::fromString($jpeg->toBinary());
		self::assertSame(10, $file->clearPrivateData(PrivacyCategory::UnreadCarrier | PrivacyCategory::UnknownBlock));   // the record set is counted once, in its block
		$file = JPEGImage::fromString($file->toBinary());
		$bare = $picture . $this->segment(0xEE, $adobe) . $end;
		$resource = $file->getPhotoshopIRB()->getResource(PhotoshopResource::Thumbnail5)->getData();
		self::assertSame(
			[$bare, $bare, $bare, $bare, [strlen($bare)], 1],
			[$file->getEXIF()->getThumbnail(), $file->getJFXX()->getThumbnail(), $file->getIPTC()[IPTCTags::ObjectPreviewData],
				$file->getPhotoshopIRB()->getThumbnail(), array_values(unpack('N', $resource, 20)), substr_count((string) $file->getXmpText(), '>' . base64_encode($bare) . '<')],
		);
		self::assertSame([[], 0], [$file->getUnreadData(), $file->clearPrivateData(PrivacyCategory::UnreadCarrier | PrivacyCategory::UnknownBlock)]);

		// A JFXX thumbnail that goes with the thumbnails goes once, whatever it holds.
		$counts = [];
		foreach ([$preview('jfxx'), $bare] as $thumbnail) {
			$file = JPEGImage::fromString($this->jpeg(''));
			$jfxx->setThumbnail($thumbnail);
			$file->setJFXX($jfxx);
			$file = JPEGImage::fromString($file->toBinary());
			$counts[] = $file->clearPrivateData(PrivacyCategory::Thumbnail | PrivacyCategory::UnreadCarrier | PrivacyCategory::UnknownBlock);
			$counts[] = JPEGImage::fromString($file->toBinary())->getJFXX();
		}
		self::assertSame([1, null, 1, null], $counts);
	}

	public function testAPreviewOfManySegmentsIsWalkedInMemoryThatDoesNotGrowWithThem()
	{
		// A preview of tiny segments -- empty comments, color-profile segments of nothing,
		// restart intervals a byte too long -- holds as many of them as its length allows.
		// Found, reported and taken out, it costs the bytes of the preview and not a record
		// for each: one each cost thirty to eighty bytes for every byte of the preview, and
		// a thumbnail of two megabytes ended the process.
		$kinds = ["\xFF\xFE\x00\x02" => PrivacyCategory::UnreadCarrier, "\xFF\xE2\x00\x10ICC_PROFILE\0\1\1" => PrivacyCategory::UnreadCarrier, "\xFF\xDD\x00\x05\x00\x10\x00" => PrivacyCategory::UnknownBlock];
		$exif = new EXIF();
		foreach ($kinds as $segment => $category) {
			$exif->setThumbnail("\xFF\xD8" . $segment . "\xFF\xD9");
			$exif->getUnreadData();
			$exif->clearPrivateData();   // every class the walk uses is loaded before it is measured
		}
		$results = [];
		foreach ($kinds as $segment => $category) {
			$count = intdiv(24000, strlen($segment));
			$jpeg = "\xFF\xD8" . str_repeat($segment, $count) . "\xFF\xD9";
			$exif->setThumbnail($jpeg);
			memory_reset_peak_usage();
			$before = memory_get_usage();
			$report = $exif->getUnreadData();
			$removed = $exif->clearPrivateData(PrivacyCategory::UnreadCarrier | PrivacyCategory::UnknownBlock);
			$peak = memory_get_peak_usage() - $before;
			$results[] = [count($report), $removed, strlen((string) $exif->getThumbnail()) < strlen($jpeg), $peak < 3 * strlen($jpeg) ? 'within' : "$peak bytes for " . strlen($jpeg)];
		}
		self::assertSame(array_fill(0, 3, [1, 1, true, 'within']), $results);
	}

	public function testAPreviewIsMadeAgainWithoutCopiesOfIt()
	{
		// A preview of tails, cut: the preview made again is the one copy of it, made
		// where it lies -- not a copy of the preview apart from its header, the cut one,
		// and the two joined -- and a packet's thumbnails are each let go once judged.
		// Long segments, each with a tail: what is measured is the bytes, and a segment
		// more is calls the branch run pays for.
		ImageFile::setMemoryBudget(PHP_INT_MAX);
		try {
			$table = "\xFF\xC4" . pack('n', 2 + 4097 + 1) . "\x00" . str_repeat("\xFF", 16) . str_repeat('x', 4080) . 'x';
			$preview = "\xFF\xD8" . str_repeat($table, 45) . "\xFF\xD9";
			$carriers = [
				'exif' => static function () use ($preview): EXIF {
					$exif = new EXIF();
					$exif->setThumbnail($preview);
					return $exif;
				},
				'iptc' => static function () use ($preview): IPTC {
					$iptc = new IPTC();
					$iptc[IPTCTags::ObjectPreviewData] = $preview;
					return $iptc;
				},
				'irb' => static function () use ($preview): PhotoshopIRB {
					$irb = new PhotoshopIRB();
					$irb->setResource(new PhotoshopResource(PhotoshopResource::Thumbnail5, pack('N6nn', 1, 1, 1, 3, 3, 77, 24, 1) . $preview));
					return $irb;
				},
			];
			foreach ($carriers as $make) {
				$make()->clearPrivateData(PrivacyCategory::UnknownBlock);   // every class it uses is loaded before it is measured
			}
			$results = [];
			foreach ($carriers as $name => $make) {
				$carrier = $make();
				memory_reset_peak_usage();
				$before = memory_get_usage();
				$removed = $carrier->clearPrivateData(PrivacyCategory::UnknownBlock);
				$peak = memory_get_peak_usage() - $before;
				$results[$name] = [$removed, $peak < 1.5 * strlen($preview) ? 'within' : "$peak bytes for " . strlen($preview)];
			}

			// Twelve thumbnails in a packet are reported on holding one of them at a time.
			$small = "\xFF\xD8\xFF\xDD\x52\x0C\x00\x10" . str_repeat('x', 21000) . "\xFF\xD9";
			$xmp = XMP::blank();
			$xmp->registerNamespace('http://ns.adobe.com/xap/1.0/g/img/', 'xmpGImg');
			$xmp->setProperty(XMP::NS_XMP, 'Thumbnails', array_fill(0, 12, ['xmpGImg:format' => 'JPEG', 'xmpGImg:image' => base64_encode($small)]));
			$xmp->getUnreadData();
			memory_reset_peak_usage();
			$before = memory_get_usage();
			$report = $xmp->getUnreadData();
			$peak = memory_get_peak_usage() - $before;
			$results['xmp'] = [count($report), $peak < 6 * strlen($small) ? 'within' : "$peak bytes for 12 of " . strlen($small)];
			self::assertSame(['exif' => [1, 'within'], 'iptc' => [1, 'within'], 'irb' => [1, 'within'], 'xmp' => [1, 'within']], $results);
		} finally {
			ImageFile::setMemoryBudget(null);
		}
	}

	public function testAPreviewTheBudgetHasNoRoomToMakeAgainIsRemovedWhole()
	{
		// Made again without its tails, a preview costs twice its length beside what is
		// held: the length itself for a carrier on its own, the file for one in a file.
		// Where the budget has no room for that, the preview is reported whole under the
		// category of what it holds -- these, tails: unknown blocks -- and goes whole with
		// it, while a scrub of the other leaves it.  An XMP thumbnail is read from its base64 first, which holds the text and the bytes
		// beside each other: twice the text, a third more than the preview, so a budget
		// with room to make the preview again may have none to read it.
		$tail = 14000;
		$preview = "\xFF\xD8\xFF\xDD" . pack('n', 4 + $tail) . "\x00\x10" . str_repeat('x', $tail) . "\xFF\xD9";
		$length = strlen($preview);
		$carriers = [
			'EXIF thumbnail' => [static function () use ($preview): EXIF {
				$exif = new EXIF();
				$exif->setThumbnail($preview);
				return $exif;
			}, static fn (EXIF $exif): ?string => $exif->getThumbnail()],
			'IPTC preview' => [static function () use ($preview): IPTC {
				$iptc = new IPTC();
				$iptc[IPTCTags::ObjectPreviewData] = $preview;
				return $iptc;
			}, static fn (IPTC $iptc): ?string => $iptc[IPTCTags::ObjectPreviewData]],
			'PhotoshopIRB previews' => [static function () use ($preview): PhotoshopIRB {
				$irb = new PhotoshopIRB();
				$irb->setResource(new PhotoshopResource(PhotoshopResource::Thumbnail5, pack('N6nn', 1, 1, 1, 3, 3, 77, 24, 1) . $preview));
				return $irb;
			}, static fn (PhotoshopIRB $irb): ?string => $irb->getThumbnail()],
			'XMP thumbnail' => [static function () use ($preview): XMP {
				$xmp = XMP::blank();
				$xmp->registerNamespace('http://ns.adobe.com/xap/1.0/g/img/', 'xmpGImg');
				$xmp->setProperty(XMP::NS_XMP, 'Thumbnails', [['xmpGImg:format' => 'JPEG', 'xmpGImg:image' => base64_encode($preview)]]);
				return $xmp;
			}, static fn (XMP $xmp): ?string => base64_decode((string) $xmp->getProperty(XMP::NS_XMP, 'Thumbnails')[0]['image'])],
		];
		$results = [];
		try {
			foreach ([5, 7, 9] as $times) {
				ImageFile::setMemoryBudget($times * $length);
				foreach ($carriers as $name => [$make, $picture]) {
					$report = array_keys($make()->getUnreadData());
					$unknown = $make();
					$counts = [$unknown->clearPrivateData(PrivacyCategory::UnknownBlock)];
					$carrier = $make();
					$counts[] = $carrier->clearPrivateData(PrivacyCategory::UnreadCarrier);
					$results[$times][$name] = [$report, $counts, strlen((string) $picture($unknown)), strlen((string) $picture($carrier))];
				}
				// A JFXX thumbnail is reckoned beside the file it lies in.
				$jfxx = new JFXX();
				$jfxx->setFormat(JFXX::JPEG_THUMB);
				$jfxx->setThumbnail($preview);
				$file = JPEGImage::fromString($this->jpeg(''));
				$file->setJFXX($jfxx);
				$bytes = $file->toBinary();
				$report = array_keys(JPEGImage::fromString($bytes)->getUnreadData());
				$unknown = JPEGImage::fromString($bytes);
				$counts = [$unknown->clearPrivateData(PrivacyCategory::UnknownBlock)];
				$carrier = JPEGImage::fromString($bytes);
				$counts[] = $carrier->clearPrivateData(PrivacyCategory::UnreadCarrier);
				$results[$times]['JFXX thumbnail'] = [$report, $counts, $unknown->getJFXX() === null ? 0 : $length, $carrier->getJFXX() === null ? 0 : $length];
			}
			// Two thumbnails of a block, each judged on its own, are reported together.
			ImageFile::setMemoryBudget(5 * $length);
			$irb = new PhotoshopIRB();
			$irb->setResource(new PhotoshopResource(PhotoshopResource::Thumbnail5, pack('N6nn', 1, 1, 1, 3, 3, 77, 24, 1) . $preview));
			$irb->setResource(new PhotoshopResource(PhotoshopResource::Thumbnail4, pack('N6nn', 1, 1, 1, 3, 3, 77, 24, 1) . $preview));
			$results['two'] = substr($irb->getUnreadData()['previews not cut'], 0, strlen('2 previews, ' . (2 * $length) . ' bytes: the thumbnail may hold'));
		} finally {
			ImageFile::setMemoryBudget(null);
		}
		// A preview of tails goes whole with unknown blocks, and stays with unread carriers;
		// one not read at all may hold either, and goes with both.
		$whole = static fn (string $name): array => [["$name not cut"], [1, 0], 0, $length];
		$unread = [['thumbnail not cut'], [1, 1], 0, 0];
		$cut = static fn (string $name, int $kept): array => [["$name holding bytes past the end of a segment"], [1, 0], $length - $tail, $kept];
		self::assertSame([
			5 => [
				'EXIF thumbnail' => $whole('thumbnail'), 'IPTC preview' => $whole('preview'), 'PhotoshopIRB previews' => $whole('previews'), 'XMP thumbnail' => $unread,
				'JFXX thumbnail' => $whole('JFXX thumbnail'),
			],
			7 => [
				'EXIF thumbnail' => $cut('thumbnail', $length), 'IPTC preview' => $cut('preview', $length), 'PhotoshopIRB previews' => $cut('previews', $length), 'XMP thumbnail' => $unread,
				'JFXX thumbnail' => [['JFXX thumbnail holding bytes past the end of a segment'], [1, 0], $length, $length],
			],
			9 => [
				'EXIF thumbnail' => $cut('thumbnail', $length), 'IPTC preview' => $cut('preview', $length), 'PhotoshopIRB previews' => $cut('previews', $length), 'XMP thumbnail' => $cut('thumbnail', $length),
				'JFXX thumbnail' => [['JFXX thumbnail holding bytes past the end of a segment'], [1, 0], $length, $length],
			],
			'two' => '2 previews, ' . (2 * $length) . ' bytes: the thumbnail may hold',
		], $results);
	}

	public function testAPreviewTheBudgetCannotCutGoesWithTheCategoryOfWhatItHolds()
	{
		// A file of segments of unknown purpose and a Photoshop thumbnail with tails, under
		// a budget that has no room to make the thumbnail again beside the file, and room
		// once those segments are gone.  Left by a scrub of unknown blocks, the tails were
		// found once the file was written smaller, by a second scrub of the same flags.
		$table = "\xFF\xC4" . pack('n', 2 + 4097 + 60000) . "\x00" . str_repeat("\xFF", 16) . str_repeat('x', 4080) . str_repeat('t', 60000);
		$preview = "\xFF\xD8" . $table . $table . "\xFF\xD9";
		$file = JPEGImage::fromString($this->jpeg(str_repeat($this->segment(0xEF, str_repeat('J', 64000)), 2)));
		$irb = new PhotoshopIRB();
		$irb->setResource(new PhotoshopResource(PhotoshopResource::Thumbnail5, pack('N6nn', 1, 1, 1, 3, 3, 77, 24, 1) . $preview));
		$file->setPhotoshopIRB($irb);
		$bytes = $file->toBinary();
		try {
			$held = (fn (): int => $this->getHeldSize())->call(JPEGImage::fromString($bytes));
			ImageFile::setMemoryBudget(ImageFile::BudgetBytesPerFileByte * $held + strlen($preview));
			$file = JPEGImage::fromString($bytes);
			$report = in_array('PhotoshopIRB previews not cut', array_keys($file->getUnreadData(PrivacyCategory::UnknownBlock)), true);
			$removed = $file->clearPrivateData(PrivacyCategory::UnknownBlock);
			$again = JPEGImage::fromString($file->toBinary());
			$results = [$report, $removed, $again->getUnreadData(PrivacyCategory::UnknownBlock), $again->clearPrivateData(PrivacyCategory::UnknownBlock), $again->getPhotoshopIRB()?->getThumbnail() === null];
		} finally {
			ImageFile::setMemoryBudget(null);
		}
		self::assertSame([true, 2, [], 0, true], $results);
	}

	public function testAScrubThatIsRefusedLetsGoOfTheFileItCounted()
	{
		// Under a budget that has room for the file and its parts and little beside, a
		// preview is judged by its own length once a scrub of the file has ended, however it
		// ended: counted with the file, this one had no room.
		$file = TRefusedScrubJPEG::fromString($this->jpeg(str_repeat($this->segment(0xEF, str_repeat('J', 64000)), 2)));
		$held = (fn (): int => $this->getHeldSize())->call($file);
		try {
			ImageFile::setMemoryBudget(ImageFile::BudgetBytesPerFileByte * $held + 200000);
			try {
				$file->clearPrivateData(PrivacyCategory::Location);
			} catch (\LogicException) {
			}
			$results = [ImageFile::allowsPreviewCut(110000), $held > 100000 && $held < 130000];
		} finally {
			ImageFile::setMemoryBudget(null);
		}
		self::assertSame([true, true], $results);
	}

	public function testAThumbnailOfAPacketIsGoneThroughByItsPictureAlone()
	{
		// Where there is no room to read the pictures of two thumbnails, the two are what is
		// reported and emptied: the fields beside each picture, the white space between them
		// and the attributes of the markup are no picture, and stay as they were.
		$thumbnail = "\xFF\xD8" . $this->segment(0xFE, 'comment') . "\xFF\xD9";
		$item = "\n<rdf:li rdf:parseType=\"Resource\">\n <xmpGImg:format>JPEG</xmpGImg:format>\n <xmpGImg:width>1</xmpGImg:width>\n <xmpGImg:image>" . base64_encode($thumbnail) . "</xmpGImg:image>\n</rdf:li>";
		$xmp = TNoRoomXMP::parse('<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><rdf:Description rdf:about="" xmlns:xmp="http://ns.adobe.com/xap/1.0/" xmlns:xmpGImg="http://ns.adobe.com/xap/1.0/g/img/"><xmp:Thumbnails><rdf:Alt>' . $item . $item . "\n</rdf:Alt></xmp:Thumbnails></rdf:Description></rdf:RDF></x:xmpmeta>");
		$report = substr($xmp->getUnreadData()['thumbnail not cut'], 0, strlen('2 previews,'));
		$other = $xmp->clearPrivateData(PrivacyCategory::Location);   // neither of what they may hold
		$removed = $xmp->clearPrivateData(PrivacyCategory::UnreadCarrier);
		$again = TNoRoomXMP::parse($xmp->toXml());
		$fields = array_map(static fn (array $item): array => [$item['format'] ?? null, $item['width'] ?? null, $item['image'] ?? null], $again->getProperty(XMP::NS_XMP, 'Thumbnails'));
		self::assertSame(['2 previews,', 0, 1, [['JPEG', '1', ''], ['JPEG', '1', '']], 2, [], 0], [$report, $other, $removed, $fields, substr_count($again->toXml(), 'rdf:parseType="Resource"'), $again->getUnreadData(), $again->clearPrivateData(PrivacyCategory::UnreadCarrier)]);
	}

	public function testThePicturesOfAPacketsThumbnailsAreFoundByAQueryForEachKindOfNode()
	{
		// The elements that hold text and the attributes of the property are asked for
		// apart: a union of the two is merged by libxml with a check for duplicates that is
		// the square of them.
		$item = '<rdf:li rdf:parseType="Resource"><xmpGImg:format>JPEG</xmpGImg:format><xmpGImg:image>' . base64_encode("\xFF\xD8\xFF\xD9") . '</xmpGImg:image></rdf:li>';
		$xmp = TNoRoomXMP::parse('<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><rdf:Description rdf:about="" xmlns:xmp="http://ns.adobe.com/xap/1.0/" xmlns:xmpGImg="http://ns.adobe.com/xap/1.0/g/img/"><xmp:Thumbnails><rdf:Alt>' . str_repeat($item, 3) . '</rdf:Alt></xmp:Thumbnails></rdf:Description></rdf:RDF></x:xmpmeta>');
		TNoRoomXMP::$queries = [];
		$xmp->getUnreadData();
		self::assertSame(['descendant-or-self::*[text()]', 'descendant-or-self::*/@*'], TNoRoomXMP::$queries);
	}

	public function testTheTextOfAThumbnailIsReadOnce()
	{
		// White space before a picture, alone in a field, between the fields and in an
		// attribute is gone through once: read again for each window of it, as the length
		// of a piece was measured again, it cost the square of its length.
		$picture = base64_encode("\xFF\xD8" . $this->segment(0xFE, 'COM-Oslo') . "\xFF\xD9");
		$space = str_repeat(' ', 100000);
		$xmp = TNoRoomXMP::parse('<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><rdf:Description rdf:about="" xmlns:xmp="http://ns.adobe.com/xap/1.0/" xmlns:xmpGImg="http://ns.adobe.com/xap/1.0/g/img/"><xmp:Thumbnails><rdf:Alt><rdf:li rdf:parseType="Resource">' . $space . '<xmpGImg:image>' . $space . $picture . '</xmpGImg:image><xmpGImg:width>' . $space . '</xmpGImg:width></rdf:li><rdf:li xmpGImg:image="' . $space . '"/></rdf:Alt></xmp:Thumbnails></rdf:Description></rdf:RDF></x:xmpmeta>');
		TNoRoomXMP::$read = 0;
		$report = substr($xmp->getUnreadData()['thumbnail not cut'] ?? '', 0, strlen('1 preview,'));
		self::assertSame(['1 preview,', 4 * strlen($space) + strlen($picture) + strlen('Resource')], [$report, TNoRoomXMP::$read]);   // and rdf:parseType's value
	}

	public function testAPictureInAFieldOfAThumbnailIsReadAsOne()
	{
		// A JPEG is a picture in whatever field of a thumbnail it lies: its format, its width,
		// its height with a byte after its end, or a field the schema does not define; passed
		// over, its comment outlived every scrub but one of everything.  A format whose first
		// characters read as no more than the start of an image is a format, and stays.
		$picture = base64_encode("\xFF\xD8" . $this->segment(0xFE, 'COM-Oslo') . "\xFF\xD9");
		$packet = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><rdf:Description rdf:about="" xmlns:xmp="http://ns.adobe.com/xap/1.0/" xmlns:xmpGImg="http://ns.adobe.com/xap/1.0/g/img/"><xmp:Thumbnails><rdf:Alt><rdf:li rdf:parseType="Resource"><xmpGImg:format>' . $picture . '</xmpGImg:format><xmpGImg:height>' . base64_encode((string) base64_decode($picture) . "\0") . '</xmpGImg:height><xmpGImg:imagedata>' . $picture . '</xmpGImg:imagedata></rdf:li><rdf:li xmpGImg:width="' . $picture . '"/><rdf:li xmpGImg:format="/9gAEA=="/></rdf:Alt></xmp:Thumbnails></rdf:Description></rdf:RDF></x:xmpmeta>';
		$results = [];
		foreach ([XMP::class, TNoRoomXMP::class] as $class) {
			$xmp = $class::parse($packet);
			$report = array_map(static fn (string $what): string => substr($what, 0, strlen('4 p')), $xmp->getUnreadData());
			$removed = $xmp->clearPrivateData(PrivacyCategory::UnreadCarrier);
			$text = $xmp->toXml();
			$results[] = [$report, $removed, substr_count(implode('', array_map(static fn (string $run): string => (string) base64_decode($run), preg_match_all('#[A-Za-z0-9+/=]{16,}#', $text, $runs) ? $runs[0] : [])), 'COM-Oslo'), substr_count($text, 'xmpGImg:format="/9gAEA=="')];
		}
		self::assertSame([[['thumbnail holding metadata' => '4 s'], 4, 0, 1], [['thumbnail not cut' => '4 p'], 1, 0, 1]], $results);
	}

	public function testAThumbnailsPictureIsFoundAfterAnyWhiteSpace()
	{
		// The white space before a picture is passed over however long it is, in an
		// element and in an attribute; cut at 256 characters, a picture after more than 253
		// was no picture, and its comment outlived a scrub.
		$picture = base64_encode("\xFF\xD8" . $this->segment(0xFE, 'COM-Oslo') . "\xFF\xD9");
		$space = str_repeat(' ', 150) . str_repeat('&#xA;', 150) . "\t&#xD;";
		$packet = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><rdf:Description rdf:about="" xmlns:xmp="http://ns.adobe.com/xap/1.0/" xmlns:xmpGImg="http://ns.adobe.com/xap/1.0/g/img/"><xmp:Thumbnails><rdf:Alt><rdf:li rdf:parseType="Resource"><xmpGImg:image>' . $space . $picture . '</xmpGImg:image></rdf:li><rdf:li xmpGImg:image="' . $space . $picture . '"/></rdf:Alt></xmp:Thumbnails></rdf:Description></rdf:RDF></x:xmpmeta>';
		$results = [];
		foreach ([XMP::class, TNoRoomXMP::class] as $class) {
			$xmp = $class::parse($packet);
			$report = array_map(static fn (string $what): string => substr($what, 0, strlen('2 p')), $xmp->getUnreadData());
			$removed = $xmp->clearPrivateData(PrivacyCategory::UnreadCarrier);
			$results[] = [$report, $removed, substr_count(implode('', array_map(static fn (string $run): string => (string) base64_decode($run), preg_match_all('#[A-Za-z0-9+/=]{16,}#', $xmp->toXml(), $runs) ? $runs[0] : [])), 'COM-Oslo'), $class::parse($xmp->toXml())->getUnreadData()];
		}
		self::assertSame([[['thumbnail holding metadata' => '2 s'], 2, 0, []], [['thumbnail not cut' => '2 p'], 1, 0, []]], $results);
	}

	public function testAPictureSplitByACommentIsReadAndRemovedAsOneText()
	{
		// A picture's text is all of its text and CDATA, the comment between them no part of
		// it: read whole, and emptied whole where it is too long to read.  Emptied a piece at
		// a time, the rest of the picture and its comment stayed.
		$picture = base64_encode("\xFF\xD8" . $this->segment(0xFE, 'COM-Oslo') . "\xFF\xD9");
		$packet = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><rdf:Description rdf:about="" xmlns:xmp="http://ns.adobe.com/xap/1.0/" xmlns:xmpGImg="http://ns.adobe.com/xap/1.0/g/img/"><xmp:Thumbnails><rdf:Alt><rdf:li rdf:parseType="Resource"><xmpGImg:image>' . substr($picture, 0, 8) . '<!-- x -->' . substr($picture, 8, 20) . '<![CDATA[' . substr($picture, 28) . ']]></xmpGImg:image></rdf:li></rdf:Alt></xmp:Thumbnails></rdf:Description></rdf:RDF></x:xmpmeta>';
		$results = [];
		foreach ([XMP::class, TNoRoomXMP::class] as $class) {
			$xmp = $class::parse($packet);
			$report = array_keys($xmp->getUnreadData());
			$removed = $xmp->clearPrivateData(PrivacyCategory::UnreadCarrier);
			preg_match('#<xmpGImg:image>(.*)</xmpGImg:image>#s', $xmp->toXml(), $image);
			$text = (string) preg_replace('#<!-- x -->|<!\[CDATA\[|\]\]>#', '', $image[1] ?? '');
			$results[] = [$report, $removed, $text === '' ? '' : (str_contains((string) base64_decode($text), 'COM-Oslo') ? 'comment' : 'picture'), $class::parse($xmp->toXml())->getUnreadData()];
		}
		self::assertSame([[['thumbnail holding metadata'], 1, 'picture', []], [['thumbnail not cut'], 1, '', []]], $results);
	}

	public function testOnlyTheFieldsOfAThumbnailThatHoldItsPictureAreRead()
	{
		// A format whose first characters read as no more than a JPEG's start of image is a
		// format, and stays; an attribute of the property itself is read like any other.
		$picture = base64_encode("\xFF\xD8" . $this->segment(0xFE, 'COM-Oslo') . "\xFF\xD9");
		$xmp = TNoRoomXMP::parse('<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><rdf:Description rdf:about="" xmlns:xmp="http://ns.adobe.com/xap/1.0/" xmlns:xmpGImg="http://ns.adobe.com/xap/1.0/g/img/"><xmp:Thumbnails xmpGImg:format="/9gAEA==" xmpGImg:image="' . $picture . '"/></rdf:Description></rdf:RDF></x:xmpmeta>');
		$report = substr($xmp->getUnreadData()['thumbnail not cut'] ?? '', 0, strlen('1 preview,'));
		$removed = $xmp->clearPrivateData(PrivacyCategory::UnreadCarrier);
		self::assertSame(['1 preview,', 1, 1, 1], [$report, $removed, substr_count($xmp->toXml(), 'xmpGImg:format="/9gAEA=="'), substr_count($xmp->toXml(), 'xmpGImg:image=""')]);
	}

	public function testAHeaderOfAPreviewThatEndsBeforeWhatItStatesGoesWhole()
	{
		// Every byte of such a header is the header's by its definition, so a text in it was
		// kept with nothing said of it.  No reader shows a picture with a frame header or a
		// restart interval cut short, and one with such a DHP segment is shown without it.
		$segment = fn (int $marker, string $payload): string => $this->segment($marker, $payload);
		$frame = $segment(0xC0, "\x08\0\x08\0\x08\1\1\x11\0");
		$end = $segment(0xDA, "\1\1\0\0\x3F\0") . "\x12\x34\xFF\xD9";
		$given = [
			'DHP' => $segment(0xDE, 'SECRETMARKx') . $frame,
			'frame before a whole one' => $segment(0xC2, 'SECRETMARKx') . $frame,
			'frame after a whole one' => $frame . $segment(0xC0, "\x08\0\x08\0\x08\4\1\x11\0text"),
			'frame alone' => $segment(0xC0, 'SECRETMARKx'),
			'restart interval' => $segment(0xDD, 'S') . $frame,
		];
		$seen = [];
		$kept = [];
		foreach ($given as $name => $segments) {
			$jpeg = "\xFF\xD8" . $segments . $end;
			$stripped = ImageFile::stripPreviewMetadata($jpeg);
			$seen[$name] = [ImageFile::findPreviewMetadata($jpeg), bin2hex($stripped), ImageFile::findPreviewMetadata($stripped)];
			$kept[$name] = $jpeg === ImageFile::stripPreviewMetadata($jpeg, PrivacyCategory::UnreadCarrier) ? ImageFile::findPreviewMetadata($jpeg, PrivacyCategory::UnreadCarrier) : null;
		}
		$whole = bin2hex("\xFF\xD8" . $frame . $end);
		self::assertSame([
			'DHP' => [[PrivacyCategory::UnknownBlock => [1, 15]], $whole, []],
			'frame before a whole one' => [[PrivacyCategory::UnknownBlock => [1, 15]], $whole, []],
			'frame after a whole one' => [[PrivacyCategory::UnknownBlock => [1, 17]], $whole, []],
			'frame alone' => [[PrivacyCategory::UnknownBlock => [1, 15]], bin2hex("\xFF\xD8" . $end), []],
			'restart interval' => [[PrivacyCategory::UnknownBlock => [1, 5]], $whole, []],
		], $seen);
		self::assertSame(array_fill_keys(array_keys($given), []), $kept);

		// One that holds nothing hides nothing, and one that is whole is the picture's.
		$jpeg = "\xFF\xD8" . $segment(0xDD, "\0") . $segment(0xDE, '') . $segment(0xDD, "\0\1") . $frame . $end;
		self::assertSame([[], bin2hex($jpeg)], [ImageFile::findPreviewMetadata($jpeg), bin2hex(ImageFile::stripPreviewMetadata($jpeg))]);
	}

	public function testASegmentOfAPreviewUnderAMarkerNoPictureIsMadeOfGoesWhole()
	{
		// The file's own rule.  Under a reserved marker, the two of JPEG-LS in a picture
		// that is not coded so, an EXP segment of more than its byte or after the number of
		// lines, a text stayed in a preview with nothing said of it.
		$segment = fn (int $marker, string $payload): string => $this->segment($marker, $payload);
		$frame = $segment(0xC0, "\x08\0\x08\0\x08\1\1\x11\0");
		$lossless = $segment(0xF7, "\x08\0\x08\0\x08\1\1\x11\0");
		$end = $segment(0xDA, "\1\1\0\0\x3F\0") . "\x12\x34\xFF\xD9";
		$text = 'SECRETMARK';
		$tables = $segment(0xF8, "\1\0\xFF\0\3\0\7\0\x15\0\x40");
		$given = [
			'reserved' => [$segment(0x02, $text) . $segment(0xF0, $text) . $segment(0xC8, $text) . $frame, [3, 42], $frame],
			'EXP' => [$segment(0xDF, $text) . $segment(0xDF, "\x11") . $frame, [1, 14], $segment(0xDF, "\x11") . $frame],
			'number of lines' => [$frame . $segment(0xDC, "\0\x08" . $text) . $segment(0xDC, 'S'), [2, 15], $frame . $segment(0xDC, "\0\x08")],
			'JPEG-LS beside a frame' => [$segment(0xF8, $text) . "\xFF" . $lossless . $frame, [2, 27], "\xFF" . $frame],
			'JPEG-LS parameters alone' => [$segment(0xF8, $text), [1, 14], ''],
			'JPEG-LS' => [$segment(0xF8, 'S') . "\xFF" . $lossless . $tables . $segment(0xF7, 'S'), [1, 5], $segment(0xF8, 'S') . "\xFF" . $lossless . $tables],
			'nothing in it' => [$segment(0xF0, "\0\0") . $segment(0xDF, '') . $frame, null, $segment(0xF0, "\0\0") . $segment(0xDF, '') . $frame],
		];
		$seen = [];
		$expected = [];
		foreach ($given as $name => [$segments, $found, $left]) {
			$jpeg = "\xFF\xD8" . $segments . $end;
			$stripped = ImageFile::stripPreviewMetadata($jpeg);
			$seen[$name] = [ImageFile::findPreviewMetadata($jpeg), bin2hex($stripped), ImageFile::findPreviewMetadata($stripped), ImageFile::findPreviewMetadata($jpeg, PrivacyCategory::UnreadCarrier)];
			$expected[$name] = [$found === null ? [] : [PrivacyCategory::UnknownBlock => $found], bin2hex("\xFF\xD8" . $left . $end), [], []];
		}
		self::assertSame($expected, $seen);

		// One that ends, or goes on as no segment, before any scan is told by what there is.
		$parameters = $segment(0xF8, $text);
		self::assertSame(["\xFF\xD8" . $lossless . $parameters, "\xFF\xD8" . $lossless . $parameters . 'no marker', "\xFF\xD8no marker"], array_map(ImageFile::stripPreviewMetadata(...), [
			"\xFF\xD8" . $lossless . $parameters,
			"\xFF\xD8" . $lossless . $parameters . 'no marker',
			"\xFF\xD8" . $parameters . 'no marker',
		]));
	}

	public function testOnlyTheSegmentsOfAPreviewThatAreNotItsPicturesAreItsMetadata()
	{
		// A preview's JFIF header, Adobe's segment, its color profile, Photoshop's Adobe_CM
		// and a box of JPEG XT say how its picture is stored and are kept, by the rules a
		// JPEG keeps them by: a second JFIF header, and color-profile segments that do not
		// read as a profile, are copies no reader reads, and Adobe's segment holds no more
		// than twelve bytes.  Any other application segment, another JUMBF box and a
		// comment are its own metadata, and a segment under a reserved marker is of no known
		// purpose, as in the file.  The walk stops where the picture's data begins,
		// at a marker that has no length, or at a segment that does not fit.
		$segment = fn (int $marker, string $payload): string => $this->segment($marker, $payload);
		$segments = [
			$segment(0xE0, "JFIF\0\1\1\0\0\1\0\1\0\0jf"), $segment(0xE0, "JFXX\0\x10"), $segment(0xEE, 'Adobe' . str_repeat("\0", 7) . 'tail'), $segment(0xEE, 'Other'),
			$segment(0xE2, "ICC_PROFILE\0\1\1"), $segment(0xE2, "MPF\0"), $segment(0xDB, "\0" . str_repeat("\1", 64)), $segment(0xF0, 'x'), $segment(0xFE, 'comment'),
			$segment(0xEB, "JP\0\1\0\0\0\1" . pack('N', 8) . 'SPEC'), $segment(0xEB, "JP\0\1\0\0\0\1" . pack('N', 8) . 'jumb'),
			$segment(0xE0, "JFIF\0\1\1\0\0\1\0\1\0\0"), $segment(0xED, "Adobe_CM\0\1cm"),
		];
		$kinds = static function (array $kinds): array {
			ksort($kinds);
			return $kinds;
		};
		$found = static fn (string $jpeg, int $types = PrivacyCategory::UnreadCarrier | PrivacyCategory::UnknownBlock): array => ImageFile::findPreviewMetadata($jpeg, $types);
		$scan = "\xFF\xDA" . pack('n', 2) . $segment(0xFE, 'after the scan');
		$jpeg = "\xFF\xD8" . implode('', $segments) . $scan;
		$cut = "\xFF\xD8" . $segment(0xFE, 'one') . "\xFF\xFE\x00\x01" . $segment(0xFE, 'two');
		$one = [PrivacyCategory::UnreadCarrier => [1, strlen($segment(0xFE, 'one'))]];
		$metadata = [1, 3, 4, 5, 8, 10, 11];
		$bytes = array_sum(array_map(static fn (int $index): int => strlen($segments[$index]), $metadata));
		self::assertSame([
			$kinds([PrivacyCategory::UnreadCarrier => [7, $bytes], PrivacyCategory::UnknownBlock => [4, 13]]),
			[PrivacyCategory::UnknownBlock => [4, 13]],
			[],
			$one, $one, $one, $one,
			[],
		], [
			$found($jpeg),
			$found($jpeg, PrivacyCategory::UnknownBlock),
			$found($jpeg, PrivacyCategory::Description),
			$found($cut),
			$found("\xFF\xD8" . $segment(0xFE, 'one') . "\xFF\x01" . $segment(0xFE, 'two')),
			$found("\xFF\xD8" . $segment(0xFE, 'one') . "\0" . $segment(0xFE, 'two')),
			$found("\xFF\xD8" . $segment(0xFE, 'one') . "\xFF\xFE\x01\x00longer than the preview"),
			$found('not a JPEG' . $segment(0xFE, 'one')),
		]);

		// Taken out, a tail leaves its segment stating its new length, and nothing is found
		// again; what is not asked for stays.
		$stripped = ImageFile::stripPreviewMetadata($jpeg);
		self::assertSame([
			"\xFF\xD8" . $segment(0xE0, "JFIF\0\1\1\0\0\1\0\1\0\0") . $segment(0xEE, 'Adobe' . str_repeat("\0", 7)) . $segments[6] . $segments[9] . $segment(0xED, "Adobe_CM\0\1") . $scan,
			[],
			"\xFF\xD8" . $segment(0xE0, "JFIF\0\1\1\0\0\1\0\1\0\0") . implode('', array_slice($segments, 1, 1)) . $segment(0xEE, 'Adobe' . str_repeat("\0", 7)) . implode('', array_slice($segments, 3, 4)) . implode('', array_slice($segments, 8, 4)) . $segment(0xED, "Adobe_CM\0\1") . $scan,
			$jpeg,
		], [
			$stripped,
			$found($stripped),
			ImageFile::stripPreviewMetadata($jpeg, PrivacyCategory::UnknownBlock),
			ImageFile::stripPreviewMetadata($jpeg, PrivacyCategory::Description),
		]);

		// A preview after the header of another structure is walked from where it begins,
		// and made again with the header as it was.
		$header = str_repeat("\x01", 28);
		self::assertSame([[], $one, $header . "\xFF\xD8" . $scan], [
			ImageFile::findPreviewMetadata($header . "\xFF", PrivacyCategory::UnreadCarrier, 28),
			ImageFile::findPreviewMetadata($header . "\xFF\xD8" . $segment(0xFE, 'one') . $scan, PrivacyCategory::UnreadCarrier, 28),
			ImageFile::stripPreviewMetadata($header . "\xFF\xD8" . $segment(0xFE, 'one') . $scan, PrivacyCategory::UnreadCarrier, 28),
		]);

		// A JFIF header is fourteen bytes and the thumbnail its last two state.  One too
		// short to state them is no header, as in the file itself, and the next is the
		// picture's.
		$thumbnail = "JFIF\0\1\1\0\0\1\0\1\1\2" . str_repeat("\x80", 6);
		$short = $segment(0xE0, "JFIF\0\1\1\0\0\1\0\1\0");
		self::assertSame([[], [PrivacyCategory::UnknownBlock => [1, 4]], [PrivacyCategory::UnreadCarrier => [1, strlen($short)]]], [
			$found("\xFF\xD8" . $segment(0xE0, $thumbnail) . $scan),
			$found("\xFF\xD8" . $segment(0xE0, $thumbnail . 'XS-O') . $scan),
			$found("\xFF\xD8" . $short . $segment(0xE0, $thumbnail) . $scan),
		]);

		// A profile is read from its segments in the order they state, and one is kept
		// where they read as one; a segment too short to state its place is no part of one,
		// and with it none of them is.
		$profile = ICCProfileBuilder::sRgb();
		$half = intdiv(strlen($profile), 2);
		$short = $segment(0xE2, "ICC_PROFILE\0");
		$second = $segment(0xE2, "ICC_PROFILE\0\2\2" . substr($profile, $half));
		$first = $segment(0xE2, "ICC_PROFILE\0\1\2" . substr($profile, 0, $half));
		self::assertSame([[], [PrivacyCategory::UnreadCarrier => [1, strlen($short)]], [PrivacyCategory::UnreadCarrier => [3, strlen($second . $first . $short)]], "\xFF\xD8" . $scan], [
			$found("\xFF\xD8" . $second . $first . $scan),
			$found("\xFF\xD8" . $short . $scan),
			$found("\xFF\xD8" . $second . $first . $short . $scan),
			ImageFile::stripPreviewMetadata("\xFF\xD8" . $second . $first . $short . $scan),
		]);

		// Each kind is reported once, however many previews hold it.
		self::assertSame([
			'p holding metadata' => '14 segments, ' . (2 * $bytes) . ' bytes: the p is a JPEG with segments of its own -- an Exif block, a packet, a comment -- which are not read',
			'p holding bytes past the end of a segment' => '8 segments, 26 bytes: what a segment of the p holds past the length its definition gives it, where no reader looks, or a segment that is no picture\'s or ends before what it states',
		], ImageFile::reportPreviewMetadata(ImageFile::addPreviewFindings([$found($jpeg), $found($jpeg), []]), 'p', 'the p'));
		self::assertSame(
			[
				'p holding metadata' => '1 segment, ' . strlen($segment(0xFE, 'one')) . ' bytes: the p is a JPEG with segments of its own -- an Exif block, a packet, a comment -- which are not read',
				'p holding bytes past the end of a segment' => '1 segment, 4 bytes: what a segment of the p holds past the length its definition gives it, where no reader looks, or a segment that is no picture\'s or ends before what it states',
			],
			ImageFile::reportPreviewMetadata($kinds($found($cut) + $found("\xFF\xD8" . $segments[2] . $scan)), 'p', 'the p'),
		);

		// A thumbnail of the packet stated in an attribute is found as well.
		$preview = "\xFF\xD8" . $segment(0xFE, 'SECRET-attribute') . "\xFF\xD9";
		$xmp = XMP::parse('<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><rdf:Description rdf:about="" xmlns:xmp="http://ns.adobe.com/xap/1.0/" xmp:Thumbnails="' . base64_encode($preview) . '"/></rdf:RDF></x:xmpmeta>');
		self::assertSame(['thumbnail holding metadata'], array_keys($xmp->getUnreadData(PrivacyCategory::UnreadCarrier)));
		self::assertSame(1, $xmp->clearPrivateData(PrivacyCategory::UnreadCarrier));
		self::assertStringNotContainsString(base64_encode('SECRET'), $xmp->toPacketText());
	}

	public function testEveryRemovalIsCountedWhateverItsRemoverAnswers()
	{
		// A remover written as an arrow function answers what the call it makes answers --
		// removing the data after the last box answers false where the box before it took
		// that byte with it -- and is counted all the same; only the answer that says it
		// went with something removed before it is not.
		$file = new class () extends JPEGImage {
			protected function findUnreadData(): array
			{
				return [
					'false' => [PrivacyCategory::UnknownBlock, '', fn () => false],
					'nothing' => [PrivacyCategory::UnknownBlock, '', function (): void {
					}],
					'zero' => [PrivacyCategory::UnknownBlock, '', fn () => 0],
					'gone' => [PrivacyCategory::UnknownBlock, '', fn () => self::RemovedAlready],
					'gone too' => [PrivacyCategory::UnknownBlock, '', fn () => self::RemovedAlready],
				];
			}
		};
		self::assertSame(3, $file::fromString($this->jpeg(''))->clearPrivateData(PrivacyCategory::UnknownBlock));
	}

	public function testAPacketThatDoesNotParseIsAnUnreadCarrier()
	{
		// Text where a packet belongs: nothing in it can be cleaned by category, so it is
		// reported, and removed whole when asked.  A packet that reads is not reported.
		$jpeg = $this->jpeg($this->segment(0xE1, JPEGImage::XMP_IDENTIFIER . '<x:xmpmeta>not RDF, SECRET-notxmp</x:xmpmeta>'));
		self::assertNull(JPEGImage::fromString($jpeg)->getXMP());
		$this->assertUnread($jpeg, ['XMP packet not read' => PrivacyCategory::UnreadCarrier]);
		self::assertSame(
			['XMP packet not read' => '45 bytes that do not parse as a packet'],
			JPEGImage::fromString($jpeg)->getUnreadData(),
		);
		$jpeg = $this->jpeg($this->segment(0xE1, JPEGImage::XMP_IDENTIFIER . $this->packet()));
		self::assertSame([], JPEGImage::fromString($jpeg)->getUnreadData());
	}

	public function testAPacketThatDeclaresADocumentTypeIsNoPacket()
	{
		// XMP has no document type, and a document type is where entities are declared.
		// The parser keeps each reference to one as a node, so reading a property's text
		// expanded them all: a few kilobytes of packet read as hundreds of megabytes.
		$text = str_replace(
			['<x:xmpmeta', '</rdf:RDF>'],
			['<!DOCTYPE x [<!ENTITY a "SECRET-entity">]><x:xmpmeta', '<rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:source>' . str_repeat('&a;', 200) . '</dc:source></rdf:Description></rdf:RDF>'],
			$this->packet(),
		);
		self::assertStringContainsString('<!DOCTYPE', $text);
		self::assertFalse(XMP::parse($text));
		self::assertNotFalse(XMP::parse(str_replace('<!DOCTYPE x [<!ENTITY a "SECRET-entity">]>', '', str_replace('&a;', '', $text))));

		$jpeg = $this->jpeg($this->segment(0xE1, JPEGImage::XMP_IDENTIFIER . $text));
		self::assertNull(JPEGImage::fromString($jpeg)->getXMP());
		$this->assertUnread($jpeg, ['XMP packet not read' => PrivacyCategory::UnreadCarrier]);
	}

	public function testWithoutTheDomExtensionAPacketReadsAsAbsentAndIsStillRemoved()
	{
		// The extension is suggested: without it a packet cannot be read, which is no
		// reason for opening the file or scrubbing it to end in an undefined class.
		self::assertFalse(TNoDomXMP::parse($this->packet()));
		try {
			new TNoDomXMP();
			self::fail('a packet was made without the DOM');
		} catch (\RuntimeException $e) {
			self::assertStringContainsString('dom extension', $e->getMessage());
		}
		$jpeg = TNoDomJPEG::fromString($this->jpeg($this->segment(0xE1, JPEGImage::XMP_IDENTIFIER . str_replace('<rdf:RDF', '<!-- SECRET-packet --><rdf:RDF', $this->packet()))));
		self::assertNull($jpeg->getXMP());
		self::assertSame(['XMP packet not read'], array_keys($jpeg->getUnreadData()));
		self::assertSame(0, $jpeg->clearPrivateData(PrivacyCategory::Location));
		self::assertStringContainsString('SECRET-packet', $jpeg->toBinary());
		self::assertSame(1, $jpeg->clearPrivateData());
		self::assertStringNotContainsString('SECRET-packet', $jpeg->toBinary());
		self::assertNull($jpeg->getXmpText());
	}

	public function testIptcDatasetsWithNoDefinition()
	{
		$block = "\x1C\x02\x69\x00\x04kept" . "\x1C\x02\x63\x00\x0ESECRET-dataset";
		$iptc = IPTC::parse($block);
		self::assertSame(['datasets with no definition' => '1 of them, 19 bytes, kept as read and not interpreted'], $iptc->getUnreadData());
		self::assertSame([], $iptc->getUnreadData(PrivacyCategory::UnreadCarrier));
		self::assertSame(0, $iptc->clearPrivateData(PrivacyCategory::Location));
		self::assertSame($block, $iptc->toBinary(null, false));
		self::assertSame(1, $iptc->clearPrivateData(PrivacyCategory::UnknownBlock));
		self::assertSame("\x1C\x02\x69\x00\x04kept", $iptc->toBinary('UTF-8', false));
		self::assertSame([], $iptc->getUnreadData());
		self::assertSame(0, $iptc->clearPrivateData(PrivacyCategory::UnknownBlock));
	}

	public function testGifExtensionsThatAreNotRead()
	{
		$application = static fn (string $identity, string $data): string => "!\xFF\x0B" . $identity . chr(strlen($data)) . $data . "\0";
		$magic = "\x01" . implode('', array_map('chr', range(255, 0))) . "\0";
		$packet = static fn (string $xmp): string => "!\xFF\x0BXMP DataXMP" . $xmp . $magic;
		$gif = 'GIF89a' . pack('vvCCC', 1, 1, 0x80, 1, 0) . "\0\0\0\xFF\xFF\xFF"
			. $application('NETSCAPE2.0', "\x01\x00\x00")
			. $packet($this->packet())
			. $packet('<x:xmpmeta xmlns:x="adobe:ns:meta/">SECRET-xmp2</x:xmpmeta>')
			. $application('MGKIPTC0000', 'SECRET-mgk')
			. $application('VENDORAPP10', 'SECRET-vendor')
			. ',' . pack('vvvvC', 0, 0, 1, 1, 0) . "\x02\x02\x44\x01\x00" . ';' . 'SECRET-trailing';
		$round = $this->assertUnread($gif, [
			'data after the trailer' => PrivacyCategory::TrailingData,
			'metadata extensions not read' => PrivacyCategory::UnreadCarrier,
			'application extensions of unknown purpose' => PrivacyCategory::UnknownBlock,
		]);
		self::assertInstanceOf(GIFImage::class, $round);
		self::assertSame(0, $round->getLoopCount(), 'the loop count is the animation\'s, and stays');
		self::assertStringStartsWith('2 extensions, ', GIFImage::fromString($gif)->getUnreadData()['metadata extensions not read']);
	}

	public function testAGifBlockThatIsKeptIsHeldToItsDefinition()
	{
		// What a GIF keeps for the picture has room for more than the picture: an
		// application extension that names no application, text after the eleven bytes of
		// a name, sub-blocks a loop extension does not define, a control block longer than
		// its four bytes, one that no image follows, and bytes after the end code in the
		// image data's own sub-blocks.
		$application = static fn (string ...$blocks): string => "!\xFF" . implode('', array_map(static fn (string $block): string => chr(strlen($block)) . $block, $blocks)) . "\0";
		$gif = 'GIF89a' . pack('vvCCC', 1, 1, 0x80, 1, 0) . "\0\0\0\xFF\xFF\xFF"
			. $application('SECRET-ab', 'SECRET-short')
			. $application('NETSCAPE2.0SECRET-name', "\x01\x00\x00", 'SECRET-loop')
			. "!\xF9\x0E\0\0\0\0SECRET-gce\0"
			. ',' . pack('vvvvC', 0, 0, 1, 1, 0) . "\x02\x0C\x44\x01SECRET-lzw\0"
			. "!\xF9\x0E\0\0\0\0SECRET-end\0"
			. ';';
		$round = $this->assertUnread($gif, [
			'application extensions of unknown purpose' => PrivacyCategory::UnknownBlock,
			'graphic control extensions with no image' => PrivacyCategory::UnknownBlock,
			'bytes after an application identity' => PrivacyCategory::UnknownBlock,
			'loop extensions holding more than the loop' => PrivacyCategory::UnknownBlock,
			'graphic control extensions longer than the format defines' => PrivacyCategory::UnknownBlock,
			'bytes after the image data' => PrivacyCategory::UnknownBlock,
		]);
		self::assertInstanceOf(GIFImage::class, $round);
		self::assertSame(0, $round->getLoopCount(), 'the loop count is the animation\'s, and stays');
		self::assertSame(
			'GIF89a' . pack('vvCCC', 1, 1, 0x80, 1, 0) . "\0\0\0\xFF\xFF\xFF"
			. $application('NETSCAPE2.0', "\x01\x00\x00") . "!\xF9\x04\0\0\0\0\0" . ',' . pack('vvvvC', 0, 0, 1, 1, 0) . "\x02\x02\x44\x01\0" . ';',
			$round->toBinary()
		);
	}

	public function testAColorNoPixelIsDrawnInIsAnUnknownBlock()
	{
		// A color table is the colors a picture may be drawn in, and an entry no pixel is
		// drawn in is shown by no decoder: three bytes of anything.  The global table is
		// judged by the frames that use it and the background color, a local table by its
		// frame and the transparent color it names; each keeps its length and every index
		// its place, the entries no pixel uses made black.
		$lzw = static fn (string $indexes): string => "\x02" . chr(strlen($data = GIFLZWCompressor::compress($indexes, 2))) . $data . "\0";
		$frame = static fn (string $indexes, string $local = ''): string => ','
			. pack('vvvvC', 0, 0, 2, 1, $local === '' ? 0 : 0x82) . $local . $lzw($indexes);
		// Eight entries a table: 0 and 1 are drawn in, 2 to 4 hold a marker, 5 is the
		// transparent color of the frame with a table of its own, and 1 the background.
		$gif = 'GIF89a' . pack('vvCCC', 2, 1, 0x82, 1, 0) . "\0\0\0\xFF\xFF\xFF" . 'SECRET-gl' . str_repeat("\0", 9)
			. $frame("\x00\x00")
			. "!\xF9\x04\x01\0\0\x05\0" . $frame("\x00\x01", 'KEEP-l' . 'SECRET-lo' . 'abc' . str_repeat("\0", 6))
			. $frame("\x00\x00")
			. ';';
		$round = $this->assertUnread($gif, ['colors no pixel uses' => PrivacyCategory::UnknownBlock], ['KEEP-l']);
		self::assertInstanceOf(GIFImage::class, $round);
		self::assertSame("\0\0\0\xFF\xFF\xFF" . str_repeat("\0", 18), $round->getGlobalColorTable());
		self::assertSame('KEEP-l' . str_repeat("\0", 9) . 'abc' . str_repeat("\0", 6), $round->getFrame(1)->getLocalColorTable());
		self::assertSame(["\x00\x00", "\x00\x01", "\x00\x00"], array_map(static fn (GIFFrame $frame): string => $frame->getPixels(), $round->getFrames()));
		self::assertSame('2 color tables, 18 bytes: 6 entries that no pixel of the picture is drawn in, nor the background or a transparent color named', ImageFile::fromString($gif)->getUnreadData()['colors no pixel uses']);

		// A frame whose data does not draw every pixel leaves the table it uses unjudged,
		// since decoders fill the rest as each chooses, and that is reported; so does one
		// past the work the file is given, and the colors stay.
		$cut = 'GIF89a' . pack('vvCCC', 2, 1, 0x82, 0, 0) . "\0\0\0\xFF\xFF\xFF" . 'SECRET-gl' . str_repeat("\0", 9)
			. ',' . pack('vvvvC', 0, 0, 2, 1, 0) . "\x02\x01\x04\x00;";
		$file = GIFImage::fromString($cut);
		self::assertSame(['colors not judged' => '4 entries of 1 color table that no pixel was found drawn in, used by a frame that ends before its last pixel or holds a code that stands for nothing: kept'], $file->getUnreadData());
		self::assertSame(0, $file->clearPrivateData());
		self::assertSame($cut, $file->toBinary());
		self::assertSame([], $file->getUnreadData(PrivacyCategory::TrailingData));
		$file = GIFImage::fromString($gif);
		$file->setMaxLzwWork(0);
		self::assertSame(['image data not measured'], array_keys($file->getUnreadData()));
		self::assertSame(0, $file->clearPrivateData());
		self::assertStringContainsString('SECRET-gl', $file->toBinary());
	}

	public function testAGifFrameThatDoesNotSayWhereItsPictureEndsIsKeptAndNamed()
	{
		// Clear, 0, then a code that stands for nothing, and clear, 1, 1, 1, 1: GD goes on
		// past the code and shows what follows, and other decoders do not.  The data runs out
		// before the picture is whole, so nothing says that any of it lies after that.  The
		// frame was cut at the code, which took half a picture out of the file.
		$bad = "\x02\x03\xc4\x99\x24\0";
		$table = "\0\0\0\xFF\xFF\xFF" . 'KEEP-t';
		$frame = static fn (string $data, string $local = ''): string => ',' . pack('vvvvC', 0, 0, 9, 9, $local === '' ? 0 : 0x81) . $local . $data;
		$good = "\x02\x02\x04\x0a\0";   // clear, 0, 0 and the end: two pixels of 81
		$head = 'GIF89a' . pack('vvCCC', 9, 9, 0x81, 0, 0) . $table;
		$file = GIFImage::fromString($gif = $head . $frame($bad) . $frame($bad, $table) . ';');
		self::assertSame(['image data not measured' => '2 frames holding a code that stands for nothing, and not saying where their picture ends: kept, with whatever follows the end of their picture and every color of their table'], $file->getUnreadData());
		self::assertSame(0, $file->clearPrivateData());
		self::assertSame($gif, $file->toBinary());

		// With a frame past the work as well, each reason is given; and a table of a frame
		// that ends early is told of apart from the ones of the frames that were not measured.
		$file = GIFImage::fromString($gif = $head . $frame($bad) . $frame($good, $table) . $frame($bad) . ';');
		$file->setMaxLzwWork($file->getFrame(0)->getMeasureWork() + $file->getFrame(1)->getMeasureWork());
		self::assertSame([
			'image data not measured' => sprintf('1 frame past the %d bytes of image data that are measured in one file, which setMaxLzwWork() raises, and 1 frame holding a code that stands for nothing, and not saying where its picture ends: kept, with whatever follows the end of their picture and every color of their table', $file->getMaxLzwWork()),
			'colors not judged' => '3 entries of 1 color table that no pixel was found drawn in, used by a frame that ends before its last pixel or holds a code that stands for nothing: kept',
		], $file->getUnreadData());
		$early = [];
		foreach (["\0\0\0\0\0\0" . 'abc' . "\0\0\0", $table] as $local) {
			$early[] = GIFImage::fromString($head . $frame($good, $local) . $frame($good, $local === $table ? $table : str_repeat("\0", 12)) . ';')->getUnreadData()['colors not judged'];
		}
		self::assertSame(['1 entry of 1 color table', '6 entries of 2 color tables'], array_map(static fn (string $said): string => explode(' that ', $said)[0], $early));
	}

	public function testWhatFollowsTheLastPixelOfADamagedGifFrameGoesAndGdDrawsTheSamePicture()
	{
		TestGraphics::requireGd();
		// Codes at the widths they are read at, many of them ones the dictionary has not
		// reached.  The first three clear the memory GD would otherwise draw from.
		mt_srand(45);
		$table = "\x01\x01\x01\x02\x02\x02\x03\x03\x03\x04\x04\x04";
		$pixels = static function (string $bytes): string {
			$image = imagecreatefromstring($bytes);
			$drawn = '';
			for ($at = 0; $at < 63; $at++) {
				$drawn .= chr(imagecolorat($image, $at % 9, intdiv($at, 9)));
			}
			return $drawn;
		};
		$wrong = [];
		$drawn = [];
		for ($case = 0; $case < 40; $case++) {
			$bits = '001' . '000' . '001';   // clear, 0, clear: the least bit of a code first
			for ($next = 6, $width = 3, $count = 0; $count < 63; $count++) {
				$code = mt_rand(0, 2) > 0 ? mt_rand(0, 1) : mt_rand($next - 1, (1 << $width) - 1);
				$code = $code === 5 ? 0 : $code;   // no end code: GD does not end at one
				$bits .= strrev(str_pad(decbin($code), $width, '0', STR_PAD_LEFT));
				$next += (int) ($count > 0);
				$width += (int) ($next >= 1 << $width);
			}
			$data = 'SECRET after the picture';
			foreach (array_reverse(str_split($bits . str_repeat('0', -strlen($bits) & 7), 8)) as $byte) {
				$data = chr(bindec(strrev($byte))) . $data;
			}
			$bytes = 'GIF89a' . pack('vvCCC', 9, 7, 0x81, 0, 0) . $table . ',' . pack('vvvvC', 0, 0, 9, 7, 0) . "\x02" . chr(strlen($data)) . $data . "\0;";
			$file = GIFImage::fromString($bytes);
			$file->clearPrivateData();
			$clean = $file->toBinary();
			$drawn[$pixels($bytes)] = true;
			if (str_contains($clean, 'SECRET') || $pixels($clean) !== $pixels($bytes) || !str_contains($clean, $table) || $file->clearPrivateData() !== 0 || array_keys($file->getUnreadData()) !== ['colors not judged']) {
				$wrong[$case] = bin2hex($data);
			}
		}
		self::assertSame([], $wrong);
		self::assertGreaterThan(30, count($drawn), 'the pictures are not all one');
	}

	public function testTheUnusedColorsOfManyTablesAreHeldAsAByteEach()
	{
		// A report holds which entries of each table no pixel uses until it is done.  As
		// lists of numbers they were five times the tables, which are what the file pays for.
		$frame = ',' . pack('vvvvC', 0, 0, 1, 1, 0x87) . str_repeat('abc', 256) . "\x02\x02\x44\x01\0";
		$file = GIFImage::fromString('GIF89a' . pack('vvCCC', 1, 1, 0, 0, 0) . str_repeat($frame, 300) . ';');
		$before = memory_get_usage();
		memory_reset_peak_usage();
		self::assertSame('300 color tables, 229500 bytes: 76500 entries that no pixel of the picture is drawn in, nor the background or a transparent color named', $file->getUnreadData()['colors no pixel uses']);
		self::assertLessThan(300 * 2500, memory_get_peak_usage() - $before);
	}

	public function testTheImageDataOfAGifIsMeasuredUpToTheWorkTheFileIsGiven()
	{
		// Finding where a picture ends passes over every code of its data, so a file is
		// given an amount of data to measure, the frames taken in the order they stand.
		// The frames past it are reported as not measured and kept as they are, with
		// whatever follows their pictures; a scrub of fewer categories measures nothing.
		$frame = ',' . pack('vvvvC', 0, 0, 1, 1, 0) . "\x02\x0C\x44\x01SECRET-lzw\0";
		$gif = 'GIF89a' . pack('vvCCC', 1, 1, 0x80, 1, 0) . "\0\0\0\xFF\xFF\xFF" . $frame . $frame . $frame . ';';
		$work = GIFImage::fromString($gif)->getFrame(0)->getMeasureWork();
		self::assertSame(14, $work);   // twelve bytes of data, their length and the terminator
		$seen = [];
		foreach ([0, $work - 1, $work, 2 * $work, 3 * $work] as $limit) {
			$file = GIFImage::fromString($gif);
			$file->setMaxLzwWork($limit);
			$unread = $file->getUnreadData();
			$seen[] = [$unread['bytes after the image data'] ?? null, $unread['image data not measured'] ?? null];
			$file->clearPrivateData(PrivacyCategory::UnknownBlock);
			$seen[] = substr_count($file->toBinary(), 'SECRET-lzw');
		}
		self::assertSame([
			[null, '3 frames past the 0 bytes of image data that are measured in one file, which setMaxLzwWork() raises: kept, with whatever follows the end of their picture and every color of their table'], 3,
			[null, '3 frames past the 13 bytes of image data that are measured in one file, which setMaxLzwWork() raises: kept, with whatever follows the end of their picture and every color of their table'], 3,
			['1 frame, 10 bytes: in the sub-blocks of the picture, past where it ends', '2 frames past the 14 bytes of image data that are measured in one file, which setMaxLzwWork() raises: kept, with whatever follows the end of their picture and every color of their table'], 2,
			['2 frames, 20 bytes: in the sub-blocks of the picture, past where it ends', '1 frame past the 28 bytes of image data that are measured in one file, which setMaxLzwWork() raises: kept, with whatever follows the end of its picture and every color of its table'], 1,
			['3 frames, 30 bytes: in the sub-blocks of the picture, past where it ends', null], 0,
		], $seen);

		// A scrub of other categories measures no frame, as the work that would cost is not asked for.
		$file = GIFImage::fromString($gif);
		$file->setMaxLzwWork(0);
		self::assertSame(0, $file->clearPrivateData(PrivacyCategory::Location | PrivacyCategory::UnreadCarrier));
		self::assertSame([], $file->getUnreadData(PrivacyCategory::UnreadCarrier | PrivacyCategory::TrailingData));
		self::assertSame(PHP_INT_MAX, (static function () use ($file): int {
			$file->setMaxLzwWork(PHP_INT_MAX);
			return $file->getMaxLzwWork();
		})());
		$file->setMaxLzwWork(null);
		self::assertSame(GIFImage::MaxLzwWork, $file->getMaxLzwWork());
		$this->expectException(\InvalidArgumentException::class);
		$file->setMaxLzwWork(-1);
	}

	public function testPngChunksThatAreNotRead()
	{
		TestExtensions::requireZlib();
		$text = fn (string $keyword, string $value): string => $this->pngChunk('tEXt', $keyword . "\0" . $value);
		$xmp = fn (string $packet): string => $this->pngChunk('iTXt', PNGImage::XmpKeyword . "\0\0\0\0\0" . $packet);
		$png = $this->png(
			$this->pngChunk('eXIf', $this->exif('first'))
			. $this->pngChunk('eXIf', $this->exif('SECRET-exif2'))
			. $xmp($this->packet())
			. $xmp('<x:xmpmeta xmlns:x="adobe:ns:meta/">SECRET-xmp2</x:xmpmeta>')
			. $text('Raw profile type exif', "\nexif\n      14\n" . bin2hex('SECRET-rawexif') . "\n")
			. $text('Raw profile type icc', "\nicc\n      14\n" . bin2hex('SECRET-rawicc!') . "\n")
			. $text('Title', 'an ordinary text chunk')
			. $this->pngChunk('prVt', 'SECRET-private')
			. $this->pngChunk('gAMA', pack('N', 45455)),
		);
		$round = $this->assertUnread($png, [
			'metadata chunks not read' => PrivacyCategory::UnreadCarrier,
			'chunks of unknown purpose' => PrivacyCategory::UnknownBlock,
		]);
		self::assertInstanceOf(PNGImage::class, $round);
		// The packet that is no packet, the Exif profile that holds no Exif block, and the
		// color profile's text chunk that holds no color profile: kept for its keyword
		// alone, that last one was a place for anything.
		self::assertStringStartsWith('3 chunks, ', PNGImage::fromString($png)->getUnreadData()['metadata chunks not read']);

		// An Exif chunk that does not parse is one too, though it is the only one.
		$png = $this->png($this->pngChunk('eXIf', 'SECRET-notexif'));
		$this->assertUnread($png, ['metadata chunks not read' => PrivacyCategory::UnreadCarrier]);

		// A chunk of a type nobody defines is of unknown purpose whether the file says a
		// decoder must understand it or may ignore it; an empty Exif chunk holds nothing.
		$png = $this->png($this->pngChunk('PRVT', 'SECRET-critical') . $this->pngChunk('eXIf', ''));
		$this->assertUnread($png, ['chunks of unknown purpose' => PrivacyCategory::UnknownBlock]);
		self::assertSame([], PNGImage::fromString($this->png($this->pngChunk('eXIf', '')))->getUnreadData());
	}

	public function testWebpChunksThatAreNotRead()
	{
		$chunk = [ContainerFixtures::class, 'chunk'];
		$webp = fn (string $chunks): string => 'RIFF' . pack('V', 4 + strlen($chunks)) . 'WEBP' . $chunks;
		$vp8x = $chunk('VP8X', "\x0C" . str_repeat("\0", 9));
		$bytes = $webp($vp8x
			. $chunk('EXIF', $this->exif('first'))
			. $chunk('EXIF', $this->exif('SECRET-exif2'))
			. $chunk('XMP ', $this->packet())
			. $chunk('XMP ', '<x:xmpmeta xmlns:x="adobe:ns:meta/">SECRET-xmp2</x:xmpmeta>')
			. $chunk('VNDR', 'SECRET-vendor'));
		$round = $this->assertUnread($bytes, [
			'metadata chunks not read' => PrivacyCategory::UnreadCarrier,
			'chunks of unknown purpose' => PrivacyCategory::UnknownBlock,
		]);
		self::assertInstanceOf(WebPImage::class, $round);

		// A chunk that does not parse is not read, though it is the only Exif chunk.  Once
		// it is gone the header no longer promises one.
		$bytes = $webp($chunk('VP8X', "\x08" . str_repeat("\0", 9)) . $chunk('EXIF', 'SECRET-notexif'));
		self::assertNull(WebPImage::fromString($bytes)->getEXIF());
		$round = $this->assertUnread($bytes, ['metadata chunks not read' => PrivacyCategory::UnreadCarrier]);
		self::assertSame(0, ord($round->getRIFF()->getChunk('VP8X')->getData()[0]) & WebPImage::Vp8xExifFlag);
		self::assertSame([], (new WebPImage())->getUnreadData());
	}

	public function testAviChunksThatAreNotRead()
	{
		$chunk = [ContainerFixtures::class, 'chunk'];
		$info = static fn (string $artist): string => $chunk('LIST', 'INFO' . $chunk('IART', $artist . "\0"));
		$avi = ContainerFixtures::avi($info('first'), $info('SECRET-info2'), $chunk('_PMX', $this->packet()), $chunk('_PMX', '<x>SECRET-xmp2</x>'), $chunk('vndr', 'SECRET-vendor'));
		$round = $this->assertUnread($avi, [
			'metadata chunks not read' => PrivacyCategory::UnreadCarrier,
			'chunks of unknown purpose' => PrivacyCategory::UnknownBlock,
		]);
		self::assertInstanceOf(AVIImage::class, $round);
		self::assertStringStartsWith('2 chunks, ', AVIImage::fromString($avi)->getUnreadData()['metadata chunks not read']);
	}

	public function testJpegXlBoxesThatAreNotRead()
	{
		$box = [ContainerFixtures::class, 'box'];
		$jxl = ContainerFixtures::jxl(
			$box('Exif', pack('N', 0) . $this->exif('first')),
			$box('Exif', pack('N', 0) . $this->exif('SECRET-exif2')),
			$box('brob', 'Exif' . 'SECRET-brotli'),
			$box('jbrd', 'SECRET-jbrd'),
			$box('vndr', 'SECRET-vendor'),
			$box('free', 'SECRET-free'),   // what was left where free space is declared
			$box('free', str_repeat("\0", 12)),
		);
		$round = $this->assertUnread($jxl, [
			'compressed boxes not opened' => PrivacyCategory::UnreadCarrier,
			'metadata boxes not read' => PrivacyCategory::UnreadCarrier,
			'boxes of unknown purpose' => PrivacyCategory::UnknownBlock,
			'padding that holds data' => PrivacyCategory::UnknownBlock,
		]);
		self::assertStringContainsString($box('free', str_repeat("\0", 12)), $round->toBinary(), 'free space that is free stays');
		self::assertInstanceOf(JXLImage::class, $round);
		self::assertSame([64, 48], [$round->getWidth(), $round->getHeight()]);
		$report = JXLImage::fromString($jxl)->getUnreadData();
		self::assertStringStartsWith('1 box, ', $report['metadata boxes not read']);
		// Not a Brotli stream where the extension is loaded, and not opened at all where it is not.
		self::assertMatchesRegularExpression('/^1 box, 17 bytes: (' . JXLImage::BrotliNotAStream . '|' . JXLImage::BrotliNoExtension . ')$/', $report['compressed boxes not opened']);
	}

	public function testAMovieHoldsNothingAScrubDoesNotKnow()
	{
		// Beside its user data a movie names the handler of each track and the encoder of
		// its video, states when it, each track and each track's media were made, and has
		// room at its top, in the movie box and in each track for boxes of anyone's own.
		$box = [ContainerFixtures::class, 'box'];
		$full = [ContainerFixtures::class, 'fullBox'];
		$handler = static fn (string $type, string $name): string => $full('hdlr', pack('N', 0) . $type . str_repeat("\0", 12) . $name);
		$times = pack('NN', 0xD0000001, 0xD0000002);
		$entry = static fn (string $name): string => pack('N', 86) . 'avc1' . str_repeat("\0", 6) . pack('n', 1) . str_repeat("\0", 16) . pack('nn', 320, 240)
			. pack('NN', 0x480000, 0x480000) . pack('N', 0) . pack('n', 1) . str_pad($name, 32, "\0") . pack('nn', 24, 0xFFFF);
		// After the entry of a picture, one too short to be another: the reading stops there.
		$samples = static fn (string $name): string => $box('minf', $box('stbl', $full('stsd', pack('N', 2) . $entry($name) . pack('N', 8) . 'none' . str_repeat("\0", 80))));
		$video = $box('trak', $full('tkhd', $times . str_repeat("\0", 72))
			. $box('mdia', $full('mdhd', $times . str_repeat("\0", 12)) . $handler('vide', "SECRET-trackhandler\0") . $samples("\x11SECRET-compressor"))
			. $box('uuid', str_repeat("\x55", 16) . 'SECRET-trackuuid'));
		// A track that is not video has no compressor name where a video's is.
		$sound = $box('trak', $box('mdia', $handler('soun', "\0") . $samples('KEEP-notaname')));
		$data = static fn (string $value, int $type = 1): string => $box('data', pack('NN', $type, 0) . $value);
		$tags = $full('meta', $handler('mdir', "\0") . $box('ilst', $box('covr', $data("\xFF\xD8SECRET-cover\xFF\xD9", 13))
			. $box('aART', $data('SECRET-albumartist')) . $box('tmpo', $data("\0\x78", 21)) . $box('----', $data('SECRET-freeform'))));
		// Keyed metadata the way QuickTime writes it, with nothing before its handler.
		$key = 'com.apple.quicktime.live-photo.auto';
		$keyed = $box('meta', $handler('mdta', "SECRET-keyedhandler\0") . $full('keys', pack('N', 1) . pack('N', 8 + strlen($key)) . 'mdta' . $key)
			. $box('ilst', $box(pack('N', 1), $data("\x01", 22))));   // a key that describes the video says a number of it
		$movie = $box('ftyp', 'isom' . pack('N', 0) . 'isommp41')
			. $box('mdat', str_repeat("\x11", 32))
			. $box('PICT', 'SECRET-preview')
			. $box('moov', $full('mvhd', pack('JJ', 0xD0000001, 0xD0000002) . str_repeat("\0", 92), 1) . $video . $sound . $keyed
				. $box('uuid', str_repeat("\x66", 16) . 'SECRET-movieuuid') . $box('udta', $tags));

		$unknown = PrivacyCategory::UnknownBlock;
		$this->assertUnread($movie, [
			'user data of unknown purpose' => $unknown,
			'boxes of unknown purpose' => $unknown,
			'uuid boxes of unknown purpose' => $unknown,
		], ['KEEP-notaname']);
		$report = BMFFFile::fromString($movie)->getUnreadData();
		self::assertStringStartsWith('2 atoms, ', $report['user data of unknown purpose']);
		self::assertStringStartsWith('2 boxes, ', $report['uuid boxes of unknown purpose']);

		$cases = [
			PrivacyCategory::Software => [3, ['SECRET-trackhandler', 'SECRET-compressor', 'SECRET-keyedhandler']],
			PrivacyCategory::Timestamp => [3, [$times, pack('JJ', 0xD0000001, 0xD0000002)]],
			PrivacyCategory::Thumbnail => [1, ['SECRET-cover']],
			PrivacyCategory::Author => [1, ['SECRET-albumartist']],
		];
		foreach ($cases as $flag => [$count, $gone]) {
			$file = BMFFFile::fromString($movie);
			self::assertSame($count, $file->clearPrivateData($flag), "flag $flag");
			$out = $file->toBinary();
			foreach ($gone as $bytes) {
				self::assertStringNotContainsString($bytes, $out, "flag $flag");
			}
			self::assertSame(substr_count($movie, 'SECRET') - ($flag === PrivacyCategory::Timestamp ? 0 : count($gone)), substr_count($out, 'SECRET'), "flag $flag");
			self::assertSame(0, BMFFFile::fromString($out)->clearPrivateData($flag), "flag $flag");
		}
	}

	public function testAnAviHoldsNothingAScrubDoesNotKnow()
	{
		// The tags of its lists are kept, removed by a category or unknown; a list of no
		// known type is unknown; and the header has room for a name for each stream, for
		// what a codec or a camera keeps for itself, and for anything else.
		$chunk = [ContainerFixtures::class, 'chunk'];
		$list = static fn (string $type, string ...$chunks): string => $chunk('LIST', $type . implode('', $chunks));
		$header = $list(
			'hdrl',
			$chunk('avih', pack('VVVVVVVVVVVVVV', 40000, 0, 0, 0x10, 12, 0, 1, 0, 320, 240, 0, 0, 0, 0)),
			$list('strl', $chunk('strh', str_repeat("\0", 56)), $chunk('strf', str_repeat("\0", 40)), $chunk('strn', "SECRET-streamname\0"), $chunk('strd', 'KEEP-codecdata.'), $chunk('zzzz', 'SECRET-headerchunk'), $chunk('JUNK', 'SECRET-headerjunk'), $chunk('JUNK', "\0\0\0\0")),
			$list('strl', $chunk('strh', str_repeat("\0", 56)), $chunk('strf', str_repeat("\0", 40)), $chunk('strd', "AVIF\0\0\0\0SECRET-camerastream")),
			$list('INFO', $chunk('IART', "SECRET-headerartist\0")),
		);
		$body = 'AVI ' . $header
			. $list('INFO', $chunk('IARL', "SECRET-archive\0"), $chunk('IDIM', "8.5 in h, 11 in w\0"), $chunk('IDPI', "SECRET-resolution\0"), $chunk('ZZZZ', "SECRET-unknowntag\0"))
			. $list('exif', $chunk('ever', '0230SECRET-versiontail'), $chunk('ecor', "SECRET-maker\0"), $chunk('emnt', 'SECRET-makernote'), $chunk('eucm', 'SECRET-usercomment!'), $chunk('ezzz', 'SECRET-unknownfield!'))
			. $list('Tdat', $chunk('tc_O', "SECRET-timecode\0"))
			. $list('movi', $chunk('00dc', str_repeat("\x11", 64)))
			. $chunk('idx1', '00dc' . str_repeat("\x22", 12));
		$avi = 'RIFF' . pack('V', strlen($body)) . $body;

		$unknown = PrivacyCategory::UnknownBlock;
		$round = $this->assertUnread($avi, [
			'lists of unknown purpose' => $unknown,
			'lists in the header not read' => PrivacyCategory::UnreadCarrier,
			'header chunks of unknown purpose' => $unknown,
			'padding that holds data' => $unknown,
			'INFO tags of unknown purpose' => $unknown,
			'INFO tags holding other than they are defined to' => $unknown,
			'exif tags of unknown purpose' => $unknown,
			'exif tags holding other than they are defined to' => $unknown,
		], ['KEEP-codecdata']);
		self::assertSame(strpos($avi, 'movi'), strpos($round->toBinary(), 'movi'), 'the media has not moved');
		// A kept tag holding what it is defined to stays; one holding more is cut to it.
		self::assertSame('0230', $round->getRIFF()->getList('exif')->getChunk('ever')->getData());
		self::assertSame(['IDIM' => '8.5 in h, 11 in w'], $round->getInfo());

		// Each category takes its own, in whichever list it lies.
		$gone = [
			PrivacyCategory::Location => ['SECRET-archive'],
			PrivacyCategory::CameraModel => ['SECRET-maker'],
			PrivacyCategory::MakerNote => ['SECRET-makernote', 'SECRET-camerastream'],
			PrivacyCategory::Description => ['SECRET-usercomment', 'SECRET-streamname'],
		];
		foreach ($gone as $flag => $markers) {
			$file = AVIImage::fromString($avi);
			self::assertSame(count($markers), $file->clearPrivateData($flag), "flag $flag");
			$out = $file->toBinary();
			$all = ['SECRET-streamname', 'SECRET-camerastream', 'SECRET-headerchunk', 'SECRET-headerjunk', 'SECRET-headerartist', 'SECRET-archive', 'SECRET-unknowntag', 'SECRET-resolution', 'SECRET-versiontail',
				'SECRET-maker' . "\0", 'SECRET-makernote', 'SECRET-usercomment', 'SECRET-unknownfield', 'SECRET-timecode'];
			foreach ($all as $marker) {
				self::assertSame(!in_array(rtrim($marker, "\0"), $markers, true), str_contains($out, $marker), "flag $flag: " . rtrim($marker, "\0"));
			}
			self::assertSame(strpos($avi, 'movi'), strpos($out, 'movi'), "flag $flag");
		}
	}

	public function testAWaveFileHoldsNothingAScrubDoesNotKnow()
	{
		// An Exif audio file: its two lists of tags are cleaned by category as an AVI's are,
		// and so are its broadcast extension, cart chunk, iXML and aXML documents, ID3 tag,
		// the picture that tag holds, and labels of cue points.  What it holds that does not read, of no known purpose,
		// past what a chunk of the sound is defined to hold or after the container is
		// reported and removed on request.
		$chunk = [ContainerFixtures::class, 'chunk'];
		$list = static fn (string $type, string ...$chunks): string => $chunk('LIST', $type . implode('', $chunks));
		$jpeg = $this->jpeg($this->segment(0xE1, $this->exif('SECRET-picartist', true)) . $this->segment(0xE9, 'SECRET-picsegment'));
		$picture = "\x00image/jpeg\x00\x03SECRET-cover\x00" . $jpeg;
		$picture = 'APIC' . pack('N', strlen($picture)) . "\0\0" . $picture;
		$body = 'WAVE'
			. $chunk('fmt ', pack('vvVVvvv', 1, 1, 8000, 16000, 2, 16, 0) . 'SECRET-fmttail')
			. $chunk('data', str_repeat("\x11", 32))
			. $list('INFO', $chunk('IART', "SECRET-artist\0"), $chunk('IPLT', "SECRET-colors\0"), $chunk('ZZZZ', "SECRET-unknowntag\0"))
			. $list('exif', $chunk('ever', '0220'), $chunk('emdl', "SECRET-model\0"), $chunk('ezzz', 'SECRET-field'))
			. $chunk('_PMX', 'SECRET-notapacket')
			. $list('INFO', $chunk('ICMT', "SECRET-secondinfo\0"))
			. $chunk('bext', 'SECRET-broadcast')
			. $chunk('bext', str_repeat("\0", 422) . str_pad('SECRET-bextreserved', 180, "\0"))
			. $chunk('cart', str_repeat("\0", 748) . str_pad('SECRET-cartreserved', 276, "\0") . str_repeat("\0", 1024))
			. $chunk('iXML', '<BWFXML><ZZZ>SECRET-ixmlunknown</ZZZ><SPEED><MASTER_SPEED>SECRET-ixmlheld</MASTER_SPEED></SPEED></BWFXML>')
			. $chunk('axml', '<ebuCoreMain><coreMetadata><format><fileName>SECRET-axmlunknown</fileName></format></coreMetadata></ebuCoreMain>')
			. $chunk('id3 ', 'ID3' . "\4\0\0\0\0\0\x4F" . 'PRIV' . pack('N', 17) . "\0\0SECRET-id3private" . 'APIC' . pack('N', 17) . "\0\0SECRET-id3picture" . 'TLEN' . pack('N', 15) . "\0\0\0SECRET-id3held")
			. $chunk('ID3 ', 'ID3' . "\3\0\0" . pack('C4', strlen($picture) >> 21 & 0x7F, strlen($picture) >> 14 & 0x7F, strlen($picture) >> 7 & 0x7F, strlen($picture) & 0x7F) . $picture)
			. $list('adtl', $chunk('labl', "SECRET-label\0"), $chunk('file', pack('V', 1) . 'WAVESECRET-adtlfile'), $chunk('zzzz', 'SECRET-adtlunknown'))
			. $list('zzzz', $chunk('note', 'SECRET-list'))
			. $chunk('zzzz', 'SECRET-chunk')
			. $chunk('JUNK', 'SECRET-junk')
			. $chunk('JUNK', "\0\0\0\0");
		$wave = 'RIFF' . pack('V', strlen($body)) . $body . 'SECRET-after';

		$unknown = PrivacyCategory::UnknownBlock;
		$round = $this->assertUnread($wave, [
			'data after the end of the sound' => PrivacyCategory::TrailingData,
			'bytes after the end of a chunk' => $unknown,
			'metadata chunks not read' => PrivacyCategory::UnreadCarrier,
			'metadata chunks that do not read' => PrivacyCategory::UnreadCarrier,
			'lists of unknown purpose' => $unknown,
			'chunks of unknown purpose' => $unknown,
			'padding that holds data' => $unknown,
			'INFO tags of unknown purpose' => $unknown,
			'INFO tags holding other than they are defined to' => $unknown,
			'exif tags of unknown purpose' => $unknown,
			'bext fields of unknown purpose' => $unknown,
			'cart fields of unknown purpose' => $unknown,
			'iXML fields of unknown purpose' => $unknown,
			'iXML fields holding other than they are defined to' => $unknown,
			'axml fields of unknown purpose' => $unknown,
			'ID3 fields of unknown purpose' => $unknown,
			'ID3 pictures and files not read' => PrivacyCategory::UnreadCarrier,
			'ID3 fields holding other than they are defined to' => $unknown,
			'attached picture: application segments of unknown purpose' => $unknown,
			'adtl files not read' => PrivacyCategory::UnreadCarrier,
			'adtl chunks of unknown purpose' => $unknown,
			'XMP packet not read' => PrivacyCategory::UnreadCarrier,
		], [], EXIFAudio::fromString(...));
		self::assertInstanceOf(EXIFAudio::class, $round);
		self::assertSame(str_repeat("\x11", 32), $round->getRiff()->getChunk('data')->getData(), 'the sound is kept');
		self::assertSame(pack('vvVVvvv', 1, 1, 8000, 16000, 2, 16, 0), $round->getRiff()->getChunk('fmt ')->getData(), 'the format is cut to the length it states');
		self::assertSame('0220', $round->getVersion());

		// Each category takes its own tags, and a packet that reads is cleaned by category too.
		$packet = (new XMP());
		$packet->setProperty(XMP::NS_DC, 'creator', 'SECRET-xmpcreator');
		$tagged = 'WAVE' . $chunk('fmt ', pack('vvVVvv', 1, 1, 8000, 16000, 2, 16)) . $chunk('data', str_repeat("\x11", 32))
			. $list('INFO', $chunk('IART', "SECRET-artist\0"), $chunk('ICRD', "SECRET-date\0"))
			. $list('exif', $chunk('ever', '0220'), $chunk('emdl', "SECRET-model\0"))
			. $chunk('_PMX', $packet->toPacketText());
		$tagged = 'RIFF' . pack('V', strlen($tagged)) . $tagged;
		$gone = [
			PrivacyCategory::Author => ['SECRET-artist', 'SECRET-xmpcreator'],
			PrivacyCategory::Timestamp => ['SECRET-date'],
			PrivacyCategory::CameraModel => ['SECRET-model'],
		];
		foreach ($gone as $flag => $markers) {
			$file = EXIFAudio::fromString($tagged);
			self::assertSame([], $file->getUnreadData());
			self::assertSame(count($markers), $file->clearPrivateData($flag), "flag $flag");
			$out = $file->toBinary();
			foreach (['SECRET-artist', 'SECRET-xmpcreator', 'SECRET-date', 'SECRET-model'] as $marker) {
				self::assertSame(!in_array($marker, $markers, true), str_contains($out, $marker), "flag $flag: $marker");
			}
			self::assertSame(0, EXIFAudio::fromString($out)->clearPrivateData($flag), "flag $flag: a second scrub finds nothing");
		}
	}

	public function testStreamDataIsTheCodecsUnlessTheCallerSaysOtherwise()
	{
		// What a stream holds for its codec is not read, and some codecs cannot play the
		// stream without it: a scrub leaves it, says how much there is, and removes it
		// for a caller who asks.
		$chunk = [ContainerFixtures::class, 'chunk'];
		$list = static fn (string $type, string ...$chunks): string => $chunk('LIST', $type . implode('', $chunks));
		$body = 'AVI '
			. $list('hdrl', $list('strl', $chunk('strh', str_repeat("\0", 56)), $chunk('strf', str_repeat("\0", 40)), $chunk('strd', 'KEEP-codecdata')))
			. $list('movi', $chunk('00dc', str_repeat("\x11", 64)))
			. $chunk('idx1', '00dc' . str_repeat("\x22", 12));
		$avi = 'RIFF' . pack('V', strlen($body)) . $body;

		$file = AVIImage::fromString($avi);
		self::assertFalse($file->getRemoveStreamData());
		self::assertSame(strlen('KEEP-codecdata'), $file->getStreamDataLength());
		self::assertSame([], $file->getUnreadData());
		self::assertSame(0, $file->clearPrivateData());
		self::assertSame($avi, $file->toBinary());

		$file->setRemoveStreamData(true);
		self::assertTrue($file->getRemoveStreamData());
		self::assertSame(
			[AVIImage::CodecStreamData => '1 chunk, 14 bytes: what a stream keeps for its codec'],
			$file->getUnreadData()
		);
		self::assertSame([], $file->getUnreadData(PrivacyCategory::All & ~PrivacyCategory::UnknownBlock));
		self::assertSame(0, $file->clearPrivateData(PrivacyCategory::All & ~PrivacyCategory::UnknownBlock));
		self::assertSame(1, $file->clearPrivateData(PrivacyCategory::UnknownBlock));
		$out = $file->toBinary();
		self::assertStringNotContainsString('KEEP-codecdata', $out);
		self::assertSame(strlen($avi), strlen($out));
		self::assertSame(strpos($avi, 'movi'), strpos($out, 'movi'), 'the media has not moved');
		self::assertSame(0, $file->getStreamDataLength());
		self::assertSame(0, AVIImage::fromString($out)->getStreamDataLength());
	}

	public function testAnAviWithNoHeaderListHasNoHeaderChunksToSort()
	{
		// The header list is where a movie says what it holds; one without it is still a
		// RIFF file of that form, and a scrub of it finds nothing to sort and nothing to remove.
		$chunk = [ContainerFixtures::class, 'chunk'];
		$body = 'AVI ' . $chunk('LIST', 'movi' . $chunk('00dc', str_repeat("\x11", 64))) . $chunk('idx1', '00dc' . str_repeat("\x22", 12));
		$avi = 'RIFF' . pack('V', strlen($body)) . $body;
		$file = AVIImage::fromString($avi);
		self::assertSame([], $file->getUnreadData());
		self::assertSame(0, $file->clearPrivateData());
		self::assertSame($avi, $file->toBinary());
	}

	public function testBytesOfAnExifBlockNoFieldOwnsAreNotRead()
	{
		// A block that was only read is written as it was read, and so with whatever lies
		// in it that no field accounts for.
		$block = 'II*' . "\0" . pack('V', 8) . pack('v', 1) . pack('vvVV', 256, 3, 1, 4) . pack('V', 0) . 'SECRET-strayexif';
		$jpeg = $this->jpeg($this->segment(0xE1, EXIF::ExifSignature . $block));
		$file = JPEGImage::fromString($jpeg);
		self::assertSame(0, $file->clearPrivateData(PrivacyCategory::Location));
		self::assertSame($jpeg, $file->toBinary());

		$round = $this->assertUnread($jpeg, ['EXIF bytes no field owns' => PrivacyCategory::UnknownBlock]);
		self::assertSame([256], array_keys($round->getEXIF()->getIfd0()->getTags()));
	}

	public function testMediaDataOfAStillNoItemNamesIsNotRead()
	{
		// What an editor left behind when it gave an item new bytes elsewhere is in the
		// file and in no item: no reader shows it, and it is no part of the picture.
		$heif = ContainerFixtures::heif() . ContainerFixtures::box('mdat', 'SECRET-leftbehind');
		$round = $this->assertUnread($heif, ['media data no item names' => PrivacyCategory::UnknownBlock]);
		self::assertSame(strlen($heif), strlen($round->toBinary()), 'nothing in the file has moved');
	}

	public function testSegmentsBetweenTheScansOfAJpegAreNotRead()
	{
		// A picture stored in several scans has tables between them, and room for any
		// other segment: an Exif block, a packet or a comment placed after the first scan
		// is one no accessor reaches, though other readers show it.
		$frame = "\xFF\xC2\x00\x0B\x08\x00\x10\x00\x18\x01\x01\x11\x00";
		$start = "\xFF\xDA\x00\x08\x01\x01\x00\x00\x3F\x00";
		$table = "\xFF\xC4\x00\x14\x10\x01" . str_repeat("\0", 16);   // the one table the second scan is decoded with
		$between = $this->segment(0xFE, 'SECRET-midcomment') . $this->segment(0xE1, $this->creditedExif('SECRET-midartist', EXIF::ExifSignature));
		// A restart marker in the coded data and a fill byte before a marker are the
		// picture's, and stay.  A restart marker between two segments is no part of either:
		// it goes with what is of no known purpose.
		$jpeg = "\xFF\xD8" . $frame . $start . "scan\xFF\x00one\xFF\xD0" . $between . $table . "\xFF\xD1\xFF\xFF" . $start . 'scantwo' . "\xFF\xD9";
		$round = $this->assertUnread($jpeg, ['segments between the scans' => PrivacyCategory::UnreadCarrier, 'bytes between the segments' => PrivacyCategory::UnknownBlock]);
		self::assertSame("\xFF\xD8" . $frame . $start . "scan\xFF\x00one\xFF\xD0" . $table . "\xFF\xFF" . $start . 'scantwo' . "\xFF\xD9", $round->toBinary());
		self::assertStringStartsWith('2 segments, ', JPEGImage::fromString($jpeg)->getUnreadData()['segments between the scans']);

		// The images a Multi-Picture index lists lie that much nearer once they are gone,
		// and the index says so.
		$second = $this->jpeg($this->segment(0xFE, 'KEEP-second'));
		$pair = $this->multiPicture('', [$second]);
		$comment = $this->segment(0xFE, 'SECRET-midcomment');
		$end = (int) strpos($pair, "\xFF\xD9");
		$filled = substr($pair, 0, $end) . $comment . substr($pair, $end);
		$header = (int) strpos($filled, "MPF\0") + 4;
		foreach ([$header + 50 + 4, $header + 50 + 16 + 8] as $at) {   // the length of the first image, and where the second lies
			$filled = substr_replace($filled, pack('V', unpack('V', substr($filled, $at, 4))[1] + strlen($comment)), $at, 4);
		}
		self::assertSame([$second], array_values($this->multiPictureImages($filled)));
		$file = JPEGImage::fromString($filled);
		self::assertSame(1, $file->clearPrivateData(PrivacyCategory::UnreadCarrier));
		self::assertSame($pair, $file->toBinary());
	}

	public function testAPngSaysWhenItWasLastChanged()
	{
		TestExtensions::requireZlib();
		$time = $this->pngChunk('tIME', pack('n', 2026) . "\x01\x02\x03\x04\x05");
		$png = $this->png($time);
		$file = PNGImage::fromString($png);
		self::assertSame(0, $file->clearPrivateData(PrivacyCategory::All & ~PrivacyCategory::Timestamp));
		self::assertStringContainsString($time, $file->toBinary());
		self::assertSame(1, $file->clearPrivateData(PrivacyCategory::Timestamp));
		self::assertStringNotContainsString('tIME', $file->toBinary());
		self::assertSame(0, PNGImage::fromString($file->toBinary())->clearPrivateData());
	}

	public function testPaddingThatHoldsDataIsNoPadding()
	{
		// Free space is where a box or a chunk was vacated, and nothing reads it: what it
		// held may still be there, or anything may have been put there.
		$box = [ContainerFixtures::class, 'box'];
		$movie = ContainerFixtures::movie($box('free', 'SECRET-inudta'), $box('skip', str_repeat("\0", 8)))
			. $box('free', 'SECRET-attop') . $box('free', str_repeat("\0", 4));
		$round = $this->assertUnread($movie, ['free space that holds data' => PrivacyCategory::UnknownBlock]);
		self::assertSame(strlen($movie), strlen($round->toBinary()), 'zeroed where it lies: nothing in the file has moved');
		self::assertStringStartsWith('2 boxes, ', BMFFFile::fromString($movie)->getUnreadData()['free space that holds data']);

		$chunk = [ContainerFixtures::class, 'chunk'];
		$avi = ContainerFixtures::avi($chunk('JUNK', 'SECRET-junk1'), $chunk('JUNK', str_repeat("\0", 6)));
		$avi = substr_replace($avi . $chunk('JUNK', 'SECRET-junk2'), pack('V', strlen($avi) + 20 - 8), 4, 4);
		$this->assertUnread($avi, ['padding that holds data' => PrivacyCategory::UnknownBlock]);
		self::assertStringStartsWith('2 chunks, ', AVIImage::fromString($avi)->getUnreadData()['padding that holds data']);
	}

	public function testHeifItemsThatAreNotRead()
	{
		// A second Exif item, and an XMP item beside the uuid box that is read in its place.
		$heif = BMFFFile::fromString(ContainerFixtures::heif());
		$first = new EXIF();
		$first->setValueByName('Artist', 'first');
		$heif->setEXIF($first);
		$heif->addItem(BMFFItem::ExifType, pack('N', 0) . $this->exif('SECRET-exif2'));
		$heif->setXmpText('<x:xmpmeta xmlns:x="adobe:ns:meta/">SECRET-xmpitem</x:xmpmeta>');
		$bytes = $heif->toBinary()
			. ContainerFixtures::box('uuid', BMFFFile::XmpUuid . $this->packet())
			. ContainerFixtures::box('uuid', str_repeat("\xAB", 16) . 'SECRET-uuid');
		$round = $this->assertUnread($bytes, [
			'metadata items not read' => PrivacyCategory::UnreadCarrier,
			'uuid boxes of unknown purpose' => PrivacyCategory::UnknownBlock,
		]);
		self::assertSame(strlen($bytes), strlen($round->toBinary()), 'nothing in the file moved');
		self::assertSame('picture bytes', $round->getItemData($round->getItem('hvc1')));
		self::assertStringStartsWith('1 item, ', BMFFFile::fromString($bytes)->getUnreadData()['metadata items not read']);

		// The packet that is read is the one that is written.
		$file = BMFFFile::fromString($bytes);
		$file->setXmpText('<x:xmpmeta xmlns:x="adobe:ns:meta/">rewritten</x:xmpmeta>');
		self::assertStringContainsString('rewritten', (string) BMFFFile::fromString($file->toBinary())->getXmpText());
	}

	public function testAnExifItemInTheItemDataBoxIsWrittenWhereItLies()
	{
		$box = [ContainerFixtures::class, 'box'];
		$full = [ContainerFixtures::class, 'fullBox'];
		$build = function (string ...$payloads) use ($box, $full): string {
			$idat = '';
			$entries = $full('infe', pack('nn', 1, 0) . "hvc1\0", 2);
			$locations = pack('nnnnNN', 1, 0, 0, 1, 0, 0);
			foreach ($payloads as $index => $payload) {
				$entries .= $full('infe', pack('nn', $index + 2, 0) . "Exif\0", 2);
				$locations .= pack('nnnnNN', $index + 2, 1, 0, 1, strlen($idat), strlen($payload));
				$idat .= $payload;
			}
			return $box('ftyp', 'heic' . pack('N', 0) . 'mif1heic') . $full('meta', $box('hdlr', str_repeat("\0", 8) . 'pict' . str_repeat("\0", 12))
				. $full('pitm', pack('n', 1))
				. $full('iinf', pack('n', count($payloads) + 1) . $entries)
				. $full('iloc', "\x44\x00" . pack('n', count($payloads) + 1) . $locations, 1)
				. $box('idat', $idat));
		};
		$exif = new EXIF();
		$exif->setValueByName('Artist', 'SECRET-idat');
		$exif->setValueByName('Make', 'KEEP-make');
		$exif->setSignature('');
		$bytes = $build(pack('N', 0) . $exif->toBinary(), pack('N', 0) . $this->exif('SECRET-second'));

		// Both are cleaned by category where they lie: the one that is read, and the second.
		$file = BMFFFile::fromString($bytes);
		self::assertSame('SECRET-idat', $file->getEXIF()->getValueByName('Artist'));
		self::assertSame([], $file->getUnreadData());
		self::assertSame(2, $file->clearPrivateData(PrivacyCategory::Author));
		$round = BMFFFile::fromString($file->toBinary());
		self::assertNull($round->getEXIF()->getValueByName('Artist'));
		self::assertSame('KEEP-make', $round->getEXIF()->getValueByName('Make'));
		self::assertStringNotContainsString('SECRET', $round->toBinary());
		self::assertSame(strlen($bytes), strlen($round->toBinary()));
		$round = $this->assertUnread($bytes, []);
		self::assertSame(strlen($bytes), strlen($round->toBinary()));

		// A first Exif item that does not parse is not read either.
		$this->assertUnread($build('SECRET-notexif'), ['metadata items not read' => PrivacyCategory::UnreadCarrier]);

		// Bytes longer than the ones in the item data box have nowhere to go.
		$file = BMFFFile::fromString($bytes);
		$this->expectException(\RuntimeException::class);
		$file->setItemData($file->getItem(BMFFItem::ExifType), str_repeat('x', 5000));
	}

	/**
	 * Builds an Exif block that names an artist and a maker.
	 * @param string $artist The marker a scrub of authorship removes.
	 * @param string $signature The signature of the segment form, or none.
	 * @return string The block.
	 */
	private function creditedExif(string $artist, string $signature = ''): string
	{
		$exif = new EXIF();
		$exif->setValueByName('Artist', $artist);
		$exif->setValueByName('Make', 'KEEP-make');
		$exif->setSignature($signature);
		return $exif->toBinary();
	}

	/**
	 * Asserts what a container owes the copies of a carrier beside the one it reads: none
	 * is reported as unread, a scrub of another category leaves each as it is, and a scrub
	 * of authorship takes the name out of each and leaves the rest of it in the file.
	 * @param string $bytes The file.
	 * @param string[] $markers The names its further copies hold.
	 * @return ImageFile The file after the scrub, read back.
	 */
	private function assertFurtherCopiesAreCleaned(string $bytes, array $markers): ImageFile
	{
		$file = ImageFile::fromString($bytes);
		self::assertSame([], $file->getUnreadData());
		self::assertSame(0, $file->clearPrivateData(PrivacyCategory::Location));
		$untouched = $file->toBinary();
		$file = ImageFile::fromString($bytes);
		self::assertGreaterThanOrEqual(count($markers), $file->clearPrivateData(PrivacyCategory::Author));
		$out = $file->toBinary();
		foreach ($markers as $marker) {
			self::assertStringContainsString($marker, $untouched);
			self::assertStringNotContainsString($marker, $out);
		}
		// What describes the picture is still there, once for each copy that held it.
		foreach (['KEEP-make', 'tiff:Orientation'] as $kept) {
			self::assertSame(substr_count($untouched, $kept), substr_count($out, $kept), $kept);
		}
		$round = ImageFile::fromString($out);
		self::assertSame([], $round->getUnreadData());
		self::assertSame(0, $round->clearPrivateData(PrivacyCategory::Author));
		return $round;
	}

	/**
	 * Builds a TIFF file of two pages.
	 * @param \Closure $fill Given the second page and the first, adds the fields of each.
	 * @return string The file.
	 */
	private function twoPages(\Closure $fill): string
	{
		$exif = new EXIF();
		$exif->setSignature('');
		$first = $exif->getIfd0();
		$first->setTagValues(256, TIFFDataType::ULong, [1]);
		$page = new TIFFIfd();
		$exif->getTiff()->addIfd($page);
		$page->setTagValues(256, TIFFDataType::ULong, [1]);
		$fill($page, $first);
		return $exif->toBinary();
	}

	public function testTheCarriersOfATiffsOtherPagesAreCleanedByCategory()
	{
		// A TIFF's pages after the first each hold carriers of their own, in the same
		// fields as the first page does, which is the one the accessors read.
		$datasets = "\x1C\x02\x50\x00\x10SECRET-page2iptc" . "\x1C\x02\x83\x00\x01L";
		$longs = (new EXIF())->getTiff()->getIsBigEndian() ? 'N*' : 'V*';   // stored as LONG, in the order of the file
		$bytes = $this->twoPages(function (TIFFIfd $page) use ($datasets, $longs): void {
			$page->setTagValues(EXIF::XmpTag, TIFFDataType::UByte, array_map('ord', str_split($this->creditedPacket('SECRET-page2xmp')->toPacketText())));
			$page->setTagValues(EXIF::IptcTag, TIFFDataType::ULong, array_values(unpack($longs, $datasets . str_repeat("\0", -strlen($datasets) & 3))));
			$page->setTagValues(EXIF::IrbTag, TIFFDataType::Undefined, $this->resource(PhotoshopResource::IptcNaa, "\x1C\x02\x50\x00\x0FSECRET-page2irb" . "\x1C\x02\x83\x00\x01P"));
		});
		$round = $this->assertFurtherCopiesAreCleaned($bytes, ['SECRET-page2xmp', 'SECRET-page2iptc', 'SECRET-page2irb']);
		// Each field is written back in the type it had, with what is not a name still in it.
		$page = $round->getEXIF()->getTiff()->getIfd(1);
		self::assertSame(TIFFDataType::UByte, $page->getTag(EXIF::XmpTag)->getType());
		self::assertSame(TIFFDataType::ULong, $page->getTag(EXIF::IptcTag)->getType());
		self::assertSame(TIFFDataType::Undefined, $page->getTag(EXIF::IrbTag)->getType());
		self::assertSame("\x1C\x02\x83\x00\x01L\0\0", pack($longs, ...$page->getTag(EXIF::IptcTag)->getValues()));
		self::assertStringContainsString("\x1C\x02\x83\x00\x01P", $page->getTag(EXIF::IrbTag)->getValues());

		// A record set left holding nothing is no field at all.
		$only = $this->twoPages(static fn (TIFFIfd $page) => $page->setTagValues(EXIF::IptcTag, TIFFDataType::Undefined, "\x1C\x02\x50\x00\x0CSECRET-alone"));
		$file = TIFFImage::fromString($only);
		self::assertSame(1, $file->clearPrivateData(PrivacyCategory::Author));
		self::assertFalse(TIFFImage::fromString($file->toBinary())->getEXIF()->getTiff()->getIfd(1)->hasTag(EXIF::IptcTag));
	}

	public function testATiffFieldThatDoesNotReadAsItsCarrierIsReported()
	{
		$bytes = $this->twoPages(static function (TIFFIfd $page, TIFFIfd $first): void {
			$first->setTagValues(EXIF::IptcTag, TIFFDataType::Undefined, 'SECRET-iptc1');
			$first->setTagValues(EXIF::IrbTag, TIFFDataType::Undefined, 'SECRET-irb1');
			$first->setTagValues(TIFFImage::ICCTag, TIFFDataType::URational, [[0x52434553, 0x49345445]]);
			$page->setTagValues(EXIF::XmpTag, TIFFDataType::UByte, array_map('ord', str_split('SECRET-xmp2')));
			$page->setTagValues(EXIF::IptcTag, TIFFDataType::Undefined, 'SECRET-iptc2');
			$page->setTagValues(EXIF::IrbTag, TIFFDataType::Undefined, 'SECRET-irb2');
			$page->setTagValues(270, TIFFDataType::Ascii, "KEEP-described\0");
		});
		$carrier = PrivacyCategory::UnreadCarrier;
		$round = $this->assertUnread($bytes, [
			'IPTC field not read' => $carrier,
			'Photoshop field not read' => $carrier,
			'ICC profile field not read' => $carrier,
			'XMP fields of other pages not read' => $carrier,
			'IPTC fields of other pages not read' => $carrier,
			'Photoshop fields of other pages not read' => $carrier,
		]);
		self::assertCount(2, $round->getEXIF()->getTiff()->getIfds());

		// A file that was not read has no fields to report on.
		$blank = new TIFFImage();
		self::assertSame([], $blank->getUnreadData());
		self::assertSame(0, $blank->clearPrivateData());
	}

	public function testTheRecordOfAFilesOwnMakingIsRemovedUnderItsOwnFlag()
	{
		// Content credentials say who made a picture and with what, each statement signed:
		// a scrub of everything removes them, and no other category touches them.
		$files = [
			'a JPEG' => JPEGImage::fromString($this->jpeg('')),
			'a JPEG XL' => JXLImage::fromString(ContainerFixtures::jxl()),
		];
		foreach ($files as $what => $file) {
			$file->setJumbfBoxes([JUMBFBox::json('c2pa', '{"author":"SECRET-maker"}'), JUMBFBox::xml('more', '<a>SECRET-tool</a>')]);
			$bytes = $file->toBinary();
			self::assertStringContainsString('SECRET-maker', $bytes, $what);

			$kept = ImageFile::fromString($bytes);
			self::assertSame(0, $kept->clearPrivateData(PrivacyCategory::All & ~PrivacyCategory::ContentCredentials), $what);
			self::assertSame($bytes, $kept->toBinary(), $what);

			$scrubbed = ImageFile::fromString($bytes);
			self::assertSame(2, $scrubbed->clearPrivateData(PrivacyCategory::ContentCredentials), $what);
			self::assertStringNotContainsString('SECRET', $scrubbed->toBinary(), $what);
			self::assertSame(0, ImageFile::fromString($scrubbed->toBinary())->clearPrivateData(), $what);
		}
	}

	public function testAContainerThatListsNothingOfItsOwnHoldsNothingUnread()
	{
		$bare = new TBareImage();
		self::assertSame([], $bare->getUnreadData());
		self::assertSame(0, $bare->clearPrivateData());
		// Nor did it leave anything in a source: every container with a lazy reader
		// answers for its own, and one with none is composed whole.
		self::assertSame('', $bare->toBinary());
	}

	public function testBytesInAProfilesPlaceThatAreNoProfileAreReported()
	{
		// A profile says how the picture's colors are shown and stays through a scrub.
		// Bytes in its place that are no profile say nothing of the kind.
		$profile = ICCProfileBuilder::sRgb();
		$split = fn (string $icc): string => $this->segment(0xE2, "ICC_PROFILE\0\x01\x01" . $icc);
		$tiff = fn (string $icc): string => $this->twoPages(static fn (TIFFIfd $page, TIFFIfd $first) => $first->setTagValues(TIFFImage::ICCTag, TIFFDataType::Undefined, $icc));
		foreach (['a JPEG' => $this->jpeg($split($profile)), 'a TIFF' => $tiff($profile)] as $what => $bytes) {
			$file = ImageFile::fromString($bytes);
			self::assertSame([], $file->getUnreadData(), $what);
			self::assertSame(0, $file->clearPrivateData(), $what);
			self::assertSame($profile, ImageFile::fromString($file->toBinary())->getICCProfile(), $what);
		}
		$none = str_pad('SECRET-noprofile', 200, '.');
		foreach ([$this->jpeg($split($none)), $tiff($none)] as $bytes) {
			$round = $this->assertUnread($bytes, ['ICC profile not read' => PrivacyCategory::UnreadCarrier]);
			self::assertNull($round->getICCProfile());
		}
	}

	public function testASecondCopyOfACarrierIsCleanedByCategoryInEveryContainer()
	{
		TestExtensions::requireZlib();
		$chunk = [ContainerFixtures::class, 'chunk'];
		$box = [ContainerFixtures::class, 'box'];
		$first = $this->creditedPacket('first')->toPacketText();
		$second = $this->creditedPacket('SECRET-xmp2')->toPacketText();

		$meta = fn (string $artist): string => $this->segment(0xE3, $this->creditedExif($artist, EXIF::MetaSignature));
		$this->assertFurtherCopiesAreCleaned($this->jpeg(
			$this->segment(0xE1, $this->creditedExif('first', EXIF::ExifSignature))
			. $this->segment(0xE1, $this->creditedExif('SECRET-exif2', EXIF::ExifSignature))
			. $this->segment(0xE1, JPEGImage::XMP_IDENTIFIER . $first)
			. $this->segment(0xE1, JPEGImage::XMP_IDENTIFIER . $second)
			. $meta('first') . $meta('SECRET-meta2'),
		), ['SECRET-exif2', 'SECRET-xmp2', 'SECRET-meta2']);

		$xmp = fn (string $packet): string => $this->pngChunk('iTXt', PNGImage::XmpKeyword . "\0\0\0\0\0" . $packet);
		$this->assertFurtherCopiesAreCleaned($this->png(
			$this->pngChunk('eXIf', $this->creditedExif('first')) . $this->pngChunk('eXIf', $this->creditedExif('SECRET-exif2'))
			. $xmp($this->packet()) . $xmp($second),
		), ['SECRET-exif2', 'SECRET-xmp2']);
		// Writing a PNG's packet leaves the file with that one: a first packet a scrub
		// changes takes the place of every XMP chunk, the second with it.
		$png = PNGImage::fromString($this->png($xmp($first) . $xmp($second)));
		self::assertSame(2, $png->clearPrivateData(PrivacyCategory::Author));
		self::assertSame(1, substr_count($png->toBinary(), PNGImage::XmpKeyword));
		self::assertStringNotContainsString('SECRET', $png->toBinary());

		$this->assertFurtherCopiesAreCleaned('RIFF' . pack('V', 4 + strlen($chunks = $chunk('VP8X', "\x0C" . str_repeat("\0", 9))
			. $chunk('EXIF', $this->creditedExif('first')) . $chunk('EXIF', $this->creditedExif('SECRET-exif2'))
			. $chunk('XMP ', $first) . $chunk('XMP ', $second))) . 'WEBP' . $chunks, ['SECRET-exif2', 'SECRET-xmp2']);

		$magic = "\x01" . implode('', array_map('chr', range(255, 0))) . "\0";
		$this->assertFurtherCopiesAreCleaned('GIF89a' . pack('vvCCC', 1, 1, 0x80, 1, 0) . "\0\0\0\xFF\xFF\xFF"
			. "!\xFF\x0BXMP DataXMP" . $first . $magic . "!\xFF\x0BXMP DataXMP" . $second . $magic
			. ',' . pack('vvvvC', 0, 0, 1, 1, 0) . "\x02\x02\x44\x01\x00" . ';', ['SECRET-xmp2']);

		$plain = new EXIF();
		$plain->setValueByName('Make', 'KEEP-make');
		$plain->setSignature('');
		$this->assertFurtherCopiesAreCleaned(ContainerFixtures::jxl(
			$box('Exif', pack('N', 0) . $plain->toBinary()),
			$box('Exif', pack('N', 6) . "Exif\0\0" . $this->creditedExif('SECRET-exif2')),
			$box('xml ', $this->packet()),
			$box('xml ', $second),
		), ['SECRET-exif2', 'SECRET-xmp2']);
		// Like a PNG's packet, a JPEG XL carrier that is written is the only one of its kind left.
		$jxl = JXLImage::fromString(ContainerFixtures::jxl($box('xml ', $first), $box('xml ', $second)));
		self::assertSame(2, $jxl->clearPrivateData(PrivacyCategory::Author));
		self::assertSame(1, substr_count($jxl->toBinary(), 'xml '));
		self::assertStringNotContainsString('SECRET', $jxl->toBinary());

		$round = $this->assertFurtherCopiesAreCleaned(
			ContainerFixtures::avi($chunk('_PMX', $first), $chunk('_PMX', $second), $chunk('_PMX', $this->creditedPacket('SECRET-xmp3')->toPacketText())),
			['SECRET-xmp2', 'SECRET-xmp3'],
		);
		self::assertInstanceOf(AVIImage::class, $round);

		$heif = BMFFFile::fromString(ContainerFixtures::heif());
		$heif->setEXIF(EXIF::fromTiffString($this->creditedExif('first')));
		$heif->addItem(BMFFItem::ExifType, pack('N', 0) . $this->creditedExif('SECRET-exif2'));
		$heif->setXmpText($second);
		$bytes = $heif->toBinary() . $box('uuid', BMFFFile::XmpUuid . $first);
		$round = $this->assertFurtherCopiesAreCleaned($bytes, ['SECRET-exif2', 'SECRET-xmp2']);
		self::assertSame(strlen($bytes), strlen($round->toBinary()), 'nothing in the file moved');
	}

	public function testTheProfileUnderTheIptcKeywordIsReadInEitherShape()
	{
		TestExtensions::requireZlib();
		$profile = fn (string $name, string $bytes): string => $this->pngChunk('tEXt', "Raw profile type $name\0\n$name\n" . sprintf('%8d', strlen($bytes)) . "\n" . bin2hex($bytes) . "\n");
		$probe = new class () extends PNGImage {
			public function profile(string $name): ?string
			{
				return $this->getRawProfile('Raw profile type ' . $name);
			}
		};
		// A record set as it is, and inside the resource block that held it in a JPEG,
		// which is how ImageMagick writes the one it takes from there.
		$records = static fn (string $byline): string => "\x1C\x02\x50" . pack('n', strlen($byline)) . $byline . "\x1C\x02\x83\x00\x01L";
		$block = static function (string $byline) use ($records): string {
			$irb = new PhotoshopIRB();
			$bytes = $records($byline);
			$set = IPTC::parse($bytes);
			$irb->setIPTC($set);
			return $irb->toBinary();
		};
		$clean = static fn (string $bytes): PNGImage => $probe::fromString($bytes);

		// Alone, in either shape, it is the file's record set; a block is the file's block.
		foreach (['a block' => $block('SECRET-alone'), 'a record set' => $records('SECRET-alone')] as $shape => $bytes) {
			$png = $this->png($profile('iptc', $bytes));
			$file = PNGImage::fromString($png);
			self::assertSame(['2#080', '2#131'], $file->getIPTC()->getKeys(), $shape);
			self::assertSame($shape === 'a block', $file->getPhotoshopIRB() !== null, $shape);
			self::assertSame([], $file->getUnreadData(), $shape);
			self::assertSame(0, $file->clearPrivateData(PrivacyCategory::Location), $shape);
			self::assertSame($png, $file->toBinary(), $shape);
			self::assertGreaterThan(0, $file->clearPrivateData(PrivacyCategory::Author), $shape);
			$round = $clean($file->toBinary());
			self::assertSame(['2#131'], $round->getIPTC()->getKeys(), $shape);
			self::assertNull($round->profile('8bim'), $shape . ' is written back where it lay, in the shape it had');
			self::assertStringNotContainsString('SECRET', (string) $round->profile('iptc'), $shape);
			self::assertSame($shape === 'a block', $round->getPhotoshopIRB() !== null, $shape);
			self::assertSame(0, $round->clearPrivateData(), $shape);
			// Removing the record set leaves neither profile behind.
			$file = PNGImage::fromString($png);
			$file->setIPTC(null);
			self::assertNull($file->getIPTC(), $shape);
			self::assertStringNotContainsString('Raw profile', $file->toBinary(), $shape);
		}

		// Beside a block that holds a record set it is one more copy, cleaned where it
		// lies and in the shape it had.
		foreach (['a block' => $block('SECRET-beside'), 'a record set' => $records('SECRET-beside')] as $shape => $bytes) {
			$png = $this->png($profile('8bim', $block('SECRET-first')) . $profile('iptc', $bytes));
			$file = PNGImage::fromString($png);
			self::assertSame([], $file->getUnreadData(), $shape);
			self::assertGreaterThan(1, $file->clearPrivateData(PrivacyCategory::Author), $shape);
			$round = $clean($file->toBinary());
			self::assertStringNotContainsString('SECRET', $round->profile('8bim') . $round->profile('iptc'), $shape);
			self::assertStringContainsString("\x1C\x02\x83\x00\x01L", (string) $round->profile('8bim'), $shape);
			self::assertStringContainsString("\x1C\x02\x83\x00\x01L", (string) $round->profile('iptc'), $shape);
			self::assertSame($shape === 'a block', str_starts_with((string) $round->profile('iptc'), '8BIM'), $shape);
			self::assertSame([], $round->getUnreadData(), $shape);
			self::assertSame(0, $round->clearPrivateData(), $shape);
		}

		// One that reads as neither, and a block that does not read, are carriers not read.
		foreach ([$profile('iptc', 'SECRET-neither'), $profile('8bim', 'SECRET-noblock'), $profile('8bim', 'SECRET-noblock') . $profile('iptc', $block('SECRET-beside'))] as $chunks) {
			$file = PNGImage::fromString($this->png($chunks));
			self::assertSame(['metadata chunks not read'], array_keys($file->getUnreadData()));
			self::assertNull($file->getPhotoshopIRB());
			$file->clearPrivateData(PrivacyCategory::UnreadCarrier);
			$round = $clean($file->toBinary());
			self::assertStringNotContainsString('SECRET-n', $round->profile('8bim') . $round->profile('iptc'));
			self::assertSame([], $round->getUnreadData());
		}
	}

	public function testACarrierInAnotherToolsFormIsReadAndCleaned()
	{
		TestExtensions::requireZlib();
		$chunk = [ContainerFixtures::class, 'chunk'];
		$profile = fn (string $name, string $bytes): string => $this->pngChunk('tEXt', "Raw profile type $name\0\n$name\n" . sprintf('%8d', strlen($bytes)) . "\n" . bin2hex($bytes) . "\n");
		$probe = new class () extends PNGImage {
			public function profile(string $keyword): ?string
			{
				return $this->getRawProfile($keyword);
			}
		};

		// ImageMagick's raw profiles are the carrier where a PNG has no chunk of the
		// standard's own: read through the accessors, and written back as that chunk.
		$png = $this->png($profile('exif', $this->creditedExif('SECRET-rawexif', EXIF::ExifSignature)) . $profile('xmp', $this->creditedPacket('SECRET-rawxmp')->toPacketText()));
		$file = PNGImage::fromString($png);
		self::assertSame([], $file->getUnreadData());
		self::assertSame('SECRET-rawexif', $file->getEXIF()->getValueByName('Artist'));
		self::assertSame(['SECRET-rawxmp'], $file->getXMP()->getProperty(XMP::NS_DC, 'creator'));
		self::assertSame(0, $file->clearPrivateData(PrivacyCategory::Location));
		self::assertSame($png, $file->toBinary());
		self::assertSame(2, $file->clearPrivateData(PrivacyCategory::Author));
		$round = $probe::fromString($file->toBinary());
		self::assertSame('KEEP-make', $round->getEXIF()->getValueByName('Make'));
		self::assertNull($round->getEXIF()->getValueByName('Artist'));
		self::assertNull($round->getXMP()->getProperty(XMP::NS_DC, 'creator'));
		self::assertNotNull($round->getChunk('eXIf'));
		self::assertNull($round->profile('Raw profile type exif'));
		self::assertNull($round->profile('Raw profile type xmp'));
		self::assertSame([], $round->getUnreadData());
		$this->assertUnread($png, []);

		// An APP1 profile is a JPEG segment's payload: here an XMP packet behind its identifier.
		$file = PNGImage::fromString($this->png($profile('APP1', JPEGImage::XMP_IDENTIFIER . $this->creditedPacket('SECRET-app1')->toPacketText())));
		self::assertSame(['SECRET-app1'], $file->getXMP()->getProperty(XMP::NS_DC, 'creator'));
		self::assertSame([], $file->getUnreadData());
		$file->setXmpText(null);
		self::assertNull($file->getXmpText());
		self::assertStringNotContainsString('Raw profile', $file->toBinary());

		// Beside the standard's own chunk a raw profile is a second copy, cleaned where it
		// lies and in the form it had.
		$plain = new EXIF();
		$plain->setValueByName('Make', 'KEEP-make');
		$plain->setSignature('');
		$png = $this->png($profile('APP1', JPEGImage::XMP_IDENTIFIER . $this->creditedPacket('SECRET-app1')->toPacketText())
			. $this->pngChunk('eXIf', $plain->toBinary())
			. $this->pngChunk('iTXt', PNGImage::XmpKeyword . "\0\0\0\0\0" . $this->packet())
			. $profile('exif', $this->creditedExif('SECRET-rawexif', EXIF::ExifSignature)));
		$file = PNGImage::fromString($png);
		self::assertSame([], $file->getUnreadData());
		self::assertNull($file->getEXIF()->getValueByName('Artist'));
		self::assertSame(2, $file->clearPrivateData(PrivacyCategory::Author));
		$round = $probe::fromString($file->toBinary());
		self::assertStringNotContainsString('SECRET', (string) $round->profile('Raw profile type exif'));
		self::assertStringContainsString('KEEP-make', (string) $round->profile('Raw profile type exif'));
		self::assertStringStartsWith(EXIF::ExifSignature, (string) $round->profile('Raw profile type exif'));
		self::assertStringStartsWith(JPEGImage::XMP_IDENTIFIER, (string) $round->profile('Raw profile type APP1'));
		self::assertStringNotContainsString('SECRET', (string) $round->profile('Raw profile type APP1'));
		self::assertSame(0, $round->clearPrivateData(PrivacyCategory::Author));
		$this->assertUnread($png, []);

		// A profile that is no carrier, and a second chunk under a keyword, are not read.
		$png = $this->png($profile('exif', 'SECRET-notexif') . $profile('xmp', $this->packet()) . $profile('xmp', 'SECRET-xmp2'));
		self::assertNull(PNGImage::fromString($png)->getEXIF());
		$this->assertUnread($png, ['metadata chunks not read' => PrivacyCategory::UnreadCarrier]);
		self::assertStringStartsWith('2 chunks, ', PNGImage::fromString($png)->getUnreadData()['metadata chunks not read']);

		// The signature of a JPEG segment before the TIFF structure, which some writers
		// give a PNG's or a WebP's Exif chunk, is read past and not written back.
		$prefixed = $this->creditedExif('SECRET-prefixed', EXIF::ExifSignature);
		$webp = 'RIFF' . pack('V', 4 + strlen($chunks = $chunk('VP8X', "\x08" . str_repeat("\0", 9)) . $chunk('EXIF', $prefixed))) . 'WEBP' . $chunks;
		foreach ([$this->png($this->pngChunk('eXIf', $prefixed)), $webp] as $bytes) {
			$file = ImageFile::fromString($bytes);
			self::assertSame('SECRET-prefixed', $file->getEXIF()->getValueByName('Artist'));
			self::assertSame([], $file->getUnreadData());
			self::assertSame(1, $file->clearPrivateData(PrivacyCategory::Author));
			$out = $file->toBinary();
			self::assertStringNotContainsString('SECRET', $out);
			self::assertStringNotContainsString(EXIF::ExifSignature, $out);
			self::assertSame('KEEP-make', ImageFile::fromString($out)->getEXIF()->getValueByName('Make'));
		}

		// ImageMagick's extensions for an IPTC record set and a Photoshop block in a GIF,
		// which has no place of its own for either: cleaned where they lie.
		$application = static fn (string $identity, string $data): string => "!\xFF\x0B" . $identity . chr(strlen($data)) . $data . "\0";
		$gif = 'GIF89a' . pack('vvCCC', 1, 1, 0x80, 1, 0) . "\0\0\0\xFF\xFF\xFF"
			. $application('MGKIPTC0000', "\x1C\x02\x50\x00\x0BSECRET-iptc" . "\x1C\x02\x83\x00\x01L")
			. $application('MGK8BIM0000', $this->resource(PhotoshopResource::Url, 'SECRET-irburl') . $this->resource(PhotoshopResource::ResolutionInfo, str_repeat("\0", 16)))
			. ',' . pack('vvvvC', 0, 0, 1, 1, 0) . "\x02\x02\x44\x01\x00" . ';';
		$file = GIFImage::fromString($gif);
		self::assertSame([], $file->getUnreadData());
		self::assertSame(0, $file->clearPrivateData(PrivacyCategory::Location));
		self::assertSame($gif, $file->toBinary());
		self::assertSame(2, $file->clearPrivateData(PrivacyCategory::Author));
		$out = $file->toBinary();
		self::assertStringNotContainsString('SECRET', $out);
		self::assertStringContainsString($application('MGKIPTC0000', "\x1C\x02\x83\x00\x01L"), $out);
		self::assertStringContainsString('MGK8BIM0000', $out);
		self::assertSame(0, GIFImage::fromString($out)->clearPrivateData());
		$this->assertUnread($gif, []);

		// What one of them holds unread is reported under its name.
		$gif = str_replace("\x1C\x02\x50\x00\x0BSECRET-iptc", "\x1C\x02\x63\x00\x0BSECRET-iptc", $gif);
		self::assertSame(['other IPTC: datasets with no definition'], array_keys(GIFImage::fromString($gif)->getUnreadData()));
	}

	/**
	 * Builds a Multi-Picture file: a first image whose index lists the images after it.
	 * @param string $segments The segments of the first image, before its index.
	 * @param string[] $others The further images.
	 * @param string $tail Bytes after the last of them.
	 * @param bool $big Whether the index is big-endian.
	 * @param string $gap Bytes between the first image and the second.
	 * @return string The file.
	 */
	private function multiPicture(string $segments, array $others, string $tail = '', bool $big = false, string $gap = ''): string
	{
		$long = $big ? 'N' : 'V';
		$short = $big ? 'n' : 'v';
		$count = count($others) + 1;
		$index = static fn (array $entries): string => "MPF\0" . ($big ? "MM\0*" : "II*\0") . pack($long, 8)
			. pack($short, 3)
			. pack($short . $short . $long, 0xB000, 7, 4) . '0100'
			. pack($short . $short . $long . $long, 0xB001, 4, 1, $count)
			. pack($short . $short . $long . $long, 0xB002, 7, 16 * $count, 50)
			. pack($long, 0)
			. implode('', array_map(static fn (array $entry): string => pack($long . $long . $long, ...$entry) . "\0\0\0\0", $entries));
		$first = strlen($this->jpeg($segments . $this->segment(0xE2, $index(array_fill(0, $count, [0, 0, 0])))));
		$header = strlen("\xFF\xD8" . $segments) + 8;   // past the marker, the length and the identifier
		$entries = [[0x030000, $first, 0]];
		$at = $first + strlen($gap);
		foreach ($others as $other) {
			$entries[] = [0, strlen($other), $at - $header];
			$at += strlen($other);
		}
		return $this->jpeg($segments . $this->segment(0xE2, $index($entries))) . $gap . implode('', $others) . $tail;
	}

	/**
	 * Reads the further images of a Multi-Picture file by its index alone, the way any
	 * other reader would, and checks the index against the file.
	 * @param string $bytes The file.
	 * @return string[] The images after the first.
	 */
	private function multiPictureImages(string $bytes): array
	{
		$header = (int) strpos($bytes, "MPF\0") + 4;
		$long = substr($bytes, $header, 2) === 'MM' ? 'N' : 'V';
		$count = unpack($long, substr($bytes, $header + 8 + 2 + 12 + 8, 4))[1];
		$images = [];
		for ($image = 0; $image < $count; $image++) {
			[, $length, $offset] = unpack($long . '2', substr($bytes, $header + 50 + 16 * $image + 4, 8));
			if ($image === 0) {
				self::assertSame("\xFF\xD9", substr($bytes, $length - 2, 2), 'the first entry ends where the first image does');
				continue;
			}
			$images[] = substr($bytes, $header + $offset, $length);
			self::assertStringStartsWith("\xFF\xD8", end($images));
			self::assertStringEndsWith("\xFF\xD9", end($images));
		}
		return $images;
	}

	public function testTheFurtherImagesOfAMultiPictureFileAreCleanedByCategory()
	{
		$second = $this->jpeg($this->segment(0xE1, $this->creditedExif('SECRET-second', EXIF::ExifSignature)) . $this->segment(0xE6, "GoPro\0SECRET-vendor2"));
		$third = $this->jpeg($this->segment(0xE1, JPEGImage::XMP_IDENTIFIER . $this->creditedPacket('SECRET-third')->toPacketText()));
		$first = $this->segment(0xE1, $this->exif('SECRET-first', true));
		foreach ([false, true] as $big) {
			$file = $this->multiPicture($first, [$second, $third], 'SECRET-video', $big, "\0\0\0\0");
			self::assertSame([$second, $third], $this->multiPictureImages($file));
			self::assertSame($file, JPEGImage::fromString($file)->toBinary(), 'a file that is only read is written as it was');

			$jpeg = JPEGImage::fromString($file);
			self::assertSame(['data after the end of the image', 'image 2: application segments of unknown purpose'], array_keys($jpeg->getUnreadData()));
			self::assertSame('16 bytes around the further images: video, or anything appended', $jpeg->getUnreadData()['data after the end of the image']);

			// A name is taken out of every image, and each is still where the index says.
			self::assertSame(0, $jpeg->clearPrivateData(PrivacyCategory::Location));
			self::assertSame(3, $jpeg->clearPrivateData(PrivacyCategory::Author));
			$out = $jpeg->toBinary();
			foreach (['SECRET-first', 'SECRET-second', 'SECRET-third'] as $gone) {
				self::assertStringNotContainsString($gone, $out);
			}
			self::assertStringContainsString("\0\0\0\0\xFF\xD8", $out);
			self::assertStringEndsWith('SECRET-video', $out);
			$images = $this->multiPictureImages($out);
			self::assertSame('KEEP-make', JPEGImage::fromString($images[0])->getEXIF()->getValueByName('Make'));
			self::assertNull(JPEGImage::fromString($images[0])->getEXIF()->getValueByName('Artist'));
			self::assertStringContainsString('SECRET-vendor2', $images[0]);
			self::assertNull(JPEGImage::fromString($images[1])->getXMP()->getProperty(XMP::NS_DC, 'creator'));
			self::assertSame('1', JPEGImage::fromString($images[1])->getXMP()->getProperty(XMP::NS_TIFF, 'Orientation'));

			// A change to the first image that moves its scan moves what the index says with it.
			$jpeg = JPEGImage::fromString($file);
			$jpeg->setXmpText($this->packet());
			$jpeg->setComment('a comment as long as it likes');
			self::assertSame([$second, $third], $this->multiPictureImages($jpeg->toBinary()));

			// Everything: the images stay, clean, and what lay around them goes.
			$round = $this->assertUnread($file, [
				'data after the end of the image' => PrivacyCategory::TrailingData,
				'image 2: application segments of unknown purpose' => PrivacyCategory::UnknownBlock,
			]);
			$images = $this->multiPictureImages($round->toBinary());
			self::assertCount(2, $images);
			self::assertStringEndsWith($images[0] . $images[1], $round->toBinary());
		}
	}

	public function testAnIndexThatDoesNotAccountForItsImagesLeavesThemUnread()
	{
		$second = $this->jpeg($this->segment(0xE1, $this->creditedExif('SECRET-second', EXIF::ExifSignature)));
		$good = $this->multiPicture('', [$second]);
		$entry = static fn (int $length, int $offset): string => pack('VVV', 0, $length, $offset);
		$at = strlen($good) - strlen($second) - 10;   // how far after the header of the index the second image lies
		self::assertStringContainsString($entry(strlen($second), $at), $good);
		$broken = [
			'an image that begins inside the first' => str_replace($entry(strlen($second), $at), $entry(strlen($second), 60), $good),
			'an image too short to be one' => str_replace($entry(strlen($second), $at), $entry(2, $at), $good),
			'an image that runs past the end' => str_replace($entry(strlen($second), $at), $entry(strlen($second) + 1, $at), $good),
			'an image that is no JPEG' => $this->multiPicture('', ['SECRET-not a picture at all']),
			'an index of another byte order mark' => str_replace("MPF\0II*\0", "MPF\0XX*\0", $good),
			'a table that runs past the segment' => str_replace(pack('vvVV', 0xB002, 7, 32, 50), pack('vvVV', 0xB002, 7, 32, 500), $good),
			'a table of no images' => str_replace(pack('vvVV', 0xB002, 7, 32, 50), pack('vvVV', 0xB002, 7, 0, 50), $good),
			'an index with no table' => str_replace(pack('vvVV', 0xB002, 7, 32, 50), pack('vvVV', 0xB00F, 7, 32, 50), $good),
			'an index of the first image alone' => str_replace($entry(strlen($second), $at), $entry(strlen($second), 0), $good),
		];
		// An entry costs sixteen bytes and may name any bytes of the file: entries that name
		// the same image, or images that overlap, are no account of what the file holds.
		$pair = $this->multiPicture('', [$second, $second]);
		$third = $entry(strlen($second), strlen($pair) - strlen($second) - 10);
		self::assertStringContainsString($third, $pair);
		$broken['two entries that name one image'] = str_replace($third, $entry(strlen($second), strlen($pair) - 2 * strlen($second) - 10), $pair);
		$broken['an image that begins inside another'] = str_replace($third, $entry(strlen($second), strlen($pair) - strlen($second) - 12), $pair . "\xFF\xD9");
		foreach ($broken as $what => $file) {
			self::assertNotSame($good, $file, $what);
			self::assertSame($file, JPEGImage::fromString($file)->toBinary(), $what);
			$jpeg = JPEGImage::fromString($file);
			self::assertStringEndsWith(' and 1 index segment: further images or video, each with metadata of its own', $jpeg->getUnreadData()['data after the end of the image'], $what);
			self::assertLessThanOrEqual(strlen($file), strlen(JPEGImage::fromString($file)->toBinary()), $what);
			// A change to the first image is still written, with the index as it can be.
			$jpeg->setComment('a comment');
			self::assertStringContainsString('a comment', $jpeg->toBinary(), $what);
			$this->assertUnread($file, ['data after the end of the image' => PrivacyCategory::TrailingData]);
		}
		// The image that is read is not searched for images of its own.
		$inner = $this->multiPicture('', [$second]);
		$outer = JPEGImage::fromString($this->multiPicture('', [$inner]));
		self::assertSame(['image 2: data after the end of the image'], array_keys($outer->getUnreadData()));
	}

	public function testWhatASecondCopyHoldsUnreadIsReportedUnderItsName()
	{
		$second = new EXIF();
		$second->getIfd0()->setTagValues(EXIF::XmpTag, TIFFDataType::UByte, array_values(unpack('C*', '<x>SECRET-xmp</x>')));
		$jpeg = $this->jpeg($this->segment(0xE1, $this->creditedExif('first', EXIF::ExifSignature)) . $this->segment(0xE1, $second->toBinary()));
		$this->assertUnread($jpeg, ['other Exif: field holding an XMP packet' => PrivacyCategory::UnreadCarrier]);
	}

	public function testMovieMetadataInBoxesOfTheLongSizeFormIsCleanedTheSame()
	{
		$box = [ContainerFixtures::class, 'box'];
		// The same boxes with their size in eight bytes after the type, which any box may use.
		$long = static fn (string $type, string $payload): string => pack('N', 1) . $type . pack('J', 16 + strlen($payload)) . $payload;
		$handler = $box('hdlr', str_repeat("\0", 8) . 'mdta' . str_repeat("\0", 13));
		$keyed = $long('meta', $handler
			. $box('keys', pack('NN', 0, 2) . $box('mdta', 'com.apple.quicktime.location.ISO6709') . $box('mdta', 'com.apple.quicktime.live-photo.auto'))
			. $box('ilst', $box(pack('N', 1), $box('data', pack('NN', 1, 0) . 'SECRET-keyedloc')) . $box(pack('N', 2), $box('data', pack('NN', 22, 0) . "\x01"))));
		$atom = $long("\xA9xyz", pack('nn', 12, 0) . 'SECRET-track');
		$movie = $box('ftyp', 'qt  ' . pack('N', 0) . 'qt  ')
			. $box('moov', $box('mvhd', str_repeat("\0", 100)) . $keyed . $box('trak', $box('tkhd', str_repeat("\0", 84)) . $box('udta', $atom)))
			. $box('mdat', str_repeat("\x11", 32));

		$file = BMFFFile::fromString($movie);
		self::assertSame(['com.apple.quicktime.location.ISO6709' => 'SECRET-keyedloc'], $file->getKeyedMetadata(), 'the values that are text');
		self::assertSame([], $file->getUnreadData());
		self::assertSame(2, $file->clearPrivateData(PrivacyCategory::Location));
		$out = $file->toBinary();
		self::assertSame(strlen($movie), strlen($out), 'the media after the movie box has not moved');
		self::assertStringNotContainsString('SECRET-', $out);
		// The atom is free space of the length it had, in the size form it had.
		self::assertStringContainsString(pack('N', 1) . 'free' . pack('J', strlen($atom)) . str_repeat("\0", 16), $out);
		$round = BMFFFile::fromString($out);
		self::assertSame(1, substr_count($out, 'com.apple.quicktime.live-photo.auto'), 'the key that describes the video stays');
		self::assertSame(0, $round->clearPrivateData());
	}

	public function testMovieMetadataIsCleanedByCategory()
	{
		$box = [ContainerFixtures::class, 'box'];
		$key = static fn (string $name): string => $box('mdta', $name);
		$value = static fn (int $number, string $text): string => $box(pack('N', $number), $box('data', pack('NN', 1, 0) . $text));
		$handler = static fn (string $type): string => $box('hdlr', str_repeat("\0", 8) . $type . str_repeat("\0", 13));
		// The movie's keyed metadata, as QuickTime writes it: where and with what a phone
		// took the video, a key that describes the video, and one nobody knows.
		$keyed = $box('meta', $handler('mdta')
			. $box('keys', pack('NN', 0, 5) . $key('com.apple.quicktime.location.ISO6709') . $key('com.apple.quicktime.make')
				. $key('com.apple.quicktime.live-photo.auto') . $key('com.vendor.custom') . pack('N', 4) . 'mdta')
			. $box('ilst', $value(1, '+48.1+009.5/SECRET-keyedloc') . $value(2, 'SECRET-make') . $box(pack('N', 3), $box('data', pack('NN', 22, 0) . "\x01"))
				. $value(4, 'SECRET-vendorkey') . $value(9, 'a value with no key') . $box(pack('N', 3), $box('data', pack('NN', 23, 0) . pack('G', 0.5)))));
		// A track's, as an ISO file writes it: four bytes before the children.
		$trackKeyed = $box('meta', pack('N', 0) . $handler('mdta') . $box('keys', pack('NN', 0, 1) . $key('com.apple.quicktime.author'))
			. $box('ilst', $value(1, 'SECRET-trackauthor')));
		$movie = $box('ftyp', 'qt  ' . pack('N', 0) . 'qt  ')
			. $box('moov', $box('mvhd', str_repeat("\0", 100))
				. $keyed
				. $box('trak', $box('tkhd', str_repeat("\0", 84))
					. $box('udta', ContainerFixtures::userDataAtom("\xA9xyz", 'SECRET-track') . $box('abcd', 'SECRET-trackvendor')
						. $box('XMP_', $this->creditedPacket('SECRET-trackxmp')->toPacketText()))
					. $trackKeyed)
				. $box('udta', ContainerFixtures::userDataAtom("\xA9nam", 'a title') . ContainerFixtures::userDataAtom("\xA9mak", 'SECRET-maker')
					. $box('XMP_', $this->creditedPacket('SECRET-xmp')->toPacketText())))
			. $box('mdat', str_repeat("\x11", 32));

		$file = BMFFFile::fromString($movie);
		self::assertSame(
			['com.apple.quicktime.location.ISO6709' => '+48.1+009.5/SECRET-keyedloc', 'com.apple.quicktime.make' => 'SECRET-make', 'com.vendor.custom' => 'SECRET-vendorkey'],
			$file->getKeyedMetadata(),
		);
		self::assertSame(['keyed metadata of unknown purpose', 'user data of unknown purpose'], array_keys($file->getUnreadData()));
		// The key nobody knows, and the value whose number names no key.
		self::assertStringStartsWith('2 keys, 17 bytes:', $file->getUnreadData()['keyed metadata of unknown purpose']);
		self::assertStringStartsWith('1 atom, ', $file->getUnreadData()['user data of unknown purpose']);

		// Where it was taken: the movie's key and the track's atom, and nothing else.
		self::assertSame(2, $file->clearPrivateData(PrivacyCategory::Location));
		$out = $file->toBinary();
		self::assertSame(strlen($movie), strlen($out), 'the media after the movie box has not moved');
		self::assertStringNotContainsString('SECRET-keyedloc', $out);
		self::assertStringNotContainsString('SECRET-track' . "\0", $out . "\0");
		self::assertStringNotContainsString('location.ISO6709', $out);
		foreach (['SECRET-make', 'SECRET-vendorkey', 'SECRET-trackauthor', 'SECRET-trackvendor', 'SECRET-trackxmp', 'SECRET-xmp', 'SECRET-maker'] as $left) {
			self::assertStringContainsString($left, $out);
		}
		// The values that stay are numbered again to match the keys that stay.
		self::assertSame(
			['com.apple.quicktime.make' => 'SECRET-make', 'com.vendor.custom' => 'SECRET-vendorkey'],
			BMFFFile::fromString($out)->getKeyedMetadata(),
		);

		// With what, and by whom: the keys and atoms of each, and the name in each packet.
		$file = BMFFFile::fromString($movie);
		self::assertSame(2, $file->clearPrivateData(PrivacyCategory::CameraModel));
		self::assertSame(3, $file->clearPrivateData(PrivacyCategory::Author));
		$out = $file->toBinary();
		foreach (['SECRET-make', 'SECRET-maker', 'SECRET-trackauthor', 'SECRET-trackxmp', 'SECRET-xmp'] as $gone) {
			self::assertStringNotContainsString($gone, $out);
		}
		self::assertSame(2, substr_count($out, 'tiff:Orientation>1<'));
		self::assertSame(strlen($movie), strlen($out));

		$round = $this->assertUnread($movie, [
			'keyed metadata of unknown purpose' => PrivacyCategory::UnknownBlock,
			'user data of unknown purpose' => PrivacyCategory::UnknownBlock,
		]);
		self::assertSame(strlen($movie), strlen($round->toBinary()));
		self::assertSame(1, substr_count($round->toBinary(), 'com.apple.quicktime.live-photo.auto'), 'the key that describes the video stays');
		self::assertSame([], $round->getKeyedMetadata(), 'the key that stays says a number, and no text');
		self::assertNull($round->getUserDataValue("\xA9nam"));
		self::assertSame([], BMFFFile::fromString(ContainerFixtures::movie())->getUnreadData());
		self::assertSame([], BMFFFile::fromString(ContainerFixtures::movie())->getKeyedMetadata());
	}

	public function testMovieMetadataInAFormThatIsNotReadIsAnUnreadCarrier()
	{
		$box = [ContainerFixtures::class, 'box'];
		$handler = static fn (string $type): string => $box('hdlr', str_repeat("\0", 8) . $type . str_repeat("\0", 13));
		$movie = $box('ftyp', 'qt  ' . pack('N', 0) . 'qt  ')
			. $box('moov', $box('mvhd', str_repeat("\0", 100))
				. $box('meta', $handler('mdir') . $box('keys', pack('NN', 0, 1) . $box('mdta', 'SECRET-nothandled')))
				. $box('trak', $box('tkhd', str_repeat("\0", 84))
					. $box('udta', $box('meta', $handler('abcd') . $box('keys', pack('NN', 0, 1) . $box('mdta', 'SECRET-tracklist'))))
					. $box('meta', pack('N', 0) . $handler('mdta') . $box('dinf', $box('dref', 'SECRET-trackmeta'))))
				. $box('udta', $box('XMP_', '<x:xmpmeta>SECRET-xmp</x:xmpmeta>')))
			. $box('mdat', str_repeat("\x11", 32));
		$round = $this->assertUnread($movie, ['movie metadata not read' => PrivacyCategory::UnreadCarrier]);
		self::assertSame(strlen($movie), strlen($round->toBinary()), 'the media after the movie box has not moved');
		self::assertStringStartsWith('4 boxes, ', BMFFFile::fromString($movie)->getUnreadData()['movie metadata not read']);
		self::assertSame([], BMFFFile::fromString($movie)->getKeyedMetadata());
	}

	public function testATrackThatIsNoPicturesAndNoSoundGoesWithItsSamples()
	{
		// A phone, an action camera and a dashcam each keep where a video was taken in a
		// track of its own, a sample for every moment, and the samples are media data the
		// track's tables address.  Such a track goes by what it is, with its samples, and
		// it is what its handler or the description of its samples says it is: one that
		// calls itself a video and describes anything else is not kept as pictures.  The
		// samples of each track here are one chunk, ending in a zero byte.
		$box = [ContainerFixtures::class, 'box'];
		$entry = [ContainerFixtures::class, 'sampleEntry'];
		// Apple's boxed metadata declares the keys its samples hold values of.
		$key = static fn (int $number, string $name): string => $box(pack('N', $number), $box('dtyp', pack('NN', 0, 1)) . $box('keyd', 'mdta' . $name));
		$place = $box('free') . $box('keys', $key(1, 'com.apple.quicktime.video-orientation') . $key(2, 'com.apple.quicktime.location.ISO6709'));
		$faces = $box('keys', $key(1, 'com.apple.quicktime.detected-face'));

		// What is not read: timed metadata of a kind there is no table for, under either
		// name, and the hints of a streaming server.
		$movie = ContainerFixtures::movieOfTracks([
			['vide', $entry('avc1'), ["KEEP-frame\0"]],
			['meta', $entry('mebx', $faces), ["SECRET-faces\0"]],
			['vide', $entry('mett'), ["SECRET-other\0"]],
			['hint', $entry('rtp '), ["SECRET-hint\0"]],
			['soun', $entry('mp4a'), ["KEEP-sound\0"]],
		]);
		$round = $this->assertUnread($movie, [
			BMFFFile::UnreadTracks => PrivacyCategory::UnreadCarrier,
			BMFFFile::UnknownTracks => PrivacyCategory::UnknownBlock,
		], ['KEEP-frame', 'KEEP-sound']);
		$out = $round->toBinary();
		self::assertSame(strlen($movie), strlen($out));
		self::assertSame(2, substr_count($out, 'trak'), 'the pictures and the sound stay');
		self::assertSame([strpos($movie, 'KEEP-frame'), strpos($movie, 'KEEP-sound')], [strpos($out, 'KEEP-frame'), strpos($out, 'KEEP-sound')], 'where they were');
		// Each track box, and the bytes of its one sample.
		self::assertSame([
			BMFFFile::UnreadTracks => '2 tracks, 625 bytes: timed metadata of a kind that is not read, with its samples',
			BMFFFile::UnknownTracks => '1 track, 273 bytes: neither pictures, sound, text nor timed metadata, with its samples',
		], BMFFFile::fromString($movie)->getUnreadData());

		// What a category removes.  The video names its chapters, in text and in pictures,
		// the track that describes it and its timecode; the sound names its subtitles.
		$movie = ContainerFixtures::movieOfTracks([
			['vide', $entry('avc1'), ["KEEP-frame1\0", "KEEP-frame2\0"], $box('tref', $box('chap', pack('NNN', 6, 0, 8)) . $box('cdsc', pack('N', 2) . "\xFF\xFF") . $box('tmcd', pack('N', 9))), "\0\0\0\1"],
			['meta', $entry('mebx', $place), ["SECRET-mebx\0"]],
			['meta', $entry('gpmd'), ["SECRET-gpmd\0"]],
			['camm', $entry('camm'), ["SECRET-camm\0"]],
			['vide', $entry('gpmd'), ["SECRET-asvideo\0"]],
			['text', $entry('text'), ["SECRET-chapter\0"]],
			['vide', $entry('wvtt'), ["SECRET-subtitle\0"]],
			['vide', $entry('jpeg'), ["KEEP-chapterpicture\0"]],
			['tmcd', $entry('tmcd'), ["KEEP-timecode\0"]],
			['soun', $entry('mp4a'), ["KEEP-sound\0"], $box('tref', $box('subt', pack('N', 7)))],
		]);
		$file = BMFFFile::fromString($movie);

		// Where it was taken: Apple's track that declares a place, GoPro's and Google's.
		self::assertSame(4, $file->clearPrivateData(PrivacyCategory::Location));
		$out = $file->toBinary();
		self::assertSame(strlen($movie), strlen($out));
		self::assertStringContainsString("KEEP-frame2\0" . str_repeat("\0", 51) . "SECRET-chapter\0SECRET-subtitle\0KEEP-chapterpicture\0", $out, 'their samples are zeros where they lay');
		// The reference the video made to the track that described it is free space, and the others are as they were.
		self::assertStringContainsString($box('tref', $box('chap', pack('NNN', 6, 0, 8)) . $box('free', "\0\0\0\0\0\0") . $box('tmcd', pack('N', 9))), $out);
		self::assertStringContainsString($box('tref', $box('subt', pack('N', 7))), $out);

		// What someone wrote: the titles of the chapters and the subtitles.  The chapters
		// in pictures stay, and the sound refers to nothing any more.
		self::assertSame(2, $file->clearPrivateData(PrivacyCategory::Description));
		$out = $file->toBinary();
		self::assertSame(strlen($movie), strlen($out));
		self::assertStringContainsString("KEEP-frame2\0" . str_repeat("\0", 82) . "KEEP-chapterpicture\0KEEP-timecode\0KEEP-sound\0", $out);
		self::assertStringContainsString($box('tref', $box('chap', pack('NNN', 0, 0, 8)) . $box('free', "\0\0\0\0\0\0") . $box('tmcd', pack('N', 9))), $out);
		self::assertStringContainsString($box('free', str_repeat("\0", 12)) . pack('N', 161) . 'mdia', $out, 'the box of references is free space');
		self::assertSame([4, 0, []], [substr_count($out, 'trak'), substr_count($out, 'subt'), $file->getUnreadData()]);
	}

	/**
	 * A movie of a video track and a track of GoPro's telemetry, whose two samples of
	 * twelve bytes follow the video's one in the media data.  The video refers to the
	 * telemetry as what describes it, and the telemetry states its id in a header of
	 * version 1.
	 * @param callable $tables Gives the boxes of the telemetry track's sample table, told where its samples begin.
	 * @param string $after Boxes after the movie box.
	 * @param ?callable $video Gives the boxes of the video track's sample table, told where its sample begins; its own where null.
	 * @param string $more Further boxes of the movie box.
	 * @param string $reference The entry of the telemetry track's data reference.
	 */
	private function movieWithTelemetry(callable $tables, string $after = '', ?callable $video = null, string $more = '', string $reference = "\0\0\0\1"): string
	{
		$ftyp = ContainerFixtures::box('ftyp', 'isom' . pack('N', 0) . 'isommp41');
		$at = strlen($ftyp) + 8;
		$picture = "KEEP-frame\0";
		$video ??= static fn (int $at): string => ContainerFixtures::sampleTables([$at => [strlen($picture)]]);
		return $ftyp . ContainerFixtures::box('mdat', $picture . "SECRET-gps1\0SECRET-gps2\0")
			. ContainerFixtures::box('moov', ContainerFixtures::fullBox('mvhd', str_repeat("\0", 96))
				. ContainerFixtures::track(1, 'vide', ContainerFixtures::sampleEntry('avc1'), $video($at), ContainerFixtures::box('tref', ContainerFixtures::box('cdsc', pack('N', 2))))
				. ContainerFixtures::track(2, 'meta', ContainerFixtures::sampleEntry('gpmd'), $tables($at + strlen($picture)), '', $reference, 1)
				. $more)
			. $after;
	}

	public function testTheSamplesOfATrackAreFoundByItsTablesInEveryFormTheyHave()
	{
		// Where a track's samples lie is said by three tables, each in two forms: where
		// each chunk begins, in four bytes or eight; how many samples each chunk holds, in
		// runs of chunks; and how long each sample is, one size for all, a size each, or
		// sizes of four, eight or sixteen bits.
		$box = [ContainerFixtures::class, 'box'];
		$full = [ContainerFixtures::class, 'fullBox'];
		$numbers = static fn (int ...$values): string => implode('', array_map(static fn (int $value): string => pack('N', $value), $values));
		$stco = static fn (int ...$offsets): string => $full('stco', pack('N', count($offsets)) . $numbers(...$offsets));
		$stsc = static fn (array ...$runs): string => $full('stsc', pack('N', count($runs)) . implode('', array_map(static fn (array $run): string => pack('NNN', $run[0], $run[1], 1), $runs)));
		$stsz = static fn (int ...$sizes): string => $full('stsz', pack('NN', 0, count($sizes)) . $numbers(...$sizes));
		$stz2 = static fn (int $bits, int $count, string $sizes): string => $full('stz2', "\0\0\0" . chr($bits) . pack('N', $count) . $sizes);
		$forms = [
			'offsets of eight bytes, and one size for every sample' => static fn (int $at): string => $full('co64', pack('NJ', 1, $at)) . $stsc([1, 2]) . $full('stsz', pack('NN', 12, 2)),
			'two chunks of a sample each, in sizes of sixteen bits' => static fn (int $at): string => $stco($at, $at + 12) . $stsc([1, 1]) . $stz2(16, 2, pack('nn', 12, 12)),
			'two runs of chunks, in sizes of eight bits' => static fn (int $at): string => $stco($at, $at + 12) . $stsc([1, 1], [2, 1]) . $stz2(8, 2, "\x0C\x0C"),
			'sizes of four bits' => static fn (int $at): string => $stco($at) . $stsc([1, 2]) . $stz2(4, 2, "\xCC"),
			'a chunk past the end of the file, which names nothing it holds' => static fn (int $at): string => $stco($at, 100000) . $stsc([1, 2], [2, 1]) . $stsz(12, 12, 12),
			'a chunk that holds no sample' => static fn (int $at): string => $stco($at, $at) . $stsc([1, 0], [2, 2]) . $stsz(12, 12),
		];
		// A track that says nothing of where its samples lie has none, and goes, whether it
		// has no sample table or an empty one; one of pictures that says nothing names nothing.
		$bare = static fn (string $handler, string $media = ''): string => $box('trak', $full('tkhd', str_repeat("\0", 80)) . $box('mdia', $full('hdlr', str_repeat("\0", 4) . $handler . str_repeat("\0", 13)) . $media));
		$faults = [];
		foreach ($forms as $what => $tables) {
			$movie = $this->movieWithTelemetry($tables, '', null, $bare('vide') . $bare('meta') . $bare('meta', $box('minf', $box('stbl'))));
			$file = BMFFFile::fromString($movie);
			$report = $file->getUnreadData(PrivacyCategory::UnreadCarrier);
			$removed = [$file->clearPrivateData(PrivacyCategory::Location), $file->clearPrivateData()];
			$out = $file->toBinary();
			if (array_keys($report) !== [BMFFFile::UnreadTracks] || $removed !== [1, 1] || strlen($out) !== strlen($movie) || !str_contains($out, "mdatKEEP-frame\0" . str_repeat("\0", 24) . pack('N', strlen($movie) - 67) . 'moov')
				|| substr_count($out, 'trak') !== 2 || str_contains($out, 'cdsc')) {
				$faults[] = $what;
			}
		}
		self::assertSame([], $faults);
		self::assertSame([], BMFFFile::fromString($out)->getUnreadData());

		// Bytes another track's chunk names too, or an item's extent, are not the track's
		// alone: they stay, and the rest of its samples are zeroed.
		$video = static fn (int $at): string => ContainerFixtures::sampleTables([$at => [11 + 6]]);
		$file = BMFFFile::fromString($this->movieWithTelemetry($forms['sizes of four bits'], '', $video));
		self::assertSame(1, $file->clearPrivateData(PrivacyCategory::Location));
		self::assertStringContainsString("mdatKEEP-frame\0SECRET" . str_repeat("\0", 18), $file->toBinary());
		$items = $full('meta', $box('hdlr', str_repeat("\0", 8) . 'pict' . str_repeat("\0", 12))
			. $full('iinf', pack('n', 2) . $full('infe', pack('nn', 1, 0) . "hvc1\0", 2) . $full('infe', pack('nn', 2, 0) . "hvc1\0", 2))
			. $full('iloc', chr(0x44) . chr(0x00) . pack('n', 2) . pack('nnnnNN', 1, 0, 0, 1, 43 + 12, 12) . pack('nnnnNN', 2, 1, 0, 1, 0, 4), 1)
			. $box('idat', 'KEEP'));
		$file = BMFFFile::fromString($this->movieWithTelemetry($forms['sizes of four bits'], $items));
		self::assertSame(1, $file->clearPrivateData(PrivacyCategory::Location));
		self::assertStringContainsString("mdatKEEP-frame\0" . str_repeat("\0", 12) . "SECRET-gps2\0", $file->toBinary());

		// The chunks that are kept are parts of the file like any row of a table: the
		// track's own, and those of the video that share bytes with it.  Two hundred of
		// either, under a ceiling the boxes of the movie fit, and nothing says where the
		// samples lie.
		$repeated = static fn (int $offset, int $size): string => $full('stco', pack('N', 200) . str_repeat(pack('N', $offset), 200)) . $stsc([1, 1]) . $full('stsz', pack('NN', $size, 200));
		$movies = [
			$this->movieWithTelemetry(static fn (int $at): string => $repeated($at, 24)),
			$this->movieWithTelemetry($forms['sizes of four bits'], '', static fn (int $at): string => $repeated($at, 11 + 6)),
		];
		$located = [];
		try {
			foreach ([64, null] as $ceiling) {
				ImageFile::setMaxParts($ceiling);
				foreach ($movies as $movie) {
					$located[] = !isset(BMFFFile::fromString($movie)->getUnreadData()[BMFFFile::UnlocatedTracks]);
				}
			}
		} finally {
			ImageFile::setMaxParts(null);
		}
		self::assertSame([false, false, true, true], $located);
	}

	public function testATrackWhoseSamplesAreNotLocatedIsKeptAndReported()
	{
		// A track is taken out with its samples or not at all.  Where the tables of the
		// movie do not say where they lie, the track stays as it is, the scrub counts
		// nothing, and the report names the track for as long as it is there.
		$box = [ContainerFixtures::class, 'box'];
		$full = [ContainerFixtures::class, 'fullBox'];
		$stco = static fn (int $count, int ...$offsets): string => $full('stco', pack('N', $count) . implode('', array_map(static fn (int $offset): string => pack('N', $offset), $offsets)));
		$stsc = static fn (int $first, int $samples): string => $full('stsc', pack('NNNN', 1, $first, $samples, 1));
		$stsz = static fn (int $uniform, int $count, int ...$sizes): string => $full('stsz', pack('NN', $uniform, $count) . implode('', array_map(static fn (int $size): string => pack('N', $size), $sizes)));
		$whole = static fn (int $at): string => $stco(1, $at) . $stsc(1, 2) . $stsz(0, 2, 12, 12);
		$fragment = static fn (int $samples): string => $box('moof', $full('mfhd', pack('N', 1)) . $box('traf', $full('tfhd', pack('N', 1)) . $full('trun', pack('N', $samples))));
		$movies = [
			'more chunks than the table holds' => $this->movieWithTelemetry(static fn (int $at): string => $stco(3, $at) . $stsc(1, 2) . $stsz(0, 2, 12, 12)),
			'no table of runs' => $this->movieWithTelemetry(static fn (int $at): string => $stco(1, $at) . $stsz(0, 2, 12, 12)),
			'runs that begin after the first chunk' => $this->movieWithTelemetry(static fn (int $at): string => $stco(1, $at) . $stsc(2, 2) . $stsz(0, 2, 12, 12)),
			'sizes that multiply past any file' => $this->movieWithTelemetry(static fn (int $at): string => $stco(1, $at) . $stsc(1, 0xFFFFFFFF) . $stsz(0xFFFFFFFF, 2)),
			'a table of sizes that is cut short' => $this->movieWithTelemetry(static fn (int $at): string => $stco(1, $at) . $stsc(1, 2) . $stsz(0, 2, 12)),
			'fewer samples than the chunks hold' => $this->movieWithTelemetry(static fn (int $at): string => $stco(1, $at) . $stsc(1, 0xFFFFFFFF) . $stsz(0, 1, 12)),
			'sizes of a width that is none' => $this->movieWithTelemetry(static fn (int $at): string => $stco(1, $at) . $stsc(1, 2) . $full('stz2', "\0\0\0\x07" . pack('N', 2) . "\x0C\x0C")),
			'a chunk at a place no file has' => $this->movieWithTelemetry(static fn (int $at): string => $full('co64', pack('NJ', 1, -1)) . $stsc(1, 2) . $stsz(0, 2, 12, 12)),
			'a chunk in the file and in no media data box' => $this->movieWithTelemetry(static fn (int $at): string => $stco(1, 0) . $stsc(1, 2) . $stsz(0, 2, 12, 12)),
			'media in another file' => $this->movieWithTelemetry($whole, '', null, '', "\0\0\0\0file:///elsewhere.mp4\0"),
			'a table of the video that is cut short' => $this->movieWithTelemetry($whole, '', static fn (int $at): string => $stco(1, $at)),
			'samples in fragments' => $this->movieWithTelemetry($whole, $fragment(1)),
			'an item location table that does not say where every item lies' => $this->movieWithTelemetry($whole, $full('meta', $box('hdlr', str_repeat("\0", 8) . 'pict' . str_repeat("\0", 12)) . $full('iloc', chr(0x40) . chr(0x00) . pack('n', 0)))),
		];
		$faults = [];
		foreach ($movies as $what => $movie) {
			$file = BMFFFile::fromString($movie);
			$report = $file->getUnreadData();
			if (array_keys($report) !== [BMFFFile::UnlocatedTracks] || $file->clearPrivateData() !== 0 || $file->toBinary() !== $movie) {
				$faults[] = $what;
			}
		}
		self::assertSame([], $faults);
		self::assertSame([], $file->getUnreadData(0), 'asked for no kind of unread data, the report has none');
		self::assertSame('1 track, 313 bytes: no pictures and no sound, and kept with its samples: the tables of the movie do not say where those lie in this file', $report[BMFFFile::UnlocatedTracks]);

		// A fragment that holds no sample says nothing of any; one held as bytes may hold any.
		$file = BMFFFile::fromString($this->movieWithTelemetry($whole, $fragment(0)));
		self::assertSame([], $file->getUnreadData());
		$file->getBoxes()[3]->getChildren()[1]->setPayload('a track fragment held as bytes');
		$held = [isset($file->getUnreadData()[BMFFFile::UnlocatedTracks])];
		$file->getBoxes()[3]->setPayload('a fragment held as bytes');
		$held[] = isset($file->getUnreadData()[BMFFFile::UnlocatedTracks]);
		self::assertSame([true, true], $held);
		self::assertSame(0, $file->clearPrivateData(PrivacyCategory::Location));

		// One track that is not located keeps no other in the file: its chunks are bytes
		// another track names, and the rest goes.
		$entry = [ContainerFixtures::class, 'sampleEntry'];
		$movie = ContainerFixtures::movieOfTracks([
			['vide', $entry('avc1'), ["KEEP-frame\0"]],
			['meta', $entry('gpmd'), ["KEEP-elsewhere\0"], '', "\0\0\0\0file:///elsewhere.mp4\0"],
			['text', $entry('text'), ["SECRET-chapter\0"]],
		]);
		$file = BMFFFile::fromString($movie);
		self::assertSame(1, $file->clearPrivateData());
		$out = $file->toBinary();
		self::assertStringContainsString("mdatKEEP-frame\0KEEP-elsewhere\0" . str_repeat("\0", 15), $out);
		self::assertSame([BMFFFile::UnlocatedTracks], array_keys(BMFFFile::fromString($out)->getUnreadData()));
		self::assertSame(0, BMFFFile::fromString($out)->clearPrivateData());
	}

	public function testAQuickTimePacketThatGrowsIsWrittenThroughTheMovieBox()
	{
		// A packet with no wrapper comes back from a scrub longer than it went in.  With
		// nothing after the movie box to move, it is simply written.
		$packet = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
			. '<rdf:Description rdf:about="" xmlns:photoshop="http://ns.adobe.com/photoshop/1.0/" photoshop:City="SECRET-city" photoshop:Urgency="5"/></rdf:RDF></x:xmpmeta>';
		$movie = ContainerFixtures::movie(ContainerFixtures::box('XMP_', $packet));
		$file = BMFFFile::fromString($movie);
		self::assertSame([], $file->getUnreadData());
		self::assertSame(1, $file->clearPrivateData(PrivacyCategory::Location));
		$out = $file->toBinary();
		self::assertGreaterThan(strlen($movie), strlen($out));
		self::assertStringNotContainsString('SECRET', $out);
		self::assertStringContainsString('Urgency', $out);
		self::assertSame(0, BMFFFile::fromString($out)->clearPrivateData());
	}

	public function testAMovieAheadOfItsMediaGivesUpALocationWithoutMoving()
	{
		// The movie box first and the media straight after it, with no free space between:
		// taking the location out cannot shorten the movie box, so the bytes become free
		// space inside it.
		$box = [ContainerFixtures::class, 'box'];
		$movie = $box('ftyp', 'qt  ' . pack('N', 0) . 'qt  ')
			. $box('moov', $box('mvhd', str_repeat("\0", 100)) . $box('udta', ContainerFixtures::userDataAtom("\xA9xyz", '+48.1234+009.5678/')))
			. $box('mdat', str_repeat("\x11", 32));
		$file = BMFFFile::fromString($movie);
		self::assertSame(1, $file->clearPrivateData(PrivacyCategory::Location));
		$out = $file->toBinary();
		self::assertSame(strlen($movie), strlen($out));
		self::assertSame(strpos($movie, 'mdat'), strpos($out, 'mdat'));
		self::assertStringNotContainsString('+48.1234', $out);
		self::assertNull(BMFFFile::fromString($out)->getUserDataValue("\xA9xyz"));

		// Fewer than the eight bytes a free-space box takes cannot be given up this way.
		$file = BMFFFile::fromString($movie);
		$this->expectException(\RuntimeException::class);
		$file->setUserDataValue("\xA9xyz", '+48.1234+009.56/');
	}

	public function testEveryPlaceOfAStillIsThePicturesAnItemsOrNobodys()
	{
		// A still keeps bytes in more places than its items: in the entry that describes an
		// item and in one that repeats its id, in a property no item needs, ahead of the
		// Exif block, in the item data box, in boxes its tables do not have, in a second
		// table, after the last box of the tables and after the last box of the file.
		$box = [ContainerFixtures::class, 'box'];
		$full = [ContainerFixtures::class, 'fullBox'];
		$entry = static fn (int $id, string $type, string $text): string => $full('infe', pack('nn', $id, 0) . $type . $text, 2);
		$row = static fn (int $id, int $method, int $at, int $length): string => pack('nnnNnNN', $id, $method, 0, $at, 1, 0, $length);
		$handler = $box('hdlr', str_repeat("\0", 8) . 'pict' . str_repeat("\0", 12));
		$exif = pack('N', 14) . 'SECRET-prefix1' . $this->exif('first');
		$media = ['picture bytes', $exif, 'SECRET-strangeitem'];
		$ftyp = $box('ftyp', 'heic' . pack('N', 0) . 'mif1heic');
		$tables = static fn (int $at): string => $full('meta', $handler
			. $full('pitm', pack('n', 1))
			. $full('iinf', pack('n', 5) . $entry(1, 'hvc1', "image\0SECRET-entrytail") . $entry(2, 'Exif', "Exif\0") . $entry(3, 'abcd', "SECRET-strangename\0")
				. $entry(4, 'grid', "\0") . $entry(1, 'hvc1', "SECRET-repeated\0"))
			. $full('iloc', chr(0x44) . chr(0x40) . pack('n', 4) . $row(1, 0, $at, strlen($media[0])) . $row(2, 0, $at + strlen($media[0]), strlen($media[1]))
				. $row(3, 0, $at + strlen($media[0] . $media[1]), strlen($media[2])) . $row(4, 1, 14, 8), 1)
			. $box('idat', 'SECRET-idatgap' . 'the grid')
			. $box('iprp', $box('ipco', $full('ispe', pack('NN', 6, 4)) . $box('abcd', 'SECRET-property') . $box('efgh', 'KEEP-essential'))
				. $box('ipma', "\0\0\0\0" . pack('N', 1) . pack('n', 1) . chr(3) . chr(1) . chr(2) . chr(0x83)))
			. $box('vndr', 'SECRET-metabox')
			. $box('free', 'SECRET-metafree')
			. $box('uuid', str_repeat("\xAB", 16) . 'SECRET-metauuid')
			. 'SECRET-metatail');
		$heif = $ftyp . $tables(strlen($ftyp) + strlen($tables(0)) + 8) . $box('mdat', implode('', $media))
			. $full('meta', $handler . $box('vndr', 'SECRET-secondmeta'))
			. 'SECRET-trailing';

		$unknown = PrivacyCategory::UnknownBlock;
		$round = $this->assertUnread($heif, [
			'boxes after the first of their kind' => PrivacyCategory::UnreadCarrier,
			'items of unknown purpose' => $unknown,
			'item properties of unknown purpose' => $unknown,
			'item entries that hold more than they describe' => $unknown,
			'bytes before the Exif block' => $unknown,
			'free space that holds data' => $unknown,
			'media data no item names' => $unknown,
			'boxes of unknown purpose' => $unknown,
			'uuid boxes of unknown purpose' => $unknown,
			'bytes in a box that are no box' => $unknown,
			'data after the last box' => PrivacyCategory::TrailingData,
		], ['KEEP-essential']);
		self::assertSame(strlen($heif) - strlen('SECRET-trailing'), strlen($round->toBinary()), 'nothing ahead of what followed the last box has moved');
		self::assertSame('picture bytes', $round->getItemData($round->getItem('hvc1')));
		self::assertSame('the grid', $round->getItemData($round->getItem('grid')));
		self::assertNotNull($round->getEXIF(), 'the block is read where it was, behind the offset it had');

		$report = BMFFFile::fromString($heif)->getUnreadData();
		self::assertSame('1 item, 18 bytes: not an item this library knows', $report['items of unknown purpose']);
		// The property an item cannot be read without is kept, whatever it is.
		self::assertStringStartsWith('1 property, ', $report['item properties of unknown purpose']);
		// What follows an entry's strings, and the text of the entry that repeats an id.
		self::assertStringStartsWith('2 runs, ', $report['item entries that hold more than they describe']);
		self::assertSame('1 run, 14 bytes: what an Exif item holds between its offset and the block', $report['bytes before the Exif block']);
		self::assertStringStartsWith('1 run, 14 bytes: ', $report['media data no item names']);
		self::assertSame('15 bytes that are no box', $report['data after the last box']);
	}

	public function testEveryBoxOfAMovieIsOneItsPlaceHas()
	{
		// A box is known by where it lies: a movie has one movie box and each holder one
		// user data box, a track has no box of a vendor's, padding holds nothing, and a
		// box of boxes ends with its last box.
		$box = [ContainerFixtures::class, 'box'];
		$full = [ContainerFixtures::class, 'fullBox'];
		$atom = [ContainerFixtures::class, 'userDataAtom'];
		$handler = static fn (string $type): string => $box('hdlr', str_repeat("\0", 8) . $type . str_repeat("\0", 13));
		$tag = static fn (string $key, string $text): string => $box($key, $box('data', pack('NN', 1, 0) . $text));
		$movie = $box('ftyp', 'isom' . pack('N', 0) . 'isommp41')
			. $box('pdin', "\0\0\0\0" . 'SECRET-notrates')
			. $box('wide', 'SECRET-wide')
			. $box('moov', $box('mvhd', str_repeat("\0", 100))
				. $box('vndr', 'SECRET-moovbox')
				. $box('trak', $box('tkhd', str_repeat("\0", 84)) . $box('vndr', 'SECRET-trakbox')
					. $box('mdia', $box('uuid', str_repeat("\x77", 16) . 'SECRET-mdiauuid')))
				. $box('udta', $atom("\xA9nam", 'a title')
					. $full('meta', $handler('mdir') . $box('ilst', $tag("\xA9cmt", 'a comment')) . $box('xml ', 'SECRET-udtametaxml')))
				. $box('udta', $atom("\xA9xyz", 'SECRET-secondudta'))
				. 'SECRET-moovtail')
			. $box('mdat', str_repeat("\x11", 32))
			. $box('moov', $box('mvhd', str_repeat("\0", 100)) . $box('udta', $atom("\xA9nam", 'SECRET-secondmoov')))
			. 'SECRET-toptail';

		$unknown = PrivacyCategory::UnknownBlock;
		$round = $this->assertUnread($movie, [
			'boxes after the first of their kind' => PrivacyCategory::UnreadCarrier,
			'free space that holds data' => $unknown,
			'boxes of unknown purpose' => $unknown,
			'uuid boxes of unknown purpose' => $unknown,
			'bytes in a box that are no box' => $unknown,
			'data after the last box' => PrivacyCategory::TrailingData,
		]);
		self::assertSame(strlen($movie) - strlen('SECRET-toptail'), strlen($round->toBinary()), 'the media has not moved');
		self::assertSame(strpos($movie, str_repeat("\x11", 32)), strpos($round->toBinary(), str_repeat("\x11", 32)));
		$report = BMFFFile::fromString($movie)->getUnreadData();
		// The second user data box of the movie, and the second movie box.
		self::assertStringStartsWith('2 boxes, ', $report['boxes after the first of their kind']);
		// A vendor's box in the movie and in the track, one in the metadata of the user data, and rates that are none.
		self::assertStringStartsWith('4 boxes, ', $report['boxes of unknown purpose']);
		self::assertStringStartsWith('1 box, 15 bytes: ', $report['bytes in a box that are no box']);

		// A list of tags outside the movie's own user data is scrubbed by the same keys.
		$tagged = $box('ftyp', 'isom' . pack('N', 0) . 'isommp41')
			. $box('moov', $box('mvhd', str_repeat("\0", 100))
				. $box('trak', $box('tkhd', str_repeat("\0", 84)) . $full('meta', $handler('mdir') . $box('ilst', $tag("\xA9xyz", 'SECRET-tracktag') . $tag('zzzz', 'SECRET-unknowntag')))))
			. $full('meta', $handler('mdir') . $box('ilst', $tag("\xA9xyz", 'SECRET-toptag') . $tag("\xA9nam", 'a title')))
			. $box('mdat', str_repeat("\x11", 32));
		$file = BMFFFile::fromString($tagged);
		self::assertSame(['user data of unknown purpose'], array_keys($file->getUnreadData()));
		self::assertSame(2, $file->clearPrivateData(PrivacyCategory::Location));
		$out = $file->toBinary();
		self::assertSame(strlen($tagged), strlen($out));
		self::assertStringNotContainsString('SECRET-toptag', $out);
		self::assertStringNotContainsString('SECRET-tracktag', $out);
		self::assertStringContainsString('a title', $out);
		$this->assertUnread($tagged, ['user data of unknown purpose' => $unknown]);
	}

	public function testAJpegThumbnailInAJfxxSegmentHasNoSizeLimit()
	{
		// A side is a byte in the palette and color forms.  A JPEG thumbnail states its own.
		$jfxx = new JFXX();
		$jfxx->setFormat(JFXX::JPEG_THUMB);
		$jfxx->setXThumbnail(300);
		$jfxx->setYThumbnail(300);
		$jfxx->setThumbnail("\xFF\xD8thumb\xFF\xD9");
		self::assertStringEndsWith("\xFF\xD8thumb\xFF\xD9", (string) $jfxx->toBinary());
		$jfxx->setFormat(JFXX::COLOR_THUMB);
		try {
			$jfxx->toBinary();
			self::fail('a color thumbnail of 300 pixels a side was written');
		} catch (\InvalidArgumentException $e) {
			self::assertStringContainsString('255x255', $e->getMessage());
		}
		if (!function_exists('imagecreatetruecolor')) {
			self::markTestSkipped('ext-gd is required to make a thumbnail from an image');
		}
		$image = imagecreatetruecolor(300, 20);
		self::assertTrue($jfxx->setImage($image, JFXX::EFFICIENCY_THUMB));
		self::assertSame(JFXX::JPEG_THUMB, $jfxx->getFormat(), 'the smallest encoding of a larger picture can only be a JPEG');
		self::assertTrue($jfxx->setImage($image, JFXX::JPEG_THUMB));
		$this->expectException(\InvalidArgumentException::class);
		$jfxx->setImage($image, JFXX::PALETTE_THUMB);
	}
}

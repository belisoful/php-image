<?php

use Belisoful\Image\ImageFile;
use Belisoful\Image\Meta\EXIF;
use Belisoful\Image\TIFF\TIFFDataType;
use Belisoful\Image\TIFF\TIFFDocument;
use Belisoful\Image\TIFF\TIFFIfd;
use Belisoful\Image\TIFFImage;

class TIFFScanTest extends PHPUnit\Framework\TestCase
{
	/**
	 * Builds a TIFF file: EXIF-style metadata, an IFD1 JPEG thumbnail, and a large
	 * pixel strip the scanner must never read.
	 * @param int $stripSize
	 */
	private function bigTiffBytes(int $stripSize = 4194304): string
	{
		$exif = new EXIF();
		$exif->setValueByName('Make', 'PradoCam');
		$exif->setValueByName('Model', 'Scanner-1');
		$exif->getExifIfd(true)->setTagValues(33434, TIFFDataType::URational, [[1, 500]]);
		$exif->getExifIfd(true)->setTagValues(EXIF::MakerNoteTag, TIFFDataType::Undefined, 'NOTE' . str_repeat("\xA5", 28));
		$exif->setThumbnail("\xFF\xD8THUMBNAIL-JPEG-BYTES\xFF\xD9");

		$ifd0 = $exif->getIfd0();
		$ifd0->setTagValues(TIFFImage::WidthTag, TIFFDataType::ULong, [4000]);
		$ifd0->setTagValues(TIFFImage::HeightTag, TIFFDataType::ULong, [3000]);
		$offsets = $ifd0->setTagValues(273, TIFFDataType::ULong, [0]);
		$ifd0->setTagValues(279, TIFFDataType::ULong, [$stripSize]);
		$offsets->setExternalData([str_repeat("\x5A", $stripSize)]);

		$exif->setSignature('');
		return $exif->toBinary();
	}

	public function testScanFileReadsMetadataWithoutStrips()
	{
		$path = tempnam(sys_get_temp_dir(), 'tiffscan');
		try {
			file_put_contents($path, $this->bigTiffBytes());

			$before = memory_get_usage();
			$exif = EXIF::scanFile($path);
			$grown = memory_get_usage() - $before;

			self::assertTrue($exif->getTiff()->getIsScanned());
			self::assertSame('PradoCam', $exif->getMake());
			self::assertSame('Scanner-1', $exif->getModel());
			self::assertSame([[1, 500]], $exif->getExifIfd()->getTag(33434)->getValues());
			self::assertSame("\xFF\xD8THUMBNAIL-JPEG-BYTES\xFF\xD9", $exif->getThumbnail());

			// The strip offsets tag survives as metadata, but its 4 MB of pixel data
			// was never read: no captured blocks, and far less than 4 MB allocated.
			$stripTag = $exif->getIfd0()->getTag(273);
			self::assertNotNull($stripTag);
			self::assertNull($stripTag->getExternalData());
			self::assertLessThan(1048576, $grown);

			// The makernote pin still applies on the scanned form.
			self::assertTrue($exif->getExifIfd()->getTag(EXIF::MakerNoteTag)->getPreserveOffset());
		} finally {
			@unlink($path);
		}
	}

	public function testScanStreamFromResourceAndOffsetBase()
	{
		$tiff = $this->bigTiffBytes(65536);

		// Raw PHP resource in.
		$resource = fopen('php://memory', 'w+b');
		fwrite($resource, $tiff);
		rewind($resource);
		$scanned = TIFFDocument::scanStream($resource);
		self::assertSame('PradoCam', $scanned->getIfd(0)->getTagValue(271));
		fclose($resource);

		// A TIFF embedded at a nonzero position scans from the current position.
		$stream = new TestPsr7Stream('PREFIX-JUNK!' . $tiff);
		$stream->seek(12);
		$offsetScan = TIFFDocument::scanStream($stream);
		self::assertSame('Scanner-1', $offsetScan->getIfd(0)->getTagValue(272));
		self::assertSame([], array_filter($offsetScan->getWarnings(), fn ($w) => !str_contains($w, 'scan cap')));
	}

	public function testScanFileRejectsAnUnreadablePath()
	{
		self::expectException(\RuntimeException::class);
		EXIF::scanFile('/no-such-directory-for-php-image/missing.tif');
	}

	public function testScanFileRejectsAPathOfNoKnownKindWithItsOwnException()
	{
		// Asked whether such a path is a directory, PHP answers with a warning, which an
		// application that turns warnings into exceptions raised in place of the refusal.
		TestErrors::throwOnWarnings();
		try {
			foreach (['unknown://x', '/no-such-directory-for-php-image/missing.tif', sys_get_temp_dir()] as $path) {
				try {
					EXIF::scanFile($path);
					self::fail("$path was scanned");
				} catch (\RuntimeException $e) {
					self::assertSame("Image file '$path' cannot be read.", $e->getMessage());
				}
			}
		} finally {
			TestErrors::restore();
		}
	}

	public function testScanRequiresSeekableStream()
	{
		$stream = new TestNonSeekableStream(($this->bigTiffBytes(1024)));
		try {
			TIFFDocument::scanStream($stream);
			self::fail('scanStream accepted a non-seekable stream');
		} catch (\RuntimeException $e) {
			self::assertInstanceOf(\RuntimeException::class, $e);
		}
	}

	public function testScanTagSizeCapSkipsOversizedValues()
	{
		$exif = new EXIF();
		$exif->setValueByName('Make', 'CapCam');
		$exif->getIfd0()->setTagValues(700, TIFFDataType::UByte, array_fill(0, 8192, 65));   // 8 KB XMP
		$exif->setSignature('');
		$stream = TestIOHelper::dataResource($exif->toBinary());

		$scanned = TIFFDocument::scanStream($stream, null, 1024);
		self::assertSame('CapCam', $scanned->getIfd(0)->getTagValue(271));
		self::assertNull($scanned->getIfd(0)->getTag(700));
		self::assertNotEmpty(array_filter($scanned->getWarnings(), fn ($w) => str_contains($w, 'scan cap')));
	}

	public function testScanSkipsATagWhoseValueAreaRunsPastTheData()
	{
		// A tag whose value is larger than four bytes lives at an offset elsewhere in the
		// file.  When that offset points past the end, the read fails and the scan drops
		// the tag with a warning rather than aborting the whole directory.
		$exif = new EXIF();
		$exif->setValueByName('Make', 'TruncCam');
		$exif->setValueByName('Model', 'ModelThatIsLongerThanFourBytes');
		$exif->setSignature('');
		$bytes = $exif->toBinary();

		// Repoint IFD0's Model tag at an offset well past the end of the file.
		$entry = strpos($bytes, pack('n', 272));
		self::assertNotFalse($entry, 'the Model tag entry is present');
		$bytes = substr_replace($bytes, pack('N', strlen($bytes) + 0x1000), $entry + 8, 4);

		$scanned = TIFFDocument::scanStream(TestIOHelper::dataResource($bytes));
		self::assertSame('TruncCam', $scanned->getIfd(0)->getTagValue(271), 'the sound tag still reads');
		self::assertNull($scanned->getIfd(0)->getTag(272), 'the unreadable tag is dropped');
		self::assertNotEmpty(
			array_filter($scanned->getWarnings(), fn ($w) => str_contains($w, 'runs past the data')),
			'the scan warns about the value area',
		);
	}

	public function testScanSkipsATagWhoseValueAreaRefusesToSeekThePsr7Way()
	{
		// The same file through a stream that raises when asked for what lies past its
		// end.  The scan knows the length of the stream and never asks: the value is
		// dropped by the same check, with the same warning, that the other reader makes.
		$exif = new EXIF();
		$exif->setValueByName('Make', 'BoundCam');
		$exif->setValueByName('Model', 'ModelThatIsLongerThanFourBytes');
		$exif->setSignature('');
		$bytes = $exif->toBinary();
		$entry = strpos($bytes, pack('n', 272));
		self::assertNotFalse($entry, 'the Model tag entry is present');
		$bytes = substr_replace($bytes, pack('N', strlen($bytes) + 0x1000), $entry + 8, 4);

		$stream = new TestBoundedSeekStream(($bytes));
		$scanned = TIFFDocument::scanStream($stream);

		self::assertSame(0, $stream->refusals, 'the stream is not asked for what lies past its end');
		self::assertSame('BoundCam', $scanned->getIfd(0)->getTagValue(271), 'the sound tag still reads');
		self::assertNull($scanned->getIfd(0)->getTag(272), 'the unreadable tag is dropped');
		self::assertNotEmpty(
			array_filter($scanned->getWarnings(), fn ($w) => str_contains($w, 'runs past the data')),
			'the scan warns about the value area',
		);
	}

	public function testScannedExifComposesMetadataOnlySegment()
	{
		$path = tempnam(sys_get_temp_dir(), 'tiffscan');
		try {
			file_put_contents($path, $this->bigTiffBytes(131072));
			$exif = EXIF::scanFile($path);
			$exif->setValueByName('Artist', 'From A Scan');

			$reparsed = EXIF::fromSegment($exif->toSegment());
			self::assertSame('PradoCam', $reparsed->getMake());
			self::assertSame('From A Scan', $reparsed->getValueByName('Artist'));
			self::assertSame("\xFF\xD8THUMBNAIL-JPEG-BYTES\xFF\xD9", $reparsed->getThumbnail());
		} finally {
			@unlink($path);
		}
	}

	public function testScanMatchesFullParse()
	{
		// The scanned metadata equals the in-memory parse of the same file, tag for tag.
		$bytes = $this->bigTiffBytes(32768);
		$full = TIFFDocument::fromString($bytes);
		$scanned = TIFFDocument::scanStream(TestIOHelper::dataResource($bytes));

		foreach ($full->getIfds() as $index => $ifd) {
			$scannedIfd = $scanned->getIfd($index);
			self::assertNotNull($scannedIfd);
			self::assertSame(array_keys($ifd->getTags()), array_keys($scannedIfd->getTags()));
			foreach ($ifd->getTags() as $id => $tag) {
				$other = $scannedIfd->getTag($id);
				self::assertSame($tag->getType(), $other->getType(), "tag $id type");
				self::assertSame($tag->getValues(), $other->getValues(), "tag $id values");
			}
		}
		$fullExif = $full->getIfd(0)->getTag(TIFFDocument::ExifIfdTag)->getSubIfd();
		$scanExif = $scanned->getIfd(0)->getTag(TIFFDocument::ExifIfdTag)->getSubIfd();
		self::assertSame(array_keys($fullExif->getTags()), array_keys($scanExif->getTags()));
	}

	public function testScanRejectsANonStreamSource()
	{
		foreach (['MM\x00\x2A', 42, null] as $source) {
			try {
				TIFFDocument::scanStream($source);
				self::fail('scanStream accepted ' . get_debug_type($source));
			} catch (\InvalidArgumentException $e) {
				self::assertInstanceOf(\InvalidArgumentException::class, $e);
			}
		}
	}

	public function testScanReadsLittleEndian()
	{
		$doc = new TIFFDocument();
		$doc->setIsBigEndian(false);
		$ifd = new TIFFIfd();
		$ifd->setTagValues(271, TIFFDataType::Ascii, "LittleCam\0");
		$ifd->setTagValues(256, TIFFDataType::ULong, [1024]);
		$doc->addIfd($ifd);
		$bytes = $doc->toBinary();
		self::assertSame('II', substr($bytes, 0, 2));

		$scanned = TIFFDocument::scanStream(TestIOHelper::dataResource($bytes));
		self::assertFalse($scanned->getIsBigEndian());
		self::assertSame('LittleCam', $scanned->getIfd(0)->getTagValue(271));
		self::assertSame(1024, $scanned->getIfd(0)->getTagValue(256));
		self::assertSame([], $scanned->getWarnings());
	}

	public function testScanMalformedHeadersThrow()
	{
		$cases = [
			'',                                    // nothing at all
			'M',                                   // half a byte-order mark
			"XX\x00\x2A\x00\x00\x00\x08",          // no MM/II
			"MM\x00\x2B\x00\x00\x00\x08",          // wrong magic number
			"MM\x00\x2A",                          // no first-IFD pointer
		];
		foreach ($cases as $bad) {
			try {
				TIFFDocument::scanStream(TestIOHelper::dataResource($bad));
				self::fail('scanStream accepted ' . bin2hex($bad));
			} catch (\RuntimeException $e) {
				self::assertInstanceOf(\UnexpectedValueException::class, $e);
			}
		}
	}

	public function testScanWarnsOnALoopingIfdChain()
	{
		// IFD0 at 8 chains to IFD1 at 26, whose next pointer loops back to IFD0.
		$bytes = "MM\x00\x2A\x00\x00\x00\x08"
			. "\x00\x01" . "\x01\x0F\x00\x02\x00\x00\x00\x04" . "abc\0" . "\x00\x00\x00\x1A"
			. "\x00\x01" . "\x01\x10\x00\x02\x00\x00\x00\x04" . "def\0" . "\x00\x00\x00\x08";

		$scanned = TIFFDocument::scanStream(TestIOHelper::dataResource($bytes));
		self::assertCount(2, $scanned->getIfds());
		self::assertSame('abc', $scanned->getIfd(0)->getTagValue(271));
		self::assertSame('def', $scanned->getIfd(1)->getTagValue(272));
		self::assertNotEmpty(array_filter($scanned->getWarnings(), fn ($w) => str_contains($w, 'loops back to offset 8')));
	}

	public function testScanDoesNotFollowASubIfdPointerBackAtAnIfdAlreadyRead()
	{
		// IFD0 holds the Exif IFD pointer twice, both back at IFD0 itself.
		$bytes = "MM\x00\x2A\x00\x00\x00\x08" . pack('n', 2) . str_repeat(pack('nnNN', 0x8769, 4, 1, 8), 2) . pack('N', 0);

		$scanned = TIFFDocument::scanStream(TestIOHelper::dataResource($bytes));

		self::assertCount(1, $scanned->getIfds());
		self::assertNull($scanned->getIfd(0)->getTag(0x8769)->getSubIfd());
		self::assertCount(2, array_filter($scanned->getWarnings(), fn ($w) => str_contains($w, 'tag 34665 points at the IFD at offset 8, which was already read')));
	}

	public function testScanRefusesADocumentOverThePartCeiling()
	{
		$bytes = "MM\x00\x2A\x00\x00\x00\x08" . pack('n', 12) . str_repeat(pack('nnNN', 0x0100, 4, 1, 1), 12) . pack('N', 0);
		ImageFile::setMaxParts(8);
		try {
			TIFFDocument::scanStream(TestIOHelper::dataResource($bytes));
			self::fail('twelve entries are over a ceiling of eight');
		} catch (\UnexpectedValueException $e) {
			self::assertStringContainsString('parts', $e->getMessage());
		} finally {
			ImageFile::setMaxParts(null);
		}
	}

	public function testScanWarnsOnAnIfdOutsideTheData()
	{
		// A header whose first-IFD pointer addresses the very end of the stream.
		$scanned = TIFFDocument::scanStream(TestIOHelper::dataResource("MM\x00\x2A\x00\x00\x00\x08"));
		self::assertSame([], $scanned->getIfds());
		self::assertSame(['IFD offset 8 is outside the data'], $scanned->getWarnings());
	}

	public function testScanToleratesPsr7SeekFailures()
	{
		// A stream that raises the PSR-7 \RuntimeException from its own seek is never
		// asked for what lies past its end: the scan warns as the other reader does, and
		// carries on with what it can read.
		$stream = new TestBoundedSeekStream(("MM\x00\x2A\x00\x00\x00\x40"));
		$scanned = TIFFDocument::scanStream($stream);
		self::assertSame(0, $stream->refusals);
		self::assertSame([], $scanned->getIfds());
		self::assertSame(['IFD offset 64 is outside the data'], $scanned->getWarnings());

		// The same for a tag whose value area lies past the end of the stream.
		$bytes = "MM\x00\x2A\x00\x00\x00\x08"
			. "\x00\x02"
			. "\x01\x0F\x00\x02\x00\x00\x00\x20\x00\x00\xFF\x00"
			. "\x01\x10\x00\x02\x00\x00\x00\x04" . "def\0"
			. "\x00\x00\x00\x00";

		$stream = new TestBoundedSeekStream(($bytes));
		$scanned = TIFFDocument::scanStream($stream);
		self::assertSame(0, $stream->refusals);
		self::assertNull($scanned->getIfd(0)->getTag(271));
		self::assertSame('def', $scanned->getIfd(0)->getTagValue(272));
		self::assertSame(['tag 271 value at 65280 runs past the data'], $scanned->getWarnings());
	}

	public function testAScanReadsWhatAWholeReadReadsOfAFileThatIsNotSound()
	{
		// The two readers are one reader to a caller: a file one opens the other opens, with
		// the same fields and the same warnings.  A value said to run past the data was
		// claimed by the scan before it was looked at, and a file the whole read opened
		// with a warning was refused for claiming more bytes than the data holds.
		$entry = static fn (int $id, int $type, int $count, string $value): string => pack('nnN', $id, $type, $count) . str_pad($value, 4, "\0");
		$files = [
			'a value said to be far longer than the file' => "MM\x00\x2A\x00\x00\x00\x08" . pack('n', 2)
				. $entry(270, TIFFDataType::Ascii, 0x7FFFFFF0, pack('N', 40)) . $entry(272, TIFFDataType::Ascii, 4, "abc\0") . pack('N', 0) . str_repeat('x', 64),
			'a thousand such values' => "MM\x00\x2A\x00\x00\x00\x08" . pack('n', 1000)
				. str_repeat($entry(270, TIFFDataType::Undefined, 0x00FFFFFF, pack('N', 8)), 1000) . pack('N', 0),
			'a directory that states more fields than the data holds' => "MM\x00\x2A\x00\x00\x00\x08" . pack('n', 100)
				. $entry(271, TIFFDataType::Ascii, 4, "abc\0") . $entry(272, TIFFDataType::Ascii, 4, "def\0") . "\x01",
			'a directory that states more than it holds, with room for the pointer after what it does' => "MM\x00\x2A\x00\x00\x00\x08" . pack('n', 100)
				. $entry(271, TIFFDataType::Ascii, 4, "abc\0") . $entry(272, TIFFDataType::Ascii, 4, "def\0") . pack('N', 8) . "\x01",
			'a directory whose count is the last two bytes' => "MM\x00\x2A\x00\x00\x00\x08" . pack('n', 0),
			'a directory with no room for the pointer after it' => "MM\x00\x2A\x00\x00\x00\x08" . pack('n', 1) . $entry(271, TIFFDataType::Ascii, 4, "abc\0") . "\x00\x00",
			'a value that ends where the data does' => "MM\x00\x2A\x00\x00\x00\x08" . pack('n', 1)
				. $entry(270, TIFFDataType::Ascii, 6, pack('N', 26)) . pack('N', 0) . "hello\0",
			'a value one byte longer than that' => "MM\x00\x2A\x00\x00\x00\x08" . pack('n', 1)
				. $entry(270, TIFFDataType::Ascii, 7, pack('N', 26)) . pack('N', 0) . "hello\0",
			'a pointer at a directory past the end' => "MM\x00\x2A\x00\x00\x00\x08" . pack('n', 1)
				. $entry(TIFFDocument::ExifIfdTag, TIFFDataType::ULong, 1, pack('N', 0x7FFFFFFF)) . pack('N', 0x7FFFFFF0),
		];
		$describe = static function (TIFFDocument $tiff): array {
			$fields = [];
			foreach ($tiff->getIfds() as $index => $ifd) {
				foreach ($ifd->getTags() as $id => $tag) {
					$fields["$index:$id"] = [$tag->getType(), $tag->getValues(), count($tag->getSubIfds())];
				}
			}
			return [$fields, $tiff->getWarnings()];
		};
		foreach ($files as $what => $bytes) {
			$whole = $describe(TIFFDocument::fromString($bytes));
			self::assertSame($whole, $describe(TIFFDocument::scanStream(TestIOHelper::dataResource($bytes))), $what);
			self::assertSame($whole, $describe(TIFFDocument::scanStream(new TestPsr7Stream($bytes))), $what);
			self::assertSame($what !== 'a value that ends where the data does', $whole[1] !== [], "$what: warned of, or sound");
		}
		self::assertSame(['tag 270 value at 40 runs past the data'], $describe(TIFFDocument::fromString($files['a value said to be far longer than the file']))[1]);

		// What refuses one refuses the other: fields that claim the same bytes over and over.
		$claims = "MM\x00\x2A\x00\x00\x00\x08" . pack('n', 40) . str_repeat($entry(270, TIFFDataType::Undefined, 400, pack('N', 8)), 40) . pack('N', 0);
		foreach (['whole', 'scanned'] as $how) {
			try {
				$how === 'whole' ? TIFFDocument::fromString($claims) : TIFFDocument::scanStream(TestIOHelper::dataResource($claims));
				self::fail("forty fields of four hundred bytes are not held by five hundred, $how");
			} catch (\UnexpectedValueException $e) {
				self::assertStringContainsString('claim more bytes than the data holds', $e->getMessage(), $how);
			}
		}
	}

	public function testAScanHoldsAValueOfAnyLengthTheFileCeilingAllows()
	{
		// A scan left out every value over 16 MiB, which a whole read of the same file
		// holds: the cap is the caller's to set, and the file ceiling is what bounds a scan.
		// The megabytes are let go before the limit the suite was started with is put back,
		// since a process that still held them -- a coverage run holds hundreds of
		// megabytes more -- was over that limit, and PHP warned that it could not be set.
		$limit = (string) ini_set('memory_limit', '-1');
		try {
			(function (): void {
				$long = str_repeat('P', 17 * 1024 * 1024);
				$bytes = "II*\0" . pack('V', 8) . pack('v', 1) . pack('vvVV', 34675, TIFFDataType::Undefined, strlen($long), 26) . pack('V', 0) . $long;
				$source = TestIOHelper::dataResource($bytes);
				$scanned = TIFFDocument::scanStream($source);
				self::assertSame([], $scanned->getWarnings());
				self::assertSame(strlen($long), $scanned->getIfd(0)->getTag(34675)->getCount());
				rewind($source);
				$capped = TIFFDocument::scanStream($source, null, 16777216);
				self::assertNull($capped->getIfd(0)->getTag(34675));
				self::assertSame(['tag 34675 value of 17825792 bytes exceeds the 16777216-byte scan cap'], $capped->getWarnings());
				fclose($source);
			})();
			gc_collect_cycles();
		} finally {
			ImageFile::setMaxFileSize(null);
			ini_set('memory_limit', $limit);
		}
	}

	public function testAScanToleratesAStreamThatDoesNotGiveWhatItSaidItHeld()
	{
		// The scan asks a stream only for what lies inside the length it reported.  One
		// that fails all the same -- a file cut short while it is read, a network stream
		// gone away -- costs the directory or the value that was being read, with the
		// warning a whole read gives of bytes that are not there.
		$bytes = "MM\x00\x2A\x00\x00\x00\x08" . pack('n', 2)
			. pack('nnNN', 271, TIFFDataType::Ascii, 6, 38) . pack('nnN', 272, TIFFDataType::Ascii, 4) . "def\0"
			. pack('N', 0) . "hello\0";
		$sound = TIFFDocument::scanStream(new TestRefusingStream($bytes, []));
		self::assertSame(['hello', 'def'], [$sound->getIfd(0)->getTagValue(271), $sound->getIfd(0)->getTagValue(272)]);
		self::assertSame([], $sound->getWarnings());

		foreach ([8 => 'the count of the directory', 10 => 'its table'] as $at => $what) {
			$scanned = TIFFDocument::scanStream(new TestRefusingStream($bytes, [$at]));
			self::assertSame([], $scanned->getIfds(), $what);
			self::assertSame(['IFD offset 8 is outside the data'], $scanned->getWarnings(), $what);
		}
		$scanned = TIFFDocument::scanStream(new TestRefusingStream($bytes, [38]));
		self::assertNull($scanned->getIfd(0)->getTag(271));
		self::assertSame('def', $scanned->getIfd(0)->getTagValue(272));
		self::assertSame(['tag 271 value at 38 runs past the data'], $scanned->getWarnings());
	}

	public function testAScannedThumbnailIsReadOnlyWhereItLiesInTheStreamAndMayBeHeld()
	{
		// An empty first directory, then the thumbnail's: where it lies and how long it is.
		$file = static fn (int $at, int $length, string $tail, int $type = TIFFDataType::ULong, int $lengthTag = 514): string => 'II*' . "\0" . pack('V', 8)
			. pack('v', 0) . pack('V', 14)
			. pack('v', 2) . pack('vvVV', 513, $type, 1, $at) . pack('vvVV', $lengthTag, 4, 1, $length) . pack('V', 0) . $tail;

		self::assertSame('THUMBNAIL', EXIF::scanStream(TestIOHelper::dataResource($file(44, 9, 'THUMBNAIL')))->getThumbnail());
		// One said to run past the stream, to have no length, to lie before the stream
		// begins or past its end, or stated with no length at all, is no thumbnail -- as
		// it is none to a whole read.
		$none = [
			'longer than the stream' => $file(44, 1000, 'THUMBNAIL'),
			'of no length' => $file(44, 0, 'THUMBNAIL'),
			'past the end' => $file(0x7FFFFFF0, 9, 'THUMBNAIL'),
			'before the start' => $file(0xFFFFFFFF, 9, 'THUMBNAIL', TIFFDataType::SLong),
			'with no length stated' => $file(44, 9, 'THUMBNAIL', TIFFDataType::ULong, 515),
		];
		foreach ($none as $what => $bytes) {
			self::assertNull(EXIF::scanStream(TestIOHelper::dataResource($bytes))->getThumbnail(), $what);
			self::assertNull(EXIF::fromTiffString($bytes)->getThumbnail(), $what);
		}
		self::assertNull(EXIF::scanStream(new TestRefusingStream($file(44, 9, 'THUMBNAIL'), [44]))->getThumbnail());

		// It is read whole and held, so its length is asked of the ceiling before a byte
		// of it is: the second directory of a long file can state any length there is.
		$limit = (string) ini_set('memory_limit', '-1');
		try {
			ImageFile::setMaxFileSize(64);
			$long = $file(44, 100, str_repeat('T', 100));
			try {
				EXIF::scanStream(TestIOHelper::dataResource($long));
				self::fail('a thumbnail of a hundred bytes was held under a ceiling of sixty-four');
			} catch (\UnexpectedValueException $e) {
				self::assertStringContainsString('may be read whole beside its picture data', $e->getMessage());
			}
			self::assertSame(str_repeat('T', 60), EXIF::scanStream(TestIOHelper::dataResource($file(44, 60, str_repeat('T', 60))))->getThumbnail());
		} finally {
			ImageFile::setMaxFileSize(null);
			ini_set('memory_limit', $limit);
		}
	}

	public function testScanSkipsAnUnknownDataType()
	{
		$bytes = "MM\x00\x2A\x00\x00\x00\x08"
			. "\x00\x02"
			. "\x01\x0F\x00\x63\x00\x00\x00\x04\x00\x00\x00\x00"    // tag 271, data type 99
			. "\x01\x10\x00\x02\x00\x00\x00\x04" . "def\0"
			. "\x00\x00\x00\x00";

		$scanned = TIFFDocument::scanStream(TestIOHelper::dataResource($bytes));
		self::assertNull($scanned->getIfd(0)->getTag(271));
		self::assertSame('def', $scanned->getIfd(0)->getTagValue(272));
		self::assertSame(['tag 271 has unknown data type 99'], $scanned->getWarnings());
	}

	public function testScanSkipsAValueAreaPastTheEnd()
	{
		// A 32-byte Ascii value declared at offset 0xFF00, far beyond the stream.
		$bytes = "MM\x00\x2A\x00\x00\x00\x08"
			. "\x00\x02"
			. "\x01\x0F\x00\x02\x00\x00\x00\x20\x00\x00\xFF\x00"
			. "\x01\x10\x00\x02\x00\x00\x00\x04" . "def\0"
			. "\x00\x00\x00\x00";

		$scanned = TIFFDocument::scanStream(TestIOHelper::dataResource($bytes));
		self::assertNull($scanned->getIfd(0)->getTag(271));
		self::assertSame('def', $scanned->getIfd(0)->getTagValue(272));
		self::assertSame(['tag 271 value at 65280 runs past the data'], $scanned->getWarnings());
	}
}

/**
 * A stream that raises when asked to seek to one of the positions it was given, though each
 * lies inside the length it reports: a source that stops giving what it said it held.
 */
class TestRefusingStream extends TestPsr7Stream
{
	/**
	 * @param string $data The bytes.
	 * @param int[] $refused The positions a seek to which fails.
	 */
	public function __construct(string $data, private array $refused)
	{
		parent::__construct($data);
	}

	public function seek(int $offset, int $whence = SEEK_SET): void
	{
		if ($whence === SEEK_SET && in_array($offset, $this->refused, true)) {
			throw new \RuntimeException("Cannot seek to $offset");
		}
		parent::seek($offset, $whence);
	}
}

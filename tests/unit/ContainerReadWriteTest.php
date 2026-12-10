<?php

use Belisoful\Image\AVIImage;
use Belisoful\Image\BMFFFile;
use Belisoful\Image\JXLImage;
use Belisoful\Image\ImageGraphicsLibraryInterface;
use Belisoful\Image\Meta\EXIF;
use Belisoful\Image\Meta\EXIFAudio;
use Belisoful\Image\Meta\IPTC;
use Belisoful\Image\Meta\IPTCTags;
use Belisoful\Image\Meta\XMP;
use Belisoful\Image\ImageChunk;
use Belisoful\Image\ImageFile;
use Belisoful\Image\ImageGraphics;
use Belisoful\Image\JPEGImage;
use Belisoful\Image\PhotoshopIRB;
use Belisoful\Image\PhotoshopResource;
use Belisoful\Image\PNGImage;
use Belisoful\Image\PrivacyCategory;
use Belisoful\Image\TIFF\TIFFDataType;
use Belisoful\Image\TIFFImage;
use Belisoful\Image\RIFFChunkType;
use Belisoful\Image\WebPImage;
use Belisoful\Image\GIFImage;
use Belisoful\Image\GIF\GIFBlockType;
use Belisoful\Image\GIF\GIFExtension;
use Belisoful\Image\GIF\GIFFrame;

/**
 * Every supported container reads AND writes each metadata carrier its format defines: a
 * setter must survive a compose-and-reparse cycle rather than being accepted and dropped.
 */
class ContainerReadWriteTest extends PHPUnit\Framework\TestCase
{
	private function gdImage(int $w = 6, int $h = 4): \GdImage
	{
		$image = imagecreatetruecolor($w, $h);
		imagefilledrectangle($image, 0, 0, $w - 1, $h - 1, imagecolorallocate($image, 10, 120, 200));
		return $image;
	}

	private function png(): string
	{
		ob_start();
		imagepng($this->gdImage());
		return (string) ob_get_clean();
	}

	private function webp(): string
	{
		if (!function_exists('imagewebp')) {
			self::markTestSkipped('GD lacks WebP support.');
		}
		ob_start();
		imagewebp($this->gdImage());
		return (string) ob_get_clean();
	}

	private function exif(string $artist = 'A. Photographer'): EXIF
	{
		$exif = new EXIF();
		$exif->setSignature('');
		$exif->setValueByName('Artist', $artist);
		return $exif;
	}

	private function iptc(string $title = 'A Title'): IPTC
	{
		$iptc = new IPTC();
		$iptc[IPTCTags::ObjectName] = $title;
		$iptc[IPTCTags::Keywords] = ['alpha', 'beta'];
		return $iptc;
	}

	private function xmp(): XMP
	{
		$xmp = XMP::blank();
		$xmp->setProperty(XMP::NS_DC, 'title', 'Container test');
		return $xmp;
	}

	//
	// ─── The regression this suite exists for ────────────────────────────────
	//

	public function testEveryContainerPersistsWhatItAccepts()
	{
		TestExtensions::requireZlib();
		$profile = ICCProfileBuilder::sRgb();
		$cases = [
			'JPEG' => [JPEGImage::class, $this->jpeg()],
			'PNG' => [PNGImage::class, $this->png()],
			'TIFF' => [TIFFImage::class, TIFFImage::fromImage($this->gdImage())->toBinary()],
		];
		foreach ($cases as $name => [$class, $bytes]) {
			$file = $class::fromString($bytes);
			$file->setICCProfile($profile);
			$file->setIPTC($this->iptc("$name title"));

			$round = $class::fromString($file->toBinary());
			self::assertSame(bin2hex($profile), bin2hex((string) $round->getICCProfile()), "$name ICC profile");
			self::assertSame("$name title", $round->getIPTC()[IPTCTags::ObjectName], "$name IPTC");
			self::assertTrue($round->hasICCProfile(), "$name hasICCProfile");
			self::assertTrue($round->hasIPTC(), "$name hasIPTC");
		}
	}

	/**
	 * The other half of the matrix: a carrier the format has no home for must be **refused**,
	 * not accepted and dropped.  Clearing is always allowed, and a refusal must leave the file
	 * as it was rather than half-written.  WebP is proved on its own below, because its fixture
	 * needs GD's optional WebP support and a skip here would take the other containers with it.
	 */
	public function testEveryContainerRefusesTheCarriersItHasNoHomeFor()
	{
		$cases = [
			'GIF' => [GIFImage::class, fn (): string => $this->gif(), ['IPTC']],
			'AVI' => [AVIImage::class, fn (): string => ContainerFixtures::avi(), ['EXIF', 'ICCProfile', 'IPTC']],
			'BMFF' => [BMFFFile::class, fn (): string => ContainerFixtures::heif(), ['IPTC']],
			'JXL' => [JXLImage::class, fn (): string => ContainerFixtures::jxl(), ['ICCProfile', 'IPTC']],
			'WAVE' => [EXIFAudio::class, fn (): string => ContainerFixtures::wave(), ['EXIF', 'ICCProfile', 'IPTC']],
		];
		foreach ($cases as $name => [$class, $bytes, $missing]) {
			foreach ($missing as $carrier) {
				$file = $class::fromString($bytes());
				self::assertNull($file->{"get$carrier"}(), "$name get$carrier");
				self::assertFalse($file->{"has$carrier"}(), "$name has$carrier");
				$file->{"set$carrier"}(null);       // dropping what is not there is always fine

				try {
					$file->{"set$carrier"}($this->carrierValue($carrier));
					self::fail("$name::set$carrier() must throw rather than drop the data");
				} catch (\RuntimeException) {
				}
				self::assertNull(
					$class::fromString($file->toBinary())->{"get$carrier"}(),
					"$name wrote $carrier despite refusing it",
				);
			}
		}
	}

	/** A value of the kind the named carrier's setter takes. */
	private function carrierValue(string $carrier): EXIF|IPTC|string
	{
		return match ($carrier) {
			'EXIF' => $this->exif(),
			'IPTC' => $this->iptc(),
			'ICCProfile' => ICCProfileBuilder::sRgb(),
		};
	}

	/**
	 * A file of every container that carries a packet, holding one that names its author.
	 * @return array<string, array{0: class-string<ImageFile>, 1: string}> By container: the
	 *   class that counts its parses, and the bytes.
	 */
	private function filesWithAPacket(): array
	{
		$xmp = $this->xmp();
		$xmp->setProperty(XMP::NS_DC, 'creator', 'SECRET-creator');
		$cases = [
			'JPEG' => [TCountedXmpJpeg::class, $this->jpeg()],
			'PNG' => [TCountedXmpPng::class, $this->png()],
			'GIF' => [TCountedXmpGif::class, $this->gif()],
			'TIFF' => [TCountedXmpTiff::class, TIFFImage::fromImage($this->gdImage())->toBinary()],
			'AVI' => [TCountedXmpAvi::class, ContainerFixtures::avi()],
			'HEIF' => [TCountedXmpBmff::class, ContainerFixtures::heif()],
			'movie' => [TCountedXmpBmff::class, ContainerFixtures::movie()],
			'JPEG XL' => [TCountedXmpJxl::class, ContainerFixtures::jxl()],
		];
		if (function_exists('imagewebp')) {
			$cases['WebP'] = [TCountedXmpWebp::class, $this->webp()];
		}
		foreach ($cases as $name => [$class, $bytes]) {
			$file = $class::fromString($bytes);
			$file->setXMP($xmp);
			$cases[$name][1] = $file->toBinary();
		}
		return $cases;
	}

	public function testEveryContainerParsesItsPacketOnceUntilItChanges()
	{
		// The packet was parsed again by every call that asked for it: nine times for a
		// report, a scrub, a report and three questions, two of them for each report and
		// each scrub alone.  Now it is parsed once for the packet the file was read with
		// and once for the one the scrub wrote.
		$parsed = [];
		$left = [];
		foreach ($this->filesWithAPacket() as $name => [$class, $bytes]) {
			$file = $class::fromString($bytes);
			TCountedXmp::$parsed = 0;
			$file->getUnreadData();
			$file->clearPrivateData(PrivacyCategory::Author);
			$file->getUnreadData();
			$file->hasXMP();
			$file->getXMP();
			$file->getXMP();
			$parsed[$name] = TCountedXmp::$parsed;
			$left[$name] = [$file->getXMP()?->getLangAltValue(XMP::NS_DC, 'title'), str_contains((string) $file->getXmpText(), 'SECRET')];
		}
		self::assertSame(array_fill_keys(array_keys($parsed), 2), $parsed);
		self::assertSame(array_fill_keys(array_keys($left), ['Container test', false]), $left);
	}

	public function testAPacketGivenOutIsACopyOfItsOwn()
	{
		// Each call gives a packet of its own, as it did when each call parsed the text: a
		// change made to one is in the file, and in what the next call gives, once it is
		// set, and not before -- nor after, made to the object that was set.
		$seen = [];
		foreach ($this->filesWithAPacket() as $name => [$class, $bytes]) {
			$file = $class::fromString($bytes);
			$text = $file->getXmpText();
			$first = $file->getXMP();
			$first->setProperty(XMP::NS_DC, 'title', 'Changed');
			$unset = [$first !== $file->getXMP(), $file->getXMP()->getLangAltValue(XMP::NS_DC, 'title'), $file->getXmpText() === $text];
			$file->setXMP($first);
			$first->setProperty(XMP::NS_DC, 'title', 'Changed again');
			$set = [$file->getXMP() !== $first, $file->getXMP()->getLangAltValue(XMP::NS_DC, 'title')];
			// A copy holds a document of its own.
			$copy = clone $first;
			$copy->setProperty(XMP::NS_DC, 'title', 'Copied');
			$seen[$name] = [$unset, $set, $first->getLangAltValue(XMP::NS_DC, 'title')];
		}
		$expected = [[true, 'Container test', true], [true, 'Changed'], 'Changed again'];
		self::assertSame(array_fill_keys(array_keys($seen), $expected), $seen);
	}

	private function jpeg(): string
	{
		ob_start();
		imagejpeg($this->gdImage());
		return (string) ob_get_clean();
	}

	//
	// ─── IPTC as another writer left it ──────────────────────────────────────
	//

	/**
	 * Datasets nothing like the library's own writing of them: out of the order of their
	 * ids, a repeated one split by another, a name longer than its dataset allows.
	 */
	private function foreignIptc(): string
	{
		return "\x1C\x02\x78\x00\x07caption"
			. "\x1C\x02\x19\x00\x03one"
			. "\x1C\x02\x05\x00\x46" . str_repeat('n', 70)
			. "\x1C\x02\x19\x00\x03two";
	}

	private function foreignIrb(): PhotoshopIRB
	{
		$irb = new PhotoshopIRB();
		$irb->setResource(new PhotoshopResource(PhotoshopResource::IptcNaa, $this->foreignIptc(), 'named'));
		return $irb;
	}

	public function testARoundTripLeavesTheIptcOfAJpegOrPngByteForByte()
	{
		TestExtensions::requireZlib();
		// The block as Photoshop writes it into a JPEG: an APP13 segment after the SOI marker.
		$payload = "Photoshop 3.0\0" . $this->foreignIrb()->toBinary();
		$jpeg = $this->jpeg();
		$jpeg = substr($jpeg, 0, 2) . "\xFF\xED" . pack('n', strlen($payload) + 2) . $payload . substr($jpeg, 2);
		$png = PNGImage::fromString($this->png());
		$png->setPhotoshopIRB($this->foreignIrb());

		foreach ([JPEGImage::class => $jpeg, PNGImage::class => $png->toBinary()] as $class => $bytes) {
			// One pass through the library settles the layout; the next must change nothing.
			$file = $class::fromString($bytes)->toBinary();

			// Read, looked at, and written: the same file.
			$read = $class::fromString($file);
			self::assertSame(['one', 'two'], $read->getIPTC()[IPTCTags::Keywords], $class);
			self::assertSame(bin2hex($file), bin2hex($read->toBinary()), $class);
			self::assertSame('named', $read->getPhotoshopIRB()->getResource(PhotoshopResource::IptcNaa)->getName(), $class);

			// Set back as it was read: still the same file.
			$read->setIPTC($read->getIPTC());
			self::assertSame(bin2hex($file), bin2hex($read->toBinary()), $class);

			// An edit is written, in the order the file had.
			$iptc = $read->getIPTC();
			$iptc[IPTCTags::CaptionAbstract] = 'edited';
			$read->setIPTC($iptc);
			$edited = $class::fromString($read->toBinary())->getIPTC();
			self::assertSame('edited', $edited[IPTCTags::CaptionAbstract], $class);
			self::assertSame([IPTCTags::CaptionAbstract, IPTCTags::Keywords, IPTCTags::ObjectName], $edited->getKeys(), $class);
		}
	}

	/**
	 * A TIFF holding the foreign IPTC in tag 33723 under a type, in its Photoshop
	 * resources, or both.
	 * @param ?int $tagType
	 * @param bool $inResources
	 */
	private function tiffWithForeignIptc(?int $tagType, bool $inResources): string
	{
		$exif = $this->exif();
		$exif->getIfd0()->setTagValues(TIFFImage::WidthTag, TIFFDataType::ULong, [6]);
		$exif->getIfd0()->setTagValues(TIFFImage::HeightTag, TIFFDataType::ULong, [4]);
		if ($tagType !== null) {
			$exif->getIfd0()->setTagValues(EXIF::IptcTag, $tagType, $tagType === TIFFDataType::UByte ? array_map('ord', str_split($this->foreignIptc())) : $this->foreignIptc());
		}
		if ($inResources) {
			$exif->setIRB($this->foreignIrb());
		}
		return $exif->getTiff()->toBinary();
	}

	public function testARoundTripLeavesTheIptcOfATiffWhereAndAsItWas()
	{
		$undefined = TIFFDataType::Undefined;
		$byte = TIFFDataType::UByte;
		$homes = [
			'the tag, as UNDEFINED' => [$undefined, false],
			'the tag, as BYTE' => [$byte, false],
			'the Photoshop resources alone' => [null, true],
			'the tag and the Photoshop resources' => [$undefined, true],
		];
		foreach ($homes as $what => [$tagType, $inResources]) {
			// One pass through the library settles the layout; the next must change nothing.
			$file = TIFFImage::fromString($this->tiffWithForeignIptc($tagType, $inResources))->toBinary();
			$read = TIFFImage::fromString($file);
			self::assertSame(['one', 'two'], $read->getIPTC()[IPTCTags::Keywords], $what);
			self::assertSame(bin2hex($file), bin2hex($read->toBinary()), $what);

			$tag = $read->getEXIF()->getIfd0()->getTag(EXIF::IptcTag);
			self::assertSame($tagType, $tag?->getType(), "$what: no tag is added and none changes its type");
			self::assertSame($inResources ? 'named' : null, $read->getPhotoshopIRB()?->getResource(PhotoshopResource::IptcNaa)->getName(), $what);

			// Set back as it was read, and written to a stream: still the same file.
			$read->setIPTC($read->getIPTC());
			$target = TestIOHelper::memoryResource();
			$read->streamTo($target);
			self::assertSame(bin2hex($file), bin2hex(TestIOHelper::contents($target)), $what);
		}
	}

	public function testAChangedIptcIsWrittenToEveryHomeATiffKeepsItIn()
	{
		$undefined = TIFFDataType::Undefined;
		foreach (['the tag' => [$undefined, false], 'the Photoshop resources' => [null, true], 'both' => [$undefined, true]] as $what => [$tagType, $inResources]) {
			$tiff = TIFFImage::fromString($this->tiffWithForeignIptc($tagType, $inResources));
			$iptc = $tiff->getIPTC();
			$iptc[IPTCTags::CaptionAbstract] = 'edited';
			$tiff->setIPTC($iptc);

			$read = TIFFImage::fromString($tiff->toBinary());
			$tag = $read->getEXIF()->getIfd0()->getTag(EXIF::IptcTag);
			self::assertSame(TIFFDataType::ULong, $tag->getType(), "$what: a written tag is LONG");
			self::assertSame('edited', $read->getEXIF()->getIPTC()[IPTCTags::CaptionAbstract], $what);
			self::assertSame($inResources ? 'edited' : null, $read->getPhotoshopIRB()?->getIPTC()[IPTCTags::CaptionAbstract], "$what: the two never disagree");
			self::assertSame([IPTCTags::CaptionAbstract, IPTCTags::Keywords, IPTCTags::ObjectName], $read->getIPTC()->getKeys(), $what);

			// Composing twice writes it once.
			self::assertSame(bin2hex($tiff->toBinary()), bin2hex($tiff->toBinary()), $what);

			// Dropped, it is gone from both.
			$read->setIPTC(null);
			$dropped = TIFFImage::fromString($read->toBinary());
			self::assertNull($dropped->getIPTC(), $what);
			self::assertNull($dropped->getEXIF()->getIfd0()->getTag(EXIF::IptcTag), $what);
			self::assertNull($dropped->getPhotoshopIRB()?->getResource(PhotoshopResource::IptcNaa), $what);
		}
	}

	//
	// ─── JPEG ────────────────────────────────────────────────────────────────
	//

	public function testJpegRasterRoundTripKeepsEveryCarrier()
	{
		$profile = ICCProfileBuilder::sRgb();
		$jpeg = JPEGImage::fromString($this->jpeg());
		$jpeg->setEXIF($this->exif());
		$jpeg->setIPTC($this->iptc('JPEG title'));
		$jpeg->setICCProfile($profile);
		$jpeg->setXMP($this->xmp());
		$jpeg->setComment('a comment');

		$loaded = JPEGImage::fromString($jpeg->toBinary());
		$image = $loaded->getImage();
		self::assertInstanceOf(\GdImage::class, $image);
		self::assertSame([6, 4], ImageGraphics::getSize($image));

		$loaded->setImage(ImageGraphics::resampled($image, 12, 8), 90);
		$round = JPEGImage::fromString($loaded->toBinary());

		self::assertSame([12, 8], [$round->getWidth(), $round->getHeight()]);
		self::assertSame('A. Photographer', $round->getEXIF()?->getValueByName('Artist'));
		self::assertSame('JPEG title', $round->getIPTC()[IPTCTags::ObjectName]);
		self::assertSame(bin2hex($profile), bin2hex((string) $round->getICCProfile()));
		self::assertSame('Container test', $round->getXMP()?->getLangAltValue(XMP::NS_DC, 'title'));
		// The comment lives as a raw segment rather than a parsed carrier: the frame swap
		// must keep those too.
		self::assertSame('a comment', $round->getComment());

		// And the result is a JPEG a decoder accepts.
		$size = getimagesizefromstring($round->toBinary());
		self::assertSame([12, 8], [$size[0], $size[1]]);
	}

	public function testJpegSetImageKeepsUnmodelledSegments()
	{
		// An application segment this class does not model is preserved; replacing the
		// pixels must not drop it.  (Adobe's own APP14 is the one that goes: it says how
		// the colors of the old scan were stored.)
		$jpeg = JPEGImage::fromString($this->jpeg());
		$vendor = "Vendor\x00d\x80\x00\x00\x00\x00\x00";
		$segments = $jpeg->getSegments();
		$reflection = new ReflectionMethod(JPEGImage::class, 'addSegment');
		$reflection->invoke($jpeg, 0xEE, 'raw', $vendor);
		self::assertCount(count($segments) + 1, $jpeg->getSegments());

		$jpeg->setImage($jpeg->getImage(), 85);
		$markers = array_column($jpeg->getSegments(), 'marker');
		self::assertContains(0xEE, $markers);
		self::assertSame($vendor, $jpeg->getSegments()[array_search(0xEE, $markers, true)]['payload']);
	}

	public function testJpegFromImage()
	{
		$jpeg = JPEGImage::fromImage($this->gdImage(9, 7), 80);
		self::assertSame('JPEG', $jpeg->getFormat());
		self::assertSame([9, 7], [$jpeg->getWidth(), $jpeg->getHeight()]);
	}

	//
	// ─── PNG ─────────────────────────────────────────────────────────────────
	//

	public function testPngCarriersRoundTrip()
	{
		TestExtensions::requireZlib();
		$profile = ICCProfileBuilder::sRgb();
		$png = PNGImage::fromString($this->png());
		$png->setICCProfile($profile);
		$png->setEXIF($this->exif());
		$png->setIPTC($this->iptc('PNG title'));
		$png->setXMP($this->xmp());

		$round = PNGImage::fromString($png->toBinary());
		self::assertSame(bin2hex($profile), bin2hex((string) $round->getICCProfile()));
		self::assertSame('A. Photographer', $round->getEXIF()?->getValueByName('Artist'));
		self::assertSame('PNG title', $round->getIPTC()[IPTCTags::ObjectName]);
		self::assertSame(['alpha', 'beta'], $round->getIPTC()[IPTCTags::Keywords]);
		self::assertSame('Container test', $round->getXMP()?->getLangAltValue(XMP::NS_DC, 'title'));
		self::assertInstanceOf(PhotoshopIRB::class, $round->getPhotoshopIRB());

		// The chunk order the specification requires, and a file GD still reads.
		self::assertSame(
			['IHDR', 'iCCP', 'pHYs', 'eXIf', 'zTXt', 'iTXt', 'IDAT', 'IEND'],
			array_map(fn (ImageChunk $c): string => $c->getType(), $round->getChunks()),
		);
		self::assertInstanceOf(\GdImage::class, @imagecreatefromstring($round->toBinary()));
	}

	public function testPngCarriersAreRemovable()
	{
		TestExtensions::requireZlib();
		$png = PNGImage::fromString($this->png());
		$png->setICCProfile(ICCProfileBuilder::sRgb());
		$png->setEXIF($this->exif());
		$png->setIPTC($this->iptc());
		$png->setXMP($this->xmp());

		$png->setICCProfile(null);
		$png->setEXIF(null);
		$png->setIPTC(null);
		$png->setXMP(null);

		$round = PNGImage::fromString($png->toBinary());
		self::assertNull($round->getICCProfile());
		self::assertNull($round->getEXIF());
		self::assertNull($round->getIPTC());
		self::assertNull($round->getXMP());
		self::assertNull($round->getPhotoshopIRB());
		self::assertFalse($round->hasICCProfile());
		self::assertFalse($round->hasIPTC());
		self::assertSame(
			['IHDR', 'pHYs', 'IDAT', 'IEND'],
			array_map(fn (ImageChunk $c): string => $c->getType(), $round->getChunks()),
		);
	}

	public function testAResourceBlockThatHoldsNothingIsNoCarrier()
	{
		TestExtensions::requireZlib();
		// The software that wrote the file is all the block holds: a scrub empties it, and
		// written as a field or a chunk of no bytes it read as a block that did not parse,
		// which the next scrub had to remove.
		$irb = new PhotoshopIRB();
		$irb->setResource(new PhotoshopResource(PhotoshopResource::VersionInfo, "\0\0\0\1\1\0\0\0\0\0\0\0\0\0\0\0\1"));
		$exif = $this->exif();
		$exif->getIfd0()->setTagValues(TIFFImage::WidthTag, TIFFDataType::ULong, [6]);
		$exif->getIfd0()->setTagValues(TIFFImage::HeightTag, TIFFDataType::ULong, [4]);
		$exif->setIRB($irb);
		$png = PNGImage::fromString($this->png());
		$png->setPhotoshopIRB($irb);
		$counts = [];
		foreach ([TIFFImage::class => $exif->getTiff()->toBinary(), PNGImage::class => $png->toBinary()] as $class => $bytes) {
			$file = $class::fromString($bytes);
			$counts[$class] = $file->clearPrivateData();
			$read = $class::fromString($file->toBinary());
			self::assertNull($read->getPhotoshopIRB(), $class);
			self::assertSame([], $read->getUnreadData(), $class);
			self::assertSame(0, $read->clearPrivateData(), $class);
		}
		self::assertSame([TIFFImage::class => 2, PNGImage::class => 1], $counts);

		// Set as it is, it is no carrier either.
		$png->setPhotoshopIRB(new PhotoshopIRB());
		self::assertSame(['IHDR', 'pHYs', 'IDAT', 'IEND'], array_map(fn (ImageChunk $c): string => $c->getType(), $png->getChunks()));
		$exif->setIRB(new PhotoshopIRB());
		self::assertNull($exif->getIfd0()->getTag(EXIF::IrbTag));
	}

	public function testPngChunkMutatorsKeepTheNormativeOrder()
	{
		$png = PNGImage::fromString($this->png());

		// Each of these belongs before IDAT, wherever it is set from.
		$png->setChunk(new ImageChunk('gAMA', 4, 0, pack('N', 45455)));
		$png->setChunk(new ImageChunk('sRGB', 1, 0, "\x00"));
		$png->addChunk(new ImageChunk('tEXt', 0, 0, "Comment\x00first"));
		$png->addChunk(new ImageChunk('tEXt', 0, 0, "Author\x00second"));
		// An unknown ancillary type is legal anywhere, so it lands before IEND.
		$png->setChunk(new ImageChunk('prVt', 2, 0, 'hi'));

		$types = array_map(fn (ImageChunk $c): string => $c->getType(), $png->getChunks());
		self::assertSame(['IHDR', 'gAMA', 'sRGB', 'pHYs', 'tEXt', 'tEXt', 'IDAT', 'prVt', 'IEND'], $types);

		// Replacing is in place; the second call must not append a duplicate.
		$png->setChunk(new ImageChunk('gAMA', 4, 0, pack('N', 100000)));
		self::assertSame(1, count(array_filter($png->getChunks(), fn ($c) => $c->getType() === 'gAMA')));
		self::assertSame(pack('N', 100000), $png->getChunk('gAMA')?->getData());

		self::assertTrue($png->removeChunk('tEXt'));
		self::assertFalse($png->removeChunk('tEXt'));
		self::assertNull($png->getChunk('tEXt'));

		// The composed file re-reads, so the ordering is really valid.
		self::assertInstanceOf(PNGImage::class, PNGImage::fromString($png->toBinary()));
	}

	public function testPngSetChunksWholesale()
	{
		$png = PNGImage::fromString($this->png());
		$chunks = $png->getChunks();
		$png->setChunks(array_reverse(array_reverse($chunks)));
		self::assertCount(count($chunks), $png->getChunks());

		self::expectException(\InvalidArgumentException::class);
		$png->setChunks(['not a chunk']);
	}

	public function testPngRasterRoundTripCarriesMetadata()
	{
		TestExtensions::requireZlib();
		$profile = ICCProfileBuilder::sRgb();
		$png = PNGImage::fromString($this->png());
		$png->setICCProfile($profile);
		$png->setEXIF($this->exif());
		$png->setXMP($this->xmp());

		$image = $png->getImage();
		self::assertInstanceOf(\GdImage::class, $image);
		self::assertSame([6, 4], ImageGraphics::getSize($image));

		$png->setImage(ImageGraphics::resampled($image, 12, 8));
		$round = PNGImage::fromString($png->toBinary());
		self::assertSame(12, $round->getWidth());
		self::assertSame(8, $round->getHeight());
		self::assertSame(bin2hex($profile), bin2hex((string) $round->getICCProfile()));
		self::assertSame('A. Photographer', $round->getEXIF()?->getValueByName('Artist'));
		self::assertNotNull($round->getXMP());

		// Single-instance chunks must not double up when the encoder writes its own.
		$types = array_map(fn (ImageChunk $c): string => $c->getType(), $round->getChunks());
		self::assertSame(count($types), count(array_unique(array_diff($types, ['IDAT', 'tEXt', 'zTXt', 'iTXt']))) + count(array_intersect($types, ['IDAT', 'tEXt', 'zTXt', 'iTXt'])));
	}

	public function testPngFromImage()
	{
		$png = PNGImage::fromImage($this->gdImage(9, 7));
		self::assertSame('PNG', $png->getFormat());
		self::assertSame([9, 7], [$png->getWidth(), $png->getHeight()]);
		self::assertSame('IHDR', $png->getChunks()[0]->getType());
	}

	public function testPngReadsForeignRawProfileForms()
	{
		TestExtensions::requireZlib();
		// A bare IIM block under the other keyword other writers use, and hexadecimal
		// broken across lines with stray whitespace, both decode.
		$png = PNGImage::fromString($this->png());
		$iim = $this->iptc('From a bare block')->toBinary(false);
		$text = "\niptc\n" . sprintf('%8d', strlen($iim)) . "\n" . chunk_split(bin2hex($iim), 40, "\n");
		$payload = PNGImage::IptcKeyword . "\x00" . $text;
		$png->addChunk(new ImageChunk('tEXt', strlen($payload), 0, $payload));

		$round = PNGImage::fromString($png->toBinary());
		self::assertSame('From a bare block', $round->getIPTC()[IPTCTags::ObjectName]);

		// Setting IPTC writes it where it was read, as the bare block it was.
		$round->setIPTC($this->iptc('Still bare'));
		$again = PNGImage::fromString($round->toBinary());
		self::assertSame('Still bare', $again->getIPTC()[IPTCTags::ObjectName]);
		self::assertNull($again->getPhotoshopIRB());
		self::assertStringContainsString(PNGImage::IptcKeyword . "\x00\niptc\n", $again->toBinary());
		// A block set beside it is written under its own keyword, and the set it holds is the file's.
		$irb = new PhotoshopIRB();
		$irb->setIPTC($this->iptc('Now in the IRB'));
		$again->setPhotoshopIRB($irb);
		$again = PNGImage::fromString($again->toBinary());
		self::assertSame('Now in the IRB', $again->getIPTC()[IPTCTags::ObjectName]);
		self::assertInstanceOf(PhotoshopIRB::class, $again->getPhotoshopIRB());
	}

	public function testPngIgnoresMalformedRawProfiles()
	{
		$png = PNGImage::fromString($this->png());
		foreach (['no newlines at all', "\nonly\ntwo", "\n8bim\n4\nnot hexadecimal!", "\n8bim\n1\nABC"] as $i => $text) {
			$payload = PNGImage::IrbKeyword . "\x00" . $text;
			$fresh = PNGImage::fromString($this->png());
			$fresh->addChunk(new ImageChunk('tEXt', strlen($payload), 0, $payload));
			self::assertNull($fresh->getPhotoshopIRB(), "case $i");
			self::assertNull($fresh->getIPTC(), "case $i");
		}
	}

	public function testPngRasterSettersRefuseAnImageTheirLibraryCannotWrite()
	{
		if (!extension_loaded('imagick')) {
			self::markTestSkipped('ext-imagick is not loaded.');
		}
		// An empty Imagick has no PNG bytes to give: the chunk model must not be replaced
		// with nothing, so both the setter and the factory refuse it.
		$png = PNGImage::fromString($this->png());
		$before = $png->toBinary();
		try {
			$png->setImage(new Imagick());
			self::fail('an unwritable image was accepted');
		} catch (\RuntimeException $e) {
		}
		self::assertSame(bin2hex($before), bin2hex($png->toBinary()));

		self::expectException(\RuntimeException::class);
		PNGImage::fromImage(new Imagick());
	}

	public function testPngDroppingIptcFromAFileThatHasNoneChangesNothing()
	{
		$png = PNGImage::fromString($this->png());
		$before = $png->toBinary();
		$png->setIPTC(null);
		self::assertNull($png->getIPTC());
		self::assertNull($png->getPhotoshopIRB());
		// No empty 8BIM block is minted just to hold the absence.
		self::assertSame(bin2hex($before), bin2hex($png->toBinary()));
	}

	public function testPngAppendsAChunkWhenTheEndMarkerIsMissing()
	{
		// A type outside the normative order belongs before IEND; with no IEND to sit
		// before, it goes last instead of being dropped.
		$png = PNGImage::fromString($this->png());
		self::assertTrue($png->removeChunk('IEND'));
		$png->addChunk(new ImageChunk('prVt', 2, 0, 'hi'));

		$types = array_map(fn (ImageChunk $c): string => $c->getType(), $png->getChunks());
		self::assertSame('prVt', end($types));
		self::assertSame('hi', $png->getChunk('prVt')?->getData());

		// Restoring the end marker puts it back after the private chunk, and the file reads.
		$png->addChunk(new ImageChunk('IEND', 0, 0, ''));
		$round = PNGImage::fromString($png->toBinary());
		self::assertSame(
			['IHDR', 'pHYs', 'IDAT', 'prVt', 'IEND'],
			array_map(fn (ImageChunk $c): string => $c->getType(), $round->getChunks()),
		);
	}

	public function testPngReadsACompressedITxtPacketAndSkipsMalformedOnes()
	{
		TestExtensions::requireZlib();
		$packet = $this->xmp()->toPacketText();
		// iTXt: keyword, NUL, compression flag and method, language tag, translated
		// keyword, then the text — deflated when the flag is 1.
		$png = PNGImage::fromString($this->png());
		$payload = PNGImage::XmpKeyword . "\x00" . "\x01\x00" . "\x00" . "\x00" . gzcompress($packet);
		$png->setChunk(new ImageChunk('iTXt', strlen($payload), 0, $payload));
		self::assertSame($packet, $png->getXmpText());
		self::assertSame('Container test', $png->getXMP()?->getLangAltValue(XMP::NS_DC, 'title'));

		// A compression flag with data that is not deflated reads as absent, not as noise.
		$bad = PNGImage::XmpKeyword . "\x00" . "\x01\x00" . "\x00" . "\x00" . 'not deflated';
		$png->setChunk(new ImageChunk('iTXt', strlen($bad), 0, $bad));
		self::assertNull($png->getXmpText());

		// So do payloads missing the language tag or the translated keyword terminators.
		foreach (["\x00\x00", "\x00\x00en\x00"] as $i => $rest) {
			$fresh = PNGImage::fromString($this->png());
			$truncated = PNGImage::XmpKeyword . "\x00" . $rest;
			$fresh->setChunk(new ImageChunk('iTXt', strlen($truncated), 0, $truncated));
			self::assertNull($fresh->getXmpText(), "case $i");
			self::assertNull($fresh->getXMP(), "case $i");
		}

		// A malformed chunk does not hide a well-formed one written after it.
		$fresh = PNGImage::fromString($this->png());
		$truncated = PNGImage::XmpKeyword . "\x00" . "\x00\x00";
		$fresh->addChunk(new ImageChunk('iTXt', strlen($truncated), 0, $truncated));
		$fresh->addChunk(new ImageChunk('iTXt', strlen($payload), 0, $payload));
		self::assertSame($packet, $fresh->getXmpText());
	}

	public function testPngIgnoresAnUndecodableICCOrExifChunk()
	{
		$png = PNGImage::fromString($this->png());
		$png->setChunk(new ImageChunk('iCCP', 8, 0, "name\x00\x00garbage"));
		$png->setChunk(new ImageChunk('eXIf', 4, 0, 'junk'));
		self::assertNull($png->getICCProfile());
		self::assertNull($png->getEXIF());

		// A payload without the name terminator, and an empty one.
		$png->setChunk(new ImageChunk('iCCP', 4, 0, 'name'));
		self::assertNull($png->getICCProfile());
		$png->setChunk(new ImageChunk('eXIf', 0, 0, ''));
		self::assertNull($png->getEXIF());
	}

	public function testPngTextThatIsNotTheCarrierItClaimsReadsAsAbsent()
	{
		// The chunk is well formed and its text decodes; what it holds is not a packet.
		$png = PNGImage::fromString($this->png());
		$png->setXmpText('this is not an XMP packet');
		self::assertSame('this is not an XMP packet', $png->getXmpText());
		self::assertNull($png->getXMP());

		// The same for a raw profile whose hexadecimal decodes to bytes that are not IIM:
		// the profile is read, the record set is not, and the two must not be confused.
		$iim = $this->iptc('A real record set')->toBinary(false);
		foreach (['not IIM' => "\x00\x01\x02\x03", 'IIM' => $iim] as $label => $bytes) {
			$text = "\niptc\n" . sprintf('%8d', strlen($bytes)) . "\n" . chunk_split(bin2hex($bytes), 72, "\n");
			$payload = PNGImage::IptcKeyword . "\x00" . $text;
			$fresh = PNGImage::fromString($this->png());
			$fresh->addChunk(new ImageChunk('tEXt', strlen($payload), 0, $payload));
			if ($label === 'IIM') {
				self::assertSame('A real record set', $fresh->getIPTC()[IPTCTags::ObjectName]);
			} else {
				self::assertNull($fresh->getIPTC(), $label);
			}
		}
	}

	public function testPngUninflatableCompressedTextReadsAsAbsent()
	{
		TestExtensions::requireZlib();
		// A zTXt chunk holds one compression-method byte and then deflated bytes; when
		// those do not inflate the carrier is absent, not partially read.
		$png = PNGImage::fromString($this->png());
		$broken = PNGImage::IrbKeyword . "\x00" . "\x00" . 'not deflated at all';
		$png->addChunk(new ImageChunk('zTXt', strlen($broken), 0, $broken));
		self::assertNull($png->getPhotoshopIRB());
		self::assertNull($png->getIPTC());
		self::assertFalse($png->hasIPTC());

		// The same keyword, properly deflated, reads — so it is the inflation that failed.
		$png->setIPTC($this->iptc('Deflated'));
		self::assertSame('Deflated', $png->getIPTC()[IPTCTags::ObjectName]);
	}

	public function testPngEmptyOrCutShortXmpTextReadsAsAbsent()
	{
		// An iTXt chunk with the XMP keyword and no packet behind it: an empty text, and a
		// payload cut off before or inside its two flag bytes.  Each reads as absent, and
		// a scrub by category, which asks every carrier, passes over it.  One whose text
		// cannot be got at all is a carrier that was not read, which a scrub of everything
		// removes whole.
		$cases = ['empty text' => ["\x00\x00" . "\x00" . "\x00", 0], 'no flag bytes' => ['', 1], 'one flag byte' => ["\x00", 1]];
		foreach ($cases as $label => [$rest, $unread]) {
			$png = PNGImage::fromString($this->png());
			$payload = PNGImage::XmpKeyword . "\x00" . $rest;
			$png->setChunk(new ImageChunk('iTXt', strlen($payload), 0, $payload));
			self::assertNull($png->getXMP(), $label);
			self::assertSame(0, $png->clearPrivateData(PrivacyCategory::All & ~PrivacyCategory::Unread), $label);
			self::assertCount($unread, $png->getUnreadData(), $label);
			self::assertSame($unread, $png->clearPrivateData(), $label);
			self::assertSame([], $png->getUnreadData(), $label);
		}
	}

	public function testPngCompressedChunksInflateOnlyUpToTheCeiling()
	{
		TestExtensions::requireZlib();
		// Each of the three compressed carriers inflates past the probe's 1 KiB ceiling:
		// the stock class reads them, the probe reads them as absent rather than
		// allocating whatever the stream asks for.
		$profile = str_repeat("\x00", 4096);
		$packet = str_repeat('x', 4096);
		$png = PNGImage::fromString($this->png());
		$png->setICCProfile($profile);                                  // iCCP
		$iptc = $this->iptc('Big');
		$iptc[IPTCTags::CaptionAbstract] = str_repeat('A', 600);
		$png->setIPTC($iptc);                                           // zTXt, as hexadecimal
		$payload = PNGImage::XmpKeyword . "\x00" . "\x01\x00" . "\x00" . "\x00" . gzcompress($packet);
		$png->addChunk(new ImageChunk('iTXt', strlen($payload), 0, $payload));
		$bytes = $png->toBinary();
		self::assertLessThan(1024, strlen($bytes), 'the file itself is small');

		$full = PNGImage::fromString($bytes);
		self::assertSame($profile, $full->getICCProfile());
		self::assertSame(str_repeat('A', 600), $full->getIPTC()[IPTCTags::CaptionAbstract]);
		self::assertSame($packet, $full->getXmpText());

		$capped = TSmallInflatePNG::fromString($bytes);
		self::assertNull($capped->getICCProfile());
		self::assertNull($capped->getIPTC());
		self::assertNull($capped->getXmpText());

		self::assertSame(16 * 1024 * 1024, PNGImage::MaxInflatedSize);
		self::assertSame(1024, TSmallInflatePNG::getMaxInflatedSize());

		// A subclass that states its own ceiling is held to it, not to the memory budget.
		try {
			ImageFile::setMemoryBudget('1G');
			self::assertSame(128 << 20, PNGImage::getMaxInflatedSize());
			self::assertSame(1024, TSmallInflatePNG::getMaxInflatedSize());
		} finally {
			ImageFile::setMemoryBudget(null);
		}

		// The ceiling also moves at run time, for every PNG class; none at all refuses each
		// compressed chunk rather than asking zlib for no limit.
		try {
			foreach ([1024, 0] as $ceiling) {
				PNGImage::setMaxInflatedSize($ceiling);
				self::assertSame($ceiling, PNGImage::getMaxInflatedSize());
				$capped = PNGImage::fromString($bytes);
				self::assertNull($capped->getICCProfile());
				self::assertNull($capped->getIPTC());
				self::assertNull($capped->getXmpText());
			}
		} finally {
			PNGImage::setMaxInflatedSize(null);
		}
		self::assertSame(ImageFile::getBudgetCeiling(ImageFile::BudgetBytesPerInflatedByte) ?? PNGImage::MaxInflatedSize, PNGImage::getMaxInflatedSize(), 'set back, the ceiling is the memory budget\'s again');
		self::assertSame($profile, PNGImage::fromString($bytes)->getICCProfile());
	}

	public function testPngWithoutZlibReadsCompressedChunksAsAbsentAndRefusesToWriteThem()
	{
		TestExtensions::requireZlib();
		$png = PNGImage::fromString($this->png());
		$png->setICCProfile(ICCProfileBuilder::sRgb());
		$png->setIPTC($this->iptc('Deflated'));
		$payload = PNGImage::XmpKeyword . "\x00" . "\x01\x00" . "\x00" . "\x00" . gzcompress('a packet');
		$png->addChunk(new ImageChunk('iTXt', strlen($payload), 0, $payload));
		$bytes = $png->toBinary();

		// ext-zlib is only suggested.  Without it a compressed chunk cannot be read...
		$bare = TNoZlibPNG::fromString($bytes);
		self::assertNull($bare->getICCProfile());
		self::assertNull($bare->getIPTC());
		self::assertNull($bare->getXmpText());

		// ...and cannot be written, which is said rather than failing as an undefined
		// function; the refusal leaves the file as it was.
		foreach ([fn () => $bare->setICCProfile(ICCProfileBuilder::sRgb()), fn () => $bare->setIPTC($this->iptc('Other'))] as $i => $write) {
			try {
				$write();
				self::fail("write $i must be refused without ext-zlib");
			} catch (\RuntimeException) {
			}
		}
		self::assertSame(bin2hex($bytes), bin2hex($bare->toBinary()));

		// A carrier that is not compressed needs no zlib.
		$bare->setXmpText('plain');
		self::assertSame('plain', $bare->getXmpText());
	}

	public function testWebPEmptyXmpChunkReadsAsAbsent()
	{
		// The chunk is there and holds nothing: no packet, and nothing for the scrub to trip on.
		$webp = WebPImage::fromString($this->webp());
		$webp->setXMP($this->xmp());
		$bytes = $webp->toBinary();
		$at = strpos($bytes, 'XMP ');
		$length = unpack('V', substr($bytes, $at + 4, 4))[1];
		$emptied = substr($bytes, 0, $at) . 'XMP ' . pack('V', 0) . substr($bytes, $at + 8 + $length + ($length & 1));
		$emptied = substr_replace($emptied, pack('V', strlen($emptied) - 8), 4, 4);

		$round = WebPImage::fromString($emptied);
		self::assertNull($round->getXMP());
		self::assertSame(0, $round->clearPrivateData());
	}

	public function testPngKeepsTheResourceBlockWhenOnlyItsIptcIsDropped()
	{
		TestExtensions::requireZlib();
		// The 8BIM block carries more than IPTC; dropping the record set must redact it
		// out of the block, not throw the block (and the other resources) away.
		$png = PNGImage::fromString($this->png());
		$irb = new PhotoshopIRB();
		$irb->setResource(new PhotoshopResource(PhotoshopResource::Url, 'https://example.org/photo'));
		$irb->setIPTC($this->iptc('PNG title'));
		$png->setPhotoshopIRB($irb);

		$png->setIPTC(null);
		$round = PNGImage::fromString($png->toBinary());
		self::assertNull($round->getIPTC());
		self::assertFalse($round->hasIPTC());
		$kept = $round->getPhotoshopIRB();
		self::assertInstanceOf(PhotoshopIRB::class, $kept);
		self::assertSame('https://example.org/photo', $kept->getResource(PhotoshopResource::Url)?->getData());
		self::assertNull($kept->getResource(PhotoshopResource::IptcNaa));
	}

	public function testPngTextChunkWithoutAKeywordSeparatorScrubsAsDescription()
	{
		// A writer that omitted the keyword NUL leaves a chunk that is all text: it has no
		// keyword, so only the Description category reaches it.
		$png = PNGImage::fromString($this->png());
		$png->addChunk(new ImageChunk('tEXt', 10, 0, 'no keyword'));

		self::assertSame(0, $png->clearPrivateData(PrivacyCategory::Author));
		self::assertSame('no keyword', $png->getChunk('tEXt')?->getData());

		self::assertSame(1, $png->clearPrivateData(PrivacyCategory::Description));
		self::assertNull($png->getChunk('tEXt'));
	}

	//
	// ─── WebP ────────────────────────────────────────────────────────────────
	//

	public function testWebPCarriersRoundTrip()
	{
		$profile = ICCProfileBuilder::sRgb();
		$webp = WebPImage::fromString($this->webp());
		// A simple file has no VP8X; metadata must add one.
		self::assertNull($webp->getRIFF()?->getChunk(RIFFChunkType::Vp8Extended));

		$webp->setICCProfile($profile);
		$webp->setEXIF($this->exif());
		$webp->setXMP($this->xmp());

		$round = WebPImage::fromString($webp->toBinary());
		self::assertSame(bin2hex($profile), bin2hex((string) $round->getICCProfile()));
		self::assertSame('A. Photographer', $round->getEXIF()?->getValueByName('Artist'));
		self::assertSame('Container test', $round->getXMP()?->getLangAltValue(XMP::NS_DC, 'title'));
		self::assertSame([6, 4], [$round->getWidth(), $round->getHeight()]);

		// The specification's chunk order, and every feature flag set.
		self::assertSame(
			['VP8X', 'ICCP', 'VP8 ', 'EXIF', 'XMP '],
			array_map(fn (ImageChunk $c): string => $c->getType(), (array) $round->getRIFF()?->getChunks()),
		);
		$flags = ord((string) $round->getRIFF()?->getChunk(RIFFChunkType::Vp8Extended)?->getData()[0]);
		self::assertSame(WebPImage::Vp8xICCFlag, $flags & WebPImage::Vp8xICCFlag);
		self::assertSame(WebPImage::Vp8xExifFlag, $flags & WebPImage::Vp8xExifFlag);
		self::assertSame(WebPImage::Vp8xXmpFlag, $flags & WebPImage::Vp8xXmpFlag);
	}

	public function testWebPCarriersAreRemovableAndClearTheirFlags()
	{
		$webp = WebPImage::fromString($this->webp());
		$webp->setICCProfile(ICCProfileBuilder::sRgb());
		$webp->setEXIF($this->exif());
		$webp->setXMP($this->xmp());

		$webp->setICCProfile(null);
		$webp->setEXIF(null);
		$webp->setXMP(null);

		$round = WebPImage::fromString($webp->toBinary());
		self::assertNull($round->getICCProfile());
		self::assertNull($round->getEXIF());
		self::assertNull($round->getXMP());
		self::assertSame(0, ord((string) $round->getRIFF()?->getChunk(RIFFChunkType::Vp8Extended)?->getData()[0]));
	}

	public function testWebPRefusesIptcRatherThanDroppingIt()
	{
		$webp = WebPImage::fromString($this->webp());
		self::assertNull($webp->getIPTC());
		self::assertFalse($webp->hasIPTC());
		$webp->setIPTC(null);   // a null is accepted: nothing to store

		self::expectException(\RuntimeException::class);
		$webp->setIPTC($this->iptc());
	}

	public function testWebPRasterRoundTripCarriesMetadata()
	{
		$profile = ICCProfileBuilder::sRgb();
		$webp = WebPImage::fromString($this->webp());
		$webp->setICCProfile($profile);
		$webp->setEXIF($this->exif());
		$webp->setXMP($this->xmp());

		$image = $webp->getImage();
		self::assertTrue(ImageGraphics::isImage($image));
		$webp->setImage(ImageGraphics::resampled($image, 12, 8), 90);

		$round = WebPImage::fromString($webp->toBinary());
		self::assertSame([12, 8], [$round->getWidth(), $round->getHeight()]);
		self::assertSame(bin2hex($profile), bin2hex((string) $round->getICCProfile()));
		self::assertSame('A. Photographer', $round->getEXIF()?->getValueByName('Artist'));
		self::assertNotNull($round->getXMP());
	}

	public function testWebPFromImage()
	{
		if (!ImageGraphics::supports(ImageGraphicsLibraryInterface::CapabilityWebP)) {
			self::markTestSkipped('the default graphics library cannot write WebP.');
		}
		$webp = WebPImage::fromImage($this->gdImage(9, 7));
		self::assertSame('WebP', $webp->getFormat());
		self::assertSame([9, 7], [$webp->getWidth(), $webp->getHeight()]);
	}

	public function testWebPIgnoresAnUndecodableExifChunk()
	{
		$webp = WebPImage::fromString($this->webp());
		$webp->setEXIF($this->exif());
		$webp->getRIFF()?->getChunk(RIFFChunkType::Exif)?->setData('not TIFF');
		self::assertNull($webp->getEXIF());

		$webp->getRIFF()?->getChunk(RIFFChunkType::Exif)?->setData('');
		self::assertNull($webp->getEXIF());
	}

	//
	// ─── GIF ─────────────────────────────────────────────────────────────────
	//

	private function gif(): string
	{
		ob_start();
		imagegif($this->gdImage());
		return (string) ob_get_clean();
	}

	public function testGifCarriersRoundTrip()
	{
		$profile = ICCProfileBuilder::sRgb();
		$gif = GIFImage::fromString($this->gif());
		$gif->setICCProfile($profile);
		$gif->setXMP($this->xmp());
		$gif->addComment('a comment');
		$gif->setLoopCount(0);

		$bytes = $gif->toBinary();
		$round = GIFImage::fromString($bytes);
		self::assertSame(bin2hex($profile), bin2hex((string) $round->getICCProfile()));
		self::assertSame('Container test', $round->getXMP()?->getLangAltValue(XMP::NS_DC, 'title'));
		self::assertSame(['a comment'], $round->getComments());
		self::assertSame(0, $round->getLoopCount());
		self::assertSame([6, 4], [$round->getWidth(), $round->getHeight()]);
		self::assertSame(1, $round->getFrameCount());

		// The XMP packet comes back byte-identical: the magic trailer means no byte of it
		// was mistaken for a sub-block length.
		self::assertSame($this->xmp()->toPacketText(), $round->getXmpText());

		// And the file still decodes, so a reader that knows nothing of XMP walks past the
		// raw block correctly.
		self::assertInstanceOf(\GdImage::class, @imagecreatefromstring($bytes));

		// The metadata extensions sit before the first frame.
		$blocks = $round->getBlocks();
		$firstFrame = null;
		foreach ($blocks as $index => $block) {
			if ($block instanceof GIFFrame) {
				$firstFrame = $index;
				break;
			}
		}
		self::assertNotNull($firstFrame);
		self::assertGreaterThan(0, $firstFrame, 'the extensions precede the frame');
	}

	public function testGifCarriersAreRemovable()
	{
		$gif = GIFImage::fromString($this->gif());
		$gif->setICCProfile(ICCProfileBuilder::sRgb());
		$gif->setXMP($this->xmp());

		$gif->setICCProfile(null);
		$gif->setXMP(null);
		// Removing what is already absent is a no-op, not an error.
		$gif->setICCProfile(null);
		$gif->setXmpText(null);

		$round = GIFImage::fromString($gif->toBinary());
		self::assertNull($round->getICCProfile());
		self::assertNull($round->getXmpText());
		self::assertNull($round->getXMP());
		self::assertFalse($round->hasICCProfile());
	}

	public function testGifReplacingACarrierKeepsItsPlace()
	{
		$gif = GIFImage::fromString($this->gif());
		$gif->setXMP($this->xmp());
		$before = count($gif->getBlocks());
		$position = array_search(
			$gif->getApplicationExtension(GIFImage::XmpIdentity),
			$gif->getBlocks(),
			true,
		);

		$replacement = XMP::blank();
		$replacement->setProperty(XMP::NS_DC, 'title', 'Replaced');
		$gif->setXMP($replacement);

		self::assertCount($before, $gif->getBlocks());
		self::assertSame($position, array_search($gif->getApplicationExtension(GIFImage::XmpIdentity), $gif->getBlocks(), true));
		self::assertSame('Replaced', $gif->getXMP()?->getLangAltValue(XMP::NS_DC, 'title'));
	}

	public function testGifWithNoFramesStillCarriesItsMetadata()
	{
		// A metadata extension goes before the first frame; with no frame to precede, it
		// still has to land in the block list rather than being dropped.
		$bytes = GIFImage::Signature89a . pack('vv', 4, 2) . chr(0) . "\x00\x00" . chr(GIFBlockType::Trailer);
		$gif = GIFImage::fromString($bytes);
		self::assertSame(0, $gif->getFrameCount());

		$gif->setXMP($this->xmp());
		$gif->setICCProfile(ICCProfileBuilder::sRgb());
		self::assertCount(2, $gif->getBlocks());

		$round = GIFImage::fromString($gif->toBinary());
		self::assertSame(0, $round->getFrameCount());
		self::assertSame('Container test', $round->getXMP()?->getLangAltValue(XMP::NS_DC, 'title'));
		self::assertSame(bin2hex(ICCProfileBuilder::sRgb()), bin2hex((string) $round->getICCProfile()));
	}

	public function testGifRefusesIptcRatherThanDroppingIt()
	{
		$gif = GIFImage::fromString($this->gif());
		self::assertNull($gif->getIPTC());
		self::assertFalse($gif->hasIPTC());
		$gif->setIPTC(null);

		self::expectException(\RuntimeException::class);
		$gif->setIPTC($this->iptc());
	}

	public function testGifRasterRoundTripKeepsExtensions()
	{
		$profile = ICCProfileBuilder::sRgb();
		$gif = GIFImage::fromString($this->gif());
		$gif->setICCProfile($profile);
		$gif->setXMP($this->xmp());
		$gif->addComment('kept');
		$gif->setLoopCount(3);

		$image = $gif->getImage();
		self::assertTrue(ImageGraphics::isImage($image));

		$gif->setImage(ImageGraphics::resampled($image, 12, 8));
		$round = GIFImage::fromString($gif->toBinary());

		self::assertSame([12, 8], [$round->getWidth(), $round->getHeight()]);
		self::assertSame(1, $round->getFrameCount());
		self::assertSame(bin2hex($profile), bin2hex((string) $round->getICCProfile()));
		self::assertNotNull($round->getXMP());
		self::assertSame(['kept'], $round->getComments());
		self::assertSame(3, $round->getLoopCount());
		self::assertInstanceOf(\GdImage::class, @imagecreatefromstring($round->toBinary()));
	}

	public function testGifSetImageCollapsesAnimationToOneFrame()
	{
		$gif = GIFImage::fromString($this->gif());
		$second = new GIFFrame();
		$second->setWidth(6);
		$second->setHeight(4);
		$second->setMinCodeSize(GIFFrame::minCodeSizeFor((string) $gif->getGlobalColorTable()));
		$second->setPixels(str_repeat("\x00", 24));
		$gif->addFrame($second);
		self::assertSame(2, $gif->getFrameCount());

		$gif->setImage($gif->getImage());
		self::assertSame(1, $gif->getFrameCount());
	}

	public function testGifReadsAnXmpBlockWrittenInOrdinarySubBlocks()
	{
		// A writer that framed the packet normally (no magic trailer) still reads, through
		// the ordinary sub-block path.
		$gif = GIFImage::fromString($this->gif());
		$packet = $this->xmp()->toPacketText();
		$gif->addExtension(GIFExtension::application(GIFImage::XmpIdentity, $packet));

		$round = GIFImage::fromString($gif->toBinary());
		self::assertSame($packet, $round->getXmpText());
		self::assertFalse($round->getApplicationExtension(GIFImage::XmpIdentity)?->getIsRaw());
	}

	public function testGifACarrierExtensionWithNoPayloadReadsAsAbsent()
	{
		// The identity block with nothing after it: the extension is in the file, the
		// carrier is not.  An empty packet or profile must read as absent rather than as
		// a zero-byte value a caller would then try to parse or embed.
		$gif = GIFImage::fromString($this->gif());
		$gif->addExtension(GIFExtension::application(GIFImage::ICCIdentity, ''));
		$gif->addExtension(GIFExtension::rawApplication(GIFImage::XmpIdentity, ''));

		// Both before and after a compose-and-reparse cycle, which keeps the two blocks.
		foreach (['authored' => $gif, 'reparsed' => GIFImage::fromString($gif->toBinary())] as $state => $subject) {
			self::assertNotNull($subject->getApplicationExtension(GIFImage::ICCIdentity), $state);
			self::assertSame('', $subject->getApplicationExtension(GIFImage::ICCIdentity)?->getApplicationData(), $state);
			self::assertSame('', $subject->getApplicationExtension(GIFImage::XmpIdentity)?->getApplicationData(), $state);

			self::assertNull($subject->getICCProfile(), $state);
			self::assertFalse($subject->hasICCProfile(), $state);
			self::assertNull($subject->getXmpText(), $state);
			self::assertNull($subject->getXMP(), $state);
		}
	}

	public function testGifHeaderAccessors()
	{
		$gif = GIFImage::fromString($this->gif());

		$gif->setColorResolution(5);
		self::assertSame(5, $gif->getColorResolution());
		$gif->setColorResolution(7);
		self::assertSame(7, $gif->getColorResolution());

		self::assertFalse($gif->getGlobalSorted());
		$gif->setGlobalSorted(true);
		self::assertTrue($gif->getGlobalSorted());

		$gif->setBackgroundIndex(0xFF);
		self::assertSame(0xFF, $gif->getBackgroundIndex());
		$gif->setAspectRatio(0x42);
		self::assertSame(0x42, $gif->getAspectRatio());

		// Every field survives a compose and reparse.
		$round = GIFImage::fromString($gif->toBinary());
		self::assertSame(7, $round->getColorResolution());
		self::assertTrue($round->getGlobalSorted());
		self::assertSame(0xFF, $round->getBackgroundIndex());
		self::assertSame(0x42, $round->getAspectRatio());
	}

	public function testGifBlockListAndExtensionAccessors()
	{
		$gif = GIFImage::fromString($this->gif());
		$blocks = $gif->getBlocks();
		$gif->setBlocks(array_values($blocks));
		self::assertCount(count($blocks), $gif->getBlocks());

		$extension = GIFExtension::comment('text');
		self::assertSame(GIFBlockType::CommentLabel, $extension->getLabel());
		$extension->setLabel(GIFBlockType::PlainTextLabel);
		self::assertSame(GIFBlockType::PlainTextLabel, $extension->getLabel());
		self::assertFalse($extension->getIsRaw());
		$extension->setIsRaw(true);
		self::assertTrue($extension->getIsRaw());

		// A frame exposes its sort flag and the sub-block framing of its pixel data.
		$frame = $gif->getFrame(0);
		self::assertNotNull($frame);
		self::assertIsBool($frame->getSorted());
		self::assertNotEmpty($frame->getDataSubBlocks());
	}

	//
	// ─── TIFF ────────────────────────────────────────────────────────────────
	//

	public function testTiffXmpAndIrbFacades()
	{
		$tiff = TIFFImage::fromImage($this->gdImage());
		self::assertNull($tiff->getXMP());
		self::assertNull($tiff->getXmpText());

		$tiff->setXMP($this->xmp());
		$irb = new PhotoshopIRB();
		$irb->setIPTC($this->iptc('In the IRB'));
		$tiff->setPhotoshopIRB($irb);

		$round = TIFFImage::fromString($tiff->toBinary());
		self::assertSame('Container test', $round->getXMP()?->getLangAltValue(XMP::NS_DC, 'title'));
		self::assertNotNull($round->getXmpText());
		self::assertSame('In the IRB', $round->getPhotoshopIRB()?->getIPTC()[IPTCTags::ObjectName]);

		// And both are removable.
		$round->setXMP(null);
		$round->setPhotoshopIRB(null);
		$bare = TIFFImage::fromString($round->toBinary());
		self::assertNull($bare->getXMP());
		self::assertNull($bare->getPhotoshopIRB());
	}

	public function testTiffXmpOnAnEmptyContainer()
	{
		// Setting null on a TIFF with no EXIF must not conjure one.
		$tiff = new TIFFImage();
		$tiff->setXmpText(null);
		$tiff->setPhotoshopIRB(null);
		self::assertNull($tiff->getXmpText());
		self::assertNull($tiff->getPhotoshopIRB());

		$tiff->setXmpText('<x:xmpmeta xmlns:x="adobe:ns:meta/"></x:xmpmeta>');
		self::assertNotNull($tiff->getXmpText());

		// An image-resource block with no resources composes to nothing, so it reads back
		// as absent; one carrying a resource survives.
		$fresh = new TIFFImage();
		$fresh->setPhotoshopIRB(new PhotoshopIRB());
		self::assertNull($fresh->getPhotoshopIRB());

		$irb = new PhotoshopIRB();
		$irb->setIPTC($this->iptc('Present'));
		$fresh->setPhotoshopIRB($irb);
		self::assertSame('Present', $fresh->getPhotoshopIRB()?->getIPTC()[IPTCTags::ObjectName]);
	}

	//
	// ─── AVI ─────────────────────────────────────────────────────────────────
	//

	public function testAviCarriersRoundTrip()
	{
		$avi = AVIImage::fromString(ContainerFixtures::avi());
		self::assertNull($avi->getXMP());
		self::assertFalse($avi->hasXMP());

		$avi->setXMP($this->xmp());
		$round = AVIImage::fromString($avi->toBinary());
		self::assertTrue($round->hasXMP());
		self::assertSame('Container test', $round->getXMP()?->getLangAltValue(XMP::NS_DC, 'title'));

		$round->setXMP(null);
		self::assertNull(AVIImage::fromString($round->toBinary())->getXMP());
	}

	//
	// ─── Exif WAVE ───────────────────────────────────────────────────────────
	//

	public function testWaveCarriersRoundTrip()
	{
		// The packet goes in the `_PMX` chunk, after the sound where the file had none and in
		// place of the one it had where it had one; the sound stays as it was.
		$wave = EXIFAudio::fromString(ContainerFixtures::wave());
		self::assertNull($wave->getXmpText());
		self::assertFalse($wave->hasXMP());
		$wave->setXmpText(null);
		self::assertSame(ContainerFixtures::wave(), $wave->toBinary(), 'removing a packet the file lacks changes nothing');

		$wave->setXMP($this->xmp());
		$round = EXIFAudio::fromString($wave->toBinary());
		self::assertTrue($round->hasXMP());
		self::assertSame('Container test', $round->getXMP()?->getLangAltValue(XMP::NS_DC, 'title'));
		self::assertSame(['fmt ', 'data', '_PMX'], array_map(static fn ($chunk): string => $chunk->getType(), $round->getRiff()->getChunks()));

		$round->setXmpText('<x:xmpmeta xmlns:x="adobe:ns:meta/"/>');
		self::assertSame(['fmt ', 'data', '_PMX'], array_map(static fn ($chunk): string => $chunk->getType(), $round->getRiff()->getChunks()), 'replaced where it lies');
		self::assertNull($round->getXMP(), 'text that is no packet reads as none');
		$round->setXMP(null);
		self::assertSame(ContainerFixtures::wave(), $round->toBinary());
	}

	//
	// ─── ISO BMFF ────────────────────────────────────────────────────────────
	//

	public function testBmffCarriersRoundTrip()
	{
		$profile = ICCProfileBuilder::sRgb();
		$bmff = BMFFFile::fromString(ContainerFixtures::heif());
		self::assertNull($bmff->getEXIF());
		self::assertNull($bmff->getICCProfile());

		$bmff->setEXIF($this->exif());
		$bmff->setXMP($this->xmp());
		$bmff->setICCProfile($profile);

		$round = BMFFFile::fromString($bmff->toBinary());
		self::assertSame('A. Photographer', $round->getEXIF()?->getValueByName('Artist'));
		self::assertSame('Container test', $round->getXMP()?->getLangAltValue(XMP::NS_DC, 'title'));
		self::assertSame(bin2hex($profile), bin2hex((string) $round->getICCProfile()));
		self::assertSame([true, true, true], [$round->hasEXIF(), $round->hasXMP(), $round->hasICCProfile()]);
	}

	public function testBmffCarriersAreRemovable()
	{
		$bmff = BMFFFile::fromString(ContainerFixtures::heif());
		$bmff->setEXIF($this->exif());
		$bmff->setICCProfile(ICCProfileBuilder::sRgb());
		$bmff = BMFFFile::fromString($bmff->toBinary());

		$bmff->setICCProfile(null);
		$round = BMFFFile::fromString($bmff->toBinary());
		self::assertNull($round->getICCProfile());
		self::assertSame('A. Photographer', $round->getEXIF()?->getValueByName('Artist'));
	}

	//
	// ─── JPEG XL ─────────────────────────────────────────────────────────────
	//

	public function testJxlCarriersRoundTrip()
	{
		$jxl = JXLImage::fromString(ContainerFixtures::jxl());
		self::assertSame([64, 48], [$jxl->getWidth(), $jxl->getHeight()]);

		$jxl->setEXIF($this->exif());
		$jxl->setXMP($this->xmp());

		$round = JXLImage::fromString($jxl->toBinary());
		self::assertSame('A. Photographer', $round->getEXIF()?->getValueByName('Artist'));
		self::assertSame('Container test', $round->getXMP()?->getLangAltValue(XMP::NS_DC, 'title'));
		self::assertSame([64, 48], [$round->getWidth(), $round->getHeight()]);
	}
}

/** A PNG whose compressed chunks may inflate to a kibibyte, to prove the ceiling cheaply. */
class TSmallInflatePNG extends PNGImage
{
	public const MaxInflatedSize = 1024;
}

/**
 * A PNG on an installation without ext-zlib: the extension check is the seam the
 * compressed-chunk codec routes through, so overriding it stands in for its absence.
 */
class TNoZlibPNG extends PNGImage
{
	protected function hasZlib(): bool
	{
		return false;
	}
}

/** An XMP packet that counts how often a packet's text is parsed. */
class TCountedXmp extends XMP
{
	public static int $parsed = 0;

	public static function readDocument(string $xml, ?int $held = null): ?array
	{
		self::$parsed++;
		return parent::readDocument($xml, $held);
	}
}

class TCountedXmpJpeg extends JPEGImage
{
	public const XmpClass = TCountedXmp::class;
}

class TCountedXmpPng extends PNGImage
{
	public const XmpClass = TCountedXmp::class;
}

class TCountedXmpWebp extends WebPImage
{
	public const XmpClass = TCountedXmp::class;
}

class TCountedXmpGif extends GIFImage
{
	public const XmpClass = TCountedXmp::class;
}

class TCountedXmpTiff extends TIFFImage
{
	public const XmpClass = TCountedXmp::class;
}

class TCountedXmpAvi extends AVIImage
{
	public const XmpClass = TCountedXmp::class;
}

class TCountedXmpBmff extends BMFFFile
{
	public const XmpClass = TCountedXmp::class;
}

class TCountedXmpJxl extends JXLImage
{
	public const XmpClass = TCountedXmp::class;
}

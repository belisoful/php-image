<?php

use Belisoful\Image\Compression\CCITTFaxCompressor;
use Belisoful\Image\Compression\LZWCompressor;
use Belisoful\Image\Compression\PackBitsCompressor;
use Belisoful\Image\ImageFile;
use Belisoful\Image\ImageGraphics;
use Belisoful\Image\Meta\EXIF;
use Belisoful\Image\TIFF\TIFFDataType;
use Belisoful\Image\TIFF\TIFFIfd;
use Belisoful\Image\TIFF\TIFFRaster;
use Belisoful\Image\TIFFImage;

/**
 * Exposes the protected reading of a floating-point raster's sample range, so that how
 * many pairs it makes can be counted: the decoder shows only the pixels they scale.
 */
class TTIFFRasterRangeProbe extends TIFFRaster
{
	/**
	 * Reads the range each floating-point sample is scaled from.
	 * @param TIFFIfd $ifd The image IFD.
	 * @param int $samples The samples per pixel.
	 * @return array<int, array{float, float}> The [low, high] pairs.
	 */
	public static function rangeOf(TIFFIfd $ifd, int $samples): array
	{
		return static::sampleRange($ifd, $samples);
	}
}

class TIFFRasterTest extends PHPUnit\Framework\TestCase
{
	protected function tearDown(): void
	{
		ImageGraphics::setMaxPixels(null);
		ImageFile::setMaxFileSize(null);
	}

	/**
	 * Builds a TIFF from explicit IFD tags and raster blocks.
	 * @param array $tags The tag id => [type, values] map.
	 * @param array $blocks The block payloads.
	 * @param int $offsetsTag The offsets tag (273 strips or 324 tiles).
	 * @param int $countsTag The matching byte-counts tag.
	 * @return string The TIFF bytes.
	 */
	private function tiffOf(array $tags, array $blocks, int $offsetsTag = 273, int $countsTag = 279): string
	{
		$exif = new EXIF();
		$exif->setSignature('');
		$ifd = $exif->getIfd0();
		foreach ($tags as $id => [$type, $values]) {
			$ifd->setTagValues($id, $type, $values);
		}
		$offsets = $ifd->setTagValues($offsetsTag, TIFFDataType::ULong, array_fill(0, count($blocks), 0));
		$ifd->setTagValues($countsTag, TIFFDataType::ULong, array_map('strlen', $blocks));
		$offsets->setExternalData($blocks);
		return $exif->toBinary();
	}

	/**
	 * Returns the tags every raster needs, uncompressed and in one strip.
	 * @param int $width The image width.
	 * @param int $height The image height.
	 * @param int $photometric The photometric interpretation.
	 * @param array $bits The bits of each sample.
	 * @param int $samples The samples per pixel.
	 * @return array The tag id => [type, values] map.
	 */
	private function rasterTags(int $width, int $height, int $photometric, array $bits, int $samples): array
	{
		return [
			256 => [TIFFDataType::ULong, [$width]],
			257 => [TIFFDataType::ULong, [$height]],
			258 => [TIFFDataType::UShort, $bits],
			259 => [TIFFDataType::UShort, [1]],
			262 => [TIFFDataType::UShort, [$photometric]],
			277 => [TIFFDataType::ULong, [$samples]],
			278 => [TIFFDataType::ULong, [$height]],
		];
	}

	/**
	 * Decodes a TIFF's raster with the decoder itself, which needs no graphics library.
	 * @param TIFFImage $tiff The TIFF.
	 * @param bool $statedRange Whether floating-point samples are shown from the range the file states. Default false.
	 * @return ?string The RGB pixel bytes in hex, or null when the raster form is unsupported.
	 */
	private function rgbOf(TIFFImage $tiff, bool $statedRange = false): ?string
	{
		$rgb = TIFFRaster::toRgb($tiff->getEXIF()->getIfd0(), (int) $tiff->getWidth(), (int) $tiff->getHeight(), $tiff->getEXIF()->getTiff()->getIsBigEndian(), $statedRange);
		return $rgb === null ? null : bin2hex($rgb);
	}

	/**
	 * Opens a TIFF lazily from a stream of its own, which leaves its strips and tiles there.
	 * @param string $bytes The TIFF bytes.
	 * @param mixed &$stream The stream, for a test that closes it.
	 * @return TIFFImage The lazily opened TIFF.
	 */
	private function lazily(string $bytes, mixed &$stream = null): TIFFImage
	{
		$stream = fopen('php://temp', 'w+b');
		fwrite($stream, $bytes);
		return TIFFImage::fromStreamLazy($stream);
	}

	private function colorImage(int $w = 40, int $h = 25): \GdImage
	{
		$im = imagecreatetruecolor($w, $h);
		for ($y = 0; $y < $h; $y++) {
			for ($x = 0; $x < $w; $x++) {
				imagesetpixel($im, $x, $y, (($x * 6) & 0xFF) << 16 | (($y * 9) & 0xFF) << 8 | (($x + $y) & 0xFF));
			}
		}
		return $im;
	}

	private function monoImage(int $w = 64, int $h = 16): \GdImage
	{
		$im = imagecreatetruecolor($w, $h);
		$white = imagecolorallocate($im, 255, 255, 255);
		imagefilledrectangle($im, 0, 0, $w - 1, $h - 1, imagecolorallocate($im, 0, 0, 0));
		imagefilledrectangle($im, 8, 2, 40, 11, $white);
		imagesetpixel($im, 63, 15, $white);
		return $im;
	}

	public function testRgbRoundTripPerCompression()
	{
		$source = $this->colorImage();
		$expected = ImageGraphics::rgbPixels($source);
		foreach ([TIFFImage::CompressionNone, TIFFImage::CompressionLzw, TIFFImage::CompressionPackBits] as $compression) {
			$tiff = TIFFImage::fromImage($source, $compression);
			self::assertSame(40, $tiff->getWidth(), "compression $compression");
			self::assertSame(25, $tiff->getHeight());
			self::assertSame($compression, $tiff->getEXIF()->getIfd0()->getTagValue(259));

			$reparsed = TIFFImage::fromString($tiff->toBinary());
			$image = $reparsed->getImage();
			self::assertNotFalse($image, "compression $compression");
			self::assertSame(bin2hex($expected), bin2hex(ImageGraphics::rgbPixels($image)), "compression $compression");
		}
	}

	public function testBilevelRoundTripPerCompression()
	{
		$source = $this->monoImage();
		$expected = ImageGraphics::rgbPixels($source);
		foreach ([TIFFImage::CompressionCcittRle, TIFFImage::CompressionGroup3, TIFFImage::CompressionGroup4] as $compression) {
			$tiff = TIFFImage::fromImage($source, $compression);
			$reparsed = TIFFImage::fromString($tiff->toBinary());
			self::assertSame(0, $reparsed->getEXIF()->getIfd0()->getTagValue(262));   // WhiteIsZero
			$image = $reparsed->getImage();
			self::assertNotFalse($image, "compression $compression");
			self::assertSame(bin2hex($expected), bin2hex(ImageGraphics::rgbPixels($image)), "compression $compression");
		}
	}

	public function testGroup4TiffIsCompactForText()
	{
		$source = $this->monoImage(400, 100);
		$g4 = TIFFImage::fromImage($source, TIFFImage::CompressionGroup4);
		$raw = TIFFImage::fromImage($source, TIFFImage::CompressionNone);
		self::assertLessThan(strlen($raw->toBinary()) / 4, strlen($g4->toBinary()));
	}

	public function testSetImageLeavesNothingOfTheRasterItReplaces()
	{
		// The fields that said how the old raster was stored were left in the file: the
		// new strips were read as its tiles, its planes, its floating-point samples, and
		// the tiles still held the old picture.
		$forms = [];
		$tags = $this->rasterTags(4, 4, TIFFRaster::BlackIsZero, [8], 1);
		$tags[322] = [TIFFDataType::ULong, [16]];
		$tags[323] = [TIFFDataType::ULong, [16]];
		$forms['tiles'] = $this->tiffOf($tags, [str_repeat('OLD-TILE', 32)], 324, 325);
		$tags = $this->rasterTags(4, 4, TIFFRaster::Rgb, [8, 8, 8], 3);
		$tags[284] = [TIFFDataType::UShort, [2]];
		$forms['planes'] = $this->tiffOf($tags, [str_repeat("\x10", 16), str_repeat("\x20", 16), str_repeat("\x30", 16)]);
		$tags = $this->rasterTags(4, 4, TIFFRaster::BlackIsZero, [32], 1);
		$tags[339] = [TIFFDataType::UShort, [3]];
		$tags[340] = [TIFFDataType::Float, [0.0]];
		$tags[341] = [TIFFDataType::Float, [2.0]];
		$forms['floating point'] = $this->tiffOf($tags, [str_repeat(pack('g', 0.5), 16)]);
		$tags = $this->rasterTags(4, 4, TIFFRaster::WhiteIsZero, [1], 1);
		$tags[266] = [TIFFDataType::UShort, [2]];
		$forms['fill order'] = $this->tiffOf($tags, [str_repeat("\xF0", 4)]);
		$tags = $this->rasterTags(4, 4, TIFFRaster::Palette, [8], 1);
		$tags[320] = [TIFFDataType::UShort, array_fill(0, 768, 0xFFFF)];
		$forms['palette'] = $this->tiffOf($tags, [str_repeat("\x00", 16)]);
		$tags = $this->rasterTags(4, 4, TIFFRaster::WhiteIsZero, [1], 1);
		$tags[259] = [TIFFDataType::UShort, [TIFFImage::CompressionGroup3]];
		$tags[292] = [TIFFDataType::ULong, [1]];
		$twoD = (new CCITTFaxCompressor(4, CCITTFaxCompressor::Group3TwoD))->encode("\xC0\x60\x30\x10");
		$forms['fax options'] = $this->tiffOf($tags, [$twoD]);

		$color = $this->colorImage(6, 5);
		$mono = $this->monoImage(16, 8);
		$wrong = [];
		foreach ($forms as $form => $bytes) {
			self::assertNotNull($this->rgbOf(TIFFImage::fromString($bytes)), "$form: the fixture is a picture");
			foreach ([[$color, TIFFImage::CompressionLzw], [$color, TIFFImage::CompressionNone], [$mono, TIFFImage::CompressionGroup3]] as [$image, $compression]) {
				$tiff = TIFFImage::fromString($bytes);
				$tiff->setImage($image, $compression);
				$written = $tiff->toBinary();
				$again = TIFFImage::fromString($written);
				$left = array_intersect(array_keys($again->getEXIF()->getIfd0()->getTags()), TIFFImage::RasterFormTags);
				if ($this->rgbOf($again) !== $this->rgbOf(TIFFImage::fromImage($image, $compression)) || $left !== [] || str_contains($written, 'OLD-TILE')) {
					$wrong[] = "$form, compression $compression: fields " . implode(',', $left);
				}
			}
		}
		self::assertSame([], $wrong);
	}

	public function testReplacingTheExifKeepsWhatTheRasterIsReadWith()
	{
		// The options a fax-coded raster is decoded by were removed with the metadata, and
		// the picture then no longer decoded.
		$tags = $this->rasterTags(4, 4, TIFFRaster::WhiteIsZero, [1], 1);
		$tags[259] = [TIFFDataType::UShort, [TIFFImage::CompressionGroup3]];
		$tags[292] = [TIFFDataType::ULong, [1]];
		$tags[271] = [TIFFDataType::Ascii, 'OldCam'];
		$bytes = $this->tiffOf($tags, [(new CCITTFaxCompressor(4, CCITTFaxCompressor::Group3TwoD))->encode("\xC0\x60\x30\x10")]);
		$picture = $this->rgbOf(TIFFImage::fromString($bytes));
		self::assertNotNull($picture);

		$exif = new EXIF();
		$exif->setValueByName('Make', 'NewCam');
		$exif->getIfd0()->setTagValues(292, TIFFDataType::ULong, [0]);   // another file's options are not this raster's
		foreach ([[$exif, 'NewCam'], [null, null]] as [$given, $make]) {
			$tiff = TIFFImage::fromString($bytes);
			$tiff->setEXIF($given);
			$again = TIFFImage::fromString($tiff->toBinary());
			self::assertSame($picture, $this->rgbOf($again));
			self::assertSame([1], $again->getEXIF()->getIfd0()->getTag(292)->getValues());
			self::assertSame($make, $again->getEXIF()->getMake());
		}
	}

	public function testSetImageKeepsMetadata()
	{
		$tiff = TIFFImage::fromImage($this->colorImage(), TIFFImage::CompressionNone);
		$tiff->getEXIF()->setValueByName('Make', 'PradoCam');
		$tiff->setImage($this->monoImage(), TIFFImage::CompressionGroup4);

		$reparsed = TIFFImage::fromString($tiff->toBinary());
		self::assertSame('PradoCam', $reparsed->getEXIF()->getMake());
		self::assertSame(64, $reparsed->getWidth());
		self::assertSame(TIFFImage::CompressionGroup4, $reparsed->getEXIF()->getIfd0()->getTagValue(259));
		self::assertNotFalse($reparsed->getImage());
	}

	public function testUnsupportedRasterReturnsFalse()
	{
		// Metadata-only TIFF: no strips at all.
		$exif = new Belisoful\Image\Meta\EXIF();
		$exif->setValueByName('Make', 'NoPixels');
		$exif->getIfd0()->setTagValues(TIFFImage::WidthTag, Belisoful\Image\TIFF\TIFFDataType::ULong, [10]);
		$exif->getIfd0()->setTagValues(TIFFImage::HeightTag, Belisoful\Image\TIFF\TIFFDataType::ULong, [10]);
		$tiff = TIFFImage::fromString($exif->getTiff()->toBinary());
		self::assertFalse($tiff->getImage());
	}
	public function testDecodingARasterOverThePixelCeilingIsRefused()
	{
		// The file is a few hundred bytes and claims 50000 by 50000.  The decoder sizes
		// its buffers from those tags, so the claim is refused before anything is allocated.
		$image = imagecreatetruecolor(4, 4);
		$tiff = TIFFImage::fromString(TIFFImage::fromImage($image, TIFFImage::CompressionNone)->toBinary());
		$ifd = $tiff->getEXIF()->getIfd0();
		$ifd->setTagValues(256, TIFFDataType::ULong, [50000]);
		$ifd->setTagValues(257, TIFFDataType::ULong, [50000]);
		$claimed = TIFFImage::fromString($tiff->toBinary());
		self::assertSame(50000, $claimed->getWidth());
		try {
			$claimed->getImage();
			self::fail('a raster over the ceiling must be refused');
		} catch (\UnexpectedValueException $e) {
			self::assertStringContainsString('exceeds the ceiling', $e->getMessage());
		}

		// The ceiling is the caller's to move: an honest raster decodes at or under it.
		$honest = TIFFImage::fromImage($image, TIFFImage::CompressionNone);
		try {
			ImageGraphics::setMaxPixels(15);
			try {
				$honest->getImage();
				self::fail('a 4x4 raster is over a ceiling of 15 pixels');
			} catch (\UnexpectedValueException) {
			}
			ImageGraphics::setMaxPixels(16);
			self::assertNotFalse($honest->getImage());
		} finally {
			ImageGraphics::setMaxPixels(null);
		}
	}

	public function testSamplesAreAskedOfTheCeilingBeforeAnythingIsSizedFromThem()
	{
		// A floating-point raster of one pixel that states 2^31-1 samples: 138 bytes on
		// disk.  A range was once made for every stated sample before the ceiling had been
		// asked, and that ended the process; the claim is now refused first.
		$float = [339 => [TIFFDataType::UShort, [TIFFRaster::FormatFloat]]];
		$tags = $float + $this->rasterTags(1, 1, TIFFRaster::BlackIsZero, [32], 0x7FFFFFFF);
		$claimed = TIFFImage::fromString($this->tiffOf($tags, [pack('G', 0.5)]));
		ImageGraphics::setMaxPixels(1 << 20);
		try {
			$this->rgbOf($claimed);
			self::fail('samples over the ceiling must be refused');
		} catch (\UnexpectedValueException $e) {
			self::assertStringContainsString('raster of ' . 4 * 0x7FFFFFFF . ' bytes a pixel exceeds the ceiling of ' . (1 << 20) . ' pixels', $e->getMessage());
		}

		// The same pixel stating one sample decodes.
		$tags = $float + $this->rasterTags(1, 1, TIFFRaster::BlackIsZero, [32], 1);
		self::assertSame('808080', $this->rgbOf(TIFFImage::fromString($this->tiffOf($tags, [pack('G', 0.5)]))));
	}

	public function testASampleRangeIsAsLongAsTheTagsThatStateIt()
	{
		// Three million samples a pixel is under the ceiling a process of 128 megabytes has,
		// since a pixel may have four bytes of samples for each pixel of the ceiling -- but
		// a range for every one of them was seven hundred megabytes of PHP arrays, from a
		// file of 150 bytes.  There is a pair for each value the range tags hold, the first
		// standing for the samples past them.
		$float = [339 => [TIFFDataType::UShort, [TIFFRaster::FormatFloat]]];
		$tags = $float + $this->rasterTags(1, 1, TIFFRaster::BlackIsZero, [32], 3000000);
		$tiff = TIFFImage::fromString($this->tiffOf($tags, [pack('G', 0.5)]));
		self::assertSame([[0.0, 1.0]], TTIFFRasterRangeProbe::rangeOf($tiff->getEXIF()->getIfd0(), 3000000));

		// The tags name two samples of three: the third is scaled as the first is.
		$tags = $float + $this->rasterTags(1, 1, TIFFRaster::Rgb, [32, 32, 32], 3) + [
			340 => [TIFFDataType::Double, [10.0, 0.0]],
			341 => [TIFFDataType::Double, [20.0, 4.0]],
		];
		$tiff = TIFFImage::fromString($this->tiffOf($tags, [pack('G*', 15.0, 1.0, 20.0)]));
		self::assertSame([[10.0, 20.0], [0.0, 4.0]], TTIFFRasterRangeProbe::rangeOf($tiff->getEXIF()->getIfd0(), 3));
		self::assertSame('8040ff', $this->rgbOf($tiff, true));

		// And tags that name more samples than the pixel has are read no further than it.
		self::assertSame([[10.0, 20.0]], TTIFFRasterRangeProbe::rangeOf($tiff->getEXIF()->getIfd0(), 1));
	}

	public function testASeparatePlaneIsMadeForABlockAndNotForTheStatedCount()
	{
		// Separate planes, two million of them stated and one strip held.  A buffer was
		// once made for every stated plane; one is made for each plane a block supplies,
		// and the planes none supplies are the zeros the pixel starts as.
		ImageGraphics::setMaxPixels(1000000);
		$tags = $this->rasterTags(1, 1, TIFFRaster::BlackIsZero, [8], 2000000);
		$tags[284] = [TIFFDataType::UShort, [2]];
		$tiff = TIFFImage::fromString($this->tiffOf($tags, ["\x80"]));
		$held = memory_get_usage();
		memory_reset_peak_usage();
		self::assertSame('808080', $this->rgbOf($tiff));
		self::assertLessThan(16 << 20, memory_get_peak_usage() - $held);

		// Planes of an honest picture are interleaved as before, a plane cut short being
		// black from where it ends and a plane with no strip black throughout.
		$tags = $this->rasterTags(2, 2, TIFFRaster::Rgb, [8, 8, 8], 3);
		$tags[284] = [TIFFDataType::UShort, [2]];
		$tiff = TIFFImage::fromString($this->tiffOf($tags, ["\x11\x12\x13\x14", "\x21\x22"]));
		self::assertSame('112100' . '122200' . '130000' . '140000', $this->rgbOf($tiff));

		// One plane, and a strip that stops short of the picture: the rows it lacks are black.
		$tags = $this->rasterTags(1, 2, TIFFRaster::BlackIsZero, [8], 1);
		self::assertSame('ffffff' . '000000', $this->rgbOf(TIFFImage::fromString($this->tiffOf($tags, ["\xFF"]))));
		// A tiled picture with no tile at all is black.
		$tags = $this->rasterTags(2, 1, TIFFRaster::BlackIsZero, [8], 1);
		$tags[322] = [TIFFDataType::ULong, [1]];
		$tags[323] = [TIFFDataType::ULong, [1]];
		self::assertSame(str_repeat('00', 6), $this->rgbOf(TIFFImage::fromString($this->tiffOf($tags, [], 324, 325))));
	}

	/**
	 * Returns four rows of 64 pixels, each a run shifted one pixel right of the last,
	 * packed a bit a pixel.
	 * @return string The packed rows, eight bytes each.
	 */
	private function faxRows(): string
	{
		$bits = '';
		for ($y = 0; $y < 4; $y++) {
			$bits .= str_repeat('0', 8 + $y) . str_repeat('1', 24) . str_repeat('0', 32 - $y);
		}
		return implode('', array_map(static fn (string $byte): string => chr(bindec($byte)), str_split($bits, 8)));
	}

	public function testBlocksLeftInTheSourceOfALazilyOpenedFileAreDecoded()
	{
		// A file opened lazily leaves its strips and tiles in the source, and the decoder
		// was handed the ranges where it wanted strings: a TypeError.  Each form is decoded
		// from its source to the pixels the file read whole gives.
		$rgbRows = ["\x11\x22\x33\x44\x55\x66", "\x77\x88\x99\xAA\xBB\xCC"];
		$unit = "\xFF\xFF\x00\x00" . "\x80\x80";
		$forms = [];

		$tags = $this->rasterTags(2, 2, TIFFRaster::Rgb, [8, 8, 8], 3);
		$tags[278] = [TIFFDataType::ULong, [1]];
		$forms['uncompressed strips'] = $this->tiffOf($tags, $rgbRows);
		$tags[259] = [TIFFDataType::UShort, [TIFFImage::CompressionLzw]];
		$forms['LZW strips'] = $this->tiffOf($tags, array_map(static fn (string $row): string => LZWCompressor::compress($row), $rgbRows));
		$tags[259] = [TIFFDataType::UShort, [TIFFImage::CompressionPackBits]];
		$forms['PackBits strips'] = $this->tiffOf($tags, array_map(static fn (string $row): string => PackBitsCompressor::compress($row), $rgbRows));

		$tags = $this->rasterTags(2, 2, TIFFRaster::Rgb, [8, 8, 8], 3);
		$tags[284] = [TIFFDataType::UShort, [2]];
		$forms['separate planes'] = $this->tiffOf($tags, ["\x11\x12\x13\x14", "\x21\x22\x23\x24", "\x31\x32\x33\x34"]);

		$tags = $this->rasterTags(2, 2, TIFFRaster::BlackIsZero, [8], 1);
		unset($tags[278]);
		$tags[322] = [TIFFDataType::ULong, [1]];
		$tags[323] = [TIFFDataType::ULong, [1]];
		$forms['tiles'] = $this->tiffOf($tags, ["\x10", "\x20", "\x30", "\x40"], 324, 325);

		$tags = $this->rasterTags(64, 4, TIFFRaster::WhiteIsZero, [1], 1);
		$tags[259] = [TIFFDataType::UShort, [TIFFImage::CompressionGroup4]];
		$forms['Group 4 strip'] = $this->tiffOf($tags, [(new CCITTFaxCompressor(64, CCITTFaxCompressor::Group4))->encode($this->faxRows())]);

		$tags = $this->rasterTags(2, 2, TIFFRaster::YCbCr, [8, 8, 8], 3);
		$tags[530] = [TIFFDataType::UShort, [2, 2]];
		$forms['subsampled YCbCr'] = $this->tiffOf($tags, [$unit]);
		$tags[259] = [TIFFDataType::UShort, [TIFFImage::CompressionLzw]];
		$forms['subsampled YCbCr, LZW'] = $this->tiffOf($tags, [LZWCompressor::compress($unit)]);

		foreach ($forms as $form => $bytes) {
			$expected = $this->rgbOf(TIFFImage::fromString($bytes));
			self::assertNotNull($expected, $form);
			$lazy = $this->lazily($bytes);
			self::assertNotSame([], array_filter(
				$lazy->getEXIF()->getIfd0()->getTag($form === 'tiles' ? 324 : 273)->getExternalData(),
				static fn (mixed $block): bool => !is_string($block),
			), "$form: the blocks were left in the source");
			self::assertSame($expected, $this->rgbOf($lazy), $form);
		}

		// Through the container, where a graphics library is there to take the pixels.
		TestGraphics::requireLibrary();
		$lazy = $this->lazily($forms['LZW strips']);
		self::assertSame(bin2hex(implode('', $rgbRows)), bin2hex(ImageGraphics::rgbPixels($lazy->getImage())));
	}

	public function testABlockLeftInTheSourceIsReadOnlyWithinTheFileCeiling()
	{
		// The length of a strip is the file's word, and a strip is read whole to be decoded.
		// An uncompressed one is its rows and nothing else, so no more of it is read than
		// those: this one states a megabyte and the picture takes six bytes of it.
		$tags = $this->rasterTags(2, 1, TIFFRaster::Rgb, [8, 8, 8], 3);
		$long = "\x11\x22\x33\x44\x55\x66" . str_repeat("\xEE", 1 << 20);
		$lazy = $this->lazily($this->tiffOf($tags, [$long]));
		ImageFile::setMaxFileSize(4096);
		$held = memory_get_usage();
		memory_reset_peak_usage();
		self::assertSame('112233445566', $this->rgbOf($lazy));
		self::assertLessThan(1 << 19, memory_get_peak_usage() - $held, 'the megabyte was never read');

		// The units of a subsampled picture likewise.
		$ycc = $this->rasterTags(2, 2, TIFFRaster::YCbCr, [8, 8, 8], 3);
		$ycc[530] = [TIFFDataType::UShort, [2, 2]];
		ImageFile::setMaxFileSize(null);
		$lazy = $this->lazily($this->tiffOf($ycc, ["\xFF\xFF\x00\x00\x80\x80" . str_repeat("\xEE", 1 << 20)]));
		ImageFile::setMaxFileSize(4096);
		self::assertSame('ffffff' . 'ffffff' . '000000' . '000000', $this->rgbOf($lazy));

		// A compressed strip has to be read whole, and one longer than may be held is refused
		// as the file would be, with the exception a refused file gives.
		foreach ([$tags, $ycc] as $form) {
			$form[259] = [TIFFDataType::UShort, [TIFFImage::CompressionLzw]];
			ImageFile::setMaxFileSize(null);
			$lazy = $this->lazily($this->tiffOf($form, [str_repeat("\x80", 8192)]));
			ImageFile::setMaxFileSize(4096);
			try {
				$this->rgbOf($lazy);
				self::fail('a strip longer than the file ceiling was read whole');
			} catch (\UnexpectedValueException $e) {
				self::assertStringContainsString('4096 bytes that may be read whole', $e->getMessage());
			}
			// The ceiling is the caller's to move.
			ImageFile::setMaxFileSize(8192);
			$this->rgbOf($lazy);
		}
	}

	public function testABlockThatCannotBeReadIsNeverATypeError()
	{
		// A source closed before the picture is asked for cannot supply its strips: that is
		// the exception a source that cannot be read gives, not an error of type.
		$tags = $this->rasterTags(2, 1, TIFFRaster::Rgb, [8, 8, 8], 3);
		$bytes = $this->tiffOf($tags, ["\x11\x22\x33\x44\x55\x66"]);
		$stream = null;
		$lazy = $this->lazily($bytes, $stream);
		fclose($stream);
		try {
			$this->rgbOf($lazy);
			self::fail('strips were read from a closed source');
		} catch (\RuntimeException $e) {
			self::assertStringContainsString('was closed', $e->getMessage());
		}

		// A source cut short of the strips its directory names.
		$lazy = $this->lazily($bytes, $stream);
		ftruncate($stream, strlen($bytes) - 3);
		try {
			$this->rgbOf($lazy);
			self::fail('strips were read past the end of their source');
		} catch (\RuntimeException $e) {
			self::assertStringContainsString('ended after', $e->getMessage());
		}

		// A block a caller set that is neither bytes nor a range of a source is no picture.
		$tiff = TIFFImage::fromString($bytes);
		$tiff->getEXIF()->getIfd0()->getTag(273)->setExternalData([123]);
		self::assertNull($this->rgbOf($tiff));
		$ycc = $this->rasterTags(2, 2, TIFFRaster::YCbCr, [8, 8, 8], 3);
		$ycc[530] = [TIFFDataType::UShort, [2, 2]];
		$tiff = TIFFImage::fromString($this->tiffOf($ycc, ["\xFF\xFF\x00\x00\x80\x80"]));
		$tiff->getEXIF()->getIfd0()->getTag(273)->setExternalData([null]);
		self::assertNull($this->rgbOf($tiff));
	}

	public function testAFaxCodedRowCountsItsChangeListsAgainstThePixelCeiling()
	{
		// The fax codec decodes a row through the list of its changes of colour, beside the
		// list of the row above where the block has one: at a change a pixel, 32 bytes a
		// column for each list, where the ceiling allows a pixel 16.  So each column of a
		// row counts as two pixels more for a block of one row and four for a block of
		// several, and a row of 2,200,000 columns -- 1.2 megabytes on disk, under the
		// ceiling as a picture -- is refused before it is decoded.
		$fax = static fn (int $mode): CCITTFaxCompressor => new CCITTFaxCompressor(64, $mode);
		$rows = $this->faxRows();
		$expected = '';
		foreach (str_split(implode('', array_map(static fn (string $byte): string => sprintf('%08b', ord($byte)), str_split($rows))), 1) as $bit) {
			$expected .= $bit === '1' ? '000000' : 'ffffff';   // WhiteIsZero
		}

		// One strip of four rows: 256 pixels and 64 columns at four each.
		$tags = $this->rasterTags(64, 4, TIFFRaster::WhiteIsZero, [1], 1);
		$tags[259] = [TIFFDataType::UShort, [TIFFImage::CompressionGroup4]];
		$tiff = TIFFImage::fromString($this->tiffOf($tags, [$fax(CCITTFaxCompressor::Group4)->encode($rows)]));
		ImageGraphics::setMaxPixels(256 + 64 * 4 - 1);
		try {
			$this->rgbOf($tiff);
			self::fail('rows over the ceiling were decoded');
		} catch (\UnexpectedValueException $e) {
			self::assertSame('A 64x4 fax-coded raster with rows of 64 columns exceeds the ceiling of 511 pixels, each column of a row counting as 4 more; raise it with ImageGraphics::setMaxPixels().', $e->getMessage());
		}
		ImageGraphics::setMaxPixels(256 + 64 * 4);
		self::assertSame($expected, $this->rgbOf($tiff));

		// A strip to a row: no row above is kept, so a column counts as two.
		$tags[259] = [TIFFDataType::UShort, [TIFFImage::CompressionCcittRle]];
		$tags[278] = [TIFFDataType::ULong, [1]];
		$strips = array_map(static fn (string $row): string => $fax(CCITTFaxCompressor::ModifiedHuffman)->encode($row), str_split($rows, 8));
		$tiff = TIFFImage::fromString($this->tiffOf($tags, $strips));
		ImageGraphics::setMaxPixels(256 + 64 * 2 - 1);
		try {
			$this->rgbOf($tiff);
			self::fail('rows over the ceiling were decoded');
		} catch (\UnexpectedValueException $e) {
			self::assertStringContainsString('each column of a row counting as 2 more', $e->getMessage());
		}
		ImageGraphics::setMaxPixels(256 + 64 * 2);
		self::assertSame($expected, $this->rgbOf($tiff));
		// A strip that states no rows is one row, and one that states more than the picture
		// has is as many as the picture has.
		$tags[278] = [TIFFDataType::ULong, [0]];
		self::assertSame(substr($expected, 0, 64 * 6), substr((string) $this->rgbOf(TIFFImage::fromString($this->tiffOf($tags, $strips))), 0, 64 * 6));
		$tags = $this->rasterTags(64, 1, TIFFRaster::WhiteIsZero, [1], 1);
		$tags[259] = [TIFFDataType::UShort, [TIFFImage::CompressionCcittRle]];
		$tags[278] = [TIFFDataType::ULong, [1000]];
		ImageGraphics::setMaxPixels(64 + 64 * 2);
		self::assertSame(substr($expected, 0, 64 * 6), $this->rgbOf(TIFFImage::fromString($this->tiffOf($tags, [$strips[0]]))));

		// Tiles are coded at their own width, which may be far more than the picture's.
		$wide = implode('', array_map(static fn (string $row): string => $row . str_repeat("\0", 8), str_split($rows, 8)));
		$tags = $this->rasterTags(64, 4, TIFFRaster::WhiteIsZero, [1], 1);
		unset($tags[278]);
		$tags[259] = [TIFFDataType::UShort, [TIFFImage::CompressionGroup4]];
		$tags[322] = [TIFFDataType::ULong, [128]];
		$tags[323] = [TIFFDataType::ULong, [4]];
		$tiff = TIFFImage::fromString($this->tiffOf($tags, [(new CCITTFaxCompressor(128, CCITTFaxCompressor::Group4))->encode($wide)], 324, 325));
		ImageGraphics::setMaxPixels(256 + 128 * 4 - 1);
		try {
			$this->rgbOf($tiff);
			self::fail('tile rows over the ceiling were decoded');
		} catch (\UnexpectedValueException $e) {
			self::assertStringContainsString('A 64x4 fax-coded raster with rows of 128 columns', $e->getMessage());
		}
		ImageGraphics::setMaxPixels(256 + 128 * 4);
		self::assertSame($expected, $this->rgbOf($tiff));
	}
}

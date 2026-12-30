<?php

use Belisoful\Image\ImageGraphicsLibraryInterface;
use Belisoful\Image\ImageFile;
use Belisoful\Image\ImageGraphics;
use Belisoful\Image\ImageGraphicsGD;
use Belisoful\Image\ImageGraphicsImagick;
use Belisoful\Image\ImageGraphicsMode;
use Belisoful\Image\Meta\JFIF;
use Belisoful\Image\Meta\JFXX;
use Belisoful\Image\Meta\IPTC;
use Belisoful\Image\Meta\IPTCTags;
use Belisoful\Image\TIFFImage;

class ImageGraphicsTest extends PHPUnit\Framework\TestCase
{
	protected function tearDown(): void
	{
		ImageGraphics::setDefaultMode(null);
		ImageGraphics::setMaxPixels(null);
		ImageGraphics::setMaxDecodedPixels(null);
		ImageFile::setMemoryBudget(null);
	}

	public function testPixelCeiling()
	{
		// The ceiling bounds what a raster may declare before a decoder sizes a buffer from it.
		// The default is the one of a process with no memory limit to size a ceiling from.
		self::assertSame(1 << 28, ImageGraphics::DefaultMaxPixels);
		$limit = ini_set('memory_limit', '-1');
		try {
			self::assertSame(ImageGraphics::DefaultMaxPixels, ImageGraphics::getMaxPixels());
			ImageGraphics::assertPixelCount(16384, 16384);   // exactly at the ceiling
			try {
				ImageGraphics::assertPixelCount(16385, 16384);
				self::fail('a raster over the ceiling must be refused');
			} catch (\UnexpectedValueException $e) {
				self::assertStringContainsString('exceeds the ceiling', $e->getMessage());
			}
		} finally {
			ini_set('memory_limit', $limit);
		}
		// A product past the integer range is still simply too many.
		$this->expectPixelRefusal(PHP_INT_MAX, PHP_INT_MAX);

		ImageGraphics::setMaxPixels(24);
		self::assertSame(24, ImageGraphics::getMaxPixels());
		ImageGraphics::assertPixelCount(6, 4);
		$this->expectPixelRefusal(5, 5);

		// Set back, the ceiling is the memory budget's again.
		ImageGraphics::setMaxPixels(null);
		self::assertSame(ImageFile::getBudgetCeiling(ImageFile::BudgetBytesPerPixel) ?? ImageGraphics::DefaultMaxPixels, ImageGraphics::getMaxPixels());
	}

	private function expectPixelRefusal(int $width, int $height): void
	{
		try {
			ImageGraphics::assertPixelCount($width, $height);
			self::fail("a {$width}x{$height} raster must be refused");
		} catch (\UnexpectedValueException) {
		}
	}

	private function requireImagick(): void
	{
		if (!ImageGraphics::hasImagick()) {
			self::markTestSkipped('ext-imagick is not loaded.');
		}
	}

	private function gdImage(int $w, int $h, array $rgb = [10, 120, 200]): \GdImage
	{
		$im = imagecreatetruecolor($w, $h);
		imagefilledrectangle($im, 0, 0, $w - 1, $h - 1, imagecolorallocate($im, ...$rgb));
		return $im;
	}

	public function testModeDetection()
	{
		TestGraphics::requireGd();
		self::assertSame(extension_loaded('gd'), ImageGraphics::hasGd());
		self::assertSame(extension_loaded('imagick'), ImageGraphics::hasImagick());
		self::assertSame(ImageGraphics::hasGd(), ImageGraphics::hasMode(ImageGraphicsMode::GD));
		self::assertSame(ImageGraphics::hasImagick(), ImageGraphics::hasMode(ImageGraphicsMode::Imagick));
		self::assertSame(ImageGraphics::hasGd() || ImageGraphics::hasImagick(), ImageGraphics::hasMode());
		self::assertFalse(ImageGraphics::hasMode('bogus'));
	}

	public function testDefaultMode()
	{
		TestGraphics::requireGd();
		self::assertSame(ImageGraphicsMode::GD, ImageGraphics::getDefaultMode());

		ImageGraphics::setDefaultMode(ImageGraphicsMode::GD);
		self::assertSame(ImageGraphicsMode::GD, ImageGraphics::getDefaultMode());

		if (ImageGraphics::hasImagick()) {
			ImageGraphics::setDefaultMode(ImageGraphicsMode::Imagick);
			self::assertSame(ImageGraphicsMode::Imagick, ImageGraphics::getDefaultMode());
		} else {
			try {
				ImageGraphics::setDefaultMode(ImageGraphicsMode::Imagick);
				self::fail('setDefaultMode accepted an unloaded library');
			} catch (\RuntimeException $e) {
			}
		}
		ImageGraphics::setDefaultMode(null);
		self::assertSame(ImageGraphicsMode::GD, ImageGraphics::getDefaultMode());

		self::expectException(\InvalidArgumentException::class);
		ImageGraphics::setDefaultMode('bogus');
	}

	public function testIsImageAndModeOf()
	{
		$im = $this->gdImage(2, 2);
		self::assertTrue(ImageGraphics::isImage($im));
		self::assertFalse(ImageGraphics::isImage('image'));
		self::assertFalse(ImageGraphics::isImage(null));
		self::assertSame(ImageGraphicsMode::GD, ImageGraphics::getModeOf($im));
	}

	public function testRgbRoundTripGd()
	{
		TestGraphics::requireGd();
		$rgb = "\xFF\x00\x00" . "\x00\xFF\x00" . "\x00\x00\xFF" . "\x10\x20\x30";
		$image = ImageGraphics::fromRgbPixels($rgb, 2, 2, ImageGraphicsMode::GD);
		self::assertInstanceOf(\GdImage::class, $image);
		self::assertSame([2, 2], ImageGraphics::getSize($image));
		self::assertSame($rgb, ImageGraphics::rgbPixels($image));
	}

	public function testRgbPixelsPaletteGd()
	{
		$im = imagecreate(2, 1);
		imagecolorallocate($im, 255, 0, 0);
		$white = imagecolorallocate($im, 255, 255, 255);
		imagesetpixel($im, 1, 0, $white);
		self::assertSame("\xFF\x00\x00\xFF\xFF\xFF", ImageGraphics::rgbPixels($im));
	}

	public function testDecodeAndEncodeJpegGd()
	{
		$jpeg = ImageGraphics::encodeJpeg($this->gdImage(8, 6), 90);
		self::assertSame("\xFF\xD8", substr($jpeg, 0, 2));

		$decoded = ImageGraphics::decode($jpeg, ImageGraphicsMode::GD);
		self::assertInstanceOf(\GdImage::class, $decoded);
		self::assertSame([8, 6], ImageGraphics::getSize($decoded));

		self::assertFalse(ImageGraphics::decode('not an image'));
	}

	public function testResampledGd()
	{
		$resampled = ImageGraphics::resampled($this->gdImage(40, 20), 20, 10);
		self::assertInstanceOf(\GdImage::class, $resampled);
		self::assertSame([20, 10], ImageGraphics::getSize($resampled));
	}

	public function testMonoPixelsGd()
	{
		$im = imagecreatetruecolor(4, 2);
		imagefilledrectangle($im, 0, 0, 1, 1, imagecolorallocate($im, 0, 0, 0));
		imagefilledrectangle($im, 2, 0, 3, 1, imagecolorallocate($im, 255, 255, 255));
		$mono = ImageGraphics::monoPixels($im, false);
		self::assertSame("\x00\x00\x01\x01\x00\x00\x01\x01", $mono);
	}

	public function testAFlatPageIsReducedByGdToTheLevelOfItsColor()
	{
		// GD reduces a flat picture to one color, and that color was taken as black for
		// being the closest there was to black: a white page came out black.  The colors
		// are told apart by their brightness, as ImageMagick's levels are.
		$flat = static function (int $red, int $green, int $blue): \GdImage {
			$image = imagecreatetruecolor(5, 3);
			imagefilledrectangle($image, 0, 0, 4, 2, imagecolorallocate($image, $red, $green, $blue));
			return $image;
		};
		$seen = [];
		foreach (['white' => [255, 255, 255], 'black' => [0, 0, 0], 'light' => [200, 220, 180], 'dark' => [40, 20, 60]] as $name => $color) {
			$seen[$name] = bin2hex(ImageGraphics::monoPixels($flat(...$color), false));
		}
		$white = str_repeat('01', 15);
		$black = str_repeat('00', 15);
		self::assertSame(['white' => $white, 'black' => $black, 'light' => $white, 'dark' => $black], $seen);

		// And a fax-coded TIFF of a white page is a white page.
		$tiff = TIFFImage::fromString(TIFFImage::fromImage($flat(255, 255, 255), TIFFImage::CompressionGroup4)->toBinary());
		self::assertSame(str_repeat('ffffff', 15), bin2hex(ImageGraphics::rgbPixels($tiff->getImage())));
	}

	public function testAFlatPictureIsReducedAndQuantizedAlikeByBothLibraries()
	{
		TestGraphics::requireLibrary();
		// Quantized to two grays, a picture of one color came out of ImageMagick as one
		// level that had nothing to do with its own (a gray of 81 was white, and so was a
		// green under half bright), while GD shifted its one color by a few levels either
		// way, so a gray of 128 was black.  Both now take that one color's brightness from
		// the picture, and give it back unshifted as the color of the palette.
		$colors = ['81' => [81, 81, 81], '127' => [127, 127, 127], '128' => [128, 128, 128], 'green' => [10, 200, 30], 'light' => [200, 220, 180], 'dark' => [40, 20, 60], 'white' => [255, 255, 255], 'black' => [0, 0, 0]];
		$expected = ['81' => '00', '127' => '00', '128' => '01', 'green' => '00', 'light' => '01', 'dark' => '00', 'white' => '01', 'black' => '00'];
		$seen = [];
		foreach (array_filter([ImageGraphicsMode::GD => ImageGraphics::hasGd(), ImageGraphicsMode::Imagick => ImageGraphics::hasImagick()]) as $mode => $loaded) {
			foreach ($colors as $name => $color) {
				$image = ImageGraphics::fromRgbPixels(str_repeat(pack('C3', ...$color), 15), 5, 3, $mode);
				[$palette, $pixels] = ImageGraphics::paletteQuantize($image);
				$used = array_unique(array_map(static fn (string $index): string => bin2hex(substr($palette, ord($index) * 3, 3)), str_split($pixels)));
				$seen[$mode][$name] = [array_unique(str_split(bin2hex(ImageGraphics::monoPixels($image, false)), 2)), $used];
			}
			$want = [];
			foreach ($colors as $name => $color) {
				$want[$name] = [[$expected[$name]], [bin2hex(pack('C3', ...$color))]];
			}
			self::assertSame($want, $seen[$mode], $mode);
		}

		// A picture GD holds as a palette is matched as the truecolor picture it shows.
		if (ImageGraphics::hasGd()) {
			$indexed = imagecreate(5, 3);
			imagecolorallocate($indexed, 128, 128, 128);
			[$palette, $pixels] = ImageGraphics::paletteQuantize($indexed);
			self::assertSame([str_repeat('01', 15), '808080'], [bin2hex(ImageGraphics::monoPixels($indexed, false)), bin2hex(substr($palette, ord($pixels[0]) * 3, 3))]);
		}
	}

	public function testPaletteQuantizeGd()
	{
		$im = imagecreatetruecolor(4, 2);
		imagefilledrectangle($im, 0, 0, 1, 1, imagecolorallocate($im, 255, 0, 0));
		imagefilledrectangle($im, 2, 0, 3, 1, imagecolorallocate($im, 0, 0, 255));
		[$palette, $pixels] = ImageGraphics::paletteQuantize($im);
		self::assertSame(768, strlen($palette));
		self::assertSame(8, strlen($pixels));
		// Every pixel's palette entry approximates its original color (GD's quantizer
		// shifts channels slightly even below the color budget).
		$expected = [[255, 0, 0], [255, 0, 0], [0, 0, 255], [0, 0, 255]];
		for ($i = 0; $i < 8; $i++) {
			$this->assertNearColor($expected[$i % 4], substr($palette, ord($pixels[$i]) * 3, 3), "pixel $i");
		}
	}

	private function assertNearColor(array $expected, string $entry, string $message, int $tolerance = 8): void
	{
		foreach ($expected as $channel => $value) {
			self::assertLessThanOrEqual($tolerance, abs($value - ord($entry[$channel])), "$message channel $channel");
		}
	}

	public function testLibraryResolution()
	{
		TestGraphics::requireGd();
		$gd = ImageGraphics::getLibrary(ImageGraphicsMode::GD);
		self::assertInstanceOf(ImageGraphicsGD::class, $gd);
		self::assertInstanceOf(ImageGraphicsLibraryInterface::class, $gd);
		self::assertSame(ImageGraphicsMode::GD, $gd->getMode());
		self::assertTrue($gd->getIsAvailable());

		// The implementations are stateless and shared, and a null mode takes the default.
		self::assertSame($gd, ImageGraphics::getLibrary(ImageGraphicsMode::GD));
		self::assertSame($gd, ImageGraphics::getLibrary());

		// An image routes to its own library.
		$image = $this->gdImage(2, 2);
		self::assertSame($gd, ImageGraphics::getLibraryOf($image));
		self::assertSame(ImageGraphicsMode::GD, ImageGraphics::getModeOf($image));

		self::assertTrue($gd->isImage($image));
		self::assertFalse($gd->isImage('image'));

		self::expectException(\InvalidArgumentException::class);
		ImageGraphics::getLibrary('bogus');
	}

	public function testCapabilities()
	{
		TestGraphics::requireGd();
		// GD's format support follows how the extension was built.
		self::assertSame(function_exists('imagejpeg'), ImageGraphics::supports(ImageGraphicsLibraryInterface::CapabilityJpeg, ImageGraphicsMode::GD));
		self::assertSame(function_exists('imagewebp'), ImageGraphics::supports(ImageGraphicsLibraryInterface::CapabilityWebP, ImageGraphicsMode::GD));
		self::assertSame(function_exists('imagepng'), ImageGraphics::supports(ImageGraphicsLibraryInterface::CapabilityPng, ImageGraphicsMode::GD));
		self::assertTrue(ImageGraphics::supports(ImageGraphicsLibraryInterface::CapabilityPalette, ImageGraphicsMode::GD));

		// The abilities GD gets in software: separating CMYK and the matrix/TRC transform.
		self::assertTrue(ImageGraphics::supports(ImageGraphicsLibraryInterface::CapabilityCmyk, ImageGraphicsMode::GD));
		self::assertTrue(ImageGraphics::supports(ImageGraphicsLibraryInterface::CapabilityICCTransform, ImageGraphicsMode::GD));

		// The two that need the library itself: carrying a profile, and deep samples.
		foreach ([ImageGraphicsLibraryInterface::CapabilityICCEmbed, ImageGraphicsLibraryInterface::CapabilityHighBitDepth] as $capability) {
			self::assertFalse(ImageGraphics::supports($capability, ImageGraphicsMode::GD), $capability);
		}
		self::assertFalse(ImageGraphics::supports('no-such-capability', ImageGraphicsMode::GD));

		// A null mode asks the default library; an unavailable or unknown one answers
		// false instead of throwing, so a caller may ask about a library it lacks.
		self::assertSame(
			ImageGraphics::supports(ImageGraphicsLibraryInterface::CapabilityPalette, ImageGraphics::getDefaultMode()),
			ImageGraphics::supports(ImageGraphicsLibraryInterface::CapabilityPalette),
		);
		self::assertFalse(ImageGraphics::supports(ImageGraphicsLibraryInterface::CapabilityPalette, 'bogus'));
		if (!ImageGraphics::hasImagick()) {
			self::assertFalse(ImageGraphics::supports(ImageGraphicsLibraryInterface::CapabilityCmyk, ImageGraphicsMode::Imagick));
		}
	}

	public function testCapabilitiesImagick()
	{
		$this->requireImagick();
		$imagick = ImageGraphics::getLibrary(ImageGraphicsMode::Imagick);
		self::assertInstanceOf(ImageGraphicsImagick::class, $imagick);
		self::assertSame(ImageGraphicsMode::Imagick, $imagick->getMode());
		self::assertTrue($imagick->getIsAvailable());

		// The color forms GD cannot hold.
		self::assertTrue($imagick->supports(ImageGraphicsLibraryInterface::CapabilityCmyk));
		self::assertTrue($imagick->supports(ImageGraphicsLibraryInterface::CapabilityICCEmbed));
		self::assertTrue($imagick->supports(ImageGraphicsLibraryInterface::CapabilityICCTransform));
		self::assertSame(\Imagick::queryFormats('PNG') !== [], $imagick->supports(ImageGraphicsLibraryInterface::CapabilityPng));
		self::assertTrue($imagick->supports(ImageGraphicsLibraryInterface::CapabilityPalette));
		self::assertSame(\Imagick::queryFormats('JPEG') !== [], $imagick->supports(ImageGraphicsLibraryInterface::CapabilityJpeg));
		self::assertSame(\Imagick::queryFormats('WEBP') !== [], $imagick->supports(ImageGraphicsLibraryInterface::CapabilityWebP));
		self::assertSame(((int) \Imagick::getQuantumDepth()['quantumDepthLong']) > 8, $imagick->supports(ImageGraphicsLibraryInterface::CapabilityHighBitDepth));
		self::assertFalse($imagick->supports('no-such-capability'));

		self::assertTrue($imagick->isImage(ImageGraphics::fromRgbPixels("\x00\x00\x00", 1, 1, ImageGraphicsMode::Imagick)));
		self::assertFalse($imagick->isImage($this->gdImage(1, 1)));
	}

	public function testLibraryRejectsAnotherLibrarysImage()
	{
		$this->requireImagick();
		// The facade routes by image type, so a mismatch only reaches a library when it
		// is called directly: a programming error, not a conversion.
		$imagick = ImageGraphics::getLibrary(ImageGraphicsMode::Imagick);
		self::expectException(\InvalidArgumentException::class);
		$imagick->getSize($this->gdImage(2, 2));
	}

	public function testGdLibraryRejectsImagickImage()
	{
		$this->requireImagick();
		TestGraphics::requireGd();
		$image = ImageGraphics::fromRgbPixels("\x00\x00\x00", 1, 1, ImageGraphicsMode::Imagick);
		self::expectException(\InvalidArgumentException::class);
		ImageGraphics::getLibrary(ImageGraphicsMode::GD)->rgbPixels($image);
	}

	/**
	 * Builds a minimal but valid ICC v2 RGB matrix/TRC display profile, so the profile
	 * paths are exercised without a binary fixture.
	 */
	private function iccProfile(): string
	{
		$s15 = fn (float $v): string => pack('N', (int) round($v * 65536));
		$xyz = fn (float $x, float $y, float $z): string => 'XYZ ' . "\0\0\0\0" . $s15($x) . $s15($y) . $s15($z);
		$curv = fn (float $gamma): string => 'curv' . "\0\0\0\0" . pack('N', 1) . pack('n', (int) round($gamma * 256));

		$tags = [
			'desc' => 'desc' . "\0\0\0\0" . pack('N', 13) . "Minimal sRGB\0" . str_repeat("\0", 78),
			'wtpt' => $xyz(0.9642, 1.0, 0.8249),
			'rXYZ' => $xyz(0.4360, 0.2225, 0.0139),
			'gXYZ' => $xyz(0.3851, 0.7169, 0.0971),
			'bXYZ' => $xyz(0.1431, 0.0606, 0.7141),
			'rTRC' => $curv(2.2),
			'gTRC' => $curv(2.2),
			'bTRC' => $curv(2.2),
			'cprt' => 'text' . "\0\0\0\0" . "Public Domain\0",
		];
		$offset = 132 + count($tags) * 12;
		$table = pack('N', count($tags));
		$data = '';
		foreach ($tags as $signature => $blob) {
			$table .= $signature . pack('N', $offset) . pack('N', strlen($blob));
			$padding = (4 - strlen($blob) % 4) % 4;
			$data .= $blob . str_repeat("\0", $padding);
			$offset += strlen($blob) + $padding;
		}
		$body = $table . $data;
		// The 128-byte header: size, CMM, version 2.3.0, class, data and connection
		// spaces, date, 'acsp', platform, flags, maker, model, attributes and intent,
		// the D50 illuminant, creator, then the profile id and reserved bytes.
		$header = pack('N', 128 + strlen($body)) . '    ' . pack('N', 0x02300000) . 'mntr' . 'RGB ' . 'XYZ '
			. pack('nnnnnn', 2026, 1, 1, 0, 0, 0) . 'acsp' . 'APPL' . pack('N', 0)
			. '    ' . '    ' . str_repeat("\0", 12) . $s15(0.9642) . $s15(1.0) . $s15(0.8249)
			. '    ' . str_repeat("\0", 44);
		return $header . $body;
	}

	public function testEncodeFormatsGd()
	{
		$image = $this->gdImage(8, 6);
		self::assertSame("\xFF\xD8", substr((string) ImageGraphics::encode($image, ImageGraphicsLibraryInterface::FormatJpeg, 90), 0, 2));
		self::assertSame("\x89PNG", substr((string) ImageGraphics::encode($image, ImageGraphicsLibraryInterface::FormatPng), 0, 4));

		// Every format the build carries decodes back to the same dimensions.
		foreach ([ImageGraphicsLibraryInterface::FormatJpeg, ImageGraphicsLibraryInterface::FormatPng, ImageGraphicsLibraryInterface::FormatWebP] as $format) {
			$encoded = ImageGraphics::encode($image, $format);
			if (!ImageGraphics::supports($format, ImageGraphicsMode::GD)) {
				self::assertFalse($encoded, "$format should be unsupported");
				continue;
			}
			self::assertIsString($encoded, $format);
			self::assertSame([8, 6], ImageGraphics::getSize(ImageGraphics::decode($encoded, ImageGraphicsMode::GD)), $format);
		}

		// PNG is lossless: the quality moves GD's compression level, never the pixels.
		$source = ImageGraphics::rgbPixels($image);
		foreach ([10, 100] as $quality) {
			$decoded = ImageGraphics::decode((string) ImageGraphics::encode($image, ImageGraphicsLibraryInterface::FormatPng, $quality), ImageGraphicsMode::GD);
			self::assertInstanceOf(\GdImage::class, $decoded, "quality $quality");
			self::assertSame(bin2hex($source), bin2hex(ImageGraphics::rgbPixels($decoded)), "quality $quality");
		}

		self::assertFalse(ImageGraphics::encode($image, 'tiff'));
		self::assertFalse(ImageGraphics::encode($image, ''));

		// The JPEG convenience is the same encoding.
		self::assertSame("\xFF\xD8", substr(ImageGraphics::encodeJpeg($image, 90), 0, 2));
	}

	public function testEncodeFormatsImagick()
	{
		$this->requireImagick();
		$image = ImageGraphics::fromRgbPixels(str_repeat("\x0A\x78\xC8", 48), 8, 6, ImageGraphicsMode::Imagick);
		self::assertSame("\xFF\xD8", substr((string) ImageGraphics::encode($image, ImageGraphicsLibraryInterface::FormatJpeg, 90), 0, 2));

		foreach ([ImageGraphicsLibraryInterface::FormatJpeg, ImageGraphicsLibraryInterface::FormatPng, ImageGraphicsLibraryInterface::FormatWebP] as $format) {
			$encoded = ImageGraphics::encode($image, $format);
			if (!ImageGraphics::supports($format, ImageGraphicsMode::Imagick)) {
				self::assertFalse($encoded, "$format should be unsupported");
				continue;
			}
			self::assertIsString($encoded, $format);
			self::assertSame([8, 6], ImageGraphics::getSize(ImageGraphics::decode($encoded, ImageGraphicsMode::Imagick)), $format);
		}
		self::assertSame("\x89PNG", substr((string) ImageGraphics::encode($image, ImageGraphicsLibraryInterface::FormatPng), 0, 4));
		self::assertFalse(ImageGraphics::encode($image, 'not-a-format'));

		// Encoding leaves the source untouched.
		self::assertSame([8, 6], ImageGraphics::getSize($image));
		self::assertSame(str_repeat("\x0A\x78\xC8", 48), ImageGraphics::rgbPixels($image));
	}

	public function testGdCannotCarryAnEmbeddedProfile()
	{
		$image = $this->gdImage(2, 2);
		self::assertFalse(ImageGraphics::supports(ImageGraphicsLibraryInterface::CapabilityICCEmbed, ImageGraphicsMode::GD));
		self::assertNull(ImageGraphics::getICCProfile($image));
		self::assertFalse(ImageGraphics::setICCProfile($image, $this->iccProfile()));
		self::assertFalse(ImageGraphics::setICCProfile($image, null));
	}

	public function testGdTransformsBetweenColorSpacesInSoftware()
	{
		// GD has no color management, so the conversion runs through ICCTransform.
		$sRgb = ICCProfileBuilder::sRgb();
		$wide = ICCProfileBuilder::wideGamut();

		$image = imagecreatetruecolor(3, 1);
		imagesetpixel($image, 0, 0, 0xFF0000);
		imagesetpixel($image, 1, 0, 0xFFFFFF);
		imagesetpixel($image, 2, 0, 0x808080);

		self::assertTrue(ImageGraphics::transformICCProfile($image, $sRgb, $wide));
		// The published Adobe RGB encoding of sRGB red; white stays white and the neutral
		// stays neutral.
		self::assertEqualsWithDelta(
			[219, 0, 0, 255, 255, 255, 127, 127, 127],
			array_map('ord', str_split(ImageGraphics::rgbPixels($image))),
			2,
		);

		// A profile it cannot evaluate is refused rather than approximated, and so is a
		// byte string that is not a profile at all.
		self::assertFalse(ImageGraphics::transformICCProfile($image, $sRgb, ICCProfileBuilder::cmykLut()));
		self::assertFalse(ImageGraphics::transformICCProfile($image, ICCProfileBuilder::cmykLut(), $sRgb));
		self::assertFalse(ImageGraphics::transformICCProfile($image, 'not a profile', $sRgb));
		self::assertFalse(ImageGraphics::transformICCProfile($image, $sRgb, 'not a profile'));
	}

	public function testImagickTransformsBetweenColorSpaces()
	{
		$this->requireImagick();
		$image = ImageGraphics::fromRgbPixels("\xFF\x00\x00\xFF\xFF\xFF", 2, 1, ImageGraphicsMode::Imagick);

		self::assertTrue(ImageGraphics::transformICCProfile($image, ICCProfileBuilder::sRgb(), ICCProfileBuilder::wideGamut()));
		// ImageMagick leaves the destination profile attached to the image.
		self::assertSame(bin2hex(ICCProfileBuilder::wideGamut()), bin2hex((string) ImageGraphics::getICCProfile($image)));

		// Converting again from the space it now carries is a no-op on the first profile.
		self::assertTrue(ImageGraphics::transformICCProfile($image, ICCProfileBuilder::wideGamut(), ICCProfileBuilder::sRgb()));
		self::assertFalse(ImageGraphics::transformICCProfile($image, ICCProfileBuilder::sRgb(), 'not a profile'));
	}

	public function testCmykPixelsRoundTrip()
	{
		TestGraphics::requireGd();
		foreach ([ImageGraphicsMode::GD, ImageGraphicsMode::Imagick] as $mode) {
			if (!ImageGraphics::hasMode($mode)) {
				continue;
			}
			$rgb = "\xFF\x00\x00" . "\x00\xFF\x00" . "\x00\x00\xFF" . "\xFF\xFF\xFF" . "\x00\x00\x00" . "\x80\x40\xC0";
			$image = ImageGraphics::fromRgbPixels($rgb, 6, 1, $mode);

			$cmyk = ImageGraphics::cmykPixels($image);
			self::assertIsString($cmyk, $mode);
			self::assertSame(24, strlen($cmyk), $mode);

			$restored = ImageGraphics::fromCmykPixels($cmyk, 6, 1, $mode);
			self::assertTrue(ImageGraphics::isImage($restored), $mode);
			self::assertSame([6, 1], ImageGraphics::getSize($restored), $mode);

			// The separation is reversible to within the rounding of one 8-bit step.
			self::assertEqualsWithDelta(
				array_map('ord', str_split($rgb)),
				array_map('ord', str_split(ImageGraphics::rgbPixels($restored))),
				2,
				$mode,
			);
		}
	}

	public function testCmykSeparationOfKnownColors()
	{
		TestGraphics::requireGd();
		// The straightforward separation GD performs: no ink for white, black only for
		// black, and one full primary ink for each secondary.
		$image = ImageGraphics::fromRgbPixels("\xFF\xFF\xFF" . "\x00\x00\x00" . "\x00\xFF\xFF" . "\xFF\x00\xFF", 4, 1, ImageGraphicsMode::GD);
		self::assertSame(
			bin2hex("\x00\x00\x00\x00" . "\x00\x00\x00\xFF" . "\xFF\x00\x00\x00" . "\x00\xFF\x00\x00"),
			bin2hex((string) ImageGraphics::cmykPixels($image)),
		);
	}

	public function testGetCapableLibrary()
	{
		TestGraphics::requireGd();
		// The default library answers when it can do the job.
		self::assertSame(
			ImageGraphics::getLibrary(ImageGraphicsMode::GD),
			ImageGraphics::getCapableLibrary(ImageGraphicsLibraryInterface::CapabilityPalette),
		);

		// For something GD cannot do, the other library answers -- or nothing does.
		$embedding = ImageGraphics::getCapableLibrary(ImageGraphicsLibraryInterface::CapabilityICCEmbed);
		if (ImageGraphics::hasImagick()) {
			self::assertInstanceOf(ImageGraphicsImagick::class, $embedding);
			self::assertSame(
				ImageGraphics::getLibrary(ImageGraphicsMode::Imagick),
				ImageGraphics::getCapableLibrary(ImageGraphicsLibraryInterface::CapabilityHighBitDepth),
			);
		} else {
			self::assertNull($embedding);
			self::assertNull(ImageGraphics::getCapableLibrary(ImageGraphicsLibraryInterface::CapabilityHighBitDepth));
		}

		self::assertNull(ImageGraphics::getCapableLibrary('no-such-capability'));

		// The preference follows the default mode.
		ImageGraphics::setDefaultMode(ImageGraphicsMode::GD);
		self::assertInstanceOf(ImageGraphicsGD::class, ImageGraphics::getCapableLibrary(ImageGraphicsLibraryInterface::CapabilityCmyk));
		if (ImageGraphics::hasImagick()) {
			ImageGraphics::setDefaultMode(ImageGraphicsMode::Imagick);
			self::assertInstanceOf(ImageGraphicsImagick::class, ImageGraphics::getCapableLibrary(ImageGraphicsLibraryInterface::CapabilityCmyk));
		}
	}

	public function testICCProfileImagick()
	{
		$this->requireImagick();
		$profile = $this->iccProfile();
		$image = ImageGraphics::fromRgbPixels(str_repeat("\x40\x80\xC0", 4), 2, 2, ImageGraphicsMode::Imagick);

		// A fresh image carries no profile, and removing nothing is a no-op success.
		self::assertNull(ImageGraphics::getICCProfile($image));
		self::assertTrue(ImageGraphics::setICCProfile($image, null));

		self::assertTrue(ImageGraphics::setICCProfile($image, $profile));
		self::assertSame(bin2hex($profile), bin2hex((string) ImageGraphics::getICCProfile($image)));

		// Attaching over an existing profile is the ICC transform path.
		self::assertTrue(ImageGraphics::setICCProfile($image, $profile));

		self::assertTrue(ImageGraphics::setICCProfile($image, null));
		self::assertNull(ImageGraphics::getICCProfile($image));

		// An unusable profile fails rather than throwing.
		self::assertFalse(ImageGraphics::setICCProfile($image, 'not an ICC profile'));
	}

	public function testValidateModeErrors()
	{
		self::expectException(\InvalidArgumentException::class);
		ImageGraphics::fromRgbPixels("\x00\x00\x00", 1, 1, 'bogus');
	}

	public function testUnavailableModeThrows()
	{
		if (ImageGraphics::hasImagick()) {
			self::markTestSkipped('ext-imagick is loaded; the unavailable path cannot be exercised.');
		}
		self::expectException(\RuntimeException::class);
		ImageGraphics::fromRgbPixels("\x00\x00\x00", 1, 1, ImageGraphicsMode::Imagick);
	}

	public function testDefaultModeFollowsTheAvailableLibraries()
	{
		TestGraphics::requireGd();
		// The extension detection is the seam every resolution routes through, so a
		// subclass reporting a library missing stands in for an installation without it.
		if (ImageGraphics::hasImagick()) {
			self::assertSame(ImageGraphicsMode::Imagick, TNoGdImageGraphics::getDefaultMode());
			self::assertInstanceOf(ImageGraphicsImagick::class, TNoGdImageGraphics::getLibrary());
		} else {
			self::assertNull(TNoGdImageGraphics::getDefaultMode());
		}
		self::assertNull(TNoLibraryImageGraphics::getDefaultMode());
		self::assertFalse(TNoLibraryImageGraphics::hasMode());

		// An explicit default outranks the detection.
		ImageGraphics::setDefaultMode(ImageGraphicsMode::GD);
		self::assertSame(ImageGraphicsMode::GD, TNoLibraryImageGraphics::getDefaultMode());
	}

	public function testMissingLibrariesAreReportedNotGuessed()
	{
		try {
			TNoLibraryImageGraphics::getLibrary();
			self::fail('a library was resolved with none available');
		} catch (\RuntimeException $e) {
			self::assertInstanceOf(\RuntimeException::class, $e);
		}

		try {
			TNoGdImageGraphics::getLibrary(ImageGraphicsMode::GD);
			self::fail('an unloaded library was resolved by name');
		} catch (\RuntimeException $e) {
			self::assertInstanceOf(\RuntimeException::class, $e);
		}

		// Asking about a capability of a library that is not there is answered, not
		// thrown, and no library is capable of anything.
		self::assertFalse(TNoLibraryImageGraphics::supports(ImageGraphicsLibraryInterface::CapabilityJpeg));
		self::assertFalse(TNoLibraryImageGraphics::supports(ImageGraphicsLibraryInterface::CapabilityJpeg, ImageGraphicsMode::GD));
		self::assertNull(TNoLibraryImageGraphics::getCapableLibrary(ImageGraphicsLibraryInterface::CapabilityJpeg));
	}

	public function testGdReportsAnImpossibleAllocationAsFailure()
	{
		TestGraphics::requireGd();
		// GD refuses an allocation whose size overflows; both entry points answer false
		// rather than handing back a broken image.
		$huge = 200000000;
		self::assertFalse(@ImageGraphics::getLibrary(ImageGraphicsMode::GD)->fromRgbPixels('', $huge, $huge));
		self::assertFalse(@ImageGraphics::getLibrary(ImageGraphicsMode::GD)->resampled($this->gdImage(4, 4), $huge, $huge));
		// The library is not asked at all for a size past the ceiling on what it is given.
		self::assertFalse(ImageGraphics::resampled($this->gdImage(4, 4), $huge, $huge));
	}

	public function testUnavailableImagickReportsNoCapabilities()
	{
		// Without the extension the library provides nothing at all, which is what lets
		// ImageGraphics::supports() ask about a library this installation lacks.
		$unavailable = new class () extends ImageGraphicsImagick {
			public function getIsAvailable(): bool
			{
				return false;
			}
		};
		self::assertFalse($unavailable->getIsAvailable());
		foreach ([
			ImageGraphicsLibraryInterface::CapabilityJpeg,
			ImageGraphicsLibraryInterface::CapabilityPng,
			ImageGraphicsLibraryInterface::CapabilityWebP,
			ImageGraphicsLibraryInterface::CapabilityCmyk,
			ImageGraphicsLibraryInterface::CapabilityICCEmbed,
			ImageGraphicsLibraryInterface::CapabilityHighBitDepth,
		] as $capability) {
			self::assertFalse($unavailable->supports($capability), $capability);
		}
	}

	public function testImagickFailuresAreContained()
	{
		$this->requireImagick();
		$library = ImageGraphics::getLibrary(ImageGraphicsMode::Imagick);

		// A wand holding no image cannot be encoded: the ImagickException is answered as
		// false, and the working copy is still released.
		self::assertFalse($library->encode(new \Imagick(), ImageGraphicsLibraryInterface::FormatJpeg, 80));

		// A pixel array that does not fill the geometry is refused rather than padded.
		self::assertFalse($library->fromCmykPixels("\x01\x02\x03\x04", 4, 4));
		self::assertFalse($library->fromCmykPixels('', 2, 2));

		// The separation reports the same way when the conversion itself cannot run;
		// getSize() is what stands between an empty wand and the export, so overriding it
		// lets the empty wand reach the conversion.
		$stubbed = new class () extends ImageGraphicsImagick {
			public function getSize(\GdImage|\Imagick $image): array
			{
				return [1, 1];
			}
		};
		self::assertFalse($stubbed->cmykPixels(new \Imagick()));
	}

	public function testRgbRoundTripImagick()
	{
		$this->requireImagick();
		$rgb = "\xFF\x00\x00" . "\x00\xFF\x00" . "\x00\x00\xFF" . "\x10\x20\x30";
		$image = ImageGraphics::fromRgbPixels($rgb, 2, 2, ImageGraphicsMode::Imagick);
		self::assertInstanceOf(\Imagick::class, $image);
		self::assertSame(ImageGraphicsMode::Imagick, ImageGraphics::getModeOf($image));
		self::assertSame([2, 2], ImageGraphics::getSize($image));
		self::assertSame($rgb, ImageGraphics::rgbPixels($image));
	}

	public function testDecodeAndEncodeJpegImagick()
	{
		$this->requireImagick();
		$image = ImageGraphics::fromRgbPixels(str_repeat("\x0A\x78\xC8", 48), 8, 6, ImageGraphicsMode::Imagick);
		$jpeg = ImageGraphics::encodeJpeg($image, 90);
		self::assertSame("\xFF\xD8", substr($jpeg, 0, 2));

		$decoded = ImageGraphics::decode($jpeg, ImageGraphicsMode::Imagick);
		self::assertInstanceOf(\Imagick::class, $decoded);
		self::assertSame([8, 6], ImageGraphics::getSize($decoded));

		self::assertFalse(ImageGraphics::decode('not an image', ImageGraphicsMode::Imagick));
	}

	public function testResampledImagick()
	{
		$this->requireImagick();
		$image = ImageGraphics::fromRgbPixels(str_repeat("\x80\x80\x80", 800), 40, 20, ImageGraphicsMode::Imagick);
		$resampled = ImageGraphics::resampled($image, 20, 10);
		self::assertInstanceOf(\Imagick::class, $resampled);
		self::assertSame([20, 10], ImageGraphics::getSize($resampled));
	}

	public function testMonoPixelsImagick()
	{
		$this->requireImagick();
		$rgb = str_repeat("\x00\x00\x00", 2) . str_repeat("\xFF\xFF\xFF", 2)
			. str_repeat("\x00\x00\x00", 2) . str_repeat("\xFF\xFF\xFF", 2);
		$image = ImageGraphics::fromRgbPixels($rgb, 4, 2, ImageGraphicsMode::Imagick);
		$mono = ImageGraphics::monoPixels($image, false);
		self::assertSame("\x00\x00\x01\x01\x00\x00\x01\x01", $mono);
	}

	public function testMonoPixelsImagickFlatImage()
	{
		$this->requireImagick();
		// A flat image quantizes to one level, so the midpoint of the levels present says
		// nothing about it: an all-black canvas comes back all-white if the threshold
		// follows the quantized levels instead of a fixed mid-grey.
		$black = ImageGraphics::fromRgbPixels(str_repeat("\x00\x00\x00", 6), 3, 2, ImageGraphicsMode::Imagick);
		self::assertSame(str_repeat("\x00", 6), ImageGraphics::monoPixels($black, false));

		$white = ImageGraphics::fromRgbPixels(str_repeat("\xFF\xFF\xFF", 6), 3, 2, ImageGraphicsMode::Imagick);
		self::assertSame(str_repeat("\x01", 6), ImageGraphics::monoPixels($white, false));
	}

	public function testImagickHandsOutTheColorsOfASeparatedPictureAsRedGreenAndBlue()
	{
		$this->requireImagick();
		// ImageMagick hands out the channels an image holds under the names they are asked
		// by: the cyan, magenta and yellow of a CMYK picture came out as its red, green and
		// blue, and its quantizing goes back to the colorspace it began in.
		$separated = new \Imagick();
		$separated->newImage(4, 2, new \ImagickPixel('rgb(200,30,30)'));
		$separated->transformImageColorspace(\Imagick::COLORSPACE_CMYK);
		[$palette, $pixels] = ImageGraphics::paletteQuantize($separated);
		$page = ImageGraphics::fromRgbPixels(str_repeat("\x00\x00\x00\x00\x00\x00\xFF\xFF\xFF\xFF\xFF\xFF", 2), 4, 2, ImageGraphicsMode::Imagick);
		$page->transformImageColorspace(\Imagick::COLORSPACE_CMYK);
		$found = [
			'rgb' => substr(ImageGraphics::rgbPixels($separated), 0, 3),
			'palette' => substr($palette, ord($pixels[0]) * 3, 3),
			'mono' => bin2hex(ImageGraphics::monoPixels($page, false)),
			'colorspace' => $separated->getImageColorspace(),
		];
		$this->assertNearColor([200, 30, 30], $found['rgb'], 'rgbPixels');
		$this->assertNearColor([200, 30, 30], $found['palette'], 'paletteQuantize');
		self::assertSame('0000010100000101', $found['mono'], 'black is black and white is white');
		self::assertSame(\Imagick::COLORSPACE_CMYK, $found['colorspace'], 'the picture given is left as it was');
	}

	public function testPaletteQuantizeImagick()
	{
		$this->requireImagick();
		$rgb = str_repeat("\xFF\x00\x00", 2) . str_repeat("\x00\x00\xFF", 2)
			. str_repeat("\xFF\x00\x00", 2) . str_repeat("\x00\x00\xFF", 2);
		$image = ImageGraphics::fromRgbPixels($rgb, 4, 2, ImageGraphicsMode::Imagick);
		[$palette, $pixels] = ImageGraphics::paletteQuantize($image);
		self::assertSame(768, strlen($palette));
		self::assertSame(8, strlen($pixels));
		for ($i = 0; $i < 8; $i++) {
			$expected = [ord($rgb[$i * 3]), ord($rgb[$i * 3 + 1]), ord($rgb[$i * 3 + 2])];
			$this->assertNearColor($expected, substr($palette, ord($pixels[$i]) * 3, 3), "pixel $i");
		}
	}

	public function testDecodeAsksTheDecodingLibraryForTheSize()
	{
		TestGraphics::requireGd();
		if ((imagetypes() & IMG_WBMP) === 0) {
			self::markTestSkipped('This build of GD reads no WBMP.');
		}
		// The size was once asked of PHP's own helper alone, which reads no WBMP past 2,048
		// pixels a side, and bytes it could not size went to the library unasked.  These
		// are sixteen bytes stating 16,384 by 16,384, which GD allocates from the header.
		$wbmp = "\0\0" . "\x81\x80\x00" . "\x81\x80\x00" . str_repeat("\0", 8);
		self::assertFalse(@getimagesizefromstring($wbmp));
		self::assertSame([16384, 16384], ImageGraphics::getEncodedSize($wbmp, ImageGraphicsMode::GD));
		ImageGraphics::setMaxDecodedPixels(1 << 20);
		try {
			ImageGraphics::decode($wbmp, ImageGraphicsMode::GD);
			self::fail('a picture of 268 million pixels was given to a graphics library');
		} catch (\UnexpectedValueException $e) {
			self::assertStringContainsString('A 16384x16384 picture exceeds the ceiling of 1048576 pixels a graphics library is given to decode', $e->getMessage());
		}

		// One of the same kind under the ceiling is decoded, its size now known.
		$wide = "\0\0" . "\x90\x01" . "\x01" . str_repeat("\0", 257);
		self::assertFalse(@getimagesizefromstring($wide));
		$image = ImageGraphics::decode($wide, ImageGraphicsMode::GD);
		self::assertInstanceOf(\GdImage::class, $image);
		self::assertSame([2049, 1], ImageGraphics::getSize($image));

		// And bytes that state no size are not handed to the library at all.
		self::assertNull(ImageGraphics::getEncodedSize('not an image', ImageGraphicsMode::GD));
		self::assertFalse(ImageGraphics::decode('not an image', ImageGraphicsMode::GD));
	}

	public function testGdSizesAPictureByTheHeaderGdDecodesFrom()
	{
		// Reading a header is PHP's own work, so this needs no graphics library.
		$library = new ImageGraphicsGD();
		$png = "\x89PNG\r\n\x1A\n" . pack('N', 13) . 'IHDR' . pack('NN', 640, 480) . "\x08\x02\0\0\0" . pack('N', 0);
		self::assertSame([640, 480], $library->getEncodedSize($png));
		$gif = static fn (int $width, int $height): string => 'GIF89a' . pack('vv', $width, $height) . "\0\0\0";
		self::assertSame([7, 5], $library->getEncodedSize($gif(7, 5)));
		// A size of nothing is no size.
		self::assertNull($library->getEncodedSize($gif(0, 5)));
		self::assertNull($library->getEncodedSize($gif(7, 0)));
		// A Photoshop document is sized by PHP and not decoded by GD: its size is not one
		// GD goes by.
		$psd = '8BPS' . "\0\1" . str_repeat("\0", 6) . pack('n', 3) . pack('NN', 20, 10) . pack('nn', 8, 3);
		self::assertSame([10, 20, 5], array_slice((array) @getimagesizefromstring($psd), 0, 3));
		self::assertNull($library->getEncodedSize($psd));

		// A WBMP past the 2,048 pixels a side PHP's helper stops at is read by GD's grammar:
		// a type of zero, a fixed header ending at the first byte without its high bit,
		// then two numbers of seven bits a byte.
		self::assertSame([16384, 16384], $library->getEncodedSize("\0\0" . "\x81\x80\x00" . "\x81\x80\x00"));
		self::assertSame([2049, 3], $library->getEncodedSize("\0\x80\x80\x00" . "\x90\x01" . "\x03"));
		self::assertSame([0x7FFFFFFF, 1], $library->getEncodedSize("\0\0" . "\x87\xFF\xFF\xFF\x7F" . "\x01"));
		self::assertNull($library->getEncodedSize("\0\0" . "\x90\x01"), 'no height');
		self::assertNull($library->getEncodedSize("\0\0" . "\x90"), 'a width that does not end');
		self::assertNull($library->getEncodedSize("\0\x80\x80"), 'a fixed header that does not end');
		self::assertNull($library->getEncodedSize("\0\0" . "\x81\x81\x81\x81\x81\x01" . "\x01"), 'a number of more than five bytes');
		self::assertNull($library->getEncodedSize("\0\0" . "\xA0\x00" . "\x00"), 'no rows');
		self::assertNull($library->getEncodedSize("\0\0" . "\x00" . "\xA0\x00"), 'no columns');
		self::assertNull($library->getEncodedSize("\0"));
		self::assertNull($library->getEncodedSize(''));

		// GD's own format, which PHP's helper does not know.
		$gd2 = static fn (int $width, int $height): string => "gd2\0" . pack('n', 2) . pack('nn', $width, $height) . pack('n4', 128, 1, 1, 1);
		self::assertFalse(@getimagesizefromstring($gd2(300, 200)));
		self::assertSame([300, 200], $library->getEncodedSize($gd2(300, 200)));
		self::assertNull($library->getEncodedSize($gd2(0, 200)));
		self::assertNull($library->getEncodedSize($gd2(300, 0)));
		self::assertNull($library->getEncodedSize("gd2\0\0\2\1\0\0"), 'cut short of its size');
		self::assertNull($library->getEncodedSize('gd1 and some more'));
	}

	public function testGdIsGivenOnlyTheFormatsItIsNamedFor()
	{
		// PHP's size helper knows formats GD does not decode, and to size a compressed Flash
		// file it inflates all of it: 71 KB of one were a fatal error at a limit of 128M,
		// before any ceiling was asked.  Bytes are told by their start, and those of a
		// format that is not named are handed to neither.
		$library = new ImageGraphicsGD();
		$others = [
			'Photoshop' => '8BPS' . "\0\1" . str_repeat("\0", 6) . pack('n', 3) . pack('NN', 20, 10) . pack('nn', 8, 3),
			'TIFF' => "II*\0\x08\0\0\0\2\0" . pack('vvVV', 256, 3, 1, 5) . pack('vvVV', 257, 3, 1, 5) . "\0\0\0\0",
			'AVIF' => "\0\0\0\x18ftypavif\0\0\0\0avifmif1",
			'a box whose length reads as the size of a WBMP' => "\0\x01\x01\x18ftypavif",
			'nothing' => '',
		];
		if (function_exists('gzcompress')) {
			$others['Flash'] = 'CWS' . "\x06" . pack('V', 1 << 23) . gzcompress("\x30\x0A\x00\xA0" . str_repeat("\0", 1 << 23));
		}
		if (function_exists('imageavif') && (imagetypes() & IMG_AVIF) !== 0) {
			// One this build of GD does decode, given all of the bytes.
			ob_start();
			imageavif(imagecreatetruecolor(8, 8));
			$others['a whole AVIF'] = (string) ob_get_clean();
		}
		$seen = [];
		foreach ($others as $name => $bytes) {
			memory_reset_peak_usage();
			$held = memory_get_usage();
			$seen[$name] = [$library->getEncodedSize($bytes), $library->decode($bytes), memory_get_peak_usage() - $held < 1 << 22];
		}
		self::assertSame(array_fill_keys(array_keys($others), [null, false, true]), $seen);
		// A subclass that trusts its files names another.
		self::assertSame([10, 20], (new TPhotoshopSizingGD())->getEncodedSize($others['Photoshop']));
	}

	public function testAJpegIsSizedByTheWalkItsDecoderMakes()
	{
		// PHP's helper gives a restart marker a length, and steps over the segments after
		// it: one that stood before the frame hid a frame of 15,000 by 15,000 behind the
		// 8 by 8 of another, and the ceiling was asked about the second.
		$frame = static fn (int $width, int $height, int $marker = 0xC0): string => "\xFF" . chr($marker) . pack('nCnnC', 11, 8, $height, $width, 1) . "\1\x11\0";
		$comment = "\xFF\xFE" . pack('n', 4) . 'hi';
		$fake = $frame(15000, 15000);
		$files = [
			'hidden behind a restart marker' => ["\xFF\xD8\xFF\xD0" . pack('n', strlen($fake) + 2) . $fake . $frame(8, 8), [15000, 15000]],
			'plain' => ["\xFF\xD8" . $comment . $frame(6, 4), [6, 4]],
			'progressive' => ["\xFF\xD8" . $frame(6, 4, 0xC2), [6, 4]],
			'fill, stray bytes and markers of no length' => ["\xFF\xD8xx\xFF\xFF\xFF\x01\xFF\x00\xFF\xD7" . $comment . $frame(6, 4), [6, 4]],
			'a length under two' => ["\xFF\xD8\xFF\xFE\0\0" . $frame(6, 4), [6, 4]],
			'every kind of segment' => ["\xFF\xD8" . implode('', array_map(static fn (int $marker): string => "\xFF" . chr($marker) . "\0\2", [0xC4, 0xCC, 0xDB, 0xDC, 0xDD, 0xE0, 0xEF])) . $frame(6, 4), [6, 4]],
			'no width' => ["\xFF\xD8" . $frame(0, 4), null],
			'no height' => ["\xFF\xD8" . $frame(6, 0), null],
			'the scan first' => ["\xFF\xD8\xFF\xDA\0\2" . $frame(6, 4), null],
			'the end first' => ["\xFF\xD8\xFF\xD9" . $frame(6, 4), null],
			'a marker the decoder does not know' => ["\xFF\xD8\xFF\xC8\0\2" . $frame(6, 4), null],
			'a segment to the end' => ["\xFF\xD8\xFF\xFE" . pack('n', 500) . 'cut', null],
			'cut in the frame' => ["\xFF\xD8" . substr($frame(6, 4), 0, 8), null],
			'cut after a restart marker' => ["\xFF\xD8\xFF\xD0", null],
			'nothing after the start' => ["\xFF\xD8", null],
			'no JPEG' => ['GIF89a', null],
		];
		$seen = [];
		foreach ($files as $name => [$bytes, $size]) {
			$seen[$name] = [$bytes, TestErrors::during(static fn (): ?array => ImageGraphics::getJpegSize($bytes))];
		}
		self::assertSame($files, $seen);
		$hidden = $files['hidden behind a restart marker'][0];
		self::assertSame([8, 8], array_slice((array) @getimagesizefromstring($hidden), 0, 2));
		self::assertSame([15000, 15000], (new ImageGraphicsGD())->getEncodedSize($hidden));
		TestGraphics::requireLibrary();
		ImageGraphics::setMaxDecodedPixels(1 << 20);
		$this->expectException(\UnexpectedValueException::class);
		$this->expectExceptionMessage('A 15000x15000 picture exceeds the ceiling of 1048576 pixels');
		ImageGraphics::decode($hidden, ImageGraphics::hasGd() ? ImageGraphicsMode::GD : ImageGraphicsMode::Imagick);
	}

	public function testACompressedGd2ImageIsSizedOnlyWhereItHoldsItsChunks()
	{
		// GD allocates for the list of the chunks and for the longest of them before it
		// reads one: a few bytes that state a small picture asked it for gigabytes.
		$library = new ImageGraphicsGD();
		$gd2 = static fn (int $width, int $height, int $side, int $form, int $across, int $down, string $rest = ''): string => "gd2\0" . pack('n*', 2, $width, $height, $side, $form, $across, $down) . $rest;
		$chunk = pack('NN', 26, 4);
		self::assertSame([
			'whole' => [8, 6],
			'of a palette' => [8, 6],
			'more chunks across than the width makes' => null,
			'more chunks down than the height makes' => null,
			'chunks of no size' => null,
			'a list that is not there' => null,
			'a chunk longer than the image' => null,
			'a later chunk longer than the image' => null,
			'a list of all its chunks and nothing after it' => [200, 6],
			'a list one byte short' => null,
			'uncompressed, whose chunks are not read' => [8, 6],
		], array_map($library->getEncodedSize(...), [
			'whole' => $gd2(8, 6, 128, 4, 1, 1, $chunk . 'data'),
			'of a palette' => $gd2(8, 6, 128, 2, 1, 1, $chunk . 'data'),
			'more chunks across than the width makes' => $gd2(8, 6, 128, 4, 2, 1, $chunk . $chunk),
			'more chunks down than the height makes' => $gd2(8, 6, 128, 4, 1, 60000, $chunk . 'data'),
			'chunks of no size' => $gd2(8, 6, 0, 4, 1, 1, $chunk . 'data'),
			'a list that is not there' => $gd2(8, 6, 1, 4, 8, 6, $chunk . 'data'),
			'a chunk longer than the image' => $gd2(8, 6, 128, 4, 1, 1, pack('NN', 26, 0x7FFFFFFF) . 'data'),
			'a later chunk longer than the image' => $gd2(200, 6, 128, 4, 2, 1, $chunk . pack('NN', 26, 0x7FFFFFFF) . 'data'),
			'a list of all its chunks and nothing after it' => $gd2(200, 6, 128, 4, 2, 1, $chunk . $chunk),
			'a list one byte short' => $gd2(200, 6, 128, 4, 2, 1, substr($chunk . $chunk, 0, -1)),
			'uncompressed, whose chunks are not read' => $gd2(8, 6, 128, 3, 60000, 60000),
		]));
	}

	public function testAPictureIsCountedAtWhatItsFormTakesToDecode()
	{
		// Every format was counted at the four bytes a pixel a picture is held in.  A PNG in
		// full color takes seven or eight while it is decoded, and one just under the ceiling was a
		// fatal error where GD's memory counts against the limit; a BMP of 58 bytes stating a
		// column of 15 million pixels took sixteen, a row being an allocation of its own.
		$library = new ImageGraphicsGD();
		$png = static fn (int $type, int $bits = 8): string => "\x89PNG\r\n\x1A\n" . pack('N', 13) . 'IHDR' . pack('NN', 640, 480) . chr($bits) . chr($type) . "\0\0\0";
		$gd2 = static fn (int $form, int $side, string $chunks, int $across = 1): string => "gd2\0" . pack('n*', 2, 640, 480, $side, $form, $across, 1) . $chunks;
		$costs = [
			'JPEG' => ["\xFF\xD8\xFF", 4000, 3000, [4, 1563023]],
			'JPEG of rows that fill the pages they are given' => ["\xFF\xD8\xFF", 1024, 1024, [4, 16400]],
			'JPEG of rows a little longer than a page' => ["\xFF\xD8\xFF", 1025, 1000, [4, 4132125]],
			'JPEG of rows longer than a chunk' => ["\xFF\xD8\xFF", 600000, 1000, [4, 264000]],
			'WebP' => ['RIFF' . "\0\0\0\0" . 'WEBP', 4000, 3000, [4, 1563023]],
			'GIF' => ['GIF89a', 4000, 3000, [4, 0]],
			'gray PNG' => [$png(0), 640, 480, [4, 0]],
			'palette PNG' => [$png(3), 640, 480, [4, 0]],
			'RGB PNG' => [$png(2), 640, 480, [7, 314880]],
			'gray PNG with an alpha channel' => [$png(4), 640, 480, [8, 314880]],
			'RGBA PNG of sixteen bits' => [$png(6, 16), 640, 480, [8, 314880]],
			'PNG cut short of its color type' => [substr($png(6), 0, 25), 640, 480, [4, 0]],
			'WBMP' => ["\0\0", 640, 480, [5, 80640]],
			'BMP, whose own length is not among it' => ['BM' . str_repeat("\0", 4998), 20, 10, [4, 280]],
			'BMP of a column' => ['BM', 1, 15500000, [4, 186000000]],
			'BMP of more than an integer holds' => ['BM', 1, 1 << 60, [4, PHP_INT_MAX >> 1]],
			'GD2, uncompressed' => [$gd2(3, 4096, pack('NN', 26, 1 << 30)), 640, 480, [4, 311040]],
			'GD2 in chunks of 64' => [$gd2(4, 64, pack('NN', 26, 9)), 640, 480, [4, 327433]],
			'GD2 in chunks of 4,096' => [$gd2(4, 4096, pack('NN', 26, 9)), 640, 480, [4, 67419913]],
			'GD2 of a palette in chunks of 4,096' => [$gd2(2, 4096, pack('NN', 26, 9)), 640, 480, [4, 17088265]],
			'GD2 whose second chunk is the longest' => [$gd2(4, 64, pack('N*', 26, 9, 35, 2000000, 40, 5), 3), 640, 480, [4, 2327424]],
		];
		$seen = [];
		foreach ($costs as $name => [$bytes, $width, $height]) {
			$seen[$name] = [$bytes, $width, $height, $library->getDecodedCost($bytes, $width, $height)];
		}
		self::assertSame($costs, $seen);
	}

	public function testTheCeilingCountsWhatDecodingTakes()
	{
		TestGraphics::requireGd();
		// The picture is within the budget, and what decoding it takes within 1.71 of it.
		ImageFile::setMemoryBudget(8000000);
		self::assertSame([2000000, 2000000, 1954285, 1710000], array_map(ImageGraphics::getMaxDecodedPixels(...), [4, 5, 7, 8]));
		$png = static fn (int $type, int $height, int $longer = 0): string => "\x89PNG\r\n\x1A\n" . pack('N', 13) . 'IHDR' . pack('NN', 1024, $height) . "\x08" . chr($type) . str_repeat("\0", 7 + $longer);
		// 41 bytes that state 1 by 1, in full color and chunks of 4,096 a side.
		$gd2 = "gd2\0" . pack('n7', 2, 1, 1, 4096, 4, 1, 1) . pack('NN', 31, 10) . "\1\xFF\xFF\xFF\xFF" . hex2bin('789c6360000000040001');
		self::assertSame([41, [1, 1]], [strlen($gd2), ImageGraphics::getEncodedSize($gd2, ImageGraphicsMode::GD)]);
		$files = [
			'RGBA' => $png(6, 1666),
			'RGBA within it' => $png(6, 1665),
			'RGB' => $png(2, 1903),
			'RGB within it' => $png(2, 1902),
			'gray' => $png(0, 1954),
			'gray within it' => $png(0, 1953),
			'RGBA of a length that leaves it no room' => $png(6, 1000, 2600000),
			'RGBA of a length that leaves it room' => $png(6, 1000, 2590000),
			'GD2' => $gd2,
			'BMP' => 'BM' . pack('VvvV', 58, 0, 0, 54) . pack('VVVvvVVVVVV', 40, 1, 860000, 1, 24, 0, 0, 0, 0, 0, 0) . "\1\2\3\4",
		];
		$given = static function (array $files): array {
			$refused = [];
			foreach ($files as $name => $bytes) {
				memory_reset_peak_usage();
				$held = memory_get_usage();
				try {
					ImageGraphics::decode($bytes, ImageGraphicsMode::GD);
					$refused[$name] = false;
				} catch (\UnexpectedValueException $e) {
					$refused[$name] = $e->getMessage();
				}
				self::assertLessThan(20000000, memory_get_peak_usage() - $held);
			}
			return $refused;
		};
		$message = static fn (string $size, int $ceiling, int $each, int $beside, int $encoded): string => sprintf('A %s picture exceeds the ceiling of %d pixels a graphics library is given to decode, or takes more than it may, at %d bytes a pixel and %d beside them for %d encoded bytes; raise it with ImageGraphics::setMaxDecodedPixels().', $size, $ceiling, $each, $beside, $encoded);
		$allowed = array_fill_keys(array_keys($files), false);
		self::assertSame([
			'RGBA' => $message('1024x1666', 1710000, 8, 40010, 33),
			'RGB' => $message('1024x1903', 1954285, 7, 45701, 33),
			'gray' => $message('1024x1954', 2000000, 4, 0, 33),
			'RGBA of a length that leaves it no room' => $message('1024x1000', 1710000, 8, 24015, 2600033),
			'GD2' => $message('1x1', 2000000, 4, 67108886, 41),
			'BMP' => $message('1x860000', 2000000, 4, 10320000, 58),
		] + $allowed, array_replace(array_flip(['RGBA', 'RGB', 'gray', 'RGBA of a length that leaves it no room', 'GD2', 'BMP']), $given($files)));

		// A ceiling that was set is one on pixels whatever they cost, and what decoding takes
		// beside them is held to as many on its own.
		ImageGraphics::setMaxDecodedPixels(2000896);
		self::assertSame(2000896, ImageGraphics::getMaxDecodedPixels(8));
		self::assertSame([
			'GD2' => $message('1x1', 2000896, 4, 67108886, 41),
			'BMP' => $message('1x860000', 2000896, 4, 10320000, 58),
		], array_filter($given($files)));
		ImageGraphics::assertDecodedPixelCount(1024, 1954, 4, 4 * 2000896, 1 << 30);
		ImageGraphics::setMaxDecodedPixels(1 << 25);
		unset($files['GD2']);   // decoded, it takes the 64 MB
		self::assertSame([], array_filter($given($files)));
	}

	public function testAPixelThatNamesNoColorOfThePaletteIsBlack()
	{
		// A file may hold an index past the end of its palette, and GD keeps it as it was
		// read: asked for its color, PHP throws, and no GIF, IPTC caption or TIFF could be
		// made of the picture.
		TestGraphics::requireGd();
		$image = imagecreate(3, 1);
		imagecolorallocate($image, 200, 100, 50);
		imagecolorallocate($image, 1, 2, 3);
		imagesetpixel($image, 1, 0, 1);
		imagesetpixel($image, 2, 0, 5);
		$rgb = "\xC8\x64\x32\x01\x02\x03\0\0\0";
		self::assertSame(bin2hex($rgb), bin2hex(ImageGraphics::rgbPixels($image)));
		self::assertSame(bin2hex($rgb), bin2hex(ImageGraphics::rgbPixels(TIFFImage::fromImage($image)->getImage())));
		// GD writes the index into a PNG as another color, or where it takes the byte whole
		// stops part of the way through, and says it has written one.
		$png = ImageGraphics::encode($image, ImageGraphicsLibraryInterface::FormatPng);
		self::assertStringEndsWith("IEND\xAE\x42\x60\x82", (string) $png);
		self::assertSame(bin2hex($rgb), bin2hex(ImageGraphics::rgbPixels(ImageGraphics::decode($png, ImageGraphicsMode::GD))));
		for ($color = 2; $color < 20; $color++) {
			imagecolorallocate($image, $color, 0, 0);
		}
		imagesetpixel($image, 2, 0, 77);
		self::assertSame(bin2hex($rgb), bin2hex(ImageGraphics::rgbPixels(ImageGraphics::decode(ImageGraphics::encode($image, ImageGraphicsLibraryInterface::FormatPng), ImageGraphicsMode::GD))));
		// A palette of 255 colors is not full: the last index names none of them.
		for ($color = 20; $color < 255; $color++) {
			imagecolorallocate($image, $color, 0, 0);
		}
		imagesetpixel($image, 2, 0, 255);
		self::assertSame(bin2hex($rgb), bin2hex(ImageGraphics::rgbPixels(ImageGraphics::decode(ImageGraphics::encode($image, ImageGraphicsLibraryInterface::FormatPng), ImageGraphicsMode::GD))));
		// So it does with a picture of no color at all.
		self::assertStringEndsWith("IEND\xAE\x42\x60\x82", (string) ImageGraphics::encode(imagecreate(2, 2), ImageGraphicsLibraryInterface::FormatPng));
		// One whose palette holds every color is written with its palette.
		$whole = imagecreate(2, 2);
		imagecolorallocate($whole, 200, 100, 50);
		self::assertSame(3, ord(ImageGraphics::encode($whole, ImageGraphicsLibraryInterface::FormatPng)[25]));
		for ($color = 1; $color < 256; $color++) {
			imagecolorallocate($whole, $color, 0, 0);
		}
		self::assertSame(3, ord(ImageGraphics::encode($whole, ImageGraphicsLibraryInterface::FormatPng)[25]));
	}

	public function testNoPictureIsBuiltOfNoSize()
	{
		// Neither library has a picture of no pixels, and each says so its own way; the
		// answer is the one a caller already has to read, before a library is asked.
		self::assertFalse(ImageGraphics::fromRgbPixels('', 0, 0));
		self::assertFalse(ImageGraphics::fromRgbPixels("\x01\x02\x03", 1, 0));
		self::assertFalse(ImageGraphics::fromRgbPixels("\x01\x02\x03", -1, 1));
		self::assertFalse(ImageGraphics::fromRgbPixels("\x01\x02", 1, 1));
		self::assertFalse(ImageGraphics::fromCmykPixels('', 0, 0));
		self::assertFalse(ImageGraphics::fromCmykPixels("\x01\x02\x03\x04", 1, 0));
		self::assertFalse(ImageGraphics::fromCmykPixels("\x01\x02\x03\x04", -1, 1));
		self::assertFalse(ImageGraphics::fromCmykPixels("\x01\x02\x03", 1, 1));

		$image = $this->gdImage(4, 4);
		self::assertFalse(ImageGraphics::resampled($image, 0, 5));
		self::assertFalse(ImageGraphics::resampled($image, 5, 0));
		self::assertSame([2, 3], ImageGraphics::getSize(ImageGraphics::resampled($image, 2, 3)));
	}

	public function testImagickSizesAPictureAsItWouldDecodeIt()
	{
		$this->requireImagick();
		$image = ImageGraphics::fromRgbPixels(str_repeat("\x0A\x78\xC8", 48), 8, 6, ImageGraphicsMode::Imagick);
		self::assertSame([8, 6], ImageGraphics::getEncodedSize(ImageGraphics::encodeJpeg($image, 90), ImageGraphicsMode::Imagick));

		// A GIF whose frame is larger than its screen: PHP's helper reads the screen, one
		// pixel, and ImageMagick decodes the frame, 225 million.  The library that
		// decodes is the one whose reading counts.  A side stays under the 16,000 pixels a
		// Linux distribution's policy for ImageMagick allows, past which it sizes nothing.
		$gif = 'GIF89a' . pack('vv', 1, 1) . "\x80\x00\x00" . "\0\0\0\xFF\xFF\xFF"
			. ',' . pack('vvvv', 0, 0, 15000, 15000) . "\x00" . "\x02\x02\x44\x01\x00" . ';';
		self::assertSame([1, 1], array_slice((array) @getimagesizefromstring($gif), 0, 2));
		self::assertSame([15000, 15000], ImageGraphics::getEncodedSize($gif, ImageGraphicsMode::Imagick));
		ImageGraphics::setMaxDecodedPixels(1 << 20);
		try {
			ImageGraphics::decode($gif, ImageGraphicsMode::Imagick);
			self::fail('a frame of 225 million pixels was given to a graphics library');
		} catch (\UnexpectedValueException $e) {
			self::assertStringContainsString('A 15000x15000 picture exceeds the ceiling', $e->getMessage());
		}

		// Every frame is decoded, so every frame is counted: as wide as the widest and as
		// high as all of them together.
		$frames = new \Imagick();
		foreach ([10, 12, 11] as $width) {
			$frame = new \Imagick();
			$frame->newImage($width, 8, 'red', 'gif');
			$frames->addImage($frame);
		}
		$frames->setFormat('gif');
		self::assertSame([12, 24], ImageGraphics::getEncodedSize($frames->getImagesBlob(), ImageGraphicsMode::Imagick));

		// Bytes ImageMagick reads no picture in have no size, and are not decoded.
		self::assertNull(ImageGraphics::getEncodedSize('not an image', ImageGraphicsMode::Imagick));
		self::assertNull(ImageGraphics::getEncodedSize('', ImageGraphicsMode::Imagick));
		self::assertFalse(ImageGraphics::decode('not an image', ImageGraphicsMode::Imagick));
		// The library asked on its own answers the same of them.
		self::assertFalse(ImageGraphics::getLibrary(ImageGraphicsMode::Imagick)->decode('not an image'));
	}

	public function testAPictureOfMoreFramesThanTheCeilingAllowsIsRefusedByItsCount()
	{
		// ImageMagick makes an image of 41 KB for every frame as soon as it is asked for
		// their sizes, and a frame may be one pixel: 600 KB of them took 1.6 GB.
		$this->requireImagick();
		$gif = static fn (int $frames, int $width = 1): string => 'GIF89a' . pack('vv', $width, 1) . "\x80\0\0" . "\0\0\0\xFF\xFF\xFF" . str_repeat(',' . pack('vvvv', 0, 0, 1, 1) . "\0\x02\x02\x44\x01\0", $frames) . ';';
		ImageGraphics::setMaxDecodedPixels(20 * ImageGraphicsImagick::FramePixels);
		self::assertSame([1, 20], ImageGraphics::getEncodedSize($gif(20), ImageGraphicsMode::Imagick));
		self::assertInstanceOf(\Imagick::class, ImageGraphics::decode($gif(20), ImageGraphicsMode::Imagick));
		// A picture of one frame is one however long it is, and so is one that does not read.
		$long = ImageGraphics::encode(ImageGraphics::fromRgbPixels(str_repeat("\x0A\x78\xC8", 64), 8, 8, ImageGraphicsMode::Imagick), ImageGraphicsLibraryInterface::FormatPng);
		self::assertSame([8, 8], ImageGraphics::getEncodedSize($long . str_repeat("\0", 400), ImageGraphicsMode::Imagick));
		self::assertNull(ImageGraphics::getEncodedSize("\x89PNG\r\n\x1a\n" . str_repeat("\0", 400), ImageGraphicsMode::Imagick));
		$counting = new TFrameCountingImagick();
		try {
			$counting->getEncodedSize($gif(21));
			self::fail('a picture of more frames than are allowed was given to ImageMagick');
		} catch (\UnexpectedValueException $e) {
			self::assertStringContainsString('more than the 20 frames', $e->getMessage());
		}
		// The least a ceiling allows is one.
		ImageGraphics::setMaxDecodedPixels(100);
		self::assertSame([1, 1], ImageGraphics::getEncodedSize($gif(1), ImageGraphicsMode::Imagick));
		try {
			ImageGraphics::getEncodedSize($gif(2), ImageGraphicsMode::Imagick);
			self::fail('a picture of two frames was given to ImageMagick');
		} catch (\UnexpectedValueException $e) {
			self::assertStringContainsString('more than the 1 frames', $e->getMessage());
		}
		self::assertSame(['20' => 1, '0-1' => 2], $counting->asked, 'it was asked for no more than these');
	}

	public function testImagickIsGivenOnlyTheFormatsItIsNamedFor()
	{
		$this->requireImagick();
		// Left to choose, ImageMagick reads bytes by whatever coder or delegate its build has
		// for what they say they are: SVG, whose references name other files and addresses,
		// among them.  Bytes of no format the library decodes are not given to it, and those
		// of one are read by that format's coder alone.
		$svg = '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="12" height="7"><rect width="12" height="7"/></svg>';
		$png = ImageGraphics::encode(ImageGraphics::fromRgbPixels(str_repeat("\x0A\x78\xC8", 6), 3, 2, ImageGraphicsMode::Imagick), ImageGraphicsLibraryInterface::FormatPng);
		$frame = new \Imagick();
		$frame->newImage(2, 2, 'red', 'gif');
		$gif = $frame->getImageBlob();
		$cases = [
			'svg' => $svg,
			'svg after a PNG signature' => "\x89PNG\r\n\x1A\n" . $svg,
			'svg after a JPEG marker' => "\xFF\xD8\xFF" . $svg,
			'png' => (string) $png,
			'gif' => $gif,
		];
		$library = ImageGraphics::getLibrary(ImageGraphicsMode::Imagick);
		$seen = [];
		foreach ($cases as $name => $bytes) {
			$decoded = $library->decode($bytes);
			$seen[$name] = [$library->getEncodedSize($bytes), $decoded === false ? false : $decoded->getImageFormat()];
		}
		self::assertSame([
			'svg' => [null, false],
			'svg after a PNG signature' => [null, false],
			'svg after a JPEG marker' => [null, false],
			'png' => [[3, 2], 'PNG'],
			'gif' => [[2, 2], 'GIF'],
		], $seen);
		self::assertSame(['JPEG', 'PNG', 'GIF', 'WEBP'], array_keys(ImageGraphicsImagick::DecodedFormats));

		// A subclass names the formats it has read, and no others.
		$ppm = "P6\n3 2\n255\n" . str_repeat("\x0A\x78\xC8", 6);
		self::assertNull($library->getEncodedSize($ppm));
		$other = new class () extends ImageGraphicsImagick {
			public const DecodedFormats = ['PPM' => '/^P6\s/'];
		};
		self::assertSame([3, 2], $other->getEncodedSize($ppm));
		self::assertNull($other->getEncodedSize((string) $png), 'nor is a format it does not name');
	}

	public function testImagickPassesARasterInBands()
	{
		$this->requireImagick();
		// ImageMagick's pixel calls speak in PHP lists of numbers, and a whole raster as one
		// list was over a hundred bytes a pixel.  A raster goes in and comes out in bands of
		// BandValues numbers; these stand in for a raster larger than one band, whose
		// pixels must come out as they went in whatever the bands are.
		$whole = ImageGraphics::getLibrary(ImageGraphicsMode::Imagick);
		$banded = [
			'runs of two columns' => new class () extends ImageGraphicsImagick {
				public const BandValues = 7;
			},
			'bands of two rows' => new class () extends ImageGraphicsImagick {
				public const BandValues = 30;
			},
			'a pixel at a time' => new class () extends ImageGraphicsImagick {
				public const BandValues = 1;
			},
		];
		$rgb = '';
		for ($i = 0; $i < 5 * 3 * 3; $i++) {
			$rgb .= chr(($i * 37 + 11) & 0xFF);
		}
		$cmyk = '';
		for ($i = 0; $i < 5 * 3; $i++) {
			$cmyk .= chr($i * 17) . chr(255 - $i * 17) . chr($i * 5) . "\x00";
		}
		$reference = $whole->fromRgbPixels($rgb, 5, 3);
		self::assertSame(bin2hex($rgb), bin2hex($whole->rgbPixels($reference)));
		foreach ($banded as $bands => $library) {
			$image = $library->fromRgbPixels($rgb, 5, 3);
			self::assertInstanceOf(\Imagick::class, $image, $bands);
			self::assertSame(bin2hex($rgb), bin2hex($whole->rgbPixels($image)), "$bands: in");
			self::assertSame(bin2hex($rgb), bin2hex($library->rgbPixels($reference)), "$bands: out");
			self::assertSame(bin2hex($whole->cmykPixels($reference)), bin2hex($library->cmykPixels($reference)), "$bands: separated");
			self::assertSame(
				bin2hex($whole->rgbPixels($whole->fromCmykPixels($cmyk, 5, 3))),
				bin2hex($whole->rgbPixels($library->fromCmykPixels($cmyk, 5, 3))),
				"$bands: from separations",
			);
			self::assertSame(bin2hex($whole->monoPixels($reference, false)), bin2hex($library->monoPixels($reference, false)), "$bands: bilevel");
			self::assertSame($whole->paletteQuantize($reference), $library->paletteQuantize($reference), "$bands: palette");
		}

		// A raster of many bands, by the memory it takes: as one list it was 119 bytes a
		// pixel going in and 108 coming out, 28 megabytes for this one.
		$large = str_repeat("\x10\x20\x30\x40\x50\x60", 600 * 400 / 2);
		$held = memory_get_usage();
		memory_reset_peak_usage();
		$image = ImageGraphics::fromRgbPixels($large, 600, 400, ImageGraphicsMode::Imagick);
		self::assertSame(md5($large), md5(ImageGraphics::rgbPixels($image)));
		self::assertLessThan(8 << 20, memory_get_peak_usage() - $held);

		// Fewer bytes than the picture takes is a failure answered as one.
		self::assertFalse($whole->fromRgbPixels("\x01\x02", 1, 1));
	}

	public function testMonoPixelsImagickReadsEveryLevel()
	{
		$this->requireImagick();
		// Two greys whose bytes are the characters '1' and '8': a level is a byte whatever
		// character it would be, and the darker of two is black.
		$rgb = str_repeat("\x31\x31\x31", 2) . str_repeat("\x38\x38\x38", 2);
		$image = ImageGraphics::fromRgbPixels($rgb, 4, 1, ImageGraphicsMode::Imagick);
		self::assertSame('00000101', bin2hex(ImageGraphics::monoPixels($image, false)));
	}

	public function testJfifCrossLibrary()
	{
		$this->requireImagick();
		TestGraphics::requireGd();
		$rgb = str_repeat("\x40\x80\xC0", 6 * 4);
		$thumb = ImageGraphics::fromRgbPixels($rgb, 6, 4, ImageGraphicsMode::Imagick);

		$jfif = new JFIF();
		$jfif->setImage($thumb);
		self::assertSame(6, $jfif->getXThumbnail());
		self::assertSame(4, $jfif->getYThumbnail());
		self::assertSame($rgb, $jfif->getThumbnail());

		self::assertInstanceOf(\GdImage::class, $jfif->getImage(ImageGraphicsMode::GD));
		self::assertInstanceOf(\Imagick::class, $jfif->getImage(ImageGraphicsMode::Imagick));
	}

	public function testJfxxImagickColorThumb()
	{
		$this->requireImagick();
		$rgb = str_repeat("\x20\x40\x60", 8 * 8);
		$thumb = ImageGraphics::fromRgbPixels($rgb, 8, 8, ImageGraphicsMode::Imagick);

		$jfxx = new JFXX();
		self::assertTrue($jfxx->setImage($thumb, JFXX::COLOR_THUMB));
		self::assertSame($rgb, $jfxx->getThumbnail());

		$image = $jfxx->getImage(ImageGraphicsMode::Imagick);
		self::assertInstanceOf(\Imagick::class, $image);
		self::assertSame($rgb, ImageGraphics::rgbPixels($image));
	}

	public function testRasterizedCaptionImagick()
	{
		$this->requireImagick();
		$rgb = '';
		for ($y = 0; $y < 128; $y++) {
			for ($x = 0; $x < 460; $x++) {
				$rgb .= $x < 230 ? "\x00\x00\x00" : "\xFF\xFF\xFF";
			}
		}
		$caption = ImageGraphics::fromRgbPixels($rgb, 460, 128, ImageGraphicsMode::Imagick);

		$iptc = new IPTC();
		self::assertTrue($iptc->setRasterizedCaptionImage($caption, false));
		$raster = $iptc[IPTCTags::RasterizedCaption];
		self::assertSame(7360, strlen($raster));
		// The left half is black bits, the right half white bits (column-major packing).
		self::assertSame(str_repeat("\x00", 3680), substr($raster, 0, 3680));
		self::assertSame(str_repeat("\xFF", 3680), substr($raster, 3680));

		$image = $iptc->getRasterizedCaptionImage(ImageGraphicsMode::Imagick);
		self::assertInstanceOf(\Imagick::class, $image);
		self::assertSame($rgb, ImageGraphics::rgbPixels($image));
	}

	public function testAPictureIsEncodedInTheFormatAskedForWhateverItWasReadIn()
	{
		if (!extension_loaded('imagick')) {
			self::markTestSkipped('The imagick extension is not installed.');
		}
		$graphics = new ImageGraphicsImagick();
		$canvas = new \Imagick();
		$canvas->newImage(4, 4, 'red');
		$signature = fn (string $bytes): string => match (true) {
			str_starts_with($bytes, "\x89PNG") => 'png',
			str_starts_with($bytes, "\xFF\xD8") => 'jpeg',
			substr($bytes, 8, 4) === 'WEBP' => 'webp',
			default => bin2hex(substr($bytes, 0, 8)),
		};
		$formats = $graphics->supports(ImageGraphicsLibraryInterface::CapabilityWebP) ? ['png', 'jpeg', 'webp'] : ['png', 'jpeg'];
		$seen = $expected = [];
		foreach ([...$formats, 'gif'] as $from) {
			$source = clone $canvas;
			$source->setImageFormat($from);
			$image = $graphics->decode($source->getImageBlob());
			foreach ($formats as $to) {
				$seen["$from to $to"] = $signature((string) $graphics->encode($image, $to));
				$expected["$from to $to"] = $to;
			}
		}
		self::assertSame($expected, $seen);
	}
}

/**
 * The facade with GD reported missing: the extension checks are the seam the resolution
 * routes through, so overriding them stands in for an installation without the extension.
 */
class TNoGdImageGraphics extends ImageGraphics
{
	public static function hasGd(): bool
	{
		return false;
	}
}

/**
 * The facade with neither graphics library available.
 */
class TNoLibraryImageGraphics extends TNoGdImageGraphics
{
	public static function hasImagick(): bool
	{
		return false;
	}
}

/**
 * GD given one more format, as an installation that trusts its files may name it.
 */
class TPhotoshopSizingGD extends ImageGraphicsGD
{
	public const DecodedFormats = parent::DecodedFormats + ['PSD' => '/^8BPS/'];

	public const SizedTypes = [5];
}

/**
 * ImageMagick that notes which frames of a picture it was asked for.
 */
class TFrameCountingImagick extends ImageGraphicsImagick
{
	/** @var array<array-key, int> How many frames there were of those asked for, by what was asked. */
	public array $asked = [];

	protected function countFrames(string $bytes, string $format, string $which): int
	{
		return $this->asked[$which] = parent::countFrames($bytes, $format, $which);
	}
}

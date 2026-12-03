<?php

use Belisoful\Image\ImageFile;
use Belisoful\Image\ImageGraphics;
use Belisoful\Image\TIFF\TIFFDataType;
use Belisoful\Image\TIFFImage;

/**
 * Unit tests for the streaming (lazy) TIFF path: {@see TIFFImage::fromStreamLazy()} scans
 * the metadata by seeking and keeps the strip/tile pixel data as deferred ranges into the
 * source, and {@see TIFFImage::streamTo()} copies the strips straight through with their
 * offsets rewritten — a metadata edit rewrites the file without holding its pixels.
 */
class TIFFStreamingTest extends PHPUnit\Framework\TestCase
{
	private function gd(int $w = 24, int $h = 16): \GdImage
	{
		$gd = imagecreatetruecolor($w, $h);
		for ($y = 0; $y < $h; $y++) {
			for ($x = 0; $x < $w; $x++) {
				imagesetpixel($gd, $x, $y, imagecolorallocate($gd, ($x * 11) & 255, ($y * 17) & 255, (($x + $y) * 7) & 255));
			}
		}
		return $gd;
	}

	private function tiffBytes(): string
	{
		return (string) TIFFImage::fromImage($this->gd())->toBinary();
	}

	public function testStreamingProducesTheSameBytesAsAWholeParseCompose()
	{
		$bytes = $this->tiffBytes();
		$source = TestIOHelper::dataResource($bytes);
		$lazy = TIFFImage::fromStreamLazy($source);
		self::assertSame([24, 16], [$lazy->getWidth(), $lazy->getHeight()]);

		$target = TestIOHelper::memoryResource();
		$written = $lazy->streamTo($target);
		rewind($target);
		$out = (string) stream_get_contents($target);

		self::assertSame(strlen($out), $written);
		self::assertSame(bin2hex((string) TIFFImage::fromString($bytes)->toBinary()), bin2hex($out), 'streamed == whole-parse compose');
		fclose($source);
		fclose($target);
	}

	public function testAStreamedTiffComposesByMaterializingItsDeferredStrips()
	{
		$bytes = $this->tiffBytes();
		$source = TestIOHelper::dataResource($bytes);
		$lazy = TIFFImage::fromStreamLazy($source);
		self::assertSame(
			bin2hex((string) TIFFImage::fromString($bytes)->toBinary()),
			bin2hex((string) $lazy->toBinary()),
			'toBinary() materializes the deferred strips',
		);
		fclose($source);
	}

	public function testStreamingAMetadataEditKeepsThePixels()
	{
		$bytes = $this->tiffBytes();
		$source = TestIOHelper::dataResource($bytes);
		$tiff = TIFFImage::fromStreamLazy($source);

		$profile = ICCProfileBuilder::sRgb();
		$tiff->setICCProfile($profile);

		$target = TestIOHelper::memoryResource();
		$tiff->streamTo($target);
		rewind($target);
		$out = (string) stream_get_contents($target);
		fclose($source);
		fclose($target);

		$round = TIFFImage::fromString($out);
		self::assertSame(bin2hex($profile), bin2hex((string) $round->getICCProfile()), 'the ICC edit landed');
		self::assertSame([24, 16], [$round->getWidth(), $round->getHeight()]);
		self::assertInstanceOf(\GdImage::class, $round->getImage(), 'the strips decode to a raster');
	}

	public function testStreamingZeroFillsWordAlignmentGaps()
	{
		// An odd-length out-of-line value (5 bytes) forces the next allocation to word-align,
		// leaving a one-byte gap the stream must zero-fill to keep the strips on their offsets.
		$t = TIFFImage::fromImage($this->gd());
		$t->getEXIF()->getIfd0()->setTagValues(270, TIFFDataType::Ascii, 'abcde');   // 5 bytes, out-of-line and odd
		$bytes = (string) $t->toBinary();

		$source = TestIOHelper::dataResource($bytes);
		$target = TestIOHelper::memoryResource();
		TIFFImage::fromStreamLazy($source)->streamTo($target);
		rewind($target);
		$out = (string) stream_get_contents($target);
		fclose($source);
		fclose($target);
		self::assertSame(bin2hex((string) TIFFImage::fromString($bytes)->toBinary()), bin2hex($out));
	}

	public function testStreamingAFreshTiffWritesItsDirectBytes()
	{
		// No parsed EXIF document: streamTo falls back to the raw source bytes (empty here).
		$target = TestIOHelper::memoryResource();
		$written = (new TIFFImage())->streamTo($target);
		fclose($target);
		self::assertSame(0, $written);
	}

	public function testFromStreamLazyRejectsANonSeekableStream()
	{
		self::expectException(\RuntimeException::class);
		TIFFImage::fromStreamLazy(new TestNonSeekableStream($this->tiffBytes()));
	}

	public function testFromStreamLazyRejectsBytesThatAreNotTiff()
	{
		self::expectException(\UnexpectedValueException::class);
		TIFFImage::fromStreamLazy(TestIOHelper::dataResource('this is not a TIFF file at all'));
	}

	public function testALazilyOpenedFileIsStillTheFile()
	{
		// The picture of a lazily opened file is decoded from the source, and the strips
		// stay where they are: the file is written afterwards as it would have been.
		$bytes = (string) TIFFImage::fromImage($this->gd(), TIFFImage::CompressionNone)->toBinary();
		$source = TestIOHelper::dataResource($bytes);
		$lazy = TIFFImage::fromStreamLazy($source);
		$image = $lazy->getImage();
		self::assertNotFalse($image);
		self::assertSame(
			ImageGraphics::rgbPixels(TIFFImage::fromString($bytes)->getImage()),
			ImageGraphics::rgbPixels($image),
		);
		$target = TestIOHelper::memoryResource();
		$lazy->streamTo($target);
		rewind($target);
		self::assertSame(bin2hex((string) TIFFImage::fromString($bytes)->toBinary()), bin2hex((string) stream_get_contents($target)));
		fclose($target);
		fclose($source);
	}

	public function testWhatALazyReadLeftInItsSourceIsHeldToTheFileCeilingWhenItIsReadWhole()
	{
		// 1,152 bytes of strips are left in the source.  A string of the whole file reads
		// them all, so it is refused where a file of that length read whole would be, with
		// the exception a caller is told of; streaming writes the file without holding it.
		$limit = (string) ini_set('memory_limit', '-1');
		$bytes = (string) TIFFImage::fromImage($this->gd(), TIFFImage::CompressionNone)->toBinary();
		$whole = (string) TIFFImage::fromString($bytes)->toBinary();
		$source = TestIOHelper::dataResource($bytes);
		try {
			ImageFile::setMaxFileSize(1000);
			$lazy = TIFFImage::fromStreamLazy($source);
			self::assertSame(1152, $lazy->getTiff()->getDeferredLength());
			$strings = [
				'toBinary' => static fn () => $lazy->toBinary(),
				'a cast to string' => static fn () => (string) $lazy,
				'toStream' => static fn () => $lazy->toStream(),
			];
			foreach ($strings as $name => $string) {
				try {
					$string();
					self::fail("$name read 1,152 bytes whole under a ceiling of 1,000");
				} catch (\UnexpectedValueException $e) {
					self::assertStringContainsString('left 1152 bytes in its source', $e->getMessage(), $name);
				}
			}
			$target = TestIOHelper::memoryResource();
			self::assertSame(strlen($whole), $lazy->streamTo($target));
			rewind($target);
			self::assertSame(bin2hex($whole), bin2hex((string) stream_get_contents($target)));
			fclose($target);

			// The picture is decoded a strip at a time, each within the ceiling or not at
			// all: this one is a single strip of all 1,152 bytes.
			try {
				$lazy->getImage();
				self::fail('a strip longer than the ceiling was read whole');
			} catch (\UnexpectedValueException $e) {
				self::assertStringContainsString('may be read whole', $e->getMessage());
			}
			ImageFile::setMaxFileSize(4096);
			self::assertSame(bin2hex($whole), bin2hex($lazy->toBinary()));
			self::assertNotFalse($lazy->getImage());

			// A file that was read whole left nothing anywhere.
			ImageFile::setMaxFileSize(strlen($bytes));
			self::assertSame($whole, TIFFImage::fromString($bytes)->toBinary());
			self::assertSame('', (new TIFFImage())->toBinary());
		} finally {
			ImageFile::setMaxFileSize(null);
			ini_set('memory_limit', $limit);
			fclose($source);
		}
	}
}

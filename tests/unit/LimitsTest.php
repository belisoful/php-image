<?php

/**
 * LimitsTest class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/php-image
 * @license https://github.com/belisoful/php-image/blob/master/LICENSE
 */

use Belisoful\Image\ImageFile;
use Belisoful\Image\ImageGraphics;
use Belisoful\Image\ImageGraphicsMode;
use Belisoful\Image\JPEGImage;
use Belisoful\Image\Limits;
use Belisoful\Image\PNGImage;
use PHPUnit\Framework\TestCase;

/**
 * The limits as an object, one for each application of a process: which apply, who changes
 * whose, and that a file is read under those of the application that reads it.  The ceilings
 * themselves are {@see PartCeilingTest}'s.
 */
class LimitsTest extends TestCase
{
	private string $_memoryLimit;

	protected function setUp(): void
	{
		$this->_memoryLimit = (string) ini_set('memory_limit', '-1');
	}

	protected function tearDown(): void
	{
		ImageFile::setLimitsResolver(null);
		ini_set('memory_limit', $this->_memoryLimit);
	}

	/** Every ceiling as the static methods answer it. */
	private function ceilings(): array
	{
		return [
			ImageFile::getMemoryBudget(), ImageFile::getMaxParts(), ImageFile::getMaxFileSize(), PNGImage::getMaxInflatedSize(),
			ImageGraphics::getMaxPixels(), ImageGraphics::getMaxDecodedPixels(), ImageFile::getPartAllowance(100), ImageFile::getDecodingBudget(10),
			ImageFile::getBudgetCeiling(10), ImageFile::allowsCost(3000, 10), ImageGraphics::getDefaultMode(),
		];
	}

	/** Sets every limit through the static setters. */
	private function setAll(int $by): void
	{
		ImageFile::setMemoryBudget(1000 * $by);
		ImageFile::setMaxParts($by);
		ImageFile::setMaxFileSize(10 * $by);
		PNGImage::setMaxInflatedSize(20 * $by);
		ImageGraphics::setMaxPixels(30 * $by);
		ImageGraphics::setMaxDecodedPixels(40 * $by);
	}

	public function testEachApplicationHasLimitsOfItsOwn()
	{
		// Set for the process, the limits of one application were the limits of all.
		$process = $this->ceilings();
		$applications = ['first' => new Limits(), 'second' => new Limits()];
		$current = null;
		ImageFile::setLimitsResolver(function () use (&$current, $applications): ?Limits {
			return $applications[(string) $current] ?? null;
		});
		self::assertSame($process, $this->ceilings(), 'outside of any, those of the process apply');

		$current = 'first';
		$this->setAll(2);
		$first = $this->ceilings();
		self::assertSame([2000, 2, 20, 40, 60, 80, 2, 3420, 200, false], array_slice($first, 0, 10));
		$current = 'second';
		self::assertSame($process, $this->ceilings(), 'what one sets is not another\'s');
		$this->setAll(5);
		self::assertSame([5000, 5, 50, 100, 150, 200, 5, 8550, 500, true], array_slice($this->ceilings(), 0, 10));
		$current = 'first';
		self::assertSame($first, $this->ceilings());
		$current = null;
		self::assertSame($process, $this->ceilings(), 'nor the process\'s');
		ImageFile::setLimitsResolver(null);
		self::assertSame($process, $this->ceilings());
	}

	public function testTheProcessesLimitsAreOneObjectAndAResolverMayAskForThem()
	{
		$process = ImageFile::getDefaultLimits();
		self::assertSame($process, ImageFile::getLimits());
		self::assertNull(ImageFile::getLimitsResolver());
		// A host may make an application's limits of a copy, the first time it is asked.
		$own = null;
		ImageFile::setLimitsResolver(function () use (&$own): Limits {
			return $own ??= clone ImageFile::getDefaultLimits();
		});
		self::assertInstanceOf(\Closure::class, ImageFile::getLimitsResolver());
		self::assertSame($process, ImageFile::getDefaultLimits());
		ImageFile::setMaxParts(7);
		self::assertSame([$own, 7, ImageFile::DefaultMaxParts], [ImageFile::getLimits(), $own->getMaxParts(), $process->getMaxParts()]);
		self::assertSame($process, ImageFile::getDefaultLimits());
	}

	public function testFilesReadInTurnsAreEachHeldToTheLimitsOfTheirOwn()
	{
		$jpeg = JPEGImage::fromString("\xFF\xD8\xFF\xFE\x00\x10" . str_repeat('c', 14) . "\xFF\xD9")->toBinary();
		$limits = new \WeakMap();
		ImageFile::setLimitsResolver(static fn (): ?Limits => ($fiber = \Fiber::getCurrent()) === null ? null : $limits[$fiber] ?? null);
		$fibers = [];
		foreach ([strlen($jpeg) - 1, strlen($jpeg)] as $ceiling) {
			$fiber = $fibers[] = new \Fiber(static function () use ($jpeg): string {
				try {
					return JPEGImage::fromStream(new TestSuspendingStream($jpeg))::class;
				} catch (\UnexpectedValueException $e) {
					return $e->getMessage();
				}
			});
			$limits[$fiber] = new Limits();
			$limits[$fiber]->setMaxFileSize($ceiling);
		}
		do {
			foreach ($fibers as $fiber) {
				$fiber->isStarted() ? ($fiber->isTerminated() || $fiber->resume()) : $fiber->start();
			}
		} while (array_filter($fibers, static fn (\Fiber $fiber): bool => !$fiber->isTerminated()) !== []);
		self::assertSame([
			'The file is longer than the ' . (strlen($jpeg) - 1) . ' bytes that may be read whole; raise that ceiling with ImageFile::setMaxFileSize() or the memory budget.',
			JPEGImage::class,
		], array_map(static fn (\Fiber $fiber): string => $fiber->getReturn(), $fibers));
	}

	public function testTheReserveIsWhatAShareOfTheLimitIsNotTakenOf()
	{
		$gib = 1 << 30;
		ini_set('memory_limit', (string) (8 * $gib));
		$limits = new Limits();
		self::assertSame([ImageFile::BudgetReserve, 4 * $gib - ImageFile::BudgetReserve / 2], [$limits->getReserve(), $limits->getMemoryBudget()]);
		$limits->setReserve(2 * $gib);
		self::assertSame([2 * $gib, 3 * $gib], [$limits->getReserve(), $limits->getMemoryBudget()]);
		self::assertSame(ImageFile::getDefaultLimits()->getMemoryBudget(), 4 * $gib - ImageFile::BudgetReserve / 2);
		// A budget of more than half leaves decoding what the limit has beside the reserve.
		$limits->setMemoryBudget('100%');
		self::assertSame(6 * $gib - 3 * 100, $limits->getDecodingBudget(100));
		$limits->setReserve(9 * $gib);
		self::assertSame(0, $limits->getMemoryBudget(), 'a reserve past the limit leaves nothing');
		$limits->setReserve(0);
		self::assertSame(8 * $gib, $limits->getMemoryBudget());
		$limits->setReserve(null);
		self::assertSame(ImageFile::BudgetReserve, $limits->getReserve());
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('The memory reserve, -1, must be a number of bytes from zero up');
		$limits->setReserve(-1);
	}

	public function testTheGraphicsLibraryIsChosenForEachApplication()
	{
		$limits = new Limits();
		self::assertNull($limits->getGraphicsMode());
		$limits->setGraphicsMode(ImageGraphicsMode::Imagick);
		$chosen = ImageGraphics::getDefaultMode();
		ImageFile::setLimitsResolver(static fn (): Limits => $limits);
		self::assertSame(ImageGraphicsMode::Imagick, ImageGraphics::getDefaultMode());
		// One that is not loaded is refused where a picture is to be made of it, and not
		// found out by a call to a function that is not there.
		try {
			(new class () extends ImageGraphics {
				public static function hasImagick(): bool
				{
					return false;
				}
			})::getLibrary();
			self::fail('a library that is not loaded was handed out');
		} catch (\RuntimeException $e) {
			self::assertSame('The Imagick graphics library extension is not loaded.', $e->getMessage());
		}
		$limits->setGraphicsMode(null);
		self::assertSame($chosen, ImageGraphics::getDefaultMode());
		try {
			$limits->setGraphicsMode('Cairo');
			self::fail('a name that is no library was taken');
		} catch (\InvalidArgumentException $e) {
			self::assertSame('\'Cairo\' is not a supported graphics library; use \'GD\' or \'Imagick\'.', $e->getMessage());
		}
		self::assertNull($limits->getGraphicsMode());
	}
}

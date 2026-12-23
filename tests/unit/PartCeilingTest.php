<?php

use Belisoful\Image\AVIImage;
use Belisoful\Image\BMFF\BMFFBox;
use Belisoful\Image\BMFFFile;
use Belisoful\Image\GIFImage;
use Belisoful\Image\ICC\ICCProfile;
use Belisoful\Image\ImageFile;
use Belisoful\Image\ImageGraphics;
use Belisoful\Image\JPEGImage;
use Belisoful\Image\JXLImage;
use Belisoful\Image\Meta\EXIF;
use Belisoful\Image\Meta\EXIFAudio;
use Belisoful\Image\PNGImage;
use Belisoful\Image\PrivacyCategory;
use Belisoful\Image\RIFFChunkType;
use Belisoful\Image\RIFFContainer;
use Belisoful\Image\RIFFList;
use Belisoful\Image\Stream\BinaryReader;
use Belisoful\Image\TIFF\TIFFDocument;
use Belisoful\Image\TIFFImage;
use Belisoful\Image\WebPImage;

/**
 * Every parser makes one record of each part it meets — a segment, a chunk, a box, a block —
 * and a record costs a few hundred bytes however small the part is on disk.  The part
 * ceiling is what stops a file of nothing but empty parts from costing many times its size:
 * each container is given such a file here, eagerly and through its lazy reader, and must
 * refuse it with an exception a caller can catch rather than exhaust the memory limit.
 */
class PartCeilingTest extends PHPUnit\Framework\TestCase
{
	/** @var string The memory limit the suite runs under, which the tests here move. */
	private string $_memoryLimit;

	protected function setUp(): void
	{
		// The ceilings follow the memory limit, so each test starts from none: the fixed
		// defaults, whatever limit the suite itself was started with.
		$this->_memoryLimit = (string) ini_set('memory_limit', '-1');
	}

	protected function tearDown(): void
	{
		ImageFile::setMemoryBudget(null);
		ImageFile::setMaxParts(null);
		ImageFile::setMaxFileSize(null);
		PNGImage::setMaxInflatedSize(null);
		ImageGraphics::setMaxPixels(null);
		ini_set('memory_limit', $this->_memoryLimit);
		TestIOHelper::removeTempFiles();
	}

	public function testAMemoryBudgetSetsTheThreeCeilings()
	{
		// 128 MiB is the budget the parts and inflation defaults were sized for.
		ImageFile::setMemoryBudget(128 * 1024 * 1024);
		self::assertSame(128 * 1024 * 1024, ImageFile::getMemoryBudget());
		self::assertSame(ImageFile::DefaultMaxParts, ImageFile::getMaxParts());
		self::assertSame(PNGImage::MaxInflatedSize, PNGImage::getMaxInflatedSize());
		self::assertSame(8 * 1024 * 1024, ImageGraphics::getMaxPixels());

		ImageFile::setMemoryBudget(32 * 1024 * 1024);
		self::assertSame(16384, ImageFile::getMaxParts());
		self::assertSame(4 * 1024 * 1024, PNGImage::getMaxInflatedSize());
		self::assertSame(2 * 1024 * 1024, ImageGraphics::getMaxPixels());

		// Each ceiling's own setter moves it alone, and set back it is the budget's.
		ImageFile::setMaxParts(10);
		PNGImage::setMaxInflatedSize(20);
		ImageGraphics::setMaxPixels(30);
		self::assertSame(10, ImageFile::getMaxParts());
		self::assertSame(20, PNGImage::getMaxInflatedSize());
		self::assertSame(30, ImageGraphics::getMaxPixels());
		ImageFile::setMaxParts(null);
		self::assertSame(16384, ImageFile::getMaxParts());
		self::assertSame(20, PNGImage::getMaxInflatedSize());

		// A ceiling set on its own outlasts a new budget, which moves only the others...
		ImageFile::setMemoryBudget(64 * 1024 * 1024);
		self::assertSame(32768, ImageFile::getMaxParts());
		self::assertSame(20, PNGImage::getMaxInflatedSize());
		self::assertSame(30, ImageGraphics::getMaxPixels());

		// ...until its own setter hands it back.
		PNGImage::setMaxInflatedSize(null);
		ImageGraphics::setMaxPixels(null);
		self::assertSame(8 * 1024 * 1024, PNGImage::getMaxInflatedSize());
		self::assertSame(4 * 1024 * 1024, ImageGraphics::getMaxPixels());

		// With no budget and no memory limit, the fixed defaults -- and still a ceiling's own
		// value where it has one.
		ImageFile::setMaxParts(10);
		ImageFile::setMemoryBudget(null);
		self::assertSame(10, ImageFile::getMaxParts());
		ImageFile::setMaxParts(null);
		self::assertNull(ImageFile::getMemoryBudget());
		self::assertNull(ImageFile::getBudgetCeiling(ImageFile::BudgetBytesPerPart));
		self::assertSame(ImageFile::DefaultMaxParts, ImageFile::getMaxParts());
		self::assertSame(PNGImage::MaxInflatedSize, PNGImage::getMaxInflatedSize());
		self::assertSame(ImageGraphics::DefaultMaxPixels, ImageGraphics::getMaxPixels());
	}

	public function testTheBudgetIsHalfTheMemoryLimitUntilOneIsSet()
	{
		$gib = 1 << 30;
		self::assertSame(0.5, ImageFile::DefaultBudgetShare);
		// Half of what the limit leaves after the room PHP and the library's own classes
		// stand in, which no ratio has a term for: the limits set here are that much over
		// a round number.
		self::assertSame(11 << 20, ImageFile::BudgetReserve);

		ini_set('memory_limit', '16395M');
		self::assertSame(8 * $gib, ImageFile::getMemoryBudget());
		self::assertSame(intdiv(8 * $gib, ImageFile::BudgetBytesPerPart), ImageFile::getMaxParts());
		self::assertSame($gib, PNGImage::getMaxInflatedSize());
		self::assertSame(intdiv($gib, 2), ImageGraphics::getMaxPixels());

		// The limit is read each time, in whichever way PHP was given it.
		ini_set('memory_limit', '32779m');
		self::assertSame(16 * $gib, ImageFile::getMemoryBudget());
		ini_set('memory_limit', (string) (64 * $gib + ImageFile::BudgetReserve));
		self::assertSame(32 * $gib, ImageFile::getMemoryBudget());
		self::assertSame(32 * $gib, ImageFile::getMemoryBudget(), 'and parsed once for each value it takes');

		// A budget that was set does not follow the limit, and unset it does again.
		ImageFile::setMemoryBudget($gib);
		self::assertSame($gib, ImageFile::getMemoryBudget());
		ImageFile::setMemoryBudget(null);
		self::assertSame(32 * $gib, ImageFile::getMemoryBudget());

		// No limit is no budget: nothing to take half of.
		ini_set('memory_limit', '-1');
		self::assertNull(ImageFile::getMemoryBudget());
		self::assertSame(ImageFile::DefaultMaxParts, ImageFile::getMaxParts());
	}

	public function testDecodingMayTakeMoreThanTheBudget()
	{
		$gib = 1 << 30;
		self::assertSame([1.71, 3], [ImageFile::DecodingBudgetShare, ImageFile::DecodingBytesPerEncodedByte]);
		$share = static fn (int $gibs): int => (int) (1.71 * ($gibs * $gib));
		$budgets = [];
		foreach (['the default' => null, 'a quarter' => '25%', 'all' => '100%', 'bytes' => $gib, 'more than the limit' => 100 * $gib, 'none' => 0] as $name => $budget) {
			foreach ([(string) (64 * $gib + ImageFile::BudgetReserve), '-1'] as $limit) {
				ini_set('memory_limit', $limit);
				ImageFile::setMemoryBudget($budget);
				$budgets[$name][] = array_map(ImageFile::getDecodingBudget(...), [0, $gib >> 1, 8 * $gib, 64 * $gib]);
			}
		}
		// The encoded bytes have what is left of two budgets, or of the limit where a budget
		// of more than half was asked for.
		self::assertSame([
			'the default' => [[$share(32), $share(32), 40 * $gib, 0], [null, null, null, null]],
			'a quarter' => [[$share(16), $share(16), 8 * $gib, 0], [null, null, null, null]],
			'all' => [[64 * $gib, 64 * $gib - 3 * ($gib >> 1), 40 * $gib, 0], [null, null, null, null]],
			'bytes' => [[$share(1), $gib >> 1, 0, 0], [$share(1), $gib >> 1, 0, 0]],
			'more than the limit' => [[100 * $gib, 100 * $gib - 3 * ($gib >> 1), 76 * $gib, 0], [$share(100), $share(100), $share(100), 8 * $gib]],
			'none' => [[0, 0, 0, 0], [0, 0, 0, 0]],
		], $budgets);
		ImageFile::setMemoryBudget('99999999999999999999G');
		self::assertSame(PHP_INT_MAX >> 1, ImageFile::getDecodingBudget());
	}

	public function testTheMemoryLimitIsReadAsPhpReadsIt()
	{
		$gib = 1 << 30;
		// Every one of these is 16,395 MiB to PHP, the last three with a warning as it is
		// set.  Read by a pattern of the library's own, each but the first was no limit:
		// no file ceiling at all, in a process that had a limit to run out of.
		foreach (['16395M', '+16395M', '0x400b00000', '0b10000000000101100000000000000000000', '040013M', '16395.5M', ' 16395M'] as $text) {
			@ini_set('memory_limit', $text);
			self::assertSame($text, ini_get('memory_limit'));
			self::assertSame(8 * $gib, ImageFile::getMemoryBudget(), "'$text'");
			self::assertSame(2 * $gib, ImageFile::getMaxFileSize(), "'$text'");
		}
		// A leading zero is octal to PHP, and so here: 0100000M is 32,768 MiB.
		ini_set('memory_limit', '0100000M');
		self::assertSame(16 * $gib - ImageFile::BudgetReserve / 2, ImageFile::getMemoryBudget());

		// No limit is spelled one way.
		ini_set('memory_limit', '-1');
		self::assertNull(ImageFile::getMemoryBudget());
		self::assertNull(ImageFile::getMaxFileSize());
	}

	public function testABudgetMayBeASizeOrAShareOfTheMemoryLimit()
	{
		$sizes = [
			'1024' => 1024,
			'512K' => 512 << 10,
			'256M' => 256 << 20,
			'1G' => 1 << 30,
			'2g' => 2 << 30,
			' 64 M ' => 64 << 20,
			'0' => 0,
			'99999999999999999999G' => intdiv(PHP_INT_MAX, 1 << 30) << 30,
		];
		foreach ($sizes as $text => $bytes) {
			ImageFile::setMemoryBudget((string) $text);
			self::assertSame($bytes, ImageFile::getMemoryBudget(), "'$text'");
		}
		self::assertSame(intdiv(256 << 20, ImageFile::BudgetBytesPerPart), (function () {
			ImageFile::setMemoryBudget('256M');
			return ImageFile::getMaxParts();
		})());

		// A share is of the limit the process runs under, read when it is asked for.
		ini_set('memory_limit', '16395M');
		$gib = 1 << 30;
		foreach (['25%' => 4 * $gib, '12.5%' => 2 * $gib, ' 100 % ' => 16 * $gib, '0%' => 0] as $text => $bytes) {
			ImageFile::setMemoryBudget($text);
			self::assertSame($bytes, ImageFile::getMemoryBudget(), "'$text'");
		}
		ImageFile::setMemoryBudget('25%');
		ini_set('memory_limit', '32779M');
		self::assertSame(8 * $gib, ImageFile::getMemoryBudget());
		self::assertSame($gib, PNGImage::getMaxInflatedSize());

		// A share of no limit is no budget.
		ini_set('memory_limit', '-1');
		self::assertNull(ImageFile::getMemoryBudget());
		self::assertSame(ImageGraphics::DefaultMaxPixels, ImageGraphics::getMaxPixels());
	}

	public function testABudgetThatIsNotOneIsRefused()
	{
		ImageFile::setMemoryBudget('256M');
		foreach ([-1, '-5M', '150%', '100.5%', '5.5M', '1T', '1GB', 'lots', '', '%'] as $budget) {
			try {
				ImageFile::setMemoryBudget($budget);
				self::fail("'$budget' is not a budget");
			} catch (\InvalidArgumentException $e) {
				self::assertStringContainsString("'$budget'", $e->getMessage());
			}
			self::assertSame(256 << 20, ImageFile::getMemoryBudget(), 'and the budget is as it was');
		}
	}

	public function testABudgetIsWhatRefusesAFileThatWouldNotFitIt()
	{
		// Three hundred empty chunks are nothing to the default ceiling and too many for a
		// budget of a few hundred kilobytes, which allows two hundred.
		$png = $this->png(str_repeat($this->pngChunk('tEXt'), 300));
		self::assertInstanceOf(PNGImage::class, PNGImage::fromString($png));

		foreach ([200 * ImageFile::BudgetBytesPerPart, '400K'] as $budget) {
			ImageFile::setMemoryBudget($budget);
			try {
				PNGImage::fromString($png);
				self::fail('a file over its budget was opened');
			} catch (\UnexpectedValueException $e) {
				self::assertStringContainsString('parts', $e->getMessage());
			}
		}
	}

	// ---- the file ceiling: the length of a file read whole ----

	private function assertTooLong(callable $open, string $what): void
	{
		try {
			$open();
			self::fail("$what is over the file ceiling");
		} catch (\UnexpectedValueException $e) {
			self::assertStringContainsString('longer than the', $e->getMessage(), $what);
			self::assertStringContainsString('setMaxFileSize()', $e->getMessage(), $what);
		}
	}

	public function testALazyReadCountsWhatItHoldsAgainstTheFileCeiling()
	{
		$source = static fn (string $bytes) => TestIOHelper::dataResource($bytes);
		$held = function (callable $open, string $what): void {
			try {
				$open();
				self::fail("$what is read whole, and over the file ceiling");
			} catch (\UnexpectedValueException $e) {
				self::assertStringContainsString('read whole beside its picture data', $e->getMessage(), $what);
				self::assertStringContainsString('setMaxFileSize()', $e->getMessage(), $what);
			}
		};
		$long = str_repeat('t', 2000);
		$magic = "\x01" . implode('', array_map('chr', range(255, 0))) . "\0";
		$packet = "\x21\xFF\x0BXMP DataXMP" . $long . $magic;
		ImageFile::setMaxFileSize(1000);

		// The picture data stays in the source, however long it is.
		self::assertCount(3, PNGImage::fromStreamLazy($source($this->png($this->pngChunk('IDAT', $long))))->getChunks());
		self::assertInstanceOf(WebPImage::class, WebPImage::fromStreamLazy($source($this->riff('WEBP', $this->chunk('VP8 ', $long)))));
		$frame = "\x2C" . pack('vvvv', 0, 0, 1, 1) . "\x00\x02" . str_repeat("\xFF" . str_repeat('p', 255), 8) . "\x00";
		self::assertInstanceOf(GIFImage::class, GIFImage::fromStreamLazy($source($this->gif($frame))));

		// What is read whole is counted.  A file that is one text chunk, one chunk of no
		// known kind, one extension, one packet or what follows its trailer was held like
		// a file read whole, three times over, with no ceiling asked.
		$held(fn () => PNGImage::fromStreamLazy($source($this->png($this->pngChunk('tEXt', $long)))), 'a PNG text chunk');
		$two = $this->pngChunk('tEXt', str_repeat('t', 600)) . $this->pngChunk('zzZz', str_repeat('z', 600));
		$held(fn () => PNGImage::fromStreamLazy($source($this->png($two))), 'two PNG chunks together');
		$held(fn () => WebPImage::fromStreamLazy($source($this->riff('WEBP', $this->chunk('VNDR', $long)))), 'a WebP chunk');
		$comment = "\x21\xFE" . str_repeat("\xFF" . str_repeat('c', 255), 8) . "\x00";
		$held(fn () => GIFImage::fromStreamLazy($source($this->gif($comment))), 'a GIF comment');
		$held(fn () => GIFImage::fromStreamLazy($source($this->gif($packet))), 'a GIF XMP packet');
		$held(fn () => GIFImage::fromStreamLazy($source($this->gif('') . $long)), 'what follows a GIF trailer');

		// A scan of a TIFF holds its values: fields may be many, and all name the same bytes.
		$fields = '';
		foreach ([0x9000, 0x9001, 0x9002] as $tag) {
			$fields .= pack('vvVV', $tag, 7, 600, 50);
		}
		$tiff = "II*\0" . pack('V', 8) . pack('v', 3) . $fields . pack('V', 0) . str_repeat('v', 600) . str_repeat("\0", 1400);
		$scanned = TIFFDocument::scanStream($source($tiff));
		self::assertSame([0x9000], array_keys($scanned->getIfd(0)->getTags()));
		self::assertCount(2, preg_grep('/more than the scan may still hold/', $scanned->getWarnings()));

		// Under the ceiling each reads as it did.
		ImageFile::setMaxFileSize(100000);
		self::assertSame($long, GIFImage::fromStreamLazy($source($this->gif('') . $long))->getTrailingData());
		self::assertSame($long, GIFImage::fromStreamLazy($source($this->gif($packet)))->getXmpText());
		self::assertCount(3, TIFFDocument::scanStream($source($tiff))->getIfd(0)->getTags());
		// A packet with more after it: the reader goes on from the end of the trailer.
		$gif = GIFImage::fromStreamLazy($source($this->gif($packet . $comment)));
		self::assertSame($long, $gif->getXmpText());
		self::assertSame([str_repeat('c', 2040)], $gif->getComments());
	}

	public function testTheFileCeilingFollowsTheBudget()
	{
		// No memory limit and so no budget: a file may be any length.
		self::assertNull(ImageFile::getMaxFileSize());
		ImageFile::assertFileSize(PHP_INT_MAX);

		// Reading and saving a file peaks at up to 3.8 times its length, so a budget allows
		// a quarter of itself.  (The limit set here is one the suite's own memory fits under
		// however it is run: PHP refuses a limit below what is already in use.)
		ini_set('memory_limit', '16395M');
		self::assertSame(4, ImageFile::BudgetBytesPerFileByte);
		self::assertSame(2 << 30, ImageFile::getMaxFileSize());
		ImageFile::setMemoryBudget('100M');
		self::assertSame(25 << 20, ImageFile::getMaxFileSize());
		// A budget of 60 MiB, about half of what PHP's stock 128M leaves, is a file of 15.
		ImageFile::setMemoryBudget(60 << 20);
		self::assertSame(15 << 20, ImageFile::getMaxFileSize());

		// Its own setter moves it alone and outlasts a new budget, until it is handed back.
		ImageFile::setMaxFileSize(1000);
		ImageFile::setMemoryBudget('1G');
		self::assertSame(1000, ImageFile::getMaxFileSize());
		ImageFile::assertFileSize(1000);   // exactly at the ceiling
		$this->assertTooLong(fn () => ImageFile::assertFileSize(1001), 'one byte more');
		ImageFile::setMaxFileSize(null);
		self::assertSame(1 << 28, ImageFile::getMaxFileSize());
	}

	public function testEveryContainerRefusesAFileLongerThanTheFileCeiling(): void
	{
		foreach ($this->filesOfEmptyParts() as $what => [$class, $bytes, $hasLazy]) {
			$path = TestIOHelper::tempFile($bytes);
			$opens = [
				'from a string' => fn () => $class::fromString($bytes),
				'from a file' => fn () => $class::fromFile($path),
				'from a resource' => fn () => $class::fromStream(TestIOHelper::dataResource($bytes)),
				'from a stream' => fn () => $class::fromStream(new TestPsr7Stream($bytes)),
				'from a file, whatever it holds' => fn () => ImageFile::fromFile($path),
			];
			foreach ($opens as $how => $open) {
				ImageFile::setMaxFileSize(strlen($bytes));
				self::assertInstanceOf($class, $open(), "$what $how: a file exactly at the ceiling is read");
				ImageFile::setMaxFileSize(strlen($bytes) - 1);
				$this->assertTooLong($open, "$what $how");
			}
			if ($hasLazy) {
				// A lazy read holds the structure and leaves the payloads where they are.
				self::assertInstanceOf($class, $class::fromStreamLazy(TestIOHelper::dataResource($bytes)), "$what, read lazily");
			}
		}
	}

	public function testAStreamIsReadNoFurtherThanTheFileCeiling(): void
	{
		$long = $this->png(str_repeat($this->pngChunk('tEXt', str_repeat('a', 100)), 20));
		ImageFile::setMaxFileSize(100);

		// One byte past the ceiling is all it takes to know, and all that is read.
		$stream = new TestPsr7Stream($long);
		$this->assertTooLong(fn () => PNGImage::fromStream($stream), 'a stream');
		self::assertSame(101, $stream->tell());

		$resource = TestIOHelper::dataResource($long);
		$this->assertTooLong(fn () => PNGImage::fromStream($resource), 'a resource');
		self::assertSame(101, ftell($resource));

		// With no memory limit there is no ceiling, and a stream or a file is read to its end.
		ImageFile::setMaxFileSize(null);
		self::assertNull(ImageFile::getMaxFileSize());
		self::assertInstanceOf(PNGImage::class, PNGImage::fromStream(new TestPsr7Stream($long)));
		self::assertInstanceOf(PNGImage::class, PNGImage::fromFile(TestIOHelper::tempFile($long)));

		// The largest ceiling there is still reads a stream to its end.
		ImageFile::setMaxFileSize(PHP_INT_MAX);
		self::assertInstanceOf(PNGImage::class, PNGImage::fromStream(new TestPsr7Stream($long)));
		self::assertInstanceOf(PNGImage::class, PNGImage::fromStream(TestIOHelper::dataResource($long)));
	}

	public function testTheOtherWholeFileReadersKeepToTheFileCeiling(): void
	{
		$wave = $this->riff('WAVE', $this->chunk('JUNK', str_repeat('a', 64)));
		$tiff = "MM\x00\x2A\x00\x00\x00\x08" . pack('n', 1) . pack('nnNN', 0x0100, 4, 1, 1) . pack('N', 0);
		$wavePath = TestIOHelper::tempFile($wave);
		$tiffPath = TestIOHelper::tempFile($tiff);
		$opens = [
			'a RIFF container from a string' => [fn () => RIFFContainer::fromString($wave), strlen($wave)],
			'a RIFF container from a stream' => [fn () => RIFFContainer::fromStream(new TestPsr7Stream($wave)), strlen($wave)],
			'a RIFF container from a file' => [fn () => RIFFContainer::fromFile($wavePath), strlen($wave)],
			'an Exif audio file from a string' => [fn () => EXIFAudio::fromString($wave), strlen($wave)],
			'an Exif audio file from a stream' => [fn () => EXIFAudio::fromStream(TestIOHelper::dataResource($wave)), strlen($wave)],
			'an Exif audio file from a file' => [fn () => EXIFAudio::fromFile($wavePath), strlen($wave)],
			'the EXIF of a TIFF file' => [fn () => EXIF::fromTiffFile($tiffPath), strlen($tiff)],
		];
		foreach ($opens as $what => [$open, $length]) {
			ImageFile::setMaxFileSize($length);
			self::assertIsObject($open(), "$what: exactly at the ceiling");
			ImageFile::setMaxFileSize($length - 1);
			$this->assertTooLong($open, $what);
		}

		// A file that cannot be opened is still that, not a matter of its length.
		ImageFile::setMaxFileSize(null);
		foreach ([fn () => ImageFile::fromFile($tiffPath . '.absent'), fn () => RIFFContainer::fromFile($tiffPath . '.absent'), fn () => EXIFAudio::fromFile($tiffPath . '.absent'), fn () => EXIF::fromTiffFile($tiffPath . '.absent')] as $open) {
			try {
				$open();
				self::fail('a file that is not there was read');
			} catch (\RuntimeException $e) {
				self::assertStringContainsString('cannot be read', $e->getMessage());
			}
		}
	}

	private function chunk(string $id, string $payload = ''): string
	{
		return ContainerFixtures::chunk($id, $payload);
	}

	private function riff(string $form, string $body): string
	{
		return 'RIFF' . pack('V', 4 + strlen($body)) . $form . $body;
	}

	private function pngChunk(string $type, string $payload = ''): string
	{
		return pack('N', strlen($payload)) . $type . $payload . pack('N', crc32($type . $payload));
	}

	private function png(string $chunks): string
	{
		return "\x89PNG\r\n\x1a\n" . $this->pngChunk('IHDR', pack('NNCCCCC', 1, 1, 8, 0, 0, 0, 0)) . $chunks . $this->pngChunk('IEND');
	}

	private function gif(string $blocks): string
	{
		return 'GIF89a' . pack('vv', 1, 1) . "\x00\x00\x00" . $blocks . "\x3B";
	}

	private function assertRefused(callable $open, string $what): void
	{
		try {
			$open();
			self::fail("$what is over the part ceiling");
		} catch (\UnexpectedValueException $e) {
			self::assertStringContainsString('parts its ceiling and length allow', $e->getMessage(), $what);
		}
	}

	public function testPartCeiling(): void
	{
		self::assertSame(1 << 16, ImageFile::DefaultMaxParts);
		self::assertSame(ImageFile::DefaultMaxParts, ImageFile::getMaxParts());
		ImageFile::assertPartCount(65536);   // exactly at the ceiling
		$this->assertRefused(fn () => ImageFile::assertPartCount(65537), 'one part more');

		// A file earns one more part for every 256 bytes of its length, so a large file of
		// ordinary parts is never refused for being large.
		ImageFile::assertPartCount(65537, 256);
		ImageFile::assertPartCount(65536 + 4096, 1 << 20);
		$this->assertRefused(fn () => ImageFile::assertPartCount(65538, 511), 'two parts more in 511 bytes');

		ImageFile::setMaxParts(4);
		self::assertSame(4, ImageFile::getMaxParts());
		self::assertTrue(ImageFile::allowsPartCount(4));
		self::assertFalse(ImageFile::allowsPartCount(5), 'the same answer as a question, for metadata that reads as absent');
		self::assertTrue(ImageFile::allowsPartCount(5, 256));
		ImageFile::assertPartCount(4);
		$this->assertRefused(fn () => ImageFile::assertPartCount(5), 'five parts under a ceiling of four');

		ImageFile::setMaxParts(null);
		self::assertSame(ImageFile::DefaultMaxParts, ImageFile::getMaxParts());
	}

	/**
	 * Each container, given forty of the smallest part its format has.
	 * @return array<string, array{0: class-string<ImageFile>, 1: string, 2: bool}> The class, the bytes,
	 *   and whether the class has a lazy reader.
	 */
	private function filesOfEmptyParts(): array
	{
		return [
			'JPEG segments' => [JPEGImage::class, "\xFF\xD8" . str_repeat("\xFF\xE5\x00\x02", 40) . "\xFF\xD9", true],
			'PNG chunks' => [PNGImage::class, $this->png(str_repeat($this->pngChunk('tEXt'), 40)), true],
			'GIF blocks' => [GIFImage::class, $this->gif(str_repeat("\x21\xFE\x00", 40)), true],
			'GIF data sub-blocks' => [GIFImage::class, $this->gif("\x21\xFE" . str_repeat("\x01x", 40 * GIFImage::SubBlocksPerPart) . "\x00"), true],
			'WebP chunks' => [WebPImage::class, $this->riff('WEBP', str_repeat($this->chunk('JUNK'), 40)), true],
			'AVI chunks' => [AVIImage::class, $this->riff('AVI ', str_repeat($this->chunk('JUNK'), 40)), true],
			'HEIF boxes' => [BMFFFile::class, ContainerFixtures::box('ftyp', 'heic' . pack('N', 0) . 'mif1heic') . str_repeat(ContainerFixtures::box('free'), 40), true],
			'JPEG XL boxes' => [JXLImage::class, ContainerFixtures::jxl(...array_fill(0, 40, ContainerFixtures::box('free'))), true],
			'TIFF directory entries' => [TIFFImage::class, "MM\x00\x2A\x00\x00\x00\x08" . pack('n', 40) . str_repeat(pack('nnNN', 0x0100, 4, 1, 1), 40) . pack('N', 0), true],
		];
	}

	public function testEveryContainerRefusesAFileOfMorePartsThanItsCeilingAllows(): void
	{
		foreach ($this->filesOfEmptyParts() as $what => [$class, $bytes, $hasLazy]) {
			ImageFile::setMaxParts(null);
			self::assertInstanceOf($class, $class::fromString($bytes), "$what: forty parts are nothing under the default ceiling");

			ImageFile::setMaxParts(8);
			$this->assertRefused(fn () => $class::fromString($bytes), $what);
			if ($hasLazy) {
				$this->assertRefused(fn () => $class::fromStreamLazy(TestIOHelper::dataResource($bytes)), "$what, read lazily");
			}
		}
	}

	public function testUnderABudgetTheBytesHeldAndThePartsArePaidForTogether(): void
	{
		ImageFile::setMemoryBudget(1 << 20);
		self::assertSame(512, ImageFile::getMaxParts());
		self::assertSame(1 << 18, ImageFile::getMaxFileSize());

		// Four bytes of the budget for a byte held and 2048 for a part, out of the one budget.
		self::assertSame(512, ImageFile::getPartAllowance());
		self::assertSame(511, ImageFile::getPartAllowance(512));
		self::assertSame(256, ImageFile::getPartAllowance(1 << 17), 'half the file ceiling leaves half the parts');
		self::assertSame(0, ImageFile::getPartAllowance(1 << 18), 'a file as long as its ceiling has nothing left for parts');
		self::assertSame(0, ImageFile::getPartAllowance(PHP_INT_MAX), 'nor has a length no budget pays for');
		self::assertTrue(ImageFile::allowsPartCount(256, 1 << 17));
		self::assertFalse(ImageFile::allowsPartCount(257, 1 << 17));
		ImageFile::assertPartCount(256, 1 << 17);
		try {
			ImageFile::assertPartCount(257, 1 << 17);
			self::fail('one part more than the bytes held leave room for');
		} catch (\UnexpectedValueException $e) {
			self::assertStringContainsString('more than the 256 parts', $e->getMessage());
			self::assertStringContainsString('the memory budget', $e->getMessage());
		}
		// Bytes that take the whole budget are named as what leaves no room, not as a ceiling of no parts.
		foreach ([1 << 18, (1 << 18) - 1] as $held) {
			try {
				ImageFile::assertPartCount(1, $held);
				self::fail('nothing of the budget is left for a part');
			} catch (\UnexpectedValueException $e) {
				self::assertStringContainsString("held in {$held} bytes, which leaves none of the memory budget for its parts", $e->getMessage());
			}
		}

		// What a lazy reader leaves in its source costs nothing: only what it holds is paid for.
		self::assertSame(512, ImageFile::getPartAllowance(0, 1 << 30));
		self::assertSame(256, ImageFile::getPartAllowance(1 << 17, 1 << 30));

		// A file ceiling set on its own is the caller's answer for the bytes.
		ImageFile::setMaxFileSize(1 << 19);
		self::assertSame(512, ImageFile::getPartAllowance(1 << 18));
		ImageFile::setMaxFileSize(null);

		// A part ceiling set on its own is the caller's too, and a long source earns more.
		ImageFile::setMaxParts(10);
		self::assertSame(14, ImageFile::getPartAllowance(1024));
		self::assertSame(18, ImageFile::getPartAllowance(1024, 2048));
		self::assertTrue(ImageFile::allowsPartCount(18, 1024, 2048));
		self::assertFalse(ImageFile::allowsPartCount(19, 1024, 2048));
		ImageFile::setMaxParts(null);

		// And so is the default of a process with no memory limit, where there is no budget.
		ImageFile::setMemoryBudget(null);
		self::assertNull(ImageFile::getMemoryBudget());
		self::assertSame(ImageFile::DefaultMaxParts + 4, ImageFile::getPartAllowance(1024));
		self::assertSame(ImageFile::DefaultMaxParts + 8, ImageFile::getPartAllowance(0, 2048));
	}

	/**
	 * Each container as two files of the same 150 small parts: one of them alone, and one
	 * with 200,000 bytes of picture data beside them.  A test of something else than the
	 * ceilings asks for fewer of both.
	 * @param int $parts The number of small parts, three or more.
	 * @param int $picture The bytes of picture data.
	 * @return array<string, array{0: class-string<ImageFile>, 1: string, 2: string, 3: bool}> The
	 *   class, the short file, the long one, and whether the class has a lazy reader.
	 */
	private function filesOfPartsAndPicture(int $parts = 150, int $picture = 200000): array
	{
		$fill = str_repeat("\0", $picture);
		$jpeg = "\xFF\xD8" . str_repeat("\xFF\xE5\x00\x02", $parts);
		$png = str_repeat($this->pngChunk('tEXt'), $parts);
		$gif = str_repeat("\x21\xFE\x00", $parts);
		$frame = "\x2C" . pack('vvvv', 0, 0, 1, 1) . "\x00\x02" . str_repeat("\xFF" . str_repeat("\0", 255), max(1, intdiv($picture, 255) - 2)) . "\x00";
		$junk = str_repeat($this->chunk('JUNK'), $parts);
		$heif = ContainerFixtures::box('ftyp', 'heic' . pack('N', 0) . 'mif1heic') . str_repeat(ContainerFixtures::box('free'), $parts);
		$boxes = array_fill(0, $parts, ContainerFixtures::box('free'));
		// The TIFF's picture is a strip, which a lazy read claims and leaves in the source.
		$tiff = "MM\x00\x2A\x00\x00\x00\x08" . pack('n', $parts) . str_repeat(pack('nnNN', 0x0100, 4, 1, 1), $parts - 2);
		$strip = $tiff . pack('nnNN', 0x0111, 4, 1, 8 + 2 + $parts * 12 + 4) . pack('nnNN', 0x0117, 4, 1, strlen($fill)) . pack('N', 0) . $fill;
		$tiff .= str_repeat(pack('nnNN', 0x0100, 4, 1, 1), 2) . pack('N', 0);
		return [
			'JPEG' => [JPEGImage::class, $jpeg . "\xFF\xD9", $jpeg . "\xFF\xDA\x00\x02" . $fill . "\xFF\xD9", true],
			'PNG' => [PNGImage::class, $this->png($png), $this->png($png . $this->pngChunk('IDAT', $fill)), true],
			'GIF' => [GIFImage::class, $this->gif($gif), $this->gif($gif . $frame), true],
			'WebP' => [WebPImage::class, $this->riff('WEBP', $junk), $this->riff('WEBP', $junk . $this->chunk('VP8 ', $fill)), true],
			'AVI' => [AVIImage::class, $this->riff('AVI ', $junk), $this->riff('AVI ', $junk . $this->chunk('LIST', 'movi' . $fill)), true],
			'HEIF' => [BMFFFile::class, $heif, $heif . ContainerFixtures::box('mdat', $fill), true],
			'JPEG XL' => [JXLImage::class, ContainerFixtures::jxl(...$boxes), ContainerFixtures::jxl(...$boxes, ...[ContainerFixtures::box('jxlp', $fill)]), true],
			'TIFF' => [TIFFImage::class, $tiff, $strip, true],
		];
	}

	public function testACeilingUnderZeroIsRefusedAndTheOneSetIsKept(): void
	{
		// Taken as it was, a ceiling under zero refused every file, an empty one too, with
		// a message naming the number; zero is a ceiling, and null the budget's.
		$ceilings = [
			'part' => [ImageFile::setMaxParts(...), ImageFile::getMaxParts(...)],
			'file' => [ImageFile::setMaxFileSize(...), ImageFile::getMaxFileSize(...)],
			'pixel' => [ImageGraphics::setMaxPixels(...), ImageGraphics::getMaxPixels(...)],
			'decoded pixel' => [ImageGraphics::setMaxDecodedPixels(...), ImageGraphics::getMaxDecodedPixels(...)],
			'inflation' => [PNGImage::setMaxInflatedSize(...), PNGImage::getMaxInflatedSize(...)],
		];
		$faults = [];
		try {
			foreach ($ceilings as $what => [$set, $get]) {
				$set(7);
				foreach ([-1, PHP_INT_MIN] as $value) {
					try {
						$set($value);
						$faults[] = "the $what ceiling took $value";
					} catch (\InvalidArgumentException $e) {
						if ($e->getMessage() !== "The $what ceiling, $value, must be a number from zero up, or null for the memory budget's.") {
							$faults[] = "$what: " . $e->getMessage();
						}
					}
				}
				$set(0);
				if ($get() !== 0) {
					$faults[] = "the $what ceiling did not take zero";
				}
				$set(7);
				if ($get() !== 7) {
					$faults[] = "the $what ceiling was not kept";
				}
			}
		} finally {
			ImageGraphics::setMaxDecodedPixels(null);
		}
		self::assertSame([], $faults);
	}

	public function testAPartCeilingOfTheLargestIntegerIsNoCeiling(): void
	{
		// The largest integer is how a caller says "no ceiling".  The allowance for the
		// length is added to it without overflow: the sum is no integer, and returned as
		// one it was a TypeError from every reader of a file of 256 bytes or more.
		ImageFile::setMaxParts(PHP_INT_MAX);
		self::assertSame(PHP_INT_MAX, ImageFile::getPartAllowance());
		self::assertSame(PHP_INT_MAX, ImageFile::getPartAllowance(1 << 20));
		self::assertSame(PHP_INT_MAX, ImageFile::getPartAllowance(0, PHP_INT_MAX));
		ImageFile::setMaxParts(PHP_INT_MAX - 2);
		self::assertSame(PHP_INT_MAX - 1, ImageFile::getPartAllowance(ImageFile::BytesPerExtraPart), 'under the largest integer the sum is exact');
		self::assertSame(PHP_INT_MAX, ImageFile::getPartAllowance(2 * ImageFile::BytesPerExtraPart), 'exactly the largest integer');
		self::assertSame(PHP_INT_MAX, ImageFile::getPartAllowance(3 * ImageFile::BytesPerExtraPart), 'and no further');

		ImageFile::setMaxParts(PHP_INT_MAX);
		foreach ($this->filesOfPartsAndPicture() as $what => [$class, , $long, $hasLazy]) {
			self::assertInstanceOf($class, $class::fromString($long), "$what: read whole");
			if ($hasLazy) {
				self::assertInstanceOf($class, $class::fromStreamLazy(TestIOHelper::dataResource($long)), "$what, read lazily");
			}
		}
	}

	public function testANumberNoCeilingCanBeReckonedFromIsTakenAsTheLeastThereIs(): void
	{
		// A length under zero is no length and a ratio under one no ratio.  Taken as they
		// came, the first carried a sum past what an integer holds, a TypeError, and the
		// second was a division by zero.
		ImageFile::setMemoryBudget(1 << 20);
		self::assertSame(ImageFile::getPartAllowance(), ImageFile::getPartAllowance(PHP_INT_MIN));
		self::assertSame(ImageFile::getPartAllowance(), ImageFile::getPartAllowance(-1, PHP_INT_MIN));
		self::assertTrue(ImageFile::allowsPartCount(1, PHP_INT_MIN, PHP_INT_MIN));
		self::assertSame(1 << 20, ImageFile::getBudgetCeiling(0));
		self::assertSame(1 << 20, ImageFile::getBudgetCeiling(PHP_INT_MIN));
		self::assertSame(1 << 19, ImageFile::getBudgetCeiling(2));

		ImageFile::setMemoryBudget(null);
		ImageFile::setMaxParts(100);
		self::assertSame(100, ImageFile::getPartAllowance(PHP_INT_MIN));
		self::assertSame(100, ImageFile::getPartAllowance(0, PHP_INT_MIN));
		self::assertSame(101, ImageFile::getPartAllowance(PHP_INT_MIN, ImageFile::BytesPerExtraPart), 'the length of the source is what counts');
	}

	public function testALazyReadMeasuresASourceThatDoesNotSeekFromItsEnd(): void
	{
		// A window over part of a longer stream seeks from its start and refuses a seek
		// from its end; a lazy reader that measured its source by seeking there refused
		// the stream outright, where the reader of a whole file read it.
		foreach ($this->filesOfPartsAndPicture() as $what => [$class, , $long, $hasLazy]) {
			if (!$hasLazy) {
				continue;
			}
			$lazy = $class::fromStreamLazy(new TestWindowStream($long));
			self::assertSame($class::fromString($long)->toBinary(), $lazy->toBinary(), "$what: written as the reader of the whole file writes it");

			// One that states no size either cannot be measured, and says so itself.
			try {
				$class::fromStreamLazy(new TestWindowStream($long, false));
				self::fail("$what: a source of unknown length was read by offsets");
			} catch (\RuntimeException $e) {
				self::assertStringContainsString('does not seek from its end', $e->getMessage(), $what);
			}
		}

		// The scan of a TIFF's metadata measures its source the same way, for the thumbnail.
		$tiff = $this->filesOfPartsAndPicture()['TIFF'][2];
		self::assertSame(1, EXIF::scanStream(new TestWindowStream($tiff))->getTiff()->getIfd(0)->getTagValue(0x0100));
	}

	public function testALazyReadConfirmsWhereItsSourceEnds(): void
	{
		// Where a source says it ends is not taken on trust.  Laid out by a size that was
		// more than the source held, a file had bytes after its end that a scrub counted
		// as removed and a write failed on; by one that was less, the read stopped short
		// and the write left out the end of the file, with nothing to say so.
		$outer = static fn (string $bytes): TestPsr7Stream => new TestPsr7Stream('before' . $bytes . str_repeat('after', 60));
		$refused = [
			'a size that is 270 bytes over' => static fn (string $bytes) => new TestMisstatedStream($bytes, [270]),
			'a size that is 40 bytes under' => static fn (string $bytes) => new TestMisstatedStream($bytes, [-40]),
			'a position at its end that is 270 bytes over, and no size' => static fn (string $bytes) => new TestMisstatedStream($bytes, [null], 270),
			'a position at its end that is 270 bytes over, and a size 40 under' => static fn (string $bytes) => new TestMisstatedStream($bytes, [-40], 270),
			'a window that states the size of the stream it is part of' => static fn (string $bytes) => new TestInnerWindowStream($outer($bytes), 6, strlen($bytes), true),
		];
		$faults = [];
		$files = $this->filesOfPartsAndPicture(3, 600);
		foreach ($files as $what => [$class, , $long]) {
			foreach ($refused as $how => $source) {
				try {
					$class::fromStreamLazy($source($long));
					$faults[] = "$what was read from a source with $how";
				} catch (\RuntimeException $e) {
					if (!str_contains($e->getMessage(), 'does not end where it says it does')) {
						$faults[] = "$what, $how: " . $e->getMessage();
					}
				}
			}
			// Where one of the two answers holds, that one is the end: a position at the
			// end that is 270 bytes over, beside a true size.
			if ($class::fromStreamLazy(new TestMisstatedStream($long, [0], 270))->toBinary() !== $class::fromString($long)->toBinary()) {
				$faults[] = "$what was not written whole from a source whose size alone holds";
			}
		}
		self::assertSame([], $faults);

		// A window of a longer stream that states its own length is read as the file it holds.
		$png = $files['PNG'][2];
		self::assertSame(PNGImage::fromString($png)->toBinary(), PNGImage::fromStreamLazy(new TestInnerWindowStream($outer($png), 6, strlen($png)))->toBinary());

		// The scan of a TIFF's metadata measures its source twice, the second time for the
		// thumbnail: a size that holds once and not again is refused the second time.
		$thumbnail = "\xFF\xD8\xFF\xD9";
		$tiff = "II*\0" . pack('V', 8) . pack('v', 0) . pack('V', 14)
			. pack('v', 2) . pack('vvVV', 0x0201, 4, 1, 44) . pack('vvVV', 0x0202, 4, 1, 4) . pack('V', 0) . $thumbnail;
		self::assertSame($thumbnail, EXIF::scanStream(new TestMisstatedStream($tiff))->getThumbnail());
		try {
			EXIF::scanStream(new TestMisstatedStream($tiff, [0, -2]));
			self::fail('a size that changed was taken for where the source ends');
		} catch (\RuntimeException $e) {
			self::assertStringContainsString('does not end where it says it does (at 46)', $e->getMessage());
		}
	}

	public function testALazyFileIsNotWrittenOverTheSourceItIsStillReadFrom(): void
	{
		// What a lazy read left in its source is copied from there as the file is
		// written: written over that source, it copied bytes it had already overwritten,
		// and reported a success over a file that was neither the old one nor the new.
		$faults = [];
		foreach ($this->filesOfPartsAndPicture(3, 600) as $what => [$class, , $long]) {
			$source = new TestPsr7Stream($long);
			$lazy = $class::fromStreamLazy($source);
			try {
				$lazy->streamTo($source);
				$faults[] = "$what was written over its source";
			} catch (\InvalidArgumentException $e) {
				if (!str_contains($e->getMessage(), 'is the source the file was read from lazily')) {
					$faults[] = "$what: " . $e->getMessage();
				}
			}
			$source->rewind();
			if ($source->getContents() !== $long) {
				$faults[] = "$what: the source was changed by the refusal";
			}
			// Another stream is written to as before.
			$other = new TestPsr7Stream();
			$lazy->streamTo($other);
			if ((string) $other !== $class::fromString($long)->toBinary()) {
				$faults[] = "$what was not written whole to another stream";
			}
		}
		self::assertSame([], $faults);
	}

	public function testASourceIsMeasuredByTwoReadsOfAByte(): void
	{
		// The last byte before the end must be there and none at it: two reads, whatever
		// the length, and the source is left at its end.
		$source = new TestMisstatedStream('abcdef');
		self::assertSame(6, ImageFile::sourceEnd(new BinaryReader($source)));
		self::assertSame([2, 6], [$source->reads, $source->tell()]);
		$resource = TestIOHelper::dataResource('abcdef');
		self::assertSame(6, ImageFile::sourceEnd(new BinaryReader($resource)));
		self::assertSame(6, ftell($resource));
		// A source of no bytes ends at zero, however it is asked.
		self::assertSame(0, ImageFile::sourceEnd(new BinaryReader(new TestMisstatedStream(''))));
		self::assertSame(0, ImageFile::sourceEnd(new BinaryReader(TestIOHelper::dataResource(''))));
		// The size is the answer where the position at the end is not, at four reads.
		$source = new TestMisstatedStream('abcdef', [0], 3);
		self::assertSame(6, ImageFile::sourceEnd(new BinaryReader($source)));
		self::assertSame(3, $source->reads);

		// What is refused says where the source said it ended: each place once.
		$bounded = new class ('abcdef', [3]) extends TestMisstatedStream {
			public function seek(int $offset, int $whence = SEEK_SET): void
			{
				if ($offset > strlen($this->_data)) {
					throw new \RuntimeException('This stream does not seek past its end');
				}
				parent::seek($offset, $whence);
			}
		};
		$said = [];
		$why = [];
		foreach ([
			'a size under zero' => new TestMisstatedStream('abcdef', [-7]),
			'a size of zero for a source that holds bytes' => new TestMisstatedStream('abcdef', [-6]),
			'a size for a source that holds none' => new TestMisstatedStream('', [1]),
			'a size it does not seek to' => $bounded,
			'the same place twice' => new TestMisstatedStream('abcdef', [3], 3),
			'two places' => new TestMisstatedStream('abcdef', [-2], 3),
			'a position alone' => new TestMisstatedStream('abcdef', [null], 3),
		] as $what => $source) {
			try {
				$said[$what] = ImageFile::sourceEnd(new BinaryReader($source));
			} catch (\RuntimeException $e) {
				$said[$what] = preg_replace('/^.*\\((.*)\\).*$/', '$1', $e->getMessage());
				$why[$what] = $e->getPrevious()?->getMessage();
			}
		}
		// What the source itself refused with is kept, the last of it.
		self::assertSame('This stream does not seek past its end', $why['a size it does not seek to']);
		self::assertSame('This stream does not seek from its end', $why['a size under zero']);
		self::assertNull($why['two places']);
		self::assertSame([
			'a size under zero' => 'at -1',
			'a size of zero for a source that holds bytes' => 'at 0',
			'a size for a source that holds none' => 'at 1',
			'a size it does not seek to' => 'at 9',
			'the same place twice' => 'at 9',
			'two places' => 'at 9, and at 4',
			'a position alone' => 'at 9',
		], $said);
	}

	public function testAFileIsScrubbedAndWrittenAsItIsFromASourceThatMisstatesItsEnd(): void
	{
		// A scrub counts what it removed and a write is the file: the same from a source
		// whose position at its end is wrong and whose size holds as from one that says
		// truly where it ends.
		$differs = [];
		foreach ($this->filesOfPartsAndPicture(3, 600) as $what => [$class, , $long]) {
			$found = [];
			foreach ([new TestPsr7Stream($long), new TestMisstatedStream($long, [0], 270)] as $source) {
				$lazy = $class::fromStreamLazy($source);
				$unread = $lazy->getUnreadData();
				$removed = $lazy->clearPrivateData();
				$target = TestIOHelper::memoryResource();
				$written = $lazy->streamTo($target);
				$found[] = [array_keys($unread), $removed, $written, md5(TestIOHelper::contents($target))];
			}
			if ($found[0] !== $found[1]) {
				$differs[] = $what;
			}
		}
		self::assertSame([], $differs);
	}

	public function testUnderABudgetALongFileHasFewerPartsThanAShortOne(): void
	{
		// A megabyte pays for 512 parts or for 262,144 bytes held, and not for both.  The
		// 150 parts open alone; beside 200,000 bytes read whole there is room for 121.
		ImageFile::setMemoryBudget(1 << 20);
		foreach ($this->filesOfPartsAndPicture() as $what => [$class, $short, $long, $hasLazy]) {
			self::assertInstanceOf($class, $class::fromString($short), "$what: the parts alone");
			self::assertLessThan(ImageFile::getMaxFileSize(), strlen($long), "$what: under the file ceiling");
			$this->assertRefused(fn () => $class::fromString($long), "$what: the same parts beside 200,000 bytes held");
			if ($hasLazy) {
				// The picture stays in its source, and what is not held is not paid for.
				self::assertInstanceOf($class, $class::fromStreamLazy(TestIOHelper::dataResource($long)), "$what, read lazily");
			}
		}
		// The same files under the budget of a larger limit open whole.
		ImageFile::setMemoryBudget(2 << 20);
		foreach ($this->filesOfPartsAndPicture() as $what => [$class, , $long]) {
			self::assertInstanceOf($class, $class::fromString($long), "$what: under twice the budget");
		}
	}

	public function testALazyReadPaysForItsPartsBesideWhatItHolds(): void
	{
		ImageFile::setMemoryBudget(1 << 20);
		$source = static fn (string $bytes) => TestIOHelper::dataResource($bytes);
		$text = str_repeat('t', 200000);
		$picture = str_repeat("\0", 300000);
		$blocks = str_repeat("\xFF" . str_repeat('c', 255), 782) . "\x00";
		$junk = str_repeat($this->chunk('JUNK'), 150);
		$segments = str_repeat("\xFF\xE5\xFD\xE8" . str_repeat('s', 64998), 3) . str_repeat("\xFF\xE5\x00\x02", 150);
		$fields = pack('vvVV', 0x9000, 7, 200000, 8 + 2 + 151 * 12 + 4) . str_repeat(pack('vvVV', 0x0100, 4, 1, 1), 150);
		$lazy = [
			// What is read whole comes first, then the small parts: refused as they are counted.
			'a PNG text chunk, then the chunks' => fn () => PNGImage::fromStreamLazy($source($this->png($this->pngChunk('tEXt', $text) . str_repeat($this->pngChunk('tEXt'), 150) . $this->pngChunk('IDAT', $picture)))),
			// And last: refused as it is about to be read.
			'the PNG chunks, then a text chunk' => fn () => PNGImage::fromStreamLazy($source($this->png(str_repeat($this->pngChunk('tEXt'), 150) . $this->pngChunk('IDAT', $picture) . $this->pngChunk('tEXt', $text)))),
			'a WebP chunk, then the chunks' => fn () => WebPImage::fromStreamLazy($source($this->riff('WEBP', $this->chunk('VNDR', $text) . $junk . $this->chunk('VP8 ', $picture)))),
			'the WebP chunks, then a chunk' => fn () => WebPImage::fromStreamLazy($source($this->riff('WEBP', $junk . $this->chunk('VP8 ', $picture) . $this->chunk('VNDR', $text)))),
			'the AVI chunks, then a chunk' => fn () => AVIImage::fromStreamLazy($source($this->riff('AVI ', $junk . $this->chunk('LIST', 'movi' . $picture) . $this->chunk('VNDR', $text)))),
			'a GIF comment, then the blocks' => fn () => GIFImage::fromStreamLazy($source($this->gif("\x21\xFE" . $blocks . str_repeat("\x21\xFE\x00", 150)))),
			'the GIF blocks, then what follows the trailer' => fn () => GIFImage::fromStreamLazy($source($this->gif(str_repeat("\x21\xFE\x00", 150)) . $text)),
			'JPEG segments' => fn () => JPEGImage::fromStreamLazy($source("\xFF\xD8" . $segments . "\xFF\xDA\x00\x02" . $picture . "\xFF\xD9")),
			'the fields of a TIFF, then a value' => fn () => TIFFDocument::scanStream($source("II*\0" . pack('V', 8) . pack('v', 151) . $fields . pack('V', 0) . $text . $picture)),
		];
		foreach ($lazy as $what => $open) {
			$this->assertRefused($open, $what);
		}
		// Each opens where the budget pays for both.
		ImageFile::setMemoryBudget(2 << 20);
		foreach ($lazy as $what => $open) {
			self::assertIsObject($open(), $what);
		}
	}

	public function testDataSubBlocksOfAGifAreCountedSixteenToAPart(): void
	{
		ImageFile::setMaxParts(8);
		// One comment of a hundred one-byte sub-blocks is seven parts: the block and six more.
		$gif = $this->gif("\x21\xFE" . str_repeat("\x01x", 100) . "\x00");
		self::assertSame([str_repeat('x', 100)], GIFImage::fromString($gif)->getComments());
		self::assertSame([str_repeat('x', 100)], GIFImage::fromStreamLazy(TestIOHelper::dataResource($gif))->getComments());
		// Sixteen times as many are not.
		$gif = $this->gif("\x21\xFE" . str_repeat("\x01x", 1600) . "\x00");
		$this->assertRefused(fn () => GIFImage::fromString($gif), 'a comment of 1600 sub-blocks');
		$this->assertRefused(fn () => GIFImage::fromStreamLazy(TestIOHelper::dataResource($gif)), 'a comment of 1600 sub-blocks, read lazily');
	}

	public function testTheStripsOfATiffAreCountedSixToAPartHeldAndTwoLeftInTheSource(): void
	{
		self::assertSame([6, 2], [TIFFDocument::BlocksPerPart, TIFFDocument::DeferredBlocksPerPart]);
		ImageFile::setMaxParts(8);
		$tiff = static function (int $strips): string {
			$at = 8 + 2 + 12 * 2 + 4;
			return "II*\0" . pack('V', 8) . pack('v', 2)
				. pack('vvVV', 273, 4, $strips, $at) . pack('vvVV', 279, 4, $strips, $at + 4 * $strips) . pack('V', 0)
				. str_repeat("\0", 8 * $strips);
		};
		$lazily = static fn (string $bytes): TIFFDocument => TIFFDocument::scanStream(TestIOHelper::dataResource($bytes), null, null, true);
		// Eight strips are one part where they are held and four where they are left in
		// the source, beside the directory and its two fields.
		self::assertCount(8, TIFFDocument::fromString($tiff(8))->getIfd(0)->getTag(273)->getExternalData());
		self::assertCount(8, $lazily($tiff(8))->getIfd(0)->getTag(273)->getExternalData());
		// Sixteen are two parts held, and eight left in the source, which is over.
		self::assertCount(16, TIFFDocument::fromString($tiff(16))->getIfd(0)->getTag(273)->getExternalData());
		$this->assertRefused(fn () => $lazily($tiff(16)), 'sixteen strips, left in the source');
		// Forty-eight are eight parts held.
		$this->assertRefused(fn () => TIFFDocument::fromString($tiff(48)), 'forty-eight strips');
		// A scan of the fields alone makes nothing of a strip, and counts none.
		self::assertNull(TIFFDocument::scanStream(TestIOHelper::dataResource($tiff(48)))->getIfd(0)->getTag(273)->getExternalData());
	}

	public function testPagesThatNameOneStripPayForEachCopyOfIt(): void
	{
		// Every page that names a strip holds a copy of it, and writes it out again.  The
		// copies were paid for as the length of the file, once, and pages naming one
		// strip of the file held and wrote it as many times over: a file within every
		// ceiling ran a process allowed 16 MB out of memory.
		$pages = static function (int $count): string {
			$fields = [256 => 256, 257 => 256, 258 => 8, 259 => 1, 262 => 1, 273 => 0, 277 => 1, 278 => 256, 279 => 65536];
			$size = 2 + 12 * count($fields) + 4;
			$strip = 8 + $count * $size;
			$bytes = "II*\0" . pack('V', 8);
			for ($page = 0; $page < $count; $page++) {
				$bytes .= pack('v', count($fields));
				foreach ($fields as $id => $value) {
					$bytes .= pack('vvVV', $id, 4, 1, $id === 273 ? $strip : $value);
				}
				$bytes .= pack('V', $page + 1 < $count ? 8 + ($page + 1) * $size : 0);
			}
			return $bytes . str_repeat("\x80", 65536);
		};
		// A budget of 384 KB pays for one copy of 64 KB and the parts beside it, and not
		// for two.
		ImageFile::setMemoryBudget(384 << 10);
		self::assertCount(1, TIFFDocument::fromString($pages(1))->getIfds());
		try {
			TIFFDocument::fromString($pages(2));
			self::fail('two pages naming one strip are paid for as one');
		} catch (\UnexpectedValueException $e) {
			self::assertStringContainsString('leaves none of the memory budget for its parts', $e->getMessage());
		}
		// With the bytes answered for by the caller, both pages are read, each with its copy.
		ImageFile::setMaxFileSize(1 << 20);
		$document = TIFFDocument::fromString($pages(2));
		self::assertSame([[str_repeat("\x80", 65536)], [str_repeat("\x80", 65536)]], array_map(static fn ($ifd): ?array => $ifd->getTag(273)->getExternalData(), $document->getIfds()));
	}

	public function testAnOrdinaryTiffIsNotRefusedForItsStripsItsTilesOrItsMakerNote(): void
	{
		// The budget a memory limit of 32 MB gives.  A megabyte of picture in strips of
		// eight rows is 128 blocks and in tiles of 128 pixels 64: twenty-one parts and ten
		// where they are held, sixty-four and thirty-two where they are left in the
		// source, of the four thousand the file leaves room for; and three hundred strips
		// of one row are fifty parts held and a hundred and fifty left in the source.
		ImageFile::setMemoryBudget(12 << 20);
		$long = static fn (int $id, int $value): string => pack('vvVV', $id, 4, 1, $value);
		$picture = static function (array $fields, int $offsetsId, array $blocks) use ($long): string {
			$count = count($blocks);
			$at = 8 + 2 + 12 * (count($fields) + 2) + 4;
			$fields[$offsetsId] = pack('vvVV', $offsetsId, 4, $count, $at);
			$fields[$offsetsId === 273 ? 279 : 325] = pack('vvVV', $offsetsId === 273 ? 279 : 325, 4, $count, $at + 4 * $count);
			ksort($fields);
			$offsets = '';
			$lengths = '';
			$position = $at + 8 * $count;
			foreach ($blocks as $block) {
				$offsets .= pack('V', $position);
				$lengths .= pack('V', strlen($block));
				$position += strlen($block);
			}
			return "II*\0" . pack('V', 8) . pack('v', count($fields)) . implode('', $fields) . pack('V', 0) . $offsets . $lengths . implode('', $blocks);
		};
		$gray = [256 => $long(256, 1024), 257 => $long(257, 1024), 258 => $long(258, 8), 259 => $long(259, 1), 262 => $long(262, 1), 277 => $long(277, 1)];
		$files = [
			'strips' => [273, $picture($gray + [278 => $long(278, 8)], 273, array_map(static fn (int $i): string => str_repeat(chr($i), 8192), range(0, 127)))],
			'tiles' => [324, $picture($gray + [322 => $long(322, 128), 323 => $long(323, 128)], 324, array_map(static fn (int $i): string => str_repeat(chr($i), 16384), range(0, 63)))],
			'rows' => [273, $picture([256 => $long(256, 200), 257 => $long(257, 300), 278 => $long(278, 1)] + $gray, 273, array_fill(0, 300, str_repeat('r', 200)))],
		];
		$written = [];
		foreach ($files as $form => [$id, $bytes]) {
			$whole = TIFFImage::fromString($bytes);
			$written["$form, whole"] = [$whole->toBinary() === $bytes, $whole->getUnreadData()];
			$lazy = TIFFImage::fromStreamLazy(TestIOHelper::dataResource($bytes));
			$target = TestIOHelper::memoryResource();
			$lazy->streamTo($target);
			rewind($target);
			$written["$form, lazily"] = [stream_get_contents($target) === $bytes, $lazy->getUnreadData()];
			fclose($target);
		}
		self::assertSame(array_fill_keys(array_keys($written), [true, []]), $written);

		// A maker note of three hundred fields, forty of them lists of numbers, is counted
		// with the block it lies in and is three hundred parts of six thousand.
		$count = 300;
		$noteAt = 8 + (2 + 12 * 2 + 4) + 6 + (2 + 12 + 4);
		$entries = '';
		$values = '';
		for ($i = 0; $i < $count; $i++) {
			if ($i % 8 === 0 && $i < 320) {
				$entries .= pack('nnNN', 0x100 + $i, 3, 20, $noteAt + 2 + 12 * $count + 4 + strlen($values));
				$values .= pack('n*', ...range($i, $i + 19));
			} else {
				$entries .= pack('nnNn', 0x100 + $i, 3, 1, $i) . "\0\0";
			}
		}
		$note = pack('n', $count) . $entries . pack('N', 0) . $values;
		$tiff = "MM\0*" . pack('N', 8) . pack('n', 2) . pack('nnNN', 271, 2, 6, 8 + 2 + 12 * 2 + 4) . pack('nnNN', 34665, 4, 1, 8 + 2 + 12 * 2 + 4 + 6) . pack('N', 0)
			. "Canon\0" . pack('n', 1) . pack('nnNN', EXIF::MakerNoteTag, 7, strlen($note), $noteAt) . pack('N', 0) . $note;
		$exif = EXIF::fromTiffString($tiff);
		$decoded = $exif->getMakernote();
		self::assertSame([], $decoded->getWarnings());
		self::assertCount($count, $decoded->getValues());
		self::assertSame(range(8, 27), $decoded->getIfd()->getTag(0x108)->getValues());
		// And the block is written back with the note where it lay.
		$again = EXIF::fromTiffString($exif->toBinary());
		self::assertSame($note, $again->getMakernoteData());
		self::assertSame($noteAt, $again->getExifIfd()->getTag(EXIF::MakerNoteTag)->getOffset());
		self::assertCount($count, $again->getMakernote()->getValues());
	}

	public function testTheEntriesOfATiffAndItsUnpackedValuesAreCountedTogether(): void
	{
		// A megabyte pays for 512 parts.  Three hundred fields are 301 of them, and 1,920
		// rationals unpack into the memory of 300 more: either opens, and both do not.
		ImageFile::setMemoryBudget(1 << 20);
		$count = 1920;
		self::assertSame(300, intdiv($count * \Belisoful\Image\TIFF\TIFFDataType::getUnpackedSize(5, $count), ImageFile::BudgetBytesPerPart));
		$tiff = function (int $fields, int $values): string {
			$entries = str_repeat(pack('vvVV', 0x0100, 4, 1, 1), $fields);
			$at = 8 + 2 + 12 * ($fields + 1) + 4;
			$entries .= pack('vvVV', 0x9000, 5, $values, $at);
			return "II*\0" . pack('V', 8) . pack('v', $fields + 1) . $entries . pack('V', 0) . str_repeat(pack('VV', 1, 2), $values);
		};
		self::assertInstanceOf(TIFFDocument::class, TIFFDocument::fromString($tiff(300, 1)));
		self::assertInstanceOf(TIFFDocument::class, TIFFDocument::fromString($tiff(1, $count)));
		$this->assertRefused(fn () => TIFFDocument::fromString($tiff(300, $count)), 'the fields and the values together');
		$this->assertRefused(fn () => TIFFDocument::scanStream(TestIOHelper::dataResource($tiff(300, $count))), 'the same, scanned');
	}

	public function testTheEntriesOfAProfilesTagTableAreCountedAgainstTheBudget(): void
	{
		// A table of 65,535 entries is under a megabyte, and parsed it was forty times
		// that: an uncatchable fatal error under a limit of 32 MiB.  Each entry is counted
		// at what it costs parsed, beside the bytes of the profile, and a profile of more
		// reads as absent, as a JPEG holding it reports.
		ImageFile::setMemoryBudget(1 << 20);
		$profile = static function (int $count): string {
			$table = '';
			for ($i = 0; $i < $count; $i++) {
				$table .= pack('NNN', 0x41000000 + $i, 132 + 12 * $count + $i, 1);
			}
			$body = pack('N', $count) . $table . str_repeat('x', $count);
			$bytes = ICCProfileBuilder::build([]);
			return pack('N', 128 + strlen($body)) . substr($bytes, 4, 124) . $body;
		};
		$allowed = $profile(1000);
		$over = $profile(4000);
		self::assertSame([true, false], [
			intdiv(1000 * ICCProfile::UnpackedEntrySize, ImageFile::BudgetBytesPerPart) <= ImageFile::getPartAllowance(strlen($allowed)),
			intdiv(4000 * ICCProfile::UnpackedEntrySize, ImageFile::BudgetBytesPerPart) <= ImageFile::getPartAllowance(strlen($over)),
		]);
		self::assertSame([1000, null], [count((array) ICCProfile::parse($allowed)?->getTagSignatures()), ICCProfile::parse($over)]);
		$jpeg = "\xFF\xD8";
		foreach (str_split($over, 65519) as $at => $part) {
			$jpeg .= "\xFF\xE2" . pack('n', 2 + 14 + strlen($part)) . "ICC_PROFILE\0" . chr($at + 1) . chr((int) ceil(strlen($over) / 65519)) . $part;
		}
		$jpeg .= "\xFF\xD9";
		self::assertSame(['ICC profile not read'], array_keys(JPEGImage::fromString($jpeg)->getUnreadData()));
	}

	public function testALargeFileOfOrdinaryPartsIsNotRefused(): void
	{
		// Eight chunks under a ceiling of two: allowed, because they span over 1800 bytes.
		ImageFile::setMaxParts(2);
		$bytes = $this->png(str_repeat($this->pngChunk('tEXt', str_repeat('a', 300)), 6));

		self::assertCount(8, PNGImage::fromString($bytes)->getChunks());
		self::assertCount(8, PNGImage::fromStreamLazy(TestIOHelper::dataResource($bytes))->getChunks());
	}

	public function testNestedBoxesCountTowardTheOneCeiling(): void
	{
		// No level holds more than eight boxes, but the file holds thirteen.
		$free = ContainerFixtures::box('free');
		$bytes = ContainerFixtures::box('ftyp', 'isom' . pack('N', 0) . 'isommp41')
			. ContainerFixtures::box('moov', str_repeat($free, 6))
			. str_repeat($free, 5);
		ImageFile::setMaxParts(13);
		self::assertInstanceOf(BMFFFile::class, BMFFFile::fromString($bytes));

		ImageFile::setMaxParts(8);
		$this->assertRefused(fn () => BMFFFile::fromString($bytes), 'thirteen boxes across two levels');

		// A walk started on its own is counted on its own.
		self::assertCount(5, BMFFBox::parseBoxes(str_repeat($free, 5)));
		$this->assertRefused(fn () => BMFFBox::parseBoxes(str_repeat($free, 9)), 'nine boxes');
	}

	public function testTheBoxesOfAJumbfBoxCountTowardTheCeilingOfTheFileItLiesIn(): void
	{
		// A JUMBF box is read out of a part of the file -- the APP11 segments of a JPEG, a
		// `jumb` box of a JPEG XL file -- and each was a walk of its own, counted from
		// nothing against its own bytes.  A file then held as many boxes as it had room for
		// such parts, each under its ceiling: seventy thousand in half a megabyte, which ran
		// a read of the one and a scrub of the other out of memory.  They are parts of the
		// file, and one whose boxes the file has no room left for is not read.
		$box = ContainerFixtures::box('jumb', ContainerFixtures::box('jumd', str_repeat("\x11", 16) . "\0") . str_repeat(ContainerFixtures::box('free'), 30));
		$fragment = static fn (int $instance): string => "\xFF\xEB" . pack('n', 2 + 8 + strlen($box)) . 'JP' . pack('nN', $instance, 1) . $box;
		$frame = "\xFF\xC0\x00\x0B\x08\x00\x10\x00\x18\x01\x01\x11\x00";
		$scan = "\xFF\xDA\x00\x08\x01\x01\x00\x00\x3F\x00" . 'ab';
		$readers = [
			'read whole' => static fn (string $bytes): JPEGImage => JPEGImage::fromString($bytes),
			'read lazily' => static fn (string $bytes): JPEGImage => JPEGImage::fromStreamLazy(TestIOHelper::dataResource($bytes)),
		];

		// Four segments before the scan and thirty-two boxes to a JUMBF box: room for one.
		$file = "\xFF\xD8" . $fragment(1) . $fragment(2) . $fragment(3) . $frame . $scan . "\xFF\xD9";
		foreach ($readers as $how => $read) {
			ImageFile::setMaxParts(4 + 32 + 10 - intdiv(strlen($file), ImageFile::BytesPerExtraPart));
			$jpeg = $read($file);
			self::assertCount(1, $jpeg->getJumbfBoxes(), $how);
			self::assertSame(['JUMBF segments not read', 'JUMBF boxes'], array_keys($jpeg->getUnreadData()), $how);
			self::assertStringStartsWith('2 segments, ', $jpeg->getUnreadData()['JUMBF segments not read'], $how);
			self::assertSame(bin2hex($file), bin2hex($jpeg->toBinary()), "$how: what is not read is written as it was");
			self::assertSame(2, $jpeg->clearPrivateData(), $how);
			self::assertSame(bin2hex("\xFF\xD8" . $frame . $scan . "\xFF\xD9"), bin2hex($jpeg->toBinary()), $how);
			ImageFile::setMaxParts(null);
			self::assertCount(3, $read($file)->getJumbfBoxes(), "$how: with room for all of them");
		}

		// The segments between the scans are counted with the boxes that were read, and
		// without them once the boxes are the caller's.
		$between = "\xFF\xD8" . $fragment(1) . $frame . $scan . str_repeat("\xFF\xDC\x00\x04\x00\x10", 12) . $scan . "\xFF\xD9";
		foreach ($readers as $how => $read) {
			ImageFile::setMaxParts(2 + 32 + 10 - intdiv(strlen($between), ImageFile::BytesPerExtraPart));
			$jpeg = $read($between);
			self::assertCount(1, $jpeg->getJumbfBoxes(), $how);
			$this->assertRefused(fn () => $jpeg->getUnreadData(), "$how: two segments, thirty-two boxes and fourteen segments of the scan");
			$jpeg->setJumbfBoxes([]);
			self::assertSame([], $jpeg->getUnreadData(), $how);
		}

		// Five boxes of the file's own, and thirty-two more to each of its `jumb` boxes.
		$bytes = ContainerFixtures::jxl($box, $box);
		$opened = [
			'read whole' => static fn (): JXLImage => JXLImage::fromString($bytes),
			'read lazily' => static fn (): JXLImage => JXLImage::fromStreamLazy(TestIOHelper::dataResource($bytes)),
		];
		foreach ($opened as $how => $open) {
			ImageFile::setMaxParts(5 + 32 + 10 - intdiv(strlen($bytes), ImageFile::BytesPerExtraPart));
			$jxl = $open();
			self::assertCount(1, $jxl->getJumbfBoxes(), $how);
			self::assertSame(['metadata boxes not read' => sprintf('1 box, %d bytes: a JUMBF box of more boxes than the part ceiling leaves the file room for', strlen($box) - 8)], $jxl->getUnreadData(), $how);
			self::assertSame(0, $jxl->clearPrivateData(PrivacyCategory::Location), $how);
			self::assertSame(2, $jxl->clearPrivateData(), $how);
			self::assertSame([], $jxl->getJumbfBoxes(), $how);
			self::assertNull($jxl->getBox(JXLImage::JumbfBox), $how);
			ImageFile::setMaxParts(null);
			self::assertCount(2, $open()->getJumbfBoxes(), "$how: with room for both");
		}
	}

	public function testAListsChunksCountTowardItsContainersCeiling(): void
	{
		// A list is walked only when it is asked for its children, so each list of a file
		// would otherwise start counting again from nothing.
		$list = fn (string $type, int $children) => $this->chunk('LIST', $type . str_repeat($this->chunk('JUNK'), $children));
		$bytes = $this->riff('AVI ', $list('hdrl', 6) . str_repeat($this->chunk('JUNK'), 4));
		ImageFile::setMaxParts(8);

		$riff = RIFFContainer::fromString($bytes);
		self::assertCount(5, $riff->getChunks(), 'the five top-level chunks are under the ceiling');
		$this->assertRefused(fn () => $riff->getList('hdrl')->getChunks(), 'six more chunks in a list of that container');

		$lazy = RIFFContainer::fromStreamLazy(TestIOHelper::dataResource($bytes), [RIFFChunkType::RiffList . ':movi']);
		$this->assertRefused(fn () => $lazy->getList('hdrl')->getChunks(), 'the same list of a lazily read container');

		// A lazily read container counts a list's chunks by the length of its source, as it
		// counts its own: the picture left there earns them, as it does for a file read whole.
		ImageFile::setMaxParts(2);
		$bytes = $this->riff('AVI ', $list('hdrl', 6) . $this->chunk('LIST', 'movi' . str_repeat("\0", 2000)));
		self::assertCount(6, RIFFContainer::fromString($bytes)->getList('hdrl')->getChunks());
		$lazy = RIFFContainer::fromStreamLazy(TestIOHelper::dataResource($bytes), [RIFFChunkType::RiffList . ':movi']);
		self::assertCount(6, $lazy->getList('hdrl')->getChunks());
		ImageFile::setMaxParts(8);

		// A list built on its own is a walk of its own.
		$payload = fn (int $children) => 'INFO' . str_repeat($this->chunk('JUNK'), $children);
		self::assertCount(6, (new RIFFList('LIST', strlen($payload(6)), 0, $payload(6)))->getChunks());
		$this->assertRefused(fn () => (new RIFFList('LIST', strlen($payload(9)), 0, $payload(9)))->getChunks(), 'nine chunks in a list on its own');
	}
}

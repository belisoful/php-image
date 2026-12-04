<?php

use Belisoful\Image\BMFF\BMFFBox;
use Belisoful\Image\ImageFile;
use Belisoful\Image\JXLImage;
use Belisoful\Image\Meta\EXIF;
use Belisoful\Image\Meta\XMP;
use Belisoful\Image\PrivacyCategory;

/**
 * Unit tests for the lazy reader of JPEG XL files: {@see JXLImage::fromStreamLazy()} reads
 * every box but the codestream, which stays in the source -- the `jxlc` box, each `jxlp`
 * part, a bare codestream whole -- and the file then reads, is edited, is scrubbed and is
 * written as one that was read whole.  Each test holds the lazy reader to what the reader
 * of the whole file does with the same bytes.
 */
class JXLStreamingTest extends PHPUnit\Framework\TestCase
{
	/** A `cjxl` codestream whose size header states 64x48. */
	private const Codestream = "\xff\x0a\xcb\x06\x00\x13\x88\x02\x00\xf0\x00\xb5";

	protected function tearDown(): void
	{
		ImageFile::setMaxFileSize(null);
	}

	private function box(string $type, string $payload = ''): string
	{
		return pack('N', 8 + strlen($payload)) . $type . $payload;
	}

	private function exif(): string
	{
		$exif = new EXIF();
		$exif->setSignature('');
		$exif->setValueByName('Artist', 'SECRET-artist');
		return pack('N', 0) . $exif->toBinary();
	}

	private function packet(string $creator = 'SECRET-creator'): string
	{
		$xmp = new XMP();
		$xmp->setProperty(XMP::NS_DC, 'creator', $creator);
		return $xmp->toPacketText();
	}

	/**
	 * A container: the signature and file-type boxes, an Exif block, a packet and a second
	 * one, a box of no known type, and the codestream in the form given.
	 * @param ?string $codestream The codestream boxes; one `jxlc` box when null.
	 * @param string $picture What the codestream holds after its header.
	 */
	private function container(?string $codestream = null, string $picture = ''): string
	{
		return "\x00\x00\x00\x0CJXL \x0D\x0A\x87\x0A"
			. $this->box('ftyp', 'jxl ' . pack('N', 0) . 'jxl ')
			. $this->box('Exif', $this->exif())
			. $this->box('xml ', $this->packet())
			. $this->box('xml ', $this->packet('SECRET-second'))
			. $this->box('SECx', 'SECRET-unknown')
			. ($codestream ?? $this->box('jxlc', self::Codestream . $picture));
	}

	/** The codestream as three parts, stored out of their order with a box between them. */
	private function parts(string $picture = 'picture'): string
	{
		$whole = self::Codestream . $picture;
		return $this->box('jxlp', pack('N', 1) . substr($whole, 4, 6))
			. $this->box('jxlp', pack('N', 0) . substr($whole, 0, 4))
			. $this->box('free', "\0\0")
			. $this->box('jxlp', pack('N', 0x80000002) . substr($whole, 10))
			. $this->box('jxlp', "\0\0");
	}

	private function streamed(JXLImage $file): string
	{
		$target = TestIOHelper::memoryResource();
		$written = $file->streamTo($target);
		$bytes = TestIOHelper::contents($target);
		self::assertSame(strlen($bytes), $written, 'streamTo() says how much it wrote');
		return $bytes;
	}

	/**
	 * Runs one thing on a file read whole and on the same file read lazily, and gives what
	 * each came to: the exception, or the result with the file as it is then written.
	 * @param string $bytes
	 * @param callable $do
	 * @return array{0: string, 1: string}
	 */
	private function both(string $bytes, callable $do): array
	{
		$results = [];
		foreach ([false, true] as $lazy) {
			try {
				$file = $lazy ? JXLImage::fromStreamLazy(TestIOHelper::dataResource($bytes)) : JXLImage::fromString($bytes);
				$result = $do($file);
				$results[] = json_encode($result) . ' ' . bin2hex($lazy ? $this->streamed($file) : $file->toBinary());
			} catch (\Exception $e) {
				$results[] = get_class($e) . ': ' . $e->getMessage();
			}
		}
		return $results;
	}

	public function testAFileOpenedLazilyLeavesItsCodestreamInTheSourceAndIsWrittenAsItWas(): void
	{
		$files = [
			'a container' => $this->container(),
			'a codestream in parts' => $this->container($this->parts()),
			'a bare codestream' => self::Codestream . 'picture',
			'a codestream box that runs to the end' => $this->container(pack('N', 0) . 'jxlc' . self::Codestream),
			'a codestream box cut short' => $this->container(pack('N', 4096) . 'jxlc' . self::Codestream),
			'a container that ends in bytes that are no box' => $this->container() . 'SECRET-after',
			'a container with no codestream' => $this->container(''),
		];
		$read = static fn (JXLImage $file): array => [
			$file->getWidth(), $file->getHeight(), $file->getIsBareCodestream(), bin2hex((string) $file->getCodestream()),
			bin2hex((string) $file->getEXIF()?->toBinary()), $file->getXmpText(), $file->getUnreadData(), $file->getTrailingLength(),
			array_map(static fn (BMFFBox $box): array => [$box->getType(), $box->getLength(), $box->getIsCutShort(), $box->getIsSizeToEnd()], $file->getBoxes()),
		];
		$faults = [];
		foreach ($files as $what => $bytes) {
			$lazy = JXLImage::fromStreamLazy(TestIOHelper::dataResource($bytes));
			$stream = array_filter($lazy->getBoxes(), static fn (BMFFBox $box): bool => in_array($box->getType(), JXLImage::CodestreamBoxes, true));
			$isLeft = !in_array(false, array_map(static fn (BMFFBox $box): bool => $box->getIsDeferred(), $stream), true);
			[$eager, $said] = $this->both($bytes, $read);
			if (!$isLeft || $eager !== $said || str_contains($eager, 'Exception') || $this->streamed($lazy) !== $bytes || $lazy->toBinary() !== $bytes) {
				$faults[] = $what;
			}
		}
		self::assertSame([], $faults);
		self::assertSame(64, JXLImage::fromStreamLazy(TestIOHelper::dataResource($files['a codestream in parts']))->getWidth());
		self::assertSame(48, JXLImage::fromStreamLazy(new TestPsr7Stream($files['a bare codestream']))->getHeight());
	}

	public function testEachScrubLeavesTheFileTheReaderOfTheWholeFileLeaves(): void
	{
		// With a file ceiling the codestream is longer than: a scrub that read it would be refused.
		$picture = str_repeat("\x33", 30000);
		$files = ['a container' => $this->container(null, $picture), 'a codestream in parts' => $this->container($this->parts($picture)) . 'SECRET-after'];
		$faults = [];
		foreach ($files as $what => $bytes) {
			foreach ((new \ReflectionClass(PrivacyCategory::class))->getConstants() as $name => $flag) {
				if ($what !== 'a container' && !in_array($name, ['All', 'Author', 'TrailingData'], true)) {
					continue;   // every category on one file, and a few on the other
				}
				ImageFile::setMaxFileSize(null);
				$eager = JXLImage::fromString($bytes);
				$count = $eager->clearPrivateData($flag);
				ImageFile::setMaxFileSize(20000);
				$lazy = JXLImage::fromStreamLazy(TestIOHelper::dataResource($bytes));
				if ($lazy->clearPrivateData($flag) !== $count || $this->streamed($lazy) !== $eager->toBinary() || $lazy->getUnreadData() !== $eager->getUnreadData()) {
					$faults[] = "$what, $name";
				}
			}
		}
		self::assertSame([], $faults);

		ImageFile::setMaxFileSize(20000);
		$lazy = JXLImage::fromStreamLazy(TestIOHelper::dataResource($files['a container']));
		self::assertGreaterThan(0, $lazy->clearPrivateData());
		$out = $this->streamed($lazy);
		self::assertStringNotContainsString('SECRET', $out);
		self::assertStringEndsWith($this->box('jxlc', self::Codestream . $picture), $out);
	}

	public function testEachEditOfAFileOpenedLazilyWritesWhatTheReaderOfTheWholeFileWrites(): void
	{
		$exif = new EXIF();
		$exif->setSignature('');
		$exif->setValueByName('Artist', 'Another');
		$edits = [
			'a packet' => fn (JXLImage $file) => $file->setXmpText($this->packet('other')),
			'no packet' => static fn (JXLImage $file) => $file->setXmpText(null),
			'an Exif block' => static fn (JXLImage $file) => $file->setEXIF($exif),
			'no Exif block' => static fn (JXLImage $file) => $file->setEXIF(null),
			'no content credentials' => static fn (JXLImage $file) => $file->setJumbfBoxes([]),
			'the bytes after the last box removed' => static fn (JXLImage $file) => $file->removeTrailingData(),
		];
		$faults = [];
		foreach ([$this->container(), $this->container($this->parts()) . 'after', self::Codestream . 'picture'] as $index => $bytes) {
			foreach ($edits as $what => $edit) {
				[$eager, $lazy] = $this->both($bytes, $edit);
				if ($eager !== $lazy || str_contains($eager, 'Exception')) {
					$faults[] = "$index: $what";
				}
			}
		}
		self::assertSame([], $faults);

		// Metadata set on a bare codestream makes a container of it, with the codestream
		// still in its source as the payload of its box.
		$bare = self::Codestream . str_repeat("\x33", 30000);
		ImageFile::setMaxFileSize(20000);
		$lazy = JXLImage::fromStreamLazy(TestIOHelper::dataResource($bare));
		self::assertTrue($lazy->getIsBareCodestream());
		$lazy->setXmpText($this->packet());
		self::assertFalse($lazy->getIsBareCodestream());
		self::assertTrue($lazy->getBox(JXLImage::CodestreamBox)->getIsDeferred());
		$out = $this->streamed($lazy);
		self::assertStringEndsWith($this->box('jxlc', $bare), $out);
		ImageFile::setMaxFileSize(null);
		self::assertStringContainsString('SECRET-creator', (string) JXLImage::fromString($out)->getXmpText());
		self::assertSame(64, JXLImage::fromString($out)->getWidth());
	}

	public function testTheTwoReadersAgreeOnAFileCutAnywhere(): void
	{
		$faults = [];
		foreach ([$this->container(), $this->container($this->parts()), self::Codestream . 'picture'] as $index => $bytes) {
			$cuts = [0, 1, 2, 5, 11, 12, 13, strlen($bytes) - 3];
			foreach (BMFFBox::scan($bytes) as [, $at, $payloadAt]) {
				array_push($cuts, $at - 1, $at + 1, $at + 7, $payloadAt + 2);
			}
			foreach (array_unique($cuts) as $cut) {
				$read = static fn (JXLImage $file): array => [$file->getUnreadData(), $file->getWidth(), bin2hex((string) $file->getCodestream())];
				[$eager, $lazy] = $this->both(substr($bytes, 0, max(0, $cut)), $read);
				if ($eager !== $lazy) {
					$faults[] = "$index: cut at $cut";
				}
			}
		}
		self::assertSame([], $faults);
	}

	public function testWhatALazyReadHoldsIsHeldToTheCeilings(): void
	{
		$picture = str_repeat("\x33", 30000);
		ImageFile::setMaxFileSize(20000);
		$refused = [
			'a file composed whole' => [$this->container(null, $picture), static fn (JXLImage $file) => $file->toBinary(), 'opened lazily and left 3'],
			'a codestream read whole' => [$this->container(null, $picture), static fn (JXLImage $file) => $file->getCodestream(), 'may be read whole'],
			'a bare file composed whole' => [self::Codestream . $picture, static fn (JXLImage $file) => $file->toBinary(), 'opened lazily and left 3'],
			'a bare codestream read whole' => [self::Codestream . $picture, static fn (JXLImage $file) => $file->getCodestream(), 'may be read whole'],
			// Each part may be read where the parts together may not.
			'a codestream in parts read whole' => [$this->container($this->box('jxlp', pack('N', 0) . self::Codestream . substr($picture, 0, 15000)) . $this->box('jxlp', pack('N', 0x80000001) . substr($picture, 15000))), static fn (JXLImage $file) => $file->getCodestream(), 'may be read whole'],
		];
		foreach ($refused as $what => [$bytes, $ask, $message]) {
			$lazy = JXLImage::fromStreamLazy(TestIOHelper::dataResource($bytes));
			self::assertSame(64, $lazy->getWidth(), "$what: the dimensions are read from the head of the codestream");
			try {
				$ask($lazy);
				self::fail("$what: more than may be read whole was read");
			} catch (\UnexpectedValueException $e) {
				self::assertStringContainsString($message, $e->getMessage(), $what);
			}
			self::assertSame($bytes, $this->streamed($lazy), "$what: and the file is written from its source");
		}

		// A box that is held and is longer than may be held refuses the file.
		try {
			JXLImage::fromStreamLazy(TestIOHelper::dataResource($this->container($this->box('xml ', $picture) . $this->box('jxlc', self::Codestream))));
			self::fail('more was held than the file ceiling allows');
		} catch (\UnexpectedValueException $e) {
			self::assertStringContainsString('may be read whole beside its picture data', $e->getMessage());
		}
	}

	public function testASourceThatFailsIsRefusedWithTheDocumentedExceptions(): void
	{
		try {
			JXLImage::fromStreamLazy(new TestNonSeekableStream($this->container()));
			self::fail('a source that does not seek was read lazily');
		} catch (\RuntimeException $e) {
			self::assertSame('Lazily reading a JPEG XL file requires a seekable stream.', $e->getMessage());
		}
		foreach (['', 'x', str_repeat('x', 40), substr($this->container(), 0, 11)] as $not) {
			try {
				JXLImage::fromStreamLazy(TestIOHelper::dataResource($not));
				self::fail('bytes that are no JPEG XL file were read lazily');
			} catch (\UnexpectedValueException $e) {
				self::assertSame('JPEG XL data is invalid: missing the codestream or container signature.', $e->getMessage());
			}
		}
		foreach ([$this->container(), self::Codestream . 'picture'] as $bytes) {
			$source = TestIOHelper::dataResource($bytes);
			$lazy = JXLImage::fromStreamLazy($source);
			fclose($source);
			foreach ([fn () => $this->streamed($lazy), fn () => $lazy->toBinary(), fn () => $lazy->getCodestream()] as $use) {
				try {
					$use();
					self::fail('a closed source was read');
				} catch (\RuntimeException $e) {
					self::assertStringContainsString('was closed, or no longer seeks', $e->getMessage());
				}
			}
		}
	}
}

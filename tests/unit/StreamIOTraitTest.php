<?php

use Belisoful\Image\Meta\EXIF;
use Belisoful\Image\Meta\EXIFAudio;
use Belisoful\Image\Meta\IPTC;
use Belisoful\Image\Meta\IPTCTags;
use Belisoful\Image\Meta\PictureInfo;
use Belisoful\Image\Meta\PrintIM;
use Belisoful\Image\Meta\XMP;
use Belisoful\Image\TIFF\TIFFDataType;
use Belisoful\Image\TIFF\TIFFDocument;
use Belisoful\Image\JPEGImage;
use Belisoful\Image\Stream\BinaryReader;
use Belisoful\Image\PhotoshopIRB;
use Belisoful\Image\PhotoshopResource;
use Belisoful\Image\Stream\StreamIO;
use Belisoful\Image\TIFFImage;
use Psr\Http\Message\StreamInterface;

class StreamIOTraitTest extends PHPUnit\Framework\TestCase
{
	private function jpegBytes(): string
	{
		$im = imagecreatetruecolor(12, 9);
		ob_start();
		imagejpeg($im);
		return ob_get_clean();
	}

	private function sampleExif(): EXIF
	{
		$exif = new EXIF();
		$exif->setValueByName('Make', 'PradoCam');
		$exif->getExifIfd(true)->setTagValues(33434, TIFFDataType::URational, [[1, 250]]);
		return $exif;
	}

	public function testJpegFromStreamVariants()
	{
		$bytes = $this->jpegBytes();

		// A foreign PSR-7 stream and a raw PHP resource parse alike.
		$fromTStream = JPEGImage::fromStream(new TestPsr7Stream($bytes));
		$fromBinary = JPEGImage::fromStream(new TestPsr7Stream($bytes));
		$resource = fopen('php://memory', 'w+b');
		fwrite($resource, $bytes);
		$fromResource = JPEGImage::fromStream($resource);
		fclose($resource);

		foreach ([$fromTStream, $fromBinary, $fromResource] as $jpeg) {
			self::assertSame(12, $jpeg->getWidth());
			self::assertSame(9, $jpeg->getHeight());
		}
	}

	public function testAStreamThatHasNothingYetIsNotTakenToHaveEnded()
	{
		// PHP's own whole-stream reads stop at the first read that gives nothing, which a
		// socket or a pipe gives before its next bytes have come: the file was read as its
		// first part, and a part of a file is often a file that reads.
		$bytes = $this->jpegBytes();
		$stalling = new TestScriptedStream(['', substr($bytes, 0, 100), '', substr($bytes, 100)]);
		self::assertSame(bin2hex($bytes), bin2hex(JPEGImage::fromStream($stalling)->toBinary()));

		// One that gives nothing and never says it has ended is refused after a bounded
		// number of tries, and not waited on.
		$endless = new TestScriptedStream([$bytes]);
		$endless->eofWhenDrained = false;
		$sources = ['a stream' => $endless];
		if (defined('STREAM_PF_UNIX')) {
			[$near, $far] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
			fwrite($far, $bytes);
			stream_set_blocking($near, false);
			$sources['a socket whose other end is still open'] = $near;
		}
		foreach ($sources as $what => $source) {
			try {
				JPEGImage::fromStream($source);
				self::fail("$what was read as a whole file");
			} catch (\RuntimeException $e) {
				self::assertStringContainsString('gave nothing ' . StreamIO::MaxEmptyReads . ' times running and does not say it has ended', $e->getMessage(), $what);
			}
		}
		if (isset($far, $near)) {
			fclose($far);
			fclose($near);
		}
	}

	public function testJpegWriteToStreamAndResource()
	{
		$jpeg = JPEGImage::fromString($this->jpegBytes());
		$expected = $jpeg->toBinary();

		$stream = new TestPsr7Stream('');
		self::assertSame(strlen($expected), $jpeg->writeTo($stream));
		$stream->rewind();
		self::assertSame(bin2hex($expected), bin2hex($stream->getContents()));

		$resource = fopen('php://memory', 'w+b');
		self::assertSame(strlen($expected), $jpeg->writeTo($resource));
		rewind($resource);
		self::assertSame(bin2hex($expected), bin2hex(stream_get_contents($resource)));
		fclose($resource);
	}

	public function testTiffRoundTripThroughStreams()
	{
		$exif = $this->sampleExif();
		$tiff = TIFFImage::fromString($exif->getTiff()->toBinary());

		$stream = new TestPsr7Stream();
		$tiff->writeTo($stream);
		$stream->rewind();
		$reparsed = TIFFImage::fromStream($stream);
		self::assertSame('PradoCam', $reparsed->getEXIF()->getMake());
	}

	public function testTiffDocumentWindowedStream()
	{
		// The document reads from the stream's current position, so positioning it
		// inside a larger buffer scopes the parse.
		$tiffBytes = $this->sampleExif()->getTiff()->toBinary();
		$buffer = 'JUNKPREFIX--' . $tiffBytes . '--TRAILING';
		$window = new TestPsr7Stream($buffer);
		$window->seek(12);

		$document = TIFFDocument::fromStream($window);
		self::assertSame('PradoCam', $document->getIfd(0)->getTagValue(271));
	}

	public function testExifFromStreamAutoDetectsForm()
	{
		$exif = $this->sampleExif();

		$segment = EXIF::fromStream(new TestPsr7Stream($exif->toBinary()));   // Exif signature
		self::assertSame('PradoCam', $segment->getMake());

		$bare = EXIF::fromStream(new TestPsr7Stream($exif->getTiff()->toBinary()));   // bare TIFF
		self::assertSame('PradoCam', $bare->getMake());

		$written = new TestPsr7Stream('');
		$exif->writeTo($written);
		$written->rewind();
		self::assertSame('PradoCam', EXIF::fromStream($written)->getMake());
	}

	public function testMetadataClassesStreamRoundTrips()
	{
		$irb = new PhotoshopIRB();
		$irb->setResource(new PhotoshopResource(PhotoshopResource::Url, 'https://stream.example'));
		$stream = new TestPsr7Stream('');
		$irb->writeTo($stream);
		$stream->rewind();
		$reIrb = PhotoshopIRB::fromStream($stream);
		self::assertSame('https://stream.example', $reIrb->getResource(PhotoshopResource::Url)->decodeText());

		$xmp = XMP::blank();
		$xmp->setTitle('Streamed');
		$stream = new TestPsr7Stream('');
		$xmp->writeTo($stream);
		$stream->rewind();
		self::assertSame('Streamed', XMP::fromStream($stream)->getTitle());

		$pim = new PrintIM();
		$pim->setEntry(0x0009, 7);
		$stream = new TestPsr7Stream('');
		$pim->writeTo($stream);
		$stream->rewind();
		self::assertSame(7, PrintIM::fromStream($stream)->getEntryValue(0x0009));

		$info = new PictureInfo();
		$info->setHeader('[picture info]');
		$info->setText("\r\nMode=Fine\r\n[end]");
		$stream = new TestPsr7Stream('');
		$info->writeTo($stream);
		$stream->rewind();
		self::assertSame(['Mode' => 'Fine'], PictureInfo::fromStream($stream)->getFields());

		$iptc = new IPTC();
		$iptc[IPTCTags::ObjectName] = 'Stream Title';
		$stream = new TestPsr7Stream('');
		$iptc->writeTo($stream);
		$stream->rewind();
		$reIptc = IPTC::parse($stream);
		self::assertSame('Stream Title', $reIptc[IPTCTags::ObjectName]);
	}

	public function testForeignPsr7StreamAsWriteTarget()
	{
		// Any PSR-7 stream serves as a write target.
		$exif = $this->sampleExif();
		$inner = new TestPsr7Stream();
		$binary = $inner;
		$exif->writeTo($binary);
		$inner->rewind();
		self::assertSame('PradoCam', EXIF::fromStream($inner)->getMake());
	}

	public function testWriteToHonorsPartialWritesAndStalls()
	{
		$jpeg = JPEGImage::fromString($this->jpegBytes());
		$expected = $jpeg->toBinary();

		// A stream taking only a few bytes per call is written in as many calls as it
		// takes, and the bytes arrive in order.
		$trickle = new TChunkedWriteStream(5);
		self::assertSame(strlen($expected), $jpeg->writeTo($trickle));
		self::assertSame(bin2hex($expected), bin2hex($trickle->buffer));
		self::assertSame((int) ceil(strlen($expected) / 5), $trickle->writes);

		// A call is handed all there is to write, and once the stream has taken less than
		// it was given, a bounded piece of the rest: handed all of the rest every time,
		// the rest was copied for every call, the square of their count.
		$long = JPEGImage::fromString($this->jpegBytes() . str_repeat('t', 300000));
		$slow = new TChunkedWriteStream(4000);
		self::assertSame(strlen($long->toBinary()), $long->writeTo($slow));
		self::assertSame(bin2hex($long->toBinary()), bin2hex($slow->buffer));
		self::assertSame([strlen($long->toBinary()), StreamIO::WriteSize], [$slow->largest, $slow->largestAfterFirst]);

		// A stream that stops accepting bytes raises rather than looping forever.
		$stalled = new TChunkedWriteStream(0);
		try {
			$jpeg->writeTo($stalled);
			self::fail('writeTo accepted a stream that never wrote');
		} catch (\RuntimeException $e) {
			self::assertInstanceOf(\RuntimeException::class, $e);
		}
	}

	public function testInvalidTargetsAndSources()
	{
		$jpeg = JPEGImage::fromString($this->jpegBytes());
		try {
			$jpeg->writeTo('a plain string is not a write target');
			self::fail('writeTo accepted a string target');
		} catch (\InvalidArgumentException $e) {
			self::assertInstanceOf(\InvalidArgumentException::class, $e);
		}

		self::expectException(\InvalidArgumentException::class);
		TIFFDocument::fromStream(12345);
	}

	// ---- save(): the file is replaced whole or left as it was ----

	/**
	 * Runs a test against a file in a directory of its own, removed afterwards.
	 * @param callable(string, string): void $test Given the file's path and its directory.
	 */
	private function withSavedFile(callable $test): void
	{
		$dir = sys_get_temp_dir() . '/save-' . bin2hex(random_bytes(6));
		mkdir($dir);
		$path = $dir . '/picture.jpg';
		file_put_contents($path, $this->jpegBytes());
		try {
			$test($path, $dir);
		} finally {
			foreach (array_diff((array) scandir($dir), ['.', '..']) as $name) {
				@unlink($dir . '/' . $name);
			}
			@rmdir($dir);
		}
	}

	private function editedJpeg(string $path): JPEGImage
	{
		$jpeg = JPEGImage::fromFile($path);
		$jpeg->setEXIF($this->sampleExif());
		return $jpeg;
	}

	public function testSaveReplacesTheFileAndKeepsItsPermissions()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			chmod($path, 0o600);
			$before = fileinode($path);
			$jpeg = $this->editedJpeg($path);

			self::assertSame(strlen($jpeg->toBinary()), $jpeg->save($path));
			clearstatcache();
			// A new file took the old one's name, with its permissions, and nothing else
			// is left beside it.
			self::assertNotSame($before, fileinode($path));
			self::assertSame(0o600, fileperms($path) & 0o777);
			self::assertSame(bin2hex($jpeg->toBinary()), bin2hex((string) file_get_contents($path)));
			self::assertSame(['picture.jpg'], array_values(array_diff((array) scandir($dir), ['.', '..'])));
		});
	}

	public function testAWriteThatStopsShortLeavesTheOriginalAsItWas()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			$original = (string) file_get_contents($path);
			$jpeg = TFullDiskJpeg::fromString($original);
			$jpeg->setEXIF($this->sampleExif());
			try {
				$jpeg->save($path);
				self::fail('a short write was reported as a save');
			} catch (\RuntimeException $e) {
				self::assertStringContainsString('cannot be written', $e->getMessage());
			}
			self::assertSame(bin2hex($original), bin2hex((string) file_get_contents($path)));
			self::assertSame(['picture.jpg'], array_values(array_diff((array) scandir($dir), ['.', '..'])));
		});
	}

	public function testSaveFollowsALinkToTheFileItNames()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			$link = $dir . '/link.jpg';
			symlink($path, $link);
			$jpeg = $this->editedJpeg($path);
			$jpeg->save($link);
			clearstatcache();
			self::assertTrue(is_link($link));
			self::assertSame(bin2hex($jpeg->toBinary()), bin2hex((string) file_get_contents($path)));
		});
	}

	public function testThePermissionBitsAreSetBeforeTheBytesAreWritten()
	{
		// Made with the process's defaults and corrected after the write, the new content
		// of a private file stood readable to others for as long as the write took.
		$this->withSavedFile(function (string $path, string $dir): void {
			chmod($path, 0o600);
			$jpeg = TModeWatchingJpeg::fromString((string) file_get_contents($path));
			$jpeg->setEXIF($this->sampleExif());
			$jpeg->save($path);
			self::assertSame(0o600, TModeWatchingJpeg::$modeWhileWriting);
			clearstatcache();
			self::assertSame(0o600, fileperms($path) & 0o777);
		});
	}

	public function testTheTemporaryFileIsPrivateFromTheMomentItIsMade()
	{
		// Made by opening a new name, it had what the mask allows -- readable to others --
		// until it was given the target's bits, and a handle opened on it in that time
		// read the new content of a private file.  It is made with the owner's bits alone.
		$this->withSavedFile(function (string $path, string $dir): void {
			chmod($path, 0o644);
			$jpeg = TCreationModeJpeg::fromString((string) file_get_contents($path));
			$jpeg->setEXIF($this->sampleExif());
			$jpeg->save($path);
			self::assertSame(0o600, TCreationModeJpeg::$modeWhenMade);
			clearstatcache();
			self::assertSame(0o644, fileperms($path) & 0o777, "and given the target's bits before the bytes");

			// A new file is given what the process's mask allows, as a file it opened would be.
			$jpeg->save($dir . '/new.jpg');
			self::assertSame(0o666 & ~umask(), fileperms($dir . '/new.jpg') & 0o777);
			self::assertSame(['new.jpg', 'picture.jpg'], array_values(array_diff((array) scandir($dir), ['.', '..'])));
		});
	}

	public function testAWriteThatThrowsLeavesNothingBesideTheFile()
	{
		// An application that turns warnings into exceptions: the write does not return.
		$this->withSavedFile(function (string $path, string $dir): void {
			$original = (string) file_get_contents($path);
			$jpeg = TThrowingWriteJpeg::fromString($original);
			$jpeg->setEXIF($this->sampleExif());
			try {
				$jpeg->save($path);
				self::fail('the write did not throw');
			} catch (\ErrorException $e) {
				self::assertSame('fwrite(): write failed', $e->getMessage());
			}
			self::assertSame(bin2hex($original), bin2hex((string) file_get_contents($path)));
			self::assertSame(['picture.jpg'], array_values(array_diff((array) scandir($dir), ['.', '..'])));
		});
	}

	public function testAFileUrlIsReplacedLikeAnyOtherFile()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			$before = fileinode($path);
			$jpeg = $this->editedJpeg($path);
			$jpeg->save('file://' . $path);
			clearstatcache();
			self::assertNotSame($before, fileinode($path), 'written beside and renamed over, not in place');
			self::assertSame(bin2hex($jpeg->toBinary()), bin2hex((string) file_get_contents($path)));
			// The long name may say which host the file is on, where that is this one.
			$before = fileinode($path);
			$jpeg->save('file://localhost' . $path);
			clearstatcache();
			self::assertNotSame($before, fileinode($path));
			self::assertSame(['picture.jpg'], array_values(array_diff((array) scandir($dir), ['.', '..'])));

			// And a write that fails leaves it whole, as for any other path.
			$original = (string) file_get_contents($path);
			$failing = TFullDiskJpeg::fromString($original);
			$failing->setEXIF($this->sampleExif());
			try {
				$failing->save('FILE://' . $path);
				self::fail('a short write was reported as a save');
			} catch (\RuntimeException $e) {
				self::assertSame(bin2hex($original), bin2hex((string) file_get_contents($path)));
			}
		});
	}

	public function testALinkToNothingIsWrittenThroughWithoutWritingInPlace()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			$jpeg = $this->editedJpeg($path);
			// Two links to a file that is not there yet, the second named in full.
			symlink('second.jpg', $dir . '/first.jpg');
			symlink($dir . '/absent.jpg', $dir . '/second.jpg');
			$jpeg->save($dir . '/first.jpg');
			clearstatcache();
			self::assertTrue(is_link($dir . '/first.jpg') && is_link($dir . '/second.jpg'));
			self::assertSame(bin2hex($jpeg->toBinary()), bin2hex((string) file_get_contents($dir . '/absent.jpg')));

			// A write that fails leaves no half-written file where the links lead.
			unlink($dir . '/absent.jpg');
			$failing = TFullDiskJpeg::fromString((string) file_get_contents($path));
			$failing->setEXIF($this->sampleExif());
			try {
				$failing->save($dir . '/first.jpg');
				self::fail('a short write was reported as a save');
			} catch (\RuntimeException $e) {
				self::assertFileDoesNotExist($dir . '/absent.jpg');
			}

			// Links that lead only to one another name no file at all.
			symlink('loop-b.jpg', $dir . '/loop-a.jpg');
			symlink('loop-a.jpg', $dir . '/loop-b.jpg');
			try {
				$jpeg->save($dir . '/loop-a.jpg');
				self::fail('a loop of links was written');
			} catch (\RuntimeException $e) {
				self::assertStringContainsString('cannot be written', $e->getMessage());
			}
		});
	}

	public function testSaveThroughALinkToNothingWritesTheFileItNames()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			$link = $dir . '/link.jpg';
			symlink($dir . '/absent.jpg', $link);
			$jpeg = $this->editedJpeg($path);
			$jpeg->save($link);
			clearstatcache();
			self::assertTrue(is_link($link));
			self::assertSame(bin2hex($jpeg->toBinary()), bin2hex((string) file_get_contents($dir . '/absent.jpg')));
		});
	}

	/**
	 * Asserts that a save is refused as one that cannot replace the file, and that the
	 * file and its directory are as they were.
	 * @param JPEGImage $jpeg
	 * @param string $path
	 * @param string $dir
	 * @param string $why
	 */
	private function assertNotReplaced(JPEGImage $jpeg, string $path, string $dir, string $why): void
	{
		$original = (string) file_get_contents($path);
		$before = fileinode($path);
		try {
			$jpeg->save($path);
			self::fail('a file that could not be replaced was reported as saved');
		} catch (\RuntimeException $e) {
			self::assertStringContainsString($why, $e->getMessage());
			self::assertStringContainsString('writeTo()', $e->getMessage());
		}
		clearstatcache();
		self::assertSame($before, fileinode($path));   // the same file, never written over in place
		self::assertSame(bin2hex($original), bin2hex((string) file_get_contents($path)));
		self::assertSame(['picture.jpg'], array_values(array_diff((array) scandir($dir), ['.', '..'])));
	}

	public function testSaveThrowsWhenTheRenameIsRefusedAndLeavesTheFileAsItWas()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			$jpeg = TNoRenameJpeg::fromString((string) file_get_contents($path));
			$jpeg->setEXIF($this->sampleExif());
			$this->assertNotReplaced($jpeg, $path, $dir, 'renamed over it');
		});
	}

	public function testSaveThrowsWhenTheDirectoryTakesNoTemporaryFile()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			// The file itself can be written, which is what a write in place would have
			// used; its directory takes no new file, so there is nothing to rename.
			chmod($dir, 0o555);
			try {
				if (@touch($dir . '/probe')) {
					self::markTestSkipped('this user writes to a read-only directory');
				}
				$this->assertNotReplaced($this->editedJpeg($path), $path, $dir, 'temporary file');
			} finally {
				chmod($dir, 0o755);
			}
		});
	}

	public function testAFileThatDoesNotAllowWritingIsNotReplaced()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			// Its directory takes a new file and a rename, which is all replacing it
			// needs: the file's own word that it is not to be written to is asked for.
			chmod($path, 0o444);
			clearstatcache();
			if (is_writable($path)) {
				self::markTestSkipped('this user writes to a read-only file');
			}
			$original = (string) file_get_contents($path);
			$before = fileinode($path);
			try {
				$this->editedJpeg($path)->save($path);
				self::fail('a file that does not allow writing was replaced');
			} catch (\RuntimeException $e) {
				self::assertStringContainsString('does not allow writing', $e->getMessage());
			}
			clearstatcache();
			self::assertSame($before, fileinode($path));
			self::assertSame(bin2hex($original), bin2hex((string) file_get_contents($path)));
			self::assertSame(['picture.jpg'], array_values(array_diff((array) scandir($dir), ['.', '..'])));
		});
	}

	public function testSaveIntoADirectoryThatDoesNotExistThrows()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			try {
				$this->editedJpeg($path)->save($dir . '/absent/picture.jpg');
				self::fail('a file was saved into a directory that does not exist');
			} catch (\RuntimeException $e) {
				self::assertStringContainsString('temporary file', $e->getMessage());
			}
			self::assertFalse(is_dir($dir . '/absent'));
		});
	}

	public function testSaveToANewFileWritesIt()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			$jpeg = $this->editedJpeg($path);
			self::assertSame(strlen($jpeg->toBinary()), $jpeg->save($dir . '/copy.jpg'));
			self::assertSame(bin2hex($jpeg->toBinary()), bin2hex((string) file_get_contents($dir . '/copy.jpg')));
			self::assertSame(['copy.jpg', 'picture.jpg'], array_values(array_diff((array) scandir($dir), ['.', '..'])));
		});
	}

	public function testSaveOverAFileWhoseNameIsAsLongAsANameMayBe()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			// The temporary file is not named after the target, so there is room for it.
			$long = $dir . '/' . str_repeat('n', 251) . '.jpg';
			copy($path, $long);
			$jpeg = $this->editedJpeg($long);
			self::assertSame(strlen($jpeg->toBinary()), $jpeg->save($long));
			self::assertSame(bin2hex($jpeg->toBinary()), bin2hex((string) file_get_contents($long)));
		});
	}

	public function testSaveOverSomethingThatIsNotAFileIsNotARename()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			$jpeg = $this->editedJpeg($path);
			// A directory is not a file to replace: the plain write is tried and refuses it.
			try {
				$jpeg->save($dir);
				self::fail('a directory was written over');
			} catch (\RuntimeException $e) {
				self::assertTrue(is_dir($dir));
				self::assertSame(['picture.jpg'], array_values(array_diff((array) scandir($dir), ['.', '..'])));
			}
			// A device is no file to replace either, and is written directly.
			self::assertSame(strlen($jpeg->toBinary()), $jpeg->save('/dev/null'));
		});
	}

	public function testSaveRefusesAStreamWrapperBeforeAnythingIsWritten()
	{
		// A wrapper has no file to write beside and rename over, and a write to it that
		// failed had already destroyed what it was replacing: the one thing save() says it
		// never does.  The stream is the caller's to open and hand to writeTo().
		$this->withSavedFile(function (string $path, string $dir): void {
			$original = (string) file_get_contents($path);
			$wrapped = [
				'php://memory',
				'PHP://temp',
				'php://filter/write=string.rot13/resource=' . $path,
				'data://text/plain,' . $path,
				// Without zlib the name is a file's, as PHP reads it.
				...(in_array('compress.zlib', stream_get_wrappers(), true) ? ['compress.zlib://' . $path] : []),
			];
			$jpeg = $this->editedJpeg($path);
			$lazy = JPEGImage::fromStreamLazy(TestIOHelper::dataResource($original));
			$lazy->setEXIF($this->sampleExif());
			$audio = EXIFAudio::fromString(ContainerFixtures::wave());
			$written = [];
			foreach ($wrapped as $name) {
				foreach (['an image' => $jpeg, 'a lazily opened image' => $lazy, 'a sound' => $audio] as $what => $file) {
					try {
						$file->save($name);
						$written[] = "$what to $name";
					} catch (\RuntimeException $e) {
						if (!str_contains($e->getMessage(), "Image file '$name' cannot be written: it names a stream wrapper") || !str_contains($e->getMessage(), 'open a handle on it and hand it to writeTo()')) {
							$written[] = "$what to $name: " . $e->getMessage();
						}
					}
				}
			}
			self::assertSame([], $written);
			self::assertSame(bin2hex($original), bin2hex((string) file_get_contents($path)), 'nothing was written');
			self::assertSame(['picture.jpg'], array_values(array_diff((array) scandir($dir), ['.', '..'])));

			// The handle the message points at is written, and so is the file by its long name.
			$handle = fopen('php://memory', 'w+b');
			self::assertSame(strlen($jpeg->toBinary()), $jpeg->writeTo($handle));
			fclose($handle);
			self::assertSame(strlen($jpeg->toBinary()), $jpeg->save('file://' . $path));
		});
	}

	public function testAPathThatOnlyHoldsASchemeIsAFileAndIsReplacedLikeOne()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			// A directory named "x:" makes a path with "://" in it that no wrapper opens.
			mkdir($dir . '/x:');
			$odd = $dir . '/x://picture.jpg';
			$original = (string) file_get_contents($path);
			file_put_contents($odd, $original);
			try {
				$before = fileinode($odd);
				$jpeg = $this->editedJpeg($path);
				$jpeg->save($odd);
				clearstatcache();
				self::assertNotSame($before, fileinode($odd), 'written beside and renamed over, not in place');
				self::assertSame(bin2hex($jpeg->toBinary()), bin2hex((string) file_get_contents($odd)));

				// So a write that stops short leaves it whole, where it used to leave half.
				$kept = (string) file_get_contents($odd);
				$failing = TFullDiskJpeg::fromString($original);
				$failing->setEXIF($this->sampleExif());
				try {
					$failing->save($odd);
					self::fail('a short write was reported as a save');
				} catch (\RuntimeException $e) {
					self::assertSame(bin2hex($kept), bin2hex((string) file_get_contents($odd)));
				}
				self::assertSame(['picture.jpg'], array_values(array_diff((array) scandir($dir . '/x:'), ['.', '..'])));

				// A scheme PHP has no wrapper for, at the start of a path, is a file's name too.
				$work = getcwd();
				chdir($dir);
				try {
					$jpeg->save('x://fresh.jpg');
				} finally {
					chdir((string) $work);
				}
				self::assertSame(bin2hex($jpeg->toBinary()), bin2hex((string) file_get_contents($dir . '/x:/fresh.jpg')));
			} finally {
				@unlink($dir . '/x:/fresh.jpg');
				@unlink($odd);
				@rmdir($dir . '/x:');
			}
		});
	}

	public function testASchemePhpDoesNotKnowIsAFileNameAndRaisesNoWarning()
	{
		// Asked of such a path as it stands, every function that touches a file warns that
		// the wrapper is missing, and an application that turns warnings into exceptions
		// had one of those in place of the file or of the library's own exception.
		$this->withSavedFile(function (string $path, string $dir): void {
			TestErrors::throwOnWarnings();
			$work = getcwd();
			chdir($dir);
			try {
				$jpeg = $this->editedJpeg($path);
				try {
					$jpeg->save('unknown://picture.jpg');
					self::fail('a file was written under a directory that does not exist');
				} catch (\RuntimeException $e) {
					self::assertStringContainsString('its directory does not take the temporary file', $e->getMessage());
				}
				mkdir('unknown:');
				self::assertSame(strlen($jpeg->toBinary()), $jpeg->save('unknown://picture.jpg'));
				self::assertSame(bin2hex($jpeg->toBinary()), bin2hex(JPEGImage::fromFile('unknown://picture.jpg')->toBinary()));
				self::assertSame(['picture.jpg'], array_values(array_diff((array) scandir('unknown:'), ['.', '..'])));
			} finally {
				chdir((string) $work);
				TestErrors::restore();
				@unlink($dir . '/unknown:/picture.jpg');
				@rmdir($dir . '/unknown:');
			}
		});
	}

	public function testFromFileOpensNoStreamWrapper()
	{
		// A name that comes from elsewhere, handed to fromFile(), read the process's input,
		// decompressed or filtered another file, unpacked an archive or fetched a URL.
		// A file of this machine is all a path names; a stream is given to fromStream().
		$this->withSavedFile(function (string $path, string $dir): void {
			$wrapped = [
				'data:image/jpeg;base64,' . base64_encode((string) file_get_contents($path)),
				'data://image/jpeg;base64,' . base64_encode((string) file_get_contents($path)),
				'php://filter/resource=' . $path,
				'PHP://stdin',
				'phar://' . $dir . '/archive.phar/picture.jpg',
				'http://127.0.0.1:9/picture.jpg',
				// Without zlib the name is a file's, as PHP reads it.
				...(in_array('compress.zlib', stream_get_wrappers(), true) ? ['compress.zlib://' . $path] : []),
			];
			$opened = [];
			foreach ($wrapped as $name) {
				foreach ([fn () => JPEGImage::fromFile($name), fn () => EXIF::scanFile($name)] as $read) {
					try {
						$read();
						$opened[] = $name;
					} catch (\RuntimeException $e) {
						if (!str_contains($e->getMessage(), 'it names a stream wrapper, which is not opened as a file; open the stream and hand it to fromStream()')) {
							$opened[] = "$name: " . $e->getMessage();
						}
					}
				}
			}
			self::assertSame([], $opened);

			// The file by its long name is a file, and the stream is read where it is given.
			self::assertSame(12, JPEGImage::fromFile('file://' . $path)->getWidth());
			self::assertSame(12, JPEGImage::fromFile('file://localhost' . $path)->getWidth());
			$handle = fopen($wrapped[1], 'rb');
			self::assertSame(12, JPEGImage::fromStream($handle)->getWidth());
			fclose($handle);
		});
	}

	public function testAFileUrlThatNamesAnotherHostIsRefused()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			$jpeg = $this->editedJpeg($path);
			$work = getcwd();
			chdir($dir);
			try {
				foreach (['file://other.example/picture.jpg', 'file://picture.jpg', 'FILE://localhost'] as $url) {
					try {
						$jpeg->save($url);
						self::fail("$url was written");
					} catch (\RuntimeException $e) {
						self::assertStringContainsString('another host', $e->getMessage());
					}
				}
			} finally {
				chdir((string) $work);
			}
			// Nothing was written under the working directory, which is where it went.
			self::assertSame(['picture.jpg'], array_values(array_diff((array) scandir($dir), ['.', '..'])));
		});
	}

	public function testALinkPointedElsewhereSinceItWasLastFollowedIsFollowedAnew()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			$original = (string) file_get_contents($path);
			$other = $dir . '/other.jpg';
			$link = $dir . '/link.jpg';
			file_put_contents($other, $original);
			symlink($path, $link);
			try {
				self::assertSame(realpath($path), realpath($link));   // PHP now remembers where it led
				// Another process points the link elsewhere: PHP's memory of it is not told.
				exec('ln -sfn ' . escapeshellarg($other) . ' ' . escapeshellarg($link), $output, $status);
				if ($status !== 0) {
					self::markTestSkipped('no ln to move the link with');
				}
				$jpeg = $this->editedJpeg($path);
				$jpeg->save($link);
				clearstatcache();
				self::assertSame(bin2hex($original), bin2hex((string) file_get_contents($path)), 'the file the link used to name is left alone');
				self::assertSame(bin2hex($jpeg->toBinary()), bin2hex((string) file_get_contents($other)));
			} finally {
				@unlink($link);
				@unlink($other);
			}
		});
	}

	public function testTheGroupIsKeptOrTheFileComesBackNarrower()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			chmod($path, 0o664);
			$group = filegroup($path);
			$jpeg = $this->editedJpeg($path);
			$jpeg->save($path);
			clearstatcache();
			self::assertSame($group, filegroup($path));
			self::assertSame(0o664, fileperms($path) & 0o777);

			// Where the new file cannot be given the old one's group, the group it has is
			// allowed what everyone is and no more: never what the old group alone was.
			foreach ([0o664 => 0o644, 0o640 => 0o600, 0o660 => 0o600, 0o644 => 0o644, 0o675 => 0o655] as $from => $to) {
				chmod($path, $from);
				$other = TOtherGroupJpeg::fromFile($path);
				$other->setEXIF($this->sampleExif());
				$other->save($path);
				clearstatcache();
				self::assertSame(decoct($to), decoct(fileperms($path) & 0o777), decoct($from));
			}
		});
	}

	public function testAFileOpenedLazilyIsSavedWithoutBeingHeld()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			$expected = $this->editedJpeg($path)->toBinary();
			$source = fopen($path, 'rb');
			try {
				$jpeg = TStreamWatchingJpeg::fromStreamLazy($source);
				$jpeg->setEXIF($this->sampleExif());
				$before = fileinode($path);
				// Over the very file it is being read from: the new one is made beside it.
				self::assertSame(strlen($expected), $jpeg->save($path));
				clearstatcache();
				self::assertSame(1, TStreamWatchingJpeg::$streamed, 'written as streamTo() writes it');
				self::assertSame(0, TStreamWatchingJpeg::$composed, 'and never composed whole');
				self::assertNotSame($before, fileinode($path));
				self::assertSame(bin2hex($expected), bin2hex((string) file_get_contents($path)));
				self::assertSame(['picture.jpg'], array_values(array_diff((array) scandir($dir), ['.', '..'])));

				// To a device there is nothing to rename over, and it is streamed there.
				self::assertSame(strlen($expected), $jpeg->save('/dev/null'));
				self::assertSame(2, TStreamWatchingJpeg::$streamed);
			} finally {
				fclose($source);
			}
		});
	}

	public function testALazyFileIsNotStreamedOverTheFileItIsStillReadFrom()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			$original = (string) file_get_contents($path);
			$source = fopen($path, 'r+b');
			$second = fopen($path, 'r+b');
			try {
				$jpeg = JPEGImage::fromStreamLazy($source);
				$jpeg->setEXIF($this->sampleExif());
				// The handle it was read from, another on the same file, and a stream of
				// another make that says which file it is: each is the source.
				$targets = ['the same handle' => $source, 'a second handle on the file' => $second, 'a stream over the file' => new TFileNamingStream($path)];
				foreach ($targets as $what => $target) {
					try {
						$jpeg->streamTo($target);
						self::fail("$what was written over");
					} catch (\InvalidArgumentException $e) {
						self::assertStringContainsString('is the source the file was read from lazily', $e->getMessage(), $what);
					}
				}
				self::assertSame(bin2hex($original), bin2hex((string) file_get_contents($path)), 'nothing was written');

				// Another file, and memory, are not the source; save() over the file writes
				// beside it and renames.
				$memory = fopen('php://memory', 'w+b');
				self::assertSame(strlen($this->editedJpeg($path)->toBinary()), $jpeg->streamTo($memory));
				fclose($memory);
				$jpeg->save($path);
				self::assertSame(bin2hex($this->editedJpeg($path)->toBinary()), bin2hex((string) file_get_contents($path)));
			} finally {
				fclose($source);
				fclose($second);
			}
		});
	}

	public function testALazyFileIsNotStreamedOverADecoratorOfTheStreamItIsReadFrom()
	{
		// PSR-7 gives a decorator no way to say what it wraps, so one over the source was
		// another stream to the check: the picture was written over while it was read from.
		$bytes = $this->jpegBytes();
		$source = new TestPsr7Stream($bytes);
		$other = new TestPsr7Stream();
		$handle = TestStreamWrapper::open($source);
		$twice = new TestDecoratorStream($source);
		$loop = new TestDecoratorStream(null);
		$loop->inner = [$loop, $source];
		$resource = TestIOHelper::dataResource($bytes);
		// What a lazy file is read from, and what it is then written to.
		$same = [
			'a decorator over the source' => [$source, new TestDecoratorStream($source)],
			'one over another' => [$source, new TestDecoratorStream(new TestDecoratorStream($source))],
			'the stream under a decorator it was read through' => [new TestDecoratorStream($source), $source],
			'two decorators over one stream' => [new TestDecoratorStream($source), new TestDecoratorStream($source)],
			'one that names several, the source twice' => [$source, new TestDecoratorStream([$other, $twice, $source])],
			'a handle made of the source' => [$source, $handle],
			'the source of a handle' => [$handle, $source],
			'a decorator over a resource' => [$resource, new TestDecoratorStream($resource)],
			'streams that wrap one another' => [$source, $loop],
		];
		$apart = [
			'a decorator over another stream' => [$source, new TestDecoratorStream($other)],
			'a handle made of another stream' => [$source, TestStreamWrapper::open($other)],
			'one over nothing that is a stream' => [$source, new TestDecoratorStream(['text', 7])],
			'one over none' => [$source, new TestDecoratorStream([])],
		];
		$isRefused = static function (array $pair): bool {
			try {
				StreamIO::assertNotSource($pair[1], $pair[0]);
				return false;
			} catch (\InvalidArgumentException) {
				return true;
			}
		};
		$plain = array_map($isRefused, $same);
		StreamIO::registerDecorator('\\' . TestDecoratorStream::class, static fn (TestDecoratorStream $stream): mixed => $stream->getInner());
		StreamIO::registerDecorator(strtoupper(TestStreamWrapper::class), static fn (TestStreamWrapper $wrapper): mixed => $wrapper->inner);
		StreamIO::registerDecorator('No\\Such\\Decorator', static fn (): mixed => null);
		try {
			self::assertSame(array_fill_keys(array_keys($same), true), array_map($isRefused, $same));
			self::assertSame(array_fill_keys(array_keys($apart), false), array_map($isRefused, $apart));

			// Through a whole read and write: refused, and the source is as it was.
			$source->rewind();
			$jpeg = JPEGImage::fromStreamLazy(new TestDecoratorStream($source));
			$jpeg->setEXIF($this->sampleExif());
			foreach ([$source, new TestDecoratorStream($source), $handle] as $index => $target) {
				try {
					$jpeg->streamTo($target);
					self::fail("target $index was written over");
				} catch (\InvalidArgumentException $e) {
					self::assertStringContainsString('is the source the file was read from lazily', $e->getMessage());
				}
			}
			self::assertSame(bin2hex($bytes), bin2hex((string) $source));
			self::assertSame($jpeg->streamTo(new TestDecoratorStream($other)), $other->getSize());

			// One that was closed does not say what it is on, and nothing is written to it.
			try {
				$jpeg->streamTo(new TestDecoratorStream(null));
				self::fail('a closed decorator was taken for a target');
			} catch (\RuntimeException $e) {
				self::assertInstanceOf(\Error::class, $e->getPrevious());
			}
		} finally {
			foreach ([TestDecoratorStream::class, TestStreamWrapper::class, 'no\\such\\decorator'] as $class) {
				StreamIO::registerDecorator($class, null);
			}
		}
		self::assertSame($plain, array_map($isRefused, $same), 'and forgotten again');
		self::assertFalse($plain['a decorator over the source']);
	}

	public function testAWrappedStreamsFileIsNotedWhenALazyReadIsMadeThroughIt()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			$original = (string) file_get_contents($path);
			$work = (string) getcwd();
			StreamIO::registerDecorator(TestDecoratorStream::class, static fn (TestDecoratorStream $stream): mixed => $stream->getInner());
			$target = fopen($path, 'r+b');
			try {
				chdir($dir);
				$jpeg = JPEGImage::fromStreamLazy(new TestDecoratorStream(new TFileNamingStream('picture.jpg', $original)));
				chdir($work);   // the relative path leads nowhere from here
				$jpeg->setEXIF($this->sampleExif());
				$this->expectException(\InvalidArgumentException::class);
				$jpeg->streamTo($target);
			} finally {
				chdir($work);
				fclose($target);
				StreamIO::registerDecorator(TestDecoratorStream::class, null);
				self::assertSame(bin2hex($original), bin2hex((string) file_get_contents($path)));
			}
		});
	}

	public function testWhateverAStreamThrowsIsTheDocumentedException()
	{
		// PSR-7 asks a stream for a \RuntimeException and holds none to it: a framework's own
		// exception, which is none, went past every catch the documentation names.
		$bytes = $this->jpegBytes();
		$work = [
			'read' => static fn ($stream) => JPEGImage::fromStream($stream),
			'eof' => static fn ($stream) => StreamIO::readAll($stream),
			'isSeekable' => static fn ($stream) => JPEGImage::fromStreamLazy($stream),
			'seek' => static fn ($stream) => StreamIO::copyRange($stream, 0, 4, new TestPsr7Stream()),
			'tell' => static fn ($stream) => JPEGImage::fromStreamLazy($stream),
			'write' => static fn ($stream) => JPEGImage::fromString($bytes)->writeTo($stream),
			'getMetadata' => static fn ($stream) => JPEGImage::fromStreamLazy($stream),
			'getSize' => static fn ($stream) => (new BinaryReader($stream))->getSize(),
		];
		$seen = $expected = [];
		foreach ($work as $method => $run) {
			foreach ([new \LogicException('of its own'), new \Error('of its own'), new \RuntimeException('of its own')] as $thrown) {
				$what = $method . ' ' . $thrown::class;
				$expected[$what] = $thrown instanceof \RuntimeException ? [\RuntimeException::class, 'of its own', true]
					: [\RuntimeException::class, 'The stream could not be read or written: of its own', true];
				try {
					$run(new TestThrowingStream($bytes, $method, $thrown));
					$seen[$what] = 'nothing';
				} catch (\Throwable $e) {
					$seen[$what] = [$e::class, $e->getMessage(), $e === $thrown || $e->getPrevious() === $thrown];
				}
			}
		}
		self::assertSame($expected, $seen);
	}

	public function testWhateverStandsBehindAResourceThrowsIsTheDocumentedExceptionAsWell()
	{
		// A resource has code of the host's behind it where its wrapper or its filter is
		// written in PHP, and what that threw went past the documented exception as a
		// PSR-7 stream's had.
		$bytes = $this->jpegBytes();
		$work = [
			'stream_read' => static fn ($stream) => JPEGImage::fromStream($stream),
			'stream_eof' => static fn ($stream) => StreamIO::readAll($stream),
			'stream_seek' => static fn ($stream) => StreamIO::rewind($stream),
			'stream_seek ' => static fn ($stream) => StreamIO::copyRange($stream, 1, 4, new TestPsr7Stream()),
			'stream_seek  ' => static fn ($stream) => (new BinaryReader($stream))->seek(1),
			'stream_stat' => static fn ($stream) => (new BinaryReader($stream))->getSize(),
			'stream_stat ' => static fn ($stream) => StreamIO::assertNotSource($stream, new TestPsr7Stream()),
			'stream_write' => static fn ($stream) => JPEGImage::fromString($bytes)->writeTo($stream),
		];
		$seen = $expected = [];
		stream_wrapper_register('test-throwing', TestThrowingWrapper::class);
		try {
			foreach ($work as $method => $run) {
				foreach ([new \LogicException('of its own'), new \Error('of its own'), new \RuntimeException('of its own')] as $thrown) {
					$what = $method . ' ' . $thrown::class;
					$expected[$what] = [\RuntimeException::class, ($thrown instanceof \RuntimeException ? '' : 'The stream could not be read or written: ') . 'of its own', true];
					TestThrowingWrapper::$bytes = $bytes;
					TestThrowingWrapper::$method = '';
					$stream = fopen('test-throwing://picture', 'r+b');
					fread($stream, 1);
					TestThrowingWrapper::$method = trim($method);
					TestThrowingWrapper::$thrown = $thrown;
					try {
						$run($stream);
						$seen[$what] = 'nothing';
					} catch (\Throwable $e) {
						$seen[$what] = [$e::class, $e->getMessage(), $e === $thrown || $e->getPrevious() === $thrown];
					}
					TestThrowingWrapper::$method = '';
					fclose($stream);
				}
			}
		} finally {
			stream_wrapper_unregister('test-throwing');
		}
		self::assertSame($expected, $seen);
	}

	public function testTheFileALazyReadLeavesItsDataInIsToldByAnyNameItIsOpenedBy()
	{
		// A file was told only by a handle PHP calls a plain one: opened as a descriptor,
		// behind a filter, or by a path that leads nowhere once the process has changed
		// its directory, it was written over while its picture data was still read from it.
		$this->withSavedFile(function (string $path, string $dir): void {
			$original = (string) file_get_contents($path);
			$source = fopen($path, 'r+b');
			$work = getcwd();
			chdir($dir);
			$handles = [];
			try {
				$descriptor = null;
				foreach ((array) @scandir('/dev/fd') as $number) {
					if (is_numeric($number) && ($stat = @stat("/dev/fd/$number")) !== false && $stat['ino'] === fileinode($path)) {
						$descriptor = $number;
					}
				}
				$handles = array_filter([
					'a descriptor' => $descriptor === null ? null : @fopen("php://fd/$descriptor", 'r+b'),
					'a filter' => fopen('php://filter/write=string.toupper/resource=' . $path, 'r+b'),
				]);
				// A PSR-7 stream gives only the address of its own, whatever that leads through.
				$streams = array_filter([
					'a stream on a descriptor' => isset($handles['a descriptor']) ? new TFileNamingStream("php://fd/$descriptor", wrapper: 'PHP') : null,
					'a stream through a filter' => new TFileNamingStream("php://filter/read=string.toupper/resource=$path", wrapper: 'PHP'),
					'a stream through two' => new TFileNamingStream("php://filter/resource=php://filter/write=string.rot13/resource=file://$path", wrapper: 'PHP'),
					'a stream through a compressor' => new TFileNamingStream("compress.zlib://$path", wrapper: 'ZLIB'),
				]);
				$jpeg = JPEGImage::fromStreamLazy($source);
				$jpeg->setEXIF($this->sampleExif());
				$seen = [];
				foreach ($handles + $streams as $what => $target) {
					$seen[$what] = $this->refusesTarget($jpeg, $target);
				}
				// A source named by a relative path is the file it was when it was read.
				$named = new TFileNamingStream('picture.jpg', $original);
				$lazy = JPEGImage::fromStreamLazy($named);
				chdir((string) $work);
				$seen['the path of the source'] = $this->refusesTarget($lazy, $source);
				self::assertSame(array_fill_keys(array_keys($seen), true), $seen);
				// A stream that names no file, or one that is not there, is on none.
				$others = [];
				foreach ([$dir . '/none.jpg' => 'plainfile', 'php://filter/resource=' . $dir . '/none.jpg' => 'PHP', 'php://filter/resource=http://localhost/picture.jpg' => 'PHP', 'php://fd/1000000' => 'PHP', 'php://stdin' => 'PHP', 'php://memory' => 'PHP'] as $uri => $wrapper) {
					$others[$uri] = $this->refusesTarget($jpeg, new TFileNamingStream($uri, wrapper: $wrapper));
				}
				$others['no address'] = $this->refusesTarget($jpeg, new TFileNamingStream(null));
				self::assertSame(array_fill_keys(array_keys($others), false), $others);
				self::assertSame(bin2hex($original), bin2hex((string) file_get_contents($path)));
			} finally {
				chdir((string) $work);
				array_map(fclose(...), [$source, ...array_values($handles)]);
			}
		});
	}

	private function refusesTarget(JPEGImage $jpeg, mixed $target): bool
	{
		try {
			$jpeg->streamTo($target);
			return false;
		} catch (\InvalidArgumentException $e) {
			return str_contains($e->getMessage(), 'is the source the file was read from lazily');
		}
	}

	public function testADirectoryPointedElsewhereSinceItWasLastFollowedIsFollowedAnew()
	{
		// PHP remembers where each directory on the way to a file leads, and told to forget
		// the file alone it still did: a release switched by moving a link was saved into
		// the release before it.
		$this->withSavedFile(function (string $path, string $dir): void {
			$original = (string) file_get_contents($path);
			mkdir("$dir/old");
			mkdir("$dir/new");
			copy($path, "$dir/old/picture.jpg");
			copy($path, "$dir/new/picture.jpg");
			symlink("$dir/old", "$dir/current");
			try {
				self::assertSame(realpath("$dir/old/picture.jpg"), realpath("$dir/current/picture.jpg"));
				exec('ln -sfn ' . escapeshellarg("$dir/new") . ' ' . escapeshellarg("$dir/current"), $output, $status);
				if ($status !== 0) {
					self::markTestSkipped('no ln to move the link with');
				}
				$jpeg = $this->editedJpeg($path);
				$jpeg->save("$dir/current/picture.jpg");
				self::assertSame(bin2hex($original), bin2hex((string) file_get_contents("$dir/old/picture.jpg")));
				self::assertSame(bin2hex($jpeg->toBinary()), bin2hex((string) file_get_contents("$dir/new/picture.jpg")));
			} finally {
				@unlink("$dir/current");
				foreach (['old', 'new'] as $name) {
					array_map(unlink(...), glob("$dir/$name/{,.}[!.]*", GLOB_BRACE) ?: []);
					rmdir("$dir/$name");
				}
			}
		});
	}

	public function testAByteSourceIsAStringOrAStreamReadToItsEnd()
	{
		$drain = (new class () {
			use \Belisoful\Image\StreamIOTrait;

			public function drain(): \Closure
			{
				return static::sourceBytes(...);
			}
		})->drain();
		$stream = fopen('php://temp', 'w+b');
		fwrite($stream, 'source');
		fseek($stream, 2);
		self::assertSame(['source', 'urce', ''], [$drain('source'), $drain($stream), $drain($stream)]);
	}

	public function testAPathOutsideOpenBasedirIsTheDocumentedExceptionUnderAStrictHandler()
	{
		// Each question asked of a path open_basedir keeps from the process is answered
		// with a warning as well, which an application's handler may make an exception of
		// its own.  The setting cannot be taken back, so it is made in a process of its own.
		$this->withSavedFile(function (string $path, string $dir): void {
			$script = "$dir/save.php";
			$autoload = dirname((string) (new \ReflectionClass(\Composer\Autoload\ClassLoader::class))->getFileName(), 2) . '/autoload.php';
			file_put_contents($script, '<?php
				require $argv[1];
				set_error_handler(static function (int $level, string $message): bool {
					if (error_reporting() & $level) {
						throw new \ErrorException($message);
					}
					return false;
				});
				$file = ' . JPEGImage::class . '::fromFile($argv[2]);
				$roots = array_map(static fn (string $class): string => dirname((new ReflectionClass($class))->getFileName(), 2), [' . JPEGImage::class . '::class, Composer\Autoload\ClassLoader::class]);
				ini_set("open_basedir", implode(PATH_SEPARATOR, [dirname($argv[1], 2), ...$roots, dirname($argv[2])]));
				foreach (array_slice($argv, 3) as $target) {
					try {
						$file->save($target);
						echo "written\n";
					} catch (Throwable $e) {
						echo $e::class, "\n";
					}
				}
			');
			$outside = dirname($dir) . '/outside-' . basename($dir);
			mkdir($outside);
			symlink("$outside/target.jpg", "$dir/link.jpg");
			try {
				$command = array_map(escapeshellarg(...), [PHP_BINARY, $script, $autoload, $path, "$outside/new.jpg", "$dir/link.jpg", $path]);
				exec(implode(' ', $command) . ' 2>/dev/null', $output);
				self::assertSame([\RuntimeException::class, \RuntimeException::class, 'written'], $output);
				self::assertSame([], array_values(array_diff((array) scandir($outside), ['.', '..'])));
			} finally {
				rmdir($outside);
			}
		});
	}

	public function testALazySaveThatFailsLeavesTheOriginalAsItWas()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			$original = (string) file_get_contents($path);
			$source = fopen($path, 'rb');
			try {
				$jpeg = TBrokenStreamJpeg::fromStreamLazy($source);
				$jpeg->setEXIF($this->sampleExif());
				try {
					$jpeg->save($path);
					self::fail('a write that stopped was reported as a save');
				} catch (\RuntimeException $e) {
					self::assertSame('The target stream stopped accepting bytes after 2 of 9.', $e->getMessage());
				}
				self::assertSame(bin2hex($original), bin2hex((string) file_get_contents($path)));
				self::assertSame(['picture.jpg'], array_values(array_diff((array) scandir($dir), ['.', '..'])));
			} finally {
				fclose($source);
			}
		});
	}

	public function testALazySaveFromASourceThatHasChangedLeavesTheOriginalOrWritesTheFileThatWasRead()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			$original = (string) file_get_contents($path);
			$source = new TestMisstatedStream($original);
			$jpeg = JPEGImage::fromStreamLazy($source);

			// Shorter than it was when it was read: the scan left in it is not all there.
			$source->replace(substr($original, 0, -10));
			foreach ([fn () => $jpeg->save($path), fn () => $jpeg->toBinary()] as $write) {
				try {
					$write();
					self::fail('a file was written from a source that no longer holds all of it');
				} catch (\RuntimeException $e) {
					self::assertStringContainsString('The source stream ended after', $e->getMessage());
				}
			}
			self::assertSame(bin2hex($original), bin2hex((string) file_get_contents($path)));
			self::assertSame(['picture.jpg'], array_values(array_diff((array) scandir($dir), ['.', '..'])));

			// Longer: the file is the one that was read, and what came after is no part of it.
			$source->replace($original . 'appended since');
			self::assertSame(strlen($original), $jpeg->save($path));
			self::assertSame(bin2hex($original), bin2hex((string) file_get_contents($path)));
		});
	}

	public function testAFailureToOpenOrWriteIsTheDocumentedExceptionUnderAStrictHandler()
	{
		$picture = JPEGImage::fromString($this->jpegBytes());
		TestErrors::throwOnWarnings();
		try {
			// Asked of a scheme PHP does not know, even is_dir() warns.
			try {
				JPEGImage::fromFile('unknown://picture.jpg');
				self::fail('a file of no known scheme was read');
			} catch (\RuntimeException $e) {
				self::assertStringContainsString('cannot be read', $e->getMessage());
			}
			// A write PHP reports as failed with a notice is still the library's to report.
			if (defined('STREAM_PF_UNIX')) {
				[$near, $far] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
				fclose($far);
				try {
					$picture->writeTo($near);
					self::fail('a write to a broken socket was reported as made');
				} catch (\RuntimeException $e) {
					self::assertStringContainsString('stopped accepting bytes', $e->getMessage());
				}
				fclose($near);
			}
		} finally {
			TestErrors::restore();
		}
	}
}

/**
 * A PSR-7 stream of another make that says which file of this machine it is.
 */
class TFileNamingStream extends TestPsr7Stream
{
	public function __construct(private ?string $path, string $data = '', private string $wrapper = 'plainfile')
	{
		parent::__construct($data);
	}

	public function getMetadata(?string $key = null): mixed
	{
		$meta = ['wrapper_type' => $this->wrapper, 'uri' => $this->path];
		return $key === null ? $meta : ($meta[$key] ?? null);
	}
}

/**
 * A JPEG run by a process that may not give a file the group the old one had.
 */
class TOtherGroupJpeg extends JPEGImage
{
	protected function changeGroup(string $file, int $group): bool
	{
		return false;
	}
}

/**
 * A JPEG that counts how it was written.
 */
class TStreamWatchingJpeg extends JPEGImage
{
	/** @var int The times the file was streamed. */
	public static int $streamed = 0;

	/** @var int The times the file was composed whole. */
	public static int $composed = 0;

	public function streamTo(mixed $target): int
	{
		self::$streamed++;
		return parent::streamTo($target);
	}

	protected function compose(): string
	{
		self::$composed++;
		return parent::compose();
	}
}

/**
 * A JPEG whose stream stops taking bytes, as a disk that fills does.
 */
class TBrokenStreamJpeg extends JPEGImage
{
	public function streamTo(mixed $target): int
	{
		fwrite($target, 'ab');
		throw new \RuntimeException('The target stream stopped accepting bytes after 2 of 9.');
	}
}

/**
 * A JPEG on a disk that fills half-way through a write.
 */
class TFullDiskJpeg extends JPEGImage
{
	protected function writeHandle($handle, string $bytes): false|int
	{
		return fwrite($handle, substr($bytes, 0, intdiv(strlen($bytes), 2)));
	}
}

/**
 * A JPEG that notes the permission bits of the file it is being written to.
 */
class TModeWatchingJpeg extends JPEGImage
{
	/** @var ?int The permission bits the file had while the bytes went into it. */
	public static ?int $modeWhileWriting = null;

	protected function writeHandle($handle, string $bytes): false|int
	{
		self::$modeWhileWriting = fstat($handle)['mode'] & 0o777;
		return parent::writeHandle($handle, $bytes);
	}
}

/**
 * A JPEG that notes the permission bits its temporary file was made with, before it is
 * given the target's.
 */
class TCreationModeJpeg extends JPEGImage
{
	/** @var ?int The permission bits the temporary file had when it was made. */
	public static ?int $modeWhenMade = null;

	protected function changeGroup(string $file, int $group): bool
	{
		clearstatcache();
		self::$modeWhenMade = fileperms($file) & 0o777;
		return parent::changeGroup($file, $group);
	}
}

/**
 * A JPEG whose write does not return: the application's error handler throws instead.
 */
class TThrowingWriteJpeg extends JPEGImage
{
	protected function writeHandle($handle, string $bytes): false|int
	{
		throw new \ErrorException('fwrite(): write failed');
	}
}

/**
 * A JPEG whose temporary file is gone by the time it is to be renamed, as when the
 * directory refuses the rename.
 */
class TNoRenameJpeg extends JPEGImage
{
	protected function writeHandle($handle, string $bytes): false|int
	{
		$written = fwrite($handle, $bytes);
		unlink(stream_get_meta_data($handle)['uri']);
		return $written;
	}
}

/**
 * A write target that accepts at most a fixed number of bytes per call, so the
 * partial-write loop of StreamIOTrait::writeTo() can be observed; a chunk of zero is a
 * stream that never accepts anything.
 */
class TChunkedWriteStream implements StreamInterface
{
	public string $buffer = '';

	public int $writes = 0;

	/** @var int The most bytes one call was handed. */
	public int $largest = 0;

	/** @var int The most bytes a call after the first was handed. */
	public int $largestAfterFirst = 0;

	public function __construct(private int $chunk)
	{
	}

	public function write(string $string): int
	{
		$this->writes++;
		$this->largest = max($this->largest, strlen($string));
		$this->largestAfterFirst = $this->writes > 1 ? max($this->largestAfterFirst, strlen($string)) : 0;
		$bytes = substr($string, 0, $this->chunk);
		$this->buffer .= $bytes;
		return strlen($bytes);
	}

	public function __toString(): string
	{
		return $this->buffer;
	}

	public function close(): void
	{
	}

	public function detach()
	{
		return null;
	}

	public function getSize(): ?int
	{
		return strlen($this->buffer);
	}

	public function tell(): int
	{
		return strlen($this->buffer);
	}

	public function eof(): bool
	{
		return true;
	}

	public function isSeekable(): bool
	{
		return false;
	}

	public function seek(int $offset, int $whence = SEEK_SET): void
	{
		throw new RuntimeException('not seekable');
	}

	public function rewind(): void
	{
		throw new RuntimeException('not seekable');
	}

	public function isWritable(): bool
	{
		return true;
	}

	public function isReadable(): bool
	{
		return false;
	}

	public function read(int $length): string
	{
		throw new RuntimeException('not readable');
	}

	public function getContents(): string
	{
		return $this->buffer;
	}

	public function getMetadata(?string $key = null)
	{
		return $key === null ? [] : null;
	}
}

/**
 * A stream wrapper written in PHP, one operation of which throws once it is told to.
 */
class TestThrowingWrapper
{
	public static string $bytes = '';
	public static string $method = '';
	public static ?\Throwable $thrown = null;
	/** @var ?resource The context PHP gives a wrapper. */
	public $context;
	private int $_at = 0;

	private function may(string $method): void
	{
		if (self::$method === $method) {
			throw self::$thrown;
		}
	}

	public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
	{
		return true;
	}

	public function stream_read(int $length): string
	{
		$this->may('stream_read');
		$piece = self::$method === 'stream_eof' ? '' : substr(self::$bytes, $this->_at, $length);
		$this->_at += strlen($piece);
		return $piece;
	}

	public function stream_eof(): bool
	{
		$this->may('stream_eof');
		return $this->_at >= strlen(self::$bytes);
	}

	public function stream_seek(int $offset, int $whence): bool
	{
		$this->may('stream_seek');
		$this->_at = $offset;
		return true;
	}

	public function stream_tell(): int
	{
		return $this->_at;
	}

	public function stream_stat(): array
	{
		$this->may('stream_stat');
		return [];
	}

	public function stream_write(string $bytes): int
	{
		$this->may('stream_write');
		return strlen($bytes);
	}
}

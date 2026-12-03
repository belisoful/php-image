<?php

use Belisoful\Image\Meta\EXIF;
use Belisoful\Image\Meta\IPTC;
use Belisoful\Image\Meta\IPTCTags;
use Belisoful\Image\Meta\PictureInfo;
use Belisoful\Image\Meta\PrintIM;
use Belisoful\Image\Meta\XMP;
use Belisoful\Image\TIFF\TIFFDataType;
use Belisoful\Image\TIFF\TIFFDocument;
use Belisoful\Image\JPEGImage;
use Belisoful\Image\PhotoshopIRB;
use Belisoful\Image\PhotoshopResource;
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
		self::assertSame([strlen($long->toBinary()), 0x10000], [$slow->largest, $slow->largestAfterFirst]);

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
			// A stream wrapper has no rename to rely on and is written directly.
			self::assertSame(strlen($jpeg->toBinary()), $jpeg->save('php://memory'));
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

				// To a wrapper there is nothing to rename over, and it is streamed there.
				self::assertSame(strlen($expected), $jpeg->save('php://memory'));
				self::assertSame(2, TStreamWatchingJpeg::$streamed);
			} finally {
				fclose($source);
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

	public function testAFailureToOpenOrWriteIsTheDocumentedExceptionUnderAStrictHandler()
	{
		set_error_handler(static function (int $level, string $message): bool {
			if ((error_reporting() & $level) === 0) {
				return false;
			}
			throw new \ErrorException($message, 0, $level);
		});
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
					JPEGImage::fromString($this->jpegBytes())->writeTo($near);
					self::fail('a write to a broken socket was reported as made');
				} catch (\RuntimeException $e) {
					self::assertStringContainsString('stopped accepting bytes', $e->getMessage());
				}
				fclose($near);
			}
		} finally {
			restore_error_handler();
		}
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

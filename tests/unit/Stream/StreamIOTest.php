<?php

use Belisoful\Image\Stream\StreamIO;

/**
 * Unit tests for {@see \Belisoful\Image\Stream\StreamIO}, the static whole-string helpers
 * over a byte source that may be a PSR-7 stream, a raw resource, or (for reads) a string.
 */
class StreamIOTest extends PHPUnit\Framework\TestCase
{
	protected function tearDown(): void
	{
		TestIOHelper::removeTempFiles();
	}

	public function testReadAllAcceptsEveryForm()
	{
		self::assertSame('literal', StreamIO::readAll('literal'));
		self::assertSame('abcdef', StreamIO::readAll(new TestPsr7Stream('abcdef')));
		self::assertSame('abcdef', StreamIO::readAll(TestIOHelper::dataResource('abcdef')));
	}

	public function testReadAllReadsFromTheCurrentPosition()
	{
		$psr7 = new TestPsr7Stream('HEADERbody');
		$psr7->seek(6);
		self::assertSame('body', StreamIO::readAll($psr7), 'It drains from where the source is, not from 0.');
	}

	public function testReadAllStopsAtALimit()
	{
		// A string is already held, so it passes through whole whatever the limit.
		self::assertSame('literal', StreamIO::readAll('literal', 3));

		// A stream is read no further than the limit, and stays where the read left it.
		$psr7 = new TestPsr7Stream('abcdef');
		self::assertSame('abcd', StreamIO::readAll($psr7, 4));
		self::assertSame(4, $psr7->tell());
		self::assertSame('abcdef', StreamIO::readAll(new TestPsr7Stream('abcdef'), 99), 'A limit past the end reads to the end.');
		self::assertSame('', StreamIO::readAll(new TestPsr7Stream('abcdef'), 0));

		$resource = TestIOHelper::dataResource('abcdef');
		self::assertSame('abcd', StreamIO::readAll($resource, 4));
		self::assertSame(4, ftell($resource));
		self::assertSame('abcdef', StreamIO::readAll(TestIOHelper::dataResource('abcdef'), 99));

		// A stream longer than one read is gathered a piece at a time.
		$long = str_repeat('x', StreamIO::ReadSize + 10);
		self::assertSame(StreamIO::ReadSize + 5, strlen(StreamIO::readAll(new TestPsr7Stream($long), StreamIO::ReadSize + 5)));

		// A read that gives nothing is the end only where the stream says it has ended:
		// one that has nothing yet is read on, and one that never ends is not waited on.
		self::assertSame('abcd', StreamIO::readAll(new TestScriptedStream(['ab', '', 'cd']), 99));
		self::assertSame('abcd', StreamIO::readAll(new TestScriptedStream(['ab', '', 'cd'])));
		$endless = new TestScriptedStream(['ab']);
		$endless->eofWhenDrained = false;
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('The source stream gave nothing 16 times running and does not say it has ended; it is not waited on.');
		StreamIO::readAll($endless);
	}

	public function testReadAllRejectsAnythingElse()
	{
		self::expectException(\InvalidArgumentException::class);
		StreamIO::readAll([1, 2, 3]);
	}

	/**
	 * Runs a test with an error handler that throws, as an application that turns every
	 * warning and notice into an exception has.
	 * @param callable(): void $test The test.
	 */
	private function strictly(callable $test): void
	{
		TestErrors::throwOnWarnings();
		try {
			$test();
		} finally {
			TestErrors::restore();
		}
	}

	public function testAResourceThatIsNoStreamIsNotAByteSource()
	{
		$context = stream_context_create();
		$closed = TestIOHelper::dataResource('abc');
		fclose($closed);
		self::assertTrue(StreamIO::isResource(TestIOHelper::dataResource('abc')));
		self::assertFalse(StreamIO::isResource($context), 'a resource, and not one the stream functions take');
		self::assertFalse(StreamIO::isResource($closed));
		self::assertFalse(StreamIO::isResource('abc'));

		// Each of these was a TypeError out of PHP's own stream functions.
		$calls = [
			static fn () => StreamIO::readAll($context),
			static fn () => StreamIO::readAll($context, 4),
			static fn () => StreamIO::writeAll($context, 'abc'),
			static fn () => StreamIO::copyRange($context, 0, 1, TestIOHelper::memoryResource()),
			static fn () => StreamIO::copyRange(TestIOHelper::dataResource('abc'), 0, 1, $context),
			static fn () => new \Belisoful\Image\Stream\BinaryReader($context),
		];
		foreach ($calls as $index => $call) {
			try {
				$call();
				self::fail("call $index accepted a stream context");
			} catch (\InvalidArgumentException $e) {
				self::assertStringContainsString('stream-context', $e->getMessage());
			}
		}
		StreamIO::rewind($context);   // and this one is left alone, as a string is
	}

	public function testAHandleOpenedTheOtherWayIsRefusedBeforeAByteMoves()
	{
		$path = TestIOHelper::tempFile('abcdef');
		$this->strictly(function () use ($path): void {
			// Read, a handle opened for writing gives nothing and a notice: an empty file.
			foreach ([null, 4] as $limit) {
				$writeOnly = fopen($path, 'ab');
				try {
					StreamIO::readAll($writeOnly, $limit);
					self::fail('a handle opened for writing was read');
				} catch (\RuntimeException $e) {
					self::assertSame('The source stream is not open for reading.', $e->getMessage());
				} finally {
					fclose($writeOnly);
				}
			}
			$readOnly = fopen($path, 'rb');
			try {
				StreamIO::writeAll($readOnly, 'xyz');
				self::fail('a handle opened for reading was written to');
			} catch (\RuntimeException $e) {
				self::assertSame('The target stream is not open for writing.', $e->getMessage());
			} finally {
				fclose($readOnly);
			}
			// Every mode that reads and every one that writes is taken.
			foreach (['rb', 'r+b', 'w+b', 'a+b', 'c+b'] as $mode) {
				$handle = fopen($path, $mode);
				self::assertSame('', StreamIO::readAll($handle, 0), $mode);
				fclose($handle);
			}
			foreach (['r+b', 'wb', 'ab', 'cb', 'w+b'] as $mode) {
				$handle = fopen($path, $mode);
				self::assertSame(1, StreamIO::writeAll($handle, 'x'), $mode);
				fclose($handle);
			}
		});
		self::assertFileExists($path);
	}

	public function testAWriteThatFailsIsTheDocumentedExceptionUnderAStrictHandler()
	{
		if (!defined('STREAM_PF_UNIX')) {
			self::markTestSkipped('no socket pair to break on this system');
		}
		// A socket whose other end is gone refuses the write with a notice as well as
		// with false, and it is the false the library answers for.
		[$near, $far] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
		fclose($far);
		$this->strictly(function () use ($near): void {
			try {
				StreamIO::writeAll($near, 'abc');
				self::fail('a write to a broken socket was reported as made');
			} catch (\RuntimeException $e) {
				self::assertSame('The target stream stopped accepting bytes after 0 of 3.', $e->getMessage());
			}
		});
		fclose($near);
	}

	public function testWriteAllToBothKinds()
	{
		$psr7 = new TestPsr7Stream();
		self::assertSame(5, StreamIO::writeAll($psr7, 'hello'));
		$psr7->rewind();
		self::assertSame('hello', $psr7->getContents());

		$resource = TestIOHelper::memoryResource();
		self::assertSame(5, StreamIO::writeAll($resource, 'hello'));
		rewind($resource);
		self::assertSame('hello', stream_get_contents($resource));
		fclose($resource);
	}

	public function testWriteAllLoopsOverPartialWrites()
	{
		// A stream that accepts one byte at a time still receives the whole string.
		$scripted = new TestScriptedStream([], [1, 1, 1]);
		self::assertSame(3, StreamIO::writeAll($scripted, 'abc'));
		self::assertSame('abc', $scripted->written);
	}

	public function testWriteAllThrowsWhenTheTargetStopsAccepting()
	{
		self::expectException(\RuntimeException::class);
		StreamIO::writeAll(new TestScriptedStream([], [1, 0]), 'abc');
	}

	public function testWriteAllRejectsANonTarget()
	{
		self::expectException(\InvalidArgumentException::class);
		StreamIO::writeAll('not a target', 'abc');
	}

	public function testRewindReturnsASeekableSourceToTheStart()
	{
		$psr7 = new TestPsr7Stream('abcdef');
		$psr7->seek(4);
		StreamIO::rewind($psr7);
		self::assertSame(0, $psr7->tell());

		$resource = TestIOHelper::dataResource('abcdef');
		fseek($resource, 4);
		StreamIO::rewind($resource);
		self::assertSame(0, ftell($resource));
		fclose($resource);
	}

	public function testRewindLeavesANonSeekableSourceUntouched()
	{
		$nonseek = new TestNonSeekableStream('abc');
		$nonseek->read(1);   // advance so a rewind would be observable if it happened
		StreamIO::rewind($nonseek);   // must be a no-op, not throw
		self::assertSame('bc', $nonseek->getContents(), 'The position is unchanged.');

		StreamIO::rewind('a plain string');   // strings are left alone, no error
		self::assertTrue(true);
	}

	public function testRewindRefusesASourceThatSaysItSeeksAndDoesNot()
	{
		// A stream wrapper PHP calls seekable, whose seek fails.  Read from wherever it
		// stood it would be taken for a whole file, so it is refused, as a PSR-7 stream
		// whose own seek throws always was.
		stream_wrapper_register('unseeking', TUnseekingWrapper::class);
		$handle = fopen('unseeking://x', 'r');
		try {
			self::assertTrue(stream_get_meta_data($handle)['seekable']);
			StreamIO::rewind($handle);
			self::fail('A resource that cannot be rewound was taken to be at its start.');
		} catch (\RuntimeException $e) {
			self::assertSame('Unable to seek to stream position 0', $e->getMessage());
		} finally {
			fclose($handle);
			stream_wrapper_unregister('unseeking');
		}

		$stream = new TestRefusingSeekStream('abcdef');
		try {
			StreamIO::rewind($stream);
			self::fail('A stream that cannot be rewound was taken to be at its start.');
		} catch (\RuntimeException $e) {
			self::assertSame('Cannot seek to 0', $e->getMessage());
		}
	}

	public function testTempReturnsARewoundResource()
	{
		$handle = StreamIO::temp('contents');
		self::assertIsResource($handle);
		self::assertSame(0, ftell($handle), 'positioned at the start');
		self::assertSame('contents', stream_get_contents($handle));
		fclose($handle);

		$empty = StreamIO::temp();
		self::assertSame('', stream_get_contents($empty));
		fclose($empty);
	}

	public function testCopyRangeTransfersAByteRangeBetweenResources()
	{
		$source = TestIOHelper::dataResource('HEADER' . 'PAYLOAD' . 'TRAILER');
		$target = TestIOHelper::memoryResource();
		self::assertSame(7, StreamIO::copyRange($source, 6, 7, $target));
		rewind($target);
		self::assertSame('PAYLOAD', stream_get_contents($target));
		fclose($source);
		fclose($target);
	}

	public function testCopyRangeCrossesChunkBoundaries()
	{
		$payload = str_repeat('abcdefghij', 500);   // 5000 bytes
		$source = TestIOHelper::dataResource('..' . $payload . '..');
		$target = new TestPsr7Stream();
		// A tiny chunk size forces many transfers; every byte must still arrive in order.
		self::assertSame(5000, StreamIO::copyRange($source, 2, 5000, $target, 7));
		$target->rewind();
		self::assertSame($payload, $target->getContents());
		fclose($source);
	}

	public function testCopyRangeReadsFromAPsr7StreamSource()
	{
		$source = new TestPsr7Stream('0123456789');
		$target = TestIOHelper::memoryResource();
		self::assertSame(4, StreamIO::copyRange($source, 3, 4, $target));
		rewind($target);
		self::assertSame('3456', stream_get_contents($target));
		fclose($target);
	}

	public function testCopyRangeReadsOnPastAReadThatGivesNothing()
	{
		// A read of nothing was taken for the end of the source, so a stream that had to
		// wait for its next bytes lost the picture data that lay past them.
		$source = new TestScriptedStream(['ab', '', 'cd', '', '']);
		$source->seekable = true;
		$target = TestIOHelper::memoryResource();
		self::assertSame(4, StreamIO::copyRange($source, 0, 4, $target));
		self::assertSame('abcd', TestIOHelper::contents($target));
		// One that never ends and gives nothing is not waited on.
		$source = new TestScriptedStream(['ab']);
		$source->seekable = true;
		$source->eofWhenDrained = false;
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('gave nothing 16 times running');
		StreamIO::copyRange($source, 0, 4, TestIOHelper::memoryResource());
	}

	public function testAStreamWhoseTimeRanOutIsNotReadAgain()
	{
		// A read of a socket waits for the whole of the timeout set on it before it gives
		// nothing, and sixteen of them were waited for.
		[$ours, $theirs] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
		stream_set_timeout($ours, 0, 1000);
		fwrite($theirs, 'ab');
		$source = new TestScriptedStream(['ab', '']);
		$source->eofWhenDrained = false;
		$source->timedOut = true;
		$seen = [];
		foreach (['a socket' => $ours, 'a PSR-7 stream' => $source] as $what => $stream) {
			try {
				$seen[$what] = StreamIO::readAll($stream, 9);
			} catch (\RuntimeException $e) {
				$seen[$what] = $e->getMessage();
			}
		}
		$refusal = 'The source stream timed out before it ended; it is not read again.';
		self::assertSame(['a socket' => $refusal, 'a PSR-7 stream' => $refusal], $seen);
		self::assertSame([], $source->reads);
		// One that has ended has not run out of time, whatever it says of itself.
		$source = new TestScriptedStream(['ab']);
		$source->timedOut = true;
		self::assertSame('ab', StreamIO::readAll($source, 9));
	}

	public function testCopyRangeRejectsANonSeekableStreamSource()
	{
		self::expectException(\InvalidArgumentException::class);
		StreamIO::copyRange(new TestNonSeekableStream('abcdef'), 0, 3, TestIOHelper::memoryResource());
	}

	public function testCopyRangeRejectsANegativeLength()
	{
		self::expectException(\InvalidArgumentException::class);
		StreamIO::copyRange(TestIOHelper::dataResource('abc'), 0, -1, TestIOHelper::memoryResource());
	}

	public function testCopyRangeRejectsANonPositiveChunkSize()
	{
		self::expectException(\InvalidArgumentException::class);
		StreamIO::copyRange(TestIOHelper::dataResource('abc'), 0, 3, TestIOHelper::memoryResource(), 0);
	}

	public function testCopyRangeRejectsANonStreamSource()
	{
		self::expectException(\InvalidArgumentException::class);
		StreamIO::copyRange('a plain string', 0, 3, TestIOHelper::memoryResource());
	}

	public function testCopyRangeThrowsWhenTheSourceEndsBeforeTheRange()
	{
		self::expectException(\RuntimeException::class);
		StreamIO::copyRange(TestIOHelper::dataResource('short'), 0, 999, TestIOHelper::memoryResource());
	}

	public function testCopyRangeThrowsWhenAResourceCannotSeek()
	{
		// A pipe is a readable but non-seekable resource, so fseek fails.
		$pipe = popen('printf abcdef', 'r');
		self::assertIsResource($pipe);
		try {
			StreamIO::copyRange($pipe, 2, 2, TestIOHelper::memoryResource());
			self::fail('A non-seekable resource should be rejected.');
		} catch (\RuntimeException $e) {
			self::assertStringContainsString('cannot seek', $e->getMessage());
		} finally {
			pclose($pipe);
		}
	}
}

/**
 * A stream wrapper whose resource PHP reports seekable and whose seek fails.
 */
class TUnseekingWrapper
{
	/** @var mixed The context PHP sets on a wrapper. */
	public $context;

	public function stream_open(string $path, string $mode): bool
	{
		return true;
	}

	public function stream_seek(int $offset, int $whence): bool
	{
		return false;
	}

	public function stream_tell(): int
	{
		return 0;
	}

	public function stream_eof(): bool
	{
		return true;
	}
}

/**
 * A PSR-7 stream that reports itself seekable and refuses every seek.
 */
class TestRefusingSeekStream extends TestPsr7Stream
{
	public function seek(int $offset, int $whence = SEEK_SET): void
	{
		throw new \RuntimeException("Cannot seek to $offset");
	}
}

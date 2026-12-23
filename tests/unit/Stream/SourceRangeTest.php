<?php

use Belisoful\Image\Stream\SourceRange;

/**
 * Unit tests for {@see \Belisoful\Image\Stream\SourceRange}, a deferred `[offset, length]`
 * window into a still-open source stream that copies straight to a target.
 */
class SourceRangeTest extends PHPUnit\Framework\TestCase
{
	public function testWriteToCopiesTheWindowToATarget()
	{
		$source = TestIOHelper::dataResource('HEADER' . 'PAYLOAD' . 'TRAILER');
		$range = new SourceRange($source, 6, 7);
		self::assertSame(7, $range->getLength());

		$target = TestIOHelper::memoryResource();
		self::assertSame(7, $range->writeTo($target));
		rewind($target);
		self::assertSame('PAYLOAD', stream_get_contents($target));
		fclose($source);
		fclose($target);
	}

	public function testReadMaterializesTheWindow()
	{
		$source = TestIOHelper::dataResource('....abcXYZ....');
		$range = new SourceRange($source, 7, 3);
		self::assertSame('XYZ', $range->read());
		fclose($source);
	}

	public function testASliceIsAPartOfTheRangeAndNeverMore()
	{
		$source = TestIOHelper::dataResource('....0123456789....');
		$range = new SourceRange($source, 4, 10);
		self::assertSame('234', $range->slice(2, 3)->read());
		self::assertSame('89', $range->slice(8, 100)->read(), 'cut where the range ends');
		self::assertSame('', $range->slice(50, 5)->read());
		self::assertSame('0123456789', $range->slice(-3, 10)->read(), 'and it does not start before it');
		self::assertSame(0, $range->slice(2, -4)->getLength());
		self::assertSame('0123', $range->withLength(4)->read());
		fclose($source);
	}

	public function testPatchesAreWrittenInPlaceOfTheSourcesBytes()
	{
		$source = TestIOHelper::dataResource('....0123456789....');
		$range = new SourceRange($source, 4, 10);
		$patched = $range->withPatches([[6, 'XY'], [1, 2]]);
		self::assertSame(10, $patched->getLength());
		self::assertSame("0\0\0" . '345XY89', $patched->read(), 'runs in any order, zeros by their count');
		self::assertSame('0123456789', $range->read(), 'the range they were added to is as it was');

		// A run is cut where the range ends, one that lies outside it is dropped, and
		// where two overlap the earlier is written whole.
		$cut = $range->withPatches([[8, 'ABCD'], [20, 'gone'], [-2, 'ab'], [3, 'pqr'], [4, 'STUV'], [4, 'x']]);
		self::assertSame('012pqrUVAB', $cut->read());

		// A slice carries the runs that lie in it, cut to it, and more may be added.
		self::assertSame("\0" . '345X', $patched->slice(2, 5)->read());
		self::assertSame("\0" . 'Z45X', $patched->slice(2, 5)->withPatches([[1, 'Z']])->read());
		self::assertSame('5XY8', $patched->slice(5, 4)->read());
		fclose($source);
	}

	public function testAnEditIsMadeWhenTheBytesAreTakenAndGoesWithEverySlice()
	{
		$source = TestIOHelper::dataResource('....0123456789....');
		$range = new SourceRange($source, 4, 10);
		$asked = [];
		$edited = $range->withPatches([[1, 'ab']])->withEdit(static function (string $bytes) use (&$asked): string {
			$asked[] = $bytes;
			return strrev($bytes);
		});
		self::assertSame([10, []], [$edited->getLength(), $asked], 'nothing is read until the bytes are taken');
		self::assertSame('9876543ba0', $edited->read());
		self::assertSame(['0ab3456789'], $asked, 'the edit is of the range as it was patched');
		self::assertSame('0123456789', $range->read(), 'which is as it was');
		// A slice of it, a slice of that, runs put over either, and an edit of an edit.
		self::assertSame('6543', $edited->slice(3, 4)->read());
		self::assertSame('54', $edited->slice(3, 4)->slice(1, 2)->read());
		self::assertSame('9876', $edited->withLength(4)->read());
		self::assertSame('6XY3', $edited->slice(3, 4)->withPatches([[1, 'XY']])->read());
		self::assertSame("6X\0" . '3', $edited->withPatches([[4, 'X'], [5, 1]])->slice(3, 4)->read());
		self::assertSame('3456', $edited->slice(3, 4)->withEdit(static fn (string $bytes): string => strrev($bytes))->read());
		// One function serves many ranges, told which it is given by the number of each.
		$numbered = static fn (string $bytes, int $number): string => str_repeat((string) $number, strlen($bytes));
		self::assertSame(['000', '777', '77'], [$range->slice(0, 3)->withEdit($numbered)->read(), $range->slice(0, 3)->withEdit($numbered, 7)->read(), $range->withEdit($numbered, 7)->slice(4, 2)->read()]);
		$target = TestIOHelper::memoryResource();
		self::assertSame(4, $edited->slice(3, 4)->writeTo($target));
		rewind($target);
		self::assertSame('6543', stream_get_contents($target));

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('An edit of a range of 10 bytes gave back 9.');
		$range->withEdit(static fn (string $bytes): string => substr($bytes, 1))->read();
	}

	public function testRunsAddedLaterArePutAmongTheEarlierAsTheyWouldHaveBeenWhole()
	{
		// The runs are kept apart once given, so that a slice finds them by halving;
		// what is kept of a run still goes by where the run began.  Put among them by where
		// what was kept of them begins, a later run was written over an earlier one.
		$source = TestIOHelper::dataResource(str_repeat('.', 20));
		$range = new SourceRange($source, 0, 20);
		self::assertSame('AAAAABBBBBBBB.......', $range->withPatches([[0, 'AAAAA'], [3, 'BBBBBBBBBB']])->withPatches([[4, 'CCCCCC']])->read());
		self::assertSame('AAAA' . str_repeat("\0", 15) . '.', $range->withPatches([[0, 'AAAA'], [-1, 20]])->read(), 'two that begin at one place, in the order given');
		self::assertSame('AAABBBC...', $range->withPatches([[1, 'AAAAAAA'], [4, 'BBBBBBB']])->slice(5, 10)->withPatches([[3, 'CCCC']])->read(), 'and in a slice, as they began in it');
		fclose($source);
	}

	public function testASourceThatWasClosedIsRefusedAsOneThatCannotBeRead()
	{
		// A closed handle is no stream to PHP, and was answered as an argument of the wrong
		// kind: the exception a caller of a lazily opened file is not told to expect.
		$resource = TestIOHelper::dataResource('0123456789');
		$stream = new TestPsr7Stream('0123456789');
		$ranges = ['resource' => new SourceRange($resource, 2, 4), 'stream' => new SourceRange(new TestNonSeekableStream('0123456789'), 2, 4)];
		self::assertSame(['2345', '2345'], [$ranges['resource']->read(), (new SourceRange($stream, 2, 4))->read()]);
		fclose($resource);
		$refused = [];
		foreach ($ranges as $kind => $range) {
			foreach (['read' => static fn () => $range->read(), 'write' => static fn () => $range->writeTo(TestIOHelper::memoryResource()), 'slice' => static fn () => $range->slice(1, 2)->read()] as $how => $take) {
				try {
					$take();
					$refused["$kind $how"] = 'bytes';
				} catch (\RuntimeException $e) {
					$refused["$kind $how"] = $e->getMessage();
				}
			}
		}
		self::assertSame(array_fill_keys(array_keys($refused), 'The source stream of a range left in it was closed, or no longer seeks.'), $refused);
	}

	public function testALongRunOfZerosIsWrittenAPieceAtATime()
	{
		$length = 2 * 1048576 + 10;
		$source = TestIOHelper::dataResource(str_repeat('a', $length));
		$range = (new SourceRange($source, 0, $length))->withPatches([[5, $length - 10]]);
		$target = TestIOHelper::memoryResource();
		self::assertSame($length, $range->writeTo($target));
		rewind($target);
		// Compared whole and asserted as one answer: PHPUnit writes out every value an
		// assertion is given, a passing one too, and two megabytes of zeros are eight
		// written out, which took a coverage run past its memory limit.
		self::assertTrue(stream_get_contents($target) === 'aaaaa' . str_repeat("\0", $length - 10) . 'aaaaa', 'the run of zeros is written whole');
		fclose($source);
		fclose($target);
	}
}

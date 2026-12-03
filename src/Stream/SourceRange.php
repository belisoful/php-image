<?php

/**
 * SourceRange class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/php-image
 * @license https://github.com/belisoful/php-image/blob/master/LICENSE
 */

namespace Belisoful\Image\Stream;

use Psr\Http\Message\StreamInterface;

/**
 * SourceRange class.
 *
 * A deferred byte payload: a `[offset, length]` window into a still-open, seekable source
 * stream, standing in for a large region — a TIFF strip, a PNG `IDAT`, a JPEG entropy scan
 * — that a streaming reader parsed past without loading.  {@see writeTo()} copies the
 * window straight to a target in bounded memory (via {@see StreamIO::copyRange()}), so a
 * container can rewrite its metadata and pass a payload far larger than memory through from
 * source to target untouched.  {@see read()} materializes it, for the whole-string path.
 *
 * A range may carry **patches** ({@see withPatches()}): runs of bytes written in place of
 * the source's own, which is how a part of a payload that was never read is blanked without
 * reading the rest of it.  Every way of taking the bytes gives the patched ones.
 *
 * The source stream must stay open and seekable for the life of the range.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
final class SourceRange
{
	/**
	 * @param mixed $source The seekable {@see \Psr\Http\Message\StreamInterface} or PHP stream resource.
	 * @param int $offset The absolute byte offset of the payload in the source.
	 * @param int $length The payload length in bytes.
	 */
	public function __construct(
		private mixed $source,
		private int $offset,
		private int $length,
	) {
	}

	/**
	 * @var array<int, array{0: int, 1: int|string}> The runs written in place of the source's
	 *   bytes, in the order they lie: where each starts in this range, and the bytes it is, or
	 *   how many zeros.
	 */
	private array $patches = [];

	/**
	 * Returns the payload length in bytes.
	 * @return int The length.
	 */
	public function getLength(): int
	{
		return $this->length;
	}

	/**
	 * Returns a range over the leading bytes of this one, from the same source and offset —
	 * how a container drops the tail of a deferred payload without reading it in.
	 * @param int $length The new length, at most {@see getLength()}.
	 * @return self The shortened range.
	 */
	public function withLength(int $length): self
	{
		return $this->slice(0, $length);
	}

	/**
	 * Returns this range with runs of it replaced: each is written in place of the bytes the
	 * source holds there, and the length of the range does not change.
	 * @param array<int, array{0: int, 1: int|string}> $patches For each run, where it starts
	 *   in this range and the bytes to write there, or a number of zeros to write.  A run is
	 *   cut where the range ends, and where two overlap the earlier one is written whole.
	 * @return self The patched range.
	 */
	public function withPatches(array $patches): self
	{
		$range = new self($this->source, $this->offset, $this->length);
		$range->patches = $this->clip(array_merge($this->patches, $patches), 0, $this->length);
		return $range;
	}

	/**
	 * Cuts runs to a window of this range and puts them in order.
	 * @param array<int, array{0: int, 1: int|string}> $patches The runs, as {@see withPatches()} takes them.
	 * @param int $from The first byte of the window, counted from the start of this range.
	 * @param int $length The length of the window.
	 * @return array<int, array{0: int, 1: int|string}> The runs that lie in the window, counted from its start.
	 */
	private function clip(array $patches, int $from, int $length): array
	{
		$clipped = [];
		foreach ($patches as [$at, $bytes]) {
			$count = is_int($bytes) ? $bytes : strlen($bytes);
			$start = max($at, $from);
			$end = min($at + $count, $from + $length);
			if ($end > $start) {
				$clipped[] = [$start - $from, is_int($bytes) ? $end - $start : substr($bytes, $start - $at, $end - $start)];
			}
		}
		usort($clipped, static fn (array $one, array $other): int => $one[0] <=> $other[0]);
		return $clipped;
	}

	/**
	 * Returns a range over part of this one, from the same source: the payload of a chunk
	 * without its header, or one record of many.  It never reaches past this range.
	 * @param int $from The first byte, counted from the start of this range.
	 * @param int $length The length wanted.
	 * @return self The range, shorter than asked where this one ends first.
	 */
	public function slice(int $from, int $length): self
	{
		$from = max(0, min($from, $this->length));
		$range = new self($this->source, $this->offset + $from, max(0, min($length, $this->length - $from)));
		$range->patches = $this->clip($this->patches, $from, $range->length);
		return $range;
	}

	/**
	 * Copies the payload from the source to a target in bounded memory.
	 * @param mixed $target A writable {@see \Psr\Http\Message\StreamInterface} or PHP stream resource.
	 * @throws \InvalidArgumentException When the target is neither.
	 * @throws \RuntimeException When the source was closed or no longer seeks, ends before
	 *   the range does or cannot be read, or the target stops accepting bytes.
	 * @return int The number of bytes written (equal to {@see getLength()}).
	 */
	public function writeTo(mixed $target): int
	{
		// A stream that was closed is no stream to PHP any more, and to the copy it would be
		// an argument of the wrong kind.  It is a source that can no longer be read.
		$open = $this->source instanceof StreamInterface ? $this->source->isSeekable() : StreamIO::isResource($this->source);
		if (!$open) {
			throw new \RuntimeException('The source stream of a range left in it was closed, or no longer seeks.');
		}
		$written = 0;
		$at = 0;
		foreach ($this->patches as [$from, $bytes]) {
			$count = is_int($bytes) ? $bytes : strlen($bytes);
			$skip = max(0, $at - $from);   // what the run before this one already covered
			if ($skip >= $count) {
				continue;
			}
			if ($from > $at) {
				$written += StreamIO::copyRange($this->source, $this->offset + $at, $from - $at, $target);
			}
			if (is_int($bytes)) {
				for ($left = $count - $skip; $left > 0; $left -= $piece) {
					$written += StreamIO::writeAll($target, str_repeat("\0", $piece = min($left, 1048576)));
				}
			} else {
				$written += StreamIO::writeAll($target, substr($bytes, $skip));
			}
			$at = $from + $count;
		}
		return $written + StreamIO::copyRange($this->source, $this->offset + $at, $this->length - $at, $target);
	}

	/**
	 * Materializes the payload into a string.  This defeats the streaming, so it is for the
	 * whole-string path (a caller that asked a streamed container for its bytes).
	 * @throws \RuntimeException When the source was closed or no longer seeks, ends before
	 *   the range does or cannot be read.
	 * @return string The payload bytes.
	 */
	public function read(): string
	{
		$buffer = StreamIO::temp();
		$this->writeTo($buffer);
		rewind($buffer);
		$bytes = stream_get_contents($buffer);
		fclose($buffer);
		return $bytes === false ? '' : $bytes;
	}
}

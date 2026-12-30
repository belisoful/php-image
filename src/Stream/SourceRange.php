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
 * It may be **edited** ({@see withEdit()}) where the places are more than should be held:
 * a function is given the bytes when they are taken and gives them back changed, so a
 * range short enough to be read whole is changed in any number of places for nothing.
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
	 * @var array<int, array{0: int, 1: int|string, 2: int}> The runs written in place of the
	 *   source's bytes, in the order they lie and none over another: where each starts in
	 *   this range, the bytes it is, or how many zeros, and where the run it is what is
	 *   kept of began ({@see clip()}).
	 */
	private array $patches = [];

	/** @var ?self The range whose bytes this one edits, or null when it is not edited or edits the source's own. */
	private ?self $unedited = null;

	/** @var ?\Closure(string, int): string What makes the bytes of this range of the unedited one's. */
	private ?\Closure $edit = null;

	/** @var int The number the edit is given with the bytes, which tells it which range they are of. */
	private int $editNumber = 0;

	/** @var int Where in the source the bytes the edit is given begin. */
	private int $editFrom = 0;

	/** @var int How many bytes the edit is given. */
	private int $editLength = 0;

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
		$range = clone $this;
		$range->patches = $this->clip(array_merge($this->patches, $patches), 0, $this->length);
		return $range;
	}

	/**
	 * Returns this range with its bytes changed by a function, which is given all of them
	 * each time bytes of the range are taken and gives back as many.  Nothing is read
	 * until then and nothing is held after, so what a function changes in any number of
	 * places costs nothing to keep, where a run for each of them ({@see withPatches()})
	 * would.  The range is read whole for it, though a slice of it be all that is asked
	 * for: a caller edits no range longer than it may read whole.
	 *
	 * One function serves any number of ranges, which is what a caller with many of them
	 * gives it: it is told which one the bytes are of by the number the range was edited
	 * with, and what is held for each is the range and that number: the range that is
	 * edited is kept beside it only where it is itself more than a place in the source.
	 * @param \Closure(string, int): string $edit What changes the bytes, the same way each time.
	 * @param int $number What the function is given beside the bytes. Default 0.
	 * @return self The edited range, of the same length.
	 */
	public function withEdit(\Closure $edit, int $number = 0): self
	{
		$range = new self($this->source, $this->offset, $this->length);
		$range->unedited = $this->edit === null && $this->patches === [] ? null : $this;
		$range->edit = $edit;
		$range->editNumber = $number;
		$range->editFrom = $this->offset;
		$range->editLength = $this->length;
		return $range;
	}

	/**
	 * Cuts runs to a window of this range, puts them in order, and takes off each what a
	 * run before it already covers, so that none lies over another: the earlier is
	 * written whole, as {@see withPatches()} says.  A run is earlier by where it began
	 * when it was given, cut to the window, and of two that began at one place, by the
	 * order they were given in; what is kept of a run remembers where the run began, so
	 * that a run given later is put among the earlier ones as it would have been put among
	 * them whole.
	 * @param array<int, array{0: int, 1: int|string, 2?: int}> $patches The runs, as
	 *   {@see withPatches()} takes them, or as kept: with where the run began.
	 * @param int $from The first byte of the window, counted from the start of this range.
	 * @param int $length The length of the window.
	 * @return array<int, array{0: int, 1: int|string, 2: int}> The runs that lie in the
	 *   window, counted from its start, each with where its run began, counted the same way.
	 */
	private function clip(array $patches, int $from, int $length): array
	{
		$cut = [];
		foreach ($patches as $patch) {
			[$at, $bytes] = $patch;
			$start = max($at, $from);
			$end = min($at + (is_int($bytes) ? $bytes : strlen($bytes)), $from + $length);
			if ($end > $start) {
				$cut[] = [$start, $end, $at, $bytes, max($patch[2] ?? $at, $from)];
			}
		}
		usort($cut, static fn (array $one, array $other): int => $one[4] <=> $other[4]);
		$clipped = [];
		$covered = $from;
		foreach ($cut as [$start, $end, $at, $bytes, $began]) {
			$start = max($start, $covered);
			if ($end > $start) {
				$clipped[] = [$start - $from, is_int($bytes) ? $end - $start : substr($bytes, $start - $at, $end - $start), $began - $from];
				$covered = $end;
			}
		}
		return $clipped;
	}

	/**
	 * Returns a range over part of this one, from the same source: the payload of a chunk
	 * without its header, or one record of many.  It never reaches past this range.  The
	 * runs written over it are found by halving, since they lie in order and none over
	 * another: gone through whole for each slice, the runs of an item stored in ten
	 * thousand extents were gone through ten thousand times when it was read.
	 * @param int $from The first byte, counted from the start of this range.
	 * @param int $length The length wanted.
	 * @return self The range, shorter than asked where this one ends first.
	 */
	public function slice(int $from, int $length): self
	{
		$from = max(0, min($from, $this->length));
		$range = clone $this;
		$range->offset += $from;
		$range->length = max(0, min($length, $this->length - $from));
		// The first run that ends after the slice begins.
		$low = 0;
		$high = count($this->patches);
		while ($low < $high) {
			$middle = ($low + $high) >> 1;
			[$at, $bytes] = $this->patches[$middle];
			if ($at + (is_int($bytes) ? $bytes : strlen($bytes)) <= $from) {
				$low = $middle + 1;
			} else {
				$high = $middle;
			}
		}
		$within = [];
		for ($end = $from + $range->length; $low < count($this->patches) && $this->patches[$low][0] < $end; $low++) {
			$within[] = $this->patches[$low];
		}
		$range->patches = $this->clip($within, $from, $range->length);
		return $range;
	}

	/**
	 * Copies the payload from the source to a target in bounded memory; an edited range
	 * ({@see withEdit()}) is read whole for it.
	 * @param mixed $target A writable {@see \Psr\Http\Message\StreamInterface} or PHP stream resource.
	 * @throws \InvalidArgumentException When the target is neither.
	 * @throws \RuntimeException When the source was closed or no longer seeks, ends before
	 *   the range does or cannot be read, the target stops accepting bytes, or an edit gave
	 *   back another number of bytes than it was given.
	 * @return int The number of bytes written (equal to {@see getLength()}).
	 */
	public function writeTo(mixed $target): int
	{
		// A stream that was closed is no stream to PHP any more, and to the copy it would be
		// an argument of the wrong kind.  It is a source that can no longer be read.
		$open = $this->source instanceof StreamInterface ? StreamIO::ask(fn (): bool => $this->source->isSeekable()) : StreamIO::isResource($this->source);
		if (!$open) {
			throw new \RuntimeException('The source stream of a range left in it was closed, or no longer seeks.');
		}
		$edited = $this->edit === null ? null : ($this->edit)(($this->unedited ?? new self($this->source, $this->editFrom, $this->editLength))->read(), $this->editNumber);
		if ($edited !== null && strlen($edited) !== $this->editLength) {
			throw new \RuntimeException(sprintf('An edit of a range of %d bytes gave back %d.', $this->editLength, strlen($edited)));
		}
		$written = 0;
		$at = 0;
		// The runs lie in order and none over another ({@see clip()}).
		foreach ($this->patches as [$from, $bytes]) {
			if ($from > $at) {
				$written += $this->copyRun($edited, $at, $from - $at, $target);
			}
			if (is_int($bytes)) {
				for ($left = $bytes; $left > 0; $left -= $piece) {
					$written += StreamIO::writeAll($target, str_repeat("\0", $piece = min($left, 1048576)));
				}
			} else {
				$written += StreamIO::writeAll($target, $bytes);
			}
			$at = $from + (is_int($bytes) ? $bytes : strlen($bytes));
		}
		return $written + $this->copyRun($edited, $at, $this->length - $at, $target);
	}

	/**
	 * Copies a run of the range that no patch covers.
	 * @param ?string $edited The edited bytes, or null when the range is not edited.
	 * @param int $at Where the run begins in this range.
	 * @param int $length Its length.
	 * @param mixed $target The target.
	 * @return int The number of bytes written.
	 */
	private function copyRun(?string $edited, int $at, int $length, mixed $target): int
	{
		return $edited === null
			? StreamIO::copyRange($this->source, $this->offset + $at, $length, $target)
			: StreamIO::writeAll($target, substr($edited, $this->offset - $this->editFrom + $at, $length));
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

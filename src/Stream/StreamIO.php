<?php

/**
 * StreamIO class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/php-image
 * @license https://github.com/belisoful/php-image/blob/master/LICENSE
 */

namespace Belisoful\Image\Stream;

use Psr\Http\Message\StreamInterface;

/**
 * StreamIO class.
 *
 * Static helpers for moving whole byte strings to and from a byte source that may be a
 * PSR-7 {@see StreamInterface} (any implementation) or a raw PHP stream resource.  The
 * library consumes streams rather than providing one, so these are the one place that
 * knows how to read from, write to, and rewind either kind.
 *
 * These are convenience over the platform, not a stream abstraction: {@see readAll()} and
 * {@see writeAll()} transfer a whole string, {@see rewind()} rewinds a seekable source,
 * and {@see temp()} makes a rewound `php://temp` resource for handing composed bytes back.
 * The offset-driven typed reader the lazy metadata scan needs is {@see BinaryReader}.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class StreamIO
{
	/** @var int The bytes asked of a stream at a time when a read is bounded. */
	public const ReadSize = 0x100000;

	/** The most bytes cut from what is left to write, once a target has taken less than it was given. */
	public const WriteSize = 0x10000;

	/**
	 * @var int How many reads running may give nothing from a source that says it has not
	 *   ended before it is refused.  A read that gives nothing is the end only where the
	 *   source says so: a pipe, a socket or a stream of another make can have no bytes yet,
	 *   and taken for the end, the file was read short with nothing to say so.  Nothing is
	 *   waited on between the reads.
	 */
	public const MaxEmptyReads = 16;

	/**
	 * Tells whether a value is an open PHP stream: a resource, and of the kind the stream
	 * functions take.  A resource of another kind -- a stream context, a handle of some
	 * other extension -- is a `TypeError` to every one of them.
	 * @param mixed $value The value.
	 * @return bool Whether it is a stream resource.
	 */
	public static function isResource(mixed $value): bool
	{
		return is_resource($value) && get_resource_type($value) === 'stream';
	}

	/**
	 * Tells whether a stream resource was opened in a mode that reads, or one that writes.
	 * Asked before the first byte, because PHP answers a read of a handle opened for
	 * writing with nothing and a notice, which is how an empty file reads.
	 * @param resource $resource The stream resource.
	 * @param bool $write Whether writing is meant, and not reading.
	 * @return bool Whether the mode allows it.
	 */
	private static function allows($resource, bool $write): bool
	{
		return strpbrk(stream_get_meta_data($resource)['mode'], $write ? 'waxc+' : 'r+') !== false;
	}

	/**
	 * Reads a byte source in full, from its current position.  A string passes through
	 * unchanged, so a caller can hand any of the three accepted forms straight in.
	 *
	 * A stream is read a piece at a time to its end, which is where a read gives nothing
	 * and the stream says it has ended ({@see readSome()}): a read that gives nothing from
	 * a stream that has not ended is asked again, and one that goes on giving nothing is
	 * refused rather than taken for a file that ends there.
	 * @param mixed $source A string, {@see StreamInterface}, or PHP stream resource.
	 * @param ?int $limit The most bytes to read from a stream, or null to read to its end.
	 *   A caller that must not hold more than a ceiling asks for one byte over it, and
	 *   getting that many is how it knows the source is longer.
	 * @throws \InvalidArgumentException When the source is none of those.
	 * @throws \RuntimeException When the source is a stream resource not opened for reading,
	 *   or gives nothing {@see MaxEmptyReads} times running before it has ended.
	 * @return string The bytes.
	 */
	public static function readAll(mixed $source, ?int $limit = null): string
	{
		if (is_string($source)) {
			return $source;
		}
		if (!$source instanceof StreamInterface && !self::isResource($source)) {
			throw new \InvalidArgumentException(sprintf('A byte source must be a string, PSR-7 StreamInterface, or PHP stream resource; \'%s\' given.', get_debug_type($source)));
		}
		if (!$source instanceof StreamInterface && !self::allows($source, false)) {
			throw new \RuntimeException('The source stream is not open for reading.');
		}
		// Gathered a piece at a time, to the end as well: asked for a length, PHP's own
		// whole-stream read allocates all of it before it reads any, however short the
		// stream is, and it and a stream's own reading of the rest stop at the first read
		// that gives nothing, whether or not the stream has ended.
		$limit ??= PHP_INT_MAX;
		$data = '';
		while (strlen($data) < $limit && ($piece = self::readSome($source, min($limit - strlen($data), self::ReadSize))) !== '') {
			$data .= $piece;
		}
		return $data;
	}

	/**
	 * Reads up to a number of bytes from a stream, and gives none only at its end.  A read
	 * that gives nothing from a stream that says it has not ended -- a pipe or a socket
	 * with no bytes yet, a stream of another make -- is made again, up to
	 * {@see MaxEmptyReads} times running.
	 * @param mixed $source A readable {@see StreamInterface} or PHP stream resource.
	 * @param int $length The most bytes to read; at least one.
	 * @throws \RuntimeException When the stream goes on giving nothing without ending.
	 * @return string The bytes read: '' at the end of the stream and nowhere else.
	 */
	public static function readSome(mixed $source, int $length): string
	{
		$isStream = $source instanceof StreamInterface;
		for ($empty = 0; $empty < self::MaxEmptyReads; $empty++) {
			// A failed read of a resource warns as well as answering false, which is no bytes.
			$piece = (string) ($isStream ? $source->read($length) : @fread($source, $length));
			if ($piece !== '' || ($isStream ? $source->eof() : feof($source))) {
				return $piece;
			}
		}
		throw new \RuntimeException(sprintf('The source stream gave nothing %d times running and does not say it has ended; it is not waited on.', self::MaxEmptyReads));
	}

	/**
	 * Writes a whole string to a target, honoring partial writes.
	 * @param mixed $target A writable {@see StreamInterface} or PHP stream resource.
	 * @param string $bytes The bytes to write.
	 * @throws \InvalidArgumentException When the target is neither.
	 * @throws \RuntimeException When the target stops accepting bytes.
	 * @return int The number of bytes written.
	 */
	public static function writeAll(mixed $target, string $bytes): int
	{
		$isStream = $target instanceof StreamInterface;
		if (!$isStream && !self::isResource($target)) {
			throw new \InvalidArgumentException(sprintf('A stream write target must be a PSR-7 StreamInterface or a PHP stream resource; \'%s\' given.', get_debug_type($target)));
		}
		if (!$isStream && !self::allows($target, true)) {
			throw new \RuntimeException('The target stream is not open for writing.');
		}
		$length = strlen($bytes);
		$total = 0;
		while ($total < $length) {
			// Only what a call may take is cut from the rest.  Cut whole on every pass, the
			// rest was copied once for each write a slow target accepted in part: the
			// square of their count.
			$slice = $total === 0 ? $bytes : substr($bytes, $total, self::WriteSize);
			// A write that fails says so with a notice as well as with what it returns.
			$written = $isStream ? $target->write($slice) : @fwrite($target, $slice);
			if ($written === false || $written < 1) {
				throw new \RuntimeException(sprintf('The target stream stopped accepting bytes after %s of %s.', $total, $length));
			}
			$total += $written;
		}
		return $total;
	}

	/**
	 * Refuses a write target that is a source still to be read from: the same stream or
	 * resource, or a handle on the same file.  A file opened lazily leaves its picture data
	 * in its source and copies it from there as it is written, so written over that source
	 * it copies bytes it has already overwritten -- and said nothing, the file it left
	 * being neither the old one nor the new.  A stream of another make that wraps the same
	 * handle, other than a file's, cannot be told from another stream and is not refused:
	 * PSR-7 gives a decorator no way to say which stream it wraps, `detach()` takes the
	 * handle away from it, and the `uri` of a stream in memory names no one stream.  (The
	 * sibling sees through its framework's decorators, which say what they wrap; this
	 * library ships none.)
	 * @param mixed $target The write target.
	 * @param mixed $source The source, or null where there is none.
	 * @throws \InvalidArgumentException When the target is the source.
	 */
	public static function assertNotSource(mixed $target, mixed $source): void
	{
		if ($source !== null && array_intersect(self::identities($target), self::identities($source)) !== []) {
			throw new \InvalidArgumentException('The target stream is the source the file was read from lazily, which its picture data is still read from as it is written: write to another stream, or save() over the file.');
		}
	}

	/**
	 * Names what a stream is, for {@see assertNotSource()}: the object or the resource
	 * itself and, for a file on this machine, the device and the file it is.
	 * @param mixed $stream A {@see StreamInterface} or PHP stream resource.
	 * @return string[] Its identities; two streams that share one are one.
	 */
	private static function identities(mixed $stream): array
	{
		if (self::isResource($stream)) {
			// A socket states no wrapper at all.
			$meta = stream_get_meta_data($stream) + ['wrapper_type' => ''];
			$stat = $meta['wrapper_type'] === 'plainfile' ? fstat($stream) : false;
			$ids = ['resource ' . get_resource_id($stream)];
		} elseif ($stream instanceof StreamInterface) {
			$uri = $stream->getMetadata('uri');
			// Silenced: a file that is gone says so with a warning as well as with false.
			$stat = $stream->getMetadata('wrapper_type') === 'plainfile' && is_string($uri) ? @stat($uri) : false;
			$ids = ['object ' . spl_object_id($stream)];
		} else {
			return [];
		}
		if ($stat !== false) {
			$ids[] = 'file ' . $stat['dev'] . ':' . $stat['ino'];
		}
		return $ids;
	}

	/**
	 * Rewinds a seekable source to its start; a non-seekable source (or a string) is left
	 * untouched.  Used before draining a whole-image stream so the read starts at byte 0.
	 * A source that says it seeks and then does not is refused, a stream and a resource
	 * alike: read from wherever it stood, it would be taken for the whole of a file it
	 * may hold the end of.
	 * @param mixed $source A {@see StreamInterface}, PHP stream resource, or string.
	 * @throws \RuntimeException When a source that reports itself seekable cannot be rewound.
	 */
	public static function rewind(mixed $source): void
	{
		if ($source instanceof StreamInterface) {
			if ($source->isSeekable()) {
				$source->seek(0);
			}
			return;
		}
		// Silenced: the answer is the failure, and it is given as the exception.
		if (self::isResource($source) && stream_get_meta_data($source)['seekable'] && !@rewind($source)) {
			throw new \RuntimeException('Unable to seek to stream position 0');
		}
	}

	/**
	 * Creates a rewound in-memory stream resource holding the given bytes, for the
	 * accessors that hand a caller a readable stream of composed output.
	 * @param string $bytes The contents.
	 * @throws \RuntimeException When the temp stream cannot be opened, or does not take
	 *   every byte.
	 * @return resource The stream resource, positioned at the start.
	 */
	public static function temp(string $bytes = '')
	{
		$handle = fopen('php://temp', 'r+b');
		if ($handle === false) {
			throw new \RuntimeException('Unable to open a temporary stream');
		}
		if ($bytes !== '') {
			// Past two megabytes the stream is a file in the temporary directory, and a
			// full one takes part of the bytes: a stream that ends early, unless it is asked.
			self::writeAll($handle, $bytes);
			rewind($handle);
		}
		return $handle;
	}

	/**
	 * Copies a byte range from a seekable source to a target in bounded chunks, so a
	 * payload far larger than memory (a TIFF strip, a JPEG scan) moves from one stream to
	 * another without ever being held in full.  The source is seeked to {@see $offset};
	 * the target is written at its current position.
	 * @param mixed $source A seekable {@see StreamInterface} or PHP stream resource.
	 * @param int $offset The absolute byte offset in the source to start at.
	 * @param int $length The number of bytes to copy.
	 * @param mixed $target A writable {@see StreamInterface} or PHP stream resource.
	 * @param int $chunkSize The transfer buffer size in bytes. Default 1 MiB.
	 * @throws \InvalidArgumentException When the source is not a seekable stream, the length
	 *   is negative, or the chunk size is not positive.
	 * @throws \RuntimeException When the source cannot seek or ends before the range does.
	 * @return int The number of bytes copied (equal to {@see $length}).
	 */
	public static function copyRange(mixed $source, int $offset, int $length, mixed $target, int $chunkSize = 1048576): int
	{
		if ($length < 0) {
			throw new \InvalidArgumentException(sprintf('A copy length cannot be negative; \'%s\' given.', $length));
		}
		if ($chunkSize < 1) {
			throw new \InvalidArgumentException(sprintf('A copy chunk size must be positive; \'%s\' given.', $chunkSize));
		}
		if ($source instanceof StreamInterface) {
			if (!$source->isSeekable()) {
				throw new \InvalidArgumentException('Copying a byte range requires a seekable source stream.');
			}
			$source->seek($offset);
		} elseif (self::isResource($source)) {
			if (@fseek($source, $offset) !== 0) {   // a non-seekable resource (a pipe) also warns; the return value is enough
				throw new \RuntimeException(sprintf('The source stream cannot seek to offset %s.', $offset));
			}
		} else {
			throw new \InvalidArgumentException(sprintf('A copy source must be a seekable PSR-7 StreamInterface or PHP stream resource; \'%s\' given.', get_debug_type($source)));
		}
		$copied = 0;
		while ($copied < $length) {
			$take = min($chunkSize, $length - $copied);
			$chunk = $source instanceof StreamInterface ? $source->read($take) : @fread($source, $take);
			if ($chunk === false || $chunk === '') {
				throw new \RuntimeException(sprintf('The source stream ended after %s of %s bytes.', $copied, $length));
			}
			self::writeAll($target, $chunk);
			$copied += strlen($chunk);
		}
		return $copied;
	}
}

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
	 * Reads a byte source in full, from its current position.  A string passes through
	 * unchanged, so a caller can hand any of the three accepted forms straight in.
	 * @param mixed $source A string, {@see StreamInterface}, or PHP stream resource.
	 * @param ?int $limit The most bytes to read from a stream, or null to read to its end.
	 *   A caller that must not hold more than a ceiling asks for one byte over it, and
	 *   getting that many is how it knows the source is longer.
	 * @throws \InvalidArgumentException When the source is none of those.
	 * @return string The bytes.
	 */
	public static function readAll(mixed $source, ?int $limit = null): string
	{
		if (is_string($source)) {
			return $source;
		}
		$isStream = $source instanceof StreamInterface;
		if ($isStream && $limit === null) {
			return $source->getContents();
		}
		if (is_resource($source) && $limit === null) {
			$data = stream_get_contents($source);
			return $data === false ? '' : $data;
		}
		if ($isStream || is_resource($source)) {
			// Gathered a piece at a time: asked for a length, PHP's own whole-stream read
			// allocates all of it before it reads any, however short the stream is.
			$data = '';
			while (strlen($data) < $limit) {
				$want = min($limit - strlen($data), self::ReadSize);
				$piece = (string) ($isStream ? $source->read($want) : fread($source, $want));
				if ($piece === '') {
					break;   // the end, or a stream that yields nothing: it is not waited on
				}
				$data .= $piece;
			}
			return $data;
		}
		throw new \InvalidArgumentException(sprintf('A byte source must be a string, PSR-7 StreamInterface, or PHP stream resource; \'%s\' given.', get_debug_type($source)));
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
		if (!$isStream && !is_resource($target)) {
			throw new \InvalidArgumentException(sprintf('A stream write target must be a PSR-7 StreamInterface or a PHP stream resource; \'%s\' given.', get_debug_type($target)));
		}
		$length = strlen($bytes);
		$total = 0;
		while ($total < $length) {
			// Only what a call may take is cut from the rest.  Cut whole on every pass, the
			// rest was copied once for each write a slow target accepted in part: the
			// square of their count.
			$slice = $total === 0 ? $bytes : substr($bytes, $total, self::WriteSize);
			$written = $isStream ? $target->write($slice) : fwrite($target, $slice);
			if ($written === false || $written < 1) {
				throw new \RuntimeException(sprintf('The target stream stopped accepting bytes after %s of %s.', $total, $length));
			}
			$total += $written;
		}
		return $total;
	}

	/**
	 * Rewinds a seekable source to its start; a non-seekable source (or a string) is left
	 * untouched.  Used before draining a whole-image stream so the read starts at byte 0.
	 * @param mixed $source A {@see StreamInterface}, PHP stream resource, or string.
	 */
	public static function rewind(mixed $source): void
	{
		if ($source instanceof StreamInterface) {
			if ($source->isSeekable()) {
				$source->seek(0);
			}
			return;
		}
		if (is_resource($source) && stream_get_meta_data($source)['seekable']) {
			rewind($source);
		}
	}

	/**
	 * Creates a rewound in-memory stream resource holding the given bytes, for the
	 * accessors that hand a caller a readable stream of composed output.
	 * @param string $bytes The contents.
	 * @throws \RuntimeException When the temp stream cannot be opened.
	 * @return resource The stream resource, positioned at the start.
	 */
	public static function temp(string $bytes = '')
	{
		$handle = fopen('php://temp', 'r+b');
		if ($handle === false) {
			throw new \RuntimeException('Unable to open a temporary stream');
		}
		if ($bytes !== '') {
			fwrite($handle, $bytes);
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
		} elseif (is_resource($source)) {
			if (@fseek($source, $offset) !== 0) {   // a non-seekable resource (a pipe) also warns; the return value is enough
				throw new \RuntimeException(sprintf('The source stream cannot seek to offset %s.', $offset));
			}
		} else {
			throw new \InvalidArgumentException(sprintf('A copy source must be a seekable PSR-7 StreamInterface or PHP stream resource; \'%s\' given.', get_debug_type($source)));
		}
		$copied = 0;
		while ($copied < $length) {
			$take = min($chunkSize, $length - $copied);
			$chunk = $source instanceof StreamInterface ? $source->read($take) : fread($source, $take);
			if ($chunk === false || $chunk === '') {
				throw new \RuntimeException(sprintf('The source stream ended after %s of %s bytes.', $copied, $length));
			}
			self::writeAll($target, $chunk);
			$copied += strlen($chunk);
		}
		return $copied;
	}
}

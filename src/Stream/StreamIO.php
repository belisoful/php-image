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
	 * @var ?\WeakMap<StreamInterface, string> The file each PSR-7 stream a lazy read was
	 *   made from was on when it was measured ({@see noteSource()}).
	 */
	private static ?\WeakMap $_sources = null;

	/**
	 * @var array<string, \Closure> What answers for the streams each class or interface wraps,
	 *   by its name in lower case ({@see registerDecorator()}).
	 */
	private static array $_decorators = [];

	/**
	 * Makes a call on a stream of another make, and answers whatever it throws with the
	 * exception a caller of this library is told to expect.  PSR-7 asks a stream for a
	 * `\RuntimeException` and holds none to it: one of a framework's own class, or the error
	 * a decorator that was closed raises, went past every `catch` its documentation names.
	 * A stream resource is no different where PHP code stands behind it, as it does behind a
	 * stream wrapper or a filter written in PHP.  What was thrown is kept as the previous one.
	 * @template T
	 * @param \Closure(): T $call The call.
	 * @throws \RuntimeException When the stream throws.
	 * @return T What the stream answers.
	 */
	public static function ask(\Closure $call): mixed
	{
		try {
			return $call();
		} catch (\RuntimeException $e) {
			throw $e;
		} catch (\Throwable $e) {
			throw new \RuntimeException('The stream could not be read or written: ' . $e->getMessage(), 0, $e);
		}
	}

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
	 * {@see MaxEmptyReads} times running.  One that says its time ran out is not: a read of
	 * a socket with a timeout set waits for the whole of it, and sixteen of those did.
	 * @param mixed $source A readable {@see StreamInterface} or PHP stream resource.
	 * @param int $length The most bytes to read; at least one.
	 * @throws \RuntimeException When the stream goes on giving nothing without ending, or
	 *   its time ran out.
	 * @return string The bytes read: '' at the end of the stream and nowhere else.
	 */
	public static function readSome(mixed $source, int $length): string
	{
		$isStream = $source instanceof StreamInterface;
		for ($empty = 0; $empty < self::MaxEmptyReads; $empty++) {
			// A failed read of a resource warns as well as answering false, which is no bytes.
			$piece = (string) self::ask(static fn (): string|false => $isStream ? $source->read($length) : @fread($source, $length));
			if ($piece !== '' || self::ask(static fn (): bool => $isStream ? $source->eof() : feof($source))) {
				return $piece;
			}
			// PHP says nothing of the time for a `php://temp` stream, which waits for none.
			if (($isStream ? self::metadataOf($source, 'timed_out') : (stream_get_meta_data($source) + ['timed_out' => false])['timed_out']) === true) {
				throw new \RuntimeException('The source stream timed out before it ended; it is not read again.');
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
			$written = self::ask(static fn (): int|false => $isStream ? $target->write($slice) : @fwrite($target, $slice));
			if ($written === false || $written < 1) {
				throw new \RuntimeException(sprintf('The target stream stopped accepting bytes after %s of %s.', $total, $length));
			}
			$total += $written;
		}
		return $total;
	}

	/**
	 * Asks a stream for one entry of its metadata.
	 * @param StreamInterface $stream The stream.
	 * @param string $key The entry.
	 * @throws \RuntimeException When the stream throws.
	 * @return mixed The value, or null where it has none.
	 */
	private static function metadataOf(StreamInterface $stream, string $key): mixed
	{
		return self::ask(static fn (): mixed => $stream->getMetadata($key));
	}

	/**
	 * Says how to learn what the streams of a class wrap, so that a lazily read file is not
	 * written over its own source through one of them ({@see assertNotSource()}).  PSR-7
	 * gives a decorator no way to say it, so a library that has decorators, or a host that
	 * knows them, says it here, once for the process:
	 *
	 * ```php
	 * StreamIO::registerDecorator(MyDecorator::class, fn (MyDecorator $stream) => $stream->getInner());
	 * ```
	 *
	 * The class is not loaded for this, so naming one that is never used costs nothing.  An
	 * object of several registered classes and interfaces is asked through each.  The object
	 * PHP makes of a stream wrapper written in PHP is asked as well: a handle on a stream
	 * opened by such a wrapper gives it as its `wrapper_data`.
	 * @param string $class The class or interface.
	 * @param ?\Closure $wrapped Takes an object of it, and answers the PSR-7 stream or the
	 *   stream resource it reads or writes, a list of them, or null for none.  Null forgets
	 *   the class.
	 */
	public static function registerDecorator(string $class, ?\Closure $wrapped): void
	{
		$class = strtolower(ltrim($class, '\\'));
		if ($wrapped === null) {
			unset(self::$_decorators[$class]);
		} else {
			self::$_decorators[$class] = $wrapped;
		}
	}

	/**
	 * Refuses a write target that is a source still to be read from: the same stream or
	 * resource, or a handle on the same file.  A file opened lazily leaves its picture data
	 * in its source and copies it from there as it is written, so written over that source
	 * it copies bytes it has already overwritten -- and said nothing, the file it left
	 * being neither the old one nor the new.  A file is told by its device and number,
	 * which PHP gives for any handle that is on one: opened by its path, by a link to it,
	 * by a descriptor (`php://fd/3`) or through a `php://filter`.  A `compress.zlib://`
	 * handle has none.  A PSR-7 stream says only the address it was opened by, which is
	 * followed to the file through all of those ({@see statOf()}); one opened by a relative
	 * path is told by it while that path leads to it, and the source is
	 * noted when it is measured ({@see noteSource()}) and a target is not.  A decorator over
	 * the source is the source where its class is {@see registerDecorator() registered}, on
	 * either side.  One that is not, over a stream other than a file's, cannot be told from
	 * another stream and is not refused: PSR-7 gives a decorator no way to say which stream
	 * it wraps, `detach()` takes the handle away from it, and the `uri` of a stream in
	 * memory names no one stream.
	 * @param mixed $target The write target.
	 * @param mixed $source The source, or null where there is none.
	 * @throws \InvalidArgumentException When the target is the source.
	 * @throws \RuntimeException When a stream does not answer what it is, as one that was
	 *   closed may not.
	 */
	public static function assertNotSource(mixed $target, mixed $source): void
	{
		if ($source !== null && array_intersect_key(self::identities($target), self::identities($source)) !== []) {
			throw new \InvalidArgumentException('The target stream is the source the file was read from lazily, which its picture data is still read from as it is written: write to another stream, or save() over the file.');
		}
	}

	/**
	 * Notes which file a PSR-7 stream is on, for {@see assertNotSource()} to know it by
	 * later: such a stream names its file by the path it was opened by, and a relative one
	 * leads nowhere, or to another file, once the process has changed its directory.  So
	 * does every stream it wraps, as far as is known ({@see registerDecorator()}).  A
	 * resource needs no note, PHP answering for the open file itself.
	 * @param mixed $source The {@see StreamInterface} or stream resource a lazy read is
	 *   made from.
	 */
	public static function noteSource(mixed $source): void
	{
		foreach (self::streamsOf($source) as $stream) {
			if ($stream instanceof StreamInterface && ($file = self::fileOf($stream)) !== null) {
				self::$_sources ??= new \WeakMap();
				self::$_sources[$stream] = $file;
			}
		}
	}

	/**
	 * Names the file a stream is on, by its device and its number there.
	 * @param resource|StreamInterface $stream The stream.
	 * @return ?string The name, or null for a stream on no file, or on one that states no
	 *   number.
	 */
	private static function fileOf(mixed $stream): ?string
	{
		// Silenced: a file that is gone, and a wrapper that does not answer for one, say so
		// with a warning as well as with false.
		if ($stream instanceof StreamInterface) {
			$stat = self::statOf($stream);
		} else {
			$stat = self::ask(static fn (): array|false => @fstat($stream));
		}
		// Streams in memory are all number 0.
		return $stat !== false && $stat['ino'] !== 0 ? 'file ' . $stat['dev'] . ':' . $stat['ino'] : null;
	}

	/**
	 * Asks for the file the address a PSR-7 stream gives leads to: a path, read by the
	 * system as it is now; one of the process's own descriptors (`php://fd/3`), of which PHP
	 * makes a copy to ask, and closes it; or, through `php://filter` and the
	 * decompressors, the address one of those was opened over.
	 * @param StreamInterface $stream The stream.
	 * @return array|false What `stat()` answers, or false for an address of any other kind.
	 */
	private static function statOf(StreamInterface $stream): array|false
	{
		$uri = self::metadataOf($stream, 'uri');
		$isPath = self::metadataOf($stream, 'wrapper_type') === 'plainfile';
		while (!$isPath && is_string($uri) && preg_match('~^(?:php://filter/(?:.*?/)?resource=|compress\.(?:zlib|bzip2)://)(.*)$~is', $uri, $match) === 1) {
			$uri = $match[1];
			$isPath = !str_contains($uri, '://') || stripos($uri, 'file://') === 0;
		}
		if ($isPath) {
			return is_string($uri) ? @stat($uri) : false;
		}
		// The standard streams are descriptors too, and PHP makes no copy of one it is first asked for.
		$uri = str_ireplace(['php://stdin', 'php://stdout', 'php://stderr'], ['php://fd/0', 'php://fd/1', 'php://fd/2'], is_string($uri) ? $uri : '');
		$copy = preg_match('~^php://fd/\d+$~i', $uri) === 1 ? @fopen($uri, 'r') : false;
		return $copy === false ? false : @fstat($copy);
	}

	/**
	 * Gathers a stream and everything it is known to read from or write to: what its class
	 * was {@see registerDecorator() registered} to wrap, what that wraps, and the object
	 * behind a handle opened by a stream wrapper written in PHP.  Each is there once,
	 * however many ways lead to it, so streams that wrap one another end.
	 * @param mixed $stream A {@see StreamInterface} or PHP stream resource.
	 * @throws \RuntimeException When a stream does not answer what it wraps.
	 * @return array<string, object|resource> The streams, resources and objects, by what
	 *   tells each from the others.  They are handed back and not only named, since the
	 *   number of an object is another's once it is gone.
	 */
	private static function streamsOf(mixed $stream): array
	{
		$found = [];
		$pending = [$stream];
		while ($pending !== []) {
			$stream = array_pop($pending);
			$isResource = self::isResource($stream);
			if (!$isResource && !is_object($stream)) {
				continue;
			}
			$name = $isResource ? 'resource ' . get_resource_id($stream) : 'object ' . spl_object_id($stream);
			if (isset($found[$name])) {
				continue;
			}
			$found[$name] = $stream;
			if ($isResource) {
				$pending[] = stream_get_meta_data($stream)['wrapper_data'] ?? null;
				continue;
			}
			if ($stream instanceof StreamInterface) {
				$pending[] = self::metadataOf($stream, 'wrapper_data');
			}
			foreach (self::$_decorators as $class => $wrapped) {
				if ($stream instanceof $class) {
					$inner = self::ask(static fn (): mixed => $wrapped($stream));
					array_push($pending, ...(is_array($inner) ? array_values($inner) : [$inner]));
				}
			}
		}
		return $found;
	}

	/**
	 * Names what a stream is, for {@see assertNotSource()}: each object and resource it is
	 * known to be on ({@see streamsOf()}), and the files those are on, now and when they
	 * were {@see noteSource() noted}.
	 * @param mixed $stream A {@see StreamInterface} or PHP stream resource.
	 * @throws \RuntimeException When a stream does not answer what it is.
	 * @return array<string, mixed> Its identities as the keys; two streams that share one
	 *   are one.
	 */
	private static function identities(mixed $stream): array
	{
		$ids = self::streamsOf($stream);
		foreach ($ids as $on) {
			if (self::isResource($on) || $on instanceof StreamInterface) {
				$files = [self::fileOf($on), $on instanceof StreamInterface ? self::$_sources[$on] ?? null : null];
				$ids += array_fill_keys(array_filter($files, is_string(...)), true);
			}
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
			self::ask(static function () use ($source): void {
				if ($source->isSeekable()) {
					$source->seek(0);
				}
			});
			return;
		}
		// Silenced: the answer is the failure, and it is given as the exception.
		if (self::isResource($source) && stream_get_meta_data($source)['seekable'] && !self::ask(static fn (): bool => @rewind($source))) {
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
	 * @throws \RuntimeException When the source cannot seek, ends before the range does, or
	 *   gives nothing {@see MaxEmptyReads} times running before that.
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
			if (!self::ask(static fn (): bool => $source->isSeekable())) {
				throw new \InvalidArgumentException('Copying a byte range requires a seekable source stream.');
			}
			self::ask(static fn () => $source->seek($offset));
		} elseif (self::isResource($source)) {
			if (self::ask(static fn (): int => @fseek($source, $offset)) !== 0) {   // a non-seekable resource (a pipe) also warns; the return value is enough
				throw new \RuntimeException(sprintf('The source stream cannot seek to offset %s.', $offset));
			}
		} else {
			throw new \InvalidArgumentException(sprintf('A copy source must be a seekable PSR-7 StreamInterface or PHP stream resource; \'%s\' given.', get_debug_type($source)));
		}
		$copied = 0;
		while ($copied < $length) {
			$take = min($chunkSize, $length - $copied);
			$chunk = self::readSome($source, $take);
			if ($chunk === '') {
				throw new \RuntimeException(sprintf('The source stream ended after %s of %s bytes.', $copied, $length));
			}
			self::writeAll($target, $chunk);
			$copied += strlen($chunk);
		}
		return $copied;
	}
}

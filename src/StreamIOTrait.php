<?php

/**
 * StreamIOTrait trait file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/php-image
 * @license https://github.com/belisoful/php-image/blob/master/LICENSE
 */

namespace Belisoful\Image;

use Belisoful\Image\Stream\StreamIO;
use Psr\Http\Message\StreamInterface;

/**
 * StreamIOTrait trait.
 *
 * Gives a composable metadata or container class PSR-7 stream and PHP resource IO:
 * {@see writeTo()} composes the object (via its `toBinary()`) into any writable
 * {@see StreamInterface} or stream resource, and {@see sourceBytes()} drains any
 * string, {@see StreamInterface}, or stream resource into bytes for the class's
 * parsing factories.  {@see readFile()} and {@see fileBytes()} read a whole file within
 * the {@see ImageFile::getMaxFileSize() file ceiling}, and {@see writeFile()} is what a
 * class's `save()` writes through, so a file is replaced whole or left alone.
 *
 * The library consumes streams rather than providing them: any PSR-7 implementation is
 * accepted, as is a raw PHP stream resource, which is read and written in place so the
 * caller's handle stays open and usable.  {@see \Belisoful\Image\Stream\StreamIO} holds
 * the one place that tells the two apart.
 *
 * ```php
 * $jpeg = JPEGImage::fromStream($psr7Stream);        // any PSR-7 stream in
 * $jpeg->writeTo(fopen('php://temp', 'w+b'));        // resource out
 * $exif->writeTo($psr7Stream);
 * ```
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
trait StreamIOTrait
{
	/**
	 * Composes the object and writes the bytes to a stream or stream resource,
	 * honoring partial writes.
	 * @param mixed $target A writable {@see StreamInterface} or PHP stream resource.
	 * @throws \InvalidArgumentException When the target is neither.
	 * @throws \RuntimeException When the target stops accepting bytes.
	 * @return int The number of bytes written.
	 */
	public function writeTo(mixed $target): int
	{
		return StreamIO::writeAll($target, (string) $this->toBinary());
	}

	/**
	 * Writes bytes to a file so that it holds the old content or the new and never part of
	 * one: they go to a temporary file beside the target, which is then renamed over it.
	 * The replacement keeps the target's permission bits, and a symbolic link is followed
	 * to the file it names rather than replaced.
	 *
	 * Whatever stops that leaves the original as it was and throws: a write that fails
	 * part-way (a full disk), a directory that will not take the temporary file (read-only),
	 * a rename that is refused (a file mounted on its own).  The bytes are never written
	 * over the file in place instead, because a write in place that fails has already
	 * destroyed what it was replacing; a caller who wants one all the same hands
	 * {@see writeTo()} a handle it opened itself.
	 *
	 * Only where there is no file to replace are the bytes written directly: a path with a
	 * stream-wrapper scheme other than `file://`, and a target that is not a regular file --
	 * a device, a pipe.
	 *
	 * What this does not do: the new file is not flushed to the disk before the rename, so
	 * a power failure just after can still lose it; and since it is a new file, the owner,
	 * any access-control list and any hard links of the old one do not carry over -- only
	 * the permission bits, and of those not the set-user-id, set-group-id and sticky bits.
	 * A file that does not allow writing is not replaced, though a rename would do it.  A link is followed wherever it leads, so a caller writing into a
	 * directory other people can write to checks for one itself.  The messages of the
	 * exceptions name the path as it was given.
	 * @param string $path The destination file path.
	 * @param string $bytes The bytes to write.
	 * @throws \RuntimeException When the file cannot be written, or cannot be replaced.
	 * @return int The number of bytes written.
	 */
	protected function writeFile(string $path, string $bytes): int
	{
		if (!static::isFilePath($path)) {
			throw new \RuntimeException(sprintf('Image file \'%s\' cannot be written.', $path));
		}
		if (stripos($path, 'file://') === 0) {
			$path = substr($path, 7);   // a file by its long name is replaced like any other
			if (stripos($path, 'localhost/') === 0) {
				$path = substr($path, 9);   // and so is one whose long name says which host: this one
			}
		}
		$target = str_contains($path, '://') ? null : self::replaceableFile($path);
		if ($target === null) {
			$written = @file_put_contents($path, $bytes);
			if ($written === false) {
				throw new \RuntimeException(sprintf('Image file \'%s\' cannot be written.', $path));
			}
			return $written;
		}
		if (is_file($target) && !is_writable($target)) {
			// Renaming a new file over it asks leave of the directory alone, and so would
			// replace a file that says it is not to be written to.
			throw new \RuntimeException(sprintf('Image file \'%s\' cannot be written: the file does not allow writing. It is left as it was.', $path));
		}
		// Named for nothing but chance, so a target whose own name is as long as a name may
		// be still has room for one beside it.
		$temp = dirname($target) . DIRECTORY_SEPARATOR . '.' . bin2hex(random_bytes(8)) . '.tmp';
		$handle = @fopen($temp, 'xb');
		if ($handle === false) {
			throw new \RuntimeException(sprintf('Image file \'%s\' cannot be written: its directory does not take the temporary file the new bytes go to first. A file already there is left as it was; to write over it in place, hand writeTo() an open handle.', $path));
		}
		// The permission bits go on before the bytes do.  Made with the process's defaults
		// and corrected afterwards, the new content of a private file stood readable to
		// others for as long as the write took.
		$mode = @fileperms($target);
		if ($mode !== false) {
			@chmod($temp, $mode & 0o777);
		}
		$written = false;
		try {
			$written = $this->writeHandle($handle, $bytes);
		} finally {
			fclose($handle);
			if ($written !== strlen($bytes)) {
				@unlink($temp);   // also when the write threw: nothing is left beside the file
			}
		}
		if ($written !== strlen($bytes)) {
			throw new \RuntimeException(sprintf('Image file \'%s\' cannot be written.', $path));
		}
		if (!@rename($temp, $target)) {
			@unlink($temp);
			throw new \RuntimeException(sprintf('Image file \'%s\' cannot be replaced: the new bytes could not be renamed over it. It is left as it was; to write over it in place, hand writeTo() an open handle.', $path));
		}
		return $written;
	}

	/**
	 * Resolves the file a path's bytes are to replace.
	 * @param string $path The destination file path.
	 * @return ?string The file to write beside and rename over -- a link followed to the
	 *   file it names, whether or not that file exists yet, and a path that names nothing
	 *   yet as it stands -- or null when the path is not a regular file to replace: a
	 *   device, a pipe, a directory, links that lead only to one another.
	 */
	private static function replaceableFile(string $path): ?string
	{
		$target = realpath($path);
		if ($target !== false) {
			return is_file($target) ? $target : null;
		}
		// It names nothing yet: itself, or, through links to nothing, the file they name.
		for ($hops = 0; $hops < 16 && is_link($path); $hops++) {   // as many as a system follows, about
			$next = (string) readlink($path);
			$path = str_starts_with($next, DIRECTORY_SEPARATOR) ? $next : dirname($path) . DIRECTORY_SEPARATOR . $next;
		}
		return is_link($path) ? null : $path;
	}

	/**
	 * Writes bytes to an open file.  A seam: a test overrides it to stand in for a disk
	 * that fills part-way through a write, which no test can arrange for real.
	 * @param resource $handle The open file.
	 * @param string $bytes The bytes to write.
	 * @return false|int The number of bytes written, or false on failure.
	 */
	protected function writeHandle($handle, string $bytes): false|int
	{
		return fwrite($handle, $bytes);
	}

	/**
	 * Drains a byte source: a string is returned as-is, and a {@see StreamInterface} or
	 * PHP stream resource is read from its current position to the end.
	 * @param mixed $source The string, stream, or stream resource.
	 * @param ?int $limit The most bytes to read from a stream, or null to read to its end.
	 *   A caller that must not hold more than a ceiling asks for one byte over it, and
	 *   getting that many is how it knows the source is longer.
	 * @throws \InvalidArgumentException When the source is none of those.
	 * @return string The bytes.
	 */
	protected static function sourceBytes(mixed $source, ?int $limit = null): string
	{
		return StreamIO::readAll($source, $limit);
	}

	/**
	 * Drains a byte source that is a whole file, within the
	 * {@see ImageFile::getMaxFileSize() file ceiling}: reading stops one byte past the
	 * ceiling, so a source longer than memory is refused instead of exhausting it.
	 * @param mixed $source The string, stream, or stream resource.
	 * @throws \InvalidArgumentException When the source is none of those.
	 * @throws \UnexpectedValueException When the source is longer than the ceiling.
	 * @return string The bytes.
	 */
	protected static function fileBytes(mixed $source): string
	{
		$ceiling = ImageFile::getMaxFileSize();
		$bytes = static::sourceBytes($source, $ceiling === null ? null : min($ceiling, PHP_INT_MAX - 1) + 1);
		ImageFile::assertFileSize(strlen($bytes));
		return $bytes;
	}

	/**
	 * Tells whether a path can name a file at all: it is not empty, and holds no NUL.
	 * PHP answers either with an error of another kind than a file that cannot be opened,
	 * so both are turned away before they are tried.
	 * @param string $path The path.
	 * @return bool Whether the path can be opened.
	 */
	protected static function isFilePath(string $path): bool
	{
		return $path !== '' && !str_contains($path, "\0");
	}

	/**
	 * Reads a file whole, within the {@see ImageFile::getMaxFileSize() file ceiling}.
	 * @param string $path The file path.
	 * @throws \RuntimeException When the file cannot be read.
	 * @throws \UnexpectedValueException When the file is longer than the ceiling.
	 * @return string The bytes.
	 */
	protected static function readFile(string $path): string
	{
		$handle = static::isFilePath($path) && !is_dir($path) ? @fopen($path, 'rb') : false;
		if ($handle === false) {
			throw new \RuntimeException(sprintf('Image file \'%s\' cannot be read.', $path));
		}
		try {
			return static::fileBytes($handle);
		} finally {
			fclose($handle);
		}
	}
}

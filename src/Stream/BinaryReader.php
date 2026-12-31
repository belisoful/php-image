<?php

/**
 * BinaryReader class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/php-image
 * @license https://github.com/belisoful/php-image/blob/master/LICENSE
 */

namespace Belisoful\Image\Stream;

use Psr\Http\Message\StreamInterface;

/**
 * BinaryReader class.
 *
 * A small typed reader over a *seekable* byte source that may be a PSR-7
 * {@see StreamInterface} or a raw PHP stream resource.  It exists for one job: the lazy
 * metadata scan ({@see \Belisoful\Image\TIFF\TIFFDocument::scanStream()},
 * {@see \Belisoful\Image\Meta\EXIF::scanStream()}), which walks a multi-gigabyte TIFF by
 * its offsets — seeking to each IFD and reading only the tag values — without ever
 * reading the strip data.  {@see \Belisoful\Image\Meta\IPTC} uses it to read a windowed
 * region of a source in place.
 *
 * It is a reader, not a stream: it has {@see seek()}/{@see tell()} because a scan is
 * offset-driven, and typed {@see readBytes()}/{@see readUInt16()}/{@see readUInt32()}
 * that a byte format needs, but none of the rest of a stream's surface (no write, close,
 * detach, metadata, contents, or size).  The source is read in place and never owned, so
 * the caller's handle stays open.  For whole-string reads and writes use the static
 * {@see StreamIO} helpers instead.
 *
 * ```php
 * $reader = new BinaryReader($stream);      // StreamInterface or resource
 * $reader->setBigEndian($reader->readBytes(2) === 'MM');
 * $magic = $reader->readUInt16();
 * ```
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class BinaryReader
{
	/** @var resource|StreamInterface The wrapped byte source. */
	private mixed $_source;

	/** @var bool Whether multi-byte reads decode most-significant byte first. */
	private bool $_bigEndian = false;

	/**
	 * @param mixed $source A {@see StreamInterface} or PHP stream resource.
	 * @throws \InvalidArgumentException When the source is neither.
	 */
	public function __construct(mixed $source)
	{
		if (!StreamIO::isResource($source) && !$source instanceof StreamInterface) {
			throw new \InvalidArgumentException(sprintf('A byte source must be a PSR-7 StreamInterface or a PHP stream resource; \'%s\' given.', get_debug_type($source)));
		}
		$this->_source = $source;
	}

	/**
	 * Returns the source the reader reads.
	 * @return resource|StreamInterface The stream or stream resource.
	 */
	public function getSource(): mixed
	{
		return $this->_source;
	}

	/**
	 * Sets the byte order used by the multi-byte reads.
	 * @param bool $value True to decode most-significant byte first.
	 */
	public function setBigEndian(bool $value): void
	{
		$this->_bigEndian = $value;
	}

	/**
	 * Indicates whether the source can be sought.
	 * @return bool True when seekable.
	 */
	public function isSeekable(): bool
	{
		if ($this->_source instanceof StreamInterface) {
			return StreamIO::ask(fn (): bool => $this->_source->isSeekable());
		}
		return (bool) stream_get_meta_data($this->_source)['seekable'];
	}

	/**
	 * Returns the size of the source, where it states one.  The answer is the source's
	 * own and is not checked here: {@see \Belisoful\Image\ImageFile::sourceEnd()} holds it
	 * to the bytes the source gives before anything is laid out by it.
	 * @return ?int The size in bytes, or null where the source does not know it.
	 */
	public function getSize(): ?int
	{
		if ($this->_source instanceof StreamInterface) {
			return StreamIO::ask(fn (): ?int => $this->_source->getSize());
		}
		// Silenced: a stream wrapper that does not answer for its size makes PHP warn, and
		// "no size" is the answer here.
		$stat = StreamIO::ask(fn (): array|false => @fstat($this->_source));
		return is_array($stat) ? $stat['size'] : null;
	}

	/**
	 * Returns the current position.
	 * @throws \RuntimeException When the position cannot be determined.
	 * @return int The byte position.
	 */
	public function tell(): int
	{
		if ($this->_source instanceof StreamInterface) {
			return StreamIO::ask(fn (): int => $this->_source->tell());
		}
		$pos = ftell($this->_source);
		if ($pos === false) {
			throw new \RuntimeException('Unable to determine stream position');
		}
		return $pos;
	}

	/**
	 * Seeks to a position.
	 * @param int $offset The byte offset.
	 * @param int $whence SEEK_SET, SEEK_CUR, or SEEK_END.
	 * @throws \RuntimeException When the seek fails.
	 */
	public function seek(int $offset, int $whence = SEEK_SET): void
	{
		if ($this->_source instanceof StreamInterface) {
			StreamIO::ask(fn () => $this->_source->seek($offset, $whence));
			return;
		}
		if (StreamIO::ask(fn (): int => @fseek($this->_source, $offset, $whence)) !== 0) {
			throw new \RuntimeException('Unable to seek to stream position ' . $offset);
		}
	}

	/**
	 * Reads exactly $length bytes, looping over short reads.  The read is made a piece at
	 * a time ({@see StreamIO::ReadSize}): asked for a length in one call, PHP allocates all of it
	 * before reading any, so a length taken from a file — two gigabytes, from a file of a
	 * hundred bytes — would exhaust the memory limit instead of meeting the end of the
	 * stream.
	 * @param int $length The number of bytes to read.
	 * @throws \RuntimeException When the source ends before $length bytes are read, or goes
	 *   on giving nothing without ending ({@see StreamIO::readSome()}).
	 * @return string The bytes read.
	 */
	public function readBytes(int $length): string
	{
		if ($length < 1) {
			return '';
		}
		$data = '';
		while (strlen($data) < $length) {
			$want = min($length - strlen($data), StreamIO::ReadSize);
			$chunk = StreamIO::readSome($this->_source, $want);   // nothing only at the end
			if ($chunk === '') {
				throw new \RuntimeException(sprintf('Unexpected end of stream: %s bytes were needed but only %s were read.', $length, strlen($data)));
			}
			$data .= $chunk;
		}
		return $data;
	}

	/**
	 * Reads up to a number of bytes from the current position: fewer where the source
	 * ends first, and none at its end.
	 * @param int $length The most bytes to read.
	 * @return string The bytes read.
	 */
	public function readUpTo(int $length): string
	{
		return StreamIO::readAll($this->_source, max(0, $length));
	}

	/**
	 * Reads an unsigned 16-bit integer in the configured byte order.
	 * @throws \RuntimeException When the source ends first.
	 * @return int The value.
	 */
	public function readUInt16(): int
	{
		return unpack($this->_bigEndian ? 'n' : 'v', $this->readBytes(2))[1];
	}

	/**
	 * Reads an unsigned 32-bit integer in the configured byte order.
	 * @throws \RuntimeException When the source ends first.
	 * @return int The value.
	 */
	public function readUInt32(): int
	{
		return unpack($this->_bigEndian ? 'N' : 'V', $this->readBytes(4))[1];
	}
}

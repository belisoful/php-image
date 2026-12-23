<?php

/**
 * Photoshop8BIM class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/php-image
 * @license https://github.com/belisoful/php-image/blob/master/LICENSE
 */

namespace Belisoful\Image;

use Belisoful\Image\Stream\StreamIO;

/**
 * Photoshop8BIM class.
 *
 * Decodes and encodes the Photoshop "8BIM" image-resource block that wraps IPTC data in
 * a JPEG APP13 segment.  {@see iptcDecode()} locates the IPTC resource (id 0x0404) within
 * a `Photoshop 3.0` block and narrows a string to just the IPTC payload, returning its
 * length; {@see iptcEncode()} wraps an IPTC payload back into an 8BIM block.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @see https://www.adobe.com/devnet-apps/photoshop/fileformatashtml/#50577409_34945 Official standard
 * @see https://exiftool.org/TagNames/Photoshop.html For basic tag information
 */
class Photoshop8BIM
{
	public const PHOTOSHOP_HEADER = 'Photoshop';

	public const PHOTOSHOP_8BIM_TYPE = '8BIM';

	public const IPTCData = 0x0404;
	public const EXIFInfo = 0x0422;

	/**
	 * Indicates whether the data begins with a Photoshop resource header.  A stream is
	 * left where it was, which takes one that seeks: the bytes looked at cannot be given
	 * back to a pipe or a socket, so such a stream is refused before anything is read
	 * from it.
	 * @param resource|string &$data The data to inspect (string or stream resource).
	 * @throws \InvalidArgumentException When the data is neither a string nor a stream,
	 *   or is a stream that does not seek.
	 * @throws \RuntimeException When the stream cannot be read.
	 * @return bool Whether the data is a Photoshop resource block.
	 */
	public static function isPhotoshop(mixed &$data): bool
	{
		if (empty($data)) {
			return false;
		}
		if (is_string($data)) {
			return strncmp($data, self::PHOTOSHOP_HEADER, strlen(self::PHOTOSHOP_HEADER)) === 0;
		}
		if (is_resource($data) && get_resource_type($data) === 'stream') {
			if (!self::isSeekable($data)) {
				throw new \InvalidArgumentException('Photoshop8BIM cannot look at the start of a stream that does not seek.');
			}
			$place = ftell($data);
			$id = self::readFully($data, strlen(self::PHOTOSHOP_HEADER));
			fseek($data, $place);
			return $id === self::PHOTOSHOP_HEADER;
		}
		throw new \InvalidArgumentException('Photoshop8BIM expects a string or a stream resource.');
	}

	/**
	 * Tells whether a stream can be put back where it was.
	 * @param resource $stream The stream.
	 * @return bool Whether the stream seeks.
	 */
	private static function isSeekable(mixed $stream): bool
	{
		return stream_get_meta_data($stream)['seekable'];
	}

	/**
	 * Reads bytes from a stream until there are as many as asked for or it ends.  A
	 * stream may hand back fewer than it is asked for and still hold more -- PHP's own
	 * read of a stream another wrapper serves returns after one read of that wrapper --
	 * so a single read was not the bytes there are, and a header split across two was
	 * taken for no header.
	 * @param resource $stream The stream.
	 * @param int $length The bytes wanted.
	 * @throws \RuntimeException When the stream is not open for reading, or goes on giving
	 *   nothing without ending ({@see StreamIO::readAll()}).
	 * @return string The bytes read: fewer only where the stream ended.
	 */
	private static function readFully(mixed $stream, int $length): string
	{
		return StreamIO::readAll($stream, $length);
	}

	/**
	 * Skips the bytes of a stream up to and past the next zero byte, as long as it comes
	 * within a number of bytes from a place.
	 * @param resource $stream The stream.
	 * @param int $from The place the bound is counted from.
	 * @param int $within The bytes from that place the zero must lie within.
	 * @return bool Whether the zero byte was found there.
	 */
	private static function skipPastZero(mixed $stream, int $from, int $within): bool
	{
		do {
			$byte = self::readFully($stream, 1);
		} while ($byte !== '' && $byte !== "\0" && (int) ftell($stream) - $from < $within);
		return $byte === "\0";
	}

	/**
	 * Puts a stream back where the reading of it began, where it can be: a stream that
	 * does not seek stays where the reading stopped, and is not asked to, since asking
	 * is a warning from PHP.
	 * @param resource $stream The stream.
	 * @param int $place The place the reading began at.
	 * @return false The answer of a reading that found no payload.
	 */
	private static function giveBack(mixed $stream, int $place): false
	{
		if (self::isSeekable($stream)) {
			fseek($stream, $place);
		}
		return false;
	}

	/**
	 * Builds the 8BIM header that precedes an IPTC payload of the given length.  The name
	 * of a resource is a Pascal string, its length in a byte before it, padded to an even
	 * length: written ended by a zero, as it once was here, no reader of the format found
	 * the payload after a name.
	 * @param int $length The IPTC payload length in bytes.
	 * @param string $name The resource name, of at most
	 *   {@see PhotoshopResource::MaxNameLength} bytes. Default '' (recommended for compatibility).
	 * @throws \InvalidArgumentException When the name is longer than a resource can state.
	 * @return string The 8BIM IPTC header.
	 */
	public static function iptcHeader(int $length, string $name = ''): string
	{
		if (strlen($name) > PhotoshopResource::MaxNameLength) {
			throw new \InvalidArgumentException(sprintf('A Photoshop resource name holds at most %d bytes, and this one holds %d.', PhotoshopResource::MaxNameLength, strlen($name)));
		}
		$str = "Photoshop 3.0\0" . self::PHOTOSHOP_8BIM_TYPE . pack('n', self::IPTCData) . chr(strlen($name)) . $name;
		if (strlen($str) & 1) {
			$str .= "\0";
		}
		return $str . pack('N', $length);
	}

	/**
	 * Wraps IPTC binary data in a Photoshop 8BIM resource block.
	 * @param string $data The IPTC data to wrap.
	 * @param string $name The resource name. Default ''.
	 * @throws \InvalidArgumentException When the name is longer than a resource can state.
	 * @return string The 8BIM-wrapped IPTC data.
	 */
	public static function iptcEncode(string $data, string $name = ''): string
	{
		return self::iptcHeader(strlen($data), $name) . $data;
	}

	/**
	 * Locates the IPTC resource within a Photoshop block.  For a string, it narrows the
	 * argument to the IPTC payload and returns the length; for a stream, it positions the
	 * cursor at the IPTC payload and returns the length.  A stream that holds no such
	 * payload is put back where it was, where it seeks; one that does not is left where
	 * the reading stopped.
	 * @param resource|string &$stream The Photoshop resource data (string or stream).
	 * @throws \InvalidArgumentException When the data is neither a string nor a stream.
	 * @throws \RuntimeException When the stream cannot be read.
	 * @return null|false|int The IPTC payload length, null when not a Photoshop block, or false on a malformed block.
	 */
	public static function iptcDecode(mixed &$stream): false|null|int
	{
		if (is_string($stream)) {
			return self::iptcDecodeString($stream);
		}
		if (is_resource($stream) && get_resource_type($stream) === 'stream') {
			return self::iptcDecodeStream($stream);
		}
		throw new \InvalidArgumentException('Photoshop8BIM expects a string or a stream resource.');
	}

	/**
	 * Narrows a Photoshop string to its IPTC payload and returns the payload length.
	 * @param string &$stream The Photoshop resource string, narrowed in place to the IPTC payload.
	 * @return null|false|int The payload length, null when not Photoshop, or false on a malformed block.
	 */
	private static function iptcDecodeString(string &$stream): false|null|int
	{
		if (strncmp($stream, self::PHOTOSHOP_HEADER, strlen(self::PHOTOSHOP_HEADER)) !== 0) {
			return null;
		}
		$pos = strpos($stream, pack('n', self::IPTCData));
		if ($pos === false || $pos > 20) {
			return false;
		}
		$pos += 2;
		// The name: a Pascal string, padded to an even length.
		if (!isset($stream[$pos])) {
			return false;
		}
		$pos += 1 + ord($stream[$pos]);
		$pos += $pos & 1;
		$d = substr($stream, $pos, 4);
		if (strlen($d) !== 4) {
			return false;
		}
		$length = unpack('N', $d)[1];
		$stream = substr($stream, $pos + 4, $length);
		return $length;
	}

	/**
	 * Positions a Photoshop stream at its IPTC payload and returns the payload length.
	 * Each part is read whole however few bytes a read of the stream hands back, and a
	 * stream that does not begin with the Photoshop header is no Photoshop block, as a
	 * string that does not is: taken for one, the bytes of any other block were read
	 * as a payload.
	 * @param resource $stream The Photoshop resource stream.
	 * @return null|false|int The payload length, null when not Photoshop, or false on a malformed block.
	 */
	private static function iptcDecodeStream(mixed $stream): false|null|int
	{
		$startPosition = (int) ftell($stream);
		if (self::readFully($stream, strlen(self::PHOTOSHOP_HEADER)) !== self::PHOTOSHOP_HEADER) {
			self::giveBack($stream, $startPosition);
			return null;
		}
		if (!self::skipPastZero($stream, $startPosition, 21)) {
			return self::giveBack($stream, $startPosition);
		}
		$type = self::readFully($stream, 4);
		if ($type !== self::PHOTOSHOP_8BIM_TYPE) {
			return self::giveBack($stream, $startPosition);
		}
		$tag = self::readFully($stream, 2);
		if (strlen($tag) !== 2 || unpack('n', $tag)[1] !== self::IPTCData) {
			return self::giveBack($stream, $startPosition);
		}
		$nameLength = self::readFully($stream, 1);
		if ($nameLength === '' || strlen(self::readFully($stream, ord($nameLength))) !== ord($nameLength)) {
			return self::giveBack($stream, $startPosition);
		}
		if (((int) ftell($stream) - $startPosition) & 1) {
			if (strlen(self::readFully($stream, 1)) !== 1) {
				return self::giveBack($stream, $startPosition);
			}
		}
		$size = self::readFully($stream, 4);
		if (strlen($size) !== 4) {
			return self::giveBack($stream, $startPosition);
		}
		return unpack('N', $size)[1];
	}
}

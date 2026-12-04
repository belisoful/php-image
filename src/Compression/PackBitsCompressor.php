<?php

/**
 * PackBitsCompressor class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/php-image
 * @license https://github.com/belisoful/php-image/blob/master/LICENSE
 */

namespace Belisoful\Image\Compression;

/**
 * PackBitsCompressor class.
 *
 * Implements the PackBits run-length codec used by Apple MacPaint and TIFF.  The
 * stream is a sequence of packets, each a one-byte header followed by data:
 *
 * | Header n   | Meaning                                              |
 * |------------|------------------------------------------------------|
 * | 0..127     | The next n+1 bytes are literal.                      |
 * | 129..255   | The next single byte repeats 257-n times (2..128).   |
 * | 128        | No-op (skipped).                                     |
 *
 * The algorithm lives in the incremental {@see PackBitsEncoder}/{@see PackBitsDecoder}
 * engines; {@see encoder()}/{@see decoder()} return a fresh context (like PHP's
 * {@see deflate_init()}/{@see inflate_init()}), and the whole-string {@see compress()}/
 * {@see decompress()} drive one to completion.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class PackBitsCompressor implements CompressorInterface
{
	/** @var int The maximum literal or repeat run length in one packet. */
	public const MaxRun = 128;

	/**
	 * Returns a fresh incremental encoder context (like {@see deflate_init()}).
	 * @return PackBitsEncoder The encoder engine.
	 */
	public static function encoder(): PackBitsEncoder
	{
		return new PackBitsEncoder();
	}

	/**
	 * Returns a fresh incremental decoder context (like {@see inflate_init()}).
	 * @param ?int $maxLength The most bytes to decode; null for no limit. Default null.
	 * @return PackBitsDecoder The decoder engine.
	 */
	public static function decoder(?int $maxLength = null): PackBitsDecoder
	{
		return new PackBitsDecoder($maxLength);
	}

	/**
	 * Compresses a byte string with PackBits run-length encoding.
	 * @param string $data The raw bytes.
	 * @return string The PackBits-encoded bytes.
	 */
	public static function compress(string $data): string
	{
		$encoder = new PackBitsEncoder();
		return $encoder->add($data) . $encoder->finish();
	}

	/**
	 * Decompresses a PackBits byte string.  A truncated final literal packet still yields
	 * the literal bytes it carries; a truncated repeat packet (no run byte) yields nothing.
	 * RLE carries no end marker, so this tolerance matches the format.
	 * @param string $data The PackBits-encoded bytes.
	 * @param ?int $maxLength The most bytes to decode, for a caller whose format states how
	 *   long the data is: decoding stops there, so data that would decode to more is cut
	 *   off instead of held.  Null for no limit. Default null.
	 * @return string The decoded bytes.
	 */
	public static function decompress(string $data, ?int $maxLength = null): string
	{
		$decoder = new PackBitsDecoder($maxLength);
		return $decoder->add($data) . $decoder->finish();
	}

	/**
	 * Measures how much of PackBits data the decoding of a length uses: the packets up to
	 * the one that completes it.  What lies past them is not read by {@see decompress()}
	 * given that length, and is no part of what the data decodes to.
	 * @param string $data The PackBits-encoded bytes.
	 * @param int $length The bytes the data is to decode to.
	 * @return int The number of leading bytes that are used: all of them where the data
	 *   ends before the length does.
	 */
	public static function measure(string $data, int $length): int
	{
		$at = 0;
		$size = strlen($data);
		for ($decoded = 0; $at < $size && $decoded < $length;) {
			$header = ord($data[$at]);
			if ($header === 128) {
				$at++;   // the header that stands for nothing
			} elseif ($header < 128) {
				$decoded += $header + 1;
				$at += $header + 2;
			} else {
				$decoded += 257 - $header;
				$at += 2;
			}
		}
		return min($at, $size);   // a last packet cut short is used as far as it goes
	}
}

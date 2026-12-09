<?php

/**
 * CompressorInterface interface file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/php-image
 * @license https://github.com/belisoful/php-image/blob/master/LICENSE
 */

namespace Belisoful\Image\Compression;

/**
 * CompressorInterface interface.
 *
 * A whole-string compression codec: {@see compress()} encodes a byte string and
 * {@see decompress()} restores it.  Implementing it lets a caller select a compression
 * codec without binding to one algorithm, whether hand-written (LZW, run-length) or an
 * extension-gated wrapper (zstd, brotli).  An implementation may accept additional
 * optional parameters (a compression level, a format-specific setting) after the data.
 *
 * A codec that transforms incrementally, without holding the whole string, exposes a
 * {@see StreamCodec} context (an {@see LZWEncoder}, a {@see PackBitsDecoder}, ...); the
 * two are companion forms of the same algorithm, one whole-string and one streaming.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
interface CompressorInterface
{
	/**
	 * Compresses a byte string.
	 * @param string $data The raw bytes.
	 * @return string The encoded bytes.
	 */
	public static function compress(string $data): string;

	/**
	 * Decompresses a byte string produced by {@see compress()}.  A positive $maxLength
	 * bounds the result: data that decodes to more throws \UnexpectedValueException, so
	 * data from an untrusted source cannot expand without limit.  An implementation that
	 * decodes incrementally stops once the output passes the maximum.  Its own optional
	 * parameters follow this one.
	 * @param string $data The encoded bytes.
	 * @param int $maxLength The largest decoded length in bytes, or 0 or less for no limit.
	 * @throws \UnexpectedValueException When the decoded data is longer than $maxLength.
	 * @return string The decoded bytes.
	 */
	public static function decompress(string $data, int $maxLength = 0): string;
}

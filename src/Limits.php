<?php

/**
 * Limits class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/php-image
 * @license https://github.com/belisoful/php-image/blob/master/LICENSE
 */

namespace Belisoful\Image;

/**
 * Limits class.
 *
 * What the library may use for one application: the {@see getMemoryBudget() memory budget},
 * the ceilings on untrusted input that are sized from it, and the graphics library that
 * pictures are drawn with.  A process has one of these, and that is all most need: the
 * setters of {@see ImageFile}, {@see ImageGraphics} and {@see PNGImage} change it.
 *
 * A host that runs several applications in one process, or goes through several files in
 * turns, makes one for each and answers which applies now
 * ({@see ImageFile::setLimitsResolver()}).  Those setters then change the one that applies,
 * and never another's.
 *
 * ```php
 * $limits = new Limits();
 * $limits->setMemoryBudget('10%');
 * $limits->setMaxFileSize(16 << 20);
 * ```
 *
 * A ceiling that is not set follows the budget, and the budget follows PHP's
 * `memory_limit` until it is set.  What each ceiling is for, and how it was measured, is
 * said where it is applied: {@see ImageFile::getMemoryBudget()} is the place to begin.
 *
 * A copy (`clone`) is a set of its own.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class Limits
{
	/** @var ?string The `memory_limit` setting {@see $_limitBytes} was read from. */
	private static ?string $_limitText = null;

	/** @var ?int That setting in bytes, or null when it states no limit. */
	private static ?int $_limitBytes = null;

	/**
	 * @var float|int The memory budget: a number of bytes as an integer, or a share of
	 *   PHP's `memory_limit` as a fraction.
	 */
	private float|int $_budget = ImageFile::DefaultBudgetShare;

	/** @var int What a share of the memory limit is taken of the limit less. */
	private int $_reserve = ImageFile::BudgetReserve;

	/** @var ?int The part ceiling, or null for the budget's. */
	private ?int $_maxParts = null;

	/** @var ?int The file ceiling, or null for the budget's. */
	private ?int $_maxFileSize = null;

	/** @var ?int The inflation ceiling, or null for the budget's. */
	private ?int $_maxInflatedSize = null;

	/** @var ?int The pixel ceiling, or null for the budget's. */
	private ?int $_maxPixels = null;

	/** @var ?int The ceiling on a picture a graphics library decodes, or null for the budget's. */
	private ?int $_maxDecodedPixels = null;

	/** @var ?string The graphics library chosen, or null to have one selected. */
	private ?string $_graphicsMode = null;

	/**
	 * Returns the {@see ImageFile::getMemoryBudget() memory budget}.
	 * @return ?int The budget in bytes, or null when there is none.
	 */
	public function getMemoryBudget(): ?int
	{
		if (is_int($this->_budget)) {
			return $this->_budget;
		}
		$limit = self::memoryLimit();
		return $limit === null ? null : (int) (max(0, $limit - $this->_reserve) * $this->_budget);
	}

	/**
	 * Sets the memory budget, and with it every ceiling that has not been set on its own.
	 * @param null|int|string $budget The budget as a number of bytes, as a size in PHP's
	 *   own shorthand (`'512K'`, `'256M'`, `'1G'`), or as a share of PHP's `memory_limit`
	 *   (`'25%'`, which is no budget when the process has no limit); null restores the
	 *   default, {@see ImageFile::DefaultBudgetShare half} the limit.
	 * @throws \InvalidArgumentException When the budget is negative, over 100%, or not one
	 *   of those forms.
	 */
	public function setMemoryBudget(null|int|string $budget): void
	{
		$value = match (true) {
			$budget === null => ImageFile::DefaultBudgetShare,
			is_int($budget) => $budget,
			default => self::parseBudget($budget),
		};
		if ($value === null || $value < 0 || (is_float($value) && $value > 1)) {
			throw new \InvalidArgumentException(sprintf('Memory budget \'%s\' is not a number of bytes, a size such as \'256M\', or a share of the memory limit up to \'100%%\'.', $budget));
		}
		$this->_budget = $value;
	}

	/**
	 * Returns the reserve: how much of the memory limit is held before a file is read and
	 * while one is, which a budget that is a share of the limit is not taken of.
	 * @return int The bytes: {@see ImageFile::BudgetReserve} unless another is set.
	 */
	public function getReserve(): int
	{
		return $this->_reserve;
	}

	/**
	 * Sets the reserve.  A host whose framework holds more than PHP and this library do
	 * says how much that is, all of it together.
	 * @param ?int $bytes The bytes, from zero up, or null for {@see ImageFile::BudgetReserve}.
	 * @throws \InvalidArgumentException When it is negative: added to the limit, it was
	 *   memory the process does not have.
	 */
	public function setReserve(?int $bytes): void
	{
		if ($bytes !== null && $bytes < 0) {
			throw new \InvalidArgumentException(sprintf('The memory reserve, %d, must be a number of bytes from zero up, or null for the library\'s own.', $bytes));
		}
		$this->_reserve = $bytes ?? ImageFile::BudgetReserve;
	}

	/**
	 * Returns the {@see ImageFile::getMaxParts() part ceiling}.
	 * @return int The ceiling, in parts.
	 */
	public function getMaxParts(): int
	{
		return $this->_maxParts ?? $this->getBudgetCeiling(ImageFile::BudgetBytesPerPart) ?? ImageFile::DefaultMaxParts;
	}

	/**
	 * Sets the part ceiling.
	 * @param ?int $parts The ceiling in parts, from zero up, or null for the budget's.
	 * @throws \InvalidArgumentException When the ceiling is negative.
	 */
	public function setMaxParts(?int $parts): void
	{
		ImageFile::assertCeiling($parts, 'part');
		$this->_maxParts = $parts;
	}

	/**
	 * Returns the {@see ImageFile::getMaxFileSize() file ceiling}.
	 * @return ?int The ceiling in bytes, or null when there is none.
	 */
	public function getMaxFileSize(): ?int
	{
		return $this->_maxFileSize ?? $this->getBudgetCeiling(ImageFile::BudgetBytesPerFileByte);
	}

	/**
	 * Sets the file ceiling.
	 * @param ?int $bytes The ceiling in bytes, from zero up, or null for the budget's.
	 * @throws \InvalidArgumentException When the ceiling is negative.
	 */
	public function setMaxFileSize(?int $bytes): void
	{
		ImageFile::assertCeiling($bytes, 'file');
		$this->_maxFileSize = $bytes;
	}

	/**
	 * Returns the {@see PNGImage::getMaxInflatedSize() inflation ceiling}.
	 * @param ?int $own The ceiling a class states for itself, which holds unless one is
	 *   set here, or null for the budget's.
	 * @return int The ceiling in bytes.
	 */
	public function getMaxInflatedSize(?int $own = null): int
	{
		return $this->_maxInflatedSize ?? $own ?? $this->getBudgetCeiling(ImageFile::BudgetBytesPerInflatedByte) ?? PNGImage::MaxInflatedSize;
	}

	/**
	 * Sets the inflation ceiling.
	 * @param ?int $bytes The ceiling in bytes, from zero up, or null for the budget's.
	 * @throws \InvalidArgumentException When the ceiling is negative.
	 */
	public function setMaxInflatedSize(?int $bytes): void
	{
		ImageFile::assertCeiling($bytes, 'inflation');
		$this->_maxInflatedSize = $bytes;
	}

	/**
	 * Returns the {@see ImageGraphics::getMaxPixels() pixel ceiling}.
	 * @return int The ceiling in pixels.
	 */
	public function getMaxPixels(): int
	{
		return $this->_maxPixels ?? $this->getBudgetCeiling(ImageFile::BudgetBytesPerPixel) ?? ImageGraphics::DefaultMaxPixels;
	}

	/**
	 * Sets the pixel ceiling.
	 * @param ?int $pixels The ceiling in pixels, from zero up, or null for the budget's.
	 * @throws \InvalidArgumentException When the ceiling is negative.
	 */
	public function setMaxPixels(?int $pixels): void
	{
		ImageFile::assertCeiling($pixels, 'pixel');
		$this->_maxPixels = $pixels;
	}

	/**
	 * Returns the {@see ImageGraphics::getMaxDecodedPixels() ceiling on a picture a graphics
	 * library decodes}.
	 * @param int $bytesPerPixel The bytes each pixel takes to decode. Default four.
	 * @return int The ceiling in pixels.
	 */
	public function getMaxDecodedPixels(int $bytesPerPixel = ImageFile::BudgetBytesPerDecodedPixel): int
	{
		$held = $this->getBudgetCeiling(ImageFile::BudgetBytesPerDecodedPixel);
		return $this->_maxDecodedPixels
			?? ($held === null ? ImageGraphics::DefaultMaxPixels : min($held, intdiv((int) $this->getDecodingBudget(), max(1, $bytesPerPixel))));
	}

	/**
	 * Sets the ceiling on a picture a graphics library decodes.
	 * @param ?int $pixels The ceiling in pixels, from zero up, or null for the budget's.
	 * @throws \InvalidArgumentException When the ceiling is negative.
	 */
	public function setMaxDecodedPixels(?int $pixels): void
	{
		ImageFile::assertCeiling($pixels, 'decoded pixel');
		$this->_maxDecodedPixels = $pixels;
	}

	/**
	 * Tells whether a picture may be given to a graphics library to decode
	 * ({@see ImageGraphics::assertDecodedPixelCount()}).
	 * @param int $pixels The pixels it states.
	 * @param int $bytesPerPixel The bytes each takes to decode.
	 * @param int $beside The bytes decoding takes beside them.
	 * @param int $encoded The length of the encoded bytes.
	 * @return bool Whether it may.
	 */
	public function allowsDecoding(int $pixels, int $bytesPerPixel, int $beside, int $encoded): bool
	{
		$ceiling = $this->getMaxDecodedPixels($bytesPerPixel);
		$room = $this->_maxDecodedPixels === null ? $this->getDecodingBudget($encoded) : null;
		return $pixels <= $ceiling && ($room === null ? intdiv($beside, $bytesPerPixel) <= $ceiling : $pixels * $bytesPerPixel + $beside <= $room);
	}

	/**
	 * Returns the graphics library chosen.
	 * @return ?string An {@see ImageGraphicsMode} name, or null where one is selected by
	 *   what is loaded ({@see ImageGraphics::getDefaultMode()}).
	 */
	public function getGraphicsMode(): ?string
	{
		return $this->_graphicsMode;
	}

	/**
	 * Chooses the graphics library.  Whether it is loaded is asked when it is used.
	 * @param ?string $mode An {@see ImageGraphicsMode} name, or null to have one selected.
	 * @throws \InvalidArgumentException When the name is not a graphics library.
	 */
	public function setGraphicsMode(?string $mode): void
	{
		if (!in_array($mode, [null, ImageGraphicsMode::GD, ImageGraphicsMode::Imagick], true)) {
			throw new \InvalidArgumentException(sprintf('\'%s\' is not a supported graphics library; use \'GD\' or \'Imagick\'.', $mode));
		}
		$this->_graphicsMode = $mode;
	}

	/**
	 * Returns what a ceiling is under the {@see getMemoryBudget() memory budget}.
	 * @param int $bytesPerUnit The bytes of budget that allow one of what the ceiling counts;
	 *   a number under one is taken as one.
	 * @return ?int The ceiling, or null when there is no budget.
	 */
	public function getBudgetCeiling(int $bytesPerUnit): ?int
	{
		$budget = $this->getMemoryBudget();
		return $budget === null ? null : intdiv($budget, max(1, $bytesPerUnit));
	}

	/**
	 * Returns the memory that decoding one picture may take as a whole
	 * ({@see ImageFile::getDecodingBudget()}).
	 * @param int $encoded The length of the encoded bytes. Default none.
	 * @return ?int The memory in bytes, or null when there is no budget.
	 */
	public function getDecodingBudget(int $encoded = 0): ?int
	{
		$budget = $this->getMemoryBudget();
		if ($budget === null) {
			return null;
		}
		$limit = self::memoryLimit();
		$room = $limit === null ? 2 * $budget : min(2 * $budget, max($budget, $limit - $this->_reserve));
		return (int) max(0, min(PHP_INT_MAX >> 1, ImageFile::DecodingBudgetShare * $budget, $room - ImageFile::DecodingBytesPerEncodedByte * $encoded));
	}

	/**
	 * Returns how many parts data may hold that is held at a given length
	 * ({@see ImageFile::getPartAllowance()}).
	 * @param int $bytes The bytes held that the parts are counted in; zero when unknown.
	 * @param ?int $length The length of the source, where a lazy reader holds less than
	 *   all of it.  Null for the bytes held.
	 * @return int The parts allowed.
	 */
	public function getPartAllowance(int $bytes = 0, ?int $length = null): int
	{
		// A length under zero is no length: taken as none, it cannot carry the sums below
		// past what an integer holds.
		$bytes = max(0, $bytes);
		$length = $length === null ? null : max(0, $length);
		$budget = $this->_maxParts === null ? $this->getMemoryBudget() : null;
		if ($budget === null) {
			// Added without overflow: a ceiling set to the largest integer, which is how a
			// caller says there is none, plus the allowance for the length is no integer.
			$extra = intdiv($length ?? $bytes, ImageFile::BytesPerExtraPart);
			$ceiling = $this->getMaxParts();
			return $ceiling > PHP_INT_MAX - $extra ? PHP_INT_MAX : $ceiling + $extra;
		}
		if ($this->_maxFileSize !== null) {
			$bytes = 0;
		}
		// Compared by division, so that a length no budget could pay for cannot overflow.
		$paid = intdiv($budget, ImageFile::BudgetBytesPerFileByte);
		return $bytes >= $paid ? 0 : intdiv($budget - $bytes * ImageFile::BudgetBytesPerFileByte, ImageFile::BudgetBytesPerPart);
	}

	/**
	 * Indicates whether the budget has room for what it costs to open part of the data
	 * held, beside the bytes it is held in ({@see ImageFile::allowsCost()}).
	 * @param int $cost The bytes of the budget the opening takes.
	 * @param int $bytes The bytes held that it is opened out of; zero when unknown.
	 * @return bool Whether there is room.
	 */
	public function allowsCost(int $cost, int $bytes = 0): bool
	{
		$budget = $this->getMemoryBudget();
		if ($budget === null) {
			return true;
		}
		if ($this->_maxFileSize !== null) {
			$bytes = 0;
		}
		// Compared by division, so that a length no budget could pay for cannot overflow.
		return $bytes <= intdiv($budget, ImageFile::BudgetBytesPerFileByte) && $cost <= $budget - $bytes * ImageFile::BudgetBytesPerFileByte;
	}

	/**
	 * Reads a budget written as text.
	 * @param string $text A share (`'25%'`) or a size (`'256M'`).
	 * @return null|float|int The share as a fraction, the size in bytes, or null when the
	 *   text is neither.
	 */
	private static function parseBudget(string $text): null|float|int
	{
		if (preg_match('/^[\x09-\x0D\x20]*(\d+(?:\.\d+)?)[\x09-\x0D\x20]*%[\x09-\x0D\x20]*$/', $text, $match) === 1) {
			return (float) $match[1] / 100;
		}
		return self::parseSize($text);
	}

	/**
	 * Reads a size in the shorthand PHP's own settings use: a whole number of bytes,
	 * optionally followed by `K`, `M` or `G` for the powers of 1024.
	 * @param string $text The size.
	 * @return ?int The bytes, or null when the text is not a size -- which is what `-1`,
	 *   PHP's way of stating no limit, reads as.
	 */
	private static function parseSize(string $text): ?int
	{
		if (preg_match('/^[\x09-\x0D\x20]*(\d+)[\x09-\x0D\x20]*([KMG]?)[\x09-\x0D\x20]*$/i', $text, $match) !== 1) {
			return null;
		}
		$unit = 1 << ['' => 0, 'K' => 10, 'M' => 20, 'G' => 30][strtoupper($match[2])];
		// More than an integer holds is simply as much as one holds.
		return min((int) $match[1], intdiv(PHP_INT_MAX, $unit)) * $unit;
	}

	/**
	 * Returns PHP's `memory_limit`, parsed once for each value the setting takes, and by
	 * PHP's own reading of it: a sign, hexadecimal, octal and binary numbers and a fraction
	 * are all spellings PHP runs under, and a reading of its own that took any of them for
	 * no limit left this library with no ceiling in a process that had one.
	 * @return ?int The limit in bytes, or null when the process has none, which is `-1`
	 *   and nothing else: a setting PHP makes nothing of is a limit of nothing, so that
	 *   what is not understood refuses files instead of allowing every one.
	 */
	private static function memoryLimit(): ?int
	{
		$text = (string) ini_get('memory_limit');
		if ($text !== self::$_limitText) {
			self::$_limitText = $text;
			// Silenced: what PHP reads with a second thought it reads with a warning.
			$bytes = @ini_parse_quantity($text);
			self::$_limitBytes = $bytes === -1 ? null : max(0, $bytes);
		}
		return self::$_limitBytes;
	}
}

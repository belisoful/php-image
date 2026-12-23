<?php

/**
 * GIFFrame class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/php-image
 * @license https://github.com/belisoful/php-image/blob/master/LICENSE
 */

namespace Belisoful\Image\GIF;

use Belisoful\Image\Compression\GIFLZWCompressor;
use Belisoful\Image\ImageFile;
use Belisoful\Image\ImageGraphics;
use Belisoful\Image\Stream\SourceRange;

/**
 * GIFFrame class.
 *
 * One GIF image: the Image Descriptor (position, size, interlace flag, and an optional
 * Local Color Table), the LZW-compressed pixel indexes, and the Graphic Control
 * Extension that precedes it — the delay, the disposal method, the user-input flag, and
 * the transparent color index.
 *
 * A frame is an *authored* frame, not a composited one: {@see getLeft()}/{@see getTop()}
 * and {@see getWidth()}/{@see getHeight()} are the sub-rectangle the file actually
 * stores, which is usually smaller than the logical screen.  Nothing is coalesced, so a
 * parse/compose cycle reproduces the frame byte for byte -- the bits of its descriptor
 * that say nothing ({@see getDescriptorSpare()}), a graphic control written in a form of
 * its writer's own ({@see getGraphicControlSubBlocks()}) and the extensions that stood
 * between that control and the image ({@see getGraphicControlAnchor()}) included.
 *
 * {@see getPixels()} decodes the LZW data into one palette-index byte per pixel,
 * undoing the four-pass interlace when the frame is interlaced; {@see setPixels()}
 * re-interlaces and re-encodes.  {@see getImage()} renders the frame against a palette
 * through {@see ImageGraphics}, and {@see setImage()} quantizes an image back into a
 * local color table and pixel indexes.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class GIFFrame
{
	/**
	 * @var class-string<ImageGraphics> The graphics facade this class draws through.
	 *   A subclass names its own here to have that used instead.
	 */
	public const GraphicsClass = ImageGraphics::class;

	/** @var int No disposal method is specified. */
	public const DisposalUnspecified = 0;

	/** @var int The frame is left in place. */
	public const DisposalNone = 1;

	/** @var int The frame area is restored to the background color. */
	public const DisposalRestoreBackground = 2;

	/** @var int The frame area is restored to what preceded it. */
	public const DisposalRestorePrevious = 3;

	/** @var int The maximum bytes one data sub-block holds. */
	public const MaxSubBlock = 255;

	/** The most bytes of a deferred frame's data taken from its source in one piece. */
	protected const ReadPiece = 0x10000;

	/** @var int The frame's left position on the logical screen. */
	private int $_left = 0;

	/** @var int The frame's top position on the logical screen. */
	private int $_top = 0;

	/** @var int The frame width in pixels. */
	private int $_width = 0;

	/** @var int The frame height in pixels. */
	private int $_height = 0;

	/** @var bool Whether the rows are stored in the four-pass interlace order. */
	private bool $_interlaced = false;

	/** @var bool Whether the local color table is sorted by importance. */
	private bool $_sorted = false;

	/** @var ?string The local color table as RGB triplets, or null when absent. */
	private ?string $_localColorTable = null;

	/**
	 * @var int The bits of the descriptor's packed field that say nothing: the two that
	 *   are reserved, and the three that size a local color table while there is none.
	 */
	private int $_descriptorSpare = 0;

	/** @var int The LZW minimum code size. */
	private int $_minCodeSize = 8;

	/**
	 * @var ?array{0: ?int, 1: string, 2: int, 3: int, 4: string, 5: bool} Where the picture ends in
	 *   the image data and the indexes it uses ({@see GIFLZWCompressor::measure()}), once it
	 *   has been looked for.  The indexes are held as a byte each, so what a frame holds of
	 *   them is never more than its data: as a list of numbers they were eight kilobytes a
	 *   frame, and 14,000 frames in 2 MB were more than a memory limit of 128M.
	 */
	private ?array $_dataEnd = null;

	/** @var array<int, string> The LZW data sub-blocks, in the framing they were read with. */
	private array $_dataSubBlocks = [];

	/** @var ?SourceRange The deferred raw image-data run (framed sub-blocks + terminator), or null when loaded. */
	private ?SourceRange $_dataRange = null;

	/** @var bool Whether a Graphic Control Extension precedes the frame. */
	private bool $_hasGraphicControl = false;

	/** @var int The disposal method. */
	private int $_disposalMethod = self::DisposalUnspecified;

	/** @var bool Whether the frame waits for user input. */
	private bool $_userInput = false;

	/** @var int The delay before the next frame, in hundredths of a second. */
	private int $_delayTime = 0;

	/** @var ?int The transparent color index, or null when the frame is opaque. */
	private ?int $_transparentIndex = null;

	/** @var int The Graphic Control Extension's three reserved bits, preserved as read. */
	private int $_graphicControlReserved = 0;

	/**
	 * @var ?array<int, string> The sub-blocks the Graphic Control Extension was read as,
	 *   or null for one that is written the format's way.
	 */
	private ?array $_graphicControlSubBlocks = null;

	/** @var ?GIFExtension The extension block before the image that the Graphic Control Extension is written ahead of; null for directly before the image. */
	private ?GIFExtension $_graphicControlAnchor = null;

	//
	// ─── Geometry ────────────────────────────────────────────────────────────
	//

	/** @return int The frame's left position on the logical screen. */
	public function getLeft(): int
	{
		return $this->_left;
	}

	/**
	 * @param int $value The frame's left position (0-65535).
	 * @throws \InvalidArgumentException When the position does not fit its two bytes.
	 */
	public function setLeft(int $value): void
	{
		static::assertFieldRange('frame left position', $value, 0xFFFF);
		$this->_left = $value;
	}

	/** @return int The frame's top position on the logical screen. */
	public function getTop(): int
	{
		return $this->_top;
	}

	/**
	 * @param int $value The frame's top position (0-65535).
	 * @throws \InvalidArgumentException When the position does not fit its two bytes.
	 */
	public function setTop(int $value): void
	{
		static::assertFieldRange('frame top position', $value, 0xFFFF);
		$this->_top = $value;
	}

	/** @return int The frame width in pixels. */
	public function getWidth(): int
	{
		return $this->_width;
	}

	/**
	 * @param int $value The frame width in pixels (0-65535).
	 * @throws \InvalidArgumentException When the width does not fit its two bytes.
	 */
	public function setWidth(int $value): void
	{
		static::assertFieldRange('frame width', $value, 0xFFFF);
		$this->_width = $value;
		$this->_dataEnd = null;
	}

	/** @return int The frame height in pixels. */
	public function getHeight(): int
	{
		return $this->_height;
	}

	/**
	 * @param int $value The frame height in pixels (0-65535).
	 * @throws \InvalidArgumentException When the height does not fit its two bytes.
	 */
	public function setHeight(int $value): void
	{
		static::assertFieldRange('frame height', $value, 0xFFFF);
		$this->_height = $value;
		$this->_dataEnd = null;
	}

	/** @return bool Whether the rows are interlaced. */
	public function getInterlaced(): bool
	{
		return $this->_interlaced;
	}

	/**
	 * Sets the interlace flag.  The stored rows are re-ordered to match, so the pixels
	 * {@see getPixels()} reports are unchanged.
	 * @param bool $value Whether the rows are interlaced.
	 */
	public function setInterlaced(bool $value): void
	{
		if ($value === $this->_interlaced) {
			return;
		}
		// Data left in its source by a lazy read is the frame's as much as data in hand.
		$pixels = $this->_dataSubBlocks === [] && $this->_dataRange === null ? null : $this->getPixels();
		$this->_interlaced = $value;
		if ($pixels !== null) {
			$this->setPixels($pixels);
		}
	}

	/** @return bool Whether the local color table is sorted by importance. */
	public function getSorted(): bool
	{
		return $this->_sorted;
	}

	/** @param bool $value Whether the local color table is sorted. */
	public function setSorted(bool $value): void
	{
		$this->_sorted = $value;
	}

	/**
	 * Returns the bits of the descriptor's packed field that say nothing of the frame: the
	 * two the format reserves (0x18), and the three that give the size of a local color
	 * table (0x07), which are written as they were read only while the frame has no table
	 * of its own.  They are kept so that a frame is written as the bytes it was read from.
	 * @return int The five bits, in the places they have in the packed field.
	 */
	public function getDescriptorSpare(): int
	{
		return $this->_descriptorSpare;
	}

	/**
	 * @param int $value The reserved bits (0x18) and the size bits of a table that is not there (0x07).
	 * @throws \InvalidArgumentException When the value sets a bit outside those five.
	 */
	public function setDescriptorSpare(int $value): void
	{
		static::assertFieldRange('descriptor spare bits', $value, 0x1F);
		$this->_descriptorSpare = $value;
	}

	//
	// ─── Local color table ───────────────────────────────────────────────────
	//

	/**
	 * Returns the local color table.
	 * @return ?string The table as RGB triplets, or null when the frame uses the global one.
	 */
	public function getLocalColorTable(): ?string
	{
		return $this->_localColorTable;
	}

	/**
	 * Sets (or clears, when null) the local color table.  The table is padded to the
	 * next power-of-two entry count the format can express.
	 * @param ?string $value The table as RGB triplets, or null to use the global table.
	 * @throws \InvalidArgumentException When the table is not whole RGB triplets, or holds
	 *   no color or more than 256 colors.
	 */
	public function setLocalColorTable(?string $value): void
	{
		$this->_localColorTable = $value === null ? null : static::normalizeColorTable($value);
	}

	/**
	 * Indicates whether the frame carries its own color table.
	 * @return bool Whether a local color table is present.
	 */
	public function getHasLocalColorTable(): bool
	{
		return $this->_localColorTable !== null;
	}

	//
	// ─── Graphic control ─────────────────────────────────────────────────────
	//

	/** @return bool Whether a Graphic Control Extension precedes the frame. */
	public function getHasGraphicControl(): bool
	{
		return $this->_hasGraphicControl;
	}

	/**
	 * Sets whether the frame has a Graphic Control Extension.  One that is dropped takes
	 * the form it was read in and its place among the extensions with it.
	 * @param bool $value Whether to write a Graphic Control Extension.
	 */
	public function setHasGraphicControl(bool $value): void
	{
		$this->_hasGraphicControl = $value;
		if (!$value) {
			$this->_graphicControlSubBlocks = null;
			$this->_graphicControlAnchor = null;
		}
	}

	/**
	 * Returns the sub-blocks the Graphic Control Extension was read as.  The format gives
	 * it one sub-block of four bytes; a writer that gave it more, or split it otherwise, or
	 * left a color index in it with no transparent color, has it written back that way --
	 * with the frame's own fields in the four bytes that are theirs -- so that the file
	 * stays the bytes it was read from.
	 * @return ?array<int, string> The sub-blocks as read, or null for an extension that is
	 *   written the format's way.
	 */
	public function getGraphicControlSubBlocks(): ?array
	{
		return $this->_graphicControlSubBlocks;
	}

	/**
	 * Gives the frame its Graphic Control Extension as the sub-blocks of one: the delay,
	 * the disposal method, the user-input flag and the transparent index are read from
	 * their first four bytes, and the sub-blocks are kept as the form to write it in.
	 * Null leaves the fields as they are and has the extension written the format's way.
	 * @param ?array<int, string> $value The sub-blocks, or null.
	 * @throws \InvalidArgumentException When a value is not a string, or the sub-blocks
	 *   hold fewer than four bytes; the frame is left as it was.
	 */
	public function setGraphicControlSubBlocks(?array $value): void
	{
		if ($value === null) {
			$this->_graphicControlSubBlocks = null;
			return;
		}
		$blocks = [];
		foreach ($value as $block) {
			if (!is_string($block)) {
				throw new \InvalidArgumentException(sprintf('A GIF sub-block list holds a %s; every entry must be a string of bytes.', get_debug_type($block)));
			}
			foreach ($block === '' ? [] : str_split($block, self::MaxSubBlock) as $piece) {
				$blocks[] = $piece;
			}
		}
		$data = implode('', $blocks);
		if (strlen($data) < 4) {
			throw new \InvalidArgumentException(sprintf('A GIF graphic control extension holds four bytes; %d were given.', strlen($data)));
		}
		$packed = ord($data[0]);
		$this->_hasGraphicControl = true;
		$this->_graphicControlReserved = ($packed >> 5) & 0x07;
		$this->_disposalMethod = ($packed >> 2) & 0x07;
		$this->_userInput = ($packed & 0x02) !== 0;
		$this->_delayTime = unpack('v', $data, 1)[1];
		$this->_transparentIndex = ($packed & 0x01) !== 0 ? ord($data[3]) : null;
		$this->_graphicControlSubBlocks = $blocks;
	}

	/**
	 * Tells how many bytes the Graphic Control Extension holds past the four the format
	 * defines.  No decoder reads them, so a scrub reports them and removes them.
	 * @return int The bytes past the definition; none for a frame with no such extension.
	 */
	public function getGraphicControlExcess(): int
	{
		return $this->_hasGraphicControl && $this->_graphicControlSubBlocks !== null
			? strlen(implode('', $this->_graphicControlSubBlocks)) - 4
			: 0;
	}

	/**
	 * Removes the bytes the Graphic Control Extension holds past the four the format
	 * defines ({@see getGraphicControlExcess()}), which are then written as the one
	 * sub-block it is defined to be.
	 */
	public function trimGraphicControl(): void
	{
		if ($this->getGraphicControlExcess() > 0) {
			$this->_graphicControlSubBlocks = [substr(implode('', $this->_graphicControlSubBlocks), 0, 4)];
		}
	}

	/**
	 * Returns the color index the Graphic Control Extension was read with while it names no
	 * transparent color.  Such an index says nothing, and writers leave any number in it;
	 * it is written back as it was read, and a scrub of unknown blocks makes it zero
	 * ({@see clearSpareTransparentIndex()}).  An index the extension did name is not one:
	 * once the frame is made opaque it is written as zero.
	 * @return int The index, or 0 where there is none.
	 */
	public function getSpareTransparentIndex(): int
	{
		$data = implode('', $this->_graphicControlSubBlocks ?? []);
		return $data === '' || $this->_transparentIndex !== null || (ord($data[0]) & 0x01) !== 0 ? 0 : ord($data[3]);
	}

	/**
	 * Makes the {@see getSpareTransparentIndex() color index of a Graphic Control Extension
	 * that names no transparent color} zero.  The sub-blocks keep their framing.
	 */
	public function clearSpareTransparentIndex(): void
	{
		$at = 3;   // of the four bytes, the one that is the index
		foreach ($this->_graphicControlSubBlocks ?? [] as $index => $block) {
			if ($at >= 0 && $at < strlen($block)) {
				$this->_graphicControlSubBlocks[$index][$at] = "\0";
			}
			$at -= strlen($block);
		}
	}

	/**
	 * Returns the extension block the Graphic Control Extension is written ahead of.  The
	 * format's grammar has the control directly before its image, and writers put other
	 * extensions between the two all the same -- ExifTool the comment and the XMP packet
	 * it adds to an animation.  A file read that way is written that way: the frame
	 * remembers the first block that stood behind its control, and the container writes
	 * the control ahead of that block for as long as it stands among the extensions
	 * before the image.  Once it does not, the control goes where the grammar has it.
	 * @return ?GIFExtension The block, or null for a control written directly before its image.
	 */
	public function getGraphicControlAnchor(): ?GIFExtension
	{
		return $this->_graphicControlAnchor;
	}

	/** @param ?GIFExtension $value The extension block before the image that the control is written ahead of, or null for directly before the image. */
	public function setGraphicControlAnchor(?GIFExtension $value): void
	{
		$this->_graphicControlAnchor = $value;
	}

	/** @return int The delay before the next frame, in hundredths of a second. */
	public function getDelayTime(): int
	{
		return $this->_delayTime;
	}

	/**
	 * Sets the delay before the next frame; any non-zero delay implies a Graphic
	 * Control Extension.
	 * @param int $value The delay in hundredths of a second (0-65535).
	 * @throws \InvalidArgumentException When the delay does not fit its two bytes.
	 */
	public function setDelayTime(int $value): void
	{
		static::assertFieldRange('frame delay', $value, 0xFFFF);
		$this->_delayTime = $value;
		if ($this->_delayTime !== 0) {
			$this->_hasGraphicControl = true;
		}
	}

	/** @return int The disposal method, one of the Disposal* constants. */
	public function getDisposalMethod(): int
	{
		return $this->_disposalMethod;
	}

	/**
	 * Sets the disposal method; any method beyond "unspecified" implies a Graphic
	 * Control Extension.
	 * @param int $value One of the Disposal* constants (0-7).
	 * @throws \InvalidArgumentException When the method does not fit its three bits.
	 */
	public function setDisposalMethod(int $value): void
	{
		if ($value < 0 || $value > 7) {
			throw new \InvalidArgumentException(sprintf('GIF disposal method \'%s\' must be 0 (unspecified), 1 (none), 2 (restore background), or 3 (restore previous).', $value));
		}
		$this->_disposalMethod = $value;
		if ($value !== self::DisposalUnspecified) {
			$this->_hasGraphicControl = true;
		}
	}

	/** @return bool Whether the frame waits for user input. */
	public function getUserInput(): bool
	{
		return $this->_userInput;
	}

	/** @param bool $value Whether the frame waits for user input. */
	public function setUserInput(bool $value): void
	{
		$this->_userInput = $value;
		if ($value) {
			$this->_hasGraphicControl = true;
		}
	}

	/**
	 * Returns the transparent color index.
	 * @return ?int The index, or null when the frame is opaque.
	 */
	public function getTransparentIndex(): ?int
	{
		return $this->_transparentIndex;
	}

	/**
	 * Sets (or clears, when null) the transparent color index; setting one implies a
	 * Graphic Control Extension.
	 * @param ?int $value The palette index, or null for an opaque frame.
	 * @throws \InvalidArgumentException When the index is outside 0-255.
	 */
	public function setTransparentIndex(?int $value): void
	{
		if ($value !== null && ($value < 0 || $value > 255)) {
			throw new \InvalidArgumentException(sprintf('GIF transparent color index \'%s\' must be a palette index between 0 and 255.', $value));
		}
		$this->_transparentIndex = $value;
		if ($value !== null) {
			$this->_hasGraphicControl = true;
		}
	}

	/** @return int The Graphic Control Extension's reserved bits, as read. */
	public function getGraphicControlReserved(): int
	{
		return $this->_graphicControlReserved;
	}

	/**
	 * @param int $value The reserved bits (0-7).
	 * @throws \InvalidArgumentException When the value does not fit the three bits.
	 */
	public function setGraphicControlReserved(int $value): void
	{
		static::assertFieldRange('graphic control reserved bits', $value, 0x07);
		$this->_graphicControlReserved = $value;
	}

	//
	// ─── Pixel data ──────────────────────────────────────────────────────────
	//

	/** @return int The LZW minimum code size. */
	public function getMinCodeSize(): int
	{
		return $this->_minCodeSize;
	}

	/**
	 * Sets the LZW minimum code size.  The format has it between 2 and 8; the 1 that some
	 * encoders of two-color images wrote is taken as well, since decoders in use read it
	 * and data read with it has to be written back under it.  The frame's own encoder
	 * never writes less than 2.
	 * @param int $value The LZW minimum code size (2-8, or the 1 some files state).
	 * @throws \InvalidArgumentException When the size is outside 1 to 8.
	 */
	public function setMinCodeSize(int $value): void
	{
		if ($value < GIFLZWCompressor::MinReadCodeSize || $value > GIFLZWCompressor::MaxMinCodeSize) {
			throw new \InvalidArgumentException(sprintf('GIF LZW minimum code size \'%s\' must be between 2 and 8, or the 1 some files state.', $value));
		}
		$this->_minCodeSize = $value;
		$this->_dataEnd = null;
	}

	/**
	 * Returns the LZW data sub-blocks in their original framing, materializing a deferred
	 * frame's data from its source on demand.
	 * @throws \UnexpectedValueException When the data was left in its source by a lazy
	 *   read and is longer than the {@see ImageFile::getMaxFileSize() file ceiling}.
	 * @return array<int, string> The sub-blocks.
	 */
	public function getDataSubBlocks(): array
	{
		if ($this->_dataRange === null) {
			return $this->_dataSubBlocks;
		}
		$ceiling = ImageFile::getMaxFileSize();
		if ($ceiling !== null && $this->_dataRange->getLength() > $ceiling) {
			throw new \UnexpectedValueException(sprintf('The GIF frame was opened lazily and left %d bytes of image data in its source, more than the %d that may be read whole; raise that ceiling with ImageFile::setMaxFileSize() or the memory budget.', $this->_dataRange->getLength(), $ceiling));
		}
		return iterator_to_array($this->subBlocks(), false);
	}

	/**
	 * Goes through the data sub-blocks one at a time, wherever they are held: those of a
	 * deferred frame are taken from its source a piece at a time, so the data is never
	 * all in hand.
	 * @return \Generator<int, string> Each sub-block, by where its length byte lies in the
	 *   run of them.
	 */
	private function subBlocks(): \Generator
	{
		$offset = 0;
		if ($this->_dataRange === null) {
			foreach ($this->_dataSubBlocks as $block) {
				yield $offset => $block;
				$offset += 1 + strlen($block);
			}
			return;
		}
		$length = $this->_dataRange->getLength();
		$carry = '';
		for ($read = 0; $read < $length; $read += $take) {
			$take = min(static::ReadPiece, $length - $read);
			$buffer = $carry . $this->_dataRange->slice($read, $take)->read();
			$end = strlen($buffer);
			for ($at = 0; $at < $end && ($size = ord($buffer[$at])) !== 0 && $at + $size < $end; $at += 1 + $size) {
				yield $offset + $at => substr($buffer, $at + 1, $size);
			}
			$carry = substr($buffer, $at);   // the sub-block the piece ended in, for the next
			$offset += $at;
		}
	}

	/**
	 * Replaces the LZW data sub-blocks, keeping the given framing and loading the frame (a
	 * deferred range is dropped, since the data is now held directly).
	 * @param array<int, string> $value The sub-blocks, each at most 255 bytes.
	 * @throws \InvalidArgumentException When a value is not a string; the frame keeps the
	 *   data it had.
	 */
	public function setDataSubBlocks(array $value): void
	{
		foreach ($value as $block) {
			if (!is_string($block)) {
				throw new \InvalidArgumentException(sprintf('A GIF sub-block list holds a %s; every entry must be a string of bytes.', get_debug_type($block)));
			}
		}
		// A sub-block of no bytes is the terminator, so it is never one of the data's.
		$this->_dataSubBlocks = array_values(array_filter($value, static fn (string $block): bool => $block !== ''));
		$this->_dataRange = null;
		$this->_dataEnd = null;
	}

	/**
	 * Points the frame's image data at a deferred range in a still-open source, for a
	 * streaming parse that reads the framing but not the compressed bytes.
	 * @param SourceRange $range The raw image-data run (framed sub-blocks + terminator).
	 */
	public function setDeferredData(SourceRange $range): void
	{
		$this->_dataRange = $range;
		$this->_dataSubBlocks = [];
		$this->_dataEnd = null;
	}

	/**
	 * Returns the deferred image-data range, or null when the data is loaded.
	 * @return ?SourceRange The deferred range.
	 */
	public function getDeferredData(): ?SourceRange
	{
		return $this->_dataRange;
	}

	/**
	 * Returns the raw LZW-compressed bytes, the sub-blocks joined.  Those of a deferred
	 * frame are read from its source, as {@see getDataSubBlocks()} reads them.
	 * @throws \UnexpectedValueException When the data was left in its source by a lazy
	 *   read and is longer than the {@see ImageFile::getMaxFileSize() file ceiling}.
	 * @return string The compressed data.
	 */
	public function getLzwData(): string
	{
		return implode('', $this->getDataSubBlocks());
	}

	/**
	 * Replaces the LZW-compressed bytes, re-split into maximum-size sub-blocks.
	 * @param string $value The compressed data.
	 */
	public function setLzwData(string $value): void
	{
		$this->_dataSubBlocks = $value === '' ? [] : str_split($value, self::MaxSubBlock);
		$this->_dataRange = null;
		$this->_dataEnd = null;
	}

	/**
	 * Finds where the picture ends in the image data, once for the data the frame has:
	 * the codes are walked wherever the data is held, and none of it is decoded or joined.
	 *
	 * Data of a minimum code size of 1 is read two ways by the decoders in use
	 * ({@see GIFLZWCompressor}), and cut by the wrong one it would be another picture to
	 * the readers of the other.  Where the reading of GD and ImageMagick does not come to
	 * an end code with every pixel decoded and the other reading does, the data is taken
	 * to be written for that one.
	 * @return array{0: ?int, 1: string, 2: int, 3: int, 4: string, 5: bool} What
	 *   {@see GIFLZWCompressor::measure()} answers, the indexes as a byte each.
	 */
	private function measureData(): array
	{
		if ($this->_dataEnd !== null) {
			return $this->_dataEnd;
		}
		$pixels = $this->_width * $this->_height;
		$end = GIFLZWCompressor::measure($this->subBlocks(), $this->_minCodeSize, $pixels);
		if ($this->_minCodeSize < GIFLZWCompressor::MinMinCodeSize && ($end[5] || $end[1] !== '' || $end[3] < $pixels)) {
			$other = GIFLZWCompressor::measure($this->subBlocks(), $this->_minCodeSize, $pixels, true);
			if (!$other[5] && $other[1] === '' && $other[3] >= $pixels) {
				$end = $other;
			}
		}
		$end[4] = pack('C*', ...$end[4]);
		return $this->_dataEnd = $end;
	}

	/**
	 * Tells whether where the picture ends in the image data can be told.  It cannot where
	 * the codes come to one the dictionary has not reached and run out, read as GD reads
	 * them, before every pixel is drawn ({@see GIFLZWCompressor::measure()}): nothing of
	 * such data is taken to lie after the picture.
	 * @return bool Whether the image data is measured to the end of its picture.
	 */
	public function getIsMeasurable(): bool
	{
		return $this->measureData()[0] !== null;
	}

	/**
	 * Tells how many bytes of image data finding where the picture ends passes over: the
	 * data run with its framing, twice for a minimum code size of 1, which is read both
	 * ways ({@see measureData()}).  It is what measuring the frame costs, whether or not
	 * it has been measured, so that a container that bounds the work
	 * ({@see GIFImage::setMaxLzwWork()}) counts the same for the same file.
	 * @return int The bytes.
	 */
	public function getMeasureWork(): int
	{
		$length = $this->_dataRange?->getLength() ?? array_sum(array_map('strlen', $this->_dataSubBlocks)) + count($this->_dataSubBlocks) + 1;
		return $this->_minCodeSize < GIFLZWCompressor::MinMinCodeSize ? 2 * $length : $length;
	}

	/**
	 * Lists the palette indexes the frame's pixels are drawn in, as the data decodes
	 * them, without decoding a pixel ({@see GIFLZWCompressor::measure()}).  The
	 * transparent index is not among them unless a pixel is.  A frame whose data runs
	 * out before its last pixel has pixels no code gave an index to, which decoders
	 * fill as they choose, and one whose codes come to one the dictionary has not reached
	 * has pixels they do not agree on, GD drawing some in whatever its memory held: for
	 * either the answer is null, wherever the picture ends.
	 * @param bool $partly Whether to answer for such a frame with the indexes of the pixels
	 *   its data does draw. Default false.
	 * @return ?array<int, int> The indexes, ascending, or null when the data does not say
	 *   what every pixel is drawn in.
	 */
	public function getUsedIndexes(bool $partly = false): ?array
	{
		$end = $this->measureData();
		return $partly || (!$end[5] && $end[3] >= $this->_width * $this->_height) ? array_values(unpack('C*', $end[4])) : null;
	}

	/**
	 * Tells how many bytes of the image data lie after the picture: past the code that
	 * ends the data, or past the last pixel the frame has.  A decoder stops at each of
	 * those, so nothing reads what follows, and a sub-block of anything at all can be put
	 * there.  A scrub reports the bytes and removes them ({@see trimData()}).  Of data
	 * that {@see getIsMeasurable() cannot be measured} none are said to.
	 * @return int The bytes of the data that no decoder of the picture reads.
	 */
	public function getDataExcess(): int
	{
		[$keep, $end, $length] = $this->measureData();
		return $keep === null ? 0 : max(0, $length - $keep - strlen($end));
	}

	/**
	 * Removes the bytes of the image data that lie after the picture
	 * ({@see getDataExcess()}).  The sub-blocks before them keep their framing, and data
	 * that did not end itself where the picture does is given the code that ends it.  The
	 * data of a deferred frame stays in its source: the range is cut where the picture
	 * ends and the last bytes are written in place of what stood there, so that removing
	 * what follows a picture too large to hold does not mean holding it.
	 * @return int The number of bytes removed.
	 */
	public function trimData(): int
	{
		$excess = $this->getDataExcess();
		if ($excess === 0) {
			return 0;
		}
		[$keep, $end] = $this->measureData();
		// The sub-blocks that lie before the end of the picture whole, then the one it ends
		// in: there is one, since bytes follow that end.
		$blocks = $this->subBlocks();
		$whole = 0;
		for ($seen = 0; $seen + strlen($blocks->current()) <= $keep; $blocks->next()) {
			$seen += strlen($blocks->current());
			$whole++;
		}
		$offset = $blocks->key();
		$last = substr($blocks->current(), 0, $keep - $seen) . $end;
		$pieces = $last === '' ? [] : str_split($last, self::MaxSubBlock);
		if ($this->_dataRange === null) {
			$this->_dataSubBlocks = array_merge(array_slice($this->_dataSubBlocks, 0, $whole), $pieces);
		} else {
			$patch = '';
			foreach ($pieces as $piece) {
				$patch .= chr(strlen($piece)) . $piece;
			}
			$patch .= "\x00";
			// Shorter than what it replaces, so it is written over the source's own bytes there.
			$this->_dataRange = $this->_dataRange->slice(0, $offset + strlen($patch))->withPatches([[$offset, $patch]]);
		}
		$this->_dataEnd = null;
		return $excess;
	}

	/**
	 * Decodes the pixel indexes: one palette-index byte per pixel, row-major, with the
	 * four-pass interlace undone when the frame is interlaced.
	 * @throws \UnexpectedValueException When the frame's dimensions exceed the
	 *   {@see ImageGraphics::getMaxPixels() pixel ceiling}.
	 * @return string The pixel indexes.
	 */
	public function getPixels(): string
	{
		static::GraphicsClass::assertPixelCount($this->_width, $this->_height);   // short data is padded to them
		$expected = $this->_width * $this->_height;
		// Decoding stops at the frame's own size: data that would decode to more is never held.
		$pixels = str_pad(GIFLZWCompressor::decompressUpTo($this->getLzwData(), $expected, $this->_minCodeSize), $expected, "\0");
		return $this->_interlaced ? static::deinterlace($pixels, $this->_width, $this->_height) : $pixels;
	}

	/**
	 * Encodes the pixel indexes, re-applying the interlace order when the frame is
	 * interlaced.
	 * The minimum code size is raised when the indexes need more bits than the current
	 * one allows, so pixels written against a larger palette encode without the caller
	 * tracking the code space.
	 * @param string $pixels One palette-index byte per pixel, row-major.
	 * @param ?int $minCodeSize The LZW minimum code size, or null to derive it.
	 * @throws \InvalidArgumentException When the pixel count does not match the frame
	 *   size, or an explicit code size is too small for the indexes.
	 */
	public function setPixels(string $pixels, ?int $minCodeSize = null): void
	{
		$expected = $this->_width * $this->_height;
		if (strlen($pixels) !== $expected) {
			throw new \InvalidArgumentException(sprintf('GIF frame pixel data of %s bytes does not match the %s pixels the frame holds.', strlen($pixels), $expected));
		}
		$required = static::minCodeSizeForPixels($pixels);
		if ($minCodeSize !== null) {
			if ($minCodeSize < $required) {
				throw new \InvalidArgumentException(sprintf('GIF minimum code size \'%s\' is too small for the frame\'s palette indexes; %s bits are needed.', $minCodeSize, $required));
			}
			$this->setMinCodeSize($minCodeSize);
		} elseif ($this->_minCodeSize < $required) {
			$this->_minCodeSize = $required;
		}
		$ordered = $this->_interlaced ? static::interlace($pixels, $this->_width, $this->_height) : $pixels;
		$this->setLzwData(GIFLZWCompressor::compress($ordered, $this->_minCodeSize));
	}

	//
	// ─── Raster conversion ───────────────────────────────────────────────────
	//

	/**
	 * Renders the frame against a color table.
	 * @param string $palette The effective color table as RGB triplets — the frame's
	 *   own when it has one, otherwise the file's global table.
	 * @param ?string $mode The graphics library name, or null for the default.
	 * @throws \UnexpectedValueException When the frame has no pixels to render, or its
	 *   data does not decode.
	 * @throws \RuntimeException When the graphics library cannot build the image.
	 * @return \GdImage|\Imagick The rendered frame.
	 */
	public function getImage(string $palette, ?string $mode = null): \GdImage|\Imagick
	{
		if ($this->_width < 1 || $this->_height < 1) {
			// What the file states, not what the caller passed: refused as data is.
			throw new \UnexpectedValueException('A GIF frame with no pixel dimensions cannot be rendered.');
		}
		$indexes = $this->getPixels();
		$colors = strlen($palette) >= 3 ? intdiv(strlen($palette), 3) : 1;
		$rgb = '';
		for ($i = 0, $n = strlen($indexes); $i < $n; $i++) {
			$index = ord($indexes[$i]);
			$offset = ($index < $colors ? $index : 0) * 3;
			$rgb .= str_pad(substr($palette, $offset, 3), 3, "\0");   // a table cut short mid-color gives what it has
		}
		$image = static::GraphicsClass::fromRgbPixels($rgb, $this->_width, $this->_height, $mode);
		if ($image === false) {
			throw new \RuntimeException('The graphics library could not build an image from the GIF frame\'s pixels.');
		}
		return $image;
	}

	/**
	 * Quantizes an image into this frame, replacing its size, local color table, and
	 * pixel indexes.  The frame is opaque from then on: its transparent index named a color
	 * of the picture before, and in the new table it would be any color of this one.  A
	 * caller that wants a transparent color sets it after the picture; none is taken from
	 * the source, whose clear pixels are quantized as the colors they have.
	 * @param \GdImage|\Imagick $image The source image.
	 * @throws \InvalidArgumentException When a side of the image does not fit its two
	 *   bytes; the frame is left as it was.
	 */
	public function setImage(\GdImage|\Imagick $image): void
	{
		[$width, $height] = static::GraphicsClass::getSize($image);
		static::assertFieldRange('frame width', $width, 0xFFFF);
		static::assertFieldRange('frame height', $height, 0xFFFF);
		[$palette, $pixels] = static::GraphicsClass::paletteQuantize($image);
		$this->setWidth($width);
		$this->setHeight($height);
		$this->setTransparentIndex(null);
		$this->setLocalColorTable($palette);
		$this->_minCodeSize = static::minCodeSizeFor($this->_localColorTable);
		$ordered = $this->_interlaced ? static::interlace($pixels, $width, $height) : $pixels;
		$this->setLzwData(GIFLZWCompressor::compress($ordered, $this->_minCodeSize));
	}

	//
	// ─── Composition ─────────────────────────────────────────────────────────
	//

	/**
	 * Packs the frame: its Graphic Control Extension when it has one, the Image
	 * Descriptor, the local color table, and the LZW sub-blocks.
	 * @return string The frame bytes.
	 */
	public function toBinary(): string
	{
		return implode('', $this->toParts());
	}

	/**
	 * Returns the frame as the run of byte strings that, joined, are {@see toBinary()}:
	 * its header, then each data sub-block behind its length.  A stored sub-block is
	 * handed on as it is, so the file is written without the frame's data being gathered
	 * into a string of its own first.
	 * @param bool $withGraphicControl Whether the parts begin with the frame's Graphic
	 *   Control Extension; false where the container has written it already, ahead of the
	 *   extensions that stand between the two. Default true.
	 * @return string[] The parts, in order.
	 */
	public function toParts(bool $withGraphicControl = true): array
	{
		$parts = [$this->frameHeaderBytes($withGraphicControl)];
		if ($this->_dataRange !== null) {
			$parts[] = $this->_dataRange->read();
			return $parts;
		}
		foreach ($this->_dataSubBlocks as $block) {
			foreach (isset($block[self::MaxSubBlock]) ? str_split($block, self::MaxSubBlock) : [$block] as $piece) {
				$parts[] = chr(strlen($piece));
				$parts[] = $piece;
			}
		}
		$parts[] = "\x00";
		return $parts;
	}

	/**
	 * Returns the frame's Graphic Control Extension: the delay, the disposal method, the
	 * user-input flag and the transparent index in the four bytes the format defines, in
	 * one sub-block -- or, for an extension {@see getGraphicControlSubBlocks() read in
	 * another form}, in the sub-blocks it was read as, with whatever else they held.
	 * @return string The extension bytes, or '' for a frame that has none.
	 */
	public function graphicControlBytes(): string
	{
		if (!$this->_hasGraphicControl) {
			return '';
		}
		$packed = (($this->_graphicControlReserved & 0x07) << 5)
			| (($this->_disposalMethod & 0x07) << 2)
			| ($this->_userInput ? 0x02 : 0)
			| ($this->_transparentIndex !== null ? 0x01 : 0);
		$fields = chr($packed) . pack('v', $this->_delayTime) . chr($this->_transparentIndex ?? $this->getSpareTransparentIndex());
		$out = chr(GIFBlockType::ExtensionIntroducer) . chr(GIFBlockType::GraphicControlLabel);
		if ($this->_graphicControlSubBlocks === null) {
			return $out . chr(4) . $fields . "\x00";
		}
		$data = implode('', $this->_graphicControlSubBlocks);
		$data = substr_replace($data, $fields, 0, 4);
		$at = 0;
		foreach ($this->_graphicControlSubBlocks as $block) {
			$out .= chr(strlen($block)) . substr($data, $at, strlen($block));
			$at += strlen($block);
		}
		return $out . "\x00";
	}

	/**
	 * Returns the frame's bytes up to (and including) the LZW minimum-code-size: the
	 * graphic-control extension, the image descriptor, the local colour table, and the
	 * minimum-code-size byte — everything before the data sub-blocks.
	 * @param bool $withGraphicControl Whether the bytes begin with the frame's Graphic
	 *   Control Extension; false where the container has written it already. Default true.
	 * @return string The frame header bytes.
	 */
	public function frameHeaderBytes(bool $withGraphicControl = true): string
	{
		$out = $withGraphicControl ? $this->graphicControlBytes() : '';
		$packed = ($this->_localColorTable !== null ? 0x80 : 0)
			| ($this->_interlaced ? 0x40 : 0)
			| ($this->_sorted ? 0x20 : 0)
			| ($this->_descriptorSpare & 0x18)
			| ($this->_localColorTable !== null ? (static::tableSizeBits($this->_localColorTable) & 0x07) : $this->_descriptorSpare & 0x07);
		$out .= chr(GIFBlockType::ImageSeparator) . pack('vvvv', $this->_left, $this->_top, $this->_width, $this->_height) . chr($packed);
		if ($this->_localColorTable !== null) {
			$out .= $this->_localColorTable;
		}
		return $out . chr($this->_minCodeSize);
	}

	//
	// ─── Helpers ─────────────────────────────────────────────────────────────
	//

	/**
	 * Refuses a number a field of the format cannot hold.  A field is written in the bits
	 * the format gives it, and a number past them, or under zero, would be written as
	 * another number: masked, a loop count of 65,536 was written as 0, which loops forever.
	 * @param string $field What the field is, for the message.
	 * @param int $value The number.
	 * @param int $max The largest number the field holds; the smallest is zero.
	 * @throws \InvalidArgumentException When the number is outside 0 to the largest.
	 */
	public static function assertFieldRange(string $field, int $value, int $max): void
	{
		if ($value < 0 || $value > $max) {
			throw new \InvalidArgumentException(sprintf('GIF %s \'%s\' must be a whole number from 0 to %d.', $field, $value, $max));
		}
	}

	/** @var array<int, array{int, int}> The interlace passes as [first row, row step]. */
	protected const InterlacePasses = [[0, 8], [4, 8], [2, 4], [1, 2]];

	/**
	 * Reorders interlaced rows into top-to-bottom order.
	 * @param string $pixels The pixel indexes in interlace order.
	 * @param int $width The row width in pixels.
	 * @param int $height The row count.
	 * @return string The pixel indexes in row order.
	 */
	public static function deinterlace(string $pixels, int $width, int $height): string
	{
		if ($width < 1 || $height < 1) {
			return $pixels;
		}
		$rows = [];
		$source = 0;
		foreach (self::InterlacePasses as [$start, $step]) {
			for ($y = $start; $y < $height; $y += $step) {
				$rows[$y] = substr($pixels, $source * $width, $width);
				$source++;
			}
		}
		ksort($rows);
		return implode('', $rows);
	}

	/**
	 * Reorders top-to-bottom rows into the four-pass interlace order.
	 * @param string $pixels The pixel indexes in row order.
	 * @param int $width The row width in pixels.
	 * @param int $height The row count.
	 * @return string The pixel indexes in interlace order.
	 */
	public static function interlace(string $pixels, int $width, int $height): string
	{
		if ($width < 1 || $height < 1) {
			return $pixels;
		}
		$out = '';
		foreach (self::InterlacePasses as [$start, $step]) {
			for ($y = $start; $y < $height; $y += $step) {
				$out .= substr($pixels, $y * $width, $width);
			}
		}
		return $out;
	}

	/**
	 * Pads a color table to the next power-of-two entry count.
	 * @param string $table The table as RGB triplets.
	 * @throws \InvalidArgumentException When the table is not whole triplets or is oversized.
	 * @return string The padded table.
	 */
	public static function normalizeColorTable(string $table): string
	{
		if (strlen($table) % 3 !== 0) {
			throw new \InvalidArgumentException(sprintf('A GIF color table of %s bytes is not whole RGB triplets.', strlen($table)));
		}
		$colors = intdiv(strlen($table), 3);
		if ($colors < 1 || $colors > 256) {
			throw new \InvalidArgumentException(sprintf('A GIF color table of %s colors is outside the 1 to 256 the format holds.', $colors));
		}
		$size = 2;
		while ($size < $colors) {
			$size <<= 1;
		}
		return str_pad($table, $size * 3, "\0");
	}

	/**
	 * Returns the packed-field size bits for a color table: the table holds 2^(bits+1)
	 * entries.
	 * @param string $table The table as RGB triplets.
	 * @return int The size bits (0-7).
	 */
	public static function tableSizeBits(string $table): int
	{
		$colors = max(2, intdiv(strlen($table), 3));
		$bits = 0;
		while ((2 << $bits) < $colors && $bits < 7) {
			$bits++;
		}
		return $bits;
	}

	/**
	 * Returns the smallest LZW minimum code size a color table's indexes need.
	 * @param ?string $table The table as RGB triplets, or null.
	 * @return int The minimum code size (2-8).
	 */
	public static function minCodeSizeFor(?string $table): int
	{
		return $table === null ? 8 : max(2, static::tableSizeBits($table) + 1);
	}

	/**
	 * Returns the smallest LZW minimum code size that can express every index in a
	 * block of pixels.  GIF never uses fewer than two bits, even for bilevel images.
	 * @param string $pixels One palette-index byte per pixel.
	 * @return int The minimum code size (2-8).
	 */
	public static function minCodeSizeForPixels(string $pixels): int
	{
		$highest = 0;
		for ($i = 0, $n = strlen($pixels); $i < $n; $i++) {
			$value = ord($pixels[$i]);
			if ($value > $highest) {
				$highest = $value;
			}
		}
		$bits = 2;
		while ($bits < 8 && (1 << $bits) <= $highest) {
			$bits++;
		}
		return $bits;
	}
}

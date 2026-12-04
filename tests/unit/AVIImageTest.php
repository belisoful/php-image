<?php

use Belisoful\Image\AVIImage;
use Belisoful\Image\ImageChunk;
use Belisoful\Image\ImageFile;
use Belisoful\Image\Meta\IPTC;
use Belisoful\Image\Meta\XMP;
use Belisoful\Image\PrivacyCategory;
use Belisoful\Image\RIFFChunkType;
use Belisoful\Image\RIFFList;

/**
 * An AVI is read and written for the carriers the format defines — the `LIST INFO` tags,
 * the `_PMX` XMP packet, and the `IDIT` timestamp — while the `LIST movi` media never
 * moves, because `idx1` and any OpenDML index address it.
 */
class AVIImageTest extends PHPUnit\Framework\TestCase
{
	private function chunk(string $id, string $payload): string
	{
		return $id . pack('V', strlen($payload)) . $payload . ((strlen($payload) & 1) ? "\0" : '');
	}

	private function riffList(string $listType, string ...$children): string
	{
		return $this->chunk(RIFFChunkType::RiffList, $listType . implode('', $children));
	}

	private function riff(string $formType, string ...$chunks): string
	{
		$body = $formType . implode('', $chunks);
		return RIFFChunkType::Riff . pack('V', strlen($body)) . $body;
	}

	/** A `MainAVIHeader`: 14 DWORDs, with the frame size in the ninth and tenth. */
	private function avih(int $width = 320, int $height = 240, int $frames = 12, int $rate = 40000): string
	{
		return pack('VVVVVVVVVVVVVV', $rate, 0, 0, 0x10, $frames, 0, 1, 0, $width, $height, 0, 0, 0, 0);
	}

	private function infoList(string ...$pairs): string
	{
		$children = '';
		foreach (array_chunk($pairs, 2) as [$id, $value]) {
			$children .= $this->chunk($id, $value . "\0");
		}
		return $this->chunk(RIFFChunkType::RiffList, RIFFChunkType::InfoList . $children);
	}

	/** An AVI whose leading chunks are headers, then the media, then the index. */
	private function avi(string ...$extra): string
	{
		return $this->riff(
			AVIImage::FormType,
			$this->riffList(RIFFChunkType::HeaderList, $this->chunk(RIFFChunkType::AviHeader, $this->avih())),
			...[
				...$extra,
				$this->riffList(RIFFChunkType::MovieList, $this->chunk('00dc', str_repeat("\x11", 64))),
				$this->chunk(RIFFChunkType::Index, '00dc' . str_repeat("\x22", 12)),
			],
		);
	}

	/**
	 * An AVI whose `idx1` is correct and `movi`-relative, as a real writer's is — the shape
	 * that lets the chunks be rearranged instead of fitted into padding.  The single media
	 * chunk's header sits four bytes into the list's payload, right after the `movi` id.
	 * @param string[] $extra
	 */
	private function indexedAvi(string ...$extra): string
	{
		return $this->riff(
			AVIImage::FormType,
			$this->riffList(RIFFChunkType::HeaderList, $this->chunk(RIFFChunkType::AviHeader, $this->avih())),
			...[
				...$extra,
				$this->riffList(RIFFChunkType::MovieList, $this->chunk('00dc', str_repeat("\x11", 64))),
				$this->chunk(RIFFChunkType::Index, '00dc' . pack('V', 0x10) . pack('V', 4) . pack('V', 64)),
			],
		);
	}

	/** Checks that every index entry still names the chunk it points at. */
	private function indexIsValid(string $bytes): bool
	{
		$index = AVIImage::fromString($bytes)->getRIFF()->getChunk(RIFFChunkType::Index)?->getData() ?? '';
		$movi = (int) strpos($bytes, RIFFChunkType::MovieList);
		for ($i = 0; $i + 16 <= strlen($index); $i += 16) {
			if (substr($bytes, $movi + (int) unpack('V', substr($index, $i + 8, 4))[1], 4) !== substr($index, $i, 4)) {
				return false;
			}
		}
		return true;
	}

	/** The byte offset the media list sits at, which no metadata write may change. */
	private function moviOffset(string $bytes): int
	{
		return (int) strpos($bytes, RIFFChunkType::MovieList);
	}

	//
	// ─── Detection and headers ───────────────────────────────────────────────
	//

	public function testDetection(): void
	{
		self::assertTrue(AVIImage::isAVI($this->avi()));
		self::assertFalse(AVIImage::isAVI('RIFF' . pack('V', 4) . 'WEBP'));
		self::assertFalse(AVIImage::isAVI('RIFF'));
		self::assertInstanceOf(AVIImage::class, ImageFile::fromString($this->avi()));
		self::assertSame('AVI', AVIImage::fromString($this->avi())->getFormat());
	}

	public function testMainHeaderIsRead(): void
	{
		$avi = AVIImage::fromString($this->avi());
		self::assertSame(320, $avi->getWidth());
		self::assertSame(240, $avi->getHeight());
		self::assertSame(12, $avi->getTotalFrames());
		self::assertSame(40000, $avi->getMicroSecPerFrame());
	}

	public function testAMissingOrShortMainHeaderLeavesTheFactsUnknown(): void
	{
		$noHdrl = AVIImage::fromString($this->riff(AVIImage::FormType, $this->chunk('JUNK', 'xxxx')));
		self::assertNull($noHdrl->getWidth());
		self::assertNull($noHdrl->getTotalFrames());

		$shortAvih = AVIImage::fromString($this->riff(
			AVIImage::FormType,
			$this->riffList(RIFFChunkType::HeaderList, $this->chunk(RIFFChunkType::AviHeader, str_repeat("\0", 12))),
		));
		self::assertNull($shortAvih->getWidth());
		self::assertNull($shortAvih->getMicroSecPerFrame());
	}

	public function testNonAviRiffIsRefused(): void
	{
		$this->expectException(\RuntimeException::class);
		AVIImage::fromString('RIFF' . pack('V', 4) . 'WAVE');
	}

	public function testUntouchedAviRewritesByteForByte(): void
	{
		$bytes = $this->avi($this->infoList('INAM', 'A Clip'), $this->chunk(RIFFChunkType::XmpRiff, '<x:xmpmeta/>'));
		self::assertSame($bytes, AVIImage::fromString($bytes)->toBinary());
	}

	public function testAFreshContainerStartsAnEmptyAviForm(): void
	{
		$avi = new AVIImage();
		self::assertSame(AVIImage::FormType, $avi->getRIFF()->getFormType());
		$avi->setInfoValue(AVIImage::InfoName, 'Fresh');
		self::assertSame('Fresh', AVIImage::fromString($avi->toBinary())->getInfoValue(AVIImage::InfoName));
	}

	//
	// ─── The INFO list ───────────────────────────────────────────────────────
	//

	public function testInfoTagsAreRead(): void
	{
		$avi = AVIImage::fromString($this->avi($this->infoList('INAM', 'A Clip', 'IART', 'A Director')));
		self::assertSame(['INAM' => 'A Clip', 'IART' => 'A Director'], $avi->getInfo());
		self::assertSame('A Clip', $avi->getInfoValue(AVIImage::InfoName));
		self::assertNull($avi->getInfoValue(AVIImage::InfoComment));
		self::assertSame([], AVIImage::fromString($this->avi())->getInfo());
	}

	public function testInfoTagsAreWritten(): void
	{
		$avi = AVIImage::fromString($this->avi());
		$avi->setInfoValue(AVIImage::InfoName, 'Written');
		$avi->setInfoValue(AVIImage::InfoArtist, 'Someone');
		$round = AVIImage::fromString($avi->toBinary());
		self::assertSame(['INAM' => 'Written', 'IART' => 'Someone'], $round->getInfo());

		$round->setInfoValue(AVIImage::InfoArtist, null);
		self::assertSame(['INAM' => 'Written'], AVIImage::fromString($round->toBinary())->getInfo());
	}

	public function testOddLengthInfoValuesArePadded(): void
	{
		$avi = AVIImage::fromString($this->avi());
		$avi->setInfo(['ICMT' => 'odd', 'INAM' => 'even']);      // 'odd' + NUL is even, 'even' + NUL is odd
		self::assertSame(['ICMT' => 'odd', 'INAM' => 'even'], AVIImage::fromString($avi->toBinary())->getInfo());
	}

	public function testAnEmptyInfoArrayDropsTheList(): void
	{
		$avi = AVIImage::fromString($this->avi($this->infoList('INAM', 'Gone')));
		$avi->setInfo([]);
		$round = AVIImage::fromString($avi->toBinary());
		self::assertSame([], $round->getInfo());
		self::assertNull($round->getRIFF()->getList(RIFFChunkType::InfoList));
	}

	//
	// ─── XMP and the digitization time ───────────────────────────────────────
	//

	public function testXmpRoundTrips(): void
	{
		$avi = AVIImage::fromString($this->avi());
		self::assertNull($avi->getXMP());
		self::assertNull($avi->getXmpText());
		self::assertFalse($avi->hasXMP());

		$xmp = XMP::blank();
		$xmp->setProperty(XMP::NS_DC, 'title', 'An AVI');
		$avi->setXMP($xmp);

		$round = AVIImage::fromString($avi->toBinary());
		self::assertTrue($round->hasXMP());
		self::assertSame(['An AVI'], $round->getXMP()?->getProperty(XMP::NS_DC, 'title'), 'dc:title is a LangAlt, per XMPSchemas');
		self::assertNotNull($round->getRIFF()->getChunk(RIFFChunkType::XmpRiff));

		$round->setXMP(null);
		self::assertNull(AVIImage::fromString($round->toBinary())->getXmpText());
	}

	public function testUnparsableXmpReadsAsAbsent(): void
	{
		$avi = AVIImage::fromString($this->avi($this->chunk(RIFFChunkType::XmpRiff, 'not xmp at all')));
		self::assertSame('not xmp at all', $avi->getXmpText());
		self::assertNull($avi->getXMP());
	}

	public function testDigitizationTimeRoundTrips(): void
	{
		$avi = AVIImage::fromString($this->avi());
		self::assertNull($avi->getDigitizationTime());
		$avi->setDigitizationTime('Mon Sep 21 10:00:00 2026');
		self::assertSame('Mon Sep 21 10:00:00 2026', AVIImage::fromString($avi->toBinary())->getDigitizationTime());

		$avi->setDigitizationTime(null);
		self::assertNull(AVIImage::fromString($avi->toBinary())->getDigitizationTime());
	}

	//
	// ─── Carriers AVI does not have ──────────────────────────────────────────
	//

	public function testIptcIsRefusedRatherThanDropped(): void
	{
		$avi = AVIImage::fromString($this->avi());
		self::assertNull($avi->getIPTC());
		self::assertFalse($avi->hasIPTC());
		$avi->setIPTC(null);    // clearing is always fine
		$this->expectException(\RuntimeException::class);
		$avi->setIPTC(new IPTC());
	}

	public function testIccProfileIsRefusedRatherThanDropped(): void
	{
		$avi = AVIImage::fromString($this->avi());
		self::assertNull($avi->getICCProfile());
		self::assertFalse($avi->hasICCProfile());
		$avi->setICCProfile(null);
		$this->expectException(\RuntimeException::class);
		$avi->setICCProfile('a profile');
	}

	public function testExifIsRefusedRatherThanDropped(): void
	{
		$avi = AVIImage::fromString($this->avi());
		self::assertNull($avi->getEXIF());
		$this->expectException(\RuntimeException::class);
		$avi->setEXIF(new \Belisoful\Image\Meta\EXIF());
	}

	//
	// ─── Placement: the media list never moves ───────────────────────────────
	//

	public function testANewMetadataChunkIsAppendedPastTheMedia(): void
	{
		$bytes = $this->avi();
		$avi = AVIImage::fromString($bytes);
		$avi->setXmpText('<x:xmpmeta>a packet</x:xmpmeta>');
		$out = $avi->toBinary();
		self::assertSame($this->moviOffset($bytes), $this->moviOffset($out));
		self::assertSame(RIFFChunkType::XmpRiff, $avi->getRIFF()->getChunks()[count($avi->getRIFF()->getChunks()) - 1]->getType());
	}

	public function testAChunkBeforeTheMediaIsRewrittenInPlaceAtTheSameLength(): void
	{
		$bytes = $this->avi($this->chunk(RIFFChunkType::XmpRiff, '12345678'));
		$avi = AVIImage::fromString($bytes);
		$avi->setXmpText('abcdefgh');   // same length, so nothing shifts and no JUNK is needed
		$out = $avi->toBinary();
		self::assertSame($this->moviOffset($bytes), $this->moviOffset($out));
		self::assertSame(strlen($bytes), strlen($out));
		self::assertStringNotContainsString(RIFFChunkType::Junk, $out);
		self::assertSame('abcdefgh', AVIImage::fromString($out)->getXmpText());
	}

	public function testASmallerChunkBeforeTheMediaKeepsItsSlot(): void
	{
		// 24 bytes of payload gives a 32-byte slot; 8 bytes of payload needs 16, leaving 16 —
		// room for a JUNK chunk of 8 payload bytes.
		$bytes = $this->avi($this->chunk(RIFFChunkType::XmpRiff, str_repeat('x', 24)));
		$avi = AVIImage::fromString($bytes);
		$avi->setXmpText(str_repeat('y', 8));
		$out = $avi->toBinary();

		self::assertSame($this->moviOffset($bytes), $this->moviOffset($out), 'the media does not move');
		self::assertSame(strlen($bytes), strlen($out), 'and the file is the same length');
		$chunks = $avi->getRIFF()->getChunks();
		self::assertSame(RIFFChunkType::XmpRiff, $chunks[1]->getType(), 'the chunk stays where it was');
		self::assertSame(RIFFChunkType::Junk, $chunks[2]->getType(), 'and the remainder is padding');
		self::assertSame(8, $chunks[2]->getSize());
		self::assertSame(str_repeat('y', 8), AVIImage::fromString($out)->getXmpText());
	}

	public function testAChunkExactlyEightBytesSmallerStillKeepsItsSlot(): void
	{
		// The boundary: freeing exactly eight bytes leaves room for an empty JUNK chunk.
		$bytes = $this->avi($this->chunk(RIFFChunkType::XmpRiff, str_repeat('x', 16)));
		$avi = AVIImage::fromString($bytes);
		$avi->setXmpText(str_repeat('y', 8));
		$out = $avi->toBinary();

		self::assertSame($this->moviOffset($bytes), $this->moviOffset($out));
		self::assertSame(strlen($bytes), strlen($out));
		$chunks = $avi->getRIFF()->getChunks();
		self::assertSame(RIFFChunkType::Junk, $chunks[2]->getType());
		self::assertSame(0, $chunks[2]->getSize(), 'an empty JUNK chunk is exactly eight bytes');
	}

	public function testAChunkTooLittleSmallerCannotKeepItsSlot(): void
	{
		// Freeing only two bytes leaves nowhere to put a padding chunk, so it has to move.
		$bytes = $this->avi($this->chunk(RIFFChunkType::XmpRiff, str_repeat('x', 16)));
		$avi = AVIImage::fromString($bytes);
		$avi->setXmpText(str_repeat('y', 14));
		$out = $avi->toBinary();

		self::assertSame($this->moviOffset($bytes), $this->moviOffset($out), 'the media still does not move');
		$chunks = $avi->getRIFF()->getChunks();
		self::assertSame(RIFFChunkType::Junk, $chunks[1]->getType(), 'the old slot is vacated');
		self::assertSame(RIFFChunkType::XmpRiff, $chunks[count($chunks) - 1]->getType(), 'and the chunk went to the end');
		self::assertSame(str_repeat('y', 14), AVIImage::fromString($out)->getXmpText());
	}

	public function testAResizedChunkBeforeTheMediaBecomesJunkAndMovesToTheEnd(): void
	{
		$bytes = $this->avi($this->chunk(RIFFChunkType::XmpRiff, '12345678'));
		$avi = AVIImage::fromString($bytes);
		$avi->setXmpText('a much longer packet than before');
		$out = $avi->toBinary();

		self::assertSame($this->moviOffset($bytes), $this->moviOffset($out), 'the media list must not move');
		$chunks = $avi->getRIFF()->getChunks();
		self::assertSame(RIFFChunkType::Junk, $chunks[1]->getType());
		self::assertSame(8, $chunks[1]->getSize(), 'the JUNK fills exactly the old slot');
		self::assertSame(RIFFChunkType::XmpRiff, $chunks[count($chunks) - 1]->getType());
		self::assertSame('a much longer packet than before', AVIImage::fromString($out)->getXmpText());
	}

	public function testRemovingAChunkBeforeTheMediaLeavesJunkBehind(): void
	{
		$bytes = $this->avi($this->chunk(RIFFChunkType::XmpRiff, '12345678'));
		$avi = AVIImage::fromString($bytes);
		$avi->setXmpText(null);
		$out = $avi->toBinary();
		self::assertSame($this->moviOffset($bytes), $this->moviOffset($out));
		self::assertNull(AVIImage::fromString($out)->getXmpText());
		self::assertSame(RIFFChunkType::Junk, $avi->getRIFF()->getChunks()[1]->getType());
	}

	public function testAChunkAfterTheMediaIsRewrittenWhereItIs(): void
	{
		$bytes = $this->riff(
			AVIImage::FormType,
			$this->riffList(RIFFChunkType::HeaderList, $this->chunk(RIFFChunkType::AviHeader, $this->avih())),
			$this->riffList(RIFFChunkType::MovieList, $this->chunk('00dc', str_repeat("\x11", 32))),
			$this->chunk(RIFFChunkType::XmpRiff, 'short'),
		);
		$avi = AVIImage::fromString($bytes);
		$avi->setXmpText('a considerably longer packet');
		$chunks = $avi->getRIFF()->getChunks();
		self::assertCount(3, $chunks, 'nothing is appended and no JUNK is added');
		self::assertSame(RIFFChunkType::XmpRiff, $chunks[2]->getType());
		self::assertSame($this->moviOffset($bytes), $this->moviOffset($avi->toBinary()));

		$avi->setXmpText(null);
		self::assertCount(2, $avi->getRIFF()->getChunks(), 'and it is simply removed');
	}

	public function testWithoutMediaEveryChunkIsFreeToMove(): void
	{
		$bytes = $this->riff(AVIImage::FormType, $this->chunk(RIFFChunkType::XmpRiff, 'short'));
		$avi = AVIImage::fromString($bytes);
		$avi->setXmpText('a considerably longer packet');
		self::assertCount(1, $avi->getRIFF()->getChunks());
		self::assertSame('a considerably longer packet', AVIImage::fromString($avi->toBinary())->getXmpText());
	}

	public function testTheInfoListFollowsTheSamePlacementRule(): void
	{
		$bytes = $this->avi($this->infoList('INAM', 'A Clip'));
		$avi = AVIImage::fromString($bytes);
		$avi->setInfoValue(AVIImage::InfoComment, 'A much longer comment than the list held');
		$out = $avi->toBinary();
		self::assertSame($this->moviOffset($bytes), $this->moviOffset($out));
		self::assertSame(
			['INAM' => 'A Clip', 'ICMT' => 'A much longer comment than the list held'],
			AVIImage::fromString($out)->getInfo(),
		);
		self::assertInstanceOf(RIFFList::class, $avi->getRIFF()->getChunks()[count($avi->getRIFF()->getChunks()) - 1]);
	}

	public function testAGrownChunkIsWrittenIntoTheFilesOtherPadding(): void
	{
		// Padding the file already carries is space it has set aside, so filling it moves
		// nothing.  This file cannot be rearranged, so that is the only way to avoid growing.
		$bytes = $this->avi(
			$this->chunk(RIFFChunkType::XmpRiff, 'short'),
			$this->chunk(RIFFChunkType::Junk, str_repeat("\0", 200)),
		);
		$avi = AVIImage::fromString($bytes);
		self::assertFalse($avi->getCanRearrange());

		$avi->setXmpText(str_repeat('a much longer packet ', 6));
		$out = $avi->toBinary();

		self::assertSame(strlen($bytes), strlen($out), 'the padding paid for it');
		self::assertSame($this->moviOffset($bytes), $this->moviOffset($out));
		self::assertSame(str_repeat('a much longer packet ', 6), AVIImage::fromString($out)->getXmpText());
	}

	public function testAdjacentPaddingIsMergedSoItCanBeUsedTogether(): void
	{
		// The vacated slot is 14 bytes and the padding beside it 56; neither can take a
		// 60-byte chunk, but the 70 bytes they make together can.
		$bytes = $this->avi(
			$this->chunk(RIFFChunkType::XmpRiff, 'short'),
			$this->chunk(RIFFChunkType::Junk, str_repeat("\0", 48)),
		);
		$avi = AVIImage::fromString($bytes);
		$avi->setXmpText(str_repeat('x', 52));
		$out = $avi->toBinary();

		self::assertSame(strlen($bytes), strlen($out));
		self::assertSame(str_repeat('x', 52), AVIImage::fromString($out)->getXmpText());
		self::assertSame($this->moviOffset($bytes), $this->moviOffset($out));
	}

	public function testANewChunkAlsoLooksForPaddingFirst(): void
	{
		$bytes = $this->avi($this->chunk(RIFFChunkType::Junk, str_repeat("\0", 200)));
		$avi = AVIImage::fromString($bytes);
		$avi->setXmpText('<x:xmpmeta/>');
		$out = $avi->toBinary();

		self::assertSame(strlen($bytes), strlen($out), 'it went into the padding, not onto the end');
		self::assertSame('<x:xmpmeta/>', AVIImage::fromString($out)->getXmpText());
		self::assertSame(RIFFChunkType::XmpRiff, $avi->getRIFF()->getChunks()[1]->getType(), 'where the padding was');
	}

	public function testPaddingTooSmallStillSendsTheChunkToTheEnd(): void
	{
		$bytes = $this->avi(
			$this->chunk(RIFFChunkType::XmpRiff, 'short'),
			$this->chunk(RIFFChunkType::Junk, str_repeat("\0", 8)),
		);
		$avi = AVIImage::fromString($bytes);
		$avi->setXmpText(str_repeat('y', 200));
		$out = $avi->toBinary();

		self::assertGreaterThan(strlen($bytes), strlen($out));
		self::assertSame($this->moviOffset($bytes), $this->moviOffset($out), 'the media still never moves');
		self::assertSame(RIFFChunkType::XmpRiff, $avi->getRIFF()->getChunks()[count($avi->getRIFF()->getChunks()) - 1]->getType());
	}

	//
	// ─── Rearranging, when the file can be shown to tolerate it ──────────────
	//

	public function testAFileWithARelativeIndexMayBeRearranged(): void
	{
		$bytes = $this->indexedAvi($this->infoList('INAM', 'A Clip'));
		$avi = AVIImage::fromString($bytes);
		self::assertTrue($avi->getCanRearrange());
		self::assertTrue($this->indexIsValid($bytes), 'the fixture itself is sound');

		$avi->setInfoValue(AVIImage::InfoComment, str_repeat('A long comment. ', 8));
		$out = $avi->toBinary();

		self::assertGreaterThan(strlen($bytes), strlen($out), 'the file grows by what was added');
		self::assertStringNotContainsString(RIFFChunkType::Junk, $out, 'and no padding is left behind');
		self::assertTrue($this->indexIsValid($out), 'the index still names what it points at');
		self::assertSame(str_repeat('A long comment. ', 8), AVIImage::fromString($out)->getInfoValue(AVIImage::InfoComment));
		self::assertSame('A Clip', AVIImage::fromString($out)->getInfoValue(AVIImage::InfoName));
	}

	public function testRearrangingShrinksAndRemovesWithoutPadding(): void
	{
		$bytes = $this->indexedAvi($this->infoList('INAM', str_repeat('A long title ', 4)));
		$avi = AVIImage::fromString($bytes);

		$avi->setInfoValue(AVIImage::InfoName, 'Short');
		$out = $avi->toBinary();
		self::assertLessThan(strlen($bytes), strlen($out), 'the file shrinks');
		self::assertStringNotContainsString(RIFFChunkType::Junk, $out);
		self::assertTrue($this->indexIsValid($out));

		$dropped = AVIImage::fromString($out);
		$dropped->setInfo([]);
		$gone = $dropped->toBinary();
		self::assertNull(AVIImage::fromString($gone)->getInfoValue(AVIImage::InfoName));
		self::assertStringNotContainsString(RIFFChunkType::Junk, $gone, 'removal leaves nothing behind either');
		self::assertTrue($this->indexIsValid($gone));

		// Removing what is not there changes nothing at all.
		$absent = AVIImage::fromString($gone);
		$absent->setXmpText(null);
		self::assertSame($gone, $absent->toBinary());
	}

	public function testANewChunkIsPlacedAheadOfTheMedia(): void
	{
		$avi = AVIImage::fromString($this->indexedAvi());
		$avi->setXmpText('<x:xmpmeta/>');
		$types = array_map(fn ($c) => $c->getType(), $avi->getRIFF()->getChunks());
		self::assertSame(
			[RIFFChunkType::RiffList, RIFFChunkType::XmpRiff, RIFFChunkType::RiffList, RIFFChunkType::Index],
			$types,
			'metadata belongs before the media, not after the index',
		);
		self::assertTrue($this->indexIsValid($avi->toBinary()));
	}

	public function testAFileWithNoIndexAtAllMayBeRearranged(): void
	{
		$bytes = $this->riff(
			AVIImage::FormType,
			$this->riffList(RIFFChunkType::HeaderList, $this->chunk(RIFFChunkType::AviHeader, $this->avih())),
			$this->riffList(RIFFChunkType::MovieList, $this->chunk('00dc', 'media')),
		);
		self::assertTrue(AVIImage::fromString($bytes)->getCanRearrange(), 'nothing addresses the media');
	}

	public function testAnAbsoluteIndexIsNotRearranged(): void
	{
		// The same file with an index measured from the start of the file instead.
		$relative = $this->indexedAvi();
		$absolute = str_replace(
			'00dc' . pack('V', 0x10) . pack('V', 4) . pack('V', 64),
			'00dc' . pack('V', 0x10) . pack('V', (int) strpos($relative, RIFFChunkType::MovieList) + 4) . pack('V', 64),
			$relative,
		);
		self::assertFalse(AVIImage::fromString($absolute)->getCanRearrange());
		self::assertTrue(AVIImage::fromString($relative)->getCanRearrange());
	}

	public function testAnOpenDmlIndexIsNotRearranged(): void
	{
		$direct = $this->riff(
			AVIImage::FormType,
			$this->riffList(
				RIFFChunkType::HeaderList,
				$this->chunk(RIFFChunkType::AviHeader, $this->avih()) . $this->chunk(RIFFChunkType::OpenDmlIndex, str_repeat("\0", 32)),
			),
			$this->riffList(RIFFChunkType::MovieList, $this->chunk('00dc', 'media')),
		);
		self::assertFalse(AVIImage::fromString($direct)->getCanRearrange(), 'a super-index holds absolute positions');

		$nested = $this->riff(
			AVIImage::FormType,
			$this->riffList(
				RIFFChunkType::HeaderList,
				$this->chunk(RIFFChunkType::AviHeader, $this->avih())
				. $this->riffList(RIFFChunkType::StreamList, $this->chunk(RIFFChunkType::OpenDmlIndex, str_repeat("\0", 32))),
			),
			$this->riffList(RIFFChunkType::MovieList, $this->chunk('00dc', 'media')),
		);
		self::assertFalse(AVIImage::fromString($nested)->getCanRearrange(), 'including one inside a stream list');
	}

	public function testAnUnreadableMediaListIsNotRearranged(): void
	{
		// A deferred media list has not been read, so nothing can be proven about it.
		$bytes = $this->indexedAvi();
		$lazy = AVIImage::fromStreamLazy(TestIOHelper::dataResource($bytes));
		self::assertFalse($lazy->getCanRearrange());

		// Nor can a file whose index is too short to hold an entry, or which has no media.
		$short = $this->riff(
			AVIImage::FormType,
			$this->riffList(RIFFChunkType::MovieList, $this->chunk('00dc', 'media')),
			$this->chunk(RIFFChunkType::Index, 'tiny'),
		);
		self::assertFalse(AVIImage::fromString($short)->getCanRearrange());
		$noMedia = $this->riff(AVIImage::FormType, $this->chunk(RIFFChunkType::Index, str_repeat("\0", 16)));
		self::assertFalse(AVIImage::fromString($noMedia)->getCanRearrange());
	}

	public function testAnEmptyMediaListIsNotRearranged(): void
	{
		$bytes = $this->riff(
			AVIImage::FormType,
			$this->riffList(RIFFChunkType::MovieList),
			$this->chunk(RIFFChunkType::Index, str_repeat("\0", 16)),
		);
		self::assertFalse(AVIImage::fromString($bytes)->getCanRearrange(), 'there is no first chunk to check against');
	}

	//
	// ─── Streaming ───────────────────────────────────────────────────────────
	//

	public function testLazyReadDefersTheMediaAndRewritesFaithfully(): void
	{
		$bytes = $this->avi($this->infoList('INAM', 'Streamed'));
		$avi = AVIImage::fromStreamLazy(TestIOHelper::dataResource($bytes));
		self::assertSame(320, $avi->getWidth());
		self::assertSame('Streamed', $avi->getInfoValue(AVIImage::InfoName));

		$movi = $avi->getRIFF()->getChunks()[2];
		self::assertNotNull($movi->getDeferredRange(), 'the media list is never materialized');
		self::assertNotInstanceOf(RIFFList::class, $movi);

		$target = TestIOHelper::memoryResource();
		$avi->streamTo($target);
		rewind($target);
		self::assertSame($bytes, (string) stream_get_contents($target));
	}

	public function testLazyReadEditsMetadataWithoutMovingTheMedia(): void
	{
		$bytes = $this->avi();
		$source = TestIOHelper::dataResource($bytes);
		$avi = AVIImage::fromStreamLazy($source);
		$avi->setInfoValue(AVIImage::InfoArtist, 'Streamer');

		$target = TestIOHelper::memoryResource();
		$avi->streamTo($target);
		rewind($target);
		$out = (string) stream_get_contents($target);
		self::assertSame($this->moviOffset($bytes), $this->moviOffset($out));
		self::assertSame('Streamer', AVIImage::fromString($out)->getInfoValue(AVIImage::InfoArtist));
	}

	public function testLazyReadRefusesANonAvi(): void
	{
		$this->expectException(\UnexpectedValueException::class);
		AVIImage::fromStreamLazy(TestIOHelper::dataResource('RIFF' . pack('V', 4) . 'WAVE'));
	}

	//
	// ─── Privacy ─────────────────────────────────────────────────────────────
	//

	private function privateAvi(): string
	{
		return $this->avi(
			$this->infoList(
				'IART',
				'A Director',
				'ICOP',
				'(c) Someone',
				'INAM',
				'A Clip',
				'ICMT',
				'Filmed at home',
				'ICRD',
				'2026-09-21',
				'ISFT',
				'Some Editor 1.0',
			),
			$this->chunk(RIFFChunkType::DigitizationTime, "Mon Sep 21 10:00:00 2026\0"),
		);
	}

	public function testScrubbingByCategoryIsIsolated(): void
	{
		$avi = AVIImage::fromString($this->privateAvi());
		self::assertSame(2, $avi->clearPrivateData(PrivacyCategory::Author));
		$info = $avi->getInfo();
		self::assertArrayNotHasKey('IART', $info);
		self::assertArrayNotHasKey('ICOP', $info);
		self::assertSame('A Clip', $info['INAM'], 'another category is untouched');
		self::assertSame('Some Editor 1.0', $info['ISFT']);

		$avi = AVIImage::fromString($this->privateAvi());
		self::assertSame(2, $avi->clearPrivateData(PrivacyCategory::Timestamp));
		self::assertArrayNotHasKey('ICRD', $avi->getInfo());
		self::assertNull($avi->getDigitizationTime());
		self::assertSame('A Director', $avi->getInfoValue(AVIImage::InfoArtist));

		$avi = AVIImage::fromString($this->privateAvi());
		self::assertSame(1, $avi->clearPrivateData(PrivacyCategory::Software));
		self::assertArrayNotHasKey('ISFT', $avi->getInfo());
	}

	public function testScrubbingEverythingLeavesThePlayableFacts(): void
	{
		$bytes = $this->privateAvi();
		$avi = AVIImage::fromString($bytes);
		self::assertGreaterThan(0, $avi->clearPrivateData());
		$out = $avi->toBinary();
		$round = AVIImage::fromString($out);

		self::assertSame([], $round->getInfo());
		self::assertNull($round->getDigitizationTime());
		self::assertSame(320, $round->getWidth(), 'the video itself still describes itself');
		self::assertSame(12, $round->getTotalFrames());
		self::assertSame($this->moviOffset($bytes), $this->moviOffset($out), 'and the media never moved');

		self::assertSame(0, $round->clearPrivateData(), 'a scrub is idempotent');
	}

	public function testScrubbingAFileWithNothingPrivateChangesNothing(): void
	{
		$bytes = $this->avi();
		$avi = AVIImage::fromString($bytes);
		self::assertSame(0, $avi->clearPrivateData());
		self::assertSame($bytes, $avi->toBinary());
	}

	public function testScrubbingReachesTheXmpCarrier(): void
	{
		$avi = AVIImage::fromString($this->avi());
		$xmp = XMP::blank();
		$xmp->setProperty(XMP::NS_DC, 'creator', 'A Director');
		$avi->setXMP($xmp);
		self::assertGreaterThan(0, $avi->clearPrivateData(PrivacyCategory::Author));
		self::assertNull($avi->getXMP()?->getProperty(XMP::NS_DC, 'creator'));
	}

	public function testChunksCanBeReplacedWholesale(): void
	{
		$avi = AVIImage::fromString($this->avi());
		$riff = $avi->getRIFF();
		$riff->setChunks([new ImageChunk('JUNK', 4, 0, 'keep')]);
		self::assertCount(1, $riff->getChunks());
		self::assertSame('keep', $riff->getChunks()[0]->getData());
	}

	public function testTheSmallestSufficientPaddingRunTakesTheChunk(): void
	{
		// Two runs can hold the 20-byte chunk: 208 bytes with 188 to spare, and 28 with 8.
		// Best fit takes the tighter one, leaving the larger run whole for a larger write.
		$bytes = $this->avi(
			$this->chunk(RIFFChunkType::Junk, str_repeat("\0", 200)),
			$this->chunk(RIFFChunkType::Junk, str_repeat("\0", 20)),
		);
		$avi = AVIImage::fromString($bytes);
		self::assertFalse($avi->getCanRearrange());

		$avi->setXmpText('<x:xmpmeta/>');
		$out = $avi->toBinary();

		self::assertSame(strlen($bytes), strlen($out), 'the padding paid for it');
		self::assertSame($this->moviOffset($bytes), $this->moviOffset($out));
		self::assertSame('<x:xmpmeta/>', AVIImage::fromString($out)->getXmpText());

		$chunks = AVIImage::fromString($out)->getRIFF()->getChunks();
		self::assertSame(
			['LIST', RIFFChunkType::Junk, RIFFChunkType::XmpRiff, RIFFChunkType::Junk, 'LIST', RIFFChunkType::Index],
			array_map(fn ($c) => $c->getType(), $chunks),
			'the second, tighter run took the chunk',
		);
		self::assertSame(200, $chunks[1]->getSize(), 'the larger run is untouched');
	}

	//
	// ─── Every place of a file that can hold bytes ───────────────────────────
	//

	/** A `strh` of 56 bytes: the stream header, ending with the frame rectangle as four shorts. */
	private function strh(): string
	{
		return 'vids' . 'MJPG' . pack('VvvVVVVVVVV', 0, 0, 0, 0, 1, 5, 0, 2, 0, 0, 0) . pack('v4', 0, 0, 64, 48);
	}

	/** A `BITMAPINFOHEADER` of 40 bytes. */
	private function strf(): string
	{
		return pack('VVVvv', 40, 64, 48, 1, 24) . 'MJPG' . str_repeat("\0", 20);
	}

	/** Writes a file through the lazy reader, as `streamTo()` gives it. */
	private function streamed(AVIImage $avi): string
	{
		$out = TestIOHelper::dataResource('');
		$avi->streamTo($out);
		rewind($out);
		return (string) stream_get_contents($out);
	}

	/**
	 * An AVI with a canary in every place its writer may put bytes of its own choosing: past
	 * the end of each header structure, in the header's own lists and chunks, in second
	 * lists, between the frames and after the entries of the index.
	 */
	private function placesAvi(): string
	{
		$superIndex = pack('vvV', 4, 0, 0) . '00dc' . str_repeat("\0", 12);
		$strl = $this->riffList(
			'strl',
			$this->chunk('strh', $this->strh() . 'SECRET-strh.tail'),
			$this->chunk('strf', $this->strf() . 'KEEP-strf.extra'),
			$this->chunk('strd', 'KEEP-strd.codec'),
			$this->chunk('strn', "SECRET-strn\0"),
			$this->chunk('indx', $superIndex . 'SECRET-indx.tail'),
			$this->chunk('vprp', 'SECRET-vprp'),
		);
		$hdrl = $this->riffList(
			RIFFChunkType::HeaderList,
			$this->chunk(RIFFChunkType::AviHeader, $this->avih() . 'SECRET-avih.tail'),
			$strl,
			$this->riffList('strl', $this->chunk('strh', $this->strh()), $this->chunk('strf', $this->strf())),   // the sound, stream 01
			$this->riffList('odml', $this->chunk('dmlh', pack('V', 2) . 'SECRET-dmlh.reserved')),
			$this->chunk(RIFFChunkType::DigitizationTime, "SECRET-hdrl.IDIT\0"),
			$this->riffList(RIFFChunkType::InfoList, $this->chunk('IART', "SECRET-hdrl.INFO\0")),
		);
		$top = $this->infoList('IART', 'SECRET-top.IART', 'ICRD', '2026-01-02')
			. $this->riffList('exif', $this->chunk('ever', '0230'), $this->chunk('ecor', "SECRET-exif\0"))
			. $this->riffList('exif', $this->chunk('ever', '0230'), $this->chunk('ecor', "SECRET-exif2\0"))
			. $this->chunk('ds64', 'SECRET-ds64')
			. $this->chunk('indx', 'SECRET-top.indx')
			. $this->chunk('LIST', 'SE')
			. $this->riffList('xtra', $this->chunk('note', 'SECRET-xtra'))
			. $this->chunk(RIFFChunkType::Junk, str_repeat("\0", 64));
		$between = $this->chunk(RIFFChunkType::Junk, 'SECRET-movi.JUNK')
			. $this->infoList('ICMT', 'SECRET-movi.INFO')
			. $this->chunk(RIFFChunkType::Junk, str_repeat("\0", 6))
			. $this->chunk('note', 'SECRET-movi.note');
		$record = $this->riffList('rec ', $this->chunk('00dc', 'FRAME1..'), $this->chunk('note', 'SECRET-rec.note'), $this->chunk('01wb', 'SOUND1..'));
		$movi = $this->riffList(RIFFChunkType::MovieList, $this->chunk('ix00', 'INDEX0..'), $this->chunk('00dc', 'FRAME0..'), $between, $record, 'SECR');
		$index = $this->chunk(RIFFChunkType::Index, '00dc' . pack('V3', 0x10, 0x7000, 8) . 'rec ' . pack('V3', 0x10, 0x7100, 8) . 'SECRET-idx1.slack');
		return $this->riff(
			AVIImage::FormType,
			$hdrl,
			$top,
			$movi,
			$this->riffList(RIFFChunkType::MovieList, $this->chunk(RIFFChunkType::Junk, 'SECRET-movi2')),
			$this->riffList(RIFFChunkType::HeaderList, $this->chunk('strn', "SECRET-hdrl2.strn\0")),
			$index,
		);
	}

	public function testTheSizeTableOfA64BitFileIsItsOwnAndNoOtherFiles(): void
	{
		$rest = $this->riffList(RIFFChunkType::HeaderList, $this->chunk(RIFFChunkType::AviHeader, $this->avih()))
			. $this->riffList(RIFFChunkType::MovieList, $this->chunk('00dc', 'FRAME0..'));
		// The table states the length of the container, as a write of it does.
		$table = $this->chunk('ds64', pack('P', 4 + 36 + strlen($rest)) . str_repeat("\0", 20));
		// In a file of the 64-bit form the table is how its sizes are read: nothing to report.
		$wide = 'RF64' . substr($this->riff(AVIImage::FormType, $table, $rest), 4);
		$avi = AVIImage::fromString($wide);
		self::assertTrue($avi->getRIFF()->getIsSize64());
		self::assertSame([], $avi->getUnreadData());
		self::assertSame(0, $avi->clearPrivateData(PrivacyCategory::Unread));
		self::assertSame(bin2hex($wide), bin2hex($avi->toBinary()));
		// In any other file a chunk of that name is one more chunk nothing here knows.
		$plain = AVIImage::fromString($this->riff(AVIImage::FormType, $table, $rest));
		self::assertSame(['chunks of unknown purpose'], array_keys($plain->getUnreadData()));
		self::assertSame(1, $plain->clearPrivateData(PrivacyCategory::UnknownBlock));
		self::assertSame([], $plain->getUnreadData());
	}

	public function testEveryPlaceOfAFileIsExaminedByAScrub(): void
	{
		$bytes = $this->placesAvi();
		$avi = AVIImage::fromString($bytes);
		self::assertSame([
			'lists after the first of their kind' => '3 chunks, 92 bytes: a second list, where only the first is read',
			'chunks of unknown purpose' => '2 chunks, 26 bytes: not a chunk this library knows',
			'lists of unknown purpose' => '2 chunks, 26 bytes: not a list this library knows',
			'bytes after the end of a header chunk' => '4 chunks, 84 bytes: past what the chunk is defined to hold',
			'lists in the header not read' => '1 chunk, 30 bytes: a list where the header has none this library reads',
			'header chunks of unknown purpose' => '1 chunk, 11 bytes: not a chunk of the header this library knows',
			'index bytes that are no entry' => '17 bytes after the last entry of the index that names a chunk of the media',
			AVIImage::StrayMediaChunks => '5 chunks, 81 bytes: not a frame, an index or padding',
		], $avi->getUnreadData());

		self::assertGreaterThan(0, $avi->clearPrivateData());
		$out = $avi->toBinary();
		self::assertStringNotContainsString('SECRET', $out);
		self::assertStringContainsString('KEEP-strf.extra', $out, 'what a stream keeps for its codec stays');
		self::assertStringContainsString('KEEP-strd.codec', $out);
		foreach (['FRAME0..', 'FRAME1..', 'SOUND1..', 'INDEX0..'] as $media) {
			self::assertSame(strpos($bytes, $media), strpos($out, $media), 'the media is where it was');
		}
		$round = AVIImage::fromString($out);
		self::assertSame([], $round->getUnreadData());
		self::assertSame(0, $round->clearPrivateData(), 'a scrub is idempotent');
		self::assertSame(320, $round->getWidth());

		// The lazy reader leaves the media in its source, goes through it there and
		// writes the same file.
		$lazy = AVIImage::fromStreamLazy(TestIOHelper::dataResource($bytes));
		self::assertSame(AVIImage::fromString($bytes)->getUnreadData(), $lazy->getUnreadData());
		$lazy->clearPrivateData();
		self::assertSame($out, $this->streamed($lazy));
		self::assertSame($out, $lazy->toBinary());
	}

	public function testOneCategoryRemovesTheTimeInTheHeaderAndLeavesTheRest(): void
	{
		$bytes = $this->placesAvi();
		$avi = AVIImage::fromString($bytes);
		self::assertSame('SECRET-hdrl.IDIT', $avi->getDigitizationTime(), 'read from the header where the top level has none');
		self::assertSame(2, $avi->clearPrivateData(PrivacyCategory::Timestamp), 'the date tag and the time in the header');
		$out = $avi->toBinary();
		self::assertSame(strlen($bytes), strlen($out));
		self::assertStringNotContainsString('SECRET-hdrl.IDIT', $out);
		self::assertStringNotContainsString('2026-01-02', $out);
		self::assertStringContainsString('SECRET-strn', $out);
		self::assertStringContainsString('SECRET-movi.note', $out);
		self::assertNull(AVIImage::fromString($out)->getDigitizationTime());
	}

	public function testTheTimeInTheHeaderIsWrittenWhereItLies(): void
	{
		$hdrl = fn (string ...$more): string => $this->riffList(RIFFChunkType::HeaderList, $this->chunk(RIFFChunkType::AviHeader, $this->avih()), ...$more);
		$tail = $this->riffList(RIFFChunkType::MovieList, $this->chunk('00dc', 'FRAME0..')) . $this->chunk(RIFFChunkType::Index, '00dc' . str_repeat("\x22", 12));
		$time = fn (string $text): string => $this->chunk(RIFFChunkType::DigitizationTime, $text);
		$bytes = $this->riff(AVIImage::FormType, $hdrl($time("Fri Jan 02 03:04:05 2026\n\0"), $time("Sat Jan 03 2026\0")), $tail);

		// No longer than the one in the header: written there, at the length that had,
		// and a second one there becomes padding.
		$avi = AVIImage::fromString($bytes);
		$avi->setDigitizationTime('Mon Feb 02 2026');
		$out = $avi->toBinary();
		self::assertSame(strlen($bytes), strlen($out));
		self::assertSame($this->moviOffset($bytes), $this->moviOffset($out));
		self::assertStringNotContainsString('Jan', $out);
		$round = AVIImage::fromString($out);
		self::assertSame('Mon Feb 02 2026', $round->getDigitizationTime());
		self::assertNull($round->getRIFF()->getChunk(RIFFChunkType::DigitizationTime), 'still in the header');
		self::assertSame([RIFFChunkType::AviHeader, RIFFChunkType::DigitizationTime, RIFFChunkType::Junk], array_map(static fn (ImageChunk $chunk): string => $chunk->getType(), $round->getRIFF()->getList(RIFFChunkType::HeaderList)->getChunks()));

		// Longer: it goes to the top level, and the header states none.
		$avi = AVIImage::fromString($bytes);
		$avi->setDigitizationTime('Monday the second of February, 2026, in the afternoon');
		$out = $avi->toBinary();
		self::assertSame($this->moviOffset($bytes), $this->moviOffset($out));
		self::assertStringNotContainsString('Jan', $out);
		$round = AVIImage::fromString($out);
		self::assertSame('Monday the second of February, 2026, in the afternoon', $round->getDigitizationTime());
		self::assertNotNull($round->getRIFF()->getChunk(RIFFChunkType::DigitizationTime));

		// Removed: from the header as well.
		$avi = AVIImage::fromString($bytes);
		$avi->setDigitizationTime(null);
		$out = $avi->toBinary();
		self::assertSame(strlen($bytes), strlen($out));
		self::assertStringNotContainsString('Jan', $out);
		self::assertNull(AVIImage::fromString($out)->getDigitizationTime());

		// One at the top level is the one read, and the one written.
		$both = $this->riff(AVIImage::FormType, $hdrl($time("Fri Jan 02 2026\0")), $time("Sun Jan 04 2026\0"), $tail);
		$avi = AVIImage::fromString($both);
		self::assertSame('Sun Jan 04 2026', $avi->getDigitizationTime());
		$avi->setDigitizationTime('Tue Feb 03 2026');
		$round = AVIImage::fromString($avi->toBinary());
		self::assertSame('Tue Feb 03 2026', $round->getDigitizationTime());
		self::assertStringNotContainsString('Jan', $round->toBinary());
	}

	public function testATagListKeepsItsOrderItsRepeatsAndItsByteOrder(): void
	{
		$list = $this->chunk('INAM', "first\0") . $this->chunk('IART', "artist\0") . $this->chunk('INAM', "second\0") . $this->chunk('ICMT', "\xFF\xFEh\0");
		$bytes = $this->avi($this->riffList(RIFFChunkType::InfoList, $list));
		$avi = AVIImage::fromString($bytes);
		self::assertSame('first', $avi->getInfoValue('INAM'), 'the first of an id is the tag');

		// Removing a tag the list lacks, or setting nothing, writes nothing.
		$avi->setInfoValue('ISFT', null);
		self::assertSame($bytes, $avi->toBinary());

		// A tag is replaced where it stands, and the second of its id goes.
		$avi->setInfoValue('INAM', 'title');
		$tags = AVIImage::fromString($avi->toBinary())->getRIFF()->getList(RIFFChunkType::InfoList)->getChunks();
		self::assertSame(['INAM', 'IART', 'ICMT'], array_map(static fn (ImageChunk $chunk): string => $chunk->getType(), $tags));
		self::assertSame("title\0", $tags[0]->getData());
		self::assertSame("\xFF\xFEh\0", $tags[2]->getData(), 'a tag that was not set keeps its bytes');

		// A new one is added at the end, and the last removed takes the list with it.
		$avi->setInfoValue('ISFT', 'writer');
		self::assertSame('writer', AVIImage::fromString($avi->toBinary())->getInfoValue('ISFT'));
		foreach (['INAM', 'IART', 'ICMT', 'ISFT'] as $id) {
			$avi->setInfoValue($id, null);
		}
		self::assertNull(AVIImage::fromString($avi->toBinary())->getRIFF()->getList(RIFFChunkType::InfoList));

		// In a big-endian container the list is written big-endian.
		$big = 'RIFX' . pack('N', 4 + 8 + 4 + 8 + 6) . AVIImage::FormType . 'LIST' . pack('N', 4 + 8 + 6) . RIFFChunkType::InfoList . 'INAM' . pack('N', 6) . "title\0";
		$avi = AVIImage::fromString($big);
		$avi->setInfo(['INAM' => 'other', 'IART' => 'someone']);
		$round = AVIImage::fromString($avi->toBinary());
		self::assertSame(['INAM' => 'other', 'IART' => 'someone'], $round->getInfo());
		self::assertStringContainsString('IART' . pack('N', 8) . "someone\0", $round->toBinary());
	}

	public function testAHeaderChunkIsHeldToTheLengthItIsDefinedToHave(): void
	{
		$stream = fn (string ...$chunks): string => $this->riffList(
			RIFFChunkType::HeaderList,
			$this->chunk(RIFFChunkType::AviHeader, $this->avih()),
			$this->riffList('strl', $this->chunk('strh', $this->strh()), $this->chunk('strf', $this->strf()), ...$chunks),
		);
		$file = fn (string $hdrl): string => $this->riff(AVIImage::FormType, $hdrl, $this->riffList(RIFFChunkType::MovieList, $this->chunk('00dc', 'FRAME0..')));
		$video = static fn (int $fields, int $first = 4): string => pack('V9', 1, 0, 60, 640, $first, 0x00040003, 640, 480, $fields)
			. str_repeat(pack('V8', 480, 640, 480, 640, 0, 0, 0, 0), min($fields, 3));

		// The frame rectangle a stream header may end with, an index and its entries, and
		// video properties of one field or two: each as long as it is defined to be.
		$sound = $this->chunk('strh', substr($this->strh(), 0, 48) . pack('V4', 0, 0, 320, 240));
		$whole = $file($this->riffList(
			RIFFChunkType::HeaderList,
			$this->chunk(RIFFChunkType::AviHeader, $this->avih()),
			$this->riffList('strl', $sound, $this->chunk('strf', $this->strf()), $this->chunk('indx', pack('vvV', 4, 0, 1) . '00dc' . str_repeat("\0", 12) . pack('PVV', 2048, 32, 1)), $this->chunk('vprp', $video(2))),
			$this->riffList('strl', $this->chunk('strh', $this->strh()), $this->chunk('indx', 'short'), $this->chunk('vprp', $video(1))),
			$this->riffList('odml', $this->chunk('dmlh', pack('V', 2) . str_repeat("\0", 244))),
		));
		$avi = AVIImage::fromString($whole);
		self::assertSame([], $avi->getUnreadData());
		self::assertSame(0, $avi->clearPrivateData());
		self::assertSame($whole, $avi->toBinary());

		// Bytes past that are no part of it: made zeros where they lie.
		$avi = AVIImage::fromString($file($stream($this->chunk('vprp', $video(1) . 'SECRET-tail'))));
		self::assertSame(['bytes after the end of a header chunk' => '1 chunk, 11 bytes: past what the chunk is defined to hold'], $avi->getUnreadData());
		self::assertSame(1, $avi->clearPrivateData(PrivacyCategory::UnknownBlock));
		self::assertStringNotContainsString('SECRET', $avi->toBinary());
		self::assertSame(strlen($file($stream($this->chunk('vprp', $video(1) . 'SECRET-tail')))), strlen($avi->toBinary()));
		self::assertSame([], AVIImage::fromString($avi->toBinary())->getUnreadData());

		// Video properties whose numbers are none a picture has, or of more fields than a
		// frame, are no video properties at all.
		foreach ([$video(3), $video(1, 0x45524345), 'SECRET'] as $odd) {
			$avi = AVIImage::fromString($file($stream($this->chunk('vprp', $odd))));
			self::assertSame(['header chunks of unknown purpose'], array_keys($avi->getUnreadData()));
			self::assertSame(1, $avi->clearPrivateData(PrivacyCategory::UnknownBlock));
			self::assertSame([RIFFChunkType::Junk], array_values(array_filter(
				array_map(static fn (ImageChunk $chunk): string => $chunk->getType(), AVIImage::fromString($avi->toBinary())->getRIFF()->getList(RIFFChunkType::HeaderList)->getList('strl')->getChunks()),
				static fn (string $type): bool => !in_array($type, ['strh', 'strf'], true),
			)));
		}
	}

	public function testChunksInTheMediaThatAreNoMediaBecomePadding(): void
	{
		$stray = $this->chunk('note', 'SECRET-a') . $this->chunk('note', 'SECRET-b');
		$zeros = $this->chunk(RIFFChunkType::Junk, str_repeat("\0", 8));
		$record = $this->riffList('rec ', $this->chunk('00dc', 'FRAME1..'), $this->chunk('LIST', 'SECRET-rec'));
		$movi = $this->riffList(RIFFChunkType::MovieList, $this->chunk('00dc', 'FRAME0..'), $stray, $zeros, $record, $this->chunk('note', 'SECRET-c'), "\x01\x02");
		$bytes = $this->riff(AVIImage::FormType, $this->riffList(RIFFChunkType::HeaderList, $this->chunk(RIFFChunkType::AviHeader, $this->avih())), $movi);

		$avi = AVIImage::fromString($bytes);
		self::assertSame([AVIImage::StrayMediaChunks => '5 chunks, 36 bytes: not a frame, an index or padding'], $avi->getUnreadData());
		self::assertSame(1, $avi->clearPrivateData(PrivacyCategory::UnknownBlock));
		$out = $avi->toBinary();
		self::assertSame(strlen($bytes), strlen($out));
		self::assertStringNotContainsString('SECRET', $out);
		self::assertSame(strpos($bytes, 'FRAME1..'), strpos($out, 'FRAME1..'));
		self::assertStringContainsString(RIFFChunkType::Junk . pack('V', strlen($stray) - 8) . str_repeat("\0", strlen($stray) - 8) . $zeros, $out, 'chunks side by side become one run of padding');
		self::assertSame([], AVIImage::fromString($out)->getUnreadData());

		// Left in its source, the media is patched there: the same bytes, and none of it read whole.
		$lazy = AVIImage::fromStreamLazy(TestIOHelper::dataResource($bytes));
		self::assertSame(AVIImage::fromString($bytes)->getUnreadData(), $lazy->getUnreadData());
		$lazy->clearPrivateData(PrivacyCategory::UnknownBlock);
		self::assertSame($out, $this->streamed($lazy));

		// Media with nothing in it but media is left as it is, read either way.
		$clean = $this->riff(AVIImage::FormType, $this->riffList(RIFFChunkType::MovieList, $this->chunk('00dc', 'FRAME0..'), $zeros));
		self::assertSame([], AVIImage::fromString($clean)->getUnreadData());
		$lazy = AVIImage::fromStreamLazy(TestIOHelper::dataResource($clean));
		self::assertSame([], $lazy->getUnreadData());
		self::assertSame($clean, $this->streamed($lazy));
	}

	public function testAChunkOfAStreamTheMovieDoesNotHaveIsNoMedia(): void
	{
		// What a chunk of a stream holds is the stream's and is never read, so a chunk was
		// taken for one by the form of its id alone: named for the hundredth stream of a
		// movie of one, it is played by nothing, and a scrub of everything kept it.
		$hdrl = fn (int $streams): string => $this->riffList(
			RIFFChunkType::HeaderList,
			$this->chunk(RIFFChunkType::AviHeader, $this->avih()),
			...array_fill(0, $streams, $this->riffList('strl', $this->chunk('strh', $this->strh()), $this->chunk('strf', $this->strf()))),
		);
		$movi = $this->riffList(
			RIFFChunkType::MovieList,
			$this->chunk('00dc', 'FRAME0..'),
			$this->chunk('99zz', 'SECRET-a'),
			$this->chunk('01wb', 'SOUND-01'),
			$this->chunk('0Adc', 'SECRET-b'),
			$this->chunk('ix07', 'SECRET-c'),
			$this->chunk('00dc', 'FRAME1..'),
		);
		$segment = $this->riff('AVIX', $this->riffList(RIFFChunkType::MovieList, $this->chunk('00dc', 'FRAME2..'), $this->chunk('05dc', 'SECRET-d')));
		$bytes = $this->riff(AVIImage::FormType, $hdrl(2), $movi) . $segment;

		$outputs = [];
		foreach ([AVIImage::fromString($bytes), AVIImage::fromStreamLazy(TestIOHelper::dataResource($bytes))] as $avi) {
			self::assertSame([AVIImage::StrayMediaChunks => '4 chunks, 32 bytes: not a frame, an index or padding'], $avi->getUnreadData());
			self::assertSame(1, $avi->clearPrivateData());
			$outputs[] = $this->streamed($avi);
		}
		[$out, $lazy] = $outputs;
		self::assertSame($out, $lazy, 'media left in its source is gone through the same way');
		self::assertSame(strlen($bytes), strlen($out));
		self::assertStringNotContainsString('SECRET', $out);
		self::assertSame(
			array_map(fn (string $media): int|false => strpos($bytes, $media), ['FRAME0..', 'SOUND-01', 'FRAME1..', 'FRAME2..']),
			array_map(fn (string $media): int|false => strpos($out, $media), ['FRAME0..', 'SOUND-01', 'FRAME1..', 'FRAME2..']),
			'the chunks of the streams the movie has are where they were',
		);
		self::assertSame([], AVIImage::fromString($out)->getUnreadData());

		// With one stream the sound is no stream's either; with ten, only the hundredth is not.
		$count = fn (int $streams): string => AVIImage::fromString($this->riff(AVIImage::FormType, $hdrl($streams), $movi))->getUnreadData()[AVIImage::StrayMediaChunks];
		self::assertStringStartsWith('4 chunks, ', $count(1));
		self::assertStringStartsWith('2 chunks, ', $count(10), 'digits that are a decimal number are read as one');
		// A header that lists no stream says nothing about which chunks are one's.
		self::assertSame([], AVIImage::fromString($this->riff(AVIImage::FormType, $hdrl(0), $movi))->getUnreadData());
	}

	public function testAMovieCutShortIsWrittenTheSameByBothReaders(): void
	{
		// A movie that was cut off inside its media is read by both readers with what there
		// is of it, and its last chunk is written without the byte of padding the file did
		// not have.  A scrub that put padding in the media made a new chunk of the list where
		// it was left in its source, which was no longer the chunk read as the last: so the
		// lazy reader wrote a file one byte longer than the reader of a whole file did.
		$bytes = $this->riff(
			AVIImage::FormType,
			$this->riffList(RIFFChunkType::HeaderList, $this->chunk(RIFFChunkType::AviHeader, $this->avih())),
			$this->riffList(RIFFChunkType::MovieList, $this->chunk('00dc', 'FRAME0..'), $this->chunk('note', 'SECRET-stray'), $this->chunk('00dc', 'FRAME1.'), $this->chunk('00dc', 'FRAME2..')),
		);
		$cuts = [
			strpos($bytes, 'FRAME0..') + 3,
			strpos($bytes, 'SECRET-stray') + 5,
			strpos($bytes, 'SECRET-stray') + 14,   // two bytes into the header of the next chunk
			strpos($bytes, 'FRAME1.') + 4,
			strpos($bytes, 'FRAME1.') + 7,          // a whole chunk of odd length, and no byte after it
			strpos($bytes, 'FRAME2..') + 1,
		];
		$faults = [];
		foreach ($cuts as $cut) {
			$part = substr($bytes, 0, $cut);
			$whole = AVIImage::fromString($part);
			$lazy = AVIImage::fromStreamLazy(TestIOHelper::dataResource($part));
			$removed = [$whole->clearPrivateData(), $lazy->clearPrivateData()];
			$out = $whole->toBinary();
			if ($this->streamed($lazy) !== $out || strlen($out) !== $cut || $removed[0] !== $removed[1] || str_contains($out, 'SECRET')) {
				$faults[] = $cut;
			}
		}
		self::assertSame([], $faults, 'the lengths at which the two readers disagree, or write a file of another length');
	}

	public function testEveryPairingOfPacketsThatReadAndPacketsThatDoNotIsScrubbedInOnePass(): void
	{
		// A removal names the chunks it removes.  One that looked again for chunks of its
		// kind found, once the first packet had gone, that the second was no longer a
		// second copy, and left it: of two packets that do not read, a scrub kept one.
		$packet = function (bool $reads, int $n): string {
			$xmp = new XMP();
			$xmp->setProperty(XMP::NS_DC, 'creator', "SECRET-$n");
			return $this->chunk(RIFFChunkType::XmpRiff, $reads ? $xmp->toPacketText() : "SECRET-$n that is no packet");
		};
		$faults = [];
		foreach (['gg', 'gb', 'bg', 'bb', 'bgb', 'bbb', 'gbg'] as $pairing) {
			$chunks = [];
			foreach (str_split($pairing) as $n => $form) {
				$chunks[] = $packet($form === 'g', $n);
			}
			// Ahead of the media, where a chunk that goes leaves padding; and after it.
			foreach (['ahead' => $this->avi(...$chunks), 'after' => $this->avi() . implode('', $chunks)] as $where => $bytes) {
				$bytes = substr_replace($bytes, pack('V', strlen($bytes) - 8), 4, 4);
				$avi = AVIImage::fromString($bytes);
				$avi->clearPrivateData();
				$out = $avi->toBinary();
				$again = AVIImage::fromString($out);
				if (str_contains($out, 'SECRET') || $again->getUnreadData() !== [] || $again->clearPrivateData() !== 0) {
					$faults[] = "$pairing $where";
				}
			}
		}
		self::assertSame([], $faults);

		// A packet that does not read is removed, and the one after it that does is kept.
		$avi = AVIImage::fromString($this->avi($packet(false, 1), $this->chunk(RIFFChunkType::XmpRiff, XMP::blank()->toPacketText())));
		self::assertSame(1, $avi->clearPrivateData(PrivacyCategory::UnreadCarrier));
		self::assertNotNull($avi->getXMP());
	}

	public function testAListSetterRefusesWhatItCannotWrite(): void
	{
		// A list was taken as it came, and a value that is no text or no chunk stopped the
		// next write with an Error: the file could no longer be written at all.
		$avi = AVIImage::fromString($bytes = $this->avi($this->infoList('IART', 'An Artist')));
		$refused = [
			'a tag that is a list' => fn () => $avi->setInfo(['INAM' => 'A Name', 'IART' => []]),
			'a tag that is nothing' => fn () => $avi->setInfo(['IART' => null]),
			'a chunk that is text' => fn () => $avi->getRIFF()->setChunks(['x']),
			'a chunk of a list that is a number' => fn () => $avi->getRIFF()->getList(RIFFChunkType::InfoList)->setChunks([1]),
		];
		$faults = [];
		foreach ($refused as $what => $set) {
			try {
				$set();
				$faults[] = "$what: taken";
			} catch (\InvalidArgumentException) {
				if ($avi->toBinary() !== $bytes) {
					$faults[] = "$what: the file was changed";
				}
			}
		}
		self::assertSame([], $faults);

		// A number is text once it is written.
		$avi->setInfo(['IDPI' => 300, 'ILGT' => 1.5]);
		self::assertSame(['IDPI' => '300', 'ILGT' => '1.5'], $avi->getInfo());
	}

	public function testTheSegmentsOfAnOpenDmlMovieAreGoneThrough(): void
	{
		$first = $this->riff(AVIImage::FormType, $this->riffList(RIFFChunkType::HeaderList, $this->chunk(RIFFChunkType::AviHeader, $this->avih())), $this->riffList(RIFFChunkType::MovieList, $this->chunk('00dc', 'FRAME0..')));
		$segment = $this->riff(
			'AVIX',
			$this->riffList(RIFFChunkType::MovieList, $this->chunk('00dc', 'FRAME1..')),
			$this->chunk(RIFFChunkType::Junk, 'SECRET-junk'),
			$this->infoList('IART', 'SECRET-info'),
			$this->chunk('note', 'SECRET-note'),
		);
		$bytes = $first . $segment . $this->riff('AVIX', $this->riffList(RIFFChunkType::MovieList, $this->chunk('00dc', 'FRAME2..')));

		foreach ([AVIImage::fromString($bytes), AVIImage::fromStreamLazy(TestIOHelper::dataResource($bytes))] as $avi) {
			self::assertTrue($avi->getHasMovieSegments());
			self::assertSame([AVIImage::StrayMediaChunks => '3 chunks, 46 bytes: not a frame, an index or padding'], $avi->getUnreadData());
			self::assertSame(1, $avi->clearPrivateData());
			$out = $this->streamed($avi);
			self::assertSame(strlen($bytes), strlen($out));
			self::assertStringNotContainsString('SECRET', $out);
			self::assertSame(strpos($bytes, 'FRAME2..'), strpos($out, 'FRAME2..'), 'no frame of a later segment moved');
			self::assertSame([], AVIImage::fromString($out)->getUnreadData());
		}
	}

	public function testIndexBytesThatAreNoEntryAreMadeZeros(): void
	{
		$entry = '00dc' . pack('V3', 0x10, 4, 8);
		$file = fn (string $index): string => $this->riff(
			AVIImage::FormType,
			$this->riffList(RIFFChunkType::HeaderList, $this->chunk(RIFFChunkType::AviHeader, $this->avih())),
			$this->riffList(RIFFChunkType::MovieList, $this->chunk('00dc', 'FRAME0..')),
			$this->chunk(RIFFChunkType::Index, $index),
		);
		$avi = AVIImage::fromString($file($entry . 'SECRET-entry....' . $entry . 'SEC'));
		self::assertSame(['index bytes that are no entry' => '35 bytes after the last entry of the index that names a chunk of the media'], $avi->getUnreadData());
		self::assertSame(1, $avi->clearPrivateData(PrivacyCategory::UnknownBlock));
		self::assertSame($file($entry . str_repeat("\0", 35)), $avi->toBinary());

		// Entries, and zeros after them, are an index.
		self::assertSame([], AVIImage::fromString($file($entry . $entry . "\0\0\0"))->getUnreadData());
	}

	public function testBytesAListEndsWithThatAreNoChunkAreMadeZeros(): void
	{
		$list = fn (string $type, string $body): string => $this->chunk(RIFFChunkType::RiffList, $type . $body);
		$hdrl = $list(RIFFChunkType::HeaderList, $this->chunk(RIFFChunkType::AviHeader, $this->avih()) . $list('strl', $this->chunk('strh', $this->strh()) . 'SEC') . $list('odml', $this->chunk('dmlh', pack('V', 2)) . "\0\0") . 'RET');
		$file = fn (string ...$more): string => $this->riff(AVIImage::FormType, $hdrl, ...$more);
		$bytes = $file($list(RIFFChunkType::InfoList, $this->chunk('INAM', "Title\0") . '-tag'), $list(RIFFChunkType::ExifList, $this->chunk('ever', '0230')), $this->riffList(RIFFChunkType::MovieList, $this->chunk('00dc', 'FRAME0..')));

		$avi = AVIImage::fromString($bytes);
		self::assertSame([AVIImage::ListRemainders => '10 bytes after the last chunk of a list'], $avi->getUnreadData());
		self::assertSame(1, $avi->clearPrivateData(PrivacyCategory::UnknownBlock));
		$out = $avi->toBinary();
		self::assertSame(strlen($bytes), strlen($out));
		self::assertSame($this->moviOffset($bytes), $this->moviOffset($out));
		foreach (['SEC', 'RET', '-tag'] as $left) {
			self::assertStringNotContainsString($left, $out);
		}
		self::assertSame('Title', AVIImage::fromString($out)->getInfoValue('INAM'));
		self::assertSame([], AVIImage::fromString($out)->getUnreadData());
	}

	public function testMediaLeftInItsSourceIsGoneThroughAWindowAtATime(): void
	{
		// More frames than one window of headers holds, padding of zeros longer than is
		// read at once, padding that holds data, and a chunk that is no media between them.
		$frames = '';
		for ($i = 0; $i < 300; $i++) {
			$frames .= $this->chunk($i % 2 ? '01wb' : '00dc', str_repeat(chr(65 + $i % 26), 40 + $i % 7));
		}
		$zeros = $this->chunk(RIFFChunkType::Junk, str_repeat("\0", 1048576 + 100));
		$data = $this->chunk(RIFFChunkType::Junk, str_repeat("\0", 1048576) . 'SECRET-junk!');
		$movi = $this->riffList(RIFFChunkType::MovieList, $frames, $zeros, $this->chunk('note', 'SECRET-note'), $frames, $data, 'SE');
		$bytes = $this->riff(AVIImage::FormType, $this->riffList(RIFFChunkType::HeaderList, $this->chunk(RIFFChunkType::AviHeader, $this->avih())), $movi);

		$eager = AVIImage::fromString($bytes);
		$lazy = AVIImage::fromStreamLazy(TestIOHelper::dataResource($bytes));
		self::assertSame([AVIImage::StrayMediaChunks => '3 chunks, 1048601 bytes: not a frame, an index or padding'], $eager->getUnreadData());
		self::assertSame($eager->getUnreadData(), $lazy->getUnreadData());
		self::assertSame(1, $eager->clearPrivateData());
		self::assertSame(1, $lazy->clearPrivateData());
		$out = $this->streamed($lazy);
		self::assertSame(md5($eager->toBinary()), md5($out));
		self::assertSame(strlen($bytes), strlen($out));
		self::assertStringNotContainsString('SECRET', $out);
		self::assertSame([], AVIImage::fromStreamLazy(TestIOHelper::dataResource($out))->getUnreadData());
		self::assertSame(strlen($movi) - 8, AVIImage::fromStreamLazy(TestIOHelper::dataResource($bytes))->getRIFF()->getDeferredSize());
	}

	public function testMoreRunsOfStrayChunksThanTheFileMayHavePartsAreRefused(): void
	{
		// Every second chunk is none of the media's, so each is a run of its own.
		$media = str_repeat($this->chunk('note', '') . $this->chunk('00dc', ''), 200);
		$bytes = $this->riff(AVIImage::FormType, $this->riffList(RIFFChunkType::MovieList, $media));
		$lazy = AVIImage::fromStreamLazy(TestIOHelper::dataResource($bytes));
		ImageFile::setMaxParts(50);
		try {
			$lazy->getUnreadData();
			self::fail('more runs than the part ceiling allows were listed');
		} catch (\UnexpectedValueException $e) {
			self::assertStringContainsString('parts', $e->getMessage());
		} finally {
			ImageFile::setMaxParts(null);
		}
	}
}

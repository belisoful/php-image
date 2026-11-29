<?php

use Belisoful\Image\BMFF\BMFFBox;
use Belisoful\Image\ImageFile;
use Belisoful\Image\JXLImage;
use Belisoful\Image\Meta\EXIF;
use Belisoful\Image\Meta\IPTC;
use Belisoful\Image\Meta\JUMBF\JUMBFBox;
use Belisoful\Image\Meta\XMP;
use Belisoful\Image\PNGImage;
use Belisoful\Image\PrivacyCategory;

/**
 * A JPEG XL is read and written for the boxes ISO/IEC 18181-2 defines — `Exif`, `xml `,
 * and `jumb` — over the shared {@see BMFFBox} grammar.  A bare codestream has no boxes at
 * all, so setting metadata on one promotes it to a container rather than failing.
 */
class JXLImageTest extends PHPUnit\Framework\TestCase
{
	private function box(string $type, string $payload = ''): string
	{
		return pack('N', 8 + strlen($payload)) . $type . $payload;
	}

	/** The fixed prologue of a container: the signature box, then the file-type box. */
	private function prologue(): string
	{
		return JXLImage::Signature . $this->box(JXLImage::FileTypeBox, JXLImage::Brand . pack('N', 0) . JXLImage::Brand);
	}

	/** A container file: the prologue, any extra boxes, then the codestream. */
	private function container(string ...$extra): string
	{
		return $this->prologue() . implode('', $extra) . $this->box(JXLImage::CodestreamBox, 'codestream bytes');
	}

	private function bare(): string
	{
		return JXLImage::CodestreamSignature . 'a bare codestream';
	}

	/** The first bytes of a real `cjxl` 64x48 file, which state the dimensions. */
	private function realCodestream(): string
	{
		return (string) hex2bin('ff0acb060013880200f000b5');
	}

	/** One part of a split codestream, behind its four-byte index. */
	private function partial(int $index, string $data, bool $last = false): string
	{
		return $this->box(JXLImage::PartialCodestreamBox, pack('N', $last ? ($index | JXLImage::PartialCodestreamLastFlag) : $index) . $data);
	}

	private function exif(string $artist = 'A. Photographer'): EXIF
	{
		$exif = new EXIF();
		$exif->setSignature('');
		$exif->setValueByName('Artist', $artist);
		return $exif;
	}

	private function xmp(string $title = 'A JXL'): XMP
	{
		$xmp = XMP::blank();
		$xmp->setProperty(XMP::NS_DC, 'title', $title);
		return $xmp;
	}

	//
	// ─── Detection and shapes ────────────────────────────────────────────────
	//

	public function testDetection(): void
	{
		self::assertTrue(JXLImage::isJXL($this->container()));
		self::assertTrue(JXLImage::isJXL($this->bare()));
		self::assertFalse(JXLImage::isJXL("\xFF\xD8\xFF\xE0"));
		self::assertFalse(JXLImage::isJXL('RIFF' . pack('V', 4) . 'WEBP'));
		self::assertInstanceOf(JXLImage::class, ImageFile::fromString($this->container()));
		self::assertInstanceOf(JXLImage::class, ImageFile::fromString($this->bare()));
		self::assertSame('JXL', JXLImage::fromString($this->bare())->getFormat());
	}

	public function testTheTwoShapesAreDistinguished(): void
	{
		$bare = JXLImage::fromString($this->bare());
		self::assertTrue($bare->getIsBareCodestream());
		self::assertSame([], $bare->getBoxes());

		$container = JXLImage::fromString($this->container());
		self::assertFalse($container->getIsBareCodestream());
		self::assertSame(
			[JXLImage::SignatureBoxType, JXLImage::FileTypeBox, JXLImage::CodestreamBox],
			array_map(fn ($b) => $b->getType(), $container->getBoxes()),
		);
		self::assertSame(JXLImage::SignatureBoxContent, $container->getBox(JXLImage::SignatureBoxType)?->getPayload());
		self::assertNull($container->getBox(JXLImage::LevelBox));
	}

	public function testSomethingThatIsNeitherShapeIsRefused(): void
	{
		$this->expectException(\UnexpectedValueException::class);
		JXLImage::fromString("\x00\x00\x00\x0Cnope" . "\x0D\x0A\x87\x0A");
	}

	public function testUntouchedFilesRewriteByteForByte(): void
	{
		foreach ([$this->bare(), $this->container(), $this->container($this->box(JXLImage::XmlBox, '<x:xmpmeta/>'))] as $bytes) {
			self::assertSame($bytes, JXLImage::fromString($bytes)->toBinary());
		}
	}

	public function testTrailingBytesSurviveARewrite(): void
	{
		$bytes = $this->container() . 'tail';   // four bytes cannot be a box header
		self::assertSame($bytes, JXLImage::fromString($bytes)->toBinary());
	}

	//
	// ─── The codestream and its dimensions ───────────────────────────────────
	//

	public function testABareCodestreamIsItsOwnCodestream(): void
	{
		$jxl = JXLImage::fromString($this->realCodestream());
		self::assertSame($this->realCodestream(), $jxl->getCodestream());
		self::assertSame(64, $jxl->getWidth());
		self::assertSame(48, $jxl->getHeight());
		self::assertSame(3, $jxl->getSizeHeader()?->getAspectRatio());
	}

	public function testAWholeCodestreamBoxGivesTheDimensions(): void
	{
		$bytes = $this->prologue() . $this->box(JXLImage::CodestreamBox, $this->realCodestream());
		$jxl = JXLImage::fromString($bytes);
		self::assertSame($this->realCodestream(), $jxl->getCodestream());
		self::assertSame(64, $jxl->getWidth());
		self::assertSame(48, $jxl->getHeight());
	}

	public function testASplitCodestreamIsJoinedInIndexOrder(): void
	{
		$whole = $this->realCodestream();
		$bytes = $this->prologue()
			. $this->partial(1, substr($whole, 6), true)      // deliberately out of order
			. $this->box(JXLImage::JpegReconstructionBox, 'reconstruction data')
			. $this->partial(0, substr($whole, 0, 6));
		$jxl = JXLImage::fromString($bytes);

		self::assertSame($whole, $jxl->getCodestream(), 'the parts are joined by index, not by position');
		self::assertSame(64, $jxl->getWidth());
		self::assertSame(48, $jxl->getHeight());
		self::assertSame($bytes, $jxl->toBinary());
	}

	public function testAFileWithNoCodestreamHasNoDimensions(): void
	{
		$jxl = JXLImage::fromString($this->prologue());
		self::assertNull($jxl->getCodestream());
		self::assertNull($jxl->getSizeHeader());
		self::assertNull($jxl->getWidth());
		self::assertNull($jxl->getHeight());
	}

	public function testATooShortPartialBoxIsIgnored(): void
	{
		$bytes = $this->prologue() . $this->box(JXLImage::PartialCodestreamBox, 'ab');
		self::assertNull(JXLImage::fromString($bytes)->getCodestream());
	}

	public function testAnUnreadableCodestreamLeavesTheDimensionsUnknown(): void
	{
		$jxl = JXLImage::fromString($this->prologue() . $this->box(JXLImage::CodestreamBox, 'not a codestream'));
		self::assertSame('not a codestream', $jxl->getCodestream());
		self::assertNull($jxl->getSizeHeader());
		self::assertNull($jxl->getWidth());
	}

	public function testPromotingABareCodestreamKeepsTheDimensions(): void
	{
		$jxl = JXLImage::fromString($this->realCodestream());
		$jxl->setXmpText('<x:xmpmeta/>');
		$round = JXLImage::fromString($jxl->toBinary());
		self::assertSame(64, $round->getWidth());
		self::assertSame(48, $round->getHeight());
		self::assertSame($this->realCodestream(), $round->getCodestream());
	}

	//
	// ─── XMP ─────────────────────────────────────────────────────────────────
	//

	public function testXmpRoundTrips(): void
	{
		$jxl = JXLImage::fromString($this->container());
		self::assertNull($jxl->getXMP());
		self::assertNull($jxl->getXmpText());
		self::assertFalse($jxl->hasXMP());

		$jxl->setXMP($this->xmp());
		$round = JXLImage::fromString($jxl->toBinary());
		self::assertTrue($round->hasXMP());
		self::assertSame(['A JXL'], $round->getXMP()?->getProperty(XMP::NS_DC, 'title'));

		$round->setXMP(null);
		self::assertNull(JXLImage::fromString($round->toBinary())->getXmpText());
	}

	public function testUnparsableXmpReadsAsAbsent(): void
	{
		$jxl = JXLImage::fromString($this->container($this->box(JXLImage::XmlBox, 'not xmp at all')));
		self::assertSame('not xmp at all', $jxl->getXmpText());
		self::assertNull($jxl->getXMP());
	}

	//
	// ─── EXIF ────────────────────────────────────────────────────────────────
	//

	public function testExifRoundTrips(): void
	{
		$jxl = JXLImage::fromString($this->container());
		self::assertNull($jxl->getEXIF());
		self::assertFalse($jxl->hasEXIF());

		$jxl->setEXIF($this->exif());
		$round = JXLImage::fromString($jxl->toBinary());
		self::assertSame('A. Photographer', $round->getEXIF()?->getValueByName('Artist'));
		self::assertSame("\x00\x00\x00\x00", substr((string) $round->getBox(JXLImage::ExifBox)?->getPayload(), 0, 4));

		$round->setEXIF(null);
		self::assertNull(JXLImage::fromString($round->toBinary())->getEXIF());
	}

	public function testANonZeroTiffOffsetIsHonoured(): void
	{
		$tiff = $this->exif('Offset Photographer')->toBinary();
		$jxl = JXLImage::fromString($this->container($this->box(JXLImage::ExifBox, pack('N', 3) . 'pad' . $tiff)));
		self::assertSame('Offset Photographer', $jxl->getEXIF()?->getValueByName('Artist'));
	}

	public function testAnUnreadableExifBoxReadsAsAbsent(): void
	{
		self::assertNull(JXLImage::fromString($this->container($this->box(JXLImage::ExifBox, 'ab')))->getEXIF());
		self::assertNull(JXLImage::fromString($this->container($this->box(JXLImage::ExifBox, pack('N', 0))))->getEXIF());
		self::assertNull(JXLImage::fromString($this->container($this->box(JXLImage::ExifBox, pack('N', 0) . 'garbage')))->getEXIF());
	}

	//
	// ─── JUMBF ───────────────────────────────────────────────────────────────
	//

	public function testJumbfBoxesRoundTrip(): void
	{
		$jxl = JXLImage::fromString($this->container());
		self::assertSame([], $jxl->getJumbfBoxes());

		$jxl->setJumbfBoxes([JUMBFBox::xml('annotation', '<rdf:RDF/>'), JUMBFBox::json('ld', '{"a":1}')]);
		$round = JXLImage::fromString($jxl->toBinary());
		$boxes = $round->getJumbfBoxes();
		self::assertCount(2, $boxes);
		self::assertSame('annotation', $boxes[0]->getLabel());
		self::assertSame('<rdf:RDF/>', $boxes[0]->getContentData());
		self::assertSame('{"a":1}', $boxes[1]->getContentData());

		$round->setJumbfBoxes([]);
		self::assertSame([], JXLImage::fromString($round->toBinary())->getJumbfBoxes());
	}

	public function testAJumbBoxIsAlwaysReadableAsASuperbox(): void
	{
		$jxl = JXLImage::fromString($this->container($this->box(JXLImage::JumbfBox, '')));
		self::assertCount(1, $jxl->getJumbfBoxes(), 'an empty superbox still parses');
		self::assertNull($jxl->getJumbfBoxes()[0]->getLabel());

		// Content that is not a whole child box is kept as the superbox's remainder.
		$jxl->setBoxes([new BMFFBox(JXLImage::JumbfBox, 'x')]);
		self::assertCount(1, $jxl->getJumbfBoxes());
		self::assertSame('x', $jxl->getJumbfBoxes()[0]->getRemainder());
	}

	//
	// ─── Carriers JXL does not have ──────────────────────────────────────────
	//

	public function testIptcIsRefusedRatherThanDropped(): void
	{
		$jxl = JXLImage::fromString($this->container());
		self::assertNull($jxl->getIPTC());
		self::assertFalse($jxl->hasIPTC());
		$jxl->setIPTC(null);
		$this->expectException(\RuntimeException::class);
		$jxl->setIPTC(new IPTC());
	}

	public function testIccProfileIsRefusedRatherThanDropped(): void
	{
		$jxl = JXLImage::fromString($this->container());
		self::assertNull($jxl->getICCProfile());
		self::assertFalse($jxl->hasICCProfile());
		$jxl->setICCProfile(null);
		$this->expectException(\RuntimeException::class);
		$jxl->setICCProfile('a profile');
	}

	//
	// ─── Placement and promotion ─────────────────────────────────────────────
	//

	public function testNewBoxesArePlacedBeforeTheCodestream(): void
	{
		$jxl = JXLImage::fromString($this->container());
		$jxl->setXmpText('<x:xmpmeta/>');
		$jxl->setEXIF($this->exif());   // each lands before the codestream, in the order written
		self::assertSame(
			[JXLImage::SignatureBoxType, JXLImage::FileTypeBox, JXLImage::XmlBox, JXLImage::ExifBox, JXLImage::CodestreamBox],
			array_map(fn ($b) => $b->getType(), $jxl->getBoxes()),
		);
	}

	public function testAnExistingBoxIsRewrittenWhereItIs(): void
	{
		$jxl = JXLImage::fromString($this->container($this->box(JXLImage::XmlBox, 'old')));
		$jxl->setXmpText('a much longer packet');
		self::assertSame(
			[JXLImage::SignatureBoxType, JXLImage::FileTypeBox, JXLImage::XmlBox, JXLImage::CodestreamBox],
			array_map(fn ($b) => $b->getType(), $jxl->getBoxes()),
		);
		self::assertSame('a much longer packet', $jxl->getXmpText());
	}

	public function testWithoutACodestreamANewBoxIsAppended(): void
	{
		$jxl = JXLImage::fromString($this->prologue());
		$jxl->setXmpText('<x:xmpmeta/>');
		self::assertSame(
			[JXLImage::SignatureBoxType, JXLImage::FileTypeBox, JXLImage::XmlBox],
			array_map(fn ($b) => $b->getType(), $jxl->getBoxes()),
		);
	}

	public function testSettingMetadataPromotesABareCodestream(): void
	{
		$jxl = JXLImage::fromString($this->bare());
		$jxl->setXMP($this->xmp('Promoted'));

		self::assertFalse($jxl->getIsBareCodestream());
		$bytes = $jxl->toBinary();
		self::assertStringStartsWith(JXLImage::Signature, $bytes);

		$round = JXLImage::fromString($bytes);
		self::assertSame(
			[JXLImage::SignatureBoxType, JXLImage::FileTypeBox, JXLImage::XmlBox, JXLImage::CodestreamBox],
			array_map(fn ($b) => $b->getType(), $round->getBoxes()),
		);
		self::assertSame(['Promoted'], $round->getXMP()?->getProperty(XMP::NS_DC, 'title'));
		self::assertSame(
			$this->bare(),
			$round->getBox(JXLImage::CodestreamBox)?->getPayload(),
			'the codestream is carried over verbatim',
		);
	}

	public function testPromotionAlsoHappensForJumbfAndIsIdempotent(): void
	{
		$jxl = JXLImage::fromString($this->bare());
		$jxl->setJumbfBoxes([JUMBFBox::xml('l', '<a/>')]);
		self::assertFalse($jxl->getIsBareCodestream());
		self::assertCount(1, $jxl->getJumbfBoxes());

		$jxl->setXmpText('<x:xmpmeta/>');   // already a container: nothing is re-promoted
		self::assertSame(
			[JXLImage::SignatureBoxType, JXLImage::FileTypeBox, JXLImage::JumbfBox, JXLImage::XmlBox, JXLImage::CodestreamBox],
			array_map(fn ($b) => $b->getType(), $jxl->getBoxes()),
		);
	}

	public function testBoxesCanBeReplacedWholesale(): void
	{
		$jxl = JXLImage::fromString($this->bare());
		$jxl->setBoxes([new BMFFBox(JXLImage::SignatureBoxType, JXLImage::SignatureBoxContent)]);
		self::assertFalse($jxl->getIsBareCodestream());
		self::assertCount(1, $jxl->getBoxes());
	}

	//
	// ─── Brotli-compressed carriers ──────────────────────────────────────────
	//

	/** A `brob` box standing for a type, its payload in the stand-in codec's form. */
	private function compressed(string $type, string $payload): string
	{
		return $this->box(JXLImage::BrotliBox, $type . bin2hex($payload) . ';');
	}

	public function testACompressedCarrierIsReportedRatherThanMistakenForAbsence(): void
	{
		$jxl = JXLImage::fromString($this->container($this->box(JXLImage::BrotliBox, JXLImage::XmlBox . 'brotli bytes')));
		self::assertNull($jxl->getXmpText(), 'not a Brotli stream, with the extension or without');
		self::assertTrue($jxl->getHasBrotliCarrier(JXLImage::XmlBox));
		self::assertFalse($jxl->getHasBrotliCarrier(JXLImage::ExifBox));
		self::assertFalse(JXLImage::fromString($this->container())->getHasBrotliCarrier(JXLImage::XmlBox));
	}

	public function testACompressedBoxIsReadAsTheBoxItStandsFor(): void
	{
		$packet = $this->xmp('compressed title')->toPacketText();
		$jumbf = $this->box('jumd', str_repeat("\x11", 16) . "\x03label\0") . $this->box('json', '{"a":1}');
		$bytes = $this->container(
			$this->compressed(JXLImage::XmlBox, $packet),
			$this->compressed(JXLImage::ExifBox, pack('N', 0) . $this->exif('Compressed Artist')->toBinary()),
			$this->compressed(JXLImage::JumbfBox, $jumbf),
			$this->box(JXLImage::JumbfBox, $jumbf),
		);
		$jxl = JXLWithStandInBrotli::fromString($bytes);

		self::assertSame($packet, $jxl->getXmpText());
		self::assertInstanceOf(XMP::class, $jxl->getXMP());
		self::assertSame('Compressed Artist', $jxl->getEXIF()->getValueByName('Artist'));
		self::assertCount(2, $jxl->getJumbfBoxes());
		self::assertTrue($jxl->getHasBrotliCarrier(JXLImage::XmlBox), 'it is still said to be compressed');
		self::assertSame([], $jxl->getUnreadData(), 'a box that was opened is not an unread one');
		self::assertTrue($jxl->getCanOpenBrotli());
		self::assertSame($bytes, $jxl->toBinary(), 'reading one changes nothing');

		// Without the extension the same file reads as holding nothing, and says why.
		$without = JXLWithoutBrotli::fromString($bytes);
		self::assertNull($without->getXmpText());
		self::assertNull($without->getEXIF());
		self::assertCount(1, $without->getJumbfBoxes());
		self::assertTrue($without->getHasBrotliCarrier(JXLImage::ExifBox));
		self::assertFalse($without->getCanOpenBrotli());
		$report = $without->getUnreadData();
		self::assertSame(['compressed boxes not opened'], array_keys($report));
		self::assertStringStartsWith('3 boxes, ', $report['compressed boxes not opened']);
		self::assertStringEndsWith(' bytes: ' . JXLImage::BrotliNoExtension, $report['compressed boxes not opened']);
	}

	public function testACompressedBoxThatCannotBeOpenedReadsAsAbsent(): void
	{
		$limit = (string) ini_set('memory_limit', '-1');
		try {
			$packet = $this->xmp()->toPacketText();
			$whole = bin2hex($packet) . ';';
			$read = fn (string $stream, string $class = JXLWithStandInBrotli::class): ?string
				=> $class::fromString($this->container($this->box(JXLImage::BrotliBox, JXLImage::XmlBox . $stream)))->getXmpText();

			// Why a box was not opened, as the report of unread data gives it.
			$why = function (string $stream, string $class = JXLWithStandInBrotli::class): ?string {
				$report = $class::fromString($this->container($this->box(JXLImage::BrotliBox, JXLImage::XmlBox . $stream)))->getUnreadData();
				return isset($report['compressed boxes not opened']) ? explode(' bytes: ', $report['compressed boxes not opened'])[1] : null;
			};

			self::assertSame($packet, $read($whole), 'with no memory limit there is no budget to fall short of');
			self::assertNull($why($whole));
			self::assertNull($read('!' . $whole), 'a byte the decoder refuses');
			self::assertSame(JXLImage::BrotliNotAStream, $why('!' . $whole));
			self::assertNull($read(substr($whole, 0, -1)), 'a stream that stops short');
			self::assertSame(JXLImage::BrotliNotAStream, $why(substr($whole, 0, -1)));
			self::assertNull($read(''), 'no stream at all');
			self::assertSame(JXLImage::BrotliNotAStream, $why(''));
			self::assertNull($read($whole, JXLWithRefusingBrotli::class), 'a decoder that will not begin');
			self::assertSame(JXLImage::BrotliNotAStream, $why($whole, JXLWithRefusingBrotli::class));
			$short = JXLWithStandInBrotli::fromString($this->container($this->box(JXLImage::BrotliBox, 'xm')));
			self::assertNull($short->getXmpText(), 'a box too short to name a type');
			self::assertSame('1 box, 2 bytes: ' . JXLImage::BrotliNotAStream, $short->getUnreadData()['compressed boxes not opened']);

			// The ceiling: what the stream would open to, and the stream itself.
			PNGImage::setMaxInflatedSize(strlen($whole) - 1);
			self::assertNull($read($whole), 'longer than the ceiling, and not measured');
			self::assertSame(JXLImage::BrotliOverCeiling, $why($whole));
			PNGImage::setMaxInflatedSize(strlen($whole) + 100);
			self::assertSame($packet, $read($whole));
			self::assertNull($read('*' . $whole), 'one byte that releases more than the ceiling');
			self::assertSame(JXLImage::BrotliOverCeiling, $why('*' . $whole));
			// Boxes not opened for different reasons are one kind, each reason said once.
			$mixed = JXLWithStandInBrotli::fromString($this->container(
				$this->box(JXLImage::BrotliBox, JXLImage::XmlBox . '!'),
				$this->box(JXLImage::BrotliBox, JXLImage::ExifBox . '*' . $whole),
				$this->box(JXLImage::BrotliBox, JXLImage::JumbfBox . '!!'),
			));
			self::assertSame(
				'3 boxes, ' . (15 + strlen($whole) + 1) . ' bytes: ' . JXLImage::BrotliNotAStream . '; ' . JXLImage::BrotliOverCeiling,
				$mixed->getUnreadData()['compressed boxes not opened'],
			);
			self::assertTrue($mixed->getCanOpenBrotli(), 'boxes are opened here; these three could not be');
			PNGImage::setMaxInflatedSize(0);
			self::assertNull($read(';'), 'no ceiling is not a ceiling of nothing');
			PNGImage::setMaxInflatedSize(null);

			// The budget: a step can release sixteen megabytes whatever the ceiling.
			ImageFile::setMemoryBudget(2 * JXLImage::BrotliBurst);
			self::assertSame($packet, $read($whole));
			ImageFile::setMemoryBudget(2 * JXLImage::BrotliBurst - 1);
			self::assertNull($read($whole), 'a budget that could not hold what one byte may release');
			self::assertSame(JXLImage::BrotliNoBudget, $why($whole));
			self::assertSame(JXLImage::BrotliNoBudget, $why('!'), 'no box is so much as begun');
			self::assertFalse(JXLWithStandInBrotli::fromString($this->container())->getCanOpenBrotli());

			// What a box opened to is read again when the ceiling it was opened within moves.
			$jxl = JXLWithStandInBrotli::fromString($this->container($this->box(JXLImage::BrotliBox, JXLImage::XmlBox . $whole)));
			self::assertNull($jxl->getXmpText());
			ImageFile::setMemoryBudget(null);
			self::assertSame($packet, $jxl->getXmpText());
			PNGImage::setMaxInflatedSize(16);
			self::assertNull($jxl->getXmpText());
			$jxl->getBoxes()[2]->setPayload(JXLImage::XmlBox . bin2hex('1234') . ';');
			self::assertSame('1234', $jxl->getXmpText());
		} finally {
			PNGImage::setMaxInflatedSize(null);
			ImageFile::setMemoryBudget(null);
			ini_set('memory_limit', $limit);
		}
	}

	public function testWritingACarrierReplacesItsCompressedStandIn(): void
	{
		$bytes = $this->container(
			$this->box(JXLImage::BrotliBox, JXLImage::XmlBox . 'brotli bytes'),
			$this->box(JXLImage::BrotliBox, JXLImage::ExifBox . 'brotli bytes'),
			$this->box(JXLImage::XmlBox, 'a second packet'),
		);
		$jxl = JXLImage::fromString($bytes);
		$jxl->setXmpText('<x:xmpmeta/>');

		self::assertFalse($jxl->getHasBrotliCarrier(JXLImage::XmlBox), 'the stale compressed copy is gone');
		self::assertTrue($jxl->getHasBrotliCarrier(JXLImage::ExifBox), 'and an unrelated one is left alone');
		self::assertSame('<x:xmpmeta/>', $jxl->getXmpText());
		self::assertSame(
			[JXLImage::SignatureBoxType, JXLImage::FileTypeBox, JXLImage::XmlBox, JXLImage::BrotliBox, JXLImage::CodestreamBox],
			array_map(fn ($b) => $b->getType(), $jxl->getBoxes()),
			'the plain box stands where the compressed one stood',
		);

		$jxl->setJumbfBoxes([]);
		$jumbf = $this->box('jumd', str_repeat("\x11", 16) . "\x03label\0");
		$jxl = JXLWithStandInBrotli::fromString($this->container($this->compressed(JXLImage::JumbfBox, $jumbf), $this->box(JXLImage::BrotliBox, JXLImage::JumbfBox . '!')));
		self::assertCount(1, $jxl->getJumbfBoxes());
		$jxl->setJumbfBoxes([]);
		self::assertFalse($jxl->getHasBrotliCarrier(JXLImage::JumbfBox), 'replacing the JUMBF boxes takes the compressed ones too');
		self::assertSame([], $jxl->getJumbfBoxes());
	}

	public function testCompressedBoxesAreOpenedWithinOneCeilingForAllOfThem(): void
	{
		// Twenty boxes, each a few bytes that open to the ceiling, were twenty times the
		// ceiling held, in a file of 572 bytes: every box was opened to find one of a type,
		// and what each opened to was kept.
		$block = fn (string $artist): string => pack('N', 0) . $this->exif($artist)->toBinary();
		$first = $this->compressed(JXLImage::ExifBox, $block('first-artist..'));
		$second = $this->compressed(JXLImage::ExifBox, $block('SECRET-second.'));
		$packet = $this->compressed(JXLImage::XmlBox, $this->xmp()->toPacketText());
		$bytes = $this->container($first, $second, $packet);

		// Each is read as it is asked for, one after another and again.
		$file = JXLWithStandInBrotli::fromString($bytes);
		self::assertStringContainsString('A JXL', (string) $file->getXmpText());
		self::assertSame('first-artist..', $file->getEXIF()->getValueByName('Artist'));
		self::assertNotNull($file->getXMP());
		self::assertSame([], $file->getUnreadData());
		self::assertSame(2, $file->clearPrivateData(PrivacyCategory::Author));
		self::assertStringNotContainsString('SECRET', $file->toBinary());
		self::assertStringNotContainsString(bin2hex('SECRET'), $file->toBinary());

		// What one opens to is taken from what the next may: with room for the first and
		// little more, the second does not open, though alone it would.
		try {
			PNGImage::setMaxInflatedSize(strlen($first) - 8 - 4 + 3);
			$alone = JXLWithStandInBrotli::fromString($this->container($second));
			self::assertSame('SECRET-second.', $alone->getEXIF()->getValueByName('Artist'));
			$file = JXLWithStandInBrotli::fromString($bytes);
			self::assertSame('first-artist..', $file->getEXIF()->getValueByName('Artist'));
			self::assertNull($file->getXMP());
			$report = $file->getUnreadData();
			self::assertSame(['compressed boxes not opened'], array_keys($report));
			self::assertStringStartsWith('2 boxes', $report['compressed boxes not opened']);
			self::assertStringEndsWith(JXLImage::BrotliOverCeiling, $report['compressed boxes not opened']);
		} finally {
			PNGImage::setMaxInflatedSize(null);
		}
	}

	public function testACompressedCarrierIsCleanedByCategory(): void
	{
		$credited = function (string $creator): string {
			$xmp = new XMP();
			$xmp->setProperty(XMP::NS_DC, 'creator', $creator);
			$xmp->setProperty(XMP::NS_TIFF, 'Orientation', '1');
			return $xmp->toPacketText();
		};
		$exif = fn (string $artist): string => pack('N', 0) . $this->exif($artist)->toBinary();
		$bytes = $this->container(
			$this->compressed(JXLImage::ExifBox, $exif('SECRET-exif')),
			$this->compressed(JXLImage::ExifBox, $exif('SECRET-exif2')),
			$this->compressed(JXLImage::XmlBox, $credited('SECRET-xmp')),
			$this->box(JXLImage::BrotliBox, JXLImage::XmlBox . bin2hex('not a packet') . ';'),
			$this->compressed('vndr', 'a vendor box'),
			$this->compressed('free', 'padding'),
		);
		$jxl = JXLWithStandInBrotli::fromString($bytes);
		self::assertSame(['metadata boxes not read', 'boxes of unknown purpose'], array_keys($jxl->getUnreadData()));

		// A category the file holds nothing of costs it nothing, the compression included.
		self::assertSame(0, $jxl->clearPrivateData(PrivacyCategory::Location));
		self::assertSame($bytes, $jxl->toBinary());

		self::assertSame(3, $jxl->clearPrivateData(PrivacyCategory::Author));
		self::assertNull($jxl->getEXIF()->getValueByName('Artist'));
		self::assertNull($jxl->getXMP()->getProperty(XMP::NS_DC, 'creator'));
		self::assertSame('1', $jxl->getXMP()->getProperty(XMP::NS_TIFF, 'Orientation'));
		// A cleaned carrier is written as the plain box, the one of its kind the file is left
		// with; what was not touched stays as it was.
		self::assertSame(
			[JXLImage::SignatureBoxType, JXLImage::FileTypeBox, JXLImage::ExifBox, JXLImage::XmlBox, JXLImage::BrotliBox, JXLImage::BrotliBox, JXLImage::CodestreamBox],
			array_map(fn ($b) => $b->getType(), $jxl->getBoxes()),
		);
		$out = $jxl->toBinary();
		foreach (['SECRET-exif', 'SECRET-exif2', 'SECRET-xmp'] as $secret) {
			self::assertStringNotContainsString(bin2hex($secret), $out);
			self::assertStringNotContainsString($secret, $out);
		}

		// A full scrub takes the box of no known purpose.
		self::assertSame(['boxes of unknown purpose'], array_keys($jxl->getUnreadData()));
		$jxl->clearPrivateData();
		self::assertSame([], $jxl->getUnreadData());
		self::assertSame(
			[JXLImage::SignatureBoxType, JXLImage::FileTypeBox, JXLImage::ExifBox, JXLImage::XmlBox, JXLImage::BrotliBox, JXLImage::CodestreamBox],
			array_map(fn ($b) => $b->getType(), $jxl->getBoxes()),
		);
		self::assertTrue($jxl->getHasBrotliCarrier('free'), 'compressed padding is still padding');
	}

	public function testTheBrotliExtensionOpensACompressedBoxWithinTheCeiling(): void
	{
		if (!extension_loaded('brotli')) {
			self::markTestSkipped('The brotli extension is not loaded.');
		}
		$limit = (string) ini_set('memory_limit', '-1');
		try {
			$packet = $this->xmp('a real Brotli stream')->toPacketText();
			$brob = fn (string $type, string $payload): string => $this->box(JXLImage::BrotliBox, $type . brotli_compress($payload));
			$bytes = $this->container($brob(JXLImage::XmlBox, $packet), $brob(JXLImage::ExifBox, pack('N', 0) . $this->exif('Real Artist')->toBinary()));
			$jxl = JXLImage::fromString($bytes);
			self::assertSame($packet, $jxl->getXmpText());
			self::assertSame('Real Artist', $jxl->getEXIF()->getValueByName('Artist'));
			self::assertSame($bytes, $jxl->toBinary());
			self::assertSame(1, $jxl->clearPrivateData(PrivacyCategory::Author));
			self::assertNull($jxl->getEXIF()->getValueByName('Artist'));
			self::assertSame($packet, $jxl->getXmpText());

			// A stream cut short is refused whole, where reading it in pieces gave its first part.
			$cut = JXLImage::fromString($this->container($this->box(JXLImage::BrotliBox, JXLImage::XmlBox . substr(brotli_compress($packet), 0, -4))));
			self::assertTrue($cut->getCanOpenBrotli());
			self::assertNull($cut->getXmpText());
			self::assertStringEndsWith(': ' . JXLImage::BrotliNotAStream, $cut->getUnreadData()['compressed boxes not opened']);

			// A megabyte of zeros is some twenty bytes, and is not opened past the ceiling.
			$bomb = brotli_compress(str_repeat("\0", 1 << 20));
			self::assertLessThan(100, strlen($bomb));
			PNGImage::setMaxInflatedSize(1 << 16);
			$before = memory_get_peak_usage();
			$hostile = JXLImage::fromString($this->container($this->box(JXLImage::BrotliBox, JXLImage::XmlBox . $bomb)));
			self::assertNull($hostile->getXmpText());
			self::assertLessThan(1 << 20, memory_get_peak_usage() - $before, 'the megabyte was never held');
			self::assertSame('1 box, ' . (4 + strlen($bomb)) . ' bytes: ' . JXLImage::BrotliOverCeiling, $hostile->getUnreadData()['compressed boxes not opened']);
			PNGImage::setMaxInflatedSize(1 << 21);
			self::assertSame(1 << 20, strlen((string) JXLImage::fromString($this->container($this->box(JXLImage::BrotliBox, JXLImage::XmlBox . $bomb)))->getXmpText()));
		} finally {
			PNGImage::setMaxInflatedSize(null);
			ini_set('memory_limit', $limit);
		}
	}

	//
	// ─── Privacy and streaming ───────────────────────────────────────────────
	//

	public function testScrubbingReachesTheCarriers(): void
	{
		$jxl = JXLImage::fromString($this->container());
		$jxl->setEXIF($this->exif());
		$xmp = XMP::blank();
		$xmp->setProperty(XMP::NS_DC, 'creator', 'A Director');
		$jxl->setXMP($xmp);

		self::assertGreaterThan(0, $jxl->clearPrivateData());
		self::assertNull($jxl->getEXIF()?->getValueByName('Artist'));
		self::assertNull($jxl->getXMP()?->getProperty(XMP::NS_DC, 'creator'));
		self::assertSame('codestream bytes', $jxl->getBox(JXLImage::CodestreamBox)?->getPayload(), 'the picture is untouched');
	}

	public function testStreamingOut(): void
	{
		$bytes = $this->container($this->box(JXLImage::XmlBox, '<x:xmpmeta/>'));
		$target = fopen('php://temp', 'r+b');
		$written = JXLImage::fromString($bytes)->streamTo($target);
		rewind($target);
		self::assertSame($bytes, (string) stream_get_contents($target));
		self::assertSame(strlen($bytes), $written);
		fclose($target);
	}
}

/** The beginning of a stream, as the stand-in for the brotli extension gives it. */
function jxl_stand_in_begin(): \stdClass|false
{
	return new \stdClass();
}

/** A decoder that will not begin. */
function jxl_stand_in_refuse(): \stdClass|false
{
	return false;
}

/** One byte of a stand-in stream: `!` is refused, `*` releases a burst, any other is itself. */
function jxl_stand_in_add(\stdClass $stream, string $byte): string|false
{
	return match ($byte) {
		'!' => false,
		'*' => str_repeat('x', 4096),
		default => $byte,
	};
}

/** A whole stand-in stream: the payload in hexadecimal, ended by a semicolon. */
function jxl_stand_in_whole(string $data): string|false
{
	return str_ends_with($data, ';') ? hex2bin(strtr(substr($data, 0, -1), ['*' => ''])) : false;
}

/**
 * A JPEG XL whose compressed boxes are opened by a stand-in for the brotli extension, so
 * that the reading is tested where the extension is not loaded.
 */
class JXLWithStandInBrotli extends JXLImage
{
	public const BrotliFunctions = ['jxl_stand_in_begin', 'jxl_stand_in_add', 'jxl_stand_in_whole'];
}

/** The class as it behaves on an installation without the brotli extension. */
class JXLWithoutBrotli extends JXLWithStandInBrotli
{
	protected function hasBrotli(): bool
	{
		return false;
	}
}

/** The class where the extension will not begin a stream. */
class JXLWithRefusingBrotli extends JXLWithStandInBrotli
{
	public const BrotliFunctions = ['jxl_stand_in_refuse', 'jxl_stand_in_add', 'jxl_stand_in_whole'];
}

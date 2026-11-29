<?php

use Belisoful\Image\ImageFile;
use Belisoful\Image\Meta\IPTC;
use Belisoful\Image\Meta\IPTCTags;
use Belisoful\Image\JPEGImage;
use Belisoful\Image\PhotoshopIRB;
use Belisoful\Image\PhotoshopResource;
use Belisoful\Image\PhotoshopResourceNames;
use Belisoful\Image\PrivacyCategory;

class PhotoshopIRBTest extends PHPUnit\Framework\TestCase
{
	public function testEveryResourceIsOneOfTheThreeThingsAScrubKnows()
	{
		// A resource says how the picture is shown and printed, and is kept; or identifies
		// someone or something, and is removed by its category; or is one this class can
		// say nothing of, reported and removed when that is asked for.
		$private = array_merge(...array_values(TOpenIRB::PrivacyResources));
		self::assertSame($private, array_values(array_unique($private)));
		self::assertSame(TOpenIRB::KeptResources, array_values(array_unique(TOpenIRB::KeptResources)));
		self::assertSame([], array_intersect($private, TOpenIRB::KeptResources));
		$carriers = [PhotoshopResource::IptcNaa, ...PhotoshopIRB::CarrierCopyResources];
		foreach ((new \ReflectionClass(PhotoshopResource::class))->getConstants() as $name => $id) {
			if (is_int($id) && $id >= 0x03E8) {
				$lists = (int) in_array($id, $private, true) + (int) in_array($id, TOpenIRB::KeptResources, true) + (int) in_array($id, $carriers, true);
				self::assertSame(1, $lists, "$name is in one list");
				self::assertTrue(TOpenIRB::known($id), $name);
			}
		}
		self::assertTrue(TOpenIRB::known(2000));
		self::assertTrue(TOpenIRB::known(2997), 'a saved path');
		self::assertFalse(TOpenIRB::known(2998));
		self::assertFalse(TOpenIRB::known(0x0FA0), 'what a plug-in keeps for itself');

		$build = static function (): PhotoshopIRB {
			$irb = new PhotoshopIRB();
			$irb->setResource(new PhotoshopResource(PhotoshopResource::ResolutionInfo, str_repeat("\0", 16), 'a name of its own'));
			$irb->setResource(new PhotoshopResource(0x03EE, "\x05Alpha"));
			$irb->setResource(new PhotoshopResource(PhotoshopResource::DocumentIds, pack('N', 77)));
			$irb->setResource(new PhotoshopResource(0x03E9, 'a print record'));
			$irb->setResource(new PhotoshopResource(0x0FA0, 'a plug-in resource'));
			$irb->setResource(new PhotoshopResource(2000, 'a path', 'the name of the path'));
			return PhotoshopIRB::parse($irb->toBinary());
		};
		$ids = static fn (PhotoshopIRB $irb): array => array_map(static fn (PhotoshopResource $r): int => $r->getId(), $irb->getResources());
		$names = static fn (PhotoshopIRB $irb): array => array_values(array_filter(array_map(static fn (PhotoshopResource $r): string => $r->getName(), $irb->getResources())));
		self::assertSame(['resources with no known purpose'], array_keys($build()->getUnreadData()));

		$cases = [
			PrivacyCategory::Description => [3, [0x03EE], []],   // the channel names, and the two names resources were given
			PrivacyCategory::SerialNumber => [1, [PhotoshopResource::DocumentIds], ['a name of its own', 'the name of the path']],
			PrivacyCategory::Software => [1, [0x03E9], ['a name of its own', 'the name of the path']],
			PrivacyCategory::UnknownBlock => [1, [0x0FA0], ['a name of its own', 'the name of the path']],
		];
		foreach ($cases as $flag => [$count, $gone, $named]) {
			$irb = $build();
			self::assertSame($count, $irb->clearPrivateData($flag), "flag $flag");
			self::assertSame(array_values(array_diff($ids($build()), $gone)), $ids($irb), "flag $flag");
			self::assertSame($named, $names($irb), "flag $flag");
		}
		$irb = $build();
		self::assertSame(6, $irb->clearPrivateData());
		self::assertSame([PhotoshopResource::ResolutionInfo, 2000], $ids($irb));
		self::assertSame(0, PhotoshopIRB::parse($irb->toBinary())->clearPrivateData());
	}

	private function jpegBytes(int $w = 24, int $h = 16): string
	{
		$im = imagecreatetruecolor($w, $h);
		imagefilledrectangle($im, 0, 0, $w - 1, $h - 1, imagecolorallocate($im, 200, 60, 20));
		ob_start();
		imagejpeg($im, null, 80);
		return ob_get_clean();
	}

	public function testResourceRoundTrip()
	{
		$irb = new PhotoshopIRB();
		$irb->setResource(new PhotoshopResource(PhotoshopResource::Url, 'https://example.org'));
		$irb->setResource(new PhotoshopResource(PhotoshopResource::CopyrightFlag, "\x01"));
		$irb->setResource(new PhotoshopResource(PhotoshopResource::GlobalAngle, pack('N', 30)));
		$irb->setResource(new PhotoshopResource(0x0999, 'odd', 'nm'));   // odd-length data + named

		$reparsed = PhotoshopIRB::parse($irb->toBinary());
		self::assertNotFalse($reparsed);
		self::assertCount(4, $reparsed);
		self::assertSame('https://example.org', $reparsed->getResource(PhotoshopResource::Url)->decodeText());
		self::assertTrue($reparsed->getResource(PhotoshopResource::CopyrightFlag)->decodeBoolean());
		self::assertSame(30, $reparsed->getResource(PhotoshopResource::GlobalAngle)->decodeInteger());
		self::assertSame('odd', $reparsed->getResource(0x0999)->getData());
		self::assertSame('nm', $reparsed->getResource(0x0999)->getName());
	}

	public function testIptcBridge()
	{
		$iptc = new IPTC();
		$iptc[IPTCTags::ObjectName] = 'IRB Title';
		$irb = new PhotoshopIRB();
		$irb->setIPTC($iptc);

		$reparsed = PhotoshopIRB::parse($irb->toBinary());
		self::assertSame('IRB Title', $reparsed->getIPTC()[IPTCTags::ObjectName]);

		$reparsed->setIPTC(null);
		self::assertNull($reparsed->getIPTC());
		self::assertFalse($reparsed->getResource(PhotoshopResource::IptcNaa) !== null);
	}

	public function testSettingTheIptcItAlreadyHoldsLeavesTheResourceAsItIs()
	{
		// Datasets no writer here would order this way, under a resource with a name.
		$block = "\x1C\x02\x78\x00\x07caption" . "\x1C\x02\x05\x00\x04name";
		$irb = new PhotoshopIRB();
		$irb->setResource(new PhotoshopResource(PhotoshopResource::IptcNaa, $block, 'named'));
		$before = $irb->toBinary();

		$iptc = $irb->getIPTC();
		$irb->setIPTC($iptc);
		self::assertSame('named', $irb->getResource(PhotoshopResource::IptcNaa)->getName());
		self::assertSame(bin2hex($before), bin2hex($irb->toBinary()));

		// A changed set replaces it.
		$iptc[IPTCTags::CaptionAbstract] = 'edited';
		$irb->setIPTC($iptc);
		self::assertSame("\x1C\x02\x78\x00\x06edited" . "\x1C\x02\x05\x00\x04name", $irb->getResource(PhotoshopResource::IptcNaa)->getData());
	}

	public function testAResourceNameLongerThanItsLengthByteCanStateIsRefused()
	{
		// The name is stored behind one byte that states its length.  One of 300 bytes was
		// written with a length of 44, and the rest of it read back as the resource's data.
		$name = str_repeat('n', 255);
		$irb = new PhotoshopIRB();
		$irb->setResource(new PhotoshopResource(0x0BB7, 'data', $name));
		$round = PhotoshopIRB::parse($irb->toBinary());
		self::assertSame($name, $round->getResource(0x0BB7)->getName());
		self::assertSame('data', $round->getResource(0x0BB7)->getData());

		$resource = new PhotoshopResource(0x0BB7, 'data');
		try {
			$resource->setName($name . 'n');
			self::fail('a name of 256 bytes cannot be stated');
		} catch (\InvalidArgumentException $refused) {
			self::assertStringContainsString('at most 255 bytes', $refused->getMessage());
		}
		self::assertSame('', $resource->getName());
		$this->expectException(\InvalidArgumentException::class);
		new PhotoshopResource(0x0BB7, 'data', $name . 'n');
	}

	public function testGetIptcAnswersNullForAnUnparsableResource()
	{
		$irb = new PhotoshopIRB();
		$irb->setResource(new PhotoshopResource(PhotoshopResource::IptcNaa, 'not an IIM dataset'));

		// The resource is there but its bytes are not IPTC, so nothing is returned ...
		self::assertNull($irb->getIPTC());
		// ... and the resource itself is left exactly as it was found.
		self::assertSame('not an IIM dataset', $irb->getResource(PhotoshopResource::IptcNaa)->getData());
		self::assertCount(1, $irb);

		// It is told apart from a block with none, reported, and removed only when a
		// carrier that was not read is asked to go.
		self::assertTrue($irb->getHasUnreadIptc());
		self::assertSame(['IPTC resource not read'], array_keys($irb->getUnreadData()));
		self::assertSame(['IPTC resource not read'], array_keys($irb->getUnreadData(PrivacyCategory::UnreadCarrier)));
		self::assertSame(0, $irb->clearPrivateData(PrivacyCategory::All & ~PrivacyCategory::UnreadCarrier));
		self::assertCount(1, $irb);
		self::assertSame(1, $irb->clearPrivateData(PrivacyCategory::UnreadCarrier));
		self::assertCount(0, $irb);

		self::assertFalse($irb->getHasUnreadIptc());
		$irb->setResource(new PhotoshopResource(PhotoshopResource::IptcNaa, ''));
		self::assertFalse($irb->getHasUnreadIptc(), 'an empty resource holds nothing to read');
		$irb->setResource(new PhotoshopResource(PhotoshopResource::IptcNaa, "\x1C\x02\x05\x00\x04name"));
		self::assertFalse($irb->getHasUnreadIptc());
		self::assertSame([], $irb->getUnreadData());
	}

	public function testDecoders()
	{
		$resolution = new PhotoshopResource(
			PhotoshopResource::ResolutionInfo,
			pack('N', 72 * 0x10000) . pack('n', 1) . pack('n', 2) . pack('N', 144 * 0x10000) . pack('n', 1) . pack('n', 1),
		);
		$decoded = $resolution->decodeResolutionInfo();
		self::assertEqualsWithDelta(72.0, $decoded['hRes'], 1e-9);
		self::assertEqualsWithDelta(144.0, $decoded['vRes'], 1e-9);

		$quality = new PhotoshopResource(PhotoshopResource::JpegQuality, pack('n', 8) . pack('n', 0x0101) . pack('n', 3));
		$decoded = $quality->decodeJpegQuality();
		self::assertSame(12, $decoded['quality']);
		self::assertSame('Progressive', $decoded['format']);
		self::assertSame(5, $decoded['progressiveScans']);

		$halftone = new PhotoshopResource(
			PhotoshopResource::GrayscaleHalftone,
			pack('N', 53 * 0x10000) . pack('n', 1) . pack('N', 45 * 0x10000) . pack('n', 1) . pack('n', 1) . str_repeat("\0", 4),
		);
		$channels = $halftone->decodeHalftone();
		self::assertEqualsWithDelta(53.0, $channels[0]['frequency'], 1e-9);
		self::assertEqualsWithDelta(45.0, $channels[0]['angle'], 1e-9);
		self::assertSame('Ellipse', $channels[0]['shape']);

		$curvePoints = [0, 0xFFFF, 100, 0xFFFF, 0xFFFF, 500, 0xFFFF, 0xFFFF, 0xFFFF, 900, 0xFFFF, 0xFFFF, 1000];
		$transfer = new PhotoshopResource(
			PhotoshopResource::GrayscaleTransferFunction,
			pack('n13', ...$curvePoints) . pack('n', 1),
		);
		$channels = $transfer->decodeTransferFunction();
		self::assertSame(0.0, $channels[0]['curve'][0]);
		self::assertSame(-1, $channels[0]['curve'][1]);
		self::assertSame(100.0, $channels[0]['curve'][12]);
		self::assertTrue($channels[0]['override']);

		$thumbJpeg = $this->jpegBytes(8, 6);
		$thumb = new PhotoshopResource(
			PhotoshopResource::Thumbnail5,
			pack('N', 1) . pack('N', 8) . pack('N', 6) . pack('N', 24) . pack('N', 144) . pack('N', strlen($thumbJpeg)) . pack('n', 24) . pack('n', 1) . $thumbJpeg,
		);
		$decoded = $thumb->decodeThumbnail();
		self::assertSame(8, $decoded['width']);
		self::assertSame($thumbJpeg, $decoded['jpeg']);

		$names = new PhotoshopResource(PhotoshopResource::IptcNaa);
		self::assertSame('IPTC-NAA record', $names->getResourceName());
		self::assertSame('Path Information', PhotoshopResourceNames::nameOf(0x0800));
	}

	public function testChunkingSplitsLargeBlocks()
	{
		$irb = new PhotoshopIRB();
		$irb->setResource(new PhotoshopResource(0x0999, str_repeat('A', 70000)));
		$segments = $irb->toSegments();
		self::assertGreaterThan(2, count($segments));
		foreach ($segments as $segment) {
			self::assertStringStartsWith(PhotoshopIRB::Signature, $segment);
			self::assertLessThanOrEqual(PhotoshopIRB::ChunkSize + strlen(PhotoshopIRB::Signature), strlen($segment));
		}
		$reparsed = PhotoshopIRB::parse(PhotoshopIRB::joinSegments($segments));
		self::assertSame(str_repeat('A', 70000), $reparsed->getResource(0x0999)->getData());
	}

	public function testTheSignatureInsideAResourceIsItsOwnText()
	{
		// A caption that holds the bytes of the signature: taken out wherever they occur,
		// the caption lost them.
		$caption = 'Text before ' . PhotoshopIRB::Signature . ' and after';
		$irb = new PhotoshopIRB();
		$irb->setResource(new PhotoshopResource(0x03F0, $caption));
		$segments = $irb->toSegments();
		self::assertSame($caption, PhotoshopIRB::parse($segments[0])->getResource(0x03F0)->getData());
		self::assertSame($caption, PhotoshopIRB::parse(PhotoshopIRB::joinSegments($segments))->getResource(0x03F0)->getData());
		// A piece with no signature of its own is joined as it is.
		self::assertSame('8BIMab', PhotoshopIRB::joinSegments([PhotoshopIRB::Signature . '8BIM', 'ab']));
	}

	public function testJpegIntegrationWithIrbAndIptcSync()
	{
		$jpeg = JPEGImage::fromString($this->jpegBytes());

		$iptc = new IPTC();
		$iptc[IPTCTags::ObjectName] = 'Original';
		$irb = new PhotoshopIRB();
		$irb->setIPTC($iptc);
		$irb->setResource(new PhotoshopResource(PhotoshopResource::Url, 'https://prado.example'));
		$jpeg->setPhotoshopIRB($irb);
		$jpeg->setIPTC($iptc);

		$reparsed = JPEGImage::fromString($jpeg->toBinary());
		self::assertNotNull($reparsed->getPhotoshopIRB());
		self::assertSame('https://prado.example', $reparsed->getPhotoshopIRB()->getResource(PhotoshopResource::Url)->decodeText());
		self::assertSame('Original', $reparsed->getIPTC()[IPTCTags::ObjectName]);

		// Editing the live IPTC syncs into the IRB on the next compose.
		$reparsed->getIPTC()[IPTCTags::ObjectName] = 'Edited';
		$again = JPEGImage::fromString($reparsed->toBinary());
		self::assertSame('Edited', $again->getIPTC()[IPTCTags::ObjectName]);
		self::assertSame('Edited', $again->getPhotoshopIRB()->getIPTC()[IPTCTags::ObjectName]);

		// A large IRB round-trips across multiple APP13 segments.
		$again->getPhotoshopIRB()->setResource(new PhotoshopResource(0x0998, str_repeat('B', 66000)));
		$multi = JPEGImage::fromString($again->toBinary());
		self::assertSame(str_repeat('B', 66000), $multi->getPhotoshopIRB()->getResource(0x0998)->getData());
	}

	public function testParseStopsAtATruncatedResourceHeader()
	{
		$irb = new PhotoshopIRB();
		$irb->setResource(new PhotoshopResource(PhotoshopResource::Url, 'https://example.org'));
		// A trailing 8BIM header that ends before its four size bytes is dropped.
		$stub = PhotoshopIRB::ResourceSignature . pack('n', 0x0999) . "\x00\x00" . "\x00\x00";
		self::assertSame(10, strlen($stub));

		$reparsed = PhotoshopIRB::parse($irb->toBinary() . $stub);
		self::assertCount(1, $reparsed);
		self::assertSame('https://example.org', $reparsed->getResource(PhotoshopResource::Url)->decodeText());
		self::assertNull($reparsed->getResource(0x0999));

		// A block that is nothing but the truncated header holds no resource at all.
		self::assertFalse(PhotoshopIRB::parse($stub));
	}

	public function testABlockOfMoreResourcesThanThePartCeilingAllowsReadsAsAbsent()
	{
		// Twelve bytes make an empty resource and each becomes an object, so a block of
		// nothing else is bounded the way a container's own parts are — but as metadata it
		// reads as absent rather than refusing the file that carries it.
		$empty = PhotoshopIRB::ResourceSignature . pack('n', 0x0FA0) . "\x00\x00" . pack('N', 0);
		ImageFile::setMaxParts(8);
		try {
			self::assertCount(8, PhotoshopIRB::parse(str_repeat($empty, 8)));
			self::assertFalse(PhotoshopIRB::parse(str_repeat($empty, 12)));

			$jpeg = JPEGImage::fromString("\xFF\xD8\xFF\xED" . pack('n', 2 + 14 + 144) . PhotoshopIRB::Signature . str_repeat($empty, 12) . "\xFF\xD9");
			self::assertNull($jpeg->getPhotoshopIRB());
		} finally {
			ImageFile::setMaxParts(null);
		}
	}

	public function testEmptyIrbHasNoSegments()
	{
		$irb = new PhotoshopIRB();
		self::assertSame('', $irb->toBinary());
		self::assertSame([], $irb->toSegments());

		$irb->setResource(new PhotoshopResource(PhotoshopResource::Url, 'https://example.org'));
		self::assertCount(1, $irb->toSegments());
	}

	public function testExifIrbBridge()
	{
		$irb = new PhotoshopIRB();
		$irb->setResource(new PhotoshopResource(PhotoshopResource::Url, 'https://embedded.example'));

		$exif = new Belisoful\Image\Meta\EXIF();
		$exif->setIRB($irb);
		$reparsed = Belisoful\Image\Meta\EXIF::fromSegment($exif->toBinary());
		self::assertSame('https://embedded.example', $reparsed->getIRB()->getResource(PhotoshopResource::Url)->decodeText());
	}
}

/** A resource block that shows the lists a scrub goes by. */
class TOpenIRB extends PhotoshopIRB
{
	public const PrivacyResources = parent::PrivacyResources;

	public const KeptResources = parent::KeptResources;

	public static function known(int $id): bool
	{
		return static::isKnownResource($id);
	}
}

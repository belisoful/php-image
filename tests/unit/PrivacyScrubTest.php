<?php

use Belisoful\Image\AVIImage;
use Belisoful\Image\BMFFFile;
use Belisoful\Image\JXLImage;
use Belisoful\Image\PrivacyScrubbableInterface;
use Belisoful\Image\Meta\EXIF;
use Belisoful\Image\Meta\EXIFAudio;
use Belisoful\Image\Meta\IPTC;
use Belisoful\Image\Meta\IPTCTags;
use Belisoful\Image\Meta\JFXX;
use Belisoful\Image\Meta\XMP;
use Belisoful\Image\GIFImage;
use Belisoful\Image\ImageChunk;
use Belisoful\Image\JPEGImage;
use Belisoful\Image\PhotoshopIRB;
use Belisoful\Image\PhotoshopResource;
use Belisoful\Image\PNGImage;
use Belisoful\Image\PrivacyCategory;
use Belisoful\Image\TIFFImage;
use Belisoful\Image\WebPImage;

/**
 * The metadata-wide privacy scrub: PrivacyCategory flags applied uniformly to every
 * carrier (XMP, IPTC, the Photoshop IRB — EXIF has its own suite) and fanned out by
 * every container to everything it holds.  A category must remove exactly its facts in
 * each carrier and leave the picture-describing fields, and a container scrub must reach
 * every carrier the format has.
 */
class PrivacyScrubTest extends PHPUnit\Framework\TestCase
{
	//
	// ─── The contract ────────────────────────────────────────────────────────
	//

	public function testEveryCarrierAndContainerImplementsTheContract()
	{
		foreach ([EXIF::class, XMP::class, IPTC::class, PhotoshopIRB::class,
			JPEGImage::class, PNGImage::class, TIFFImage::class, WebPImage::class, GIFImage::class, EXIFAudio::class] as $class) {
			self::assertContains(PrivacyScrubbableInterface::class, class_implements($class), "$class implements PrivacyScrubbableInterface");
		}
	}

	public function testCategoryBitsAreDistinctAndAllIsEveryBit()
	{
		$flags = [PrivacyCategory::Location, PrivacyCategory::Author, PrivacyCategory::Description,
			PrivacyCategory::CameraModel, PrivacyCategory::SerialNumber, PrivacyCategory::Timestamp,
			PrivacyCategory::Software, PrivacyCategory::MakerNote, PrivacyCategory::Thumbnail,
			PrivacyCategory::Interoperability];
		self::assertCount(count($flags), array_unique($flags));
		foreach ($flags as $flag) {
			self::assertSame(1, substr_count(decbin($flag), '1'), 'one bit per category');
			self::assertSame($flag, PrivacyCategory::All & $flag);
		}
		self::assertSame(-1, PrivacyCategory::All);
		self::assertSame(PrivacyCategory::Author | PrivacyCategory::SerialNumber | PrivacyCategory::MakerNote, PrivacyCategory::Identity);
		self::assertSame(PrivacyCategory::Location | PrivacyCategory::Timestamp | PrivacyCategory::Software, PrivacyCategory::Provenance);
	}

	//
	// ─── XMP ─────────────────────────────────────────────────────────────────
	//

	private function loadedXmp(): XMP
	{
		$xmp = XMP::blank();
		$xmp->setProperty(XMP::NS_DC, 'creator', 'Jane Doe');
		$xmp->setProperty(XMP::NS_DC, 'rights', '(c) Jane');
		$xmp->setProperty(XMP::NS_DC, 'description', 'At home with the kids');
		$xmp->setProperty(XMP::NS_DC, 'subject', ['family', 'home']);
		$xmp->setProperty(XMP::NS_XMP, 'CreateDate', '2026-01-01T12:00:00');
		$xmp->setProperty(XMP::NS_XMP, 'CreatorTool', 'Editor 1.0');
		$xmp->setProperty(XMP::NS_TIFF, 'Make', 'TestCam');
		$xmp->setProperty(XMP::NS_TIFF, 'Model', 'ZZ-1');
		$xmp->setProperty(XMP::NS_EXIF, 'GPSLatitude', '34,3.00N');
		$xmp->setProperty(XMP::NS_EXIF, 'GPSLongitude', '118,14.40W');
		$xmp->setProperty(XMP::NS_PHOTOSHOP, 'City', 'Los Angeles');
		$xmp->setProperty(XMP::NS_EXIF_AUX, 'SerialNumber', 'SN-000123');
		$xmp->setProperty(XMP::NS_MM, 'DocumentID', 'xmp.did:abc');
		$xmp->setProperty(XMP::NS_MM, 'InstanceID', 'xmp.iid:def');
		// non-identifying picture properties that must survive
		$xmp->setProperty(XMP::NS_EXIF, 'FNumber', '28/10');
		$xmp->setProperty(XMP::NS_EXIF, 'ExposureTime', '1/125');
		$xmp->setProperty(XMP::NS_TIFF, 'ImageWidth', '4000');
		return XMP::parse($xmp->toPacketText());   // reparse: realistic
	}

	private function xmpProbes(): array
	{
		return [
			'Location' => fn (XMP $x): bool => $x->getProperty(XMP::NS_EXIF, 'GPSLatitude') !== null,
			'Author' => fn (XMP $x): bool => $x->getProperty(XMP::NS_DC, 'creator') !== null,
			'Description' => fn (XMP $x): bool => $x->getProperty(XMP::NS_DC, 'description') !== null,
			'CameraModel' => fn (XMP $x): bool => $x->getProperty(XMP::NS_TIFF, 'Make') !== null,
			'SerialNumber' => fn (XMP $x): bool => $x->getProperty(XMP::NS_EXIF_AUX, 'SerialNumber') !== null,
			'Timestamp' => fn (XMP $x): bool => $x->getProperty(XMP::NS_XMP, 'CreateDate') !== null,
			'Software' => fn (XMP $x): bool => $x->getProperty(XMP::NS_XMP, 'CreatorTool') !== null,
		];
	}

	public function testXmpEachFlagRemovesExactlyItsCategory()
	{
		foreach ($this->xmpProbes() as $name => $probe) {
			$xmp = $this->loadedXmp();
			$xmp->clearPrivateData(constant(PrivacyCategory::class . '::' . $name));
			$xmp = XMP::parse($xmp->toPacketText());
			self::assertFalse($probe($xmp), "XMP $name should be removed by its flag");
			foreach ($this->xmpProbes() as $other => $otherProbe) {
				if ($other !== $name) {
					self::assertTrue($otherProbe($xmp), "XMP $name flag must not remove $other");
				}
			}
			self::assertSame('28/10', $xmp->getProperty(XMP::NS_EXIF, 'FNumber'), "$name keeps FNumber");
			self::assertSame('4000', $xmp->getProperty(XMP::NS_TIFF, 'ImageWidth'), "$name keeps ImageWidth");
		}
	}

	/** An XMP packet naming a face in both region schemas. */
	private function faceRegionXmp(): XMP
	{
		return XMP::parse('<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
			. '<rdf:Description rdf:about="" xmlns:mwg-rs="http://www.metadataworkinggroup.com/schemas/regions/"'
			. ' xmlns:stArea="http://ns.adobe.com/xmp/sType/Area#" xmlns:MP="http://ns.microsoft.com/photo/1.2/"'
			. ' xmlns:MPRI="http://ns.microsoft.com/photo/1.2/t/RegionInfo#" xmlns:MPReg="http://ns.microsoft.com/photo/1.2/t/Region#"'
			. ' xmlns:exif="http://ns.adobe.com/exif/1.0/" exif:FNumber="28/10">'
			. '<mwg-rs:Regions rdf:parseType="Resource"><mwg-rs:RegionList><rdf:Bag><rdf:li rdf:parseType="Resource">'
			. '<mwg-rs:Name>FaceSecretName</mwg-rs:Name><mwg-rs:Type>Face</mwg-rs:Type>'
			. '<mwg-rs:Area stArea:x="0.5" stArea:y="0.5" stArea:w="0.1" stArea:h="0.1"/>'
			. '</rdf:li></rdf:Bag></mwg-rs:RegionList></mwg-rs:Regions>'
			. '<MP:RegionInfo rdf:parseType="Resource"><MPRI:Regions><rdf:Bag><rdf:li rdf:parseType="Resource">'
			. '<MPReg:PersonDisplayName>FaceSecretPerson</MPReg:PersonDisplayName><MPReg:Rectangle>0.1, 0.1, 0.2, 0.2</MPReg:Rectangle>'
			. '</rdf:li></rdf:Bag></MPRI:Regions></MP:RegionInfo>'
			. '</rdf:Description></rdf:RDF></x:xmpmeta>');
	}

	public function testXmpFaceRegionsAreRemovedAsAuthor()
	{
		foreach (['Author' => PrivacyCategory::Author, 'Identity' => PrivacyCategory::Identity, 'All' => PrivacyCategory::All] as $name => $types) {
			$xmp = $this->faceRegionXmp();
			self::assertStringContainsString('FaceSecretName', $xmp->toPacketText());
			// A scrub of everything also counts the two namespaces only the regions used that
			// are no standard's, declared for nothing once the regions have gone; a standard
			// one declared under its own prefix (mwg-rs, stArea, MP) is not counted.
			self::assertSame($name === 'All' ? 4 : 2, $xmp->clearPrivateData($types), "$name removes both region sets");
			$packet = $xmp->toPacketText();
			self::assertStringNotContainsString('FaceSecretName', $packet, "$name removes the MWG face name");
			self::assertStringNotContainsString('FaceSecretPerson', $packet, "$name removes the Microsoft person name");
			self::assertSame('28/10', XMP::parse($packet)->getProperty(XMP::NS_EXIF, 'FNumber'), "$name keeps FNumber");
		}
		$xmp = $this->faceRegionXmp();
		$xmp->clearPrivateData(PrivacyCategory::Location | PrivacyCategory::Description);
		self::assertStringContainsString('FaceSecretName', $xmp->toPacketText(), 'only Author reaches the regions');
	}

	public function testXmpAllClearsEverythingIdentifying()
	{
		$xmp = $this->loadedXmp();
		$removed = $xmp->clearPrivateData();
		self::assertGreaterThanOrEqual(14, $removed);
		$xmp = XMP::parse($xmp->toPacketText());
		foreach ($this->xmpProbes() as $name => $probe) {
			self::assertFalse($probe($xmp), "All should remove XMP $name");
		}
		// The whole category, not just the probe property.
		foreach ([[XMP::NS_DC, 'rights'], [XMP::NS_DC, 'subject'], [XMP::NS_TIFF, 'Model'],
			[XMP::NS_EXIF, 'GPSLongitude'], [XMP::NS_PHOTOSHOP, 'City'], [XMP::NS_MM, 'DocumentID'],
			[XMP::NS_MM, 'InstanceID']] as [$ns, $prop]) {
			self::assertNull($xmp->getProperty($ns, $prop), "$prop should be gone");
		}
		self::assertSame('28/10', $xmp->getProperty(XMP::NS_EXIF, 'FNumber'));
		self::assertSame('1/125', $xmp->getProperty(XMP::NS_EXIF, 'ExposureTime'));
		self::assertSame(0, $xmp->clearPrivateData(), 'idempotent');
		self::assertSame(0, XMP::blank()->clearPrivateData(), 'empty packet is safe');
	}

	//
	// ─── IPTC ────────────────────────────────────────────────────────────────
	//

	private function loadedIptc(): IPTC
	{
		$iptc = new IPTC();
		$iptc[IPTCTags::ByLine] = ['Jane Doe'];
		$iptc[IPTCTags::Credit] = 'Jane Photo';
		$iptc[IPTCTags::CopyrightNotice] = '(c) Jane';
		$iptc[IPTCTags::City] = 'Los Angeles';
		$iptc[IPTCTags::ProvinceState] = 'California';
		$iptc[IPTCTags::CountryPrimaryLocationName] = 'USA';
		$iptc[IPTCTags::CaptionAbstract] = 'At home';
		$iptc[IPTCTags::Keywords] = ['family'];
		$iptc[IPTCTags::Headline] = 'Birthday';
		$iptc[IPTCTags::DateCreated] = '20260101';
		$iptc[IPTCTags::TimeCreated] = '120000+0000';
		$iptc[IPTCTags::OriginatingProgram] = 'Editor';
		$iptc[IPTCTags::UniqueDocumentID] = 'doc-1';
		$iptc[IPTCTags::ExifCameraInfo] = "II\x2A\x00camera";
		$iptc[IPTCTags::ServiceIdentifier] = 'SVC';
		$iptc[IPTCTags::DateSent] = '20260101';
		// non-identifying NewsPhoto fields that must survive
		$iptc[IPTCTags::ImageOrientation] = 'L';
		$iptc[IPTCTags::IPTCBitsPerSample] = 8;
		$bytes = $iptc->toBinary(false);
		return IPTC::parse($bytes);   // reparse: realistic
	}

	private function iptcProbes(): array
	{
		return [
			'Location' => fn (IPTC $i): bool => $i->contains(IPTCTags::City),
			'Author' => fn (IPTC $i): bool => $i->contains(IPTCTags::ByLine),
			'Description' => fn (IPTC $i): bool => $i->contains(IPTCTags::CaptionAbstract),
			'CameraModel' => fn (IPTC $i): bool => $i->contains(IPTCTags::ExifCameraInfo),
			'SerialNumber' => fn (IPTC $i): bool => $i->contains(IPTCTags::UniqueDocumentID),
			'Timestamp' => fn (IPTC $i): bool => $i->contains(IPTCTags::DateCreated),
			'Software' => fn (IPTC $i): bool => $i->contains(IPTCTags::OriginatingProgram),
		];
	}

	public function testIptcEachFlagRemovesExactlyItsCategory()
	{
		foreach ($this->iptcProbes() as $name => $probe) {
			$iptc = $this->loadedIptc();
			$iptc->clearPrivateData(constant(PrivacyCategory::class . '::' . $name));
			$bytes = $iptc->toBinary(false);
			$iptc = IPTC::parse($bytes);
			self::assertFalse($probe($iptc), "IPTC $name should be removed by its flag");
			foreach ($this->iptcProbes() as $other => $otherProbe) {
				if ($other !== $name) {
					self::assertTrue($otherProbe($iptc), "IPTC $name flag must not remove $other");
				}
			}
			self::assertTrue($iptc->contains(IPTCTags::ImageOrientation), "$name keeps ImageOrientation");
			self::assertTrue($iptc->contains(IPTCTags::IPTCBitsPerSample), "$name keeps BitsPerSample");
		}
	}

	public function testIptcAllClearsEverythingAndDoesNotRegenerateTheEnvelopeNumber()
	{
		$iptc = $this->loadedIptc();
		// IIM mandates DateSent, ServiceIdentifier, and EnvelopeNumber, and toBinary()
		// refills any missing one with TODAY'S date and a fresh identifier -- which would
		// stamp a new timestamp onto a scrubbed file.  A scrub pins them to a fixed,
		// obviously synthetic sentinel instead, and the result must be stable across writes.
		self::assertTrue($iptc->contains(IPTCTags::EnvelopeNumber));
		$iptc->clearPrivateData();
		self::assertSame(IPTC::ScrubbedDate, $iptc[IPTCTags::DateSent], 'DateSent is the sentinel, not today');
		self::assertSame(
			IPTC::computeEnvelopeNumber($iptc[IPTCTags::ServiceIdentifier], IPTC::ScrubbedDate),
			$iptc[IPTCTags::EnvelopeNumber],
			'the envelope number derives from the sentinel, so it is constant and reveals nothing',
		);
		self::assertNotSame(IPTC::formatIPTCDate(), $iptc[IPTCTags::DateSent], 'not today');

		$bytes = $iptc->toBinary(false);
		$iptc = IPTC::parse($bytes);
		foreach ($this->iptcProbes() as $name => $probe) {
			self::assertFalse($probe($iptc), "All should remove IPTC $name");
		}
		foreach ([IPTCTags::Credit, IPTCTags::CopyrightNotice, IPTCTags::ProvinceState,
			IPTCTags::CountryPrimaryLocationName, IPTCTags::Keywords, IPTCTags::Headline,
			IPTCTags::TimeCreated] as $dataset) {
			self::assertFalse($iptc->contains($dataset), "$dataset should be gone");
		}
		// The mandatory envelope stays, pinned to the sentinel, and the reparse kept it that way.
		self::assertSame(IPTC::ScrubbedServiceIdentifier, $iptc[IPTCTags::ServiceIdentifier], 'who sent it is replaced by a word that is no one\'s, and none is minted');
		self::assertSame(IPTC::ScrubbedDate, $iptc[IPTCTags::DateSent]);
		self::assertTrue($iptc->contains(IPTCTags::ImageOrientation));
		self::assertSame(0, $iptc->clearPrivateData(), 'idempotent');
		self::assertSame(0, (new IPTC())->clearPrivateData(), 'empty set is safe');
	}

	public function testIptcEnvelopeDateIsReplacedNeverMinted()
	{
		// A record set whose only identifying fact is its envelope date: the replacement
		// counts, so a container knows to write the carrier back.
		$iptc = new IPTC();
		$iptc[IPTCTags::ServiceIdentifier] = 'SVC';
		$iptc[IPTCTags::DateSent] = '20260101';
		$iptc[IPTCTags::ImageOrientation] = 'L';
		$bytes = $iptc->toBinary();   // conform() derives the envelope number, as any written record set has
		$iptc = IPTC::parse($bytes);
		self::assertTrue($iptc->contains(IPTCTags::EnvelopeNumber));
		self::assertSame(2, $iptc->clearPrivateData(PrivacyCategory::Timestamp), 'the date is replaced, and the envelope number made of it is derived again');
		self::assertSame(IPTC::ScrubbedDate, $iptc[IPTCTags::DateSent]);
		self::assertSame(IPTC::computeEnvelopeNumber('SVC', IPTC::ScrubbedDate), $iptc[IPTCTags::EnvelopeNumber]);
		self::assertSame(0, $iptc->clearPrivateData(PrivacyCategory::Timestamp), 'idempotent');

		// A record set with no envelope yet is not given one: nothing is minted.
		$fresh = new IPTC();
		$fresh[IPTCTags::ImageOrientation] = 'L';
		self::assertSame(0, $fresh->clearPrivateData());
		self::assertFalse($fresh->contains(IPTCTags::DateSent));
		self::assertFalse($fresh->contains(IPTCTags::EnvelopeNumber));
	}

	//
	// ─── Photoshop IRB ───────────────────────────────────────────────────────
	//

	public function testIrbRemovesItsOwnResourcesAndRedactsTheEmbeddedIptc()
	{
		$irb = new PhotoshopIRB();
		$irb->setResource(new PhotoshopResource(PhotoshopResource::Url, 'http://jane.example'));
		$irb->setResource(new PhotoshopResource(PhotoshopResource::CopyrightFlag, "\x01"));
		$irb->setResource(new PhotoshopResource(PhotoshopResource::CaptionString, 'a caption'));
		$irb->setResource(new PhotoshopResource(PhotoshopResource::VersionInfo, 'version bytes'));
		$irb->setResource(new PhotoshopResource(PhotoshopResource::Thumbnail5, 'thumb bytes'));
		$irb->setResource(new PhotoshopResource(0x03ED, pack('NnnNnn', 72 << 16, 1, 2, 72 << 16, 1, 2)));   // non-identifying
		$iptc = new IPTC();
		$iptc[IPTCTags::ByLine] = ['Jane'];
		$iptc[IPTCTags::ImageOrientation] = 'L';
		$irb->setIPTC($iptc);
		$irb = PhotoshopIRB::parse($irb->toBinary());

		// One flag at a time.
		$author = PhotoshopIRB::parse($irb->toBinary());
		$author->clearPrivateData(PrivacyCategory::Author);
		self::assertNull($author->getResource(PhotoshopResource::Url));
		self::assertNull($author->getResource(PhotoshopResource::CopyrightFlag));
		self::assertNotNull($author->getResource(PhotoshopResource::CaptionString), 'Author does not remove the caption');
		self::assertNotNull($author->getResource(PhotoshopResource::Thumbnail5));
		self::assertFalse($author->getIPTC()->contains(IPTCTags::ByLine), 'the embedded IPTC by-line went with Author');
		self::assertTrue($author->getIPTC()->contains(IPTCTags::ImageOrientation), 'the embedded IPTC is redacted, not dropped');

		$thumb = PhotoshopIRB::parse($irb->toBinary());
		$thumb->clearPrivateData(PrivacyCategory::Thumbnail);
		self::assertNull($thumb->getResource(PhotoshopResource::Thumbnail5));
		self::assertNotNull($thumb->getResource(PhotoshopResource::Url));

		// Everything.
		$removed = $irb->clearPrivateData();
		self::assertGreaterThanOrEqual(6, $removed);
		$irb = PhotoshopIRB::parse($irb->toBinary());
		foreach ([PhotoshopResource::Url, PhotoshopResource::CopyrightFlag, PhotoshopResource::CaptionString,
			PhotoshopResource::VersionInfo, PhotoshopResource::Thumbnail5] as $id) {
			self::assertNull($irb->getResource($id), "resource $id should be gone");
		}
		self::assertNotNull($irb->getResource(0x03ED), 'the resolution info survives');
		self::assertNotNull($irb->getIPTC());
		self::assertTrue($irb->getIPTC()->contains(IPTCTags::ImageOrientation));
		self::assertSame(0, (new PhotoshopIRB())->clearPrivateData(), 'empty block is safe');
	}

	//
	// ─── Containers: one call reaches every carrier ──────────────────────────
	//

	private function gdImage(): \GdImage
	{
		$image = imagecreatetruecolor(6, 4);
		imagefilledrectangle($image, 0, 0, 5, 3, imagecolorallocate($image, 10, 120, 200));
		return $image;
	}

	private function encoded(string $function): string
	{
		ob_start();
		$function($this->gdImage());
		return (string) ob_get_clean();
	}

	private function loadedExif(): EXIF
	{
		$exif = new EXIF();
		$exif->setSignature('');
		$exif->setValueByName('Artist', 'Jane Doe');
		$exif->setValueByName('Make', 'TestCam');
		$exif->setValueByName('FNumber', 2.8);
		$exif->setLatitude(34.05);
		$exif->setLongitude(-118.24);
		return $exif;
	}

	private function loadedContainerXmp(): XMP
	{
		$xmp = XMP::blank();
		$xmp->setProperty(XMP::NS_DC, 'creator', 'Jane Doe');
		$xmp->setProperty(XMP::NS_EXIF, 'FNumber', '28/10');
		return $xmp;
	}

	private function loadedContainerIptc(): IPTC
	{
		$iptc = new IPTC();
		$iptc[IPTCTags::ByLine] = ['Jane Doe'];
		$iptc[IPTCTags::ImageOrientation] = 'L';
		return $iptc;
	}

	/**
	 * Loads every carrier a container supports, scrubs the container, reparses, and
	 * asserts each carrier was reached and its picture-describing fields survived.
	 * @param string $class The container class.
	 * @param string $bytes The bare container bytes.
	 * @param callable $extras Adds format-specific carriers to the container.
	 * @param callable $extrasGone Asserts the format-specific carriers were removed.
	 */
	private function assertContainerScrubReachesEveryCarrier(string $class, string $bytes, callable $extras, callable $extrasGone): void
	{
		$file = $class::fromString($bytes);
		try {
			$file->setEXIF($this->loadedExif());
		} catch (\RuntimeException $e) {
			// GIF has no EXIF carrier at all.
		}
		$file->setXMP($this->loadedContainerXmp());
		$hasIptc = false;
		try {
			$file->setIPTC($this->loadedContainerIptc());
			$hasIptc = true;
		} catch (\RuntimeException $e) {
			// WebP and GIF define no IPTC carrier.
		}
		$extras($file);
		$file = $class::fromString($file->toBinary());   // realistic: scrub a parsed file

		$removed = $file->clearPrivateData();
		self::assertGreaterThan(0, $removed, "$class removed something");
		$scrubbed = $file->toBinary();
		$round = $class::fromString($scrubbed);

		// Gone from the file, not merely from what the accessors return: a container that
		// writes around its media must not leave the old bytes where nothing points at them.
		foreach (['Jane Doe', 'TestCam', 'Her Movie'] as $private) {
			self::assertStringNotContainsString($private, $scrubbed, "$class leaves no '$private' in the bytes");
		}

		if ($round->getEXIF() !== null) {   // every container exposes getEXIF; only some carry one
			self::assertNull($round->getEXIF()->getValueByName('Artist'), "$class EXIF Artist gone");
			self::assertNull($round->getEXIF()->getValueByName('Make'), "$class EXIF Make gone");
			self::assertNull($round->getEXIF()->getLatitude(), "$class EXIF GPS gone");
			self::assertNotNull($round->getEXIF()->getValueByName('FNumber'), "$class EXIF FNumber kept");
		}
		self::assertNull($round->getXMP()?->getProperty(XMP::NS_DC, 'creator'), "$class XMP creator gone");
		self::assertSame('28/10', $round->getXMP()?->getProperty(XMP::NS_EXIF, 'FNumber'), "$class XMP FNumber kept");
		if ($hasIptc) {
			self::assertFalse($round->getIPTC()?->contains(IPTCTags::ByLine) ?? false, "$class IPTC by-line gone");
			self::assertTrue($round->getIPTC()?->contains(IPTCTags::ImageOrientation) ?? false, "$class IPTC orientation kept");
		}
		$extrasGone($round);

		// A second scrub finds nothing.
		self::assertSame(0, $round->clearPrivateData(), "$class scrub is idempotent");
	}

	public function testJpegScrubReachesEveryCarrier()
	{
		$this->assertContainerScrubReachesEveryCarrier(
			JPEGImage::class,
			$this->encoded('imagejpeg'),
			function (JPEGImage $jpeg): void {
				$jpeg->setComment('hi Jane');
				$jfxx = new JFXX();
				$jfxx->setImage($this->gdImage(), JFXX::JPEG_THUMB);
				$jpeg->setJFXX($jfxx);
			},
			function (JPEGImage $jpeg): void {
				self::assertNull($jpeg->getComment(), 'JPEG comment gone');
				self::assertNull($jpeg->getJFXX(), 'JFXX thumbnail gone');
			},
		);
	}

	public function testPngScrubReachesEveryCarrier()
	{
		$this->assertContainerScrubReachesEveryCarrier(
			PNGImage::class,
			$this->encoded('imagepng'),
			function (PNGImage $png): void {
				$png->addChunk(new ImageChunk('tEXt', 0, 0, "Author\0Jane Doe"));
				$png->addChunk(new ImageChunk('tEXt', 0, 0, "Comment\0hi Jane"));
			},
			function (PNGImage $png): void {
				foreach ($png->getChunks() as $chunk) {
					if ($chunk->getType() === 'tEXt') {
						self::assertStringStartsNotWith("Author\0", $chunk->getData(), 'PNG Author tEXt gone');
						self::assertStringStartsNotWith("Comment\0", $chunk->getData(), 'PNG Comment tEXt gone');
					}
				}
			},
		);
	}

	public function testTiffScrubReachesItsLiveExif()
	{
		$this->assertContainerScrubReachesEveryCarrier(
			TIFFImage::class,
			TIFFImage::fromImage($this->gdImage())->toBinary(),
			fn (TIFFImage $tiff) => null,
			fn (TIFFImage $tiff) => null,
		);
	}

	public function testWebPScrubReachesEveryCarrier()
	{
		if (!function_exists('imagewebp')) {
			self::markTestSkipped('GD lacks WebP support.');
		}
		$this->assertContainerScrubReachesEveryCarrier(
			WebPImage::class,
			$this->encoded('imagewebp'),
			fn (WebPImage $webp) => null,
			fn (WebPImage $webp) => null,
		);
	}

	public function testGifScrubReachesEveryCarrier()
	{
		$this->assertContainerScrubReachesEveryCarrier(
			GIFImage::class,
			$this->encoded('imagegif'),
			fn (GIFImage $gif) => $gif->addComment('hi Jane'),
			fn (GIFImage $gif) => self::assertSame([], $gif->getComments(), 'GIF comment gone'),
		);
	}

	public function testAviScrubReachesEveryCarrier()
	{
		$this->assertContainerScrubReachesEveryCarrier(
			AVIImage::class,
			ContainerFixtures::avi(),
			function (AVIImage $avi) {
				$avi->setInfoValue(AVIImage::InfoArtist, 'Jane Doe');
				$avi->setInfoValue(AVIImage::InfoName, 'Her Movie');
				$avi->setDigitizationTime('Mon Jan 01 00:00:00 2024');
			},
			function (AVIImage $avi) {
				self::assertNull($avi->getInfo()[AVIImage::InfoArtist] ?? null, 'AVI INFO artist gone');
				self::assertNull($avi->getInfo()[AVIImage::InfoName] ?? null, 'AVI INFO name gone');
				self::assertNull($avi->getDigitizationTime(), 'AVI IDIT gone');
			},
		);
	}

	/** A movie keeps its identifying fields in `moov`/`udta`, not in an item. */
	public function testBmffMovieScrubReachesEveryCarrier()
	{
		$this->assertContainerScrubReachesEveryCarrier(
			BMFFFile::class,
			ContainerFixtures::movie(),
			function (BMFFFile $bmff) {
				$bmff->setUserDataValue(BMFFFile::KeyArtist, 'Jane Doe');
				$bmff->setUserDataValue(BMFFFile::KeyLocation, '+34.05-118.24/');
				$bmff->setUserDataValue(BMFFFile::KeyEncoder, 'TestEnc');
			},
			function (BMFFFile $bmff) {
				self::assertNull($bmff->getUserDataValue(BMFFFile::KeyArtist), 'BMFF author user data gone');
				self::assertNull($bmff->getUserDataValue(BMFFFile::KeyLocation), 'BMFF location user data gone');
				self::assertNull($bmff->getUserDataValue(BMFFFile::KeyEncoder), 'BMFF encoder user data gone');
			},
		);
	}

	/** A movie keeps where it was taken in a track as well, a sample for every moment, and what was said in it in another. */
	public function testBmffMovieScrubReachesTheTracksThatAreNotItsPicturesOrSound()
	{
		$entry = [ContainerFixtures::class, 'sampleEntry'];
		$movie = ContainerFixtures::movieOfTracks([
			['vide', $entry('avc1'), ['the frames']],
			['soun', $entry('mp4a'), ['the sound']],
			['meta', $entry('gpmd'), ['+34.05-118.24/']],
			['sbtl', $entry('tx3g'), ['Jane Doe speaks']],
		]);

		// One flag removes the track of its category, with its samples, and no other.
		$file = BMFFFile::fromString($movie);
		self::assertSame(1, $file->clearPrivateData(PrivacyCategory::Location));
		self::assertStringNotContainsString('+34.05', $file->toBinary());
		self::assertStringContainsString('Jane Doe speaks', $file->toBinary());

		$file = BMFFFile::fromString($movie);
		self::assertSame(2, $file->clearPrivateData());
		$scrubbed = $file->toBinary();
		self::assertSame(strlen($movie), strlen($scrubbed), 'nothing in the file has moved');
		self::assertStringNotContainsString('+34.05', $scrubbed);
		self::assertStringNotContainsString('Jane Doe', $scrubbed);
		self::assertSame(strpos($movie, 'the framesthe sound'), strpos($scrubbed, 'the framesthe sound'), 'the pictures and the sound are where they were');
		self::assertSame(2, substr_count($scrubbed, 'trak'));
		self::assertSame(0, BMFFFile::fromString($scrubbed)->clearPrivateData(), 'the scrub is idempotent');
	}

	/** A still keeps its EXIF in a `meta` item instead, which the same one call must reach. */
	public function testBmffStillScrubReachesItsExifItem()
	{
		$this->assertContainerScrubReachesEveryCarrier(
			BMFFFile::class,
			ContainerFixtures::heif(),
			fn (BMFFFile $bmff) => null,
			fn (BMFFFile $bmff) => null,
		);
	}

	public function testJxlScrubReachesEveryCarrier()
	{
		$this->assertContainerScrubReachesEveryCarrier(
			JXLImage::class,
			ContainerFixtures::jxl(),
			fn (JXLImage $jxl) => null,
			fn (JXLImage $jxl) => null,
		);
	}

	public function testContainerFlagIsolation()
	{
		// A single flag on a container removes that category from every carrier and
		// nothing else from any of them.
		$jpeg = JPEGImage::fromString($this->encoded('imagejpeg'));
		$jpeg->setEXIF($this->loadedExif());
		$jpeg->setXMP($this->loadedContainerXmp());
		$jpeg->setIPTC($this->loadedContainerIptc());
		$jpeg->setComment('hi Jane');
		$jpeg = JPEGImage::fromString($jpeg->toBinary());

		$jpeg->clearPrivateData(PrivacyCategory::Location);
		$round = JPEGImage::fromString($jpeg->toBinary());
		self::assertNull($round->getEXIF()->getLatitude(), 'Location removed EXIF GPS');
		self::assertSame('Jane Doe', $round->getEXIF()->getValueByName('Artist'), 'Location kept EXIF Artist');
		self::assertSame('Jane Doe', $round->getXMP()->getProperty(XMP::NS_DC, 'creator'), 'Location kept XMP creator');
		self::assertTrue($round->getIPTC()->contains(IPTCTags::ByLine), 'Location kept IPTC by-line');
		self::assertSame('hi Jane', $round->getComment(), 'Location kept the comment');

		$round->clearPrivateData(PrivacyCategory::Author);
		$again = JPEGImage::fromString($round->toBinary());
		self::assertNull($again->getEXIF()->getValueByName('Artist'));
		self::assertNull($again->getXMP()->getProperty(XMP::NS_DC, 'creator'));
		self::assertFalse($again->getIPTC()->contains(IPTCTags::ByLine));
		self::assertSame('hi Jane', $again->getComment(), 'Author does not remove a comment');
		self::assertSame('TestCam', $again->getEXIF()->getValueByName('Make'), 'Author does not remove the camera');
	}

	public function testContainerWithNoMetadataIsSafe()
	{
		foreach (['imagepng' => PNGImage::class, 'imagegif' => GIFImage::class] as $fn => $class) {
			$file = $class::fromString($this->encoded($fn));
			self::assertSame(0, $file->clearPrivateData(), "$class with no metadata removes nothing");
			self::assertSame([6, 4], [$file->getWidth(), $file->getHeight()], "$class is untouched");
		}
	}

	public function testGdEncoderCommentIsTreatedAsSoftwareMetadata()
	{
		// GD stamps a "CREATOR: gd-jpeg ..." COM comment into every JPEG it writes -- a
		// real toolchain fingerprint -- so a "bare" GD JPEG is not metadata-free, and the
		// scrub correctly removes it under Description.
		$jpeg = JPEGImage::fromString($this->encoded('imagejpeg'));
		self::assertStringStartsWith('CREATOR:', (string) $jpeg->getComment());
		self::assertSame(1, $jpeg->clearPrivateData());
		self::assertNull($jpeg->getComment());
		self::assertSame(0, $jpeg->clearPrivateData(), 'and nothing is left');
	}

	/** A JPEG whose second image, past the first EOI, carries GPS — as an MPF file does. */
	private function jpegWithTrailingGpsImage(): string
	{
		$second = JPEGImage::fromString($this->encoded('imagejpeg'));
		$second->setEXIF($this->loadedExif());
		$primary = $this->encoded('imagejpeg');
		$mpf = "\xFF\xE2" . pack('n', 2 + 8) . JPEGImage::MPF_IDENTIFIER . "MM\x00\x2A";
		return substr($primary, 0, 2) . $mpf . substr($primary, 2) . $second->toBinary();
	}

	public function testJpegScrubDropsTheImagesAfterTheEndOfImage()
	{
		foreach ([PrivacyCategory::All, PrivacyCategory::Location | PrivacyCategory::TrailingData, PrivacyCategory::TrailingData] as $types) {
			$jpeg = JPEGImage::fromString($this->jpegWithTrailingGpsImage());
			$trailing = $jpeg->getTrailingData();
			self::assertTrue(JPEGImage::isJPEG($trailing));
			self::assertNotNull(JPEGImage::fromString($trailing)->getEXIF()->getLatitude(), 'the trailing image has GPS');
			self::assertStringContainsString(JPEGImage::MPF_IDENTIFIER, $jpeg->toBinary());

			self::assertGreaterThan(0, $jpeg->clearPrivateData($types));
			$round = JPEGImage::fromString($jpeg->toBinary());
			self::assertSame('', $round->getTrailingData(), "category $types drops the trailing image");
			self::assertStringNotContainsString(JPEGImage::MPF_IDENTIFIER, $round->toBinary(), 'and the MPF index');
			self::assertStringEndsWith("\xFF\xD9", $round->toBinary());
			self::assertSame([6, 4], [$round->getWidth(), $round->getHeight()]);
			self::assertNotFalse($round->getImage(), 'the primary image still decodes');
			self::assertSame([], $round->getUnreadData());
		}
	}

	public function testAScrubOfFewerCategoriesLeavesTheTrailingImagesAndSaysSo()
	{
		// The images after the end of the picture cannot be cleaned by category, only
		// removed: asking for the location does not cost the file its other pictures.
		foreach ([PrivacyCategory::Location, PrivacyCategory::Thumbnail, PrivacyCategory::UnreadCarrier | PrivacyCategory::UnknownBlock] as $types) {
			$jpeg = JPEGImage::fromString($this->jpegWithTrailingGpsImage());
			$trailing = $jpeg->getTrailingData();
			$jpeg->clearPrivateData($types);
			$round = JPEGImage::fromString($jpeg->toBinary());
			self::assertSame($trailing, $round->getTrailingData(), "category $types leaves the trailing image");
			self::assertStringContainsString(JPEGImage::MPF_IDENTIFIER, $round->toBinary());
			$unread = $round->getUnreadData();
			self::assertSame(['data after the end of the image'], array_keys($unread));
			self::assertStringContainsString(strlen($trailing) . ' bytes and 1 index segment:', $unread['data after the end of the image']);
			self::assertSame($unread, $round->getUnreadData(PrivacyCategory::TrailingData));
			self::assertSame([], $round->getUnreadData(PrivacyCategory::UnreadCarrier | PrivacyCategory::UnknownBlock));
		}
	}

	public function testGifScrubDropsTheBytesAfterTheTrailer()
	{
		$gif = GIFImage::fromString($this->encoded('imagegif') . 'appended secret');
		self::assertSame('appended secret', $gif->getTrailingData());
		// A scrub of other categories leaves what it cannot read, and says what that is.
		self::assertSame(0, $gif->clearPrivateData(PrivacyCategory::Location));
		self::assertSame(['data after the trailer' => '15 bytes where no decoder of the picture looks'], $gif->getUnreadData());
		self::assertSame([], $gif->getUnreadData(PrivacyCategory::UnreadCarrier));
		self::assertSame(1, $gif->clearPrivateData(PrivacyCategory::TrailingData));
		self::assertSame('', GIFImage::fromString($gif->toBinary())->getTrailingData());
		self::assertSame(0, $gif->clearPrivateData(), 'and nothing is left');
		self::assertSame(1, GIFImage::fromString($this->encoded('imagegif') . 'x')->clearPrivateData(), 'every category takes it too');
		self::assertSame(0, GIFImage::fromString($this->encoded('imagegif') . 'x')->clearPrivateData(0), 'no category, nothing removed');
	}

	public function testAContainerThatRefusesAWriteBackDoesNotReportTheScrub()
	{
		$png = new class () extends PNGImage {
			public ?XMP $live = null;

			public function getXMP(): ?XMP
			{
				return $this->live;
			}

			public function setXMP(?XMP $xmp): void
			{
				throw new \RuntimeException('probe refuses the write-back');
			}
		};
		$png->live = $this->loadedContainerXmp();
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('probe refuses the write-back');
		$png->clearPrivateData(PrivacyCategory::Author);
	}
}

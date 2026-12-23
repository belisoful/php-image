<?php

use Belisoful\Image\ICC\ICCProfile;
use Belisoful\Image\ImageFile;
use Belisoful\Image\Meta\EXIF;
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
		$kept = array_keys(TOpenIRB::KeptResources);
		self::assertSame([], array_intersect($private, $kept));
		self::assertSame([], array_diff(array_keys(TOpenIRB::KeptFields), $kept), 'only a kept resource has fields it is held to');
		$carriers = [PhotoshopResource::IptcNaa, ...PhotoshopIRB::CarrierCopyResources];
		foreach ((new \ReflectionClass(PhotoshopResource::class))->getConstants() as $name => $id) {
			if (is_int($id) && $id >= 0x03E8) {
				$lists = (int) in_array($id, $private, true) + (int) in_array($id, $kept, true) + (int) in_array($id, $carriers, true);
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
			$irb->setResource(new PhotoshopResource(2000, pack('n', 6) . str_repeat("\0", 24), 'the name of the path'));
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

	public function testAKeptResourceIsHeldToTheFormItIsKeptFor()
	{
		// Kept by its number alone, a resource held whatever was put under it: the
		// resolution, the guides, the profile, a path and the print flags of a block all
		// came through a scrub of everything as text.  Each is kept for a form, and one
		// that is not of that form is something else under its number.
		$curve = pack('n*', 0, ...array_fill(0, 11, 0xFFFF), ...[1000, 0]);
		$screen = pack('NnNn', 53 << 16, 1, 45 << 16, 1) . "\0\0\0\0\0\1";
		$profile = pack('N', 132) . str_repeat("\0", 32) . 'acsp' . str_repeat("\0", 92);
		$sound = [
			[PhotoshopResource::ResolutionInfo, pack('NnnNnn', 72 << 16, 1, 2, 72 << 16, 1, 2)],
			[0x03F3, str_repeat("\0\1", 4)],
			[0x03F3, str_repeat("\0\1", 4) . "\0"],
			[PhotoshopResource::GrayscaleHalftone, $screen],
			[PhotoshopResource::ColorHalftone, str_repeat($screen, 4)],
			[0x03F6, str_repeat($screen, 2)],
			[PhotoshopResource::GrayscaleTransferFunction, $curve],
			[PhotoshopResource::ColorTransferFunction, str_repeat($curve, 4)],
			[0x03F9, str_repeat($curve, 3)],
			[0x03FB, "\0\1"],
			[0x03FE, "\0\1\1"],
			[0x0400, "\0\0"],
			[0x0402, pack('n*', 0, 1, 1, 8000)],
			[PhotoshopResource::JpegQuality, pack('nnn', 0xFFFC, 0x0101, 3)],
			[PhotoshopResource::JpegQuality, pack('nnn', 8, 0, 1) . "\1"],
			[PhotoshopResource::GridAndGuides, pack('NNNN', 1, 576, 576, 2) . pack('NC', 100, 0) . pack('NC', 200, 1)],
			[PhotoshopResource::GlobalAngle, pack('N', 30)],
			[PhotoshopResource::ICCProfile, $profile],
			[PhotoshopResource::ICCUntagged, "\1"],
			[0x0412, "\1"],
			[0x0416, "\0\1"],
			[0x0417, "\xFF\xFF"],
			[PhotoshopResource::GlobalAltitude, pack('N', 30)],
			[0x041D, pack('N*', 1, 2)],
			[0x0426, pack('n', 1) . str_repeat("\0", 12)],
			[0x0428, pack('N', 1) . pack('E', 1.0)],
			[0x2710, pack('n', 1) . str_repeat("\0", 8)],
			[2000, pack('n', 6) . str_repeat("\0", 24) . pack('n', 8) . str_repeat("\0", 24)],
			[2997, ''],
		];
		foreach ($sound as [$id, $data]) {
			$irb = PhotoshopIRB::parse((new TOpenIRB())->with($id, $data)->toBinary());
			self::assertSame([], $irb->getUnreadData(), sprintf('0x%04X of %d bytes', $id, strlen($data)));
			self::assertSame(0, $irb->clearPrivateData(), sprintf('0x%04X', $id));
			self::assertSame($data, $irb->getResource($id)->getData());
		}

		$unsound = [
			'text the length of a resolution' => [PhotoshopResource::ResolutionInfo, 'SECRET-16-bytes!'],
			'a resolution too long' => [PhotoshopResource::ResolutionInfo, str_repeat("\0", 17)],
			'a resolution too short' => [PhotoshopResource::ResolutionInfo, str_repeat("\0", 15)],
			'a print flag that is no flag' => [0x03F3, "\0\0\0\0\0\0\0\2"],
			'a screen and a byte' => [0x03F6, $screen . "\0"],
			'a screen in no unit' => [PhotoshopResource::GrayscaleHalftone, substr_replace($screen, pack('n', 3), 4, 2)],
			'the second screen ending in no flag' => [0x03F6, $screen . substr($screen, 0, 17) . "\7"],
			'a curve past its top' => [PhotoshopResource::GrayscaleTransferFunction, substr_replace($curve, pack('n', 1001), 4, 2)],
			'a curve under its bottom' => [PhotoshopResource::GrayscaleTransferFunction, substr_replace($curve, pack('n', 0xFFFE), 4, 2)],
			'the third curve of text' => [PhotoshopResource::ColorTransferFunction, str_repeat($curve, 2) . str_pad('SECRET', 28, '.') . $curve],
			'a layer in a group no document has' => [0x0402, pack('n*', 0, 8001)],
			'more layers than a document has' => [0x0402, str_repeat("\0", 16002)],
			'a quality that is none' => [PhotoshopResource::JpegQuality, pack('nnn', 17, 0, 1)],
			'guides that are not the number stated' => [PhotoshopResource::GridAndGuides, pack('NNNN', 1, 576, 576, 3) . str_repeat("\0", 10)],
			'guides of no version' => [PhotoshopResource::GridAndGuides, pack('NNNN', 2, 576, 576, 0)],
			'text under the guides' => [PhotoshopResource::GridAndGuides, str_pad('SECRET', 21, '.')],
			'a profile with no signature' => [PhotoshopResource::ICCProfile, pack('N', 132) . str_repeat("\0", 128)],
			'a profile of another length' => [PhotoshopResource::ICCProfile, $profile . 'SECRET'],
			'a flag that is none' => [PhotoshopResource::ICCUntagged, 'S'],
			'more channels than a document has' => [0x041D, str_repeat("\0", 228)],
			'a print scale of no style' => [0x0426, pack('n', 3) . str_repeat("\0", 12)],
			'an aspect ratio of no version' => [0x0428, 'SECRET-12byt'],
			'print flags of no version' => [0x2710, 'SECRET-10.'],
			'a path cut short' => [2000, pack('n', 6) . str_repeat("\0", 25)],
			'a path record of no kind' => [2000, pack('n', 9) . str_repeat("\0", 24)],
			'text under a path' => [2001, str_pad('SECRET', 26, '.')],
		];
		foreach ($unsound as $what => [$id, $data]) {
			$irb = PhotoshopIRB::parse((new TOpenIRB())->with(PhotoshopResource::GlobalAngle, pack('N', 30))->with($id, $data)->toBinary());
			$unread = $irb->getUnreadData();
			self::assertSame(['resources holding more than they are defined to'], array_keys($unread), $what);
			self::assertStringStartsWith('1 of them, ' . strlen($data) . ' bytes', current($unread), $what);
			self::assertSame([], $irb->getUnreadData(PrivacyCategory::All & ~PrivacyCategory::UnknownBlock), $what);
			self::assertSame(0, $irb->clearPrivateData(PrivacyCategory::All & ~PrivacyCategory::UnknownBlock), $what);
			self::assertNotNull($irb->getResource($id), $what);
			self::assertSame(1, $irb->clearPrivateData(PrivacyCategory::UnknownBlock), $what);
			self::assertNull($irb->getResource($id), $what);
			self::assertCount(1, $irb, $what);
			self::assertSame(0, PhotoshopIRB::parse($irb->toBinary())->clearPrivateData(), $what);
		}

		// The three whose form is their writer's own are not kept, there being nothing
		// to hold them to.
		foreach ([0x03FA, 0x03FD, 0x0413] as $id) {
			self::assertFalse(TOpenIRB::known($id));
		}
	}

	public function testAResourceThatRepeatsAnIdIsJudgedAsTheResourceItIs()
	{
		// Reported only as a repeat, the second resource of an id the scrub of unknown
		// blocks removed was left, and became the first of its id for the next scrub to
		// remove: a scrub that removes something the second time is not the same scrub.
		$resource = static fn (int $id, string $data): string => '8BIM' . pack('n', $id) . "\0\0" . pack('N', strlen($data)) . $data . (strlen($data) & 1 ? "\0" : '');
		$block = $resource(PhotoshopResource::JpegQuality, 'SECRET-first') . $resource(PhotoshopResource::JpegQuality, 'SECRET-second')
			. $resource(0x2000, 'SECRET-third') . $resource(0x2000, 'SECRET-fourth') . $resource(PhotoshopResource::Url, 'a') . $resource(PhotoshopResource::Url, 'b');
		$irb = PhotoshopIRB::parse($block);
		self::assertSame(['resources that repeat an id', 'resources with no known purpose', 'resources holding more than they are defined to'], array_keys($irb->getUnreadData()));
		self::assertStringStartsWith('2 of them', $irb->getUnreadData()['resources holding more than they are defined to']);
		self::assertSame(2, $irb->clearPrivateData(PrivacyCategory::UnknownBlock));
		self::assertStringNotContainsString('SECRET', $irb->toBinary());
		self::assertSame(0, $irb->clearPrivateData(PrivacyCategory::UnknownBlock));
		self::assertSame(['a', 'b'], array_map(static fn (PhotoshopResource $each): string => $each->getData(), $irb->getResources()));
	}

	public function testTheCopyOfTheColorProfileLosesItsTextByCategory()
	{
		// The block's copy of the color profile kept the maker, the model and the date of
		// calibration a profiling tool wrote, through a scrub of everything.
		$profile = ICCProfile::parse(ICCProfileBuilder::sRgb());
		$profile->setTag('dmnd', ICCProfileBuilder::descTag('SECRET-maker'));
		$profile->setTag('dmdd', ICCProfileBuilder::descTag('SECRET-model'));
		$profile->setTag('calt', 'dtim' . "\0\0\0\0" . pack('n6', 2026, 1, 2, 3, 4, 5));
		$irb = new PhotoshopIRB();
		$irb->setResource(new PhotoshopResource(PhotoshopResource::ICCProfile, $profile->toBinary()));
		$irb = PhotoshopIRB::parse($irb->toBinary());
		self::assertSame([], $irb->getUnreadData());
		self::assertSame(0, $irb->clearPrivateData(PrivacyCategory::Location | PrivacyCategory::Unread));
		self::assertSame(2, $irb->clearPrivateData(PrivacyCategory::CameraModel));
		self::assertSame(1, $irb->clearPrivateData());
		$kept = ICCProfile::parse((string) PhotoshopIRB::parse($irb->toBinary())->getICCProfile());
		self::assertSame([ICCProfile::parse(ICCProfileBuilder::sRgb())->getTagSignatures(), false], [$kept->getTagSignatures(), str_contains($irb->toBinary(), 'SECRET')]);
		self::assertSame(0, $irb->clearPrivateData());

		// A profile that held nothing else describes no color, and goes.
		$irb->setResource(new PhotoshopResource(PhotoshopResource::ICCProfile, ICCProfileBuilder::build(['dmnd' => ICCProfileBuilder::descTag('SECRET-maker')])));
		self::assertSame([1, null], [$irb->clearPrivateData(PrivacyCategory::CameraModel), $irb->getICCProfile()]);
	}

	public function testTheHeaderOfTheCopyOfTheColorProfileIsClearedWhereTheBlockIsAsked()
	{
		// The block's copy of the color profile, and the copy inside a block held by the
		// block's copy of the Exif block: each is reported, kept by a scrub, and cleared
		// by category where the block is asked to, which it hands to what it holds.
		$profile = ICCProfile::parse(ICCProfileBuilder::sRgb());
		$profile->setManufacturer('SECm');
		$profile->setCreator('SECc');
		$inner = new PhotoshopIRB();
		$inner->setResource(new PhotoshopResource(PhotoshopResource::ICCProfile, $profile->toBinary()));
		$exif = new EXIF();
		$exif->setIRB($inner);
		$irb = new PhotoshopIRB();
		$irb->setResource(new PhotoshopResource(PhotoshopResource::ICCProfile, $profile->toBinary()));
		$irb->setEXIF($exif);
		$bytes = $irb->toBinary();
		$fields = ['DateTime' => '2026-01-01 00:00:00', 'Manufacturer' => 'SECm', 'Creator' => 'SECc'];

		$irb = PhotoshopIRB::parse($bytes);
		self::assertSame([
			'copy of ICC profile' => $fields,
			'copy of Exif: field holding a Photoshop resource block: copy of ICC profile' => $fields,
		], $irb->getProfileHeaderFields());
		self::assertSame(['copy of ICC profile' => ['Creator' => 'SECc']], array_slice($irb->getProfileHeaderFields(PrivacyCategory::Software), 0, 1));
		self::assertSame([false, 0, $bytes], [$irb->getClearProfileHeader(), $irb->clearPrivateData(PrivacyCategory::Timestamp | PrivacyCategory::CameraModel | PrivacyCategory::Software), $irb->toBinary()]);

		$irb->setClearProfileHeader(true);
		self::assertSame([4, 2], [$irb->clearPrivateData(PrivacyCategory::CameraModel | PrivacyCategory::Software), $irb->clearPrivateData(PrivacyCategory::Timestamp)]);
		self::assertSame([[], true, true], [$irb->getProfileHeaderFields(), $irb->getEXIF()->getClearProfileHeader(), $irb->getEXIF()->getIRB()->getClearProfileHeader()]);
		$again = PhotoshopIRB::parse($irb->toBinary());
		$again->setClearProfileHeader(true);
		self::assertSame([0, []], [$again->clearPrivateData(), $again->getProfileHeaderFields()]);
		// No profile, and bytes that are no profile, say nothing.
		$broken = new PhotoshopIRB();
		$none = $broken->getProfileHeaderFields();
		$broken->setResource(new PhotoshopResource(PhotoshopResource::ICCProfile, 'not a profile'));
		self::assertSame([[], []], [$none, $broken->getProfileHeaderFields()]);
	}

	public function testTheCopyOfTheColorProfileIsHeldToWhatAProfileIs()
	{
		// The file's own profile is held to what a profile is: a tag of no registered
		// purpose and bytes no tag holds are reported and removed.  The block's copy was
		// not, and kept both through a scrub of everything.
		$profile = ICCProfile::parse(ICCProfileBuilder::sRgb());
		$profile->setTag('zzzz', 'data' . "\0\0\0\0" . 'SECRET-private');
		$irb = new PhotoshopIRB();
		$irb->setResource(new PhotoshopResource(PhotoshopResource::ICCProfile, $profile->toBinary()));
		$irb = PhotoshopIRB::parse($irb->toBinary());
		$name = 'copy of ICC profile: ICC profile data of unknown purpose';
		self::assertSame([$name => '1 tag of no registered purpose or form (zzzz) and 0 bytes no tag holds, 22 bytes in all'], $irb->getUnreadData());
		self::assertSame([[], 0], [$irb->getUnreadData(PrivacyCategory::UnreadCarrier), $irb->clearPrivateData(PrivacyCategory::Location | PrivacyCategory::UnreadCarrier)]);
		self::assertSame(1, $irb->clearPrivateData(PrivacyCategory::UnknownBlock));
		$kept = ICCProfile::parse((string) PhotoshopIRB::parse($irb->toBinary())->getICCProfile());
		self::assertSame([ICCProfile::parse(ICCProfileBuilder::sRgb())->getTagSignatures(), false, []], [$kept->getTagSignatures(), str_contains($irb->toBinary(), 'SECRET'), $irb->getUnreadData()]);
		self::assertSame(0, $irb->clearPrivateData());

		// Bytes no tag holds go the same way; a profile left with no tag describes no
		// color, and goes; and one of a length its header does not state is reported whole.
		$loose = ICCProfileBuilder::build(['zzzz' => 'data' . "\0\0\0\0" . 'SECRET-private']);
		$loose = substr_replace($loose, pack('N', strlen($loose) + 8), 0, 4) . 'SECRET-x';
		$irb->setResource(new PhotoshopResource(PhotoshopResource::ICCProfile, $loose));
		self::assertSame('1 tag of no registered purpose or form (zzzz) and 10 bytes no tag holds, 32 bytes in all', $irb->getUnreadData()[$name]);
		self::assertSame([1, null], [$irb->clearPrivateData(PrivacyCategory::UnknownBlock), $irb->getICCProfile()]);
		$irb->setResource(new PhotoshopResource(PhotoshopResource::ICCProfile, $profile->toBinary() . 'SECRET-tail'));
		self::assertSame(['resources holding more than they are defined to'], array_keys($irb->getUnreadData()));
	}

	public function testBytesNoResourceOwnsAreWrittenBackUntilAScrubDropsThem()
	{
		// The reader finds each resource by its signature and steps over what lies
		// between.  Those bytes were written back by a file that was only read, the block
		// being kept as read, and no scrub could see them.
		$resource = static fn (int $id, string $data): string => '8BIM' . pack('n', $id) . "\0\0" . pack('N', strlen($data)) . $data . (strlen($data) & 1 ? "\0" : '');
		$angle = $resource(PhotoshopResource::GlobalAngle, pack('N', 30));
		$flag = $resource(PhotoshopResource::CopyrightFlag, "\1");   // an odd length, and its pad byte
		$url = $resource(PhotoshopResource::Url, 'https://example.org/');
		$block = 'BEFORE' . $angle . "\0\0" . $flag . 'BETWEEN' . $url . 'AFTER' . $resource(PhotoshopResource::GlobalAltitude, pack('N', 30)) . "\0\0\0";

		$irb = PhotoshopIRB::parse($block);
		self::assertCount(4, $irb);
		self::assertSame(18, $irb->getLooseLength());
		// Written with them where they lay; zeros between resources are padding and are
		// not carried.
		$written = 'BEFORE' . $angle . $flag . 'BETWEEN' . $url . 'AFTER' . $resource(PhotoshopResource::GlobalAltitude, pack('N', 30));
		self::assertSame($written, $irb->toBinary());
		self::assertSame($written, PhotoshopIRB::parse($written)->toBinary(), 'the same block read again');
		self::assertSame(['bytes no resource owns' => '18 bytes: before the first resource, between two, or after the last'], $irb->getUnreadData());
		self::assertSame([], $irb->getUnreadData(PrivacyCategory::Location));

		// A scrub of one category leaves them, and they stay where they lay whatever
		// becomes of the resources beside them.
		self::assertSame(0, $irb->clearPrivateData(PrivacyCategory::Location));
		self::assertSame($written, $irb->toBinary());
		$irb->setResource(new PhotoshopResource(PhotoshopResource::CopyrightFlag, "\0"));
		$irb->setResource(new PhotoshopResource(PhotoshopResource::GlobalAngle, pack('N', 45)));
		self::assertSame(18, $irb->getLooseLength());
		self::assertStringContainsString("\0\0\0\1\0\0BETWEEN8BIM", $irb->toBinary());
		self::assertTrue($irb->removeResource(PhotoshopResource::Url));
		self::assertStringContainsString("\0\0\0\1\0\0BETWEENAFTER8BIM", $irb->toBinary());
		self::assertTrue($irb->removeResource(PhotoshopResource::GlobalAngle));
		self::assertTrue($irb->removeResource(PhotoshopResource::CopyrightFlag));
		self::assertStringStartsWith('BEFOREBETWEENAFTER8BIM', $irb->toBinary());
		self::assertFalse($irb->removeResource(PhotoshopResource::CopyrightFlag));
		self::assertSame(18, $irb->getLooseLength());

		// Asked for what it does not know, a scrub drops them: once, and for good.
		self::assertSame(1, $irb->clearPrivateData(PrivacyCategory::UnknownBlock));
		self::assertSame(0, $irb->getLooseLength());
		self::assertSame($resource(PhotoshopResource::GlobalAltitude, pack('N', 30)), $irb->toBinary());
		self::assertSame([], $irb->getUnreadData());
		self::assertSame(0, $irb->clearPrivateData());

		// A pad byte is the one byte after an odd length; what follows it, and the start of
		// a resource the block ends inside, are nobody's.
		$irb = PhotoshopIRB::parse($flag . "\0X" . $angle . 'cut8BIM' . "\4");
		self::assertSame(10, $irb->getLooseLength());
		self::assertSame($flag . "\0X" . $angle . 'cut8BIM' . "\4", $irb->toBinary());
		// What stands where the pad byte should be is not one.
		$unpadded = PhotoshopIRB::parse(substr($flag, 0, -1) . 'X' . $angle);
		self::assertSame(1, $unpadded->getLooseLength());
		self::assertSame($flag . 'X' . $angle, $unpadded->toBinary());
		self::assertSame(2, PhotoshopIRB::parse(substr($flag, 0, -1) . $angle)->count(), 'a block with no pad byte');
		self::assertSame(0, PhotoshopIRB::parse(substr($flag, 0, -1) . $angle)->getLooseLength());

		// In a JPEG the block is the file's until something is removed from it.
		$jpeg = "\xFF\xD8" . "\xFF\xED" . pack('n', 2 + 14 + strlen($block)) . "Photoshop 3.0\0" . $block . "\xFF\xD9";
		$file = Belisoful\Image\JPEGImage::fromString($jpeg);
		self::assertSame($jpeg, $file->toBinary());
		self::assertSame(['PhotoshopIRB bytes no resource owns'], array_keys($file->getUnreadData()));
		self::assertSame(0, $file->clearPrivateData(PrivacyCategory::Location));
		self::assertSame($jpeg, $file->toBinary());
		self::assertGreaterThan(0, $file->clearPrivateData());
		foreach (['BEFORE', 'BETWEEN', 'AFTER'] as $bytes) {
			self::assertStringNotContainsString($bytes, $file->toBinary());
		}
		self::assertSame([], $file->getUnreadData());
	}

	public function testACopyOfABlockKeepsTheBytesBetweenItsOwnResources()
	{
		// What lies after a resource is known by the resource, and a copy holds others.
		$resource = static fn (int $id, string $data): string => '8BIM' . pack('n', $id) . "\0\0" . pack('N', strlen($data)) . $data;
		$block = 'BEFORE' . $resource(PhotoshopResource::GlobalAngle, pack('N', 30)) . 'BETWEEN' . $resource(PhotoshopResource::Url, 'https://example.org/') . $resource(PhotoshopResource::GlobalAltitude, pack('N', 30));
		$irb = PhotoshopIRB::parse($block);
		$copy = clone $irb;
		self::assertSame([$block, 13], [$copy->toBinary(), $copy->getLooseLength()]);
		$copy->clearPrivateData();
		self::assertSame([0, false], [$copy->getLooseLength(), $copy->getResource(PhotoshopResource::Url) !== null]);
		self::assertSame([$block, 13], [$irb->toBinary(), $irb->getLooseLength()]);
		$irb->getResource(PhotoshopResource::GlobalAngle)->setData(pack('N', 45));
		self::assertSame(pack('N', 30), $copy->getResource(PhotoshopResource::GlobalAngle)->getData());
		self::assertSame('', (clone new PhotoshopIRB())->toBinary());
	}

	public function testTheBytesBetweenRemovedResourcesAreGatheredOnce()
	{
		// Added to the bytes of the resource before them one removal at a time, they were
		// copied for every removal: 12,000 resources with 700 bytes after each took four
		// seconds to scrub.  The bytes of every resource removed are added once to each
		// that takes any.
		$resource = static fn (int $id, string $data): string => '8BIM' . pack('n', $id) . "\0\0" . pack('N', strlen($data)) . $data . (strlen($data) & 1 ? "\0" : '');
		$count = 6000;
		$irb = TGapCountingIRB::parse('lead' . str_repeat($resource(0x2000, '') . str_repeat('g', 700), $count) . $resource(PhotoshopResource::GlobalAngle, pack('N', 30)));
		$irb->removeResource(0x2000);
		self::assertSame([1, 4 + 700 * $count, 1], [$irb->gapWrites, $irb->getLooseLength(), count($irb)]);
		$irb->clearPrivateData(PrivacyCategory::UnknownBlock);
		self::assertSame([0, [PhotoshopResource::GlobalAngle]], [$irb->getLooseLength(), array_map(static fn (PhotoshopResource $kept): int => $kept->getId(), iterator_to_array($irb))]);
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

	public function testAResourceIdPastSixteenBitsIsRefused()
	{
		// A block states an id in two bytes: one past them was cut to its last two and
		// written as another resource, 0x10404 as the IPTC record set.
		foreach ([0x10404, -1] as $id) {
			try {
				new PhotoshopResource($id, 'x');
				self::fail("$id is refused");
			} catch (\InvalidArgumentException $refused) {
				self::assertStringContainsString('from 0 to 65535', $refused->getMessage());
			}
		}
		self::assertSame([0, PhotoshopIRB::MaxResourceId], [(new PhotoshopResource(0))->getId(), (new PhotoshopResource(0xFFFF))->getId()]);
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

	public const KeptFields = parent::KeptFields;

	public static function known(int $id): bool
	{
		return static::isKnownResource($id);
	}

	public function with(int $id, string $data): static
	{
		$this->setResource(new PhotoshopResource($id, $data));
		return $this;
	}
}

/** A resource block that counts how often the bytes no resource owns are added to. */
class TGapCountingIRB extends PhotoshopIRB
{
	public int $gapWrites = 0;

	protected function appendGaps(?PhotoshopResource $resource, array $gaps): void
	{
		$this->gapWrites++;
		parent::appendGaps($resource, $gaps);
	}
}

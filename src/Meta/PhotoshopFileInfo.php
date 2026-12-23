<?php

/**
 * PhotoshopFileInfo class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/php-image
 * @license https://github.com/belisoful/php-image/blob/master/LICENSE
 */

namespace Belisoful\Image\Meta;

use Belisoful\Image\JPEGImage;
use Belisoful\Image\PhotoshopIRB;
use Belisoful\Image\PhotoshopResource;
use Belisoful\Image\Util\MultibyteString;

/**
 * PhotoshopFileInfo class.
 *
 * The Photoshop "File Info" view: the twenty-two document-description fields that
 * Photoshop keeps synchronized across three stores — the XMP packet, the IPTC record
 * set inside the Photoshop IRB, and a handful of EXIF tags.  {@see fromJpeg()} gathers
 * a merged view (XMP first, then IPTC, then EXIF), and {@see applyTo()} writes every
 * field back to all three stores with the standard mapping — `title` to IPTC 2:05 and
 * `dc:title`, `author` to 2:80, `dc:creator`, and EXIF 315 Artist, `caption` to 2:120,
 * `dc:description`, and EXIF 270, the copyright status to the IRB copyright flag and
 * `xmpRights:Marked`, and so on — creating whichever stores are absent and truncating
 * to the IPTC dataset length limits.
 *
 * Fields are read and written by array access with the {@see Fields} names:
 *
 * ```php
 * $info = PhotoshopFileInfo::fromJpeg($jpeg);
 * $info['title'] = 'Sunset over Bergen';
 * $info['keywords'] = ['sunset', 'norway'];
 * $info['copyrightstatus'] = PhotoshopFileInfo::Copyrighted;
 * $info->applyTo($jpeg);                       // EXIF + XMP + IRB/IPTC all updated
 * $jpeg->save('out.jpg');
 * ```
 *
 * `keywords` and `supplementalcategories` are string lists; `urgency` is '' or 1-8;
 * `date` is `YYYY-MM-DD` -- a date read with a time is the date it names, and one read
 * with less than a day is as it was read, and either is written back as it was read for
 * as long as the field is not changed; `copyrightstatus` is one of {@see CopyrightUnknown},
 * {@see Copyrighted}, or {@see PublicDomain}; every other field is a string.  Text is
 * UTF-8 holding only what XML can: a caller's text that is not is refused when it is
 * set, and the text of a file is made so as it is gathered -- an EXIF or Photoshop
 * field, which names no character set, read as IPTC reads text that declares none, and
 * a control character XML has no way to write dropped -- so that what was read can
 * always be applied back.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class PhotoshopFileInfo implements \ArrayAccess
{
	/**
	 * @var class-string<EXIF> The class created for EXIF metadata.
	 *   A subclass names its own here to have that created instead.
	 */
	public const ExifClass = EXIF::class;

	/**
	 * @var class-string<IPTC> The class created for IPTC record sets.
	 *   A subclass names its own here to have that created instead.
	 */
	public const IptcClass = IPTC::class;

	/**
	 * @var class-string<PhotoshopIRB> The class created for Photoshop resource blocks.
	 *   A subclass names its own here to have that created instead.
	 */
	public const IrbClass = PhotoshopIRB::class;

	/**
	 * @var class-string<PhotoshopResource> The class created for Photoshop resources.
	 *   A subclass names its own here to have that created instead.
	 */
	public const ResourceClass = PhotoshopResource::class;

	/**
	 * @var class-string<XMP> The class created for XMP packets.
	 *   A subclass names its own here to have that created instead.
	 */
	public const XmpClass = XMP::class;

	/** The unknown copyright status. */
	public const CopyrightUnknown = 'Unknown';

	/** The copyrighted-work status. */
	public const Copyrighted = 'Copyrighted Work';

	/** The public-domain status. */
	public const PublicDomain = 'Public Domain';

	/** @var string[] The field names. */
	public const Fields = [
		'title', 'author', 'authorsposition', 'caption', 'captionwriter', 'jobname',
		'copyrightstatus', 'copyrightnotice', 'ownerurl', 'keywords', 'category',
		'supplementalcategories', 'date', 'city', 'state', 'country', 'credit',
		'source', 'headline', 'instructions', 'transmissionreference', 'urgency',
	];

	/** @var array<string, array{0: string, 1: int}> The field => [IPTC tag, length limit] map. */
	protected const IptcMap = [
		'title' => [IPTCTags::ObjectName, 64],
		'author' => [IPTCTags::ByLine, 32],
		'authorsposition' => [IPTCTags::ByLineTitle, 32],
		'caption' => [IPTCTags::CaptionAbstract, 2000],
		'captionwriter' => [IPTCTags::WriterEditor, 32],
		'copyrightnotice' => [IPTCTags::CopyrightNotice, 128],
		'keywords' => [IPTCTags::Keywords, 64],
		'category' => [IPTCTags::Category, 3],
		'supplementalcategories' => [IPTCTags::SupplementalCategories, 32],
		'city' => [IPTCTags::City, 32],
		'state' => [IPTCTags::ProvinceState, 32],
		'country' => [IPTCTags::CountryPrimaryLocationName, 64],
		'credit' => [IPTCTags::Credit, 32],
		'source' => [IPTCTags::Source, 32],
		'headline' => [IPTCTags::Headline, 256],
		'instructions' => [IPTCTags::SpecialInstructions, 256],
		'transmissionreference' => [IPTCTags::OriginalTransmissionReference, 32],
	];

	/** @var array<string, string> The field => photoshop-schema XMP property map. */
	protected const PhotoshopXmpMap = [
		'authorsposition' => 'AuthorsPosition',
		'captionwriter' => 'CaptionWriter',
		'category' => 'Category',
		'city' => 'City',
		'state' => 'State',
		'country' => 'Country',
		'credit' => 'Credit',
		'source' => 'Source',
		'headline' => 'Headline',
		'instructions' => 'Instructions',
		'transmissionreference' => 'TransmissionReference',
	];

	/** @var array<string, mixed> The field values. */
	private array $_fields = [];

	/**
	 * @var ?array{0: string, 1: string} The date as the field read it from the XMP
	 *   packet, and as the packet held it: written back as the packet held it, with its
	 *   time, for as long as the field is the same.
	 */
	private ?array $_readDate = null;

	/**
	 * @var ?array{0: string, 1: mixed} The job name as the field read it from the XMP
	 *   packet, and the job reference the packet held: left as it was, with the jobs and
	 *   their ids it lists, for as long as the field is the same.
	 */
	private ?array $_readJob = null;

	/**
	 * Constructs an empty File Info view.
	 */
	final public function __construct()
	{
	}

	/**
	 * Gathers the merged File Info of a JPEG: XMP first, then IPTC, then EXIF.
	 * @param JPEGImage $jpeg The image.
	 * @return static The merged view.
	 */
	public static function fromJpeg(JPEGImage $jpeg): static
	{
		$info = new static();
		$xmp = $jpeg->getXMP();
		if ($xmp !== null) {
			$info->mergeString('title', $xmp->getTitle());
			$info->mergeString('caption', $xmp->getDescription());
			$info->mergeString('copyrightnotice', $xmp->getRights());
			$info->mergeList('author', $xmp->getCreators());
			$info->mergeList('keywords', $xmp->getKeywords());
			foreach (self::PhotoshopXmpMap as $field => $property) {
				$value = $xmp->getProperty(XMP::NS_PHOTOSHOP, $property);
				$info->mergeString($field, is_array($value) ? ($value[0] ?? null) : $value);
			}
			$supplemental = $xmp->getProperty(XMP::NS_PHOTOSHOP, 'SupplementalCategories');
			$info->mergeList('supplementalcategories', is_array($supplemental) ? $supplemental : []);
			$date = self::primaryString($xmp->getProperty(XMP::NS_PHOTOSHOP, 'DateCreated'));
			$info->mergeString('date', $date !== null && preg_match('/^\d{4}-\d{2}-\d{2}(?=T)/', $date, $day) === 1 ? $day[0] : $date);
			if (($info->_fields['date'] ?? '') !== '') {
				$info->_readDate = [$info->_fields['date'], (string) $date];
			}
			$info->mergeString('urgency', self::primaryString($xmp->getProperty(XMP::NS_PHOTOSHOP, 'Urgency')));
			$marked = self::primaryString($xmp->getProperty(XMP::NS_RIGHTS, 'Marked'));
			if ($marked !== null) {
				$info['copyrightstatus'] = strcasecmp($marked, 'True') === 0 ? self::Copyrighted : self::PublicDomain;
			}
			$info->mergeString('ownerurl', self::primaryString($xmp->getProperty(XMP::NS_RIGHTS, 'WebStatement')));
			// A Bag of jobs, as the schema has it, or the one structure this class once wrote.
			$job = $xmp->getProperty(XMP::NS_BJ, 'JobRef');
			$first = is_array($job) && array_is_list($job) ? ($job[0] ?? null) : $job;
			$info->mergeString('jobname', self::primaryString(is_array($first) ? ($first['name'] ?? $first['stJob:name'] ?? null) : $first));
			if (($info->_fields['jobname'] ?? '') !== '') {
				$info->_readJob = [$info->_fields['jobname'], $job];
			}
		}
		$iptc = $jpeg->getIPTC();
		if ($iptc !== null) {
			foreach (self::IptcMap as $field => [$tag]) {
				$info->mergeString($field, $iptc[$tag]);
			}
			$date = $iptc[IPTCTags::DateCreated];
			if (is_string($date) && preg_match('/^(\d{4})(\d{2})(\d{2})$/', $date, $m)) {
				$info->mergeString('date', "$m[1]-$m[2]-$m[3]");
			}
			$urgency = $iptc[IPTCTags::Urgency];
			if ($urgency !== null && (int) $urgency >= 1 && (int) $urgency <= 8) {
				$info->mergeString('urgency', (string) (int) $urgency);
			}
		}
		$irb = $jpeg->getPhotoshopIRB();
		if ($irb !== null) {
			$flag = $irb->getResource(PhotoshopResource::CopyrightFlag)?->decodeBoolean();
			if ($flag !== null && ($info['copyrightstatus'] ?? '') === '') {
				$info['copyrightstatus'] = $flag ? self::Copyrighted : self::CopyrightUnknown;
			}
			$info->mergeString('ownerurl', $irb->getResource(PhotoshopResource::Url)?->decodeText());
		}
		$exif = $jpeg->getEXIF();
		if ($exif !== null) {
			$info->mergeString('author', $exif->getValueByName('Artist'));
			$info->mergeString('caption', $exif->getValueByName('ImageDescription'));
			$info->mergeString('copyrightnotice', $exif->getValueByName('Copyright'));
		}
		return $info;
	}

	/**
	 * Returns a value's primary string form.
	 * @param mixed $value A property value.
	 * @return ?string The string, or null.
	 */
	protected static function primaryString(mixed $value): ?string
	{
		if (is_array($value)) {
			$value = array_is_list($value) ? ($value[0] ?? null) : null;
		}
		return is_scalar($value) ? (string) $value : null;   // a structure where text belongs is none
	}

	/**
	 * Keeps the first non-empty string seen for a field.
	 * @param string $field The field name.
	 * @param mixed $value The candidate value.
	 */
	protected function mergeString(string $field, mixed $value): void
	{
		if ($value === null || $value === '' || $value === []) {
			return;
		}
		if (is_array($value)) {
			$this->mergeList($field, $value);
			return;
		}
		if (($this->_fields[$field] ?? '') === '') {
			$this->_fields[$field] = trim(static::readText((string) $value));
		}
	}

	/**
	 * Reads text a file holds as the text a field holds: as UTF-8, bytes that are not
	 * being read as IPTC reads text that declares no character set, and without the
	 * characters XML has no way to write.  Gathered as they were, a by-line in Latin-1
	 * or a caption with a control character in it made the File Info read from a file
	 * one that could not be applied back to it.
	 * @param string $value The text as the file holds it.
	 * @return string The text.
	 */
	protected static function readText(string $value): string
	{
		$text = static::IptcClass::decodeUndeclared($value);
		return (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]+/u', '', $text);
	}

	/**
	 * De-duplicating merge of list values: list fields append unseen items, scalar
	 * fields join the items and keep the first non-empty value.
	 * @param string $field The field name.
	 * @param array $values The candidate values.
	 */
	protected function mergeList(string $field, array $values): void
	{
		$values = array_map(fn ($v) => trim(static::readText((string) $v)), array_filter($values, 'is_scalar'));
		$values = array_values(array_filter($values, fn ($v) => $v !== ''));
		if ($values === []) {
			return;
		}
		if ($field === 'keywords' || $field === 'supplementalcategories') {
			$this->_fields[$field] = self::firstOfEach([...array_values((array) ($this->_fields[$field] ?? [])), ...$values]);
			return;
		}
		$this->mergeString($field, implode(', ', $values));
	}

	/**
	 * Answers the first of each text in a list, in the order of the list.  Found by
	 * sorting and not by searching the list for each, which costs the square of its
	 * length, nor by a table keyed by the text, which costs that for texts a file
	 * chooses to hash alike.
	 * @param array<int, mixed> $values The texts, and any number a caller set.
	 * @return array<int, mixed> The first of each.
	 */
	protected static function firstOfEach(array $values): array
	{
		$order = array_keys($values);
		usort($order, static fn (int $a, int $b): int => strcmp((string) $values[$a], (string) $values[$b]) ?: $a <=> $b);
		$first = [];
		$last = null;
		foreach ($order as $index) {
			if ($last === null || $values[$index] !== $last) {
				$first[] = $index;
				$last = $values[$index];
			}
		}
		sort($first);
		return array_map(static fn (int $index): mixed => $values[$index], $first);
	}

	/**
	 * Writes every field to the JPEG's EXIF, XMP, and IRB/IPTC stores, creating the
	 * stores that are absent and truncating to the IPTC limits, between whole characters.
	 * @param JPEGImage $jpeg The image to update.
	 * A date or a job name that is as it was read leaves the XMP property it was read
	 * from as it was: the date with its time, the job reference with the jobs it lists.
	 * @throws \InvalidArgumentException When the date is not `YYYY-MM-DD` and not as it
	 *   was read; nothing is changed then.
	 */
	public function applyTo(JPEGImage $jpeg): void
	{
		$date = (string) ($this->_fields['date'] ?? '');
		$dateAsRead = $this->_readDate !== null && $date === $this->_readDate[0];
		$fullDate = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) === 1;
		if ($date !== '' && !$fullDate && !$dateAsRead) {
			throw new \InvalidArgumentException(sprintf('File Info date \'%s\' must be YYYY-MM-DD.', $date));
		}
		$exif = $jpeg->getEXIF() ?? new (static::ExifClass)();
		$xmp = $jpeg->getXMP() ?? static::XmpClass::blank();
		$iptc = $jpeg->getIPTC() ?? new (static::IptcClass)();
		$irb = $jpeg->getPhotoshopIRB() ?? new (static::IrbClass)();

		// IPTC datasets (in the IRB) with their length limits.
		foreach (self::IptcMap as $field => [$tag, $limit]) {
			$value = $this->_fields[$field] ?? '';
			if ($value === '' || $value === []) {
				unset($iptc[$tag]);
			} elseif (is_array($value) && (IPTC::TAG_MAP[$tag][IPTC::PROPERTY_KEY] & IPTC::PROP_REPEATABLE)) {
				$iptc[$tag] = array_map(fn ($v) => MultibyteString::cut((string) $v, 0, $limit), $value);
			} elseif (is_array($value)) {
				$iptc[$tag] = MultibyteString::cut((string) $value[0], 0, $limit);   // a dataset of one value holds the first
			} else {
				$iptc[$tag] = MultibyteString::cut((string) $value, 0, $limit);
			}
		}
		if ($date === '') {
			unset($iptc[IPTCTags::DateCreated]);
		} elseif ($fullDate) {
			$iptc[IPTCTags::DateCreated] = str_replace('-', '', $date);
		}
		$urgency = (string) ($this->_fields['urgency'] ?? '');
		if ($urgency !== '' && (int) $urgency >= 1 && (int) $urgency <= 8) {
			$iptc[IPTCTags::Urgency] = (int) $urgency;
		} else {
			unset($iptc[IPTCTags::Urgency]);
		}

		// XMP properties.
		$xmp->setTitle($this->stringOrNull('title'));
		$xmp->setDescription($this->stringOrNull('caption'));
		$xmp->setRights($this->stringOrNull('copyrightnotice'));
		$author = $this->stringOrNull('author');
		$xmp->setCreators($author === null ? [] : [$author]);
		$xmp->setKeywords((array) ($this->_fields['keywords'] ?? []));
		foreach (self::PhotoshopXmpMap as $field => $property) {
			$xmp->setProperty(XMP::NS_PHOTOSHOP, $property, $this->stringOrNull($field));
		}
		$supplemental = (array) ($this->_fields['supplementalcategories'] ?? []);
		$xmp->setProperty(XMP::NS_PHOTOSHOP, 'SupplementalCategories', $supplemental === [] ? null : $supplemental);
		if (!$dateAsRead) {
			$xmp->setProperty(XMP::NS_PHOTOSHOP, 'DateCreated', $this->stringOrNull('date'));
		}
		$xmp->setProperty(XMP::NS_PHOTOSHOP, 'Urgency', $urgency !== '' && (int) $urgency >= 1 && (int) $urgency <= 8 ? $urgency : null);
		$status = (string) ($this->_fields['copyrightstatus'] ?? '');
		$xmp->setProperty(XMP::NS_RIGHTS, 'Marked', match ($status) {
			self::Copyrighted => 'True',
			self::PublicDomain => 'False',
			default => null,
		});
		$xmp->setProperty(XMP::NS_RIGHTS, 'WebStatement', $this->stringOrNull('ownerurl'));
		$job = $this->stringOrNull('jobname');
		if ($this->_readJob === null || $job !== $this->_readJob[0]) {
			$xmp->setProperty(XMP::NS_BJ, 'JobRef', $job === null ? null : ['name' => $job]);
		}

		// EXIF tags.
		$exif->setValueByName('Artist', $author);
		$exif->setValueByName('ImageDescription', $this->stringOrNull('caption'));
		$exif->setValueByName('Copyright', $this->stringOrNull('copyrightnotice'));

		// IRB resources.
		if ($status === self::Copyrighted || $status === self::PublicDomain) {
			$irb->setResource(new (static::ResourceClass)(PhotoshopResource::CopyrightFlag, $status === self::Copyrighted ? "\x01" : "\x00"));
		} else {
			$irb->removeResource(PhotoshopResource::CopyrightFlag);
		}
		$url = $this->stringOrNull('ownerurl');
		if ($url === null) {
			$irb->removeResource(PhotoshopResource::Url);
		} else {
			$irb->setResource(new (static::ResourceClass)(PhotoshopResource::Url, $url));
		}
		$iptc[IPTCTags::ApplicationRecordVersion] ??= 4;

		$jpeg->setEXIF($exif);
		$jpeg->setXMP($xmp);
		$jpeg->setIPTC($iptc);
		$jpeg->setPhotoshopIRB($irb);
	}

	/**
	 * Returns a field as a non-empty string or null.
	 * @param string $field The field name.
	 * @return ?string The value, or null when empty.
	 */
	protected function stringOrNull(string $field): ?string
	{
		$value = $this->_fields[$field] ?? '';
		if (is_array($value)) {
			$value = implode(', ', $value);
		}
		return $value === '' ? null : (string) $value;
	}

	/**
	 * Returns every populated field.
	 * @return array<string, mixed> The field values.
	 */
	public function getFields(): array
	{
		return $this->_fields;
	}

	/**
	 * Validates a field name.
	 * @param mixed $offset The candidate name.
	 * @throws \InvalidArgumentException When the name is not a File Info field.
	 * @return string The field name.
	 */
	protected function fieldName(mixed $offset): string
	{
		$field = strtolower((string) $offset);
		if (!in_array($field, self::Fields, true)) {
			throw new \InvalidArgumentException(sprintf('\'%s\' is not a File Info field.', (string) $offset));
		}
		return $field;
	}

	/**
	 * Indicates whether a field is populated.
	 * @param mixed $offset The field name.
	 * @return bool Whether the field has a value.
	 */
	public function offsetExists(mixed $offset): bool
	{
		return ($this->_fields[$this->fieldName($offset)] ?? '') !== '';
	}

	/**
	 * Returns a field value.
	 * @param mixed $offset The field name.
	 * @return mixed The value, or null when unset.
	 */
	public function offsetGet(mixed $offset): mixed
	{
		return $this->_fields[$this->fieldName($offset)] ?? null;
	}

	/**
	 * Sets a field value.
	 * @param mixed $offset The field name.
	 * @param mixed $value The value (a string, or a string list for the list fields).
	 * @throws \InvalidArgumentException When the name is not a field, the value is
	 *   neither text, a number nor a list of those, or the text is not UTF-8 or holds a
	 *   character XML has no way to write: refused here, it is not refused by the XMP
	 *   packet once {@see applyTo()} has begun, and a list in a list or an object was an
	 *   error of PHP's own there.
	 */
	public function offsetSet(mixed $offset, mixed $value): void
	{
		$field = $this->fieldName($offset);
		foreach (is_array($value) ? $value : [$value] as $text) {
			if ($text !== null && !is_scalar($text) || ($text === null && is_array($value))) {
				throw new \InvalidArgumentException(sprintf('File Info \'%s\' is text, a number or a list of those, and %s was given.', $field, get_debug_type($text)));
			}
			if (is_string($text) && preg_match(XMP::TextPattern, $text) !== 1) {
				throw new \InvalidArgumentException(sprintf('File Info \'%s\' must be valid UTF-8 and hold only characters XML allows.', $field));
			}
		}
		$this->_fields[$field] = is_array($value) ? array_values($value) : $value;
	}

	/**
	 * Clears a field.
	 * @param mixed $offset The field name.
	 */
	public function offsetUnset(mixed $offset): void
	{
		unset($this->_fields[$this->fieldName($offset)]);
	}
}

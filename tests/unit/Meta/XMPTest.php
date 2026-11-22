<?php

use Belisoful\Image\Meta\XMP;
use Belisoful\Image\JPEGImage;

class XMPTest extends PHPUnit\Framework\TestCase
{
	private const SAMPLE = <<<XML
		<x:xmpmeta xmlns:x="adobe:ns:meta/">
		 <rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">
		  <rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/">
		   <dc:title><rdf:Alt><rdf:li xml:lang="x-default">Sunset</rdf:li></rdf:Alt></dc:title>
		   <dc:creator><rdf:Seq><rdf:li>A. Photographer</rdf:li><rdf:li>B. Editor</rdf:li></rdf:Seq></dc:creator>
		   <dc:subject><rdf:Bag><rdf:li>sky</rdf:li><rdf:li>sea</rdf:li></rdf:Bag></dc:subject>
		  </rdf:Description>
		  <rdf:Description rdf:about="" xmlns:photoshop="http://ns.adobe.com/photoshop/1.0/" photoshop:City="Oslo">
		   <photoshop:Headline>Evening light</photoshop:Headline>
		  </rdf:Description>
		 </rdf:RDF>
		</x:xmpmeta>
		XML;

	public function testParseAndRead()
	{
		$xmp = XMP::parse(self::SAMPLE);
		self::assertNotFalse($xmp);
		self::assertSame('Sunset', $xmp->getTitle());
		self::assertSame(['A. Photographer', 'B. Editor'], $xmp->getCreators());
		self::assertSame(['sky', 'sea'], $xmp->getKeywords());
		self::assertSame('Oslo', $xmp->getProperty(XMP::NS_PHOTOSHOP, 'City'));       // attribute form
		self::assertSame('Evening light', $xmp->getProperty(XMP::NS_PHOTOSHOP, 'Headline'));
		self::assertNull($xmp->getProperty(XMP::NS_PHOTOSHOP, 'Credit'));
		self::assertTrue($xmp->containsProperty(XMP::NS_DC, 'title'));
		self::assertFalse($xmp->containsProperty(XMP::NS_DC, 'rights'));
		self::assertArrayHasKey('dc', $xmp->getNamespaces());
	}

	public function testParseRejectsBadXml()
	{
		self::assertFalse(XMP::parse('not xml <'));
		self::assertFalse(XMP::parse('<root>no rdf here</root>'));
	}

	public function testWriteAndRoundTrip()
	{
		$xmp = XMP::blank();
		$xmp->setTitle('New Title');
		$xmp->setDescription('A caption');
		$xmp->setCreators(['One', 'Two']);
		$xmp->setKeywords(['a', 'b', 'c']);
		$xmp->setRights('© Somebody');
		$xmp->setProperty(XMP::NS_PHOTOSHOP, 'City', 'Bergen');
		$xmp->setProperty(XMP::NS_XMP, 'CreatorTool', 'prado-image');

		$packet = $xmp->toPacketText();
		self::assertStringContainsString(XMP::XPACKET_ID, $packet);
		self::assertStringContainsString('<?xpacket end="w"?>', $packet);

		$reparsed = XMP::parse($packet);
		self::assertNotFalse($reparsed);
		self::assertSame('New Title', $reparsed->getTitle());
		self::assertSame('A caption', $reparsed->getDescription());
		self::assertSame(['One', 'Two'], $reparsed->getCreators());
		self::assertSame(['a', 'b', 'c'], $reparsed->getKeywords());
		self::assertSame('© Somebody', $reparsed->getRights());
		self::assertSame('Bergen', $reparsed->getProperty(XMP::NS_PHOTOSHOP, 'City'));
		self::assertSame('prado-image', $reparsed->getProperty(XMP::NS_XMP, 'CreatorTool'));
	}

	public function testReplaceAndRemove()
	{
		$xmp = XMP::parse(self::SAMPLE);
		$xmp->setTitle('Replaced');
		self::assertSame('Replaced', $xmp->getTitle());

		$xmp->setProperty(XMP::NS_PHOTOSHOP, 'City', 'Trondheim');   // replaces the attribute form
		self::assertSame('Trondheim', XMP::parse($xmp->toXml())->getProperty(XMP::NS_PHOTOSHOP, 'City'));

		$xmp->setTitle(null);
		self::assertNull($xmp->getTitle());
		$xmp->setKeywords([]);
		self::assertSame([], $xmp->getKeywords());
	}

	public function testStructuredProperty()
	{
		$xmp = XMP::blank();
		$xmp->setProperty(XMP::NS_BJ, 'JobRef', ['name' => 'Job A', 'id' => '42']);
		$value = XMP::parse($xmp->toXml())->getProperty(XMP::NS_BJ, 'JobRef');
		self::assertSame(['name' => 'Job A', 'id' => '42'], $value);
	}

	public function testAltLanguageMarking()
	{
		$xmp = XMP::blank();
		$xmp->setTitle('T');
		self::assertStringContainsString('xml:lang="x-default"', $xmp->toXml());
	}

	public function testJpegXmpObjectBridge()
	{
		$im = imagecreatetruecolor(8, 8);
		ob_start();
		imagejpeg($im);
		imagedestroy($im);
		$jpeg = JPEGImage::fromString(ob_get_clean());

		$xmp = XMP::blank();
		$xmp->setTitle('Bridged');
		$jpeg->setXMP($xmp);

		$reparsed = JPEGImage::fromString($jpeg->toBinary());
		self::assertNotNull($reparsed->getXMP());
		self::assertSame('Bridged', $reparsed->getXMP()->getTitle());
	}
	public function testAnEmptyPacketIsNotAPacket()
	{
		// A carrier can be present and hold nothing: a zero-length WebP `XMP ` chunk, a
		// PNG iTXt with the keyword and no text.  That is no packet, not an error.
		self::assertFalse(XMP::parse(''));
		self::assertFalse(XMP::parse('   '));
	}

	public function testTextAPacketCannotHoldIsRefusedBeforeAnythingIsWritten()
	{
		// Bytes that are not UTF-8 made the whole packet unreadable once it was saved, and
		// a NUL cut the text short; neither said so.
		$xmp = new XMP();
		$xmp->setProperty(XMP::NS_DC, 'source', 'kept');
		$xmp->setProperty(XMP::NS_DC, 'title', 'a title');
		$before = $xmp->toPacketText();
		$refused = [
			'bytes that are not UTF-8' => fn () => $xmp->setProperty(XMP::NS_DC, 'source', "bad \xFF\xFE bytes"),
			'a NUL' => fn () => $xmp->setProperty(XMP::NS_DC, 'source', "nul\0inside"),
			'a control character' => fn () => $xmp->setProperty(XMP::NS_DC, 'source', "bell\x07"),
			'an item of a list' => fn () => $xmp->setProperty(XMP::NS_DC, 'subject', ['fine', "not\xC3"]),
			'an item added to a list' => fn () => $xmp->addArrayItem(XMP::NS_DC, 'subject', "not\xC3"),
			'a field of a structure' => fn () => $xmp->setProperty(XMP::NS_XMP, 'custom', ['field' => "nul\0"]),
			'a language alternative' => fn () => $xmp->setProperty(XMP::NS_DC, 'title', "bad\xFF"),
			'a language alternative set directly' => fn () => $xmp->setLangAlt(XMP::NS_DC, 'title', ['x-default' => "bad\xFF"]),
			'a language that is not text' => fn () => $xmp->setLangAlt(XMP::NS_DC, 'title', ["bad\xFF" => 'fine']),
			'a language alternative given a form' => fn () => $xmp->setProperty(XMP::NS_DC, 'title', ["bad\xFF"], 'Bag'),
			'a property name with a space' => fn () => $xmp->setProperty(XMP::NS_DC, 'two words', 'x'),
			'an empty property name' => fn () => $xmp->setProperty(XMP::NS_DC, '', 'x'),
			'a field name with a space' => fn () => $xmp->setProperty(XMP::NS_XMP, 'custom', ['two words' => 'x']),
			'a field prefix that is no name' => fn () => $xmp->setProperty(XMP::NS_XMP, 'custom', ['1x:field' => 'x']),
			'an empty namespace' => fn () => $xmp->setProperty('', 'name', 'x'),
			'a namespace with a space' => fn () => $xmp->setProperty('not a uri', 'name', 'x'),
			'a language alternative in no namespace' => fn () => $xmp->setLangAlt('', 'title', ['x-default' => 'x']),
			'a prefix that is no name' => fn () => $xmp->registerNamespace('http://example.com/ns/', '1 bad prefix'),
			'a prefix for no namespace' => fn () => $xmp->registerNamespace('', 'ex'),
		];
		foreach ($refused as $what => $write) {
			try {
				$write();
				self::fail("$what was written");
			} catch (\InvalidArgumentException $e) {
				self::assertSame($before, $xmp->toPacketText(), "$what left the packet as it was");
			}
		}

		// Everything a packet can hold still goes in: other scripts, a tab and line ends, numbers and no value.
		$xmp->setProperty(XMP::NS_DC, 'source', "Zoë\t日本語\n𝄞");
		$xmp->setProperty(XMP::NS_XMP, 'Rating', 5);
		$xmp->setProperty(XMP::NS_XMP, 'custom', ['xmp:field' => 'x', 'other' => ['a', 'b']]);
		$xmp->setProperty(XMP::NS_DC, 'source', null);
		$xmp->registerNamespace('http://example.com/ns/', 'ex');
		$xmp->setProperty('http://example.com/ns/', 'name', 'value');
		$round = XMP::parse($xmp->toPacketText());
		self::assertNotFalse($round);
		self::assertSame('value', $round->getProperty('http://example.com/ns/', 'name'));
	}
}

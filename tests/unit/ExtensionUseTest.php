<?php

/**
 * The library requires PHP and nothing else: every extension it can use is a suggestion,
 * and the code that calls into one stands behind a check that the extension is there.
 * A call into an extension from anywhere else works on every machine that runs these
 * tests -- the tools they need bring the extension, or a stand-in for it -- and is an
 * `Error` on an installation without it, which is how `ctype_lower()` once shipped.  So
 * the source is read, and each function and class it names is held to the file that is
 * allowed to name it.
 */
class ExtensionUseTest extends PHPUnit\Framework\TestCase
{
	/** The extensions every PHP the library supports is built with, and cannot be without. */
	private const Always = ['core', 'standard', 'pcre', 'spl', 'hash', 'date', 'random', 'json', 'reflection'];

	/**
	 * The files that may call into each suggested extension, each behind a check of its own:
	 * `hasIconv()`, `hasZlib()`, `hasDom()`, `hasSimpleXml()`, `function_exists()`, the graphics library that
	 * was asked for.
	 */
	private const Guarded = [
		'iconv' => ['Util/Utf8Converter.php', 'Meta/EXIFTags.php', 'PhotoshopResource.php'],
		'zlib' => ['PNGImage.php', 'TIFF/TIFFRaster.php'],
		'mbstring' => ['Util/MultibyteString.php'],
		'intl' => ['Util/MultibyteString.php'],
		'libxml' => ['Meta/XMP.php'],
		'dom' => ['Meta/XMP.php'],
		'simplexml' => ['Meta/XMP.php'],
		'gd' => ['ImageGraphicsGD.php'],
		'imagick' => ['ImageGraphicsImagick.php'],
	];

	/** What the functions of an extension that is not loaded here are called. */
	private const Prefixes = [
		'gd' => '/^(image|gd_)/',
		'iconv' => '/^iconv/',
		'zlib' => '/^(gz|zlib_|inflate_|deflate_)/',
		'mbstring' => '/^mb_/',
		'intl' => '/^(transliterator_|grapheme_|normalizer_|intl)/',
		'libxml' => '/^libxml_/',
		'simplexml' => '/^simplexml_/',
		'ctype' => '/^ctype_/',
	];

	/**
	 * Lists the functions a file calls and the classes of the global namespace it makes,
	 * extends or calls a method of.
	 * @param string $code The file's source.
	 * @return array{0: array<int, string>, 1: array<int, string>} The functions, in lower
	 *   case, and the classes.
	 */
	private function namesIn(string $code): array
	{
		$tokens = token_get_all($code);
		$count = count($tokens);
		$functions = [];
		$classes = [];
		for ($i = 0; $i < $count; $i++) {
			if (!is_array($tokens[$i]) || !in_array($tokens[$i][0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)) {
				continue;
			}
			for ($next = $i + 1; is_array($tokens[$next] ?? null) && $tokens[$next][0] === T_WHITESPACE; $next++);
			for ($before = $i - 1; is_array($tokens[$before]) && $tokens[$before][0] === T_WHITESPACE; $before--);
			$previous = is_array($tokens[$before]) ? $tokens[$before][0] : $tokens[$before];
			$name = ltrim($tokens[$i][1], '\\');
			if (($tokens[$next] ?? null) === '(' && !in_array($previous, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_FN], true)) {
				$functions[] = strtolower($name);
			} elseif ($tokens[$i][0] === T_NAME_FULLY_QUALIFIED && !str_contains($name, '\\')) {
				// Made, or called on: a class only named -- in a type, after instanceof, for
				// its ::class -- need not exist for the line to run.
				for ($after = $next + 1; is_array($tokens[$after] ?? null) && $tokens[$after][0] === T_WHITESPACE; $after++);
				$called = is_array($tokens[$next] ?? null) && $tokens[$next][0] === T_DOUBLE_COLON
					&& !(is_array($tokens[$after] ?? null) && $tokens[$after][0] === T_CLASS);
				if ($previous === T_NEW || $previous === T_EXTENDS || $called) {
					$classes[] = $name;
				}
			}
		}
		return [array_values(array_unique($functions)), array_values(array_unique($classes))];
	}

	/**
	 * Names the extension a function or a class of the global namespace belongs to.
	 * @param string $name The function, in lower case, or the class.
	 * @param bool $isClass Whether it is a class.
	 * @return ?string The extension in lower case; null for a name PHP itself does not
	 *   define here and no suggested extension is known to.
	 */
	private function extensionOf(string $name, bool $isClass): ?string
	{
		if ($isClass && (class_exists($name, false) || interface_exists($name, false))) {
			return strtolower((string) (new \ReflectionClass($name))->getExtensionName());
		}
		if (!$isClass && function_exists($name) && (new \ReflectionFunction($name))->isInternal()) {   // and no stand-in of the tests
			return strtolower((string) (new \ReflectionFunction($name))->getExtensionName());
		}
		if ($isClass) {
			return match (true) {
				str_starts_with($name, 'Gd') => 'gd',
				str_starts_with($name, 'Imagick') => 'imagick',
				str_starts_with($name, 'DOM'), str_starts_with($name, 'Dom') => 'dom',
				$name === 'Transliterator', $name === 'Normalizer' => 'intl',
				default => null,
			};
		}
		foreach (self::Prefixes as $extension => $pattern) {
			if (preg_match($pattern, $name) === 1) {
				return $extension;
			}
		}
		return null;
	}

	public function testTheSourceCallsIntoAnExtensionOnlyWhereItIsCheckedFor()
	{
		$root = dirname(__DIR__, 2) . '/src/';
		$strays = [];
		$files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
		foreach ($files as $file) {
			$path = substr($file->getPathname(), strlen($root));
			if ($file->getExtension() !== 'php') {
				continue;
			}
			[$functions, $classes] = $this->namesIn((string) file_get_contents($file->getPathname()));
			foreach ([[$functions, false], [$classes, true]] as [$names, $isClass]) {
				foreach ($names as $name) {
					$extension = $this->extensionOf($name, $isClass);
					if ($extension === null) {
						$strays[] = "$path: $name() is defined by nothing loaded here and by no extension this test knows";
					} elseif (!in_array($extension, self::Always, true) && !in_array($path, self::Guarded[$extension] ?? [], true)) {
						$strays[] = "$path: $name is ext-$extension's, which this file has no check for";
					}
				}
			}
		}
		self::assertSame([], $strays);
	}

	/**
	 * Finds the functions that ask whether an extension is there, and name one of its
	 * constants or call one of its functions before they do.
	 * @param string $code The file's source.
	 * @param string $guard The method that asks.
	 * @param string $names The names of the extension's, as a pattern.
	 * @return array{0: string[], 1: string[]} The functions that ask too late, and those
	 *   that use the extension and do not ask.
	 */
	private function askingTooLate(string $code, string $guard, string $names): array
	{
		$late = $never = [];
		// Each function's own tokens: from its name to the name of the next.  A closure
		// belongs to the function it is written in.
		$function = '';
		$uses = $asked = null;
		$close = static function () use (&$function, &$uses, &$asked, &$late, &$never): void {
			if ($uses !== null && $asked === null) {
				$never[] = $function;
			} elseif ($uses !== null && $uses < $asked) {
				$late[] = $function;
			}
		};
		$tokens = array_values(array_filter(token_get_all($code), static fn ($token): bool => !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
		foreach ($tokens as $i => $token) {
			if (!is_array($token) || !in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)) {
				continue;
			}
			if (is_array($tokens[$i - 1]) && $tokens[$i - 1][0] === T_FUNCTION) {
				$close();
				[$function, $uses, $asked] = [$token[1], null, null];
			} elseif ($token[1] === $guard) {
				$asked ??= $i;
			} elseif (preg_match($names, ltrim($token[1], '\\')) === 1) {
				$uses ??= $i;
			}
		}
		$close();
		return [$late, $never];
	}

	public function testAnExtensionIsAskedForBeforeAnythingOfItsIsNamed()
	{
		// A constant of zlib's stood ahead of the check for zlib.  With the functions of the
		// extension disabled its constants are still there, so no test saw it; where the
		// extension is not installed every report and scrub of a PNG was an `Error`.
		$names = ['hasZlib' => '/^(ZLIB_|(gz|zlib_|inflate_|deflate_)\w+$)/', 'hasIconv' => '/^iconv/i', 'hasDom' => '/^(DOM|XML_)/', 'hasSimpleXml' => '/^simplexml_/'];
		// The ones that do not ask are called by one that did.
		$called = [
			'PNGImage.php hasZlib' => ['findStreamEnd'],
			'TIFF/TIFFRaster.php hasZlib' => ['measureDeflate'],
		];
		$late = $never = [];
		foreach (['PNGImage.php' => 'hasZlib', 'TIFF/TIFFRaster.php' => 'hasZlib', 'Util/Utf8Converter.php' => 'hasIconv', 'Meta/EXIFTags.php' => 'hasIconv', 'PhotoshopResource.php' => 'hasIconv'] as $path => $guard) {
			[$tooLate, $not] = $this->askingTooLate((string) file_get_contents(dirname(__DIR__, 2) . '/src/' . $path), $guard, $names[$guard]);
			$late["$path $guard"] = $tooLate;
			$never["$path $guard"] = $not;
		}
		self::assertSame([], array_filter($late));
		self::assertSame($called, array_filter($never));

		// Read as they are meant to be: asked in time, too late, and not at all.
		$code = '<?php class A { function inTime() { if (!$this->hasZlib()) { return; } $a = ZLIB_ENCODING_RAW; }
			/* ZLIB_BLOCK */ function late() { $a = \ZLIB_BLOCK; $this->hasZlib(); } function no() { return inflate_init(15); } function none() {} }';
		self::assertSame([['late'], ['no']], $this->askingTooLate($code, 'hasZlib', $names['hasZlib']));
	}

	public function testTheReadingToldAnExtensionsNamesFromPhpsOwn()
	{
		// The test above is only as good as its reading of a file: this is one that calls
		// into an extension the library may not use, in each of the ways it could.
		[$functions, $classes] = $this->namesIn('<?php
			namespace Some\Place;
			$a = ctype_lower($x) && \ctype_digit ($y);
			$b = $object->ctype_alpha($x) + Other::ctype_upper($x) + $object?->ctype_space($x);
			function ctype_punct() {}
			$c = new \DOMDocument();
			$d = $e instanceof \GdImage || $e instanceof Local\GdImage || $e::class === \Imagick::class;
			$f = \Transliterator::create("Any-Upper");
			$g = str_pad($x, 2);
			function h(\GdImage|\Imagick $image): ?\DOMNode {}
			class Mine extends \DOMElement {}
		');
		self::assertSame(['ctype_lower', 'ctype_digit', 'str_pad'], $functions);
		self::assertSame(['DOMDocument', 'Transliterator', 'DOMElement'], $classes);

		self::assertSame('standard', $this->extensionOf('str_pad', false));
		self::assertSame('ctype', $this->extensionOf('ctype_lower', false));
		self::assertSame('core', $this->extensionOf('Closure', true));
		// An extension that is not loaded where the tests run is known by its names.
		self::assertSame('gd', $this->extensionOf('image_of_no_gd_there_is', false));
		self::assertSame('zlib', $this->extensionOf('gz_of_no_zlib_there_is', false));
		self::assertSame('imagick', $this->extensionOf('ImagickOfNoBuild', true));
		self::assertSame('dom', $this->extensionOf('DOMOfNoBuild', true));
		self::assertSame('intl', $this->extensionOf('Normalizer', true));
		self::assertNull($this->extensionOf('a_function_of_no_extension', false));
		self::assertNull($this->extensionOf('AClassOfNoExtension', true));
	}
}

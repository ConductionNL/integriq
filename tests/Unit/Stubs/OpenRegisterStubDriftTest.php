<?php

/**
 * The OpenRegister stubs keep the real classes' method and parameter names.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Stubs
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Stubs;

use OCA\Integriq\Tests\Unit\Support\StubSignatureReader;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Issue #1241: a stub of a peer app drifts silently.
 *
 * `tests/stubs/OCA/OpenRegister/` stands in for OpenRegister in the bare unit
 * environment. When OpenRegister added `$_audit` and integriq started passing
 * `_audit: false`, eleven tests went red with `Unknown named parameter`, and
 * every stack frame pointed at production code, none at the stub.
 *
 * The drift can only be seen where the real class exists, so the comparison
 * runs when an OpenRegister checkout is found (`INTEGRIQ_OPENREGISTER_ROOT`,
 * the sibling app directory, or `apps/openregister` under
 * `INTEGRIQ_NC_ROOT`) and SKIPS, saying so, when none is. Known drift is
 * listed in `tests/stubs/openregister-stub-drift.baseline`; the test fails on
 * any difference not in that list and on any listed line that no longer
 * occurs, so the list can only shrink.
 *
 * The reader itself is tested on inline sources and runs everywhere.
 */
final class OpenRegisterStubDriftTest extends TestCase {

	private const PREFIX = 'OCA\\OpenRegister\\';

	/**
	 * Every OpenRegister stub matches the real class, except the listed drift.
	 *
	 * @return void
	 */
	public function testStubsMatchTheRealOpenRegisterClasses(): void {
		$lib = self::openRegisterLib();
		if ($lib === null) {
			$this->markTestSkipped(
				message: 'No OpenRegister checkout found (set INTEGRIQ_OPENREGISTER_ROOT, or check openregister out next to integriq): '
				. 'stub drift is only detectable where the real classes exist.'
			);
		}

		$found    = self::driftAgainst(lib: $lib);
		$baseline = self::baseline();
		$new      = array_values(array_diff($found, $baseline));
		$fixed    = array_values(array_diff($baseline, $found));

		$this->assertSame(
			expected: [],
			actual: $new,
			message: "A stub under tests/stubs/OCA/OpenRegister/ no longer matches OpenRegister at {$lib}.\n"
			. "Fix the stub's method or parameter names (a named argument needs the parameter to exist):\n  "
			. implode("\n  ", $new)
		);
		$this->assertSame(
			expected: [],
			actual: $fixed,
			message: "These lines of tests/stubs/openregister-stub-drift.baseline no longer occur. Delete them:\n  "
			. implode("\n  ", $fixed)
		);

	}//end testStubsMatchTheRealOpenRegisterClasses()


	/**
	 * Every baseline line is still a stub file's class, so no line is a typo.
	 *
	 * @return void
	 */
	public function testEveryBaselineLineNamesAStubbedClass(): void {
		$stubbed = [];
		foreach (self::stubFiles() as $file) {
			$stubbed[] = (string) StubSignatureReader::read(source: (string) file_get_contents($file->getPathname()))['class'];
		}

		foreach (self::baseline() as $line) {
			$class = (string) preg_replace('/(::|:).*$/', '', $line);
			$this->assertContains(needle: $class, haystack: $stubbed, message: "Baseline line names no stub: {$line}");
		}

	}//end testEveryBaselineLineNamesAStubbedClass()


	/**
	 * A parameter the real method has and the stub lacks is drift.
	 *
	 * @return void
	 */
	public function testAMissingParameterIsDrift(): void {
		$stub = StubSignatureReader::read(source: '<?php namespace A; class S { public function find(int $id, bool $_rbac = true) {} }');
		$real = StubSignatureReader::read(
			source: '<?php namespace A; class S { public function find(int $id, bool $_rbac = true, bool $_audit = true) {} }'
		);

		$this->assertSame(
			expected: ['A\\S::find(): stub lacks $_audit'],
			actual: StubSignatureReader::drift(stub: $stub, real: $real)
		);

	}//end testAMissingParameterIsDrift()


	/**
	 * A parameter only the stub has, or a method only the stub has, is drift.
	 *
	 * @return void
	 */
	public function testAParameterOrMethodOnlyTheStubHasIsDrift(): void {
		$stub = StubSignatureReader::read(source: '<?php namespace A; class S { public function a($x, $y) {} public static function gone() {} }');
		$real = StubSignatureReader::read(source: '<?php namespace A; class S { public function a($x) {} }');

		$this->assertSame(
			expected: ['A\\S::a(): stub has $y, the real method does not', 'A\\S::gone(): not on the real class'],
			actual: StubSignatureReader::drift(stub: $stub, real: $real)
		);

	}//end testAParameterOrMethodOnlyTheStubHasIsDrift()


	/**
	 * Order, defaults, attributes and types are not compared; closures and
	 * private methods are not methods of the contract.
	 *
	 * @return void
	 */
	public function testOnlyPublicMethodNamesAndParameterNamesCount(): void {
		$stub = StubSignatureReader::read(
			source: '<?php namespace A; class S { public function a(array $b = [1, 2], ?int $c = null) { return fn($z) => $z; } }'
		);
		$real = StubSignatureReader::read(
			source: '<?php namespace A;
			final class S {
				public function a(?int $c = null, #[\SensitiveParameter] array $b = ["k" => [1]], string ...$rest) {
					$f = function ($inner) { return $inner; };
				}
				private function hidden($q) {}
			}'
		);

		$this->assertSame(expected: ['a'], actual: array_keys($stub['methods']));
		$this->assertSame(expected: ['c', 'b', 'rest'], actual: $real['methods']['a']['params']);
		$this->assertSame(expected: ['A\\S::a(): stub lacks $rest'], actual: StubSignatureReader::drift(stub: $stub, real: $real));

	}//end testOnlyPublicMethodNamesAndParameterNamesCount()


	/**
	 * Interface methods are public, and `Foo::class` is not a declaration.
	 *
	 * @return void
	 */
	public function testInterfaceMethodsAreRead(): void {
		$read = StubSignatureReader::read(
			source: '<?php namespace A; use B\C as D; $x = D::class; interface I extends D, \E\F { function go(string $to); }'
		);

		$this->assertSame(expected: 'A\\I', actual: $read['class']);
		$this->assertSame(expected: ['B\\C', 'E\\F'], actual: $read['parents']);
		$this->assertSame(expected: ['to'], actual: $read['methods']['go']['params']);

	}//end testInterfaceMethodsAreRead()


	/**
	 * Methods come from the parent and traits under the root; an ancestor
	 * outside it, or `__call`, leaves the class open.
	 *
	 * @return void
	 */
	public function testAncestorsUnderTheRootAreFollowed(): void {
		$root = sys_get_temp_dir() . '/stub-drift-' . bin2hex(random_bytes(4));
		mkdir($root . '/Event', 0777, true);
		file_put_contents(
			$root . '/Event/Base.php',
			'<?php namespace P\Event; use OCP\EventDispatcher\Event; abstract class Base extends Event { public function getObject() {} }'
		);
		file_put_contents($root . '/Event/Helps.php', '<?php namespace P\Event; trait Helps { public function help($who) {} }');
		file_put_contents(
			$root . '/Event/Created.php',
			'<?php namespace P\Event; class Created extends Base { use Helps; public function __construct($object) {} }'
		);
		file_put_contents($root . '/Event/Closed.php', '<?php namespace P\Event; class Closed { use Helps; }');

		try {
			$created = StubSignatureReader::readWithAncestors(fqcn: 'P\\Event\\Created', root: $root, prefix: 'P\\');
			$closed  = StubSignatureReader::readWithAncestors(fqcn: 'P\\Event\\Closed', root: $root, prefix: 'P\\');

			$this->assertNotNull(actual: $created);
			$this->assertSame(expected: ['getobject', 'help', '__construct'], actual: array_keys($created['methods']));
			$this->assertTrue(condition: $created['open'], message: 'OCP\\EventDispatcher\\Event lies outside the root');
			$this->assertNotNull(actual: $closed);
			$this->assertFalse(condition: $closed['open']);
			$this->assertNull(actual: StubSignatureReader::readWithAncestors(fqcn: 'P\\Event\\Missing', root: $root, prefix: 'P\\'));
			$this->assertNull(actual: StubSignatureReader::readWithAncestors(fqcn: 'Q\\Event\\Created', root: $root, prefix: 'P\\'));

			$stub = StubSignatureReader::read(source: '<?php namespace P\Event; class Created { public function magic() {} public function help($who) {} }');
			$this->assertSame(
				expected: [],
				actual: StubSignatureReader::drift(stub: $stub, real: $created),
				message: 'an open class may supply magic()'
			);

			$stub = StubSignatureReader::read(source: '<?php namespace P\Event; class Closed { public function magic() {} }');
			$this->assertSame(
				expected: ['P\\Event\\Closed::magic(): not on the real class'],
				actual: StubSignatureReader::drift(stub: $stub, real: $closed)
			);
		} finally {
			array_map('unlink', glob($root . '/Event/*.php'));
			rmdir($root . '/Event');
			rmdir($root);
		}

	}//end testAncestorsUnderTheRootAreFollowed()


	/**
	 * A class answering through `__call` is open; a renamed class is drift.
	 *
	 * @return void
	 */
	public function testMagicCallOpensAClassAndARenameIsDrift(): void {
		$real = StubSignatureReader::read(source: '<?php namespace A; class S { public function __call($name, $args) {} }');
		$this->assertTrue(condition: $real['magic']);

		$stub = StubSignatureReader::read(source: '<?php namespace A; class S { public function a() {} }');
		$moved = StubSignatureReader::read(source: '<?php namespace B; class S { public function a() {} }');
		$this->assertSame(expected: ['A\\S: the real file declares B\\S'], actual: StubSignatureReader::drift(stub: $stub, real: $moved));

	}//end testMagicCallOpensAClassAndARenameIsDrift()


	/**
	 * The drift lines for every OpenRegister stub against a real lib/ directory.
	 *
	 * @param string $lib OpenRegister's lib/ directory.
	 *
	 * @return list<string> Sorted drift lines.
	 */
	private static function driftAgainst(string $lib): array {
		$lines = [];
		foreach (self::stubFiles() as $file) {
			$stub  = StubSignatureReader::read(source: (string) file_get_contents($file->getPathname()));
			$class = (string) $stub['class'];
			$real  = StubSignatureReader::readWithAncestors(fqcn: $class, root: $lib, prefix: self::PREFIX);
			if ($real === null) {
				$lines[] = $class . ': no such class in OpenRegister';
				continue;
			}

			$lines = array_merge($lines, StubSignatureReader::drift(stub: $stub, real: $real));
		}

		sort($lines);
		return $lines;

	}//end driftAgainst()


	/**
	 * The OpenRegister stub files.
	 *
	 * @return list<SplFileInfo> The stub files.
	 */
	private static function stubFiles(): array {
		$files     = [];
		$directory = new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/stubs/OCA/OpenRegister', RecursiveDirectoryIterator::SKIP_DOTS);
		$iterator  = new RecursiveIteratorIterator($directory);
		foreach ($iterator as $file) {
			if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
				$files[] = $file;
			}
		}

		usort($files, static fn (SplFileInfo $a, SplFileInfo $b): int => strcmp($a->getPathname(), $b->getPathname()));
		return $files;

	}//end stubFiles()


	/**
	 * The known drift lines, comments and blank lines left out.
	 *
	 * @return list<string> The baseline lines.
	 */
	private static function baseline(): array {
		$lines = file(dirname(__DIR__, 2) . '/stubs/openregister-stub-drift.baseline', FILE_IGNORE_NEW_LINES);
		if ($lines === false) {
			return [];
		}

		$lines = array_map('trim', $lines);
		return array_values(array_filter($lines, static fn (string $line): bool => $line !== '' && str_starts_with($line, '#') === false));

	}//end baseline()


	/**
	 * Find OpenRegister's lib/ directory, or null when no checkout is present.
	 *
	 * @return string|null The lib/ directory.
	 */
	private static function openRegisterLib(): ?string {
		$candidates = [];
		$explicit   = getenv('INTEGRIQ_OPENREGISTER_ROOT');
		if (is_string($explicit) === true && $explicit !== '') {
			$candidates[] = $explicit;
		}

		$candidates[] = dirname(__DIR__, 3) . '/../openregister';
		$ncRoot       = getenv('INTEGRIQ_NC_ROOT');
		if (is_string($ncRoot) === true && $ncRoot !== '') {
			$candidates[] = $ncRoot . '/apps/openregister';
			$candidates[] = $ncRoot . '/apps-extra/openregister';
		}

		foreach ($candidates as $candidate) {
			if (is_file($candidate . '/lib/Service/ObjectService.php') === true) {
				return (string) realpath($candidate . '/lib');
			}
		}

		return null;

	}//end openRegisterLib()


}//end class

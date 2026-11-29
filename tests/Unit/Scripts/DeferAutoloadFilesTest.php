<?php

/**
 * The post-autoload-dump step that loads the SOAP engine's function libraries on demand.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Scripts
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Scripts;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../scripts/defer-autoload-files.php';

/**
 * @spec exclude Autoloader plumbing for vendored packages, no functional requirement.
 */
class DeferAutoloadFilesTest extends TestCase {

	/**
	 * Fixture vendor directory.
	 *
	 * @var string
	 */
	private string $vendorDir;

	/**
	 * A vendor tree whose autoloader lists one deferred and one eager package's files.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->vendorDir = sys_get_temp_dir() . '/integriq-defer-' . bin2hex(random_bytes(length: 6));
		mkdir(directory: $this->vendorDir . '/composer', recursive: true);
		file_put_contents(
			filename: $this->vendorDir . '/composer/autoload_files.php',
			data: "<?php\n\n\$vendorDir = dirname(__DIR__);\n\nreturn array(\n"
				. "    'b8ee315a5d7de111cb32b661c78d2e82' => \$vendorDir . '/azjezz/psl/src/bootstrap.php',\n"
				. "    '0e6d7bf4a5811bfa5cf40c5ccd6fae6a' => \$vendorDir . '/symfony/polyfill-mbstring/bootstrap.php',\n"
				. ");\n"
		);
		file_put_contents(
			filename: $this->vendorDir . '/composer/autoload_static.php',
			data: "<?php\n\nclass X\n{\n    public static \$files = array (\n"
				. "        'b8ee315a5d7de111cb32b661c78d2e82' => __DIR__ . '/..' . '/azjezz/psl/src/bootstrap.php',\n"
				. "        '0e6d7bf4a5811bfa5cf40c5ccd6fae6a' => __DIR__ . '/..' . '/symfony/polyfill-mbstring/bootstrap.php',\n"
				. "    );\n}\n"
		);
	}//end setUp()

	/**
	 * Removes the fixture.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		foreach (glob(pattern: $this->vendorDir . '/composer/*') as $file) {
			unlink(filename: $file);
		}

		rmdir(directory: $this->vendorDir . '/composer');
		rmdir(directory: $this->vendorDir);
	}//end tearDown()

	/**
	 * The deferred package leaves both eager lists and is written to deferred_files.php; the other stays.
	 *
	 * @return void
	 */
	public function testTheDeferredPackageLeavesTheEagerAutoloader(): void {
		$deferred = \deferAutoloadFiles(vendorDir: $this->vendorDir, packages: ['azjezz/psl']);

		$this->assertSame(expected: ['b8ee315a5d7de111cb32b661c78d2e82' => 'azjezz/psl/src/bootstrap.php'], actual: $deferred);
		foreach (['autoload_files.php', 'autoload_static.php'] as $name) {
			$text = (string)file_get_contents(filename: $this->vendorDir . '/composer/' . $name);
			$this->assertStringNotContainsString(needle: 'azjezz/psl', haystack: $text, message: $name);
			$this->assertStringContainsString(needle: 'symfony/polyfill-mbstring', haystack: $text, message: $name);
		}

		$this->assertSame(expected: $deferred, actual: require $this->vendorDir . '/composer/deferred_files.php');
		$files = require $this->vendorDir . '/composer/autoload_files.php';
		$this->assertSame(expected: ['0e6d7bf4a5811bfa5cf40c5ccd6fae6a'], actual: array_keys(array: $files));
	}//end testTheDeferredPackageLeavesTheEagerAutoloader()

	/**
	 * A second run (composer dumps again) keeps the deferred list.
	 *
	 * @return void
	 */
	public function testASecondRunKeepsTheDeferredList(): void {
		\deferAutoloadFiles(vendorDir: $this->vendorDir, packages: ['azjezz/psl']);
		$again = \deferAutoloadFiles(vendorDir: $this->vendorDir, packages: ['azjezz/psl']);

		$this->assertSame(expected: ['b8ee315a5d7de111cb32b661c78d2e82' => 'azjezz/psl/src/bootstrap.php'], actual: $again);
	}//end testASecondRunKeepsTheDeferredList()

	/**
	 * The shipped list names the SOAP engine's two function libraries.
	 *
	 * @return void
	 */
	public function testTheShippedListIsTheSoapEnginesLibraries(): void {
		$this->assertSame(expected: ['azjezz/psl', 'veewee/xml'], actual: \DEFERRED_PACKAGES);
	}//end testTheShippedListIsTheSoapEnginesLibraries()
}//end class

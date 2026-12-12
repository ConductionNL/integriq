<?php

/**
 * Tests for DeferredVendorFiles.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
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

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\DeferredVendorFiles;
use OCA\Integriq\Service\SOAPService;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\TestCase;

/**
 * The deferred files load once, under composer's guard.
 *
 * @spec exclude Autoloader plumbing for vendored packages, no functional requirement.
 */
class DeferredVendorFilesTest extends TestCase {

	/**
	 * Fixture vendor directory.
	 *
	 * @var string
	 */
	private string $vendorDir;

	/**
	 * A vendor tree with one deferred file that counts how often it is required.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->vendorDir = sys_get_temp_dir() . '/integriq-deferred-' . bin2hex(random_bytes(length: 6));
		mkdir(directory: $this->vendorDir . '/composer', recursive: true);
		mkdir(directory: $this->vendorDir . '/acme/lib', recursive: true);
		file_put_contents(
			filename: $this->vendorDir . '/acme/lib/bootstrap.php',
			data: "<?php\n\$GLOBALS['integriqDeferredRuns'] = (\$GLOBALS['integriqDeferredRuns'] ?? 0) + 1;\n"
		);
		file_put_contents(
			filename: $this->vendorDir . '/composer/deferred_files.php',
			data: "<?php\nreturn ['ffffffffffffffffffffffffffffffff' => 'acme/lib/bootstrap.php'];\n"
		);
		unset($GLOBALS['integriqDeferredRuns'], $GLOBALS['__composer_autoload_files']['ffffffffffffffffffffffffffffffff']);
	}//end setUp()

	/**
	 * Removes the fixture.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		unlink(filename: $this->vendorDir . '/acme/lib/bootstrap.php');
		unlink(filename: $this->vendorDir . '/composer/deferred_files.php');
		rmdir(directory: $this->vendorDir . '/acme/lib');
		rmdir(directory: $this->vendorDir . '/acme');
		rmdir(directory: $this->vendorDir . '/composer');
		rmdir(directory: $this->vendorDir);
		unset($GLOBALS['integriqDeferredRuns'], $GLOBALS['__composer_autoload_files']['ffffffffffffffffffffffffffffffff']);
	}//end tearDown()

	/**
	 * A deferred file is required once, however often load() runs.
	 *
	 * @return void
	 */
	public function testAFileIsRequiredOnce(): void {
		$files = new DeferredVendorFiles(vendorDir: $this->vendorDir);

		$this->assertSame(expected: 1, actual: $files->load());
		$this->assertSame(expected: 0, actual: $files->load());
		$this->assertSame(expected: 1, actual: $GLOBALS['integriqDeferredRuns']);
	}//end testAFileIsRequiredOnce()

	/**
	 * A file composer already loaded (an unprocessed vendor tree) is not required again.
	 *
	 * @return void
	 */
	public function testAFileComposerLoadedIsSkipped(): void {
		$GLOBALS['__composer_autoload_files']['ffffffffffffffffffffffffffffffff'] = true;

		$this->assertSame(expected: 0, actual: (new DeferredVendorFiles(vendorDir: $this->vendorDir))->load());
		$this->assertArrayNotHasKey(key: 'integriqDeferredRuns', array: $GLOBALS);
	}//end testAFileComposerLoadedIsSkipped()

	/**
	 * Without a deferred list nothing is loaded.
	 *
	 * @return void
	 */
	public function testWithoutAListNothingIsLoaded(): void {
		$this->assertSame(expected: 0, actual: (new DeferredVendorFiles(vendorDir: $this->vendorDir . '/missing'))->load());
	}//end testWithoutAListNothingIsLoaded()

	/**
	 * Building the SOAP service makes the SOAP engine's function libraries available.
	 *
	 * @return void
	 */
	public function testTheSoapServiceLoadsTheEnginesLibraries(): void {
		new SOAPService(cookieJar: new CookieJar());

		$this->assertTrue(condition: function_exists(function: 'Psl\\Str\\length'));
		$this->assertTrue(condition: function_exists(function: 'VeeWee\\Xml\\Dom\\Builder\\element'));
	}//end testTheSoapServiceLoadsTheEnginesLibraries()
}//end class

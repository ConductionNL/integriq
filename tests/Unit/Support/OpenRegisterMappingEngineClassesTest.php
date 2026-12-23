<?php

/**
 * The mapping-engine harness serves every OpenRegister class the engine uses.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Support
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

namespace OCA\Integriq\Tests\Unit\Support;

use OCA\Integriq\Tests\Support\OpenRegisterMappingEngine;
use PHPUnit\Framework\TestCase;

/**
 * Names the class when OpenRegister's engine needs one the harness lacks.
 *
 * The harness loads the engine from an OpenRegister checkout and leaves the rest
 * of `OCA\OpenRegister\` to the stubs. When the engine starts to use a class that
 * neither serves, every engine-backed test errors on a bare "class not found".
 * This test reads the engine's own imports and names the missing class instead.
 */
final class OpenRegisterMappingEngineClassesTest extends TestCase {

	/**
	 * Every OpenRegister class an engine file imports can be loaded.
	 *
	 * @return void
	 */
	public function testEveryImportOfTheEngineCanBeLoaded(): void {
		OpenRegisterMappingEngine::requireEngine();
		$source = (string)OpenRegisterMappingEngine::source();

		$missing = [];
		foreach ($this->engineFiles(source: $source) as $file) {
			$missing = array_merge($missing, $this->unloadableImports(file: $file));
		}

		self::assertSame(
			[],
			array_values(array_unique($missing)),
			'The mapping engine uses OpenRegister classes that tests/Support/OpenRegisterMappingEngine.php does not serve'
			.' and no stub provides. Widen ENGINE_CLASS_PATTERN or ENGINE_INTERFACES, or add a stub.'
		);
	}//end testEveryImportOfTheEngineCanBeLoaded()

	/**
	 * The harness serves the engine's classes and leaves the rest to the stubs.
	 *
	 * @return void
	 */
	public function testThePatternCoversTheEngineAndNothingElse(): void {
		self::assertTrue(OpenRegisterMappingEngine::servesFromCheckout(relative: 'Twig\\MappingRejected'));
		self::assertTrue(OpenRegisterMappingEngine::servesFromCheckout(relative: 'Service\\MappingNativeValue'));
		self::assertTrue(OpenRegisterMappingEngine::servesFromCheckout(relative: 'Db\\MappingMapperInterface'));
		self::assertFalse(OpenRegisterMappingEngine::servesFromCheckout(relative: 'Service\\RegisterMappingFunctionsEvent'));
		self::assertFalse(OpenRegisterMappingEngine::servesFromCheckout(relative: 'Service\\ObjectService'));
	}//end testThePatternCoversTheEngineAndNothingElse()

	/**
	 * The engine's files in the checkout.
	 *
	 * @param string $source The OpenRegister checkout.
	 *
	 * @return array<int, string> The file paths.
	 */
	private function engineFiles(string $source): array {
		$files = array_merge(
			(array)glob($source.'/lib/Service/Mapping*.php'),
			(array)glob($source.'/lib/Twig/Mapping*.php')
		);
		self::assertNotSame([], $files, 'No engine files found in '.$source);

		return array_values(array_filter($files, 'is_string'));
	}//end engineFiles()

	/**
	 * The OpenRegister classes a file imports that cannot be loaded.
	 *
	 * @param string $file The PHP file.
	 *
	 * @return array<int, string> The unloadable class names.
	 */
	private function unloadableImports(string $file): array {
		preg_match_all('/^use (OCA\\\\OpenRegister\\\\[A-Za-z0-9\\\\]+)(?: as \w+)?;/m', (string)file_get_contents($file), $matches);

		$missing = array_filter(
			$matches[1],
			static fn (string $class): bool => class_exists($class) === false && interface_exists($class) === false && trait_exists($class) === false
		);

		return array_map(static fn (string $class): string => $class.' (imported by '.basename($file).')', $missing);
	}//end unloadableImports()
}//end class

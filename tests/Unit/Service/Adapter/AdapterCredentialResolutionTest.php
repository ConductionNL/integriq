<?php

/**
 * Every adapter on the category base class takes its credential from the broker, never from its own code.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Adapter
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Adapter;

use OCA\Integriq\Service\Adapter\AbstractCategoryAdapterProvider;
use OCA\OpenRegister\Service\Credential\CredentialBrokerService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Finds the adapters by their source, so a new adapter on the base class is checked without a list to update.
 *
 * @spec openspec/specs/data-infra-connectors/spec.md#scenario-adapter-credential-resolution-never-hardcodes-secrets
 */
final class AdapterCredentialResolutionTest extends TestCase {

	/**
	 * The adapter files that extend the category base class, as class names.
	 *
	 * @return array<string, array{0: class-string}> The classes by short name.
	 */
	public static function adapters(): array {
		$root     = dirname(__DIR__, 4) . '/lib/Service/Adapter';
		$adapters = [];
		$files    = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
		foreach ($files as $file) {
			if ($file->getExtension() !== 'php') {
				continue;
			}

			$source = (string)file_get_contents($file->getPathname());
			if (preg_match('/^(?:abstract\s+|final\s+|readonly\s+)*class\s+\w+\s+extends\s+\w+/m', $source) !== 1) {
				continue;
			}

			// Reflection, not the extends clause, decides: an adapter on an intermediate base (SFTP on RemoteFilesAdapter) counts too.
			$relative = substr($file->getPathname(), (strlen($root) + 1), -4);
			$class    = 'OCA\\Integriq\\Service\\Adapter\\' . str_replace('/', '\\', $relative);
			if (class_exists($class) === false || is_subclass_of($class, AbstractCategoryAdapterProvider::class) === false) {
				continue;
			}

			$adapters[$relative] = [$class];
		}

		ksort($adapters);
		return $adapters;
	}//end adapters()

	/**
	 * The scan finds the adapters this app ships, so an empty scan cannot pass as a clean one.
	 *
	 * @return void
	 */
	public function testTheScanFindsTheShippedAdapters(): void {
		$names = array_keys(self::adapters());

		$this->assertContains('DataInfra/S3Adapter', $names);
		$this->assertContains('DocumentCms/SharePointOnlineAdapter', $names);
		$this->assertContains('DataInfra/SftpAdapter', $names);
		$this->assertContains('EndpointWorkspace/IntuneAdapter', $names);
		$this->assertGreaterThanOrEqual(13, count($names));
	}//end testTheScanFindsTheShippedAdapters()

	/**
	 * An adapter reaches its credential through OpenRegister's broker, handed in by the base class.
	 *
	 * @param class-string $class The adapter class.
	 *
	 * @return void
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('adapters')]
	public function testAnAdapterGetsItsCredentialFromTheBroker(string $class): void {
		$reflection = new ReflectionClass($class);

		$this->assertTrue($reflection->isSubclassOf(AbstractCategoryAdapterProvider::class));
		$parameters = [];
		foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
			$parameters[$parameter->getName()] = (string)$parameter->getType();
		}

		$this->assertContains(CredentialBrokerService::class, $parameters, $class . ' has no credential broker to resolve a credential through.');
	}//end testAnAdapterGetsItsCredentialFromTheBroker()

	/**
	 * An adapter holds no credential value: no constant or property named like a secret carries a non-empty default.
	 *
	 * @param class-string $class The adapter class.
	 *
	 * @return void
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('adapters')]
	public function testAnAdapterHardcodesNoSecret(string $class): void {
		$reflection = new ReflectionClass($class);
		$secretName = '/(secret|password|passwd|api_?key|access_?key|token|private_?key)/i';
		$offenders  = [];

		foreach ($reflection->getConstants() as $name => $value) {
			if (preg_match($secretName, $name) === 1 && is_string($value) === true && $value !== '') {
				$offenders[] = 'constant ' . $name;
			}
		}

		foreach ($reflection->getProperties() as $property) {
			if (preg_match($secretName, $property->getName()) === 1 && $property->hasDefaultValue() === true && empty($property->getDefaultValue()) === false) {
				$offenders[] = 'property $' . $property->getName();
			}
		}

		$this->assertSame([], $offenders, $class . ' holds a value where a credential would go.');
	}//end testAnAdapterHardcodesNoSecret()
}//end class

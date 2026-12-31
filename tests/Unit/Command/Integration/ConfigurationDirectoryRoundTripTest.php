<?php

/**
 * Round trip of a configuration directory through a second instance.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Command\Integration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/specs/integrations-as-code/spec.md#scenario-a-round-trip-is-byte-for-byte
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Command\Integration;

use OCA\Integriq\Command\Integration\ConfigurationDirectoryCodec;
use OCA\Integriq\Service\Security\SensitiveFieldRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Export, import into a clean instance and export there gives identical directories.
 *
 * The instances are doubled: each import stores the joined document under fresh
 * ids and timestamps, and each export hands it back grouped in lists, in another
 * order, as exportConfiguration() does on a real instance.
 *
 * @spec openspec/specs/integrations-as-code/spec.md#scenario-a-round-trip-is-byte-for-byte
 */
class ConfigurationDirectoryRoundTripTest extends TestCase {

	/**
	 * The codec under test.
	 *
	 * @var ConfigurationDirectoryCodec
	 */
	private ConfigurationDirectoryCodec $codec;

	/**
	 * Temporary directories, removed after each test.
	 *
	 * @var list<string>
	 */
	private array $directories = [];

	/**
	 * Set up the codec.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->codec = new ConfigurationDirectoryCodec(sensitiveFields: new SensitiveFieldRegistry());

	}//end setUp()

	/**
	 * Remove the temporary directories.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		foreach ($this->directories as $directory) {
			$this->remove(path: $directory);
		}

		parent::tearDown();

	}//end tearDown()

	/**
	 * Remove a file or a directory with everything below it.
	 *
	 * @param string $path The path.
	 *
	 * @return void
	 */
	private function remove(string $path): void {
		if (is_dir($path) === false) {
			if (file_exists($path) === true) {
				unlink($path);
			}

			return;
		}

		foreach ((scandir($path) ?: []) as $name) {
			if ($name !== '.' && $name !== '..') {
				$this->remove(path: $path.'/'.$name);
			}
		}

		rmdir($path);

	}//end remove()

	/**
	 * A fresh temporary directory.
	 *
	 * @return string
	 */
	private function temporaryDirectory(): string {
		$directory = sys_get_temp_dir().'/integriq-roundtrip-'.bin2hex(random_bytes(6));
		mkdir($directory);
		$this->directories[] = $directory;

		return $directory;

	}//end temporaryDirectory()

	/**
	 * The configuration on the first instance: two sources, three mappings and one synchronization.
	 *
	 * @return array<string, mixed> The document in exportConfiguration()'s grouped shape.
	 */
	private static function firstInstanceExport(): array {
		return [
			'components' => [
				'sources' => [
					'api' => [
						[
							'slug' => 'brp',
							'name' => 'BRP',
							'uuid' => '9f1e-a',
							'location' => 'https://brp.example',
							'configuration' => ['headers' => ['Accept' => 'application/json'], 'timeout' => 30],
							'updated' => '2026-11-14T10:00:00+00:00',
						],
						[
							'slug' => 'kvk',
							'name' => 'KVK',
							'uuid' => '9f1e-b',
							'location' => 'https://kvk.example',
							'lastRun' => '2026-11-14T09:00:00+00:00',
						],
					],
				],
				'mappings' => [
					'mapping' => [
						['slug' => 'person', 'name' => 'Person', 'uuid' => 'm-1', 'mapping' => ['name' => '{{ naam }}', 'bsn' => '{{ burgerservicenummer }}']],
						['slug' => 'company', 'name' => 'Company', 'uuid' => 'm-2', 'mapping' => ['kvk' => '{{ kvkNummer }}'], 'created' => '2026-11-01T00:00:00+00:00'],
						['slug' => 'address', 'name' => 'Address', 'uuid' => 'm-3', 'mapping' => ['street' => '{{ straat }}', 'city' => '{{ woonplaats }}']],
					],
				],
				'synchronizations' => [
					'synchronization' => [
						[
							'slug' => 'brp-persons',
							'name' => 'BRP persons',
							'uuid' => 's-1',
							'sourceId' => 'brp',
							'sourceTargetMapping' => 'person',
							'conditions' => ['and' => [['==' => [['var' => 'status'], 'actief']]]],
							'nextRun' => '2026-11-15T00:00:00+00:00',
						],
					],
				],
			],
		];

	}//end firstInstanceExport()

	/**
	 * A clean instance imports the joined document and exports it the way an instance does.
	 *
	 * Fresh ids and timestamps, each component grouped in a list, entities and
	 * their fields in reverse order.
	 *
	 * @param array<string, mixed> $imported The document the import receives (from join()).
	 *
	 * @return array<string, mixed> What exportConfiguration() returns on that instance.
	 */
	private static function cleanInstanceExport(array $imported): array {
		$components = [];
		$counter    = 0;
		foreach ($imported['components'] as $component => $entities) {
			if ($entities === []) {
				continue;
			}

			$list = [];
			foreach (array_reverse($entities, true) as $entity) {
				$counter++;
				$list[] = array_merge(
					[
						'@self' => ['id' => $counter, 'register' => 'integriq'],
						'id' => $counter,
						'uuid' => 'clean-'.$counter,
						'created' => '2026-12-31T00:00:00+00:00',
						'updated' => '2026-12-31T00:00:0'.($counter % 10).'+00:00',
					],
					array_reverse($entity, true)
				);
			}

			$components[$component] = [rtrim($component, 's') => $list];
		}

		return ['components' => $components];

	}//end cleanInstanceExport()

	/**
	 * Export, import into a clean instance and export there: the two directories are identical.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/integrations-as-code/spec.md#scenario-a-round-trip-is-byte-for-byte
	 */
	public function testARoundTripThroughACleanInstanceGivesIdenticalDirectories(): void {
		$first = $this->temporaryDirectory();
		$split = $this->codec->split(document: self::firstInstanceExport(), configuration: 'brp-intake');
		$this->assertSame([], $split['warnings'], 'every entity has a slug');
		$this->codec->writeDirectory(directory: $first, files: $split['files']);

		$imported = $this->codec->join(files: $this->codec->readDirectory(directory: $first));
		$this->assertCount(2, $imported['components']['sources']);
		$this->assertCount(3, $imported['components']['mappings']);
		$this->assertCount(1, $imported['components']['synchronizations']);

		$second = $this->temporaryDirectory();
		$again  = $this->codec->split(document: self::cleanInstanceExport(imported: $imported), configuration: 'brp-intake');
		$this->codec->writeDirectory(directory: $second, files: $again['files']);

		$this->assertSame($this->tree(directory: $first), $this->tree(directory: $second), 'the same files exist in both directories');
		foreach ($this->tree(directory: $first) as $path) {
			$this->assertSame(
				file_get_contents($first.'/'.$path),
				file_get_contents($second.'/'.$path),
				$path.' is byte for byte the same'
			);
		}

		$this->assertContains('synchronizations/brp-persons.json', $this->tree(directory: $second));
		$this->assertStringNotContainsString('clean-', file_get_contents($second.'/sources/brp.json'), 'no instance id reaches the files');

	}//end testARoundTripThroughACleanInstanceGivesIdenticalDirectories()

	/**
	 * Every file below a directory, as sorted relative paths.
	 *
	 * @param string $directory The directory.
	 * @param string $prefix    The relative path so far.
	 *
	 * @return list<string>
	 */
	private function tree(string $directory, string $prefix=''): array {
		$paths = [];
		foreach ((scandir($directory.'/'.$prefix) ?: []) as $name) {
			if ($name === '.' || $name === '..') {
				continue;
			}

			$relative = ltrim($prefix.'/'.$name, '/');
			if (is_dir($directory.'/'.$relative) === true) {
				$paths = array_merge($paths, $this->tree(directory: $directory, prefix: $relative));
				continue;
			}

			$paths[] = $relative;
		}

		sort($paths, SORT_STRING);

		return $paths;

	}//end tree()

}//end class

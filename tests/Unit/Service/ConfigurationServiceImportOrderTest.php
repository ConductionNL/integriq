<?php

/**
 * Unit tests for the order and the guard of ConfigurationService::importConfiguration().
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use InvalidArgumentException;
use OCA\Integriq\Service\ConfigurationHandlers\EndpointHandler;
use OCA\Integriq\Service\ConfigurationHandlers\JobHandler;
use OCA\Integriq\Service\ConfigurationHandlers\MappingHandler;
use OCA\Integriq\Service\ConfigurationHandlers\RuleHandler;
use OCA\Integriq\Service\ConfigurationHandlers\SourceHandler;
use OCA\Integriq\Service\ConfigurationHandlers\SynchronizationHandler;
use OCA\Integriq\Service\ConfigurationService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use PHPUnit\Framework\TestCase;

/**
 * Proves the import writes components in dependency order and refuses a document without components.
 */
class ConfigurationServiceImportOrderTest extends TestCase {

	/**
	 * Component handlers, in the order they were called.
	 *
	 * @var array<int, string>
	 */
	private array $calls = [];

	/**
	 * Build a service whose handlers only record that they were asked to import.
	 *
	 * @return ConfigurationService
	 */
	private function buildService(): ConfigurationService {
		$objects = ObjectServiceMockBuilder::make($this);
		$objects->method('findAll')->willReturn(['results' => [], 'total' => 0]);
		$registers = $this->createMock(RegisterMapper::class);
		$registers->method('findAll')->willReturn([]);
		$schemas = $this->createMock(SchemaMapper::class);
		$schemas->method('findAll')->willReturn([]);

		$handlers = [];
		foreach ([
			'source' => SourceHandler::class,
			'mapping' => MappingHandler::class,
			'rule' => RuleHandler::class,
			'endpoint' => EndpointHandler::class,
			'synchronization' => SynchronizationHandler::class,
			'job' => JobHandler::class,
		] as $type => $class) {
			$handler = $this->createMock($class);
			$handler->method('import')->willReturnCallback(
				function (array $data) use ($type) {
					$this->calls[] = $type;
					return $this->createMock(\OCP\AppFramework\Db\Entity::class);
				}
			);
			$handlers[$type] = $handler;
		}

		return new ConfigurationService(
			$objects,
			$registers,
			$schemas,
			$handlers['endpoint'],
			$handlers['synchronization'],
			$handlers['mapping'],
			$handlers['job'],
			$handlers['source'],
			$handlers['rule'],
			null,
		);
	}//end buildService()

	/**
	 * Sources are written before endpoints and endpoints before synchronizations, whatever the document order.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md#scenario-import-follows-dependency-order
	 */
	public function testImportWritesComponentsInDependencyOrder(): void {
		$service = $this->buildService();

		$service->importConfiguration([
			'components' => [
				'jobs' => ['j' => ['name' => 'j']],
				'synchronizations' => ['s' => ['name' => 's']],
				'endpoints' => ['e' => ['name' => 'e']],
				'rules' => ['r' => ['name' => 'r']],
				'mappings' => ['m' => ['name' => 'm']],
				'sources' => ['so' => ['name' => 'so']],
			],
		]);

		$this->assertSame(['source', 'mapping', 'rule', 'endpoint', 'synchronization', 'job'], $this->calls);
	}//end testImportWritesComponentsInDependencyOrder()

	/**
	 * A document without components is refused and nothing is written.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md#scenario-missing-components-key-is-rejected
	 */
	public function testImportWithoutComponentsIsRefusedAndWritesNothing(): void {
		$service = $this->buildService();

		try {
			$service->importConfiguration(['info' => ['title' => 'x']]);
			$this->fail('A document without components must be refused.');
		} catch (InvalidArgumentException $e) {
			$this->assertSame('OAS must contain a components property', $e->getMessage());
		}

		$this->assertSame([], $this->calls);
	}//end testImportWithoutComponentsIsRefusedAndWritesNothing()
}//end class

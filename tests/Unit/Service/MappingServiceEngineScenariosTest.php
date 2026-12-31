<?php

/**
 * The local mapping engine scenarios of mapping-and-search: dot-path copy, list mode and a failing template.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/mapping-and-search/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\SynchronizationContractService;
use OCA\Integriq\Tests\Support\OpenRegisterMappingEngine;
use OCA\OpenRegister\Service\FileService;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use PHPUnit\Framework\TestCase;

/**
 * Each test asserts the Then of one scenario through the real mapping engine
 * (skipped when no OpenRegister checkout is available, like the golden test).
 */
class MappingServiceEngineScenariosTest extends TestCase {

	/**
	 * A mapping array with every field set, so the engine's defaults do not matter.
	 *
	 * @param array $mapping The key => source path or template pairs.
	 *
	 * @return array
	 */
	private function mapping(array $mapping): array {
		return ['name' => 'scenario', 'mapping' => $mapping, 'passThrough' => false, 'unset' => [], 'cast' => []];
	}//end mapping()

	/**
	 * The mapping service on the real engine.
	 *
	 * @return MappingService
	 */
	private function service(): MappingService {
		return OpenRegisterMappingEngine::mappingService(
			$this,
			$this->createMock(originalClassName: CallService::class),
			$this->createMock(originalClassName: FileService::class),
			$this->createMock(originalClassName: ObjectService::class),
			$this->createMock(originalClassName: OrObjectService::class),
			$this->createMock(originalClassName: SynchronizationContractService::class),
		);
	}//end service()

	/**
	 * A value that is an existing input path is copied as it is, even when the copied text looks like a template.
	 * A value that is not an input path is rendered.
	 *
	 * @spec openspec/specs/mapping-and-search/spec.md#scenario-direct-dot-path-copy-takes-precedence-over-twig
	 *
	 * @return void
	 */
	public function testAnInputPathIsCopiedVerbatimAndNotRenderedAsTwig(): void {
		$output = $this->service()->executeMapping(
			$this->mapping(mapping: ['copied' => 'note', 'rendered' => '{{ name }}']),
			input: ['note' => '{{ 1 + 1 }}', 'name' => 'Jan']
		);

		$this->assertSame(expected: '{{ 1 + 1 }}', actual: $output['copied']);
		$this->assertSame(expected: 'Jan', actual: $output['rendered']);
	}//end testAnInputPathIsCopiedVerbatimAndNotRenderedAsTwig()

	/**
	 * In list mode every item is mapped on its own and the list keeps its keys.
	 *
	 * @spec openspec/specs/mapping-and-search/spec.md#scenario-list-mode-maps-each-element
	 *
	 * @return void
	 */
	public function testListModeMapsEachItemAndKeepsItsKey(): void {
		$output = $this->service()->executeMapping(
			$this->mapping(mapping: ['title' => 'naam']),
			input: ['first' => ['naam' => 'A', 'other' => 1], 'second' => ['naam' => 'B']],
			list: true
		);

		$this->assertSame(expected: ['first' => ['title' => 'A'], 'second' => ['title' => 'B']], actual: $output);
	}//end testListModeMapsEachItemAndKeepsItsKey()

	/**
	 * A template that fails to render throws an exception naming the mapping, the key and the failing value.
	 *
	 * @spec openspec/specs/mapping-and-search/spec.md#scenario-twig-render-failure-surfaces-a-contextual-error
	 *
	 * @return void
	 */
	public function testAFailingTemplateNamesTheMappingTheKeyAndTheValue(): void {
		try {
			$this->service()->executeMapping(mapping: $this->mapping(mapping: ['bad' => '{{ naam | nosuchfilter }}']), input: ['naam' => 'Jan']);
			$this->fail(message: 'A template with an unknown filter must throw.');
		} catch (\Exception $exception) {
			$this->assertStringContainsString(needle: 'mapping: scenario', haystack: $exception->getMessage());
			$this->assertStringContainsString(needle: 'key: bad', haystack: $exception->getMessage());
			$this->assertStringContainsString(needle: 'value: {{ naam | nosuchfilter }}', haystack: $exception->getMessage());
		}
	}//end testAFailingTemplateNamesTheMappingTheKeyAndTheValue()
}//end class

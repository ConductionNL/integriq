<?php

/**
 * The `uuidFor()` mapping function: one name, one uuid, on every run.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Twig
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-12-12-connectors-course-marketplace/specs/course-marketplace-connectors/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Twig;

use OCA\Integriq\Service\CallService;
use OCA\Integriq\Tests\Support\OpenRegisterMappingEngine;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\SourceMappingService;
use OCA\Integriq\Service\SynchronizationContractService;
use OCA\Integriq\Twig\MappingRuntime;
use OCA\OpenRegister\Service\FileService;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use PHPUnit\Framework\TestCase;
use Twig\Loader\ArrayLoader;

/**
 * Covers $this->runtime()->uuidFor() and its registration as a mapping function.
 */
final class MappingRuntimeUuidForTest extends TestCase {

	/**
	 * The runtime with inert collaborators: uuidFor() uses none of them.
	 *
	 * @return MappingRuntime The runtime.
	 */
	private function runtime(): MappingRuntime {
		return new MappingRuntime(
			$this->createMock(MappingService::class),
			$this->createMock(CallService::class),
			$this->createMock(FileService::class),
			$this->createMock(SourceMappingService::class),
			$this->createMock(SynchronizationContractService::class),
		);
	}//end runtime()

	/**
	 * The same name gives the same uuid, another name another one, and the value is a UUID v5.
	 *
	 * @return void
	 */
	public function testOneNameGivesOneStableVersion5Uuid(): void {
		$first = $this->runtime()->uuidFor(name: 'course-marketplace:go1:course:1830612');
		$again = $this->runtime()->uuidFor(name: 'course-marketplace:go1:course:1830612');
		$other = $this->runtime()->uuidFor(name: 'course-marketplace:go1:lesson:1830612');

		$this->assertSame($first, $again);
		$this->assertNotSame($first, $other);
		$this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $first);

		// Pinned, so a changed namespace cannot slip through: every object a set
		// already wrote would otherwise be written again under a new id.
		$this->assertSame('ae04735e-3ed2-5319-9e1b-6fdf977c3271', $first);
	}//end testOneNameGivesOneStableVersion5Uuid()

	/**
	 * An empty name is refused rather than answered with the namespace's one shared uuid.
	 *
	 * @return void
	 */
	public function testAnEmptyNameIsRefused(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->runtime()->uuidFor(name: '  ');
	}//end testAnEmptyNameIsRefused()

	/**
	 * A mapping reaches it by name.
	 *
	 * @return void
	 */
	public function testAMappingCallsItByName(): void {
		$service = OpenRegisterMappingEngine::mappingService(
			$this,
			$this->createMock(CallService::class),
			$this->createMock(FileService::class),
			$this->createMock(ObjectService::class),
			$this->createMock(ORObjectService::class),
			$this->createMock(SynchronizationContractService::class),
		);

		$mapped = $service->executeMapping(
			mapping: ['mapping' => ['id' => "{{ uuidFor('course-marketplace:go1:course:' ~ id) }}"]],
			input: ['id' => 1830612]
		);

		$this->assertSame($this->runtime()->uuidFor(name: 'course-marketplace:go1:course:1830612'), $mapped['id']);
	}//end testAMappingCallsItByName()
	/**
	 * RFC 4122 version-5 vectors under a named or given namespace, computed with Python's `uuid.uuid5`.
	 *
	 * @return array<string, array{0: string, 1: string|null, 2: string}>
	 */
	public static function namespaceVectors(): array {
		return [
			'dns, the Python documentation vector' => ['python.org', 'dns', '886313e1-3b8a-5372-9b90-0c9aee199e5d'],
			'url'                                  => ['https://example.org/a', 'url', '77980eae-c343-5b01-9823-eb6ac1da021f'],
			'url, upper case'                      => ['jira:case:10042', 'URL', 'e0648e62-14a9-5af4-9406-935d702d4cdf'],
			'a namespace uuid'                     => ['naam', '12345678-1234-5678-1234-567812345678', 'cdf7c3fd-273b-54dd-83aa-68778ebfb8ce'],
			'empty is integriq\'s own'             => ['course-marketplace:go1:course:1830612', '', 'ae04735e-3ed2-5319-9e1b-6fdf977c3271'],
			'null is integriq\'s own'              => ['course-marketplace:go1:course:1830612', null, 'ae04735e-3ed2-5319-9e1b-6fdf977c3271'],
		];
	}//end namespaceVectors()

	/**
	 * A name under a chosen namespace gives the RFC 4122 uuid.
	 *
	 * @param string      $name      The name.
	 * @param string|null $namespace The namespace.
	 * @param string      $expected  The uuid Python gives.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/flow-sync-steps/spec.md#scenario-without-a-namespace-the-id-is-unchanged
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('namespaceVectors')]
	public function testANamespaceGivesTheRfcUuid(string $name, ?string $namespace, string $expected): void {
		$this->assertSame($expected, $this->runtime()->uuidFor(name: $name, namespace: $namespace));
	}//end testANamespaceGivesTheRfcUuid()

	/**
	 * A namespace that is neither a uuid nor a named one is refused rather than hashed.
	 *
	 * @return void
	 */
	public function testAnUnknownNamespaceIsRefused(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('"oid"');
		$this->runtime()->uuidFor(name: 'x', namespace: 'oid');
	}//end testAnUnknownNamespaceIsRefused()

	/**
	 * A mapping passes the namespace as the second argument.
	 *
	 * @return void
	 */
	public function testAMappingPassesTheNamespace(): void {
		$service = OpenRegisterMappingEngine::mappingService($this);
		$mapped  = $service->executeMapping(
			mapping: ['mapping' => ['id' => "{{ uuidFor('jira:case:' ~ id, 'url') }}"]],
			input: ['id' => 10042]
		);

		$this->assertSame('e0648e62-14a9-5af4-9406-935d702d4cdf', $mapped['id']);
	}//end testAMappingPassesTheNamespace()
}//end class

<?php

/**
 * A flow's apply-mapping step runs the mapping as it is stored now.
 *
 * The step hands the mapping's reference to the real MappingService, which
 * reads the mapping from OpenRegister on every call. So an administrator's
 * edit of a shared mapping reaches the next flow run without anything else
 * changing, the same way the synchronization's next run picks it up.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/mapping-and-search/spec.md#scenario-a-synchronization-and-a-flow-share-a-mapping
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Flow;

use OCA\Integriq\Flow\ApplyMappingNode;
use OCA\Integriq\Flow\FlowOwner;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\Mapping as OrMapping;
use OCA\OpenRegister\Service\Flow\FlowNodeCall;
use OCA\OpenRegister\Service\MappingServiceInterface as OrMappingEngine;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The apply-mapping step after a mapping edit.
 */
class ApplyMappingNodeEditedMappingTest extends TestCase {

	/**
	 * The stored mapping definition OpenRegister answers.
	 *
	 * @var array<string, mixed>
	 */
	private array $stored = [];

	/**
	 * A renamed output field reaches the next flow run.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/mapping-and-search/spec.md#scenario-a-synchronization-and-a-flow-share-a-mapping
	 */
	public function testTheNextFlowRunWritesTheRenamedField(): void {
		$objects = ObjectServiceMockBuilder::make($this);
		$objects->method('find')->willReturnCallback(
			fn (...$args) => ObjectServiceMockBuilder::objectEntity($this, $this->stored, 'shared-mapping')
		);

		// Like OpenRegister's engine for a plain rename: each output key reads its input key.
		$engine = $this->createMock(OrMappingEngine::class);
		$engine->method('executeMapping')->willReturnCallback(
			static function (OrMapping $mapping, array $input): array {
				$output = [];
				foreach ($mapping->getMapping() as $outputKey => $inputKey) {
					$output[$outputKey] = ($input[$inputKey] ?? null);
				}

				return $output;
			}
		);

		$node = $this->node(mappingService: new MappingService(orObjectService: $objects, engine: $engine));
		$call = static fn (): FlowNodeCall => new FlowNodeCall(
			[['json' => ['naam' => 'De Vries']]],
			['mapping' => 'shared-mapping'],
			['triggeredBy' => 'alice', 'stepId' => 'step-map']
		);

		$this->stored = ['name' => 'Shared', 'mapping' => ['name' => 'naam']];
		$first = $node->execute($call());
		$this->stored = ['name' => 'Shared', 'mapping' => ['fullName' => 'naam']];
		$second = $node->execute($call());

		$this->assertSame(expected: ['name' => 'De Vries'], actual: $first[0]['json']);
		$this->assertSame(expected: ['fullName' => 'De Vries'], actual: $second[0]['json'], message: 'The next run writes the new field name');
	}//end testTheNextFlowRunWritesTheRenamedField()

	/**
	 * The node, with an owner that resolves.
	 *
	 * @param MappingService $mappingService The mapping service.
	 *
	 * @return ApplyMappingNode
	 */
	private function node(MappingService $mappingService): ApplyMappingNode {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('get')->willReturn($this->createMock(IUser::class));

		return new ApplyMappingNode(
			mappingService: $mappingService,
			flowOwner: new FlowOwner(
				userManager: $userManager,
				userSession: $this->createMock(IUserSession::class),
				l10n: $l10n
			),
			l10n: $l10n,
			urlGenerator: $this->createMock(IURLGenerator::class),
			logger: $this->createMock(LoggerInterface::class)
		);
	}//end node()
}//end class

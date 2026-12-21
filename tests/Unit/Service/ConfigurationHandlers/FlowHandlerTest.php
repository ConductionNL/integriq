<?php

/**
 * FlowHandler: a configuration export carries the flows that drive its synchronizations, and an import restores them.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\ConfigurationHandlers
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/source-sync-generics/specs/configuration-export-import/spec.md#requirement-a-configuration-export-carries-its-flows-req-cei-flows
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\ConfigurationHandlers;

use InvalidArgumentException;
use OCA\Integriq\Command\Integration\ConfigurationDirectoryCodec;
use OCA\Integriq\Service\ConfigurationHandlers\FlowHandler;
use OCA\Integriq\Service\Security\SensitiveFieldRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * @covers \OCA\Integriq\Service\ConfigurationHandlers\FlowHandler
 */
class FlowHandlerTest extends TestCase {

	/**
	 * A stand-in for OpenRegister's flow service: a store of flows with findAll and save.
	 *
	 * @param list<array<string, mixed>> $flows The stored flows.
	 *
	 * @return object
	 */
	private function flowStore(array $flows): object {
		return new class($flows) {
			/** @var list<array<string, mixed>> */
			public array $saved = [];

			/**
			 * @param list<array<string, mixed>> $flows The stored flows.
			 */
			public function __construct(public array $flows) {
			}

			/**
			 * @param string|null $app             Unused.
			 * @param string|null $applicationSlug Unused.
			 * @param bool|null   $enabled         Unused.
			 * @param int         $limit           The page size.
			 * @param int         $offset          The offset.
			 *
			 * @return list<object>
			 */
			public function findAll(?string $app = null, ?string $applicationSlug = null, ?bool $enabled = null, int $limit = 100, int $offset = 0): array {
				return array_map(
					static fn (array $flow): object => new class($flow) {
						/**
						 * @param array<string, mixed> $flow The flow.
						 */
						public function __construct(private array $flow) {
						}

						/**
						 * @return array<string, mixed>
						 */
						public function jsonSerialize(): array {
							return $this->flow;
						}
					},
					array_slice($this->flows, $offset, $limit)
				);
			}

			/**
			 * @param array<string, mixed> $data The fields.
			 * @param string|null          $uuid The flow to update.
			 *
			 * @return array<string, mixed>
			 */
			public function save(array $data, ?string $uuid = null): array {
				if (($data['name'] ?? '') === 'refused') {
					throw new RuntimeException('published version is immutable');
				}

				$uuid = ($uuid ?? 'new-' . count($this->saved));
				$this->saved[] = ['uuid' => $uuid, 'data' => $data];
				return ['uuid' => $uuid] + $data;
			}
		};
	}//end flowStore()

	/**
	 * A handler on a container that answers the given flow service, or nothing.
	 *
	 * @param object|null $flows The flow service.
	 *
	 * @return FlowHandler
	 */
	private function handler(?object $flows): FlowHandler {
		$container = $this->createMock(ContainerInterface::class);
		if ($flows === null) {
			$container->method('get')->willThrowException(new RuntimeException('no openregister'));
		} else {
			$container->method('get')->with(FlowHandler::FLOW_SERVICE_CLASS)->willReturn($flows);
		}

		return new FlowHandler(container: $container);
	}//end handler()

	/**
	 * The flows of the demo instance.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function storedFlows(): array {
		return [
			[
				'uuid' => 'f-1',
				'name' => 'Issues poll',
				'app' => 'integriq',
				'enabled' => true,
				'owner' => 'admin',
				'organisation' => 'org-1',
				'lastRunStatus' => 'completed',
				'trigger' => 'timer',
				'cron' => '*/10 * * * *',
				'nodes' => [
					['id' => 'trigger', 'type' => 'openregister.trigger-timer', 'config' => []],
					['id' => 'fetch', 'type' => 'integriq.source-paginate', 'config' => ['synchronization' => 'sync-uuid-1']],
					['id' => 'map', 'type' => 'integriq.apply-mapping', 'config' => ['mapping' => 'map-uuid-1', 'source' => 'unknown-uuid']],
				],
				'edges' => [['from' => 'trigger', 'to' => 'fetch'], ['from' => 'fetch', 'to' => 'map']],
			],
			[
				'uuid' => 'f-2',
				'name' => 'Unrelated',
				'app' => 'integriq',
				'nodes' => [['id' => 'fetch', 'type' => 'integriq.source-paginate', 'config' => ['synchronization' => 'other-sync']]],
			],
		];
	}//end storedFlows()

	/**
	 * Only the flows that reference the configuration are exported, by slug, with references as slugs and no instance state.
	 *
	 * @return void
	 */
	public function testExportCarriesTheConfigurationsFlowsOnly(): void {
		$exported = $this->handler(flows: $this->flowStore(flows: $this->storedFlows()))->export(
			idToSlug: ['synchronization' => ['sync-uuid-1' => 'jira-issues'], 'mapping' => ['map-uuid-1' => 'jira-issue-to-case']]
		);

		$this->assertSame(['issues-poll'], array_keys($exported));
		$flow = $exported['issues-poll'];
		$this->assertSame('jira-issues', $flow['nodes'][1]['config']['synchronization']);
		$this->assertSame('jira-issue-to-case', $flow['nodes'][2]['config']['mapping']);
		$this->assertSame('unknown-uuid', $flow['nodes'][2]['config']['source']);
		foreach (['uuid', 'owner', 'organisation', 'lastRunStatus'] as $field) {
			$this->assertArrayNotHasKey($field, $flow);
		}

		$this->assertSame('*/10 * * * *', $flow['cron']);
	}//end testExportCarriesTheConfigurationsFlowsOnly()

	/**
	 * A configuration referenced by slug in the flow belongs too.
	 *
	 * @return void
	 */
	public function testAFlowNamingASlugBelongs(): void {
		$handler = $this->handler(flows: null);
		$flow = ['nodes' => [['config' => ['synchronization' => 'jira-issues']]]];

		$this->assertTrue($handler->belongsTo(flow: $flow, idToSlug: ['synchronization' => ['sync-uuid-1' => 'jira-issues']]));
		$this->assertFalse($handler->belongsTo(flow: $flow, idToSlug: ['mapping' => ['jira-issues' => 'x']]));
		$this->assertFalse($handler->belongsTo(flow: ['nodes' => [['config' => ['synchronization' => ['nested']]]]], idToSlug: ['synchronization' => ['a' => 'b']]));
	}//end testAFlowNamingASlugBelongs()

	/**
	 * Export through the directory codec and import into another instance: a new flow is created disabled with ids resolved;
	 * an existing one (same app and name) is updated in place and keeps its enabled state.
	 *
	 * @return void
	 */
	public function testARoundTripThroughTheDirectoryFormat(): void {
		$exported = $this->handler(flows: $this->flowStore(flows: $this->storedFlows()))->export(
			idToSlug: ['synchronization' => ['sync-uuid-1' => 'jira-issues'], 'mapping' => ['map-uuid-1' => 'jira-issue-to-case']]
		);

		$codec = new ConfigurationDirectoryCodec(sensitiveFields: new SensitiveFieldRegistry());
		$split = $codec->split(document: ['components' => ['flows' => $exported]], configuration: 'jira');
		$this->assertArrayHasKey('flows/issues-poll.json', $split['files']);
		$joined = $codec->join(files: $split['files']);

		$slugToId = ['synchronization' => ['jira-issues' => 'sync-uuid-9'], 'mapping' => ['jira-issue-to-case' => 'map-uuid-9']];

		$fresh = $this->flowStore(flows: []);
		$this->assertSame(['issues-poll' => 'new-0'], $this->handler(flows: $fresh)->import(definitions: $joined['components']['flows'], slugToId: $slugToId));
		$created = $fresh->saved[0];
		$this->assertFalse($created['data']['enabled']);
		$this->assertSame('sync-uuid-9', $created['data']['nodes'][1]['config']['synchronization']);
		$this->assertSame('map-uuid-9', $created['data']['nodes'][2]['config']['mapping']);
		$this->assertArrayNotHasKey('slug', $created['data']);

		$existing = $this->flowStore(flows: [['uuid' => 'f-7', 'name' => 'ISSUES POLL', 'app' => 'integriq', 'enabled' => true]]);
		$this->handler(flows: $existing)->import(definitions: $joined['components']['flows'], slugToId: $slugToId);
		$this->assertSame('f-7', $existing->saved[0]['uuid']);
		$this->assertArrayNotHasKey('enabled', $existing->saved[0]['data']);
	}//end testARoundTripThroughTheDirectoryFormat()

	/**
	 * Without OpenRegister nothing is exported, and an import that carries flows fails loudly; a refused flow names itself.
	 *
	 * @return void
	 */
	public function testWithoutTheEngineAndOnARefusal(): void {
		$this->assertSame([], $this->handler(flows: null)->export(idToSlug: ['synchronization' => ['a' => 'b']]));
		$this->assertSame([], $this->handler(flows: null)->import(definitions: [], slugToId: []));

		try {
			$this->handler(flows: null)->import(definitions: ['x' => ['name' => 'x']], slugToId: []);
			$this->fail('An import with flows needs the engine.');
		} catch (InvalidArgumentException $exception) {
			$this->assertStringContainsString('flow engine is not available', $exception->getMessage());
		}

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Flow "refused" could not be imported: published version is immutable');
		$this->handler(flows: $this->flowStore(flows: []))->import(definitions: ['refused' => ['name' => 'refused']], slugToId: []);
	}//end testWithoutTheEngineAndOnARefusal()
}//end class

<?php

/**
 * FlowHandler: a configuration export carries its member flows through OpenRegister's flow portability, and an import restores them.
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
 * @spec openspec/changes/portable-flows/specs/configuration-export-import/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\ConfigurationHandlers;

use InvalidArgumentException;
use OCA\Integriq\Command\Integration\ConfigurationDirectoryCodec;
use OCA\Integriq\Service\ConfigurationHandlers\FlowHandler;
use OCA\Integriq\Service\Security\SensitiveFieldRegistry;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

#[CoversClass(\OCA\Integriq\Service\ConfigurationHandlers\FlowHandler::class)]
class FlowHandlerTest extends TestCase {

	/**
	 * A stand-in for OpenRegister's FlowPortability: export by configuration, preview and import with a recorded call.
	 *
	 * @param list<array<string, mixed>> $members The portable flows the configuration has.
	 *
	 * @return object
	 */
	private function portability(array $members): object {
		return new class($members) {
			/** @var list<array{0: string, 1: mixed}> */
			public array $calls = [];

			/**
			 * @param list<array<string, mixed>> $members The member flows.
			 */
			public function __construct(public array $members) {
			}

			/**
			 * @param list<string> $uuids         The named flows.
			 * @param string|null  $configuration The configuration.
			 *
			 * @return array<string, mixed>
			 */
			public function export(array $uuids, ?string $configuration=null): array {
				$this->calls[] = ['export', $configuration];
				return ['type' => 'openregister.flows', 'flows' => array_values(array_filter(
					$this->members,
					static fn (array $flow): bool => ($flow['configuration'] ?? null) === $configuration
				))];
			}

			/**
			 * @param mixed $document The document.
			 *
			 * @return array<string, mixed>
			 */
			public function preview(mixed $document): array {
				$this->calls[] = ['preview', $document];
				return $this->report(document: $document, action: 'create');
			}

			/**
			 * @param mixed $document The document.
			 *
			 * @return array<string, mixed>
			 */
			public function import(mixed $document): array {
				$this->calls[] = ['import', $document];
				return $this->report(document: $document, action: 'update');
			}

			/**
			 * @param array<string, mixed> $document The document.
			 * @param string               $action   The action every flow gets.
			 *
			 * @return array<string, mixed>
			 */
			private function report(array $document, string $action): array {
				$flows = [];
				foreach ($document['flows'] as $index => $flow) {
					$flows[] = ['index' => $index, 'name' => $flow['name'], 'slug' => $flow['slug'], 'action' => $action, 'draft' => 'new', 'draftVersion' => 2];
				}

				return ['flows' => $flows, 'summary' => []];
			}
		};
	}//end portability()

	/**
	 * A handler on a container that answers the given portability, or nothing.
	 *
	 * @param object|null $portability The portability double.
	 *
	 * @return FlowHandler
	 */
	private function handler(?object $portability, ?string $uid=null): FlowHandler {
		$container = $this->createMock(ContainerInterface::class);
		if ($portability === null) {
			$container->method('get')->willThrowException(new RuntimeException('no openregister'));
		} else {
			$container->method('get')->with(FlowHandler::PORTABILITY_CLASS)->willReturn($portability);
		}

		$session = null;
		if ($uid !== null) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
			$session = $this->createMock(IUserSession::class);
			$session->method('getUser')->willReturn($user);
		}

		return new FlowHandler(container: $container, userSession: $session);
	}//end handler()

	/**
	 * The member flows of configuration `jira`, plus one of another configuration.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function members(): array {
		return [
			[
				'uuid' => 'f-1',
				'slug' => 'issues-poll',
				'app' => 'integriq',
				'configuration' => 'jira',
				'name' => 'Issues poll',
				'nodes' => [
					['id' => 't', 'type' => 'openregister.trigger-schedule', 'config' => []],
					['id' => 's', 'type' => 'integriq.synchronization-run', 'config' => ['synchronization' => 'sync-uuid-1']],
					['id' => 'm', 'type' => 'integriq.mapping', 'config' => ['mapping' => 'map-uuid-1', 'source' => 'unknown']],
				],
				'edges' => [],
			],
			['uuid' => 'f-2', 'slug' => 'other', 'app' => 'integriq', 'configuration' => 'github', 'name' => 'Other', 'nodes' => []],
		];
	}//end members()

	/**
	 * The export asks OpenRegister for the configuration's member flows and writes node references as slugs.
	 *
	 * @return void
	 */
	public function testExportCarriesTheMemberFlowsWithSlugReferences(): void {
		$portability = $this->portability(members: self::members());

		$exported = $this->handler(portability: $portability)->export(
			configurationId: 'jira',
			idToSlug: ['synchronization' => ['sync-uuid-1' => 'jira-issues'], 'mapping' => ['map-uuid-1' => 'jira-issue-to-case']]
		);

		$this->assertSame([['export', 'jira']], $portability->calls);
		$this->assertSame(['issues-poll'], array_keys($exported));
		$this->assertSame('f-1', $exported['issues-poll']['uuid']);
		$this->assertSame('jira', $exported['issues-poll']['configuration']);
		$this->assertSame('jira-issues', $exported['issues-poll']['nodes'][1]['config']['synchronization']);
		$this->assertSame('jira-issue-to-case', $exported['issues-poll']['nodes'][2]['config']['mapping']);
		$this->assertSame('unknown', $exported['issues-poll']['nodes'][2]['config']['source'], 'an unknown reference is kept');
	}//end testExportCarriesTheMemberFlowsWithSlugReferences()

	/**
	 * A round trip through the directory format resolves the references to the importing instance's ids and keeps slug and configuration.
	 *
	 * @return void
	 */
	public function testARoundTripThroughTheDirectoryFormat(): void {
		$exported = $this->handler(portability: $this->portability(members: self::members()))->export(
			configurationId: 'jira',
			idToSlug: ['synchronization' => ['sync-uuid-1' => 'jira-issues'], 'mapping' => ['map-uuid-1' => 'jira-issue-to-case']]
		);

		$codec = new ConfigurationDirectoryCodec(sensitiveFields: new SensitiveFieldRegistry());
		$split = $codec->split(document: ['components' => ['flows' => $exported]], configuration: 'jira');
		$this->assertArrayHasKey('flows/issues-poll.json', $split['files']);
		$joined = $codec->join(files: $split['files']);

		$target = $this->portability(members: []);
		$report = $this->handler(portability: $target)->import(
			definitions: $joined['components']['flows'],
			slugToId: ['synchronization' => ['jira-issues' => 'sync-uuid-9'], 'mapping' => ['jira-issue-to-case' => 'map-uuid-9']]
		);

		[$call, $document] = $target->calls[0];
		$this->assertSame('import', $call);
		$sent = $document['flows'][0];
		$this->assertArrayNotHasKey('uuid', $sent, 'the directory format leaves the uuid out, so the slug identifies the flow');
		$this->assertSame('issues-poll', $sent['slug']);
		$this->assertSame('jira', $sent['configuration']);
		$this->assertSame('sync-uuid-9', $sent['nodes'][1]['config']['synchronization']);
		$this->assertSame('map-uuid-9', $sent['nodes'][2]['config']['mapping']);
		$this->assertSame('update', $report['issues-poll']['action']);
		$this->assertSame(2, $report['issues-poll']['draftVersion']);
	}//end testARoundTripThroughTheDirectoryFormat()

	/**
	 * A flow from an export made before flows had a slug or a configuration takes its key and the document's configuration.
	 *
	 * @return void
	 */
	public function testAnOlderExportTakesItsKeyAsSlugAndTheDocumentsConfiguration(): void {
		$target = $this->portability(members: []);

		$preview = $this->handler(portability: $target)->preview(
			definitions: ['issues-poll' => ['name' => 'Issues poll', 'nodes' => []]],
			slugToId: [],
			configuration: 'jira'
		);

		$sent = $target->calls[0][1]['flows'][0];
		$this->assertSame('issues-poll', $sent['slug']);
		$this->assertSame('jira', $sent['configuration']);
		$this->assertSame('create', $preview['issues-poll']['action']);
	}//end testAnOlderExportTakesItsKeyAsSlugAndTheDocumentsConfiguration()

	/**
	 * An import sets an empty `runAs` on a trigger to the importing administrator and keeps a named one.
	 *
	 * @return void
	 */
	public function testAnImportFillsAnEmptyRunAsWithTheImportingAdministrator(): void {
		$nodes = [
			['id' => 't', 'type' => 'openregister.trigger-webhook', 'config' => ['runAs' => '']],
			['id' => 'p', 'type' => 'openregister.trigger-schedule', 'config' => ['runAs' => 'svc-flows']],
			['id' => 'n', 'type' => 'integriq.mapping', 'config' => []],
		];

		$sent = $this->handler(null, 'admin')->fillRunAs($nodes);

		$this->assertSame(['admin', 'svc-flows'], [$sent[0]['config']['runAs'], $sent[1]['config']['runAs']]);
		$this->assertArrayNotHasKey('runAs', $sent[2]['config']);
	}//end testAnImportFillsAnEmptyRunAsWithTheImportingAdministrator()

	/**
	 * An import through the handler hands OpenRegister the importing administrator as `runAs`, so the flow can be published.
	 *
	 * @spec openspec/changes/flows-run-as-importing-admin/specs/configuration-export-import/spec.md
	 *
	 * @return void
	 */
	public function testAnImportHandsTheFlowToOpenRegisterWithTheImporterAsRunAs(): void {
		$portability = $this->portability([]);
		$nodes       = [['id' => 't', 'type' => 'openregister.trigger-webhook', 'config' => ['runAs' => '']]];
		$this->handler($portability, 'admin')->import(['hook' => ['name' => 'Hook', 'nodes' => $nodes]], []);

		$this->assertSame('admin', $portability->calls[0][1]['flows'][0]['nodes'][0]['config']['runAs']);
	}//end testAnImportHandsTheFlowToOpenRegisterWithTheImporterAsRunAs()

	/**
	 * Without a signed-in user the import leaves `runAs` empty rather than guessing one.
	 *
	 * @return void
	 */
	public function testAnImportWithoutAUserLeavesRunAsEmpty(): void {
		$portability = $this->portability([]);
		$nodes       = [['id' => 't', 'type' => 'openregister.trigger-webhook', 'config' => ['runAs' => '']]];
		$this->handler($portability)->import(['hook' => ['name' => 'Hook', 'nodes' => $nodes]], []);

		$this->assertSame('', $portability->calls[0][1]['flows'][0]['nodes'][0]['config']['runAs']);
	}//end testAnImportWithoutAUserLeavesRunAsEmpty()

	/**
	 * Without OpenRegister nothing is exported or previewed, and an import that carries flows fails loudly.
	 *
	 * @return void
	 */
	public function testWithoutTheEngine(): void {
		$this->assertSame([], $this->handler(portability: null)->export(configurationId: 'jira', idToSlug: []));
		$this->assertSame([], $this->handler(portability: null)->preview(definitions: ['x' => ['name' => 'x']], slugToId: []));
		$this->assertSame([], $this->handler(portability: null)->import(definitions: [], slugToId: []));

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('flow engine is not available');
		$this->handler(portability: null)->import(definitions: ['x' => ['name' => 'x']], slugToId: []);
	}//end testWithoutTheEngine()
}//end class

<?php

/**
 * One CRM read writes the SLA policy, leads and tickets, idempotently.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\JiraTempoSync
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\Tests\Unit\Service\JiraTempoSync;

use OCA\Integriq\Service\JiraTempoSync\CrmSync;
use OCA\Integriq\Service\JiraTempoSync\NoteSink;
use OCA\Integriq\Service\JiraTempoSync\ObjectUpserter;
use OCA\Integriq\Service\JiraTempoSync\PayloadDiff;
use PHPUnit\Framework\TestCase;

/**
 * Synthetic answers in the shape Jira and Tempo give them; no real data.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
class CrmSyncTest extends TestCase {
	/**
	 * Stored objects by uuid, with their register and schema.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $store = [];

	/**
	 * A dry run writes nothing, a real run creates, a second real run changes nothing.
	 *
	 * @return void
	 */
	public function testDryRunThenRealRunThenNoChange(): void {
		$dry = $this->runOnce(dryRun: true);
		self::assertTrue(condition: $dry['written']);
		self::assertSame(expected: [], actual: $this->store);
		self::assertSame(expected: ['created' => 1], actual: $dry['changes']['leads']);

		$real = $this->runOnce(dryRun: false);
		$created = ['created' => 1];
		self::assertSame(expected: ['slaPolicies' => $created, 'leads' => $created, 'tickets' => $created], actual: $real['changes']);
		self::assertSame(expected: '2026-12-20T10:00:00+01:00', actual: $real['cursor']);
		self::assertSame(expected: 1, actual: $real['organisations']);
		self::assertCount(expectedCount: 3, haystack: $this->store);

		$lead = array_values(array_filter($this->store, fn (array $row): bool => $row['schema'] === 'lead'))[0];
		self::assertSame(expected: 'Website', actual: $lead['source']);
		self::assertSame(expected: 'Gemeente X', actual: $lead['submitterOrganisation']);
		self::assertStringNotContainsString(needle: 'NL91ABNA0417164300', haystack: (string)json_encode(value: $this->store));

		$again = $this->runOnce(dryRun: false);
		self::assertSame(
			expected: ['slaPolicies' => ['kept' => 1], 'leads' => ['unchanged' => 1], 'tickets' => ['unchanged' => 1]],
			actual: $again['changes']
		);
	}//end testDryRunThenRealRunThenNoChange()

	/**
	 * An SLA policy an administrator completed is not put back to the draft.
	 *
	 * @return void
	 */
	public function testAnExistingSlaPolicyIsKept(): void {
		$this->runOnce(dryRun: false);
		foreach ($this->store as $uuid => $row) {
			if ($row['schema'] === 'slaPolicy') {
				$this->store[$uuid]['active'] = true;
			}
		}

		$again = $this->runOnce(dryRun: false);

		self::assertSame(expected: ['kept' => 1], actual: $again['changes']['slaPolicies']);
		$policies = array_filter($this->store, fn (array $row): bool => $row['schema'] === 'slaPolicy');
		self::assertSame(expected: [true], actual: array_values(array_column($policies, 'active')));
	}//end testAnExistingSlaPolicyIsKept()

	/**
	 * A failed lookup read writes nothing and keeps the cursor.
	 *
	 * @return void
	 */
	public function testAnIncompleteReadWritesNothing(): void {
		$answers    = self::answers();
		$answers[1] = ['status' => 503, 'body' => [], 'retryAfter' => 30, 'error' => 'unavailable'];

		$read = $this->crmSync(reader: new ScriptedSourceReader(answers: $answers))->sync(
			settings: self::targets(),
			run: ['pipelines' => self::PIPELINES, 'userMap' => [], 'cursor' => '2026-12-01T00:00:00.000+0100', 'dryRun' => false]
		);

		self::assertFalse(condition: $read['written']);
		self::assertSame(expected: '2026-12-01T00:00:00.000+0100', actual: $read['cursor']);
		self::assertSame(expected: [], actual: $this->store);
	}//end testAnIncompleteReadWritesNothing()

	private const PIPELINES = ['sales' => 'pipe-sales', 'service' => 'pipe-service'];

	/**
	 * One run over the recorded answers.
	 *
	 * @param bool $dryRun Whether to only report.
	 *
	 * @return array<string, mixed> The counts.
	 */
	private function runOnce(bool $dryRun): array {
		$sync = $this->crmSync(reader: self::recorded());
		return $sync->sync(settings: self::targets(), run: ['pipelines' => self::PIPELINES, 'userMap' => [], 'cursor' => null, 'dryRun' => $dryRun]);
	}//end runOnce()

	/**
	 * The targets.
	 *
	 * @return array<string, mixed> The settings.
	 */
	private static function targets(): array {
		return [
			'slaPolicies' => ['register' => 'pipelinq', 'schema' => 'slaPolicy'],
			'leads'       => ['register' => 'pipelinq', 'schema' => 'lead'],
			'tickets'     => ['register' => 'pipelinq', 'schema' => 'ticket'],
		];
	}//end targets()

	/**
	 * The sync with an array-backed upserter.
	 *
	 * @param ScriptedSourceReader $reader The reader.
	 *
	 * @return CrmSync The sync.
	 */
	private function crmSync(ScriptedSourceReader $reader): CrmSync {
		$upserter = new class($this->store) implements ObjectUpserter {
			/**
			 * Constructor.
			 *
			 * @param array<string, array<string, mixed>> $store The store, by reference.
			 */
			public function __construct(private array &$store) {
			}//end __construct()

			/**
			 * Upsert into the array.
			 *
			 * @param string               $register The register.
			 * @param string               $schema   The schema.
			 * @param array<string, mixed> $payload  The payload.
			 * @param bool                 $dryRun   Compare only.
			 *
			 * @return string The change.
			 */
			public function upsert(array $target, array $payload): string {
				[$schema, $dryRun] = [(string) $target['schema'], ($target['dryRun'] ?? true) !== false];
				$uuid   = (string)$payload['@self']['id'];
				$fields = $payload + ['schema' => $schema];
				unset($fields['@self']);
				$change = (new PayloadDiff())->change(stored: ($this->store[$uuid] ?? null), fields: $fields);
				if ($dryRun === false && $change !== PayloadDiff::UNCHANGED) {
					$this->store[$uuid] = $fields;
				}

				return $change;
			}//end upsert()
		};
		$notes    = $this->createMock(originalClassName: NoteSink::class);

		return new CrmSync(reader: $reader, upserter: $upserter, notes: $notes);
	}//end crmSync()

	/**
	 * The recorded answers as a reader.
	 *
	 * @return ScriptedSourceReader The reader.
	 */
	private static function recorded(): ScriptedSourceReader {
		return new ScriptedSourceReader(answers: self::answers());
	}//end recorded()

	/**
	 * Changed issues, the lookups and the Tempo accounts, in call order.
	 *
	 * @return list<array{status: int, body: array<string, mixed>, retryAfter: int|null, error: string}> The answers.
	 */
	private static function answers(): array {
		$lead   = [
			'id'     => '1',
			'key'    => 'AQ-10',
			'fields' => [
				'summary'           => 'Synthetische lead',
				'updated'           => '2026-12-20T09:00:00.000+0100',
				'issuetype'         => ['name' => 'Lead'],
				'status'            => ['name' => 'Leads'],
				'customfield_10094' => 'AQ-2',
				'customfield_10028' => ['id' => 11],
				'comment'           => [
					'total'    => 1,
					'comments' => [['created' => '2026-12-20T08:00:00.000+0100', 'body' => 'IBAN NL91ABNA0417164300']],
				],
			],
		];
		$ticket = [
			'id'     => '2',
			'key'    => 'BKISS-3',
			'fields' => [
				'summary'   => 'Synthetische vraag',
				'updated'   => '2026-12-20T10:00:00.000+0100',
				'issuetype' => ['name' => 'Klantvraag'],
				'status'    => ['name' => 'Actief'],
			],
		];
		$epic   = ['key' => 'AQ-2', 'fields' => ['summary' => 'Website', 'issuetype' => ['name' => 'Sales Kanaal']]];

		return [
			ScriptedSourceReader::ok(body: ['issues' => [$lead, $ticket], 'isLast' => true]),
			ScriptedSourceReader::ok(body: ['issues' => [$epic], 'isLast' => true]),
			ScriptedSourceReader::ok(body: ['results' => [['id' => 11, 'customer' => ['key' => 'GEMX', 'name' => 'Gemeente X']]]]),
		];
	}//end answers()
}//end class

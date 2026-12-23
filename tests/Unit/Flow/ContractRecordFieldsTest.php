<?php

/**
 * Tests for ContractRecordFields.
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Flow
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

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Flow;

use OCA\Integriq\Flow\ContractRecordFields;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

/**
 * A contract records the last error of a failed or refused item, and the note and field hashes of a written one.
 *
 * @spec openspec/changes/source-sync-generics/specs/flow-sync-steps/spec.md#requirement-a-contract-records-the-last-error-and-a-field-merge-base-req-fss-005
 */
class ContractRecordFieldsTest extends TestCase {
	private const SETTINGS = ['reference' => 'sync-1', 'now' => '2026-12-23T02:00:00+00:00', 'notePosition' => '', 'fieldHashesPosition' => ''];

	/**
	 * The fields under test, with an IL10N that fills in its parameters.
	 *
	 * @return ContractRecordFields
	 */
	private function fields(): ContractRecordFields {
		$l10n = $this->createMock(originalClassName: IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $text, array $parameters=[]): string => vsprintf(str_replace('%1$s', '%s', $text), $parameters)
		);
		return new ContractRecordFields(l10n: $l10n);
	}//end fields()

	/**
	 * A failed write records its message, the identity and the target id, and no hashes.
	 *
	 * @return void
	 */
	public function testErrorPayloadOfFailedWrite(): void {
		$decision = ['contractUuid' => ' c-1 ', 'originId' => 'JIRA-7', 'targetId' => ' t-9 '];
		$json     = ['__error' => ['message' => ' 500 from target ']];
		$payload  = $this->fields()->errorPayload(decision: $decision, json: $json, outcome: 'update', settings: self::SETTINGS);
		self::assertSame(
			expected: [
				'uuid' => 'c-1',
				'synchronizationId' => 'sync-1',
				'originId' => 'JIRA-7',
				'lastError' => '500 from target',
				'lastErrorAt' => self::SETTINGS['now'],
				'sourceLastChecked' => self::SETTINGS['now'],
				'targetId' => 't-9',
			],
			actual: $payload
		);
	}//end testErrorPayloadOfFailedWrite()

	/**
	 * Fallback messages, refusals, long messages cut at 1000 characters, and the cases with nothing to record.
	 *
	 * @return void
	 */
	public function testErrorPayloadMessagesAndNothingToRecord(): void {
		$fields   = $this->fields();
		$decision = ['contractUuid' => 'c-1'];
		$message  = static function (array $json) use ($fields, $decision): ?string {
			$payload = $fields->errorPayload(decision: $decision, json: $json, outcome: 'create', settings: self::SETTINGS);
			return ($payload['lastError'] ?? null);
		};

		self::assertSame(expected: 'The write failed without a message.', actual: $message(['__error' => ['message' => '  ']]));
		self::assertSame(expected: 'Rejected: no project key', actual: $message(['_rejected' => ['reason' => 'no project key']]));
		self::assertSame(expected: 'Rejected without a reason.', actual: $message(['_rejected' => ['reason' => '']]));
		self::assertSame(expected: 1000, actual: mb_strlen((string) $message(['__error' => ['message' => str_repeat('é', 1200)]])));
		$refused = (array) $fields->errorPayload(decision: $decision, json: ['_rejected' => 'x'], outcome: 'create', settings: self::SETTINGS);
		self::assertArrayNotHasKey(key: 'targetId', array: $refused);

		self::assertNull(actual: $fields->errorPayload(decision: $decision, json: ['title' => 'ok'], outcome: 'create', settings: self::SETTINGS));
		$skipped = $fields->errorPayload(decision: $decision, json: ['__error' => ['message' => 'x']], outcome: 'skip', settings: self::SETTINGS);
		self::assertNull(actual: $skipped);
		$noContract = $fields->errorPayload(decision: [], json: ['__error' => ['message' => 'x']], outcome: 'create', settings: self::SETTINGS);
		self::assertNull(actual: $noContract);
	}//end testErrorPayloadMessagesAndNothingToRecord()

	/**
	 * A written contract clears its error and carries the decision's note and the merge step's field hashes.
	 *
	 * @return void
	 */
	public function testExtrasFromDecisionAndMerge(): void {
		$json   = ['_merge' => ['fieldHashes' => ['title' => 'h1']]];
		$extras = $this->fields()->extras(decision: ['note' => ' imported ', 'fieldHashes' => ['title' => 'old']], json: $json, settings: self::SETTINGS);
		self::assertSame(expected: ['lastError' => null, 'lastErrorAt' => null, 'note' => 'imported', 'fieldHashes' => ['title' => 'h1']], actual: $extras);
	}//end testExtrasFromDecisionAndMerge()

	/**
	 * Configured positions win; without merge hashes the decision's stored base is kept; blank notes are left out.
	 *
	 * @return void
	 */
	public function testExtrasFromConfiguredPositions(): void {
		$fields   = $this->fields();
		$settings = ['notePosition' => 'meta.note', 'fieldHashesPosition' => 'meta.hashes'] + self::SETTINGS;
		$json     = ['meta' => ['note' => 'from item', 'hashes' => ['a' => '1']], '_merge' => ['fieldHashes' => ['b' => '2']]];
		self::assertSame(
			expected: ['lastError' => null, 'lastErrorAt' => null, 'note' => 'from item', 'fieldHashes' => ['a' => '1']],
			actual: $fields->extras(decision: ['note' => 'decision note'], json: $json, settings: $settings)
		);
		self::assertSame(
			expected: ['lastError' => null, 'lastErrorAt' => null, 'fieldHashes' => ['title' => 'base']],
			actual: $fields->extras(decision: ['note' => '  ', 'fieldHashes' => ['title' => 'base']], json: [], settings: self::SETTINGS)
		);
		self::assertSame(
			expected: ['lastError' => null, 'lastErrorAt' => null],
			actual: $fields->extras(decision: [], json: ['meta' => ['note' => ['not', 'scalar']]], settings: $settings)
		);
	}//end testExtrasFromConfiguredPositions()
}//end class

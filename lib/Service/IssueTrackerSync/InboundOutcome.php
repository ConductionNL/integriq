<?php

/**
 * What one inbound tracker event did to its case.
 *
 * @category Service
 * @package  OCA\Integriq\Service\IssueTrackerSync
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\IssueTrackerSync;

/**
 * The result of applying one inbound event: what happened, to which case, and the logins no user
 * maps. The run log of REQ-ITS-009 counts these.
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
 */
final class InboundOutcome {
	public const CREATED      = 'created';
	public const UPDATED      = 'updated';
	public const OUT_OF_SCOPE = 'out-of-scope';
	public const SKIPPED      = 'skipped';
	public const PLANNED      = 'planned';
	public const NOTED        = 'noted';
	public const DUPLICATE    = 'duplicate';

	/**
	 * One of the constants.
	 *
	 * @var string
	 */
	public readonly string $result;

	/**
	 * Why, for the log.
	 *
	 * @var string
	 */
	public readonly string $reason;

	/**
	 * The case written, if any.
	 *
	 * @var string|null
	 */
	public readonly ?string $caseId;

	/**
	 * fields.
	 *
	 * @var array
	 */
	public readonly array $fields;

	/**
	 * Logins no user maps.
	 *
	 * @var list<string>
	 */
	public readonly array $unmapped;

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed> $values The fields, keyed by property name; a missing one takes its default.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	public function __construct(array $values) {
		$this->result = (string) ($values['result'] ?? '');
		$this->reason = (string) ($values['reason'] ?? '');
		$caseId = null;
		if (is_string($values['caseId'] ?? null) === true) {
			$caseId = $values['caseId'];
		}

		$this->caseId = $caseId;
		$this->fields = (array) ($values['fields'] ?? []);
		$this->unmapped = (array) ($values['unmapped'] ?? []);
	}//end __construct()
}//end class

<?php

/**
 * Integriq TrainingCompanyLookupRequested Event.
 *
 * ADR-041 typed command for sibling apps: "is this company a recognised
 * training company (leerbedrijf)?". A consumer such as learniq names the
 * source (`sbb`) and a KVK number or an erkenningsnummer, dispatches the
 * event and reads the answer or the refusal off the same instance.
 *
 * Request: `source` (string, `sbb`), `number` (string).
 * Answer: `found` (bool), `erkenningNumber` (?string), `endDate` (?string, Y-m-d).
 * Refusal: `code`, `reason`.
 *
 * @category Event
 * @package  OCA\Integriq\Event
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-28-sources-sbb-training-company-lookup/specs/training-company-lookup/spec.md#requirement-a-sibling-app-asks-whether-a-company-is-a-recognised-training-company-req-tcl-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Event;

use OCP\EventDispatcher\Event;

/**
 * Typed cross-app question: "look this company up in a training company source".
 *
 * @spec openspec/changes/archive/2026-11-28-sources-sbb-training-company-lookup/specs/training-company-lookup/spec.md#requirement-a-sibling-app-asks-whether-a-company-is-a-recognised-training-company-req-tcl-001
 */
class TrainingCompanyLookupRequestedEvent extends Event {

	use CommandAnswer;

	/**
	 * The source asked, such as `sbb`.
	 *
	 * @var string
	 */
	private readonly string $source;

	/**
	 * The KVK number or erkenningsnummer asked for, trimmed.
	 *
	 * @var string
	 */
	private readonly string $number;

	/**
	 * Constructor: the request is read once into its source and number.
	 *
	 * @param string              $sourceApp The asking app's id.
	 * @param array<string,mixed> $request   `source` and `number`.
	 *
	 * @spec openspec/changes/archive/2026-11-28-sources-sbb-training-company-lookup/specs/training-company-lookup/spec.md#requirement-a-sibling-app-asks-whether-a-company-is-a-recognised-training-company-req-tcl-001
	 */
	public function __construct(private readonly string $sourceApp, array $request) {
		parent::__construct();
		$this->source = trim((string)($request['source'] ?? ''));
		$this->number = trim((string)($request['number'] ?? ''));
	}//end __construct()

	/**
	 * The asking app's id, for the log.
	 *
	 * @return string The app id.
	 *
	 * @spec openspec/changes/archive/2026-11-28-sources-sbb-training-company-lookup/specs/training-company-lookup/spec.md#requirement-a-sibling-app-asks-whether-a-company-is-a-recognised-training-company-req-tcl-001
	 */
	public function getSourceApp(): string {
		return $this->sourceApp;
	}//end getSourceApp()

	/**
	 * The request as the lookup reads it.
	 *
	 * @return array{source: string, number: string} The source and the number.
	 *
	 * @spec openspec/changes/archive/2026-11-28-sources-sbb-training-company-lookup/specs/training-company-lookup/spec.md#requirement-a-sibling-app-asks-whether-a-company-is-a-recognised-training-company-req-tcl-001
	 */
	public function getRequest(): array {
		return ['source' => $this->source, 'number' => $this->number];
	}//end getRequest()

	/**
	 * Answer the request: `found`, `erkenningNumber` and `endDate`.
	 *
	 * @param array<string,mixed> $answer The answer.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-28-sources-sbb-training-company-lookup/specs/training-company-lookup/spec.md#requirement-a-sibling-app-asks-whether-a-company-is-a-recognised-training-company-req-tcl-001
	 */
	public function setAnswer(array $answer): void {
		$this->answer(result: $answer);
	}//end setAnswer()

	/**
	 * The answer, as learniq reads it.
	 *
	 * @return array<string,mixed>|null The answer, or null.
	 *
	 * @spec openspec/changes/archive/2026-11-28-sources-sbb-training-company-lookup/specs/training-company-lookup/spec.md#requirement-a-sibling-app-asks-whether-a-company-is-a-recognised-training-company-req-tcl-001
	 */
	public function getAnswer(): ?array {
		return $this->getResult();
	}//end getAnswer()
}//end class

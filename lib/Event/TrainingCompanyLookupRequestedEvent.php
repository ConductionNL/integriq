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
 * @spec openspec/changes/sources-sbb-training-company-lookup/specs/training-company-lookup/spec.md#requirement-a-sibling-app-asks-whether-a-company-is-a-recognised-training-company-req-tcl-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Event;

use OCP\EventDispatcher\Event;

/**
 * Typed cross-app question: "look this company up in a training company source".
 *
 * @spec openspec/changes/sources-sbb-training-company-lookup/specs/training-company-lookup/spec.md#requirement-a-sibling-app-asks-whether-a-company-is-a-recognised-training-company-req-tcl-001
 */
class TrainingCompanyLookupRequestedEvent extends Event {
	/**
	 * Whether an integriq listener handled the request.
	 *
	 * @var bool
	 */
	private bool $handled = false;

	/**
	 * The answer.
	 *
	 * @var array<string,mixed>|null
	 */
	private ?array $answer = null;

	/**
	 * The refusal, `code` and `reason`.
	 *
	 * @var array<string,string>|null
	 */
	private ?array $refusal = null;

	/**
	 * Constructor.
	 *
	 * @param string              $sourceApp The asking app's id.
	 * @param array<string,mixed> $request   The request: `source` and `number`.
	 *
	 * @spec openspec/changes/sources-sbb-training-company-lookup/specs/training-company-lookup/spec.md#requirement-a-sibling-app-asks-whether-a-company-is-a-recognised-training-company-req-tcl-001
	 */
	public function __construct(
		private readonly string $sourceApp,
		private readonly array $request,
	) {
		parent::__construct();
	}//end __construct()

	/**
	 * The asking app's id.
	 *
	 * @return string The app id.
	 *
	 * @spec openspec/changes/sources-sbb-training-company-lookup/specs/training-company-lookup/spec.md#requirement-a-sibling-app-asks-whether-a-company-is-a-recognised-training-company-req-tcl-001
	 */
	public function getSourceApp(): string {
		return $this->sourceApp;
	}//end getSourceApp()

	/**
	 * The request.
	 *
	 * @return array<string,mixed> The request.
	 *
	 * @spec openspec/changes/sources-sbb-training-company-lookup/specs/training-company-lookup/spec.md#requirement-a-sibling-app-asks-whether-a-company-is-a-recognised-training-company-req-tcl-001
	 */
	public function getRequest(): array {
		return $this->request;
	}//end getRequest()

	/**
	 * Answer the request.
	 *
	 * @param array<string,mixed> $answer `found`, `erkenningNumber` and `endDate`.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/sources-sbb-training-company-lookup/specs/training-company-lookup/spec.md#requirement-a-sibling-app-asks-whether-a-company-is-a-recognised-training-company-req-tcl-001
	 */
	public function answer(array $answer): void {
		$this->answer  = $answer;
		$this->refusal = null;
		$this->handled = true;
	}//end answer()

	/**
	 * Refuse the request.
	 *
	 * @param string $code   A machine-readable code.
	 * @param string $reason A human-readable reason.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/sources-sbb-training-company-lookup/specs/training-company-lookup/spec.md#requirement-a-missing-or-disabled-source-is-a-named-refusal-req-tcl-002
	 */
	public function refuse(string $code, string $reason): void {
		$this->refusal = ['code' => $code, 'reason' => $reason];
		$this->answer  = null;
		$this->handled = true;
	}//end refuse()

	/**
	 * Whether integriq handled the request.
	 *
	 * @return bool True once answered or refused.
	 *
	 * @spec openspec/changes/sources-sbb-training-company-lookup/specs/training-company-lookup/spec.md#requirement-a-sibling-app-asks-whether-a-company-is-a-recognised-training-company-req-tcl-001
	 */
	public function isHandled(): bool {
		return $this->handled;
	}//end isHandled()

	/**
	 * The answer.
	 *
	 * @return array<string,mixed>|null The answer, or null.
	 *
	 * @spec openspec/changes/sources-sbb-training-company-lookup/specs/training-company-lookup/spec.md#requirement-a-sibling-app-asks-whether-a-company-is-a-recognised-training-company-req-tcl-001
	 */
	public function getAnswer(): ?array {
		return $this->answer;
	}//end getAnswer()

	/**
	 * The refusal.
	 *
	 * @return array<string,string>|null The refusal, or null.
	 *
	 * @spec openspec/changes/sources-sbb-training-company-lookup/specs/training-company-lookup/spec.md#requirement-a-missing-or-disabled-source-is-a-named-refusal-req-tcl-002
	 */
	public function getRefusal(): ?array {
		return $this->refusal;
	}//end getRefusal()
}//end class

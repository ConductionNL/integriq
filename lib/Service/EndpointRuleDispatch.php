<?php

/**
 * The context one endpoint rule pipeline run hands to each rule.
 *
 * @category Service
 * @package  OCA\Integriq\Service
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

namespace OCA\Integriq\Service;

use OCA\Integriq\Service\Helper\ExecutionTraceContext;
use OCA\Integriq\Service\Helper\FlowToken;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IRequest;
use TypeError;

/**
 * Carries the inputs of one EndpointService::processRules() run, so each rule
 * handler names the run instead of the values every rule type may need.
 *
 * @spec openspec/specs/rule-pipeline/spec.md
 */
class EndpointRuleDispatch {

	/**
	 * The endpoint being processed.
	 *
	 * @var ObjectEntity
	 */
	public ObjectEntity $endpoint;

	/**
	 * The endpoint's object data.
	 *
	 * @var array
	 */
	public array $endpointData = [];

	/**
	 * The incoming request.
	 *
	 * @var IRequest
	 */
	public IRequest $request;

	/**
	 * The rule timing being run: "before" or "after".
	 *
	 * @var string
	 */
	public string $timing = 'before';

	/**
	 * The object id, for rules scoped to a single object.
	 *
	 * @var string|null
	 */
	public ?string $objectId = null;

	/**
	 * The flow token threaded through the rule chain.
	 *
	 * @var FlowToken|null
	 */
	public ?FlowToken $flowToken = null;

	/**
	 * On a resumed run, the order of the suspended approval rule; rules up to it already ran.
	 *
	 * @var integer|null
	 */
	public ?int $resumeAfterOrder = null;

	/**
	 * The active execution trace context, or null when the run is not traced.
	 *
	 * @var ExecutionTraceContext|null
	 */
	public ?ExecutionTraceContext $trace = null;

	/**
	 * Whether write-shaped rule types skip their write.
	 *
	 * @var boolean
	 */
	public bool $dryRun = false;

	/**
	 * The header names the run's authentication rules read their credential
	 * from (`authentication.header`, also inside `anyOf`), lower-cased with
	 * `-` folded to `_` as the headers bag is keyed. Later trace steps and an
	 * approval snapshot redact them (integriq#2728).
	 *
	 * @var array<int, string>
	 */
	public array $authHeaders = [];

	/**
	 * The rule being applied.
	 *
	 * @var ObjectEntity
	 */
	public ObjectEntity $rule;

	/**
	 * Start a rule pipeline run for one endpoint, request and timing.
	 *
	 * The optional inputs (object id, flow token, resume order, trace, dry run)
	 * keep their defaults; set them on the returned run where a caller needs them.
	 *
	 * @param ObjectEntity $endpoint The endpoint being processed.
	 * @param IRequest     $request  The incoming request.
	 * @param string       $timing   The rule timing to run: "before" or "after".
	 *
	 * @return self The new run.
	 */
	public static function forRun(ObjectEntity $endpoint, IRequest $request, string $timing): self {
		$run = new self();
		$run->endpoint = $endpoint;
		$run->endpointData = $endpoint->getObject();
		$run->request = $request;
		$run->timing = $timing;

		return $run;
	}//end forRun()

	/**
	 * The object id, for a rule that only runs on a single object.
	 *
	 * @return string
	 *
	 * @throws TypeError When the run has no object id.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function requiredObjectId(): string {
		if ($this->objectId === null) {
			throw new TypeError('This rule type needs an object id');
		}

		return $this->objectId;
	}//end requiredObjectId()

	/**
	 * The flow token, for a rule that reads or hands on the request state.
	 *
	 * @return FlowToken
	 *
	 * @throws TypeError When the run has no flow token.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function requiredFlowToken(): FlowToken {
		if ($this->flowToken === null) {
			throw new TypeError('This rule type needs a flow token');
		}

		return $this->flowToken;
	}//end requiredFlowToken()

	/**
	 * Record the credential header names an authentication rule configures.
	 *
	 * @param array<string, mixed> $ruleData The authentication rule's object data.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function noteAuthHeaders(array $ruleData): void {
		$authentication = ($ruleData['configuration']['authentication'] ?? null);
		if (is_array($authentication) === false) {
			return;
		}

		$methods = [$authentication];
		if (is_array($authentication['anyOf'] ?? null) === true) {
			$methods = array_merge($methods, array_values($authentication['anyOf']));
		}

		foreach ($methods as $method) {
			if (is_array($method) === false || is_string($method['header'] ?? null) === false || $method['header'] === '') {
				continue;
			}

			$folded = str_replace('-', '_', strtolower($method['header']));
			if (in_array($folded, $this->authHeaders, true) === false) {
				$this->authHeaders[] = $folded;
			}
		}
	}//end noteAuthHeaders()

	/**
	 * The recorded credential header names, in both the folded and the
	 * hyphenated spelling, for a redactor's exact-name list.
	 *
	 * @return array<int, string>
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function authHeaderSpellings(): array {
		$spellings = [];
		foreach ($this->authHeaders as $folded) {
			$spellings[] = $folded;
			$spellings[] = str_replace('_', '-', $folded);
		}

		return array_values(array_unique($spellings));
	}//end authHeaderSpellings()
}//end class

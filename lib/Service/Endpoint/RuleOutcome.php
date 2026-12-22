<?php

/**
 * Integriq RuleOutcome.
 *
 * What the before-phase rule pipeline decided, and how the rest of the request is dispatched.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Endpoint
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/changes/archive/2026-11-25-gateway-upstream-routing/specs/endpoint-runtime/spec.md#requirement-an-endpoint-routes-to-one-of-several-targets-req-uprt-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Endpoint;

use OCA\Integriq\Service\Helper\ExecutionTraceContext;
use OCP\AppFramework\Http\Response;

/**
 * The before-phase rule result, whether to rate limit, the trace, dry-run flag and record-mode findings.
 *
 * @spec openspec/changes/archive/2026-11-25-gateway-upstream-routing/specs/endpoint-runtime/spec.md#requirement-an-endpoint-routes-to-one-of-several-targets-req-uprt-001
 */
final class RuleOutcome {

	/**
	 * Constructor.
	 *
	 * @param array|Response            $ruleResult         The before-phase `processRules()` result.
	 * @param boolean                 $enforceRateLimit   Whether to (re-)apply the inbound rate limit.
	 * @param ExecutionTraceContext|null $trace              The active execution trace context.
	 * @param boolean                 $dryRun             Whether write-shaped rule dispatch is suppressed.
	 * @param array                   $validationFindings Record mode's request finding, carried to the call log.
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) dryRun is the run's own dry-run state, carried to the dispatch.
	 */
	public function __construct(
		public readonly array|Response $ruleResult,
		public readonly bool $enforceRateLimit,
		public readonly ?ExecutionTraceContext $trace = null,
		public readonly bool $dryRun = false,
		public readonly array $validationFindings = [],
	) {
	}//end __construct()
}//end class

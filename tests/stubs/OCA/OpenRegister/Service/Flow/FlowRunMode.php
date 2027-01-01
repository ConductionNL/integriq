<?php

/**
 * Whether a stored run executed for real or as a dry run.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\OpenRegister\Service\Flow
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://OpenRegister.app
 *
 * Stub of an OpenRegister type; specified in the openregister repository (flow dry run), not in this repo.
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Service\Flow;

/**
 * The one dry-run flag of a flow run: `context['mode'] === 'dry-run'`.
 *
 * Both dry runs set it: a stored dry run (`dryRun: true` on the test-run
 * endpoint) and a payload or object dry run. A node, in any app, reads it from
 * its FlowNodeCall context with `(new FlowRunMode())->isDryRun($call->context)`
 * and never from a key of its own. The older `dryRun: true` context key that a
 * payload dry run also carries is read as the same flag.
 */
final class FlowRunMode {
	/**
	 * The run context key that holds the mode.
	 */
	public const CONTEXT_KEY = 'mode';

	/**
	 * A run that performs every step.
	 */
	public const RUN = 'run';

	/**
	 * A run that performs only the steps that read, and simulates the writers.
	 */
	public const DRY_RUN = 'dry-run';

	/**
	 * The older context key a payload dry run set; read as the same flag.
	 */
	public const LEGACY_KEY = 'dryRun';

	/**
	 * The mode a run context declares.
	 *
	 * @param array|null $context The run context.
	 *
	 * @return string `run` or `dry-run`.
	 *
	 * Stub of an OpenRegister type; specified in the openregister repository (flow dry run), not in this repo.
	 */
	public function of(?array $context): string {
		if (($context[self::CONTEXT_KEY] ?? null) === self::DRY_RUN || ($context[self::LEGACY_KEY] ?? null) === true) {
			return self::DRY_RUN;
		}

		return self::RUN;
	}//end build()

	/**
	 * Whether a run context, or a node call's context, belongs to a dry run.
	 *
	 * @param array|null $context The run context or `FlowNodeCall::$context`.
	 *
	 * @return bool
	 *
	 * Stub of an OpenRegister type; specified in the openregister repository (flow dry run), not in this repo.
	 */
	public function isDryRun(?array $context): bool {
		return $this->of(context: $context) === self::DRY_RUN;
	}//end isDryRun()
}//end class

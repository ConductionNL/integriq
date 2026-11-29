<?php

/**
 * Integriq EngineFlowRefusedException.
 *
 * OpenRegister's flow engine refused to start a run. Carries the HTTP status
 * the refusal maps to, so a controller answers the reason instead of a 500.
 *
 * @category Exception
 * @package  OCA\Integriq\Exception
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/changes/retire-integriq-flow-schema/tasks.md#3-retire-the-runner
 */

declare(strict_types=1);

namespace OCA\Integriq\Exception;

use Exception;
use Throwable;

/**
 * A refusal from OpenRegister's flow engine, with the HTTP status it answers.
 *
 * @spec openspec/changes/retire-integriq-flow-schema/tasks.md#3-retire-the-runner
 */
class EngineFlowRefusedException extends Exception {

	/**
	 * Constructor.
	 *
	 * @param string         $message    The engine's reason.
	 * @param integer        $httpStatus The HTTP status the refusal answers.
	 * @param Throwable|null $previous   The engine's own exception.
	 *
	 * @spec openspec/changes/retire-integriq-flow-schema/tasks.md#3-retire-the-runner
	 */
	public function __construct(
		string $message,
		private readonly int $httpStatus,
		?Throwable $previous = null,
	) {
		parent::__construct(message: $message, previous: $previous);

	}//end __construct()

	/**
	 * The HTTP status this refusal answers.
	 *
	 * @return integer
	 *
	 * @spec openspec/changes/retire-integriq-flow-schema/tasks.md#3-retire-the-runner
	 */
	public function getHttpStatus(): int {
		return $this->httpStatus;

	}//end getHttpStatus()
}//end class

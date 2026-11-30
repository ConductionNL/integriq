<?php

/**
 * Test stub of OpenRegister's FlowRunRefused: the caller may not run this flow.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Exception
 * @package  OCA\OpenRegister\Exception
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://OpenRegister.app
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Exception;

use RuntimeException;
use Throwable;

/**
 * Refusal to run a flow: no owner, or not the caller's. Same constructor as OpenRegister's.
 */
class FlowRunRefused extends RuntimeException {

	/**
	 * Constructor.
	 *
	 * @param string         $verdict  Why the run was refused.
	 * @param string         $message  The refusal, for the caller.
	 * @param Throwable|null $previous The cause.
	 */
	public function __construct(
		private readonly string $verdict,
		string $message,
		?Throwable $previous = null,
	) {
		parent::__construct(message: $message, code: 403, previous: $previous);
	}//end __construct()

	/**
	 * Why the run was refused.
	 *
	 * @return string
	 */
	public function getVerdict(): string {
		return $this->verdict;
	}//end getVerdict()
}//end class

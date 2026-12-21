<?php

/**
 * Finds OpenRegister's system-operation scope for SystemWrite.
 *
 * The contract through the container first, then the pre-contract static
 * class; null when OpenRegister offers neither.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category  Service
 * @package   OCA\Integriq\Service
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link      https://Integriq.app
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;

/**
 * Resolves the callable SystemWrite runs a declared system write through.
 */
final class OpenRegisterScope {

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface|null $container Resolves OpenRegister's scope contract; null leaves only the
	 *                                           pre-contract static class.
	 */
	public function __construct(
		private readonly ?ContainerInterface $container = null,
	) {
	}//end __construct()

	/**
	 * The callable that runs an operation inside OpenRegister's scope, or null when there is none.
	 *
	 * @return callable|null The runner.
	 *
	 * @spec exclude no openspec change describes this; SystemWrite came out of a code
	 * sweep and its rule is pinned by tests/Unit/Service/SystemWriteTest.php
	 */
	public function runner(): ?callable {
		$context = $this->contract();
		if ($context !== null) {
			return [$context, 'run'];
		}

		// OpenRegister from before the contract: its run() is static there. Where
		// run() is an instance method the pair is not callable, and only the
		// contract above can elevate.
		$legacy = [SystemWrite::CONTEXT, 'run'];
		$usable = class_exists(SystemWrite::CONTEXT) === true && is_callable($legacy) === true;

		return match ($usable) {
			true => $legacy,
			false => null,
		};
	}//end runner()

	/**
	 * OpenRegister's scope service, when OpenRegister publishes the contract.
	 *
	 * @return object|null The service, or null.
	 */
	private function contract(): ?object {
		if ($this->canResolveContract() === false) {
			return null;
		}

		try {
			$context = $this->container->get(SystemWrite::CONTRACT);
		} catch (ContainerExceptionInterface) {
			return null;
		}

		return match (is_a($context, SystemWrite::CONTRACT)) {
			true => $context,
			false => null,
		};
	}//end contract()

	/**
	 * Whether there is a container to ask and OpenRegister publishes the contract.
	 *
	 * @return bool True when the contract can be looked up.
	 */
	private function canResolveContract(): bool {
		return $this->container !== null && interface_exists(SystemWrite::CONTRACT) === true;
	}//end canResolveContract()
}//end class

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
	 * Asked by the contract first. When the alias that binds the contract to its class is not
	 * registered in this process (OpenRegister's app container has not run its registration,
	 * as during `occ upgrade`), the class itself is asked, which the container autowires.
	 *
	 * @return object|null The service, or null.
	 */
	private function contract(): ?object {
		if ($this->canResolveContract() === false) {
			return null;
		}

		return $this->resolved(id: SystemWrite::CONTRACT) ?? $this->resolved(id: ltrim(SystemWrite::CONTEXT, '\\'));
	}//end contract()

	/**
	 * The container's entry for an id, when it is OpenRegister's scope service.
	 *
	 * @param string $id The container id.
	 *
	 * @return object|null The service, or null.
	 */
	private function resolved(string $id): ?object {
		try {
			$context = $this->container?->get($id);
		} catch (ContainerExceptionInterface) {
			return null;
		}

		return match (is_object($context) === true && is_a($context, SystemWrite::CONTRACT) === true) {
			true => $context,
			false => null,
		};
	}//end resolved()

	/**
	 * Whether there is a container to ask and OpenRegister publishes the contract.
	 *
	 * @return bool True when the contract can be looked up.
	 */
	private function canResolveContract(): bool {
		return $this->container !== null && interface_exists(SystemWrite::CONTRACT) === true;
	}//end canResolveContract()
}//end class

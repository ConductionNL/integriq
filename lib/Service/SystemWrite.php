<?php

/**
 * Integriq's one way of saying "this write runs as the system".
 *
 * 🔴 THERE USED TO BE THREE, AND ALL THREE DEGRADED. `ConnectionStore`,
 * `MigrateStoredJobClasses` and `MaterializeCatalogItems` each carried the same
 * shape: check whether OpenRegister's context class exists, elevate if it does,
 * and otherwise call the operation plainly. The fallback is not a graceful
 * degradation. It runs the identical write as whoever is signed in and returns
 * the same value the elevated call would have, so nothing on any screen
 * distinguishes it from having worked.
 *
 * It also made the app unsweepable. A reviewer asking which writes run as the
 * system could not answer it statically, because a site naming the context may
 * or may not have elevated. A per-call scan of 205 write calls could not
 * identify a safe subset for exactly this reason, so integriq's schemas still
 * declare no `create` cascade.
 *
 * 🔴 THE GUARD STAYS, THE FALLBACK GOES. Integriq genuinely cannot hard-depend
 * on OpenRegister, so asking is right. Answering "no" by doing it anyway is
 * what was wrong.
 *
 * ⚠️ OPENREGISTER ITSELF DOES NOT GUARD, AND MUST NOT START. It uses
 * SystemOperationContext unguarded in fourteen files because it owns the class:
 * there, `class_exists` is always true and a guard would be dead code. Do not
 * "fix" those to match this.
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
 * Runs a declared system write, or refuses to run it at all.
 *
 * 🔑 THE SCOPE IS OPENREGISTER'S CONTRACT, ASKED FOR THROUGH THE CONTAINER.
 * OpenRegister publishes `Kernel\Contracts\SystemOperationContextInterface`
 * as a shared service; integriq resolves it by name through its container
 * (which hands an `OCA\OpenRegister\…` name to OpenRegister's own container,
 * so both apps see the same request scope). An OpenRegister from before the
 * contract still has the static class, and that is used as-is. With neither,
 * the write is refused. There is no third path that runs it plainly.
 */
final class SystemWrite {

	/**
	 * OpenRegister's scope contract, by name so this file never imports it.
	 *
	 * @var string
	 */
	public const CONTRACT = 'OCA\\OpenRegister\\Kernel\\Contracts\\SystemOperationContextInterface';

	/**
	 * OpenRegister's scope class before the contract existed (static run()).
	 *
	 * @var string
	 */
	public const CONTEXT = '\\OCA\\OpenRegister\\Service\\SystemOperationContext';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface|null $container Resolves OpenRegister's scope lazily, so integriq runs without it.
	 *                                           Null (a service built outside the container) leaves only the
	 *                                           pre-contract static scope, or a refusal.
	 */
	public function __construct(
		private readonly ?ContainerInterface $container = null,
	) {
	}//end __construct()

	/**
	 * Refuse a declared system write when elevation cannot be granted.
	 *
	 * 🔴 SPLIT OUT SO THE RULE IS TESTABLE. Taking the availability as an
	 * argument makes the decision itself assertable, rather than only the
	 * environment that happens to be present.
	 *
	 * @param bool   $available Whether elevation can be granted.
	 * @param string $what      What is being written.
	 *
	 * @return void
	 *
	 * @throws SystemWriteUnavailableException When it cannot.
	 *
	 * @spec exclude no openspec change describes this; SystemWrite came out of a code
	 * sweep and its rule is pinned by tests/Unit/Service/SystemWriteTest.php
	 */
	public static function refuseWhenUnavailable(bool $available, string $what): void {
		if ($available === true) {
			return;
		}

		// NOT `return $operation()`. That is the whole point: the degraded call
		// runs the same write as the acting user and returns the same value.
		throw new SystemWriteUnavailableException(what: $what);
	}//end refuseWhenUnavailable()

	/**
	 * Whether the platform can grant elevation in this process.
	 *
	 * @return bool True when a declared system write can run.
	 *
	 * @spec exclude no openspec change describes this; pinned by tests/Unit/Service/SystemWriteTest.php
	 */
	public function isAvailable(): bool {
		return $this->runner() !== null;
	}//end isAvailable()

	/**
	 * Run an operation as the system, or throw.
	 *
	 * @param string   $what      What is being written, for the refusal.
	 * @param callable $operation The trusted operation.
	 *
	 * @return mixed Whatever the operation returns.
	 *
	 * @throws SystemWriteUnavailableException When elevation cannot be granted.
	 *
	 * @spec exclude no openspec change describes this; SystemWrite came out of a code
	 * sweep and its rule is pinned by tests/Unit/Service/SystemWriteTest.php
	 */
	public function run(string $what, callable $operation): mixed {
		$runner = $this->runner();
		self::refuseWhenUnavailable(available: $runner !== null, what: $what);

		return $runner($operation);
	}//end run()

	/**
	 * The callable that runs an operation inside OpenRegister's scope, or null when there is none.
	 *
	 * @return callable|null The runner.
	 */
	private function runner(): ?callable {
		$context = $this->contract();
		if ($context !== null) {
			return [$context, 'run'];
		}

		// OpenRegister from before the contract: its run() is static there. Where
		// run() is an instance method the pair is not callable, and only the
		// contract above can elevate.
		$legacy = [self::CONTEXT, 'run'];
		$usable = class_exists(self::CONTEXT) === true && is_callable($legacy) === true;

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
			$context = $this->container->get(self::CONTRACT);
		} catch (ContainerExceptionInterface) {
			return null;
		}

		return match (is_a($context, self::CONTRACT)) {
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
		return $this->container !== null && interface_exists(self::CONTRACT) === true;
	}//end canResolveContract()
}//end class

<?php

/**
 * Stub for OCA\OpenRegister\Service\RegisterMappingFunctionsEvent.
 *
 * Mirrors OpenRegister's own event: apps add Twig functions to the mapping
 * engine through registerFunction(), which records each function, its name and
 * its owner. A name already known (reserved or registered) is refused and
 * recorded as a clash; the first registration is kept.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Stubs
 * @license  EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Service;

use OCP\EventDispatcher\Event;
use Twig\TwigFunction;

/**
 * Collects the Twig functions apps contribute to the mapping engine.
 */
class RegisterMappingFunctionsEvent extends Event {

	/**
	 * The registered functions.
	 *
	 * @var TwigFunction[]
	 */
	private array $functions = [];

	/**
	 * The names of the registered functions.
	 *
	 * @var string[]
	 */
	private array $allowedNames = [];

	/**
	 * The owner of every known name.
	 *
	 * @var array<string, string>
	 */
	private array $owners = [];

	/**
	 * Names registered more than once: name => every owner, the kept one first.
	 *
	 * @var array<string, array<int, string>>
	 */
	private array $clashes = [];

	/**
	 * Start with the engine's own names reserved.
	 *
	 * @param array<int, string> $reservedNames The names the engine already has.
	 */
	public function __construct(array $reservedNames = []) {
		foreach ($reservedNames as $name) {
			$this->owners[$name] = 'openregister';
		}
	}//end __construct()

	/**
	 * Register a function, unless its name is already known.
	 *
	 * @param TwigFunction $function The function.
	 * @param string|null  $owner    The contributing app.
	 *
	 * @return bool True when registered, false on a clash.
	 */
	public function registerFunction(TwigFunction $function, ?string $owner = null): bool {
		$name  = $function->getName();
		$owner = $owner ?? 'unknown';
		if (isset($this->owners[$name]) === true) {
			$this->clashes[$name]   = $this->clashes[$name] ?? [$this->owners[$name]];
			$this->clashes[$name][] = $owner;
			return false;
		}

		$this->owners[$name]  = $owner;
		$this->functions[]    = $function;
		$this->allowedNames[] = $name;
		return true;
	}//end registerFunction()

	/**
	 * The owner of every known name.
	 *
	 * @return array<string, string>
	 */
	public function getOwners(): array {
		return $this->owners;
	}//end getOwners()

	/**
	 * The names registered more than once.
	 *
	 * @return array<string, array<int, string>>
	 */
	public function getClashes(): array {
		return $this->clashes;
	}//end getClashes()

	/**
	 * The registered functions.
	 *
	 * @return TwigFunction[]
	 */
	public function getFunctions(): array {
		return $this->functions;
	}//end getFunctions()

	/**
	 * The names of the registered functions.
	 *
	 * @return string[]
	 */
	public function getAllowedNames(): array {
		return $this->allowedNames;
	}//end getAllowedNames()
}//end class

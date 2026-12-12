<?php

/**
 * Switchboard for the namespaced function shadows in tests/Support/function-shadows/.
 *
 * A lib class calls openssl_pkey_get_details(), json_encode(), class_exists() and the like
 * unqualified, so PHP looks for the function in the class's own namespace
 * first. The shadows live there and pass every call straight through to the
 * global function unless a test has set an override here. That lets a unit
 * test reach the failure branch of a call that cannot fail on a healthy disk
 * (an unreadable shipped file, an absent OpenRegister class, OpenSSL refusing a key)
 * without touching the filesystem.
 *
 * Tests set overrides with FunctionShadow::override() and call
 * FunctionShadow::reset() in tearDown().
 *
 * Adding a shadow: put it in tests/Support/function-shadows/<Namespace>.php,
 * guarded by function_exists() like the others. The bootstraps load every file
 * there before any lib class runs: PHP caches where an unqualified call resolves
 * the first time it runs, so a shadow declared later is never seen.
 *
 * A function that takes a parameter by reference (preg_match's $matches,
 * openssl_sign's $signature, openssl_pkey_export's $output) must not get the
 * plain variadic shadow: `mixed ...$args` receives a copy, so the caller's
 * variable is never filled and the lib code breaks silently in every test.
 * Declare that parameter by reference in the shadow, call the global function
 * directly while overrides() is false, and pass `&$param` in the args array
 * otherwise (see openssl_sign in OCA.Integriq.Adapters.Digikoppeling.php).
 * Never shadow a function in a namespace where a test already declares one
 * without a function_exists() guard: that is a redeclaration fatal.
 * Never shadow a function a test fixture already shadows in that namespace
 * (OCA\Integriq\Controller file_get_contents, OCA\Integriq\Service\Helper, OCA\Integriq\Service\Mail\Transport
 * imap_*, OCA\Integriq\Outbound\Identity dns_get_record): whichever file
 * loads first wins, and the fixture's own behaviour would be lost.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Support
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Support;

/**
 * Per-test overrides for the namespaced function shadows.
 */
final class FunctionShadow {

	/**
	 * Overrides by function name; each gets the call's arguments and the global function.
	 *
	 * @var array<string, callable>
	 */
	private static array $overrides = [];

	/**
	 * Route calls to $name through $override until reset().
	 *
	 * The override receives the call's arguments as an array and a callable
	 * that runs the real global function, so it can fail on one argument and
	 * pass the rest through.
	 *
	 * @param string   $name     The global function's name.
	 * @param callable $override fn(array $args, callable $real): mixed.
	 *
	 * @return void
	 */
	public static function override(string $name, callable $override): void {
		self::$overrides[$name] = $override;
	}//end override()

	/**
	 * Whether a test has overridden $name; a by-reference shadow calls the global function itself when not.
	 *
	 * @param string $name The global function's name.
	 *
	 * @return bool
	 */
	public static function overrides(string $name): bool {
		return isset(self::$overrides[$name]);
	}//end overrides()

	/**
	 * Drop every override.
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$overrides = [];
	}//end reset()

	/**
	 * Run a shadowed call: the override when one is set, else the global function.
	 *
	 * @param string            $name The global function's name.
	 * @param array<int, mixed> $args The call's arguments.
	 *
	 * @return mixed
	 */
	public static function call(string $name, array $args): mixed {
		$real = static fn (mixed ...$realArgs): mixed => ('\\' . $name)(...$realArgs);
		if (isset(self::$overrides[$name]) === true) {
			return (self::$overrides[$name])($args, $real);
		}

		return $real(...$args);
	}//end call()

	/**
	 * Load every shadow file. Called by the bootstraps, before any lib class runs.
	 *
	 * @return void
	 */
	public static function loadShadows(): void {
		foreach ((glob(__DIR__ . '/function-shadows/*.php') ?: []) as $file) {
			require_once $file;
		}
	}//end loadShadows()
}//end class

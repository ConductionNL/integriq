<?php

/**
 * Builds a class that adds methods a mocked type does not declare.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Helpers
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Helpers;

/**
 * PHPUnit 13 removed MockBuilder::addMethods(), so a method that a class or
 * interface does not declare can no longer be added to its mock. This builds a
 * subclass (or an abstract implementation of an interface) that declares those
 * methods, and a test mocks that instead.
 *
 * Only methods the type lacks are added: a method it already declares is left alone.
 */
final class MockableWith {

	/**
	 * The generated types, by the name they were generated under.
	 *
	 * @var array<string, string>
	 */
	private static array $parents = [];

	/**
	 * Name a type that has the given extra methods.
	 *
	 * @param class-string  $type    The class or interface to extend.
	 * @param array<string> $methods The methods to add when the type lacks them.
	 *
	 * @return class-string The generated type, to hand to createMock().
	 */
	public static function type(string $type, array $methods): string {
		$missing = array_values(array_filter($methods, static fn (string $method): bool => method_exists($type, $method) === false));
		if ($missing === []) {
			return $type;
		}

		sort($missing);
		$name = 'MockableWith_' . md5($type . '|' . implode(',', $missing));
		$full = __NAMESPACE__ . '\\' . $name;
		if (class_exists($full, false) === false) {
			$body = '';
			foreach ($missing as $method) {
				$body .= 'public function ' . $method . '(...$arguments) { return null; } ';
			}

			if (interface_exists($type) === true) {
				$declaration = 'abstract class ' . $name . ' implements \\' . ltrim($type, '\\');
			} else {
				$declaration = 'class ' . $name . ' extends \\' . ltrim($type, '\\');
			}

			eval('namespace ' . __NAMESPACE__ . '; ' . $declaration . ' { ' . $body . '}');
			self::$parents[$full] = $type;
		}

		return $full;
	}//end type()

	/**
	 * The type a generated type stands in for; any other type answers as itself.
	 *
	 * @param string $type A class name, generated or not.
	 *
	 * @return string The original class or interface name.
	 */
	public static function original(string $type): string {
		return (self::$parents[$type] ?? $type);
	}//end original()
}//end MockableWith

<?php

/**
 * Reads the public method signatures of a PHP class file without loading it.
 *
 * A stub and the real class it stands in for declare the same fully
 * qualified name, so the two can never be loaded into one process. This
 * reader tokenises the file instead and returns, per method, the parameter
 * names in order. That is all a named-argument call depends on: PHP raises
 * `Unknown named parameter` when a name is missing, whatever the position.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Support
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Support;

/**
 * Token-based reader for the method signatures of one class-like file.
 */
final class StubSignatureReader {

	/**
	 * Read the class-like name and its public method signatures.
	 *
	 * Methods of an interface count as public. Closures inside method bodies
	 * are not methods and are skipped. The result maps the lower-cased method
	 * name to its declared name and its parameter names in order.
	 *
	 * @param string $source The PHP source of one file.
	 *
	 * The parent class (or an interface's parents) and the traits come back as fully qualified names,
	 * resolved through the file's namespace and `use` imports, so a caller
	 * can follow the methods a class inherits.
	 *
	 * @return array<string, mixed> Keys: class (?string), parents and traits (list<string>), magic (bool),
	 *                              methods (lower-cased name => array{name: string, params: list<string>}).
	 */
	public static function read(string $source): array {
		$tokens    = token_get_all($source);
		$count     = count($tokens);
		$namespace = '';
		$imports   = [];
		$class     = null;
		$parents   = [];
		$traits    = [];
		$methods   = [];
		$depth     = 0;
		$bodyDepth = null;
		$isIface   = false;

		for ($i = 0; $i < $count; $i++) {
			$token = $tokens[$i];
			if (is_array($token) === false) {
				if ($token === '{') {
					$depth++;
				} else if ($token === '}') {
					$depth--;
				}

				continue;
			}

			if ($token[0] === T_CURLY_OPEN || $token[0] === T_DOLLAR_OPEN_CURLY_BRACES) {
				$depth++;
				continue;
			}

			if ($token[0] === T_NAMESPACE && $class === null) {
				$namespace = self::readName(tokens: $tokens, from: $i + 1);
				continue;
			}

			if ($token[0] === T_USE && $depth === 0 && $class === null) {
				$imported = self::readImport(tokens: $tokens, from: $i + 1);
				if ($imported !== null) {
					$imports[strtolower($imported['alias'])] = $imported['name'];
				}

				continue;
			}

			if ($token[0] === T_USE && $bodyDepth !== null && $depth === $bodyDepth) {
				foreach (explode(',', self::readName(tokens: $tokens, from: $i + 1, withCommas: true)) as $trait) {
					$traits[] = self::resolve(name: $trait, namespace: $namespace, imports: $imports);
				}

				continue;
			}

			if ($token[0] === T_EXTENDS && $class !== null && $parents === [] && $depth < $bodyDepth) {
				// An interface may extend several; a class extends one.
				foreach (explode(',', self::readName(tokens: $tokens, from: $i + 1, withCommas: true)) as $ancestor) {
					$parents[] = self::resolve(name: $ancestor, namespace: $namespace, imports: $imports);
				}

				continue;
			}

			if ($class === null && in_array($token[0], [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true) === true) {
				$previous = self::previousSignificant(tokens: $tokens, from: $i - 1);
				if ($previous !== null && is_array($tokens[$previous]) === true && $tokens[$previous][0] === T_DOUBLE_COLON) {
					// `Foo::class` is not a declaration.
					continue;
				}

				$nameAt = self::nextSignificant(tokens: $tokens, from: $i + 1);
				if ($nameAt === null || is_array($tokens[$nameAt]) === false || $tokens[$nameAt][0] !== T_STRING) {
					continue;
				}

				$class     = ltrim($namespace.'\\'.$tokens[$nameAt][1], '\\');
				$isIface   = $token[0] === T_INTERFACE;
				$bodyDepth = $depth + 1;
				continue;
			}

			if ($token[0] !== T_FUNCTION || $bodyDepth === null || $depth !== $bodyDepth) {
				continue;
			}

			$nameAt = self::nextSignificant(tokens: $tokens, from: $i + 1);
			if ($nameAt !== null && $tokens[$nameAt] === '&') {
				$nameAt = self::nextSignificant(tokens: $tokens, from: $nameAt + 1);
			}

			if ($nameAt === null || is_array($tokens[$nameAt]) === false) {
				continue;
			}

			if ($isIface === false && self::isPublic(tokens: $tokens, functionAt: $i) === false) {
				continue;
			}

			$name = $tokens[$nameAt][1];
			$methods[strtolower($name)] = [
				'name'   => $name,
				'params' => self::readParams(tokens: $tokens, from: $nameAt + 1),
			];
		}//end for

		return [
			'class'   => $class,
			'parents' => $parents,
			'traits'  => $traits,
			'magic'   => isset($methods['__call']) === true || isset($methods['__callstatic']) === true,
			'methods' => $methods,
		];

	}//end read()


	/**
	 * Read a class and everything it inherits from files under one root.
	 *
	 * Names under `$prefix` are looked up as `<root>/<rest>.php` (PSR-4). The
	 * class's own methods win over its traits' and its parent's. When an
	 * ancestor lies outside the root (a Nextcloud base class, say) or a class
	 * in the chain answers unknown calls through `__call`, the result is
	 * marked `open`: a method missing from it may still exist at run time.
	 *
	 * @param string $fqcn   The fully qualified class name.
	 * @param string $root   The directory the prefix maps to.
	 * @param string $prefix The namespace prefix, with a trailing backslash.
	 *
	 * @return array<string, mixed>|null Keys class, open and methods; null when the class has no file under the root.
	 */
	public static function readWithAncestors(string $fqcn, string $root, string $prefix): ?array {
		$file = self::fileFor(fqcn: $fqcn, root: $root, prefix: $prefix);
		if ($file === null) {
			return null;
		}

		$own     = self::read(source: (string) file_get_contents($file));
		$open    = $own['magic'];
		$methods = [];
		foreach (array_merge($own['parents'], $own['traits']) as $ancestor) {
			$inherited = self::readWithAncestors(fqcn: $ancestor, root: $root, prefix: $prefix);
			if ($inherited === null) {
				$open = true;
				continue;
			}

			$open    = $open || $inherited['open'];
			$methods = array_merge($methods, $inherited['methods']);
		}

		return ['class' => $own['class'], 'open' => $open, 'methods' => array_merge($methods, $own['methods'])];

	}//end readWithAncestors()


	/**
	 * The file a class name maps to under a PSR-4 root.
	 *
	 * @param string $fqcn   The fully qualified class name.
	 * @param string $root   The directory the prefix maps to.
	 * @param string $prefix The namespace prefix, with a trailing backslash.
	 *
	 * @return string|null The file path, or null when it is not there.
	 */
	public static function fileFor(string $fqcn, string $root, string $prefix): ?string {
		$fqcn = ltrim($fqcn, '\\');
		if (str_starts_with($fqcn, $prefix) === false) {
			return null;
		}

		$file = rtrim($root, '/').'/'.str_replace('\\', '/', substr($fqcn, strlen($prefix))).'.php';
		if (is_file($file) === false) {
			return null;
		}

		return $file;

	}//end fileFor()


	/**
	 * Compare a stub's signatures with the real class's.
	 *
	 * Every stub method must exist on the real class, and its parameter names
	 * must be the real ones: a name the stub lacks fails a named-argument call
	 * in the tests, a name only the stub has hides a call production rejects.
	 * Order is not compared. Methods the stub leaves out are not drift.
	 *
	 * A method missing from a real class that is `open` (see
	 * readWithAncestors()) is not reported: it may come from an ancestor
	 * outside the root or from `__call`.
	 *
	 * @param array{class: ?string, methods: array<string, array{name: string, params: list<string>}>}             $stub The stub's signatures.
	 * @param array{class: ?string, open?: bool, methods: array<string, array{name: string, params: list<string>}>} $real The real class's signatures.
	 *
	 * @return list<string> One line per difference; empty when the stub matches.
	 */
	public static function drift(array $stub, array $real): array {
		$class = (string) $stub['class'];
		if ($real['class'] !== $stub['class']) {
			return [sprintf('%s: the real file declares %s', $class, (string) $real['class'])];
		}

		$lines = [];
		foreach ($stub['methods'] as $key => $method) {
			if (isset($real['methods'][$key]) === false) {
				if (($real['open'] ?? false) === true) {
					continue;
				}

				$lines[] = sprintf('%s::%s(): not on the real class', $class, $method['name']);
				continue;
			}

			$realParams = $real['methods'][$key]['params'];
			$missing    = array_values(array_diff($realParams, $method['params']));
			$extra      = array_values(array_diff($method['params'], $realParams));
			if ($missing !== []) {
				$lines[] = sprintf('%s::%s(): stub lacks $%s', $class, $method['name'], implode(', $', $missing));
			}

			if ($extra !== []) {
				$lines[] = sprintf('%s::%s(): stub has $%s, the real method does not', $class, $method['name'], implode(', $', $extra));
			}
		}

		return $lines;

	}//end drift()


	/**
	 * Read a (qualified) name starting after a keyword.
	 *
	 * @param array<int, mixed> $tokens     The token list.
	 * @param int               $from       The index to start at.
	 * @param bool              $withCommas Whether a comma continues the list (trait lists).
	 *
	 * @return string The name, empty for the global namespace.
	 */
	private static function readName(array $tokens, int $from, bool $withCommas=false): string {
		$name  = '';
		$count = count($tokens);
		$kinds = [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_STRING, T_NS_SEPARATOR];
		for ($i = $from; $i < $count; $i++) {
			$token = $tokens[$i];
			if ($withCommas === true && $token === ',') {
				$name .= ',';
				continue;
			}

			if (is_array($token) === false) {
				break;
			}

			if (in_array($token[0], $kinds, true) === true) {
				$name .= $token[1];
				continue;
			}

			if (self::isNoise(token: $token) === false) {
				break;
			}
		}

		return $name;

	}//end readName()


	/**
	 * Read one file-level `use` import.
	 *
	 * Function and constant imports, and group imports, are not class
	 * imports a parent or trait name can resolve through; they return null.
	 *
	 * @param array<int, mixed> $tokens The token list.
	 * @param int               $from   The index after `use`.
	 *
	 * @return array{name: string, alias: string}|null The imported name and its alias.
	 */
	private static function readImport(array $tokens, int $from): ?array {
		$nameAt = self::nextSignificant(tokens: $tokens, from: $from);
		if ($nameAt === null || is_array($tokens[$nameAt]) === false || in_array($tokens[$nameAt][0], [T_FUNCTION, T_CONST], true) === true) {
			return null;
		}

		$name  = ltrim(self::readName(tokens: $tokens, from: $nameAt), '\\');
		$parts = explode('\\', $name);
		$alias = end($parts);
		$next  = $nameAt + 1;
		$count = count($tokens);
		while ($next < $count && $tokens[$next] !== ';' && $tokens[$next] !== '{') {
			if (is_array($tokens[$next]) === true && $tokens[$next][0] === T_AS) {
				$aliasAt = self::nextSignificant(tokens: $tokens, from: $next + 1);
				if ($aliasAt !== null && is_array($tokens[$aliasAt]) === true) {
					$alias = $tokens[$aliasAt][1];
				}
			}

			$next++;
		}

		if ($name === '' || ($next < $count && $tokens[$next] === '{')) {
			return null;
		}

		return ['name' => $name, 'alias' => $alias];

	}//end readImport()


	/**
	 * Resolve a class name as written to its fully qualified name.
	 *
	 * @param string                $name      The name as written.
	 * @param string                $namespace The file's namespace.
	 * @param array<string, string> $imports   Lower-cased alias to imported name.
	 *
	 * @return string The fully qualified name, without a leading backslash.
	 */
	private static function resolve(string $name, string $namespace, array $imports): string {
		$name = trim($name);
		if (str_starts_with($name, '\\') === true) {
			return ltrim($name, '\\');
		}

		$parts = explode('\\', $name);
		$first = strtolower($parts[0]);
		if (isset($imports[$first]) === true) {
			$parts[0] = $imports[$first];
			return implode('\\', $parts);
		}

		return ltrim($namespace.'\\'.$name, '\\');

	}//end resolve()


	/**
	 * Read the parameter names of the list that starts at the next `(`.
	 *
	 * Only variables at the list's own nesting level are parameters; a
	 * default value or an attribute argument sits one level deeper.
	 *
	 * @param array<int, mixed> $tokens The token list.
	 * @param int               $from   The index after the method name.
	 *
	 * @return list<string> The parameter names without the `$`.
	 */
	private static function readParams(array $tokens, int $from): array {
		$params = [];
		$level  = 0;
		$count  = count($tokens);
		for ($i = $from; $i < $count; $i++) {
			$token = $tokens[$i];
			if ($token === '(' || $token === '[' || (is_array($token) === true && $token[0] === T_ATTRIBUTE)) {
				$level++;
				continue;
			}

			if ($token === ')' || $token === ']') {
				$level--;
				if ($level === 0) {
					break;
				}

				continue;
			}

			if ($level === 1 && is_array($token) === true && $token[0] === T_VARIABLE) {
				$params[] = substr($token[1], 1);
			}
		}

		return $params;

	}//end readParams()


	/**
	 * Whether the function at an index is declared public.
	 *
	 * A method without a visibility keyword is public.
	 *
	 * @param array<int, mixed> $tokens     The token list.
	 * @param int               $functionAt The index of the `function` token.
	 *
	 * @return bool True when the method is public.
	 */
	private static function isPublic(array $tokens, int $functionAt): bool {
		for ($i = $functionAt - 1; $i >= 0; $i--) {
			$token = $tokens[$i];
			if (is_array($token) === false) {
				return true;
			}

			if ($token[0] === T_PRIVATE || $token[0] === T_PROTECTED) {
				return false;
			}

			if ($token[0] === T_PUBLIC) {
				return true;
			}

			$modifiers = [T_STATIC, T_ABSTRACT, T_FINAL, T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];
			if (in_array($token[0], $modifiers, true) === false) {
				return true;
			}
		}

		return true;

	}//end isPublic()


	/**
	 * The index of the next token that is not whitespace or a comment.
	 *
	 * @param array<int, mixed> $tokens The token list.
	 * @param int               $from   The index to start at.
	 *
	 * @return int|null The index, or null at the end.
	 */
	private static function nextSignificant(array $tokens, int $from): ?int {
		$count = count($tokens);
		for ($i = $from; $i < $count; $i++) {
			if (self::isNoise(token: $tokens[$i]) === false) {
				return $i;
			}
		}

		return null;

	}//end nextSignificant()


	/**
	 * The index of the previous token that is not whitespace or a comment.
	 *
	 * @param array<int, mixed> $tokens The token list.
	 * @param int               $from   The index to start at.
	 *
	 * @return int|null The index, or null at the start.
	 */
	private static function previousSignificant(array $tokens, int $from): ?int {
		for ($i = $from; $i >= 0; $i--) {
			if (self::isNoise(token: $tokens[$i]) === false) {
				return $i;
			}
		}

		return null;

	}//end previousSignificant()


	/**
	 * Whether a token is whitespace or a comment.
	 *
	 * @param mixed $token The token.
	 *
	 * @return bool True for whitespace and comments.
	 */
	private static function isNoise(mixed $token): bool {
		return is_array($token) === true && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true) === true;

	}//end isNoise()


}//end class

<?php

/**
 * An expression language for subscription filters that can call nothing.
 *
 * A subscription's `expression` filter is written by the subscriber and
 * evaluated server-side for every matching event (integriq#967). Symfony's
 * ExpressionLanguage registers `constant()` and `enum()` by default, which
 * read any PHP constant or enum case, and evaluates method calls on any object
 * in the variables. This subclass registers no functions, and the filter
 * hands it plain arrays only, so an expression can compare and combine event
 * fields and do nothing else. New filters should use `jsonlogic`.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Security
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Security;

use RuntimeException;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\ExpressionLanguage\SyntaxError;

/**
 * ExpressionLanguage without functions.
 *
 * @spec openspec/specs/events-cloudevents/spec.md
 */
class FilterExpressionLanguage extends ExpressionLanguage {
	/**
	 * Register no functions: not `constant()`, not `enum()`.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md
	 */
	protected function registerFunctions(): void {
	}//end registerFunctions()

	/**
	 * Evaluate a filter expression against event data reduced to plain arrays and scalars.
	 *
	 * @param string              $expression The subscriber's expression.
	 * @param array<string,mixed> $eventData  The event's fields.
	 *
	 * @return mixed The expression's value; false for an expression that does not
	 *               parse (a function call among them) or calls a method, so it
	 *               matches nothing.
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md
	 */
	public function evaluateFilter(string $expression, array $eventData): mixed {
		$plain = json_decode((string)json_encode($eventData, JSON_PARTIAL_OUTPUT_ON_ERROR), true);
		if (is_array($plain) === false) {
			$plain = [];
		}

		try {
			return $this->evaluate(expression: $expression, values: $plain);
		} catch (SyntaxError | RuntimeException) {
			// Unparsable, or reaching for what is not plain data: matches nothing.
			return false;
		}
	}//end evaluateFilter()
}//end class

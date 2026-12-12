<?php

/**
 * Pass-through shadows of global functions for OCA\Integriq\Service\Sms, switched by FunctionShadow.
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

namespace OCA\Integriq\Service\Sms;

use OCA\Integriq\Tests\Support\FunctionShadow;

if (function_exists('OCA\\Integriq\\Service\\Sms\\preg_replace') === false) {
	/**
	 * Shadow of \preg_replace(); the count stays by reference.
	 *
	 * @param mixed $pattern     The pattern.
	 * @param mixed $replacement The replacement.
	 * @param mixed $subject     The subject.
	 * @param int   $limit       The most replacements per subject.
	 * @param mixed $count       The number of replacements, by reference.
	 *
	 * @return mixed
	 */
	function preg_replace(mixed $pattern, mixed $replacement, mixed $subject, int $limit = -1, mixed &$count = null): mixed {
		if (FunctionShadow::overrides('preg_replace') === false) {
			return \preg_replace($pattern, $replacement, $subject, $limit, $count);
		}

		return FunctionShadow::call('preg_replace', [$pattern, $replacement, $subject, $limit, &$count]);
	}
}

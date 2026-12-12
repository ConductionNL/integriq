<?php

/**
 * The canned answer the namespaced `dns_get_record()` stand-in returns.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Outbound\Identity
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Outbound\Identity;

/**
 * Holds the answer and the lookups made, per test.
 */
final class DnsRecordsFake {

	/**
	 * The answer, or null to use the real lookup.
	 *
	 * @var array|false|null
	 */
	public static array|false|null $answer = null;

	/**
	 * The lookups made while an answer was set: host and type.
	 *
	 * @var list<array{0: string, 1: int}>
	 */
	public static array $asked = [];
}//end class

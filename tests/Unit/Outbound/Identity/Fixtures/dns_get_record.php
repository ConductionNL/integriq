<?php

/**
 * A stand-in for `dns_get_record()` inside the resolver's namespace, so the
 * record parsing is tested without a real DNS lookup.
 *
 * PHP resolves an unqualified function call in a namespace to the namespaced
 * function first. While {@see DnsRecordsFake::$answer} is null the stand-in
 * calls the real function, so nothing else changes behaviour.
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

namespace OCA\Integriq\Outbound\Identity;

use OCA\Integriq\Tests\Unit\Outbound\Identity\DnsRecordsFake;

if (function_exists(__NAMESPACE__ . '\\dns_get_record') === false) {
	/**
	 * The canned answer while one is set, the real lookup otherwise.
	 *
	 * @param string $hostname The host.
	 * @param int    $type     The record type.
	 *
	 * @return array|false The records.
	 */
	function dns_get_record(string $hostname, int $type = DNS_ANY): array|false {
		if (DnsRecordsFake::$answer === null) {
			return \dns_get_record($hostname, $type);
		}

		DnsRecordsFake::$asked[] = [$hostname, $type];

		return DnsRecordsFake::$answer;
	}//end dns_get_record()
}

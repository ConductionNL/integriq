<?php

/**
 * Unit tests for ReplyStuurgegevens
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service\StufZkn
 *
 * @author    Conduction B.V. <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\StufZkn;

use OCA\Integriq\Service\StufZkn\ReplyStuurgegevens;
use PHPUnit\Framework\TestCase;

/**
 * The organisations of a StUF reply header.
 */
class ReplyStuurgegevensTest extends TestCase {

	public function testOrganisationsAreKeyedBySenderAndReceiver(): void {
		$header = new ReplyStuurgegevens(berichtcode: 'Bv03', crossRefnummer: 'X-1', zenderOrganisation: 'Gemeente A', ontvangerOrganisation: 'Gemeente B');

		$this->assertSame(['zender' => 'Gemeente A', 'ontvanger' => 'Gemeente B'], $header->organisations());
	}
}

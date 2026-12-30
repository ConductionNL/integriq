<?php

/**
 * Tests for PdokSourceDescriptor, the source row a PDOK adapter describes itself with.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Sources\Pdok
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Sources\Pdok;

use OCA\Integriq\Sources\Pdok\PdokSourceDescriptor;
use PHPUnit\Framework\TestCase;

/**
 * The row carries every described field and ships dormant: no auth, disabled, behind the
 * PDOK feature flag.
 */
final class PdokSourceDescriptorTest extends TestCase {
	/**
	 * The row holds the described fields plus the dormant defaults.
	 *
	 * @return void
	 */
	public function testTheRowHoldsTheFieldsAndShipsDormant(): void {
		$descriptor = new PdokSourceDescriptor(
			id: 'pdok-bag-wfs',
			category: 'geo',
			adapterClass: 'OCA\\Integriq\\Sources\\Pdok\\PdokWfsSourceAdapter',
			name: 'BAG (WFS)',
			description: 'Addresses and buildings',
			subCategory: 'wfs',
			location: 'https://service.pdok.nl/lv/bag/wfs/v2_0',
			type: 'api',
			documentation: 'https://www.pdok.nl/introductie/-/article/basisregistratie-adressen-en-gebouwen-ba-1'
		);

		self::assertSame(
			[
				'id'            => 'pdok-bag-wfs',
				'name'          => 'BAG (WFS)',
				'description'   => 'Addresses and buildings',
				'category'      => 'geo',
				'subCategory'   => 'wfs',
				'adapterClass'  => 'OCA\\Integriq\\Sources\\Pdok\\PdokWfsSourceAdapter',
				'location'      => 'https://service.pdok.nl/lv/bag/wfs/v2_0',
				'type'          => 'api',
				'documentation' => 'https://www.pdok.nl/introductie/-/article/basisregistratie-adressen-en-gebouwen-ba-1',
				'auth'          => 'none',
				'isEnabled'     => false,
				'reference'     => 'pdok.feature_flag',
			],
			$descriptor->toArray()
		);
	}//end testTheRowHoldsTheFieldsAndShipsDormant()
}//end class

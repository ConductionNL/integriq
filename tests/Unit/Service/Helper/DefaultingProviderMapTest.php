<?php

/**
 * Unit tests for DefaultingProviderMap.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Helper
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Helper;

use OCA\Integriq\Service\Helper\DefaultingProviderMap;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Shipped bindings keep their fixed ids, others register under their own, and the default answers the rest.
 *
 * @spec openspec/specs/fsc-connectivity/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-transport
 */
#[CoversClass(DefaultingProviderMap::class)]
final class DefaultingProviderMapTest extends TestCase {

	/**
	 * A binding answering the given id.
	 *
	 * @param string $providerId The id.
	 *
	 * @return object
	 */
	private static function binding(string $providerId): object {
		return new class ($providerId) {
			public function __construct(private string $providerId) {
			}

			public function getProviderId(): string {
				return $this->providerId;
			}
		};
	}//end binding()

	/**
	 * Another binding is chosen by its own id, and the shipped ones by their fixed ids.
	 *
	 * @return void
	 */
	public function testEachBindingAnswersItsId(): void {
		$log = self::binding('');
		$rest = self::binding('');
		$outway = self::binding('outway');
		$map = new DefaultingProviderMap('log', ['log' => $log, 'rest' => $rest], [$outway]);

		$this->assertSame($outway, $map->resolve(['provider' => 'outway']));
		$this->assertSame($rest, $map->resolve(['provider' => 'rest']));
		$this->assertSame($log, $map->resolve(['provider' => 'log']));
	}//end testEachBindingAnswersItsId()

	/**
	 * No provider, an unknown one or a value that is not a string gets the default.
	 *
	 * @return void
	 */
	public function testTheDefaultAnswersEverythingElse(): void {
		$log = self::binding('');
		$map = new DefaultingProviderMap('log', ['log' => $log, 'rest' => self::binding('')]);

		$this->assertSame($log, $map->resolve([]));
		$this->assertSame($log, $map->resolve(['provider' => 'nobody']));
		$this->assertSame($log, $map->resolve(['provider' => ['rest']]));
		$this->assertSame($log, $map->resolve(['provider' => null]));
	}//end testTheDefaultAnswersEverythingElse()

	/**
	 * A binding cannot take a shipped id, a registered one or an empty one.
	 *
	 * @return void
	 */
	public function testATakenOrEmptyIdIsRefused(): void {
		$rest = self::binding('');
		$map = new DefaultingProviderMap('log', ['log' => self::binding(''), 'rest' => $rest]);

		$this->assertTrue($map->add(self::binding('outway')));
		$this->assertFalse($map->add(self::binding('outway')));
		$this->assertFalse($map->add(self::binding('rest')));
		$this->assertFalse($map->add(self::binding('')));
		$this->assertSame($rest, $map->resolve(['provider' => 'rest']));
	}//end testATakenOrEmptyIdIsRefused()
}//end class

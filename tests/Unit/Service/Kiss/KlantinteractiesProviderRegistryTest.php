<?php

/**
 * Unit tests for KlantinteractiesProviderRegistry.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Kiss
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

namespace OCA\Integriq\Tests\Unit\Service\Kiss;

use OCA\Integriq\Service\Kiss\KlantinteractiesProviderInterface;
use OCA\Integriq\Service\Kiss\KlantinteractiesClient;
use OCA\Integriq\Service\Kiss\KlantinteractiesProviderRegistry;
use OCA\Integriq\Service\Kiss\LogKlantinteractiesProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A source's `configuration.provider` picks its binding from the registry.
 *
 * @spec openspec/specs/kiss-kcc-bridge/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-backend
 */
#[CoversClass(KlantinteractiesProviderRegistry::class)]
final class KlantinteractiesProviderRegistryTest extends TestCase {

	private LogKlantinteractiesProvider $log;

	private KlantinteractiesClient $rest;

	/**
	 * The two shipped bindings, doubled.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->log = $this->createStub(LogKlantinteractiesProvider::class);
		$this->rest = $this->createStub(KlantinteractiesClient::class);
	}//end setUp()

	/**
	 * A binding with its own provider id.
	 *
	 * @param string $providerId The id.
	 *
	 * @return KlantinteractiesProviderInterface
	 */
	private function binding(string $providerId): KlantinteractiesProviderInterface {
		$binding = $this->createStub(KlantinteractiesProviderInterface::class);
		$binding->method('getProviderId')->willReturn($providerId);

		return $binding;
	}//end binding()

	/**
	 * A third backend is chosen by its id, with nothing changed but its registration.
	 *
	 * @return void
	 */
	public function testAThirdBackendIsSelectableByItsProviderId(): void {
		$outway = $this->binding('outway');
		$registry = new KlantinteractiesProviderRegistry($this->log, $this->rest, [$outway]);

		$this->assertSame($outway, $registry->resolve(['provider' => 'outway']));
	}//end testAThirdBackendIsSelectableByItsProviderId()

	/**
	 * A binding registered later is chosen the same way.
	 *
	 * @return void
	 */
	public function testABindingAddedLaterIsSelectable(): void {
		$registry = new KlantinteractiesProviderRegistry($this->log, $this->rest);
		$outway = $this->binding('outway');

		$this->assertTrue($registry->add($outway));
		$this->assertSame($outway, $registry->resolve(['provider' => 'outway']));
	}//end testABindingAddedLaterIsSelectable()

	/**
	 * The shipped bindings keep their ids, and log is the default for no or an unknown provider.
	 *
	 * @return void
	 */
	public function testTheShippedBindingsAndTheDefaultStay(): void {
		$registry = new KlantinteractiesProviderRegistry($this->log, $this->rest, [$this->binding('outway')]);

		$this->assertSame($this->rest, $registry->resolve(['provider' => 'rest']));
		$this->assertSame($this->log, $registry->resolve(['provider' => 'log']));
		$this->assertSame($this->log, $registry->resolve([]));
		$this->assertSame($this->log, $registry->resolve(['provider' => 'nobody-registered-this']));
	}//end testTheShippedBindingsAndTheDefaultStay()

	/**
	 * A binding cannot take a shipped id or an empty one.
	 *
	 * @return void
	 */
	public function testATakenOrEmptyIdIsNotRegistered(): void {
		$registry = new KlantinteractiesProviderRegistry($this->log, $this->rest);

		$this->assertFalse($registry->add($this->binding('rest')));
		$this->assertFalse($registry->add($this->binding('')));
		$this->assertSame($this->rest, $registry->resolve(['provider' => 'rest']));
	}//end testATakenOrEmptyIdIsNotRegistered()
}//end class

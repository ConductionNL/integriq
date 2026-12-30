<?php

/**
 * Unit tests for FscProviderRegistry.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Fsc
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

namespace OCA\Integriq\Tests\Unit\Service\Fsc;

use OCA\Integriq\Service\Fsc\FscConnectivityProviderInterface;
use OCA\Integriq\Service\Fsc\FscDirectoryClient;
use OCA\Integriq\Service\Fsc\FscProviderRegistry;
use OCA\Integriq\Service\Fsc\LogFscConnectivityProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A source's `configuration.provider` picks its binding from the registry.
 *
 * @spec openspec/specs/fsc-connectivity/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-transport
 */
#[CoversClass(FscProviderRegistry::class)]
final class FscProviderRegistryTest extends TestCase {

	private LogFscConnectivityProvider $log;

	private FscDirectoryClient $rest;

	/**
	 * The two shipped bindings, doubled.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->log = $this->createStub(LogFscConnectivityProvider::class);
		$this->rest = $this->createStub(FscDirectoryClient::class);
	}//end setUp()

	/**
	 * A binding with its own provider id.
	 *
	 * @param string $providerId The id.
	 *
	 * @return FscConnectivityProviderInterface
	 */
	private function binding(string $providerId): FscConnectivityProviderInterface {
		$binding = $this->createStub(FscConnectivityProviderInterface::class);
		$binding->method('getProviderId')->willReturn($providerId);

		return $binding;
	}//end binding()

	/**
	 * A third transport is chosen by its id, with nothing changed but its registration.
	 *
	 * @return void
	 */
	public function testAThirdTransportIsSelectableByItsProviderId(): void {
		$outway = $this->binding('outway');
		$registry = new FscProviderRegistry($this->log, $this->rest, [$outway]);

		$this->assertSame($outway, $registry->resolve(['provider' => 'outway']));
	}//end testAThirdTransportIsSelectableByItsProviderId()

	/**
	 * A binding registered later is chosen the same way.
	 *
	 * @return void
	 */
	public function testABindingAddedLaterIsSelectable(): void {
		$registry = new FscProviderRegistry($this->log, $this->rest);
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
		$registry = new FscProviderRegistry($this->log, $this->rest, [$this->binding('outway')]);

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
		$registry = new FscProviderRegistry($this->log, $this->rest);

		$this->assertFalse($registry->add($this->binding('rest')));
		$this->assertFalse($registry->add($this->binding('')));
		$this->assertSame($this->rest, $registry->resolve(['provider' => 'rest']));
	}//end testATakenOrEmptyIdIsNotRegistered()
}//end class

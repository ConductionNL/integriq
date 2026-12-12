<?php

/**
 * Unit tests for the case lookup and orphan cleanup guards of ZgwDocumentDelivery.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\CaseSystem
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\CaseSystem;

use OCA\Integriq\Service\CaseSystem\CallServiceCaseSystemTransport;
use OCA\Integriq\Service\CaseSystem\CaseSystemRefusal;
use OCA\Integriq\Service\CaseSystem\ZgwDocumentDelivery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

/**
 * Case lookup refusals and the silent orphan cleanup.
 */
#[CoversClass(ZgwDocumentDelivery::class)]
class ZgwDocumentDeliveryGuardsTest extends TestCase {

	/**
	 * @var CallServiceCaseSystemTransport&MockObject
	 */
	private CallServiceCaseSystemTransport $transport;

	/**
	 * @var ZgwDocumentDelivery
	 */
	private ZgwDocumentDelivery $delivery;

	/**
	 * Build the delivery over a mocked transport.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->transport = $this->createMock(CallServiceCaseSystemTransport::class);
		$this->delivery  = new ZgwDocumentDelivery($this->transport);
	}//end setUp()

	/**
	 * Invoke a private method.
	 *
	 * @param string $method The method.
	 * @param array  $args   Named arguments.
	 *
	 * @return mixed
	 */
	private function call(string $method, array $args): mixed {
		return (new ReflectionMethod(ZgwDocumentDelivery::class, $method))->invokeArgs($this->delivery, $args);
	}//end call()

	/**
	 * A case named by identificatie without a Zaken source is refused before any call.
	 *
	 * @return void
	 */
	public function testCaseByIdentificatieNeedsAZakenSource(): void {
		$this->transport->expects($this->never())->method('send');
		$this->expectException(CaseSystemRefusal::class);
		$this->expectExceptionMessage('The delivery names a case but no Zaken API source (zakenSource).');
		$this->call('withCaseUrl', ['settings' => ['zaakIdentificatie' => 'ZAAK-1']]);
	}//end testCaseByIdentificatieNeedsAZakenSource()

	/**
	 * A case answered without an url is refused.
	 *
	 * @return void
	 */
	public function testCaseAnsweredWithoutAddressIsRefused(): void {
		$this->transport->method('send')->willReturn(['status' => 200, 'data' => ['results' => [['identificatie' => 'ZAAK-1']]], 'raw' => '']);
		$this->expectException(CaseSystemRefusal::class);
		$this->expectExceptionMessage('The Zaken API answered case ZAAK-1 without an address.');
		$this->call('withCaseUrl', ['settings' => ['zaakIdentificatie' => 'ZAAK-1', 'zakenSource' => 'zrc']]);
	}//end testCaseAnsweredWithoutAddressIsRefused()

	/**
	 * A found case fills the settings' zaakUrl.
	 *
	 * @return void
	 */
	public function testCaseFoundFillsTheUrl(): void {
		$this->transport->expects($this->once())->method('send')
			->with('zrc', 'GET', '/zaken', ['query' => ['identificatie' => 'ZAAK-1']])
			->willReturn(['status' => 200, 'data' => [['url' => 'https://zrc/z/1']], 'raw' => '']);
		$settings = $this->call('withCaseUrl', ['settings' => ['zaakIdentificatie' => 'ZAAK-1', 'zakenSource' => 'zrc']]);
		$this->assertSame('https://zrc/z/1', $settings['zaakUrl']);
	}//end testCaseFoundFillsTheUrl()

	/**
	 * A failing orphan cleanup is swallowed after the unlock attempt.
	 *
	 * @return void
	 */
	public function testFailingOrphanCleanupIsSwallowed(): void {
		$calls = [];
		$this->transport->method('send')->willReturnCallback(
			function (string $source, string $method, string $address) use (&$calls): array {
				$calls[] = $method . ' ' . $address;
				throw new RuntimeException('unreachable');
			}
		);

		$this->assertNull($this->call('removeOrphan', ['documenten' => 'drc', 'url' => 'https://drc/doc/1/', 'lock' => 'L']));
		$this->assertSame(['POST https://drc/doc/1/unlock'], $calls);
	}//end testFailingOrphanCleanupIsSwallowed()
}//end class

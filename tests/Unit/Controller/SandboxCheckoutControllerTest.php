<?php

/**
 * Unit tests for SandboxCheckoutController.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/payment-sandbox-checkout/tasks.md#task-2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\SandboxCheckoutController;
use OCA\Integriq\Service\PaymentIntentServiceInterface;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\IRequest;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The sandbox checkout settles and returns the payer, or answers 404 (REQ-LPP-010).
 *
 * @spec openspec/changes/payment-sandbox-checkout/specs/live-payment-providers/spec.md#requirement-a-log-provider-payment-is-settled-on-the-sandbox-checkout-req-lpp-010
 */
class SandboxCheckoutControllerTest extends TestCase {

	/**
	 * Build the controller around a payments service stub.
	 *
	 * @param PaymentIntentServiceInterface $payments The payments service.
	 *
	 * @return SandboxCheckoutController
	 */
	private function controller(PaymentIntentServiceInterface $payments): SandboxCheckoutController {
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('getAbsoluteURL')->willReturn('https://nc.example/');

		return new SandboxCheckoutController(
			'integriq',
			$this->createMock(IRequest::class),
			$payments,
			$urlGenerator,
			$this->createMock(LoggerInterface::class)
		);

	}//end controller()

	/**
	 * A settled payment sends the payer to its return address with a 303.
	 *
	 * @return void
	 */
	public function testASettledPaymentRedirectsToItsReturnAddress(): void {
		$payments = $this->createMock(PaymentIntentServiceInterface::class);
		$payments->expects($this->once())->method('settleSandboxPayment')->with('MOCK-PAY-1-0123456789abcdef')
			->willReturn(['result' => 'applied', 'redirectUrl' => 'https://portal.example/done']);

		$response = $this->controller(payments: $payments)->pay(id: 'MOCK-PAY-1-0123456789abcdef');

		$this->assertInstanceOf(RedirectResponse::class, $response);
		$this->assertSame(Http::STATUS_SEE_OTHER, $response->getStatus());
		$this->assertSame('https://portal.example/done', $response->getRedirectURL());

	}//end testASettledPaymentRedirectsToItsReturnAddress()

	/**
	 * A return address that is not an absolute http(s) address sends the payer to the instance root.
	 *
	 * @return void
	 */
	public function testAnUnusableReturnAddressFallsBackToTheRoot(): void {
		$payments = $this->createMock(PaymentIntentServiceInterface::class);
		$payments->method('settleSandboxPayment')->willReturn(['result' => 'noop', 'redirectUrl' => 'javascript:alert(1)']);

		$response = $this->controller(payments: $payments)->pay(id: 'MOCK-PAY-1-0123456789abcdef');

		$this->assertSame('https://nc.example/', $response->getRedirectURL());

	}//end testAnUnusableReturnAddressFallsBackToTheRoot()

	/**
	 * Nothing to settle, or a failure, answers 404.
	 *
	 * @return void
	 */
	public function testNothingToSettleAnswers404(): void {
		$payments = $this->createMock(PaymentIntentServiceInterface::class);
		$payments->method('settleSandboxPayment')->willReturnOnConsecutiveCalls(null, $this->throwException(new RuntimeException('boom')));

		$controller = $this->controller(payments: $payments);
		foreach (['MOCK-PAY-1', 'MOCK-PAY-2-0123456789abcdef'] as $id) {
			$response = $controller->pay(id: $id);
			$this->assertInstanceOf(JSONResponse::class, $response);
			$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		}

	}//end testNothingToSettleAnswers404()
}//end class

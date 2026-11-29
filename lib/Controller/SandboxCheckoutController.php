<?php

/**
 * Integriq Sandbox Checkout Controller.
 *
 * The checkout page of the log payment provider. Opening it settles a
 * log-provider payment as paid, through the same status path a verified
 * webhook takes, and sends the payer back to the payment's return address,
 * so a sandbox or CI instance can walk a payment from raised to paid. A
 * payment on any other provider, or an unknown id, is never settled and
 * answers 404 (REQ-LPP-010).
 *
 * @category Controller
 * @package  OCA\Integriq\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/changes/payment-sandbox-checkout/tasks.md#task-2
 */

declare(strict_types=1);

namespace OCA\Integriq\Controller;

use OCA\Integriq\Service\PaymentIntentServiceInterface;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\IRequest;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Settles a log-provider payment when its payer opens the sandbox checkout.
 *
 * @SuppressWarnings(PHPMD.ShortVariable)
 *
 * @spec openspec/changes/payment-sandbox-checkout/tasks.md#task-2
 */
class SandboxCheckoutController extends Controller {
	/**
	 * Constructor.
	 *
	 * @param string                        $appName      App identifier ("integriq").
	 * @param IRequest                      $request      Current request.
	 * @param PaymentIntentServiceInterface $payments     Settles the payment.
	 * @param IURLGenerator                 $urlGenerator The instance root, when a payment has no return address.
	 * @param LoggerInterface               $logger       Logs a failed settle.
	 */
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly PaymentIntentServiceInterface $payments,
		private readonly IURLGenerator $urlGenerator,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(appName: $appName, request: $request);
	}//end __construct()

	/**
	 * Settle the log-provider payment and send the payer back.
	 *
	 * Public by design: it is the provider's hosted checkout page, which the
	 * payer opens without a Nextcloud session. Only a log-provider payment
	 * (which charges nobody) with an unguessable id is ever settled.
	 *
	 * @param string $id The provider payment id from the checkout address.
	 *
	 * @return RedirectResponse|JSONResponse A 303 to the return address, or 404.
	 *
	 * @spec openspec/changes/payment-sandbox-checkout/tasks.md#task-2
	 */
	#[NoCSRFRequired]
	#[PublicPage]
	#[AnonRateLimit(limit: 30, period: 60)]
	public function pay(string $id): RedirectResponse|JSONResponse {
		try {
			$settled = $this->payments->settleSandboxPayment(providerPaymentId: $id);
		} catch (Throwable $e) {
			$this->logger->warning('integriq: sandbox checkout could not settle the payment', ['error' => $e->getMessage()]);
			$settled = null;
		}

		if ($settled === null) {
			return new JSONResponse(['error' => 'not found'], Http::STATUS_NOT_FOUND);
		}

		$response = new RedirectResponse($this->returnAddress(redirectUrl: $settled['redirectUrl']));
		$response->setStatus(Http::STATUS_SEE_OTHER);

		return $response;
	}//end pay()

	/**
	 * The payment's return address when it is an absolute http(s) address, else the instance root.
	 *
	 * @param string $redirectUrl The stored return address.
	 *
	 * @return string
	 */
	private function returnAddress(string $redirectUrl): string {
		$scheme = strtolower((string)parse_url($redirectUrl, PHP_URL_SCHEME));
		if (filter_var($redirectUrl, FILTER_VALIDATE_URL) !== false && in_array($scheme, ['http', 'https'], true) === true) {
			return $redirectUrl;
		}

		return $this->urlGenerator->getAbsoluteURL('/');
	}//end returnAddress()
}//end class

<?php

/**
 * Integriq WalletOfferConcluded Event.
 *
 * Dispatched when an EUDI wallet holder claims a credential offer: the wallet
 * presented its access token and proof of possession, and the credential was
 * issued. A consumer app (learniq/scholiq) matches the offer by
 * `getExternalReference()`, the offer uuid it got back from `createOffer`
 * (the last segment of `credentialOfferUri`), and records the claim.
 *
 * @category Event
 * @package  OCA\Integriq\Event
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/eudi-wallet-credential-issuance/spec.md#requirement-issuance-reports-the-claim-to-the-offering-consumer-req-eudi-010
 */

declare(strict_types=1);

namespace OCA\Integriq\Event;

use OCP\EventDispatcher\Event;

/**
 * A wallet holder claimed a credential offer.
 *
 * @spec openspec/specs/eudi-wallet-credential-issuance/spec.md#requirement-issuance-reports-the-claim-to-the-offering-consumer-req-eudi-010
 */
class WalletOfferConcludedEvent extends Event {

	/**
	 * The wallet holder claimed the offer and the credential was issued.
	 */
	public const STATUS_CLAIMED = 'claimed';

	/**
	 * Constructor.
	 *
	 * @param string $offerId    The credential offer's uuid.
	 * @param string $consumerId The consumer that created the offer.
	 * @param string $status     The outcome, {@see self::STATUS_CLAIMED}.
	 * @param string $format     The issued credential's format.
	 */
	public function __construct(
		private readonly string $offerId,
		private readonly string $consumerId,
		private readonly string $status,
		private readonly string $format,
	) {
		parent::__construct();

	}//end __construct()

	/**
	 * The offer uuid the consumer correlates on.
	 *
	 * @return string
	 */
	public function getExternalReference(): string {
		return $this->offerId;

	}//end getExternalReference()

	/**
	 * The credential offer's uuid.
	 *
	 * @return string
	 */
	public function getOfferId(): string {
		return $this->offerId;

	}//end getOfferId()

	/**
	 * The consumer that created the offer.
	 *
	 * @return string
	 */
	public function getConsumerId(): string {
		return $this->consumerId;

	}//end getConsumerId()

	/**
	 * The outcome.
	 *
	 * @return string
	 */
	public function getStatus(): string {
		return $this->status;

	}//end getStatus()

	/**
	 * The issued credential's format (`dc+sd-jwt` or `jwt_vc_json`).
	 *
	 * @return string
	 */
	public function getFormat(): string {
		return $this->format;

	}//end getFormat()
}//end class

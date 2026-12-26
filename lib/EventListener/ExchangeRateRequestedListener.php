<?php

/**
 * Integriq ExchangeRateRequested listener.
 *
 * Answers a sibling app's rate question from the stored ECB euro reference
 * rates (sources-ecb-exchange-rates, design D2). The answer goes into the
 * event's result slot; a question that cannot be answered gets a refusal
 * and never an exception.
 *
 * @category EventListener
 * @package  OCA\Integriq\EventListener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/changes/archive/2026-11-21-sources-ecb-exchange-rates/specs/exchange-rate-source/spec.md#requirement-a-sibling-app-asks-for-a-rate-on-a-date-req-fx-002
 */

declare(strict_types=1);

namespace OCA\Integriq\EventListener;

use OCA\Integriq\Event\ExchangeRateRequestedEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Runs the question through ExchangeRateService and writes the answer.
 *
 * @template-implements IEventListener<Event>
 *
 * @spec openspec/changes/archive/2026-11-21-sources-ecb-exchange-rates/specs/exchange-rate-source/spec.md#requirement-a-sibling-app-asks-for-a-rate-on-a-date-req-fx-002
 */
class ExchangeRateRequestedListener implements IEventListener {

	/**
	 * Constructor.
	 *
	 * @param ExchangeRateService $rates  Answers a pair on a date.
	 * @param LoggerInterface     $logger Records a question that could not be answered.
	 *
	 * @spec openspec/changes/archive/2026-11-21-sources-ecb-exchange-rates/specs/exchange-rate-source/spec.md#requirement-a-sibling-app-asks-for-a-rate-on-a-date-req-fx-002
	 */
	public function __construct(
		private readonly ExchangeRateService $rates,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Answer the question.
	 *
	 * @param Event $event The dispatched event.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-21-sources-ecb-exchange-rates/specs/exchange-rate-source/spec.md#requirement-a-sibling-app-asks-for-a-rate-on-a-date-req-fx-002
	 */
	public function handle(Event $event): void {
		if (($event instanceof ExchangeRateRequestedEvent) === false) {
			return;
		}

		$this->answer(event: $event);

	}//end handle()

	/**
	 * Quote the rate and put the result or the refusal on the event.
	 *
	 * @param ExchangeRateRequestedEvent $event The question.
	 *
	 * @return void
	 */
	private function answer(ExchangeRateRequestedEvent $event): void {
		$answer = $this->quote(event: $event);
		if ($answer === null) {
			return;
		}

		if (isset($answer['result']) === true) {
			$event->setResult($answer['result']);
			return;
		}

		$this->refuse(event: $event, refusal: $answer['refusal']);
	}//end answer()

	/**
	 * Ask the stored rates for a quote; when they cannot be read, refuse the question and answer null.
	 *
	 * @param ExchangeRateRequestedEvent $event The question.
	 *
	 * @return array<string, mixed>|null The quote (a result or a refusal), or null when the question was refused.
	 */
	private function quote(ExchangeRateRequestedEvent $event): ?array {
		try {
			return $this->rates->quote(
				baseCurrency: $event->getBaseCurrency(),
				quoteCurrency: $event->getQuoteCurrency(),
				asOf: $event->getAsOf(),
				maxAgeDays: $event->getMaxAgeDays()
			);
		} catch (Throwable $e) {
			$this->unavailable(event: $event, error: $e);
			return null;
		}
	}//end quote()

	/**
	 * Log that the stored rates could not be read and refuse the question as unavailable.
	 *
	 * @param ExchangeRateRequestedEvent $event The question.
	 * @param Throwable                  $error Why the rates could not be read.
	 *
	 * @return void
	 */
	private function unavailable(ExchangeRateRequestedEvent $event, Throwable $error): void {
		$this->logger->warning(
			'Integriq: an exchange rate question could not be answered',
			self::contextOf(event: $event) + ['error' => $error->getMessage()]
		);
		$event->setRefusal(
			code: ExchangeRateService::REFUSAL_UNAVAILABLE,
			reason: 'The stored exchange rates could not be read.'
		);
	}//end unavailable()

	/**
	 * Log a refused quote and put its refusal on the event.
	 *
	 * @param ExchangeRateRequestedEvent $event   The question.
	 * @param array<string, mixed>       $refusal The refusal: code, reason and newestDate.
	 *
	 * @return void
	 */
	private function refuse(ExchangeRateRequestedEvent $event, array $refusal): void {
		$this->logger->info('Integriq: an exchange rate question was refused (' . $refusal['code'] . ')', self::contextOf(event: $event));
		$event->setRefusal(
			code: (string)$refusal['code'],
			reason: (string)$refusal['reason'],
			newestDate: $refusal['newestDate']
		);
	}//end refuse()

	/**
	 * The log context of a question.
	 *
	 * @param ExchangeRateRequestedEvent $event The question.
	 *
	 * @return array<string, mixed> The calling app, the currencies and the date.
	 */
	private static function contextOf(ExchangeRateRequestedEvent $event): array {
		return [
			'sourceApp'     => $event->getSourceApp(),
			'baseCurrency'  => $event->getBaseCurrency(),
			'quoteCurrency' => $event->getQuoteCurrency(),
			'asOf'          => $event->getAsOf(),
		];
	}//end contextOf()
}//end class

<?php

/**
 * Integriq TrainingCompanyLookupRequested Listener.
 *
 * Answers a sibling app's training company lookup on the event it dispatched.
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
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-28-sources-sbb-training-company-lookup/specs/training-company-lookup/spec.md#requirement-a-sibling-app-asks-whether-a-company-is-a-recognised-training-company-req-tcl-001
 */

declare(strict_types=1);

namespace OCA\Integriq\EventListener;

use OCA\Integriq\Event\TrainingCompanyLookupRequestedEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Runs the lookup and writes the answer or the refusal on the event.
 *
 * @template-implements IEventListener<Event>
 *
 * @spec openspec/changes/archive/2026-11-28-sources-sbb-training-company-lookup/specs/training-company-lookup/spec.md#requirement-a-sibling-app-asks-whether-a-company-is-a-recognised-training-company-req-tcl-001
 */
class TrainingCompanyLookupRequestedListener implements IEventListener {

	/**
	 * Constructor.
	 *
	 * @param TrainingCompanyLookupService $lookup Looks the company up.
	 * @param LoggerInterface              $logger Records refusals by code, never the number.
	 */
	public function __construct(
		private readonly TrainingCompanyLookupService $lookup,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Answer or refuse the lookup.
	 *
	 * @param Event $event The dispatched event.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-28-sources-sbb-training-company-lookup/specs/training-company-lookup/spec.md#requirement-a-missing-or-disabled-source-is-a-named-refusal-req-tcl-002
	 */
	public function handle(Event $event): void {
		if (($event instanceof TrainingCompanyLookupRequestedEvent) === false) {
			return;
		}

		$context = ['sourceApp' => $event->getSourceApp(), 'source' => (string)($event->getRequest()['source'] ?? '')];
		try {
			$result = $this->lookup->lookup(request: $event->getRequest());
		} catch (Throwable $error) {
			$this->logger->warning('Integriq: a training company lookup failed', $context + ['error' => $error->getMessage()]);
			$event->refuse(code: TrainingCompanyLookupService::REFUSAL_UNAVAILABLE, reason: 'The training company source did not answer.');
			return;
		}

		if (isset($result['refusal']) === true) {
			$this->logger->info('Integriq: a training company lookup was refused (' . $result['refusal']['code'] . ')', $context);
			$event->refuse(code: $result['refusal']['code'], reason: $result['refusal']['reason']);
			return;
		}

		$event->setAnswer(answer: ($result['answer'] ?? ['found' => false, 'erkenningNumber' => null, 'endDate' => null]));
	}//end handle()
}//end class

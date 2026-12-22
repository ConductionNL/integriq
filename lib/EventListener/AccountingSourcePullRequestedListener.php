<?php

/**
 * Accounting Source Pull Requested Listener
 *
 * Answers AccountingSourcePullRequestedEvent with a page of the app's
 * accounting source or a structured refusal; it never throws to the caller and
 * never leaves the event unanswered.
 *
 * @category EventListener
 * @package  OCA\Integriq\EventListener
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
 * @spec openspec/changes/eboekhouden-shillinq-package/specs/accounting-source-pull/spec.md#requirement-a-sibling-apps-accounting-source-pull-runs-the-linked-sources-pull-flow-req-asp-001
 */

declare(strict_types=1);

namespace OCA\Integriq\EventListener;

use OCA\Integriq\Event\AccountingSourcePullRequestedEvent;
use OCA\Integriq\Service\AccountingSource\AccountingSourcePullService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The listener for the accounting-source pull command.
 *
 * @template-implements IEventListener<AccountingSourcePullRequestedEvent>
 *
 * @spec openspec/changes/eboekhouden-shillinq-package/specs/accounting-source-pull/spec.md#requirement-a-sibling-apps-accounting-source-pull-runs-the-linked-sources-pull-flow-req-asp-001
 */
class AccountingSourcePullRequestedListener implements IEventListener {

	/**
	 * The pull failed in a way the service did not answer.
	 *
	 * @var string
	 */
	public const PULL_FAILED = 'pull-failed';

	/**
	 * Constructor.
	 *
	 * @param AccountingSourcePullService $service Reads the page.
	 * @param LoggerInterface             $logger  Records a failure.
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/accounting-source-pull/spec.md#requirement-a-sibling-apps-accounting-source-pull-runs-the-linked-sources-pull-flow-req-asp-001
	 */
	public function __construct(
		private readonly AccountingSourcePullService $service,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Handle one pull request.
	 *
	 * @param Event $event The dispatched event.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/accounting-source-pull/spec.md#requirement-a-sibling-apps-accounting-source-pull-runs-the-linked-sources-pull-flow-req-asp-001
	 */
	public function handle(Event $event): void {
		if (($event instanceof AccountingSourcePullRequestedEvent) === false) {
			return;
		}

		try {
			$answer = $this->service->pull(
				app: $event->getSourceApp(),
				connectionKey: $event->getConnectionKey(),
				cursor: $event->getCursor(),
				periodFrom: $event->getPeriodFrom(),
				periodTo: $event->getPeriodTo(),
				bounds: ['pageLimit' => $event->getPageLimit(), 'masterData' => $event->readsMasterData()]
			);
		} catch (Throwable $e) {
			$context = ['app' => $event->getSourceApp(), 'connection' => $event->getConnectionKey(), 'error' => $e::class];
			$this->logger->error('Integriq: an accounting-source pull failed', $context);
			$event->refuse(code: self::PULL_FAILED, reason: 'The accounting source could not be read.');
			return;
		}

		if (isset($answer['refusal']) === true) {
			$event->refuse(code: (string) $answer['refusal']['code'], reason: (string) $answer['refusal']['reason']);
			return;
		}

		$event->setPage(page: $answer);
	}//end handle()
}//end class

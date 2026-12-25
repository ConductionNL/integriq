<?php

/**
 * Integriq exchange gate client.
 *
 * Asks the app that owns an exchange job whether the job may run. Fails
 * closed on every path that is not an explicit allow.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Exchange
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Exchange;

use DateTime;
use OCA\Integriq\Adapters\Support\SupplierCallException;
use OCA\Integriq\Event\ExchangeGateRequestedEvent;
use OCP\App\IAppManager;
use OCP\EventDispatcher\IEventDispatcher;
use Psr\Log\LoggerInterface;

/**
 * The gate hook (design D2).
 *
 * Duck-typed on the owning app's id: the app is asked only when it is
 * enabled, and only through ExchangeGateRequestedEvent. Never over HTTP: a
 * scheduled run has no session, so a server-side call to the owning app's
 * `/api/exchange-gates/{jobId}` route would be refused and every job would
 * stay refused (ADR-041).
 *
 * @spec openspec/specs/exchange-jobs/spec.md#requirement-req-003-integriq-asks-the-owning-app-before-a-job-runs-and-fails-closed
 */
class ExchangeGateClient {

	public const DECISION_ALLOW = 'allow';

	public const DECISION_REFUSE = 'refuse';

	public const CODE_OWNER_MISSING = 'gate-owner-missing';

	public const CODE_APP_ABSENT = 'gate-app-absent';

	public const CODE_UNANSWERED = 'gate-unanswered';

	public const CODE_ERROR = 'gate-error';

	public const CODE_REFUSED = 'gate-refused';

	/**
	 * Constructor.
	 *
	 * @param IEventDispatcher $dispatcher The event dispatcher.
	 * @param IAppManager      $appManager To check the owning app is enabled.
	 * @param LoggerInterface  $logger     Logger for gate failures.
	 * @param OneRosterClassRosterRead $rosterRead Reads a class-roster import's classes from its source.
	 */
	public function __construct(
		private readonly IEventDispatcher $dispatcher,
		private readonly IAppManager $appManager,
		private readonly LoggerInterface $logger,
		private readonly OneRosterClassRosterRead $rosterRead,
	) {

	}//end __construct()

	/**
	 * Ask the owning app whether a job may run.
	 *
	 * @param string              $jobId The job's uuid.
	 * @param array<string,mixed> $job   The job's data.
	 *
	 * @return array{decision: string, code: string, reason: string, checkedAt: string, records: array<int, array<string, mixed>>}
	 *     The decision; `records` is what may leave and is never persisted.
	 *
	 * @spec openspec/specs/exchange-jobs/spec.md#requirement-req-003-integriq-asks-the-owning-app-before-a-job-runs-and-fails-closed
	 */
	public function ask(string $jobId, array $job): array {
		$ownerRefusal = $this->ownerRefusal(ownerApp: (string)($job['ownerApp'] ?? ''));
		if ($ownerRefusal !== null) {
			return $ownerRefusal;
		}

		$event   = $this->gateEvent(jobId: $jobId, job: $job);
		$failure = $this->dispatchGate(event: $event);
		if ($failure !== null) {
			return $failure;
		}

		return $this->decisionOf(event: $event);

	}//end ask()

	/**
	 * Refuse a job that names no owning app, or whose owning app is not enabled.
	 *
	 * @param string $ownerApp The owning app id.
	 *
	 * @return array|null The refusal, or null when the owning app may be asked.
	 */
	private function ownerRefusal(string $ownerApp): ?array {
		if ($ownerApp === '') {
			return $this->refusal(code: self::CODE_OWNER_MISSING, reason: 'The job names no owning app.');
		}

		if ($this->appManager->isEnabledForUser($ownerApp) === false) {
			return $this->refusal(
				code: self::CODE_APP_ABSENT,
				reason: sprintf('The owning app "%s" is not installed or not enabled.', $ownerApp)
			);
		}

		return null;

	}//end ownerRefusal()

	/**
	 * The gate event the owning app answers for this job.
	 *
	 * @param string              $jobId The job's uuid.
	 * @param array<string,mixed> $job   The job's data.
	 *
	 * @return ExchangeGateRequestedEvent The event.
	 */
	private function gateEvent(string $jobId, array $job): ExchangeGateRequestedEvent {
		$scope = $job['exchangeScope'] ?? [];
		if (is_array($scope) === false) {
			$scope = [];
		}

		return new ExchangeGateRequestedEvent(
			jobId: $jobId,
			ownerApp: (string)($job['ownerApp'] ?? ''),
			target: (string)($job['exchangeTarget'] ?? ''),
			direction: (string)($job['exchangeDirection'] ?? ''),
			ownerRef: (string)($job['ownerRef'] ?? ''),
			scope: $scope
		);

	}//end gateEvent()

	/**
	 * The records of a job that reads them from a source instead of the gate.
	 *
	 * A `class-roster` import reads the school's classes from the OneRoster
	 * source its scope names (`source`, and `externalSource`, the slug when
	 * absent), after the owning app allowed it. Other jobs answer null and keep
	 * the records the gate allowed. Nothing read is stored.
	 *
	 * @param array<string,mixed> $job The job's data.
	 *
	 * @return array{records: array<int, array<string, mixed>>, failure: array{code: string, detail: string}|null}|null
	 *     The read records, or the failure that ends the job; null when the job does not read a source.
	 *
	 * @spec openspec/changes/class-roster-import-target/specs/exchange-jobs/spec.md#requirement-a-class-roster-import-job-reads-the-schools-classes-from-the-oneroster-source-its-scope-names
	 */
	public function sourceRecords(array $job): ?array {
		if ((string)($job['exchangeTarget'] ?? '') !== 'class-roster' || (string)($job['exchangeDirection'] ?? '') !== 'import') {
			return null;
		}

		[$slug, $externalSource] = $this->scopeSources(scope: ($job['exchangeScope'] ?? []));
		if ($slug === '') {
			return ['records' => [], 'failure' => ['code' => 'source-missing', 'detail' => 'The job\'s scope names no source to read.']];
		}

		try {
			return ['records' => $this->rosterRead->records(sourceSlug: $slug, externalSource: $externalSource), 'failure' => null];
		} catch (SupplierCallException $exception) {
			return ['records' => [], 'failure' => ['code' => 'source-read-failed', 'detail' => $exception->getMessage()]];
		}

	}//end sourceRecords()

	/**
	 * The source slug and external source a job's scope names.
	 *
	 * @param mixed $scope The job's scope.
	 *
	 * @return array{0: string, 1: string} The slug (empty when none) and the external source (the slug when none).
	 *
	 * @spec openspec/changes/class-roster-import-target/specs/exchange-jobs/spec.md#requirement-a-class-roster-import-job-reads-the-schools-classes-from-the-oneroster-source-its-scope-names
	 */
	private function scopeSources(mixed $scope): array {
		$slug = '';
		$externalSource = '';
		if (is_array($scope) === true) {
			$slug = $scope['source'] ?? '';
			$externalSource = $scope['externalSource'] ?? '';
		}

		if (is_string($slug) === false || $slug === '') {
			return ['', ''];
		}

		if (is_string($externalSource) === false || $externalSource === '') {
			$externalSource = $slug;
		}

		return [$slug, $externalSource];
	}//end scopeSources()

	/**
	 * Dispatch the gate event; a failing listener refuses the job.
	 *
	 * @param ExchangeGateRequestedEvent $event The gate event.
	 *
	 * @return array|null The refusal when the gate failed, otherwise null.
	 */
	private function dispatchGate(ExchangeGateRequestedEvent $event): ?array {
		try {
			$this->dispatcher->dispatchTyped($event);
		} catch (\Throwable $exception) {
			return $this->gateFailure(event: $event, exception: $exception);
		}

		return null;

	}//end dispatchGate()

	/**
	 * Log a gate listener that threw, and refuse with `gate-error`.
	 *
	 * @param ExchangeGateRequestedEvent $event     The gate event.
	 * @param \Throwable                 $exception What the listener threw.
	 *
	 * @return array<string, mixed> The refusal.
	 */
	private function gateFailure(ExchangeGateRequestedEvent $event, \Throwable $exception): array {
		$this->logger->warning(
			'[ExchangeGateClient] the gate of ' . $event->getOwnerApp() . ' failed for job ' . $event->getJobId() . ': ' . $exception->getMessage()
		);
		return $this->refusal(
			code: self::CODE_ERROR,
			reason: sprintf('The gate of "%s" failed: %s', $event->getOwnerApp(), $exception->getMessage())
		);

	}//end gateFailure()

	/**
	 * The decision the owning app's answer gives.
	 *
	 * @param ExchangeGateRequestedEvent $event The answered (or unanswered) gate event.
	 *
	 * @return array{decision: string, code: string, reason: string, checkedAt: string, records: array<int, array<string, mixed>>}
	 */
	private function decisionOf(ExchangeGateRequestedEvent $event): array {
		if ($event->isAnswered() === false) {
			return $this->refusal(
				code: self::CODE_UNANSWERED,
				reason: sprintf('The owning app "%s" did not answer the gate.', $event->getOwnerApp())
			);
		}

		if ($event->isAllowed() === false) {
			return $this->ownersRefusal(event: $event);
		}

		return $this->allowance(event: $event);

	}//end decisionOf()

	/**
	 * The decision recorded when the owning app lets the exchange through.
	 *
	 * @param ExchangeGateRequestedEvent $event The answered gate event.
	 *
	 * @return array<string,mixed> The allow decision.
	 */
	private function allowance(ExchangeGateRequestedEvent $event): array {
		return [
			'decision' => self::DECISION_ALLOW,
			'code' => '',
			'reason' => '',
			'checkedAt' => (new DateTime())->format('c'),
			'records' => $event->getRecords(),
		];

	}//end allowance()

	/**
	 * The owning app's own refusal, with the generic code when it gave none.
	 *
	 * @param ExchangeGateRequestedEvent $event The refused gate event.
	 *
	 * @return array{decision: string, code: string, reason: string, checkedAt: string, records: array<int, array<string, mixed>>}
	 */
	private function ownersRefusal(ExchangeGateRequestedEvent $event): array {
		$refusal = ($event->getRefusal() ?? []);
		$code    = (string)($refusal['code'] ?? '');
		if ($code === '') {
			$code = self::CODE_REFUSED;
		}

		return $this->refusal(code: $code, reason: (string)($refusal['reason'] ?? ''));

	}//end ownersRefusal()

	/**
	 * Build a refusal.
	 *
	 * @param string $code   The refusal code.
	 * @param string $reason The reason.
	 *
	 * @return array{decision: string, code: string, reason: string, checkedAt: string, records: array<int, array<string, mixed>>}
	 */
	private function refusal(string $code, string $reason): array {
		return [
			'decision' => self::DECISION_REFUSE,
			'code' => $code,
			'reason' => $reason,
			'checkedAt' => (new DateTime())->format('c'),
			'records' => [],
		];

	}//end refusal()
}//end class

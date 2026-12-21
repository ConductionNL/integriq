<?php

/**
 * Reads a synchronization's source one page at a time for the source-paginate step.
 *
 * @category Flow
 * @package  OCA\Integriq\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/changes/source-paginate-page-at-a-time/specs/flow-sync-steps/spec.md#requirement-source-paginate-reads-one-page-at-a-time-req-spp-004
 */

declare(strict_types=1);

namespace OCA\Integriq\Flow;

use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Service\SynchronizationServiceInterface;
use OCA\Integriq\Service\Synchronization\SourceReadScope;
use OCA\OpenRegister\Service\Flow\FlowSuspension;
use OCP\IL10N;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Throwable;

/**
 * Reads page after page, or the one page a cursor loop names, through the page seam; every page a sub-step.
 */
final class SourcePageReader {

	/**
	 * Describe the reader.
	 *
	 * @param SynchronizationServiceInterface $service The page seam.
	 * @param IL10N                           $l10n    Translations.
	 * @param LoggerInterface                 $logger  Run diagnostics.
	 */
	public function __construct(
		private readonly SynchronizationServiceInterface $service,
		private readonly IL10N $l10n,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Read page after page until the source has no next page, a page fails, or the source's page limit is reached.
	 *
	 * A failed page ends the read and marks it incomplete without discarding
	 * the pages before it: a failure is never the end of the source (REQ-009),
	 * and the sweep downstream refuses an incomplete read.
	 *
	 * @param array              $synchronization The synchronization.
	 * @param SourcePaginateRead $read            The step's read settings.
	 * @param SourceReadScope|null $scope         The item's template variables and cursor key.
	 *
	 * @return array{pages: list<array{objects: array, page: int}>, fetchInfo: array<string, mixed>}
	 *
	 * @throws FlowNodeException When a page read throws.
	 *
	 * @spec openspec/changes/source-paginate-page-at-a-time/specs/flow-sync-steps/spec.md#requirement-source-paginate-reads-one-page-at-a-time-req-spp-004
	 */
	public function readEveryPage(array $synchronization, SourcePaginateRead $read, ?SourceReadScope $scope=null): array {
		$limit = max(1, (int)(((array)($synchronization['sourceConfig'] ?? []))['maxPages'] ?? SynchronizationService::DEFAULT_MAX_PAGES));
		$fetchInfo = ['complete' => true, 'pagesFetched' => 0, 'failureReason' => null];
		$pages = [];
		$cursor = null;
		do {
			$answer = $this->fetchPage(synchronization: $synchronization, read: $read, number: ($fetchInfo['pagesFetched'] + 1), cursor: $cursor, scope: $scope);
			$fetchInfo['pagesFetched']++;
			$cursor = $answer['next'];
			if ($answer['failed'] === true) {
				$fetchInfo = array_merge($fetchInfo, ['complete' => false, 'failureReason' => 'page_fetch_failed', 'failureStatus' => $answer['status']]);
				break;
			}

			$pages[] = ['objects' => $answer['objects'], 'page' => $answer['page']];
			if ($answer['failureReason'] !== null) {
				$fetchInfo = array_merge($fetchInfo, ['complete' => false, 'failureReason' => $answer['failureReason']]);
			}
		} while ($cursor !== null && $fetchInfo['pagesFetched'] < $limit);

		if ($cursor !== null && $fetchInfo['complete'] === true) {
			// A next page exists past the source's page limit: an unknown part of the source was never seen.
			$fetchInfo = array_merge($fetchInfo, ['complete' => false, 'failureReason' => 'max_pages_reached']);
		}

		return ['pages' => $pages, 'fetchInfo' => $fetchInfo];
	}//end readEveryPage()

	/**
	 * Read the one page a cursor loop's cursor names and tell the loop where the next page starts.
	 *
	 * Its items say the read is complete only on the last page; a page that
	 * fails ends the loop and fails this step under its `onError` policy.
	 * Without a loop cursor this reads nothing.
	 *
	 * @param array              $synchronization The synchronization.
	 * @param SourcePaginateRead $read            The step's read settings.
	 * @param SourceReadScope|null $scope         The item's template variables and cursor key.
	 *
	 * @return array{pages: list<array{objects: array, page: int}>, fetchInfo: array<string, mixed>}
	 *
	 * @throws FlowNodeException When the page fails or its read throws.
	 *
	 * @spec openspec/changes/source-paginate-page-at-a-time/specs/flow-sync-steps/spec.md#requirement-source-paginate-reads-one-page-per-pass-of-a-cursor-loop-req-spp-002
	 */
	public function readOnePage(array $synchronization, SourcePaginateRead $read, ?SourceReadScope $scope=null): array {
		if ($read->cursor === null) {
			return ['pages' => [], 'fetchInfo' => ['pagesFetched' => 0]];
		}

		$current = $read->cursor->current();
		if (is_array($current) === false) {
			$current = null;
		}

		try {
			$answer = $this->fetchPage(synchronization: $synchronization, read: $read, number: (int)($current['page'] ?? 1), cursor: $current, scope: $scope);
		} catch (FlowNodeException $exception) {
			$read->cursor->last();
			throw $exception;
		}

		if ($answer['failed'] === true) {
			$read->cursor->last();
			throw $this->failedPage(answer: $answer, reference: $read->reference);
		}

		$read->cursor->next(cursor: $answer['next']);
		$last = ($answer['next'] === null);
		$reason = $answer['failureReason'];
		if ($reason === null && $last === false) {
			$reason = 'read_continues';
		}

		return [
			'pages' => [['objects' => $answer['objects'], 'page' => $answer['page']]],
			'fetchInfo' => [
				'complete' => ($last === true && $answer['complete'] === true),
				'pagesFetched' => 1,
				'failureReason' => $reason,
			],
		];
	}//end readOnePage()

	/**
	 * The failure of a page the source answered with an error, under a cursor loop.
	 *
	 * @param array  $answer    The page answer.
	 * @param string $reference The synchronization reference.
	 *
	 * @return FlowNodeException The failure.
	 */
	private function failedPage(array $answer, string $reference): FlowNodeException {
		return new FlowNodeException(
			message: $this->l10n->t(
				'Page %1$s of synchronization "%2$s" could not be read: the source answered with status %3$s.',
				[(string)$answer['page'], $reference, (string)($answer['status'] ?? 'none')]
			),
			details: ['kind' => 'page', 'synchronization' => $reference, 'page' => $answer['page'], 'status' => $answer['status']]
		);
	}//end failedPage()

	/**
	 * Read one page through the page seam, recorded as a sub-step of this step.
	 *
	 * @param array              $synchronization The synchronization.
	 * @param SourcePaginateRead $read            The step's read settings.
	 * @param int                $number          The page number in this read, from 1.
	 * @param array|null         $cursor          The page's cursor, or null for the first page.
	 * @param SourceReadScope|null $scope         The item's template variables and cursor key.
	 *
	 * @return array{objects: array, page: int, endpoint: string, failed: bool, status: int|null,
	 *               complete: bool, failureReason: string|null, next: array|null}
	 *
	 * @throws FlowNodeException When the read throws.
	 *
	 * @spec openspec/changes/source-paginate-page-at-a-time/specs/flow-sync-steps/spec.md#requirement-every-source-page-is-a-sub-step-of-its-step-req-spp-003
	 */
	private function fetchPage(array $synchronization, SourcePaginateRead $read, int $number, ?array $cursor, ?SourceReadScope $scope=null): array {
		$trace = new SourcePageTrace(context: $read->context, number: $number);
		try {
			$answer = $this->service->fetchSourcePage(synchronization: $synchronization, cursor: $cursor, scope: $scope);
		} catch (TooManyRequestsHttpException $rateLimited) {
			// Not a failure and not something to retry immediately. Caught
			// ahead of the generic handler so it can never become a node
			// failure that an `onError: continue` policy skips past.
			$trace->threw(error: $rateLimited);
			throw $this->suspendUntilTheLimitLifts(exception: $rateLimited, reference: $read->reference);
		} catch (Throwable $exception) {
			$trace->threw(error: $exception);
			throw $this->fetchFailure(exception: $exception, reference: $read->reference);
		}

		$trace->read(answer: $answer);

		return [
			'objects' => $this->objectList(objects: (array)($answer['objects'] ?? []), synchronization: $synchronization),
			'page' => (int)($answer['page'] ?? $number),
			'endpoint' => (string)($answer['endpoint'] ?? ''),
			'failed' => (($answer['failed'] ?? false) === true),
			'status' => ($answer['status'] ?? null),
			'complete' => (($answer['complete'] ?? true) === true),
			'failureReason' => ($answer['failureReason'] ?? null),
			'next' => $this->nextCursor(next: ($answer['next'] ?? null)),
		];
	}//end fetchPage()

	/**
	 * The next page's cursor as the seam answered it, or null.
	 *
	 * @param mixed $next The seam's `next`.
	 *
	 * @return array|null
	 */
	private function nextCursor(mixed $next): ?array {
		if (is_array($next) === false || $next === []) {
			return null;
		}

		return $next;
	}//end nextCursor()

	/**
	 * The failure of a source that could not be read.
	 *
	 * @param Throwable $exception The cause.
	 * @param string    $reference The synchronization reference.
	 *
	 * @return FlowNodeException The failure.
	 */
	public function fetchFailure(Throwable $exception, string $reference): FlowNodeException {
		return new FlowNodeException(
			message: $this->l10n->t(
				'The source of synchronization "%1$s" could not be fetched: %2$s',
				[$reference, $exception->getMessage()]
			),
			details: ['kind' => 'fetch', 'synchronization' => $reference],
			previous: $exception
		);
	}//end fetchFailure()

	/**
	 * The fetched objects as a list, as the legacy run reads them.
	 *
	 * A source configured with `resultsPosition: "_object"` answers with ONE
	 * object, not a list. The legacy run wraps it (`prepareExternObjectList`);
	 * taking its values instead would turn each of its fields into an "object"
	 * of its own (#1968).
	 *
	 * @param array $objects         What the fetch returned.
	 * @param array $synchronization The synchronization record.
	 *
	 * @return array<int, mixed> The objects, as a list.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-a-generated-flow-fetches-exactly-what-the-synchronization-fetches
	 */
	private function objectList(array $objects, array $synchronization): array {
		$resultsPosition = ((array)($synchronization['sourceConfig'] ?? []))['resultsPosition'] ?? null;
		if ($resultsPosition === '_object' && array_is_list($objects) === false) {
			return [$objects];
		}

		return array_values($objects);
	}//end objectList()

	/**
	 * Turn a rate limit into a pause rather than the end of the run.
	 *
	 * The mechanism is `synchronization-run`'s, unchanged and shared rather
	 * than reproduced: same `FlowSuspension`, same 60s–3600s bounds, same
	 * source-supplied reset ({@see FlowRateLimit}). The design moves rate-limit
	 * suspension INTO the fetch step, and a second implementation of it here
	 * would be two clamps that drift.
	 *
	 * @param TooManyRequestsHttpException $exception The refusal, carrying the rate-limit headers.
	 * @param string $reference The authored synchronization reference.
	 *
	 * @return FlowSuspension The suspension to throw.
	 *
	 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md#requirement-a-rate-limited-synchronization-suspends-the-run-instead-of-ending-it
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) FlowRateLimit holds the one shared clamp; an instance would add nothing.
	 */
	private function suspendUntilTheLimitLifts(
		TooManyRequestsHttpException $exception,
		string $reference,
	): FlowSuspension {
		$suspension = FlowRateLimit::suspensionFor(exception: $exception, subject: $reference);

		$this->logger->info(
			'[openconnector.source-paginate] Rate limited; suspending until the limit lifts.',
			[
				'file' => __FILE__,
				'line' => __LINE__,
				'synchronization' => $reference,
				'resumeAt' => $suspension->getResumeAt()?->format('c'),
			]
		);

		return $suspension;
	}//end suspendUntilTheLimitLifts()
}//end class

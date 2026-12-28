<?php

/**
 * One paginated fetch of a source while SynchronizationService reads it.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Synchronization
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Synchronization;

/**
 * Carries the source, the synchronization, the request for the next page and
 * what has been read so far between the stages of
 * SynchronizationService::fetchAllPagesOptimized(), so each stage names the
 * fetch instead of every value it needs.
 *
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-fetch-completeness-tracking-during-source-pagination-req-009
 */
class PagedFetch {

	/**
	 * The endpoint of the next page.
	 *
	 * @var string
	 */
	public string $endpoint = '';

	/**
	 * The request configuration of the next page.
	 *
	 * @var array
	 */
	public array $config = [];

	/**
	 * The page number of the current page.
	 *
	 * @var int
	 */
	public int $currentPage = 1;

	/**
	 * Whether the source paginates by `next` endpoint URLs; null until known.
	 *
	 * @var bool|null
	 */
	public ?bool $usesNextEndpoint = null;

	/**
	 * Whether this is a test run: it reads only the first object.
	 *
	 * @var bool
	 */
	public bool $isTest = false;

	/**
	 * The synchronization's source config, as stored.
	 *
	 * @var array
	 */
	public array $sourceConfig = [];

	/**
	 * The most pages this fetch reads (`maxPages`, as configured).
	 *
	 * @var mixed
	 */
	public mixed $maxPages = null;

	/**
	 * The objects read so far.
	 *
	 * @var array
	 */
	public array $objects = [];

	/**
	 * The number of pages fetched so far.
	 *
	 * @var int
	 */
	public int $pageCount = 0;

	/**
	 * Whether every page of the source was read (REQ-009).
	 *
	 * @var bool
	 */
	public bool $complete = true;

	/**
	 * Why the fetch is incomplete, or null.
	 *
	 * @var string|null
	 */
	public ?string $failureReason = null;

	/**
	 * The HTTP status the failed page answered with, or null.
	 *
	 * @var integer|null
	 */
	public ?int $failureStatus = null;

	/**
	 * One entry per source page read: its number, endpoint, object count and,
	 * for a failed page, its status. This is what makes each page of a read
	 * visible in a run's trace.
	 *
	 * @var list<array{page: int, endpoint: string, objects: int, failed?: bool, status?: int|null}>
	 */
	public array $pageLog = [];

	/**
	 * Record one page read.
	 *
	 * @param array $pageData The page as fetchSinglePageData() answered it.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/source-sync-generics/specs/source-management/spec.md#requirement-synchronizations-page-by-body-token-and-by-link-header-req-src-page
	 */
	public function recordPage(array $pageData): void {
		$entry = [
			'page' => $this->currentPage,
			'endpoint' => $this->endpoint,
			'objects' => count((array)($pageData['objects'] ?? [])),
		];
		if (($pageData['failed'] ?? false) === true) {
			$entry['failed'] = true;
			$entry['status'] = ($pageData['statusCode'] ?? null);
		}

		$this->pageLog[] = $entry;
	}//end recordPage()

	/**
	 * Constructor.
	 *
	 * @param array $source          The data source configuration.
	 * @param array $synchronization The synchronization; its `currentPage` follows the fetch.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-fetch-completeness-tracking-during-source-pagination-req-009
	 */
	public function __construct(
		public readonly array $source,
		public array $synchronization,
	) {
	}//end __construct()

	/**
	 * Move to the next page as getNextPageInfo() described it, keeping its cursor on the synchronization.
	 *
	 * @param array{endpoint: string, config: array, page: int, usesNextEndpoint: bool, cursor?: string} $next The next page.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/sync-cursor-header-pagination/specs/synchronization-engine/spec.md#requirement-a-synchronization-follows-a-next-page-cursor-from-a-response-header
	 */
	public function advanceTo(array $next): void {
		$this->endpoint = $next['endpoint'];
		$this->config = $next['config'];
		$this->currentPage = $next['page'];
		$this->usesNextEndpoint = $next['usesNextEndpoint'];
		$this->synchronization['currentPage'] = $this->currentPage;
		if (isset($next['cursor']) === true) {
			$this->synchronization['currentCursor'] = $next['cursor'];
		}
	}//end advanceTo()

	/**
	 * Stop the fetch before the source was fully read.
	 *
	 * @param string   $reason Why: `page_fetch_failed`, `max_pages_reached` or `memory_ceiling_reached`.
	 * @param int|null $status The HTTP status a failed page answered with.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-fetch-completeness-tracking-during-source-pagination-req-009
	 */
	public function markIncomplete(string $reason, ?int $status=null): void {
		$this->complete = false;
		$this->failureReason = $reason;
		$this->failureStatus = $status;
	}//end markIncomplete()

	/**
	 * The fetch's answer: the objects and the fetch-completeness metadata.
	 *
	 * A read that stopped early answers the cursor of the page it did not read
	 * (the synchronization's `currentCursor`, which a resumed read starts with) as
	 * `resumeCursor`, so the next run starts there; a complete read answers null.
	 *
	 * @return array{objects: array, complete: bool, failureReason: ?string, failureStatus: ?int, pagesFetched: int,
	 *     pageLog: list<array<string, mixed>>, resumeCursor: ?string}
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-fetch-completeness-tracking-during-source-pagination-req-009
	 */
	public function result(): array {
		$resumeCursor = null;
		if ($this->complete === false) {
			$resumeCursor = ($this->synchronization['currentCursor'] ?? null);
		}

		return [
			'objects'       => $this->objects,
			'complete'      => $this->complete,
			'failureReason' => $this->failureReason,
			'failureStatus' => $this->failureStatus,
			'pagesFetched'  => $this->pageCount,
			'pageLog'       => $this->pageLog,
			'resumeCursor'  => $resumeCursor,
		];
	}//end result()
}//end class

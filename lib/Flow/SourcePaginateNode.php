<?php

/**
 * Integriq Source Paginate flow node.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * `openconnector.source-paginate` — the "[Fetch a page]" step of the decomposed
 * synchronization flow. It emits ONE FLOW ITEM PER PAGE, each carrying the
 * page's objects as an array, so every downstream step (`apply-mapping`,
 * `contract`, `object-write`, `contract-commit`) pays the engine's fixed
 * per-item overhead once per page rather than once per object. That is the
 * single most important decision in the design, and this node is where it
 * starts.
 *
 * WHY IT NAMES A SYNCHRONIZATION AND NOT A BARE SOURCE
 * ----------------------------------------------------
 * A node taking `source` + `endpoint` + `query` would look more decomposed and
 * would be strictly worse, for two measured reasons.
 *
 * First, the seam it delegates to —
 * {@see SynchronizationService::fetchSourcePage()} — is keyed on a
 * synchronization array, and for a source it reads whole (a JSONL batch, a
 * source without pagination) it ends by calling `persistSynchronization()`.
 * Handing it an ad-hoc array synthesised from a flow document would therefore
 * SAVE that array as a brand-new Synchronization object: a flow that quietly
 * manufactures reviewable-grade configuration, which is the exact anti-pattern
 * `synchronization-run` and `apply-mapping` refuse in their own docblocks
 * ("this step never creates one"). Naming an existing synchronization makes
 * that same write what it has always been — the page cursor being reset on the
 * object it belongs to.
 *
 * Second, the four sibling page nodes (`apply-mapping` excepted, which is
 * keyed on a mapping) all take `synchronization`: `contract`,
 * `contract-commit` and `contract-sweep` need the SAME synchronization's
 * contract configuration that produced the page. A fetch step keyed on a bare
 * source would make one flow name two different things for one sync, and
 * nothing would check that they agreed.
 *
 * ONE PAGE AT A TIME, EVERY PAGE VISIBLE
 * --------------------------------------
 * The node reads the source through
 * {@see SynchronizationServiceInterface::fetchSourcePage()}, one page per
 * request, from a cursor: page number or offset, `next` link, body token or
 * `Link` header, whatever the synchronization pages by. Every page read is
 * recorded as a sub-step of this step (page number, endpoint, object count,
 * failure, duration), so a run shows each page of the read.
 *
 * Inside a repeat step that pages by cursor (`openregister.iterate` with
 * `paging: cursor`), the node reads ONE page per pass: the page the loop's
 * cursor names, and it tells the loop where the next page starts. The body of
 * the loop then maps and writes that page before the next one is read. Its
 * items say the read is complete only on the last page, so a sweep never
 * takes an unfinished read for a whole one.
 *
 * Standing alone, it reads page after page until the source has no next page
 * (or `sourceConfig.maxPages` is reached, which marks the read incomplete).
 *
 * WHY THERE IS NO `concurrency` KNOB
 * ----------------------------------
 * Pages whose next page is only known from the page before it cannot be read
 * ahead, and a config key the node accepts and never reads reads as a working
 * control that changes nothing. So there is none.
 *
 * WHY IT RAISES INSTEAD OF TRUNCATING
 * -----------------------------------
 * A shortened page list is indistinguishable from a complete one at every
 * downstream step — and the step after this one may DELETE what it did not
 * see. So a fetch that would emit more than `maxPages` items raises, naming
 * the counts, rather than returning a prefix.
 *
 * WHY AN EMPTY SOURCE STILL EMITS ONE ITEM
 * ----------------------------------------
 * Emitting nothing would make "fetched, and the source is empty" identical to
 * "never fetched", and the stale sweep downstream distinguishes exactly those
 * two cases before deleting anything. The empty page is emitted with `count`
 * 0 and the same `fetchInfo` block every other page carries.
 *
 * @category Flow
 * @package  OCA\Integriq\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Flow;

use OCA\Integriq\Service\Synchronization\IncrementalCursorLedger;
use OCA\Integriq\Service\Synchronization\SourceReadScope;
use OCA\Integriq\Service\SynchronizationServiceInterface;
use OCA\OpenRegister\Service\Flow\FlowItems;
use OCA\OpenRegister\Service\Flow\FlowNodeCall;
use OCA\OpenRegister\Service\Flow\FlowPageCursor;
use OCA\OpenRegister\Service\Flow\ICallFlowNode;
use OCA\OpenRegister\Service\Flow\IFlowNodeConfigForm;
use OCA\OpenRegister\Service\Flow\IFlowNodeConfigKeys;
use OCA\OpenRegister\Service\Flow\IFlowReadOnly;
use OCA\OpenRegister\Service\Flow\IFlowNodeLogActions;
use OCP\IL10N;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;
use Throwable;
use UnexpectedValueException;

/**
 * Fetches a synchronization's source and emits one flow item per page.
 *
 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/tasks.md#1-engine-steps-each-a-thin-adapter-over-a-kept-service
 */
class SourcePaginateNode implements
	ICallFlowNode,
	IFlowNodeConfigKeys,
	IFlowNodeConfigForm,
	IFlowNodeLogActions,
	SourcePaginateNodeInterface,
	IFlowReadOnly
{
	use FlowNodePaletteDefaults;

	/**
	 * Palette icon: app and image path.
	 */
	private const PALETTE_ICON = ['integriq', 'flow-synchronization-run.svg'];

	use SynchronizationLogActions;

	/**
	 * How many objects one emitted page carries by default.
	 *
	 * The design's batching knob, and the only number an operator should ever
	 * need to tune: it decides the size of the single contract SELECT, the
	 * single bulk write and the single contract upsert each downstream step
	 * performs.
	 *
	 * @var int
	 */
	public const DEFAULT_PAGE_SIZE = 100;

	/**
	 * The default ceiling on emitted page items.
	 *
	 * Part of the node's contract: changing it alters behaviour for every flow
	 * that never sets `maxPages`, so it follows the breaking-change policy.
	 *
	 * @var int
	 */
	public const DEFAULT_MAX_PAGES = 1000;

	/**
	 * Constructor.
	 *
	 * @param SynchronizationServiceInterface $synchronizationService The existing fetch engine.
	 * @param FlowOwner $flowOwner Fail-closed run-owner resolution.
	 * @param IL10N $l10n Translations.
	 * @param IURLGenerator $urlGenerator For the palette icon.
	 * @param LoggerInterface $logger Run diagnostics.
	 * @param IncrementalCursorLedger $cursorLedger The cursors the run's reads propose.
	 */
	public function __construct(
		private readonly SynchronizationServiceInterface $synchronizationService,
		private readonly FlowOwner $flowOwner,
		private readonly IL10N $l10n,
		private readonly IURLGenerator $urlGenerator,
		private readonly LoggerInterface $logger,
		private readonly IncrementalCursorLedger $cursorLedger,
	) {

	}//end __construct()

	/**
	 * Palette name.
	 *
	 * @return string The display name.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function getDisplayName(): string {
		return $this->l10n->t('Fetch pages from a source');
	}//end getDisplayName()

	/**
	 * Palette description.
	 *
	 * @return string The description.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function getDescription(): string {
		return $this->l10n->t(
			'Fetch a synchronization\'s source and emit one item per page, each carrying that page\'s objects.'
		);

	}//end getDescription()

	/**
	 * The node's whole config vocabulary.
	 *
	 * Every key here is read by `execute()`. There is deliberately no
	 * `concurrency`, `endpoint`, `query`, `method` or `headers`: the first has
	 * nothing to bound in v1 and the rest belong to the synchronization's own
	 * `sourceConfig`, which is versioned and reviewable where a flow document
	 * is not (see the class docblock).
	 *
	 * @return array<int, string> The accepted top-level config keys.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function configKeys(): array {
		return [
			'synchronization',
			'pageSize',
			'maxPages',
			'output',
			'onError',
			'variables',
			'cursorKey',
		];
	}//end configKeys()

	/**
	 * The fields this node's configuration is edited through.
	 *
	 * @return array<int, array<string, mixed>> The field descriptions.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function configForm(): array {
		return [
			[
				'key' => 'synchronization',
				'label' => $this->l10n->t('Synchronization'),
				'type' => 'select',
				'help' => $this->l10n->t('The synchronization whose source this step fetches.'),
				'required' => true,
				'optionsFrom' => '/apps/openregister/api/objects/integriq/synchronization',
			],
			...$this->sizeFields(),
			...$this->outputFields(),
		];
	}//end configForm()

	/**
	 * The page size and page ceiling fields.
	 *
	 * @return array<int, array<string, mixed>> The field descriptions.
	 */
	private function sizeFields(): array {
		return [
			[
				'key' => 'pageSize',
				'label' => $this->l10n->t('Page size'),
				'type' => 'number',
				'help' => $this->l10n->t(
					'How many objects one emitted page carries. This is the batching knob for every '
					. 'downstream step. Defaults to %1$s.',
					[(string)self::DEFAULT_PAGE_SIZE]
				),
			],
			[
				'key' => 'maxPages',
				'label' => $this->l10n->t('Maximum pages'),
				'type' => 'number',
				'help' => $this->l10n->t(
					'Ceiling on the number of page items this step may emit. A fetch above it fails '
					. 'rather than returning a shortened list. Defaults to %1$s.',
					[(string)self::DEFAULT_MAX_PAGES]
				),
			],
		];
	}//end sizeFields()

	/**
	 * The output key, error policy and cursor key fields.
	 *
	 * @return array<int, array<string, mixed>> The field descriptions.
	 */
	private function outputFields(): array {
		return [
			[
				'key' => 'output',
				'label' => $this->l10n->t('Output key'),
				'type' => 'text',
				'help' => $this->l10n->t(
					'Item key the page is written under. Leave empty to make the page the item itself.'
				),
			],
			[
				'key' => 'onError',
				'label' => $this->l10n->t('On error'),
				'type' => 'text',
				'help' => $this->l10n->t(
					'What a failed fetch does to the run: stop, continue or dead_letter.'
				),
			],
			[
				'key' => 'cursorKey',
				'label' => $this->l10n->t('Cursor key'),
				'type' => 'text',
				'help' => $this->l10n->t(
					'Keeps a cursor of its own per value, like "{{ repository }}", so one synchronization reads many '
					. 'repositories or projects. Leave empty to use the synchronization\'s own cursor.'
				),
			],
		];
	}//end outputFields()

	/**
	 * Reject a configuration the author cannot have meant, at flow-save time.
	 *
	 * @param array $config The step's authored configuration.
	 *
	 * @return void
	 *
	 * @throws UnexpectedValueException When the configuration is unusable.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function validateConfig(array $config): void {
		FlowConfigGuard::assertNoForbiddenFields(config: $config, l10n: $this->l10n);
		FlowNodeSupport::assertReference(config: $config, key: 'synchronization', l10n: $this->l10n);

		$this->assertWholeNumber(config: $config, key: 'pageSize');
		$this->assertWholeNumber(config: $config, key: 'maxPages');

		if (array_key_exists('output', $config) === true) {
			FlowConfigGuard::assertOutputKeyAllowed(outputKey: (string)$config['output'], l10n: $this->l10n);
		}

		FlowNodeSupport::assertOnError(config: $config, l10n: $this->l10n);

		if (array_key_exists('variables', $config) === true
			&& (is_array($config['variables']) === false || ($config['variables'] !== [] && array_is_list($config['variables']) === true))
		) {
			throw new UnexpectedValueException(
				$this->l10n->t('The "variables" field must be an object of names and values, like {"repository": "{{ repository }}"}.')
			);
		}

		if (array_key_exists('cursorKey', $config) === true && is_string($config['cursorKey']) === false) {
			throw new UnexpectedValueException($this->l10n->t('The "cursorKey" field must be text.'));
		}

	}//end validateConfig()

	/**
	 * Fetch the source and fan out its pages, in the run owner's context.
	 *
	 * @param FlowNodeCall $call The input items, the step's configuration and the run context.
	 *
	 * @return array One output item per fetched page, per input item.
	 *
	 * @throws FlowNodeException On a failure the `onError` policy does not absorb.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function execute(FlowNodeCall $call): array {
		// An empty branch fetches nothing and produces no items — the filter
		// contract, not a failure, so it short-circuits before the owner is
		// resolved: there is nothing to attribute.
		if ($call->items === []) {
			return [];
		}

		$this->validateConfig(config: $call->config);

		$owner = $this->flowOwner->resolve(context: $call->context, nodeId: self::NODE_ID);

		return $this->flowOwner->runAs(
			user: $owner,
			callback: function () use ($call) {
				return $this->paginateForEachItem(call: $call);
			}
		);

	}//end execute()

	/**
	 * Read the source once per input item and emit that read's pages.
	 *
	 * Inside a repeat step that pages by cursor, one page is read per pass,
	 * for the first input item only: the cursor belongs to the loop, not to
	 * an item.
	 *
	 * A `FlowSuspension` raised by the rate-limit path is deliberately NOT
	 * caught here: only `FlowNodeException` is. A suspension is neither a
	 * failure nor a completion, and absorbing it into an `onError: continue`
	 * item would read as "this source had nothing" rather than "this source
	 * would not let us look" — the precise misreading that let nine shards
	 * starve while the run reported success.
	 *
	 * @param FlowNodeCall $call The input items, the step's configuration and the run context.
	 *
	 * @return array The output items.
	 *
	 * @throws FlowNodeException When a fetch fails and the policy is `stop`.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 * @spec openspec/changes/source-paginate-page-at-a-time/specs/flow-sync-steps/spec.md#requirement-source-paginate-reads-one-page-per-pass-of-a-cursor-loop-req-spp-002
	 */
	private function paginateForEachItem(FlowNodeCall $call): array {
		$read = $this->readFor(call: $call);
		$onError = FlowNodeSupport::onErrorPolicy(config: $call->config, context: $call->context);

		$items = array_values($call->items);
		if ($read->cursor !== null) {
			$items = array_slice($items, 0, 1);
		}

		$emitted = [];
		$totals = ['objects' => 0, 'pages' => 0, 'sourcePages' => 0, 'errors' => 0];
		foreach ($items as $index => $item) {
			$itemRead = $read->forScope(scope: $this->scopeFor(config: $call->config, item: $item));
			try {
				$result = $this->pagesFor(item: $item, index: $index, read: $itemRead);
				foreach (['objects', 'pages', 'sourcePages'] as $bucket) {
					$totals[$bucket] += $result[$bucket];
				}

				$emitted = array_merge($emitted, $result['items']);
			} catch (FlowNodeException $exception) {
				$emitted[] = $this->absorbFailure(exception: $exception, failed: [$item, $index, $read, $itemRead], onError: $onError);

				// Counted so a run whose every fetch failed does not report
				// the same `objects 0 / pages 0` as an empty source.
				$totals['errors']++;
			}//end try
		}//end foreach

		$this->reportFetch(context: $call->context, totals: $totals);

		return $emitted;
	}//end paginateForEachItem()

	/**
	 * Report what a paginate step fetched, failures included.
	 *
	 * @param array<string, mixed> $context The node context.
	 * @param array<string, int>   $totals  The `objects`, `pages`, `sourcePages` and `errors` counted.
	 *
	 * @return void
	 */
	private function reportFetch(array $context, array $totals): void {
		FlowNodeSupport::report(
			context: $context,
			key: 'fetch',
			report: $this->reportBuckets(
				objects: $totals['objects'],
				pages: $totals['pages'],
				sourcePages: $totals['sourcePages'],
				errors: $totals['errors']
			)
		);

	}//end reportFetch()

	/**
	 * The read of one paginate step: the source reference, the paging limits, the step id and the loop cursor.
	 *
	 * @param FlowNodeCall $call The step's configuration and run context.
	 *
	 * @return SourcePaginateRead The read.
	 */
	private function readFor(FlowNodeCall $call): SourcePaginateRead {
		$config = $call->config;

		return new SourcePaginateRead(
			reference: trim((string)$config['synchronization']),
			pageSize: (int)($config['pageSize'] ?? self::DEFAULT_PAGE_SIZE),
			maxPages: (int)($config['maxPages'] ?? self::DEFAULT_MAX_PAGES),
			outputKey: trim((string)($config['output'] ?? '')),
			stepId: FlowNodeSupport::stepId(config: $config, context: $call->context, nodeId: self::NODE_ID),
			context: $call->context,
			cursor: $this->loopCursor(context: $call->context)
		);

	}//end readFor()

	/**
	 * Log a failed fetch, hold its cursor and answer the item that carries the error, or stop the run.
	 *
	 * `dead_letter` is treated like `continue`: the item carries explicit error state and the
	 * dead-letter capture itself is engine-side wiring.
	 *
	 * @param FlowNodeException $exception The failure.
	 * @param array             $failed    The item, its index, the step's read and the read of the item's scope.
	 * @param string            $onError   The step's error policy.
	 *
	 * @return array The item carrying the error.
	 *
	 * @throws FlowNodeException When the policy is `stop`.
	 */
	private function absorbFailure(FlowNodeException $exception, array $failed, string $onError): array {
		[$item, $index, $read, $itemRead] = $failed;

		$this->logFetchFailure(exception: $exception, stepId: $read->stepId, reference: $read->reference);
		$this->cursor()->hold(read: $itemRead);

		if ($onError === 'stop') {
			throw $exception;
		}

		return $this->errorItem(
			item: $item,
			index: $index,
			stepId: $read->stepId,
			reference: $read->reference,
			exception: $exception
		);

	}//end absorbFailure()

	/**
	 * The page cursor of a repeat step that pages by cursor, or null when this step reads the source whole.
	 *
	 * An OpenRegister without cursor paging hands no cursor, and the step reads the source whole.
	 *
	 * @param array<string, mixed> $context The node context.
	 *
	 * @return FlowPageCursor|null The cursor.
	 *
	 * @spec openspec/changes/source-paginate-page-at-a-time/specs/flow-sync-steps/spec.md#requirement-source-paginate-reads-one-page-per-pass-of-a-cursor-loop-req-spp-002
	 */
	private function loopCursor(array $context): ?FlowPageCursor {
		if (class_exists(FlowPageCursor::class) === false) {
			return null;
		}

		return FlowPageCursor::fromContext(context: $context);
	}//end loopCursor()

	/**
	 * Read the source for one input item, enforce the page ceiling and build its items.
	 *
	 * @param array              $item  The input item.
	 * @param int                $index The item's index.
	 * @param SourcePaginateRead $read  The step's read settings for this item.
	 *
	 * @return array{items: array, objects: int, pages: int, sourcePages: int}
	 *         The emitted items and this read's totals.
	 *
	 * @throws FlowNodeException When the read fails or the ceiling is exceeded.
	 */
	private function pagesFor(array $item, int $index, SourcePaginateRead $read): array {
		$sourced = $this->sourcedPages(read: $read);
		$chunks = $this->chunks(pages: $sourced['pages'], pageSize: $read->pageSize);

		$this->assertWithinCeiling(
			pageCount: count($chunks),
			maxPages: $read->maxPages,
			stepId: $read->stepId,
			reference: $read->reference
		);

		return [
			'items' => $this->itemsFor(
				chunks: $chunks,
				fetchInfo: $sourced['fetchInfo'],
				item: $item,
				index: $index,
				read: $read
			),
			'objects' => array_sum(array_map(static fn (array $chunk): int => count($chunk['results']), $chunks)),
			'pages' => count($chunks),
			'sourcePages' => (int)$sourced['fetchInfo']['pagesFetched'],
		];
	}//end pagesFor()

	/**
	 * Read the source's pages for one scope, one page under a loop cursor and every page without, and propose the cursor.
	 *
	 * @param SourcePaginateRead $read The read of the scope.
	 *
	 * @return array The `pages` and the `fetchInfo` read.
	 *
	 * @throws FlowNodeException When the read fails.
	 */
	private function sourcedPages(SourcePaginateRead $read): array {
		$synchronization = $this->synchronizationFor(reference: $read->reference);
		$reader          = $this->pageReader();
		$sourced         = $reader->readOnePage(synchronization: $synchronization, read: $read);
		if ($read->cursor === null) {
			$sourced = $reader->readEveryPage(synchronization: $synchronization, read: $read);
		}

		$this->cursor()->proposeRead(read: $read, synchronization: $synchronization, sourced: $sourced);

		return $sourced;

	}//end sourcedPages()




	/**
	 * Resolve the synchronization the step names.
	 *
	 * @param string $reference The authored synchronization reference.
	 *
	 * @return array The synchronization.
	 *
	 * @throws FlowNodeException When it cannot be resolved.
	 */
	private function synchronizationFor(string $reference): array {
		try {
			return $this->synchronizationService->getSynchronization(id: $reference)->jsonSerialize();
		} catch (Throwable $exception) {
			throw $this->pageReader()->fetchFailure(exception: $exception, reference: $reference);
		}
	}//end synchronizationFor()

	/**
	 * The template variables and the cursor key of one input item's read.
	 *
	 * @param array $config The step's configuration.
	 * @param array $item   The input item.
	 *
	 * @return SourceReadScope The scope.
	 *
	 * @spec openspec/changes/flow-node-gaps/specs/flow-sync-steps/spec.md#requirement-one-synchronization-reads-many-scopes-each-with-its-own-cursor-req-fng-002
	 */
	private function scopeFor(array $config, array $item): SourceReadScope {
		$json = (array)($item['json'] ?? []);

		return new SourceReadScope(
			variables: (array)FlowTemplate::renderValue(value: (array)($config['variables'] ?? []), json: $json),
			cursorKey: FlowTemplate::renderReference(template: (string)($config['cursorKey'] ?? ''), json: $json)
		);
	}//end scopeFor()

	/**
	 * The proposer of the cursor this step's reads reach.
	 *
	 * @return SourcePaginateCursor The proposer.
	 */
	private function cursor(): SourcePaginateCursor {
		return new SourcePaginateCursor(service: $this->synchronizationService, ledger: $this->cursorLedger, l10n: $this->l10n);
	}//end cursor()

	/**
	 * The reader of the source's pages.
	 *
	 * @return SourcePageReader The reader.
	 */
	private function pageReader(): SourcePageReader {
		return new SourcePageReader(
			service: $this->synchronizationService,
			l10n: $this->l10n,
			logger: $this->logger
		);
	}//end pageReader()




	/**
	 * The emitted pages: each source page cut into chunks of the page size.
	 *
	 * A read that returned nothing still yields one empty chunk.
	 *
	 * @param list<array{objects: array, page: int}> $pages    The source pages, in reading order.
	 * @param int                                    $pageSize Objects per chunk.
	 *
	 * @return list<array{results: array, sourcePage: int}> The chunks.
	 */
	private function chunks(array $pages, int $pageSize): array {
		$chunks = [];
		$lastPage = 1;
		foreach ($pages as $page) {
			$lastPage = $page['page'];
			foreach (array_chunk($page['objects'], max(1, $pageSize)) as $results) {
				$chunks[] = ['results' => $results, 'sourcePage' => $page['page']];
			}
		}

		if ($chunks === []) {
			return [['results' => [], 'sourcePage' => $lastPage]];
		}

		return $chunks;
	}//end chunks()

	/**
	 * Log a failed fetch, before the onError policy decides its fate.
	 *
	 * @param FlowNodeException $exception The fetch failure.
	 * @param string $stepId The step id.
	 * @param string $reference The synchronization reference.
	 *
	 * @return void
	 */
	private function logFetchFailure(FlowNodeException $exception, string $stepId, string $reference): void {
		$this->logger->error(
			'[openconnector.source-paginate] ' . $exception->getMessage(),
			[
				'file' => __FILE__,
				'line' => __LINE__,
				'step' => $stepId,
				'synchronization' => $reference,
			]
		);
	}//end logFetchFailure()

	/**
	 * Shape this hop's totals into the run log's report buckets.
	 *
	 * @param int $objects Objects fetched.
	 * @param int $pages This node's own re-chunking of the fetched objects for
	 *                   downstream item emission -- NOT how many pages the
	 *                   source was actually asked for (see `$sourcePages`).
	 * @param int $sourcePages Pages actually requested from the source.
	 * @param int $errors Items whose fetch failed.
	 *
	 * @return array The report, written through {@see FlowNodeSupport::report()}.
	 */
	private function reportBuckets(int $objects, int $pages, int $sourcePages, int $errors): array {
		return [
			'objects' => ['count' => $objects],
			'pages' => ['count' => $pages],
			'sourcePages' => ['count' => $sourcePages],
			'errors' => ['count' => $errors],
		];
	}//end reportBuckets()



	/**
	 * Build one output item per emitted page.
	 *
	 * A read that returned nothing still produces exactly one item, so
	 * "fetched, and the source is empty" stays distinguishable from "never
	 * fetched" — the distinction the stale sweep downstream turns into a
	 * decision about deleting objects.
	 *
	 * @param list<array{results: array, sourcePage: int}> $chunks    The emitted pages.
	 * @param array                                        $fetchInfo The read's completeness verdict.
	 * @param array                                        $item      The input item that triggered the read.
	 * @param int                                          $index     The input item's index.
	 * @param SourcePaginateRead                           $read      The step's read settings.
	 *
	 * @return array<int, array<string, mixed>> The output items.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function itemsFor(array $chunks, array $fetchInfo, array $item, int $index, SourcePaginateRead $read): array {
		$binary = (array)($item['binary'] ?? []);
		$json = (array)($item['json'] ?? []);
		$total = count($chunks);

		$items = [];
		foreach ($chunks as $position => $chunk) {
			$payload = [
				'page' => ($position + 1),
				'pages' => $total,
				'sourcePage' => $chunk['sourcePage'],
				'results' => $chunk['results'],
				'count' => count($chunk['results']),
				'pageSize' => $read->pageSize,
				'synchronization' => $read->reference,
				'fetchInfo' => $fetchInfo,
			];

			$items[] = FlowItems::item(
				json: $this->place(json: $json, payload: $payload, outputKey: $read->outputKey),
				binary: $binary,
				fromItemIndex: $index
			);
		}

		return $items;
	}//end itemsFor()

	/**
	 * Place a page onto its item's record.
	 *
	 * No output key means the page REPLACES the record — the shape the
	 * downstream page steps read directly; a key routes it beside whatever the
	 * trigger put on the item.
	 *
	 * @param array $json The item's record.
	 * @param array $payload The page payload.
	 * @param string $outputKey The author-named output key, or empty.
	 *
	 * @return array The resulting record.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function place(array $json, array $payload, string $outputKey): array {
		if ($outputKey === '') {
			return $payload;
		}

		return FlowTemplate::write(json: $json, path: $outputKey, value: $payload);
	}//end place()

	/**
	 * Refuse a page fan-out above the ceiling — loudly, and without truncating.
	 *
	 * @param int $pageCount The number of page items the step would emit.
	 * @param int $maxPages The configured ceiling.
	 * @param string $stepId The step id.
	 * @param string $reference The authored synchronization reference.
	 *
	 * @return void
	 *
	 * @throws FlowNodeException When the ceiling would be exceeded.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function assertWithinCeiling(int $pageCount, int $maxPages, string $stepId, string $reference): void {
		if ($pageCount <= $maxPages) {
			return;
		}

		throw new FlowNodeException(
			message: $this->l10n->t(
				'Step "%1$s" fetched %2$s pages from synchronization "%3$s", which is more than its ceiling of '
				. '%4$s pages. No truncated list is returned — a shortened page list is indistinguishable from a '
				. 'complete one downstream, and the stale sweep deletes what it did not see. Raise "maxPages" or '
				. '"pageSize" on the step if a larger fetch is intended.',
				[$stepId, (string)$pageCount, $reference, (string)$maxPages]
			),
			details: [
				'kind' => 'ceiling',
				'step' => $stepId,
				'synchronization' => $reference,
				'pageCount' => $pageCount,
				'maxPages' => $maxPages,
			]
		);

	}//end assertWithinCeiling()

	/**
	 * Build the output item for a failed fetch under `onError: continue`.
	 *
	 * The page payload is deliberately NOT written: a failed item must not be
	 * shaped like a page, or a downstream step reads an empty `results` array
	 * as an empty source.
	 *
	 * @param array $item The input item.
	 * @param int $index The input item's index.
	 * @param string $stepId The step id.
	 * @param string $reference The authored synchronization reference.
	 * @param FlowNodeException $exception The failure.
	 *
	 * @return array The output item carrying explicit error state.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function errorItem(
		array $item,
		int $index,
		string $stepId,
		string $reference,
		FlowNodeException $exception,
	): array {
		$json = (array)($item['json'] ?? []);
		$json[FlowNodeSupport::ERROR_KEY] = array_merge(
			$exception->getDetails(),
			[
				'step' => $stepId,
				'node' => self::NODE_ID,
				'message' => $exception->getMessage(),
				'synchronization' => $reference,
			]
		);

		return FlowItems::item(
			json: $json,
			binary: (array)($item['binary'] ?? []),
			fromItemIndex: $index
		);

	}//end errorItem()

	/**
	 * Reject a numeric field that is not a whole number of at least one.
	 *
	 * @param array $config The step's authored configuration.
	 * @param string $key The config key to check.
	 *
	 * @return void
	 *
	 * @throws UnexpectedValueException When the value is not a positive integer.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function assertWholeNumber(array $config, string $key): void {
		if (array_key_exists($key, $config) === false) {
			return;
		}

		$value = $config[$key];
		if (is_int($value) === false || $value < 1) {
			throw new UnexpectedValueException(
				$this->l10n->t('The "%1$s" field must be a whole number of at least 1.', [$key])
			);
		}

	}//end assertWholeNumber()
}//end class

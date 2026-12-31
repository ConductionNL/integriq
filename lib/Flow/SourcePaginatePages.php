<?php

/**
 * Integriq SourcePaginatePages.
 *
 * The page shaping of a source-paginate step: cutting the fetched source
 * pages into chunks, one output item per chunk, and the report buckets.
 *
 * @category Flow
 * @package  OCA\Integriq\Flow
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
 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Flow;

use OCA\OpenRegister\Service\Flow\FlowItems;

/**
 * Shapes the pages a source-paginate step emits.
 *
 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
 *
 * @SuppressWarnings(PHPMD.StaticAccess) FlowItems::item() and FlowTemplate::write() are the shared, pure item writers every node uses.
 */
final class SourcePaginatePages {

	/**
	 * The emitted pages: each source page cut into chunks of the page size.
	 *
	 * A read that returned nothing still yields one empty chunk.
	 *
	 * @param list<array{objects: array, page: int}> $pages The source pages, in reading order.
	 * @param int $pageSize Objects per chunk.
	 *
	 * @return list<array{results: array, sourcePage: int}> The chunks.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public static function chunks(array $pages, int $pageSize): array {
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
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public static function reportBuckets(int $objects, int $pages, int $sourcePages, int $errors): array {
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
	 * @param list<array{results: array, sourcePage: int}> $chunks The emitted pages.
	 * @param array $fetchInfo The read's completeness verdict.
	 * @param array $item The input item that triggered the read.
	 * @param int $index The input item's index.
	 * @param SourcePaginateRead $read The step's read settings.
	 *
	 * @return array<int, array<string, mixed>> The output items.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public static function itemsFor(array $chunks, array $fetchInfo, array $item, int $index, SourcePaginateRead $read): array {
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
				json: self::place(json: $json, payload: $payload, outputKey: $read->outputKey),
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
	public static function place(array $json, array $payload, string $outputKey): array {
		if ($outputKey === '') {
			return $payload;
		}

		return FlowTemplate::write(json: $json, path: $outputKey, value: $payload);
	}//end place()

}//end class

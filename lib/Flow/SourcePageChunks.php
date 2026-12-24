<?php

/**
 * Integriq SourcePageChunks.
 *
 * Cuts the source pages a paginate step read into chunks of the page size.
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

/**
 * Cuts the source pages a paginate step read into chunks of the page size.
 *
 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
 */
final class SourcePageChunks {

	/**
	 * The emitted pages: each source page cut into chunks of the page size.
	 *
	 * A read that returned nothing still yields one empty chunk.
	 *
	 * @param list<array{objects: array, page: int}> $pages    The source pages, in reading order.
	 * @param int                                    $pageSize Objects per chunk.
	 *
	 * @return list<array{results: array, sourcePage: int}> The chunks.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function chunks(array $pages, int $pageSize): array {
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

}//end class

<?php

/**
 * Which input item a pass of a cursor loop reads, and where the loop goes on.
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
 * @spec openspec/changes/source-paginate-page-at-a-time/specs/flow-sync-steps/spec.md#requirement-source-paginate-reads-one-page-per-pass-of-a-cursor-loop-req-spp-002
 */

declare(strict_types=1);

namespace OCA\Integriq\Flow;

use OCA\OpenRegister\Service\Flow\FlowPageCursor;

/**
 * Reads the input items of a cursor loop one after the other, one page per pass.
 *
 * With one input item the loop's cursor is that item's page cursor. With more,
 * the loop's cursor is `{item, page}`: the position of the item being read and
 * that item's page cursor. When an item's last page is read the next pass
 * starts the next item at its first page, and the page of the last item ends
 * the loop. Kept in the loop's cursor, the position survives a slice end.
 *
 * @spec openspec/changes/source-paginate-page-at-a-time/specs/flow-sync-steps/spec.md#requirement-source-paginate-reads-one-page-per-pass-of-a-cursor-loop-req-spp-002
 */
final class SourcePaginateItemCursor {

	/**
	 * The page cursor of the item this pass reads.
	 *
	 * @var FlowPageCursor
	 */
	private readonly FlowPageCursor $page;

	/**
	 * The position of the item this pass reads.
	 *
	 * @var integer
	 */
	private readonly int $position;

	/**
	 * Read the loop's cursor.
	 *
	 * @param FlowPageCursor $loop      The repeat step's cursor.
	 * @param int            $itemCount The number of input items.
	 */
	public function __construct(
		private readonly FlowPageCursor $loop,
		private readonly int $itemCount,
	) {
		if ($this->itemCount <= 1) {
			$this->page = $loop;
			$this->position = 0;
			return;
		}

		$current = (array)($loop->current() ?? []);
		$this->position = max(0, (int)($current['item'] ?? 0));
		$this->page = new FlowPageCursor(current: ($current['page'] ?? null));
	}//end __construct()

	/**
	 * The page cursor the read of this pass answers.
	 *
	 * @return FlowPageCursor The cursor.
	 *
	 * @spec openspec/changes/source-paginate-page-at-a-time/specs/flow-sync-steps/spec.md#requirement-source-paginate-reads-one-page-per-pass-of-a-cursor-loop-req-spp-002
	 */
	public function page(): FlowPageCursor {
		return $this->page;
	}//end page()

	/**
	 * The item this pass reads, under its position; none when the position is past the last item.
	 *
	 * @param array<int, array> $items The input items, as a list.
	 *
	 * @return array<int, array> The item, keyed by its position.
	 *
	 * @spec openspec/changes/source-paginate-page-at-a-time/specs/flow-sync-steps/spec.md#requirement-source-paginate-reads-one-page-per-pass-of-a-cursor-loop-req-spp-002
	 */
	public function itemOfThisPass(array $items): array {
		return array_slice($items, $this->position, 1, true);
	}//end itemOfThisPass()

	/**
	 * Tell the loop where the next pass starts: the item's next page, the next item, or nowhere.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/source-paginate-page-at-a-time/specs/flow-sync-steps/spec.md#requirement-source-paginate-reads-one-page-per-pass-of-a-cursor-loop-req-spp-002
	 */
	public function answer(): void {
		if ($this->itemCount <= 1) {
			return;
		}

		if ($this->page->hasNext() === true) {
			$this->loop->next(cursor: ['item' => $this->position, 'page' => $this->page->nextCursor()]);
			return;
		}

		if (($this->position + 1) < $this->itemCount) {
			$this->loop->next(cursor: ['item' => ($this->position + 1), 'page' => null]);
			return;
		}

		$this->loop->last();
	}//end answer()
}//end class

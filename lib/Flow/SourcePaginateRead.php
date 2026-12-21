<?php

/**
 * The settings of one source-paginate step's read, carried through its helpers.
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

use OCA\Integriq\Service\Synchronization\SourceReadScope;
use OCA\OpenRegister\Service\Flow\FlowPageCursor;

/**
 * What the step reads, how it emits it, and the loop cursor when it reads one page per pass.
 */
final class SourcePaginateRead {

	/**
	 * Describe the read.
	 *
	 * @param string               $reference The synchronization reference.
	 * @param int                  $pageSize  Objects per emitted page.
	 * @param int                  $maxPages  The most emitted pages.
	 * @param string               $outputKey The output key, or '' for the item itself.
	 * @param string               $stepId    The step id.
	 * @param array<string, mixed> $context   The node context.
	 * @param FlowPageCursor|null  $cursor    The loop's page cursor, or null when the step reads the source whole.
	 * @param SourceReadScope|null $scope     The input item's template variables and cursor key, or null.
	 *
	 * @spec openspec/changes/source-paginate-page-at-a-time/specs/flow-sync-steps/spec.md#requirement-source-paginate-reads-one-page-at-a-time-req-spp-004
	 */
	public function __construct(
		public readonly string $reference,
		public readonly int $pageSize,
		public readonly int $maxPages,
		public readonly string $outputKey,
		public readonly string $stepId,
		public readonly array $context,
		public readonly ?FlowPageCursor $cursor,
		public readonly ?SourceReadScope $scope=null,
	) {
	}//end __construct()

	/**
	 * The same read for one input item's scope.
	 *
	 * @param SourceReadScope $scope The item's template variables and cursor key.
	 *
	 * @return self The read.
	 *
	 * @spec openspec/changes/flow-node-gaps/specs/flow-sync-steps/spec.md#requirement-one-synchronization-reads-many-scopes-each-with-its-own-cursor-req-fng-002
	 */
	public function forScope(SourceReadScope $scope): self {
		return new self(
			reference: $this->reference,
			pageSize: $this->pageSize,
			maxPages: $this->maxPages,
			outputKey: $this->outputKey,
			stepId: $this->stepId,
			context: $this->context,
			cursor: $this->cursor,
			scope: $scope
		);
	}//end forScope()
}//end class

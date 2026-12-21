<?php

/**
 * Integriq Paginate Settings.
 *
 * The settings of one source pagination step that stay the same for every
 * input item: the synchronization it fetches, the page size and ceiling, the
 * output key and the step id. Built once per step by {@see SourcePaginateNode}.
 *
 * @category Flow
 * @package  OCA\Integriq\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V. <info@conduction.nl>
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Flow;

/**
 * Per-step settings of the source pagination node.
 *
 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
 */
final class PaginateSettings {

	/**
	 * Constructor.
	 *
	 * @param string $reference The authored synchronization reference.
	 * @param int    $pageSize  Objects per emitted page.
	 * @param int    $maxPages  The page ceiling.
	 * @param string $outputKey The author-named output key, or '' for the default.
	 * @param string $stepId    The step id.
	 */
	public function __construct(
		public readonly string $reference,
		public readonly int $pageSize,
		public readonly int $maxPages,
		public readonly string $outputKey,
		public readonly string $stepId,
	) {
	}//end __construct()
}//end class

<?php

/**
 * Integriq MutationPage.
 *
 * One page of mutations, the cursor after it, and the findings the mapping raised.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Adapter\Saas\Accounting
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Adapter\Saas\Accounting;

/**
 * Value object for a page of mutations (ADR-011).
 *
 * @spec openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md#requirement-pulls-are-incremental-and-idempotent-req-acs-003
 */
final class MutationPage {

	/**
	 * Constructor.
	 *
	 * @param array<int,array<string,mixed>> $mutations Mutations in the exchange shape, each with sourceRef and hash.
	 * @param Cursor                         $next      The cursor to store once this page is handed over.
	 * @param bool                           $complete  True when no later mutation exists.
	 * @param array<int,array<string,mixed>> $findings  Findings: severity, code, message, context.
	 */
	public function __construct(
		public readonly array $mutations,
		public readonly Cursor $next,
		public readonly bool $complete,
		public readonly array $findings=[],
	) {
	}//end __construct()
}//end class

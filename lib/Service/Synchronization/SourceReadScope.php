<?php

/**
 * The scope one flow read of a synchronization is made for: template variables and a cursor key.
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
 *
 * @spec openspec/changes/flow-node-gaps/specs/flow-sync-steps/spec.md#requirement-one-synchronization-reads-many-scopes-each-with-its-own-cursor-req-fng-002
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Synchronization;

/**
 * What a flow step adds to a synchronization's request without changing the synchronization.
 *
 * `variables` reach the endpoint and query templates as `{{ variables.<name> }}`
 * (a repository, a project list, a time zone), and `cursorKey` names the
 * cursor this read uses and advances: '' is the synchronization's own.
 */
final class SourceReadScope {

	/**
	 * Describe the scope.
	 *
	 * @param array<string, mixed> $variables The template variables.
	 * @param string               $cursorKey The cursor key, '' for the synchronization's own cursor.
	 *
	 * @spec openspec/changes/flow-node-gaps/specs/flow-sync-steps/spec.md#requirement-one-synchronization-reads-many-scopes-each-with-its-own-cursor-req-fng-002
	 */
	public function __construct(
		public readonly array $variables=[],
		public readonly string $cursorKey='',
	) {
	}//end __construct()
}//end class

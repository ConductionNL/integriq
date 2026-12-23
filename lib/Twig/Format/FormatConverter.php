<?php

/**
 * One conversion between two named document formats.
 *
 * @category Twig
 * @package  OCA\Integriq\Twig\Format
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Twig\Format;

/**
 * A converter the format registry offers to mappings as `convertFormat(value, from, to)`.
 *
 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
 */
interface FormatConverter {

	/**
	 * The format this converter reads, e.g. `adf`.
	 *
	 * @return string The format name.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
	 */
	public function sourceFormat(): string;

	/**
	 * The format this converter writes, e.g. `markdown`.
	 *
	 * @return string The format name.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
	 */
	public function targetFormat(): string;

	/**
	 * The value in the target format.
	 *
	 * @param mixed $value The value in the source format; a scalar passes through as text.
	 *
	 * @return string The converted value.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
	 */
	public function convert(mixed $value): string;
}//end interface

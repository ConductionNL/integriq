<?php

/**
 * Integriq SourceConfigurationSeparatorInterface.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Call
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Call;

/**
 * Separates a stored source configuration into its request options and the rest.
 *
 * @spec openspec/changes/source-request-lifecycle-split/specs/http-call-engine/spec.md#requirement-a-repair-step-keeps-every-existing-source-sending-what-it-sent-req-srl-002
 */
interface SourceConfigurationSeparatorInterface {

	/**
	 * The configuration with every request option copied under `request`, and the keys copied.
	 *
	 * @param array $configuration The source's configuration.
	 *
	 * @return array{configuration: array, copied: string[]} The configuration, and the keys copied.
	 *
	 * @spec openspec/changes/source-request-lifecycle-split/specs/http-call-engine/spec.md#requirement-a-repair-step-keeps-every-existing-source-sending-what-it-sent-req-srl-002
	 */
	public function separate(array $configuration): array;
}//end interface

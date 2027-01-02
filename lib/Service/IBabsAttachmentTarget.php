<?php

/**
 * Integriq iBabs attachment target
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-upload-bijlagen-linked-to-vergaderstuk
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

use OCA\OpenRegister\Db\ObjectEntity;

/**
 * The vergaderstuk a proposal's files are uploaded to: the source, the
 * attachments endpoint (null when iBabs named no vergaderstuk) and the result
 * of the create call the upload result extends.
 *
 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-upload-bijlagen-linked-to-vergaderstuk
 */
final readonly class IBabsAttachmentTarget {

	/**
	 * IBabsAttachmentTarget constructor.
	 *
	 * @param ObjectEntity $source   The iBabs source.
	 * @param string|null  $endpoint The attachments endpoint, or null without a vergaderstuk.
	 * @param array        $created  The create call's result: success, message, vergaderstukId, uploaded.
	 *
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-upload-bijlagen-linked-to-vergaderstuk
	 */
	public function __construct(
		public ObjectEntity $source,
		public ?string $endpoint,
		public array $created,
	) {

	}//end __construct()
}//end class

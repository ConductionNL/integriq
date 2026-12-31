<?php

/**
 * Integriq ExternalUrlExtenderInterface.
 *
 * @category Service
 * @package  OCA\Integriq\Service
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

namespace OCA\Integriq\Service;

use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Http\JSONResponse;

/**
 * Extends data with what an extend-external-input rule fetches from its URL.
 *
 * @spec openspec/specs/rule-pipeline/spec.md
 */
interface ExternalUrlExtenderInterface {

	/**
	 * The data extended by the rule's external URL, or the error response.
	 *
	 * @param ObjectEntity $rule The rule to execute.
	 * @param array        $data The data to extend.
	 *
	 * @return array|JSONResponse
	 *
	 * @throws \GuzzleHttp\Exception\GuzzleException
	 * @throws \Psr\Container\ContainerExceptionInterface
	 * @throws \Psr\Container\NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function extendExternalUrl(ObjectEntity $rule, array $data): array|JSONResponse;
}//end interface

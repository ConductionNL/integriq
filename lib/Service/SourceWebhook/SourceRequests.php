<?php

/**
 * Sends one webhook registration request to a source.
 *
 * @category Service
 * @package  OCA\Integriq\Service\SourceWebhook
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

namespace OCA\Integriq\Service\SourceWebhook;

use OCA\OpenRegister\Db\ObjectEntity;

/**
 * One call on a source for its webhook registration. The answer's bodies stay
 * out of the call log, because a registration may carry or return a secret.
 *
 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
 */
interface SourceRequests {
	/**
	 * Send one request to a source.
	 *
	 * @param ObjectEntity         $source  The source.
	 * @param array<string, mixed> $request `method`, `path` (on the source) and optionally `body` (JSON).
	 *
	 * @return array{status: int, body: array<mixed>, error: string} The answer; `error` is '' on a 2xx.
	 *
	 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
	 */
	public function send(ObjectEntity $source, array $request): array;
}//end interface

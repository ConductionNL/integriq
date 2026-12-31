<?php

/**
 * Records a session login a `session-login` source sends, so an audit can see and count it.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Call
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Call;

use OCA\OpenRegister\Db\ObjectEntity;

/**
 * Receives the method, path, status and duration of a session login; never its body or token.
 *
 * @spec openspec/changes/eboekhouden-shillinq-package/specs/http-call-engine/spec.md#scenario-the-session-login-is-in-the-call-log-without-its-secrets
 */
interface SessionCallRecorder {
	/**
	 * Record one session login of a source.
	 *
	 * @param ObjectEntity                                                                           $source   The source that logged in.
	 * @param array{method: string, path: string, statusCode: int, statusMessage: string, durationMs: int} $exchange What was sent and how it ended.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/http-call-engine/spec.md#scenario-the-session-login-is-in-the-call-log-without-its-secrets
	 */
	public function record(ObjectEntity $source, array $exchange): void;
}//end interface

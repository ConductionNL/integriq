<?php

/**
 * Writes a session login of a `session-login` source as an outbound CallLog row.
 *
 * The row carries the method, the path, the status and the duration only. The login's
 * body, its credentials and the session token it answers with are never written.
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

use DateTime;
use OCA\Integriq\Service\Helper\OrganisationBoundary;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\SavePolicy;
use OCA\OpenRegister\Service\ObjectService;

/**
 * Saves a session login as a CallLog row without its body or token.
 *
 * @spec openspec/changes/eboekhouden-shillinq-package/specs/http-call-engine/spec.md#scenario-the-session-login-is-in-the-call-log-without-its-secrets
 */
final class SessionCallLog implements SessionCallRecorder {
	use OrganisationBoundary;

	/**
	 * Constructor.
	 *
	 * @param ObjectService $objectService Saves the CallLog row.
	 */
	public function __construct(
		private readonly ObjectService $objectService,
	) {
	}//end __construct()

	/**
	 * Save one session login as an outbound CallLog row, as a system write.
	 *
	 * @param ObjectEntity                                                                           $source   The source that logged in.
	 * @param array{method: string, path: string, statusCode: int, statusMessage: string, durationMs: int} $exchange What was sent and how it ended.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/http-call-engine/spec.md#scenario-the-session-login-is-in-the-call-log-without-its-secrets
	 */
	public function record(ObjectEntity $source, array $exchange): void {
		$this->objectService->saveObject(
			object: self::row(source: $source, exchange: $exchange) + $this->organisationSelf(object: $source),
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: 'integriq', schema: 'call_log'),
				policy: new SavePolicy(silent: true, validation: false)
			),
			_rbac: false,
			_multitenancy: false
		);
	}//end record()

	/**
	 * The CallLog row of a session login: method, path, status and duration, nothing else.
	 *
	 * @param ObjectEntity $source   The source that logged in.
	 * @param array        $exchange What was sent and how it ended.
	 *
	 * @return array<string,mixed>
	 */
	private static function row(ObjectEntity $source, array $exchange): array {
		return [
			'source'        => $source->getUuid(),
			'direction'     => 'outbound',
			'statusCode'    => (int)$exchange['statusCode'],
			'statusMessage' => (string)$exchange['statusMessage'],
			'durationMs'    => (int)$exchange['durationMs'],
			'request'       => ['method' => (string)$exchange['method'], 'path' => (string)$exchange['path']],
			'response'      => ['statusCode' => (int)$exchange['statusCode']],
			'created'       => (new DateTime())->format('c'),
		];
	}//end row()
}//end class

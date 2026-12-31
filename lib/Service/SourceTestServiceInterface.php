<?php

/**
 * Contract of the SourceTestService.
 *
 * @category Contract
 * @package  OCA\Integriq\Service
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

namespace OCA\Integriq\Service;

use OCA\OpenRegister\Db\ObjectEntity;

/**
 * Public operations of {@see SourceTestService} that other components call.
 */
interface SourceTestServiceInterface {
	/**
	 * The call failed before a response came back.
	 *
	 * @var string
	 */
	public const OUTCOME_FAILED = 'failed';

	/**
	 * The call returned without response data.
	 *
	 * @var string
	 */
	public const OUTCOME_NO_RESPONSE = 'no-response';

	/**
	 * The probe answered without the body field the source expects: the credential was not accepted.
	 *
	 * @var string
	 */
	public const OUTCOME_REFUSED = 'refused';

	/**
	 * Fire a test call with `persistLog: false`.
	 *
	 * An interactive test and a scheduled probe return the live response but
	 * must not write a CallLog: persisting one runs a full OpenRegister save and
	 * mutates the source's rate-limit state. Any engine failure is caught, so a
	 * caller always gets a readable outcome instead of an exception.
	 *
	 * Without an endpoint the call probes the source: it reads
	 * `configuration.probeEndpoint` (the root when there is none), and a 2xx/3xx
	 * answer without the field in `configuration.probeExpect.bodyHas` is
	 * OUTCOME_REFUSED. An explicit endpoint is called as given.
	 *
	 * @param ObjectEntity $source The source object.
	 * @param string $endpoint The endpoint path, empty to probe the source.
	 * @param string $method The HTTP method.
	 * @param array<string,mixed> $config Guzzle options: headers, query, body.
	 *
	 * @return array{outcome:string,result:?array,statusCode:?int,statusMessage:string,error:string}
	 *
	 * @spec openspec/specs/connection-registry/spec.md#requirement-the-health-job-probes-linked-sources-every-hour-req-conn-005
	 */
	public function run(ObjectEntity $source, string $endpoint = '', string $method = 'GET', array $config = []): array;
}

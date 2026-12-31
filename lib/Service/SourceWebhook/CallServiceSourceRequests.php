<?php

/**
 * Sends webhook registration requests through the call engine.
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

use OCA\Integriq\Service\CallServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use Throwable;

/**
 * A {@see SourceRequests} over the call engine, which brings the source's
 * authentication, pace, retry policy and circuit breaker. Bodies are withheld
 * from the call log and the trace.
 *
 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
 */
final class CallServiceSourceRequests implements SourceRequests {
	/**
	 * Constructor.
	 *
	 * @param CallServiceInterface $callService The call engine.
	 */
	public function __construct(
		private readonly CallServiceInterface $callService,
	) {
	}//end __construct()

	/**
	 * Send one request to a source.
	 *
	 * @param ObjectEntity         $source  The source.
	 * @param array<string, mixed> $request `method`, `path` and optionally `body`.
	 *
	 * @return array{status: int, body: array<mixed>, error: string} The answer.
	 *
	 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
	 */
	public function send(ObjectEntity $source, array $request): array {
		$config = [];
		if (($request['body'] ?? []) !== []) {
			$config['json'] = $request['body'];
		}

		try {
			$callLog = $this->callService->call(
				source: $source,
				endpoint: (string) ($request['path'] ?? ''),
				method: strtoupper((string) ($request['method'] ?? 'GET')),
				config: $config,
				withholdBodies: true
			);
		} catch (Throwable $exception) {
			return ['status' => 0, 'body' => [], 'error' => $exception->getMessage()];
		}

		return self::answer(data: (array) $callLog->getObject());
	}//end send()

	/**
	 * The answer a call log holds.
	 *
	 * @param array<string, mixed> $data The call log's object.
	 *
	 * @return array{status: int, body: array<mixed>, error: string} The answer.
	 */
	private static function answer(array $data): array {
		$status = (int) ($data['statusCode'] ?? 0);
		$error  = '';
		if ($status < 200 || $status > 299) {
			$error = sprintf('The source answered HTTP %d.', $status);
		}

		$body = ($data['response']['body'] ?? null);
		if (is_string($body) === true) {
			$body = json_decode($body, true);
		}

		if (is_array($body) === false) {
			$body = [];
		}

		return ['status' => $status, 'body' => $body, 'error' => $error];
	}//end answer()
}//end class

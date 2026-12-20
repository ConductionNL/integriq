<?php

/**
 * Integriq UpstreamRouter.
 *
 * Serves a request of an endpoint with several targets: picks the target,
 * calls it, retries an idempotent call once on another target, and records
 * on the call log which target served it and why.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Endpoint
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/changes/archive/2026-11-25-gateway-upstream-routing/specs/endpoint-runtime/spec.md#requirement-an-endpoint-routes-to-one-of-several-targets-req-uprt-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Endpoint;

use OCA\Integriq\Service\CallServiceInterface;
use OCA\Integriq\Service\Helper\ExecutionTraceContext;
use OCA\Integriq\Service\Helper\OrganisationBoundary;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use Throwable;

/**
 * The imperative half of upstream routing (design D2 to D4).
 *
 * @spec openspec/changes/archive/2026-11-25-gateway-upstream-routing/specs/endpoint-runtime/spec.md#requirement-an-endpoint-routes-to-one-of-several-targets-req-uprt-001
 */
class UpstreamRouter {
	use OrganisationBoundary;

	/**
	 * Constructor.
	 *
	 * @param ORObjectService      $objects  Loads the target sources and stamps the call log.
	 * @param CallServiceInterface $calls    Makes the upstream call.
	 * @param UpstreamSelector     $selector The selection rules.
	 */
	public function __construct(
		private readonly ORObjectService $objects,
		private readonly CallServiceInterface $calls,
		private readonly UpstreamSelector $selector,
	) {
	}//end __construct()

	/**
	 * Whether the endpoint routes over several targets rather than its one `targetId`.
	 *
	 * @param array<string, mixed> $endpointData The endpoint object.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-11-25-gateway-upstream-routing/specs/endpoint-runtime/spec.md#requirement-an-endpoint-routes-to-one-of-several-targets-req-uprt-001
	 */
	public function routes(array $endpointData): bool {
		return $this->selector->targetsOf(endpointData: $endpointData) !== [];
	}//end routes()

	/**
	 * Call the target this request routes to, retrying an idempotent call once on another.
	 *
	 * @param UpstreamRequest            $request The request, as the endpoint received it.
	 * @param ExecutionTraceContext|null $trace   The active execution trace.
	 *
	 * @return ObjectEntity|JSONResponse The call log of the call that answered, or a 503 when no target can take it.
	 *
	 * @spec openspec/changes/archive/2026-11-25-gateway-upstream-routing/specs/endpoint-runtime/spec.md#requirement-a-target-that-is-down-is-skipped-req-uprt-002
	 */
	public function call(UpstreamRequest $request, ?ExecutionTraceContext $trace = null): ObjectEntity|JSONResponse {
		$endpointData = $request->endpoint->getObject();
		$targets = $this->selector->targetsOf(endpointData: $endpointData);
		$choice = $this->selector->candidates(targets: $targets, request: $this->requestData(request: $request, targets: $targets));
		$healthy = $this->healthy(endpoint: $request->endpoint, candidates: $choice['targets']);

		$sticky = null;
		if (($endpointData['sticky'] ?? false) === true) {
			$sticky = $request->consumer;
		}

		$target = $this->selector->pick(candidates: $healthy, stickyKey: $sticky);
		if ($target === null) {
			return new JSONResponse(
				['error' => 'No target of this endpoint can take the request now', 'group' => $choice['group']],
				Http::STATUS_SERVICE_UNAVAILABLE
			);
		}

		$reason = $choice['reason'];
		if ($reason === 'weight' && $sticky !== null && $sticky !== '') {
			$reason = 'sticky';
		}

		$callLog = $this->dispatch(request: $request, target: $target, reason: $reason, trace: $trace);
		$status = (int)($callLog->getObject()['statusCode'] ?? 0);
		if ($this->selector->mayRetry(method: $request->method, status: $status) === true) {
			$others = array_values(array_filter($healthy, static fn (array $other): bool => $other['index'] !== $target['index']));
			$retryTarget = $this->selector->pick(candidates: $others);
			if ($retryTarget !== null) {
				$callLog = $this->dispatch(request: $request, target: $retryTarget, reason: 'retry', trace: $trace);
			}
		}

		return $callLog;
	}//end call()

	/**
	 * What the targets' rules read: the parameters, the headers and, only when a rule reads it, the JSON body.
	 *
	 * @param UpstreamRequest $request The request.
	 * @param list<array{when: mixed}> $targets The normalised targets.
	 *
	 * @return array<string, mixed>
	 */
	private function requestData(UpstreamRequest $request, array $targets): array {
		$data = ['parameters' => $request->parameters, 'headers' => $request->headers, 'body' => []];
		if ($this->selector->readsBody(targets: $targets) === true) {
			$body = json_decode($request->rawBody, true);
			if (is_array($body) === true) {
				$data['body'] = $body;
			}
		}

		return $data;
	}//end requestData()

	/**
	 * The candidates whose source exists, belongs to the endpoint's organisation and is not down, each with its source.
	 *
	 * @param ObjectEntity $endpoint The endpoint.
	 * @param list<array{index: int, source: string, weight: int, when: mixed, group: string}> $candidates The candidates.
	 *
	 * @return list<array{index: int, source: string, weight: int, when: mixed, group: string, entity: ObjectEntity}>
	 */
	private function healthy(ObjectEntity $endpoint, array $candidates): array {
		$healthy = [];
		$now = time();
		foreach ($candidates as $candidate) {
			$source = $this->findSource(uuid: $candidate['source']);
			if ($source === null
				|| $this->sameOrganisation(first: $this->organisationOf(object: $endpoint), second: $this->organisationOf(object: $source)) === false
				|| $this->selector->isDown(sourceData: $source->getObject(), now: $now) === true
			) {
				continue;
			}

			$healthy[] = $candidate + ['entity' => $source];
		}

		return $healthy;
	}//end healthy()

	/**
	 * Load a target source in system context, as the single-target path does.
	 *
	 * @param string $uuid The source uuid.
	 *
	 * @return ObjectEntity|null Null when it does not exist.
	 */
	private function findSource(string $uuid): ?ObjectEntity {
		try {
			// Unscoped: resolves the upstream source of an endpoint already reached for an inbound caller.
			$source = $this->objects->find(
				id: $uuid,
				options: new ObjectFindOptions(register: 'integriq', schema: 'source'),
				_rbac: false,
				_multitenancy: false
			);
		} catch (Throwable $e) {
			return null;
		}

		if ($source instanceof ObjectEntity === false) {
			return null;
		}

		return $source;
	}//end findSource()

	/**
	 * Call one target; its call log is written naming the target and why it was chosen.
	 *
	 * The call log is append-only, so the routing goes on the record when it is written
	 * (`logFields`), not onto it afterwards.
	 *
	 * @param UpstreamRequest                       $request The request.
	 * @param array{entity: ObjectEntity, source: string} $target  The target, with its source.
	 * @param string                                $reason  Why the target was chosen: weight, sticky, a rule, retry.
	 * @param ExecutionTraceContext|null            $trace   The active trace.
	 *
	 * @return ObjectEntity The call log.
	 *
	 * @spec openspec/changes/archive/2026-11-25-gateway-upstream-routing/specs/endpoint-runtime/spec.md#requirement-the-call-log-records-which-target-served-a-call-req-uprt-003
	 */
	private function dispatch(UpstreamRequest $request, array $target, string $reason, ?ExecutionTraceContext $trace): ObjectEntity {
		return $this->calls->call(
			source: $target['entity'],
			endpoint: $request->upstreamPath,
			method: $request->method,
			// A gateway call is live: it waits only briefly for a paced turn (REQ-RLPC-002).
			config: [
				// Caller input travels unrendered, beneath the source's own query and headers (iq-a-f2).
				CallServiceInterface::CALLER_INPUT => [
					'query' => $request->parameters,
					'headers' => $request->headers,
					'body' => $request->rawBody,
				],
				'pacing' => 'live',
				'logFields' => ['routedTarget' => $target['source'], 'routedReason' => $reason],
			],
			trace: $trace
		);
	}//end dispatch()
}//end class

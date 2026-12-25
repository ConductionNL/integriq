<?php

/**
 * Integriq DisableOriRuledEndpoints repair step.
 *
 * @category Repair
 * @package  OCA\Integriq\Repair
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

namespace OCA\Integriq\Repair;

use OCA\Integriq\Kernel\AppIdentity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * Switches off the ORI parity endpoints whose visibility decidiq decides by
 * rule, not by a filter, where an earlier release seeded them switched on.
 *
 * The app decidiq publishes a person only through a public-role membership,
 * and a vote or vote event only when its round is closed and its decision is
 * public. No fixed filter can express either yet, so persons and memberships
 * would list every person and votes and voteevents answer an empty list.
 * The seed now carries `enabled: false`; seed objects are never overwritten,
 * so an install that seeded them before needs this step. It runs once: a
 * marker in IAppConfig keeps a later upgrade from overruling an administrator
 * who switched one back on. A failure leaves the marker unset, so the next
 * upgrade tries again. Never throws.
 *
 * @spec openspec/changes/archive/2026-11-29-ori-public-serving/specs/endpoint-runtime/spec.md#requirement-an-endpoint-can-be-switched-off-without-being-deleted-req-ep-015
 */
class DisableOriRuledEndpoints implements IRepairStep {

	/**
	 * OpenRegister's object service, resolved only when OpenRegister is present.
	 */
	private const OR_OBJECT_SERVICE = 'OCA\\OpenRegister\\Service\\ObjectService';

	/**
	 * The register and schema of integriq's endpoints.
	 */
	private const REGISTER = 'integriq';

	private const SCHEMA = 'endpoint';

	/**
	 * The seeded endpoints this step switches off.
	 */
	public const SLUGS = ['ori-parity-persons', 'ori-parity-memberships', 'ori-parity-votes', 'ori-parity-voteevents'];

	public const MARKER_KEY = 'ori_ruled_endpoints_disabled';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Resolves OpenRegister's object service.
	 * @param IAppConfig         $appConfig Holds the run-once marker.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly IAppConfig $appConfig,
	) {
	}//end __construct()

	/**
	 * Repair-step name.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/archive/2026-11-29-ori-public-serving/specs/endpoint-runtime/spec.md#requirement-an-endpoint-can-be-switched-off-without-being-deleted-req-ep-015
	 */
	public function getName(): string {
		return 'Switch off the ORI parity endpoints decidiq publishes by rule';
	}//end getName()

	/**
	 * Switch off the ruled endpoints, once.
	 *
	 * @param IOutput $output Repair output channel.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-ori-public-serving/specs/endpoint-runtime/spec.md#requirement-an-endpoint-can-be-switched-off-without-being-deleted-req-ep-015
	 */
	public function run(IOutput $output): void {
		if ($this->appConfig->getValueBool(AppIdentity::APP_ID, self::MARKER_KEY, false) === true) {
			return;
		}

		if (class_exists('\\' . self::OR_OBJECT_SERVICE) === false) {
			$output->info('Integriq: OpenRegister not available; ruled ORI endpoints left for the next upgrade.');
			return;
		}

		try {
			$objectService = $this->container->get(self::OR_OBJECT_SERVICE);
			$switchedOff = 0;
			foreach (self::SLUGS as $slug) {
				$switchedOff += $this->switchOff(objectService: $objectService, slug: $slug);
			}
		} catch (Throwable $e) {
			$output->warning('Integriq: could not switch off the ruled ORI endpoints: ' . get_class($e));
			return;
		}

		$this->appConfig->setValueBool(AppIdentity::APP_ID, self::MARKER_KEY, true);
		$output->info(sprintf('Integriq: switched off %d ruled ORI parity endpoint(s).', $switchedOff));
	}//end run()

	/**
	 * Switch off every endpoint with this slug that is still on.
	 *
	 * @param object $objectService OpenRegister's object service.
	 * @param string $slug          The endpoint's slug.
	 *
	 * @return int How many were switched off.
	 */
	private function switchOff(object $objectService, string $slug): int {
		$found = $objectService->findAll(
			config: ['filters' => ['register' => self::REGISTER, 'schema' => self::SCHEMA, 'slug' => $slug]],
			_rbac: false,
			_multitenancy: false
		);

		$switchedOff = 0;
		foreach (($found['results'] ?? $found) as $endpoint) {
			if (is_object($endpoint) === false || method_exists($endpoint, 'getObject') === false) {
				continue;
			}

			$data = $endpoint->getObject();
			if (is_array($data) === false || ($data['slug'] ?? $slug) !== $slug || ($data['enabled'] ?? true) === false) {
				continue;
			}

			$this->saveDisabled(objectService: $objectService, endpoint: $endpoint, data: $data);
			$switchedOff++;
		}

		return $switchedOff;
	}//end switchOff()

	/**
	 * Save one endpoint with enabled switched off.
	 *
	 * @param object               $objectService The OpenRegister object service.
	 * @param object               $endpoint      The endpoint entity.
	 * @param array<string, mixed> $data          The endpoint data.
	 *
	 * @return void
	 */
	private function saveDisabled(object $objectService, object $endpoint, array $data): void {
		$data['enabled'] = false;
		$objectService->saveObject(
			object: $data,
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: self::REGISTER, schema: self::SCHEMA),
				uuid: (string)$endpoint->getUuid()
			),
			_rbac: false,
			_multitenancy: false
		);
	}//end saveDisabled()
}//end class

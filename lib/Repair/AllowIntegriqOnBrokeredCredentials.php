<?php

/**
 * Integriq AllowIntegriqOnBrokeredCredentials repair step.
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

use OCA\Integriq\Service\BrokeredCallServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * Adds `integriq` to the allowedApps of every brokered credential that allows
 * the old app id `openconnector`.
 *
 * Integriq presented itself to OpenRegister's credential broker as
 * `openconnector`, so every credential minted so far allows only that id. The
 * app now presents itself as `integriq` (#2435); without this step each of
 * those credentials would refuse every brokered call. `openconnector` stays in
 * the list, so nothing that still calls under the old id loses access.
 *
 * Idempotent: a credential that already allows `integriq` is left alone.
 * Never throws: it runs under `<install>` too, where an escaping exception
 * aborts the install. A failure is reported and retried on the next upgrade.
 *
 * @spec openspec/specs/source-credential-custody/spec.md#requirement-inline-secret-migration-executor
 */
class AllowIntegriqOnBrokeredCredentials implements IRepairStep {

	/**
	 * OpenRegister's object service, resolved only when OpenRegister is present.
	 */
	private const OR_OBJECT_SERVICE = 'OCA\\OpenRegister\\Service\\ObjectService';

	/**
	 * The register and schema of OpenRegister's brokered credentials.
	 */
	public const REGISTER = 'credential-broker';

	public const SCHEMA = 'brokeredcredential';

	/**
	 * The app id integriq used with the broker before #2435.
	 */
	public const OLD_APP_ID = 'openconnector';

	/**
	 * Credentials read per page.
	 */
	private const PAGE_SIZE = 200;

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Resolves OpenRegister's object service.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
	) {
	}//end __construct()

	/**
	 * Repair-step name.
	 *
	 * @return string
	 *
	 * @spec openspec/specs/source-credential-custody/spec.md#requirement-inline-secret-migration-executor
	 */
	public function getName(): string {
		return 'Allow integriq on brokered credentials that allow its old app id';
	}//end getName()

	/**
	 * Add the app id to every credential that allows the old one.
	 *
	 * @param IOutput $output Repair output channel.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/source-credential-custody/spec.md#requirement-inline-secret-migration-executor
	 */
	public function run(IOutput $output): void {
		if (class_exists('\\' . self::OR_OBJECT_SERVICE) === false) {
			$output->info('Integriq: OpenRegister not available; brokered credentials left for the next upgrade.');
			return;
		}

		$updated = $this->allowedCount(output: $output);
		if ($updated !== null) {
			$output->info(sprintf('Integriq: allowed integriq on %d brokered credential(s).', $updated));
		}
	}//end run()

	/**
	 * Allow integriq on every brokered credential; a failure is a warning, not a failed upgrade.
	 *
	 * @param IOutput $output The repair output.
	 *
	 * @return int|null How many credentials were updated, or null when it failed.
	 */
	private function allowedCount(IOutput $output): ?int {
		try {
			return $this->allowEverywhere(objectService: $this->container->get(self::OR_OBJECT_SERVICE));
		} catch (Throwable $e) {
			$output->warning('Integriq: could not update the allowedApps of brokered credentials: ' . get_class($e));
			return null;
		}
	}//end allowedCount()

	/**
	 * Page through every credential and update the ones that need it.
	 *
	 * The updates are collected first and saved after the last page, so a save
	 * cannot shift the paging.
	 *
	 * @param object $objectService OpenRegister's object service.
	 *
	 * @return int How many credentials were updated.
	 */
	private function allowEverywhere(object $objectService): int {
		$pending = $this->pendingUpdates(objectService: $objectService);
		foreach ($pending as $uuid => $data) {
			$objectService->saveObject(
				object: $data,
				options: new ObjectSaveOptions(
					target: new ObjectFindTarget(register: self::REGISTER, schema: self::SCHEMA),
					uuid: (string)$uuid
				),
				_rbac: false,
				_multitenancy: false
			);
		}

		return count($pending);
	}//end allowEverywhere()

	/**
	 * Page through every credential and collect the updates to write, keyed by uuid.
	 *
	 * @param object $objectService OpenRegister's object service.
	 *
	 * @return array<string, array<string, mixed>> The pending updates.
	 */
	private function pendingUpdates(object $objectService): array {
		$pending = [];
		$offset  = 0;
		do {
			$rows = $this->page(objectService: $objectService, offset: $offset);
			$pending = $this->withUpdates(pending: $pending, rows: $rows);
			$offset += self::PAGE_SIZE;
			$fullPage = (count($rows) === self::PAGE_SIZE);
		} while ($fullPage === true);

		return $pending;
	}//end pendingUpdates()

	/**
	 * Add the update of every credential on one page that needs one.
	 *
	 * @param array<string, array<string, mixed>> $pending The updates found so far, by uuid.
	 * @param array                               $rows    The credentials on the page.
	 *
	 * @return array<string, array<string, mixed>> The updates, by uuid.
	 */
	private function withUpdates(array $pending, array $rows): array {
		foreach ($rows as $credential) {
			$update = $this->updated(credential: $credential);
			if ($update !== null) {
				$pending[$update['uuid']] = $update['data'];
			}
		}

		return $pending;
	}//end withUpdates()

	/**
	 * One page of credentials.
	 *
	 * @param object $objectService OpenRegister's object service.
	 * @param int    $offset        The page offset.
	 *
	 * @return array<int|string, mixed> The rows.
	 */
	private function page(object $objectService, int $offset): array {
		$config = [
			'filters' => ['register' => self::REGISTER, 'schema' => self::SCHEMA],
			'limit' => self::PAGE_SIZE,
			'offset' => $offset,
		];
		$found = $objectService->findAll(config: $config, _rbac: false, _multitenancy: false);
		$rows  = ($found['results'] ?? $found);
		if (is_array($rows) === false) {
			return [];
		}

		return $rows;
	}//end page()

	/**
	 * The credential's data with the app id added, or null when it needs no change.
	 *
	 * @param mixed $credential One row from the register.
	 *
	 * @return array{uuid: string, data: array<string, mixed>}|null
	 */
	private function updated(mixed $credential): ?array {
		if (is_object($credential) === false || method_exists($credential, 'getObject') === false) {
			return null;
		}

		$data = $credential->getObject();
		if (is_array($data) === false) {
			return null;
		}

		$allowed = ($data['allowedApps'] ?? null);
		if (is_array($allowed) === false
			|| in_array(self::OLD_APP_ID, $allowed, true) === false
			|| in_array(BrokeredCallServiceInterface::APP_ID, $allowed, true) === true
		) {
			return null;
		}

		$uuid = (string)$credential->getUuid();
		if ($uuid === '') {
			return null;
		}

		$data['allowedApps'] = array_values([...$allowed, BrokeredCallServiceInterface::APP_ID]);
		return ['uuid' => $uuid, 'data' => $data];
	}//end updated()
}//end class

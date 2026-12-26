<?php

/**
 * Integriq repair step: keep every source sending what it sent before request options and lifecycle settings were split.
 *
 * A call now carries only a source's declared request options and its
 * `configuration.request` ({@see SourceConfiguration}). Before, every key of
 * `configuration` was merged into the call. This step copies the keys that are
 * neither declared request options nor known lifecycle settings into
 * `configuration.request`, so those calls do not change. Known lifecycle
 * settings stay where they are and leave the request. Runs once (a marker in
 * IAppConfig keeps a later upgrade from copying a key back that an
 * administrator removed), never fatal, and logs key names only, never values.
 *
 * @category Repair
 * @package  OCA\Integriq\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/source-request-lifecycle-split/specs/http-call-engine/spec.md#requirement-a-repair-step-keeps-every-existing-source-sending-what-it-sent-req-srl-002
 */

declare(strict_types=1);

namespace OCA\Integriq\Repair;

use OCA\Integriq\Kernel\AppIdentity;
use OCA\Integriq\Service\Call\SourceConfiguration;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\SavePolicy;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Copies the undeclared request keys of every source into `configuration.request`, once.
 *
 * @spec openspec/changes/source-request-lifecycle-split/specs/http-call-engine/spec.md#requirement-a-repair-step-keeps-every-existing-source-sending-what-it-sent-req-srl-002
 */
class SeparateSourceRequestOptions implements IRepairStep {

	/**
	 * The register the sources live in.
	 *
	 * @var string
	 */
	private const REGISTER = 'integriq';

	/**
	 * The source schema.
	 *
	 * @var string
	 */
	private const SCHEMA = 'source';

	/**
	 * The most sources one run reads.
	 *
	 * @var integer
	 */
	private const MAX_SOURCES = 10000;

	/**
	 * The IAppConfig marker set once every source was handled.
	 *
	 * @var string
	 */
	public const MARKER_KEY = 'source_request_options_separated';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface  $container           Resolves OpenRegister lazily, so the step is a no-op without it.
	 * @param IAppConfig          $appConfig           Holds the run-once marker.
	 * @param LoggerInterface     $logger              Key names only, never values.
	 * @param SourceConfiguration $sourceConfiguration Splits a configuration.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly IAppConfig $appConfig,
		private readonly LoggerInterface $logger,
		private readonly SourceConfiguration $sourceConfiguration = new SourceConfiguration(),
	) {
	}//end __construct()

	/**
	 * The repair step's name.
	 *
	 * @return string
	 *
	 * @spec exclude Framework IRepairStep metadata accessor; no domain behavior.
	 */
	public function getName(): string {
		return 'Separate source request options from lifecycle settings';
	}//end getName()

	/**
	 * Copy the undeclared request keys of every source into its `configuration.request`.
	 *
	 * The marker is set only when every source was read and saved, so a failure is retried on the next upgrade.
	 *
	 * @param IOutput $output The repair output.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/source-request-lifecycle-split/specs/http-call-engine/spec.md#requirement-a-repair-step-keeps-every-existing-source-sending-what-it-sent-req-srl-002
	 */
	public function run(IOutput $output): void {
		if ($this->appConfig->getValueBool(AppIdentity::APP_ID, self::MARKER_KEY, false) === true) {
			return;
		}

		try {
			$objectService = $this->container->get(OrObjectService::class);
		} catch (Throwable) {
			$output->info('Integriq: OpenRegister not available; source request options left for the next upgrade.');
			return;
		}

		$uuids = $this->sourceUuids(objectService: $objectService);
		if ($uuids === null) {
			return;
		}

		$tally   = $this->separateAll(objectService: $objectService, uuids: $uuids);
		$changed = $tally['changed'];
		$failed  = $tally['failed'];

		if ($failed === 0) {
			$this->appConfig->setValueBool(AppIdentity::APP_ID, self::MARKER_KEY, true);
		}

		if ($changed > 0) {
			$output->info('Integriq: kept the request options of ' . $changed . ' source(s) under configuration.request.');
		}
	}//end run()

	/**
	 * What one source becomes, or null when nothing changes.
	 *
	 * Pure, so the rules can be tested without OpenRegister.
	 *
	 * @param array<string,mixed> $source The raw source.
	 *
	 * @return array{source: array<string,mixed>, copied: string[]}|null The source and the copied keys, or null.
	 *
	 * @spec openspec/changes/source-request-lifecycle-split/specs/http-call-engine/spec.md#requirement-a-repair-step-keeps-every-existing-source-sending-what-it-sent-req-srl-002
	 */
	public function migrate(array $source): ?array {
		$configuration = ($source['configuration'] ?? null);
		if (is_array($configuration) === false || $configuration === []) {
			return null;
		}

		$separated = $this->sourceConfiguration->separate(configuration: $configuration);
		if ($separated['copied'] === []) {
			return null;
		}

		$source['configuration'] = $separated['configuration'];

		return ['source' => $source, 'copied' => $separated['copied']];
	}//end migrate()

	/**
	 * Separate every source and count what changed and what failed.
	 *
	 * @param OrObjectService $objectService OpenRegister's object service.
	 * @param string[]        $uuids         The source uuids.
	 *
	 * @return array{changed: int, failed: int} The tally.
	 */
	private function separateAll(OrObjectService $objectService, array $uuids): array {
		$tally = ['changed' => 0, 'failed' => 0];
		foreach ($uuids as $uuid) {
			$result = $this->separateOne(objectService: $objectService, uuid: $uuid);
			if ($result === null) {
				$tally['failed']++;
			} else if ($result === true) {
				$tally['changed']++;
			}
		}

		return $tally;
	}//end separateAll()

	/**
	 * Separate one source, read raw so its write-only values survive the save.
	 *
	 * @param OrObjectService $objectService OpenRegister's object service.
	 * @param string          $uuid          The source uuid.
	 *
	 * @return boolean|null True when changed, false when unchanged, null on failure.
	 */
	private function separateOne(OrObjectService $objectService, string $uuid): ?bool {
		try {
			$entity = $objectService->find(
				id: $uuid,
				options: new ObjectFindOptions(register: self::REGISTER, schema: self::SCHEMA, render: false, audit: false),
				_rbac: false,
				_multitenancy: false
			);
			if ($entity instanceof ObjectEntity === false) {
				return false;
			}

			$migrated = $this->migrate(source: $entity->getObject());
			if ($migrated === null) {
				return false;
			}

			$this->saveSeparated(objectService: $objectService, separated: ['uuid' => $uuid, ...$migrated]);

			return true;
		} catch (Throwable $exception) {
			$this->logger->warning(
				'Integriq: could not separate the request options of a source',
				['uuid' => $uuid, 'exceptionClass' => get_class($exception)]
			);

			return null;
		}//end try
	}//end separateOne()

	/**
	 * Save one separated source silently and log the copied keys.
	 *
	 * @param OrObjectService                                                          $objectService OpenRegister's object service.
	 * @param array{uuid: string, source: array<string,mixed>, copied: string[]} $separated     The source uuid and the migrated source.
	 *
	 * @return void
	 */
	private function saveSeparated(OrObjectService $objectService, array $separated): void {
		$object = $separated['source'];
		unset($object['id']);
		$objectService->saveObject(
			object: $object,
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: self::REGISTER, schema: self::SCHEMA),
				uuid: $separated['uuid'],
				policy: new SavePolicy(silent: true)
			),
			_rbac: false,
			_multitenancy: false
		);

		$this->logCopied(separated: $separated);
	}//end saveSeparated()

	/**
	 * Log the request keys copied into configuration.request.
	 *
	 * @param array{uuid: string, source: array<string,mixed>, copied: string[]} $separated The source uuid and the migrated source.
	 *
	 * @return void
	 */
	private function logCopied(array $separated): void {
		$this->logger->info(
			'Integriq: copied undeclared request keys of a source into configuration.request',
			['uuid' => $separated['uuid'], 'keys' => $separated['copied']]
		);
	}//end logCopied()

	/**
	 * The uuid of every source, or null when they cannot be listed.
	 *
	 * @param OrObjectService $objectService OpenRegister's object service.
	 *
	 * @return string[]|null The uuids.
	 */
	private function sourceUuids(OrObjectService $objectService): ?array {
		$sources = $this->listSources(objectService: $objectService);
		if ($sources === null) {
			return null;
		}

		$uuids = [];
		foreach ($sources as $source) {
			$uuid = $this->uuidOf(source: $source);
			if ($uuid !== null) {
				$uuids[] = $uuid;
			}
		}

		return $uuids;
	}//end sourceUuids()

	/**
	 * Every source as OpenRegister lists it, or null when they cannot be listed.
	 *
	 * @param OrObjectService $objectService OpenRegister's object service.
	 *
	 * @return array<int|string, mixed>|null The listed sources.
	 */
	private function listSources(OrObjectService $objectService): ?array {
		try {
			return $this->resultsOf(sources: $this->findSources(objectService: $objectService));
		} catch (Throwable $exception) {
			$this->logger->warning(
				'Integriq: could not list the sources to separate their request options',
				['exceptionClass' => get_class($exception)]
			);

			return null;
		}
	}//end listSources()

	/**
	 * Ask OpenRegister for every source, up to the cap.
	 *
	 * @param OrObjectService $objectService OpenRegister's object service.
	 *
	 * @return array<int|string, mixed> What OpenRegister answered.
	 */
	private function findSources(OrObjectService $objectService): array {
		return $objectService->findAll(
			config: [
				'filters' => ['register' => self::REGISTER, 'schema' => self::SCHEMA],
				'limit' => self::MAX_SOURCES,
			],
			_rbac: false,
			_multitenancy: false
		);
	}//end findSources()

	/**
	 * The listed sources out of an answer that may wrap them in `results`.
	 *
	 * @param array<int|string, mixed> $sources What OpenRegister answered.
	 *
	 * @return array<int|string, mixed> The listed sources.
	 */
	private function resultsOf(array $sources): array {
		if (is_array($sources['results'] ?? null) === true) {
			return $sources['results'];
		}

		return $sources;
	}//end resultsOf()

	/**
	 * The uuid of one listed source, or null when it has none.
	 *
	 * @param mixed $source A listed source, array or entity (untyped: pdepend counts a native `mixed` as a class).
	 *
	 * @return string|null The uuid.
	 */
	private function uuidOf($source): ?string {
		$uuid = null;
		if (is_array($source) === true) {
			$uuid = ($source['id'] ?? ($source['uuid'] ?? null));
		}

		if ($source instanceof ObjectEntity) {
			$uuid = $source->getUuid();
		}

		if (is_string($uuid) === true && $uuid !== '') {
			return $uuid;
		}

		return null;
	}//end uuidOf()
}//end class

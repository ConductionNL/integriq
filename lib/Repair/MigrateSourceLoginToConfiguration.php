<?php

/**
 * Integriq repair step: move a source's login from the deprecated fields into `configuration`.
 *
 * A source's request settings come from `configuration` only (REQ-SDL-001). The
 * top-level `headers`, `auth`, `apikey`, `authorizationHeader`, `username` and
 * `password` fields have been deprecated since openconnector 0.0.2, but two later
 * changes made the call engine read them again (the `headers` merge in
 * CallService and SourceAuthApplier), so sources exist whose only login is in
 * them. The engine no longer reads them, and this step moves what they hold into
 * `configuration` once, so those sources keep working:
 *
 * - `headers` goes to `configuration.headers`;
 * - `auth: basic` with a username goes to `configuration.auth` = [username, password];
 * - `auth: apikey` with a key goes to `configuration.headers.<authorizationHeader or Authorization>`.
 *
 * Nothing `configuration` already sets is overwritten: the engine already let
 * `configuration` win, so keeping it is what the source did before. The moved
 * values are then cleared. It runs after the inline secret migration
 * (RecordInlineSecretMigrationStatus): a key or password the credential broker
 * already holds is null or a reference here, not a string, and is left alone.
 * Idempotent, never fatal, secret-free in every log line.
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
 * @spec openspec/specs/http-call-engine/spec.md#requirement-logins-in-deprecated-fields-are-moved-into-configuration-req-sdl-002
 */

declare(strict_types=1);

namespace OCA\Integriq\Repair;

use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\SavePolicy;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Moves the deprecated login fields of every source into its configuration.
 *
 * @spec openspec/specs/http-call-engine/spec.md#requirement-logins-in-deprecated-fields-are-moved-into-configuration-req-sdl-002
 */
class MigrateSourceLoginToConfiguration implements IRepairStep {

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
	 * The header an API key goes in when the source names none.
	 *
	 * @var string
	 */
	public const DEFAULT_API_KEY_HEADER = 'Authorization';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Resolves OpenRegister lazily, so the step is a no-op without it.
	 * @param LoggerInterface    $logger    Secret-free logging only.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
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
		return 'Move source logins from the deprecated fields into the source configuration';

	}//end getName()

	/**
	 * Move the login of every source that still holds one in the deprecated fields.
	 *
	 * @param IOutput $output The repair output.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-logins-in-deprecated-fields-are-moved-into-configuration-req-sdl-002
	 */
	public function run(IOutput $output): void {
		try {
			$objectService = $this->container->get(OrObjectService::class);
		} catch (Throwable $exception) {
			$output->info('Integriq: OpenRegister not available; skipping the source login migration.');
			return;
		}

		$moved = 0;
		foreach ($this->sourceUuids(objectService: $objectService) as $uuid) {
			if ($this->migrateOne(objectService: $objectService, uuid: $uuid) === true) {
				$moved++;
			}
		}

		if ($moved > 0) {
			$output->info('Integriq: moved the login of ' . $moved . ' source(s) into their configuration.');
		}

	}//end run()

	/**
	 * What the deprecated fields of one source become, or null when there is nothing to move.
	 *
	 * Pure, so the rules can be tested without OpenRegister.
	 *
	 * @param array<string,mixed> $source The raw source (secrets intact).
	 *
	 * @return array<string,mixed>|null The source with its login moved, or null when unchanged.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-logins-in-deprecated-fields-are-moved-into-configuration-req-sdl-002
	 */
	public function migrate(array $source): ?array {
		$configuration = $source['configuration'] ?? [];
		if (is_array($configuration) === false) {
			$configuration = [];
		}

		$before = $source;
		[$source, $configuration] = $this->moveHeaders(source: $source, configuration: $configuration);
		[$source, $configuration] = $this->moveBasicLogin(source: $source, configuration: $configuration);
		[$source, $configuration] = $this->moveApiKey(source: $source, configuration: $configuration);

		if ($source === $before) {
			return null;
		}

		$source['configuration'] = $configuration;

		return $source;

	}//end migrate()

	/**
	 * Move the deprecated `headers` beneath the configured headers.
	 *
	 * @param array<string,mixed> $source        The source.
	 * @param array<string,mixed> $configuration Its configuration.
	 *
	 * @return array{0: array<string,mixed>, 1: array<string,mixed>} The source and configuration.
	 */
	private function moveHeaders(array $source, array $configuration): array {
		$legacyHeaders = ($source['headers'] ?? null);
		if (is_array($legacyHeaders) === false || $legacyHeaders === []) {
			return [$source, $configuration];
		}

		foreach ($legacyHeaders as $name => $value) {
			$configuration = $this->withHeader(configuration: $configuration, name: (string)$name, value: $value);
		}

		$source['headers'] = null;

		return [$source, $configuration];

	}//end moveHeaders()

	/**
	 * Move a deprecated Basic login into `configuration.auth`, unless one is configured.
	 *
	 * @param array<string,mixed> $source        The source.
	 * @param array<string,mixed> $configuration Its configuration.
	 *
	 * @return array{0: array<string,mixed>, 1: array<string,mixed>} The source and configuration.
	 */
	private function moveBasicLogin(array $source, array $configuration): array {
		$username = (string)($source['username'] ?? '');
		if ($this->strategyOf(source: $source) !== 'basic' || $username === '') {
			return [$source, $configuration];
		}

		if (array_key_exists('auth', $configuration) === false) {
			$configuration['auth'] = [$username, (string)($source['password'] ?? '')];
		}

		$source['username'] = null;
		$source['password'] = null;
		$source['auth'] = null;

		return [$source, $configuration];

	}//end moveBasicLogin()

	/**
	 * Move a deprecated API key into its header, unless that header is configured.
	 *
	 * A key the credential broker already holds is not a string and is left alone.
	 *
	 * @param array<string,mixed> $source        The source.
	 * @param array<string,mixed> $configuration Its configuration.
	 *
	 * @return array{0: array<string,mixed>, 1: array<string,mixed>} The source and configuration.
	 */
	private function moveApiKey(array $source, array $configuration): array {
		$apiKey = ($source['apikey'] ?? null);
		if ($this->strategyOf(source: $source) !== 'apikey' || is_string($apiKey) === false || $apiKey === '') {
			return [$source, $configuration];
		}

		$header = trim((string)($source['authorizationHeader'] ?? ''));
		if ($header === '') {
			$header = self::DEFAULT_API_KEY_HEADER;
		}

		$configuration = $this->withHeader(configuration: $configuration, name: $header, value: $apiKey);
		$source['apikey'] = null;
		$source['authorizationHeader'] = null;
		$source['auth'] = null;

		return [$source, $configuration];

	}//end moveApiKey()

	/**
	 * The deprecated login strategy of a source, lower case.
	 *
	 * @param array<string,mixed> $source The source.
	 *
	 * @return string The strategy, or '' when none.
	 */
	private function strategyOf(array $source): string {
		return strtolower(trim((string)($source['auth'] ?? '')));

	}//end strategyOf()

	/**
	 * Add a header to a configuration, unless the configuration already sets it.
	 *
	 * A configuration names headers either as `headers.<name>` keys or in a
	 * nested `headers` object, and header names are case-insensitive, so both
	 * forms are checked in any case.
	 *
	 * @param array<string,mixed> $configuration The configuration.
	 * @param string              $name          The header name.
	 * @param mixed               $value         The header value.
	 *
	 * @return array<string,mixed> The configuration, with the header when it was not set.
	 */
	private function withHeader(array $configuration, string $name, mixed $value): array {
		$wanted = strtolower($name);
		$nested = $configuration['headers'] ?? [];
		if (is_array($nested) === false) {
			$nested = [];
		}

		foreach (array_keys($nested) as $existing) {
			if (strtolower((string)$existing) === $wanted) {
				return $configuration;
			}
		}

		foreach (array_keys($configuration) as $key) {
			if (strtolower((string)$key) === 'headers.' . $wanted) {
				return $configuration;
			}
		}

		$nested[$name] = $value;
		$configuration['headers'] = $nested;

		return $configuration;

	}//end withHeader()

	/**
	 * Migrate one source, reading it raw so its write-only secrets are intact.
	 *
	 * @param OrObjectService $objectService OpenRegister's object service.
	 * @param string          $uuid          The source uuid.
	 *
	 * @return boolean True when the source was changed.
	 */
	private function migrateOne(OrObjectService $objectService, string $uuid): bool {
		try {
			// `_render: false`: the render boundary strips write-only fields
			// (apikey, password) even for a system read, and those are exactly
			// the values this step moves.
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

			$this->saveSilently(objectService: $objectService, source: ['uuid' => $uuid, 'migrated' => $migrated]);

			return true;
		} catch (Throwable $exception) {
			// Secret-free: the uuid and the exception class only.
			$this->logger->warning(
				'Integriq: could not move the login of a source into its configuration',
				['uuid' => $uuid, 'exceptionClass' => get_class($exception)]
			);

			return false;
		}//end try

	}//end migrateOne()

	/**
	 * Save a migrated source silently so the write raises no lifecycle events.
	 *
	 * @param OrObjectService     $objectService OpenRegister's object service.
	 * @param array<string,mixed> $source        The source `uuid` and the `migrated` source.
	 *
	 * @return void
	 */
	private function saveSilently(OrObjectService $objectService, array $source): void {
		['uuid' => $uuid, 'migrated' => $migrated] = $source;
		unset($migrated['id']);
		$objectService->saveObject(
			object: $migrated,
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: self::REGISTER, schema: self::SCHEMA),
				uuid: $uuid,
				policy: new SavePolicy(silent: true)
			),
			_rbac: false,
			_multitenancy: false
		);
	}//end saveSilently()

	/**
	 * The uuid of every source.
	 *
	 * @param OrObjectService $objectService OpenRegister's object service.
	 *
	 * @return string[] The uuids.
	 */
	private function sourceUuids(OrObjectService $objectService): array {
		try {
			$sources = $objectService->findAll(
				config: [
					'filters' => ['register' => self::REGISTER, 'schema' => self::SCHEMA],
					'limit' => self::MAX_SOURCES,
				],
				_rbac: false,
				_multitenancy: false
			);
		} catch (Throwable $exception) {
			$this->logger->warning(
				'Integriq: could not list the sources for the login migration',
				['exceptionClass' => get_class($exception)]
			);

			return [];
		}

		return (new FoundObjectUuids())->uuids(found: $sources);
	}//end sourceUuids()
}//end class

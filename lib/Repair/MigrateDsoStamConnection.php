<?php

/**
 * Integriq repair step: move the DSO STAM trust from app config into a consumer.
 *
 * Before dso-intake-through-an-integriq-connection the STAM signature trust
 * lived in app config (`dso_pki_*`) and the intake had no identity. Now it
 * lives on the instance's one `dso-stam` consumer, whose `userId` names the
 * account the intake acts as. This step copies the old keys into that
 * consumer once. It leaves `userId` empty: no step guesses an identity. The
 * administrators get one notification asking them to choose the account.
 * Until they do, DSO-LV pushes are answered with 503 and retried.
 *
 * The write is the app's own configuration on nobody's behalf, during a
 * repair, never during a request: the one use `runAsSystem()` allows. It is
 * the only system write of the change.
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
 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/specs/dso-omgevingsloket/spec.md#scenario-existing-configuration-migrates-without-an-account
 */

declare(strict_types=1);

namespace OCA\Integriq\Repair;

use OCA\Integriq\Kernel\AppIdentity;
use OCA\Integriq\Service\Helper\RegisterSave;
use OCA\Integriq\Service\Portal\PortalConnectionInterface;
use OCA\Integriq\Service\Portal\PortalConnectionAlertsInterface;
use OCA\Integriq\Service\SignedPayloadVerifierInterface;
use OCA\Integriq\Service\SystemWrite;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * Creates the dso-stam consumer from the legacy app config, once.
 *
 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/tasks.md#task-5
 */
class MigrateDsoStamConnection implements IRepairStep {

	/**
	 * Constructor.
	 *
	 * @param IAppConfig                  $appConfig         The legacy `dso_pki_*` keys.
	 * @param SignedPayloadVerifierInterface $signatureVerifier Normalises the legacy mode name.
	 * @param ContainerInterface          $container         Resolves the OpenRegister-backed services lazily.
	 * @param SystemWrite $systemWrite The declared-system-write runner.
	 *
	 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/tasks.md#task-5
	 */
	public function __construct(
		private readonly IAppConfig $appConfig,
		private readonly SignedPayloadVerifierInterface $signatureVerifier,
		private readonly ContainerInterface $container,
		private readonly SystemWrite $systemWrite = new SystemWrite(),
	) {

	}//end __construct()

	/**
	 * The repair step's name.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/tasks.md#task-5
	 */
	public function getName(): string {
		return 'Move the DSO STAM signature configuration into a dso-stam consumer';

	}//end getName()

	/**
	 * Create the consumer when the old keys are set and no consumer exists.
	 *
	 * @param IOutput $output The repair output.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/tasks.md#task-5
	 */
	public function run(IOutput $output): void {
		$trust = $this->legacyTrust();
		if ($trust === null) {
			return;
		}

		try {
			$connection = $this->container->get(PortalConnectionInterface::class);
			$objectService = $this->container->get(OrObjectService::class);
			$alerts = $this->container->get(PortalConnectionAlertsInterface::class);
		} catch (Throwable $exception) {
			$output->warning('DSO connection migration skipped: OpenRegister is not available (' . $exception->getMessage() . ').');
			return;
		}

		if ($connection->findConsumers() !== []) {
			return;
		}

		$this->runAsSystem(
			operation: static fn () => $objectService->saveObject(
				object: self::consumerRow(trust: $trust),
				options: RegisterSave::options(register: PortalConnectionInterface::REGISTER, schema: PortalConnectionInterface::SCHEMA_CONSUMER)
			)
		);

		$alerts->notify(reason: PortalConnectionAlertsInterface::REASON_CHOOSE_ACCOUNT);
		$output->info('Created the dso-stam consumer from the dso_pki_* app config. Choose the account the DSO intake acts as.');
	}//end run()

	/**
	 * The dso-stam consumer row built from the legacy trust configuration.
	 *
	 * @param array<string, string> $trust The legacy trust configuration.
	 *
	 * @return array<string, mixed>
	 */
	private static function consumerRow(array $trust): array {
		return [
			'name' => 'DSO-LV (STAM)',
			'description' => 'The STAM koppelvlak of the Omgevingsloket (DSO-LV). Every push is stored as the account in userId.',
			'authorizationType' => PortalConnectionInterface::AUTHORIZATION_TYPE,
			'authorizationConfiguration' => $trust,
			'userId' => '',
		];
	}//end consumerRow()

	/**
	 * Write the app's own configuration on nobody's behalf.
	 *
	 * @param callable $operation The write.
	 *
	 * @return mixed What the write returns.
	 */
	private function runAsSystem(callable $operation): mixed {
		return $this->systemWrite->run(what: 'the DSO connection migration', operation: $operation);

	}//end runAsSystem()

	/**
	 * The legacy trust configuration, or null when no key is set.
	 *
	 * @return array<string, string>|null
	 */
	private function legacyTrust(): ?array {
		$read = fn (string $key): string => $this->appConfig->getValueString(AppIdentity::APP_ID, $key, '');

		$trust = [
			'mode' => $read(SignedPayloadVerifierInterface::CONFIG_MODE),
			'hmacSecret' => $read(SignedPayloadVerifierInterface::CONFIG_HMAC_NAME),
			'signingCertificate' => $read(SignedPayloadVerifierInterface::CONFIG_SIGNING_CERTIFICATE),
			'intermediateChain' => $read(SignedPayloadVerifierInterface::CONFIG_INTERMEDIATE_CHAIN),
			'rootCa' => $read(SignedPayloadVerifierInterface::CONFIG_ROOT_CA),
		];

		if (implode('', $trust) === '') {
			return null;
		}

		$trust['mode'] = $this->signatureVerifier->normalizeMode(mode: $trust['mode']);

		return $trust;

	}//end legacyTrust()
}//end class

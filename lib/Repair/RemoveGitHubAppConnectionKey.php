<?php

/**
 * Repair step that removes the connection key of the retired GitHub App screen.
 *
 * @category Repair
 * @package  OCA\Integriq\Repair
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

namespace OCA\Integriq\Repair;

use OCA\Integriq\Kernel\AppIdentity;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * The retired GitHub App screen kept its connection's public facts in the app config key
 * `github_app_connection`, with the id of a personal broker credential. Nothing reads either
 * any more: the GitHub App is connected through the `github-app` source's registration. This
 * step forgets that credential (best effort) and removes the key. Idempotent, never throws.
 *
 * @spec openspec/specs/github-app-connection/spec.md#requirement-the-github-app-is-connected-through-the-github-app-sources-registration-req-gha-011
 *
 * @psalm-suppress UnusedClass Nextcloud instantiates repair steps from appinfo/info.xml.
 */
class RemoveGitHubAppConnectionKey implements IRepairStep {
	/**
	 * The app config key the retired screen wrote.
	 */
	public const KEY = 'github_app_connection';

	/**
	 * OpenRegister's credential broker, resolved lazily.
	 */
	private const BROKER = 'OCA\OpenRegister\Service\Credential\CredentialBrokerService';

	/**
	 * Constructor.
	 *
	 * @param IAppConfig         $appConfig Reads and removes the key.
	 * @param ContainerInterface $container Resolves OpenRegister's credential broker, which forgets the credential.
	 */
	public function __construct(
		private readonly IAppConfig $appConfig,
		private readonly ContainerInterface $container,
	) {
	}//end __construct()

	/**
	 * The repair step name.
	 *
	 * @return string
	 *
	 * @spec openspec/specs/github-app-connection/spec.md#requirement-the-github-app-is-connected-through-the-github-app-sources-registration-req-gha-011
	 */
	public function getName(): string {
		return 'Remove the connection key of the retired GitHub App screen';
	}//end getName()

	/**
	 * Forget the credential the key names and remove the key.
	 *
	 * @param IOutput $output The repair output.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/github-app-connection/spec.md#requirement-the-github-app-is-connected-through-the-github-app-sources-registration-req-gha-011
	 */
	public function run(IOutput $output): void {
		if ($this->appConfig->hasKey(AppIdentity::APP_ID, self::KEY) === false) {
			return;
		}

		try {
			$facts = json_decode($this->appConfig->getValueString(AppIdentity::APP_ID, self::KEY, ''), true);
			$this->forget(output: $output, credentialId: trim((string) (((array) $facts)['credentialId'] ?? '')));
			$this->appConfig->deleteKey(AppIdentity::APP_ID, self::KEY);
			$output->info('Removed the GitHub App connection key of the retired screen.');
		} catch (Throwable $exception) {
			$output->warning('The GitHub App connection key of the retired screen was not removed ('.$exception::class.').');
		}
	}//end run()

	/**
	 * Forget the personal credential the retired screen stored, reporting a refusal.
	 *
	 * @param IOutput $output       The repair output.
	 * @param string  $credentialId The credential, '' when the key named none.
	 *
	 * @return void
	 */
	private function forget(IOutput $output, string $credentialId): void {
		if ($credentialId === '') {
			return;
		}

		try {
			$this->container->get(self::BROKER)->forget($credentialId, 'personal');
		} catch (Throwable $exception) {
			$output->warning('The credential of the retired GitHub App screen was not removed ('.$exception::class.').');
		}
	}//end forget()
}//end class

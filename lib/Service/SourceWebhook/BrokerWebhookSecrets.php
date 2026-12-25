<?php

/**
 * Webhook registration secrets over OpenRegister's credential broker.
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

use OCA\Integriq\Service\BrokeredCallService;
use OCA\Integriq\Service\BrokeredCallServiceInterface;
use Psr\Container\ContainerInterface;
use SensitiveParameter;
use Throwable;

/**
 * Reads through the same inject-only lookup a source's authentication placeholder
 * takes (owner and allowedApps guards), and writes through the broker's
 * `rewriteInjectable()`, which only rewrites a plain inject-only secret that
 * integriq may read. Every failure answers '' or false; nothing is retried.
 *
 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
 */
final class BrokerWebhookSecrets implements WebhookSecrets {
	/**
	 * The broker's request value object.
	 */
	private const REQUEST_CLASS = 'OCA\OpenRegister\Service\Credential\InjectableSecretRequest';

	/**
	 * Constructor.
	 *
	 * @param BrokeredCallServiceInterface $brokeredCalls Resolves a credential reference.
	 * @param ContainerInterface           $container     Resolves the broker lazily.
	 */
	public function __construct(
		private readonly BrokeredCallServiceInterface $brokeredCalls,
		private readonly ContainerInterface $container,
	) {
	}//end __construct()

	/**
	 * The secret a credential reference names, or ''.
	 *
	 * @param array<string, mixed> $ref The reference.
	 *
	 * @return string The secret, or ''.
	 *
	 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
	 */
	public function read(array $ref): string {
		try {
			return $this->brokeredCalls->resolveCredentialRef(ref: $ref);
		} catch (Throwable) {
			return '';
		}
	}//end read()

	/**
	 * Write a secret over the credential a reference names.
	 *
	 * @param array<string, mixed> $ref    The reference, `{credentialId}` or `{credentialName}`.
	 * @param string               $secret The secret.
	 *
	 * @return bool True when the broker took the write.
	 *
	 * @spec openspec/changes/fix-webhook-registration-paths-and-refusals/specs/source-webhooks/spec.md#requirement-a-provider-secret-is-stored-by-credential-name-or-the-registration-is-undone
	 */
	public function write(array $ref, #[SensitiveParameter] string $secret): bool {
		$credentialId = $this->credentialId(ref: $ref);
		if ($credentialId === '' || class_exists(self::REQUEST_CLASS) === false) {
			return false;
		}

		$requestClass = self::REQUEST_CLASS;
		try {
			$this->container->get(BrokeredCallService::BROKER_CLASS)->rewriteInjectable(
				new $requestClass($credentialId, BrokeredCallServiceInterface::APP_ID),
				$secret
			);
		} catch (Throwable) {
			return false;
		}

		return true;
	}//end write()
	/**
	 * The credential id a reference names, a name resolved through the broker; '' when it names none.
	 *
	 * @param array<string, mixed> $ref The reference.
	 *
	 * @return string
	 */
	private function credentialId(array $ref): string {
		if (trim((string) ($ref['credentialId'] ?? '')) !== '') {
			return trim((string) $ref['credentialId']);
		}

		try {
			return $this->brokeredCalls->credentialIdOf(ref: $ref);
		} catch (Throwable) {
			return '';
		}
	}//end credentialId()
}//end class

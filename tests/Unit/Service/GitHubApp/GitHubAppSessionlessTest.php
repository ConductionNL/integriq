<?php

/**
 * Tests for the sessionless App credential read and webhook signature check through OpenRegister.
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service\Credential
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\GitHubApp;

use OCA\Integriq\Exception\DsoSignatureException;
use OCA\Integriq\Service\BrokeredCallService;
use OCA\Integriq\Service\SessionlessCredentials;
use OCA\Integriq\Service\Dso\DsoAccountRights;
use OCA\Integriq\Service\Dso\DsoConnection;
use OCA\Integriq\Service\GitHubApp\GitHubAppCredentialReader;
use OCA\Integriq\Service\Intake\WebhookConnection;
use OCA\Integriq\Service\Intake\WebhookProfile;
use OCA\Integriq\Service\WebhookSignatureService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Integrations\HmacCheck;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * REQ-GHA-008: a personal App credential is read, and GitHub's signature verified, with no session.
 */
final class GitHubAppSessionlessTest extends TestCase {
	/**
	 * The App credential as the conversion stores it.
	 */
	private const APP_JSON = '{"appId":"1","installationId":"2","privateKeyPem":"pem-fixture","webhookSecret":"whsec-fixture"}';

	/**
	 * Every call the fakes saw, in order.
	 *
	 * @var list<array<int, mixed>>
	 */
	private array $calls = [];

	/**
	 * The stored App for cred-1; any other id is refused, as OpenRegister refuses an unknown credential.
	 *
	 * @param string $credentialId The credential.
	 *
	 * @return string
	 */
	public function secretOf(string $credentialId): string {
		if ($credentialId !== 'cred-1') {
			throw new RuntimeException('Request not permitted');
		}

		return self::APP_JSON;
	}//end secretOf()

	/**
	 * Whether a signature matches the payload under the App's webhook secret.
	 *
	 * @param string $payload   The raw body.
	 * @param string $signature The header value.
	 *
	 * @return bool
	 */
	public function signed(string $payload, string $signature): bool {
		return hash_equals(self::sign(body: $payload), $signature);
	}//end signed()
}//end class

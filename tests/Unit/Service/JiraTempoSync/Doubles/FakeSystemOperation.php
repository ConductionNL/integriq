<?php

/**
 * A stand-in for OpenRegister's system-operation scope and its sessionless credential use.
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service\JiraTempoSync\Doubles
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\JiraTempoSync\Doubles;

use OCA\Integriq\Service\SessionlessCredentials;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * Serves SessionlessCredentials the way OpenRegister does: the signature is
 * checked with the secret held under the credential (Jira `X-Hub-Signature:
 * sha256=<hex>` over the body; Tempo `Tempo-Signature` over body plus
 * `Tempo-Timestamp`, any member of a stored JSON object), and only while the
 * system-operation scope is active and only for integriq.
 */
final class FakeSystemOperation implements ContainerInterface {
	/**
	 * Whether the scope is active.
	 *
	 * @var bool
	 */
	public bool $active = false;

	/**
	 * Every call: [method, credentialId, appId, scheme or purpose].
	 *
	 * @var list<array{0: string, 1: string, 2: string, 3: string}>
	 */
	public array $calls = [];

	/**
	 * Constructor.
	 *
	 * @param array<string, string> $secrets Secret per credential id.
	 */
	public function __construct(
		private readonly array $secrets,
	) {
	}//end __construct()

	/**
	 * A class name no OpenRegister serves: how an OpenRegister from 2.2.0-beta.6 on looks to integriq.
	 */
	public const ABSENT_CLASS = 'OCA\\OpenRegister\\Service\\Credential\\NoSuchSystemOperationCredentials';

	/**
	 * SessionlessCredentials over this double.
	 *
	 * @param string $credentialsClass The class it looks for; {@see ABSENT_CLASS} plays an OpenRegister without the API.
	 *
	 * @return SessionlessCredentials
	 */
	public function credentials(string $credentialsClass=SessionlessCredentials::CREDENTIALS_CLASS): SessionlessCredentials {
		return new SessionlessCredentials(container: $this, logger: new NullLogger(), credentialsClass: $credentialsClass);
	}//end credentials()

	/**
	 * The scope for the context id, this double for the credentials id.
	 *
	 * @param string $id The service id.
	 *
	 * @return object
	 */
	public function get(string $id): object {
		if ($id === SessionlessCredentials::CONTEXT_CLASS) {
			return new class($this) {
				/**
				 * Constructor.
				 *
				 * @param FakeSystemOperation $owner The double.
				 */
				public function __construct(private readonly FakeSystemOperation $owner) {
				}//end __construct()

				/**
				 * Run inside the scope.
				 *
				 * @param callable $operation The call.
				 *
				 * @return mixed
				 */
				public function run(callable $operation): mixed {
					$this->owner->active = true;
					try {
						return $operation();
					} finally {
						$this->owner->active = false;
					}
				}//end run()
			};
		}

		if ($id === SessionlessCredentials::CREDENTIALS_CLASS) {
			return $this;
		}

		throw new RuntimeException('Unknown service '.$id);
	}//end get()

	/**
	 * Whether a service is known.
	 *
	 * @param string $id The service id.
	 *
	 * @return bool
	 */
	public function has(string $id): bool {
		return in_array($id, [SessionlessCredentials::CONTEXT_CLASS, SessionlessCredentials::CREDENTIALS_CLASS], true);
	}//end has()

	/**
	 * OpenRegister's signature check.
	 *
	 * @param string                $credentialId The credential.
	 * @param string                $appId        The calling app.
	 * @param string                $scheme       `jira` or `tempo`.
	 * @param string                $payload      The raw body.
	 * @param array<string, string> $headers      The headers.
	 *
	 * @return bool
	 */
	public function verifyWebhookSignature(string $credentialId, string $appId, string $scheme, string $payload, array $headers): bool {
		$this->calls[] = ['verify', $credentialId, $appId, $scheme];
		$secret        = ($this->secrets[$credentialId] ?? '');
		if ($this->active === false || $appId !== 'integriq' || $secret === '') {
			return false;
		}

		if ($scheme === 'jira') {
			$expected = 'sha256='.hash_hmac('sha256', $payload, $secret);
			return hash_equals($expected, strtolower(trim($headers['X-Hub-Signature'] ?? '')));
		}

		$decoded = json_decode($secret, true);
		$keys    = is_array($decoded) === true ? array_filter($decoded) : [$secret];
		foreach ($keys as $key) {
			$expected = hash_hmac('sha256', $payload.($headers['Tempo-Timestamp'] ?? ''), (string) $key);
			if (hash_equals($expected, strtolower(trim($headers['Tempo-Signature'] ?? ''))) === true) {
				return true;
			}
		}

		return false;
	}//end verifyWebhookSignature()

	/**
	 * OpenRegister's background resolve.
	 *
	 * @param string $credentialId The credential.
	 * @param string $appId        The calling app.
	 * @param string $purpose      The audit label.
	 *
	 * @return string|null
	 */
	public function resolveForSystemOperation(string $credentialId, string $appId, string $purpose): ?string {
		$this->calls[] = ['resolve', $credentialId, $appId, $purpose];
		if ($this->active === false || isset($this->secrets[$credentialId]) === false) {
			throw new RuntimeException('refused');
		}

		return $this->secrets[$credentialId];
	}//end resolveForSystemOperation()
}//end class

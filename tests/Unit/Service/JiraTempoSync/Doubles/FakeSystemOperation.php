<?php

/**
 * A stand-in for OpenRegister's public credential broker contracts.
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

use OCA\Integriq\Service\CredentialOwner;
use OCA\OpenRegister\Kernel\Contracts\Integrations\HmacCheck;
use OCA\OpenRegister\Kernel\Contracts\Integrations\HmacSignature;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Serves integriq's background callers the way OpenRegister's broker does: the HMAC is
 * checked with OpenRegister's own HmacSignature against the secret held under the
 * credential, and a secret is resolved, only for integriq and only as the
 * credential's owner ({@see OWNER}).
 */
final class FakeSystemOperation implements ContainerInterface {
	/**
	 * The owner every non-empty credential id has in this double.
	 */
	public const OWNER = 'owner-1';

	/**
	 * The OpenRegister broker contracts this double serves.
	 */
	public const CONTRACTS = [
		'OCA\\OpenRegister\\Kernel\\Contracts\\Integrations\\CredentialBrokerHmacInterface',
		'OCA\\OpenRegister\\Kernel\\Contracts\\Integrations\\CredentialBrokerInjectionInterface',
	];

	/**
	 * Every call: [method, credentialId, appId, actingUserId] plus the selector for a verify.
	 *
	 * @var list<list<string>>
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
	 * An owner reader that answers {@see OWNER} for every non-empty credential id.
	 *
	 * @param ContainerInterface $container Any container; never asked.
	 *
	 * @return CredentialOwner
	 */
	public static function owner(ContainerInterface $container): CredentialOwner {
		return new class($container) extends CredentialOwner {
			/**
			 * The owner.
			 *
			 * @param string $credentialId The credential.
			 *
			 * @return string|null
			 */
			public function ownerOf(string $credentialId): ?string {
				return FakeSystemOperation::OWNER;
			}//end ownerOf()
		};
	}//end owner()

	/**
	 * This double for both contracts.
	 *
	 * @param string $id The service id.
	 *
	 * @return object
	 */
	public function get(string $id): object {
		if ($this->has(id: $id) === true) {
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
		return in_array($id, self::CONTRACTS, true);
	}//end has()

	/**
	 * OpenRegister's HMAC check, with OpenRegister's own matching.
	 *
	 * @param HmacCheck $check The check.
	 *
	 * @return bool
	 */
	public function verifyHmac(HmacCheck $check): bool {
		$this->calls[] = ['verify', $check->credentialId, $check->appId, $check->actingUserId, $check->signature->scheme->secretSelector];
		$secret        = ($this->secrets[$check->credentialId] ?? '');
		if ($check->appId !== 'integriq' || $check->actingUserId !== self::OWNER || $secret === '') {
			return false;
		}

		return self::hmacMatches(signature: $check->signature, stored: $secret);
	}//end verifyHmac()

	/**
	 * Whether a claimed signature is the hex HMAC-SHA256 of its message under the key its selector picks.
	 *
	 * OpenRegister keeps this matching in its broker (HmacSecretMatch), not on the
	 * HmacSignature value object, so a fake broker does it itself. A `jsonMember:<name>`
	 * selector takes that member of the stored JSON; any other selector takes the whole secret.
	 *
	 * @param HmacSignature $signature The signature to check.
	 * @param string        $stored    The stored secret.
	 *
	 * @return bool
	 */
	public static function hmacMatches(HmacSignature $signature, string $stored): bool {
		$selector = $signature->scheme->secretSelector;
		$key      = $stored;
		if (str_starts_with($selector, 'jsonMember:') === true) {
			$key = (string) ((json_decode($stored, true) ?? [])[substr($selector, strlen('jsonMember:'))] ?? '');
		}

		$given = strtolower(trim($signature->given));
		if ($key === '' || $given === '') {
			return false;
		}

		return hash_equals(hash_hmac('sha256', $signature->message, $key), $given);
	}//end hmacMatches()

	/**
	 * OpenRegister's inject-only resolve.
	 *
	 * @param string      $credentialId         The credential.
	 * @param string      $appId                The calling app.
	 * @param string|null $actingUserId         The asserted user.
	 * @param string|null $actingOrganisationId The asserted organisation.
	 *
	 * @return string|null
	 */
	public function resolveInjectable(string $credentialId, string $appId, ?string $actingUserId=null, ?string $actingOrganisationId=null): ?string {
		$this->calls[] = ['resolve', $credentialId, $appId, (string) $actingUserId];
		if ($appId !== 'integriq' || $actingUserId !== self::OWNER || isset($this->secrets[$credentialId]) === false) {
			throw new RuntimeException('refused');
		}

		return $this->secrets[$credentialId];
	}//end resolveInjectable()
}//end class

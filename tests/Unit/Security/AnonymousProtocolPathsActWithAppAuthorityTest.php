<?php

/**
 * Anonymous protocol paths read and write OpenRegister with the app's authority.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Security
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/authorization-jwt/spec.md#requirement-an-anonymous-protocol-path-acts-with-the-apps-authority-req-010
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Security;

use OCA\Integriq\Service\EndpointService;
use OCA\Integriq\Service\EudiCredentialOfferService;
use OCA\Integriq\Service\EudiStatusListService;
use OCA\Integriq\Service\NotificatiesSubscriberService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * These methods run inside a #[PublicPage] request that carries no Nextcloud
 * user: a ZGW notification callback, an EUDI wallet, an anonymous caller of a
 * public endpoint. The protocol authenticates the caller itself; the
 * OpenRegister call must not depend on an anonymous caller being allowed,
 * because OpenRegister's rbac-default-authenticated change refuses anonymous
 * callers on a schema without its own rule.
 *
 * @spec openspec/specs/authorization-jwt/spec.md#requirement-an-anonymous-protocol-path-acts-with-the-apps-authority-req-010
 */
final class AnonymousProtocolPathsActWithAppAuthorityTest extends TestCase {

	/**
	 * The offer service's own save helper: it passes `_rbac: false` itself (its row below proves it).
	 */
	private const APP_AUTHORITY_SAVE = 'saveUnscoped';

	/**
	 * Every method a public route reaches without a user, with the OpenRegister call it makes.
	 *
	 * @return array<string, array{class-string, string, string}>
	 */
	public static function anonymousPaths(): array {
		return [
			'ZGW callback finds its abonnement' => [NotificatiesSubscriberService::class, 'findAbonnement', 'find'],
			'public endpoint finds its product' => [EndpointService::class, 'resolveProductForEndpoint', 'findAll'],
			'public endpoint rewrites references' => [EndpointService::class, 'rewriteExternalReferences', 'findAll'],
			'public endpoint finds the GET endpoint' => [EndpointService::class, 'findGetEndpointFor', 'findAll'],
			'wallet resolves an offer' => [EudiCredentialOfferService::class, 'resolveOfferForWallet', self::APP_AUTHORITY_SAVE],
			'wallet exchanges a token' => [EudiCredentialOfferService::class, 'exchangeToken', self::APP_AUTHORITY_SAVE],
			'wallet sends a wrong tx_code' => [EudiCredentialOfferService::class, 'checkTxCode', self::APP_AUTHORITY_SAVE],
			'wallet opens a session' => [EudiCredentialOfferService::class, 'openIssuanceSession', self::APP_AUTHORITY_SAVE],
			'wallet receives a credential' => [EudiCredentialOfferService::class, 'issueCredential', self::APP_AUTHORITY_SAVE],
			'consumer creates an offer' => [EudiCredentialOfferService::class, 'createOffer', self::APP_AUTHORITY_SAVE],
			'consumer revokes an offer' => [EudiCredentialOfferService::class, 'revoke', self::APP_AUTHORITY_SAVE],
			'offer service saves as the app' => [EudiCredentialOfferService::class, self::APP_AUTHORITY_SAVE, 'saveObject'],
			'status list is created' => [EudiStatusListService::class, 'findOrCreateStatusList', 'saveObject'],
			'status list assigns an index' => [EudiStatusListService::class, 'assignIndex', 'saveObject'],
			'status list revokes an index' => [EudiStatusListService::class, 'revokeIndex', 'saveObject'],
			'status list is signed for a verifier' => [EudiStatusListService::class, 'signAndCache', 'saveObject'],
		];
	}//end anonymousPaths()

	/**
	 * Each OpenRegister call in the method passes `_rbac: false`, or goes through the helper that does.
	 *
	 * @param class-string $class  The service.
	 * @param string       $method The method a public route reaches.
	 * @param string       $call   The ObjectService method it calls.
	 *
	 * @return void
	 */
	#[DataProvider('anonymousPaths')]
	public function testTheOpenRegisterCallDoesNotDependOnAnAnonymousCaller(string $class, string $method, string $call): void {
		$calls = self::callsIn(body: self::bodyOf(class: $class, method: $method), call: $call);

		$this->assertNotSame(expected: [], actual: $calls, message: $class . '::' . $method . ' makes no ' . $call . ' call any more; update this list.');
		if ($call === self::APP_AUTHORITY_SAVE) {
			return;
		}

		foreach ($calls as $arguments) {
			$this->assertMatchesRegularExpression(
				pattern: '/\b_rbac:\s*false\b/',
				string: $arguments,
				message: $class . '::' . $method . ' calls ' . $call . ' as the anonymous caller.'
			);
		}
	}//end testTheOpenRegisterCallDoesNotDependOnAnAnonymousCaller()

	/**
	 * The source of one method.
	 *
	 * @param class-string $class  The class.
	 * @param string       $method The method.
	 *
	 * @return string The method's source lines.
	 */
	private static function bodyOf(string $class, string $method): string {
		$reflection = new ReflectionMethod($class, $method);
		$lines      = file((string)$reflection->getFileName());

		return implode('', array_slice($lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1));
	}//end bodyOf()

	/**
	 * The argument lists of every `->$call(` in a body.
	 *
	 * @param string $body The method source.
	 * @param string $call The method name called.
	 *
	 * @return list<string> One argument list per call.
	 */
	private static function callsIn(string $body, string $call): array {
		$found  = [];
		$offset = 0;
		$needle = '->' . $call . '(';
		while (($start = strpos($body, $needle, $offset)) !== false) {
			$depth = 1;
			$index = $start + strlen($needle);
			while ($depth > 0 && $index < strlen($body)) {
				$depth += match ($body[$index]) {
					'(' => 1,
					')' => -1,
					default => 0,
				};
				$index++;
			}

			$found[] = substr($body, $start, $index - $start);
			$offset  = $index;
		}

		return $found;
	}//end callsIn()
}//end class

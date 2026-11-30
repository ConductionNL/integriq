<?php

/**
 * A stub OpenID Connect issuer for integriq's live identity-broker round trip.
 *
 * Run behind TLS (the relying party refuses an issuer without https
 * endpoints), for example:
 *
 *   STUB_ISSUER=https://idp-stub.test STUB_KEY=/path/idtoken.key \
 *   STUB_STATE=/tmp/oidc-stub php -S 127.0.0.1:8091 tests/mocks/oidc-issuer/router.php
 *   socat OPENSSL-LISTEN:443,fork,reuseaddr,cert=leaf-bundle.pem,verify=0 TCP:127.0.0.1:8091
 *
 * with idp-stub.test resolving to the host, its CA imported into Nextcloud
 * (`occ security:certificates:import`) and the name in NO_PROXY.
 *
 * Endpoints, the shapes an OIDC provider answers:
 *   GET  /.well-known/openid-configuration  discovery
 *   GET  /jwks                               the public signing key
 *   GET  /authorize                          redirects to redirect_uri with code and state
 *   POST /token                              an RS256 ID token for the code
 *
 * The authorize request may carry test-only knobs, which a real provider
 * ignores: `stub_acr` (the acr claim, default `loa3`), `stub_sub` (the value
 * of the subject claim) and `stub_claim` (its name, default `bsn`). They are
 * kept with the code, so the token answers what the test asked for.
 *
 * Standard library and ext-openssl only.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Mocks
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-substantial-is-the-assurance-floor-req-idpc-006
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

$issuer   = rtrim((string)(getenv('STUB_ISSUER') ?: 'https://idp-stub.test'), '/');
$keyPath  = (string)(getenv('STUB_KEY') ?: __DIR__.'/idtoken.key');
$stateDir = (string)(getenv('STUB_STATE') ?: sys_get_temp_dir().'/oidc-stub');
if (is_dir($stateDir) === false) {
	mkdir($stateDir, 0700, true);
}

$path   = (string)parse_url((string)$_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = (string)$_SERVER['REQUEST_METHOD'];

/**
 * Base64url without padding.
 *
 * @param string $bytes The bytes.
 *
 * @return string
 */
function b64url(string $bytes): string {
	return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

/**
 * Answer JSON.
 *
 * @param array<string,mixed> $body   The body.
 * @param int                 $status The status.
 *
 * @return void
 */
function json(array $body, int $status = 200): void {
	http_response_code($status);
	header('Content-Type: application/json');
	echo json_encode($body, JSON_UNESCAPED_SLASHES);
}

$key = openssl_pkey_get_private((string)file_get_contents($keyPath));
if ($key === false) {
	json(['error' => 'no signing key at STUB_KEY'], 500);
	return true;
}

$details = openssl_pkey_get_details($key);
$kid     = substr(hash('sha256', (string)$details['key']), 0, 16);

if ($method === 'GET' && $path === '/.well-known/openid-configuration') {
	json(
		[
			'issuer' => $issuer,
			'authorization_endpoint' => $issuer.'/authorize',
			'token_endpoint' => $issuer.'/token',
			'jwks_uri' => $issuer.'/jwks',
			'response_types_supported' => ['code'],
			'subject_types_supported' => ['public'],
			'id_token_signing_alg_values_supported' => ['RS256'],
			'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'private_key_jwt'],
		]
	);
	return true;
}

if ($method === 'GET' && $path === '/jwks') {
	json(
		[
			'keys' => [
				[
					'kty' => 'RSA',
					'use' => 'sig',
					'alg' => 'RS256',
					'kid' => $kid,
					'n' => b64url($details['rsa']['n']),
					'e' => b64url($details['rsa']['e']),
				],
			],
		]
	);
	return true;
}

if ($method === 'GET' && $path === '/authorize') {
	$redirect = (string)($_GET['redirect_uri'] ?? '');
	if ($redirect === '' || ($_GET['response_type'] ?? '') !== 'code') {
		json(['error' => 'invalid_request'], 400);
		return true;
	}

	$code = b64url(random_bytes(24));
	file_put_contents(
		$stateDir.'/'.hash('sha256', $code).'.json',
		(string)json_encode(
			[
				'clientId' => (string)($_GET['client_id'] ?? ''),
				'nonce' => (string)($_GET['nonce'] ?? ''),
				'redirectUri' => $redirect,
				'acr' => (string)($_GET['stub_acr'] ?? 'loa3'),
				'claim' => (string)($_GET['stub_claim'] ?? 'bsn'),
				'sub' => (string)($_GET['stub_sub'] ?? '999993653'),
			]
		)
	);

	$query = http_build_query(['code' => $code, 'state' => (string)($_GET['state'] ?? '')]);
	header('Location: '.$redirect.(str_contains($redirect, '?') ? '&' : '?').$query, true, 302);
	return true;
}

if ($method === 'POST' && $path === '/token') {
	$code = (string)($_POST['code'] ?? '');
	$file = $stateDir.'/'.hash('sha256', $code).'.json';
	if ($code === '' || is_file($file) === false) {
		json(['error' => 'invalid_grant'], 400);
		return true;
	}

	// A code answers once.
	$grant = (array)json_decode((string)file_get_contents($file), true);
	unlink($file);

	$now    = time();
	$claims = [
		'iss' => $issuer,
		'aud' => $grant['clientId'],
		'sub' => 'stub-'.substr(hash('sha256', (string)$grant['sub']), 0, 12),
		'iat' => $now,
		'nbf' => $now,
		'exp' => ($now + 300),
		'jti' => b64url(random_bytes(12)),
		'nonce' => $grant['nonce'],
		'acr' => $grant['acr'],
	];
	$claims[(string)$grant['claim']] = $grant['sub'];

	$header = b64url((string)json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => $kid]));
	$body   = b64url((string)json_encode($claims, JSON_UNESCAPED_SLASHES));
	openssl_sign($header.'.'.$body, $signature, $key, OPENSSL_ALGO_SHA256);

	json(
		[
			'access_token' => b64url(random_bytes(24)),
			'token_type' => 'Bearer',
			'expires_in' => 300,
			'id_token' => $header.'.'.$body.'.'.b64url($signature),
		]
	);
	return true;
}

json(['error' => 'not_found', 'path' => $path], 404);
return true;

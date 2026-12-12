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
 * and a SAML identity provider (needs integriq's vendor/ for XML signing):
 *   GET  /saml/metadata                      IdP metadata: signing certificate, Redirect sign-on
 *   GET  /saml/sso                           takes an AuthnRequest (HTTP-Redirect) and answers the
 *                                            auto-post form with a signed Response to the request's
 *                                            AssertionConsumerServiceURL and the RelayState
 *
 * The authorize request may carry test-only knobs, which a real provider
 * ignores: `stub_acr` (the acr claim, default `loa3`), `stub_sub` (the value
 * of the subject claim) and `stub_claim` (its name, default `bsn`). They are
 * kept with the code, so the token answers what the test asked for. The SAML
 * sign-on takes `stub_classref` (the AuthnContextClassRef, default
 * Smartcard), `stub_attr` (the subject attribute's name, default
 * `urn:nl-eid-gdi:1.0:id:BSN`) and `stub_sub` the same way.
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
 * @spec openspec/changes/archive/2026-11-30-portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-substantial-is-the-assurance-floor-req-idpc-006
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

/**
 * An environment value, or its default when unset or empty.
 *
 * @param string $name    The variable.
 * @param string $default The default.
 *
 * @return string
 */
function env(string $name, string $default): string {
	$value = getenv($name);
	if (is_string($value) === false || $value === '') {
		return $default;
	}

	return $value;
}

$issuer   = rtrim(env(name: 'STUB_ISSUER', default: 'https://idp-stub.test'), '/');
$keyPath  = env(name: 'STUB_KEY', default: __DIR__.'/idtoken.key');
$stateDir = env(name: 'STUB_STATE', default: sys_get_temp_dir().'/oidc-stub');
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

/**
 * The identity provider's certificate and key, made once and kept in the state directory.
 *
 * @param string $stateDir The state directory.
 *
 * @return array{0: string, 1: string} Certificate and key, PEM.
 */
function samlIdentityProviderKeys(string $stateDir): array {
	$file = $stateDir.'/saml-idp.json';
	if (is_file($file) === true) {
		return (array)json_decode((string)file_get_contents($file), true);
	}

	$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
	$csr = openssl_csr_new(['commonName' => 'idp-stub saml'], $key, ['digest_alg' => 'sha256']);
	openssl_x509_export(openssl_csr_sign($csr, null, $key, 2, ['digest_alg' => 'sha256']), $certificate);
	openssl_pkey_export($key, $keyPem);
	file_put_contents($file, (string)json_encode([$certificate, $keyPem]));

	return [$certificate, $keyPem];
}

/**
 * An unsigned assertion for one AuthnRequest.
 *
 * @param string               $entityId     The identity provider's EntityID.
 * @param string               $inResponseTo The AuthnRequest ID.
 * @param string               $acsUrl       The assertion consumer service.
 * @param string               $audience     The SP EntityID.
 * @param string               $classRef     The AuthnContextClassRef.
 * @param array<string,string> $attributes   Attribute name => value.
 *
 * @return string
 */
function samlAssertion(string $entityId, string $inResponseTo, string $acsUrl, string $audience, string $classRef, array $attributes): string {
	$at = static fn (int $offset): string => gmdate('Y-m-d\\TH:i:s\\Z', (time() + $offset));
	$statement = '';
	foreach ($attributes as $name => $value) {
		$statement .= '<saml:Attribute Name="'.htmlspecialchars($name).'" NameFormat="urn:oasis:names:tc:SAML:2.0:attrname-format:uri">'
			.'<saml:AttributeValue>'.htmlspecialchars($value).'</saml:AttributeValue></saml:Attribute>';
	}

	return '<saml:Assertion xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion" ID="_a'.bin2hex(random_bytes(16)).'"'
		.' Version="2.0" IssueInstant="'.$at(0).'">'
		.'<saml:Issuer>'.$entityId.'</saml:Issuer>'
		.'<saml:Subject><saml:NameID Format="urn:oasis:names:tc:SAML:2.0:nameid-format:transient">_t'.bin2hex(random_bytes(8)).'</saml:NameID>'
		.'<saml:SubjectConfirmation Method="urn:oasis:names:tc:SAML:2.0:cm:bearer">'
		.'<saml:SubjectConfirmationData InResponseTo="'.htmlspecialchars($inResponseTo).'"'
		.' Recipient="'.htmlspecialchars($acsUrl).'" NotOnOrAfter="'.$at(300).'"/>'
		.'</saml:SubjectConfirmation></saml:Subject>'
		.'<saml:Conditions NotBefore="'.$at(-60).'" NotOnOrAfter="'.$at(300).'">'
		.'<saml:AudienceRestriction><saml:Audience>'.htmlspecialchars($audience).'</saml:Audience></saml:AudienceRestriction>'
		.'</saml:Conditions>'
		.'<saml:AuthnStatement AuthnInstant="'.$at(0).'" SessionIndex="_s1">'
		.'<saml:AuthnContext><saml:AuthnContextClassRef>'.htmlspecialchars($classRef).'</saml:AuthnContextClassRef></saml:AuthnContext>'
		.'</saml:AuthnStatement>'
		.'<saml:AttributeStatement>'.$statement.'</saml:AttributeStatement>'
		.'</saml:Assertion>';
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
	$separator = '?';
	if (str_contains($redirect, '?') === true) {
		$separator = '&';
	}

	header('Location: '.$redirect.$separator.$query, true, 302);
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

if (str_starts_with($path, '/saml/') === true) {
	require_once env(name: 'STUB_VENDOR', default: __DIR__.'/../../../vendor/autoload.php');
	$idpKeys = samlIdentityProviderKeys(stateDir: $stateDir);
	$entityId = $issuer.'/saml';

	if ($method === 'GET' && $path === '/saml/metadata') {
		header('Content-Type: application/samlmetadata+xml');
		echo '<?xml version="1.0"?>'
			.'<md:EntityDescriptor xmlns:md="urn:oasis:names:tc:SAML:2.0:metadata" xmlns:ds="http://www.w3.org/2000/09/xmldsig#" entityID="'.$entityId.'">'
			.'<md:IDPSSODescriptor WantAuthnRequestsSigned="true" protocolSupportEnumeration="urn:oasis:names:tc:SAML:2.0:protocol">'
			.'<md:KeyDescriptor use="signing"><ds:KeyInfo><ds:X509Data><ds:X509Certificate>'
			.trim(str_replace(['-----BEGIN CERTIFICATE-----', '-----END CERTIFICATE-----', "\n", "\r"], '', $idpKeys[0]))
			.'</ds:X509Certificate></ds:X509Data></ds:KeyInfo></md:KeyDescriptor>'
			.'<md:SingleSignOnService Binding="urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect" Location="'.$issuer.'/saml/sso"/>'
			.'</md:IDPSSODescriptor></md:EntityDescriptor>';
		return true;
	}

	if ($method === 'GET' && $path === '/saml/sso') {
		$request = new DOMDocument();
		$inflated = gzinflate((string)base64_decode((string)($_GET['SAMLRequest'] ?? ''), true));
		if ($inflated === false || $request->loadXML($inflated, LIBXML_NONET) === false) {
			json(['error' => 'unreadable SAMLRequest'], 400);
			return true;
		}

		$root = $request->documentElement;
		$requestId = (string)$root->getAttribute('ID');
		$acsUrl = (string)$root->getAttribute('AssertionConsumerServiceURL');
		$spIssuer = $request->getElementsByTagNameNS('urn:oasis:names:tc:SAML:2.0:assertion', 'Issuer')->item(0);
		$audience = '';
		if ($spIssuer !== null) {
			$audience = trim((string)$spIssuer->textContent);
		}

		$assertion = samlAssertion(
			entityId: $entityId,
			inResponseTo: $requestId,
			acsUrl: $acsUrl,
			audience: $audience,
			classRef: (string)($_GET['stub_classref'] ?? 'urn:oasis:names:tc:SAML:2.0:ac:classes:Smartcard'),
			attributes: [(string)($_GET['stub_attr'] ?? 'urn:nl-eid-gdi:1.0:id:BSN') => (string)($_GET['stub_sub'] ?? '999993653')]
		);
		$signed = \OneLogin\Saml2\Utils::addSign(
			$assertion,
			$idpKeys[1],
			$idpKeys[0],
			\RobRichards\XMLSecLibs\XMLSecurityKey::RSA_SHA256,
			'http://www.w3.org/2001/04/xmlenc#sha256'
		);

		$response = new DOMDocument();
		$response->loadXML(
			'<samlp:Response xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion"'
			.' ID="_r'.bin2hex(random_bytes(16)).'" Version="2.0" IssueInstant="'.gmdate('Y-m-d\\TH:i:s\\Z').'"'
			.' Destination="'.htmlspecialchars($acsUrl).'" InResponseTo="'.htmlspecialchars($requestId).'">'
			.'<saml:Issuer>'.$entityId.'</saml:Issuer>'
			.'<samlp:Status><samlp:StatusCode Value="urn:oasis:names:tc:SAML:2.0:status:Success"/></samlp:Status>'
			.'</samlp:Response>'
		);
		$signedDocument = new DOMDocument();
		$signedDocument->loadXML($signed);
		$node = $response->importNode($signedDocument->documentElement, true);
		$response->documentElement->appendChild($node);
		// The enveloped signature goes right after the Issuer, as the schema wants.
		$signature = $node->getElementsByTagNameNS('http://www.w3.org/2000/09/xmldsig#', 'Signature')->item(0);
		$assertionIssuer = $node->getElementsByTagNameNS('urn:oasis:names:tc:SAML:2.0:assertion', 'Issuer')->item(0);
		if ($signature !== null && $assertionIssuer !== null) {
			$node->insertBefore($signature, $assertionIssuer->nextSibling);
		}

		header('Content-Type: text/html; charset=utf-8');
		echo '<!DOCTYPE html><html><body onload="document.forms[0].submit()">'
			.'<form method="post" action="'.htmlspecialchars($acsUrl).'">'
			.'<input type="hidden" name="SAMLResponse" value="'.base64_encode((string)$response->saveXML()).'"/>'
			.'<input type="hidden" name="RelayState" value="'.htmlspecialchars((string)($_GET['RelayState'] ?? '')).'"/>'
			.'</form></body></html>';
		return true;
	}
}//end if

json(['error' => 'not_found', 'path' => $path], 404);
return true;

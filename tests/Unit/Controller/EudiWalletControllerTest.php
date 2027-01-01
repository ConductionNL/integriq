<?php

/**
 * Unit tests for EudiWalletController.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-07-13-eudi-wallet-credential-issuance/specs/eudi-wallet-credential-issuance/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\EudiWalletController;
use OCA\Integriq\Exception\AuthenticationException;
use OCA\Integriq\Exception\EudiIssuanceException;
use OCA\Integriq\Service\Consumer\ConsumerPrivilegeGate;
use OCA\Integriq\Service\Consumer\OpenRegisterCredentialBridge;
use OCA\Integriq\Service\EudiCredentialOfferService;
use OCA\Integriq\Service\EudiIssuerKeyService;
use OCA\Integriq\Service\EudiStatusListService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\Security\Bruteforce\IThrottler;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for the EUDI wallet issuance controller — auth gating on the
 * app-facing routes and dispatch/error-mapping on the wallet-facing routes.
 *
 * @spec openspec/changes/archive/2026-07-13-eudi-wallet-credential-issuance/specs/eudi-wallet-credential-issuance/spec.md
 */
class EudiWalletControllerTest extends TestCase {

	/**
	 * @var \PHPUnit\Framework\MockObject\MockObject|IRequest
	 */
	private $request;

	/**
	 * @var \PHPUnit\Framework\MockObject\MockObject|EudiCredentialOfferService
	 */
	private $offerService;

	/**
	 * @var \PHPUnit\Framework\MockObject\MockObject|EudiIssuerKeyService
	 */
	private $keyService;

	/**
	 * @var \PHPUnit\Framework\MockObject\MockObject|EudiStatusListService
	 */
	private $statusListService;

	/**
	 * @var \PHPUnit\Framework\MockObject\MockObject|AuthorizationService
	 */
	private $authorizationService;

	/**
	 * @var \PHPUnit\Framework\MockObject\MockObject|IThrottler
	 */
	private $throttler;

	/**
	 * @var EudiWalletController
	 */
	private EudiWalletController $controller;

	/**
	 * The consumer privilege gate.
	 *
	 * @var ConsumerPrivilegeGate|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $privilegeGate;

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->request = $this->createMock(IRequest::class);
		$this->offerService = $this->createMock(EudiCredentialOfferService::class);
		$this->keyService = $this->createMock(EudiIssuerKeyService::class);
		$this->statusListService = $this->createMock(EudiStatusListService::class);
		$this->authorizationService = $this->createMock(OpenRegisterCredentialBridge::class);
		$this->throttler = $this->createMock(IThrottler::class);
		$this->privilegeGate = $this->createMock(ConsumerPrivilegeGate::class);
		$this->privilegeGate->method('mayUse')->willReturnCallback(
			fn (ObjectEntity $consumer, string $scope): bool => ($scope === ConsumerPrivilegeGate::SCOPE_EUDI_ISSUE && $consumer->getUuid() !== 'consumer-without-scope')
		);

		$this->request->method('getServerProtocol')->willReturn('https');
		$this->request->method('getServerHost')->willReturn('example.test');

		$this->controller = new EudiWalletController(
			'integriq',
			$this->request,
			$this->offerService,
			$this->keyService,
			$this->statusListService,
			$this->authorizationService,
			$this->throttler,
			$this->createMock(LoggerInterface::class),
			$this->privilegeGate
		);

	}//end setUp()

	/**
	 * REQ-EUDI-004: a missing bearer token is rejected 401 before the offer
	 * service is ever called.
	 *
	 * @return void
	 * @spec openspec/specs/eudi-wallet-credential-issuance/spec.md#scenario-an-unauthenticated-caller-cannot-create-an-offer
	 */
	public function testCreateOfferWithoutBearerTokenIs401(): void {
		$this->request->method('getHeader')->with('Authorization')->willReturn('');
		$this->offerService->expects($this->never())->method('createOffer');

		$response = $this->controller->createOffer();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());

	}//end testCreateOfferWithoutBearerTokenIs401()

	/**
	 * REQ-EUDI-004: a JWT that fails verification is rejected 401 before the
	 * offer service is ever called.
	 *
	 * @return void
	 */
	public function testCreateOfferWithInvalidJwtIs401(): void {
		$this->request->method('getHeader')->with('Authorization')->willReturn('Bearer garbage');
		$this->authorizationService->method('authorizeJwt')
			->willThrowException(new AuthenticationException('bad token', []));
		$this->offerService->expects($this->never())->method('createOffer');

		$response = $this->controller->createOffer();

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());

	}//end testCreateOfferWithInvalidJwtIs401()

	/**
	 * A correctly-authenticated consumer creates an offer and receives
	 * `{offerUrl, credentialOfferUri, qrPayload}`.
	 *
	 * @return void
	 * @spec openspec/specs/eudi-wallet-credential-issuance/spec.md#scenario-a-correctly-authenticated-consumer-creates-an-offer
	 */
	public function testCreateOfferSuccessReturnsOfferUrls(): void {
		$this->request->method('getHeader')->with('Authorization')->willReturn('Bearer valid.jwt.token');
		$this->request->method('getParams')->willReturn(['format' => 'jwt_vc_json']);

		$consumer = new ObjectEntity();
		$consumer->setUuid('consumer-1');

		$this->authorizationService->method('getResolvedConsumer')->willReturn($consumer);
		$this->offerService->expects($this->once())
			->method('createOffer')
			->with(['format' => 'jwt_vc_json'], 'consumer-1')
			->willReturn(['uuid' => 'offer-uuid-1', 'offerCode' => 'plaintext-code']);

		$response = $this->controller->createOffer();
		$data = $response->getData();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertStringContainsString('offer-uuid-1', $data['credentialOfferUri']);
		$this->assertStringStartsWith('openid-credential-offer://', $data['offerUrl']);
		$this->assertSame($data['offerUrl'], $data['qrPayload']);

	}//end testCreateOfferSuccessReturnsOfferUrls()

	/**
	 * A consumer without the `eudi.issue` scope can neither create nor revoke an offer.
	 *
	 * @return void
	 */
	public function testCreateOfferWithoutIssueScopeIs403(): void {
		$this->request->method('getHeader')->with('Authorization')->willReturn('Bearer valid.jwt.token');

		$consumer = new ObjectEntity();
		$consumer->setUuid('consumer-without-scope');
		$this->authorizationService->method('getResolvedConsumer')->willReturn($consumer);
		$this->offerService->expects($this->never())->method('createOffer');
		$this->offerService->expects($this->never())->method('revoke');

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller->createOffer()->getStatus());
		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller->revoke(id: 'offer-1')->getStatus());
	}//end testCreateOfferWithoutIssueScopeIs403()

	/**
	 * A service-level rejection (EudiIssuanceException) is rendered with its
	 * declared HTTP status.
	 *
	 * @return void
	 */
	public function testCreateOfferMapsServiceRejectionToDeclaredStatus(): void {
		$this->request->method('getHeader')->with('Authorization')->willReturn('Bearer valid.jwt.token');
		$this->request->method('getParams')->willReturn([]);

		$consumer = new ObjectEntity();
		$consumer->setUuid('consumer-1');
		$this->authorizationService->method('getResolvedConsumer')->willReturn($consumer);

		$this->offerService->method('createOffer')
			->willThrowException(new EudiIssuanceException('subjectId is required', 400, 'invalid_request'));

		$response = $this->controller->createOffer();

		$this->assertSame(400, $response->getStatus());
		$this->assertSame('invalid_request', $response->getData()['error']);

	}//end testCreateOfferMapsServiceRejectionToDeclaredStatus()

	/**
	 * REQ-EUDI-005: an unresolvable offer id returns a generic 404 and counts
	 * as one brute-force attempt.
	 *
	 * @return void
	 */
	public function testResolveOfferNotFoundReturns404(): void {
		$this->offerService->method('resolveOfferForWallet')->willReturn(null);
		$this->request->method('getRemoteAddress')->willReturn('203.0.113.7');
		$this->throttler->expects($this->once())
			->method('registerAttempt')
			->with('openconnector_eudi_wallet_credential', '203.0.113.7');

		$response = $this->controller->resolveOffer('unknown-id');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());

	}//end testResolveOfferNotFoundReturns404()

	/**
	 * REQ-EUDI-008: a published status list is served as a raw JWT with the
	 * `application/statuslist+jwt` content type, not wrapped in JSON.
	 *
	 * @return void
	 */
	public function testStatusListReturnsRawJwtWithCorrectContentType(): void {
		$this->statusListService->method('getPublishedToken')->with('list-1')->willReturn('a.b.c');

		$response = $this->controller->statusList('list-1');

		$this->assertInstanceOf(DataDisplayResponse::class, $response);
		$this->assertSame('a.b.c', $response->render());

		// getHeaders() merges in NC-server-derived headers (CSP, request id)
		// that require a bootstrapped \OC::$server — not available in a unit
		// test. Read the raw per-response header map via reflection instead.
		$reflection = new \ReflectionProperty(\OCP\AppFramework\Http\Response::class, 'headers');
		$reflection->setAccessible(true);
		$this->assertSame('application/statuslist+jwt', $reflection->getValue($response)['Content-Type']);

	}//end testStatusListReturnsRawJwtWithCorrectContentType()

	/**
	 * A missing status list row returns a JSON 404, not a raw response.
	 *
	 * @return void
	 */
	public function testStatusListNotFoundReturnsJson404(): void {
		$this->statusListService->method('getPublishedToken')->willReturn(null);

		$response = $this->controller->statusList('unknown-id');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());

	}//end testStatusListNotFoundReturnsJson404()

	/**
	 * REQ-EUDI-006: token() delegates to the offer service and maps a
	 * rejection to its declared error code.
	 *
	 * @return void
	 */
	public function testTokenMapsInvalidGrantRejection(): void {
		$this->request->method('getParams')->willReturn(['grant_type' => 'unsupported']);
		$this->offerService->method('exchangeToken')
			->willThrowException(new EudiIssuanceException('bad grant', 400, 'invalid_grant'));

		$response = $this->controller->token();

		$this->assertSame(400, $response->getStatus());
		$this->assertSame('invalid_grant', $response->getData()['error']);

	}//end testTokenMapsInvalidGrantRejection()

	/**
	 * REQ-EUDI-009: revoke() requires the same consumer authentication as
	 * offer creation.
	 *
	 * @return void
	 */
	public function testRevokeWithoutBearerTokenIs401(): void {
		$this->request->method('getHeader')->with('Authorization')->willReturn('');
		$this->offerService->expects($this->never())->method('revoke');

		$response = $this->controller->revoke('offer-1');

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());

	}//end testRevokeWithoutBearerTokenIs401()

	/**
	 * REQ-EUDI-003: the issuer-metadata document is what a wallet reads to
	 * discover where to send a credential request, so the two endpoint URLs it
	 * advertises are the contract. Both are asserted by value — a metadata
	 * document that merely "is a JSONResponse" would still be broken if it
	 * pointed a wallet at the wrong host.
	 *
	 * @return void
	 */
	public function testIssuerMetadataAdvertisesTheResolvableCredentialAndTokenEndpoints(): void {
		$this->offerService->method('resolveOrganisationId')->willReturn('org-1');
		$this->keyService->method('getJwks')->with('org-1')->willReturn(['keys' => []]);

		$response = $this->controller->issuerMetadata();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$data = $response->getData();

		$this->assertSame('https://example.test', $data['credential_issuer']);
		$this->assertSame(
			'https://example.test/index.php/apps/integriq/api/eudi/credential',
			$data['credential_endpoint']
		);
		$this->assertSame(
			'https://example.test/index.php/apps/integriq/api/eudi/token',
			$data['token_endpoint']
		);
		$this->assertSame(['keys' => []], $data['jwks']);

	}//end testIssuerMetadataAdvertisesTheResolvableCredentialAndTokenEndpoints()

	/**
	 * REQ-EUDI-003: the two credential configurations a wallet may request are
	 * part of the published contract, and their `format` values are what the
	 * credential endpoint dispatches on (REQ-EUDI-007).
	 *
	 * @return void
	 * @spec openspec/specs/eudi-wallet-credential-issuance/spec.md#scenario-metadata-lists-every-configured-credential-configuration
	 */
	public function testIssuerMetadataPublishesBothSupportedCredentialConfigurations(): void {
		$this->offerService->method('resolveOrganisationId')->willReturn('org-1');
		$this->keyService->method('getJwks')->willReturn(['keys' => [['kty' => 'EC', 'kid' => 'k-1']]]);

		$metadata = $this->controller->issuerMetadata()->getData();
		$configurations = $metadata['credential_configurations_supported'];
		$this->assertSame(expected: [['kty' => 'EC', 'kid' => 'k-1']], actual: $metadata['jwks']['keys']);

		$this->assertArrayHasKey('edci-diploma', $configurations);
		$this->assertSame('jwt_vc_json', $configurations['edci-diploma']['format']);
		$this->assertSame('edci_diploma', $configurations['edci-diploma']['scope']);

		$this->assertArrayHasKey('open-badges-3', $configurations);
		$this->assertSame('dc+sd-jwt', $configurations['open-badges-3']['format']);
		$this->assertSame('open-badges-3', $configurations['open-badges-3']['vct']);

	}//end testIssuerMetadataPublishesBothSupportedCredentialConfigurations()

	/**
	 * REQ-EUDI-007: the credential endpoint forwards the wallet's bearer token
	 * and its request body to the issuance service unchanged. Asserting the
	 * arguments is the point — a credential issued against the wrong token is
	 * the failure this endpoint exists to prevent.
	 *
	 * @return void
	 */
	public function testCredentialForwardsTheBearerTokenAndBodyToIssuance(): void {
		$params = ['format' => 'jwt_vc_json', 'proof' => ['jwt' => 'proof-jwt']];

		$this->request->method('getHeader')->with('Authorization')->willReturn('Bearer wallet-token');
		$this->request->method('getParams')->willReturn($params);

		$this->offerService->expects($this->once())
			->method('issueCredential')
			->with($this->identicalTo('wallet-token'), $this->identicalTo($params))
			->willReturn(['credential' => 'issued-vc']);

		$response = $this->controller->credential();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertSame('issued-vc', $response->getData()['credential']);

	}//end testCredentialForwardsTheBearerTokenAndBodyToIssuance()

	/**
	 * REQ-EUDI-007: a rejected proof-of-possession must surface with the status
	 * and error code the exception declares, not be flattened into a generic
	 * failure a wallet cannot act on.
	 *
	 * @return void
	 */
	public function testCredentialMapsAnIssuanceRejectionToItsDeclaredStatusAndCode(): void {
		$this->request->method('getHeader')->with('Authorization')->willReturn('Bearer wallet-token');
		$this->request->method('getParams')->willReturn([]);

		$this->offerService->method('issueCredential')->willThrowException(
			new EudiIssuanceException('proof of possession failed', 400, 'invalid_proof')
		);

		$response = $this->controller->credential();

		$this->assertSame(400, $response->getStatus());
		$this->assertSame('invalid_proof', $response->getData()['error']);

	}//end testCredentialMapsAnIssuanceRejectionToItsDeclaredStatusAndCode()

	/**
	 * Authenticate the request as consumer `consumer-1`.
	 *
	 * @return void
	 */
	private function authenticateAsConsumer(): void {
		$this->request->method('getHeader')->with('Authorization')->willReturn('Bearer valid.jwt.token');
		$consumer = new ObjectEntity();
		$consumer->setUuid('consumer-1');
		$this->authorizationService->method('getResolvedConsumer')->willReturn($consumer);

	}//end authenticateAsConsumer()

	/**
	 * A verified token that resolves no consumer is still a 401, and no offer is made.
	 *
	 * @return void
	 * @spec openspec/specs/eudi-wallet-credential-issuance/spec.md#scenario-an-unauthenticated-caller-cannot-create-an-offer
	 */
	public function testCreateOfferWithoutResolvedConsumerIs401(): void {
		$this->request->method('getHeader')->with('Authorization')->willReturn('Bearer valid.jwt.token');
		$this->authorizationService->expects($this->once())->method('authorizeJwt')->with('Bearer valid.jwt.token');
		$this->authorizationService->method('getResolvedConsumer')->willReturn(null);
		$this->offerService->expects($this->never())->method('createOffer');

		$response = $this->controller->createOffer();

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
		$this->assertSame(
			['error' => 'invalid_token', 'message' => 'No consumer could be resolved for this token'],
			$response->getData()
		);

	}//end testCreateOfferWithoutResolvedConsumerIs401()

	/**
	 * REQ-EUDI-009: an authenticated consumer revokes its offer by id.
	 *
	 * @return void
	 */
	public function testRevokeRevokesTheOfferForTheAuthenticatedConsumer(): void {
		$this->authenticateAsConsumer();
		$this->offerService->expects($this->once())
			->method('revoke')
			->with('offer-1', 'consumer-1')
			->willReturn(['alreadyRevoked' => true]);

		$response = $this->controller->revoke('offer-1');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['status' => 'revoked', 'alreadyRevoked' => true], $response->getData());

	}//end testRevokeRevokesTheOfferForTheAuthenticatedConsumer()

	/**
	 * A revoke rejection (another consumer's offer, unknown id) renders with its declared status.
	 *
	 * @return void
	 */
	public function testRevokeMapsServiceRejectionToDeclaredStatus(): void {
		$this->authenticateAsConsumer();
		$this->offerService->method('revoke')
			->willThrowException(new EudiIssuanceException('not yours', 404, 'not_found'));

		$response = $this->controller->revoke('offer-1');

		$this->assertSame(404, $response->getStatus());
		$this->assertSame('not_found', $response->getData()['error']);

	}//end testRevokeMapsServiceRejectionToDeclaredStatus()

	/**
	 * A resolvable offer is returned to the wallet as-is, and no failed attempt is counted.
	 *
	 * @return void
	 */
	public function testResolveOfferReturnsTheOffer(): void {
		$offer = ['credential_issuer' => 'https://example.test', 'credential_configuration_ids' => ['x']];
		$this->offerService->expects($this->once())->method('resolveOfferForWallet')->with('offer-1')->willReturn($offer);
		$this->throttler->expects($this->never())->method('registerAttempt');

		$response = $this->controller->resolveOffer('offer-1');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame($offer, $response->getData());

	}//end testResolveOfferReturnsTheOffer()

	/**
	 * A failing throttler is logged as a warning and never changes the wallet's 404.
	 *
	 * @return void
	 */
	public function testThrottlerFailureIsLoggedAndTheResponseUnchanged(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())
			->method('warning')
			->with('EudiWalletController: registerAttempt failed: cache down');
		$controller = new EudiWalletController(
			'integriq',
			$this->request,
			$this->offerService,
			$this->keyService,
			$this->statusListService,
			$this->authorizationService,
			$this->throttler,
			$logger,
			$this->privilegeGate
		);
		$this->offerService->method('resolveOfferForWallet')->willReturn(null);
		$this->throttler->method('registerAttempt')->willThrowException(new \RuntimeException('cache down'));

		$response = $controller->resolveOffer('unknown-id');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame('not_found', $response->getData()['error']);

	}//end testThrottlerFailureIsLoggedAndTheResponseUnchanged()

	/**
	 * A successful token exchange returns the service's token response for the request parameters.
	 *
	 * @return void
	 */
	public function testTokenReturnsTheExchangedToken(): void {
		$params = ['grant_type' => 'urn:ietf:params:oauth:grant-type:pre-authorized_code', 'pre-authorized_code' => 'c'];
		$this->request->method('getParams')->willReturn($params);
		$this->offerService->expects($this->once())
			->method('exchangeToken')
			->with($params)
			->willReturn(['access_token' => 'at', 'token_type' => 'Bearer']);

		$response = $this->controller->token();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['access_token' => 'at', 'token_type' => 'Bearer'], $response->getData());

	}//end testTokenReturnsTheExchangedToken()
}//end class

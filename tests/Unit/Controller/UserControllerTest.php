<?php

declare(strict_types=1);

/**
 * UserControllerTest
 *
 * Unit tests for the UserController
 *
 * @category   Test
 * @package    OCA\Integriq\Tests\Unit\Controller
 * @author     Conduction.nl <info@conduction.nl>
 * @copyright  Conduction.nl 2024
 * @license    EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @version    1.0.0
 * @link       https://github.com/ConductionNL/openconnector
 *
 * SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\UserController;
use OCA\Integriq\Service\SecondFactorGate;
use OCA\Integriq\Service\SecurityService;
use OCA\Integriq\Service\UserApiOriginPolicy;
use OCA\Integriq\Service\UserService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Unit tests for the UserController.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 */
class UserControllerTest extends TestCase {
	/** @var UserController */
	private UserController $controller;

	/** @var MockObject&IRequest */
	private MockObject $request;

	/** @var MockObject&IUserManager */
	private MockObject $userManager;

	/** @var MockObject&IUserSession */
	private MockObject $userSession;

	/** @var MockObject&ICacheFactory */
	private MockObject $cacheFactory;

	/** @var MockObject&LoggerInterface */
	private MockObject $logger;

	/** @var MockObject&UserService */
	private MockObject $userService;

	/** @var MockObject&IL10N */
	private MockObject $l10n;

	/** @var MockObject&IUser */
	private MockObject $user;

	/**
	 * Set up test environment before each test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->request = $this->createMock(IRequest::class);
		$this->userManager = $this->createMock(IUserManager::class);
		// IUserSession does not declare createSessionToken() in its interface,
		// but UserController calls it at runtime (it exists on the concrete NC
		// implementation). Use getMockBuilder + addMethods so PHPUnit allows
		// ->method('createSessionToken') without raising
		// MethodCannotBeConfiguredException.
		$this->userSession = $this->getMockBuilder(IUserSession::class)
			->addMethods(['createSessionToken'])
			->getMockForAbstractClass();
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->userService = $this->createMock(UserService::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->user = $this->createMock(IUser::class);

		// The real SecurityService is handed to the controller. It calls
		// $cacheFactory->createDistributed() so we must stub that to return
		// a usable ICache mock.
		$cache = $this->createMock(ICache::class);
		$this->cacheFactory = $this->createMock(ICacheFactory::class);
		$this->cacheFactory->method('createDistributed')->willReturn($cache);

		// IL10N::t() must return the string so error messages are populated.
		$this->l10n->method('t')->willReturnArgument(0);

		$this->controller = new UserController(
			'integriq',
			$this->request,
			$this->userManager,
			$this->userSession,
			new SecurityService(cacheFactory: $this->cacheFactory, logger: $this->logger),
			$this->logger,
			$this->userService,
			$this->l10n,
			$this->createMock(SecondFactorGate::class),
			new UserApiOriginPolicy($this->createMock(IConfig::class)),
			$this->createMock(originalClassName: \OCP\ISession::class)
		);
	}

	// -----------------------------------------------------------------------
	// me() tests
	// -----------------------------------------------------------------------

	/**
	 * Test successful retrieval of current user information via me().
	 *
	 * @return void
	 */
	public function testMeSuccessful(): void {
		$userData = [
			'uid' => 'testuser',
			'displayName' => 'Test User',
			'email' => 'test@example.com',
			'enabled' => true,
		];

		$this->userService->expects($this->once())
			->method('getCurrentUser')
			->willReturn($this->user);

		$this->userService->expects($this->once())
			->method('buildUserDataArray')
			->with($this->user)
			->willReturn($userData);

		$response = $this->controller->me();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(200, $response->getStatus());

		$data = $response->getData();
		$this->assertEquals('testuser', $data['uid']);
		$this->assertEquals('Test User', $data['displayName']);
		$this->assertEquals('test@example.com', $data['email']);
		$this->assertTrue($data['enabled']);
	}

	/**
	 * Test me() returns 401 when no user is authenticated.
	 *
	 * The controller returns `['message' => ...]` (not `['error' => ...]`) for
	 * the unauthenticated case in me().
	 *
	 * @return void
	 */
	public function testMeUnauthenticated(): void {
		// No Authorization header, getCurrentUser returns null.
		$this->request->method('getHeader')->willReturn('');
		$this->userService->expects($this->once())
			->method('getCurrentUser')
			->willReturn(null);

		$response = $this->controller->me();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(Http::STATUS_UNAUTHORIZED, $response->getStatus());

		$data = $response->getData();
		$this->assertArrayHasKey('message', $data);
	}

	/**
	 * Test me() returns 500 when an unexpected exception is thrown.
	 *
	 * @return void
	 */
	public function testMeException(): void {
		$this->userService->expects($this->once())
			->method('getCurrentUser')
			->willThrowException(new \Exception('Unexpected error'));

		$response = $this->controller->me();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(500, $response->getStatus());
		$this->assertStringContainsString('Failed to retrieve user information', $response->getData()['error']);
	}

	// -----------------------------------------------------------------------
	// updateMe() tests
	// -----------------------------------------------------------------------

	/**
	 * Test successful user information update via updateMe().
	 *
	 * @return void
	 */
	public function testUpdateMeSuccessful(): void {
		$updateData = ['displayName' => 'Updated User'];

		$this->userService->expects($this->once())
			->method('getCurrentUser')
			->willReturn($this->user);

		$this->request->method('getParams')->willReturn($updateData);

		$this->userService->expects($this->once())
			->method('updateUserProperties')
			->with($this->user, $updateData)
			->willReturn(['organisation_updated' => false, 'organisation_message' => '']);

		$this->userService->expects($this->once())
			->method('buildUserDataArray')
			->with($this->user)
			->willReturn(['uid' => 'testuser', 'displayName' => 'Updated User']);

		$response = $this->controller->updateMe();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(200, $response->getStatus());
	}

	/**
	 * Test updateMe() returns 401 when no user is authenticated.
	 *
	 * @return void
	 */
	public function testUpdateMeUnauthenticated(): void {
		$this->userService->expects($this->once())
			->method('getCurrentUser')
			->willReturn(null);

		$response = $this->controller->updateMe();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(Http::STATUS_UNAUTHORIZED, $response->getStatus());

		$data = $response->getData();
		$this->assertArrayHasKey('error', $data);
	}

	/**
	 * Test updateMe() returns 500 when an unexpected exception is thrown.
	 *
	 * @return void
	 */
	public function testUpdateMeException(): void {
		$this->userService->expects($this->once())
			->method('getCurrentUser')
			->willThrowException(new \Exception('Unexpected error'));

		$response = $this->controller->updateMe();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(500, $response->getStatus());
		$this->assertStringContainsString('Failed to update user information', $response->getData()['error']);
	}

	// -----------------------------------------------------------------------
	// login() tests
	// -----------------------------------------------------------------------

	/**
	 * Test successful user login.
	 *
	 * SecurityService::validateLoginCredentials() runs inside login(). We
	 * supply valid credentials in the request so it passes, then stub
	 * checkLoginRateLimit via ICache::get() returning null (no lockout).
	 *
	 * @return void
	 */
	public function testLoginSuccessful(): void {
		$this->user->method('getUID')->willReturn('testuser');
		$this->user->method('isEnabled')->willReturn(true);

		$loginData = ['username' => 'testuser', 'password' => 'ValidPass1!'];
		$this->request->method('getParams')->willReturn($loginData);
		$this->request->method('getHeader')->willReturn('');

		$this->userManager->expects($this->once())
			->method('checkPassword')
			->with('testuser', 'ValidPass1!')
			->willReturn($this->user);

		// After successful auth the controller calls createSessionToken() + getUser()
		// to verify the session was established.
		$this->userSession->method('createSessionToken')->willReturn(null);
		$this->userSession->method('getUser')->willReturn($this->user);

		$this->userService->method('buildUserDataArray')
			->willReturn(['uid' => 'testuser']);

		$response = $this->controller->login();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(200, $response->getStatus());

		$data = $response->getData();
		$this->assertArrayHasKey('message', $data);
	}

	/**
	 * Test login with invalid credentials returns 401.
	 *
	 * The request is well formed; it is the *authentication* that failed, so the
	 * status is HTTP 401 Unauthorized. 400 Bad Request is reserved for
	 * `validateLoginCredentials()` — a missing, too-short or illegal username, or
	 * an over-long password — see testLoginMissingCredentials() below.
	 *
	 * Anti-enumeration is carried by the *message* ("Invalid username or
	 * password", identical for an unknown user and a wrong password), not by the
	 * status code; this test's previous docblock conflated the two and asserted
	 * 400 even after UserController::login() was corrected to 401 in 8da2b46c.
	 *
	 * @spec openspec/specs/user-management-and-login/spec.md#scenario-failed-login-is-rate-limited-and-anti-enumeration
	 *
	 * @return void
	 */
	public function testLoginInvalidCredentials(): void {
		$loginData = ['username' => 'testuser', 'password' => 'WrongPass1!'];
		$this->request->method('getParams')->willReturn($loginData);
		$this->request->method('getHeader')->willReturn('');

		$this->userManager->expects($this->once())
			->method('checkPassword')
			->with('testuser', 'WrongPass1!')
			->willReturn(false);

		$response = $this->controller->login();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(Http::STATUS_UNAUTHORIZED, $response->getStatus());

		// The message must not reveal whether the username exists.
		$this->assertSame(
			'Invalid username or password',
			$response->getData()['error']
		);
	}

	/**
	 * Test login with missing credentials returns 400.
	 *
	 * @return void
	 */
	public function testLoginMissingCredentials(): void {
		$loginData = ['username' => 'testuser'];
		$this->request->method('getParams')->willReturn($loginData);
		$this->request->method('getHeader')->willReturn('');

		$response = $this->controller->login();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	/**
	 * Test login with empty credentials returns 400.
	 *
	 * @return void
	 */
	public function testLoginEmptyCredentials(): void {
		$loginData = ['username' => '', 'password' => ''];
		$this->request->method('getParams')->willReturn($loginData);
		$this->request->method('getHeader')->willReturn('');

		$response = $this->controller->login();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	/**
	 * Test login exception handling returns 500.
	 *
	 * @return void
	 */
	public function testLoginException(): void {
		$loginData = ['username' => 'testuser', 'password' => 'ValidPass1!'];
		$this->request->method('getParams')->willReturn($loginData);
		$this->request->method('getHeader')->willReturn('');

		$this->userManager->expects($this->once())
			->method('checkPassword')
			->willThrowException(new \Exception('DB error'));

		$response = $this->controller->login();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertEquals(500, $response->getStatus());
		$this->assertArrayHasKey('error', $response->getData());
	}

	// -----------------------------------------------------------------------
	// logout() tests
	// -----------------------------------------------------------------------

	/**
	 * Test that logout ends the session and reports success.
	 *
	 * The assertion that matters is that the session is actually terminated:
	 * a handler that returned `['logout' => true]` without calling
	 * IUserSession::logout() would leave the caller authenticated while telling
	 * it that it is not. `expects($this->once())` is what makes that a test
	 * rather than a shape check on the body.
	 *
	 * @return void
	 */
	public function testLogoutTerminatesTheSessionAndReportsSuccess(): void {
		$this->userSession->expects($this->once())->method('logout');

		$response = $this->controller->logout();

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['logout' => true], $response->getData());
	}

	// -----------------------------------------------------------------------
	// CORS preflight tests — preflightedCorsMe() / preflightedCorsLogin()
	// -----------------------------------------------------------------------

	/**
	 * Build a controller whose request reports the given Origin header.
	 *
	 * @param string $origin The Origin header value ('' = header absent).
	 *
	 * @return UserController
	 */
	private function controllerWithOrigin(string $origin, string $allowedOrigins = 'https://client.example.org'): UserController {
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->willReturnCallback(
			static function (string $name) use ($origin): string {
				return $name === 'Origin' ? $origin : '';
			}
		);

		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturn($allowedOrigins);

		return new UserController(
			'integriq',
			$request,
			$this->userManager,
			$this->userSession,
			new SecurityService(cacheFactory: $this->cacheFactory, logger: $this->logger),
			$this->logger,
			$this->userService,
			$this->l10n,
			$this->createMock(SecondFactorGate::class),
			new UserApiOriginPolicy($config),
			$this->createMock(originalClassName: \OCP\ISession::class)
		);
	}

	/**
	 * Read a Response's raw, handler-set `headers` property via reflection.
	 *
	 * {@see \OCP\AppFramework\Http\Response::getHeaders()} merges in a live
	 * `\OC::$server`-resolved IRequest, which does not exist in this standalone
	 * unit-test environment. The same helper is used by
	 * EndpointServiceTierPolicyTest for the same reason.
	 *
	 * @param \OCP\AppFramework\Http\Response $response The response to inspect.
	 *
	 * @return array<string, mixed>
	 */
	private function rawHeaders(\OCP\AppFramework\Http\Response $response): array {
		$property = new \ReflectionProperty(\OCP\AppFramework\Http\Response::class, 'headers');
		$property->setAccessible(true);

		return $property->getValue($response);
	}

	/**
	 * The wire contract of an OPTIONS preflight on /api/user/me.
	 *
	 * @return void
	 */
	public function testPreflightedCorsMeReturnsTheCorsContract(): void {
		$response = $this->controllerWithOrigin('https://client.example.org')->preflightedCorsMe();
		$headers = $this->rawHeaders($response);

		$this->assertSame('https://client.example.org', $headers['Access-Control-Allow-Origin']);
		$this->assertSame('true', $headers['Access-Control-Allow-Credentials']);
		$this->assertSame('PUT, POST, GET, DELETE, PATCH', $headers['Access-Control-Allow-Methods']);
		$this->assertSame('Authorization, Content-Type, Accept', $headers['Access-Control-Allow-Headers']);
		$this->assertSame('1728000', $headers['Access-Control-Max-Age']);
	}

	/**
	 * The wire contract of an OPTIONS preflight on /api/user/login.
	 *
	 * @return void
	 */
	public function testPreflightedCorsLoginReturnsTheCorsContract(): void {
		$response = $this->controllerWithOrigin('https://client.example.org')->preflightedCorsLogin();
		$headers = $this->rawHeaders($response);

		$this->assertSame('https://client.example.org', $headers['Access-Control-Allow-Origin']);
		$this->assertSame('true', $headers['Access-Control-Allow-Credentials']);
		$this->assertSame('PUT, POST, GET, DELETE, PATCH', $headers['Access-Control-Allow-Methods']);
		$this->assertSame('Authorization, Content-Type, Accept', $headers['Access-Control-Allow-Headers']);
		$this->assertSame('1728000', $headers['Access-Control-Max-Age']);
	}

	/**
	 * A request without an Origin header gets no CORS headers at all.
	 *
	 * It is not a cross-origin browser call, so there is nothing to grant;
	 * in particular no wildcard can ever be paired with Allow-Credentials.
	 *
	 * @return void
	 */
	public function testPreflightWithNoOriginGrantsNothing(): void {
		// Both entry points share buildCorsPreflightResponse() today; each is
		// still driven literally so a future divergence is caught.
		$me = $this->controllerWithOrigin('')->preflightedCorsMe();
		$login = $this->controllerWithOrigin('')->preflightedCorsLogin();

		foreach (['me' => $me, 'login' => $login] as $label => $response) {
			$headers = $this->rawHeaders($response);
			$this->assertArrayNotHasKey('Access-Control-Allow-Origin', $headers, $label);
			$this->assertArrayNotHasKey('Access-Control-Allow-Credentials', $headers, $label);
		}
	}

	/**
	 * An Origin that is not on the configured allow-list gets no CORS grant.
	 *
	 * Reflecting any Origin together with Allow-Credentials let every site read
	 * the signed-in user's profile and drive the login with their cookies.
	 *
	 * @return void
	 */
	public function testUnlistedOriginGetsNoCorsGrant(): void {
		foreach (['https://evil.example', 'https://client.example.org.evil.example'] as $origin) {
			$headers = $this->rawHeaders($this->controllerWithOrigin($origin)->preflightedCorsMe());
			$this->assertArrayNotHasKey('Access-Control-Allow-Origin', $headers, $origin);
			$this->assertArrayNotHasKey('Access-Control-Allow-Credentials', $headers, $origin);
		}

		$none = $this->rawHeaders($this->controllerWithOrigin('https://client.example.org', '')->preflightedCorsLogin());
		$this->assertArrayNotHasKey('Access-Control-Allow-Origin', $none, 'an empty allow-list grants no origin');

		$listed = $this->rawHeaders(
			$this->controllerWithOrigin('https://Client.example.org', "https://other.example,\n https://client.example.org/")->preflightedCorsMe()
		);
		$this->assertSame('https://Client.example.org', $listed['Access-Control-Allow-Origin']);
		$this->assertSame('Origin', $listed['Vary']);
	}

	/**
	 * Memory held by a test's user-data callback, so the allocation stays live.
	 *
	 * @var string|null
	 */
	private ?string $ballast = null;

	/**
	 * Wire a login that authenticates `testuser`, with buildUserDataArray answered by `$build`.
	 *
	 * @param callable $build Builds the user data.
	 *
	 * @return void
	 */
	private function wireSuccessfulLogin(callable $build): void {
		$this->user->method('getUID')->willReturn('testuser');
		$this->user->method('isEnabled')->willReturn(true);
		$this->request->method('getParams')->willReturn(['username' => 'testuser', 'password' => 'ValidPass1!']);
		$this->request->method('getHeader')->willReturn('');
		$this->userManager->method('checkPassword')->willReturn($this->user);
		$this->userSession->method('createSessionToken')->willReturn(null);
		$this->userSession->method('getUser')->willReturn($this->user);
		$this->userService->method('buildUserDataArray')->willReturnCallback($build);
	}

	/**
	 * Building the user data with more than 10 MB of new memory logs a warning naming the user and the increase.
	 *
	 * @return void
	 */
	public function testLoginLogsAWarningWhenBuildingUserDataTakesOver10Mb(): void {
		$warnings = [];
		$this->logger->method('warning')->willReturnCallback(
			static function (string $message, array $context = []) use (&$warnings): void {
				$warnings[] = [$message, $context];
			}
		);
		$this->wireSuccessfulLogin(
			function (): array {
				$this->ballast = str_repeat('x', 24 * 1024 * 1024);
				return ['uid' => 'testuser'];
			}
		);

		$response = $this->controller->login();
		$this->ballast = null;

		$this->assertSame(200, $response->getStatus());
		$this->assertSame(['uid' => 'testuser'], $response->getData()['user']);
		$high = array_values(array_filter($warnings, static fn (array $w): bool => $w[0] === 'High memory usage during login'));
		$this->assertCount(1, $high);
		$context = $high[0][1];
		$this->assertSame('testuser', $context['user']);
		$this->assertGreaterThan(10 * 1024 * 1024, $context['increase_bytes']);
		$this->assertSame($context['final_memory'] - $context['initial_memory'], $context['increase_bytes']);
		$this->assertSame(round($context['increase_bytes'] / (1024 * 1024), 2), $context['increase_mb']);
	}

	/**
	 * A small user-data build logs no memory warning.
	 *
	 * @return void
	 */
	public function testLoginLogsNoMemoryWarningForASmallBuild(): void {
		$this->logger->expects($this->never())->method('warning');
		$this->wireSuccessfulLogin(static fn (): array => ['uid' => 'testuser']);

		$this->assertSame(200, $this->controller->login()->getStatus());
	}

	/**
	 * With no memory limit (-1) the memory guard never refuses a login.
	 *
	 * @return void
	 */
	public function testAnUnlimitedMemoryLimitNeverRefusesALogin(): void {
		$this->wireSuccessfulLogin(static fn (): array => ['uid' => 'testuser']);
		$previous = ini_get('memory_limit');
		ini_set('memory_limit', '-1');
		try {
			$response = $this->controller->login();
		} finally {
			ini_set('memory_limit', (string)$previous);
		}

		$this->assertSame(200, $response->getStatus());
		$this->assertSame('Login successful', $response->getData()['message']);
	}
}

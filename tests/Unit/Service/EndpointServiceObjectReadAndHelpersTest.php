<?php

/**
 * EndpointService: the object read paths (sub-resources, pagination, reference
 * rewriting), GraphQL governance, and the save/mapping/extend rule helpers.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/specs/endpoint-runtime/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use Exception;
use OCA\Integriq\Exception\AuthenticationException;
use OCA\Integriq\Service\Consumer\OpenRegisterCredentialBridge;
use OCA\Integriq\Service\Endpoint\GraphqlDocumentReader;
use OCA\Integriq\Service\Endpoint\GraphqlHttpRequest;
use OCA\Integriq\Service\Endpoint\GraphqlOperation;
use OCA\Integriq\Service\Endpoint\GraphqlOperationLimiter;
use OCA\Integriq\Service\Endpoint\GraphqlProxyHandler;
use OCA\Integriq\Service\EndpointService;
use OCA\Integriq\Service\Helper\RegisterSave;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\RateLimit\InboundRateLimitService;
use OCA\Integriq\Service\RateLimit\RateLimitDecision;
use OCA\OpenRegister\Db\Mapping;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCA\OpenRegister\Service\ObjectServiceMapperAdapter;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;

/**
 * Private read and rule helpers of EndpointService, driven through reflection.
 */
#[CoversClass(EndpointService::class)]
#[UsesClass(GraphqlProxyHandler::class)]
#[UsesClass(GraphqlOperationLimiter::class)]
#[UsesClass(GraphqlOperation::class)]
#[UsesClass(GraphqlHttpRequest::class)]
#[UsesClass(GraphqlDocumentReader::class)]
#[UsesClass(RateLimitDecision::class)]
#[UsesClass(RegisterSave::class)]
#[UsesClass(AuthenticationException::class)]
class EndpointServiceObjectReadAndHelpersTest extends TestCase {

	private const U1 = '0b9d2c4e-1f3a-4c5b-8d6e-7f8091a2b3c4';
	private const U2 = '1c0e3d5f-2a4b-4d6c-9e7f-8091a2b3c4d5';
	private const U3 = '2d1f4e6a-3b5c-4e7d-8f80-91a2b3c4d5e6';

	/**
	 * Collaborator doubles by constructor parameter name.
	 *
	 * @var array<string, MockObject>
	 */
	private array $deps = [];

	/**
	 * Build the subject with doubles for every required collaborator.
	 *
	 * @param array<string, mixed> $overrides  Constructor arguments by name.
	 * @param bool                 $stubUrls   Replace generateEndpointUrl() with "https://h/ep/<id>".
	 *
	 * @return EndpointService
	 */
	private function service(array $overrides = [], bool $stubUrls = false): EndpointService {
		$args = [];
		foreach ((new ReflectionMethod(EndpointService::class, '__construct'))->getParameters() as $parameter) {
			$name = $parameter->getName();
			if (array_key_exists($name, $overrides) === true) {
				$args[$name] = $overrides[$name];
				continue;
			}

			if ($parameter->isOptional() === true) {
				continue;
			}

			$args[$name] = $this->createMock((string)$parameter->getType());
		}

		$this->deps = $args;

		if ($stubUrls === false) {
			return new EndpointService(...$args);
		}

		$service = $this->getMockBuilder(EndpointService::class)
			->setConstructorArgs($args)
			->onlyMethods(['generateEndpointUrl'])
			->getMock();
		$service->method('generateEndpointUrl')->willReturnCallback(
			static function (string $id, ...$rest): string {
				if ($id === self::U3) {
					throw new Exception('no endpoint');
				}

				return 'https://h/ep/' . $id;
			}
		);

		return $service;
	}//end service()

	/**
	 * Invoke a private method by reference-aware argument list.
	 *
	 * @param EndpointService $service The subject.
	 * @param string          $name    The method.
	 * @param array           $args    Its arguments (named or positional).
	 *
	 * @return mixed
	 */
	private function call(EndpointService $service, string $name, array $args): mixed {
		return (new ReflectionMethod(EndpointService::class, $name))->invokeArgs($service, $args);
	}//end call()

	/**
	 * An ObjectEntity double, whose magic getUri() answers $uri.
	 *
	 * @param array       $data   Its serialized data.
	 * @param string      $uuid   Its uuid.
	 * @param string|null $schema Its schema id.
	 * @param string|null $uri    Its uri.
	 *
	 * @return ObjectEntity
	 */
	private function entity(array $data, string $uuid = 'self-uuid', ?string $schema = '7', ?string $uri = 'https://or/self'): ObjectEntity {
		$entity = $this->createMock(ObjectEntity::class);
		$entity->method('jsonSerialize')->willReturn($data);
		$entity->method('getObject')->willReturn($data);
		$entity->method('getUuid')->willReturn($uuid);
		$entity->method('getSchema')->willReturn($schema);
		$entity->method('__call')->willReturnCallback(
			static function (string $name) use ($uri): ?string {
				if ($name === 'getUri') {
					return $uri;
				}

				return null;
			}
		);

		return $entity;
	}//end entity()

	/**
	 * A schema-mapper double answering one schema with these properties.
	 *
	 * @param array $properties The schema properties.
	 *
	 * @return SchemaMapper&MockObject
	 */
	private function schemaMapper(array $properties): SchemaMapper {
		$schema = new class($properties) {
			/**
			 * @param array $properties The properties.
			 */
			public function __construct(private array $properties) {
			}

			/**
			 * @return array
			 */
			public function getProperties(): array {
				return $this->properties;
			}
		};
		$mapper = $this->createMock(SchemaMapper::class);
		$mapper->method('find')->willReturn($schema);

		return $mapper;
	}//end schemaMapper()

	/**
	 * An OR object service double with clearCurrents(), which the stub lacks.
	 *
	 * @return ORObjectService&MockObject
	 */
	private function openRegisters(): ORObjectService {
		return $this->getMockBuilder(\OCA\Integriq\Tests\Helpers\MockableWith::type(ORObjectService::class, ['clearCurrents']))
			->disableOriginalConstructor()
			->onlyMethods(['find', 'clearCurrents'])
			->getMock();
	}//end openRegisters()

	// ---------------------------------------------------------------------
	// replaceInternalReferences / replaceUuidsInArray
	// ---------------------------------------------------------------------

	/**
	 * Uri properties holding a uuid or a local url become endpoint urls; foreign urls,
	 * empty values and ids without an endpoint are left as they were.
	 *
	 * @return void
	 */
	public function testInternalReferencesBecomeEndpointUrls(): void {
		$data = [
			'id' => 'self-uuid',
			'uuid' => 'self-uuid',
			'zaaktype' => self::U1,
			'rol' => 'http://localhost/index.php/apps/openregister/objects/' . self::U2,
			'naam' => self::U1,
			'leeg' => '',
			'extern' => 'https://elsewhere.example/' . self::U1,
			'kapot' => self::U3,
			'bestand' => 'https://or/self/download',
			'zelf' => 'https://or/self',
			'rollen' => [['id' => self::U2, 'naam' => 'x']],
			'@self' => ['id' => self::U1],
		];
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('getBaseUrl')->willReturn('https://nc.example');
		$service = $this->service(
			['urlGenerator' => $urlGenerator, 'schemaMapper' => $this->schemaMapper(
				[
					'zaaktype' => ['format' => 'uri'],
					'rol' => ['objectConfiguration' => ['handling' => 'uri']],
					'naam' => ['type' => 'string'],
					'leeg' => ['format' => 'uri'],
					'extern' => ['format' => 'uri'],
					'kapot' => ['format' => 'uri'],
				]
			),
			],
			stubUrls: true
		);

		$result = $this->call(
			$service,
			'replaceInternalReferences',
			['mapper' => $this->createMock(ORObjectService::class), 'object' => $this->entity($data)]
		);

		$this->assertSame('https://h/ep/' . self::U1, $result['zaaktype']);
		// Only the property's uuid is mapped: a local url to it is still a url, and `naam` holds the mapped uuid.
		$this->assertSame('https://h/ep/' . self::U1, $result['naam']);
		$this->assertSame($data['rol'], $result['rol']);
		$this->assertSame('', $result['leeg']);
		$this->assertSame($data['extern'], $result['extern']);
		$this->assertSame(self::U3, $result['kapot'], 'An id without an endpoint stays an id.');
		$this->assertSame('https://h/ep/self-uuid/download', $result['bestand']);
		$this->assertSame('https://h/ep/self-uuid', $result['zelf']);
		$this->assertSame('https://h/ep/' . self::U2, $result['rollen'][0], 'A related object with a mapped id collapses to its url.');
		$this->assertSame(['id' => self::U1], $result['@self']);
		$this->assertSame('self-uuid', $result['id']);
		$this->assertSame('self-uuid', $result['uuid']);
	}//end testInternalReferencesBecomeEndpointUrls()

	/**
	 * A serialized object is re-read by id, and an extended key keeps its object with only the ids rewritten.
	 *
	 * @return void
	 */
	public function testExtendedRelationsKeepTheirObject(): void {
		$openRegisters = $this->openRegisters();
		$openRegisters->expects($this->once())->method('clearCurrents');
		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('getOpenRegisters')->willReturn($openRegisters);

		$serialized = [
			'id' => 'self-uuid',
			'zaaktype' => self::U1,
			'rollen' => [['id' => self::U1, 'rol' => self::U2], ['id' => self::U2]],
			'status' => ['id' => self::U2],
		];
		$mapper = $this->createMock(ObjectServiceMapperAdapter::class);
		$mapper->expects($this->once())->method('find')->with('self-uuid')->willReturn(
			$this->entity(['zaaktype' => self::U1, 'rollen' => [self::U1, self::U2]])
		);

		$service = $this->service(
			['objectService' => $objectService, 'schemaMapper' => $this->schemaMapper(['zaaktype' => ['format' => 'uri'], 'rollen' => ['format' => 'uri']])],
			stubUrls: true
		);

		$result = $this->call(
			$service,
			'replaceInternalReferences',
			['mapper' => $mapper, 'serializedObject' => $serialized, 'extend' => ['rollen']]
		);

		$this->assertSame(
			[
				'id' => 'self-uuid',
				'zaaktype' => 'https://h/ep/' . self::U1,
				'rollen' => [
					['id' => 'https://h/ep/' . self::U1, 'rol' => 'https://h/ep/' . self::U2],
					['id' => 'https://h/ep/' . self::U2],
				],
				'status' => 'https://h/ep/' . self::U2,
			],
			$result
		);
	}//end testExtendedRelationsKeepTheirObject()

	// ---------------------------------------------------------------------
	// getSubResource
	// ---------------------------------------------------------------------

	/**
	 * Run getSubResource over a main object holding `votes`.
	 *
	 * @param array      $pathParams The path parameters.
	 * @param MockObject $mapper     The mapper double.
	 * @param int        $status     The status, by reference.
	 *
	 * @return array
	 */
	private function subResource(array $pathParams, MockObject $mapper, int &$status): array {
		$service = $this->service(['schemaMapper' => $this->schemaMapper([])], stubUrls: true);

		return $this->call($service, 'getSubResource', [$mapper, $pathParams, &$status, []]);
	}//end subResource()

	/**
	 * A listed sub id is read, an unlisted one answers 404.
	 *
	 * @return void
	 */
	public function testASubIdIsReadOnlyWhenTheMainObjectListsIt(): void {
		$mapper = $this->createMock(ORObjectService::class);
		$mapper->method('find')->willReturnCallback(
			function ($id) {
				if ($id === 'obj-1') {
					return $this->entity(['votes' => ['v-1', 'v-2']], 'obj-1');
				}

				return $this->entity(['keuze' => 'voor'], $id, uri: 'https://or/' . $id);
			}
		);

		$status = 200;
		$found = $this->subResource(['motions' => 'motions', 'id' => 'obj-1', 'property' => 'votes', 'sub' => 'v-2'], $mapper, $status);
		$this->assertSame(200, $status);
		$this->assertSame(['keuze' => 'voor'], $found);

		$missing = $this->subResource(['motions' => 'motions', 'id' => 'obj-1', 'property' => 'votes', 'sub' => 'v-9'], $mapper, $status);
		$this->assertSame(404, $status);
		$this->assertSame(['error' => 'not found', 'message' => 'the subobject with id v-9 does not exist'], $missing);
	}//end testASubIdIsReadOnlyWhenTheMainObjectListsIt()

	/**
	 * Without a sub id the listed objects are read in one call; an unknown property answers the main object.
	 *
	 * @return void
	 */
	public function testASubCollectionIsReadByIdsAndAnUnknownPropertyAnswersTheMainObject(): void {
		$mapper = $this->createMock(ORObjectService::class);
		$mapper->method('find')->willReturn($this->entity(['votes' => ['v-1', 'v-2']], 'obj-1'));
		$mapper->expects($this->once())->method('findAll')->with(['ids' => ['v-1', 'v-2']])->willReturn(
			[$this->entity(['keuze' => 'voor'], 'v-1'), $this->entity(['keuze' => 'tegen'], 'v-2')]
		);

		$status = 200;
		$this->assertSame(
			['count' => 2, 'results' => [['keuze' => 'voor'], ['keuze' => 'tegen']]],
			$this->subResource(['motions' => 'motions', 'id' => 'obj-1', 'property' => 'votes'], $mapper, $status)
		);

		$this->assertSame(
			['votes' => ['v-1', 'v-2']],
			$this->subResource(['motions' => 'motions', 'id' => 'obj-1', 'property' => 'amendments'], $mapper, $status)
		);
		$this->assertSame(200, $status);
	}//end testASubCollectionIsReadByIdsAndAnUnknownPropertyAnswersTheMainObject()

	// ---------------------------------------------------------------------
	// getObjects (collection) and rewriteExternalReferences
	// ---------------------------------------------------------------------

	/**
	 * A middle page links to the next and the previous page, with the fixed filters and the default limit applied.
	 *
	 * @return void
	 */
	public function testAMiddlePageLinksBothWays(): void {
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRoute')->willReturnCallback(
			static fn (string $routeName, array $arguments) => $routeName . '?' . http_build_query($arguments)
		);
		$urlGenerator->method('getAbsoluteURL')->willReturnCallback(static fn (string $url) => 'https://nc/' . $url);

		$openRegisters = $this->openRegisters();
		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('getOpenRegisters')->willReturn($openRegisters);

		$mapper = $this->createMock(ObjectServiceMapperAdapter::class);
		$mapper->method('getSchema')->willReturn(7);
		$mapper->method('find')->willReturn($this->entity(['naam' => 'a'], 'o-1'));
		$mapper->expects($this->once())->method('findAllPaginated')
			->with(['lifecycle' => 'published', '_limit' => 30])
			->willReturn(['results' => [$this->entity(['id' => 'o-1', 'naam' => 'a'], 'o-1')], 'total' => 61, 'page' => 2, 'pages' => 3]);

		$service = $this->service(
			['urlGenerator' => $urlGenerator, 'objectService' => $objectService, 'schemaMapper' => $this->schemaMapper([])],
			stubUrls: true
		);

		$status = 200;
		$result = $this->call(
			$service,
			'getObjects',
			[$mapper, ['lifecycle' => 'draft'], ['motions' => 'motions'], &$status, ['lifecycle' => 'published']]
		);

		$this->assertSame(61, $result['count']);
		$this->assertSame([['id' => 'o-1', 'naam' => 'a']], $result['results']);
		$this->assertSame('https://nc/integriq.endpoints.handlePathRead?lifecycle=published&_limit=30&_page=3&_path=motions', $result['next']);
		$this->assertSame('https://nc/integriq.endpoints.handlePathRead?lifecycle=published&_limit=30&_page=1&_path=motions', $result['previous']);
	}//end testAMiddlePageLinksBothWays()

	/**
	 * A link pages on `_page`, the key OpenRegister reads, and drops the `page`
	 * an older link carried, which OpenRegister reads as a property filter (integriq#1075).
	 *
	 * @return void
	 */
	public function testPageLinksUseTheUnderscorePageKey(): void {
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRoute')->willReturnCallback(
			static fn (string $routeName, array $arguments) => $routeName . '?' . http_build_query($arguments)
		);
		$urlGenerator->method('getAbsoluteURL')->willReturnCallback(static fn (string $url) => 'https://nc/' . $url);

		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('getOpenRegisters')->willReturn($this->openRegisters());

		$mapper = $this->createMock(ObjectServiceMapperAdapter::class);
		$mapper->method('getSchema')->willReturn(7);
		$mapper->method('findAllPaginated')
			->willReturn(['results' => [], 'total' => 8, 'page' => 2, 'pages' => 4]);

		$service = $this->service(
			['urlGenerator' => $urlGenerator, 'objectService' => $objectService, 'schemaMapper' => $this->schemaMapper([])],
			stubUrls: true
		);

		$status = 200;
		$result = $this->call(
			$service,
			'getObjects',
			[$mapper, ['_limit' => 2, '_page' => 2, 'page' => 3], ['hydra' => 'hydra', 'findings' => 'findings'], &$status, []]
		);

		$this->assertSame('https://nc/integriq.endpoints.handlePathRead?_limit=2&_page=3&_path=hydra%2Ffindings', $result['next']);
		$this->assertSame('https://nc/integriq.endpoints.handlePathRead?_limit=2&_page=1&_path=hydra%2Ffindings', $result['previous']);
	}//end testPageLinksUseTheUnderscorePageKey()

	/**
	 * A trusted endpoint url in a schema property is rewritten to [url, id]; anything else is left alone.
	 *
	 * The path is cut at a fixed offset of 33 characters, which is the length of
	 * the legacy `/apps/openconnector/api/endpoint/` prefix, not of integriq's own
	 * `/index.php/apps/integriq/api/endpoints/` (39) or `/apps/integriq/api/endpoints/` (29).
	 * The fixture uses the 33-character prefix so the branch is exercised as written.
	 *
	 * @return void
	 */
	public function testExternalReferencesOnTrustedHostsAreResolved(): void {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')->with('trusted_domains')->willReturn(['nc.example']);

		$path = '/apps/openconnector/api/endpoint/zaaktypen/' . self::U1;
		$regex = 'zaaktypen/' . self::U1;
		$this->assertSame($regex, substr($path, 33));
		$orObjectService = $this->createMock(ORObjectService::class);
		$orObjectService->expects($this->exactly(2))->method('findAll')->willReturnCallback(
			function (array $config) use ($regex): array {
				$this->assertSame(
					['register' => 'integriq', 'schema' => 'endpoint', 'endpointRegex' => $regex, 'method' => 'GET'],
					$config['filters']
				);
				static $calls = 0;
				$calls++;

				if ($calls === 1) {
					return ['results' => [$this->entity(['endpointArray' => ['zaaktypen', '{{id}}']])]];
				}

				return [];
			}
		);

		$mapper = $this->createMock(ObjectServiceMapperAdapter::class);
		$mapper->method('getSchema')->willReturn(7);
		$service = $this->service(
			[
				'config' => $config,
				'orObjectService' => $orObjectService,
				'schemaMapper' => $this->schemaMapper(['zaaktype' => [], 'tweede' => [], 'lijst' => [], 'vreemd' => [], 'tekst' => []]),
			]
		);

		$url = 'https://nc.example' . $path;
		$result = $this->call(
			$service,
			'rewriteExternalReferences',
			[
				[
					'zaaktype' => $url,
					'tweede' => $url,
					'lijst' => [$url],
					'vreemd' => 'https://evil.example' . $path,
					'tekst' => 'geen url',
					'onbekend' => $url,
				],
				$mapper,
			]
		);

		$this->assertSame([$url, self::U1], $result['zaaktype']);
		$this->assertSame($url, $result['tweede'], 'No endpoint matches: the value stays.');
		$this->assertSame([$url], $result['lijst']);
		$this->assertSame('https://evil.example' . $path, $result['vreemd']);
		$this->assertSame('geen url', $result['tekst']);
		$this->assertSame($url, $result['onbekend'], 'Not a schema property.');
	}//end testExternalReferencesOnTrustedHostsAreResolved()

	// ---------------------------------------------------------------------
	// GraphQL governance
	// ---------------------------------------------------------------------

	/**
	 * A POST request double with a JSON body.
	 *
	 * @return IRequest&MockObject
	 */
	private function graphqlRequest(): IRequest {
		$request = $this->createMock(IRequest::class);
		$request->method('getMethod')->willReturn('POST');
		$request->method('getParams')->willReturn([]);
		$request->method('getHeader')->willReturn('application/json');
		$request->method('getRemoteAddress')->willReturn('10.0.0.1');

		return $request;
	}//end graphqlRequest()

	/**
	 * A container answering the session and group manager for an (admin) user, or throwing.
	 *
	 * @param bool|null $admin True/false for a signed-in user, null for a container that throws.
	 *
	 * @return ContainerInterface&MockObject
	 */
	private function container(?bool $admin): ContainerInterface {
		$container = $this->createMock(ContainerInterface::class);
		if ($admin === null) {
			$container->method('get')->willThrowException(new RuntimeException('no container'));
			return $container;
		}

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('admin');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isAdmin')->with('admin')->willReturn($admin);
		$container->method('get')->willReturnMap([[IUserSession::class, $session], [IGroupManager::class, $groups]]);

		return $container;
	}//end container()

	/**
	 * Another target type is not governed, and an unreadable body is refused.
	 *
	 * @return void
	 */
	public function testGraphqlGovernanceAppliesOnlyToGraphqlEndpointsAndRefusesBadBodies(): void {
		$service = $this->service(['containerInterface' => $this->container(null)]);

		$this->assertNull($this->call($service, 'governGraphql', [$this->entity(['targetType' => 'api']), $this->graphqlRequest(), '{}']));

		$refusal = $this->call($service, 'governGraphql', [$this->entity(['targetType' => 'graphql']), $this->graphqlRequest(), 'not json']);
		$this->assertInstanceOf(JSONResponse::class, $refusal);
		$this->assertSame(400, $refusal->getStatus());
	}//end testGraphqlGovernanceAppliesOnlyToGraphqlEndpointsAndRefusesBadBodies()

	/**
	 * Only an administrator may introspect an endpoint that disallows introspection.
	 *
	 * @return void
	 */
	public function testOnlyAnAdministratorMayIntrospect(): void {
		$body = (string)json_encode(['query' => '{ __schema { types { name } } }']);
		$endpoint = $this->entity(['targetType' => 'graphql', 'introspection' => false], 'ep-1');

		$client = $this->call(
			$this->service(['containerInterface' => $this->container(false)]),
			'governGraphql',
			[$endpoint, $this->graphqlRequest(), $body]
		);
		$this->assertInstanceOf(JSONResponse::class, $client);
		$this->assertSame(403, $client->getStatus());

		$admin = $this->call(
			$this->service(['containerInterface' => $this->container(true)]),
			'governGraphql',
			[$endpoint, $this->graphqlRequest(), $body]
		);
		$this->assertInstanceOf(GraphqlOperation::class, $admin);
		$this->assertTrue($admin->isIntrospection());
	}//end testOnlyAnAdministratorMayIntrospect()

	/**
	 * A named operation over its limit is refused with 429, counted per endpoint, operation and caller.
	 *
	 * @return void
	 */
	public function testANamedOperationIsRateLimitedPerCaller(): void {
		$endpoint = $this->entity(
			['targetType' => 'graphql', 'operationLimits' => ['Lijst' => ['requestsPerWindow' => 1, 'windowSeconds' => 60]]],
			'ep-1'
		);
		$body = (string)json_encode(['query' => 'query Lijst { zaken { id } }']);

		$limits = $this->createMock(InboundRateLimitService::class);
		$limits->expects($this->exactly(2))->method('enforce')
			->with('graphql:ep-1:Lijst:ip:10.0.0.1', ['requestsPerWindow' => 1, 'windowSeconds' => 60], null)
			->willReturnOnConsecutiveCalls(
				new RateLimitDecision(allowed: true),
				new RateLimitDecision(allowed: false, hasRateLimit: true, limit: 1, remaining: 0, resetSeconds: 60, retryAfter: 60, reason: 'rate_limit')
			);
		$service = $this->service(['rateLimitService' => $limits, 'containerInterface' => $this->container(null)]);

		$allowed = $this->call($service, 'governGraphql', [$endpoint, $this->graphqlRequest(), $body]);
		$this->assertInstanceOf(GraphqlOperation::class, $allowed);
		$this->assertSame('Lijst', $allowed->name);

		$refused = $this->call($service, 'governGraphql', [$endpoint, $this->graphqlRequest(), $body]);
		$this->assertInstanceOf(JSONResponse::class, $refused);
		$this->assertSame(429, $refused->getStatus());
	}//end testANamedOperationIsRateLimitedPerCaller()

	/**
	 * A resolved consumer is the caller key; otherwise the client address is.
	 *
	 * @return void
	 */
	public function testTheGraphqlCallerKeyPrefersTheConsumer(): void {
		$bridge = $this->createMock(OpenRegisterCredentialBridge::class);
		$bridge->method('getResolvedConsumer')->willReturn($this->entity([], 'consumer-1'));

		$withConsumer = $this->service(['authorizationService' => $bridge]);
		$this->assertSame('consumer:consumer-1', $this->call($withConsumer, 'graphqlCallerKey', [$this->graphqlRequest()]));
		$this->assertSame('ip:10.0.0.1', $this->call($this->service(), 'graphqlCallerKey', [$this->graphqlRequest()]));
	}//end testTheGraphqlCallerKeyPrefersTheConsumer()

	/**
	 * The operation is merged onto the stored call log; nothing is written without an operation, a uuid or a row.
	 *
	 * @return void
	 */
	public function testTheGraphqlOperationIsRecordedOnTheCallLog(): void {
		$operation = new GraphqlOperation(type: 'mutation', name: null, depth: 2, rootFields: ['maakZaak']);
		$orObjectService = $this->createMock(ORObjectService::class);
		$orObjectService->method('find')->willReturnCallback(
			function ($id) {
				if ($id === 'log-1') {
					return $this->entity(['status' => 200], 'log-1');
				}

				return null;
			}
		);
		$orObjectService->expects($this->once())->method('saveObject')->willReturnCallback(
			function ($object, $options) {
				$this->assertSame(['status' => 200, 'graphqlOperationType' => 'mutation', 'graphqlOperationName' => ''], $object);
				$this->assertSame('log-1', $options->uuid);
				$this->assertSame('call_log', $options->target->schema);
				$this->assertTrue($options->policy->silent);

				return new ObjectEntity();
			}
		);
		$service = $this->service(['orObjectService' => $orObjectService]);

		$this->call($service, 'recordGraphqlOperation', [$this->entity([], 'log-1'), null]);
		$this->call($service, 'recordGraphqlOperation', [$this->entity([], ''), $operation]);
		$this->call($service, 'recordGraphqlOperation', [$this->entity([], 'log-gone'), $operation]);
		$this->call($service, 'recordGraphqlOperation', [$this->entity([], 'log-1'), $operation]);
	}//end testTheGraphqlOperationIsRecordedOnTheCallLog()

	/**
	 * A failed write is logged and swallowed.
	 *
	 * @return void
	 */
	public function testAFailedGraphqlOperationWriteIsLogged(): void {
		$orObjectService = $this->createMock(ORObjectService::class);
		$orObjectService->method('find')->willThrowException(new RuntimeException('db down'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with('integriq: could not record the GraphQL operation on call log log-1: db down');

		$this->call(
			$this->service(['orObjectService' => $orObjectService, 'logger' => $logger]),
			'recordGraphqlOperation',
			[$this->entity([], 'log-1'), new GraphqlOperation(type: 'query', name: 'A', depth: 1, rootFields: ['a'])]
		);
	}//end testAFailedGraphqlOperationWriteIsLogged()

	// ---------------------------------------------------------------------
	// save_object, mapping and extend_input rules
	// ---------------------------------------------------------------------

	/**
	 * A save_object rule maps the body when it names a mapping, then saves it to its register and schema.
	 *
	 * @return void
	 */
	public function testSaveObjectRuleMapsThenSaves(): void {
		$mapping = $this->createMock(Mapping::class);
		$mappingService = $this->createMock(MappingService::class);
		$mappingService->expects($this->once())->method('getMapping')->with('map-1')->willReturn($mapping);
		$mappingService->expects($this->once())->method('executeMapping')->with($mapping, ['naam' => 'a'])->willReturn(['name' => 'a']);

		$saved = new ObjectEntity();
		$orObjectService = $this->createMock(ORObjectService::class);
		$orObjectService->expects($this->exactly(2))->method('saveObject')->willReturnCallback(
			function ($object, $options) use ($saved) {
				$this->assertSame('reg', $options->target->register);
				$this->assertSame('sch', $options->target->schema);
				$this->assertContains($object, [['name' => 'a'], ['raw' => true]]);

				return $saved;
			}
		);
		$service = $this->service(['mappingService' => $mappingService, 'orObjectService' => $orObjectService]);

		$mapped = $this->call(
			$service,
			'processSaveObjectRule',
			[
				$this->entity(['configuration' => ['save_object' => ['register' => 'reg', 'schema' => 'sch', 'mapping' => 'map-1']]]),
				['body' => ['naam' => 'a'], 'headers' => []],
			]
		);
		$this->assertSame($saved, $mapped['body']);
		$this->assertSame([], $mapped['headers']);

		$plain = $this->call(
			$service,
			'processSaveObjectRule',
			[$this->entity(['configuration' => ['save_object' => ['register' => 'reg', 'schema' => 'sch']]]), ['body' => ['raw' => true]]]
		);
		$this->assertSame($saved, $plain['body']);
	}//end testSaveObjectRuleMapsThenSaves()

	/**
	 * A GET mapping rule maps each result, unless mapResults is off; otherwise the whole body is mapped.
	 *
	 * @return void
	 */
	public function testMappingRuleMapsResultsOfAGetOrTheWholeBody(): void {
		$mapping = $this->createMock(Mapping::class);
		$mappingService = $this->createMock(MappingService::class);
		$mappingService->method('getRuleMapping')->willReturnCallback(
			function (string $mappingId) use ($mapping) {
				$this->assertSame('map-2', $mappingId);
				return $mapping;
			}
		);
		$mappingService->method('executeMapping')->willReturnCallback(static fn ($mapping, array $input) => ['mapped' => $input]);
		$service = $this->service(['mappingService' => $mappingService]);
		$body = ['results' => [['a' => 1], ['a' => 2]], 'count' => 2];

		$getRule = $this->entity(['action' => 'GET', 'configuration' => ['mapping' => 'map-2']]);
		$perResult = $this->call($service, 'processMappingRule', [$getRule, ['body' => $body]]);
		$this->assertSame(['results' => [['mapped' => ['a' => 1]], ['mapped' => ['a' => 2]]], 'count' => 2], $perResult['body']);

		$whole = $this->call(
			$service,
			'processMappingRule',
			[$this->entity(['action' => 'get', 'configuration' => ['mapping' => 'map-2', 'mapResults' => false]]), ['body' => $body]]
		);
		$this->assertSame(['mapped' => $body], $whole['body']);

		$postRule = $this->entity(['action' => 'post', 'configuration' => ['mapping' => 'map-2']]);
		$post = $this->call($service, 'processMappingRule', [$postRule, ['body' => $body]]);
		$this->assertSame(['mapped' => $body], $post['body']);
	}//end testMappingRuleMapsResultsOfAGetOrTheWholeBody()

	/**
	 * extend_input resolves uuid (or url-ending-in-uuid) parameters to their objects; others are skipped.
	 *
	 * @return void
	 */
	public function testExtendInputResolvesUuidParameters(): void {
		$openRegisters = $this->openRegisters();
		$openRegisters->expects($this->exactly(6))->method('clearCurrents');
		$openRegisters->method('find')->willReturnCallback(
			function ($id, $options) {
				if ($id === self::U2) {
					throw new DoesNotExistException('gone');
				}

				$expected = [];
				if ($id === self::U1) {
					$expected = ['rollen'];
				}

				$this->assertSame($expected, $options->extend);

				return $this->entity(['id' => $id]);
			}
		);
		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('getOpenRegisters')->willReturn($openRegisters);

		$rule = $this->entity(
			['configuration' => ['extend_input' => [
				'properties' => ['zaak', 'tekst', 'weg', 'link'],
				'extends' => ['zaak' => ['rollen']],
			],
			],
			]
		);
		$data = [
			'parameters' => ['zaak' => self::U1, 'tekst' => 'geen uuid', 'weg' => self::U2, 'link' => 'https://x.example/objects/' . self::U3],
			'body' => ['a' => 1],
			'extendedParameters' => ['link' => 'kept'],
		];

		$result = $this->call($this->service(['objectService' => $objectService]), 'processExtendInputRule', [$rule, $data]);

		$expected = ['zaak' => ['id' => self::U1], 'link' => 'kept'];
		$this->assertSame($expected, $result['extendedParameters']);
		$this->assertSame(['a' => 1, '_extendedInput' => $expected], $result['body']);

		unset($data['extendedParameters']);
		$fresh = $this->call($this->service(['objectService' => $objectService]), 'processExtendInputRule', [$rule, $data]);
		$this->assertSame(['zaak' => ['id' => self::U1], 'link' => ['id' => self::U3]], $fresh['extendedParameters']);
	}//end testExtendInputResolvesUuidParameters()

	// ---------------------------------------------------------------------
	// flow caller, lookups and token challenge
	// ---------------------------------------------------------------------

	/**
	 * A flow call with no account but a bearer JWT or api key in any-case Authorization is authorised; a bad key is 401.
	 *
	 * @return void
	 */
	public function testAFlowCallerIsAuthorisedByItsAuthorizationHeader(): void {
		$jwt = 'Bearer aaa.bbb.ccc';
		$bridge = $this->createMock(OpenRegisterCredentialBridge::class);
		$bridge->expects($this->once())->method('authorizeJwt')->with($jwt);
		$bridge->expects($this->exactly(2))->method('authorizeApiKey')->willReturnCallback(
			static function (string $header, array $keys): void {
				if ($header === 'bad-key') {
					throw new AuthenticationException('Invalid API key', ['reason' => 'unknown']);
				}
			}
		);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn(null);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->with(IUserSession::class)->willReturn($session);
		$service = $this->service(['authorizationService' => $bridge, 'containerInterface' => $container]);

		$this->assertNull($this->call($service, 'flowCallerRefusal', [['headers' => ['AUTHORIZATION' => [$jwt]]]]));
		$this->assertNull($this->call($service, 'flowCallerRefusal', [['headers' => ['authorization' => ' good-key ']]]));

		$refused = $this->call($service, 'flowCallerRefusal', [['headers' => ['Accept' => 'x', 'Authorization' => 'bad-key']]]);
		$this->assertSame(401, $refused->getStatus());
		$this->assertSame(['error' => 'Invalid API key', 'details' => ['reason' => 'unknown']], $refused->getData());

		$missing = $this->call($service, 'flowCallerRefusal', [['headers' => ['Accept' => 'x']]]);
		$this->assertSame(401, $missing->getStatus());
		$this->assertSame('unauthorized', $missing->getData()['error']);
	}//end testAFlowCallerIsAuthorisedByItsAuthorizationHeader()

	/**
	 * A failed rule or endpoint lookup is logged and answers null.
	 *
	 * @return void
	 */
	public function testFailedLookupsAnswerNull(): void {
		$orObjectService = $this->createMock(ORObjectService::class);
		$orObjectService->method('find')->willThrowException(new Exception('boom'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->exactly(2))->method('error')->willReturnCallback(
			function (string $message): void {
				$this->assertContains($message, ['Error fetching rule: boom', 'Error fetching endpoint: boom']);
			}
		);
		$service = $this->service(['orObjectService' => $orObjectService, 'logger' => $logger]);

		$this->assertNull($this->call($service, 'getRuleById', ['r-1']));
		$this->assertNull($service->getEndpointById('e-1'));
	}//end testFailedLookupsAnswerNull()

	/**
	 * A token-protected endpoint called without a token answers 401 with its challenge.
	 *
	 * @return void
	 */
	public function testAMissingTokenOnAProtectedEndpointIsChallenged(): void {
		$method = (new ReflectionClass(EndpointService::class))->getMethod('missingTokenResponse');

		$this->assertNull($method->invoke(null, '', null));
		$this->assertNull($method->invoke(null, 'Bearer x', 'Bearer realm="a"'));

		foreach (['', null] as $header) {
			$response = $method->invoke(null, $header, 'Bearer realm="a"');
			$this->assertSame(401, $response->getStatus());
			// Response::getHeaders() needs a booted server; read the stored headers instead.
			$headers = (new \ReflectionProperty(\OCP\AppFramework\Http\Response::class, 'headers'))->getValue($response);
			$this->assertSame('Bearer realm="a"', $headers['WWW-Authenticate']);
		}
	}//end testAMissingTokenOnAProtectedEndpointIsChallenged()
}//end class

<?php

/**
 * Integriq endpoint service.
 *
 * Service class for handling endpoint requests. Routes to a schema within a
 * register, proxies to an external source, or dispatches to a generic source
 * connector, applying configured before/after rules and request mappings.
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\Service;

use OCA\Integriq\Service\Script\ScriptRule;
use OCA\Integriq\Service\Script\ScriptRunFailedException;
use OCA\Integriq\Service\Script\ScriptRunnerInterface;
use Adbar\Dot;
use DateTime;
use Exception;
use GuzzleHttp\Exception\GuzzleException;
use JWadhams\JsonLogic;
use OCA\Integriq\Service\OAuth\ProtectedResourceMetadata;
use OCA\Integriq\Service\Helper\RegisterSave;
use OCA\OpenRegister\Kernel\Contracts\Value\LockRequest;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\SavePolicy;
use OCA\OpenRegister\Kernel\Contracts\Value\UnlockRequest;
use OCA\OpenRegister\Service\File\FileTarget;
use OCA\OpenRegister\Service\File\FileUpload;
use OC\AppFramework\Http;
use OC\Files\Node\File;
use OCA\Integriq\Exception\AuthenticationException;
use OCA\Integriq\Http\ProblemResponse;
use OCA\Integriq\Service\Feed\FeedRequestHandler;
use OCA\Integriq\Rule\AvgBsnPolicyRuleInterface;
use OCA\Integriq\Rule\CompositeFanoutRuleInterface;
use OCA\Integriq\Rule\ReferenceNumberRuleInterface;
use OCA\Integriq\Service\Auth\ClientCertificateReader;
use OCA\Integriq\Service\Consumer\ConsumerScopeCheck;
use OCA\Integriq\Service\Consumer\OpenRegisterCredentialBridge;
use OCA\Integriq\Observability\Otel\TraceParent;
use OCA\Integriq\Service\Endpoint\EndpointResponseCache;
use OCA\Integriq\Service\Endpoint\ForwardedRequest;
use OCA\Integriq\Service\Endpoint\GraphqlHttpRequest;
use OCA\Integriq\Service\Endpoint\GraphqlOperation;
use OCA\Integriq\Service\Endpoint\GraphqlOperationLimiter;
use OCA\Integriq\Service\Endpoint\GraphqlProxyHandler;
use OCA\Integriq\Service\Endpoint\McpProxyCall;
use OCA\Integriq\Service\Endpoint\McpProxyHandler;
use OCA\Integriq\Service\Endpoint\RuleOutcome;
use OCA\Integriq\Service\Endpoint\UpstreamPathTemplate;
use OCA\Integriq\Service\Endpoint\UpstreamRequest;
use OCA\Integriq\Service\Endpoint\UpstreamRouter;
use OCA\Integriq\Service\Endpoint\UpstreamSelector;
use OCA\Integriq\Service\Helper\ExecutionTraceContext;
use OCA\Integriq\Service\Helper\TraceEnding;
use OCA\Integriq\Service\Helper\FlowToken;
use OCA\Integriq\Service\Helper\OrganisationBoundary;
use OCA\Integriq\Service\MessageValidation\EndpointMessageGate;
use OCA\Integriq\Service\RateLimit\InboundRateLimitService;
use OCA\Integriq\Service\RateLimit\RateLimitDecision;
use OCA\Integriq\Service\Security\SensitiveFieldRegistry;
use OCA\OpenRegister\Db\Mapping;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Exception\ValidationException;
use OCA\OpenRegister\Service\FileService as ORFileService;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCA\OpenRegister\Service\ObjectServiceMapperAdapter;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\Entity;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\QBMapper;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IRequestId;
use OCP\IURLGenerator;
use OCP\IUserSession;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Log\LoggerInterface;
use React\Promise\Promise;
use Symfony\Component\Uid\Uuid;
use Twig\Error\LoaderError;
use Twig\Error\SyntaxError;
use UnexpectedValueException;
use function React\Async\await;
use function React\Promise\all;

/**
 * Service class for handling endpoint requests
 *
 * This class provides functionality to handle requests to endpoints, either by
 * connecting to a schema within a register or by proxying to a source.
 *
 * @SuppressWarnings(PHPMD)
 *
 * @spec openspec/specs/endpoint-runtime/spec.md
 */
class EndpointService implements EndpointServiceInterface {
	use OrganisationBoundary;

	/**
	 * Body parameter keys stripped before forwarding a request.
	 *
	 * @var array<int, string>
	 */
	private const UNSET_PARAMETERS = [
		'_parameters',
		'_utility',
		'_method',
		'_headers',
		'_route',
		'_path',
	];

	/**
	 * Exceptions a schema request answers through the mapper's validate handler.
	 *
	 * @var array<int, string>
	 */
	private const VALIDATION_EXCEPTIONS = [
		'OCA\OpenRegister\Exception\ValidationException',
		'OCA\OpenRegister\Exception\CustomValidationException',
	];

	/**
	 * Rule types with an external or persisted side-effect — under a
	 * dry-run replay (`dryRun: true`), these MUST NOT perform their write;
	 * `processRules()` records a `skipped_dry_run` step instead
	 * (rule-pipeline REQ-RULE-011). `synchronization` is a deliberate
	 * partial exception NOT in this set — it forwards `$dryRun` into
	 * `processSyncRule()`/`SynchronizationService::synchronize()`'s own
	 * `isTest` no-write guarantee rather than being blanket-skipped.
	 *
	 * @var array<int, string>
	 */
	private const DRY_RUN_SUPPRESSED_RULE_TYPES = [
		'save_object',
		'override',
		'locking',
		'write_file',
		'fileparts_create',
		'filepart_upload',
		'composite_fanout',
		// `flow` triggers a real flow run on the engine: every step it
		// executes (call/save/synchronization) is write-shaped and has no
		// dry-run forward of its own, so a traced replay must suppress it
		// outright rather than fire a live flow run.
		'flow',
	];

	/**
	 * Constructor for EndpointService.
	 *
	 * @param ObjectService $objectService Service for handling object operations.
	 * @param CallServiceInterface $callService Service for making external API calls.
	 * @param LoggerInterface $logger Logger interface for error logging.
	 * @param IURLGenerator $urlGenerator Nextcloud URL generator used for absolute links.
	 * @param MappingService $mappingService Service used to apply request/response mappings.
	 * @param ORObjectService $orObjectService OpenRegister object service for register/schema CRUD.
	 * @param IConfig $config Nextcloud system configuration.
	 * @param StorageService $storageService Service used for file part and attachment storage.
	 * @param OpenRegisterCredentialBridge $authorizationService Service used to authorize incoming endpoint requests.
	 * @param ContainerInterface $containerInterface PSR container used to resolve optional services.
	 * @param SynchronizationService $synchronizationService Service used to dispatch endpoint synchronizations.
	 * @param RuleService $ruleService Service used to load and resolve endpoint rules.
	 * @param WebhookSignatureService $webhookSignatureService Service used to verify inbound webhook signatures.
	 * @param InboundRateLimitService $rateLimitService Service enforcing inbound per-consumer rate limits + quotas.
	 * @param CompositeFanoutRuleInterface $compositeFanoutRule Dialect-agnostic composite transactional fan-out rule.
	 * @param ReferenceNumberRuleInterface $referenceNumberRule Dialect-agnostic referentienummer generation rule.
	 * @param AvgBsnPolicyRuleInterface $avgBsnPolicyRule Dialect-agnostic AVG BSN hash/guard rule.
	 * @param ApprovalService $approvalService Suspends the pipeline on a HITL `approval` rule.
	 * @param IRequestId $requestId Nextcloud request-id service, used to synthesize
	 *                              an `IRequest` for `triggerFromFlow()`.
	 * @param EngineFlowRunnerInterface $engineFlowRunner Executes the `flow` rule action type (REQ-RULE-009) on
	 *                                                   OpenRegister's flow engine, as the authenticated consumer.
	 * @param ConsumerScopeService $consumerScopeService Enforces the resolved consumer's source allowlist
	 *                                                   (`ips`/`domains`, REQ-CON-SCOPE-001).
	 * @param SchemaMapper $schemaMapper OpenRegister schema mapper. Injected rather than pulled from the
	 *                                   PSR container (ADR-083 rule 1): this class already declares an
	 *                                   unconditional OpenRegister dependency one line above
	 *                                   (`ORObjectService`), so a string lookup hid a dependency that was
	 *                                   never optional in the first place.
	 * @param ORFileService $orFileService OpenRegister file service, injected for the same reason.
	 * @param ExecutionTraceService|null $executionTraceService Assembles/persists the per-execution trace
	 *                                                          (execution-trace REQ-001/REQ-004).
	 *                                                          Nullable + defaulted so pre-existing
	 *                                                          positional test instantiations keep
	 *                                                          working unmodified; a real request always
	 *                                                          gets the DI container's instance.
	 * @param EndpointTargetResolver|null $targetResolver Resolves a `targetId` named by slug (REQ-EP-011);
	 *                                                    nullable for the same reason.
	 * @param EndpointMessageGate|null $messageGate Checks the request and the proxied answer against
	 *                                              the endpoint's message schemas (REQ-MSV-002);
	 *                                              nullable for the same reason, and a declared
	 *                                              validation without it is refused, never skipped.
	 * @param UpstreamRouter|null $upstreamRouter Routes an endpoint with several targets
	 *                                            (gateway-upstream-routing); built from the object
	 *                                            and call services when not injected.
	 * @param ProductPolicyService|null $productPolicyService The API product policy shared with product
	 *                                                        channels; built from the object service and
	 *                                                        logger when not injected.
	 * @param EndpointResponseCache|null $responseCache The endpoints' response cache
	 *                                                  (gateway-response-cache-and-problem-errors);
	 *                                                  nullable like the others, and without it no
	 *                                                  answer is cached.
	 * @param ClientCertificateReader|null $certificateReader Reads the web-server-verified client certificate for `mtls` rules.
	 * @param ProtectedResourceMetadata|null $resourceMetadata Names the metadata address in the 401 of a
	 *                                                         token-protected endpoint (REQ-TOKV-004);
	 *                                                         without it the 401 carries no challenge.
	 * @param ConnectAccountPrompt|null $connectPrompt The connect prompt; built from the URL generator when not injected.
	 * @param VngQuery|null             $vngQuery      VNG filter translation and expand; built from the OpenRegister object service when not injected.
	 * @param ScriptRule|null $scriptRule Runs a `script` rule in the flow-code-runner ExApp (REQ-GTP-004).
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly CallServiceInterface $callService,
		private readonly LoggerInterface $logger,
		private readonly IURLGenerator $urlGenerator,
		private readonly MappingService $mappingService,
		private readonly ORObjectService $orObjectService,
		private readonly IConfig $config,
		private readonly StorageService $storageService,
		private readonly OpenRegisterCredentialBridge $authorizationService,
		private readonly ContainerInterface $containerInterface,
		private readonly SynchronizationService $synchronizationService,
		private readonly RuleService $ruleService,
		private readonly WebhookSignatureService $webhookSignatureService,
		private readonly InboundRateLimitService $rateLimitService,
		private readonly CompositeFanoutRuleInterface $compositeFanoutRule,
		private readonly ReferenceNumberRuleInterface $referenceNumberRule,
		private readonly AvgBsnPolicyRuleInterface $avgBsnPolicyRule,
		private readonly ApprovalService $approvalService,
		private readonly IRequestId $requestId,
		private readonly EngineFlowRunnerInterface $engineFlowRunner,
		private readonly ConsumerScopeService $consumerScopeService,
		private readonly SchemaMapper $schemaMapper,
		private readonly ORFileService $orFileService,
		private readonly ?ExecutionTraceService $executionTraceService = null,
		private readonly ?EndpointTargetResolver $targetResolver = null,
		private readonly ?EndpointMessageGate $messageGate = null,
		?UpstreamRouter $upstreamRouter = null,
		?ProductPolicyService $productPolicyService = null,
		private readonly ?EndpointResponseCache $responseCache = null,
		private readonly ?ClientCertificateReader $certificateReader = null,
		private readonly ?ProtectedResourceMetadata $resourceMetadata = null,
		?ConnectAccountPrompt $connectPrompt = null,
		?VngQuery $vngQuery = null,
		private readonly ?ScriptRule $scriptRule = null,
	) {
		$this->vngQuery = ($vngQuery ?? new VngQuery(objectService: $orObjectService));
		$this->connectPrompt = ($connectPrompt ?? new ConnectAccountPrompt(urlGenerator: $urlGenerator));
		$this->productPolicy = $productPolicyService;
		$this->upstreamRouter = $upstreamRouter;
	}//end __construct()

	/**
	 * The `mcp` target handler, built from this service's collaborators on first use.
	 *
	 * @return McpProxyHandler The handler.
	 *
	 * @spec openspec/changes/archive/2026-11-25-gateway-mcp-proxy/specs/endpoint-runtime/spec.md#requirement-an-outside-mcp-server-is-published-as-a-gateway-endpoint-req-mcpx-001
	 */
	private function mcpProxyHandler(): McpProxyHandler {
		if ($this->mcpProxyHandler === null) {
			$this->mcpProxyHandler = new McpProxyHandler(
				calls: $this->callService,
				limits: $this->rateLimitService,
				logger: $this->logger
			);
		}

		return $this->mcpProxyHandler;
	}//end mcpProxyHandler()

	/**
	 * Relay a call of an `mcp` endpoint to its tool server.
	 *
	 * The consumer authentication, rate limit and quota already ran. The
	 * source is resolved and bounded by the endpoint's organisation, and the
	 * upstream path rendered, exactly as for an `api` endpoint; the answer is
	 * then the upstream's own status, headers and body, relayed as it arrives.
	 *
	 * @param ObjectEntity $endpoint The `mcp` endpoint.
	 * @param IRequest     $request  The inbound request.
	 * @param string       $path     The path below the endpoint.
	 *
	 * @return Response The relaying answer, or a refusal.
	 *
	 * @spec openspec/changes/archive/2026-11-25-gateway-mcp-proxy/specs/endpoint-runtime/spec.md#requirement-an-outside-mcp-server-is-published-as-a-gateway-endpoint-req-mcpx-001
	 */
	private function handleMcpRequest(ObjectEntity $endpoint, IRequest $request, string $path): Response {
		$endpointData = $endpoint->getObject();
		$rawBody = $this->getRawContent();

		// Unscoped, as for an api endpoint: the caller may not see the source; the endpoint's organisation bounds it.
		$source = $this->orObjectService->find(
			id: $endpointData['targetId'] ?? '',
			options: new ObjectFindOptions(register: 'integriq', schema: 'source'),
			_rbac: false,
			_multitenancy: false
		);
		if ($source === null || $this->sharesOrganisation(endpoint: $endpoint, source: $source) === false) {
			return new JSONResponse(['error' => 'Source not found'], Http::STATUS_NOT_FOUND);
		}

		try {
			// `upstreamPath` names the tool server's path, as for an api endpoint; without it the public path is used.
			$upstreamPath = $this->callService->renderEndpointPath(
				endpoint: (new UpstreamPathTemplate())->forEndpoint(endpointData: $endpointData),
				context: $this->buildUpstreamPathContext(endpointData: $endpointData, request: $request, path: $path, rawBody: $rawBody)
			);
		} catch (UnexpectedValueException $exception) {
			$this->logger->warning('integriq: refused upstream path for MCP endpoint ' . $endpoint->getUuid() . ': ' . $exception->getMessage());
			return new JSONResponse(['error' => 'The upstream path for this endpoint could not be resolved to a contained path'], Http::STATUS_BAD_REQUEST);
		}

		// The answer is the tool server's own, JSON-RPC errors included: never rewritten into a problem document.
		$this->proxiedAnswer = true;
		$consumerKey = 'ip:' . $request->getRemoteAddress();
		$consumer = $this->authorizationService->getResolvedConsumer()?->getUuid();
		if ($consumer !== null) {
			$consumerKey = 'consumer:' . $consumer;
		}

		return $this->mcpProxyHandler()->handle(
			call: new McpProxyCall(
				endpoint: $endpoint,
				request: $request,
				source: $source,
				upstreamPath: $upstreamPath,
				rawBody: $rawBody,
				consumerKey: $consumerKey
			)
		);
	}//end handleMcpRequest()

	/**
	 * The router of endpoints with several targets; built from this service's own collaborators when not injected.
	 *
	 * @return UpstreamRouter The router.
	 *
	 * @spec openspec/changes/archive/2026-11-25-gateway-upstream-routing/specs/endpoint-runtime/spec.md#requirement-an-endpoint-routes-to-one-of-several-targets-req-uprt-001
	 */
	private function upstreamRouter(): UpstreamRouter {
		if ($this->upstreamRouter === null) {
			$this->upstreamRouter = new UpstreamRouter(
				objects: $this->orObjectService,
				calls: $this->callService,
				selector: new UpstreamSelector()
			);
		}

		return $this->upstreamRouter;
	}//end upstreamRouter()

	/**
	 * The product policy shared with product channels; built from this service's own collaborators when not injected.
	 *
	 * @return ProductPolicyService The policy.
	 *
	 * @spec openspec/changes/archive/2026-11-20-events-async-api-products/tasks.md#task-1
	 */
	private function productPolicy(): ProductPolicyService {
		if ($this->productPolicy === null) {
			$this->productPolicy = new ProductPolicyService(orObjectService: $this->orObjectService, logger: $this->logger);
		}

		return $this->productPolicy;
	}//end productPolicy()

	/**
	 * IETF RateLimit-* response headers to attach to the current request's
	 * response, populated during inbound rate-limit enforcement.
	 *
	 * @var array<string, string>
	 */
	private array $rateLimitHeaders = [];

	/**
	 * Whether the answer of the current request is the source's own, proxied unchanged.
	 *
	 * @var bool
	 */
	private bool $proxiedAnswer = false;

	/**
	 * Whether an authentication rule ran for the current request. A cached
	 * answer of an endpoint that does not share answers is kept per caller,
	 * so an authenticated caller without a resolved consumer is not cached.
	 *
	 * @var bool
	 */
	private bool $callerAuthenticated = false;

	/**
	 * Whether a `flow` rule ran a flow to its end for the current request. An
	 * endpoint without a target whose flow rule ran answers that run instead
	 * of the no-target error (buildiq REQ-BQTR-003: a webhook starts a flow).
	 *
	 * @var bool
	 */
	private bool $flowRuleRan = false;

	/**
	 * The API product policy (subscription, tier, counter key, deprecation), shared with product channels.
	 *
	 * @var ProductPolicyService|null
	 */
	private ?ProductPolicyService $productPolicy = null;

	/**
	 * Answers a per-user source's caller who has not connected an account (sources-per-user-oauth).
	 *
	 * @var ConnectAccountPrompt
	 */
	private readonly ConnectAccountPrompt $connectPrompt;

	/**
	 * VNG list-query semantics: filter operators and `expand=`.
	 *
	 * @var VngQuery
	 */
	private readonly VngQuery $vngQuery;

	/**
	 * Routes an endpoint with several targets; built from this service's own collaborators when not injected.
	 *
	 * @var UpstreamRouter|null
	 */
	private ?UpstreamRouter $upstreamRouter = null;

	/**
	 * The `mcp` target handler, built on first use.
	 *
	 * @var McpProxyHandler|null
	 */
	private ?McpProxyHandler $mcpProxyHandler = null;

	/**
	 * RFC 8594 `Deprecation`/`Sunset` response headers to attach to the
	 * current request's response, populated when the dispatched endpoint
	 * belongs to a `deprecated` `api_product` (REQ-APG-006/REQ-EP-008).
	 *
	 * @var array<string, string>
	 */
	private array $deprecationHeaders = [];

	/**
	 * The api_product each endpoint (by uuid) resolved to in the current
	 * request, null for none. An authenticated gateway call asks for it twice
	 * (deprecation headers and the tier rate limit); each lookup loads up to
	 * 500 products, so the second answer comes from here. Cleared at the
	 * start of every handleRequest().
	 *
	 * @var array<string, ObjectEntity|null>
	 */
	private array $productByEndpoint = [];

	/**
	 * The GET endpoint per "<register>/<schema>" target, looked up once per service instance.
	 *
	 * @var array<string, ObjectEntity|null>
	 */
	private array $getEndpointByTarget = [];

	/**
	 * Parse the error message from the validation service for ZGW format.
	 *
	 * @param array $response The response that is build.
	 * @param array $responseData The data from the responses found in the rules and openregister.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	private function parseMessage(array $response, array $responseData): array {
		$validationFailed = $this->isValidationFailure(responseData: $responseData);

		if ($validationFailed === true && str_contains(haystack: $responseData['errors'][0]['message'], needle: 'missing') === true) {
			return $this->withMissingParams(response: $response, message: $responseData['errors'][0]['message']);
		}

		if ($validationFailed === true && isset($responseData['errors'][0]['errors']) === true) {
			return $this->withInvalidParams(response: $response, firstError: $responseData['errors'][0]);
		}

		if (isset($responseData['errors']) === true) {
			$response['invalidParams'] = $responseData['errors'];
		}

		return $response;
	}//end parseMessage()

	/**
	 * Whether a response body is a validation failure that lists its errors.
	 *
	 * @param array $responseData The data from the responses found in the rules and openregister.
	 *
	 * @return bool True for a 'Validation failed' body with an errors key.
	 */
	private function isValidationFailure(array $responseData): bool {
		return isset($responseData['message']) === true
			&& $responseData['message'] === 'Validation failed'
			&& isset($responseData['errors']) === true;
	}//end isValidationFailure()

	/**
	 * Adds the properties named in a 'missing (a, b)' message as required-property problems.
	 *
	 * @param array $response The response that is build.
	 * @param string $message The first validation error message.
	 *
	 * @return array The response with detail and invalidParams set.
	 */
	private function withMissingParams(array $response, string $message): array {
		$startChar = strpos($message, '(') + 1;
		$endChar = strpos($message, ')');

		$keys = explode(
			separator: ',',
			string: substr(
				string: $message,
				offset: $startChar,
				length: ($endChar - $startChar)
			)
		);

		$response['detail'] = $message;
		$response['invalidParams'] = array_map(
			function (string $key) {
				return ['property' => trim($key), 'code' => 'required', 'reason' => 'The required property is missing'];
			},
			$keys
		);

		return $response;
	}//end withMissingParams()

	/**
	 * Adds one problem per invalid property of the first validation error.
	 *
	 * @param array $response The response that is build.
	 * @param array $firstError The first validation error, with a nested errors map.
	 *
	 * @return array The response with detail and invalidParams set.
	 */
	private function withInvalidParams(array $response, array $firstError): array {
		$response['detail'] = $firstError['message'];
		$response['invalidParams'] = array_map(
			function (string $key, array $message) {
				if (str_contains(haystack: $message[0], needle: 'type') === true) {
					$code = 'invalid type';
				} else {
					$code = 'invalid value';
				}

				return ['property' => $key, 'code' => $code, 'reason' => $message[0]];
			},
			array_keys($firstError['errors']),
			array_values($firstError['errors'])
		);

		return $response;
	}//end withInvalidParams()

	/**
	 * Transform outgoing errors according to a specified format
	 *
	 * @param Response $result The result from either the rules or the target of the endpoint.
	 * @param IRequest $request The current request, used to determine the request identifier.
	 *
	 * @return Response
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 * @spec openspec/changes/archive/2026-11-25-gateway-response-cache-and-problem-errors/specs/endpoint-runtime/spec.md#requirement-every-gateway-error-is-a-problem-document-req-rcpe-002
	 */
	private function transformError(Response $result, IRequest $request): Response {
		if ($result->getStatus() < 200 || $result->getStatus() >= 300) {
			$resultData = self::errorDataOf(result: $result);

			$legacy = $this->parseMessage(response: ['code' => $result->getStatus()], responseData: $resultData);
			$detail = ($legacy['detail'] ?? null);
			unset($legacy['detail']);

			$error = ($resultData['error'] ?? $detail ?? $resultData['message'] ?? null);
			if ($error !== null) {
				$legacy['error'] = $error;
			}

			// Keep the answer's headers: a token-protected endpoint's 401 carries the
			// WWW-Authenticate challenge that names its metadata URL (REQ-TOKV-004),
			// and the problem document must not drop it.
			return ProblemResponse::fromLegacy(
				data: array_merge($resultData, $legacy),
				status: $result->getStatus(),
				instance: $request->getId(),
				headers: self::headersWithoutContentType(response: $result)
			);
		}

		return $result;
	}//end transformError()

	/**
	 * The array body of an error answer, or an empty array when it carries none.
	 *
	 * @param Response $result The answer.
	 *
	 * @return array The body.
	 */
	private static function errorDataOf(Response $result): array {
		$data = null;
		if ($result instanceof DataResponse || $result instanceof JSONResponse) {
			$data = $result->getData();
		}

		if (is_array($data) === false) {
			return [];
		}

		return $data;
	}//end errorDataOf()

	/**
	 * An answer's headers, without its Content-Type, for the problem document that replaces it.
	 *
	 * @param Response $response The answer.
	 *
	 * @return array<string, string>
	 *
	 * @spec openspec/changes/archive/2026-11-28-access-oauth-and-token-validation/specs/authorization-jwt/spec.md#requirement-a-protected-endpoint-publishes-where-to-get-a-token-req-tokv-004
	 */
	private static function headersWithoutContentType(Response $response): array {
		$headers = (new \ReflectionProperty(Response::class, 'headers'))->getValue($response);
		if (is_array($headers) === false) {
			return [];
		}

		unset($headers['Content-Type']);

		return $headers;
	}//end headersWithoutContentType()

	/**
	 * Turn a gateway error answer into a problem document, keeping its headers.
	 *
	 * A proxied answer from the source is passed through as the source gave it.
	 *
	 * @param Response $response The answer.
	 * @param IRequest $request  The current request, for the instance member.
	 *
	 * @return Response The problem document, or the answer unchanged.
	 *
	 * @spec openspec/changes/archive/2026-11-25-gateway-response-cache-and-problem-errors/specs/endpoint-runtime/spec.md#requirement-every-gateway-error-is-a-problem-document-req-rcpe-002
	 */
	private function asProblem(Response $response, IRequest $request): Response {
		if ($response->getStatus() < 400
			|| $response instanceof ProblemResponse
			|| $response instanceof JSONResponse === false
			|| $this->proxiedAnswer === true
		) {
			return $response;
		}

		$data = $response->getData();
		if (is_array($data) === false) {
			$data = ['error' => (string)json_encode($data)];
		}

		return ProblemResponse::fromLegacy(
			data: $data,
			status: $response->getStatus(),
			instance: $request->getId(),
			headers: self::headersWithoutContentType(response: $response)
		);
	}//end asProblem()

	/**
	 * A 500 problem document for an entry point that failed before it had an answer.
	 *
	 * Keeps the deprecated `error` member, as {@see ProblemResponse::fromLegacy()} does.
	 *
	 * @param string        $detail  The message, also carried as `error`.
	 * @param IRequest|null $request The request, for the instance member; null when there is none.
	 *
	 * @return ProblemResponse
	 *
	 * @spec openspec/changes/archive/2026-11-25-gateway-response-cache-and-problem-errors/specs/endpoint-runtime/spec.md#requirement-every-gateway-error-is-a-problem-document-req-rcpe-002
	 */
	private function internalProblem(string $detail, ?IRequest $request): ProblemResponse {
		return ProblemResponse::fromLegacy(data: ['error' => $detail], status: Http::STATUS_INTERNAL_SERVER_ERROR, instance: $request?->getId());
	}//end internalProblem()

	/**
	 * Handles incoming requests to endpoints, applying inbound rate-limit headers.
	 *
	 * Thin wrapper over {@see doHandleRequest()} that attaches the IETF
	 * `RateLimit-*` / `Retry-After` headers computed during inbound rate-limit
	 * enforcement to whatever response the request produced, at a single choke
	 * point so every return path carries them (REQ-CON-RL-003).
	 *
	 * @param ObjectEntity $endpoint The endpoint configuration to handle
	 * @param IRequest $request The incoming request object
	 * @param string $path The specific path or sub-route being requested
	 *
	 * @return Response Response containing the result
	 * @throws Exception When endpoint configuration is invalid
	 *
	 * @spec openspec/specs/consumer-management/spec.md — Requirement: IETF RateLimit response headers (REQ-CON-RL-003)
	 * @spec openspec/specs/endpoint-runtime/spec.md#requirement-deprecated-product-version-dispatch-attaches-sunset-deprecation-headers-req-ep-008
	 * @spec openspec/specs/endpoint-runtime/spec.md#requirement-inbound-observability-logging-for-api-product-scoped-endpoints-req-ep-009
	 */
	public function handleRequest(ObjectEntity $endpoint, IRequest $request, string $path): Response {
		$this->resetCallState();
		$startTime = microtime(true);

		// Resolve the endpoint's api_product (if any) once, up front, so both
		// the deprecation headers and the inbound observability log (below)
		// reflect the SAME product resolution the rest of the pipeline used
		// (design.md Decision 5/6, endpoint-runtime REQ-EP-008/REQ-EP-009).
		$product = $this->resolveProductForEndpoint(endpoint: $endpoint);
		if ($product !== null) {
			$this->deprecationHeaders = $this->buildDeprecationHeaders(product: $product);
		}

		$response = $this->asProblem(
			response: $this->doHandleRequest(endpoint: $endpoint, request: $request, path: $path),
			request: $request
		);

		foreach ($this->rateLimitHeaders as $headerName => $headerValue) {
			$response->addHeader($headerName, $headerValue);
		}

		foreach ($this->deprecationHeaders as $headerName => $headerValue) {
			$response->addHeader($headerName, $headerValue);
		}

		if ($product !== null) {
			$durationMs = ((microtime(true) - $startTime) * 1000);
			$this->recordInboundCallLog(
				endpoint: $endpoint,
				product: $product,
				statusCode: $response->getStatus(),
				durationMs: $durationMs
			);
		}

		return $response;
	}//end handleRequest()

	/**
	 * Trigger an endpoint from a WorkflowEngine "Call endpoint" operation
	 * (no live inbound HTTP request exists in that context).
	 *
	 * `handleRequest()` requires a live `OCP\IRequest`; there is no OCP-blessed
	 * way to construct one outside an HTTP request (design.md Decision 5 /
	 * discovery.md finding 4). This synthesizes one via NC's concrete
	 * `\OC\AppFramework\Http\Request` — the same class NC's own HTTP kernel
	 * constructs for every real request — and delegates to the existing
	 * `handleRequest()` unchanged; no routing/proxy/auth logic is duplicated
	 * here.
	 *
	 * @param ObjectEntity $endpoint The endpoint configuration to trigger.
	 * @param array $parameters Optional static key/value parameters configured on the Flow rule.
	 *
	 * @return Response The response `handleRequest()` produced, or a 500 problem document
	 *                  when synthetic-request construction fails (see `buildSyntheticRequest()`).
	 *
	 * @spec openspec/specs/flow-workflowengine-operations/spec.md#requirement-the-call-endpoint-operation-s-onevent-must-dispatch-to-endpointservice-triggerfromflow-req-003
	 * @spec openspec/changes/archive/2026-11-25-gateway-response-cache-and-problem-errors/specs/endpoint-runtime/spec.md#requirement-every-gateway-error-is-a-problem-document-req-rcpe-002
	 */
	public function triggerFromFlow(ObjectEntity $endpoint, array $parameters = []): Response {
		try {
			$request = $this->buildSyntheticRequest(parameters: $parameters);
		} catch (\Throwable $e) {
			$this->logger->warning(
				'WorkflowEngine "Call endpoint" operation could not synthesize a request: ' . $e->getMessage(),
				['exception' => $e]
			);

			return $this->internalProblem(detail: 'Unable to synthesize a request for this endpoint trigger', request: null);
		}

		return $this->handleRequest(endpoint: $endpoint, request: $request, path: '');
	}//end triggerFromFlow()

	/**
	 * Synthesize a minimal `OCP\IRequest` for `triggerFromFlow()`.
	 *
	 * Isolated in its own method so a future NC version that changes
	 * `\OC\AppFramework\Http\Request`'s constructor degrades one operation
	 * (caught by the caller, {@see triggerFromFlow()}) instead of crashing
	 * the triggering NC request (design.md Risk 2).
	 *
	 * @param array $parameters Optional static key/value parameters, merged into both `get` and `params`.
	 *
	 * @return IRequest A synthetic GET request carrying `$parameters`.
	 *
	 * @spec openspec/specs/flow-workflowengine-operations/spec.md#requirement-the-call-endpoint-operation-s-onevent-must-dispatch-to-endpointservice-triggerfromflow-req-003
	 */
	private function buildSyntheticRequest(array $parameters): IRequest {
		return new \OC\AppFramework\Http\Request(
			vars: [
				'method' => 'GET',
				'get' => $parameters,
				'params' => $parameters,
			],
			requestId: $this->requestId,
			config: $this->config,
		);

	}//end buildSyntheticRequest()

	/**
	 * Mint the endpoint's execution trace. A valid inbound W3C traceparent
	 * supplies the trace id and the caller's span id, so the caller's trace
	 * continues into integriq; an invalid one is ignored and a fresh id is
	 * minted (REQ-OTEL-004).
	 *
	 * @param ObjectEntity $endpoint The endpoint being called.
	 * @param IRequest $request The incoming request.
	 *
	 * @return ExecutionTraceContext The trace context.
	 *
	 * @spec openspec/changes/archive/2026-11-17-observability-opentelemetry-export/specs/execution-trace/spec.md#requirement-trace-context-travels-in-and-out-as-w3c-traceparent-req-otel-004
	 */
	private function mintEndpointTrace(ObjectEntity $endpoint, IRequest $request): ExecutionTraceContext {
		$inbound = (new TraceParent())->parse(header: $request->getHeader(TraceParent::HEADER));
		if ($inbound === null) {
			return new ExecutionTraceContext(entryPoint: 'endpoint', entryPointId: $endpoint->getUuid(), triggeredBy: 'http');
		}

		// The caller's trace id is never the record's id: on this public
		// route that would let a caller overwrite another execution's trace.
		$trace = new ExecutionTraceContext(entryPoint: 'endpoint', entryPointId: $endpoint->getUuid(), triggeredBy: 'http');
		$trace->setOtelTraceId(otelTraceId: $inbound['traceId']);
		$trace->setParentSpanId(parentSpanId: $inbound['parentSpanId']);

		return $trace;

	}//end mintEndpointTrace()

	/**
	 * Handles incoming requests to endpoints
	 *
	 * This method determines how to handle the request based on the endpoint configuration.
	 * It either routes to a schema within a register or proxies to an external source.
	 *
	 * @param ObjectEntity $endpoint The endpoint configuration to handle
	 * @param IRequest $request The incoming request object
	 * @param string $path The specific path or sub-route being requested
	 *
	 * @return Response Response containing the result
	 * @throws Exception When endpoint configuration is invalid
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	private function doHandleRequest(ObjectEntity $endpoint, IRequest $request, string $path): Response {
		$endpointData = $endpoint->getObject();
		$errors = $this->checkConditions(endpoint: $endpoint, request: $request);

		if ($errors !== []) {
			return new JSONResponse(['error' => 'The following parameters are not correctly set', 'fields' => $errors], 400);
		}

		// REQ-MSV-002: the request body is checked against the endpoint's
		// message schema before any rule or dispatch runs. Mode refuse answers
		// here; mode record carries the finding to the call log.
		$validationFindings = $this->requestMessageFindings(
			endpointData: $endpointData,
			context: ['method' => $request->getMethod(), 'path' => $path]
		);
		if ($validationFindings instanceof JSONResponse === true) {
			return $validationFindings;
		}

		// Execution-trace REQ-001: mint the traceId before any downstream
		// work begins — one of the four execution entry points.
		$trace = $this->mintEndpointTrace(endpoint: $endpoint, request: $request);

		try {
			$flowToken = new FlowToken(requestOriginal: $request, path: $path);
			$data = $this->ruleData(
				flowToken: $flowToken,
				pathParameters: $this->getPathParameters(
					endpointArray: ($endpointData['endpointArray'] ?? []),
					path: $path
				)
			);

			// Process rules before handling the request.
			$rulesRun = EndpointRuleDispatch::forRun(endpoint: $endpoint, request: $request, timing: 'before');
			$rulesRun->flowToken = $flowToken;
			$rulesRun->trace = $trace;
			$ruleResult = $this->processRules(context: $rulesRun, data: $data);

			$response = $this->dispatchAfterBeforeRules(
				endpoint: $endpoint,
				request: $request,
				path: $path,
				flowToken: $flowToken,
				outcome: new RuleOutcome(ruleResult: $ruleResult, enforceRateLimit: true, trace: $trace, validationFindings: $validationFindings)
			);

			$this->finalizeTrace(trace: $trace, response: $response);

			return $response;
		} catch (Exception $e) {
			return $this->failedRequest(exception: $e, trace: $trace, request: $request);
		}//end try
	}//end doHandleRequest()

	/**
	 * Answer a declared data feed (REQ-DDF-002, REQ-DDF-003).
	 *
	 * In order: GET only; the caller is authenticated as a consumer (by the
	 * endpoint's own authentication rule, else by its consumer key or token);
	 * the consumer's source allowlist; the consumer's scope binding for the
	 * declaring app; the rate limit; then one page of the feed.
	 *
	 * @param ObjectEntity $endpoint         The feed endpoint.
	 * @param IRequest     $request          The request.
	 * @param bool         $enforceRateLimit Whether the consumer's rate limit applies.
	 *
	 * @return Response The page, or the refusal.
	 *
	 * @spec openspec/specs/declared-data-feeds/spec.md#requirement-a-consumer-reads-only-the-scope-it-is-bound-to-req-ddf-003
	 */
	private function handleFeedRequest(ObjectEntity $endpoint, IRequest $request, bool $enforceRateLimit): Response {
		$feed    = ($endpoint->getObject()['feed'] ?? null);
		$handler = $this->feedRequestHandler();
		if ($handler === null || is_array($feed) === false) {
			return new JSONResponse(['error' => 'This feed is not available.'], Http::STATUS_NOT_FOUND);
		}

		if ($request->getMethod() !== 'GET') {
			return new JSONResponse(['error' => 'A feed is read-only and answers GET only.'], Http::STATUS_METHOD_NOT_ALLOWED);
		}

		$consumer = $this->feedConsumer(request: $request);
		if ($consumer instanceof JSONResponse) {
			return $consumer;
		}

		$query   = $this->feedQuery(request: $request);
		$refusal = $this->enforceConsumerScope(request: $request)
			?? $handler->scopeRefusal(feed: $feed, consumer: $consumer, query: $query);
		if ($refusal === null && $enforceRateLimit === true) {
			$refusal = $this->enforceInboundRateLimit(request: $request, endpoint: $endpoint);
		}

		if ($refusal !== null) {
			return $refusal;
		}

		return $handler->answer(
			feed: $feed,
			bound: $handler->boundScope(feed: $feed, consumer: $consumer),
			query: $query,
			baseUrl: $this->feedBaseUrl(request: $request)
		);
	}//end handleFeedRequest()

	/**
	 * The handler that answers declared data feeds, or null when it cannot be resolved.
	 *
	 * @return FeedRequestHandler|null
	 *
	 * @spec openspec/specs/declared-data-feeds/spec.md#requirement-a-feed-answers-only-its-declared-fields-page-by-page-req-ddf-002
	 */
	private function feedRequestHandler(): ?FeedRequestHandler {
		try {
			$handler = $this->containerInterface->get(FeedRequestHandler::class);
		} catch (\Throwable) {
			return null;
		}

		if ($handler instanceof FeedRequestHandler === false) {
			return null;
		}

		return $handler;

	}//end feedRequestHandler()

	/**
	 * The consumer a feed request comes from: the one the endpoint's
	 * authentication rule resolved, else the one its consumer key or token names.
	 *
	 * @param IRequest $request The request.
	 *
	 * @return ObjectEntity|JSONResponse|null The consumer, null when the request names none, or the 401.
	 *
	 * @spec openspec/specs/declared-data-feeds/spec.md#requirement-a-consumer-reads-only-the-scope-it-is-bound-to-req-ddf-003
	 */
	private function feedConsumer(IRequest $request): ObjectEntity|JSONResponse|null {
		$consumer = $this->authorizationService->getResolvedConsumer();
		if ($consumer !== null) {
			return $consumer;
		}

		$header = trim($request->getHeader('Authorization'));
		if ($header === '') {
			return null;
		}

		try {
			if (str_starts_with($header, 'Bearer ') === true && substr_count($header, '.') === 2) {
				$this->authorizationService->authorizeJwt(authorization: $header);
			} else {
				$this->authorizationService->authorizeApiKey(header: $header, keys: []);
			}
		} catch (AuthenticationException $exception) {
			return $this->unauthenticated(exception: $exception);
		}

		return $this->authorizationService->getResolvedConsumer();
	}//end feedConsumer()

	/**
	 * The query parameters of a feed request, without the router's own.
	 *
	 * @param IRequest $request The request.
	 *
	 * @return array<string, mixed> The parameters.
	 */
	private function feedQuery(IRequest $request): array {
		$query = [];
		foreach ($request->getParams() as $name => $value) {
			if (is_string($name) === true && str_starts_with($name, '_') === false) {
				$query[$name] = $value;
			}
		}

		return $query;
	}//end feedQuery()

	/**
	 * The feed's absolute URL without its query, for the next link.
	 *
	 * @param IRequest $request The request.
	 *
	 * @return string The URL.
	 */
	private function feedBaseUrl(IRequest $request): string {
		$path = (string)strtok($request->getRequestUri(), '?');

		return $request->getServerProtocol() . '://' . $request->getServerHost() . $path;
	}//end feedBaseUrl()

	/**
	 * Check the request body against the endpoint's request message schema
	 * (REQ-MSV-002).
	 *
	 * @param array $endpointData The endpoint configuration.
	 * @param array $context      The request method and path, for the finding.
	 *
	 * @return JSONResponse|array The refusal in mode refuse, else the findings to record (empty when the body passes or no check is configured).
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	private function requestMessageFindings(array $endpointData, array $context): JSONResponse|array {
		$requestCheck = $this->validateMessage(
			endpointData: $endpointData,
			direction: EndpointMessageGate::REQUEST,
			body: $this->getRawContent(),
			context: $context
		);
		if ($requestCheck instanceof JSONResponse === true) {
			return $requestCheck;
		}

		if ($requestCheck === null) {
			return [];
		}

		return [$requestCheck];

	}//end requestMessageFindings()

	/**
	 * The data envelope the endpoint rules read: the original request's
	 * parameters (with the endpoint's path parameters merged over them),
	 * headers, path and method, the current date, and a body that carries the
	 * same request parts under `_`-prefixed keys next to the parameters.
	 *
	 * @param FlowToken $flowToken      The flow token holding the original request.
	 * @param array     $pathParameters The endpoint's named path segments resolved from the path.
	 *
	 * @return array The rule data envelope.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function ruleData(FlowToken $flowToken, array $pathParameters): array {
		$requestOriginal = $flowToken->getRequestOriginal();
		$currentDate = (new DateTime())->format('c');

		// The request parts sit twice: mapping rules read them in the body,
		// other rules read them at the top level.
		return [
			'utility' => [
				'currentDate' => $currentDate,
			],
			'parameters' => array_merge($requestOriginal['parameters'], $pathParameters),
			'headers' => $requestOriginal['headers'],
			'path' => $requestOriginal['path'],
			'method' => $requestOriginal['method'],
			'body' => array_merge(
				[
					'_utility' => [
						'currentDate' => $currentDate,
					],
					'_parameters' => $requestOriginal['parameters'],
					'_headers' => $requestOriginal['headers'],
					'_path' => $requestOriginal['path'],
					'_method' => $requestOriginal['method'],
				],
				$requestOriginal['parameters']
			),
		];

	}//end ruleData()

	/**
	 * Log a request that threw, close its trace as failed and answer without
	 * internals.
	 *
	 * The endpoint route is @PublicPage, so unauthenticated callers must not
	 * see the stack trace, file paths or class names; the full exception is
	 * logged server-side for support lookup.
	 *
	 * A failure here is the server's (a misconfigured endpoint, a rule or
	 * backend that threw), never the caller's, so it answers 500 like the
	 * resume and replay entry points do (rule-pipeline REQ-RULE-001).
	 *
	 * @param Exception             $exception The exception the request threw.
	 * @param ExecutionTraceContext $trace     The request's execution trace.
	 * @param IRequest|null         $request   The request, for the problem instance.
	 *
	 * @return JSONResponse A 500 problem document with a generic error.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	private function failedRequest(Exception $exception, ExecutionTraceContext $trace, ?IRequest $request=null): JSONResponse {
		$this->logger->error('Error handling endpoint request: ' . $exception->getMessage(), ['exception' => $exception]);

		$this->finalizeTrace(
			trace: $trace,
			response: null,
			error: ['message' => $exception->getMessage(), 'ruleType' => null, 'ruleName' => null]
		);

		return $this->internalProblem(detail: 'Internal server error', request: $request);

	}//end failedRequest()

	/**
	 * Persist the assembled `ExecutionTraceContext` for one completed
	 * execution (execution-trace REQ-004): status is derived from the final
	 * `Response` (or from `$error` on an uncaught exception, per
	 * `rule-pipeline` REQ-RULE-001's HTTP 500 path). Best-effort — a
	 * persistence failure MUST NOT fail the endpoint response it is
	 * observing.
	 *
	 * @param ExecutionTraceContext|null $trace The context to persist; a no-op when null (`executionTraceService`
	 *                                          unavailable, e.g. legacy test instantiation without it).
	 * @param Response|null $response The final response, when the execution completed without throwing.
	 * @param array|null $error The terminal error {message, ruleType, ruleName}, when set via the
	 *                          uncaught-exception path.
	 * @param boolean $resume Whether this finalizes an approval-resume continuation (design.md
	 *                        Decision 2) — updates the SAME trace instead of creating a new one.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/execution-trace/spec.md#requirement-trace-persistence-as-one-execution-trace-object-per-execution-req-004
	 */
	private function finalizeTrace(?ExecutionTraceContext $trace, ?Response $response, ?array $error = null, bool $resume = false): void {
		if ($trace === null || $this->executionTraceService === null) {
			return;
		}

		$error ??= $this->failedRuleError(trace: $trace, response: $response);
		$status   = $this->traceStatus(response: $response, error: $error);

		try {
			// A finished trace is written by a background job (integriq#5842).
			$ending = new TraceEnding(status: $status, error: $error, kind: TraceEnding::kindOf(resume: $resume));
			$this->executionTraceService->persistLater(trace: $trace, ending: $ending);
		} catch (\Throwable $exception) {
			$context = ['traceId' => $trace->getTraceId(), 'exception' => $exception->getMessage()];
			$this->logger->warning('EndpointService: failed to persist execution_trace.', $context);
		}

	}//end finalizeTrace()

	/**
	 * The error of the rule that ended a request with a 5xx, read from its `error` step.
	 *
	 * A throwing rule is caught in the pipeline, which answers the 500 itself, so
	 * no exception reaches finalizeTrace(). The rule's `error` step holds the same
	 * endpoint, rule, rule type and message the log line names (execution-trace
	 * REQ-004, rule-pipeline REQ-RULE-001).
	 *
	 * @param ExecutionTraceContext $trace    The trace of the request.
	 * @param Response|null         $response The final response.
	 *
	 * @return array{message: string, ruleType: string|null, ruleName: string|null, endpoint: string|null}|null
	 *
	 * @spec openspec/specs/execution-trace/spec.md#scenario-an-uncaught-rule-exception-still-produces-a-completed-trace
	 */
	private function failedRuleError(ExecutionTraceContext $trace, ?Response $response): ?array {
		if ($response === null || $response->getStatus() < 500) {
			return null;
		}

		foreach (array_reverse($trace->getSteps()) as $step) {
			$error = self::ruleStepError(step: $step);
			if ($error !== null) {
				return $error;
			}
		}

		return null;
	}//end failedRuleError()

	/**
	 * The error object of a failed rule's `error` step, or null for any other step.
	 *
	 * @param array<string, mixed> $step One trace step.
	 *
	 * @return array{message: string, ruleType: string|null, ruleName: string|null, endpoint: string|null}|null
	 *
	 * @spec openspec/specs/execution-trace/spec.md#scenario-an-uncaught-rule-exception-still-produces-a-completed-trace
	 */
	private static function ruleStepError(array $step): ?array {
		$output = ($step['output'] ?? []);
		if (($step['type'] ?? '') !== 'rule' || ($step['status'] ?? '') !== 'error' || isset($output['message']) === false) {
			return null;
		}

		return [
			'message' => (string) $output['message'],
			'ruleType' => ($output['ruleType'] ?? null),
			'ruleName' => ($output['rule'] ?? null),
			'endpoint' => ($output['endpoint'] ?? null),
		];
	}//end ruleStepError()

	/**
	 * Maps the outcome of an execution to the status stored on its trace.
	 *
	 * @param Response|null $response The final response, when the execution completed without throwing.
	 * @param array|null $error The terminal error, when set via the uncaught-exception path.
	 *
	 * @return string One of failed, running, success or short_circuited.
	 */
	private function traceStatus(?Response $response, ?array $error): string {
		if ($error !== null) {
			return 'failed';
		}

		if ($response === null) {
			return 'short_circuited';
		}

		$statusCode = $response->getStatus();
		if ($statusCode === 202) {
			return 'running';
		}

		if ($statusCode >= 200 && $statusCode < 300) {
			return 'success';
		}

		if ($statusCode >= 400) {
			return 'failed';
		}

		return 'short_circuited';
	}//end traceStatus()

	/**
	 * Continue an endpoint request after the `before`-phase rule pipeline
	 * has run (or been resumed past a suspended `approval` rule):
	 * short-circuit on an `error`-style rule result, enforce the inbound
	 * rate limit, then dispatch to the schema/target write or source proxy
	 * exactly as the tail of `doHandleRequest()` always has. Shared by
	 * `doHandleRequest()` (the original request) and `resumeFromApproval()`
	 * (the approver's own request) so suspension/resume needs no separate
	 * dispatch implementation (rule-pipeline REQ-RULE-008 Notes).
	 *
	 * @param ObjectEntity $endpoint The endpoint configuration.
	 * @param IRequest $request The current request (approver's own request on resume).
	 * @param string $path The endpoint sub-path.
	 * @param FlowToken $flowToken The (possibly rehydrated) FlowToken.
	 * @param RuleOutcome $outcome The before-phase rule result, rate-limit flag, trace, dry-run flag and
	 *                            record-mode findings (execution-trace REQ-001, rule-pipeline REQ-RULE-011,
	 *                            REQ-MSV-002); enforceRateLimit is false on resume, since the original
	 *                            request already passed it before suspending.
	 *
	 * @return Response
	 *
	 * @throws Exception When endpoint configuration is invalid.
	 *
	 * @spec openspec/specs/approval-workflow/spec.md#requirement-resume-on-approval-req-003
	 * @spec openspec/specs/rule-pipeline/spec.md#requirement-trace-step-emission-during-rule-pipeline-execution-req-rule-010
	 */
	private function dispatchAfterBeforeRules(
		ObjectEntity $endpoint,
		IRequest $request,
		string $path,
		FlowToken $flowToken,
		RuleOutcome $outcome,
	): Response {
		$targetType = ($endpoint->getObject()['targetType'] ?? '');

		$early = $this->answerBeforeTarget(
			endpoint: $endpoint,
			request: $request,
			ruleResult: $outcome->ruleResult,
			enforceRateLimit: $outcome->enforceRateLimit
		);
		if ($early !== null) {
			return $early;
		}

		// Update request data with rule processing results.
		$flowToken = $this->updateRequestWithRuleData(flowToken: $flowToken, ruleData: $outcome->ruleResult);
		$this->recordFindingsWithoutCallLog(endpoint: $endpoint, targetType: $targetType, findings: $outcome->validationFindings);

		if ($targetType === 'register/schema') {
			return $this->dispatchSchemaTarget(incoming: [$endpoint, $request, $path], flowToken: $flowToken, outcome: $outcome);
		}

		return $this->dispatchOtherTarget(incoming: [$endpoint, $request, $path], targetType: $targetType, outcome: $outcome);
	}//end dispatchAfterBeforeRules()

	/**
	 * A register schema target makes no call log: record mode's findings go to the server log (REQ-MSV-002).
	 *
	 * @param ObjectEntity $endpoint   The endpoint.
	 * @param string       $targetType The endpoint's target type.
	 * @param array        $findings   The request's validation findings.
	 *
	 * @return void
	 */
	private function recordFindingsWithoutCallLog(ObjectEntity $endpoint, string $targetType, array $findings): void {
		if ($findings !== [] && $this->isSourceTarget(targetType: $targetType) === false) {
			$this->messageGate?->record(callLog: null, findings: $findings, endpoint: (string)$endpoint->getUuid());
		}

	}//end recordFindingsWithoutCallLog()

	/**
	 * Handle CRUD operations on a register schema target via ObjectService.
	 *
	 * @param array       $incoming  The endpoint, the current request and the endpoint sub-path.
	 * @param FlowToken   $flowToken The flow token with the rule data applied.
	 * @param RuleOutcome $outcome   The before-phase rule result, trace and dry-run flag.
	 *
	 * @return Response
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#requirement-trace-step-emission-during-rule-pipeline-execution-req-rule-010
	 */
	private function dispatchSchemaTarget(array $incoming, FlowToken $flowToken, RuleOutcome $outcome): Response {
		[$endpoint, $request, $path] = $incoming;
		$result = $this->handleSchemaRequest(endpoint: $endpoint, flowToken: $flowToken, path: $path);

		$run = new EndpointRuleDispatch();
		$run->endpoint = $endpoint;
		$run->endpointData = $endpoint->getObject();
		$run->request = $request;
		$run->timing = 'after';
		$run->flowToken = $flowToken;
		$run->trace = $outcome->trace;
		$run->dryRun = $outcome->dryRun;

		return $this->answerSchemaRequest(run: $run, result: $result);

	}//end dispatchSchemaTarget()

	/**
	 * Relay the request to an MCP tool server or a source, answer a flow-only webhook, or refuse an unconfigured endpoint.
	 *
	 * @param array       $incoming   The endpoint, the current request and the endpoint sub-path.
	 * @param string      $targetType The endpoint's target type.
	 * @param RuleOutcome $outcome    The before-phase rule result, trace and record-mode findings.
	 *
	 * @return Response
	 *
	 * @throws Exception When endpoint configuration is invalid.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#requirement-trace-step-emission-during-rule-pipeline-execution-req-rule-010
	 */
	private function dispatchOtherTarget(array $incoming, string $targetType, RuleOutcome $outcome): Response {
		[$endpoint, $request, $path] = $incoming;

		if ($targetType === McpProxyHandler::TARGET_TYPE) {
			// An outside MCP tool server, relayed as streamable HTTP (gateway-mcp-proxy REQ-MCPX-001).
			return $this->handleMcpRequest(endpoint: $endpoint, request: $request, path: $path);
		}

		if ($this->isSourceTarget(targetType: $targetType) === true) {
			// Proxy request to source via CallService. An `a2a` target is a
			// source holding an A2A agent, proxied the same way; its agent
			// card is answered pointing at the gateway (REQ-A2A-001).
			return $this->handleSourceRequest(
				endpoint: $endpoint,
				request: $request,
				path: $path,
				trace: $outcome->trace,
				validationFindings: $outcome->validationFindings
			);
		}

		// A webhook that only starts a flow: the flow rule ran, so its run is the answer.
		if ($targetType === '' && $this->flowRuleRan === true) {
			return new JSONResponse(data: ['status' => 'completed'], statusCode: Http::STATUS_OK);
		}

		// Invalid endpoint configuration.
		throw new Exception('Endpoint must specify either a schema or source connection');

	}//end dispatchOtherTarget()

	/**
	 * The answer a request gets before its target is called: a rule's error, a
	 * declared feed's answer, or a consumer-limit refusal; null to go on.
	 *
	 * @param ObjectEntity   $endpoint         The endpoint.
	 * @param IRequest       $request          The inbound request.
	 * @param array|Response $ruleResult       What the before-rules produced.
	 * @param bool           $enforceRateLimit Whether consumer limits are enforced on this call.
	 *
	 * @return Response|null
	 */
	private function answerBeforeTarget(ObjectEntity $endpoint, IRequest $request, array|Response $ruleResult, bool $enforceRateLimit): ?Response {
		if ($ruleResult instanceof JSONResponse === true) {
			return $this->transformError(result: $ruleResult, request: $request);
		}

		if (($endpoint->getObject()['targetType'] ?? '') === FeedDeclarationService::TARGET_TYPE) {
			return $this->handleFeedRequest(endpoint: $endpoint, request: $request, enforceRateLimit: $enforceRateLimit);
		}

		if ($enforceRateLimit === false) {
			return null;
		}

		return $this->enforceConsumerLimits(request: $request, endpoint: $endpoint);

	}//end answerBeforeTarget()

	/**
	 * Whether a target type proxies to a source: `api`, or `a2a` for a
	 * source holding an A2A agent.
	 *
	 * @param string $targetType The endpoint's target type.
	 *
	 * @return bool True when the endpoint proxies to a source.
	 *
	 * @spec openspec/changes/archive/2026-11-17-gateway-a2a-agent-card/specs/endpoint-runtime/spec.md#requirement-an-a2a-agents-card-points-at-the-gateway-req-a2a-001
	 * @spec openspec/changes/archive/2026-11-30-gateway-graphql-and-streaming-protocols/specs/endpoint-runtime/spec.md#requirement-a-graphql-api-is-proxied-with-operation-aware-policies-req-gqlp-001
	 */
	private function isSourceTarget(string $targetType): bool {
		return in_array($targetType, ['api', A2aAgentCardRewriter::TARGET_TYPE, GraphqlProxyHandler::TARGET_TYPE], true);
	}//end isSourceTarget()

	/**
	 * Apply the inbound consumer source scope and then the inbound rate limit.
	 *
	 * Runs after authentication resolved a consumer (the `before` rules passed)
	 * and before the endpoint target is dispatched. The scope check comes first,
	 * so a caller outside the allowlist gets 403 rather than spending (and
	 * being told about) the consumer's rate-limit budget.
	 *
	 * @param IRequest     $request  The incoming request.
	 * @param ObjectEntity $endpoint The dispatched endpoint.
	 *
	 * @return JSONResponse|null The 403 or 429 refusal, or null when the request may proceed.
	 *
	 * @spec openspec/specs/consumer-management/spec.md#requirement-consumer-source-scope-enforcement-req-con-scope-001
	 * @spec openspec/specs/consumer-management/spec.md — Requirement: Inbound rate-limit enforcement after authentication (REQ-CON-RL-002)
	 */
	private function enforceConsumerLimits(IRequest $request, ObjectEntity $endpoint): ?JSONResponse {
		return ($this->enforceConsumerScope(request: $request) ?? $this->enforceInboundRateLimit(request: $request, endpoint: $endpoint));
	}//end enforceConsumerLimits()

	/**
	 * Run the `after` rules on a schema target's answer and build the response.
	 *
	 * A 2xx response from the `after` rules is the answer; any other rule
	 * response, or a write that did not answer 200 or 201, is turned into an
	 * error. Otherwise the endpoint's output mapping reshapes the body last, so
	 * every `after` rule sees the register's own shape and the consumer sees
	 * the mapped one (gateway-endpoint-transform-and-plugins D1).
	 *
	 * @param EndpointRuleDispatch $run    The `after` rule run: endpoint, request, flow token, trace and dry-run flag.
	 * @param JSONResponse         $result The schema target's answer.
	 *
	 * @return Response
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 * @spec openspec/specs/endpoint-runtime/spec.md#requirement-an-endpoints-output-mapping-reshapes-its-answer-req-gtp-001
	 */
	private function answerSchemaRequest(EndpointRuleDispatch $run, JSONResponse $result): Response {
		$afterRun = EndpointRuleDispatch::forRun(endpoint: $run->endpoint, request: $run->request, timing: 'after');
		$afterRun->objectId = $result->getData()['id'] ?? null;
		$afterRun->flowToken = $run->flowToken;
		$afterRun->trace = $run->trace;
		$afterRun->dryRun = $run->dryRun;
		$ruleResult = $this->processRules(context: $afterRun, data: $this->afterRuleData(flowToken: $run->flowToken));

		if ($ruleResult instanceof Response === true && $ruleResult->getStatus() >= 200 && $ruleResult->getStatus() < 300) {
			return $ruleResult;
		}

		if ($ruleResult instanceof JSONResponse === true) {
			return $this->transformError(result: $ruleResult, request: $run->request);
		}

		if ($result->getStatus() !== 200 && $result->getStatus() !== 201) {
			return $this->transformError(result: $result, request: $run->request);
		}

		$statusCode = $this->schemaAnswerStatus(run: $run);
		$answerBody = $this->applyOutputMapping(endpointData: $run->endpointData, body: $ruleResult['body']);

		return new JSONResponse(data: $answerBody, statusCode: $statusCode, headers: $ruleResult['headers'] ?? []);
	}//end answerSchemaRequest()

	/**
	 * The data the `after` rules of a schema target start from.
	 *
	 * @param FlowToken $flowToken The flow token, holding the amended request and the target's answer.
	 *
	 * @return array The utility values, the request's parameters, headers, path and method, and the answer's headers and body.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function afterRuleData(FlowToken $flowToken): array {
		return [
			'utility' => [
				'currentDate' => (new DateTime())->format('c'),
			],
			'parameters' => $flowToken->getRequestAmended()['parameters'],
			'requestHeaders' => $flowToken->getRequestAmended()['headers'],
			'headers' => $flowToken->getResponseAmended()['headers'],
			'path' => $flowToken->getRequestAmended()['path'],
			'method' => $flowToken->getRequestAmended()['method'],
			'body' => $flowToken->getResponseOriginal()['data'],
		];
	}//end afterRuleData()

	/**
	 * The status code of a schema target's answer: 201 for POST, 204 for DELETE,
	 * 200 otherwise, unless the endpoint configures a `defaultStatusCode`.
	 *
	 * @param EndpointRuleDispatch $run The `after` rule run, with the endpoint data and the flow token.
	 *
	 * @return mixed The status code.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	private function schemaAnswerStatus(EndpointRuleDispatch $run): mixed {
		$configurations = ($run->endpointData['configurations'] ?? []);
		if (isset($configurations['defaultStatusCode']) === true) {
			return $configurations['defaultStatusCode'];
		}

		return match ($run->flowToken->getRequestAmended()['method']) {
			'POST' => Http::STATUS_CREATED,
			'DELETE' => Http::STATUS_NO_CONTENT,
			default => Http::STATUS_OK,
		};
	}//end schemaAnswerStatus()

	/**
	 * Apply an endpoint's `outputMapping` to the answer body.
	 *
	 * A single object is mapped as a whole. A list answer (a `results` array)
	 * has each item mapped and keeps its other keys, the pagination envelope.
	 * No mapping, or a body that is not an array (an empty DELETE answer), is
	 * returned unchanged.
	 *
	 * @param array $endpointData The endpoint object.
	 * @param mixed $body The body the `after` rules produced.
	 *
	 * @return mixed The body the consumer receives.
	 *
	 * @throws DoesNotExistException When the named mapping does not exist.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md#requirement-an-endpoints-output-mapping-reshapes-its-answer-req-gtp-001
	 */
	private function applyOutputMapping(array $endpointData, mixed $body): mixed {
		$mappingId = (string)($endpointData['outputMapping'] ?? '');
		if ($mappingId === '' || is_array($body) === false) {
			return $body;
		}

		$mapping = $this->mappingService->getMapping(mappingId: $mappingId);

		if (isset($body['results']) === true && is_array($body['results']) === true) {
			foreach ($body['results'] as $index => $item) {
				if (is_array($item) === true) {
					$body['results'][$index] = $this->mappingService->executeMapping(mapping: $mapping, input: $item);
				}
			}

			return $body;
		}

		return $this->mappingService->executeMapping(mapping: $mapping, input: $body);
	}//end applyOutputMapping()

	/**
	 * Resume an endpoint rule-pipeline run suspended by an `approval` rule,
	 * inside the approving user's own HTTP request (design.md Decision 3):
	 * continue the `before`-phase pipeline starting with the first rule
	 * whose `order` is strictly greater than `resumeAfterOrder`, then — once
	 * the resumed before-phase rules complete without a further
	 * short-circuit — dispatch exactly as an unsuspended request would
	 * (schema/target write, then `after`-phase rules).
	 *
	 * The inbound rate limit is NOT re-applied here: the original caller
	 * already passed it before the run suspended, and this request belongs
	 * to the approver, not a new inbound API consumer.
	 *
	 * @param ObjectEntity $endpoint The suspended endpoint.
	 * @param IRequest $request The approver's own request.
	 * @param FlowToken $flowToken The FlowToken rehydrated from the approval_request snapshot.
	 * @param integer $resumeAfterOrder The approval rule's `order` — resume continues strictly after
	 *                                  it.
	 * @param string $path The endpoint sub-path recorded at suspension time.
	 * @param ExecutionTraceContext|null $trace The execution trace context rehydrated from the
	 *                                          approval_request snapshot
	 *                                          (`ApprovalService::rehydrateTraceContext()`),
	 *                                          pre-loaded with the original `traceId` and
	 *                                          `before`-phase steps — null when the
	 *                                          suspended run was untraced. When non-null, the
	 *                                          resumed `after`-phase steps are appended to the
	 *                                          SAME trace and `execution_trace` is UPDATED
	 *                                          (not created), per design.md Decision 2.
	 *
	 * @return Response The resumed pipeline's final result; an error is a problem document.
	 *
	 * @spec openspec/specs/approval-workflow/spec.md#requirement-resume-on-approval-req-003
	 * @spec openspec/specs/execution-trace/spec.md#requirement-trace-persistence-as-one-execution-trace-object-per-execution-req-004
	 * @spec openspec/changes/archive/2026-11-25-gateway-response-cache-and-problem-errors/specs/endpoint-runtime/spec.md#requirement-every-gateway-error-is-a-problem-document-req-rcpe-002
	 */
	public function resumeFromApproval(
		ObjectEntity $endpoint,
		IRequest $request,
		FlowToken $flowToken,
		int $resumeAfterOrder,
		string $path,
		?ExecutionTraceContext $trace = null,
	): Response {
		try {
			$ruleResult = $this->resumeRuleResult(incoming: [$endpoint, $request, $flowToken], resume: [$resumeAfterOrder, $path, $trace]);

			$response = $this->dispatchAfterBeforeRules(
				endpoint: $endpoint,
				request: $request,
				path: $path,
				flowToken: $flowToken,
				outcome: new RuleOutcome(ruleResult: $ruleResult, enforceRateLimit: false, trace: $trace)
			);

			$this->finalizeTrace(trace: $trace, response: $response, resume: true);

			return $this->asProblem(response: $response, request: $request);
		} catch (Exception $e) {
			return $this->failResume(exception: $e, request: $request, trace: $trace);
		}

	}//end resumeFromApproval()

	/**
	 * Run the before-phase rules strictly after the approval rule, over the request the suspended run amended.
	 *
	 * @param array $incoming The suspended endpoint, the approver's own request and the rehydrated FlowToken.
	 * @param array $resume   The approval rule's `order`, the sub-path recorded at suspension and the rehydrated trace (or null).
	 *
	 * @return array|Response What the rules made of the data.
	 *
	 * @spec openspec/specs/approval-workflow/spec.md#requirement-resume-on-approval-req-003
	 */
	private function resumeRuleResult(array $incoming, array $resume): array|Response {
		[$endpoint, $request, $flowToken] = $incoming;
		[$resumeAfterOrder, $path, $trace] = $resume;
		$amended = $flowToken->getRequestAmended();

		$rulesRun = EndpointRuleDispatch::forRun(endpoint: $endpoint, request: $request, timing: 'before');
		$rulesRun->flowToken = $flowToken;
		$rulesRun->resumeAfterOrder = $resumeAfterOrder;
		$rulesRun->trace = $trace;

		return $this->processRules(
			context: $rulesRun,
			data: [
				'utility' => ['currentDate' => (new DateTime())->format('c')],
				'parameters' => $amended['parameters'] ?? [],
				'headers' => $amended['headers'] ?? [],
				'path' => $amended['path'] ?? $path,
				'method' => $amended['method'] ?? $request->getMethod(),
				'body' => $amended['parameters'] ?? [],
			]
		);

	}//end resumeRuleResult()

	/**
	 * Log a failed resume, close its trace as failed and answer an internal problem document.
	 *
	 * @param Exception                  $exception The failure.
	 * @param IRequest                   $request   The approver's own request.
	 * @param ExecutionTraceContext|null $trace     The rehydrated trace.
	 *
	 * @return Response
	 */
	private function failResume(Exception $exception, IRequest $request, ?ExecutionTraceContext $trace): Response {
		$this->logger->error(
			'Error resuming endpoint request after approval: ' . $exception->getMessage(),
			['exception' => $exception]
		);

		$this->finalizeTrace(
			trace: $trace,
			response: null,
			error: ['message' => $exception->getMessage(), 'ruleType' => null, 'ruleName' => null],
			resume: true
		);

		return $this->internalProblem(detail: 'Internal server error', request: $request);

	}//end failResume()

	/**
	 * Replay an `endpoint`-entryPoint execution_trace against the same
	 * endpoint, re-running the rule pipeline against the ORIGINAL request
	 * snapshot (`execution-trace` REQ-005/REQ-006, `rule-pipeline`
	 * REQ-RULE-011). Dispatched by `ExecutionTraceService::replay()` — never
	 * called directly from a controller.
	 *
	 * Dry-run (`$dryRun: true`, the default) suppresses write-shaped rule
	 * dispatch via `processRules(dryRun: true)`; a `mapping`/`extend_input`/
	 * `authentication`/`error` rule still executes for real, matching
	 * REQ-005's "best-effort pre-rule envelope" scenario. Note (design.md
	 * Decision 4's rejected-alternative discussion): this is a rule-level
	 * dry-run only — an endpoint whose OWN schema/source target write is not
	 * gated by a rule (e.g. a `register/schema` endpoint with no `save_object`
	 * rule) is NOT suppressed by `$dryRun`; a full transactional dry-run of
	 * the target dispatch itself was explicitly rejected as out of scope for
	 * this change (design.md Decision 4).
	 *
	 * @param ObjectEntity $endpoint The endpoint to replay against.
	 * @param array $requestSnapshot The original request's `FlowToken::getRequestOriginal()` shape
	 *                               (method/headers/parameters/path), read from the stored trace's
	 *                               first `rule` step input.
	 * @param ExecutionTraceContext $trace The NEW trace context this replay populates (already flagged
	 *                                     `isReplay: true`/`replayOf` by the caller).
	 * @param boolean $dryRun Whether to suppress write-shaped rule dispatch. Defaults to true.
	 *
	 * @return Response The replayed pipeline's final result; an error is a problem document.
	 *
	 * @spec openspec/specs/execution-trace/spec.md#requirement-dry-run-replay-performs-no-writes-req-005
	 * @spec openspec/specs/execution-trace/spec.md#requirement-forced-replay-reuses-the-original-entry-point-s-real-dispatch-path-req-006
	 * @spec openspec/changes/archive/2026-11-25-gateway-response-cache-and-problem-errors/specs/endpoint-runtime/spec.md#requirement-every-gateway-error-is-a-problem-document-req-rcpe-002
	 */
	public function replay(ObjectEntity $endpoint, array $requestSnapshot, ExecutionTraceContext $trace, bool $dryRun = true): Response {
		try {
			$syntheticRequest = $this->buildSyntheticRequest(parameters: ($requestSnapshot['parameters'] ?? []));
			$path = (string)($requestSnapshot['path'] ?? '');
			$flowToken = new FlowToken(requestOriginal: $requestSnapshot, path: $path);

			$data = [
				'utility' => [
					'currentDate' => (new DateTime())->format('c'),
				],
				'parameters' => ($requestSnapshot['parameters'] ?? []),
				'headers' => ($requestSnapshot['headers'] ?? []),
				'path' => $path,
				'method' => ($requestSnapshot['method'] ?? 'GET'),
				'body' => ($requestSnapshot['parameters'] ?? []),
			];

			$rulesRun = EndpointRuleDispatch::forRun(endpoint: $endpoint, request: $syntheticRequest, timing: 'before');
			$rulesRun->flowToken = $flowToken;
			$rulesRun->trace = $trace;
			$rulesRun->dryRun = $dryRun;
			$ruleResult = $this->processRules(context: $rulesRun, data: $data);

			$response = $this->dispatchAfterBeforeRules(
				endpoint: $endpoint,
				request: $syntheticRequest,
				path: $path,
				flowToken: $flowToken,
				outcome: new RuleOutcome(ruleResult: $ruleResult, enforceRateLimit: false, trace: $trace, dryRun: $dryRun)
			);

			return $this->asProblem(response: $response, request: $syntheticRequest);
		} catch (Exception $e) {
			$this->logger->error(
				'Error replaying endpoint execution_trace: ' . $e->getMessage(),
				['exception' => $e]
			);
			return $this->internalProblem(detail: 'Internal server error', request: null);
		}//end try

	}//end replay()

	/**
	 * Enforce the resolved consumer's inbound rate limit and quota.
	 *
	 * When the dispatched endpoint belongs to an `api_product`, this first
	 * resolves the caller's `active` `api_product_subscription` to that
	 * product and — when found — enforces the SUBSCRIPTION'S tier
	 * `rateLimit`/`quota` instead of the consumer's own, keyed separately
	 * so tier counters can never share a bucket with the consumer's plain
	 * per-endpoint counters (`REQ-APG-005`, `consumer-management`
	 * `REQ-CON-SUB-002`, design.md Decision 5). A product-attached endpoint
	 * whose caller has no `active` subscription is rejected outright with
	 * HTTP 403 — "subscribe" is opt-in access, not a silent fallback to the
	 * consumer's own limit (`REQ-APG-004`, design.md Decision 2). This is a
	 * deliberate reconciliation of two design.md passages that read as
	 * contradictory in isolation (Decision 5's "no active subscription ->
	 * behaviour is byte-for-byte unchanged" vs. Decision 2's explicit 403):
	 * the concrete Given/When/Then scenarios under REQ-APG-004 and the
	 * dedicated test-plan.md TC-10 are unambiguous that "no active
	 * subscription to a PRODUCT endpoint" blocks with 403; "byte-for-byte
	 * unchanged" is read as covering only the "endpoint is not part of any
	 * product" case and the edge case where an active subscription's tier
	 * no longer resolves to a policy (e.g. the tier was later removed from
	 * the product) — both of which fall through to the same
	 * Consumer-level path below, untouched.
	 *
	 * Keys the plain (non-product) limiter on the resolved consumer's uuid,
	 * or — when the consumer authenticates anonymously (`authorizationType:
	 * none`) — on the client IP so distinct anonymous callers get separate
	 * buckets. When no consumer was resolved (apikey/basic/oauth
	 * authenticate a Nextcloud user, or the endpoint has no authentication
	 * rule), there is no per-consumer limit and this returns null
	 * (unlimited) — unchanged from before this change, and deliberately not
	 * extended to the product-403 gate: a product-attached endpoint that
	 * resolves no consumer identity at all has no scenario coverage in this
	 * change's spec deltas, so its behaviour is left exactly as before
	 * (design.md Risks / "no regression" default).
	 *
	 * @param IRequest $request The incoming request.
	 * @param ObjectEntity $endpoint The dispatched endpoint (used to resolve its api_product, if any).
	 *
	 * @return JSONResponse|null A 429/403 response when blocked, or null when the request may proceed.
	 *
	 * @spec openspec/specs/consumer-management/spec.md — Requirement: Inbound rate-limit enforcement after authentication (REQ-CON-RL-002)
	 * @spec openspec/specs/api-product-gateway/spec.md#requirement-per-tier-rate-limit-enforcement-extends-the-inbound-rate-limiter-req-apg-005
	 * @spec openspec/specs/api-product-gateway/spec.md#requirement-subscription-approval-gate-reuses-the-hitl-approvalservice-req-apg-004
	 * @spec openspec/specs/consumer-management/spec.md#requirement-per-product-tier-policy-takes-precedence-over-the-consumer-level-rate-limit-req-con-sub-002
	 * @spec openspec/specs/api-product-gateway/spec.md#requirement-a-subscription-can-end-on-a-date-req-devp-005
	 * @spec openspec/specs/api-product-gateway/spec.md#requirement-subscribers-are-told-when-a-product-they-use-changes-req-devp-004
	 */
	private function enforceInboundRateLimit(IRequest $request, ObjectEntity $endpoint): ?JSONResponse {
		$consumer = $this->authorizationService->getResolvedConsumer();
		if ($consumer === null) {
			// No per-consumer identity resolved: only the endpoint's own
			// anonymous ceiling, when it declares one, applies (REQ-EP-013).
			return $this->enforceAnonymousRateLimit(request: $request, endpoint: $endpoint);
		}

		$consumerData = $consumer->getObject();
		$consumerKey = (string)($consumer->getUuid() ?? ($consumerData['uuid'] ?? 'unknown'));

		$product = $this->resolveProductForEndpoint(endpoint: $endpoint);
		if ($product !== null) {
			$decision = $this->enforceProductRateLimit(product: $product, consumer: $consumer, consumerKey: $consumerKey);
			if ($decision !== null) {
				return $decision['response'];
			}
		}//end if

		// Fallback: the endpoint is not part of any api_product, or an
		// active subscription exists but its tier no longer resolves to a
		// policy — today's Consumer-level rateLimit/quota (REQ-CON-RL-002),
		// unchanged.
		$authType = ($consumerData['authorizationType'] ?? '');
		if ($authType === 'none' || $authType === '') {
			$key = 'ip:' . $request->getRemoteAddress();
		} else {
			$key = 'consumer:' . $consumerKey;
		}

		return $this->applyRateLimitDecision(
			key: $key,
			rateLimit: ($consumerData['rateLimit'] ?? null),
			quota: ($consumerData['quota'] ?? null),
			consumer: $consumer
		);

	}//end enforceInboundRateLimit()

	/**
	 * Refuse access to a retired product or an absent or ended subscription.
	 *
	 * @param ObjectEntity $product The api_product the endpoint belongs to.
	 * @param string $consumerKey The consumer identity key.
	 *
	 * @return array{refusal: JSONResponse|null, subscription: mixed} The refusal, or the active subscription.
	 */
	private function resolveProductAccess(ObjectEntity $product, string $consumerKey): array {
		if ($this->productPolicy()->isRetired(product: $product) === true) {
			// REQ-DEVP-004: a retired product is gone for its subscribers.
			return $this->productRefusal(response: new JSONResponse(
				[
					'error' => 'product_retired',
					'message' => 'This API product is retired: ' . (string)($product->getObject()['name'] ?? $product->getUuid()),
				],
				Http::STATUS_GONE
			));
		}

		$subscription = $this->productPolicy()->resolveActiveSubscription(
			consumerUuid: $consumerKey,
			productUuid: (string)$product->getUuid()
		);

		if ($subscription === null) {
			// REQ-APG-004 / design.md Decision 2: pending/rejected/revoked
			// (or entirely absent) subscription blocks access outright.
			return $this->productRefusal(response: new JSONResponse(
				[
					'error' => 'subscription_required',
					'message' => 'No active subscription to this API product',
				],
				Http::STATUS_FORBIDDEN
			));
		}

		$endedOn = $this->productPolicy()->expiredOn(subscription: $subscription);
		if ($endedOn !== null) {
			// REQ-DEVP-005: refused from the end date on, before the daily
			// job has marked it expired, naming the date.
			return $this->productRefusal(response: new JSONResponse(
				[
					'error' => 'subscription_expired',
					'message' => 'Your subscription to this API product ended on ' . $endedOn,
					'expiresAt' => $endedOn,
				],
				Http::STATUS_FORBIDDEN
			));
		}

		return ['refusal' => null, 'subscription' => $subscription];
	}//end resolveProductAccess()

	/**
	 * Wrap a refusal response in the product access result shape.
	 *
	 * @param JSONResponse $response The refusal.
	 *
	 * @return array{refusal: JSONResponse, subscription: null} The result.
	 */
	private function productRefusal(JSONResponse $response): array {
		return ['refusal' => $response, 'subscription' => null];
	}//end productRefusal()

	/**
	 * Enforce the product policy on a consumer's request.
	 *
	 * @param ObjectEntity $product The api_product the endpoint belongs to.
	 * @param ObjectEntity $consumer The resolved consumer.
	 * @param string $consumerKey The consumer identity key.
	 *
	 * @return array{response: JSONResponse|null}|null The decision, or null to fall back to the consumer-level limit.
	 */
	private function enforceProductRateLimit(ObjectEntity $product, ObjectEntity $consumer, string $consumerKey): ?array {
		$access = $this->resolveProductAccess(product: $product, consumerKey: $consumerKey);
		if ($access['refusal'] !== null) {
			return ['response' => $access['refusal']];
		}

		$tierPolicy = $this->productPolicy()->resolveTierPolicy(product: $product, subscription: $access['subscription']);
		if ($tierPolicy === null) {
			return null;
		}

		$key = $this->productPolicy()->counterKey(product: $product, consumerUuid: $consumerKey);

		return [
			'response' => $this->applyRateLimitDecision(
				key: $key,
				rateLimit: $tierPolicy['rateLimit'],
				quota: $tierPolicy['quota'],
				consumer: $consumer
			),
		];
	}//end enforceProductRateLimit()

	/**
	 * Apply an endpoint's `anonymousRateLimit` to a caller no consumer identifies.
	 *
	 * A public endpoint has no authentication rule, so no consumer is resolved
	 * and no consumer limit applies; the router's own ceiling is shared by
	 * every endpoint. An endpoint that declares `anonymousRateLimit`
	 * (`{requestsPerWindow, windowSeconds}`) gets its own ceiling per client
	 * address, as decidiq's `AnonRateLimit(limit: 120, period: 60)` gave the
	 * ORI feed. No declaration keeps today's behaviour: unlimited here.
	 *
	 * @param IRequest     $request  The incoming request.
	 * @param ObjectEntity $endpoint The dispatched endpoint.
	 *
	 * @return JSONResponse|null A 429 response when over the ceiling, null otherwise.
	 *
	 * @spec openspec/changes/archive/2026-11-29-ori-public-serving/specs/endpoint-runtime/spec.md#requirement-a-public-endpoint-may-declare-its-own-anonymous-rate-limit-req-ep-013
	 */
	private function enforceAnonymousRateLimit(IRequest $request, ObjectEntity $endpoint): ?JSONResponse {
		$rateLimit = ($endpoint->getObject()['anonymousRateLimit'] ?? null);
		if (is_array($rateLimit) === false || $rateLimit === []) {
			return null;
		}

		$decision = $this->rateLimitService->enforce(
			consumerKey: 'endpoint:' . (string)$endpoint->getUuid() . ':ip:' . $request->getRemoteAddress(),
			rateLimit: $rateLimit,
			quota: null
		);

		$this->rateLimitHeaders = $decision->toHeaders();
		if ($decision->allowed === true) {
			return null;
		}

		return new JSONResponse(
			[
				'error' => 'rate_limited',
				'message' => 'Too Many Requests',
				'reason' => $decision->reason,
			],
			Http::STATUS_TOO_MANY_REQUESTS,
			$decision->toHeaders()
		);
	}//end enforceAnonymousRateLimit()

	/**
	 * Reject a request whose source falls outside the resolved consumer's allowlist.
	 *
	 * The `consumer` schema advertises `ips` ("Allowed source IP addresses") and
	 * `domains` ("Allowed source domains"); this is the single point that
	 * enforces them. Fails closed — an unlisted source receives HTTP 403.
	 * A consumer with neither list configured is unrestricted, preserving the
	 * behaviour of every consumer that predates this control.
	 *
	 * When no consumer was resolved (rule-inline apiKey / basic / oauth
	 * authenticate a Nextcloud user rather than a consumer) there is no
	 * consumer allowlist to apply and the request proceeds.
	 *
	 * @param IRequest $request The incoming request.
	 *
	 * @return JSONResponse|null A 403 response when the source is not allowed, null otherwise.
	 *
	 * @spec openspec/specs/consumer-management/spec.md#requirement-consumer-source-scope-enforcement-req-con-scope-001
	 */
	private function enforceConsumerScope(IRequest $request): ?JSONResponse {
		$consumer = $this->authorizationService->getResolvedConsumer();
		if ($consumer === null) {
			return null;
		}

		if ($this->consumerScopeService->isAllowed(consumer: $consumer, request: $request) === true) {
			return null;
		}

		return new JSONResponse(
			[
				'error' => 'source_not_allowed',
				'message' => 'Request source is not in this consumer\'s allowed domains or IP addresses',
			],
			Http::STATUS_FORBIDDEN
		);

	}//end enforceConsumerScope()

	/**
	 * Shared rate-limit/quota evaluation tail: unlimited short-circuit,
	 * `InboundRateLimitService::enforce()` call, RateLimit-* header stash,
	 * and 429 response construction. Extracted so both the plain
	 * Consumer-level path and the product-tier path (`REQ-APG-005`) share
	 * one implementation of `InboundRateLimitService::enforce()` unchanged
	 * (design.md Decision 5 — the service itself is never forked).
	 *
	 * @param string $key The cache key to enforce against (already namespaced by the caller).
	 * @param array|null $rateLimit `{requestsPerWindow:int, windowSeconds:int}` or null (unlimited).
	 * @param array|null $quota `{limit:int, period:"hour"|"day"|"month"}` or null (unlimited).
	 * @param ObjectEntity $consumer The resolved consumer, recorded on an over-limit 429 (REQ-CON-RL-004).
	 *
	 * @return JSONResponse|null A 429 response when throttled, or null when the request may proceed.
	 *
	 * @spec openspec/specs/consumer-management/spec.md — Requirement: Inbound rate-limit enforcement after authentication (REQ-CON-RL-002)
	 * @spec openspec/specs/api-product-gateway/spec.md#requirement-per-tier-rate-limit-enforcement-extends-the-inbound-rate-limiter-req-apg-005
	 */
	private function applyRateLimitDecision(string $key, ?array $rateLimit, ?array $quota, ObjectEntity $consumer): ?JSONResponse {
		if (is_array($rateLimit) === false) {
			$rateLimit = null;
		}

		if (is_array($quota) === false) {
			$quota = null;
		}

		if ($rateLimit === null && $quota === null) {
			// Unlimited — backward compatible with every existing consumer.
			return null;
		}

		$decision = $this->rateLimitService->enforce(
			consumerKey: $key,
			rateLimit: $rateLimit,
			quota: $quota
		);

		$this->rateLimitHeaders = $decision->toHeaders();

		if ($decision->allowed === false) {
			$this->recordInboundThrottle(consumer: $consumer, decision: $decision);
			return new JSONResponse(
				[
					'error' => 'rate_limited',
					'message' => 'Too Many Requests',
					'reason' => $decision->reason,
				],
				Http::STATUS_TOO_MANY_REQUESTS,
				$decision->toHeaders()
			);
		}

		return null;
	}//end applyRateLimitDecision()

	/**
	 * Resolve the `api_product` (if any) whose `endpoints` array contains
	 * the given endpoint's uuid.
	 *
	 * The query filters on the `endpoints` list, so only the products that
	 * list the endpoint are read. A backend that refuses the array filter
	 * (OpenRegister on SQLite until openregister#21475 is merged) falls back to reading
	 * up to 500 products, the cap used elsewhere for small admin-curated
	 * collections. Either way the membership is checked again in PHP, so a
	 * backend that ignores the filter still answers correctly. The answer is
	 * kept per endpoint for the current request (`productByEndpoint`, cleared
	 * by resetCallState()).
	 *
	 * When an endpoint's uuid is (unusually) referenced by more than one
	 * `api_product` row, the first match is used — normal usage keeps each
	 * product version's `endpoints` set disjoint from every other version's
	 * (design.md Decision 1), so this is not expected to occur in practice.
	 *
	 * @param ObjectEntity $endpoint The dispatched endpoint.
	 *
	 * @return ObjectEntity|null The grouping api_product, or null when the endpoint belongs to none.
	 *
	 * @spec openspec/specs/api-product-gateway/spec.md#requirement-api-product-groups-endpoints-into-a-named-versioned-bundle-req-apg-001
	 */
	public function resolveProductForEndpoint(ObjectEntity $endpoint): ?ObjectEntity {
		$endpointUuid = (string)$endpoint->getUuid();
		if ($endpointUuid === '') {
			return null;
		}

		if (array_key_exists($endpointUuid, $this->productByEndpoint) === true) {
			return $this->productByEndpoint[$endpointUuid];
		}

		$filters = ['register' => 'integriq', 'schema' => 'api_product'];
		try {
			$matches = $this->findProducts(filters: $filters + ['endpoints' => $endpointUuid]);
		} catch (\Throwable) {
			// Any failure of the filtered query, a refused array filter or not, gets one full read before it is logged.
			try {
				$matches = $this->findProducts(filters: $filters);
			} catch (\Throwable $e) {
				$this->logger->warning('integriq: failed to resolve api_product for endpoint: ' . $e->getMessage());
				return null;
			}
		}

		$product = $this->productListing(matches: $matches, endpointUuid: $endpointUuid);
		$this->productByEndpoint[$endpointUuid] = $product;
		return $product;
	}//end resolveProductForEndpoint()

	/**
	 * Read api_product rows with the given filters, without RBAC or multitenancy.
	 *
	 * @param array<string, mixed> $filters The findAll filters.
	 *
	 * @return mixed What findAll answers.
	 */
	private function findProducts(array $filters): mixed {
		return $this->orObjectService->findAll(
			config: ['filters' => $filters, 'limit' => 500],
			_rbac: false,
			_multitenancy: false
		);
	}//end findProducts()

	/**
	 * The first product in a findAll answer whose `endpoints` list holds the uuid.
	 *
	 * @param mixed  $matches      What findAll answered.
	 * @param string $endpointUuid The endpoint's uuid.
	 *
	 * @return ObjectEntity|null The product, or null when none lists the endpoint.
	 */
	private function productListing(mixed $matches, string $endpointUuid): ?ObjectEntity {
		$results = ($matches['results'] ?? $matches);
		if (is_array($results) === false) {
			return null;
		}

		foreach ($results as $product) {
			if ($this->productLists(product: $product, endpointUuid: $endpointUuid) === true) {
				return $product;
			}
		}

		return null;
	}//end productListing()

	/**
	 * Whether an entry of a findAll() answer is a product whose `endpoints` lists the uuid.
	 *
	 * @param mixed  $product      The entry.
	 * @param string $endpointUuid The endpoint's uuid.
	 *
	 * @return bool True when it is such a product.
	 *
	 * @psalm-assert-if-true ObjectEntity $product
	 */
	private function productLists(mixed $product, string $endpointUuid): bool {
		if (($product instanceof ObjectEntity) === false) {
			return false;
		}

		$endpoints = ($product->getObject()['endpoints'] ?? []);

		return is_array($endpoints) === true && in_array($endpointUuid, $endpoints, true) === true;
	}//end productLists()

	/**
	 * Clears the state one handleRequest() call keeps for its own response.
	 *
	 * @return void
	 */
	private function resetCallState(): void {
		$this->rateLimitHeaders = [];
		$this->deprecationHeaders = [];
		$this->productByEndpoint = [];
		$this->proxiedAnswer = false;
		$this->callerAuthenticated = false;
		$this->flowRuleRan = false;
	}//end resetCallState()

	/**
	 * Build the RFC 8594 `Deprecation`/`Sunset` header pair for a product's
	 * dispatched endpoint, or `[]` when the product is not `deprecated`
	 * (REQ-APG-006/REQ-EP-008).
	 *
	 * @param ObjectEntity $product The endpoint's grouping api_product.
	 *
	 * @return array<string, string>
	 *
	 * @spec openspec/specs/api-product-gateway/spec.md#requirement-deprecated-product-version-carries-sunset-and-deprecation-headers-req-apg-006
	 * @spec openspec/specs/endpoint-runtime/spec.md#requirement-deprecated-product-version-dispatch-attaches-sunset-deprecation-headers-req-ep-008
	 */
	public function buildDeprecationHeaders(ObjectEntity $product): array {
		return $this->productPolicy()->buildDeprecationHeaders(product: $product);
	}//end buildDeprecationHeaders()

	/**
	 * Persist a `direction: inbound` `call_log` row for a request dispatched
	 * through a product-attached endpoint, on every outcome (success or
	 * error) — extends the existing 429-only inbound logging
	 * (`recordInboundThrottle()`, `REQ-CON-RL-004`) to every outcome, but
	 * scoped to product-attached endpoints only (`REQ-EP-009`). Best-effort:
	 * a logging failure never blocks the response.
	 *
	 * @param ObjectEntity $endpoint The dispatched endpoint.
	 * @param ObjectEntity $product The endpoint's grouping api_product.
	 * @param integer $statusCode The final HTTP status code served.
	 * @param float $durationMs Wall-clock duration in milliseconds.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md#requirement-inbound-observability-logging-for-api-product-scoped-endpoints-req-ep-009
	 * @spec openspec/changes/archive/2026-11-17-integriq-tenant-scoping/specs/tenant-scoping/spec.md#requirement-a-user-only-reaches-their-own-organisations-integriq-objects-req-ten-001
	 * @spec openspec/changes/archive/2026-11-24-gateway-usage-per-consumer-and-endpoint/specs/api-product-gateway/spec.md#requirement-product-usage-is-split-per-consumer-and-per-endpoint-req-apgu-001
	 */
	public function recordInboundCallLog(ObjectEntity $endpoint, ObjectEntity $product, int $statusCode, float $durationMs): void {
		try {
			// System write, unscoped: the log carries the endpoint's organisation; an inbound caller has none.
			$this->orObjectService->saveObject(
				object: [
					'statusCode' => $statusCode,
					'statusMessage' => 'Inbound API product request',
					'direction' => 'inbound',
					'product' => (string)$product->getUuid(),
					'endpoint' => (string)$endpoint->getUuid(),
					'responseTime' => (int)round($durationMs),
					'created' => (new DateTime())->format('c'),
				] + $this->consumerField() + $this->organisationSelf(object: $endpoint),
				options: RegisterSave::options(register: 'integriq', schema: 'call_log'),
				// The call_log schema is admin-only (REQ-OCD-012); an inbound caller is not.
				_rbac: false,
				_multitenancy: false
			);
		} catch (\Throwable $e) {
			$this->logger->warning(
				'integriq: failed to record inbound api-product call_log: ' . $e->getMessage()
			);
		}

	}//end recordInboundCallLog()

	/**
	 * The `consumer` field of an inbound call_log row: the uuid of the consumer
	 * the request authenticated as, or nothing when no consumer was resolved
	 * (a public endpoint, an anonymous caller).
	 *
	 * @return array<string, string>
	 *
	 * @spec openspec/changes/archive/2026-11-24-gateway-usage-per-consumer-and-endpoint/specs/api-product-gateway/spec.md#requirement-product-usage-is-split-per-consumer-and-per-endpoint-req-apgu-001
	 */
	private function consumerField(): array {
		$consumer = $this->authorizationService->getResolvedConsumer();
		if ($consumer === null) {
			return [];
		}

		$uuid = (string)($consumer->getUuid() ?? ($consumer->getObject()['uuid'] ?? ''));
		if ($uuid === '') {
			return [];
		}

		return ['consumer' => $uuid];
	}//end consumerField()

	/**
	 * Record an inbound rate-limit/quota 429 on the CallLog observability surface.
	 *
	 * Persists an `inbound`-direction call_log with statusCode 429 so the
	 * `integriq_calls_total{status="429",direction="inbound"}` metric
	 * distinguishes consumer throttling from outbound source backoff
	 * (REQ-CON-RL-004). Best-effort: a logging failure never blocks the 429.
	 *
	 * @param ObjectEntity $consumer The throttled consumer.
	 * @param RateLimitDecision $decision The rejection decision.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/consumer-management/spec.md — Requirement: Rate-limit rejections are observable (REQ-CON-RL-004)
	 * @spec openspec/changes/archive/2026-11-17-integriq-tenant-scoping/specs/tenant-scoping/spec.md#requirement-a-user-only-reaches-their-own-organisations-integriq-objects-req-ten-001
	 */
	private function recordInboundThrottle(ObjectEntity $consumer, RateLimitDecision $decision): void {
		try {
			$this->orObjectService->saveObject(
				object: [
					'statusCode' => Http::STATUS_TOO_MANY_REQUESTS,
					'statusMessage' => 'Inbound rate limit exceeded (' . ((string)$decision->reason) . ')',
					'direction' => 'inbound',
					'created' => (new DateTime())->format('c'),
				] + $this->organisationSelf(object: $consumer),
				options: RegisterSave::options(register: 'integriq', schema: 'call_log'),
				_rbac: false,
				_multitenancy: false
			);
		} catch (\Throwable $e) {
			$this->logger->warning(
				'integriq: failed to record inbound rate-limit call_log: ' . $e->getMessage()
			);
		}

	}//end recordInboundThrottle()

	/**
	 * Parses a path to get the parameters in a path.
	 *
	 * @param array $endpointArray The endpoint array from an endpoint object.
	 * @param string $path The path called by the client.
	 *
	 * @return array The parsed path with the fields having the correct name.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	private function getPathParameters(array $endpointArray, string $path): array {
		$pathParts = explode(separator: '/', string: $path);

		$endpointArrayNormalized = array_map(
			function ($item) {
				return str_replace(
					search: ['{{', '{{ ', '}}', '}}'],
					replace: '',
					subject: $item
				);
			},
			$endpointArray
		);

		// Normalise both sides to the SHORTER length so array_combine never
		// throws even when the request path doesn't match the endpoint
		// pattern (#1015 follow-up — the existing single array_pop fallback
		// failed when the size delta was > 1, e.g. EndpointService::419 in
		// EndpointServiceTest::testHandleRequestReturnsAResponseWhenTheTargetObjectIsMissing).
		$keyCount = count($endpointArrayNormalized);
		$valueCount = count($pathParts);
		if ($keyCount > $valueCount) {
			$endpointArrayNormalized = array_slice($endpointArrayNormalized, 0, $valueCount);
		} elseif ($valueCount > $keyCount) {
			$pathParts = array_slice($pathParts, 0, $keyCount);
		}

		if (count($endpointArrayNormalized) === 0) {
			return [];
		}

		return array_combine(
			keys: $endpointArrayNormalized,
			values: $pathParts
		);
	}//end getPathParameters()

	/**
	 * The names of the schema properties that hold a uri.
	 *
	 * @param array $properties The schema properties.
	 *
	 * @return array The property names.
	 */
	private function uriPropertyNames(array $properties): array {
		return array_keys(array_filter($properties, fn ($property) => $this->holdsUri(property: $property)));
	}//end uriPropertyNames()

	/**
	 * Whether a schema property holds a uri: handled as one, or formatted as one.
	 *
	 * @param mixed $property The schema property.
	 *
	 * @return bool True when the property holds a uri.
	 */
	private function holdsUri(mixed $property): bool {
		if (($property['objectConfiguration']['handling'] ?? null) === 'uri') {
			return true;
		}

		return ($property['format'] ?? null) === 'uri';
	}//end holdsUri()

	/**
	 * The id an internal reference points at, or null when it points elsewhere.
	 *
	 * @param mixed $use The flattened property value.
	 *
	 * @return string|null The referenced id.
	 */
	private function referencedId(mixed $use): ?string {
		if (Uuid::isValid(uuid: $use) === true) {
			return $use;
		}

		if (str_contains(haystack: $use, needle: 'localhost') === true
			|| str_contains(haystack: $use, needle: 'nextcloud.local') === true
			|| str_contains(haystack: $use, needle: $this->urlGenerator->getBaseUrl()) === true
		) {
			$explodedUrl = explode(separator: '/', string: $use);
			return end($explodedUrl);
		}

		return null;
	}//end referencedId()

	/**
	 * Map the ids an object's uri properties refer to onto their endpoint urls.
	 *
	 * @param array $uses The flattened object.
	 * @param array $validUriProperties The names of the uri properties.
	 * @param ObjectEntity $object The object the references belong to.
	 *
	 * @return array The id to url map.
	 */
	private function referencedUrlMap(array $uses, array $validUriProperties, ObjectEntity $object): array {
		$uuidToUrlMap = [];
		foreach ($uses as $key => $use) {
			$baseKey = explode('.', $key, 2)[0];
			// Skip if the key (or its base form) is not in the valid URI properties.
			if (in_array(needle: $baseKey, haystack: $validUriProperties) === false || empty($use) === true) {
				continue;
			}

			$useId = $this->referencedId(use: $use);
			if ($useId === null) {
				continue;
			}

			try {
				$uuidToUrlMap[$useId] = $this->generateEndpointUrl(id: $useId, parentIds: [$object->getUuid()], schemaMapper: $this->schemaMapper);
			} catch (Exception $exception) {
				continue;
			}
		}

		return $uuidToUrlMap;
	}//end referencedUrlMap()

	/**
	 * Replaces internal pointers with urls and ids by endpoint urls.
	 *
	 * @param QBMapper|ORObjectService|ObjectServiceMapperAdapter $mapper The mapper used to find objects.
	 * @param ObjectEntity|null $object The object to substitute pointers in.
	 * @param array $serializedObject The serialized object (if the object is not available).
	 * @param array $extend Optional extend spec controlling which refs are inlined.
	 *
	 * @return array The serialized object including substituted pointers.
	 *
	 * @throws ContainerExceptionInterface
	 * @throws NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	private function replaceInternalReferences(
		QBMapper|ORObjectService|ObjectServiceMapperAdapter $mapper,
		?ObjectEntity $object = null,
		array $serializedObject = [],
		array $extend = [],
	): array {
		if ($serializedObject === [] && $object !== null) {
			$serializedObject = $object->jsonSerialize();
		} else {
			$this->objectService->getOpenRegisters()->clearCurrents();
			$object = $mapper->find($serializedObject['id']);
		}

		$uses = (new Dot($object->jsonSerialize()))->flatten();
		$schema = $this->schemaMapper->find($object->getSchema());
		$uuidToUrlMap = $this->referencedUrlMap(
			uses: $uses,
			validUriProperties: $this->uriPropertyNames(properties: (array)$schema->getProperties()),
			object: $object
		);

		// @TODO: correct rewriting self url. This has to be fixed with issue CONNECTOR-314.
		// Add self object URI mapping.
		// $uuidToUrlMap[$object->getUuid()] = $this->generateEndpointUrl(id: $object->getUuid(), schemaMapper: $this->schemaMapper);.
		$selfUrl = $this->selfEndpointUrl(object: $object);
		$uuidToUrlMap[$object->getUri()] = $selfUrl;

		// @TODO: temporary fix for download endpoints. This has to be fixed with issue CONNECTOR-314.
		$uuidToUrlMap[$object->getUri() . '/download'] = $selfUrl . '/download';

		// Replace UUIDs in serializedObject recursively.
		$serializedObject = $this->replaceUuidsInArray(
			data: $serializedObject,
			uuidToUrlMap: $uuidToUrlMap,
			extend: $this->reduceExtendKeys(extend: $extend)
		);

		return $serializedObject;
	}//end replaceInternalReferences()

	/**
	 * Create a reduced list of extend keys and extends for checking purposes
	 *
	 * @param array $extend The original extend array
	 *
	 * @return array The reduced extend array
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	private function reduceExtendKeys(array $extend): array {
		if (empty($extend) === true) {
			return $extend;
		}

		$reducedKeys = [];

		foreach ($extend as $key => $value) {
			// Normalize input in case it's a simple array: ['something.subthing'].
			if (is_int($key) === true) {
				$actualValue = $value;
			} else {
				$actualValue = $key;
			}

			if (str_contains($actualValue, '.') === false) {
				$reducedKeys[] = $actualValue;
				continue;
			}

			[$prefix, $newKey] = explode('.', $actualValue, 2);

			if (in_array($prefix, $extend, true) === true) {
				$reducedKeys[] = $prefix . '.' . $newKey;
				continue;
			}

			$reducedKeys[] = $actualValue;
		}//end foreach

		$dot = new Dot([], parse: true);
		foreach ($reducedKeys as $path) {
			$dot->set($path, true);
			// True is a safe placeholder for Dot to serialize.
		}

		return $dot->jsonSerialize();
	}//end reduceExtendKeys()

	/**
	 * Recursively replaces UUIDs in an array with their corresponding URLs.
	 *
	 * This function traverses the given array and replaces any UUID values found in the
	 * mapping array ($uuidToUrlMap) with their associated URLs. It ensures that 'id' and 'uuid'
	 * fields remain unchanged.
	 *
	 * @param array $data The input array that may contain UUIDs.
	 * @param array $uuidToUrlMap An associative array mapping UUIDs to URLs.
	 * @param bool|null $isRelatedObject Are we currently iterating through a related object.
	 * @param array $extend Optional extend specification controlling which keys are inlined.
	 *
	 * @return array The modified array with UUIDs replaced by URLs.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	private function replaceUuidsInArray(array $data, array $uuidToUrlMap, ?bool $isRelatedObject = false, array $extend = []): array {
		foreach ($data as $key => $value) {
			// Don't check @self.
			if ($key === '@self') {
				continue;
			}

			$data[$key] = $this->rewriteEntry(
				key: $key,
				value: $value,
				uuidToUrlMap: $uuidToUrlMap,
				isRelatedObject: $isRelatedObject === true,
				extend: $extend
			);
		}

		return $data;
	}//end replaceUuidsInArray()

	/**
	 * Rewrites one entry: a mapped reference becomes its URL, a nested array is descended into.
	 *
	 * @param string|int $key The entry key.
	 * @param mixed $value The entry value.
	 * @param array $uuidToUrlMap An associative array mapping UUIDs to URLs.
	 * @param bool $isRelatedObject Whether the entry belongs to a related object.
	 * @param array $extend The extend specification.
	 *
	 * @return mixed The rewritten value, or the value itself when nothing applies.
	 */
	private function rewriteEntry(string|int $key, mixed $value, array $uuidToUrlMap, bool $isRelatedObject, array $extend): mixed {
		$url = $this->urlForReference(key: $key, value: $value, uuidToUrlMap: $uuidToUrlMap, isRelatedObject: $isRelatedObject, extend: $extend);
		if ($url !== null) {
			return $url;
		}

		// Never replace 'id' or 'uuid' fields but only in previous checks.
		if ($key === 'id' || $key === 'uuid') {
			return $value;
		}

		if (is_array($value) === true && empty($value) === false) {
			return $this->replaceUuidsInArray(
				data: $value,
				uuidToUrlMap: $uuidToUrlMap,
				isRelatedObject: true,
				extend: $this->nestedExtend(key: $key, value: $value, extend: $extend)
			);
		}

		if (is_string($value) === true && isset($uuidToUrlMap[$value]) === true) {
			return $uuidToUrlMap[$value];
		}

		return $value;
	}//end rewriteEntry()

	/**
	 * Finds the URL that replaces a whole entry: an object carrying a mapped id, or the id of a related object.
	 *
	 * @param string|int $key The entry key.
	 * @param mixed $value The entry value.
	 * @param array $uuidToUrlMap An associative array mapping UUIDs to URLs.
	 * @param bool $isRelatedObject Whether the entry belongs to a related object.
	 * @param array $extend The extend specification; an extended key is never replaced.
	 *
	 * @return string|null The URL, or null when the entry stays as it is.
	 */
	private function urlForReference(string|int $key, mixed $value, array $uuidToUrlMap, bool $isRelatedObject, array $extend): ?string {
		if (key_exists(key: $key, array: $extend) === true) {
			return null;
		}

		if (is_array($value) === true && isset($value['id']) === true && isset($uuidToUrlMap[$value['id']]) === true) {
			return $uuidToUrlMap[$value['id']];
		}

		if ($isRelatedObject === true && $key === 'id' && isset($uuidToUrlMap[$value]) === true) {
			return $uuidToUrlMap[$value];
		}

		return null;
	}//end urlForReference()

	/**
	 * Picks the extend specification that applies below one key.
	 *
	 * @param string|int $key The key being descended into.
	 * @param array $value The nested value.
	 * @param array $extend The current extend specification.
	 *
	 * @return array The extend specification for the nested value.
	 */
	private function nestedExtend(string|int $key, array $value, array $extend): array {
		if (isset($extend[$key]) === false) {
			return $extend;
		}

		if (array_is_list($value) === true) {
			return array_fill(0, count($value), $extend[$key]);
		}

		if (is_array($extend[$key]) === true) {
			return $extend[$key];
		}

		return $extend;
	}//end nestedExtend()

	/**
	 * Inverse of replaceInternalReferences, rewriting external references to internal references for query parameters.
	 *
	 * @param array $parameters The incoming request parameters.
	 * @param ORObjectService|ObjectServiceMapperAdapter|QBMapper $mapper The ObjectService containing the request schema.
	 *
	 * @return array The updated request parameters.
	 *
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	private function rewriteExternalReferences(array $parameters, ORObjectService|ObjectServiceMapperAdapter|QBMapper $mapper): array {
		$schema = $this->schemaMapper->find($mapper->getSchema());

		$rewriteParameters = array_intersect(array_keys($parameters), array_keys($schema->getProperties()));

		foreach ($rewriteParameters as $rewriteParameter) {
			if (is_array($parameters[$rewriteParameter]) === true) {
				// @TODO: this is a dirty hotfix, here we should run through values
				continue;
			}

			if (filter_var($parameters[$rewriteParameter], FILTER_VALIDATE_URL) === false
				|| in_array(parse_url($parameters[$rewriteParameter], PHP_URL_HOST), $this->config->getSystemValue('trusted_domains')) === false
			) {
				continue;
			}

			$parsedPath = parse_url($parameters[$rewriteParameter], PHP_URL_PATH);
			$parsedPath = substr($parsedPath, 33);
			$epMatches = $this->orObjectService->findAll(
				config: [
					'filters' => [
						'register' => 'integriq',
						'schema' => 'endpoint',
						'endpointRegex' => $parsedPath,
						'method' => 'GET',
					],
				],
				_rbac: false,
				_multitenancy: false
			);
			$epEntities = $epMatches['results'] ?? $epMatches;

			if (count($epEntities) < 1) {
				continue;
			}

			$epEntity = array_shift($epEntities);
			$epData = $epEntity->getObject();
			$pathArray = $this->getPathParameters(endpointArray: ($epData['endpointArray'] ?? []), path: $parsedPath);
			$parameters[$rewriteParameter] = [$parameters[$rewriteParameter], end($pathArray)];
		}//end foreach

		return $parameters;
	}//end rewriteExternalReferences()

	/**
	 * Whether an endpoint's fixed filters refuse an object: false when the
	 * endpoint declares none.
	 *
	 * @param array $object       The serialized object.
	 * @param array $fixedFilters The endpoint's fixed filters.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-11-29-ori-public-serving/specs/endpoint-runtime/spec.md#requirement-declarative-id-fetch-guard-for-single-object-get-req-ep-010
	 */
	private function fixedFiltersRefuse(array $object, array $fixedFilters): bool {
		return $fixedFilters !== [] && (new EndpointIdFetchGuard())->admits(object: $object, fixedFilters: $fixedFilters) === false;
	}//end fixedFiltersRefuse()

	/**
	 * Fetch a sub-resource of an object: `{id}/{property}` or `{id}/{property}/{subId}`.
	 *
	 * @param ORObjectService|ObjectServiceMapperAdapter|QBMapper $mapper The mapper for the object type.
	 * @param array $pathParams The parameters in the path; `id` is not the last.
	 * @param int $status The HTTP status to return.
	 * @param array $fixedFilters The endpoint's fixed filters: a main object that fails them is not found.
	 *
	 * @return array The sub-object(s), or the not-found answer.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 * @spec openspec/changes/archive/2026-11-29-ori-public-serving/specs/endpoint-runtime/spec.md#requirement-an-endpoints-fixed-filters-narrow-its-collection-and-no-path-skips-them-req-ep-012
	 */
	private function getSubResource(
		ORObjectService|ObjectServiceMapperAdapter|QBMapper $mapper,
		array $pathParams,
		int &$status,
		array $fixedFilters,
	): array {
		end($pathParams);

		// Set the array pointer to the location of the id, so we can fetch the parameters further down the line in order.
		while (prev($pathParams) !== $pathParams['id']) {
		}

		$property = next($pathParams);

		if (next($pathParams) !== false) {
			$id = pos($pathParams);
		}

		$mainObject = $mapper->find($pathParams['id']);

		// REQ-EP-012: a sub-resource path reads through its main object,
		// so a main object the endpoint's fixed filters refuse gets the
		// same 404 as on the single-object path; no path skips them.
		if ($this->fixedFiltersRefuse(object: $mainObject->jsonSerialize(), fixedFilters: $fixedFilters) === true) {
			$status = 404;
			return ['error' => 'not found', 'message' => "the object with id {$pathParams['id']} does not exist"];
		}

		$main = $mainObject->getObject();

		if (isset($main[$property]) === false) {
			return $this->replaceInternalReferences(mapper: $mapper, object: $mapper->find($pathParams['id']));
		}

		$ids = $main[$property];

		if (empty($ids) === true) {
			$returnArray = [
				'count' => 0,
				'results' => [],
			];

			return $returnArray;
		}

		return $this->readSubObjects(mapper: $mapper, ids: $ids, id: ($id ?? null), status: $status);
	}//end getSubResource()

	/**
	 * Reads one sub-object, or the whole sub-collection, named by the ids on the main object.
	 *
	 * @param ORObjectService|ObjectServiceMapperAdapter|QBMapper $mapper The mapper to read through.
	 * @param array $ids The ids the main object lists for the property.
	 * @param mixed $id The requested sub-object id, or null for the whole collection.
	 * @param int $status The HTTP status, set to 404 when the requested id is not listed.
	 *
	 * @return array The sub-object, the collection with its count, or an error body.
	 */
	private function readSubObjects(
		ORObjectService|ObjectServiceMapperAdapter|QBMapper $mapper,
		array $ids,
		mixed $id,
		int &$status,
	): array {
		if (isset($id) === true && in_array(needle: $id, haystack: $ids) === true) {
			return $this->replaceInternalReferences(mapper: $mapper, object: $mapper->find($id));
		}

		if (isset($id) === true) {
			$status = 404;
			return ['error' => 'not found', 'message' => "the subobject with id $id does not exist"];
		}

		$results = $mapper->findAll(['ids' => $ids]);
		foreach ($results as $key => $result) {
			$results[$key] = $this->replaceInternalReferences(mapper: $mapper, object: $result);
		}

		return [
			'count' => count($results),
			'results' => $results,
		];
	}//end readSubObjects()

	/**
	 * Fetch objects for the endpoint.
	 *
	 * @param ORObjectService|ObjectServiceMapperAdapter|QBMapper $mapper The mapper for the object type.
	 * @param array $parameters The parameters from the request.
	 * @param array $pathParams The parameters in the path.
	 * @param int $status The HTTP status to return.
	 * @param array $fixedFilters The endpoint's fixed filters: a single object that fails them is not found (REQ-EP-010).
	 *
	 * @return array The object(s) confirming to the request.
	 *
	 * @throws Exception
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 * @spec openspec/changes/archive/2026-11-29-ori-public-serving/specs/endpoint-runtime/spec.md#requirement-an-endpoints-fixed-filters-narrow-its-collection-and-no-path-skips-them-req-ep-012
	 */
	private function getObjects(
		ORObjectService|ObjectServiceMapperAdapter|QBMapper $mapper,
		array $parameters,
		array $pathParams,
		int &$status = 200,
		array $fixedFilters = [],
	): array {
		if (isset($pathParams['id']) === true && $pathParams['id'] === end($pathParams)) {
			return $this->getSingleObject(
				mapper: $mapper,
				lookup: ['id' => $pathParams['id'], 'parameters' => $parameters],
				status: $status,
				fixedFilters: $fixedFilters
			);
		} elseif (isset($pathParams['id']) === true) {
			return $this->getSubResource(mapper: $mapper, pathParams: $pathParams, status: $status, fixedFilters: $fixedFilters);
		}//end if

		return $this->getCollection(
			mapper: $mapper,
			parameters: $parameters,
			pathParams: $pathParams,
			fixedFilters: $fixedFilters
		);
	}//end getObjects()

	/**
	 * Fetch the paginated collection of an endpoint with its references resolved.
	 *
	 * @param ORObjectService|ObjectServiceMapperAdapter|QBMapper $mapper The mapper for the object type.
	 * @param array $parameters The parameters from the request.
	 * @param array $pathParams The parameters in the path.
	 * @param array $fixedFilters The endpoint's fixed filters, applied over the caller's parameters.
	 *
	 * @return array The count, the pagination links and the results.
	 *
	 * @throws Exception
	 */
	private function getCollection(
		ORObjectService|ObjectServiceMapperAdapter|QBMapper $mapper,
		array $parameters,
		array $pathParams,
		array $fixedFilters,
	): array {
		// REQ-EP-012: the endpoint's fixed filters narrow the collection too,
		// over whatever the caller sent for the same field, so a list and the
		// single objects in it are gated by one declaration and cannot drift.
		if ($fixedFilters !== []) {
			$parameters = array_merge($parameters, $fixedFilters);
		}

		$parameters = $this->rewriteExternalReferences(parameters: $parameters, mapper: $mapper);

		if (isset($parameters['_limit']) === false && isset($parameters['limit']) === false) {
			$parameters['_limit'] = 30;
		}

		$result = $mapper->findAllPaginated(requestParams: $parameters);
		$result['results'] = $this->resolveInternalReferences(mapper: $mapper, objects: $result['results']);

		$returnArray = array_merge(
			['count' => $result['total']],
			$this->paginationLinks(result: $result, parameters: $parameters, pathParams: $pathParams)
		);

		$returnArray['results'] = $result['results'];

		return $returnArray;
	}//end getCollection()

	/**
	 * Replace the internal references of every object, resolving them as promises.
	 *
	 * @param ORObjectService|ObjectServiceMapperAdapter|QBMapper $mapper The mapper for the object type.
	 * @param array $objects The objects of the page.
	 *
	 * @return array The objects with their internal references replaced.
	 *
	 * @throws Exception
	 */
	private function resolveInternalReferences(
		ORObjectService|ObjectServiceMapperAdapter|QBMapper $mapper,
		array $objects,
	): array {
		$promises = [];

		foreach ($objects as $index => $object) {
			$promises[$index] = new Promise(
				function ($resolve, $reject) use ($object, $mapper) {
					try {
						$updatedObject = $this->replaceInternalReferences(mapper: $mapper, serializedObject: $object->jsonSerialize());
						$resolve($updatedObject);
					} catch (\Throwable $e) {
						$reject($e);
					}
				}
			);
		}

		return await(all($promises));
	}//end resolveInternalReferences()

	/**
	 * Find one object by id through the mapper, passing the extend list the way that mapper takes it.
	 *
	 * OpenRegister's service takes the extend list in its find options; the mapper adapter takes it directly.
	 *
	 * @param ORObjectService|ObjectServiceMapperAdapter|QBMapper $mapper The mapper.
	 * @param array $lookup The object to read: `id` and `parameters` (whose `extend` or `_extend` is passed on).
	 *
	 * @return Entity The object.
	 *
	 * @throws DoesNotExistException When the object does not exist.
	 */
	private static function findWith(ORObjectService|ObjectServiceMapperAdapter|QBMapper $mapper, array $lookup): Entity {
		$extend = ($lookup['parameters']['extend'] ?? $lookup['parameters']['_extend'] ?? null);
		if ($mapper instanceof ORObjectService) {
			return $mapper->find($lookup['id'], options: new ObjectFindOptions(extend: $extend));
		}

		return $mapper->find($lookup['id'], extend: $extend);
	}//end findWith()

	/**
	 * Read one object of an endpoint by id, or answer 404.
	 *
	 * @param ORObjectService|ObjectServiceMapperAdapter|QBMapper $mapper The mapper.
	 * @param array $lookup The object to read: `id` (the path id) and `parameters` (the request parameters).
	 * @param int $status The HTTP status, set to 404 when the object is refused.
	 * @param array $fixedFilters The endpoint's fixed filters.
	 *
	 * @return array The object, or the error body.
	 */
	private function getSingleObject(
		ORObjectService|ObjectServiceMapperAdapter|QBMapper $mapper,
		array $lookup,
		int &$status,
		array $fixedFilters,
	): array {
		$parameters = $lookup['parameters'];
		$pathParams = ['id' => $lookup['id']];

		try {
			$serializedObject = self::findWith(mapper: $mapper, lookup: $lookup)->jsonSerialize();
		} catch (DoesNotExistException $e) {
			$status = 404;
			return ['error' => 'not found', 'message' => "the object with id {$pathParams['id']} does not exist"];
		}

		// REQ-EP-010: the collection path is narrowed by the filters the
		// endpoint's inputMapping injects; the single-object path fetched by
		// id with none, so /motions/{id} answered an amendment. An object
		// that fails the endpoint's declared fixed filters gets the SAME 404
		// as a missing one, so the answer says nothing about what it is.
		if ($this->fixedFiltersRefuse(object: $serializedObject, fixedFilters: $fixedFilters) === true) {
			$status = 404;
			return ['error' => 'not found', 'message' => "the object with id {$pathParams['id']} does not exist"];
		}

		$result = $this->replaceInternalReferences(
			mapper: $mapper,
			serializedObject: $serializedObject,
			extend: $parameters['extend'] ?? $parameters['_extend'] ?? []
		);

		return $result;
	}//end getSingleObject()

	/**
	 * Build the next and previous links of a paginated read.
	 *
	 * @param array $result The paginated result.
	 * @param array $parameters The request parameters.
	 * @param array $pathParams The path parameters.
	 *
	 * @return array The `next` and `previous` links that apply.
	 */
	private function paginationLinks(array $result, array $parameters, array $pathParams): array {
		$links = [];

		// OpenRegister pages on `_page`; a plain `page` is read as a property
		// filter, so a link carrying it answered an empty page (integriq#1075).
		unset($parameters['page']);

		if ($result['page'] < $result['pages']) {
			$parameters['_page'] = $result['page'] + 1;
			$parameters['_path'] = implode('/', $pathParams);

			$links['next'] = $this->urlGenerator->getAbsoluteURL(
				$this->urlGenerator->linkToRoute(
					routeName: 'integriq.endpoints.handlePathRead',
					arguments: $parameters
				)
			);
		}

		if ($result['page'] > 1) {
			$parameters['_page'] = $result['page'] - 1;
			$parameters['_path'] = implode('/', $pathParams);

			$links['previous'] = $this->urlGenerator->getAbsoluteURL(
				$this->urlGenerator->linkToRoute(
					routeName: 'integriq.endpoints.handlePathRead',
					arguments: $parameters
				)
			);
		}

		return $links;
	}//end paginationLinks()

	/**
	 * Resolve an endpoint's `targetId` to its register and schema ids.
	 *
	 * Ids are used as they are. A target named by slug (`decidiq/meeting`) is
	 * looked up, so an endpoint can ship as seed configuration whatever ids
	 * the instance gave the register (REQ-EP-011).
	 *
	 * @param string $targetId The endpoint's `targetId`.
	 *
	 * @return array{0: int, 1: int} The register id and the schema id.
	 *
	 * @throws DoesNotExistException When a slug names no register, or no schema in it.
	 *
	 * @spec openspec/changes/archive/2026-11-29-ori-public-serving/specs/endpoint-runtime/spec.md#requirement-an-endpoint-may-name-its-target-register-and-schema-by-slug-req-ep-011
	 */
	private function resolveTarget(string $targetId): array {
		$target = explode('/', $targetId);
		$register = ($target[0] ?? '');
		$schema = ($target[1] ?? '');

		if ($this->targetResolver === null || (ctype_digit($register) === true && ctype_digit($schema) === true)) {
			return [(int)$register, (int)$schema];
		}

		return $this->targetResolver->resolve(targetId: $targetId);
	}//end resolveTarget()

	/**
	 * Handles requests for schema-based endpoints.
	 *
	 * @param ObjectEntity $endpoint The endpoint configuration.
	 * @param FlowToken $flowToken The current flow token (passed by reference for amendment).
	 * @param string $path The path called by the client.
	 *
	 * @return JSONResponse
	 *
	 * @throws DoesNotExistException|LoaderError|MultipleObjectsReturnedException|SyntaxError
	 * @throws ContainerExceptionInterface|NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 * @spec openspec/changes/archive/2026-11-29-ori-public-serving/specs/endpoint-runtime/spec.md#requirement-an-endpoint-may-name-its-target-register-and-schema-by-slug-req-ep-011
	 */
	private function handleSchemaRequest(ObjectEntity $endpoint, FlowToken &$flowToken, string $path): JSONResponse {
		$context = new EndpointSchemaRequest(endpointData: $endpoint->getObject(), request: $flowToken->getRequestAmended());
		[$register, $schema] = $this->resolveTarget(targetId: (string)($context->endpointData['targetId'] ?? ''));
		$context->mapper = $this->objectService->getMapper(schema: $schema, register: $register);
		$context->pathParams = $this->getPathParameters(endpointArray: ($context->endpointData['endpointArray'] ?? []), path: $path);
		$context->parameters = $this->schemaRequestParameters(context: $context);

		try {
			$response = $this->dispatchSchemaRequest(context: $context);
		} catch (Exception $exception) {
			if (in_array(get_class($exception), self::VALIDATION_EXCEPTIONS) === true) {
				return $context->mapper->getValidateHandler()->handleValidationException(exception: $exception);
			}

			throw $exception;
		}

		$flowToken->setResponseOriginal($response);
		if ($context->amendResponse === true) {
			$flowToken->setResponseAmended($flowToken->getResponseOriginal());
		}

		return $response;
	}//end handleSchemaRequest()

	/**
	 * The parameters a schema request works with: the request's parameters,
	 * through the endpoint's input mapping when it has one, with the path id
	 * added and the internal keys removed.
	 *
	 * @param EndpointSchemaRequest $context The schema request, with its path parameters resolved.
	 *
	 * @return array The parameters.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	private function schemaRequestParameters(EndpointSchemaRequest $context): array {
		$parameters = $context->request['parameters'];

		if (($context->endpointData['inputMapping'] ?? null) !== null) {
			$inputMapping = $this->mappingService->getMapping($context->endpointData['inputMapping']);
			$parameters = $this->mappingService->executeMapping(mapping: $inputMapping, input: $parameters);
		}

		if (isset($context->pathParams['id']) === true) {
			$parameters['id'] = $context->pathParams['id'];
		}

		foreach ($this::UNSET_PARAMETERS as $parameter) {
			unset($parameters[$parameter]);
		}

		return $parameters;
	}//end schemaRequestParameters()

	/**
	 * Answers a schema request with the ObjectService call its HTTP method maps to.
	 *
	 * @param EndpointSchemaRequest $context The schema request.
	 *
	 * @return JSONResponse The answer.
	 *
	 * @throws Exception When the HTTP method is not supported, or the mapper fails.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	private function dispatchSchemaRequest(EndpointSchemaRequest $context): JSONResponse {
		switch ($context->request['method']) {
			case 'GET':
				return $this->getSchemaObjects(context: $context);
			case 'POST':
				return $this->schemaObjectResponse(
					context: $context,
					object: $context->mapper->createFromArray(object: $context->parameters)
				);
			case 'PUT':
				return ($this->missingPutFieldsResponse(context: $context) ?? $this->updateSchemaObject(context: $context, patch: false));
			case 'PATCH':
				return $this->updateSchemaObject(context: $context, patch: true);
			case 'DELETE':
				return $this->deleteSchemaObject(context: $context);
			default:
				throw new Exception('Unsupported HTTP method');
		}
	}//end dispatchSchemaRequest()

	/**
	 * Answers a GET on a schema endpoint: one object or a page of them.
	 *
	 * @param EndpointSchemaRequest $context The schema request.
	 *
	 * @return JSONResponse The object or page, with Content-Crs echoing a requested Accept-Crs.
	 *
	 * @throws Exception
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 * @spec openspec/changes/archive/2026-11-29-ori-public-serving/specs/endpoint-runtime/spec.md#requirement-an-endpoints-fixed-filters-narrow-its-collection-and-no-path-skips-them-req-ep-012
	 */
	private function getSchemaObjects(EndpointSchemaRequest $context): JSONResponse {
		$expand = $this->translateVngParameters(context: $context);
		$status = 200;
		$objects = $this->getObjects(
			mapper: $context->mapper,
			parameters: $context->parameters,
			pathParams: $context->pathParams,
			status: $status,
			fixedFilters: (array)($context->endpointData['fixedFilters'] ?? [])
		);

		$headers = [];
		// The headers bag is keyed lower-case with `-` folded to `_` (getHeaders()),
		// so 'Accept-Crs' never matched (integriq#2728); a mapping rule may still key it hyphenated.
		$acceptCrs = null;
		foreach ((array)($context->request['headers'] ?? []) as $headerName => $headerValue) {
			if (str_replace('-', '_', strtolower((string)$headerName)) === 'accept_crs') {
				$acceptCrs = $headerValue;
				break;
			}
		}

		if (is_array($acceptCrs) === true) {
			$acceptCrs = ($acceptCrs[0] ?? null);
		}

		if ($acceptCrs !== null && $acceptCrs !== '') {
			$headers['Content-Crs'] = $acceptCrs;
		}

		return new JSONResponse(
			$this->expandSchemaObjects(objects: $objects, expand: $expand),
			statusCode: $status,
			headers: $headers
		);
	}//end getSchemaObjects()

	/**
	 * Translates VNG filter operators in the request parameters when the
	 * endpoint asks for it, and takes the expand parameter off them.
	 *
	 * @param EndpointSchemaRequest $context The schema request; its parameters are rewritten.
	 *
	 * @return array<int, string> The relations to expand (empty without VNG translation).
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	private function translateVngParameters(EndpointSchemaRequest $context): array {
		if (($context->endpointData['vngFilterTranslation'] ?? false) !== true) {
			return [];
		}

		$parameters = $context->parameters;
		$expand = [];
		$expandParam = $parameters['expand'] ?? '';
		if ($expandParam !== '') {
			$expand = explode(',', (string)$expandParam);
		}

		unset($parameters['expand']);

		$lookupFilters = array_filter($parameters, fn ($key) => str_starts_with($key, '_') === false, ARRAY_FILTER_USE_KEY);
		$systemFilters = array_diff_key($parameters, $lookupFilters);
		$context->parameters = array_merge($systemFilters, $this->vngQuery->translateVngFilterOperators(filters: $lookupFilters));

		return $expand;
	}//end translateVngParameters()

	/**
	 * Expands the named relations of a page's results, or of a single object.
	 *
	 * @param Entity|array $objects The page or object getObjects() answered.
	 * @param array        $expand  The relations to expand.
	 *
	 * @return Entity|array The page or object, expanded; an error answer is left alone.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	private function expandSchemaObjects(Entity|array $objects, array $expand): Entity|array {
		if ($expand === []) {
			return $objects;
		}

		if (isset($objects['results']) === true && is_array($objects['results']) === true) {
			$objects['results'] = array_map(
				fn (array $result) => $this->vngQuery->expandRelations(data: $result, expand: $expand),
				$objects['results']
			);
			return $objects;
		}

		if (is_array($objects) === true && isset($objects['error']) === false) {
			return $this->vngQuery->expandRelations(data: $objects, expand: $expand);
		}

		return $objects;
	}//end expandSchemaObjects()

	/**
	 * The 400 answer to a PUT that misses mandatory fields, on an endpoint with PUT/PATCH semantics.
	 *
	 * @param EndpointSchemaRequest $context The schema request.
	 *
	 * @return JSONResponse|null The 400 answer, or null when the PUT may go ahead.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	private function missingPutFieldsResponse(EndpointSchemaRequest $context): ?JSONResponse {
		if (($context->endpointData['putPatchSemantics'] ?? false) !== true) {
			return null;
		}

		$missingFields = $this->checkPutMandatoryFields(parameters: $context->request['parameters'], mapper: $context->mapper);
		if ($missingFields === []) {
			return null;
		}

		return new JSONResponse(data: [ 'error' => 'PUT requires all mandatory fields', 'fields' => $missingFields, ], statusCode: 400);
	}//end missingPutFieldsResponse()

	/**
	 * Updates the object a PUT or PATCH names with the request body.
	 *
	 * @param EndpointSchemaRequest $context The schema request.
	 * @param bool                  $patch   True for a partial update (PATCH).
	 *
	 * @return JSONResponse The updated object.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	private function updateSchemaObject(EndpointSchemaRequest $context, bool $patch): JSONResponse {
		if ($patch === true) {
			$updated = $context->mapper->patchFromArray(id: $context->parameters['id'], object: $context->request['parameters']);
		} else {
			$updated = $context->mapper->replaceFromArray(id: $context->parameters['id'], object: $context->request['parameters']);
		}

		return $this->schemaObjectResponse(context: $context, object: $updated);
	}//end updateSchemaObject()

	/**
	 * Answers a written object with its internal references replaced by endpoint urls.
	 *
	 * @param EndpointSchemaRequest $context The schema request.
	 * @param object                $object  The object the mapper wrote.
	 *
	 * @return JSONResponse The object.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	private function schemaObjectResponse(EndpointSchemaRequest $context, object $object): JSONResponse {
		return new JSONResponse(
			$this->replaceInternalReferences(
				mapper: $context->mapper,
				serializedObject: $object->jsonSerialize()
			)
		);
	}//end schemaObjectResponse()

	/**
	 * Deletes the object a DELETE names.
	 *
	 * A DELETE without an id answers 400 and leaves the flow token's amended response alone.
	 *
	 * @param EndpointSchemaRequest $context The schema request.
	 *
	 * @return JSONResponse 204 on success, 400 without an id, 500 when the mapper does not confirm.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	private function deleteSchemaObject(EndpointSchemaRequest $context): JSONResponse {
		if (isset($context->parameters['id']) === false) {
			$context->amendResponse = false;
			return new JSONResponse(data: ['error' => 'No id given to delete'], statusCode: 400);
		}

		if ($context->mapper->delete(['id' => $context->parameters['id']]) !== true) {
			return new JSONResponse(
				data: ['error' => sprintf('Something went wrong deleting object: %s', $context->parameters['id'])],
				statusCode: 500
			);
		}

		return new JSONResponse(statusCode: 204);
	}//end deleteSchemaObject()

	/**
	 * Determine which of a schema's mandatory fields are missing from a PUT body.
	 *
	 * Generic dispatch-semantics helper (REQ-EP-007): PUT is defined to
	 * require every mandatory field of the target schema (unlike PATCH, which
	 * is a partial update and is left untouched by this check). Only called
	 * when the endpoint has opted in via `putPatchSemantics: true`, so
	 * existing endpoints keep their current (pre-change) PUT behaviour.
	 *
	 * @param array $parameters The incoming PUT request body.
	 * @param QBMapper|ORObjectService|ObjectServiceMapperAdapter $mapper The mapper bound to the target schema.
	 *
	 * @return array<int, string> The names of mandatory fields absent from $parameters (empty when none are missing).
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	public function checkPutMandatoryFields(array $parameters, QBMapper|ORObjectService|ObjectServiceMapperAdapter $mapper): array {
		$schema = $this->schemaMapper->find($mapper->getSchema());

		$required = [];
		if (method_exists($schema, 'getRequired') === true) {
			$required = $schema->getRequired() ?? [];
		}

		$missing = [];
		foreach ($required as $field) {
			if (array_key_exists($field, $parameters) === false || $parameters[$field] === null) {
				$missing[] = $field;
			}
		}

		return $missing;
	}//end checkPutMandatoryFields()

	/**
	 * Gets the raw content for a http request from the input stream.
	 *
	 * @return string The raw content body for a http request
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	protected function getRawContent(): string {
		$content = file_get_contents(filename: 'php://input');
		if ($content === false) {
			return '';
		}

		return $content;
	}//end getRawContent()

	/**
	 * Get all headers for a HTTP request.
	 *
	 * @param array $server The server data from the request.
	 * @param bool $proxyHeaders Whether the proxy headers should be returned.
	 *
	 * @return array The resulting headers.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	private function getHeaders(array $server, bool $proxyHeaders = false): array {
		$headers = array_filter(
			array: $server,
			callback: function (string $key) use ($proxyHeaders) {
				if (str_starts_with($key, 'HTTP_') === false) {
					return false;
				} elseif ($proxyHeaders === false
					&& (str_starts_with(haystack: $key, needle: 'HTTP_X_FORWARDED') === true
					|| $key === 'HTTP_X_REAL_IP' || $key === 'HTTP_X_ORIGINAL_URI')
				) {
					return false;
				}

				return true;
			},
			mode: ARRAY_FILTER_USE_KEY
		);

		$keys = array_keys($headers);

		return array_combine(
			array_map(
				callback: function ($key) {
					return strtolower(string: substr(string: $key, offset: 5));
				},
				array: $keys
			),
			$headers
		);
	}//end getHeaders()

	/**
	 * Inbound headers that are never forwarded to the upstream of a proxy endpoint.
	 *
	 * Credentials (the caller's Nextcloud session cookies, the Basic password or
	 * consumer key a rule authenticated, a CSRF token) belong to this hop, and
	 * the hop-by-hop and routing headers describe this connection, not the
	 * upstream one.
	 *
	 * @var array<int, string>
	 */
	private const NON_FORWARDED_HEADERS = [
		'authorization',
		'proxy_authorization',
		'cookie',
		'requesttoken',
		'host',
		'connection',
		'keep_alive',
		'proxy_connection',
		'te',
		'trailer',
		'transfer_encoding',
		'upgrade',
		'content_length',
		'expect',
		'forwarded',
		'x_real_ip',
		'x_original_uri',
		'origin',
		'referer',
	];

	/**
	 * Drop credential, session and hop-by-hop headers before proxying (iq-a-f4).
	 *
	 * The upstream (often a third party) used to receive every inbound header,
	 * including Nextcloud session cookies and the caller's Authorization header,
	 * which for a Basic-authenticated rule is the user's Nextcloud password.
	 * A deny-list rather than an allow-list, because sources legitimately need
	 * arbitrary protocol headers from the caller (Haal Centraal's
	 * x-doelbinding/x-verwerking, Accept-Crs, If-Match, ...); any header whose
	 * name looks like a credential is dropped as well. The source's own
	 * configured headers and credentials are added later by CallService.
	 *
	 * @param array<string, mixed> $headers Inbound headers, keys lower-case with underscores as getHeaders() returns them.
	 *
	 * @return array<string, mixed> The headers that may be forwarded.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	public static function forwardableHeaders(array $headers): array {
		return array_filter(
			$headers,
			static function (mixed $name): bool {
				$name = strtolower(str_replace('-', '_', (string)$name));
				if (in_array($name, self::NON_FORWARDED_HEADERS, true) === true
					|| str_starts_with($name, 'x_forwarded') === true
				) {
					return false;
				}

				return preg_match('/(auth|token|secret|password|passwd|api_?key|session|cookie|csrf)/', $name) !== 1;
			},
			ARRAY_FILTER_USE_KEY
		);
	}//end forwardableHeaders()

	/**
	 * Check conditions for using an endpoint.
	 *
	 * @param ObjectEntity $endpoint The endpoint for which the checks should be done.
	 * @param IRequest $request The inbound request.
	 *
	 * @return array
	 * @throws Exception
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	private function checkConditions(ObjectEntity $endpoint, IRequest $request): array {
		$endpointData = $endpoint->getObject();
		$conditions = ($endpointData['conditions'] ?? []);
		$data['parameters'] = $request->getParams();
		$data['headers'] = $this->getHeaders(server: $_SERVER, proxyHeaders: true);

		$result = JsonLogic::apply(logic: $conditions, data: $data);

		if ($result === true || $result === [] || $result === null) {
			return [];
		}

		return $result;
	}//end checkConditions()

	/**
	 * Handles requests for source-based endpoints
	 *
	 * @param ObjectEntity $endpoint The endpoint configuration
	 * @param IRequest $request The incoming request
	 * @param string $path The inbound sub-path, used to resolve the endpoint's own
	 *                     named path segments into the upstream path template
	 *                     (ocon#1069).
	 * @param ExecutionTraceContext|null $trace The active execution trace context (execution-trace REQ-001).
	 * @param array $validationFindings Record mode's request finding (REQ-MSV-002), written to this call's log.
	 *
	 * @return JSONResponse
	 * @throws GuzzleException|LoaderError|SyntaxError|\OCP\DB\Exception
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-trace-scoped-call-correlation-via-call-log-sessionid-req-011
	 */
	private function handleSourceRequest(
		ObjectEntity $endpoint,
		IRequest $request,
		string $path = '',
		?ExecutionTraceContext $trace = null,
		array $validationFindings = [],
	): JSONResponse {
		$rawBody = $this->getRawContent();
		$prepared = $this->prepareSourceRequest(endpoint: $endpoint, request: $request, path: $path, rawBody: $rawBody);
		if ($prepared instanceof JSONResponse === true) {
			return $prepared;
		}

		return $this->proxyAndAnswer(
			prepared: $prepared,
			endpoint: $endpoint,
			request: $request,
			path: $path,
			context: ['rawBody' => $rawBody, 'trace' => $trace, 'validationFindings' => $validationFindings]
		);
	}//end handleSourceRequest()

	/**
	 * Proxy a prepared source request and turn the call into the endpoint's answer.
	 *
	 * @param array        $prepared The routing context from prepareSourceRequest().
	 * @param ObjectEntity $endpoint The endpoint object.
	 * @param IRequest     $request  The inbound request.
	 * @param string       $path     The path after the endpoint.
	 * @param array        $context  The `rawBody`, `trace` and `validationFindings` of the request.
	 *
	 * @return JSONResponse The answer.
	 */
	private function proxyAndAnswer(array $prepared, ObjectEntity $endpoint, IRequest $request, string $path, array $context): JSONResponse {
		$source = $prepared['source'];
		$callLog = $this->proxyOrPrompt(
			prepared: $prepared,
			endpoint: $endpoint,
			request: $request,
			rawBody: $context['rawBody'],
			trace: $context['trace']
		);

		if ($callLog instanceof JSONResponse === true) {
			return $callLog;
		}

		return $this->answerProxiedCall(
			call: new EndpointProxiedCall(
				endpoint: $endpoint,
				source: $source,
				request: $request,
				path: $path,
				callLog: $callLog,
				graphql: $prepared['graphql'],
				cache: $prepared['cache'],
				validationFindings: $context['validationFindings']
			)
		);
	}//end proxyAndAnswer()

	/**
	 * Proxy the request to the source, or to the target the router picks.
	 *
	 * Gateway-upstream-routing REQ-UPRT-001/002. A per-user source whose caller has
	 * not connected their account answers the connect prompt (sources-per-user-oauth REQ-PUOA-002).
	 *
	 * @param array                $prepared The routing context from prepareSourceRequest().
	 * @param ObjectEntity         $endpoint The endpoint object.
	 * @param IRequest             $request  The inbound request.
	 * @param string               $rawBody  The raw request body to forward.
	 * @param ExecutionTraceContext|null $trace The active trace.
	 *
	 * @return mixed The call log, or the response that answers the request instead.
	 */
	private function proxyOrPrompt(array $prepared, ObjectEntity $endpoint, IRequest $request, string $rawBody, ?ExecutionTraceContext $trace): mixed {
		try {
			return $this->proxyCall(
				routed: $prepared['routed'],
				endpoint: $endpoint,
				source: $prepared['source'],
				request: $request,
				forwarded: new ForwardedRequest(
					upstreamPath: $prepared['upstreamPath'],
					headers: self::forwardableHeaders(headers: $this->getHeaders(server: $_SERVER)),
					rawBody: $rawBody
				),
				trace: $trace
			);
		} catch (PerUserAccountNotConnectedException $exception) {
			return $this->connectPrompt->respond(
				exception: $exception,
				returnUrl: (string)$request->getHeader('Referer'),
				instance: $this->requestId->getId()
			);
		}
	}//end proxyOrPrompt()

	/**
	 * Run every check that answers a source request before it is proxied.
	 *
	 * @param ObjectEntity $endpoint The endpoint object.
	 * @param IRequest     $request  The inbound request.
	 * @param string       $path     The path after the endpoint.
	 * @param string       $rawBody  The raw request body.
	 *
	 * @return array|JSONResponse The routing context, or the refusal or cached answer.
	 */
	private function prepareSourceRequest(ObjectEntity $endpoint, IRequest $request, string $path, string $rawBody): array|JSONResponse {
		// A graphql endpoint reads the operation and refuses it here, before
		// any source is loaded or called (gateway-graphql-and-streaming-protocols REQ-GQLP-001).
		$graphql = $this->governGraphql(endpoint: $endpoint, request: $request, rawBody: $rawBody);
		if ($graphql instanceof JSONResponse === true) {
			return $graphql;
		}

		// Fetch the source entity by targetId.
		//
		// System context (ocon#147): the `source` schema is admin-only now. An Endpoint is
		// the app's own proxy surface — the whole point is that a caller reaches the target
		// WITHOUT being able to see (or authenticate to) it directly. It is the engine that
		// needs the source; the caller must not be able to read it.
		// Unscoped because an inbound gateway call carries no organisation; the endpoint's
		// own organisation bounds which source it may use (REQ-TEN-001).
		// An endpoint with `targets` routes over several sources (gateway-upstream-routing
		// REQ-UPRT-001); the router loads and checks each candidate itself.
		$routed = $this->upstreamRouter()->routes(endpointData: $endpoint->getObject());
		$source = $this->proxiedSource(endpoint: $endpoint);
		if ($source instanceof JSONResponse === true) {
			return $source;
		}

		// Render the upstream path from the inbound request (ocon#1069), so a
		// `targetType: api` endpoint can proxy `/hydra/label/{owner}/{repo}`
		// onto `/repos/{owner}/{repo}/issues/{issue}/labels` instead of sending
		// the braces literally. CallService owns both the rendering and the
		// post-substitution SSRF containment check; a refusal is a 400 here and
		// never a dispatched request.
		$upstreamPath = $this->renderUpstreamPath(endpoint: $endpoint, request: $request, path: $path, rawBody: $rawBody);
		if ($upstreamPath instanceof JSONResponse === true) {
			return $upstreamPath;
		}

		// A cached answer is served without reaching the source
		// (REQ-RCPE-001). The authentication and rate limit rules ran before
		// this point, so a hit never reaches a caller that could not have
		// made the call.
		$cache = $this->responseCacheOf(endpointData: $endpoint->getObject(), request: $request, path: $path);
		$cached = $this->cachedAnswer(endpoint: $endpoint, source: $source, cache: $cache);
		if ($cached !== null) {
			return $cached;
		}

		return ['routed' => $routed, 'source' => $source, 'upstreamPath' => $upstreamPath, 'graphql' => $graphql, 'cache' => $cache];
	}//end prepareSourceRequest()

	/**
	 * The answer a cached response gives, or null when the cache holds none.
	 *
	 * @param ObjectEntity $endpoint The endpoint.
	 * @param ObjectEntity|null $source The endpoint source.
	 * @param array|null   $cache    The response cache settings and request, or null when not cached.
	 *
	 * @return JSONResponse|null The cached answer, or null on a miss.
	 */
	private function cachedAnswer(ObjectEntity $endpoint, ?ObjectEntity $source, ?array $cache): ?JSONResponse {
		if ($cache === null) {
			return null;
		}

		$hit = $this->responseCache?->lookup(endpointId: (string)$endpoint->getUuid(), settings: $cache['settings'], request: $cache['request']);
		if ($hit === null) {
			return null;
		}

		return $this->answerFromCache(endpoint: $endpoint, source: $source, hit: $hit);
	}//end cachedAnswer()

	/**
	 * Render the upstream path of an endpoint from the inbound request, or refuse it with a 400.
	 *
	 * @param ObjectEntity $endpoint The endpoint.
	 * @param IRequest     $request  The incoming request.
	 * @param string       $path     The inbound sub-path.
	 * @param string       $rawBody  The raw request body.
	 *
	 * @return string|JSONResponse The rendered path, or the refusal.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function renderUpstreamPath(ObjectEntity $endpoint, IRequest $request, string $path, string $rawBody): string|JSONResponse {
		$endpointData = $endpoint->getObject();
		try {
			return $this->callService->renderEndpointPath(
				endpoint: (new UpstreamPathTemplate())->forEndpoint(endpointData: $endpointData),
				context: $this->buildUpstreamPathContext(
					endpointData: $endpointData,
					request: $request,
					path: $path,
					rawBody: $rawBody
				)
			);
		} catch (UnexpectedValueException $exception) {
			// The message names the offending rendered path, which is built
			// from caller-supplied values — log it, do not return it.
			$this->logger->warning(
				'integriq: refused upstream endpoint path for endpoint '
				. ($endpointData['name'] ?? $endpoint->getUuid()) . ': ' . $exception->getMessage()
			);

			return new JSONResponse(
				['error' => 'The upstream path for this endpoint could not be resolved to a contained path'],
				Http::STATUS_BAD_REQUEST
			);
		}//end try

	}//end renderUpstreamPath()

	/**
	 * Turn the call log of a proxied call into the answer: pacing refusal, answer validation, the cache store and the headers.
	 *
	 * @param EndpointProxiedCall $call The proxied call: endpoint, source, request, path, call log, graphql operation, cache and validation findings.
	 *
	 * @return JSONResponse The answer for the caller.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function answerProxiedCall(EndpointProxiedCall $call): JSONResponse {
		$endpointData = $call->endpoint->getObject();
		$callLogData  = $call->callLog->getObject();
		$this->recordGraphqlOperation(callLog: $call->callLog, operation: $call->graphql);

		// REQ-RLPC-002: the source's paced turn was further away than a live
		// call may wait, so nothing was sent. Tell the consumer when to come back.
		if ((int)($callLogData['statusCode'] ?? 0) === Http::STATUS_TOO_MANY_REQUESTS && isset($callLogData['retryAfter']) === true) {
			return $this->pacedRefusal(retryAfter: (int)$callLogData['retryAfter']);
		}

		$refusal = $this->checkProxiedAnswer(call: $call, callLogData: $callLogData);
		if ($refusal !== null) {
			return $refusal;
		}

		$this->proxiedAnswer = true;

		$answer = (new EndpointProxiedAnswer())->forCaller(response: (array)($callLogData['response'] ?? []));
		if (($endpointData['targetType'] ?? '') === A2aAgentCardRewriter::TARGET_TYPE) {
			$answer = $this->pointAgentCardAtGateway(answer: $answer, source: $call->source, path: $call->path);
		}

		return $this->storedAnswer(call: $call, answer: $answer, status: ($callLogData['statusCode'] ?? 200));
	}//end answerProxiedCall()

	/**
	 * Check the proxied answer against the endpoint's answer schema and record the findings (REQ-MSV-002).
	 *
	 * Mode refuse answers 502, the fault being upstream.
	 *
	 * @param EndpointProxiedCall $call        The proxied call.
	 * @param array               $callLogData The call log's object.
	 *
	 * @return JSONResponse|null The refusal, or null to answer the caller.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function checkProxiedAnswer(EndpointProxiedCall $call, array $callLogData): ?JSONResponse {
		$validationFindings = $call->validationFindings;
		$answerCheck        = $this->validateMessage(
			endpointData: $call->endpoint->getObject(),
			direction: EndpointMessageGate::RESPONSE,
			body: ($callLogData['response']['body'] ?? ($callLogData['response'] ?? null)),
			context: ['method' => $call->request->getMethod(), 'path' => $call->path, 'status' => (int)($callLogData['statusCode'] ?? 200)]
		);
		if ($answerCheck instanceof JSONResponse === true) {
			return $answerCheck;
		}

		if ($answerCheck !== null) {
			$validationFindings[] = $answerCheck;
		}

		if ($validationFindings !== []) {
			$this->messageGate?->record(callLog: $call->callLog, findings: $validationFindings, endpoint: (string)$call->endpoint->getUuid());
		}

		return null;

	}//end checkProxiedAnswer()

	/**
	 * The caller's response, with the answer stored in the response cache when the endpoint caches this request.
	 *
	 * @param EndpointProxiedCall $call   The proxied call.
	 * @param array               $answer The answer for the caller.
	 * @param mixed               $status The upstream status code.
	 *
	 * @return JSONResponse
	 */
	private function storedAnswer(EndpointProxiedCall $call, array $answer, mixed $status): JSONResponse {
		$headers = [];
		if ($call->cache !== null) {
			$this->responseCache?->store(
				endpointId: (string)$call->endpoint->getUuid(),
				settings: $call->cache['settings'],
				request: $call->cache['request'],
				status: (int)$status,
				answer: $answer
			);
			$headers[EndpointResponseCache::HEADER] = 'MISS';
		}

		return new JSONResponse($answer, $status, $headers);

	}//end storedAnswer()

	/**
	 * The endpoint's cache settings and the request as the cache keys it, or
	 * null when the endpoint does not cache this request.
	 *
	 * @param array    $endpointData The endpoint object.
	 * @param IRequest $request      The incoming request.
	 * @param string   $path         The inbound sub-path.
	 *
	 * @return array{settings: array<string, mixed>, request: array<string, mixed>}|null
	 *
	 * @spec openspec/changes/archive/2026-11-25-gateway-response-cache-and-problem-errors/specs/endpoint-runtime/spec.md#requirement-an-endpoint-can-cache-its-answers-req-rcpe-001
	 */
	private function responseCacheOf(array $endpointData, IRequest $request, string $path): ?array {
		$settings = $this->responseCache?->settings(endpointData: $endpointData);
		if ($settings === null || $this->responseCache->cachesMethod(settings: $settings, method: $request->getMethod()) === false) {
			return null;
		}

		$caller = $this->cacheCaller(settings: $settings);
		if ($caller === null) {
			return null;
		}

		$headers = [];
		foreach ($settings['varyHeaders'] as $name) {
			$headers[$name] = (string)$request->getHeader($name);
		}

		return [
			'settings' => $settings,
			'request' => [
				'method' => $request->getMethod(),
				'path' => $path,
				'query' => $request->getParams(),
				'headers' => $headers,
				'consumer' => $caller,
			],
		];
	}//end responseCacheOf()

	/**
	 * Who the cache keeps an answer for: the resolved consumer, `anonymous`
	 * on an endpoint without authentication (every caller may ask it), or
	 * null when an authenticated caller has no consumer to key on (basic,
	 * oauth, nc-session), so their answers are not cached at all. An
	 * endpoint that shares answers across consumers keys on no caller.
	 *
	 * @param array<string, mixed> $settings The endpoint's cache settings.
	 *
	 * @return string|null The caller, or null to not cache this request.
	 *
	 * @spec openspec/changes/archive/2026-11-25-gateway-response-cache-and-problem-errors/specs/endpoint-runtime/spec.md#requirement-an-endpoint-can-cache-its-answers-req-rcpe-001
	 */
	private function cacheCaller(array $settings): ?string {
		if (($settings['sharedAcrossConsumers'] ?? false) === true) {
			return '';
		}

		$consumer = (string)($this->authorizationService->getResolvedConsumer()?->getUuid() ?? '');
		if ($consumer !== '') {
			return $consumer;
		}

		if ($this->callerAuthenticated === false) {
			return 'anonymous';
		}

		return null;
	}//end cacheCaller()

	/**
	 * Answer from the cache: the stored status and answer with `X-Cache: HIT`,
	 * and a call log entry marking the hit, with no upstream request.
	 *
	 * @param ObjectEntity                                   $endpoint The endpoint served.
	 * @param ObjectEntity|null                              $source   The source it targets, null when routed.
	 * @param array{status: int, answer: array<string, mixed>} $hit    The cached answer.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/archive/2026-11-25-gateway-response-cache-and-problem-errors/specs/endpoint-runtime/spec.md#requirement-an-endpoint-can-cache-its-answers-req-rcpe-001
	 */
	private function answerFromCache(ObjectEntity $endpoint, ?ObjectEntity $source, array $hit): JSONResponse {
		$log = [
			'statusCode' => $hit['status'],
			'statusMessage' => 'Answered from the endpoint response cache',
			'direction' => 'inbound',
			'endpoint' => (string)$endpoint->getUuid(),
			'cacheHit' => true,
			'created' => (new DateTime())->format('c'),
		];
		if ($source !== null) {
			$log['source'] = (string)$source->getUuid();
		}

		try {
			// System write, unscoped: the log carries the endpoint's organisation; an inbound caller has none.
			$this->orObjectService->saveObject(
				object: $log + $this->organisationSelf(object: $endpoint),
				options: RegisterSave::options(register: 'integriq', schema: 'call_log'),
				// The call_log schema is admin-only (REQ-OCD-012); an inbound caller is not.
				_rbac: false,
				_multitenancy: false
			);
		} catch (\Throwable $e) {
			$this->logger->warning('integriq: failed to record a response cache hit: ' . $e->getMessage());
		}

		$this->proxiedAnswer = true;

		$response = new JSONResponse($hit['answer'], $hit['status']);
		$response->addHeader(EndpointResponseCache::HEADER, 'HIT');

		return $response;
	}//end answerFromCache()

	/**
	 * Read and govern the GraphQL operation of a request to a graphql endpoint.
	 *
	 * @param ObjectEntity $endpoint The endpoint.
	 * @param IRequest     $request  The inbound request.
	 * @param string       $rawBody  The request body.
	 *
	 * @return GraphqlOperation|JSONResponse|null The operation to forward, the refusal, or null for another target type.
	 *
	 * @spec openspec/changes/archive/2026-11-30-gateway-graphql-and-streaming-protocols/specs/endpoint-runtime/spec.md#requirement-a-graphql-api-is-proxied-with-operation-aware-policies-req-gqlp-001
	 */
	private function governGraphql(ObjectEntity $endpoint, IRequest $request, string $rawBody): GraphqlOperation|JSONResponse|null {
		$endpointData = $endpoint->getObject();
		if (($endpointData['targetType'] ?? '') !== GraphqlProxyHandler::TARGET_TYPE) {
			return null;
		}

		$caller = GraphqlProxyHandler::CALLER_CLIENT;
		if ($this->callerIsAdmin() === true) {
			$caller = GraphqlProxyHandler::CALLER_ADMINISTRATOR;
		}

		$operation = (new GraphqlProxyHandler())->check(
			endpointData: $endpointData,
			request: new GraphqlHttpRequest(
				method: $request->getMethod(),
				parameters: $request->getParams(),
				rawBody: $rawBody,
				contentType: (string)$request->getHeader('Content-Type')
			),
			caller: $caller
		);
		if ($operation instanceof JSONResponse === true) {
			return $operation;
		}

		$limited = (new GraphqlOperationLimiter(rateLimits: $this->rateLimitService))->enforce(
			endpointData: $endpointData,
			endpointKey: (string)$endpoint->getUuid(),
			operation: $operation,
			callerKey: $this->graphqlCallerKey(request: $request)
		);

		return $limited ?? $operation;

	}//end governGraphql()

	/**
	 * The source an endpoint proxies to, or the refusal when it belongs to another organisation.
	 *
	 * Unscoped: serving an endpoint resolves the source it proxies; the endpoint
	 * caller may be anonymous. A routed endpoint has no single source: the router
	 * loads and checks each candidate itself.
	 *
	 * @param ObjectEntity $endpoint The endpoint.
	 *
	 * @return ObjectEntity|JSONResponse|null The source, the refusal, or null for a routed endpoint.
	 */
	private function proxiedSource(ObjectEntity $endpoint): ObjectEntity|JSONResponse|null {
		if ($this->upstreamRouter()->routes(endpointData: $endpoint->getObject()) === true) {
			return null;
		}

		$source = $this->orObjectService->find(
			id: $endpoint->getObject()['targetId'] ?? '',
			options: new ObjectFindOptions(register: 'integriq', schema: 'source'),
			_rbac: false,
			_multitenancy: false
		);

		if ($this->sharesOrganisation(endpoint: $endpoint, source: $source) === false) {
			$this->logger->warning(
				'integriq: endpoint ' . $endpoint->getUuid() . ' refused to proxy to a source of another organisation'
			);

			return new JSONResponse(['error' => 'Source not found'], Http::STATUS_NOT_FOUND);
		}

		return $source;

	}//end proxiedSource()

	/**
	 * Who a graphql endpoint's per-operation limit counts against: the resolved consumer, else the client address.
	 *
	 * @param IRequest $request The inbound request.
	 *
	 * @return string `consumer:<uuid>` or `ip:<address>`.
	 *
	 * @spec openspec/changes/archive/2026-11-30-gateway-graphql-and-streaming-protocols/specs/endpoint-runtime/spec.md#requirement-a-graphql-api-is-proxied-with-operation-aware-policies-req-gqlp-001
	 */
	private function graphqlCallerKey(IRequest $request): string {
		$consumer = $this->consumerField()['consumer'] ?? '';
		if ($consumer !== '') {
			return 'consumer:' . $consumer;
		}

		return 'ip:' . $request->getRemoteAddress();

	}//end graphqlCallerKey()

	/**
	 * Whether the signed-in caller is an administrator, who may introspect a graphql endpoint.
	 *
	 * @return bool True for an administrator; false for a consumer or when it cannot be told.
	 *
	 * @spec openspec/changes/archive/2026-11-30-gateway-graphql-and-streaming-protocols/specs/endpoint-runtime/spec.md#requirement-a-graphql-api-is-proxied-with-operation-aware-policies-req-gqlp-001
	 */
	private function callerIsAdmin(): bool {
		try {
			$user = $this->containerInterface->get(IUserSession::class)->getUser();
			return $user !== null && $this->containerInterface->get(IGroupManager::class)->isAdmin($user->getUID()) === true;
		} catch (\Throwable) {
			return false;
		}
	}//end callerIsAdmin()

	/**
	 * Write the operation of a proxied GraphQL call onto its stored call log.
	 *
	 * Adds the two fields to the row the call stored, after its body capture
	 * and redaction, in system context; a failed write is logged and never
	 * changes the answer.
	 *
	 * @param ObjectEntity          $callLog   The call's log entry.
	 * @param GraphqlOperation|null $operation The operation it ran; null for a call that is not GraphQL.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-30-gateway-graphql-and-streaming-protocols/specs/endpoint-runtime/spec.md#requirement-a-graphql-api-is-proxied-with-operation-aware-policies-req-gqlp-001
	 */
	private function recordGraphqlOperation(ObjectEntity $callLog, ?GraphqlOperation $operation): void {
		$uuid = (string)$callLog->getUuid();
		if ($operation === null || $uuid === '') {
			return;
		}

		try {
			$this->writeGraphqlOperation(uuid: $uuid, operation: $operation);
		} catch (\Throwable $e) {
			$this->logger->warning('integriq: could not record the GraphQL operation on call log ' . $uuid . ': ' . $e->getMessage());
		}

	}//end recordGraphqlOperation()

	/**
	 * Merge the operation fields into the stored call log row, in system context.
	 *
	 * @param string           $uuid      The call log uuid.
	 * @param GraphqlOperation $operation The operation it ran.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-30-gateway-graphql-and-streaming-protocols/specs/endpoint-runtime/spec.md#requirement-a-graphql-api-is-proxied-with-operation-aware-policies-req-gqlp-001
	 */
	private function writeGraphqlOperation(string $uuid, GraphqlOperation $operation): void {
		// System context: the call log is admin-only, and the gateway caller may be anonymous.
		$stored = $this->orObjectService->find(
			id: $uuid,
			options: new ObjectFindOptions(register: 'integriq', schema: 'call_log'),
			_rbac: false,
			_multitenancy: false
		);
		if ($stored === null) {
			return;
		}

		$this->orObjectService->saveObject(
			object: array_merge(
				$stored->getObject(),
				['graphqlOperationType' => $operation->type, 'graphqlOperationName' => ($operation->name ?? '')]
			),
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: 'integriq', schema: 'call_log'),
				uuid: $uuid,
				policy: new SavePolicy(silent: true, validation: false)
			),
			_rbac: false,
			_multitenancy: false
		);

	}//end writeGraphqlOperation()

	/**
	 * The answer to a live call whose paced turn was too far away: 429 with
	 * `Retry-After`, the seconds until its turn (REQ-RLPC-002).
	 *
	 * @param int $retryAfter The seconds until the call's turn.
	 *
	 * @return JSONResponse The 429.
	 *
	 * @spec openspec/changes/archive/2026-11-25-sources-outbound-rate-limit-pacing/specs/http-call-engine/spec.md#requirement-a-live-call-waits-briefly-background-work-waits-for-the-window-req-rlpc-002
	 */
	private function pacedRefusal(int $retryAfter): JSONResponse {
		return new JSONResponse(
			['error' => 'The source behind this endpoint is busy. Try again later.'],
			Http::STATUS_TOO_MANY_REQUESTS,
			['Retry-After' => (string)max(1, $retryAfter)]
		);
	}//end pacedRefusal()

	/**
	 * Send the request to the source through CallService, or to the target the router picks.
	 *
	 * @param bool                       $routed       Whether the endpoint has several targets.
	 * @param ObjectEntity               $endpoint     The endpoint.
	 * @param mixed                      $source       The source, when not routed.
	 * @param IRequest                   $request      The incoming request.
	 * @param ForwardedRequest           $forwarded    The upstream path, forwarded headers and raw body.
	 * @param ExecutionTraceContext|null $trace        The active execution trace.
	 *
	 * @return mixed The call log, or the router's own answer.
	 *
	 * @throws PerUserAccountNotConnectedException When a per-user source's caller has no connected account.
	 *
	 * @spec openspec/changes/archive/2026-11-30-sources-per-user-oauth/specs/http-call-engine/spec.md#requirement-a-user-without-a-connected-account-is-sent-to-connect-it-req-puoa-002
	 */
	private function proxyCall(
		bool $routed,
		ObjectEntity $endpoint,
		mixed $source,
		IRequest $request,
		ForwardedRequest $forwarded,
		?ExecutionTraceContext $trace,
	): mixed {
		if ($routed === true) {
			return $this->upstreamRouter()->call(
				request: new UpstreamRequest(
					endpoint: $endpoint,
					method: $request->getMethod(),
					upstreamPath: $forwarded->upstreamPath,
					parameters: $request->getParams(),
					headers: $forwarded->headers,
					rawBody: $forwarded->rawBody,
					consumer: $this->authorizationService->getResolvedConsumer()?->getUuid()
				),
				trace: $trace
			);
		}

		return $this->callService->call(
			source: $source,
			endpoint: $forwarded->upstreamPath,
			method: $request->getMethod(),
			config: [
				// Caller input travels unrendered (iq-a-f2): the call config is
				// a Twig template rendered with the source's secrets in context.
				CallServiceInterface::CALLER_INPUT => [
					'query' => $request->getParams(),
					'headers' => $forwarded->headers,
					'body' => $forwarded->rawBody,
				],
				// A gateway call is live: it waits only briefly for a paced turn (REQ-RLPC-002).
				'pacing' => 'live',
			],
			trace: $trace
		);
	}//end proxyCall()

	/**
	 * Point an A2A agent card at the gateway when the call asked for one.
	 *
	 * Any other answer of an `a2a` endpoint is handed on as it came.
	 *
	 * @param array             $answer The proxied answer as the caller may see it.
	 * @param ObjectEntity|null $source The source holding the agent.
	 * @param string            $path   The path the endpoint was called on.
	 *
	 * @return array The answer, its card body rewritten.
	 *
	 * @spec openspec/changes/archive/2026-11-17-gateway-a2a-agent-card/specs/endpoint-runtime/spec.md#requirement-an-a2a-agents-card-points-at-the-gateway-req-a2a-001
	 */
	private function pointAgentCardAtGateway(array $answer, ?ObjectEntity $source, string $path): array {
		$rewriter = new A2aAgentCardRewriter();
		if ($source === null || $rewriter->isCardPath(path: $path) === false || array_key_exists('body', $answer) === false) {
			return $answer;
		}

		$answer['body'] = $rewriter->rewrite(
			body: $answer['body'],
			agentAddress: (string)($source->getObject()['location'] ?? ''),
			gatewayAddress: $rewriter->gatewayAddress(
				endpointBase: rtrim($this->urlGenerator->getBaseUrl(), '/') . '/apps/integriq/api/endpoint',
				path: $path
			)
		);

		return $answer;
	}//end pointAgentCardAtGateway()

	/**
	 * Whether an endpoint may proxy to a source: both belong to the same
	 * organisation, or either carries none (an object created before
	 * multitenancy was configured).
	 *
	 * @param ObjectEntity      $endpoint The endpoint being served.
	 * @param ObjectEntity|null $source   The source it targets.
	 *
	 * @return bool False when the source belongs to another organisation.
	 *
	 * @spec openspec/changes/archive/2026-11-17-integriq-tenant-scoping/specs/tenant-scoping/spec.md#requirement-a-user-only-reaches-their-own-organisations-integriq-objects-req-ten-001
	 */
	private function sharesOrganisation(ObjectEntity $endpoint, ?ObjectEntity $source): bool {
		return $this->sameOrganisation(first: $this->organisationOf(object: $endpoint), second: $this->organisationOf(object: $source));
	}//end sharesOrganisation()

	/**
	 * Check one message against the endpoint's message schema for that direction (REQ-MSV-002).
	 *
	 * A declared validation is never skipped: without the gate, mode refuse
	 * answers 500 and mode record logs that nothing was checked.
	 *
	 * @param array  $endpointData The endpoint object.
	 * @param string $direction    EndpointMessageGate::REQUEST or ::RESPONSE.
	 * @param mixed  $body         The message.
	 * @param array  $context      The method, path and, for an answer, its status.
	 *
	 * @return JSONResponse|array|null A refusal, a finding for the call log, or null when it passes.
	 *
	 * @spec openspec/specs/message-schema-validation/spec.md#requirement-an-endpoint-validates-its-request-and-its-proxied-answer-req-msv-002
	 */
	private function validateMessage(array $endpointData, string $direction, mixed $body, array $context): JSONResponse|array|null {
		if ((string)($endpointData['validation'][$direction]['messageSchema'] ?? '') === '') {
			return null;
		}

		if ($this->messageGate === null) {
			$this->logger->error('[integriq] an endpoint declares message validation but the validator is not available; nothing was checked');
			if (($endpointData['validation']['mode'] ?? 'record') === 'refuse') {
				return new JSONResponse(['error' => 'The message could not be checked against its message schema'], Http::STATUS_INTERNAL_SERVER_ERROR);
			}

			return null;
		}

		$outcome = $this->messageGate->check(endpointData: $endpointData, direction: $direction, body: $body, context: $context);
		if ($outcome === null || $outcome->isValid() === true) {
			return null;
		}

		if ($this->messageGate->refuses(endpointData: $endpointData) === true) {
			return $this->messageGate->refusal(outcome: $outcome, direction: $direction);
		}

		return $this->messageGate->finding(outcome: $outcome, direction: $direction, endpointData: $endpointData);
	}//end validateMessage()

	/**
	 * Build the template context the upstream path is rendered against
	 * (ocon#1069).
	 *
	 * Three named scopes, plus a flattened view so a path may simply say
	 * `{owner}`:
	 *
	 *  - `path`       — the endpoint's OWN named inbound segments, resolved by
	 *                   {@see getPathParameters()} against the request path.
	 *                   Keys are trimmed, because that helper leaves the
	 *                   surrounding whitespace of a `{{ id }}` segment on them.
	 *  - `parameters` — the request's query/form parameters.
	 *  - `body`       — the decoded JSON request body, when the body is a JSON
	 *                   object. A non-JSON or non-object body yields an empty
	 *                   scope rather than a guess.
	 *
	 * Precedence in the flattened view is body < parameters < path: the most
	 * specific, most structural source wins. The three named scopes are merged
	 * in LAST so a caller cannot shadow them with a body key called `path`.
	 *
	 * The source object is deliberately NOT in the context — see
	 * {@see CallService::renderEndpointPath()} for why a URL is the wrong place
	 * for anything a Source holds.
	 *
	 * @param array $endpointData The endpoint's object data.
	 * @param IRequest $request The inbound request.
	 * @param string $path The inbound sub-path.
	 * @param string $rawBody The raw request body.
	 *
	 * @return array The rendering context.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	private function buildUpstreamPathContext(
		array $endpointData,
		IRequest $request,
		string $path,
		string $rawBody,
	): array {
		$pathParameters = [];
		foreach ($this->getPathParameters(endpointArray: ($endpointData['endpointArray'] ?? []), path: $path) as $key => $value) {
			$pathParameters[trim((string)$key)] = $value;
		}

		$parameters = $request->getParams();

		$body = [];
		if (trim($rawBody) !== '') {
			$decoded = json_decode($rawBody, true);
			if (is_array($decoded) === true) {
				$body = $decoded;
			}
		}

		return array_merge(
			$body,
			$parameters,
			$pathParameters,
			[
				'path' => $pathParameters,
				'parameters' => $parameters,
				'body' => $body,
			]
		);

	}//end buildUpstreamPathContext()

	/**
	 * Generates url based on available endpoints for the object type.
	 *
	 * @param string $id The id of the object to generate an url for.
	 * @param \OCA\OpenRegister\Db\SchemaMapper $schemaMapper The mapper to get schemas
	 * @param int|null $register The register of the object (aids performance).
	 * @param int|null $schema The schema of the object (aids performance).
	 * @param array $parentIds The ids of the main object on subobjects.
	 *
	 * @return string The generated url.
	 * @throws ContainerExceptionInterface
	 * @throws NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	public function generateEndpointUrl(
		string $id,
		\OCA\OpenRegister\Db\SchemaMapper $schemaMapper,
		?int $register = null,
		?int $schema = null,
		array $parentIds = [],
	): string {
		if ($register === null) {
			$object = $this->objectService->getOpenRegisters()->getMapper('objectEntity')->find($id);
			$register = $object->getRegister();
			$schema = $object->getSchema();
		}

		$epEntity = $this->getEndpointFor(target: "$register/$schema");
		if ($epEntity === null) {
			return $id;
		}

		$location = ($epEntity->getObject())['endpointArray'] ?? [];

		// Determine schema title (lowercased).
		$schemaTitle = strtolower($schemaMapper->find($schema)->getTitle());

		// Use first parentId if available.
		$parentId = ($parentIds[0] ?? null);

		// A sub endpoint names its parent with a {{<schema title>_id}} placeholder;
		// its {{id}} then takes the parent id when there is one.
		$placeholders = $this->endpointPlaceholders(location: $location);
		$idValue = $id;
		if ($parentId !== null && in_array("{$schemaTitle}_id", $placeholders, true) === true) {
			$idValue = $parentId;
		}

		$values = ['id' => $idValue, "{$schemaTitle}_id" => $id];
		foreach ($placeholders as $key => $placeholder) {
			if (array_key_exists($placeholder, $values) === true) {
				$location[$key] = $values[$placeholder];
			}
		}

		$path = implode(separator: '/', array: $location);
		return $this->urlGenerator->getBaseUrl() . '/apps/integriq/api/endpoint/' . $path;
	}//end generateEndpointUrl()

	/**
	 * The endpoint url of an object already loaded, without loading it again to read its register and schema.
	 *
	 * @param ObjectEntity $object The object.
	 *
	 * @return string The endpoint url, or the object's id when no GET endpoint serves its schema.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	private function selfEndpointUrl(ObjectEntity $object): string {
		$register = $object->getRegister();
		$schema = $object->getSchema();
		if (is_numeric($register) === false || is_numeric($schema) === false) {
			return $this->generateEndpointUrl(id: $object->getUuid(), schemaMapper: $this->schemaMapper);
		}

		return $this->generateEndpointUrl(
			id: $object->getUuid(),
			schemaMapper: $this->schemaMapper,
			register: (int)$register,
			schema: (int)$schema
		);
	}//end selfEndpointUrl()

	/**
	 * The GET endpoint serving one register/schema target, read once per service instance.
	 *
	 * @param string $target The "<register>/<schema>" target id.
	 *
	 * @return ObjectEntity|null The endpoint, or null when no GET endpoint serves the target.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	private function getEndpointFor(string $target): ?ObjectEntity {
		if (array_key_exists($target, $this->getEndpointByTarget) === false) {
			$this->getEndpointByTarget[$target] = $this->findGetEndpointFor(target: $target);
		}

		return $this->getEndpointByTarget[$target];
	}//end getEndpointFor()

	/**
	 * The GET endpoint serving one register/schema target, preferring one whose path has an {{id}} part.
	 *
	 * @param string $target The "<register>/<schema>" target id.
	 *
	 * @return ObjectEntity|null The endpoint, or null when no GET endpoint serves the target.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	private function findGetEndpointFor(string $target): ?ObjectEntity {
		$epMatches = $this->orObjectService->findAll(
			config: [
				'filters' => [
					'register' => 'integriq',
					'schema' => 'endpoint',
					'targetId' => $target,
					'method' => 'GET',
				],
			],
			_rbac: false,
			_multitenancy: false
		);
		$endpoints = $epMatches['results'] ?? $epMatches;

		if (count($endpoints) === 0) {
			return null;
		}

		foreach ($endpoints as $epEntity) {
			if (in_array(needle: '{{id}}', haystack: ($epEntity->getObject()['endpointArray'] ?? [])) === true) {
				return $epEntity;
			}
		}

		return $endpoints[0];
	}//end findGetEndpointFor()

	/**
	 * The trimmed {{placeholder}} names in an endpoint path, keyed by their position.
	 *
	 * @param array $location The endpoint path parts.
	 *
	 * @return array<int|string, string>
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	private function endpointPlaceholders(array $location): array {
		$placeholders = [];
		foreach ($location as $key => $part) {
			if (preg_match('#{{([^}]+)}}#', $part, $matches) === 1) {
				$placeholders[$key] = trim($matches[1]);
			}
		}

		return $placeholders;
	}//end endpointPlaceholders()

	/**
	 * Saves object to OpenRegister.
	 *
	 * @param ObjectEntity $rule The save_object rule to apply.
	 * @param array $data The current rule data envelope (body/headers/parameters).
	 *
	 * @return array The updated $data with the saved object merged into the body.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function processSaveObjectRule(ObjectEntity $rule, array $data): array {
		$configuration = $rule->getObject()['configuration'] ?? [];
		$register = $configuration['save_object']['register'];
		$schema = $configuration['save_object']['schema'];
		$mapping = $configuration['save_object']['mapping'] ?? null;

		if (isset($mapping) === true) {
			$data = $this->processMapping(rule: $rule, mapping: $this->mappingService->getMapping($mapping), data: $data);
		}

		$data['body'] = $this->orObjectService->saveObject(
			object: $data['body'],
			options: RegisterSave::options(register: $register, schema: $schema)
		);

		return $data;
	}//end processSaveObjectRule()

	/**
	 * Processes rules for an endpoint request.
	 *
	 * The run carries the endpoint, request and timing, and optionally the object id, the
	 * flow token, the resume order of a suspended `approval` rule (design.md Decision 3:
	 * rules up to it already ran), the active execution trace (one step per evaluated rule,
	 * execution-trace REQ-002, rule-pipeline REQ-RULE-010; without one the pipeline runs
	 * untraced) and the dry-run flag (write-shaped rule types record a `skipped_dry_run`
	 * step instead of writing, rule-pipeline REQ-RULE-011).
	 *
	 * @param EndpointRuleDispatch $context The rule pipeline run.
	 * @param array                $data    Current request data envelope.
	 *
	 * @return array|JSONResponse Returns modified data or error response if rule fails.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 * @spec openspec/specs/approval-workflow/spec.md#requirement-resume-on-approval-req-003
	 * @spec openspec/specs/rule-pipeline/spec.md#requirement-trace-step-emission-during-rule-pipeline-execution-req-rule-010
	 * @spec openspec/specs/rule-pipeline/spec.md#requirement-dry-run-mode-suppresses-write-shaped-rule-dispatch-req-rule-011
	 */
	private function processRules(EndpointRuleDispatch $context, array $data): array|Response {
		$rules = $context->endpointData['rules'] ?? [];
		if (empty($rules) === true) {
			return $data;
		}

		try {
			// Get all rules at once and sort by order.
			$ruleEntities = array_filter(
				array_map(
					fn ($ruleId) => $this->getRuleById(id: $ruleId),
					$rules
				)
			);
			usort($ruleEntities, fn ($a, $b) => (($a->getObject())['order'] ?? 0) - (($b->getObject())['order'] ?? 0));

			foreach ($ruleEntities as $rule) {
				$context->rule = $rule;
				$data = $this->applyEndpointRule(context: $context, data: $data);
				if ($data instanceof JSONResponse === true || $data instanceof DataDownloadResponse === true) {
					return $data;
				}
			}

			return $this->withoutExtendedInput(data: $data);
		} catch (Exception $e) {
			$this->logger->error('Error processing rules: ' . $e->getMessage());
			return new JSONResponse(['error' => 'Rule processing failed'], 500);
		}//end try
	}//end processRules()

	/**
	 * Drop the extended input from the request body once the rules have run.
	 *
	 * A save_object rule leaves an ObjectEntity as body, which is not an array, so only an
	 * array body is touched.
	 *
	 * @param array $data Request data envelope after the rule pipeline.
	 *
	 * @return array The envelope without the extended input.
	 */
	private function withoutExtendedInput(array $data): array {
		if (isset($data['body']) === true && is_array($data['body']) === true) {
			unset($data['body']['_extendedInput']);
		}

		return $data;
	}//end withoutExtendedInput()

	/**
	 * Apply one rule of an endpoint's rule pipeline, unless it is skipped.
	 *
	 * A rule is skipped when a resumed run already ran it, when its conditions fail or
	 * its timing does not match, and, for write-shaped types, under a dry run
	 * (rule-pipeline REQ-RULE-011). Every skip but the resume one adds a trace step.
	 *
	 * @param EndpointRuleDispatch $context The pipeline run, with the rule to apply.
	 * @param mixed                $data    The request data envelope.
	 *
	 * @return mixed The data after the rule, or the response that ends the pipeline.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#requirement-trace-step-emission-during-rule-pipeline-execution-req-rule-010
	 * @spec openspec/specs/rule-pipeline/spec.md#requirement-dry-run-mode-suppresses-write-shaped-rule-dispatch-req-rule-011
	 */
	private function applyEndpointRule(EndpointRuleDispatch $context, mixed $data): mixed {
		$rule = $context->rule;
		$ruleData = $rule->getObject();
		$logicResult = null;

		// Resume: rules at or before the suspended approval rule's order already ran.
		if ($context->resumeAfterOrder !== null && (($ruleData['order'] ?? 0) <= $context->resumeAfterOrder)) {
			return $data;
		}

		$data['flowToken'] = $context->flowToken->__serialize();

		$conditionsPassed = $this->checkRuleConditions(rule: $rule, data: $data, logicResult: $logicResult);
		$timingMatches = (($ruleData['timing'] ?? 'before') === $context->timing);
		if ($conditionsPassed === false || $timingMatches === false) {
			$this->logger->info(
				'Rule condition check failed for endpoint ' . ($context->endpointData['name'] ?? '')
				. ' and rule ' . ($ruleData['name'] ?? '')
				. ' of type: ' . ($ruleData['type'] ?? '')
			);
			$this->addRuleStep(context: $context, step: ['name' => ($ruleData['name'] ?? ($ruleData['type'] ?? 'rule')), 'status' => 'skipped']);

			return $data;
		}

		$data['logicResult'] = $logicResult;
		if (is_string($logicResult) === true && json_decode(json: $logicResult, associative: true) !== null) {
			$data['logicResult'] = json_decode($logicResult, true);
		}

		$this->logger->info(
			'Applying rule for endpoint ' . ($context->endpointData['name'] ?? '')
			. ' with rule ' . ($ruleData['name'] ?? '')
			. ' of type ' . ($ruleData['type'] ?? '')
		);

		// At this moment, setting flowToken in $data when processing rules will result in data contamination.
		unset($data['flowToken']);

		$ruleType = ($ruleData['type'] ?? '');

		// The `synchronization` type handles a dry run itself, so it is not in the suppressed set.
		if ($context->dryRun === true && in_array($ruleType, self::DRY_RUN_SUPPRESSED_RULE_TYPES, true) === true) {
			$this->addRuleStep(context: $context, step: ['name' => ($ruleData['name'] ?? $ruleType), 'status' => 'skipped_dry_run']);

			return $data;
		}

		return $this->runEndpointRule(context: $context, data: $data);
	}//end applyEndpointRule()

	/**
	 * Run one rule, trace it, and turn a failure into an error response.
	 *
	 * @param EndpointRuleDispatch $context The pipeline run, with the rule to run.
	 * @param mixed                $data    The request data envelope.
	 *
	 * @return mixed The rule result, or the response that ends the pipeline.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#requirement-trace-step-emission-during-rule-pipeline-execution-req-rule-010
	 */
	private function runEndpointRule(EndpointRuleDispatch $context, mixed $data): mixed {
		$ruleData = $context->rule->getObject();
		$ruleType = ($ruleData['type'] ?? '');
		$ruleStepStart = microtime(true);
		if ($ruleType === 'authentication') {
			$context->noteAuthHeaders(ruleData: $ruleData);
		}

		try {
			$result = $this->dispatchEndpointRule(context: $context, data: $data);
		} catch (Exception $e) {
			return $this->failEndpointRule(context: $context, failure: ['exception' => $e, 'startedAt' => $ruleStepStart]);
		}//end try

		if ($ruleType === 'authentication' && $result instanceof JSONResponse === true && $result->getStatus() >= 400) {
			return $this->denyEndpointRule(context: $context, denial: ['input' => $data, 'response' => $result, 'startedAt' => $ruleStepStart]);
		}

		$this->traceRuleSuccess(context: $context, io: ['input' => $data, 'output' => $result, 'startedAt' => $ruleStepStart]);

		if ($result instanceof JSONResponse === true || $result instanceof DataDownloadResponse === true) {
			return $result;
		}

		$this->logger->info(
			'Successfully applied rule for endpoint ' . ($context->endpointData['name'] ?? '')
			. ' with rule ' . ($ruleData['name'] ?? '')
			. ' of type ' . $ruleType
		);

		return $result;
	}//end runEndpointRule()

	/**
	 * Log a failed rule, add its `error` step and end the pipeline with a 500.
	 *
	 * @param EndpointRuleDispatch $context The pipeline run, with the failed rule.
	 * @param array                $failure The `exception` and the rule's `startedAt` microtime.
	 *
	 * @return JSONResponse The error response that ends the pipeline.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#requirement-trace-step-emission-during-rule-pipeline-execution-req-rule-010
	 */
	private function failEndpointRule(EndpointRuleDispatch $context, array $failure): JSONResponse {
		$ruleData = $context->rule->getObject();
		$ruleType = ($ruleData['type'] ?? '');
		$message = $failure['exception']->getMessage();
		$this->logger->error(
			'Failed to apply rule for endpoint ' . ($context->endpointData['name'] ?? '')
			. ' with rule ' . ($ruleData['name'] ?? '')
			. ' of type ' . $ruleType
			. '. With error message: ' . $message
		);
		$this->addRuleStep(
			context: $context,
			step: [
				'name' => ($ruleData['name'] ?? $ruleType),
				'status' => 'error',
				'output' => [
					'endpoint' => ($context->endpointData['name'] ?? null),
					'rule' => ($ruleData['name'] ?? null),
					'ruleType' => $ruleType,
					'message' => $message,
				],
				'startedAtMicrotime' => $failure['startedAt'],
				'finishedAtMicrotime' => microtime(true),
			]
		);

		return new JSONResponse(['error' => 'Rule processing failed'], 500);
	}//end failEndpointRule()

	/**
	 * Log an authentication rule's refusal and trace it as an `error` step.
	 *
	 * A denial used to be traced as `success` and returned before the only
	 * log line, so a refused caller left no trace of the refusal (integriq#2728).
	 *
	 * @param EndpointRuleDispatch $context The pipeline run, with the authentication rule.
	 * @param array                $denial  The rule's `input`, the refusing `response` and its `startedAt` microtime.
	 *
	 * @return JSONResponse The refusal, unchanged.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#requirement-trace-step-emission-during-rule-pipeline-execution-req-rule-010
	 */
	private function denyEndpointRule(EndpointRuleDispatch $context, array $denial): JSONResponse {
		$ruleData = $context->rule->getObject();
		$response = $denial['response'];
		$this->logger->info(
			'Authentication rule ' . ($ruleData['name'] ?? '')
			. ' refused a call to endpoint ' . ($context->endpointData['name'] ?? '')
			. ' with status ' . $response->getStatus()
		);

		$input = [];
		if (is_array($denial['input']) === true) {
			$input = $denial['input'];
		}

		$responseData = $response->getData();
		$error = null;
		if (is_array($responseData) === true) {
			$error = ($responseData['error'] ?? null);
		}

		$this->addRuleStep(
			context: $context,
			step: [
				'name' => ($ruleData['name'] ?? 'authentication'),
				'status' => 'error',
				'input' => (new SensitiveFieldRegistry())->redactArray(data: $input, extraExactNames: $context->authHeaderSpellings()),
				'output' => [
					'endpoint' => ($context->endpointData['name'] ?? null),
					'rule' => ($ruleData['name'] ?? null),
					'ruleType' => 'authentication',
					'statusCode' => $response->getStatus(),
					'error' => $error,
				],
				'startedAtMicrotime' => $denial['startedAt'],
				'finishedAtMicrotime' => microtime(true),
			]
		);

		return $response;
	}//end denyEndpointRule()

	/**
	 * Add the `success` step of a rule, with its input and output redacted, when the run is traced.
	 *
	 * @param EndpointRuleDispatch $context The pipeline run, with the rule that ran.
	 * @param array                $io      The rule's `input` and `output` (traced as empty when not an array), and its `startedAt` microtime.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#requirement-trace-step-emission-during-rule-pipeline-execution-req-rule-010
	 */
	private function traceRuleSuccess(EndpointRuleDispatch $context, array $io): void {
		if ($context->trace === null) {
			return;
		}

		$ruleData = $context->rule->getObject();
		$redactor = new SensitiveFieldRegistry();
		$ruleStepInputData = [];
		if (is_array($io['input']) === true) {
			$ruleStepInputData = $io['input'];
		}

		$ruleStepOutputData = [];
		if (is_array($io['output']) === true) {
			$ruleStepOutputData = $io['output'];
		}

		$this->addRuleStep(
			context: $context,
			step: [
				'name' => ($ruleData['name'] ?? ($ruleData['type'] ?? '')),
				'status' => 'success',
				'input' => $redactor->redactArray(data: $ruleStepInputData, extraExactNames: $context->authHeaderSpellings()),
				'output' => $redactor->redactArray(data: $ruleStepOutputData, extraExactNames: $context->authHeaderSpellings()),
				'startedAtMicrotime' => $io['startedAt'],
				'finishedAtMicrotime' => microtime(true),
			]
		);
	}//end traceRuleSuccess()

	/**
	 * Add a `rule` trace step for the pipeline run, when it is traced.
	 *
	 * @param EndpointRuleDispatch $context The pipeline run.
	 * @param array                $step    The step `name`, `status` and further addStep() arguments by name.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#requirement-trace-step-emission-during-rule-pipeline-execution-req-rule-010
	 */
	private function addRuleStep(EndpointRuleDispatch $context, array $step): void {
		if ($context->trace === null) {
			return;
		}

		$context->trace->addStep(
			type: 'rule',
			name: $step['name'],
			status: $step['status'],
			detail: array_merge(['timing' => $context->timing], array_diff_key($step, ['name' => true, 'status' => true]))
		);
	}//end addRuleStep()

	/**
	 * Call the handler of a rule type.
	 *
	 * @param EndpointRuleDispatch $context The pipeline run, with the rule to dispatch.
	 * @param mixed                $data    The request data envelope.
	 *
	 * @return mixed The handler's result.
	 *
	 * @throws Exception When the rule type is not supported, or the handler fails.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function dispatchEndpointRule(EndpointRuleDispatch $context, mixed $data): mixed {
		$rule = $context->rule;
		$ruleType = ($rule->getObject()['type'] ?? '');
		$flowToken = $context->flowToken;
		$handlers = [
			'save_object' => fn () => $this->processSaveObjectRule(rule: $rule, data: $data),
			'authentication' => fn () => $this->processAuthenticationRule(
				rule: $rule,
				data: $data,
				endpointPath: trim((string)($context->endpointData['endpoint'] ?? ''), '/')
			),
			'error' => fn () => $this->processErrorRule(rule: $rule, data: $data),
			'mapping' => fn () => $this->processMappingRule(rule: $rule, data: $data),
			'synchronization' => fn () => $this->processSyncRule(
				rule: $rule,
				data: $data,
				flowToken: $flowToken,
				trace: $context->trace,
				dryRun: $context->dryRun
			),
			'javascript' => fn () => $this->processJavaScriptRule(rule: $rule, data: $data),
			'script' => fn () => $this->processScriptRule(context: $context, data: $data),
			'fileparts_create' => fn () => $this->processFilePartRule(context: $context, data: $data),
			'filepart_upload' => fn () => $this->processFilePartUploadRule(context: $context, data: $data),
			'download' => fn () => $this->processDownloadRule(context: $context, data: $data),
			'extend_input' => fn () => $this->processExtendInputRule(rule: $rule, data: $data),
			'extend_external_input' => fn () => $this->ruleService->extendExternalUrl(rule: $rule, data: $data),
			'audit_trail' => fn () => $this->processAuditTrailRule(context: $context, data: $data),
			'write_file' => fn () => $this->processWriteFileRule(context: $context, data: $data),
			'locking' => fn () => $this->processLockingRule(context: $context, data: $data),
			'override' => fn () => $this->processOverrideRule(context: $context, data: $data),
			'webhook_signature' => fn () => $this->processWebhookSignatureRule(context: $context, data: $data),
			'custom' => fn () => $this->processCustomRule(rule: $rule, data: $data),
			'composite_fanout' => fn () => $this->processCompositeFanoutRule(rule: $rule, data: $data),
			'referentienummer' => fn () => $this->processReferenceNumberRule(rule: $rule, data: $data),
			'avg_bsn_policy' => fn () => $this->processAvgBsnPolicyRule(context: $context, data: $data),
			'selfurl_hal' => fn () => $this->processSelfUrlHalRule(context: $context, data: $data),
			'approval' => fn () => $this->processApprovalRule(context: $context),
			'flow' => fn () => $this->processFlowRule(rule: $rule, data: $data),
		];

		if (is_string($ruleType) === false || isset($handlers[$ruleType]) === false) {
			throw new Exception('Unsupported rule type: ' . $ruleType);
		}

		return $handlers[$ruleType]();
	}//end dispatchEndpointRule()

	/**
	 * This rule, that only can be run on timing 'after' overrides the content of a written object by the updated contents in the flow token.
	 *
	 * @param EndpointRuleDispatch $context The pipeline run, with the object to override.
	 * @param array                $data    The data from the flow token.
	 *
	 * @return array The updated object.
	 *
	 * @throws ContainerExceptionInterface
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws NotFoundExceptionInterface
	 * @throws \OCP\DB\Exception
	 * @throws \TypeError When the run has no object id.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function processOverrideRule(EndpointRuleDispatch $context, array $data): array {
		$objectId = $context->requiredObjectId();

		$this->objectService->getOpenRegisters()->clearCurrents();
		$object = $this->objectService->getOpenRegisters()->getMapper('objectEntity')->find($objectId);
		$object->setObject($data['body']);
		$object = $this->objectService->getOpenRegisters()->saveObject(
			object: $object,
			options: RegisterSave::options(register: $object->getRegister(), schema: $object->getSchema(), uuid: $object->getUuid())
		);
		$this->objectService->getOpenRegisters()->clearCurrents();

		$data['body'] = $object->jsonSerialize();

		return $data;
	}//end processOverrideRule()

	/**
	 * `approval` rule action type: suspend the pipeline for human sign-off
	 * (rule-pipeline REQ-RULE-008 / approval-workflow REQ-001). Valid only
	 * for `timing: before` — a `before`-phase rule dispatches here because
	 * `processRules()`'s own `$timingMatches` check already filters out
	 * `after`-configured rules during a `before` run; an `approval` rule
	 * mis-configured `timing: after` still reaches this method during an
	 * `after` run (its own timing matches the loop's phase there), so the
	 * explicit `timing !== 'before'` guard below is what actually rejects
	 * that misconfiguration (design.md Decision 1).
	 *
	 * @param EndpointRuleDispatch $context The pipeline run: the `approval` rule whose conditions passed,
	 *                                      the endpoint whose pipeline is suspending, the in-flight
	 *                                      flow token, the phase being run and the trace, which is
	 *                                      carried into the persisted `approval_request.snapshot` so
	 *                                      resume appends to the SAME trace (execution-trace REQ-004's
	 *                                      approval-resume continuation).
	 *
	 * @return JSONResponse HTTP 202 with the approval_request id and a status-polling URL.
	 *
	 * @throws Exception When configured with `timing: after` (invalid configuration).
	 * @throws \TypeError When the run has no flow token.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#requirement-approval-rule-action-type-suspends-the-pipeline-req-rule-008
	 * @spec openspec/specs/approval-workflow/spec.md#requirement-endpoint-rule-pipeline-suspension-on-approval-action-req-001
	 * @spec openspec/specs/execution-trace/spec.md#requirement-trace-persistence-as-one-execution-trace-object-per-execution-req-004
	 */
	private function processApprovalRule(EndpointRuleDispatch $context): JSONResponse {
		$flowToken = $context->requiredFlowToken();
		if ($context->timing !== 'before') {
			throw new Exception('approval rule type only supports timing: before (pre-write gating)');
		}

		$approvalRequest = $this->approvalService->suspend(
			endpoint: $context->endpoint,
			rule: $context->rule,
			flowToken: $flowToken,
			trace: $context->trace,
			extraHeaders: $context->authHeaders
		);

		return new JSONResponse(
			data: [
				'status' => 'pending_approval',
				'approvalRequestId' => $approvalRequest->getUuid(),
				'statusUrl' => $this->urlGenerator->linkToRouteAbsolute(
					'integriq.approvals.show',
					['id' => $approvalRequest->getUuid()]
				),
			],
			statusCode: 202
		);

	}//end processApprovalRule()

	/**
	 * `flow` rule action type: run a `flow` synchronously mid-pipeline
	 * (rule-pipeline REQ-RULE-009). Valid for either `timing` — a flow can
	 * be a pre-write side-effect (`before`) or a post-write follow-up
	 * (`after`), matching `synchronization`/`mapping`'s own either-timing
	 * validity. Adds one new dispatch entry only — REQ-RULE-001's
	 * ordering/condition/short-circuit contract is unchanged, and the
	 * pipeline's `$data` passes through unmodified (a flow's effects
	 * happen via its OWN steps calling their OWN target services, not by
	 * mutating this rule's `$data`).
	 *
	 * @param ObjectEntity $rule The `flow` rule whose conditions passed.
	 * @param array $data The current pipeline data, passed as the flow's initial input.
	 *
	 * @return array|JSONResponse The unmodified `$data` (a flow rule never rewrites pipeline data),
	 *                            or the 401 when nobody authenticated the call: no run starts then.
	 *
	 * @throws Exception When `configuration.flow` is missing/unresolvable, or the flow
	 *                   run ends `failed`/`stopped`/`dead_letter` — surfaced through
	 *                   `processRules()`'s existing rule-failure contract (matching the
	 *                   `approval`/`error` rule types' precedent; no new pipeline-level
	 *                   failure mode is introduced), or the engine refuses the run
	 *                   (no authenticated consumer, not the consumer's flow, unpublished).
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#requirement-flow-rule-action-type-triggers-a-flow-run-req-rule-009
	 * @spec openspec/changes/archive/2026-12-07-retire-integriq-flow-schema/tasks.md#3-retire-the-runner
	 */
	private function processFlowRule(ObjectEntity $rule, array $data): array|JSONResponse {
		$config = $rule->getObject()['configuration'] ?? [];
		$flowId = trim((string)($config['flow'] ?? ''));

		if ($flowId === '') {
			throw new Exception('flow rule type requires configuration.flow (the id of the flow to run)');
		}

		// The endpoint's authentication already made the consumer's account the
		// session user, so the flow runs as that consumer (decision 30 Nov 2026,
		// option (b)). An unauthenticated call has none: it is refused here with a
		// 401, before the engine is asked, so no run starts (REQ-RULE-009).
		$refusal = $this->flowCallerRefusal(data: $data);
		if ($refusal !== null) {
			return $refusal;
		}

		$answer = $this->engineFlowRunner->run(flowId: $flowId, triggerSource: 'endpoint', subject: $data);
		$status = (int)($answer['status'] ?? 0);

		if ($status === 404) {
			throw new Exception('flow rule: referenced flow not found: ' . $flowId);
		}

		if ($status !== 200) {
			$answered = (array)($answer['data'] ?? []);
			if (isset($answered['status']) === true && is_string($answered['status']) === true) {
				throw new Exception('flow rule: flow run ended with status "' . $answered['status'] . '"');
			}

			throw new Exception('flow rule: flow run refused: ' . (string)($answer['reason'] ?? ($answered['error'] ?? $status)));
		}

		$this->flowRuleRan = true;

		return $data;
	}//end processFlowRule()

	/**
	 * The 401 for a call to a `flow` rule that runs as nobody, or null when it
	 * runs as an account: a consumer the endpoint's authentication resolved, a
	 * signed-in session user, or the consumer whose key or token the call
	 * carries in its Authorization header (as a declared feed resolves its
	 * caller), so a webhook endpoint needs no separate authentication rule.
	 *
	 * @param array $data The pipeline data, with the request `headers`.
	 *
	 * @return JSONResponse|null The 401, or null to run the flow.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#requirement-flow-rule-action-type-triggers-a-flow-run-req-rule-009
	 */
	private function flowCallerRefusal(array $data): ?JSONResponse {
		if ($this->authorizationService->getResolvedConsumer() !== null || $this->hasSessionUser() === true) {
			return null;
		}

		$header = self::authorizationHeaderOf(headers: (array)($data['headers'] ?? []));
		if ($header === '') {
			return new JSONResponse(
				data: ['error' => 'unauthorized', 'details' => 'This endpoint starts a flow and needs an authenticated caller'],
				statusCode: Http::STATUS_UNAUTHORIZED
			);
		}

		try {
			if (str_starts_with($header, 'Bearer ') === true && substr_count($header, '.') === 2) {
				$this->authorizationService->authorizeJwt(authorization: $header);
				return null;
			}

			$this->authorizationService->authorizeApiKey(header: $header, keys: []);
		} catch (AuthenticationException $exception) {
			return $this->unauthenticated(exception: $exception);
		}

		return null;
	}//end flowCallerRefusal()

	/**
	 * The Authorization header of the pipeline's request headers, whatever its case; '' when absent.
	 *
	 * @param array $headers The request headers, a value or a list of values per name.
	 *
	 * @return string
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#requirement-flow-rule-action-type-triggers-a-flow-run-req-rule-009
	 */
	private static function authorizationHeaderOf(array $headers): string {
		foreach ($headers as $name => $value) {
			if (strtolower((string)$name) !== 'authorization') {
				continue;
			}

			if (is_array($value) === true) {
				$value = ($value[array_key_first($value)] ?? '');
			}

			return trim((string)$value);
		}

		return '';
	}//end authorizationHeaderOf()

	/**
	 * Whether a Nextcloud user is signed in for this call.
	 *
	 * @return bool False for an anonymous call, or when the session cannot be read.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#requirement-flow-rule-action-type-triggers-a-flow-run-req-rule-009
	 */
	private function hasSessionUser(): bool {
		try {
			return $this->containerInterface->get(IUserSession::class)->getUser() !== null;
		} catch (\Throwable) {
			return false;
		}
	}//end hasSessionUser()

	/**
	 * Get a rule by its ID using OR ObjectService
	 *
	 * SECURITY (ocon#147 / openregister#459 / #463): an `authentication`-type rule stores its
	 * inbound apiKey => userId impersonation map at `configuration.authentication.keys`, now
	 * declared write-only (99-rule-nested-auth-writeonly.json). The write-only strip is
	 * SCHEMA-gated (RenderObject::schemaHasWriteOnlyRule), NOT `_rbac`-gated — so `_rbac: false`
	 * alone still comes back stripped and `processAuthenticationRule()` would call
	 * authorizeApiKey() with an EMPTY keys map, refusing every inbound apiKey. Only `_render:
	 * false` returns the raw entity BEFORE renderEntity()'s strip, so the engine keeps seeing
	 * the keys. This mirrors CallService::resolveSourceForDispatch()'s raw source re-resolve
	 * (ocon#215/#236).
	 *
	 * @param string $id The unique identifier of the rule
	 *
	 * @return ObjectEntity|null The rule entity if found, or null if not found
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	private function getRuleById(string $id): ?ObjectEntity {
		try {
			return $this->orObjectService->find(
				id: $id,
				options: new ObjectFindOptions(register: 'integriq', schema: 'rule', render: false),
				_rbac: false,
				_multitenancy: false
			);
		} catch (Exception $e) {
			$this->logger->error('Error fetching rule: ' . $e->getMessage());
			return null;
		}//end try
	}//end getRuleById()

	/**
	 * Get an endpoint by its ID using OR ObjectService. Public so
	 * `ApprovalsController` can resolve the suspended endpoint recorded on
	 * an `approval_request` before calling {@see resumeFromApproval()}.
	 *
	 * @param string $id The endpoint's OpenRegister id/uuid.
	 *
	 * @return ObjectEntity|null The endpoint entity, or null when not found.
	 *
	 * @spec openspec/specs/approval-workflow/spec.md#requirement-resume-on-approval-req-003
	 */
	public function getEndpointById(string $id): ?ObjectEntity {
		try {
			// System read, unscoped: resolves the endpoint recorded on an approval request the caller already reached in scope.
			return $this->orObjectService->find(
				id: $id,
				options: new ObjectFindOptions(register: 'integriq', schema: 'endpoint'),
				_rbac: false,
				_multitenancy: false
			);
		} catch (Exception $e) {
			$this->logger->error('Error fetching endpoint: ' . $e->getMessage());
			return null;
		}
	}//end getEndpointById()

	/**
	 * Verify an inbound webhook signature over the RAW request body.
	 *
	 * Acts as a pre-pipeline gate: it reads the raw body bytes (before any
	 * decode/mapping), verifies the configured signature header with
	 * constant-time comparison via WebhookSignatureService, and short-circuits
	 * the pipeline with an undifferentiated 401 on ANY verification failure
	 * (missing/malformed header, digest mismatch, stale timestamp). On success
	 * the unchanged $data flows on to the remaining rules.
	 *
	 * Operators MUST order this rule ahead of any body-transforming or
	 * side-effecting rule (lowest `order`); it never mutates $data.
	 *
	 * @param EndpointRuleDispatch $context The pipeline run, with the webhook_signature rule and the inbound request.
	 * @param array                $data    The request data of the pipeline.
	 *
	 * @return array|JSONResponse The unchanged $data on pass, or a 401 JSONResponse.
	 *
	 * @spec openspec/specs/webhook-signing/spec.md
	 */
	private function processWebhookSignatureRule(EndpointRuleDispatch $context, array $data): array|JSONResponse {
		$configuration = ($context->rule->getObject()['configuration'] ?? []);
		// Config lives in the type slot (configuration.webhook_signature), with
		// a root-level fallback for hand-authored rules.
		$config = ($configuration['webhook_signature'] ?? $configuration);

		$scheme = ($config['scheme'] ?? 'openconnector');
		$secret = (string)($config['secret'] ?? '');
		$headerName = ($config['header'] ?? 'X-OpenConnector-Signature');
		$tolerance = (int)($config['toleranceSeconds'] ?? WebhookSignatureService::DEFAULT_TOLERANCE_SECONDS);

		// Read the raw body bytes BEFORE any decode/mapping.
		$rawBody = $this->getRawContent();

		// Case-insensitive header lookup.
		$headerValue = (string)$context->request->getHeader($headerName);

		$verified = $this->webhookSignatureService->verify(
			rawBody: $rawBody,
			headerValue: $headerValue,
			config: [
				'scheme' => $scheme,
				'secret' => $secret,
				'toleranceSeconds' => $tolerance,
			]
		);

		if ($verified === false) {
			// Undifferentiated error body: never leak which check failed.
			return new JSONResponse(['error' => 'invalid signature'], Http::STATUS_UNAUTHORIZED);
		}

		return $data;
	}//end processWebhookSignatureRule()

	/**
	 * Processes authentication rules
	 *
	 * @param ObjectEntity $rule The rule to process
	 * @param array $data The data of the request
	 * @param string $endpointPath The endpoint's path, for the metadata address a token-protected 401 names (REQ-TOKV-004)
	 *
	 * @return array|JSONResponse the unchanged $data array if authentication succeeds, or a JSONResponse containing an error on authentication.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function processAuthenticationRule(ObjectEntity $rule, array $data, string $endpointPath = ''): array|JSONResponse {
		$configuration = $rule->getObject()['configuration'] ?? [];

		// Normalise all incoming header keys once (lowercase, `-` folded to `_`)
		// so all subsequent lookups are case- and separator-insensitive. The
		// configured header name is folded the same way in authenticateOne(),
		// so both sides of the lookup share one shape whichever producer built
		// the bag: getHeaders() keys underscored, a mapping rule may key hyphenated.
		$normalisedHeaders = [];
		foreach (($data['headers'] ?? []) as $key => $value) {
			$normalisedHeaders[str_replace(search: '-', replace: '_', subject: strtolower((string)$key))] = $value;
		}

		// An authentication rule that configures no authentication fails closed
		// (integriq#1065): it used to pass every call, so a forgotten block left
		// an endpoint anonymous while it looked protected.
		$authentication = ($configuration['authentication'] ?? null);
		if (is_array($authentication) === false || $authentication === []) {
			return new JSONResponse(
				['error' => 'forbidden', 'details' => 'This endpoint has an authentication rule without configuration, so it admits nobody.'],
				Http::STATUS_FORBIDDEN
			);
		}

		$this->callerAuthenticated = true;

		$anyOf = ($configuration['authentication']['anyOf'] ?? null);
		if (is_array($anyOf) === true && $anyOf !== []) {
			return $this->authenticateAnyOf(
				methods: $anyOf,
				normalisedHeaders: $normalisedHeaders,
				data: $data,
				requiredScopes: ($configuration['authentication']['requiredScopes'] ?? null)
			);
		}

		$refusal = $this->authenticateOne(
			authentication: (array)$configuration['authentication'],
			normalisedHeaders: $normalisedHeaders,
			method: (string)($data['method'] ?? 'GET'),
			endpointPath: $endpointPath
		);
		if ($refusal !== null) {
			return $refusal;
		}

		return $data;
	}//end processAuthenticationRule()

	/**
	 * Pass when any one of several authentication methods passes (`anyOf`).
	 *
	 * The methods are tried in order and the first success passes the call.
	 * When none passes, the 401 gives each method's reason, keyed by its
	 * position and type.
	 *
	 * `requiredScopes` on the rule applies to every method that does not set
	 * its own, so moving a method into `anyOf` never drops a scope check.
	 *
	 * @param array $methods           The `anyOf` list of method configurations.
	 * @param array $normalisedHeaders The request headers, keys lowercased with `-` folded to `_`.
	 * @param array $data              The request data.
	 * @param mixed $requiredScopes    The rule's own `requiredScopes`, if any.
	 *
	 * @return array|JSONResponse The unchanged data, or the 401.
	 *
	 * @spec openspec/changes/archive/2026-11-26-access-consumer-credentials/specs/authorization-jwt/spec.md#requirement-an-endpoint-accepts-any-one-of-several-login-methods-req-cred-005
	 */
	private function authenticateAnyOf(array $methods, array $normalisedHeaders, array $data, mixed $requiredScopes=null): array|JSONResponse {
		$reasons = [];
		foreach (array_values($methods) as $position => $method) {
			if (is_array($method) === false || isset($method['anyOf']) === true) {
				$reasons[] = ['method' => $position . ':invalid', 'error' => 'The authentication method is not supported'];
				continue;
			}

			if ($requiredScopes !== null && isset($method['requiredScopes']) === false) {
				$method['requiredScopes'] = $requiredScopes;
			}

			$refusal = $this->authenticateOne(
				authentication: $method,
				normalisedHeaders: $normalisedHeaders,
				method: (string)($data['method'] ?? 'GET')
			);
			if ($refusal === null) {
				return $data;
			}

			$body = $refusal->getData();
			if (is_array($body) === false) {
				$body = [];
			}

			$reasons[] = [
				'method'  => $position . ':' . (string)($method['type'] ?? ''),
				'error'   => ($body['error'] ?? ''),
				'details' => ($body['details'] ?? null),
			];
		}

		return new JSONResponse(
			data: ['error' => 'unauthorized', 'details' => ['anyOf' => $reasons]],
			statusCode: Http::STATUS_UNAUTHORIZED
		);
	}//end authenticateAnyOf()

	/**
	 * Check one authentication method configuration.
	 *
	 * After a header-based method passes, a caller that lacks a scope the
	 * configuration's `requiredScopes` asks for this HTTP method is refused.
	 *
	 * @param array  $authentication    The method configuration (`type`, `header`, `keys`, `users`, `groups`, `requiredScopes`).
	 * @param array  $normalisedHeaders The request headers, keys lowercased with `-` folded to `_`.
	 * @param string $method            The request's HTTP method, for `requiredScopes`.
	 * @param string $endpointPath      The endpoint's path, for the metadata address a token-protected 401 names (REQ-TOKV-004).
	 *
	 * @return JSONResponse|null Null when the call passes, else the refusal.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function authenticateOne(array $authentication, array $normalisedHeaders, string $method, string $endpointPath = ''): ?JSONResponse {
		// Default to the Authorization header (lowercase-normalised lookup).
		$header = ($normalisedHeaders['authorization'] ?? '');

		$authenticationType = (string)($authentication['type'] ?? '');

		if ($authenticationType === 'nc-session' || $authenticationType === 'mtls') {
			return $this->authenticateHeaderless(authentication: $authentication, authenticationType: $authenticationType, method: $method);
		}

		if (isset($authentication['header']) === true) {
			// Convert configured header name to lowercase + underscore variant
			// for a single normalised lookup against $normalisedHeaders.
			// The request headers come from $_SERVER (HTTP_X_API_KEY), so a dash
			// in the configured name is an underscore there.
			$lookupKey = str_replace(search: '-', replace: '_', subject: strtolower((string)$authentication['header']));
			$header = ($normalisedHeaders[$lookupKey] ?? null);
		}

		$challenge = $this->tokenChallenge(authentication: $authentication, endpointPath: $endpointPath);
		$missingToken = self::missingTokenResponse(header: $header, challenge: $challenge);
		if ($missingToken !== null) {
			return $missingToken;
		}

		if ($header === '' || $header === null) {
			return new JSONResponse(
				['error' => 'forbidden', 'details' => 'you are not allowed to access this endpoint unauththenticated'],
				Http::STATUS_FORBIDDEN
			);
		}

		$refusal = $this->authorizeHeaderMethod(
			authentication: $authentication,
			authenticationType: $authenticationType,
			header: $header,
			challenge: $challenge
		);
		if ($refusal !== null) {
			return $refusal;
		}

		return $this->refuseMissingScopes(
			authentication: $authentication,
			authenticationType: $authenticationType,
			header: (string)$header,
			method: $method
		);
	}//end authenticateOne()

	/**
	 * Check a method that presents no Authorization header: the Nextcloud session (`nc-session`) or a client certificate (`mtls`).
	 *
	 * @param array  $authentication     The method configuration.
	 * @param string $authenticationType `nc-session` or `mtls`.
	 * @param string $method             The request's HTTP method, for `requiredScopes`.
	 *
	 * @return JSONResponse|null Null when the call passes, else the refusal.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function authenticateHeaderless(array $authentication, string $authenticationType, string $method): ?JSONResponse {
		// The `nc-session` type authorises the CURRENT Nextcloud session user
		// (ocon#1068). It is dispatched BEFORE the header-presence guard below
		// because it is the one type presenting no `Authorization` header — a
		// browser calling from inside a Nextcloud page carries a session cookie
		// and a `requesttoken`, nothing more. Running it after the guard would
		// 403 every such request before the session was ever consulted, which
		// is exactly the defect being fixed. CSRF is verified inside
		// {@see OpenRegisterCredentialBridge::authorizeNcSession()}, because the
		// dispatch route is #[NoCSRFRequired] and NC has therefore already
		// skipped its own check by this point.
		if ($authenticationType === 'nc-session') {
			try {
				$this->authorizationService->authorizeNcSession(
					users: ($authentication['users'] ?? []),
					groups: ($authentication['groups'] ?? [])
				);
			} catch (AuthenticationException $exception) {
				return $this->unauthenticated(exception: $exception);
			}

			return null;
		}//end if

		// The `mtls` type (the only other caller value) presents no header
		// either: the web server verified a client certificate, which the
		// reader takes from the server environment or, only from a trusted
		// proxy, its forwarding header.
		try {
			$this->authorizationService->authorizeClientCertificate(
				certificate: $this->certificateReader?->fromRequest(),
				consumers: (array)($authentication['consumers'] ?? [])
			);
		} catch (AuthenticationException $exception) {
			return $this->unauthenticated(exception: $exception);
		}

		return $this->refuseMissingScopes(
			authentication: $authentication,
			authenticationType: $authenticationType,
			header: '',
			method: $method
		);
	}//end authenticateHeaderless()

	/**
	 * Authorise a header-based method (apikey, jwt, jwt-zgw, basic, oauth).
	 *
	 * @param array       $authentication     The method configuration.
	 * @param string      $authenticationType The method type.
	 * @param mixed       $header             The presented header value.
	 * @param string|null $challenge          The WWW-Authenticate challenge of a token-protected endpoint.
	 *
	 * @return JSONResponse|null Null when the header authorises the call, else the refusal.
	 */
	private function authorizeHeaderMethod(array $authentication, string $authenticationType, mixed $header, ?string $challenge): ?JSONResponse {
		$authorize = match ($authenticationType) {
			'apikey' => fn () => $this->authorizationService->authorizeApiKey(header: $header, keys: $authentication['keys']),
			'jwt', 'jwt-zgw' => fn () => $this->authorizationService->authorizeJwt(authorization: $header),
			'basic' => fn () => $this->authorizationService->authorizeBasic($header, $authentication['users'], $authentication['groups']),
			'oauth' => fn () => $this->authorizationService->authorizeOAuth($header, $authentication['users'], $authentication['groups']),
			default => null,
		};

		if ($authorize === null) {
			return new JSONResponse(data: ['error' => 'The authentication method is not supported'], statusCode: Http::STATUS_NOT_IMPLEMENTED);
		}

		try {
			$authorize();
		} catch (AuthenticationException $exception) {
			// Only the token methods advertise where to get a token.
			$tokenChallenge = null;
			if ($authenticationType === 'jwt' || $authenticationType === 'jwt-zgw') {
				$tokenChallenge = $challenge;
			}

			return $this->unauthenticated(exception: $exception, challenge: $tokenChallenge);
		}

		return null;
	}//end authorizeHeaderMethod()

	/**
	 * The 401 of a token-protected endpoint called without a token, or null when a token was sent or none is required.
	 *
	 * REQ-TOKV-004: the answer carries the address that says where to get one (RFC 9728).
	 *
	 * @param mixed       $header    The Authorization header, as read from the request.
	 * @param string|null $challenge The endpoint's `WWW-Authenticate` value; null when it is not token-protected.
	 *
	 * @return JSONResponse|null
	 *
	 * @spec openspec/changes/archive/2026-11-28-access-oauth-and-token-validation/specs/authorization-jwt/spec.md#requirement-a-protected-endpoint-publishes-where-to-get-a-token-req-tokv-004
	 */
	private static function missingTokenResponse(mixed $header, ?string $challenge): ?JSONResponse {
		if ($challenge === null || ($header !== '' && $header !== null)) {
			return null;
		}

		return new JSONResponse(
			['error' => 'unauthorized', 'details' => 'This endpoint requires a bearer token'],
			Http::STATUS_UNAUTHORIZED,
			['WWW-Authenticate' => $challenge]
		);
	}//end missingTokenResponse()

	/**
	 * Refuse an authenticated caller that lacks a scope the rule requires for this method.
	 *
	 * Runs after authentication succeeded. A rule without `requiredScopes`
	 * requires none and is never refused here.
	 *
	 * @param array<string,mixed> $authentication     The rule's authentication configuration.
	 * @param string              $authenticationType The rule's authentication type.
	 * @param string              $header             The credential header the caller presented.
	 * @param string              $method             The request's HTTP method.
	 *
	 * @return JSONResponse|null A 403 naming the missing scopes, or null when the call may go on.
	 *
	 * @spec openspec/changes/archive/2026-11-28-access-oauth-and-token-validation/specs/consumer-management/spec.md#requirement-a-consumer-is-limited-to-the-endpoints-and-actions-its-scopes-allow-req-tokv-005
	 */
	private function refuseMissingScopes(array $authentication, string $authenticationType, string $header, string $method): ?JSONResponse {
		$required = ConsumerScopeCheck::requiredFor(authentication: $authentication, method: $method);
		if ($required === []) {
			return null;
		}

		$claims = null;
		if ($authenticationType === 'jwt' || $authenticationType === 'jwt-zgw') {
			$parts = explode('.', substr(string: $header, offset: strlen('Bearer ')));
			$decoded = json_decode((string)base64_decode(strtr(($parts[1] ?? ''), '-_', '+/')), true);
			if (is_array($decoded) === true) {
				$claims = $decoded;
			}
		}

		$missing = ConsumerScopeCheck::missing(
			required: $required,
			held: ConsumerScopeCheck::heldBy(consumer: $this->authorizationService->getResolvedConsumer(), tokenClaims: $claims)
		);
		if ($missing === []) {
			return null;
		}

		return new JSONResponse(
			data: [
				'error' => 'insufficient_scope',
				'details' => 'This call requires the scope ' . implode(', ', $missing) . '.',
				'missingScopes' => $missing,
			],
			statusCode: Http::STATUS_FORBIDDEN
		);
	}//end refuseMissingScopes()

	/**
	 * The 401 answer to a refused credential, with the refusal's message and details.
	 *
	 * @param AuthenticationException $exception The refusal.
	 * @param string|null             $challenge The `WWW-Authenticate` value of a token-protected endpoint, or null.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function unauthenticated(AuthenticationException $exception, ?string $challenge = null): JSONResponse {
		$response = new JSONResponse(
			data: ['error' => $exception->getMessage(), 'details' => $exception->getDetails()],
			statusCode: 401
		);
		if ($challenge !== null) {
			$response->addHeader('WWW-Authenticate', $challenge);
		}

		return $response;
	}//end unauthenticated()

	/**
	 * The `WWW-Authenticate` challenge of a token-protected endpoint, or null for any other authentication.
	 *
	 * @param array<string,mixed> $authentication The rule's authentication configuration.
	 * @param string              $endpointPath   The endpoint's path.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/archive/2026-11-28-access-oauth-and-token-validation/specs/authorization-jwt/spec.md#requirement-a-protected-endpoint-publishes-where-to-get-a-token-req-tokv-004
	 */
	private function tokenChallenge(array $authentication, string $endpointPath): ?string {
		if (isset($this->resourceMetadata) === false
			|| $endpointPath === ''
			|| ProtectedResourceMetadata::requiresToken(authentication: $authentication) === false
		) {
			return null;
		}

		return $this->resourceMetadata->challenge(endpointPath: $endpointPath);
	}//end tokenChallenge()

	/**
	 * Processes an error rule.
	 *
	 * @param ObjectEntity $rule The rule object containing error details.
	 * @param array $data Optional rule data containing JSON-logic result for inclusion.
	 *
	 * @return JSONResponse Response containing error details and HTTP status code.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function processErrorRule(ObjectEntity $rule, array $data = []): JSONResponse {
		$config = $rule->getObject()['configuration'] ?? [];

		$response = ['error' => $config['error']['name'], 'message' => $config['error']['message']];

		// Include the json logic result as errors array.
		if ($config['error']['includeJsonLogicResult'] === true) {
			$response['errors'] = $data['logicResult'];
		}

		return new JSONResponse(
			$response,
			$config['error']['code']
		);
	}//end processErrorRule()

	/**
	 * Executes mapping on data from endpoint flow.
	 *
	 * @param ObjectEntity $rule The mapping rule context.
	 * @param Mapping $mapping The mapping object to apply.
	 * @param array $data The current rule data envelope (body/headers/parameters).
	 *
	 * @return array The updated $data with mapped body merged in.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function processMapping(ObjectEntity $rule, Mapping $mapping, array $data): array {
		$config = $rule->getObject()['configuration'] ?? [];
		$ruleData = $rule->getObject();
		// Todo: We should just remove this if statement and use mapping to loop through results instead.
		if (isset($data['body']['results']) === true
			&& strtolower($ruleData['action'] ?? '') === 'get'
			&& (isset($config['mapResults']) === false || $config['mapResults'] === true)
		) {
			foreach (($data['body']['results']) as $key => $result) {
				$data['body']['results'][$key] = $this->mappingService->executeMapping($mapping, $result);
			}

			return $data;
		}

		$data['body'] = $this->mappingService->executeMapping($mapping, $data['body']);

		return $data;
	}//end processMapping()

	/**
	 * Processes a mapping rule
	 *
	 * @param ObjectEntity $rule The rule object containing mapping details
	 * @param array $data The data to be processed through the mapping rule
	 *
	 * @return array The processed data after applying the mapping rule
	 * @throws DoesNotExistException When the mapping configuration does not exist
	 * @throws MultipleObjectsReturnedException When multiple mapping objects are returned unexpectedly
	 * @throws LoaderError When there is an error loading the mapping
	 * @throws SyntaxError When there is a syntax error in the mapping configuration
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function processMappingRule(ObjectEntity $rule, array $data): array {
		$config = $rule->getObject()['configuration'] ?? [];
		$mapping = $this->mappingService->getRuleMapping(mappingId: (string)($config['mapping'] ?? ''), rule: $rule);

		$data = $this->processMapping(rule: $rule, mapping: $mapping, data: $data);

		return $data;
	}//end processMappingRule()

	/**
	 * Extends input for performing business logic
	 *
	 * @param ObjectEntity $rule The rule containing the configuration which parameters could be extended
	 * @param array $data The data array containing the input parameters.
	 *
	 * @return array The data array with the extended parameters in the 'extendedParameters' key.
	 * @throws ContainerExceptionInterface
	 * @throws NotFoundExceptionInterface
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function processExtendInputRule(ObjectEntity $rule, array $data): array {
		$parameters = new Dot($data['parameters']);
		$config = $rule->getObject()['configuration'] ?? [];
		$extendedParameters = new Dot();

		foreach ($config['extend_input']['properties'] as $property) {
			$value = $parameters->get($property);

			if (filter_var($value, FILTER_VALIDATE_URL) !== false) {
				$exploded = explode(separator: '/', string: $value);
				$value = end($exploded);
			}

			// Only allow uuids in the extend_input rule.
			if (Uuid::isValid($value) === false) {
				continue;
			}

			$extends = [];
			if (isset($config['extend_input']['extends']) === true && isset($config['extend_input']['extends'][$property]) === true) {
				$extends = $config['extend_input']['extends'][$property];
			}

			try {
				$object = $this->objectService->getOpenRegisters()->find(id: $value, options: new ObjectFindOptions(extend: $extends));
				$this->objectService->getOpenRegisters()->clearCurrents();
			} catch (DoesNotExistException $exception) {
				$this->objectService->getOpenRegisters()->clearCurrents();
				continue;
			}

			$extendedParameters->add($property, $object->jsonSerialize());
		}//end foreach

		if (isset($data['extendedParameters']) === true) {
			$data['extendedParameters'] = array_merge($extendedParameters->all(), $data['extendedParameters']);
		} else {
			$data['extendedParameters'] = $extendedParameters->all();
		}

		$data['body']['_extendedInput'] = $data['extendedParameters'];

		return $data;
	}//end processExtendInputRule()

	/**
	 * Fetches the audit trail for an object, returns a specific audit rule if the path parameter audittrail-id is specified.
	 *
	 * @param EndpointRuleDispatch $context The pipeline run, with the endpoint and the object id the request was done for.
	 * @param array                $data    The data from the request.
	 *
	 * @return array|Response The updated data array, or a json response with a not found error.
	 *
	 * @throws ContainerExceptionInterface
	 * @throws NotFoundExceptionInterface
	 * @throws \TypeError When the run has no object id.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function processAuditTrailRule(EndpointRuleDispatch $context, array $data): array|Response {
		$objectId = $context->requiredObjectId();
		$endpointData = $context->endpoint->getObject();
		$pathParameters = $this->getPathParameters(endpointArray: ($endpointData['endpointArray'] ?? []), path: $data['path']);

		if (isset($pathParameters['audittrail-id']) === true) {
			$auditrule = $this->objectService->getOpenRegisters()->getLogs($objectId, filters: ['uuid' => $pathParameters['audittrail-id']]);

			if (count($auditrule) === 1) {
				$data['body'] = $auditrule[0];
				return $data;
			}

			return new JSONResponse(
				data: ['error' => 'Not found', 'reason' => 'The resource you are looking for does not exist'],
				statusCode: HTTP::STATUS_NOT_FOUND
			);
		}

		$audittrail = $this->objectService->getOpenRegisters()->getLogs($objectId);

		$data['body'] = $audittrail;

		return $data;
	}//end processAuditTrailRule()

	/**
	 * Process a locking rule, either locking or unlocking a resource.
	 *
	 * @param EndpointRuleDispatch $context The pipeline run, with the rule configuration and the object to lock or unlock.
	 * @param array                $data    The data to update.
	 *
	 * @return array The updated data array.
	 *
	 * @throws ContainerExceptionInterface
	 * @throws NotFoundExceptionInterface
	 * @throws \OCP\Files\NotFoundException
	 * @throws \TypeError When the run has no object id.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function processLockingRule(EndpointRuleDispatch $context, array $data): array {
		$objectId = $context->requiredObjectId();
		$config = $context->rule->getObject()['configuration'] ?? [];

		if ($config['locking']['action'] === 'lock') {
			$process = (Uuid::v4())->jsonSerialize();
			$object = $this->objectService->getOpenRegisters()->lockObject(
				new LockRequest(
					identifier: $objectId,
					process: $process,
					duration: $config['locking']['duration'] ?? 3600
				)
			);
		} elseif ($config['locking']['action'] === 'unlock') {
			$object = $this->objectService->getOpenRegisters()->unlockObject(new UnlockRequest(identifier: $objectId));
		} else {
			// Unknown locking action — leave $data untouched.
			return $data;
		}

		if (is_bool($object) === true) {
			$data['body'] = ['unlocked' => $object];
		} else {
			$data['body'] = $object;
		}

		return $data;
	}//end processLockingRule()

	/**
	 * Process a custom rule
	 *
	 * @param ObjectEntity $rule The rule to process
	 * @param array $data The data to process
	 *
	 * @return array The updated data array.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function processCustomRule(ObjectEntity $rule, array $data): array|JSONResponse {
		return $this->ruleService->processCustomRule(rule: $rule, data: $data);
	}//end processCustomRule()

	/**
	 * Process a composite transactional fan-out rule.
	 *
	 * Dialect-agnostic gateway mechanic (first consumer: the VNG
	 * Klantinteracties `maak-klantcontact` composite endpoint). Delegates to
	 * {@see CompositeFanoutRule} which creates a configured parent object plus
	 * its configured children as one logical operation, rolling every write
	 * back on any child failure.
	 *
	 * @param ObjectEntity $rule The composite-fanout rule to apply.
	 * @param array $data The data to process.
	 *
	 * @return array The updated data array with the created parent merged into the body.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function processCompositeFanoutRule(ObjectEntity $rule, array $data): array {
		return $this->compositeFanoutRule->apply(rule: $rule, data: $data);
	}//end processCompositeFanoutRule()

	/**
	 * Process a referentienummer generation rule.
	 *
	 * Dialect-agnostic gateway mechanic. Delegates to
	 * {@see ReferenceNumberRule} which stamps a UUIDv4 (or configured
	 * scheme) reference onto the response body.
	 *
	 * @param ObjectEntity $rule The referentienummer rule to apply.
	 * @param array $data The data to process.
	 *
	 * @return array The updated data array carrying the generated reference.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function processReferenceNumberRule(ObjectEntity $rule, array $data): array {
		return $this->referenceNumberRule->apply(rule: $rule, data: $data);
	}//end processReferentienummerRule()

	/**
	 * Process an AVG BSN policy rule.
	 *
	 * Dialect-agnostic gateway mechanic. Delegates to
	 * {@see AvgBsnPolicyRule}, which hashes an inbound BSN before storage
	 * ("before" timing) or strips any raw BSN that survived to the outbound
	 * representation ("after" timing).
	 *
	 * @param EndpointRuleDispatch $context The pipeline run, with the AVG BSN policy rule and the timing it runs in.
	 * @param array                $data    The data to process.
	 *
	 * @return array The updated data array.
	 *
	 * @spec openspec/specs/vng-klantinteracties-adapter/spec.md
	 */
	private function processAvgBsnPolicyRule(EndpointRuleDispatch $context, array $data): array {
		return $this->avgBsnPolicyRule->apply(rule: $context->rule, data: $data, timing: $context->timing);
	}//end processAvgBsnPolicyRule()

	/**
	 * Process a self-URL / HAL `_links` output rule.
	 *
	 * Dialect-agnostic gateway mechanic: renders an absolute `url` self-link
	 * and HAL `_links` on the response body via {@see renderSelfUrlAndHal()}.
	 *
	 * @param EndpointRuleDispatch $context The pipeline run, with the endpoint that resolves the public path
	 *                                      (the selfurl_hal rule carries no configuration; presence is the opt-in).
	 * @param array                $data    The data to process.
	 *
	 * @return array The updated data array with `url` and `_links` stamped on the body.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	private function processSelfUrlHalRule(EndpointRuleDispatch $context, array $data): array {
		if (is_array($data['body'] ?? null) === true) {
			$data['body'] = $this->renderSelfUrlAndHal(resource: $data['body'], endpoint: $context->endpoint);
		}

		return $data;
	}//end processSelfUrlHalRule()

	/**
	 * Render an absolute self-URL and HAL `_links` block onto a resource.
	 *
	 * Generic output helper (REQ-EP-006): usable by any dialect, not just VNG
	 * Klantinteracties. Builds the absolute URL from {@see IURLGenerator} and
	 * the endpoint's own path, so the value is correct regardless of host or
	 * environment (no hard-coded host). Relation keys already present on the
	 * resource as an embedded object carrying an `id`/`uuid` are also given a
	 * `_links` entry pointing at their own resolvable identifier.
	 *
	 * @param array $resource The resource (object body) to decorate.
	 * @param ObjectEntity $endpoint The endpoint whose path resolves the resource's own URL.
	 *
	 * @return array The resource carrying `url` and `_links.self.href` (plus relation links).
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	public function renderSelfUrlAndHal(array $resource, ObjectEntity $endpoint): array {
		$endpointData = $endpoint->getObject();
		$id = $resource['id'] ?? ($resource['uuid'] ?? null);

		$endpointPath = trim((string)($endpointData['endpoint'] ?? ''), '/');
		$baseEndpointUrl = rtrim($this->urlGenerator->getBaseUrl(), '/') . '/apps/integriq/api/endpoint/' . $endpointPath;
		$selfUrl = $baseEndpointUrl;
		if ($id !== null) {
			$selfUrl = $baseEndpointUrl . '/' . $id;
		}

		$resource['url'] = $selfUrl;
		$resource['_links']['self'] = ['href' => $selfUrl];

		foreach ($resource as $key => $value) {
			if ($key === '_links' || $key === 'url') {
				continue;
			}

			if (is_array($value) === true && (isset($value['id']) === true || isset($value['uuid']) === true)) {
				$relatedId = $value['id'] ?? $value['uuid'];
				$resource['_links'][$key] = ['href' => $baseEndpointUrl . '/' . $relatedId];
			}
		}

		return $resource;
	}//end renderSelfUrlAndHal()

	/**
	 * Process a rule to write files.
	 *
	 * @param EndpointRuleDispatch $context The pipeline run, with the rule configuration, the object to write
	 *                                      the data to and the flow token carrying the request/response state.
	 * @param array                $data    The data to write.
	 *
	 * @return array
	 *
	 * @throws ContainerExceptionInterface
	 * @throws NotFoundExceptionInterface
	 * @throws Exception
	 * @throws \TypeError When the run has no object id or no flow token.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function processWriteFileRule(EndpointRuleDispatch $context, array $data): array {
		$objectId = $context->requiredObjectId();
		$flowTokenArray = $context->requiredFlowToken()->getRequestOriginal();
		$ruleConfig = $context->rule->getObject()['configuration'] ?? [];
		if (isset($ruleConfig['write_file']) === false) {
			throw new Exception('No configuration found for write_file');
		}

		$config = $ruleConfig['write_file'];
		$dataDot = new Dot($data);
		$flowTokenArray['body'] = $flowTokenArray['parameters'];
		$flowTokenDot = new Dot($flowTokenArray);

		$files = $dataDot[$config['filePath']] ?? $flowTokenDot[$config['filePath']];
		if (isset($files) === false || empty($files) === true) {
			return $dataDot->jsonSerialize();
		}

		// Check if associative array.
		if (is_array($files) === true && isset($files[0]) === true & array_keys($files[0]) !== range(0, count($files[0]) - 1)) {
			$result = [];
			foreach ($files as $key => $value) {
				$path = $this->writeObjectFile(objectId: $objectId, file: $this->fileEntry(value: $value));
				if ($path !== null) {
					$result[$key] = $path;
				}
			}

			$dataDot[$config['filePath']] = $result;
			return $dataDot->jsonSerialize();
		}

		$fileName = basename($dataDot[$config['fileNamePath']] ?? $flowTokenDot[$config['fileNamePath']]);
		$path = $this->writeObjectFile(objectId: $objectId, file: ['name' => $fileName, 'content' => $files]);
		if ($path !== null) {
			$dataDot[$config['filePath']] = $path;
		}

		return $dataDot->jsonSerialize();
	}//end processWriteFileRule()

	/**
	 * The name and base64 content of one entry of a write_file list: an array
	 * with `content` and an optional `filename`, or the content itself.
	 *
	 * @param mixed $value The list entry.
	 *
	 * @return array{name: string|null, content: mixed}
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function fileEntry(mixed $value): array {
		if (is_array($value) === false) {
			return ['name' => null, 'content' => $value];
		}

		$fileName = null;
		if (isset($value['filename']) === true) {
			$fileName = basename($value['filename']);
		}

		return ['name' => $fileName, 'content' => $value['content']];
	}//end fileEntry()

	/**
	 * Write one base64 file onto an OpenRegister object; a failed write is
	 * swallowed so the rule continues with the other files.
	 *
	 * @param int|string                            $objectId The object the file belongs to.
	 * @param array{name: string|null, content: mixed} $file     The file name and its base64 content.
	 *
	 * @return string|null The stored file's path, or null when the write failed.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function writeObjectFile(int|string $objectId, array $file): ?string {
		try {
			// Write file with OpenRegister ObjectService.
			$objectService = $this->containerInterface->get('OCA\OpenRegister\Service\ObjectService');
			$fileService = $this->containerInterface->get('OCA\OpenRegister\Service\FileService');
			$stored = $fileService->addFile(
				target: new FileTarget(object: $objectService->find($objectId)),
				upload: new FileUpload(fileName: $file['name'], content: base64_decode($file['content']), share: false)
			);

			return $stored->getPath();
		} catch (Exception $exception) {
			return null;
		}
	}//end writeObjectFile()

	/**
	 * Processes a synchronization rule.
	 *
	 * @param ObjectEntity $rule The rule object containing synchronization details.
	 * @param array $data The data to be synchronized.
	 * @param FlowToken $flowToken The current flow token threaded through the synchronization.
	 * @param ExecutionTraceContext|null $trace The active execution trace context, threaded into
	 *                                          `SynchronizationService::synchronize()` so the
	 *                                          sync's own item/call steps join this execution's
	 *                                          trace (execution-trace REQ-001/REQ-002).
	 * @param boolean $dryRun When true (a dry-run replay, rule-pipeline REQ-RULE-011), forces
	 *                        `isTest: true` regardless of the rule's own configured
	 *                        test/force flags — the target synchronization already knows
	 *                        how to no-op safely.
	 *
	 * @return array|JSONResponse The data after synchronization processing, or a 400 when the body is not an object.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 * @spec openspec/specs/rule-pipeline/spec.md#requirement-dry-run-mode-suppresses-write-shaped-rule-dispatch-req-rule-011
	 */
	private function processSyncRule(
		ObjectEntity $rule,
		array $data,
		FlowToken $flowToken,
		?ExecutionTraceContext $trace = null,
		bool $dryRun = false,
	): array|JSONResponse {
		$config = $rule->getObject()['configuration'] ?? [];

		// Check if base requirement is in config.
		if (isset($config['synchronization']) === false) {
			return $data;
		}

		$data = $this->syncRuleObjectBody(data: $data);
		if ($data instanceof JSONResponse) {
			return $data;
		}

		$synchronization = $this->syncRuleSynchronization(rule: $rule, config: $config);

		$this->syncRuleDelay(config: $config, key: 'preDelay');
		$call = $this->syncRuleCall(config: $config, data: $data, dryRun: $dryRun);
		$log  = $this->runSynchronization(synchronization: $synchronization, call: $call, flow: [$flowToken, $trace]);

		$this->syncRuleDelay(config: $config, key: 'postDelay');

		return $this->applySyncRuleResult(
			config: $config,
			result: ['data' => $data, 'sent' => ($data['body'] ?? null), 'returned' => ($data['body'] ?? null), 'log' => $log]
		);
	}//end processSyncRule()

	/**
	 * What one rule hands its synchronization: the test and force flags, the fetched object and the sent body.
	 *
	 * @param array $config The rule's configuration.
	 * @param array $data   The request data, its body an object.
	 * @param bool  $dryRun Whether this is a dry-run replay (rule-pipeline REQ-RULE-011).
	 *
	 * @return array The `isTest` and `force` flags, the fetched `object` and the sent `data`.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#requirement-dry-run-mode-suppresses-write-shaped-rule-dispatch-req-rule-011
	 */
	private function syncRuleCall(array $config, array $data, bool $dryRun): array {
		$sources = [($data['body'] ?? null), $config];
		$isTest  = true;
		if ($dryRun === false) {
			$isTest = $this->syncRuleFlag(sources: $sources, key: 'isTest');
		}

		// Rule-pipeline REQ-RULE-011: a dry-run replay forwards isTest: true
		// unconditionally, reusing synchronization-engine REQ-011's existing
		// no-write guarantee rather than a second mechanism.
		return [
			'isTest' => $isTest,
			'force'  => $this->syncRuleFlag(sources: $sources, key: 'force'),
			'object' => $this->syncRuleFetchedObject(config: $config, data: $data),
			'data'   => ($data['body'] ?? null),
		];

	}//end syncRuleCall()

	/**
	 * Synchronize one rule's synchronization, logging the call and its completion.
	 *
	 * @param ObjectEntity $synchronization The synchronization the rule names.
	 * @param array  $call            The `isTest` and `force` flags, the fetched `object` and the sent `data`.
	 * @param array  $flow            The flow token and the active execution trace context (or null).
	 *
	 * @return mixed The synchronization log.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function runSynchronization(ObjectEntity $synchronization, array $call, array $flow): mixed {
		$mutationType = $this->syncRuleMutationType(synchronization: $synchronization);

		$this->logger->debug(
			'[EndpointService] processSyncRule calling synchronize syncId=' . $synchronization->getUuid()
			. ' isTest=' . var_export($call['isTest'], true)
			. ' force=' . var_export($call['force'], true)
			. ' mutationType=' . var_export($mutationType, true)
		);
		$log = $this->synchronizationService->synchronize(
			synchronization: $synchronization,
			isTest: $call['isTest'],
			force: $call['force'],
			object: $call['object'],
			mutationType: $mutationType,
			data: $call['data'],
			flowToken: $flow[0],
			trace: $flow[1]
		);
		$this->logger->debug(
			'[EndpointService] processSyncRule synchronize complete syncId=' . $synchronization->getUuid()
		);

		return $log;

	}//end runSynchronization()

	/**
	 * The mutation type a synchronization is configured for: `delete`, or null for an ordinary run.
	 *
	 * @param ObjectEntity $synchronization The synchronization the rule names.
	 *
	 * @return string|null
	 */
	private function syncRuleMutationType(ObjectEntity $synchronization): ?string {
		// The sourceConfig lives in the synchronization object's BODY: it is not
		// an Entity column, so there is no getSourceConfig().
		$sourceConfig = ($synchronization->getObject()['sourceConfig'] ?? []);
		if (isset($sourceConfig['synchronizationType']) === true && $sourceConfig['synchronizationType'] === 'delete') {
			return 'delete';
		}

		return null;

	}//end syncRuleMutationType()

	/**
	 * The request data with its body as an object.
	 *
	 * An earlier rule can leave the body as a string. A string holding a JSON
	 * object is read as that object; anything else that is not an object (or
	 * absent) cannot be synchronized and is a bad request.
	 *
	 * @param array $data The request data.
	 *
	 * @return array|JSONResponse The data, or a 400 response.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function syncRuleObjectBody(array $data): array|JSONResponse {
		if (isset($data['body']) === false || is_array($data['body']) === true) {
			return $data;
		}

		$body = null;
		if (is_string($data['body']) === true) {
			$body = json_decode($data['body'], true);
		}

		if (is_array($body) === false) {
			return new JSONResponse(['error' => 'A synchronization rule needs the request body to be an object'], Http::STATUS_BAD_REQUEST);
		}

		$data['body'] = $body;
		return $data;
	}//end syncRuleObjectBody()

	/**
	 * The synchronization a synchronization rule names: by numeric id, else by reference.
	 *
	 * The rule's `synchronization` is the id itself, or an object carrying it under `synchronization`.
	 *
	 * @param ObjectEntity $rule   The rule.
	 * @param array        $config The rule's configuration.
	 *
	 * @return ObjectEntity
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function syncRuleSynchronization(ObjectEntity $rule, array $config): ObjectEntity {
		$synchronizationId = $config['synchronization'];
		if (is_array($config['synchronization']) === true && isset($config['synchronization']['synchronization']) === true) {
			$synchronizationId = $config['synchronization']['synchronization'];
		}

		$this->logger->debug('[EndpointService] processSyncRule ruleId=' . $rule->getUuid() . ' synchronizationId=' . $synchronizationId);

		if (is_numeric($synchronizationId) === true) {
			$synchronization = $this->synchronizationService->getSynchronization(id: (int)$synchronizationId);
		} else {
			$synchronization = $this->synchronizationService->getSynchronization(filters: ['reference' => $synchronizationId]);
		}

		$this->logger->debug(
			'[EndpointService] processSyncRule synchronization fetched id=' . $synchronization->getUuid()
			. ' name=' . $synchronization->getName()
		);

		return $synchronization;
	}//end syncRuleSynchronization()

	/**
	 * A synchronization rule flag: the first source that sets it (the request body, then the rule's configuration), else false.
	 *
	 * @param array  $sources Where to look, in order.
	 * @param string $key     The flag.
	 *
	 * @return mixed
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function syncRuleFlag(array $sources, string $key): mixed {
		foreach ($sources as $source) {
			if (isset($source[$key]) === true) {
				return $source[$key];
			}
		}

		return false;
	}//end syncRuleFlag()

	/**
	 * Wait the whole seconds a synchronization rule configures under `preDelay` or `postDelay`.
	 *
	 * @param array  $config The rule's configuration.
	 * @param string $key    'preDelay' or 'postDelay'.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function syncRuleDelay(array $config, string $key): void {
		if (isset($config['synchronization'][$key]) === true && is_int($config['synchronization'][$key]) === true) {
			sleep($config['synchronization'][$key]);
		}
	}//end syncRuleDelay()

	/**
	 * The object to synchronize, fetched from OpenRegister by the id at the rule's `objectIdPath` in the body.
	 *
	 * A URL id is reduced to its last path segment; the fetched object is
	 * marked as a synchronization trigger.
	 *
	 * @param array $config The rule's configuration.
	 * @param array $data   The request data.
	 *
	 * @return ObjectEntity|null Null when the rule has no objectIdPath.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function syncRuleFetchedObject(array $config, array $data): ?ObjectEntity {
		if (isset($config['synchronization']['objectIdPath']) === false) {
			return null;
		}

		$dataDot = new Dot($data['body']);
		$id      = $dataDot->get($config['synchronization']['objectIdPath']);
		if (filter_var(value: $id, filter: FILTER_VALIDATE_URL) !== false) {
			$idExploded = explode(separator: '/', string: $id);
			$id         = end($idExploded);
		}

		$this->objectService->getOpenRegisters()->clearCurrents();
		$fetchedObject = $this->objectService->getOpenRegisters()->find($id);
		$foData = $fetchedObject->jsonSerialize();
		$foData['synchronization_trigger'] = true;
		$fetchedObject->setObject($foData);

		return $fetchedObject;
	}//end syncRuleFetchedObject()

	/**
	 * The request data after a synchronization rule ran.
	 *
	 * Unless the rule retains the response, the body becomes the result merged
	 * at the root (`mergeResultToKey: '#'`) or under a key, the result itself
	 * (`overwriteObjectWithResult`), or the synchronization log.
	 *
	 * @param array $config The rule's configuration.
	 * @param array $result The request data, the sent and returned objects and the log.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function applySyncRuleResult(array $config, array $result): array {
		$data = $result['data'];
		$retainResponse = false;
		if (isset($config['synchronization']['retainResponse']) === true) {
			$retainResponse = (bool)$config['synchronization']['retainResponse'];
		}

		if ($retainResponse === true) {
			return $data;
		}

		$resultConfig = ($config['synchronizationConfig'] ?? []);
		if (isset($resultConfig['mergeResultToKey']) === true) {
			$sendObject = $result['sent'];
			if ($resultConfig['mergeResultToKey'] === '#') {
				$data['body'] = array_merge($sendObject, $result['returned']);
				return $data;
			}

			$sendObject[$resultConfig['mergeResultToKey']] = $result['returned'];
			$data['body'] = $sendObject;
			return $data;
		}

		$data['body'] = $result['log'];
		if (isset($resultConfig['overwriteObjectWithResult']) === true
			&& filter_var($resultConfig['overwriteObjectWithResult'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === true
		) {
			$data['body'] = $result['returned'];
		}

		return $data;
	}//end applySyncRuleResult()

	/**
	 * Processes a file part creation rule.
	 *
	 * @param EndpointRuleDispatch $context The pipeline run, with the rule configuration, the endpoint the file part
	 *                                      rule is bound to and the id of the resulting object.
	 * @param array                $data    The created object in array form.
	 *
	 * @return array The updated object data.
	 *
	 * @throws ContainerExceptionInterface
	 * @throws DoesNotExistException
	 * @throws GuzzleException
	 * @throws LoaderError
	 * @throws MultipleObjectsReturnedException
	 * @throws NotFoundExceptionInterface
	 * @throws SyntaxError
	 * @throws \OCA\OpenRegister\Exception\ValidationException
	 * @throws \OCP\Files\InvalidPathException
	 * @throws \OCP\Files\NotFoundException
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function processFilePartRule(EndpointRuleDispatch $context, array $data): array|JSONResponse {
		$objectId = $context->objectId;
		if ($objectId === null) {
			throw new Exception('Filepart rules can only be applied after the object has been created');
		}

		$ruleConfig = $context->rule->getObject()['configuration'] ?? [];
		if (isset($ruleConfig['fileparts_create']) === false) {
			throw new Exception('No configuration found for fileparts_create');
		}

		$config = $ruleConfig['fileparts_create'];
		$endpointData = $context->endpoint->getObject();
		$targetId = explode('/', $endpointData['targetId'] ?? '');

		$registerId = $targetId[0];
		$superSchemaId = $targetId[1];

		return $this->filePartRules()->createParts(
			config: $config,
			data: $data,
			objectId: $objectId,
			registerId: $registerId,
			superSchemaId: $superSchemaId,
			present: fn ($mapper, ObjectEntity $object): array => $this->replaceInternalReferences(mapper: $mapper, object: $object)
		);
	}//end processFilePartRule()

	/**
	 * Processes the upload of a file part.
	 *
	 * @param EndpointRuleDispatch $context The pipeline run, with the rule configuration and the id of the object.
	 * @param array                $data    The data from the object in array form.
	 *
	 * @return array The updated object data.
	 *
	 * @throws DoesNotExistException
	 * @throws LoaderError
	 * @throws MultipleObjectsReturnedException
	 * @throws SyntaxError
	 * @throws \OCP\Files\InvalidPathException
	 * @throws \OCP\Files\NotFoundException
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function processFilePartUploadRule(EndpointRuleDispatch $context, array $data): array {
		$ruleConfig = $context->rule->getObject()['configuration'] ?? [];
		if (isset($ruleConfig['filepart_upload']) === false) {
			throw new Exception('No configuration found for filepart_upload');
		}

		$config = $ruleConfig['filepart_upload'];

		return $this->filePartRules()->uploadPart(config: $config, data: $data, objectId: $context->objectId);
	}//end processFilePartUploadRule()

	/**
	 * The fileparts_create / filepart_upload work, shared with their flow nodes.
	 *
	 * @return FilePartRules The rules.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function filePartRules(): FilePartRules {
		return new FilePartRules(
			objectService: $this->objectService,
			mappingService: $this->mappingService,
			storageService: $this->storageService,
			containerInterface: $this->containerInterface
		);
	}//end filePartRules()

	/**
	 * Refuse a JavaScript rule. Integriq runs no scripts: tenant-written code
	 * in a Nextcloud PHP process needs a sandbox integriq does not have. This
	 * rule used to return its input unchanged, which is worse than no rule.
	 * The register no longer stores the type; a rule saved before that fails
	 * here, loudly, the first time it runs.
	 *
	 * @param ObjectEntity $rule The rule.
	 * @param array $data The pipeline data (untouched).
	 *
	 * @return array Never returns.
	 *
	 * @throws Exception Always.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#requirement-a-javascript-rule-is-refused-req-gtp-003
	 */
	private function processJavaScriptRule(ObjectEntity $rule, array $data): array {
		unset($data);
		throw new Exception(
			sprintf(
				"Integriq runs no scripts, so the JavaScript rule '%s' was not run. Use a custom rule that names a plug-in, or a flow.",
				(string)($rule->getObject()['name'] ?? $rule->getUuid())
			)
		);
	}//end processJavaScriptRule()

	/**
	 * Run a `script` rule in the flow-code-runner ExApp, never in this process.
	 *
	 * The script sees the request parts as data without credential headers and
	 * may change only the parameters (its `query`), the headers and the body;
	 * a run over its limits or without the runner fails the request.
	 *
	 * @param EndpointRuleDispatch $context The rule being dispatched.
	 * @param array                $data    The pipeline data.
	 *
	 * @return array The pipeline data with the parts the script changed.
	 *
	 * @throws Exception When the rule has no source, its limits exceed the ceilings, or the run fails.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#requirement-a-script-rule-runs-in-the-isolated-runner-req-gtp-004
	 */
	private function processScriptRule(EndpointRuleDispatch $context, array $data): array {
		$rule = $context->rule;
		$config = (array)($rule->getObject()['configuration'] ?? []);
		$source = trim((string)($config['source'] ?? ''));
		$name = (string)($rule->getObject()['name'] ?? $rule->getUuid());
		if ($source === '') {
			throw new Exception(sprintf("The script rule '%s' has no source.", $name));
		}

		$timeoutMs = (int)($config['timeoutMs'] ?? ScriptRule::DEFAULT_TIMEOUT_MS);
		$memoryMb = (int)($config['memoryMb'] ?? ScriptRule::DEFAULT_MEMORY_MB);
		if ($this->scriptRule === null) {
			throw new Exception(sprintf("The script rule '%s' was not run: the script runtime is not wired.", $name));
		}

		$this->assertScriptLimits(name: $name, timeoutMs: $timeoutMs, memoryMb: $memoryMb);
		$request = $this->scriptRequest(timing: $context->timing, data: $data);

		$result = $this->runScript(
			context: $context,
			name: $name,
			script: ['source' => $source, 'timeoutMs' => $timeoutMs, 'memoryMb' => $memoryMb],
			request: $request
		);

		$data['parameters'] = $result['request']['query'];
		$data['headers'] = $result['request']['headers'];
		$data['body'] = $result['request']['body'];

		return $data;
	}//end processScriptRule()

	/**
	 * Run a script in the runner and record the run, whether it succeeded or failed.
	 *
	 * @param EndpointRuleDispatch $context The rule being dispatched.
	 * @param string               $name    The rule's name.
	 * @param array                $script  The script: `source`, `timeoutMs` and `memoryMb`.
	 * @param array                $request The request handed to the runner.
	 *
	 * @return array The runner's result.
	 *
	 * @throws Exception When the run fails.
	 */
	private function runScript(EndpointRuleDispatch $context, string $name, array $script, array $request): array {
		$source = $script['source'];
		$started = microtime(true);
		try {
			$result = $this->scriptRule->run(source: $source, request: $request, timeoutMs: $script['timeoutMs'], memoryMb: $script['memoryMb']);
		} catch (ScriptRunFailedException $e) {
			$this->recordFailedScriptRun(context: $context, name: $name, source: $source, failure: ['error' => $e, 'started' => $started]);
			throw new Exception(sprintf("The script rule '%s' failed: %s", $name, $e->getMessage()), 0, $e);
		}

		$this->recordScriptRun(
			context: $context,
			name: $name,
			run: [
				'statusCode' => Http::STATUS_OK,
				'message'    => sprintf("Script rule '%s' ran", $name),
				'durationMs' => (int)$result['durationMs'],
				'sourceHash' => $result['sourceHash'],
				'logs'       => $result['logs'],
			]
		);

		return $result;
	}//end runScript()

	/**
	 * Record a script run that failed in the runner.
	 *
	 * @param EndpointRuleDispatch $context The rule being dispatched.
	 * @param string               $name    The rule's name.
	 * @param string               $source  The script source.
	 * @param array                $failure The `error` thrown and the `started` microtime.
	 *
	 * @return void
	 */
	private function recordFailedScriptRun(EndpointRuleDispatch $context, string $name, string $source, array $failure): void {
		$this->recordScriptRun(
			context: $context,
			name: $name,
			run: [
				'statusCode' => Http::STATUS_INTERNAL_SERVER_ERROR,
				'message'    => $failure['error']->getMessage(),
				'durationMs' => (int)round((microtime(true) - $failure['started']) * 1000),
				'sourceHash' => hash('sha256', $source),
				'logs'       => [],
			]
		);
	}//end recordFailedScriptRun()

	/**
	 * Refuse a script rule whose limits exceed the runner's ceilings.
	 *
	 * @param string $name      The rule's name.
	 * @param int    $timeoutMs The rule's timeout.
	 * @param int    $memoryMb  The rule's memory limit.
	 *
	 * @return void
	 *
	 * @throws Exception When a limit exceeds its ceiling.
	 */
	private function assertScriptLimits(string $name, int $timeoutMs, int $memoryMb): void {
		$ceilings = $this->scriptRule->ceilings();
		$refusal = ScriptRule::refuseLimits(
			timeoutMs: $timeoutMs,
			memoryMb: $memoryMb,
			ceilingTimeout: $ceilings['timeoutMs'],
			ceilingMemory: $ceilings['memoryMb']
		);
		if ($refusal !== null) {
			throw new Exception(sprintf("The script rule '%s' was not run: %s", $name, $refusal));
		}
	}//end assertScriptLimits()

	/**
	 * The request parts a script sees, without credential headers.
	 *
	 * @param string $timing The rule timing, "before" or "after".
	 * @param array $data   The pipeline data.
	 *
	 * @return array The request handed to the runner.
	 */
	private function scriptRequest(string $timing, array $data): array {
		return [
			'timing'  => $timing,
			'method'  => (string)($data['method'] ?? ''),
			'path'    => (string)($data['path'] ?? ''),
			'query'   => (array)($data['parameters'] ?? []),
			'headers' => (array)($data['headers'] ?? []),
			'body'    => $data['body'] ?? null,
		];
	}//end scriptRequest()

	/**
	 * Leave a call log row for one script run: duration, outcome, source hash
	 * and the script's log lines (REQ-GTP-004). Best-effort: a logging failure
	 * never changes the request's outcome.
	 *
	 * @param EndpointRuleDispatch $context The rule being dispatched.
	 * @param string               $name    The rule's name.
	 * @param array                $run     `{statusCode, message, durationMs, sourceHash, logs}`.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#requirement-a-script-rule-runs-in-the-isolated-runner-req-gtp-004
	 */
	private function recordScriptRun(EndpointRuleDispatch $context, string $name, array $run): void {
		if ($context->dryRun === true) {
			return;
		}

		try {
			// System write, unscoped: the call_log schema is admin-only (REQ-OCD-012); the caller is not.
			$this->orObjectService->saveObject(
				object: [
					'statusCode'    => (int)$run['statusCode'],
					'statusMessage' => mb_substr((string)$run['message'], 0, 1000),
					'direction'     => 'outbound',
					'kind'          => 'triggered',
					'target'        => ScriptRunnerInterface::APP_ID,
					'durationMs'    => (int)$run['durationMs'],
					'request'       => [
						'rule'       => (string)$context->rule->getUuid(),
						'name'       => $name,
						'timing'     => $context->timing,
						'endpoint'   => (string)$context->endpoint->getUuid(),
						'sourceHash' => (string)$run['sourceHash'],
					],
					'response'      => [
						'status' => (int)$run['statusCode'],
						'logs'   => array_slice(array_map('strval', (array)$run['logs']), 0, 100),
					],
					'created'       => (new DateTime())->format('c'),
				] + $this->organisationSelf(object: $context->endpoint),
				options: RegisterSave::options(register: 'integriq', schema: 'call_log'),
				_rbac: false,
				_multitenancy: false
			);
		} catch (\Throwable $e) {
			$this->logger->warning('integriq: failed to record script rule call_log: '.$e->getMessage());
		}
	}//end recordScriptRun()

	/**
	 * Downloads a file based upon configuration
	 *
	 * @param EndpointRuleDispatch $context The pipeline run, with the rule configuration and the id of the requested object.
	 * @param array                $data    The data to perform the rule on.
	 *
	 * @return Response A response containing the file requested.
	 *
	 * @throws ContainerExceptionInterface
	 * @throws DoesNotExistException
	 * @throws NotFoundExceptionInterface
	 * @throws \OCP\Files\NotFoundException
	 * @throws \TypeError When the run has no object id.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function processDownloadRule(EndpointRuleDispatch $context, array $data): Response {
		$objectId = $context->requiredObjectId();
		$config = $context->rule->getObject()['configuration'] ?? [];

		/*
		 * @var ObjectEntity $object
		 */

		$object = $this->objectService->getOpenRegisters()->getMapper('objectEntity')->find(identifier: $objectId);

		$file = (new DownloadRuleFile(files: $this->orFileService))->find(
			object: $object,
			config: $config,
			parameters: (array)($data['parameters'] ?? [])
		);

		return new DataDownloadResponse(data: $file->getContent(), filename: $file->getName(), contentType: $file->getMimeType());
	}//end processDownloadRule()

	/**
	 * Checks if rule conditions are met.
	 *
	 * @param ObjectEntity $rule The rule object containing conditions to be checked.
	 * @param array $data The input data against which the conditions are evaluated.
	 * @param mixed $logicResult Reference parameter — receives the raw JSON-logic apply result.
	 *
	 * @return bool True if conditions are met, false otherwise.
	 *
	 * @throws Exception
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function checkRuleConditions(ObjectEntity $rule, array $data, mixed &$logicResult): bool {
		$conditions = $rule->getObject()['conditions'] ?? [];
		if (empty($conditions) === true) {
			return true;
		}

		return ($logicResult = JsonLogic::apply($conditions, $data)) == true;
	}//end checkRuleConditions()

	/**
	 * Updates request object with processed rule data.
	 *
	 * Return the overridden request.
	 *
	 * @param FlowToken $flowToken The current flow token to be amended.
	 * @param array $ruleData The processed rule data to update the request with.
	 *
	 * @return FlowToken The updated flow token with the amended request.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function updateRequestWithRuleData(FlowToken $flowToken, array $ruleData): FlowToken {
		$parameters = $ruleData['body']['_parameters'] ?? $flowToken->getRequestAmended()['parameters'];
		$method = $ruleData['body']['_method'] ?? $flowToken->getRequestAmended()['method'];
		$headers = $ruleData['body']['_headers'] ?? $flowToken->getRequestAmended()['headers'];

		$requestAmended = $flowToken->getRequestAmended();

		$requestAmended['method'] = $method;
		$requestAmended['parameters'] = $parameters;
		$requestAmended['headers'] = $headers;

		$flowToken->setRequestAmended($requestAmended);

		return $flowToken;
	}//end updateRequestWithRuleData()
}//end class

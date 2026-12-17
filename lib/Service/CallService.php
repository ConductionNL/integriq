<?php

/**
 * Integriq Call Service.
 *
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Provides functionality to handle API calls to a specified source within the
 * NextCloud environment. Manages the execution of HTTP requests using the
 * Guzzle HTTP client, while rendering templates with Twig and managing call
 * logs.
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
 * @todo We should test the effect of @Authors & @Package(s) in Class doc-blocks. And add them if possible.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 * @SuppressWarnings(PHPMD.CyclomaticComplexity)
 * @SuppressWarnings(PHPMD.NPathComplexity)
 * @SuppressWarnings(PHPMD.ExcessiveMethodLength)
 * @SuppressWarnings(PHPMD.BooleanArgumentFlag)
 * @SuppressWarnings(PHPMD.LongVariable)
 * @SuppressWarnings(PHPMD.MissingImport)
 * @SuppressWarnings(PHPMD.StaticAccess)
 * @SuppressWarnings(PHPMD.CamelCaseVariableName)
 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
 * @SuppressWarnings(PHPMD.UnusedLocalVariable)
 */

namespace OCA\Integriq\Service;

use Adbar\Dot;
use DateTime;
use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use OCA\Integriq\Exception\EgressRefusedException;
use OCA\Integriq\Kernel\EndpointContainment;
use OCA\Integriq\Outbound\Call\BodyCapturePolicyInterface;
use OCA\Integriq\Service\CaseSystem\CaseSystemOperations;
use OCA\Integriq\Observability\Otel\TraceParent;
use OCA\Integriq\Service\Call\CallData;
use OCA\Integriq\Service\Call\CallPreparation;
use OCA\Integriq\Service\Call\CallRequest;
use OCA\Integriq\Service\Call\FeedSource;
use OCA\Integriq\Service\Call\FinishedCall;
use OCA\Integriq\Service\Call\SourcePacer;
use OCA\Integriq\Service\Helper\ExecutionTraceContext;
use OCA\Integriq\Service\Helper\OrganisationBoundary;
use OCA\Integriq\Service\Helper\RegisterSave;
use OCA\Integriq\Service\Passwork\PassworkSession;
use OCA\Integriq\Service\Passwork\PassworkSourceCall;
use OCA\Integriq\Service\Residency\EgressResidencyPolicy;
use OCA\Integriq\Service\Security\EgressGuardInterface;
use OCA\Integriq\Service\Security\SensitiveFieldRegistry;
use OCA\Integriq\Twig\AuthenticationExtension;
use OCA\Integriq\Twig\AuthenticationRuntimeLoader;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\BulkBatchDefaults;
use OCA\OpenRegister\Kernel\Contracts\Value\BulkSaveOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\SavePolicy;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\IAppConfig;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Client\RequestExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Uid\Uuid;
use Twig\Environment;
use Twig\Error\LoaderError;
use Twig\Error\SyntaxError;
use Twig\Extension\SandboxExtension;
use Twig\Loader\ArrayLoader;
use Twig\Sandbox\SecurityPolicy;
use UnexpectedValueException;

/**
 * Executes outbound API calls against configured Sources and persists CallLog entries.
 *
 * @spec openspec/specs/http-call-engine/spec.md
 * @spec openspec/specs/http-call-engine/spec.md#requirement-brokered-dispatch-through-credentialbrokerservice-req-sbc-002
 *
 * relay() is the streaming entry point next to call(); both are the public
 * surface the endpoint handlers use.
 *
 * @SuppressWarnings(PHPMD.TooManyPublicMethods)
 */
class CallService implements CallServiceInterface {
	use OrganisationBoundary;

	private const BASE_FILENAME_LOCATION = '%s-%s';

	/**
	 * The certificate and key files writeFile() created, keyed by path, so
	 * removeFile() deletes only those and never a path taken from a config.
	 *
	 * @var array<string, string>
	 */
	private array $writtenFiles = [];

	/**
	 * Refuses a call, or a redirect, to an internal or metadata address (integriq#1004).
	 *
	 * Resolved from the server container on first use ({@see self::egressGuard()}),
	 * not injected, so the constructor keeps its ten parameters. A test sets it directly.
	 *
	 * @var EgressGuardInterface|null
	 */
	private ?EgressGuardInterface $egressGuard = null;

	/**
	 * Whether the guard was settled (resolved, or set directly), so that a null guard
	 * means "none" and not "not resolved yet". A test that wants no guard sets it.
	 *
	 * @var boolean
	 */
	private bool $egressGuardSettled = false;

	/**
	 * Sends the calls of a `passwork-session` source (passwork-source REQ-PWK-001).
	 *
	 * Built on first use ({@see self::passworkCall()}) from the injected session
	 * and this service's own client, which a test replaces after construction.
	 *
	 * @var PassworkSourceCall|null
	 */
	private ?PassworkSourceCall $passworkSourceCall = null;

	// Retention defaults moved to job_log / call_log x-openregister-archival annotations (adr-004).

	/**
	 * Built-in default RetryPolicy applied when neither the Source nor the
	 * caller configure one. `maxAttempts: 1` reproduces today's single-attempt
	 * dispatch exactly — retries are strictly opt-in per Source/Synchronization.
	 *
	 * @var array<string, mixed>
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-configurable-retry-policy-for-outbound-dispatch-req-007
	 */
	private const RETRY_DEFAULT_POLICY = [
		'maxAttempts' => 1,
		'backoffStrategy' => 'fixed',
		'baseDelayMs' => 500,
		'maxDelayMs' => 30000,
		'jitter' => false,
		'retryableStatusCodes' => [429, 502, 503, 504],
		'retryOnTimeout' => false,
	];

	/**
	 * Default consecutive-failure threshold before the per-Source circuit
	 * breaker opens, when the Source has not configured its own
	 * `circuitBreakerThreshold`. Mirrors {@see \OCA\Integriq\Connectors\PdokConnector::BREAKER_THRESHOLD}.
	 *
	 * @var integer
	 */
	private const BREAKER_DEFAULT_THRESHOLD = 5;

	/**
	 * Default cooldown (seconds) an open breaker stays open before the next
	 * dispatch is treated as a half-open probe, when the Source has not
	 * configured its own `circuitBreakerCooldownSeconds`. Mirrors
	 * {@see \OCA\Integriq\Connectors\PdokConnector::BREAKER_OPEN_SECONDS}.
	 *
	 * @var integer
	 */
	private const BREAKER_DEFAULT_COOLDOWN_SECONDS = 30;

	/**
	 * The shape of a prepared call, in the order every consumer reads it.
	 *
	 * @var array<string, mixed>
	 */
	private const PREPARED_CALL = [
		'shortCircuit' => null,
		'source' => null,
		'sourceData' => [],
		'config' => [],
		'method' => '',
		'url' => '',
		'endpoint' => '',
		'logBody' => false,
		'logFields' => [],
		'brokeredCredential' => null,
		'postRequest' => null,
		'retryPolicyOverride' => null,
		'successExpires' => null,
		'errorExpires' => null,
		'request' => null,
	];

	/**
	 * Guzzle HTTP client used to dispatch outbound requests.
	 *
	 * @var Client
	 */
	private Client $client;

	/**
	 * Whether call logs are buffered for a bulk write rather than saved per call.
	 *
	 * Off by default. Only a run that opts in ({@see self::bufferCallLogs()})
	 * and flushes in a `finally` turns it on.
	 *
	 * @var bool
	 */
	private bool $bufferCallLogs = false;

	/**
	 * Call log payloads awaiting the bulk write.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $callLogBuffer = [];

	/**
	 * Twig environment used to render templated configuration values.
	 *
	 * @var Environment
	 */
	private Environment $twig;

	/**
	 * Twig environment used to render the Source-relative upstream PATH of a
	 * `targetType: api` endpoint (ocon#1069).
	 *
	 * Deliberately separate from {@see $twig}: strict on undefined variables,
	 * without the authentication runtime, and without autoescape (values are
	 * percent-encoded for URL-path context instead). See
	 * {@see renderEndpointPath()} for why each of those differs.
	 *
	 * @var Environment
	 */
	private Environment $pathTwig;

	/**
	 * Cookie jar shared across calls in the same service instance.
	 *
	 * @var CookieJar
	 */
	private CookieJar $cookieJar;

	/**
	 * Retention (ms) applied to error CallLogs.
	 *
	 * @var integer
	 */
	private int $errorRetention;

	/**
	 * Retention (ms) applied to successful CallLogs.
	 *
	 * @var integer
	 */
	private int $successRetention;

	/**
	 * The constructor sets all needed variables.
	 *
	 * @param ORObjectService $objectService Object service used to persist CallLog rows.
	 * @param ArrayLoader $loader Twig loader used to render templated config strings.
	 * @param AuthenticationService $authenticationService Authentication service exposed to Twig templates.
	 * @param IAppConfig $appConfig App config used to read global retention overrides.
	 * @param LoggerInterface $logger Nextcloud logger used for security-policy warnings (#1011).
	 * @param BrokeredCallService $brokeredCallService Brokered (credentialRef) dispatch through the OpenRegister credential broker.
	 * @param SensitiveFieldRegistry $sensitiveFieldRegistry Shared secret-name detection registry used for CallLog redaction (secret-hygiene).
	 * @param BodyCapturePolicyInterface $bodyCapturePolicy Decides whether call bodies are stored (outbound-call-log-investigation-window).
	 * @param CaseSystemOperations|null $caseSystemOperations Answers case-system sources in-process (case-system-operations-for-decidiq).
	 * @param SourcePacer|null $pacer Spaces calls to a paced source (sources-outbound-rate-limit-pacing); no pacing when null.
	 * @param PassworkSession|null $passworkSession The `passwork-session` login (passwork-source REQ-PWK-001); such a source is refused when null.
	 *
	 * @SuppressWarnings(PHPMD.ExcessiveParameterList) One autowired collaborator per
	 * concern the engine delegates (persistence, brokering, redaction, body capture,
	 * and three optional source kinds); every call site names its arguments, so a
	 * parameter object would only move the list.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-brokered-dispatch-through-credentialbrokerservice-req-sbc-002
	 */
	public function __construct(
		private readonly ORObjectService $objectService,
		ArrayLoader $loader,
		AuthenticationService $authenticationService,
		private readonly IAppConfig $appConfig,
		private readonly LoggerInterface $logger,
		private readonly BrokeredCallService $brokeredCallService,
		private readonly SensitiveFieldRegistry $sensitiveFieldRegistry,
		private readonly BodyCapturePolicyInterface $bodyCapturePolicy,
		private readonly ?CaseSystemOperations $caseSystemOperations = null,
		private readonly ?SourcePacer $pacer = null,
		private readonly ?PassworkSession $passworkSession = null,
	) {
		$this->client = new Client([]);
		// NO AUTOESCAPE: this environment renders headers/query/body values for
		// an HTTP call, never HTML. Left at Twig's default (HTML) for a long
		// time — `&` in a credential was silently rewritten to `&amp;`, so a
		// resolved secret containing an ampersand went out wrong on every call
		// while every layer below (the credential broker, its encrypt/decrypt,
		// its storage) was provably correct. `$this->pathTwig` below already
		// sets this explicitly, with the same reasoning; it was never applied
		// here.
		$this->twig = new Environment($loader, ['autoescape' => false]);

		// Sandbox the call Twig environment — authentication templates should
		// only need to call the declared auth-helper functions; no PHP method
		// calls on arbitrary objects are permitted. The `date` filter formats a
		// time and reaches nothing; the source configuration is rendered here,
		// so a JWT payload's `{{ 'now'|date('U') }}` (every shipped ZGW set
		// source) needs it.
		$callSandboxPolicy = new SecurityPolicy(
			allowedTags: ['if', 'for', 'set', 'block'],
			allowedFilters: ['upper', 'lower', 'trim', 'default', 'escape', 'raw', 'replace', 'date'],
			allowedFunctions: ['oauthToken', 'decosToken', 'jwtToken', 'date', 'max', 'min', 'random'],
		);
		$this->twig->addExtension(new SandboxExtension(policy: $callSandboxPolicy, sandboxed: true));

		$this->twig->addExtension(new AuthenticationExtension());
		$this->twig->addRuntimeLoader(new AuthenticationRuntimeLoader(authenticationService: $authenticationService));

		// The upstream PATH renderer (ocon#1069). Same engine, same sandbox
		// shape, but strict on undefined variables (an unsatisfied placeholder
		// must fail, not silently produce an empty path segment), without the
		// authentication runtime (a URL is logged verbatim, so a credential
		// must not be reachable from a path template) and without autoescape
		// (renderEndpointPath() percent-encodes for URL-path context, which
		// HTML escaping would neither achieve nor be a no-op alongside).
		$this->pathTwig = new Environment(
			$loader,
			[
				'autoescape' => false,
				'strict_variables' => true,
			]
		);
		$this->pathTwig->addExtension(
			new SandboxExtension(
				policy: new SecurityPolicy(
					allowedTags: ['if', 'for', 'set'],
					allowedFilters: ['upper', 'lower', 'trim', 'default', 'replace'],
					allowedFunctions: [],
				),
				sandboxed: true
			)
		);

		$this->cookieJar = new CookieJar();

		// One resolver for every log writer: the configured value, else the
		// default the call_log schema declares (platform-admin-defaults).
		$retention = new RetentionSettings(appConfig: $this->appConfig);
		$this->errorRetention = $retention->get(kind: 'callLog');
		$this->successRetention = $retention->get(kind: 'success');

	}//end __construct()

	/**
	 * Calculates the used retention for created logs.
	 *
	 * Consists of the maximum of the retention from the source, and the global
	 * retention, unless either of both is 0, in which case retention is indefinite.
	 *
	 * @param integer ...$retentions The list of retentions in milliseconds to find the maximum duration for.
	 *
	 * @return \DateTime|null The calculated expiry.
	 *
	 * @throws \DateMalformedStringException On invalid datetime string composition.
	 *
	 * @TODO: At a later point in time this should be changed to using the most specific source for expiration
	 *
	 * @spec openspec/specs/http-call-engine/spec.md
	 */
	private function calculateExpires(...$retentions): ?\DateTime {
		if (in_array(0, $retentions, true) === true) {
			return null;
		}

		return new DateTime('now +' . max($retentions) . 'milliseconds');
	}//end calculateExpires()

	/**
	 * Renders a value using Twig templating if the value contains template syntax.
	 *
	 * If the value is an array, recursively renders each element.
	 *
	 * @param array|string $value The value to render, which can be a string or an array.
	 * @param array $sourceData The source data array used as context for rendering templates.
	 *
	 * @return array|string The rendered value, either as a processed string or an array.
	 *
	 * @throws LoaderError If there is an error loading a Twig template.
	 * @throws SyntaxError If there is a syntax error in a Twig template.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md
	 */
	private function renderValue(array|string $value, array $sourceData): array|string {
		if (is_array($value) === false
			&& str_contains(haystack: $value, needle: '{{') === true
			&& str_contains(haystack: $value, needle: '}}') === true
		) {
			return $this->twig->createTemplate(template: $value, name: 'sourceConfig')->render(context: ['source' => $sourceData]);
		}

		if (is_array($value) === true) {
			$value = array_map(
				function ($value) use ($sourceData) {
					if (is_string($value) === false && is_array($value) === false) {
						return $value;
					}

					return $this->renderValue(value: $value, sourceData: $sourceData);
				},
				$value
			);
		}

		return $value;
	}//end renderValue()

	/**
	 * Renders configuration values using Twig templating, applying the provided source as context.
	 *
	 * Recursively processes all values in the configuration array.
	 *
	 * @param array $configuration The configuration array to render.
	 * @param array $sourceData The source data array used as context for rendering templates.
	 *
	 * @return array The rendered configuration array.
	 *
	 * @throws LoaderError If there is an error loading a Twig template.
	 * @throws SyntaxError If there is a syntax error in a Twig template.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md
	 */
	private function renderConfiguration(array $configuration, array $sourceData): array {
		// A multipart part's contents are the file, not a template: a document
		// whose text holds `{{ ... }}` must go out byte for byte, so they are
		// set aside while the rest renders.
		$contents = [];
		if (is_array($configuration['multipart'] ?? null) === true) {
			foreach ($configuration['multipart'] as $index => $part) {
				if (is_array($part) === true && array_key_exists('contents', $part) === true) {
					$contents[$index] = $part['contents'];
					$configuration['multipart'][$index]['contents'] = '';
				}
			}
		}

		$rendered = array_map(
			function ($value) use ($sourceData) {
				if (is_string($value) === true || is_array($value) === true) {
					return $this->renderValue(value: $value, sourceData: $sourceData);
				}

				return $value;
			},
			$configuration
		);

		foreach ($contents as $index => $content) {
			$rendered['multipart'][$index]['contents'] = $content;
		}

		return $rendered;

	}//end renderConfiguration()

	/**
	 * Render a Source-relative upstream path from an inbound request context,
	 * then refuse it if the RESULT escapes the Source (ocon#1069).
	 *
	 * THE DEFECT
	 * ----------
	 * `EndpointService::handleSourceRequest()` hands the endpoint's authored
	 * `endpoint` string straight to {@see call()}, which concatenates it onto
	 * `source.location` with no substitution at all — Twig runs over
	 * `configuration` (see {@see renderConfiguration()}) and never over the
	 * path. An endpoint whose path is `/repos/{owner}/{repo}/issues` therefore
	 * sent the braces literally upstream, so a `targetType: api` endpoint could
	 * not parameterise its upstream path from the inbound request at all.
	 *
	 * WHY A SEPARATE TWIG ENVIRONMENT
	 * -------------------------------
	 * The engine is the same; two properties deliberately are not.
	 *
	 *  - `strict_variables` is ON. A placeholder the inbound request does not
	 *    satisfy is a failure, not an empty string: silently collapsing
	 *    `/repos/{{owner}}/issues` to `/repos//issues` would dispatch a
	 *    DIFFERENT upstream request and report success.
	 *  - The authentication functions (`oauthToken`, `jwtToken`, …) and the
	 *    `source` context are NOT exposed. `configuration` may carry a secret
	 *    because it is redacted before it reaches a CallLog; a URL is persisted
	 *    to `call_log.request.url` verbatim, so a secret that reaches the path
	 *    is a secret written to the log.
	 *
	 * SSRF CONTAINMENT
	 * ----------------
	 * Two independent layers, because templating means the effective path is
	 * only knowable at execute time:
	 *
	 *  1. Every substituted value is `rawurlencode()`d BEFORE rendering, so an
	 *     inbound value cannot contribute a `/`, `?`, `#` or a control
	 *     character to the path — only the authored literal can.
	 *  2. The FINAL rendered value is put through
	 *     {@see EndpointContainment::escapeCode()} — the app's single
	 *     containment predicate, the same rules `SourceCallNode` applies to a
	 *     rendered flow endpoint — plus an empty-segment check. An absolute
	 *     URL, a scheme-relative `//host`, a `../` traversal or a control
	 *     character is refused before any request is made.
	 *
	 * @param string $endpoint The authored, Source-relative path template.
	 * @param array $context The template context (inbound path/query/body values).
	 *
	 * @return string The rendered, containment-checked path.
	 *
	 * @throws UnexpectedValueException When a placeholder is unsatisfied, when the template
	 *                                  is unparseable, or when the rendered path escapes the
	 *                                  Source location.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md
	 */
	public function renderEndpointPath(string $endpoint, array $context): string {
		if ($endpoint === '') {
			return '';
		}

		$template = $this->normalisePathPlaceholders(endpoint: $endpoint);

		// Nothing to render, and therefore nothing new to check: an endpoint
		// without placeholders keeps its pre-ocon#1069 behaviour byte for byte.
		if (str_contains(haystack: $template, needle: '{{') === false) {
			return $endpoint;
		}

		try {
			$rendered = $this->pathTwig->createTemplate(template: $template, name: 'endpointPath')
				->render(context: $this->escapeForPathContext(value: $context));
		} catch (\Throwable $exception) {
			throw new UnexpectedValueException(
				'The endpoint path "' . $endpoint . '" could not be rendered from the request: '
				. $exception->getMessage()
			);
		}

		$escapeCode = EndpointContainment::escapeCode(endpoint: $rendered);
		if ($escapeCode !== null) {
			throw new UnexpectedValueException(
				'The rendered endpoint path "' . $rendered . '" is refused before any request is made: '
				. 'it must stay relative to the source location (' . $escapeCode . ').'
			);
		}

		// An empty path segment is what an unsatisfied placeholder used to look
		// like, and `//` is a host separator one normalisation away. Refused
		// rather than normalised, so a broken template is visible.
		if (str_contains(haystack: $rendered, needle: '//') === true) {
			throw new UnexpectedValueException(
				'The rendered endpoint path "' . $rendered . '" is refused before any request is made: '
				. 'it contains an empty path segment.'
			);
		}

		return $rendered;
	}//end renderEndpointPath()

	/**
	 * Rewrite whole-segment OpenAPI-style `{name}` placeholders into Twig.
	 *
	 * Anchored to a COMPLETE `/`-delimited segment holding nothing but a bare
	 * identifier, so a Twig segment (`{{ name }}`, which starts `{{`) can never
	 * match and no partial or expression-bearing text is touched. Both spellings
	 * are accepted because the app already uses `{{ }}` in `endpointArray`,
	 * while `{name}` is the spelling an OpenAPI-shaped upstream path is
	 * written in.
	 *
	 * @param string $endpoint The authored path template.
	 *
	 * @return string The template with single-brace placeholders normalised.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md
	 */
	private function normalisePathPlaceholders(string $endpoint): string {
		return implode(
			'/',
			array_map(
				static function (string $segment): string {
					$matches = [];
					if (preg_match('/^\{([A-Za-z_][A-Za-z0-9_]*)\}$/', $segment, $matches) === 1) {
						return '{{ ' . $matches[1] . ' }}';
					}

					return $segment;
				},
				explode('/', $endpoint)
			)
		);

	}//end normalisePathPlaceholders()

	/**
	 * Percent-encode every scalar in the path template's context.
	 *
	 * Applied BEFORE rendering rather than as a Twig filter, so containment
	 * does not depend on the endpoint author remembering to write one. A value
	 * that has been `rawurlencode()`d cannot contribute a path separator, a
	 * query/fragment delimiter or a control character to the rendered path —
	 * only the authored literal can.
	 *
	 * @param mixed $value The context value.
	 *
	 * @return mixed The value with every scalar percent-encoded.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md
	 */
	private function escapeForPathContext(mixed $value): mixed {
		if (is_array($value) === true) {
			return array_map(
				function ($item) {
					return $this->escapeForPathContext(value: $item);
				},
				$value
			);
		}

		if (is_bool($value) === true) {
			if ($value === true) {
				return 'true';
			}

			return 'false';
		}

		if (is_scalar($value) === false) {
			// Null and objects have no defensible path spelling; rendering one
			// would produce an empty segment, which is refused downstream.
			return '';
		}

		return rawurlencode((string)$value);
	}//end escapeForPathContext()

	/**
	 * Decides method based on configuration and returns that configuration.
	 *
	 * @param string $default The default method, used if no override is set.
	 * @param array $configuration The configuration to find overrides in.
	 * @param boolean $read For GET as default: decides if we are in a list or read (singular) endpoint.
	 *
	 * @return string
	 *
	 * @spec openspec/specs/http-call-engine/spec.md
	 */
	private function decideMethod(string $default, array $configuration, bool $read = false): string {
		$overrideKey = match ($default) {
			'POST' => 'createMethod',
			'PUT', 'PATCH' => 'updateMethod',
			'DELETE' => 'destroyMethod',
			default => 'listMethod',
		};

		if ($overrideKey === 'listMethod' && $read === true) {
			$overrideKey = 'readMethod';
		}

		if (isset($configuration[$overrideKey]) === true) {
			return $configuration[$overrideKey];
		}

		return $default;

	}//end decideMethod()

	/**
	 * Writes temporary file.
	 *
	 * @param string $baseFileName The base filename used as filename prefix.
	 * @param string $contents File contents to write.
	 *
	 * @return string File location on disk.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md
	 */
	private function writeFile(string $baseFileName, string $contents): string {
		// #1012(a): private keys and certs were previously written to
		// /var/tmp/<prefix>-<microtime><pid> with default umask perms
		// (world-readable on shared hosts) and a predictable name. Use
		// tempnam() in the system temp dir for unpredictable names + chmod 0600
		// immediately so the bytes are never readable to other local users.
		$prefix = 'oc_' . $baseFileName . '_';
		$tempDir = sys_get_temp_dir();
		$tempLocation = tempnam($tempDir, $prefix);
		if ($tempLocation === false) {
			// Fall back to legacy path; still chmod 0600 so we don't expand the
			// exposure window if tempnam genuinely fails.
			$stamp = (microtime() . getmypid());
			$tempLocation = sprintf($this::BASE_FILENAME_LOCATION, $baseFileName, $stamp);
		}

		// Replace escaped new lines with actual new lines for certificates.
		$contents = str_replace('\n', "\n", $contents);

		// Chmod BEFORE the contents land so the race window between create and
		// chmod is empty (tempnam creates with 0600 on Linux but we re-assert).
		@chmod($tempLocation, 0600);
		file_put_contents($tempLocation, $contents);
		@chmod($tempLocation, 0600);
		$this->writtenFiles[$tempLocation] = $tempLocation;

		return $tempLocation;
	}//end writeFile()

	/**
	 * Removes temporary file.
	 *
	 * @param string $filename Filesystem path to remove.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md
	 */
	private function removeFile($filename): void {
		// Silenced — the temp-cert hygiene cleanup must not raise if the file
		// is already gone (e.g. removed by a previous sync-path or never
		// written when tempnam returned false). #1012(a).
		// Only a file writeFile() made is removed, and by the path it recorded:
		// the config these names come from also carries request input (headers),
		// so a path read from it is never handed to unlink() itself.
		if (is_string($filename) === false || isset($this->writtenFiles[$filename]) === false) {
			return;
		}

		$path = $this->writtenFiles[$filename];
		unset($this->writtenFiles[$filename]);
		if (file_exists($path) === true) {
			@unlink($path);
		}

	}//end removeFile()

	/**
	 * Writes the certificate and ssl keys to disk, returns the filenames.
	 *
	 * @param array $config The configuration as stored in the source.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md
	 */
	public function getCertificate(array &$config) {
		if (isset($config['cert']) === true) {
			if (is_array($config['cert']) === true) {
				$config['cert'][0] = $this->writeFile(baseFileName: 'certificate', contents: $config['cert'][0]);
			}

			if (is_array($config['cert']) === false && is_string($config['cert']) === true) {
				$config['cert'] = $this->writeFile(baseFileName: 'certificate', contents: $config['cert']);
			}
		}

		if (isset($config['ssl_key']) === true) {
			if (is_array($config['ssl_key']) === true) {
				$config['ssl_key'][0] = $this->writeFile(baseFileName: 'privateKey', contents: $config['ssl_key'][0]);
			}

			if (is_array($config['ssl_key']) === false && is_string($config['ssl_key']) === true) {
				$config['ssl_key'] = $this->writeFile(baseFileName: 'privateKey', contents: $config['ssl_key']);
			}
		}

		if (isset($config['verify']) === true && is_string($config['verify']) === true) {
			$config['verify'] = $this->writeFile(baseFileName: 'verify', contents: $config['verify']);
		}

	}//end getCertificate()

	/**
	 * Removes certificates and private keys from disk if they are not necessary anymore.
	 *
	 * @param array $config The configuration with filenames.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md
	 */
	public function removeFiles(array $config): void {
		if (isset($config['cert']) === true) {
			if (is_array($config['cert']) === true) {
				$filename = $config['cert'][0];
			} else {
				$filename = $config['cert'];
			}

			$this->removeFile(filename: $filename);
		}

		if (isset($config['ssl_key']) === true) {
			if (is_array($config['ssl_key']) === true) {
				$filename = $config['ssl_key'][0];
			} else {
				$filename = $config['ssl_key'];
			}

			$this->removeFile(filename: $filename);
		}

		if (isset($config['verify']) === true && is_string($config['verify']) === true) {
			$this->removeFile(filename: $config['verify']);
		}

	}//end removeFiles()

	/**
	 * Formats a nullable DateTime as an ISO-8601 string, or returns null.
	 *
	 * Extracted from the repeated inline pattern inside call() to avoid duplication.
	 *
	 * @param \DateTime|null $expires The expiry date/time, or null for indefinite retention.
	 *
	 * @return string|null ISO-8601 formatted string, or null.
	 */
	private function formatExpires(?\DateTime $expires): ?string {
		if ($expires !== null) {
			return $expires->format('c');
		}

		return null;
	}//end formatExpires()

	/**
	 * Builds and persists an early-exit CallLog (before the HTTP request is made).
	 *
	 * Used when the source is disabled, has no location, or the rate limit is exceeded.
	 *
	 * @param ObjectEntity $source The source ObjectEntity.
	 * @param integer $statusCode HTTP-like status code to record (e.g. 409, 429).
	 * @param string $statusMessage Human-readable status message.
	 * @param \DateTime|null $expires Expiry for this log entry.
	 * @param array $extra Further fields for the log entry, such as a pacing refusal's `retryAfter`.
	 *
	 * @return ObjectEntity The persisted CallLog ObjectEntity.
	 *
	 * @throws \OCP\DB\Exception On persistence failure.
	 *
	 * @spec openspec/changes/archive/2026-11-17-integriq-tenant-scoping/specs/tenant-scoping/spec.md#requirement-a-user-only-reaches-their-own-organisations-integriq-objects-req-ten-001
	 */
	private function saveEarlyErrorLog(
		ObjectEntity $source,
		int $statusCode,
		string $statusMessage,
		?\DateTime $expires,
		array $extra = [],
	): ObjectEntity {
		$object = [
			'source' => $source->getUuid(),
			'direction' => 'outbound',
			'statusCode' => $statusCode,
			'statusMessage' => $statusMessage,
			'created' => (new DateTime())->format('c'),
		] + $extra;
		$formatted = $this->formatExpires(expires: $expires);
		if ($formatted !== null) {
			$object['expires'] = $formatted;
		}

		$object += $this->organisationSelf(object: $source);

		// The call_log schema is admin-only (REQ-OCD-012): the engine records the call
		// for whoever triggered it, so the write runs past RBAC.
		// System write, unscoped: the log carries the source's organisation (stamped above), not the caller's.
		return $this->objectService->saveObject(
			object: $object,
			options: RegisterSave::options(register: 'integriq', schema: 'call_log'),
			_rbac: false,
			_multitenancy: false
		);

	}//end saveEarlyErrorLog()

	/**
	 * Computes error and success expiry DateTimes from source retention settings.
	 *
	 * @param array $sourceData The raw source data array.
	 *
	 * @return array{errorExpires: \DateTime|null, successExpires: \DateTime|null}
	 *
	 * @throws \DateMalformedStringException On invalid datetime string composition.
	 */
	private function buildExpiryValues(array $sourceData): array {
		$errorRetention = (int)($sourceData['errorRetention'] ?? 0);
		$logRetention = (int)($sourceData['logRetention'] ?? 0);

		return [
			'errorExpires' => $this->calculateExpires(...[($errorRetention * 1000), $this->errorRetention]),
			'successExpires' => $this->calculateExpires(...[($logRetention * 1000), $this->successRetention]),
		];

	}//end buildExpiryValues()

	/**
	 * Resets the source rate-limit counters when the reset window has expired.
	 *
	 * If rateLimitReset is set and is in the past, clears rateLimitReset and
	 * rateLimitRemaining on the source and persists the updated source object.
	 *
	 * @param ObjectEntity $source The source ObjectEntity.
	 * @param array $sourceData The mutable source data array (modified in place).
	 *
	 * @return void
	 *
	 * @throws \OCP\DB\Exception On persistence failure.
	 */
	private function checkAndResetRateLimit(ObjectEntity $source, array &$sourceData): void {
		$rateLimitReset = ($sourceData['rateLimitReset'] ?? null);
		$rateLimitRemaining = ($sourceData['rateLimitRemaining'] ?? null);

		if ($rateLimitReset !== null
			&& $rateLimitRemaining !== null
			&& $rateLimitReset <= time()
		) {
			$sourceData['rateLimitReset'] = null;
			$sourceData['rateLimitRemaining'] = null;

			// System context (ocon#147): rate-limit bookkeeping is the engine writing back
			// to its own admin-owned config. The `source` schema is admin-only now, so a
			// non-admin-triggered call would otherwise fail to record its own rate-limit
			// state.
			$this->objectService->saveObject(
				object: $sourceData,
				options: RegisterSave::options(register: 'integriq', schema: 'source', uuid: $source->getUuid()),
				_rbac: false,
				_multitenancy: false
			);
		}

	}//end checkAndResetRateLimit()

	/**
	 * Merges the source-level configuration into the call-level configuration.
	 *
	 * When the source has a non-empty configuration array, it is applied via
	 * applyConfigDot() and merged (recursively) with the call config.
	 *
	 * `configuration` is the ONLY place a source's request settings come from:
	 * headers (`headers.X` or a nested `headers` object), query parameters, a
	 * Basic login (`auth`) and, for OAuth/JWT, `authentication`, used from a
	 * header through Twig (`Bearer {{ oauthToken(source) }}`). The deprecated
	 * top-level fields (`headers`, `auth`, `apikey`, `authorizationHeader`,
	 * `username`, `password`) are NOT read; the MigrateSourceLoginToConfiguration
	 * repair step moved their values into `configuration`.
	 *
	 * @param array $config The call-level configuration.
	 * @param array $sourceData The raw source data array.
	 *
	 * @return array The merged configuration.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-logs-in-with-the-login-it-declares-req-sdl-001
	 */
	private function mergeSourceConfiguration(array $config, array $sourceData): array {
		if (empty($sourceData['configuration'] ?? []) === false) {
			$config = array_merge_recursive($config, $this->applyConfigDot(config: $sourceData['configuration']));
		}

		return $config;
	}//end mergeSourceConfiguration()

	/**
	 * Handles preRequest / postRequest hooks in the config.
	 *
	 * Fires the preRequest sub-call synchronously (unless already in a support request),
	 * strips both keys from config, and returns the captured postRequest data (if any).
	 *
	 * @param ObjectEntity $source The source ObjectEntity.
	 * @param array $config The call configuration (modified in place — preRequest/postRequest
	 *                      removed).
	 * @param boolean $runningSupportRequest Whether we are already inside a support request.
	 *
	 * @return array|null The postRequest descriptor array, or null if none was set.
	 *
	 * @throws GuzzleException On HTTP transport failure during the preRequest call.
	 * @throws LoaderError On Twig loader error.
	 * @throws SyntaxError On Twig syntax error.
	 * @throws \OCP\DB\Exception On persistence failure.
	 */
	private function extractAndFirePreRequest(
		ObjectEntity $source,
		array &$config,
		bool $runningSupportRequest,
	): ?array {
		if (isset($config['preRequest']) === true && $runningSupportRequest === false) {
			$this->call(
				source: $source,
				endpoint: $config['preRequest']['endpoint'],
				config: $config['preRequest']['config'],
				runningSupportRequest: true
			);
			unset($config['preRequest']);
		}

		$postRequest = null;
		if (isset($config['postRequest']) === true) {
			$postRequest = $config['postRequest'];
			unset($config['postRequest']);
		}

		return $postRequest;
	}//end extractAndFirePreRequest()

	/**
	 * Normalises request headers, pagination, renders Twig placeholders, filters
	 * authentication keys, writes TLS certificates to disk, and extracts the logBody flag.
	 *
	 * Returns the cleaned config array and a boolean indicating whether the response
	 * body should be included in the CallLog even for non-error responses.
	 *
	 * @param array $config The call configuration to normalise (modified in place).
	 * @param array $sourceData The raw source data used for Twig rendering.
	 *
	 * @return array{config: array, logBody: boolean} Normalised config and logBody flag.
	 *
	 * @throws LoaderError If there is an error loading a Twig template.
	 * @throws SyntaxError If there is a syntax error in a Twig template.
	 */

	/**
	 * Returns true when the source location points at a loopback interface
	 * (localhost, 127.x.x.x, ::1 — including http://, https://, with or
	 * without trailing path/port). Used by the verify:false guard (#1011)
	 * to exempt local-dev configurations from the TLS-verification policy.
	 *
	 * @param string $location The raw source location string.
	 *
	 * @return boolean True when the host portion is loopback.
	 */
	private function isLoopbackLocation(string $location): bool {
		if ($location === '') {
			return false;
		}

		$host = (string)(parse_url($location, PHP_URL_HOST) ?? '');
		if ($host === '') {
			// Some sources carry just `localhost:8080` with no scheme.
			$location = preg_replace('/^https?:\/\//i', '', $location);
			$hostNoPath = strstr((string)$location, '/', true);
			if ($hostNoPath !== false) {
				$host = (string)$hostNoPath;
			} else {
				$host = (string)$location;
			}

			$hostNoPort = strstr($host, ':', true);
			if ($hostNoPort !== false) {
				$host = (string)$hostNoPort;
			}
		}

		$host = strtolower(trim($host, '[]'));
		if ($host === 'localhost' || $host === '::1') {
			return true;
		}

		if (str_starts_with($host, '127.') === true) {
			return true;
		}

		return false;
	}//end isLoopbackLocation()

	/**
	 * Validates and clamps incoming X-RateLimit-* header values to bounded,
	 * non-hostile ranges before they are persisted on the source. A
	 * misconfigured or malicious upstream that returned an `X-RateLimit-Reset`
	 * decades in the future could otherwise wedge Integriq into a
	 * permanent 429 against that source (#1012c).
	 *
	 * @param mixed $rawValue The raw value pulled from the response header.
	 * @param string $kind One of: 'reset', 'limit', 'remaining', 'window'.
	 *
	 * @return integer|null The clamped integer value, or null if the value cannot be sanely cast.
	 */
	private function clampRateLimitHeader(mixed $rawValue, string $kind): ?int {
		if (is_array($rawValue) === true) {
			$rawValue = reset($rawValue);
		}

		if (is_scalar($rawValue) === false) {
			return null;
		}

		if (is_numeric($rawValue) === false) {
			return null;
		}

		$value = (int)$rawValue;

		// Refuse negative values across the board.
		if ($value < 0) {
			return null;
		}

		switch ($kind) {
			case 'reset':
				// Reset is a Unix timestamp; clamp to "now + 24h" max — anything
				// beyond that is treated as adversarial. Anything in the past is
				// accepted unchanged (already-expired window resets immediately).
				$maxFuture = (time() + 86400);
				if ($value > $maxFuture) {
					return $maxFuture;
				}
				return $value;
			case 'limit':
			case 'remaining':
			case 'window':
				// Sane upper bound — a million calls/window is generous.
				$maxCounter = 1000000;
				if ($value > $maxCounter) {
					return $maxCounter;
				}
				return $value;
			default:
				return $value;
		}//end switch

	}//end clampRateLimitHeader()

	/**
	 * The request headers for the body the call sends.
	 *
	 * A multipart body carries its own Content-Type with the boundary, which
	 * Guzzle writes, so a configured Content-Type (whatever its case) is left
	 * out. A source that declares `Content-Type: application/json` for its
	 * other calls (every shipped ZGW set source does) would otherwise send the
	 * parts as JSON, and the Documenten API refuses a bestandsdeel that way
	 * (415). Any other call keeps its headers.
	 *
	 * @param array<string,mixed> $config The request configuration, with `headers`.
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/changes/archive/2026-12-06-connectors-case-system-document-delivery/specs/case-system-document-delivery/spec.md#requirement-a-filinq-delivery-becomes-a-document-in-the-case-system-req-csd-002
	 */
	private static function headersForBody(array $config): array {
		$headers = (array)($config['headers'] ?? []);
		if (isset($config['multipart']) === false) {
			return $headers;
		}

		return array_filter(
			$headers,
			static fn ($name): bool => strtolower((string)$name) !== 'content-type',
			ARRAY_FILTER_USE_KEY
		);
	}//end headersForBody()

	/**
	 * Refuse `verify: false` on a source unless that is explicitly allowed.
	 *
	 * @param array $config     The Guzzle config of the call.
	 * @param array $sourceData Source configuration data.
	 *
	 * @return array The config, with certificate verification forced back on when the override is refused.
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-25-synchronization-engine/tasks.md
	 */
	private function guardInsecureTls(array $config, array $sourceData): array {
		// #1011: a source can disable TLS certificate verification by setting
		// `verify: false` in its configuration. Without a guardrail, Guzzle
		// honours it silently and the connection is exposed to MITM — which
		// also leaks any credentials carried in the request. We refuse
		// `verify: false` unless either:
		// - the source location is loopback (localhost / 127.x / [::1]), or
		// - the admin has explicitly opted-in via the NC app config flag
		// `integriq.allow_insecure_tls = true`.
		if (array_key_exists('verify', $config) === true && $config['verify'] === false) {
			$location = (string)($sourceData['location'] ?? '');
			$isLocalhost = $this->isLoopbackLocation(location: $location);
			$allowInsecureTlsRaw = $this->appConfig->getValueString(
				'integriq',
				'allow_insecure_tls',
				'false'
			);
			$allowInsecureTls = filter_var($allowInsecureTlsRaw, FILTER_VALIDATE_BOOLEAN);

			if ($isLocalhost === false && $allowInsecureTls === false) {
				// Force TLS verification back on, log the override.
				$config['verify'] = true;
				$this->logger->warning(
					'CallService: refusing verify:false on non-localhost source — re-enabled TLS '
						. 'certificate verification. Set IAppConfig integriq.allow_insecure_tls=true to '
						. 'opt out (NOT recommended in production). #1011',
					['location' => $location]
				);
			}
		}//end if

		return $config;
	}//end guardInsecureTls()

	/**
	 * Normalise Guzzle request config with TLS and secret-redaction guards.
	 *
	 * Only the source-authored config is rendered. The per-call request data
	 * and the outside caller's input ({@see CallServiceInterface::CALLER_INPUT})
	 * are merged in afterwards, unrendered (iq-a-f2, api-f1), and so is the
	 * pagination page, which can be a cursor a third-party source handed back.
	 *
	 * @param array $config Raw Guzzle config array to normalise.
	 * @param array $sourceData Source configuration data.
	 * @param array $callData The per-call request data (see CallData::KEYS), merged in unrendered.
	 *
	 * @return array The normalised config with TLS and secret guards applied.
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-25-synchronization-engine/tasks.md
	 */
	private function normaliseRequestConfig(array $config, array $sourceData, array $callData = []): array {
		$callerInput = ($config[self::CALLER_INPUT] ?? []);
		unset($config[self::CALLER_INPUT]);

		$config = $this->guardInsecureTls(config: $config, sourceData: $sourceData);

		$pagination = ($config['pagination'] ?? null);
		unset($config['pagination']);

		$config = $this->renderConfiguration(configuration: $config, sourceData: $sourceData);
		$config = CallData::merge(config: $config, callData: $callData);

		if (is_array($pagination) === true) {
			// Body-based pagination (oc#94): POST-body sources like TED's v3
			// search take page/query as a static JSON body rather than query
			// parameters, so this substitutes the page value into the body at
			// the configured dot-path instead. Defaults to the pre-existing
			// query-string substitution when `paginationIn` is absent/`query`.
			if (($pagination['paginationIn'] ?? 'query') === 'body') {
				$config = $this->applyBodyPagination(config: array_merge($config, ['pagination' => $pagination]));
				unset($config['pagination']);
			} else {
				$config['query'][$pagination['paginationQuery']] = $pagination['page'];
			}
		}

		if (is_array($callerInput) === true && $callerInput !== []) {
			$config = CallData::mergeCallerInput(config: $config, callerInput: $callerInput);
		}

		// Make sure we do not have an array of accept headers but just one value.
		if (isset($config['headers']['accept']) === true && is_array($config['headers']['accept']) === true) {
			$config['headers']['accept'] = $config['headers']['accept'][0];
		}

		// The headers array, created when missing, without a Content-Type for a multipart body.
		$config['headers'] = self::headersForBody(config: $config);

		// Set authentication if needed.
		$this->getCertificate(config: $config);

		// Make sure to filter out all the authentication variables / secrets.
		$config = array_filter(
			$config,
			function ($key) {
				return str_contains(strtolower($key), 'authentication') === false;
			},
			ARRAY_FILTER_USE_KEY
		);

		// Only a caller on the allowlist keeps its bodies, and it says so by
		// passing its own class name: a bare true, or one set on a source's
		// configuration, stores nothing (outbound-call-log REQ-OCD-010).
		$caller  = ($config['logBody'] ?? null);
		$logBody = (is_string($caller) === true && in_array($caller, BodyCapturePolicyInterface::LOG_BODY_ALLOWLIST, true) === true);
		unset($config['logBody']);

		// We want to surpress guzzle exceptions and return the response instead.
		$config['http_errors'] = false;

		return ['config' => $config, 'logBody' => $logBody];
	}//end normaliseRequestConfig()

	/**
	 * Warn once per call when per-call request data looks like a Twig template (pp-f1).
	 *
	 * Before api-f1 a template in per-call config (a synchronization's
	 * `sourceConfig` headers or query, a flow step's request config, the
	 * source test dialog) was rendered with the source in context. It is now
	 * sent literally, which an admin would otherwise only notice as a 401 or
	 * an unfiltered result. The warning names the source and the keys, never
	 * the values: they can be credentials or personal data.
	 *
	 * @param ObjectEntity $source   The source being called.
	 * @param array        $callData The per-call request data, unrendered.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md
	 */
	private function warnAboutUnrenderedTemplates(ObjectEntity $source, array $callData): void {
		$keys = CallData::templateKeys(callData: $callData);
		if ($keys === []) {
			return;
		}

		$this->logger->warning(
			'CallService: per-call request data is not rendered as Twig; move the template into the source configuration',
			[
				'source' => (string)($source->getUuid() ?? ''),
				'sourceName' => (string)($source->getObject()['name'] ?? ''),
				'keys' => $keys,
			]
		);
	}//end warnAboutUnrenderedTemplates()

	/**
	 * Substitutes the current pagination page value into the JSON request
	 * body at the configured dot-path (oc#94), instead of the query string.
	 *
	 * `$config['body']` at this point is the fresh per-call render of the
	 * source's static `configuration.body` template (re-merged every call by
	 * `mergeSourceConfiguration()` — never accumulated across pages), so
	 * decoding, bumping one path, and re-encoding here cannot compound across
	 * pages. When the body is missing or not valid JSON, substitution starts
	 * from an empty object rather than silently dropping the page value.
	 *
	 * @param array $config The call configuration, carrying `pagination`
	 *                      (`paginationQuery` dot-path + `page` value) and,
	 *                      usually, a `body` JSON string template.
	 *
	 * @return array The config with `body` rewritten to carry the new page value.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-post-body-sources-and-body-based-pagination-req-010
	 */
	private function applyBodyPagination(array $config): array {
		$bodyPath = ($config['pagination']['paginationQuery'] ?? 'page');
		$page = $config['pagination']['page'];

		$decodedBody = json_decode((string)($config['body'] ?? ''), true);
		if (is_array($decodedBody) === false) {
			$decodedBody = [];
		}

		$dot = new Dot($decodedBody);
		$dot->set($bodyPath, $page);
		$config['body'] = json_encode($dot->all());

		return $config;
	}//end applyBodyPagination()

	/**
	 * Dispatches the HTTP request (SOAP or Guzzle) and returns the response.
	 *
	 * For asynchronous calls this method returns the Guzzle Promise directly
	 * (same behaviour as the original inline code — the caller returns it immediately).
	 * Removes TLS certificate files from disk after the request completes or fails.
	 *
	 * @param ObjectEntity $source The source ObjectEntity.
	 * @param string $method The HTTP method to use.
	 * @param string $url The full URL to request (used for Guzzle; SOAP uses $endpoint as the action).
	 * @param string $endpoint The raw endpoint path (used as the SOAPAction for SOAP sources).
	 * @param array $config The Guzzle request configuration (passed by reference so cert files can be cleaned up).
	 * @param boolean $asynchronous Whether to dispatch asynchronously.
	 * @param array|null $brokeredCredential Resolved brokered identity ({credentialId, actingUserId}) from
	 *                                       BrokeredCallService::prepare(), or null for the legacy Guzzle/SOAP path.
	 * @param mixed $sink Optional stream resource. When given, it is passed to Guzzle as the
	 *                    `sink` request option so the response body streams into it instead of
	 *                    being buffered. Kept OUT of $config so it is never logged/persisted
	 *                    (a resource is not JSON-persistable). Guzzle HTTP path only; ignored
	 *                    by the SOAP and brokered branches. Null = unchanged behaviour.
	 * @param callable|null $onHeaders Optional callback invoked with the PSR-7 response once its headers have
	 *                                 arrived and before the body is downloaded (Guzzle `on_headers` option).
	 *                                 Kept OUT of $config for the same reason as $sink — a closure is not
	 *                                 JSON-persistable and must not reach Twig rendering or redaction. Used by
	 *                                 the concurrent file fetcher to gate admission on in-flight
	 *                                 `Content-Length` (ocon#111). Guzzle HTTP path only.
	 *
	 * @return mixed A Guzzle Response (sync), a Guzzle Promise (async), or a Response from SOAPService.
	 *
	 * @throws GuzzleException On HTTP transport failure.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-brokered-dispatch-through-credentialbrokerservice-req-sbc-002
	 * @spec openspec/specs/synchronization-files/spec.md#requirement-binary-file-downloads-shall-stream-to-storage-without-full-in-memory-buffering
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-outbound-http-call-orchestration-with-calllog-persistence-req-001
	 */
	private function dispatchRequest(
		ObjectEntity $source,
		string $method,
		string $url,
		string $endpoint,
		array &$config,
		bool $asynchronous,
		?array $brokeredCredential = null,
		mixed $sink = null,
		?callable $onHeaders = null,
	): mixed {
		// Brokered branch (REQ-SBC-002): a credentialRef source dispatches
		// IN-PROCESS through the OpenRegister credential broker — the internal
		// Guzzle client is NOT invoked. The broker return is adapted to a
		// PSR-7 response so buildResponseData() / buildAndPersistCallLog() /
		// sourceRateLimit() run unchanged (one write path, CallLog parity).
		// Refuse an internal, metadata or plain-http target (integriq#1004) before
		// anything is sent, brokered calls included.
		$refused = $this->refuseEgress(source: $source, url: $url, config: $config, asynchronous: $asynchronous);
		if ($refused !== null) {
			return $refused;
		}

		if ($brokeredCredential !== null) {
			return $this->brokeredCallService->dispatch(
				credentialId: (string)$brokeredCredential['credentialId'],
				actingUserId: $brokeredCredential['actingUserId'],
				method: $method,
				url: $url,
				config: $config,
			);
		}

		// A soap or case-system source is answered in-process; every other
		// source goes out over HTTP.
		$response = $this->dispatchInProcess(source: $source, endpoint: $endpoint, config: $config, asynchronous: $asynchronous);

		if ($response !== null) {
			$this->removeFiles(config: $config);

			return $response;
		}

		// Stream the response body straight into the caller's sink resource when
		// one is supplied (stream-file-content #110). The sink is added only to the
		// options handed to Guzzle — never to $config, which is logged/redacted/
		// persisted and cannot carry a resource.
		return $this->dispatchOverHttp(
			request: [
				'source'       => $source,
				'method'       => $method,
				'url'          => $url,
				'asynchronous' => $asynchronous,
				'options'      => $this->buildRequestOptions(config: $config, sink: $sink, onHeaders: $onHeaders),
			],
			config: $config,
		);
	}//end dispatchRequest()

	/**
	 * Send a request over HTTP (Guzzle, or the Passwork session sender) and settle its files.
	 *
	 * A passwork-session source may refresh and repeat its call, so it is
	 * always sent synchronously; an asynchronous caller gets it settled. An
	 * asynchronous Guzzle call removes its files when its promise settles.
	 *
	 * @param array{source: ObjectEntity, method: string, url: string, asynchronous: bool, options: array} $request The request.
	 * @param array                                                                                        $config  The request configuration.
	 *
	 * @return mixed A Guzzle Response, or a Promise for an asynchronous call.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-outbound-http-call-orchestration-with-calllog-persistence-req-001
	 */
	private function dispatchOverHttp(array $request, array $config): mixed {
		$request['passwork'] = $this->passworkCall(source: $request['source']);
		$response            = $this->sendGuarded(request: $request, config: $config);
		if ($response instanceof PromiseInterface) {
			return $response;
		}

		$this->removeFiles(config: $config);
		if ($request['asynchronous'] === true && $request['passwork'] !== null) {
			return new FulfilledPromise($response);
		}

		return $response;
	}//end dispatchOverHttp()

	/**
	 * Send a request once, turning a transfer failure into the response it stands for.
	 *
	 * @param array $request The request, with its passwork sender (or null).
	 * @param array $config  The request configuration, whose files a failure removes.
	 *
	 * @return mixed A Guzzle Response, or a Promise for an asynchronous call.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-outbound-http-call-orchestration-with-calllog-persistence-req-001
	 */
	private function sendGuarded(array $request, array $config): mixed {
		try {
			return $this->sendOnce(request: $request, config: $config);
		} catch (BadResponseException $e) {
			$this->removeFiles(config: $config);
			return $e->getResponse();
		} catch (NetworkExceptionInterface | EgressRefusedException $exception) {
			// PSR-18's network failure, not a Guzzle class: Nextcloud core loads
			// its own Guzzle, and Guzzle 7's ConnectException and Guzzle 8's
			// NetworkException both implement it. A refused or reset connection,
			// a timeout without a response or a proxy refusing the tunnel is the
			// same unreachable upstream and gets the same 503 log. A redirect the
			// egress guard refused answers 403 (integriq#1004).
			$this->removeFiles(config: $config);
			return self::unreachable(exception: $exception);
		} catch (RequestExceptionInterface $exception) {
			// Any other transfer failure. The Guzzle that loads first (core's
			// Guzzle 7) raises a plain RequestException for a cURL error it does
			// not class as a connect error, such as error 56 when a proxy refuses
			// the CONNECT tunnel. It escaped this method, so no call log was
			// written and callers turned the proxy's status into their own HTTP
			// answer (a sync test answered 502). Use its response when it carries
			// one, otherwise treat the upstream as unreachable like above.
			$this->removeFiles(config: $config);
			return self::failedTransferResponse(exception: $exception);
		}//end try
	}//end sendGuarded()

	/**
	 * Send a request once: through the passwork session, asynchronously, or synchronously.
	 *
	 * @param array $request The request, with its passwork sender (or null).
	 * @param array $config  The request configuration.
	 *
	 * @return mixed A Guzzle Response, or a Promise for an asynchronous call.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-outbound-http-call-orchestration-with-calllog-persistence-req-001
	 */
	private function sendOnce(array $request, array $config): mixed {
		if ($request['passwork'] !== null) {
			return $request['passwork']->send(
				sourceData: $request['source']->getObject(),
				method: $request['method'],
				url: $request['url'],
				requestOptions: $request['options']
			);
		}

		if ($request['asynchronous'] === true) {
			return $this->requestAsyncWithCleanup(method: $request['method'], url: $request['url'], requestOptions: $request['options'], config: $config);
		}

		return $this->client->request($request['method'], $request['url'], $request['options']);
	}//end sendOnce()

	/**
	 * The Passwork session sender when the source logs in with `passwork-session`, else null.
	 *
	 * @param ObjectEntity $source The source being called.
	 *
	 * @return PassworkSourceCall|null
	 *
	 * @spec openspec/changes/passwork-source/specs/passwork-source/spec.md#requirement-a-source-can-log-in-with-a-passwork-session-req-pwk-001
	 */
	private function passworkCall(ObjectEntity $source): ?PassworkSourceCall {
		if (PassworkSourceCall::applies(sourceData: $source->getObject()) === false) {
			return null;
		}

		if ($this->passworkSourceCall === null) {
			$this->passworkSourceCall = new PassworkSourceCall(session: $this->passworkSession, client: $this->client);
		}

		return $this->passworkSourceCall;
	}//end passworkCall()

	/**
	 * Send a request asynchronously and remove its temporary certificate files once it settles.
	 *
	 * #1012(b): the async branch previously returned the Promise immediately and
	 * skipped removeFiles, so temp cert/key files leaked on disk. Cleanup is attached
	 * to the promise's then/otherwise so the same hygiene applies regardless of
	 * dispatch mode; the caller gets the same Promise object, with the same eventual
	 * response or rejection. The certificate paths are snapshotted now because the
	 * caller mutates $config after this returns.
	 *
	 * @param string $method         The HTTP method.
	 * @param string $url            The full URL.
	 * @param array  $requestOptions The Guzzle options to send with.
	 * @param array  $config         The request configuration holding the certificate paths.
	 *
	 * @return PromiseInterface The pending request.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-outbound-http-call-orchestration-with-calllog-persistence-req-001
	 */
	private function requestAsyncWithCleanup(string $method, string $url, array $requestOptions, array $config): PromiseInterface {
		$certPaths = $this->snapshotCertPaths(config: $config);
		$promise = $this->client->requestAsync($method, $url, $requestOptions);
		$promise->then(
			function ($asyncResponse) use ($certPaths) {
				$this->removeFiles(config: $certPaths);

				return $asyncResponse;
			},
			function ($asyncReason) use ($certPaths) {
				$this->removeFiles(config: $certPaths);

				return $asyncReason;
			}
		);

		return $promise;
	}//end requestAsyncWithCleanup()

	/**
	 * The response to log for a transfer failure: the upstream's own response when
	 * the exception carries one, otherwise the unreachable-upstream answer.
	 *
	 * @param RequestExceptionInterface $exception The transfer failure.
	 *
	 * @return ResponseInterface The response to continue with.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-outbound-http-call-orchestration-with-calllog-persistence-req-001
	 */
	private static function failedTransferResponse(RequestExceptionInterface $exception): ResponseInterface {
		$response = null;
		if (method_exists($exception, 'getResponse') === true) {
			$response = $exception->getResponse();
		}

		if ($response instanceof ResponseInterface === false) {
			$response = self::unreachable(exception: $exception);
		}

		return $response;
	}//end failedTransferResponse()

	/**
	 * Why the egress guard refuses this URL, or null when it may be called (integriq#970).
	 *
	 * For a caller that must decide before it records a source for the URL.
	 *
	 * @param string $url The URL.
	 *
	 * @return string|null The refusal, naming the rule and the host, or null.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-outbound-http-call-orchestration-with-calllog-persistence-req-001
	 */
	public function egressRefusalFor(string $url): ?string {
		try {
			$this->egressGuard()?->assertAllowed(url: $url);
		} catch (EgressRefusedException $exception) {
			return $exception->getMessage();
		}

		return null;
	}//end egressRefusalFor()

	/**
	 * The egress guard, from the server container when none was set.
	 *
	 * Outside Nextcloud (a unit test that set none) there is no container and no guard.
	 *
	 * @return EgressGuardInterface|null
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) `\OCP\Server::get()` is the public container accessor.
	 */
	private function egressGuard(): ?EgressGuardInterface {
		if ($this->egressGuard === null && $this->egressGuardSettled === false && class_exists(\OC::class, false) === true) {
			try {
				// phpcs:ignore CustomSniffs.Nextcloud.NoServiceLocator.GlobalContainerLookup -- lazy, only inside a booted Nextcloud (guarded by class_exists above); constructor injection would change the ten-parameter signature the tests build positionally.
				$this->egressGuard = \OCP\Server::get(EgressGuardInterface::class);
				$this->egressGuardSettled = true;
			} catch (\Throwable) {
				$this->egressGuard = null;
			}
		}

		return $this->egressGuard;
	}//end egressGuard()

	/**
	 * Answer a call whose target the egress guard refuses, or null to send it.
	 *
	 * Feed and case-system sources are answered in-process and send nothing, so
	 * they are not judged. The refusal is a 403 response, so the call log
	 * records it like any other failed call.
	 *
	 * @param ObjectEntity $source       The source.
	 * @param string       $url          The assembled request URL.
	 * @param array        $config       The request configuration (its temp cert files are removed on refusal).
	 * @param boolean      $asynchronous Whether the caller expects a promise.
	 *
	 * @return ResponseInterface|FulfilledPromise|null The refusal, or null when the call may go out.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-outbound-http-call-orchestration-with-calllog-persistence-req-001
	 */
	private function refuseEgress(ObjectEntity $source, string $url, array $config, bool $asynchronous): ResponseInterface|FulfilledPromise|null {
		$sourceType = ($source->getObject()['type'] ?? null);
		$guard = $this->egressGuard();
		if ($guard === null
			|| $sourceType === FeedSource::SOURCE_TYPE
			|| $sourceType === CaseSystemOperations::SOURCE_TYPE
		) {
			return null;
		}

		try {
			$guard->assertAllowed(url: $url);
		} catch (EgressRefusedException $exception) {
			$this->removeFiles(config: $config);
			$this->logger->warning(
				'Integriq refused an outbound call: ' . $exception->getMessage(),
				['app' => 'integriq', 'source' => $source->getUuid()]
			);

			return $this->inProcessAnswer(response: self::egressRefusal(exception: $exception), asynchronous: $asynchronous);
		}

		return null;
	}//end refuseEgress()

	/**
	 * The response that stands in for a call that never got an answer.
	 *
	 * @param \Throwable $exception A network failure, or an egress refusal of a redirect.
	 *
	 * @return Response 403 for a refusal, 503 for an unreachable upstream.
	 */
	private static function unreachable(\Throwable $exception): Response {
		if ($exception instanceof EgressRefusedException) {
			return self::egressRefusal(exception: $exception);
		}

		return new Response(status: 503, body: $exception->getMessage());
	}//end unreachable()

	/**
	 * The 403 response that stands in for a refused call.
	 *
	 * @param EgressRefusedException $exception The refusal; its message names the rule and the host, never a credential.
	 *
	 * @return Response
	 */
	private static function egressRefusal(EgressRefusedException $exception): Response {
		return new Response(
			status: 403,
			headers: ['Content-Type' => 'application/json'],
			body: (string)json_encode(['message' => 'Egress refused: ' . $exception->getMessage()])
		);
	}//end egressRefusal()

	/**
	 * Answer a source that needs no HTTP request of its own, or null for any other.
	 *
	 * A feed source is answered by {@see FeedSource} (connectors-job-board-multiposting,
	 * design D2); a soap source by SOAPService; a case-system source by
	 * {@see CaseSystemOperations} (case-system-operations-for-decidiq, design
	 * D1). Each answers a PSR-7 response, so the call log, redaction and rate
	 * limit run as for any source. An asynchronous caller receives the
	 * case-system answer as a fulfilled promise.
	 *
	 * @param ObjectEntity $source The source.
	 * @param string $endpoint The endpoint (the SOAPAction, or /case-system/<operation>).
	 * @param array $config The request configuration.
	 * @param boolean $asynchronous Whether the caller expects a promise.
	 *
	 * @return mixed A response, a promise, or null when the source goes out over HTTP.
	 *
	 * @spec openspec/changes/archive/2026-11-12-case-system-operations-for-decidiq/specs/case-system-operations/spec.md#requirement-a-case-system-source-answers-five-operations-in-process-req-cso-001
	 */
	private function dispatchInProcess(ObjectEntity $source, string $endpoint, array $config, bool $asynchronous): mixed {
		$sourceType = ($source->getObject()['type'] ?? null);

		if ($sourceType === FeedSource::SOURCE_TYPE) {
			return $this->inProcessAnswer(response: (new FeedSource())->answer(source: $source), asynchronous: $asynchronous);
		}

		if ($sourceType === 'soap') {
			// Warning: This functionality requires ext-soap and ext-xsd.
			$soapService = new SOAPService($this->cookieJar);

			return $soapService->callSoapSource(source: $source, soapAction: $endpoint, config: $config);
		}

		if ($sourceType !== CaseSystemOperations::SOURCE_TYPE) {
			return null;
		}

		$response = new Response(
			status: 503,
			headers: ['Content-Type' => 'application/json'],
			body: '{"message":"Case-system operations are not available on this instance."}'
		);
		if ($this->caseSystemOperations !== null) {
			$response = $this->caseSystemOperations->handle(source: $source, endpoint: $endpoint, config: $config);
		}

		return $this->inProcessAnswer(response: $response, asynchronous: $asynchronous);
	}//end dispatchInProcess()

	/**
	 * An in-process answer as the caller expects it: the response, or a fulfilled promise of it.
	 *
	 * @param ResponseInterface $response     The answer.
	 * @param boolean           $asynchronous Whether the caller expects a promise.
	 *
	 * @return ResponseInterface|FulfilledPromise The answer, as a promise for an asynchronous caller.
	 *
	 * @spec openspec/specs/job-board-connectors/spec.md#requirement-linkedin-and-indeed-are-job-board-templates-req-jbc-002
	 */
	private function inProcessAnswer(ResponseInterface $response, bool $asynchronous): ResponseInterface|FulfilledPromise {
		if ($asynchronous === true) {
			return new FulfilledPromise($response);
		}

		return $response;
	}//end inProcessAnswer()

	/**
	 * Assemble the options handed to Guzzle from the persisted request config
	 * plus the two transport-only extras.
	 *
	 * `sink` and `on_headers` are added HERE and never merged into `$config`.
	 * `$config` is Twig-rendered, secret-redacted and persisted into
	 * `call_log.request`, and neither a stream/path sink nor a closure belongs in
	 * a JSON payload — a closure cannot even be encoded. Keeping the split in one
	 * small helper also keeps {@see dispatchRequest()} under its complexity
	 * budget as transport-only options accumulate.
	 *
	 * @param array $config The Guzzle request configuration (logged and persisted).
	 * @param mixed $sink Optional sink (a temp-file PATH for the streaming download path), or null.
	 * @param callable|null $onHeaders Optional response-headers callback, or null.
	 *
	 * @return array The request options to hand to the Guzzle client.
	 *
	 * @spec openspec/specs/synchronization-files/spec.md#requirement-binary-file-downloads-shall-stream-to-storage-without-full-in-memory-buffering
	 * @spec openspec/specs/synchronization-files/spec.md#requirement-concurrency-shall-be-capped-and-configurable
	 */
	private function buildRequestOptions(array $config, mixed $sink, ?callable $onHeaders): array {
		if ($sink !== null) {
			$config['sink'] = $sink;
		}

		// Guzzle invokes this once the response headers have arrived and before
		// the body is downloaded — which is what lets the concurrent file fetcher
		// gate admission on in-flight `Content-Length` (ocon#111).
		if ($onHeaders !== null) {
			$config['on_headers'] = $onHeaders;
		}

		return $this->guardRedirects(config: $config);
	}//end buildRequestOptions()

	/**
	 * Judge every redirect target with the egress guard (integriq#1004).
	 *
	 * A public source answering `302 Location: http://169.254.169.254/` would
	 * otherwise be followed. Redirects stay off when the source turned them
	 * off; otherwise Guzzle's defaults are kept and each hop is judged before
	 * it is followed. A refused hop throws, and dispatchRequest() answers 403.
	 *
	 * @param array $config The Guzzle request options.
	 *
	 * @return array The options with an `on_redirect` check added.
	 */
	private function guardRedirects(array $config): array {
		$redirects = ($config['allow_redirects'] ?? true);
		$guard = $this->egressGuard();
		if ($guard === null || $redirects === false) {
			return $config;
		}

		if (is_array($redirects) === false) {
			$redirects = [];
		}

		$earlier = ($redirects['on_redirect'] ?? null);
		$redirects['on_redirect'] = static function ($request, $response, $uri) use ($guard, $earlier): void {
			$guard->assertAllowed(url: (string)$uri);
			if (is_callable($earlier) === true) {
				$earlier($request, $response, $uri);
			}
		};
		$config['allow_redirects'] = $redirects;

		return $config;
	}//end guardRedirects()

	/**
	 * Snapshot the cert/key/verify file paths from a Guzzle config so a later
	 * cleanup callback can find them even after the caller has mutated $config.
	 * Used by the async path (#1012b) where the request returns a Promise and
	 * the cleanup runs at promise settle time.
	 *
	 * @param array $config The Guzzle request config.
	 *
	 * @return array A minimal config array carrying only the paths removeFiles knows about.
	 */
	private function snapshotCertPaths(array $config): array {
		$snapshot = [];
		if (isset($config['cert']) === true) {
			$snapshot['cert'] = $config['cert'];
		}

		if (isset($config['ssl_key']) === true) {
			$snapshot['ssl_key'] = $config['ssl_key'];
		}

		if (isset($config['verify']) === true && is_string($config['verify']) === true) {
			$snapshot['verify'] = $config['verify'];
		}

		return $snapshot;
	}//end snapshotCertPaths()

	/**
	 * Decode the response body and build the structured request/response data the call log stores.
	 *
	 * Security: never persist live secrets to the CallLog. Secret-bearing
	 * locations are redacted from the config copy written into 'request', from
	 * the URL (which may carry query-string secrets), and from the response body
	 * (which can echo the request URL with its query secrets). The actual
	 * outbound call has already been dispatched with the REAL secrets before
	 * this runs.
	 *
	 * @param FinishedCall $call The dispatched call.
	 *
	 * @return array{request: array<string, mixed>, response: array<string, mixed>} The structured data.
	 */
	private function buildResponseData(FinishedCall $call): array {
		$body = $call->dispatched['response']->getBody()->getContents();
		$secretValues = $this->collectSecretValues(config: $call->prepared['config'], url: $call->prepared['url']);
		$request = $this->loggedRequest(call: $call);

		return [
			'request' => $request,
			'response' => $this->loggedResponse(call: $call, logged: $this->loggedBody(body: $body, secretValues: $secretValues)),
		];

	}//end buildResponseData()

	/**
	 * The request as logged: the redacted URL, the method and the redacted configuration.
	 *
	 * @param FinishedCall $call The dispatched call.
	 *
	 * @return array<string, mixed> The logged request.
	 */
	private function loggedRequest(FinishedCall $call): array {
		$redactedConfig = $this->redactSecretsFromConfig(config: $call->prepared['config']);
		$redactedUrl = $this->redactSecretsFromUrl(url: $call->prepared['url']);

		return [
			'url' => $redactedUrl,
			'method' => $call->prepared['method'],
			...$redactedConfig,
		];

	}//end loggedRequest()

	/**
	 * The body as logged: as is when it is UTF-8, else base64, with every secret value redacted.
	 *
	 * @param string       $body         The raw response body.
	 * @param array<mixed> $secretValues The secret values to redact.
	 *
	 * @return array{body: string, encoding: string} The logged body and its encoding.
	 */
	private function loggedBody(string $body, array $secretValues): array {
		$logged = ['body' => base64_encode($body), 'encoding' => 'base64'];
		if (mb_check_encoding(value: $body, encoding: 'UTF-8') !== false) {
			$logged = ['body' => $body, 'encoding' => 'UTF-8'];
		}

		$logged['body'] = $this->redactSecretValuesFromString(body: $logged['body'], secretValues: $secretValues);

		return $logged;

	}//end loggedBody()

	/**
	 * The response as logged.
	 *
	 * @param FinishedCall                         $call   The dispatched call.
	 * @param array{body: string, encoding: string} $logged The logged body.
	 *
	 * @return array<string, mixed> The logged response.
	 */
	private function loggedResponse(FinishedCall $call, array $logged): array {
		$response = $call->dispatched['response'];

		return [
			'statusCode' => $response->getStatusCode(),
			'statusMessage' => $response->getReasonPhrase(),
			'responseTime' => (($call->endedAt() - $call->startedAt()) * 1000),
			'size' => $response->getBody()->getSize(),
			'remoteIp' => $this->remoteIpOf(response: $response),
			'headers' => $response->getHeaders(),
			'body' => $logged['body'],
			'encoding' => $logged['encoding'],
		];

	}//end loggedResponse()

	/**
	 * The remote address a proxy names: X-Real-IP, else X-Forwarded-For, else none.
	 *
	 * @param \Psr\Http\Message\ResponseInterface $response The response.
	 *
	 * @return string|null The address, or null when neither header is set.
	 */
	private function remoteIpOf(\Psr\Http\Message\ResponseInterface $response): ?string {
		$remoteIp = $response->getHeaderLine('X-Real-IP');
		if ($remoteIp === '') {
			$remoteIp = $response->getHeaderLine('X-Forwarded-For');
		}

		if ($remoteIp === '') {
			return null;
		}

		return $remoteIp;

	}//end remoteIpOf()

	/**
	 * Redacts secret-bearing locations from a Guzzle request config before it is
	 * persisted to a CallLog. Operates on a COPY — the caller's config (used for the
	 * real outbound request) is never modified.
	 *
	 * Redacts:
	 *  - headers.Authorization / Proxy-Authorization / Cookie / Set-Cookie (case-insensitive name match)
	 *  - any header whose value pattern-matches a secret token
	 *  - the `auth` basic-auth user/pass array
	 *  - query / form_params keys matching the secret-name pattern
	 *  - TLS `cert` / `ssl_key` path values
	 *
	 * @param array $config The Guzzle request config (passed by value).
	 *
	 * @return array The redacted config copy.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-req-006-calllog-request-response-redaction-before-persistence
	 */
	private function redactSecretsFromConfig(array $config): array {
		$placeholder = '***REDACTED***';

		if (isset($config['headers']) === true && is_array($config['headers']) === true) {
			$config['headers'] = $this->redactSecretHeaders(headers: $config['headers'], placeholder: $placeholder);
		}

		// Basic-auth array: [user, pass] or [user, pass, type].
		if (isset($config['auth']) === true) {
			$config['auth'] = $placeholder;
		}

		// Query and form parameters with secret-looking keys.
		foreach (['query', 'form_params'] as $bag) {
			if (isset($config[$bag]) === true && is_array($config[$bag]) === true) {
				foreach (array_keys($config[$bag]) as $paramName) {
					if ($this->isSecretKeyName(name: (string)$paramName) === true) {
						$config[$bag][$paramName] = $placeholder;
					}
				}
			}
		}

		// TLS certificate / private-key paths.
		foreach (['cert', 'ssl_key'] as $tlsKey) {
			if (isset($config[$tlsKey]) === true) {
				$config[$tlsKey] = $placeholder;
			}
		}

		return $config;
	}//end redactSecretsFromConfig()

	/**
	 * Masks the headers that carry credentials: the fixed credential headers, and any
	 * header whose name matches the secret-key pattern (X-Api-Key, X-Auth-Token) or names a session.
	 *
	 * @param array $headers The request headers.
	 * @param string $placeholder The replacement value.
	 *
	 * @return array The headers with the secret ones masked.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-req-006-calllog-request-response-redaction-before-persistence
	 */
	private function redactSecretHeaders(array $headers, string $placeholder): array {
		$secretHeaderNames = [
			'authorization',
			'proxy-authorization',
			'cookie',
			'set-cookie',
		];

		foreach (array_keys($headers) as $headerName) {
			$isSecret = in_array(strtolower((string)$headerName), $secretHeaderNames, true) === true
				|| $this->sensitiveFieldRegistry->isSensitiveHeaderName(name: (string)$headerName) === true;
			if ($isSecret === true) {
				$headers[$headerName] = $placeholder;
			}
		}

		return $headers;
	}//end redactSecretHeaders()

	/**
	 * Masks the secret-bearing headers of a response (Set-Cookie, Authorization,
	 * any token-, key- or session-named header) and the tokens an upstream issued
	 * in a JSON body (access_token, refresh_token, id_token) in the copy that is
	 * stored in a CallLog or a trace step. The caller keeps the real response on
	 * the returned entity.
	 *
	 * @param array $response The structured response from buildResponseData().
	 *
	 * @return array The response with its headers and issued tokens redacted.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-req-006-calllog-request-response-redaction-before-persistence
	 */
	private function redactResponseHeaders(array $response): array {
		if (is_array($response['headers'] ?? null) === true) {
			$response['headers'] = $this->sensitiveFieldRegistry->redactHeaders(headers: $response['headers']);
		}

		// Tokens the upstream issued (an OAuth token answer) never reach the stored log.
		if (is_string($response['body'] ?? null) === true && ($response['encoding'] ?? 'UTF-8') === 'UTF-8') {
			$response['body'] = $this->sensitiveFieldRegistry->redactIssuedTokensInJson(body: $response['body']);
		}

		return $response;
	}//end redactResponseHeaders()

	/**
	 * The logged copy of a request or response with its personal data masked:
	 * declared fields in the URL, the headers, the request options and a JSON
	 * or XML body read `[afgeschermd]`. Runs right after the secret masking,
	 * on the copy that is stored; the message that was sent is not touched.
	 *
	 * @param array $exchange The logged request or response.
	 *
	 * @return array The masked copy.
	 *
	 * @spec openspec/changes/archive/2026-11-20-call-log-personal-data-masking/specs/outbound-call-log/spec.md#requirement-personal-data-is-masked-before-a-body-is-logged-req-pdm-001
	 */
	private function maskPersonalData(array $exchange): array {
		$masked = $this->sensitiveFieldRegistry->maskPersonalData(value: $exchange);
		if (is_array($masked) === false) {
			return $exchange;
		}

		return $masked;
	}//end maskPersonalData()

	/**
	 * Returns true when a header/query/form key name looks like it carries a secret.
	 *
	 * Delegates to the shared {@see SensitiveFieldRegistry} (secret-hygiene) — a pure
	 * extraction, behaviour-preserving: same regex, same header list, same result.
	 *
	 * @param string $name The key name to test.
	 *
	 * @return boolean Whether the name matches the secret pattern.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-req-006-calllog-request-response-redaction-before-persistence
	 */
	private function isSecretKeyName(string $name): bool {
		return $this->sensitiveFieldRegistry->isSensitiveName(name: $name);
	}//end isSecretKeyName()

	/**
	 * Redacts secret query-string parameters from a URL before persistence.
	 *
	 * @param string $url The full URL (may contain a query string).
	 *
	 * @return string The URL with secret query values replaced.
	 */
	private function redactSecretsFromUrl(string $url): string {
		$queryStart = strpos($url, '?');
		if ($queryStart === false) {
			return $url;
		}

		$base = substr($url, 0, $queryStart);
		$query = substr($url, ($queryStart + 1));

		parse_str($query, $params);
		if (empty($params) === true) {
			return $url;
		}

		$changed = false;
		foreach (array_keys($params) as $paramName) {
			if ($this->isSecretKeyName(name: (string)$paramName) === true) {
				$params[$paramName] = '***REDACTED***';
				$changed = true;
			}
		}

		if ($changed === false) {
			return $url;
		}

		return ($base . '?' . http_build_query($params));
	}//end redactSecretsFromUrl()

	/**
	 * Collects the set of live secret values from the request config and URL so they
	 * can be scrubbed from a response body that may echo them back (e.g. an API that
	 * reflects the request, or an error page that includes credentials).
	 *
	 * @param array $config The Guzzle request config sent for the call.
	 * @param string $url The full request URL (may contain query-string secrets).
	 *
	 * @return array<int, string> A list of secret string values to redact.
	 */
	private function collectSecretValues(array $config, string $url): array {
		$values = [];

		// Secret-bearing headers.
		if (isset($config['headers']) === true && is_array($config['headers']) === true) {
			$values = $this->secretHeaderValues(headers: $config['headers']);
		}

		// Basic-auth credentials: the password only. The user name is not a
		// secret, and scrubbing it rewrote every occurrence of it in the
		// response a flow goes on to read (a service desk user `stackiq`
		// turned the field `stackiqId` into `***REDACTED***Id`). The request
		// log still drops the whole `auth` pair, see redactSecretsFromConfig().
		if (isset($config['auth']) === true) {
			$auth = $config['auth'];
			if (is_array($auth) === true && array_key_exists(1, $auth) === true) {
				$auth = $auth[1];
			}

			$values = array_merge($values, $this->flattenSecretValue(value: $auth));
		}

		// Secret query / form parameters from the config.
		foreach (['query', 'form_params'] as $bag) {
			if (isset($config[$bag]) === true && is_array($config[$bag]) === true) {
				$values = array_merge($values, $this->secretParamValues(params: $config[$bag]));
			}
		}

		// Secret query parameters baked into the URL itself.
		$queryStart = strpos($url, '?');
		if ($queryStart !== false) {
			parse_str(substr($url, ($queryStart + 1)), $urlParams);
			$values = array_merge($values, $this->secretParamValues(params: $urlParams));
		}

		// Only keep non-trivial unique string values worth scrubbing.
		$values = array_filter(
			array_unique($values),
			function ($value) {
				return (is_string($value) === true && strlen($value) >= 4);
			}
		);

		return array_values($values);
	}//end collectSecretValues()

	/**
	 * The values of the secret-bearing headers: the fixed credential headers and any secret-named one.
	 *
	 * @param array $headers The request headers.
	 *
	 * @return array<int, string> The flattened secret values.
	 */
	private function secretHeaderValues(array $headers): array {
		$secretHeaderNames = ['authorization', 'proxy-authorization', 'cookie', 'set-cookie'];
		$values = [];
		foreach ($headers as $headerName => $headerValue) {
			$lower = strtolower((string)$headerName);
			if (in_array($lower, $secretHeaderNames, true) === true || $this->isSecretKeyName(name: (string)$headerName) === true) {
				$values = array_merge($values, $this->flattenSecretValue(value: $headerValue));
			}
		}

		return $values;
	}//end secretHeaderValues()

	/**
	 * The values of the parameters whose name looks like a secret.
	 *
	 * @param array $params The query or form parameters.
	 *
	 * @return array<int, string> The flattened secret values.
	 */
	private function secretParamValues(array $params): array {
		$values = [];
		foreach ($params as $paramName => $paramValue) {
			if ($this->isSecretKeyName(name: (string)$paramName) === true) {
				$values = array_merge($values, $this->flattenSecretValue(value: $paramValue));
			}
		}

		return $values;
	}//end secretParamValues()

	/**
	 * Flattens a header/auth/param value (string or array) into a list of strings.
	 *
	 * @param mixed $value The value to flatten.
	 *
	 * @return array<int, string> The flattened string values.
	 */
	private function flattenSecretValue($value): array {
		if (is_array($value) === true) {
			$out = [];
			array_walk_recursive(
				$value,
				function ($item) use (&$out) {
					if (is_scalar($item) === true) {
						$out[] = (string)$item;
					}
				}
			);

			return $out;
		}

		if (is_scalar($value) === true) {
			return [(string)$value];
		}

		return [];
	}//end flattenSecretValue()

	/**
	 * Replaces every verbatim occurrence of the supplied secret values in a string
	 * (typically a response body for logging) with a placeholder. Also redacts the
	 * bare credential after a "Bearer "/"Basic " prefix so reflected Authorization
	 * header values are scrubbed even when echoed without the scheme prefix.
	 *
	 * @param string $body The string to scrub.
	 * @param array<int, string> $secretValues The secret values to redact.
	 *
	 * @return string The scrubbed string.
	 */
	private function redactSecretValuesFromString(string $body, array $secretValues): string {
		if ($body === '' || empty($secretValues) === true) {
			return $body;
		}

		foreach ($secretValues as $secret) {
			if ($secret === '') {
				continue;
			}

			$body = str_replace($secret, '***REDACTED***', $body);

			// Also scrub the credential portion of "Bearer x"/"Basic x" header values.
			foreach (['Bearer ', 'Basic ', 'bearer ', 'basic '] as $scheme) {
				if (str_starts_with($secret, $scheme) === true) {
					$token = substr($secret, strlen($scheme));
					if ($token !== '') {
						$body = str_replace($token, '***REDACTED***', $body);
					}
				}
			}
		}

		return $body;
	}//end redactSecretValuesFromString()

	/**
	 * Applies rate-limit header updates, builds the CallLog payload, persists it, and
	 * stitches the full response body back onto the returned ObjectEntity.
	 *
	 * @param ObjectEntity $source The source ObjectEntity.
	 * @param array $sourceData The mutable source data array.
	 * @param array $data The structured request/response data from buildResponseData().
	 * @param boolean $logBody Whether to include the body in the log for non-error responses.
	 * @param \DateTime|null $successExpires Expiry for successful log entries.
	 * @param \DateTime|null $errorExpires Expiry for error log entries.
	 * @param ExecutionTraceContext|null $trace The active execution trace context, when present.
	 * @param boolean $persistLog When false, return a transient (unsaved) CallLog and mutate nothing.
	 * @param boolean $withholdBodies When true, the record is written without any body and names the user.
	 * @param array<string, scalar> $logFields Extra fields the record is written with, such as `pacedMs`; a field the engine sets wins.
	 *
	 * The record is filed under the source's organisation, so that organisation's scoped log views list it.
	 *
	 * @return ObjectEntity The persisted CallLog ObjectEntity with full response body set.
	 *
	 * @throws \OCP\DB\Exception On persistence failure.
	 *
	 * @spec openspec/changes/archive/2026-11-25-call-log-without-bodies/specs/outbound-call-log/spec.md#requirement-a-caller-can-have-a-call-recorded-without-any-body
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-trace-scoped-call-correlation-via-call-log-sessionid-req-011
	 * @spec openspec/changes/archive/2026-11-17-integriq-tenant-scoping/specs/tenant-scoping/spec.md#requirement-a-user-only-reaches-their-own-organisations-integriq-objects-req-ten-001
	 */
	private function buildAndPersistCallLog(
		ObjectEntity $source,
		array $sourceData,
		array $data,
		bool $logBody,
		?\DateTime $successExpires,
		?\DateTime $errorExpires,
		?ExecutionTraceContext $trace = null,
		bool $persistLog = true,
		bool $withholdBodies = false,
		array $logFields = [],
	): ObjectEntity {
		// Interactive "Test connection" path (persistLog=false): return the response
		// WITHOUT the expensive CallLog write. Persisting a CallLog runs a full
		// OpenRegister object save (thousands of queries on an install with many magic
		// tables) and mutates the source's rate-limit state — neither is wanted for a
		// one-off UI verification, and doing them is what made the test endpoint slow
		// enough to time out. The engine's real call paths (sync/endpoint/job) keep
		// persistLog=true and are unchanged.
		if ($persistLog === false) {
			return $this->buildTransientCallLog(source: $source, data: $data, trace: $trace);
		}

		// Update Rate Limit info for the source with the rate limit headers if present or if configured in the source.
		$data['response']['headers'] = $this->sourceRateLimit(source: $source, sourceData: $sourceData, headers: $data['response']['headers']);

		$callLogData = $this->buildCallLogRecord(
			source: $source,
			sourceData: $sourceData,
			data: $data,
			logBody: $logBody,
			expires: [$successExpires, $errorExpires],
			trace: $trace,
			withholdBodies: $withholdBodies,
			logFields: $logFields
		);

		// Buffered: hand back the same in-memory CallLog the interactive path
		// returns, and write the batch later. The row is still written, in full —
		// it just is not written between two pages of a fetch.
		if ($this->bufferCallLogs === true) {
			$this->callLogBuffer[] = $callLogData;

			return $this->buildTransientCallLog(source: $source, data: $data, trace: $trace);
		}

		return $this->saveCallLog(callLogData: $callLogData, response: $data['response']);
	}//end buildAndPersistCallLog()

	/**
	 * Compose the call log record of one call: status, redacted request and response, the body policy, masking, expiry and trace id.
	 *
	 * @param ObjectEntity $source The source called.
	 * @param array $sourceData The source as an array.
	 * @param array $data The request and response of the call.
	 * @param bool $logBody Whether the caller asked for the bodies to be logged.
	 * @param array $expires The expiry of a success (index 0) and of an error (index 1), each a DateTime or null.
	 * @param ExecutionTraceContext|null $trace The active trace, if any.
	 * @param bool $withholdBodies Whether the record carries no bodies.
	 * @param array $logFields Extra fields written with the record.
	 *
	 * @return array The call log record.
	 */
	private function buildCallLogRecord(
		ObjectEntity $source,
		array $sourceData,
		array $data,
		bool $logBody,
		array $expires,
		?ExecutionTraceContext $trace,
		bool $withholdBodies,
		array $logFields
	): array {
		$statusCode = $data['response']['statusCode'];

		[$successExpires, $errorExpires] = $expires;
		if ($statusCode < 400) {
			$expiresChosen = $successExpires;
		} else {
			$expiresChosen = $errorExpires;
		}

		// A call to a source is an outbound call. The source logs page is scoped
		// to direction outbound, so a row without it would not be listed there.
		$callLogData = [
			'source' => $source->getUuid(),
			'direction' => 'outbound',
			'statusCode' => $statusCode,
			'statusMessage' => $data['response']['statusMessage'],
			'request' => $data['request'],
			'response' => $this->redactResponseHeaders(response: $data['response']),
			'created' => (new DateTime())->format('c'),
		] + $this->organisationSelf(object: $source);

		// The paced wait (REQ-RLPC-001), the MCP method and tool (REQ-MCPX-002): written with the
		// record, as call_log is append-only; a field the engine set above is never replaced.
		$callLogData += $logFields;

		// Bodies are stored only inside the source's investigation window, or
		// for a caller that passed logBody; a failure keeps its request for a
		// replay (outbound-call-log REQ-OCD-001, REQ-OCD-009). Applied before
		// the buffer, so the buffered path follows the same rule. A caller that
		// withholds its bodies gets a record without any, whatever the rest says.
		$callLogData = $this->bodyCapturePolicy->apply(record: $callLogData, sourceData: $sourceData, logBody: $logBody, errorExpires: $errorExpires);
		if ($withholdBodies === true) {
			$callLogData = $this->bodyCapturePolicy->withheldRecord(record: $callLogData);
		}

		// Personal data in the stored request and response is masked after the
		// body policy ran, so `replayRequest` keeps what a replay sends; it is
		// never listed (call-log-personal-data-masking REQ-PDM-001).
		foreach (['request', 'response'] as $bag) {
			if (is_array(($callLogData[$bag] ?? null)) === true) {
				$callLogData[$bag] = $this->maskPersonalData(exchange: $callLogData[$bag]);
			}
		}

		// A call kept for ever (retention 0) has no expiry. `expires` is a
		// date-time string on call_log, and the register refuses a null in a
		// string property, so the key is left out rather than written as null.
		$formattedExpires = $this->formatExpires(expires: $expiresChosen);
		if ($formattedExpires !== null) {
			$callLogData['expires'] = $formattedExpires;
		}

		// Execution-trace REQ-011: repurpose the previously-dead
		// call_log.sessionId field to carry the active trace's traceId, so
		// any existing call_log consumer can join on sessionId = traceId
		// without a migration (design.md Decision 5). Left unset — exactly
		// as today — when no trace context is active.
		if ($trace !== null) {
			$callLogData['sessionId'] = $trace->getTraceId();
		}

		return $callLogData;
	}//end buildCallLogRecord()

	/**
	 * Save a call log record as a system write and give the returned entity the full response.
	 *
	 * @param array $callLogData The call log record.
	 * @param array $response The full response, with its body.
	 *
	 * @return ObjectEntity The saved call log.
	 */
	private function saveCallLog(array $callLogData, array $response): ObjectEntity {
		// System write, unscoped: the log carries the source's organisation, not the caller's, and a run may have no user.
		$callLog = $this->objectService->saveObject(
			object: $callLogData,
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: 'integriq', schema: 'call_log'),
				policy: new SavePolicy(silent: true, validation: false)
			),
			_rbac: false,
			_multitenancy: false
		);

		// Set full response (with body) on the returned entity for processing.
		$callLogFullData = $callLog->getObject();
		$callLogFullData['response'] = $response;
		$callLog->setObject($callLogFullData);

		return $callLog;
	}//end saveCallLog()

	/**
	 * Builds a transient (unsaved) CallLog for the interactive test path.
	 *
	 * Same `{source, statusCode, statusMessage, request, response, created}` shape as a
	 * persisted CallLog — so every caller that reads `getObject()['response']` works
	 * unchanged — but it is NEVER written to OpenRegister and never mutates the source's
	 * rate-limit state. This keeps a UI "Test connection" fast and side-effect-free: no
	 * heavy object save, no test-noise CallLog rows, no source mutation.
	 *
	 * @param ObjectEntity $source The source ObjectEntity.
	 * @param array $data The structured request/response data from buildResponseData().
	 * @param ExecutionTraceContext|null $trace The active execution trace context, when present.
	 *
	 * @return ObjectEntity An in-memory CallLog carrying the full request/response.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-req-006-calllog-request-response-redaction-before-persistence
	 */
	/**
	 * Buffer call logs instead of writing one per call, for the duration of a run.
	 *
	 * A paginated fetch makes one call per page and writes one CallLog per call.
	 * Even stripped of RBAC, audit and validation that save costs ~55 ms, and it
	 * is SERIAL inside the page fan-out — which is why widening the concurrency
	 * window barely moved the per-page number.
	 *
	 * Buffered, the caller still gets a CallLog carrying the full request and
	 * response (the same object the interactive test path has always returned);
	 * it simply has no uuid until the flush. That is the one behavioural
	 * difference, and it is why this is OPT-IN per run rather than the default:
	 * a caller that needs the persisted row's identity immediately must not
	 * enable it.
	 *
	 * @param bool $enabled Whether to buffer.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md
	 */
	public function bufferCallLogs(bool $enabled): void {
		$this->bufferCallLogs = $enabled;

	}//end bufferCallLogs()

	/**
	 * Write every buffered call log in one bulk save.
	 *
	 * MUST be called in a `finally` by whoever enabled buffering — a run that
	 * throws still made the calls, and losing their logs would make the failure
	 * harder to diagnose than not buffering at all.
	 *
	 * Failure to write logs must never fail the work they describe, so this
	 * swallows and reports: the calls succeeded, and a lost log is a lost log.
	 *
	 * @return int How many logs were written.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md
	 */
	public function flushCallLogs(): int {
		if ($this->callLogBuffer === []) {
			return 0;
		}

		$batch = $this->callLogBuffer;
		// Cleared BEFORE the write: a throw must not leave the buffer populated
		// for a later flush to write the same logs a second time.
		$this->callLogBuffer = [];

		try {
			// System write, unscoped: buffered logs carry their source's organisation, not the caller's.
			$this->objectService->saveObjects(
				objects: $batch,
				options: new BulkSaveOptions(
					defaults: new BulkBatchDefaults(register: 'integriq', schema: 'call_log'),
					audit: false
				),
				_rbac: false,
				_multitenancy: false
			);
		} catch (\Throwable $e) {
			$this->logger->error(
				'CallService: could not flush {count} buffered call logs: {error}',
				['count' => count($batch), 'error' => $e->getMessage()]
			);
		}

		return count($batch);
	}//end flushCallLogs()

	/**
	 * Build an in-memory call-log entity for the write buffer.
	 *
	 * The entity is deliberately NOT persisted here: it is handed to the
	 * buffered flush path, which writes the whole batch in one call.
	 *
	 * @param ObjectEntity $source The source the call was made against.
	 * @param array $data The call payload (`request` / `response` sub-arrays).
	 * @param ExecutionTraceContext|null $trace The active execution trace, when one is running.
	 *
	 * @return ObjectEntity The unsaved call-log entity.
	 */
	private function buildTransientCallLog(
		ObjectEntity $source,
		array $data,
		?ExecutionTraceContext $trace = null,
	): ObjectEntity {
		$callLogData = [
			'source' => $source->getUuid(),
			'statusCode' => $data['response']['statusCode'],
			'statusMessage' => $data['response']['statusMessage'],
			'request' => $data['request'],
			'response' => $data['response'],
			'created' => (new DateTime())->format('c'),
		];

		if ($trace !== null) {
			$callLogData['sessionId'] = $trace->getTraceId();
		}

		$callLog = new ObjectEntity();
		$callLog->setObject($callLogData);

		return $callLog;
	}//end buildTransientCallLog()

	/**
	 * Phases 3-6 helper: source-precondition guards before any dispatch work.
	 *
	 * Verbatim extraction of the pre-existing guards from call(): the source
	 * must be enabled (409), must have a location (409), rate-limit windows
	 * are reset when expired, and an exhausted rate limit short-circuits with
	 * a 429. Returns the persisted early-error CallLog, or null when the call
	 * may proceed.
	 *
	 * @param ObjectEntity $source The source ObjectEntity.
	 * @param array $sourceData The mutable source data array (rate-limit reset mutates it).
	 * @param \DateTime|null $errorExpires Expiry for error log entries.
	 * @param bool $live True for a live caller, which may wait only briefly for a paced turn.
	 * @param int $pacedMs Set to the milliseconds the call waited for its paced turn.
	 *
	 * @return ObjectEntity|null The early-error CallLog, or null to proceed.
	 *
	 * @throws \OCP\DB\Exception On persistence failure.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md
	 * @spec openspec/changes/archive/2026-11-25-sources-outbound-rate-limit-pacing/specs/http-call-engine/spec.md#requirement-calls-to-a-source-are-spaced-to-stay-under-its-limit-req-rlpc-001
	 */
	private function guardCallPreconditions(
		ObjectEntity $source,
		array &$sourceData,
		?\DateTime $errorExpires,
		bool $live = false,
		int &$pacedMs = 0,
	): ?ObjectEntity {
		// Phase 3: Guard — source must be enabled.
		$isEnabled = ($sourceData['isEnabled'] ?? null);
		if ($isEnabled === null || $isEnabled === false) {
			return $this->saveEarlyErrorLog(
				source: $source,
				statusCode: 409,
				statusMessage: 'This source is not enabled',
				expires: $errorExpires,
			);
		}

		// Phase 4: Guard — source must have a location, or read it from a credential (integriq#2103).
		if (empty($sourceData['location'] ?? '') === true && $this->locationFromCredential(sourceData: $sourceData) === false) {
			return $this->saveEarlyErrorLog(
				source: $source,
				statusCode: 409,
				statusMessage: 'This source has no location',
				expires: $errorExpires,
			);
		}

		// Phase 5: Check if Source has a RateLimit and if we need to reset RateLimit-Reset and RateLimit-Remaining.
		$this->checkAndResetRateLimit(source: $source, sourceData: $sourceData);

		// Phase 5b: pace the call (REQ-RLPC-001): wait for its turn instead of
		// spending the budget at once. A wait longer than the caller may wait
		// is refused here, before anything is sent (REQ-RLPC-002).
		$paced = $this->paceCall(source: $source, sourceData: $sourceData, errorExpires: $errorExpires, live: $live);
		if ($paced instanceof ObjectEntity) {
			return $paced;
		}

		$pacedMs = $paced;

		// Phase 6: Guard — rate-limit remaining must not be exhausted. With
		// pacing it is the last safety net: a source that still reports
		// nothing remaining after the wait is refused as before.
		$rateLimitRemaining = ($sourceData['rateLimitRemaining'] ?? null);
		if ($rateLimitRemaining !== null && $rateLimitRemaining <= 0) {
			return $this->saveEarlyErrorLog(
				source: $source,
				statusCode: 429,
				statusMessage: 'The rate limit for this source has been exceeded. Try again later.',
				expires: $errorExpires,
			);
		}

		return null;
	}//end guardCallPreconditions()

	/**
	 * Phase 6a then 6b: the EU-only egress guard, then the circuit breaker.
	 *
	 * @param ObjectEntity   $source       The source ObjectEntity.
	 * @param array          $sourceData   The mutable source data array (the breaker's probe timestamp mutates it).
	 * @param \DateTime|null $errorExpires Expiry for the synthetic error log entry.
	 *
	 * @return ObjectEntity|null The synthetic 451 or 503 CallLog, or null to proceed.
	 *
	 * @throws \OCP\DB\Exception On persistence failure.
	 *
	 * @spec openspec/specs/data-residency/spec.md
	 */
	private function guardEgressAndCircuitBreaker(
		ObjectEntity $source,
		array &$sourceData,
		?\DateTime $errorExpires,
	): ?ObjectEntity {
		$refused = $this->guardEgressResidency(source: $source, sourceData: $sourceData, errorExpires: $errorExpires);
		if ($refused !== null) {
			return $refused;
		}

		return $this->guardCircuitBreaker(source: $source, sourceData: $sourceData, errorExpires: $errorExpires);
	}//end guardEgressAndCircuitBreaker()

	/**
	 * EU-only egress (REQ-RES-003): with the mode on, a source whose residency
	 * is not in the EU is refused before any request is built or sent, and the
	 * refusal is recorded in the call log.
	 *
	 * @param ObjectEntity   $source       The source ObjectEntity.
	 * @param array          $sourceData   The source data.
	 * @param \DateTime|null $errorExpires Expiry for the synthetic error log entry.
	 *
	 * @return ObjectEntity|null The synthetic 451 CallLog, or null to proceed.
	 *
	 * @throws \OCP\DB\Exception On persistence failure.
	 *
	 * @spec openspec/specs/data-residency/spec.md
	 */
	private function guardEgressResidency(ObjectEntity $source, array $sourceData, ?\DateTime $errorExpires): ?ObjectEntity {
		$refusedCountry = (new EgressResidencyPolicy(appConfig: $this->appConfig))->refusedCountry(sourceData: $sourceData);
		if ($refusedCountry === null) {
			return null;
		}

		return $this->saveEarlyErrorLog(
			source: $source,
			statusCode: 451,
			statusMessage: EgressResidencyPolicy::REFUSED . ': ' . $refusedCountry,
			expires: $errorExpires,
		);
	}//end guardEgressResidency()

	/**
	 * Circuit breaker precondition guard (REQ-008): evaluated after the
	 * enabled/location/rate-limit guards, before any dispatch attempt (sync
	 * or async). When the breaker is fully open (within its cooldown
	 * window), short-circuits with a synthetic 503 CallLog and consumes no
	 * retry attempt. When the cooldown has elapsed, the breaker is treated
	 * as half-open for exactly the next dispatch — `circuitBreakerLastProbeAt`
	 * is stamped (best-effort probe guard, not a distributed lock) and the
	 * call proceeds.
	 *
	 * @param ObjectEntity $source The source ObjectEntity.
	 * @param array $sourceData The mutable source data array (probe timestamp mutates it).
	 * @param \DateTime|null $errorExpires Expiry for the synthetic error log entry.
	 *
	 * @return ObjectEntity|null The synthetic 503 CallLog, or null to proceed.
	 *
	 * @throws \OCP\DB\Exception On persistence failure.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-per-source-circuit-breaker-generalized-into-callservice-req-008
	 */
	private function guardCircuitBreaker(
		ObjectEntity $source,
		array &$sourceData,
		?\DateTime $errorExpires,
	): ?ObjectEntity {
		$state = (string)($sourceData['circuitBreakerState'] ?? 'closed');
		if ($state !== 'open') {
			return null;
		}

		$cooldown = (int)($sourceData['circuitBreakerCooldownSeconds'] ?? self::BREAKER_DEFAULT_COOLDOWN_SECONDS);
		$openedAt = (int)($sourceData['circuitBreakerOpenedAt'] ?? 0);

		if ((time() - $openedAt) < $cooldown) {
			// Fully open — no HTTP request is dispatched, no attempt is consumed.
			return $this->saveEarlyErrorLog(
				source: $source,
				statusCode: 503,
				statusMessage: 'Circuit breaker is open for this source',
				expires: $errorExpires,
			);
		}

		// Cooldown elapsed — half-open. Stamp the probe timestamp (best-effort
		// guard against concurrent probes, not a distributed lock — see
		// design.md Trade-offs) and let exactly this dispatch through.
		$sourceData['circuitBreakerLastProbeAt'] = time();
		$this->persistSourceState(source: $source, sourceData: $sourceData);

		return null;
	}//end guardCircuitBreaker()

	/**
	 * Resolves the effective RetryPolicy for a dispatch by merging, in order
	 * (later layers override earlier ones on a per-key basis): the built-in
	 * default, the dispatching Source's `retryPolicy` field, and the
	 * caller-supplied override (populated by SynchronizationService from
	 * `Synchronization.retryPolicyOverride`).
	 *
	 * @param array $sourceData The raw source data array.
	 * @param array|null $override The caller-supplied `$config['retryPolicy']` override, or null.
	 *
	 * @return array<string, mixed> The resolved effective RetryPolicy.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-configurable-retry-policy-for-outbound-dispatch-req-007
	 */
	private function resolveEffectiveRetryPolicy(array $sourceData, ?array $override): array {
		$policy = self::RETRY_DEFAULT_POLICY;

		$sourcePolicy = ($sourceData['retryPolicy'] ?? []);
		if (is_array($sourcePolicy) === true) {
			foreach ($sourcePolicy as $key => $value) {
				if (array_key_exists($key, $policy) === true) {
					$policy[$key] = $value;
				}
			}
		}

		if (is_array($override) === true) {
			foreach ($override as $key => $value) {
				if (array_key_exists($key, $policy) === true) {
					$policy[$key] = $value;
				}
			}
		}

		$policy['maxAttempts'] = max(1, (int)$policy['maxAttempts']);
		if (is_array($policy['retryableStatusCodes']) === false) {
			$policy['retryableStatusCodes'] = self::RETRY_DEFAULT_POLICY['retryableStatusCodes'];
		}

		return $policy;
	}//end resolveEffectiveRetryPolicy()

	/**
	 * Sleeps for the backoff delay computed from the resolved RetryPolicy for
	 * the given (1-based) attempt number that just failed.
	 *
	 * `fixed`: delayMs = baseDelayMs. `exponential`: delayMs = min(baseDelayMs
	 * * 2^(attempt-1), maxDelayMs). `jitter: true` adjusts the result by
	 * +/-10% using a uniform random offset (mirrors
	 * {@see \OCA\Integriq\Connectors\PdokConnector::sleepBackoff()}).
	 *
	 * @param array $policy The resolved effective RetryPolicy.
	 * @param integer $attempt The 1-based attempt number that just failed.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-configurable-retry-policy-for-outbound-dispatch-req-007
	 */
	private function sleepRetryBackoff(array $policy, int $attempt): void {
		$base = (int)$policy['baseDelayMs'];

		if (($policy['backoffStrategy'] ?? 'fixed') === 'exponential') {
			$delay = (int)min(($base * (2 ** ($attempt - 1))), (int)$policy['maxDelayMs']);
		} else {
			$delay = $base;
		}

		if (($policy['jitter'] ?? false) === true) {
			$jitterRange = (int)round($delay * 0.1);
			if ($jitterRange > 0) {
				$delay += random_int(-$jitterRange, $jitterRange);
			}
		}

		if ($delay > 0) {
			usleep((max(0, $delay) * 1000));
		}

	}//end sleepRetryBackoff()

	/**
	 * Phase 10 helper: dispatches the synchronous HTTP request, honouring
	 * the resolved RetryPolicy (REQ-007) and recording circuit breaker
	 * outcomes (REQ-008) around each attempt. Extracted out of {@see call()}
	 * to keep that method's own cyclomatic complexity in check — this is
	 * the entire bounded retry loop, unchanged in behaviour from its
	 * previous inline form.
	 *
	 * Reads the source, method, url, endpoint, Guzzle configuration, brokered
	 * identity, source data and retry policy override from the prepared call,
	 * and the optional `sink` (stream-file-content #110) from its request.
	 *
	 * @param array $prepared The {@see prepareCall()} result for this request.
	 *
	 * @return array{response: mixed, timeStart: float, timeEnd: float} The final response plus dispatch timing.
	 *
	 * @throws GuzzleException On HTTP transport failure (final attempt only; see loop body).
	 * @throws \OCP\DB\Exception On persistence failure of breaker bookkeeping.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-configurable-retry-policy-for-outbound-dispatch-req-007
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-per-source-circuit-breaker-generalized-into-callservice-req-008
	 */
	private function dispatchWithRetry(array $prepared): array {
		$source = $prepared['source'];
		$config = $prepared['config'];
		$sourceData = $prepared['sourceData'];
		$retryPolicy = $this->resolveEffectiveRetryPolicy(sourceData: $sourceData, override: $prepared['retryPolicyOverride']);

		$timeStart = microtime(true);
		$attempt = 0;
		// Pre-declared so static analysis can prove the post-loop read is
		// always non-null: every loop iteration either assigns $response
		// before falling through to `break`, or `continue`s/`throw`s without
		// reaching the return below — the defensive guard after the loop is
		// therefore unreachable at runtime, but makes that guarantee explicit.
		$response = null;
		do {
			$attempt++;

			try {
				$response = $this->dispatchRequest(
					source: $source,
					method: $prepared['method'],
					url: $prepared['url'],
					endpoint: $prepared['endpoint'],
					config: $config,
					asynchronous: false,
					brokeredCredential: $prepared['brokeredCredential'],
					sink: $prepared['request']->sink,
					onHeaders: $prepared['request']->onHeaders,
				);
			} catch (\Throwable $exception) {
				// Note: dispatchRequest() already converts a Guzzle
				// BadResponseException/NetworkExceptionInterface into a Response
				// internally for the plain HTTP path; a \Throwable escaping
				// here is a transport-level failure from the SOAP/brokered
				// branches (or an otherwise-uncaught Guzzle exception type).
				// Zero behaviour change when retryOnTimeout is unset/false or
				// this was the last attempt — rethrow exactly as before.
				if ($retryPolicy['retryOnTimeout'] !== true || $attempt >= $retryPolicy['maxAttempts']) {
					throw $exception;
				}

				$this->recordBreakerFailure(source: $source, sourceData: $sourceData);
				$this->sleepRetryBackoff(policy: $retryPolicy, attempt: $attempt);
				continue;
			}//end try

			$statusCode = $response->getStatusCode();
			if (in_array($statusCode, $retryPolicy['retryableStatusCodes'], true) === true) {
				$this->recordBreakerFailure(source: $source, sourceData: $sourceData);

				if ($attempt >= $retryPolicy['maxAttempts']) {
					// Attempts exhausted — keep the last response, exactly as
					// the pre-existing single-attempt behaviour would have.
					break;
				}

				$this->sleepRetryBackoff(policy: $retryPolicy, attempt: $attempt);
				continue;
			}

			if ($statusCode < 400) {
				$this->recordBreakerSuccess(source: $source, sourceData: $sourceData);
			}

			break;
		} while (true);

		if ($response === null) {
			// Unreachable in practice (see the pre-loop comment) — a hard
			// failure here is safer than silently returning a malformed
			// dispatch result.
			throw new RuntimeException('dispatchWithRetry() exited its retry loop without a response.');
		}

		$timeEnd = microtime(true);

		return ['response' => $response, 'timeStart' => $timeStart, 'timeEnd' => $timeEnd];
	}//end dispatchWithRetry()

	/**
	 * Records a retryable dispatch failure against the per-Source circuit
	 * breaker: increments `circuitBreakerFailureCount` and, once it reaches
	 * `circuitBreakerThreshold` (default {@see self::BREAKER_DEFAULT_THRESHOLD}),
	 * opens the breaker with a fresh `circuitBreakerOpenedAt`. Persisted via
	 * the same `saveObject` pattern {@see sourceRateLimit()} already uses for
	 * rate-limit bookkeeping.
	 *
	 * @param ObjectEntity $source The source ObjectEntity.
	 * @param array $sourceData The mutable source data array.
	 *
	 * @return void
	 *
	 * @throws \OCP\DB\Exception On persistence failure.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-per-source-circuit-breaker-generalized-into-callservice-req-008
	 */
	private function recordBreakerFailure(ObjectEntity $source, array &$sourceData): void {
		$failureCount = ((int)($sourceData['circuitBreakerFailureCount'] ?? 0) + 1);
		$threshold = (int)($sourceData['circuitBreakerThreshold'] ?? self::BREAKER_DEFAULT_THRESHOLD);

		$sourceData['circuitBreakerFailureCount'] = $failureCount;

		if ($failureCount >= $threshold) {
			$sourceData['circuitBreakerState'] = 'open';
			$sourceData['circuitBreakerOpenedAt'] = time();
		}

		$this->persistSourceState(source: $source, sourceData: $sourceData);

	}//end recordBreakerFailure()

	/**
	 * Records a successful dispatch against the per-Source circuit breaker:
	 * resets `circuitBreakerState` to `closed` and `circuitBreakerFailureCount`
	 * to `0`. A no-op (no persistence) when the breaker was already closed
	 * with a zero failure count, to avoid a redundant write on every healthy
	 * call.
	 *
	 * @param ObjectEntity $source The source ObjectEntity.
	 * @param array $sourceData The mutable source data array.
	 *
	 * @return void
	 *
	 * @throws \OCP\DB\Exception On persistence failure.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-per-source-circuit-breaker-generalized-into-callservice-req-008
	 */
	private function recordBreakerSuccess(ObjectEntity $source, array &$sourceData): void {
		$wasOpenOrHadFailures = (($sourceData['circuitBreakerState'] ?? 'closed') !== 'closed')
			|| ((int)($sourceData['circuitBreakerFailureCount'] ?? 0) !== 0);

		if ($wasOpenOrHadFailures === false) {
			return;
		}

		$sourceData['circuitBreakerState'] = 'closed';
		$sourceData['circuitBreakerFailureCount'] = 0;
		$sourceData['circuitBreakerOpenedAt'] = null;

		$this->persistSourceState(source: $source, sourceData: $sourceData);

	}//end recordBreakerSuccess()

	/**
	 * Persists the source data array back to OpenRegister. Shared by the
	 * circuit breaker bookkeeping helpers; mirrors the system-context
	 * `saveObject` call already used by {@see checkAndResetRateLimit()} and
	 * {@see sourceRateLimit()} (ocon#147 — the engine writing back to its own
	 * admin-owned config on behalf of any caller).
	 *
	 * @param ObjectEntity $source The source ObjectEntity.
	 * @param array $sourceData The source data array to persist.
	 *
	 * @return ObjectEntity The saved source ObjectEntity.
	 *
	 * @throws \OCP\DB\Exception On persistence failure.
	 */
	private function persistSourceState(ObjectEntity $source, array $sourceData): ObjectEntity {
		// System write, unscoped: bookkeeping on a source the caller already reached in scope.
		return $this->objectService->saveObject(
			object: $sourceData,
			options: RegisterSave::options(register: 'integriq', schema: 'source', uuid: $source->getUuid()),
			_rbac: false,
			_multitenancy: false
		);

	}//end persistSourceState()

	/**
	 * Manually trips the circuit breaker for a Source, regardless of its
	 * prior state or failure count (REQ-009). Sets `circuitBreakerState =
	 * 'open'`, `circuitBreakerOpenedAt = now()`, and
	 * `circuitBreakerFailureCount = circuitBreakerThreshold`, so the breaker
	 * reads as open through the normal {@see guardCircuitBreaker()} path on
	 * the very next dispatch.
	 *
	 * @param ObjectEntity $source The source ObjectEntity to trip.
	 *
	 * @return ObjectEntity The saved source ObjectEntity.
	 *
	 * @throws \OCP\DB\Exception On persistence failure.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-manual-circuit-breaker-trip-and-reset-req-009
	 */
	public function tripCircuitBreaker(ObjectEntity $source): ObjectEntity {
		$sourceData = $source->getObject();
		$threshold = (int)($sourceData['circuitBreakerThreshold'] ?? self::BREAKER_DEFAULT_THRESHOLD);

		$sourceData['circuitBreakerState'] = 'open';
		$sourceData['circuitBreakerOpenedAt'] = time();
		$sourceData['circuitBreakerFailureCount'] = $threshold;

		return $this->persistSourceState(source: $source, sourceData: $sourceData);
	}//end tripCircuitBreaker()

	/**
	 * Manually resets the circuit breaker for a Source (REQ-009). Sets
	 * `circuitBreakerState = 'closed'`, `circuitBreakerFailureCount = 0`,
	 * `circuitBreakerOpenedAt = null` — the next dispatch proceeds normally.
	 *
	 * @param ObjectEntity $source The source ObjectEntity to reset.
	 *
	 * @return ObjectEntity The saved source ObjectEntity.
	 *
	 * @throws \OCP\DB\Exception On persistence failure.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-manual-circuit-breaker-trip-and-reset-req-009
	 */
	public function resetCircuitBreaker(ObjectEntity $source): ObjectEntity {
		$sourceData = $source->getObject();

		$sourceData['circuitBreakerState'] = 'closed';
		$sourceData['circuitBreakerFailureCount'] = 0;
		$sourceData['circuitBreakerOpenedAt'] = null;

		return $this->persistSourceState(source: $source, sourceData: $sourceData);
	}//end resetCircuitBreaker()

	/**
	 * Whether this call will go through the credential broker.
	 *
	 * Answered BEFORE `prepareCall()`, because the answer decides whether the
	 * call may be dispatched asynchronously at all — and by the time
	 * preparation has run, an asynchronous brokered call has already been
	 * refused and logged as a synthetic 409.
	 *
	 * Checks the passed config AND the source's own `configuration`, rather
	 * than reproducing `prepareCall()`'s merge. A merge copied into a second
	 * place is a merge that drifts; and the two failure directions are not
	 * symmetric. A false positive dispatches synchronously a call that could
	 * have been concurrent — slower, still correct. A false negative restores
	 * the 409 and the call does not happen at all. So this errs wide on
	 * purpose.
	 *
	 * @param ObjectEntity $source The source being called.
	 * @param array $config The per-call configuration.
	 *
	 * @return boolean True when a credentialRef governs this call.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-brokered-dispatch-through-credentialbrokerservice-req-sbc-002
	 */
	private function dispatchesThroughBroker(ObjectEntity $source, array $config): bool {
		if ($this->brokeredCallService->hasCredentialRef(config: $config) === true) {
			return true;
		}

		$sourceConfiguration = [];
		try {
			$sourceConfiguration = (array)(($source->getObject()['configuration'] ?? []));
		} catch (\Throwable $e) {
			// An unreadable source is not a brokered source; the ordinary path
			// reports whatever is wrong with it far better than a guess here.
			return false;
		}

		return $this->brokeredCallService->hasCredentialRef(config: $sourceConfiguration);
	}//end dispatchesThroughBroker()

	/**
	 * Phase 7b helper: detect + validate a brokered (credentialRef) source call.
	 *
	 * Returns null when the merged configuration carries no credentialRef
	 * (legacy path), the resolved dispatch identity array when the brokered
	 * call may proceed, or a persisted synthetic 409 config-error CallLog
	 * ObjectEntity when any brokered config guard fails — the caller must
	 * return that entity immediately (no outbound request, no fallback to
	 * embedded secrets, REQ-SBC-004).
	 *
	 * @param CallPreparation $run The call being prepared.
	 *
	 * @return ObjectEntity|array{credentialId: string, actingUserId: string|null}|null
	 *
	 * @throws \OCP\DB\Exception On persistence failure of the synthetic CallLog.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-credentialref-source-authentication-contract-req-sbc-001
	 */
	private function resolveBrokeredDispatch(CallPreparation $run): ObjectEntity|array|null {
		if ($this->brokeredCallService->hasCredentialRef(config: $run->config) === false) {
			return null;
		}

		try {
			return $this->brokeredCallService->prepare(
				config: $run->config,
				sourceData: $run->sourceData,
				asynchronous: $run->request->asynchronous,
			);
		} catch (PerUserAccountNotConnectedException $exception) {
			// Not a configuration fault but the caller's own missing account: the
			// endpoint answers it with the connect prompt (sources-per-user-oauth D3).
			throw $exception;
		} catch (BrokeredCallConfigurationException $exception) {
			return $this->configErrorLog(run: $run, exception: $exception);
		}

	}//end resolveBrokeredDispatch()

	/**
	 * Persist the synthetic 409 config-error CallLog of a brokered credential failure.
	 *
	 * @param CallPreparation                    $run       The call being prepared.
	 * @param BrokeredCallConfigurationException $exception The failure.
	 *
	 * @return ObjectEntity The CallLog.
	 *
	 * @throws \OCP\DB\Exception On persistence failure of the synthetic CallLog.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-credentialref-source-authentication-contract-req-sbc-001
	 */
	private function configErrorLog(CallPreparation $run, BrokeredCallConfigurationException $exception): ObjectEntity {
		return $this->saveEarlyErrorLog(
			source: $run->source,
			statusCode: 409,
			statusMessage: $exception->getMessage(),
			expires: $run->errorExpires,
		);

	}//end configErrorLog()

	/**
	 * Resolves app-injected credential placeholders in the source authentication config.
	 *
	 * When the source carries no injectable placeholder the source data is returned
	 * unchanged (a no-op that never touches the broker). Otherwise every
	 * `{credentialRef: {...}}` placeholder under `configuration.authentication` is resolved
	 * from Doriath through the broker and substituted in place, so Phase 9's Twig auth
	 * render injects a vault-resolved secret. A resolution failure is turned into a
	 * synthetic 409 config-error CallLog (returned as an ObjectEntity for the caller to
	 * short-circuit on), exactly like the proxy path — there is NO embedded-secret fallback.
	 *
	 * @param CallPreparation $run The call being prepared.
	 *
	 * @return ObjectEntity|array The hydrated source data, or an ObjectEntity CallLog on a hard config error.
	 *
	 * @throws \OCP\DB\Exception On persistence failure of the synthetic CallLog.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-credentialref-source-authentication-contract-req-sbc-001
	 */
	private function hydrateInjectedCredentials(CallPreparation $run): ObjectEntity|array {
		if ($this->brokeredCallService->hasInjectableCredentials(sourceData: $run->sourceData) === false) {
			return $run->sourceData;
		}

		try {
			return $this->brokeredCallService->hydrateInjectableCredentials(sourceData: $run->sourceData);
		} catch (BrokeredCallConfigurationException $exception) {
			return $this->configErrorLog(run: $run, exception: $exception);
		}

	}//end hydrateInjectedCredentials()

	/**
	 * Resolves app-injected TLS client identity placeholders in the merged call configuration.
	 *
	 * A `cert` / `ssl_key` held in the credential broker (integriq#2102) is resolved here,
	 * before Phase 9 writes the certificate files for Guzzle. A resolution failure is a
	 * synthetic 409 config-error CallLog, like every other brokered credential failure.
	 *
	 * @param CallPreparation $run The call being prepared.
	 *
	 * @return ObjectEntity|array The hydrated configuration, or an ObjectEntity CallLog on a hard config error.
	 *
	 * @throws \OCP\DB\Exception On persistence failure of the synthetic CallLog.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-credentialref-source-authentication-contract-req-sbc-001
	 */
	private function hydrateInjectedTlsIdentity(CallPreparation $run): ObjectEntity|array {
		if ($this->brokeredCallService->hasInjectableTlsIdentity(config: $run->config) === false) {
			return $run->config;
		}

		try {
			return $this->brokeredCallService->hydrateInjectableTlsIdentity(config: $run->config);
		} catch (BrokeredCallConfigurationException $exception) {
			return $this->configErrorLog(run: $run, exception: $exception);
		}

	}//end hydrateInjectedTlsIdentity()

	/**
	 * Phase 7b+7c combined: resolve the brokered or injected credentials of the
	 * call, or short-circuit it with the synthetic config-error CallLog.
	 *
	 * Selection happens on the merged configuration, because Phase 9 strips
	 * every `authentication` key before dispatch. Any config error is a hard
	 * synthetic 409 CallLog: embedded secrets are never merged, rendered, or
	 * dispatched for a credentialRef source, and there is NO fallback path
	 * (REQ-SBC-001/002/003/004).
	 *
	 * @param CallPreparation $run The call being prepared.
	 *
	 * @return bool True when the call is short-circuited.
	 *
	 * @throws \OCP\DB\Exception On persistence failure of a synthetic CallLog.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-credentialref-source-authentication-contract-req-sbc-001
	 */
	private function resolveCredentials(CallPreparation $run): bool {
		$brokeredCredential = $this->resolveBrokeredDispatch(run: $run);
		if ($brokeredCredential instanceof ObjectEntity) {
			// A synthetic 409 config-error CallLog was persisted — hard stop.
			return $this->shortCircuit(run: $run, callLog: $brokeredCredential);
		}

		if ($brokeredCredential === null && $this->hydrateInjected(run: $run) === true) {
			return true;
		}

		if ($this->hydrateReadableConfiguration(run: $run) === true) {
			return true;
		}

		$run->prepared['brokeredCredential'] = $brokeredCredential;

		return false;

	}//end resolveCredentials()

	/**
	 * Whether the source reads its base URL from a credential (`configuration.location` placeholder).
	 *
	 * @param array $sourceData The source data.
	 *
	 * @return bool True when `configuration.location` is a credential placeholder.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-credential-placeholder-may-configure-any-field-of-a-source-req-sbc-005
	 */
	private function locationFromCredential(array $sourceData): bool {
		$location = ($sourceData['configuration'][BrokeredCallService::LOCATION_KEY] ?? null);

		return is_array($location) === true && array_keys($location) === ['credentialRef'];

	}//end locationFromCredential()

	/**
	 * Resolve credential placeholders outside the secret positions: URL, client id, any readable field.
	 *
	 * A source standardised once and configured per implementation through one secret request
	 * (integriq#2103) carries `{credentialRef: {credentialId, field}}` placeholders wherever its
	 * configuration differs per implementation. They are resolved on the source's own
	 * configuration and on the merged call configuration (merged at Phase 7, before this). A
	 * `configuration.location` placeholder becomes the source's base URL; the egress guard
	 * still checks the final URL at dispatch. Only readable fields are accepted here, so a
	 * resolved value may appear in the call log; any failure is the usual synthetic 409.
	 *
	 * @param CallPreparation $run The call being prepared.
	 *
	 * @return bool True when the call is short-circuited.
	 *
	 * @throws \OCP\DB\Exception On persistence failure of a synthetic CallLog.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-credential-placeholder-may-configure-any-field-of-a-source-req-sbc-005
	 */
	private function hydrateReadableConfiguration(CallPreparation $run): bool {
		$sourceConfiguration = $run->sourceData['configuration'] ?? null;
		$fromSource          = (is_array($sourceConfiguration) === true
			&& $this->brokeredCallService->hasInjectableConfiguration(config: $sourceConfiguration) === true);
		if ($fromSource === false && $this->brokeredCallService->hasInjectableConfiguration(config: $run->config) === false) {
			return false;
		}

		$locationFromCredential = $this->locationFromCredential(sourceData: $run->sourceData);
		try {
			if ($fromSource === true) {
				$run->sourceData['configuration'] = $this->brokeredCallService->hydrateInjectableConfiguration(
					config: $sourceConfiguration
				);
			}

			$run->config = $this->brokeredCallService->hydrateInjectableConfiguration(config: $run->config);
		} catch (BrokeredCallConfigurationException $exception) {
			return $this->shortCircuit(run: $run, callLog: $this->configErrorLog(run: $run, exception: $exception));
		}

		if ($locationFromCredential === true) {
			$run->sourceData['location'] = (string)$run->sourceData['configuration'][BrokeredCallService::LOCATION_KEY];
			// The base URL is the source's, never a request option.
			unset($run->config[BrokeredCallService::LOCATION_KEY]);
		}

		return false;

	}//end hydrateReadableConfiguration()

	/**
	 * Resolve the app-injected secret placeholders, then the TLS identity ones.
	 *
	 * @param CallPreparation $run The call being prepared, with no credentialRef.
	 *
	 * @return bool True when the call is short-circuited.
	 *
	 * @throws \OCP\DB\Exception On persistence failure of a synthetic CallLog.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-credentialref-source-authentication-contract-req-sbc-001
	 */
	private function hydrateInjected(CallPreparation $run): bool {
		$injected = $this->hydrateInjectedCredentials(run: $run);
		if ($injected instanceof ObjectEntity) {
			return $this->shortCircuit(run: $run, callLog: $injected);
		}

		$run->sourceData = $injected;

		// The TLS identity was merged into the call configuration at Phase 7, before
		// hydration, so its placeholders are resolved there too (integriq#2102).
		$config = $this->hydrateInjectedTlsIdentity(run: $run);
		if ($config instanceof ObjectEntity) {
			return $this->shortCircuit(run: $run, callLog: $config);
		}

		$run->config = $config;

		return false;

	}//end hydrateInjected()

	/**
	 * Short-circuit the call with a CallLog a guard persisted, if there is one.
	 *
	 * @param CallPreparation   $run     The call being prepared.
	 * @param ObjectEntity|null $callLog The guard's CallLog, null when it let the call through.
	 *
	 * @return bool True when the call is short-circuited.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-credentialref-source-authentication-contract-req-sbc-001
	 */
	private function shortCircuit(CallPreparation $run, ?ObjectEntity $callLog): bool {
		if ($callLog === null) {
			return false;
		}

		$run->prepared['shortCircuit'] = $callLog;

		return true;

	}//end shortCircuit()

	/**
	 * Re-resolve the dispatch source RAW from storage so the engine's
	 * credentials are its OWN property, never the caller's read (ocon#215).
	 *
	 * THE DEFECT CLASS (ocon#215): since ocon#147 the `source` schema's
	 * plaintext credential fields (`apikey`/`secret`/`password`/`jwt`/
	 * `authenticationConfig`) are `writeOnly: true`. OpenRegister's render
	 * boundary strips every writeOnly property on ANY rendered read —
	 * openregister#389 computes `$doWriteOnly = $schema->hasWriteOnlyProperties()`,
	 * so the strip is SCHEMA-gated, NOT `_rbac`-gated: an admin read, an
	 * `_rbac: false` read and a SystemOperationContext read all lose the
	 * secret (openregister#389/#429). So ANY of the ~18 callers that resolved a
	 * Source with rendering ON and handed it to {@see call()} was handing the
	 * engine a credential-free Source — and the outbound call went out
	 * UNAUTHENTICATED. Two sites were patched per-caller in ocon#212/#226;
	 * this closes the class STRUCTURALLY instead: `call()` re-reads the source
	 * itself before it touches auth, so a rendered Source can never cause an
	 * unauthenticated dispatch regardless of how the caller read it.
	 *
	 * `_render: false` IS THE LOAD-BEARING ARGUMENT — the same lesson ocon#212
	 * learned the hard way when its first fix used `_rbac: false` and webhooks
	 * still went out unsigned until ocon#226. `_render: false` returns the raw
	 * entity BEFORE renderEntity() is ever reached, keeping the writeOnly
	 * secret AND the `configuration.authentication.credentialRef` (the ref
	 * lives in `configuration`, which is not writeOnly, so it already survives
	 * — re-reading raw simply keeps the whole source consistent).
	 *
	 * Fallbacks (never throw, never dispatch an empty source):
	 *  - `$overruleAuth === true`: the caller is DELIBERATELY supplying auth on
	 *    the passed entity (the param's documented meaning — "overrule the
	 *    source authentication"). Re-reading would clobber that intent, so the
	 *    entity is honoured exactly as given.
	 *  - no uuid: an unpersisted / in-memory source (a source built in a test,
	 *    a PingAction probe, a freshly constructed entity) has nothing to
	 *    re-read; return it as passed.
	 *  - raw read misses or errors: fall back to the passed entity — this is
	 *    the pre-ocon#215 status quo for that source, never a regression, and
	 *    the engine still dispatches rather than silently dropping the call.
	 *
	 * @param ObjectEntity $source The source ObjectEntity as passed by the caller.
	 * @param boolean $overruleAuth Whether the caller is deliberately supplying auth (skip re-resolve).
	 *
	 * @return ObjectEntity The raw source entity (secrets intact), or the passed entity on any fallback.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-credentialref-source-authentication-contract-req-sbc-001
	 */
	private function resolveSourceForDispatch(ObjectEntity $source, bool $overruleAuth): ObjectEntity {
		// The caller deliberately overrides auth on the passed entity —
		// re-reading from storage would clobber it.
		if ($overruleAuth === true) {
			return $source;
		}

		$uuid = $source->getUuid();

		// Unpersisted / in-memory source: nothing to re-read.
		if (empty($uuid) === true) {
			return $source;
		}

		try {
			// System read, unscoped: re-reads the source already in hand, so a run without a user still dispatches.
			$raw = $this->objectService->find(
				id: $uuid,
				options: new ObjectFindOptions(register: 'integriq', schema: 'source', render: false),
				_rbac: false,
				_multitenancy: false
			);
		} catch (\Throwable $exception) {
			// A raw re-read failure must never break an outbound call that
			// worked before this engine-side hardening — fall back to the
			// passed entity (pre-ocon#215 behaviour for this source).
			$this->logger->warning(
				'CallService could not re-resolve source raw for dispatch; using the passed entity. ' . $exception->getMessage(),
				['exception' => $exception, 'sourceUuid' => $uuid]
			);
			return $source;
		}

		if ($raw === null) {
			return $source;
		}

		return $raw;
	}//end resolveSourceForDispatch()

	/**
	 * Phases 1-9: everything {@see call()} does BEFORE the HTTP request leaves
	 * the process, extracted so the synchronous and asynchronous dispatch
	 * siblings share ONE implementation (ocon#111 Task 0).
	 *
	 * This is the load-bearing half of the sibling-methods decision: auth
	 * (ocon#215 raw re-resolve, brokered/injected credentials), the enabled /
	 * location / rate-limit guards, the circuit-breaker guard, the source-config
	 * merge, method resolution, Twig rendering, certificate writing and the
	 * preRequest hook must be IDENTICAL whichever way the request is dispatched.
	 * If {@see callAsync()} reimplemented any of it, the async path would quietly
	 * grow its own auth and logging semantics — the exact divergence
	 * `parallel-file-fetch`'s design rejects.
	 *
	 * A non-null `shortCircuit` means a synthetic CallLog was already persisted
	 * (source disabled, loopback-blocked, rate-limited, breaker open, or a
	 * credential configuration error) and NO request may be dispatched. Both
	 * siblings must return it as-is rather than dispatching.
	 *
	 * The request's `asynchronous` flag affects the brokered-credential guard
	 * only; no HTTP happens here.
	 *
	 * @param ObjectEntity $source The source ObjectEntity to call.
	 * @param CallRequest $request The endpoint, method, configuration and dispatch options of the call.
	 *
	 * @return array{shortCircuit: ObjectEntity|null, source: ObjectEntity, sourceData: array, config: array,
	 *               method: string, url: string, endpoint: string, logBody: boolean, brokeredCredential: array|null,
	 *               postRequest: array|null, retryPolicyOverride: array|null, successExpires: \DateTime|null,
	 *               errorExpires: \DateTime|null, request: CallRequest}
	 *
	 * @throws LoaderError On Twig loader error.
	 * @throws SyntaxError On Twig syntax error.
	 * @throws \OCP\DB\Exception On persistence failure of a synthetic CallLog.
	 *
	 * @spec openspec/specs/synchronization-files/spec.md#requirement-a-single-object-s-multiple-files-shall-be-fetched-concurrently
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-credentialref-source-authentication-contract-req-sbc-001
	 */
	private function prepareCall(ObjectEntity $source, CallRequest $request): array {
		$run = $this->startPreparation(source: $source, request: $request);

		// Phases 3-6b: source-precondition and circuit breaker guards.
		if ($this->guardSource(run: $run) === true) {
			return $run->prepared;
		}

		// Phases 7-7a: merge the configuration and resolve the HTTP method.
		$this->mergeConfiguration(run: $run);

		// Phases 7b-7c: brokered or injected credentials.
		if ($this->resolveCredentials(run: $run) === true) {
			return $run->prepared;
		}

		// Phases 8-9: the preRequest hook, normalisation and the URL.
		$this->finishPreparation(run: $run);

		return $run->prepared;
	}//end prepareCall()

	/**
	 * Phases 0-1b: re-read the source raw, compute the log expiries, shape the
	 * prepared call and take the caller's retry policy override.
	 *
	 * Ocon#215: the source is re-resolved RAW from storage BEFORE any auth is
	 * read, so the engine's credentials are its OWN property and can never be
	 * silenced by a rendered (writeOnly-stripped) read upstream. EVERY
	 * downstream use — the source data, the SOAP path in dispatchRequest(),
	 * persisted source-state writes and the CallLog — operates on
	 * secrets-intact data. See {@see resolveSourceForDispatch()} for the full
	 * rationale and the `_render: false` / overruleAuth / unpersisted fallbacks.
	 *
	 * @param ObjectEntity $source  The source ObjectEntity.
	 * @param CallRequest  $request What the call asks for.
	 *
	 * @return CallPreparation The call being prepared.
	 */
	private function startPreparation(ObjectEntity $source, CallRequest $request): CallPreparation {
		$run = new CallPreparation(
			source: $this->resolveSourceForDispatch(source: $source, overruleAuth: $request->overruleAuth),
			request: $request
		);
		$run->sourceData = $run->source->getObject();
		$run->config = $request->config;

		// Phase 1: Compute expiry values for log retention.
		$expiries = $this->buildExpiryValues(sourceData: $run->sourceData);
		$run->errorExpires = $expiries['errorExpires'];
		$run->prepared = $this->preparedCall(run: $run, successExpires: $expiries['successExpires']);

		$this->takeRetryPolicyOverride(run: $run);
		$this->takeLogFields(run: $run);

		return $run;
	}//end startPreparation()

	/**
	 * Phase 1c: take the fields the caller names the call by (`logFields` in
	 * the call configuration), so they are written with the call log record
	 * and never sent upstream. call_log is append-only: a field that is not
	 * on the record when it is saved cannot be added afterwards.
	 *
	 * @param CallPreparation $run The call being prepared.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-gateway-mcp-proxy/specs/endpoint-runtime/spec.md#requirement-the-call-log-names-the-mcp-tool-req-mcpx-002
	 */
	private function takeLogFields(CallPreparation $run): void {
		$fields = ($run->config['logFields'] ?? []);
		unset($run->config['logFields']);
		if (is_array($fields) === false) {
			return;
		}

		$run->prepared['logFields'] = array_filter($fields, 'is_scalar');
	}//end takeLogFields()

	/**
	 * The prepared call before any phase ran.
	 *
	 * @param CallPreparation $run            The call being prepared.
	 * @param \DateTime|null  $successExpires Expiry for success log entries.
	 *
	 * @return array<string, mixed> The prepared call.
	 */
	private function preparedCall(CallPreparation $run, ?\DateTime $successExpires): array {
		return array_replace(
			self::PREPARED_CALL,
			[
				'source' => $run->source,
				'sourceData' => $run->sourceData,
				'config' => $run->config,
				'method' => $run->request->method,
				'endpoint' => $run->request->endpoint,
				'successExpires' => $successExpires,
				'errorExpires' => $run->errorExpires,
				'request' => $run->request,
			]
		);
	}//end preparedCall()

	/**
	 * Phase 1b: extract the caller-supplied RetryPolicy override (REQ-007)
	 * before it can leak into the persisted request config — mirrors the
	 * same pull-out-then-unset treatment preRequest/postRequest/pagination
	 * get further down.
	 *
	 * @param CallPreparation $run The call being prepared.
	 *
	 * @return void
	 */
	private function takeRetryPolicyOverride(CallPreparation $run): void {
		$retryPolicyOverride = ($run->config['retryPolicy'] ?? null);
		if (is_array($retryPolicyOverride) === false) {
			$retryPolicyOverride = null;
		}

		$run->prepared['retryPolicyOverride'] = $retryPolicyOverride;

		unset($run->config['retryPolicy']);
	}//end takeRetryPolicyOverride()

	/**
	 * Phases 3-6b: the source-precondition guards (enabled, location, rate
	 * limit), then EU-only egress (REQ-RES-003) and the circuit breaker
	 * (REQ-008), before any request is built or any dispatch attempt (sync or
	 * async).
	 *
	 * @param CallPreparation $run The call being prepared.
	 *
	 * @return bool True when a guard short-circuited the call.
	 */
	private function guardSource(CallPreparation $run): bool {
		// Pacing (phase 5b, paceCall()) runs inside the precondition guards, before the rate limit.
		$pacedMs = 0;
		$earlyError = $this->guardCallPreconditions(
			source: $run->source, sourceData: $run->sourceData, errorExpires: $run->errorExpires, live: $run->takePacingMode(), pacedMs: $pacedMs
		);
		$run->prepared['pacedMs'] = $pacedMs;
		if ($earlyError === null) {
			$earlyError = $this->guardEgressAndCircuitBreaker(source: $run->source, sourceData: $run->sourceData, errorExpires: $run->errorExpires);
		}

		return $this->shortCircuit(run: $run, callLog: $earlyError);
	}//end guardSource()

	/**
	 * Phase 5b: take the call's turn from the source's pace and wait for it
	 * ({@see SourcePacer::turn()}); nothing happens without a pacer or for an
	 * unpaced source. A refused turn is recorded as a 429 call log carrying
	 * `retryAfter`, the seconds until the call's turn, and the call is not
	 * sent. After a wait the announced window is checked again, as the reset
	 * may have passed while waiting.
	 *
	 * @param ObjectEntity $source The source.
	 * @param array $sourceData The mutable source data (a passed reset clears its counters).
	 * @param \DateTime|null $errorExpires Expiry for the refusal's log entry.
	 * @param bool $live True for a live caller.
	 *
	 * @return ObjectEntity|int The refusal's call log, or the milliseconds waited.
	 *
	 * @throws \OCP\DB\Exception On persistence failure.
	 *
	 * @spec openspec/changes/archive/2026-11-25-sources-outbound-rate-limit-pacing/specs/http-call-engine/spec.md#requirement-calls-to-a-source-are-spaced-to-stay-under-its-limit-req-rlpc-001
	 * @spec openspec/changes/archive/2026-11-25-sources-outbound-rate-limit-pacing/specs/http-call-engine/spec.md#requirement-a-live-call-waits-briefly-background-work-waits-for-the-window-req-rlpc-002
	 */
	private function paceCall(ObjectEntity $source, array &$sourceData, ?\DateTime $errorExpires, bool $live): ObjectEntity|int {
		$decision = $this->pacer?->turn(sourceKey: (string)($source->getUuid() ?? $source->getId()), sourceData: $sourceData, live: $live);
		if ($decision?->refused === true) {
			$extra = ['retryAfter' => $decision->retryAfterSeconds];
			return $this->saveEarlyErrorLog(
				source: $source, statusCode: 429, statusMessage: $decision->refusalMessage(), expires: $errorExpires, extra: $extra
			);
		}

		if (($decision->waitMicros ?? 0) > 0) {
			$this->checkAndResetRateLimit(source: $source, sourceData: $sourceData);
		}

		return ($decision?->waitMs() ?? 0);
	}//end paceCall()

	/**
	 * Phases 7-7a: merge the source-level configuration, then resolve the HTTP
	 * method and strip the method-override keys.
	 *
	 * Only `configuration` says what a call sends (REQ-SDL-001); the deprecated
	 * login fields on the source itself are not read. oc#94: the method is decided on
	 * the MERGED configuration, so a Source's own `createMethod`/`updateMethod`/
	 * `destroyMethod`/`listMethod`/`readMethod` override takes effect exactly as
	 * documented while a call-time override keeps working, and an override key
	 * declared only in source configuration never leaks into the persisted
	 * `call_log.request` payload.
	 *
	 * @param CallPreparation $run The call being prepared.
	 *
	 * @return void
	 */
	private function mergeConfiguration(CallPreparation $run): void {
		// Per-call request data is data, not a template (api-f1): it is taken
		// out before the source configuration is merged in, so only what the
		// source authored is rendered. A pre/postRequest support call carries
		// the source's own hook config and stays a template.
		if ($run->request->runningSupportRequest === false) {
			$separated = CallData::separate(config: $run->config);
			$run->config = $separated['config'];
			$run->callData = $separated['callData'];
			$this->warnAboutUnrenderedTemplates(source: $run->source, callData: $run->callData);
		}

		$config = $this->mergeSourceConfiguration(config: $run->config, sourceData: $run->sourceData);

		$method = $this->decideMethod(default: $run->request->method, configuration: $config, read: $run->request->read);
		unset($config['createMethod'], $config['updateMethod'], $config['destroyMethod'], $config['listMethod'], $config['readMethod']);

		$run->prepared['method'] = $method;
		$run->config = $config;
	}//end mergeConfiguration()

	/**
	 * Phases 8-9: fire the preRequest hook and capture the postRequest descriptor,
	 * normalise the configuration, set the URL and stamp the source's last call.
	 *
	 * @param CallPreparation $run The call being prepared, its credentials resolved.
	 *
	 * @return void
	 */
	private function finishPreparation(CallPreparation $run): void {
		$run->prepared['postRequest'] = $this->extractAndFirePreRequest(
			source: $run->source,
			config: $run->config,
			runningSupportRequest: $run->request->runningSupportRequest,
		);

		// Phase 9: Normalise headers, pagination, render Twig, filter auth keys, write certs, extract logBody.
		$normalised = $this->normaliseRequestConfig(config: $run->config, sourceData: $run->sourceData, callData: $run->callData);
		$run->prepared['config'] = $normalised['config'];
		$run->prepared['logBody'] = $normalised['logBody'];

		$run->prepared['url'] = (($run->sourceData['location'] ?? '') . $run->request->endpoint);

		// @todo: save the source.
		$run->sourceData['lastCall'] = (new DateTime())->format('c');
		$run->prepared['sourceData'] = $run->sourceData;
	}//end finishPreparation()

	/**
	 * Phases 11-13: everything {@see call()} does AFTER a response has been
	 * received, extracted so the synchronous and asynchronous dispatch siblings
	 * share ONE implementation (ocon#111 Task 0).
	 *
	 * ADR-003 is the reason this is shared rather than duplicated: `CallLog` is
	 * the canonical observability record for every outbound HTTP request, so an
	 * asynchronous dispatch MUST produce the same log row a synchronous one
	 * does. Response decoding, secret redaction, rate-limit header handling,
	 * trace-step appending and the postRequest hook all live here for the same
	 * reason.
	 *
	 * The prepared call's request supplies the options: `runningSupportRequest`
	 * suppresses the postRequest hook to avoid recursion, `persistLog` false
	 * (interactive "Test connection") returns a transient unsaved CallLog and
	 * mutates nothing, and `withholdBodies` keeps bodies out of the CallLog and
	 * the trace step.
	 *
	 * @param array $prepared The {@see prepareCall()} result for this request.
	 * @param array $dispatched The received HTTP response (`response`) with the microtimes of dispatch (`timeStart`) and arrival (`timeEnd`).
	 *
	 * @return ObjectEntity The persisted CallLog entity.
	 *
	 * @throws GuzzleException On HTTP transport failure in the postRequest hook.
	 * @throws LoaderError On Twig loader error.
	 * @throws SyntaxError On Twig syntax error.
	 * @throws \OCP\DB\Exception On persistence failure.
	 *
	 * @spec openspec/specs/synchronization-files/spec.md#requirement-a-single-object-s-multiple-files-shall-be-fetched-concurrently
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-trace-scoped-call-correlation-via-call-log-sessionid-req-011
	 */
	private function finalizeCall(array $prepared, array $dispatched): ObjectEntity {
		$call = new FinishedCall(prepared: $prepared, dispatched: $dispatched);

		// Phase 11: Decode response body and build the structured data array.
		$call->data = $this->buildResponseData(call: $call);

		// Phase 12: Persist CallLog and get back the entity.
		$callLog = $this->persistCallLog(call: $call);

		// Phase 12b: trace the call when it was made from within a traced execution.
		$this->traceCall(call: $call);

		// Phase 13: Fire postRequest hook if present.
		$this->firePostRequest(prepared: $prepared);

		return $callLog;
	}//end finalizeCall()

	/**
	 * Persist the call's CallLog.
	 *
	 * @param FinishedCall $call The dispatched call, its data built.
	 *
	 * @return ObjectEntity The CallLog entity.
	 */
	private function persistCallLog(FinishedCall $call): ObjectEntity {
		$prepared = $call->prepared;

		return $this->buildAndPersistCallLog(
			source: $prepared['source'],
			sourceData: $prepared['sourceData'],
			data: $call->data,
			logBody: $prepared['logBody'],
			successExpires: $prepared['successExpires'],
			errorExpires: $prepared['errorExpires'],
			trace: $prepared['request']->trace,
			persistLog: $prepared['request']->persistLog,
			withholdBodies: $prepared['request']->withholdBodies,
			// The time the call waited for its paced turn (REQ-RLPC-001), left out
			// for a call that did not wait, then the fields its caller names it by.
			logFields: array_filter(['pacedMs' => (int)($prepared['pacedMs'] ?? 0)]) + (array)($prepared['logFields'] ?? []),
		);
	}//end persistCallLog()

	/**
	 * Append a `call` step to the execution trace the call was made from, if any.
	 *
	 * The step reuses the exact already-redacted request/response array just
	 * persisted to `call_log` — never a second, independent redaction pass
	 * (execution-trace REQ-003 / http-call-engine REQ-011).
	 *
	 * @param FinishedCall $call The dispatched call, its data built.
	 *
	 * @return void
	 */
	private function traceCall(FinishedCall $call): void {
		$traced = $this->tracedExchange(call: $call);
		if ($call->prepared['request']->trace === null) {
			return;
		}

		$this->addCallStep(call: $call, traced: $traced);
	}//end traceCall()

	/**
	 * The exchange a trace step holds, under the call log's body policy.
	 *
	 * Outside an investigation window, and without logBody, the step holds no
	 * body (outbound-call-log REQ-OCD-001), and a call that withholds its bodies
	 * hands the trace the same stripped request and response the call log gets.
	 *
	 * @param FinishedCall $call The dispatched call, its data built.
	 *
	 * @return array{request: array<string, mixed>, response: array<string, mixed>} The traced exchange.
	 */
	private function tracedExchange(FinishedCall $call): array {
		$prepared = $call->prepared;
		$traced = [
			'request' => $this->maskPersonalData(exchange: $call->data['request']),
			'response' => $this->maskPersonalData(exchange: $this->redactResponseHeaders(response: $call->data['response'])),
		];
		if ($this->bodyCapturePolicy->captures(sourceData: $prepared['sourceData'], logBody: (bool)$prepared['logBody']) === false) {
			$traced = $this->bodyCapturePolicy->strip(request: $traced['request'], response: $traced['response']);
		}

		if ($prepared['request']->withholdBodies === true) {
			$traced = $this->bodyCapturePolicy->withhold(record: $traced);
		}

		return $traced;
	}//end tracedExchange()

	/**
	 * Add the call's step to its execution trace.
	 *
	 * @param FinishedCall                                                           $call   The dispatched call, its trace set.
	 * @param array{request: array<string, mixed>, response: array<string, mixed>} $traced The traced exchange.
	 *
	 * @return void
	 */
	private function addCallStep(FinishedCall $call, array $traced): void {
		$call->prepared['request']->trace->addStep(
			type: 'call',
			name: ($call->prepared['sourceData']['name'] ?? $call->prepared['source']->getUuid()),
			timing: null,
			status: $this->callStepStatus(call: $call),
			input: $traced['request'],
			output: $traced['response'],
			startedAtMicrotime: $call->startedAt(),
			finishedAtMicrotime: $call->endedAt(),
			spanId: ($call->prepared['spanId'] ?? null),
		);
	}//end addCallStep()

	/**
	 * The trace status of a call: an error from 400 up, else a success.
	 *
	 * @param FinishedCall $call The dispatched call, its data built.
	 *
	 * @return string `success` or `error`.
	 */
	private function callStepStatus(FinishedCall $call): string {
		if ($call->data['response']['statusCode'] >= 400) {
			return 'error';
		}

		return 'success';
	}//end callStepStatus()

	/**
	 * Fire the source's postRequest hook, unless this call is itself a support request.
	 *
	 * @param array $prepared The prepared call.
	 *
	 * @return void
	 */
	private function firePostRequest(array $prepared): void {
		if ($prepared['postRequest'] === null || $prepared['request']->runningSupportRequest === true) {
			return;
		}

		$this->call(
			source: $prepared['source'],
			endpoint: $prepared['postRequest']['endpoint'],
			config: $prepared['postRequest']['config'],
			runningSupportRequest: true
		);
	}//end firePostRequest()

	/**
	 * Calls a source according to given configuration.
	 *
	 * @param ObjectEntity $source The source ObjectEntity to call.
	 * @param string $endpoint The endpoint on the source to call.
	 * @param string $method The method on which to call the source.
	 * @param array $config The additional configuration to call the source.
	 * @param boolean $asynchronous Whether to call the source asynchronously.
	 * @param boolean $createCertificates Whether to create certificates for this source.
	 * @param boolean $overruleAuth Whether to overrule the source authentication.
	 * @param boolean $read Whether this is a singular read (vs list) call.
	 * @param boolean $runningSupportRequest Internal flag set when invoked from preRequest/postRequest hooks.
	 * @param mixed $sink Optional stream resource. When given, the response body is streamed
	 *                    into it (Guzzle `sink` option) instead of buffered, and the CallLog
	 *                    records an empty body (stream-file-content #110). Guzzle HTTP path
	 *                    only. Default null = unchanged behaviour for every existing caller.
	 * @param ExecutionTraceContext|null $trace The active execution trace context, when this call is
	 *                                          made from within a traced execution (execution-trace
	 *                                          REQ-001). When present, `call_log.sessionId` is set to
	 *                                          `$trace->getTraceId()` and a `call` step is appended
	 *                                          to the trace using the already-redacted request/
	 *                                          response data — no second redaction pass.
	 * @param boolean $persistLog When false (interactive "Test connection"), the response
	 *                            is returned without writing a CallLog or mutating the
	 *                            source — no heavy object save, no test-noise log rows.
	 * @param boolean $withholdBodies When true, the call is recorded without any body: the record
	 *                                names the source, the user, the moment and the outcome, and
	 *                                holds no request body, no response body, no headers, no query
	 *                                and no replay request. It wins over `logBody` and over an open
	 *                                investigation window. The caller still gets the whole answer.
	 *
	 * @return ObjectEntity
	 *
	 * @throws GuzzleException On HTTP transport failure.
	 * @throws LoaderError On Twig loader error.
	 * @throws SyntaxError On Twig syntax error.
	 * @throws \OCP\DB\Exception On persistence failure.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-credentialref-source-authentication-contract-req-sbc-001
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-post-body-sources-and-body-based-pagination-req-010
	 * @spec openspec/specs/synchronization-files/spec.md#requirement-binary-file-downloads-shall-stream-to-storage-without-full-in-memory-buffering
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-configurable-retry-policy-for-outbound-dispatch-req-007
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-per-source-circuit-breaker-generalized-into-callservice-req-008
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-trace-scoped-call-correlation-via-call-log-sessionid-req-011
	 */
	public function call(
		ObjectEntity $source,
		string $endpoint = '',
		string $method = 'GET',
		array $config = [],
		bool $asynchronous = false,
		bool $createCertificates = true,
		bool $overruleAuth = false,
		bool $read = false,
		bool $runningSupportRequest = false,
		mixed $sink = null,
		?ExecutionTraceContext $trace = null,
		bool $persistLog = true,
		bool $withholdBodies = false,
	): ObjectEntity {
		// Ocon#111 Task 0: this method previously carried an
		// `if ($asynchronous === true) { return $response; }` branch that returned a
		// Guzzle Promise. Since `call()` is declared `): ObjectEntity`, reaching that
		// branch was an unconditional TypeError — it could never have worked, and
		// nothing exercised it (the only `asynchronous: true` in lib/ was this
		// method's own hand-off to dispatchRequest). Rather than repair a dead
		// branch and widen this method's return to a union — `call()` is the app's
		// central HTTP surface with ~30 call sites, all relying on ObjectEntity —
		// asynchronous dispatch is exposed as {@see callAsync()}. Fail loudly here so
		// a caller passing the flag is told where to go instead of hitting a
		// return-type fatal.
		if ($asynchronous === true) {
			throw new InvalidArgumentException(
				'CallService::call() is synchronous and returns an ObjectEntity call log. '
				. 'For concurrent dispatch use CallService::callAsync(), which returns a '
				. 'GuzzleHttp promise; see openspec/changes/archive/2026-09-29-parallel-file-fetch/design.md '
				. '("Sibling async methods, not union returns").'
			);
		}

		// Phases 1-9: shared with callAsync() so the two dispatch modes cannot
		// fork auth, certificate, guard or hook behaviour.
		$request = new CallRequest(
			endpoint: $endpoint,
			method: $method,
			config: $config,
			overruleAuth: $overruleAuth,
			read: $read,
			runningSupportRequest: $runningSupportRequest,
			sink: $sink,
			trace: $trace,
			persistLog: $persistLog,
			withholdBodies: $withholdBodies,
		);
		$prepared = $this->prepareCall(source: $source, request: $request);
		if ($prepared['shortCircuit'] !== null) {
			return $prepared['shortCircuit'];
		}

		$prepared = $this->withTraceParent(prepared: $prepared, trace: $trace);

		// Phase 10: Dispatch the HTTP request, with the bounded retry loop
		// (REQ-007) and circuit-breaker bookkeeping (REQ-008).
		$dispatched = $this->dispatchWithRetry(prepared: $prepared);

		// Phases 11-13: shared with callAsync() — response decoding, CallLog
		// persistence (ADR-003), trace step, postRequest hook.
		return $this->finalizeCall(prepared: $prepared, dispatched: $dispatched);

	}//end call()

	/**
	 * Relay one call to a source straight to the caller, as it arrives.
	 *
	 * The call takes the same path as {@see call()} (the source's credential,
	 * the SSRF containment, retries, the circuit breaker and the call log),
	 * with two differences: the response body streams into `$sink` instead of
	 * being buffered, and `$onHeaders` gets the upstream response as soon as
	 * its status and headers arrive, before the first body byte. The MCP
	 * gateway uses it to pass an answer, an event stream included, through
	 * unchanged (gateway-mcp-proxy D2). The call log records no response body.
	 *
	 * @param ObjectEntity               $source         The source to call.
	 * @param string                     $endpoint       The path on the source.
	 * @param string                     $method         The HTTP method.
	 * @param array<string, mixed>       $config         The request configuration (headers, body, timeout).
	 * @param mixed                      $sink           A writable PSR-7 stream the body is relayed into.
	 * @param callable                   $onHeaders      Called with the PSR-7 response once its headers arrived.
	 * @param bool                       $withholdBodies When true, the call log keeps no request body either.
	 * @param ExecutionTraceContext|null $trace          The active execution trace context, when any.
	 *
	 * `$config['logFields']` names fields the call log record is written with, such as the MCP method and tool.
	 *
	 * @return ObjectEntity The call log.
	 *
	 * @spec openspec/changes/archive/2026-11-25-gateway-mcp-proxy/specs/endpoint-runtime/spec.md#requirement-an-outside-mcp-server-is-published-as-a-gateway-endpoint-req-mcpx-001
	 * @spec openspec/changes/archive/2026-11-25-gateway-mcp-proxy/specs/endpoint-runtime/spec.md#requirement-the-call-log-names-the-mcp-tool-req-mcpx-002
	 */
	public function relay(
		ObjectEntity $source,
		string $endpoint,
		string $method,
		array $config,
		mixed $sink,
		callable $onHeaders,
		bool $withholdBodies = true,
		?ExecutionTraceContext $trace = null,
	): ObjectEntity {
		$prepared = $this->prepareCall(
			source: $source,
			request: new CallRequest(
				endpoint: $endpoint,
				method: $method,
				config: $config,
				sink: $sink,
				trace: $trace,
				onHeaders: $onHeaders,
				withholdBodies: $withholdBodies,
			)
		);
		if ($prepared['shortCircuit'] !== null) {
			return $prepared['shortCircuit'];
		}

		$prepared = $this->withTraceParent(prepared: $prepared, trace: $trace);
		$dispatched = $this->dispatchWithRetry(prepared: $prepared);
		return $this->finalizeCall(prepared: $prepared, dispatched: $dispatched);
	}//end relay()

	/**
	 * Give an outbound call made during a trace a W3C traceparent naming the
	 * trace and the span id of the call step it becomes, so the partner's
	 * spans join integriq's trace (REQ-OTEL-004). A traceparent the caller
	 * configured explicitly is left alone. Without a trace nothing changes.
	 *
	 * @param array $prepared The prepared call, as prepareCall() returns it.
	 * @param ExecutionTraceContext|null $trace The active trace, when any.
	 *
	 * @return array The prepared call, with the header and its `spanId`.
	 *
	 * @spec openspec/changes/archive/2026-11-17-observability-opentelemetry-export/specs/execution-trace/spec.md#requirement-trace-context-travels-in-and-out-as-w3c-traceparent-req-otel-004
	 */
	private function withTraceParent(array $prepared, ?ExecutionTraceContext $trace): array {
		if ($trace === null) {
			return $prepared;
		}

		$headers = ($prepared['config']['headers'] ?? []);
		if (is_array($headers) === false) {
			return $prepared;
		}

		foreach (array_keys($headers) as $name) {
			if (strtolower((string)$name) === TraceParent::HEADER) {
				return $prepared;
			}
		}

		$traceParent = new TraceParent();
		$spanId = $traceParent->newSpanId();
		$headers[TraceParent::HEADER] = $traceParent->format(traceId: $trace->getOtelTraceId(), spanId: $spanId);
		$prepared['config']['headers'] = $headers;
		$prepared['spanId'] = $spanId;

		return $prepared;

	}//end withTraceParent()

	/**
	 * Asynchronous sibling of {@see call()}: dispatches one outbound request and
	 * returns a Guzzle promise that resolves to the same `CallLog` ObjectEntity
	 * the synchronous path returns (ocon#111 Task 0).
	 *
	 * Why a sibling rather than a widened `call()`: `call()` is the app's central
	 * HTTP surface with ~30 call sites (`SourceCallNode`, `PingAction`,
	 * `NotuBizConnectorService`, `IBabsConnectorService`, `EventService`,
	 * `PromotionService`, `SynchronizationService`, …) that all rely on the
	 * `ObjectEntity` return. An `ObjectEntity|PromiseInterface` union would ripple
	 * through static analysis at every one of them for no behavioural gain. See
	 * `openspec/changes/archive/2026-09-29-parallel-file-fetch/design.md` → "Sibling async methods,
	 * not union returns".
	 *
	 * ONE consumed shape. The promise always resolves to a persisted `CallLog`
	 * entity — including for a short-circuit (source disabled, rate-limited,
	 * breaker open, credential misconfiguration), where the synchronous path also
	 * returns a synthetic CallLog carrying the 409/429/503 status. Callers check
	 * the logged status code exactly as they already do for `call()`; a rejection
	 * means a genuine transport failure, never a guard outcome.
	 *
	 * TWO deliberate differences from `call()`, both consequences of not blocking:
	 *  - **No retry loop.** `dispatchWithRetry()` sleeps between attempts
	 *    ({@see sleepRetryBackoff()}), which would stall the shared curl-multi
	 *    event loop and serialize the very requests this method exists to overlap.
	 *    Asynchronous dispatch is therefore single-attempt; a caller needing
	 *    retries must re-dispatch. Circuit-breaker bookkeeping (REQ-008) is still
	 *    recorded from the promise callbacks, so breaker state does not diverge.
	 *  - **Persistence happens at settle time**, inside `then()`. The CallLog row
	 *    is written when the response arrives, not when this method returns.
	 *
	 * @param ObjectEntity $source The source ObjectEntity to call.
	 * @param string $endpoint The endpoint on the source to call.
	 * @param string $method The method on which to call the source.
	 * @param array $config The additional configuration to call the source.
	 * @param boolean $overruleAuth Whether to overrule the source authentication.
	 * @param boolean $read Whether this is a singular read (vs list) call.
	 * @param boolean $runningSupportRequest Internal flag set when invoked from preRequest/postRequest hooks.
	 * @param mixed $sink Optional temp-file PATH. When given, the response body is
	 *                    streamed into that file (Guzzle `sink` option) instead of
	 *                    buffered, and the CallLog records an empty body. MUST be a
	 *                    path, never a stream resource — Guzzle wraps a resource sink
	 *                    in a PSR-7 Stream and closes it on destruct, handing the
	 *                    caller back a closed handle (stream-file-content #110).
	 * @param ExecutionTraceContext|null $trace The active execution trace context, when any.
	 * @param callable|null $onHeaders Optional callback invoked with the PSR-7 response once its
	 *                                 headers have arrived and before the body downloads. The
	 *                                 concurrent file fetcher uses it to read `Content-Length`
	 *                                 for its in-flight byte budget (ocon#111).
	 * @param boolean $persistLog When false, a transient unsaved CallLog is returned and
	 *                            nothing is mutated — mirrors call()'s flag so the two
	 *                            siblings cannot diverge on logging behaviour.
	 *
	 * @return PromiseInterface A promise resolving to the persisted CallLog ObjectEntity.
	 *
	 * @throws LoaderError On Twig loader error during preparation.
	 * @throws SyntaxError On Twig syntax error during preparation.
	 * @throws \OCP\DB\Exception On persistence failure of a synthetic CallLog during preparation.
	 *
	 * @spec openspec/specs/synchronization-files/spec.md#requirement-a-single-object-s-multiple-files-shall-be-fetched-concurrently
	 * @spec openspec/specs/synchronization-files/spec.md#requirement-one-file-s-failure-shall-not-abort-the-others-or-the-object
	 */
	public function callAsync(
		ObjectEntity $source,
		string $endpoint = '',
		string $method = 'GET',
		array $config = [],
		bool $overruleAuth = false,
		bool $read = false,
		bool $runningSupportRequest = false,
		mixed $sink = null,
		?ExecutionTraceContext $trace = null,
		?callable $onHeaders = null,
		bool $persistLog = true,
	): PromiseInterface {
		$this->assertPathSink(sink: $sink);

		// A BROKERED source is dispatched SYNCHRONOUSLY and handed back as an
		// already-settled promise.
		//
		// `BrokeredCallService::assertScopeGuards()` refuses asynchronous
		// dispatch outright — "the brokered call is synchronous in-process" —
		// and that refusal becomes a persisted synthetic 409 CallLog. So every
		// caller that dispatched a credentialRef source through this method got
		// a 409 instead of a response, whatever the source was pointed at.
		//
		// It is not a corner case: `openconnector.source-call` fans out through
		// `callAsync()` unconditionally, so EVERY flow step against a brokered
		// source failed. Measured on hydra, whose forge source is brokered —
		// `find-work`, `describe-repo`, `advance` and the record read all sit on
		// that node, which is the whole pipeline.
		//
		// The caller's contract here is a PromiseInterface, not concurrency.
		// Returning a FulfilledPromise honours it exactly while doing the one
		// thing the broker permits.
		//
		// The test is deliberately WIDE — the passed config OR the source's own
		// configuration. Erring toward synchronous costs parallelism on a call
		// that could not run at all before; erring the other way restores the
		// 409. There is no symmetric risk, so the conservative side is the
		// correct default.
		if ($this->dispatchesThroughBroker(source: $source, config: $config) === true) {
			return new FulfilledPromise(
				$this->call(
					source: $source,
					endpoint: $endpoint,
					method: $method,
					config: $config,
					overruleAuth: $overruleAuth,
					read: $read,
					runningSupportRequest: $runningSupportRequest,
					sink: $sink,
					trace: $trace,
					persistLog: $persistLog,
				)
			);
		}

		// Phases 1-9: the SAME preparation the synchronous path runs.
		$request = new CallRequest(
			endpoint: $endpoint,
			method: $method,
			config: $config,
			asynchronous: true,
			overruleAuth: $overruleAuth,
			read: $read,
			runningSupportRequest: $runningSupportRequest,
			sink: $sink,
			trace: $trace,
			onHeaders: $onHeaders,
			persistLog: $persistLog,
		);
		$prepared = $this->prepareCall(source: $source, request: $request);
		if ($prepared['shortCircuit'] !== null) {
			// The guard already persisted a synthetic CallLog. Resolve with it so
			// the caller consumes ONE shape whichever way it dispatched.
			return new FulfilledPromise($prepared['shortCircuit']);
		}

		return $this->dispatchPreparedAsync(prepared: $prepared, sink: $sink, trace: $trace, onHeaders: $onHeaders);

	}//end callAsync()

	/**
	 * Refuse a stream-resource sink for an asynchronous call.
	 *
	 * @param mixed $sink The sink the caller passed.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the sink is a resource.
	 */
	private function assertPathSink(mixed $sink): void {
		// A resource sink is the exact defect stream-file-content shipped a fix
		// for, and it is strictly worse here: with requestAsync() the response
		// body stream is destructed at a point this caller does not control, so
		// the handle would close under N concurrent fetches with no deterministic
		// ordering. Reject it at the boundary rather than let it corrupt a save.
		if (is_resource($sink) === true) {
			throw new InvalidArgumentException(
				'CallService::callAsync() requires a temp-file PATH as its sink, not a stream resource. '
				. 'Guzzle closes a resource-typed sink when its PSR-7 wrapper is destructed, which under '
				. 'asynchronous dispatch happens outside the caller\'s control; see '
				. 'openspec/changes/archive/2026-09-29-parallel-file-fetch/design.md ("The sink is a PATH, never a handle").'
			);
		}
	}//end assertPathSink()

	/**
	 * Dispatch a prepared call asynchronously and chain the settle legs.
	 *
	 * @param array $prepared The prepared call.
	 * @param mixed $sink The temp-file path sink, or null.
	 * @param ExecutionTraceContext|null $trace The trace context.
	 * @param callable|null $onHeaders Header callback.
	 *
	 * @return PromiseInterface Resolves with the CallLog entity.
	 */
	private function dispatchPreparedAsync(array $prepared, mixed $sink, ?ExecutionTraceContext $trace, ?callable $onHeaders): PromiseInterface {
		$prepared = $this->withTraceParent(prepared: $prepared, trace: $trace);
		$dispatchConfig = $prepared['config'];
		$prepared['timeStart'] = microtime(true);

		// Resolved here rather than in the callbacks so the breaker classifies an
		// asynchronous outcome by the SAME retryable-status set the synchronous
		// retry loop uses — see recordBreakerOutcome().
		$prepared['retryPolicy'] = $this->resolveEffectiveRetryPolicy(
			sourceData: $prepared['sourceData'],
			override: $prepared['retryPolicyOverride'],
		);

		// Phase 10: single-attempt asynchronous dispatch. dispatchRequest()'s
		// async branch already attaches certificate cleanup to the promise
		// (#1012b), so cert hygiene is identical to the synchronous path.
		$promise = $this->dispatchRequest(
			source: $prepared['source'],
			method: $prepared['method'],
			url: $prepared['url'],
			endpoint: $prepared['endpoint'],
			config: $dispatchConfig,
			asynchronous: true,
			brokeredCredential: $prepared['brokeredCredential'],
			sink: $sink,
			onHeaders: $onHeaders,
		);

		return $promise->then(
			fn ($response) => $this->settleAsyncResponse(prepared: $prepared, response: $response),
			fn ($reason) => $this->settleAsyncRejection(prepared: $prepared, reason: $reason)
		);
	}//end dispatchPreparedAsync()

	/**
	 * Fulfilled leg of {@see callAsync()}: record the breaker outcome and run
	 * the SAME finalization the synchronous path runs, so an asynchronous call
	 * produces the same CallLog row (ADR-003).
	 *
	 * @param array $prepared The prepared call, with the `timeStart` and `retryPolicy` of its dispatch.
	 * @param \Psr\Http\Message\ResponseInterface $response The received HTTP response.
	 *
	 * @return ObjectEntity The CallLog entity.
	 *
	 * @spec openspec/specs/synchronization-files/spec.md#requirement-a-single-object-s-multiple-files-shall-be-fetched-concurrently
	 */
	private function settleAsyncResponse(array $prepared, \Psr\Http\Message\ResponseInterface $response): ObjectEntity {
		$this->recordBreakerOutcome(prepared: $prepared, statusCode: $response->getStatusCode());

		return $this->finalizeCall(
			prepared: $prepared,
			dispatched: ['response' => $response, 'timeStart' => $prepared['timeStart'], 'timeEnd' => microtime(true)],
		);
	}//end settleAsyncResponse()

	/**
	 * Rejected leg of {@see callAsync()}.
	 *
	 * Guzzle rejects with an exception where the synchronous dispatchRequest()
	 * catches one and converts it to a Response. The same conversion happens
	 * here, so a 4xx/5xx or a refused connection produces the same CallLog
	 * either way. Any other reason (a cancellation, a sink that could not be
	 * written, an unexpected exception type) is recorded against the breaker,
	 * the synchronous path's equivalent being the \Throwable escaping
	 * dispatchRequest(), and handed on so the caller's otherwise() leg
	 * isolates the call.
	 *
	 * @param array $prepared The prepared call, with the `timeStart` and `retryPolicy` of its dispatch.
	 * @param mixed $reason The rejection reason.
	 *
	 * @return mixed The CallLog entity, or a rejected promise carrying the reason.
	 *
	 * @spec openspec/specs/synchronization-files/spec.md#requirement-one-file-s-failure-shall-not-abort-the-others-or-the-object
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-outbound-http-call-orchestration-with-calllog-persistence-req-001
	 */
	private function settleAsyncRejection(array $prepared, mixed $reason): mixed {
		$response = null;
		if ($reason instanceof BadResponseException === true) {
			$response = $reason->getResponse();
		}

		if ($reason instanceof NetworkExceptionInterface === true) {
			$response = new Response(status: 503, body: $reason->getMessage());
		}

		// Any other transfer failure (core's Guzzle 7 raises a plain
		// RequestException for, say, a proxy refusing the tunnel): its own
		// response when it carries one, else the same 503, as dispatchRequest().
		if ($response === null && $reason instanceof RequestExceptionInterface === true) {
			$response = $this->carriedResponse(exception: $reason);
		}

		if ($response === null) {
			$sourceData = $prepared['sourceData'];
			$this->recordBreakerFailure(source: $prepared['source'], sourceData: $sourceData);

			return new RejectedPromise($reason);
		}

		return $this->settleAsyncResponse(prepared: $prepared, response: $response);
	}//end settleAsyncRejection()

	/**
	 * The response a transfer failure carries, or a synthetic 503 when it carries none.
	 *
	 * @param RequestExceptionInterface $exception The transfer failure.
	 *
	 * @return ResponseInterface The carried response, or the 503.
	 */
	private function carriedResponse(RequestExceptionInterface $exception): ResponseInterface {
		$carried = null;
		if (method_exists($exception, 'getResponse') === true) {
			$carried = $exception->getResponse();
		}

		if ($carried instanceof ResponseInterface === true) {
			return $carried;
		}

		return new Response(status: 503, body: $exception->getMessage());
	}//end carriedResponse()

	/**
	 * Records ONE dispatch outcome against the per-Source circuit breaker
	 * (REQ-008), classifying it exactly as {@see dispatchWithRetry()} does.
	 *
	 * The classification matters and is easy to get subtly wrong: the
	 * synchronous retry loop records a FAILURE only when the status is in the
	 * policy's `retryableStatusCodes`, and a SUCCESS only when the status is
	 * below 400. A non-retryable error — a 404, a 422 — records NEITHER, because
	 * it is the source answering correctly about a bad request rather than
	 * evidence the source is unhealthy. Sharing this helper keeps
	 * {@see callAsync()} from inventing a second, stricter rule that would open
	 * breakers the synchronous path leaves closed.
	 *
	 * @param array   $prepared   The prepared call: its source, source data and resolved retry policy
	 *                            (for its `retryableStatusCodes`). The breaker bookkeeping works on a copy
	 *                            of the source data, as before.
	 * @param integer $statusCode The HTTP status code that came back.
	 *
	 * @return void
	 *
	 * @throws \OCP\DB\Exception On persistence failure of breaker bookkeeping.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-per-source-circuit-breaker-generalized-into-callservice-req-008
	 */
	private function recordBreakerOutcome(array $prepared, int $statusCode): void {
		$sourceData = $prepared['sourceData'];
		if (in_array($statusCode, $prepared['retryPolicy']['retryableStatusCodes'], true) === true) {
			$this->recordBreakerFailure(source: $prepared['source'], sourceData: $sourceData);

			return;
		}

		if ($statusCode < 400) {
			$this->recordBreakerSuccess(source: $prepared['source'], sourceData: $sourceData);
		}

	}//end recordBreakerOutcome()

	/**
	 * Update the source with rate limit info if any of the rate limit headers are found.
	 *
	 * Else checks if config on the source has been set for Rate Limit. And updates
	 * the response headers with this Rate Limit info.
	 *
	 * @param ObjectEntity $source The source ObjectEntity to update.
	 * @param array $sourceData The mutable source data array.
	 * @param array $headers The response headers to check for Rate Limit headers.
	 *
	 * @return array The updated response headers.
	 *
	 * @throws \OCP\DB\Exception On persistence failure.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md
	 */
	private function sourceRateLimit(ObjectEntity $source, array $sourceData, array $headers): array {
		$run = ['data' => $sourceData, 'changed' => false];
		$this->applyRateLimitReset(run: $run, headers: $headers);
		$this->applyRateLimitCounters(run: $run, headers: $headers);

		$sourceData = $run['data'];
		$changed = $run['changed'];
		$rateLimitReset = ($sourceData['rateLimitReset'] ?? null);
		$rateLimitWindow = ($sourceData['rateLimitWindow'] ?? null);
		$rateLimitLimit = ($sourceData['rateLimitLimit'] ?? null);
		$rateLimitRemaining = ($sourceData['rateLimitRemaining'] ?? null);

		if ($changed === true) {
			// System context (ocon#147) — see checkAndResetRateLimit(): the engine writes
			// back to its own admin-owned source config on behalf of any caller.
			$this->objectService->saveObject(
				object: $sourceData,
				options: RegisterSave::options(register: 'integriq', schema: 'source', uuid: $source->getUuid()),
				_rbac: false,
				_multitenancy: false
			);

			// ...and keep the ENTITY we were handed in step with what was just
			// persisted. It carried the pre-decrement `rateLimitRemaining`, so the
			// only way a caller saw the new value was to throw this object away and
			// re-read the row — which is exactly what the fetch loop did, once per
			// page, for every source whether rate-limited or not.
			//
			// Without this line an in-memory source cannot be reused: cache it and
			// the counter silently stops advancing, which is a rate limiter that
			// never trips. With it, the object is as current as the database, and
			// re-reading buys nothing.
			$source->setObject($sourceData);
		}

		if ($rateLimitLimit !== null || $rateLimitWindow !== null) {
			$headers = array_merge(
				$headers,
				[
					'X-RateLimit-Limit' => [(string)$rateLimitLimit],
					'X-RateLimit-Remaining' => [(string)$rateLimitRemaining],
					'X-RateLimit-Reset' => [(string)$rateLimitReset],
					'X-RateLimit-Used' => ['1'],
					'X-RateLimit-Window' => [(string)$rateLimitWindow],
				]
			);
			ksort($headers);
		}

		return $headers;
	}//end sourceRateLimit()

	/**
	 * Set a source's rate-limit reset: from a valid `X-RateLimit-Reset` header,
	 * or, without that header, from the window when no reset is stored yet.
	 *
	 * #1012(c): the header is clamped before it is stored, so a malicious upstream
	 * answering `X-RateLimit-Reset: 99999999999` cannot wedge the source into a
	 * permanent 429.
	 *
	 * @param array{data: array, changed: bool} $run     The source data and whether it changed; updated in place.
	 * @param array                             $headers The response headers.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md
	 */
	private function applyRateLimitReset(array &$run, array $headers): void {
		if (isset($headers['X-RateLimit-Reset']) === true) {
			$clampedReset = $this->clampRateLimitHeader(rawValue: $headers['X-RateLimit-Reset'], kind: 'reset');
			if ($clampedReset !== null) {
				$run['data']['rateLimitReset'] = $clampedReset;
				$run['changed'] = true;
			}

			return;
		}

		$rateLimitWindow = ($run['data']['rateLimitWindow'] ?? null);
		if (($run['data']['rateLimitReset'] ?? null) === null && $rateLimitWindow !== null) {
			$run['data']['rateLimitReset'] = (time() + $rateLimitWindow);
			$run['changed'] = true;
		}
	}//end applyRateLimitReset()

	/**
	 * Set a source's rate-limit limit and remaining count from valid headers, and
	 * count this call down from the stored limit when the upstream sends no remaining count.
	 *
	 * @param array{data: array, changed: bool} $run     The source data and whether it changed; updated in place.
	 * @param array                             $headers The response headers.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md
	 */
	private function applyRateLimitCounters(array &$run, array $headers): void {
		foreach (['X-RateLimit-Limit' => 'limit', 'X-RateLimit-Remaining' => 'remaining'] as $header => $kind) {
			if (isset($headers[$header]) === false) {
				continue;
			}

			$clamped = $this->clampRateLimitHeader(rawValue: $headers[$header], kind: $kind);
			if ($clamped !== null) {
				$run['data']['rateLimit' . ucfirst($kind)] = $clamped;
				$run['changed'] = true;
			}
		}

		$rateLimitLimit = ($run['data']['rateLimitLimit'] ?? null);
		if (isset($headers['X-RateLimit-Remaining']) === true || $rateLimitLimit === null) {
			return;
		}

		$run['data']['rateLimitRemaining'] = (($run['data']['rateLimitRemaining'] ?? $rateLimitLimit) - 1);
		$run['changed'] = true;
	}//end applyRateLimitCounters()

	/**
	 * Uses Adbar Dot to place the values of keys with a dot in it in the $config array
	 * to the correct position in the then updated multidimensional $config array.
	 *
	 * @param array $config The config array.
	 *
	 * @return array The updated config array.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md
	 */
	public function applyConfigDot(array $config): array {
		$dotConfig = new Dot($config);
		$unsetKeys = [];

		// Check if there are keys containing a dot we want to map to a different position in the $config array.
		foreach ($config as $key => $value) {
			if (str_contains($key, '.') === true) {
				$dotConfig->set($key, $value);
				$unsetKeys[] = $key;
			}
		}

		// Remove the old keys containing a dot that we mapped to a different position in the $config array.
		$config = $dotConfig->all();
		foreach ($unsetKeys as $key) {
			unset($config[$key]);
		}

		return $config;
	}//end applyConfigDot()
}//end class

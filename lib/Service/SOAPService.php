<?php

/**
 * Integriq SOAP service.
 *
 * Basic SOAP client for communicating with SOAP sources using a WSDL. Manages
 * execution of SOAP requests using the Guzzle HTTP client for the actual
 * HTTP transport.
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
 * SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\Service;

use DOMDocument;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use OCA\Integriq\Util\SafeXmlParser;
use OCA\OpenRegister\Db\ObjectEntity;
use Soap\Engine\Engine;
use Soap\Engine\SimpleEngine;
use Soap\ExtSoapEngine\AbusedClient;
use Soap\ExtSoapEngine\ExtSoapDriver;
use Soap\ExtSoapEngine\ExtSoapOptions;
use Soap\ExtSoapEngine\Wsdl\PermanentWsdlLoaderProvider;
use Soap\ExtSoapEngine\Wsdl\Naming\Md5Strategy;
use Soap\ExtSoapEngine\Wsdl\TemporaryWsdlLoaderProvider;
use Soap\Psr18Transport\Psr18Transport;
use Soap\Psr18Transport\Wsdl\Psr18Loader;
use Symfony\Component\Config\Definition\Exception\Exception;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Basic SOAP client for communicating with SOAP sources using a WSDL.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.CyclomaticComplexity)
 * @SuppressWarnings(PHPMD.StaticAccess)
 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
 * @SuppressWarnings(PHPMD.UnusedLocalVariable)
 *
 * @spec openspec/specs/http-call-engine/spec.md
 */
class SOAPService {

	/**
	 * The GuzzleClient used by the SOAP engine.
	 *
	 * @var Client
	 */
	private Client $client;

	/**
	 * The configured names of SOAP 1.1; every other name means SOAP 1.2.
	 *
	 * @var list<string>
	 */
	private const SOAP_1_1_NAMES = ['1.1', '1_1', 'soap1.1', 'soap1_1', 'soap_1_1', 'SOAP_1_1'];

	/**
	 * Constructor.
	 *
	 * The SOAP engine's own function libraries (azjezz/psl, veewee/xml) are not
	 * loaded by the autoloader on every request (scripts/defer-autoload-files.php);
	 * they are loaded here, before any SOAP class runs.
	 *
	 * @param CookieJar $cookieJar A cookie jar to pass on cookies between SOAP requests.
	 */
	public function __construct(
		private readonly CookieJar $cookieJar,
	) {
		(new DeferredVendorFiles())->load();

	}//end __construct()

	/**
	 * Fetch the SOAP version to work in.
	 *
	 * @param string|int|null $soapVersion The specified soap version according to the configuration.
	 *
	 * @return int The soap version as specified in constants.
	 *
	 * @throws BadRequestHttpException When an unsupported numeric soap version is supplied.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md
	 */
	private function getSoapVersion(string|int|null $soapVersion): int {
		if (is_int($soapVersion) === true) {
			return $this->supportedSoapVersion(soapVersion: $soapVersion);
		}

		// Loose comparison, as the switch this replaced compared: `1.10` names SOAP 1.1 too.
		if (in_array($soapVersion, self::SOAP_1_1_NAMES) === true) {
			return SOAP_1_1;
		}

		return SOAP_1_2;

	}//end getSoapVersion()

	/**
	 * A numeric SOAP version, when it is 1 or 2.
	 *
	 * @param int $soapVersion The configured number.
	 *
	 * @return int The same number.
	 *
	 * @throws BadRequestHttpException When it is neither 1 nor 2.
	 */
	private function supportedSoapVersion(int $soapVersion): int {
		if ($soapVersion > 0 && $soapVersion < 3) {
			return $soapVersion;
		}

		throw new BadRequestHttpException(
			message: 'improper configuration, only soap 1.1 and 1.2 are supported'
		);

	}//end supportedSoapVersion()

	/**
	 * Setup a SOAP engine for a source.
	 *
	 * @param ObjectEntity $source The source ObjectEntity.
	 * @param array $passedConfig The config to setup the HTTP client with.
	 *
	 * @return Engine The resulting soap engine.
	 *
	 * @throws \SoapFault When the SOAP client cannot be created.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md
	 */
	public function setupEngine(ObjectEntity $source, array $passedConfig): Engine {
		$sourceData = $source->getObject();
		$config = $sourceData['configuration'] ?? [];

		if (isset($config['wsdl']) === false) {
			throw new Exception('No wsdl provided');
		}

		$passedConfig['cookies'] = $this->cookieJar;

		$this->client = new Client($passedConfig);
		$wsdl = $config['wsdl'];
		$soapVersion = $config['soapVersion'] ?? null;
		$permanent = ($config['permanentWsdl'] === 'true' || $config['permanentWsdl'] === true);

		unset($passedConfig['wsdl'], $passedConfig['soapVersion']);

		if ($permanent === true) {
			$wsdlProvider = new PermanentWsdlLoaderProvider(new Psr18Loader($this->client, new HttpFactory()));
		} else {
			$wsdlProvider = new TemporaryWsdlLoaderProvider(new Psr18Loader($this->client, new HttpFactory()));
		}

		try {
			$engine = new SimpleEngine(
				$driver = ExtSoapDriver::createFromClient(
					$soap = $client = AbusedClient::createFromOptions(
						ExtSoapOptions::defaults(
							$wsdl,
							[
								'cache_wsdl' => WSDL_CACHE_NONE,
								'trace' => true,
								'location' => $sourceData['location'] ?? '',
								'soap_version' => $this->getSoapVersion(soapVersion: $soapVersion),
							]
						)
							->withWsdlProvider($wsdlProvider)
							->disableWsdlCache()
					)
				),
				Psr18Transport::createForClient($this->client),
			);
		} catch (\SoapFault $fault) {
			throw $fault;
		}//end try

		return $engine;
	}//end setupEngine()

	/**
	 * Parse an XML snippet with its own dynamic XSD.
	 *
	 * Both the DOMDocument load (used for optional schema validation) and the
	 * SimpleXML parse are delegated to SafeXmlParser so that the external-entity
	 * loader is pinned to null for each parse, even when this method is called
	 * from inside the permissive-loader window that callSoapSource opens for
	 * WSDL resolution (C2 partial-fix: the permissive loader was only restored
	 * in finally but the parse calls inside the try block were still exposed).
	 *
	 * @param string $xmlString The XML split in two parts: the XSD and the data to parse.
	 *
	 * @return \SimpleXMLElement|null The resulting XML element, or null when no document element is present.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md
	 */
	private function parseDynamicXsd(string $xmlString): ?\SimpleXMLElement {
		// @TODO: This is awfully specific, to be replaced by a more generic fix for faulty XSD.
		$xmlString = '<any>' . str_replace('NewDataSet', 'DocumentElement', $xmlString) . '</any>';

		// Load via SafeXmlParser so the entity loader is pinned to null for the
		// duration of the load, regardless of any permissive-loader window opened
		// by callSoapSource for WSDL resolution.
		$dom = new DOMDocument();
		SafeXmlParser::loadDom($dom, $xmlString);

		// OPTIONAL: Validate against schema in the XML itself (or use an external .xsd file).
		libxml_use_internal_errors(true);
		if ($dom->schemaValidateSource($xmlString) !== true) {
			libxml_clear_errors();
		}

		// Parse the data inside diffgram via SafeXmlParser (pins entity loader + LIBXML_NONET).
		$simpleXml = SafeXmlParser::parse($xmlString, 'SimpleXMLElement', 0);

		if ($simpleXml === false) {
			return null;
		}

		// The diffgram will be under the 'diffgram' namespace (unused directly — kept for
		// explicit namespace resolution; DocumentElement is retrieved via xpath below).
		$namespaces = $simpleXml->getNamespaces(true);
		// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter,SlevomatCodingStandard.Variables.UnusedVariable -- retained for namespace context.
		$diffgram = $simpleXml->children($namespaces['diffgr'] ?? '')->diffgram;

		// Or just get the DocumentElement directly.
		$documentElement = $simpleXml->xpath('//DocumentElement')[0] ?? null;

		if ($documentElement === null) {
			return null;
		}

		// phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps -- External SOAP XML element name.
		return $documentElement->QueryExecResult;
	}//end parseDynamicXsd()

	/**
	 * Let libxml load a WSDL's imports from the WSDL's own http(s) host and its downloaded copy, nothing else.
	 *
	 * The WSDL provider downloads the WSDL to one temp file named after its URL,
	 * and ext-soap reads that file through this loader too.
	 *
	 * @param ObjectEntity $source The SOAP source.
	 *
	 * @return void
	 */
	private static function allowWsdlImports(ObjectEntity $source): void {
		$wsdl = (string)($source->getObject()['configuration']['wsdl'] ?? '');
		$wsdlHost = self::httpHost(url: $wsdl);
		$localWsdl = sys_get_temp_dir() . DIRECTORY_SEPARATOR . (new Md5Strategy())($wsdl);
		libxml_set_external_entity_loader(
			static function (string|null $public, string $system) use ($wsdlHost, $localWsdl): ?string {
				return self::allowedEntity(system: $system, wsdlHost: $wsdlHost, localWsdl: $localWsdl);
			}
		);
	}//end allowWsdlImports()

	/**
	 * The external entity a WSDL may load: an http(s) URI on the WSDL's own host,
	 * or the one temp file the WSDL provider downloaded the WSDL into.
	 *
	 * Everything else, any other local path, `file://`, `php://` or another
	 * host, is refused by answering null, so libxml loads nothing (integriq#960).
	 *
	 * @param string      $system    The entity's system identifier, as libxml resolved it.
	 * @param string|null $wsdlHost  The WSDL's host, or null when the WSDL is not http(s).
	 * @param string|null $localWsdl The temp file the WSDL was downloaded into.
	 *
	 * @return string|null The URI to load, or null to refuse it.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md
	 */
	public static function allowedEntity(string $system, ?string $wsdlHost, ?string $localWsdl = null): ?string {
		if ($localWsdl !== null && ($system === $localWsdl || $system === 'file://' . $localWsdl)) {
			return $system;
		}

		if ($wsdlHost === null || self::httpHost(url: $system) !== $wsdlHost) {
			return null;
		}

		return $system;
	}//end allowedEntity()

	/**
	 * The lower-cased host of an http(s) URL, or null for any other URL.
	 *
	 * @param string $url The URL.
	 *
	 * @return string|null
	 */
	private static function httpHost(string $url): ?string {
		$scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
		$host = strtolower((string)parse_url($url, PHP_URL_HOST));
		if (($scheme !== 'http' && $scheme !== 'https') || $host === '') {
			return null;
		}

		return $host;
	}//end httpHost()

	/**
	 * Call a SOAP source with provided configuration.
	 *
	 * @param ObjectEntity $source The SOAP source ObjectEntity.
	 * @param string $soapAction The SOAPAction to call (most comparable to an endpoint in REST).
	 * @param array $config The configuration to use when calling the source.
	 *
	 * @return Response The resulting response.
	 *
	 * @throws \SoapFault When the SOAP engine cannot satisfy the request.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md
	 */
	public function callSoapSource(ObjectEntity $source, string $soapAction, array $config): Response {
		$body = json_decode(json: $config['body'] ?? '{}', associative: true);
		unset($config['body']);
		if (isset($config['json']) === true) {
			$body = $config['json'];
			unset($config['json']);
		}

		// Schema imports resolve during this call window only, and only from the
		// WSDL's own host (integriq#960); the finally block below ALWAYS restores
		// the null loader, so an exception cannot leave it open.
		self::allowWsdlImports(source: $source);

		try {
			/*
			 * @var $engine Engine
			 */

			$engine = $this->setupEngine(source: $source, passedConfig: $config);

			$body = $this->decodeInhoud(body: $body);

			// In SOAP the endpoint is decided by the WSDL, however, the SOAP method
			// can be derived from the endpoint property of the call.
			$result = $engine->request($soapAction, $body);

			$result = $this->normaliseResult(result: $result);
		} finally {
			// Restore the safe null-resolver regardless of success or failure so
			// the permissive loader cannot leak into subsequent simplexml calls.
			libxml_set_external_entity_loader(static fn (): null => null);
		}//end try

		return new Response(status: 200, body: json_encode($result));
	}//end callSoapSource()

	/**
	 * Base64-decodes the edcLk01 inhoud payload of a request body.
	 *
	 * @param mixed $body The decoded request body.
	 *
	 * @return mixed The body with its inhoud decoded.
	 */
	private function decodeInhoud(mixed $body): mixed {
		if (isset($body['edcLk01']['object']['inhoud']) === false) {
			return $body;
		}

		if (is_array($body['edcLk01']['object']['inhoud']) === false) {
			$body['edcLk01']['object']['inhoud'] = base64_decode($body['edcLk01']['object']['inhoud']);
			return $body;
		}

		if (isset($body['edcLk01']['object']['inhoud']['_']) === true) {
			$body['edcLk01']['object']['inhoud']['_'] = base64_decode($body['edcLk01']['object']['inhoud']['_']);
		}

		return $body;
	}//end decodeInhoud()

	/**
	 * Parses dynamic XSD results and base64-encodes binary file bytes.
	 *
	 * @param mixed $result The raw SOAP engine result.
	 *
	 * @return mixed The normalised result.
	 */
	private function normaliseResult(mixed $result): mixed {
		// @TODO: This must be replaced by a generic detector of fields that should be parsed in the parseDynamicXsd-function.
		if (isset($result->{'QueryExecute2Result'}) === true
			&& isset($result->{'QueryExecute2Result'}->any) === true
		) {
			$result->{'QueryExecute2Result'} = $this->parseDynamicXsd(xmlString: $result->{'QueryExecute2Result'}->any) ?? [];
		}

		// @TODO: The detection of binary data fields should be dynamic.
		// phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps -- External SOAP XML element name.
		if (isset($result->FileBytes) === true && json_encode($result) === false) {
			// phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps -- External SOAP XML element name.
			$result->FileBytes = base64_encode($result->FileBytes);
		}

		return $result;
	}//end normaliseResult()
}//end class

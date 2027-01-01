<?php

/**
 * SOAPService unit tests
 *
 * The SOAP engine a source gets, driven end to end over a mocked HTTP
 * handler: the WSDL is fetched through the source's own HTTP client, the
 * action goes to the source's location, and the SOAP version follows the
 * source configuration (1.1 when named so, 1.2 otherwise). A source without
 * a WSDL is refused, and only SOAP 1.1 and 1.2 are accepted.
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use OCA\Integriq\Service\SOAPService;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\Config\Definition\Exception\Exception as ConfigException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Unit tests for the SOAP engine set-up.
 */
#[CoversClass(\OCA\Integriq\Service\SOAPService::class)]
class SOAPServiceTest extends TestCase {

	private const WSDL = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<definitions xmlns="http://schemas.xmlsoap.org/wsdl/" xmlns:soap="http://schemas.xmlsoap.org/wsdl/soap/"
	xmlns:xsd="http://www.w3.org/2001/XMLSchema" xmlns:tns="urn:test" targetNamespace="urn:test">
	<types>
		<xsd:schema targetNamespace="urn:test" elementFormDefault="qualified">
			<xsd:element name="Echo"><xsd:complexType><xsd:sequence><xsd:element name="text" type="xsd:string"/></xsd:sequence></xsd:complexType></xsd:element>
			<xsd:element name="EchoResponse"><xsd:complexType><xsd:sequence><xsd:element name="result" type="xsd:string"/></xsd:sequence></xsd:complexType></xsd:element>
		</xsd:schema>
	</types>
	<message name="EchoIn"><part name="parameters" element="tns:Echo"/></message>
	<message name="EchoOut"><part name="parameters" element="tns:EchoResponse"/></message>
	<portType name="EchoPort"><operation name="Echo"><input message="tns:EchoIn"/><output message="tns:EchoOut"/></operation></portType>
	<binding name="EchoBinding" type="tns:EchoPort">
		<soap:binding style="document" transport="http://schemas.xmlsoap.org/soap/http"/>
		<operation name="Echo"><soap:operation soapAction="urn:test#Echo"/><input><soap:body use="literal"/></input><output><soap:body use="literal"/></output></operation>
	</binding>
	<service name="EchoService"><port name="EchoPort" binding="tns:EchoBinding"><soap:address location="https://soap.example.test/echo"/></port></service>
</definitions>
XML;

	private const ANSWER_11 = '<?xml version="1.0"?><SOAP-ENV:Envelope xmlns:SOAP-ENV="http://schemas.xmlsoap.org/soap/envelope/" xmlns:t="urn:test">'
		. '<SOAP-ENV:Body><t:EchoResponse><t:result>hallo terug</t:result></t:EchoResponse></SOAP-ENV:Body></SOAP-ENV:Envelope>';

	private const ANSWER_12 = '<?xml version="1.0"?><env:Envelope xmlns:env="http://www.w3.org/2003/05/soap-envelope" xmlns:t="urn:test">'
		. '<env:Body><t:EchoResponse><t:result>hallo terug</t:result></t:EchoResponse></env:Body></env:Envelope>';

	/**
	 * The requests the handler saw.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $history = [];

	public function testTheEngineFetchesTheWsdlThroughTheSourceClientAndSendsTheAction(): void {
		$engine = (new SOAPService(cookieJar: new CookieJar()))->setupEngine(
			source: $this->source(['wsdl' => 'https://soap.example.test/echo?wsdl', 'soapVersion' => '1.1', 'permanentWsdl' => false]),
			passedConfig: $this->config()
		);

		$result = $engine->request('Echo', [['text' => 'hallo']]);

		$this->assertSame('hallo terug', $result->result);
		$this->assertSame('https://soap.example.test/echo?wsdl', (string)$this->history[0]['request']->getUri());
		$this->assertCount(2, $this->history);
		$call = $this->history[1]['request'];
		$this->assertSame('POST', $call->getMethod());
		$this->assertSame('https://soap.example.test/location', (string)$call->getUri());
		$this->assertStringContainsString('>hallo</', (string)$call->getBody());
		$this->assertStringContainsString('urn:test#Echo', $call->getHeaderLine('SOAPAction'));
		$this->assertStringStartsWith('text/xml', $call->getHeaderLine('Content-Type'));
	}//end testTheEngineFetchesTheWsdlThroughTheSourceClientAndSendsTheAction()

	public function testAnUnnamedOrNumericTwoVersionSpeaksSoapOnePointTwo(): void {
		foreach ([null, 2, '1.2'] as $version) {
			$engine = (new SOAPService(cookieJar: new CookieJar()))->setupEngine(
				source: $this->source(['wsdl' => 'https://soap.example.test/echo?wsdl', 'soapVersion' => $version, 'permanentWsdl' => 'true']),
				passedConfig: $this->config(answer: self::ANSWER_12)
			);

			$this->assertSame('hallo terug', $engine->request('Echo', [['text' => 'hallo']])->result);
			$this->assertStringStartsWith('application/soap+xml', end($this->history)['request']->getHeaderLine('Content-Type'), (string)$version);
		}
	}//end testAnUnnamedOrNumericTwoVersionSpeaksSoapOnePointTwo()

	public function testASourceWithoutAWsdlIsRefused(): void {
		$this->expectException(ConfigException::class);
		$this->expectExceptionMessage('No wsdl provided');

		(new SOAPService(cookieJar: new CookieJar()))->setupEngine(source: $this->source([]), passedConfig: []);
	}//end testASourceWithoutAWsdlIsRefused()

	public function testOnlySoapOneAndTwoAreAccepted(): void {
		$this->expectException(BadRequestHttpException::class);
		$this->expectExceptionMessage('only soap 1.1 and 1.2 are supported');

		(new SOAPService(cookieJar: new CookieJar()))->setupEngine(
			source: $this->source(['wsdl' => 'https://soap.example.test/echo?wsdl', 'soapVersion' => 3, 'permanentWsdl' => false]),
			passedConfig: $this->config()
		);
	}//end testOnlySoapOneAndTwoAreAccepted()

	public function testCallSoapSourceRefusesASourceWithoutAWsdlAndRestoresTheNullEntityLoader(): void {
		libxml_set_external_entity_loader(static fn (): string => '/permissive');

		try {
			(new SOAPService(cookieJar: new CookieJar()))->callSoapSource(
				source: $this->source([]),
				soapAction: 'Echo',
				config: ['body' => '{"text":"hallo"}']
			);
			$this->fail('A source without a WSDL must be refused.');
		} catch (ConfigException $exception) {
			$this->assertSame('No wsdl provided', $exception->getMessage());
		}

		$loader = libxml_get_external_entity_loader();
		$this->assertIsCallable($loader);
		$this->assertNull($loader('public', 'file:///etc/hostname', []));
	}//end testCallSoapSourceRefusesASourceWithoutAWsdlAndRestoresTheNullEntityLoader()

	/**
	 * A WSDL the SOAP client cannot parse surfaces as the SoapFault it raised.
	 *
	 * @return void
	 */
	public function testAnUnparsableWsdlRethrowsTheSoapFault(): void {
		$this->expectException(\SoapFault::class);
		$this->expectExceptionMessage('Parsing WSDL');

		(new SOAPService(cookieJar: new CookieJar()))->setupEngine(
			source: $this->source(['wsdl' => 'https://soap.example.test/broken?wsdl', 'soapVersion' => '1.1', 'permanentWsdl' => false]),
			passedConfig: $this->config(wsdl: 'this is no wsdl')
		);
	}//end testAnUnparsableWsdlRethrowsTheSoapFault()

	/**
	 * The dynamic dataset of a query result is read down to its QueryExecResult, NewDataSet named DocumentElement.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#scenario-a-diffgram-payload-with-queryexecresult-returns-the-parsed-child
	 */
	public function testTheDynamicDatasetIsReadDownToItsQueryExecResult(): void {
		$result = $this->parseDynamicXsd(
			'<NewDataSet><QueryExecResult><naam>Jansen</naam><nummer>7</nummer></QueryExecResult></NewDataSet>'
		);

		$this->assertInstanceOf(\SimpleXMLElement::class, $result);
		$this->assertSame(['naam' => 'Jansen', 'nummer' => '7'], json_decode(json_encode($result), true));
	}//end testTheDynamicDatasetIsReadDownToItsQueryExecResult()

	/**
	 * A dataset without a DocumentElement, or XML that does not parse, reads as null.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#scenario-a-payload-without-a-documentelement-returns-null
	 */
	public function testADatasetWithoutADocumentElementOrUnparsableXmlIsNull(): void {
		$this->assertNull($this->parseDynamicXsd('<Other><x>1</x></Other>'));
		$this->assertNull($this->parseDynamicXsd('<unclosed>'));
	}//end testADatasetWithoutADocumentElementOrUnparsableXmlIsNull()

	/**
	 * A SOAP call loads the WSDL from its local copy (libxml passes a null public id for a file), answers
	 * with the decoded result, and leaves the entity loader pinned to null afterwards.
	 *
	 * @return void
	 */
	public function testCallSoapSourceLoadsTheWsdlAndAnswersTheDecodedResult(): void {
		$response = (new SOAPService(cookieJar: new CookieJar()))->callSoapSource(
			source: $this->source(configuration: ['wsdl' => 'https://soap.example.test/echo?wsdl', 'soapVersion' => '1.1', 'permanentWsdl' => false]),
			soapAction: 'Echo',
			config: array_merge($this->config(), ['body' => '[{"text":"hallo"}]'])
		);

		$this->assertSame(expected: 200, actual: $response->getStatusCode());
		$this->assertSame(expected: ['result' => 'hallo terug'], actual: json_decode(json: (string)$response->getBody(), associative: true));
		$this->assertStringContainsString(needle: '>hallo</', haystack: (string)end($this->history)['request']->getBody());

		$loader = libxml_get_external_entity_loader();
		$this->assertIsCallable(actual: $loader);
		$this->assertNull(actual: $loader(null, 'file:///etc/hostname', []));
	}//end testCallSoapSourceLoadsTheWsdlAndAnswersTheDecodedResult()

	/**
	 * Start every test from libxml's default entity loader: callSoapSource (here or in an earlier test
	 * class) leaves it pinned to null, and ext-soap then cannot read the local WSDL copy.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		libxml_set_external_entity_loader(null);
	}//end setUp()

	/**
	 * Reset libxml's entity loader to its default, which callSoapSource leaves pinned to null.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		libxml_set_external_entity_loader(null);
		libxml_clear_errors();
		parent::tearDown();
	}//end tearDown()

	/**
	 * Run the private parseDynamicXsd.
	 *
	 * @param string $xml The `any` XML of the result.
	 *
	 * @return \SimpleXMLElement|null
	 */
	private function parseDynamicXsd(string $xml): ?\SimpleXMLElement {
		$method = new \ReflectionMethod(SOAPService::class, 'parseDynamicXsd');

		// The self-validation always warns "Invalid Schema": the dataset is not an XSD. That warning is not under test.
		set_error_handler(static fn (int $errno, string $message): bool => str_contains($message, 'Invalid Schema'), E_WARNING);
		try {
			return $method->invoke(new SOAPService(cookieJar: new CookieJar()), $xml);
		} finally {
			restore_error_handler();
		}
	}//end parseDynamicXsd()

	/**
	 * A SOAP source.
	 *
	 * @param array<string, mixed> $configuration The source configuration.
	 *
	 * @return ObjectEntity
	 */
	private function source(array $configuration): ObjectEntity {
		$source = new ObjectEntity();
		$source->setObject(['location' => 'https://soap.example.test/location', 'configuration' => $configuration]);

		return $source;
	}//end source()

	/**
	 * The client config: a mocked handler serving the WSDL, then the answer.
	 *
	 * @param string $answer The SOAP answer.
	 * @param string $wsdl   The WSDL served.
	 *
	 * @return array<string, mixed>
	 */
	private function config(string $answer = self::ANSWER_11, string $wsdl = self::WSDL): array {
		$this->history = [];
		// Answered by URL, not by order: a permanent WSDL is cached on disk and
		// is then not fetched again.
		$stack = HandlerStack::create(
			static function (RequestInterface $request) use ($answer, $wsdl): PromiseInterface {
				if (str_ends_with((string)$request->getUri(), '?wsdl') === true) {
					return Create::promiseFor(new Response(200, ['Content-Type' => 'text/xml'], $wsdl));
				}

				return Create::promiseFor(new Response(200, ['Content-Type' => 'text/xml; charset=utf-8'], $answer));
			}
		);
		$stack->push(Middleware::history($this->history));
		return ['handler' => $stack];
	}//end config()

	/**
	 * While a WSDL resolves its imports, only the WSDL's own http(s) host may be
	 * loaded; a local file, another scheme or another host loads nothing (integriq#960).
	 *
	 * @return void
	 */
	public function testTheEntityLoaderOnlyReachesTheWsdlHost(): void {
		$host = 'wsdl.example.test';

		$this->assertSame('https://wsdl.example.test/types.xsd', SOAPService::allowedEntity(system: 'https://wsdl.example.test/types.xsd', wsdlHost: $host));
		$this->assertSame('http://WSDL.example.test/a.xsd', SOAPService::allowedEntity(system: 'http://WSDL.example.test/a.xsd', wsdlHost: $host));
		$this->assertNull(SOAPService::allowedEntity(system: 'file:///etc/passwd', wsdlHost: $host));
		$this->assertNull(SOAPService::allowedEntity(system: '/etc/passwd', wsdlHost: $host));
		$this->assertNull(SOAPService::allowedEntity(system: 'php://filter/resource=/etc/passwd', wsdlHost: $host));
		$this->assertNull(SOAPService::allowedEntity(system: 'http://169.254.169.254/latest/meta-data/', wsdlHost: $host));
		$this->assertNull(SOAPService::allowedEntity(system: 'https://wsdl.example.test/x.xsd', wsdlHost: null));
		$this->assertSame('/tmp/abc.wsdl', SOAPService::allowedEntity(system: '/tmp/abc.wsdl', wsdlHost: $host, localWsdl: '/tmp/abc.wsdl'));
		$this->assertNull(SOAPService::allowedEntity(system: '/tmp/other.xsd', wsdlHost: $host, localWsdl: '/tmp/abc.wsdl'));
	}//end testTheEntityLoaderOnlyReachesTheWsdlHost()
}//end class

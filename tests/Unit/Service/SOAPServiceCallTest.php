<?php

/**
 * Integriq: how callSoapSource shapes the request body and the decoded result.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use OCA\Integriq\Service\SOAPService;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * Tests for SOAPService::callSoapSource body and result handling.
 */
#[CoversClass(\OCA\Integriq\Service\SOAPService::class)]
final class SOAPServiceCallTest extends TestCase {

	private const WSDL = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<definitions xmlns="http://schemas.xmlsoap.org/wsdl/" xmlns:soap="http://schemas.xmlsoap.org/wsdl/soap/"
	xmlns:xsd="http://www.w3.org/2001/XMLSchema" xmlns:tns="urn:test" targetNamespace="urn:test">
	<types>
		<xsd:schema targetNamespace="urn:test" elementFormDefault="qualified">
			<xsd:complexType name="Inhoud"><xsd:simpleContent><xsd:extension base="xsd:string"><xsd:attribute name="naam" type="xsd:string"/></xsd:extension></xsd:simpleContent></xsd:complexType>
			<xsd:complexType name="Object"><xsd:sequence><xsd:element name="inhoud" type="tns:Inhoud" minOccurs="0"/></xsd:sequence></xsd:complexType>
			<xsd:complexType name="Dataset"><xsd:sequence><xsd:any processContents="lax" minOccurs="0" maxOccurs="unbounded"/></xsd:sequence></xsd:complexType>
			<xsd:element name="Echo"><xsd:complexType><xsd:sequence>
				<xsd:element name="text" type="xsd:string"/>
				<xsd:element name="object" type="tns:Object" minOccurs="0"/>
			</xsd:sequence></xsd:complexType></xsd:element>
			<xsd:element name="EchoResponse"><xsd:complexType><xsd:sequence>
				<xsd:element name="result" type="xsd:string" minOccurs="0"/>
				<xsd:element name="QueryExecute2Result" type="tns:Dataset" minOccurs="0"/>
				<xsd:element name="FileBytes" type="xsd:base64Binary" minOccurs="0"/>
			</xsd:sequence></xsd:complexType></xsd:element>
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

	private const ENVELOPE = '<?xml version="1.0"?><SOAP-ENV:Envelope xmlns:SOAP-ENV="http://schemas.xmlsoap.org/soap/envelope/" xmlns:t="urn:test">'
		. '<SOAP-ENV:Body><t:EchoResponse>%s</t:EchoResponse></SOAP-ENV:Body></SOAP-ENV:Envelope>';

	/**
	 * The requests the handler saw.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $history = [];

	/**
	 * Start from libxml's default entity loader so ext-soap can read the local WSDL copy.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		libxml_set_external_entity_loader(null);
	}//end setUp()

	/**
	 * Reset libxml's entity loader, which callSoapSource leaves pinned to null.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		libxml_set_external_entity_loader(null);
		libxml_clear_errors();
		parent::tearDown();
	}//end tearDown()

	/**
	 * A `json` config replaces the body, and a base64 string `inhoud` is decoded before it is sent.
	 *
	 * @return void
	 */
	public function testAJsonBodyIsUsedAndAStringInhoudIsDecoded(): void {
		$response = $this->call(
			answer: '<t:result>ok</t:result>',
			config: [
				'body' => '[{"text":"ignored"}]',
				'json' => ['edcLk01' => ['text' => 'from-json', 'object' => ['inhoud' => base64_encode('platte tekst')]]],
			]
		);

		$this->assertSame(['result' => 'ok'], json_decode((string)$response->getBody(), true));
		$sent = (string)end($this->history)['request']->getBody();
		$this->assertStringContainsString('>from-json</', $sent);
		$this->assertStringNotContainsString('ignored', $sent);
		$this->assertStringContainsString('>platte tekst</', $sent);
	}//end testAJsonBodyIsUsedAndAStringInhoudIsDecoded()

	/**
	 * An `inhoud` with a value under `_` has that value decoded and keeps its attributes.
	 *
	 * @return void
	 */
	public function testTheUnderscoreValueOfAnInhoudIsDecoded(): void {
		$this->call(
			answer: '<t:result>ok</t:result>',
			config: [
				'json' => ['edcLk01' => ['text' => 't', 'object' => ['inhoud' => ['_' => base64_encode('binnenste'), 'naam' => 'a.txt']]]],
			]
		);

		$sent = (string)end($this->history)['request']->getBody();
		$this->assertStringContainsString('>binnenste</', $sent);
		$this->assertStringContainsString('naam="a.txt"', $sent);
	}//end testTheUnderscoreValueOfAnInhoudIsDecoded()

	/**
	 * A QueryExecute2Result dataset is read down to its rows.
	 *
	 * @return void
	 */
	public function testAQueryExecute2ResultIsReadAsItsDataset(): void {
		$response = $this->quietly(
			fn () => $this->call(
				answer: '<t:QueryExecute2Result><NewDataSet><QueryExecResult><naam>Jansen</naam></QueryExecResult></NewDataSet></t:QueryExecute2Result>',
				config: ['body' => '[{"text":"q"}]']
			)
		);

		$this->assertSame(['QueryExecute2Result' => ['naam' => 'Jansen']], json_decode((string)$response->getBody(), true));
	}//end testAQueryExecute2ResultIsReadAsItsDataset()

	/**
	 * A QueryExecute2Result without a dataset reads as an empty list.
	 *
	 * @return void
	 */
	public function testAQueryExecute2ResultWithoutADatasetIsEmpty(): void {
		$response = $this->quietly(
			fn () => $this->call(
				answer: '<t:QueryExecute2Result><Other>1</Other></t:QueryExecute2Result>',
				config: ['body' => '[{"text":"q"}]']
			)
		);

		$this->assertSame(['QueryExecute2Result' => []], json_decode((string)$response->getBody(), true));
	}//end testAQueryExecute2ResultWithoutADatasetIsEmpty()

	/**
	 * Binary FileBytes that cannot be JSON-encoded are base64-encoded in the answer.
	 *
	 * @return void
	 */
	public function testBinaryFileBytesAreBase64Encoded(): void {
		$binary = "\xFF\xFE\x00\x81";
		$response = $this->call(
			answer: '<t:FileBytes>' . base64_encode($binary) . '</t:FileBytes>',
			config: ['body' => '[{"text":"f"}]']
		);

		$this->assertSame(['FileBytes' => base64_encode($binary)], json_decode((string)$response->getBody(), true));
	}//end testBinaryFileBytesAreBase64Encoded()

	/**
	 * Run a function, swallowing the "Invalid Schema" warning the dataset self-validation always raises.
	 *
	 * @param callable $call The function.
	 *
	 * @return mixed
	 */
	private function quietly(callable $call): mixed {
		set_error_handler(static fn (int $errno, string $message): bool => str_contains($message, 'Invalid Schema'), E_WARNING);
		try {
			return $call();
		} finally {
			restore_error_handler();
		}
	}//end quietly()

	/**
	 * Call the Echo action against a mocked handler.
	 *
	 * @param string               $answer The EchoResponse content.
	 * @param array<string, mixed> $config Extra call config.
	 *
	 * @return Response
	 */
	private function call(string $answer, array $config): Response {
		$this->history = [];
		$wsdl = self::WSDL;
		$envelope = sprintf(self::ENVELOPE, $answer);
		$stack = HandlerStack::create(
			static function (RequestInterface $request) use ($envelope, $wsdl): PromiseInterface {
				if (str_ends_with((string)$request->getUri(), '?wsdl') === true) {
					return Create::promiseFor(new Response(200, ['Content-Type' => 'text/xml'], $wsdl));
				}

				return Create::promiseFor(new Response(200, ['Content-Type' => 'text/xml; charset=utf-8'], $envelope));
			}
		);
		$stack->push(Middleware::history($this->history));

		$source = new ObjectEntity();
		$source->setObject(
			[
				'location' => 'https://soap.example.test/location',
				'configuration' => ['wsdl' => 'https://soap.example.test/echo2?wsdl', 'soapVersion' => '1.1', 'permanentWsdl' => false],
			]
		);

		return (new SOAPService(cookieJar: new CookieJar()))->callSoapSource(
			source: $source,
			soapAction: 'Echo',
			config: array_merge(['handler' => $stack], $config)
		);
	}//end call()
}//end class

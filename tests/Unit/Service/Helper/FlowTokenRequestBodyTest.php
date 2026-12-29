<?php

/**
 * FlowToken reading a multipart body and an unreadable input stream.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Helper
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Helper;

use OCA\Integriq\Service\Helper\FlowToken;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Fixtures/FlowTokenBodyShadows.php';

/**
 * Tests for FlowToken's request body parsing.
 */
#[CoversClass(FlowToken::class)]
class FlowTokenRequestBodyTest extends TestCase {

	/**
	 * Clear the body stand-ins.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		unset($GLOBALS['flowTokenBodyShadow']);
		$_POST  = [];
		$_FILES = [];
		parent::tearDown();
	}//end tearDown()

	/**
	 * A request with the given content type and parameters.
	 *
	 * @param string $contentType The Content-Type header.
	 * @param array  $params      The request parameters.
	 * @param string $method      The request method.
	 *
	 * @return IRequest
	 */
	private function request(string $contentType, array $params, string $method = 'POST'): IRequest {
		$request = $this->createMock(originalClassName: IRequest::class);
		$request->method('getMethod')->willReturn($method);
		$request->method('getParams')->willReturn($params);
		$request->method('getHeader')->willReturnMap([['Content-Type', $contentType]]);
		return $request;
	}//end request()

	/**
	 * A multipart body merges its fields and each uploaded file's content into the parameters.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/flow-token-helper/spec.md#scenario-a-multipart-post-reads-the-fields-and-files-php-already-parsed
	 */
	public function testMultipartBodyMergesFieldsAndFileContents(): void {
		$upload = tempnam(sys_get_temp_dir(), 'ft');
		\file_put_contents($upload, 'file bytes');
		// On POST PHP has already parsed the body into $_POST and $_FILES.
		$_POST  = ['title' => 'Report', 'kind' => 'from-body'];
		$_FILES = [
			'attachment' => ['tmp_name' => $upload, 'name' => 'a.txt', 'error' => UPLOAD_ERR_OK],
			'failed'     => ['tmp_name' => '', 'name' => 'b.txt', 'error' => UPLOAD_ERR_NO_FILE],
			'group'      => ['tmp_name' => [$upload], 'name' => ['c.txt'], 'error' => [UPLOAD_ERR_OK]],
		];

		try {
			$token = new FlowToken(
				requestOriginal: $this->request(contentType: 'multipart/form-data; boundary=x', params: ['kind' => 'from-query', 'page' => '1']),
				path: '/api/upload'
			);
		} finally {
			unlink($upload);
		}

		$original = $token->getRequestOriginal();
		$this->assertSame(expected: 'POST', actual: $original['method']);
		$this->assertSame(expected: '/api/upload', actual: $original['path']);
		$this->assertSame(
			expected: ['kind' => 'from-body', 'page' => '1', 'title' => 'Report', 'attachment' => 'file bytes'],
			actual: $original['parameters']
		);
	}//end testMultipartBodyMergesFieldsAndFileContents()

	/**
	 * A multipart PUT body is read with request_parse_body() where PHP has it
	 * (8.4+); on PHP 8.3 it cannot be parsed and the request's own parameters
	 * stand, instead of a fatal call to an undefined function.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/flow-token-helper/spec.md#scenario-a-multipart-put-on-php-83-does-not-fatal
	 */
	public function testMultipartPutBodyNeedsRequestParseBody(): void {
		$GLOBALS['flowTokenBodyShadow'] = [
			'multipart' => [['title' => 'Put'], []],
		];

		$token = new FlowToken(
			requestOriginal: $this->request(contentType: 'multipart/form-data; boundary=x', params: ['page' => '2'], method: 'PUT')
		);

		$expected = ['page' => '2'];
		if (function_exists('request_parse_body') === true) {
			$expected['title'] = 'Put';
		}

		$this->assertSame(expected: 'PUT', actual: $token->getRequestOriginal()['method']);
		$this->assertSame(expected: $expected, actual: $token->getRequestOriginal()['parameters']);
	}//end testMultipartPutBodyNeedsRequestParseBody()

	/**
	 * An unreadable input stream counts as an empty body: the parameters stay the request's own.
	 *
	 * @return void
	 */
	public function testUnreadableInputStreamFallsBackToTheParameters(): void {
		$GLOBALS['flowTokenBodyShadow'] = ['inputFails' => true];

		$token = new FlowToken(requestOriginal: $this->request(contentType: 'application/json', params: ['q' => 'x']));

		$this->assertSame(expected: ['q' => 'x'], actual: $token->getRequestOriginal()['parameters']);
	}//end testUnreadableInputStreamFallsBackToTheParameters()

	/**
	 * A scalar JSON body cannot be merged into the parameters: they stay the request's own.
	 *
	 * @return void
	 */
	public function testScalarJsonBodyKeepsTheParameters(): void {
		foreach (['5', '"text"', 'true'] as $body) {
			$GLOBALS['flowTokenBodyShadow'] = ['input' => $body];

			$token = new FlowToken(requestOriginal: $this->request(contentType: 'application/json', params: ['q' => 'x']));

			$this->assertSame(expected: ['q' => 'x'], actual: $token->getRequestOriginal()['parameters'], message: $body);
		}
	}//end testScalarJsonBodyKeepsTheParameters()

	/**
	 * A JSON object body still becomes the parameters.
	 *
	 * @return void
	 */
	public function testJsonObjectBodyIsMergedIntoTheParameters(): void {
		$GLOBALS['flowTokenBodyShadow'] = ['input' => '{"title":"Report"}'];

		$token = new FlowToken(requestOriginal: $this->request(contentType: 'application/json', params: ['q' => 'x']));

		$this->assertSame(expected: ['q' => 'x', 'title' => 'Report'], actual: $token->getRequestOriginal()['parameters']);
	}//end testJsonObjectBodyIsMergedIntoTheParameters()

	/**
	 * A JSON or XML body is decoded to a structured array by its content type; a body that does not decode leaves the request's own parameters.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md#scenario-request-body-is-decoded-by-content-type
	 */
	public function testABodyIsDecodedByItsContentTypeOrFallsBackToTheParameters(): void {
		$GLOBALS['flowTokenBodyShadow'] = ['input' => '{"title":"Report","tags":["a","b"]}'];
		$json = new FlowToken(requestOriginal: $this->request(contentType: 'application/json', params: []));
		$this->assertSame(expected: ['title' => 'Report', 'tags' => ['a', 'b']], actual: $json->getRequestOriginal()['parameters']);

		$GLOBALS['flowTokenBodyShadow'] = ['input' => '<order><id>7</id><name>Soup</name></order>'];
		$xml = new FlowToken(requestOriginal: $this->request(contentType: 'application/xml', params: []));
		$this->assertSame(expected: ['id' => '7', 'name' => 'Soup'], actual: $xml->getRequestOriginal()['parameters']);

		$GLOBALS['flowTokenBodyShadow'] = ['input' => '<order><id>7</order>'];
		$broken = new FlowToken(requestOriginal: $this->request(contentType: 'application/xml', params: ['q' => 'x']));
		$this->assertSame(expected: ['q' => 'x'], actual: $broken->getRequestOriginal()['parameters']);
	}//end testABodyIsDecodedByItsContentTypeOrFallsBackToTheParameters()
}//end class

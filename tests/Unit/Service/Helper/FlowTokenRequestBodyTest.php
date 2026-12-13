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
		parent::tearDown();
	}//end tearDown()

	/**
	 * A request with the given content type and parameters.
	 *
	 * @param string $contentType The Content-Type header.
	 * @param array  $params      The request parameters.
	 *
	 * @return IRequest
	 */
	private function request(string $contentType, array $params): IRequest {
		$request = $this->createMock(IRequest::class);
		$request->method('getMethod')->willReturn('POST');
		$request->method('getParams')->willReturn($params);
		$request->method('getHeader')->willReturnMap([['Content-Type', $contentType]]);
		return $request;
	}//end request()

	/**
	 * A multipart body merges its fields and each uploaded file's content into the parameters.
	 *
	 * @return void
	 */
	public function testMultipartBodyMergesFieldsAndFileContents(): void {
		$upload = tempnam(sys_get_temp_dir(), 'ft');
		\file_put_contents($upload, 'file bytes');
		$GLOBALS['flowTokenBodyShadow'] = [
			'multipart' => [
				['title' => 'Report', 'kind' => 'from-body'],
				['attachment' => ['tmp_name' => $upload, 'name' => 'a.txt']],
			],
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
}//end class

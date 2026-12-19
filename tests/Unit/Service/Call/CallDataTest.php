<?php

/**
 * Unit tests for CallData: splitting, merging and template detection of per-call request data.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Call
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Call;

use OCA\Integriq\Service\Call\CallData;
use PHPUnit\Framework\TestCase;

/**
 * Per-call data wins over the source config; outside caller input loses to it.
 *
 * @spec openspec/specs/http-call-engine/spec.md
 */
class CallDataTest extends TestCase {

	public function testSeparateMovesOnlyRequestDataKeys(): void {
		$split = CallData::separate(['method' => 'POST', 'query' => ['a' => 1], 'headers' => ['X' => 'y'], 'json' => [], 'timeout' => 5]);
		$this->assertSame(['method' => 'POST', 'timeout' => 5], $split['config']);
		$this->assertSame(['query' => ['a' => 1], 'headers' => ['X' => 'y'], 'json' => []], $split['callData']);

	}//end testSeparateMovesOnlyRequestDataKeys()

	public function testSeparateWithoutRequestData(): void {
		$this->assertSame(['config' => ['method' => 'GET'], 'callData' => []], CallData::separate(['method' => 'GET']));

	}//end testSeparateWithoutRequestData()

	public function testTemplateKeysFindsNestedTwigPlaceholders(): void {
		$keys = CallData::templateKeys(
			[
				'query' => ['id' => '{{ object.id }}', 'fixed' => 'x'],
				'json' => ['deep' => ['name' => 'Hi {{ name }}', 'half' => '{{ open']],
				'body' => 'plain',
				'multipart' => [['contents' => '{{a}}']],
			]
		);
		$this->assertSame(['query.id', 'json.deep.name', 'multipart.0.contents'], $keys);

	}//end testTemplateKeysFindsNestedTwigPlaceholders()

	public function testMergeWithoutCallDataReturnsTheConfig(): void {
		$config = ['headers' => ['A' => '1']];
		$this->assertSame($config, CallData::merge($config, []));

	}//end testMergeWithoutCallDataReturnsTheConfig()

	public function testCallDataWinsKeyByKeyAndComesFirst(): void {
		$merged = CallData::merge(
			['method' => 'GET', 'query' => ['page' => 1, 'size' => 10], 'json' => ['a' => ['x' => 1, 'y' => 2]]],
			['query' => ['size' => 50], 'json' => ['a' => ['y' => 3]]]
		);
		$this->assertSame(['page' => 1, 'size' => 50], $merged['query']);
		$this->assertSame(['a' => ['x' => 1, 'y' => 3]], $merged['json']);
		$this->assertSame(['query', 'json', 'method'], array_keys($merged));

	}//end testCallDataWinsKeyByKeyAndComesFirst()

	public function testAScalarCallValueReplacesTheConfigValue(): void {
		$merged = CallData::merge(['form_params' => ['a' => 1]], ['form_params' => 'raw']);
		$this->assertSame('raw', $merged['form_params']);

	}//end testAScalarCallValueReplacesTheConfigValue()

	public function testCallHeadersWinCaseInsensitivelyWithoutDuplicates(): void {
		$merged = CallData::merge(
			['headers' => ['CONTENT-TYPE' => 'text/plain', 'X-Source' => 's']],
			['headers' => ['Content-Type' => 'application/json']]
		);
		$this->assertSame(['Content-Type' => 'application/json', 'X-Source' => 's'], $merged['headers']);

	}//end testCallHeadersWinCaseInsensitivelyWithoutDuplicates()

	public function testABodyOrMultipartReplacesAsAWholeUnlessNull(): void {
		$merged = CallData::merge(['body' => 'old', 'multipart' => [['name' => 'a']]], ['body' => 'new', 'multipart' => null]);
		$this->assertSame('new', $merged['body']);
		$this->assertSame([['name' => 'a']], $merged['multipart']);

	}//end testABodyOrMultipartReplacesAsAWholeUnlessNull()

	public function testCallerInputQueryAndHeadersLoseToTheSource(): void {
		$merged = CallData::mergeCallerInput(
			['query' => ['apikey' => 'source'], 'headers' => ['Authorization' => 'Bearer source']],
			['query' => ['apikey' => 'caller', 'q' => 'x'], 'headers' => ['AUTHORIZATION' => 'Bearer caller', 'X-Trace' => 't']]
		);
		$this->assertSame(['apikey' => 'source', 'q' => 'x'], $merged['query']);
		$this->assertSame(['X-Trace' => 't', 'Authorization' => 'Bearer source'], $merged['headers']);

	}//end testCallerInputQueryAndHeadersLoseToTheSource()

	public function testANonEmptyCallerPayloadIsThePayload(): void {
		$merged = CallData::mergeCallerInput(
			['json' => ['authored' => true], 'body' => 'authored'],
			['json' => ['from' => 'caller'], 'body' => '', 'form_params' => [], 'multipart' => null]
		);
		$this->assertSame(['from' => 'caller'], $merged['json']);
		$this->assertSame('authored', $merged['body']);
		$this->assertArrayNotHasKey('form_params', $merged);
		$this->assertArrayNotHasKey('multipart', $merged);

	}//end testANonEmptyCallerPayloadIsThePayload()

	public function testEmptyCallerInputChangesNothing(): void {
		$config = ['query' => ['a' => 1], 'headers' => ['A' => 'b']];
		$this->assertSame($config, CallData::mergeCallerInput($config, ['query' => [], 'headers' => 'not-an-array']));

	}//end testEmptyCallerInputChangesNothing()
}//end class

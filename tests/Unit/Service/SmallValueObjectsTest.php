<?php

/**
 * Unit tests for small request and result value objects: ZgwVersionRange, SignatureCheck, SimpleSchemaQuery, FlowGraph, ExchangeRecordCounts and RecipientSendScope.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Controller\SimpleSchemaQuery;
use OCA\Integriq\Controller\SimpleSchemaTarget;
use OCA\Integriq\Controller\ZgwVersionRange;
use OCA\Integriq\Outbound\Identity\RecipientSendScope;
use OCA\Integriq\Service\Exchange\ExchangeRecordCounts;
use OCA\Integriq\Service\FlowGraph;
use OCA\Integriq\Service\SignatureCheck;
use PHPUnit\Framework\TestCase;

/**
 * Construction, defaults and the little logic each one carries.
 */
class SmallValueObjectsTest extends TestCase {

	public function testZgwVersionRangeAnswersBothVersions(): void {
		$this->assertSame(
			['fromVersion' => '1.0.0', 'toVersion' => '1.5.0'],
			(new ZgwVersionRange(fromVersion: '1.0.0', toVersion: '1.5.0'))->asResponseFields()
		);

	}//end testZgwVersionRangeAnswersBothVersions()

	public function testSignatureCheckDefaultsToTheOpenConnectorSchemeWithoutTolerance(): void {
		$check = new SignatureCheck(rawBody: '{"a":1}', headerValue: 't=1,v1=abc');
		$this->assertSame('{"a":1}', $check->rawBody);
		$this->assertSame('t=1,v1=abc', $check->headerValue);
		$this->assertSame('openconnector', $check->scheme);
		$this->assertSame('', $check->secret);
		$this->assertSame(0, $check->tolerance);

	}//end testSignatureCheckDefaultsToTheOpenConnectorSchemeWithoutTolerance()

	public function testAQueryAddressesOneObjectOnlyWhenIdIsTheLastPathParameter(): void {
		$query = new SimpleSchemaQuery();
		$query->target = SimpleSchemaTarget::fromEndpoint(['targetId' => '1/2']);
		$this->assertFalse($query->addressesSingleObject());
		$query->pathParams = ['register' => 'r', 'id' => '42'];
		$this->assertTrue($query->addressesSingleObject());
		$query->pathParams = ['id' => '42', 'sub' => 'files'];
		$this->assertFalse($query->addressesSingleObject());
		$query->pathParams = ['register' => 'r', 'id' => 'same', 'other' => 'same'];
		$this->assertTrue($query->addressesSingleObject(), 'compares the value, so an equal last value counts');

	}//end testAQueryAddressesOneObjectOnlyWhenIdIsTheLastPathParameter()

	public function testAFlowGraphStartsEmpty(): void {
		$graph = new FlowGraph();
		$this->assertSame([], $graph->nodes);
		$this->assertSame([], $graph->edges);
		$this->assertNull($graph->previousId);
		$this->assertSame('', $graph->nextId);
		$this->assertNull($graph->feeds);

	}//end testAFlowGraphStartsEmpty()

	public function testExchangeCountsDeriveTheRejectedRecords(): void {
		$this->assertSame(
			['recordsProcessed' => 10, 'recordsAccepted' => 7, 'recordsRejected' => 3, 'runId' => '', 'artefactRef' => null],
			(new ExchangeRecordCounts(processed: 10, accepted: 7))->result()
		);

	}//end testExchangeCountsDeriveTheRejectedRecords()

	public function testARecipientScopeReadsCaseAndListReferences(): void {
		$scope = new RecipientSendScope(channel: 'email', recipient: ['caseRef' => 'Z-1', 'listRef' => 7]);
		$this->assertSame('email', $scope->channel);
		$this->assertSame('Z-1', $scope->caseRef);
		$this->assertSame('7', $scope->listRef);
		$empty = new RecipientSendScope(channel: 'sms', recipient: []);
		$this->assertSame('', $empty->caseRef);
		$this->assertSame('', $empty->listRef);

	}//end testARecipientScopeReadsCaseAndListReferences()
}//end class

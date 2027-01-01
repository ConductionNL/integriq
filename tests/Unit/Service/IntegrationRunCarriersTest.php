<?php

/**
 * The value carriers of the MCP batch approval, the LTI grade passback, the flow event step and the FSC call.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/endpoint-runtime/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Flow\EventEmission;
use OCA\Integriq\Mcp\BatchApproval;
use OCA\Integriq\Service\Adapter\Saas\DriveSearchQuery;
use OCA\Integriq\Service\AgentTools\AgentAdmission;
use OCA\Integriq\Service\CaseSystem\CaseOperation;
use OCA\Integriq\Service\DigitalPost\CertificateUpload;
use OCA\Integriq\Service\Fsc\FscCallRun;
use OCA\Integriq\Service\Integration\ContractListing;
use OCA\Integriq\Service\Lti\AgsScoreSubmission;
use OCA\Integriq\Service\Lti\AgsTokenRequest;
use PHPUnit\Framework\TestCase;

/**
 * Each carrier hands back what it was built with, and its optional parts start at their defaults.
 *
 * @covers \OCA\Integriq\Flow\EventEmission
 * @covers \OCA\Integriq\Mcp\BatchApproval
 * @covers \OCA\Integriq\Service\Adapter\Saas\DriveSearchQuery
 * @covers \OCA\Integriq\Service\AgentTools\AgentAdmission
 * @covers \OCA\Integriq\Service\CaseSystem\CaseOperation
 * @covers \OCA\Integriq\Service\DigitalPost\CertificateUpload
 * @covers \OCA\Integriq\Service\Fsc\FscCallRun
 * @covers \OCA\Integriq\Service\Integration\ContractListing
 * @covers \OCA\Integriq\Service\Lti\AgsScoreSubmission
 * @covers \OCA\Integriq\Service\Lti\AgsTokenRequest
 */
class IntegrationRunCarriersTest extends TestCase {
	/**
	 * A batch is in its first phase until it carries a proposal id.
	 *
	 * @return void
	 */
	public function testBatchApprovalIsFirstPhaseWithoutAProposalId(): void {
		$this->assertTrue(condition: (new BatchApproval(proposalId: null, approvalId: null))->isFirstPhase());
		$this->assertTrue(condition: (new BatchApproval(proposalId: '', approvalId: 'a-1'))->isFirstPhase());
		$this->assertFalse(condition: (new BatchApproval(proposalId: 'p-1', approvalId: null))->isFirstPhase());
	}

	/**
	 * An agent admission keeps the proposal, the approval and the record.
	 *
	 * @return void
	 */
	public function testAgentAdmissionKeepsItsParts(): void {
		$admission = new AgentAdmission(proposalId: 'p-1', approvalId: 'a-1', record: ['id' => 7]);

		$this->assertSame(expected: 'p-1', actual: $admission->proposalId);
		$this->assertSame(expected: 'a-1', actual: $admission->approvalId);
		$this->assertSame(expected: ['id' => 7], actual: $admission->record);
	}

	/**
	 * The LTI carriers keep their required parts and start with empty optional ones.
	 *
	 * @return void
	 */
	public function testLtiCarriersStartWithEmptyOptionalParts(): void {
		$score = new AgsScoreSubmission(accessToken: 'tok', deploymentUuid: 'dep-1');
		$token = new AgsTokenRequest(clientAssertion: 'jwt', requestedScope: 'score');

		$this->assertSame(expected: 'tok', actual: $score->accessToken);
		$this->assertSame(expected: 'dep-1', actual: $score->deploymentUuid);
		$this->assertSame(expected: '', actual: $score->lineItemId);
		$this->assertSame(expected: [], actual: $score->payload);
		$this->assertSame(expected: 'jwt', actual: $token->clientAssertion);
		$this->assertSame(expected: 'score', actual: $token->requestedScope);
		$this->assertNull(actual: $token->deploymentUuid);
	}

	/**
	 * A drive search keeps its terms, bounds, limit and region.
	 *
	 * @return void
	 */
	public function testDriveSearchQueryKeepsItsParts(): void {
		$query = new DriveSearchQuery(terms: 'budget', from: '2026-01-01', to: null, limit: 20, region: 'eu');

		$this->assertSame(expected: 'budget', actual: $query->terms);
		$this->assertSame(expected: '2026-01-01', actual: $query->from);
		$this->assertNull(actual: $query->to);
		$this->assertSame(expected: 20, actual: $query->limit);
		$this->assertSame(expected: 'eu', actual: $query->region);
	}

	/**
	 * A case operation, a certificate upload and a contract listing keep their parts.
	 *
	 * @return void
	 */
	public function testCaseCertificateAndContractCarriers(): void {
		$operation = new CaseOperation(name: 'createZaak', body: ['omschrijving' => 'x']);
		$upload    = new CertificateUpload(authentication: ['type' => 'mtls'], certificateRef: 'cert-1', warnings: ['expires soon']);
		$listing   = new ContractListing();

		$this->assertSame(expected: 'createZaak', actual: $operation->name);
		$this->assertSame(expected: ['omschrijving' => 'x'], actual: $operation->body);
		$this->assertSame(expected: ['type' => 'mtls'], actual: $upload->authentication);
		$this->assertSame(expected: 'cert-1', actual: $upload->certificateRef);
		$this->assertSame(expected: ['expires soon'], actual: $upload->warnings);
		$this->assertSame(expected: [], actual: $listing->synchronizationNames);
		$this->assertFalse(condition: $listing->writeBackConflict);
	}

	/**
	 * A flow event step starts with its default output key and no error handling.
	 *
	 * @return void
	 */
	public function testEventEmissionDefaults(): void {
		$emission = new EventEmission(config: ['event' => 'contract.signed']);

		$this->assertSame(expected: ['event' => 'contract.signed'], actual: $emission->config);
		$this->assertSame(expected: 'eventResult', actual: $emission->outputKey);
		$this->assertSame(expected: '', actual: $emission->stepId);
		$this->assertSame(expected: '', actual: $emission->onError);
		$this->assertNull(actual: $emission->item);
		$this->assertSame(expected: 0, actual: $emission->index);
		$this->assertSame(expected: [], actual: $emission->json);
	}

	/**
	 * An FSC call starts without mTLS and without options.
	 *
	 * @return void
	 */
	public function testFscCallRunDefaults(): void {
		$call = new FscCallRun(method: 'POST', url: 'https://fsc.example/api');

		$this->assertSame(expected: 'POST', actual: $call->method);
		$this->assertSame(expected: 'https://fsc.example/api', actual: $call->url);
		$this->assertFalse(condition: $call->useMtls);
		$this->assertSame(expected: [], actual: $call->authConfig);
		$this->assertSame(expected: [], actual: $call->requestOptions);
	}
}

<?php

/**
 * Unit tests for run and request state objects: FlowStep, TranslationRun, TransportRequest, ApprovalDecisionRun, CompositeFanoutWrites and MappingActionDispatch.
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

use OCA\Integriq\Rule\CompositeFanoutWrites;
use OCA\Integriq\Service\ApprovalDecisionRun;
use OCA\Integriq\Service\Call\TransportRequest;
use OCA\Integriq\Service\Event\MappingActionDispatch;
use OCA\Integriq\Service\FlowStep;
use OCA\Integriq\Service\LanguagePair;
use OCA\Integriq\Service\TranslationRun;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IUser;
use PHPUnit\Framework\TestCase;

/**
 * Accessors with their fallbacks, and defaults.
 */
class RunStateAccessorsTest extends TestCase {

	/**
	 * An object entity holding $data.
	 *
	 * @param array<string,mixed> $data The object data.
	 *
	 * @return ObjectEntity The entity.
	 */
	private static function entity(array $data): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setObject($data);
		return $entity;

	}//end entity()

	public function testAFlowStepReadsItsFieldsWithDefaults(): void {
		$step = new FlowStep(step: ['order' => '3', 'type' => 'map', 'config' => ['a' => 1], 'configRef' => '  ref-1 ']);
		$this->assertSame(3, $step->order());
		$this->assertSame('map', $step->type());
		$this->assertSame(['a' => 1], $step->config());
		$this->assertSame('ref-1', $step->configRef());
		$empty = new FlowStep(step: []);
		$this->assertSame(0, $empty->order());
		$this->assertSame('', $empty->type());
		$this->assertSame([], $empty->config());
		$this->assertSame('', $empty->configRef());

	}//end testAFlowStepReadsItsFieldsWithDefaults()

	public function testATranslationRunFallsBackToTheSlug(): void {
		$pair = new LanguagePair('nl', 'en');
		$named = new TranslationRun(source: self::entity(['slug' => 'deepl-eu', 'name' => 'DeepL', 'configuration' => ['translationProvider' => 'deepl']]), pair: $pair);
		$this->assertSame('deepl-eu', $named->slug());
		$this->assertSame('deepl', $named->provider());
		$this->assertSame('DeepL', $named->name());
		$bare = new TranslationRun(source: self::entity(['slug' => 'libre']), pair: $pair);
		$this->assertSame('libre', $bare->provider());
		$this->assertSame('libre', $bare->name());
		$this->assertSame($pair, $bare->pair);
		$this->assertSame('', (new TranslationRun(source: self::entity([]), pair: $pair))->slug());

	}//end testATranslationRunFallsBackToTheSlug()

	public function testTransportOptionsPutTheHeadersFirstAndKeepThem(): void {
		$request = new TransportRequest(authConfig: ['type' => 'oauth'], useMtls: true);
		$this->assertSame('POST', $request->method);
		$request->headers = ['Accept' => 'application/json'];
		$request->options = ['timeout' => 5, 'headers' => ['X-Override' => 'no']];
		$this->assertSame(['headers' => ['Accept' => 'application/json'], 'timeout' => 5], $request->guzzleOptions());
		$this->assertTrue($request->useMtls);
		$this->assertSame(['type' => 'oauth'], $request->authConfig);

	}//end testTransportOptionsPutTheHeadersFirstAndKeepThem()

	public function testAnApprovalDecisionRunReadsTheRequestDataAndDefaultsToSuccess(): void {
		$user = $this->createMock(IUser::class);
		$run = new ApprovalDecisionRun(approvalRequest: self::entity(['status' => 'pending']), user: $user);
		$this->assertSame(['status' => 'pending'], $run->data);
		$this->assertSame($user, $run->user);
		$this->assertNull($run->comment);
		$this->assertSame('success', $run->resumeResult);
		$this->assertSame(200, $run->statusCode);

	}//end testAnApprovalDecisionRunReadsTheRequestDataAndDefaultsToSuccess()

	public function testFanoutWritesAndMappingDispatchStartEmpty(): void {
		$writes = new CompositeFanoutWrites(body: ['a' => []], parentConfig: ['schema' => 'p']);
		$this->assertSame(['a' => []], $writes->body);
		$this->assertSame(['schema' => 'p'], $writes->parentConfig);
		$this->assertSame([], $writes->created);
		$this->assertSame([], $writes->childUuidsByBodyKey);
		$this->assertNull($writes->parentUuid);

		$message = new ObjectEntity();
		$dispatch = new MappingActionDispatch(message: $message, action: ['type' => 'mapping']);
		$this->assertSame($message, $dispatch->message);
		$this->assertSame(['type' => 'mapping'], $dispatch->action);
		$this->assertSame([], $dispatch->retryPolicy);
		$this->assertNull($dispatch->mapping);
		$this->assertSame(0, $dispatch->formId);
		$this->assertSame(0, $dispatch->submissionId);

	}//end testFanoutWritesAndMappingDispatchStartEmpty()
}//end class

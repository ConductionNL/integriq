<?php

/**
 * Unit tests for CompositeFanoutRule.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Rule
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Rule;

use Exception;
use OCA\Integriq\Rule\CompositeFanoutRule;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use OCA\Integriq\Tests\Support\LegacyObjectArgs;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

/**
 * Tests for the dialect-agnostic composite transactional fan-out rule.
 *
 * @spec openspec/changes/archive/2026-07-12-vng-klantinteracties-adapter/specs/rule-pipeline/spec.md#req-rule-006
 */
class CompositeFanoutRuleTest extends TestCase {

	/**
	 * Build a rule ObjectEntity carrying the given composite-fanout configuration.
	 *
	 * @param array $configuration The `configuration.compositeFanout` payload.
	 *
	 * @return ObjectEntity
	 */
	private function makeRule(array $configuration): ObjectEntity {
		$rule = new ObjectEntity();
		$rule->setObject(['name' => 'vng-maak-klantcontact-composite', 'configuration' => ['compositeFanout' => $configuration]]);
		return $rule;
	}//end makeRule()

	/**
	 * Build a created ObjectEntity stub with the given uuid and body.
	 *
	 * @param string $uuid The object uuid.
	 * @param array $body The object body.
	 *
	 * @return ObjectEntity
	 */
	private function makeObject(string $uuid, array $body): ObjectEntity {
		$object = new ObjectEntity();
		$object->setUuid($uuid);
		$object->setObject($body);
		return $object;
	}//end makeObject()

	/**
	 * A parent + one child body are both created atomically, and the response is the created parent.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#scenario-composite-fan-out-creates-all-children-atomically
	 *
	 * @return void
	 */
	public function testCreatesParentAndChildAtomically(): void {
		$orObjectService = $this->createMock(ORObjectService::class);
		$logger = $this->createMock(LoggerInterface::class);

		$parentObject = $this->makeObject('parent-uuid', ['onderwerp' => 'Vraag over afvalpas']);
		$childObject = $this->makeObject('child-uuid', ['rol' => 'klant', 'ticket' => 'parent-uuid']);

		$orObjectService->expects($this->exactly(2))
			->method('saveObject')
			->willReturnOnConsecutiveCalls($parentObject, $childObject);

		$rule = $this->makeRule(
			[
				'parent' => ['bodyKey' => 'klantcontact', 'register' => 'pipelinq', 'schema' => 'ticket'],
				'children' => [
					['bodyKey' => 'involvedParty', 'register' => 'pipelinq', 'schema' => 'contact', 'parentField' => 'ticket'],
				],
			]
		);

		$data = [
			'body' => [
				'klantcontact' => ['onderwerp' => 'Vraag over afvalpas'],
				'involvedParty' => ['rol' => 'klant'],
			],
		];

		$subject = new CompositeFanoutRule($orObjectService, $logger);
		$result = $subject->apply(rule: $rule, data: $data);

		$this->assertSame(['uuid' => 'parent-uuid', 'onderwerp' => 'Vraag over afvalpas'], $result['body']);
	}//end testCreatesParentAndChildAtomically()

	/**
	 * A child write failure rolls back every write made so far (parent included) and raises one error.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#scenario-any-child-failure-rolls-the-whole-composite-back
	 *
	 * @return void
	 */
	public function testChildFailureRollsBackWholeComposite(): void {
		$orObjectService = $this->createMock(ORObjectService::class);
		$logger = $this->createMock(LoggerInterface::class);

		$parentObject = $this->makeObject('parent-uuid', ['onderwerp' => 'x']);

		$orObjectService->expects($this->exactly(2))
			->method('saveObject')
			->willReturnOnConsecutiveCalls(
				$parentObject,
				$this->throwException(new Exception('validation failed'))
			);

		// Rollback must delete exactly the one object that was created (the parent).
		$orObjectService->expects($this->once())
			->method('deleteObject')
			->with(...LegacyObjectArgs::with(method: 'deleteObject', expected: [
					'uuid' => 'parent-uuid',
					'register' => 'pipelinq',
					'schema' => 'ticket',
				]))
			->willReturn(true);

		$rule = $this->makeRule(
			[
				'parent' => ['bodyKey' => 'klantcontact', 'register' => 'pipelinq', 'schema' => 'ticket'],
				'children' => [
					['bodyKey' => 'digitaalAdres', 'register' => 'pipelinq', 'schema' => 'contactPoint', 'parentField' => 'ticket'],
				],
			]
		);

		$data = [
			'body' => [
				'klantcontact' => ['onderwerp' => 'x'],
				'digitaalAdres' => ['adres' => 'not-a-valid-address'],
			],
		];

		$subject = new CompositeFanoutRule($orObjectService, $logger);

		$this->expectException(Exception::class);
		$this->expectExceptionMessageMatches('/rolled back/');
		$subject->apply(rule: $rule, data: $data);
	}//end testChildFailureRollsBackWholeComposite()

	/**
	 * A child can reference an already-written sibling child (parentRef) rather than the top-level parent.
	 *
	 * @return void
	 */
	public function testChildCanReferenceSiblingChildViaParentRef(): void {
		$orObjectService = $this->createMock(ORObjectService::class);
		$logger = $this->createMock(LoggerInterface::class);

		$parentObject = $this->makeObject('parent-uuid', []);
		$involvedPartyObject = $this->makeObject('betrokkene-uuid', []);
		$adresObject = $this->makeObject('adres-uuid', []);

		$captured = [];
		$orObjectService->method('saveObject')
			->willReturnCallback(
				function ($object, ObjectSaveOptions $options = new ObjectSaveOptions()) use (&$captured, $parentObject, $involvedPartyObject, $adresObject) {
					$register = $options->target->register;
					$schema = $options->target->schema;
					$captured[] = $object;
					return match (count($captured)) {
						1 => $parentObject,
						2 => $involvedPartyObject,
						default => $adresObject,
					};
				}
			);

		$rule = $this->makeRule(
			[
				'parent' => ['bodyKey' => 'klantcontact', 'register' => 'pipelinq', 'schema' => 'ticket'],
				'children' => [
					['bodyKey' => 'involvedParty', 'register' => 'pipelinq', 'schema' => 'contact', 'parentField' => 'ticket'],
					['bodyKey' => 'digitaalAdres', 'register' => 'pipelinq', 'schema' => 'contactPoint', 'parentField' => 'contact', 'parentRef' => 'involvedParty'],
				],
			]
		);

		$data = [
			'body' => [
				'klantcontact' => [],
				'involvedParty' => ['rol' => 'klant'],
				'digitaalAdres' => ['adres' => '0612345678'],
			],
		];

		$subject = new CompositeFanoutRule($orObjectService, $logger);
		$subject->apply(rule: $rule, data: $data);

		// The 3rd saveObject call (digitaalAdres) must carry the betrokkene's uuid, not the parent's.
		$this->assertSame('betrokkene-uuid', $captured[2]['contact']);
	}//end testChildCanReferenceSiblingChildViaParentRef()

	/**
	 * A missing required child raises an error and the parent write is rolled back.
	 *
	 * @return void
	 */
	public function testMissingRequiredChildRollsBackParent(): void {
		$orObjectService = $this->createMock(ORObjectService::class);
		$logger = $this->createMock(LoggerInterface::class);

		$parentObject = $this->makeObject('parent-uuid', []);
		$orObjectService->expects($this->once())->method('saveObject')->willReturn($parentObject);
		$orObjectService->expects($this->once())->method('deleteObject')->with(...LegacyObjectArgs::with(method: 'deleteObject', expected: [
				'uuid' => 'parent-uuid',
				'register' => 'pipelinq',
				'schema' => 'ticket',
			]))->willReturn(true);

		$rule = $this->makeRule(
			[
				'parent' => ['bodyKey' => 'klantcontact', 'register' => 'pipelinq', 'schema' => 'ticket'],
				'children' => [
					['bodyKey' => 'involvedParty', 'register' => 'pipelinq', 'schema' => 'contact', 'required' => true],
				],
			]
		);

		$data = ['body' => ['klantcontact' => []]];

		$subject = new CompositeFanoutRule($orObjectService, $logger);

		$this->expectException(Exception::class);
		$subject->apply(rule: $rule, data: $data);
	}//end testMissingRequiredChildRollsBackParent()

	/**
	 * A missing parent configuration throws before any write is attempted.
	 *
	 * @return void
	 */
	public function testMissingParentConfigurationThrows(): void {
		$orObjectService = $this->createMock(ORObjectService::class);
		$logger = $this->createMock(LoggerInterface::class);

		$orObjectService->expects($this->never())->method('saveObject');

		$rule = $this->makeRule([]);

		$subject = new CompositeFanoutRule($orObjectService, $logger);

		$this->expectException(Exception::class);
		$subject->apply(rule: $rule, data: ['body' => []]);
	}//end testMissingParentConfigurationThrows()

	/**
	 * Every fan-out outcome matches the golden file recorded before apply()
	 * was split: the writes in order, the uuids stamped into parent fields,
	 * the rollback deletes and the result or error.
	 *
	 * Regenerate with COMPOSITE_FANOUT_GOLDEN=1.
	 *
	 * @return void
	 */
	public function testEveryFanoutOutcomeMatchesTheGoldenFile(): void {
		$parent = ['bodyKey' => 'p', 'register' => 'reg', 'schema' => 'ticket'];
		$cases = [
			'no-parent' => [[], []],
			'parent-without-schema' => [['parent' => ['register' => 'reg']], []],
			'parent-whole-body' => [['parent' => ['register' => 'reg', 'schema' => 'ticket']], ['a' => 1]],
			'missing-parent-body-key' => [['parent' => $parent], ['other' => 1]],
			'child-register-defaults-to-parent' => [['parent' => $parent, 'children' => [['bodyKey' => 'c', 'schema' => 'contact', 'parentField' => 'ticket']]], ['p' => ['x' => 1], 'c' => ['y' => 2]]],
			'child-own-register-no-parent-field' => [['parent' => $parent, 'children' => [['bodyKey' => 'c', 'register' => 'other', 'schema' => 'contact']]], ['p' => [], 'c' => ['y' => 2]]],
			'optional-child-absent' => [['parent' => $parent, 'children' => [['bodyKey' => 'c', 'schema' => 'contact'], ['schema' => 'nokey']]], ['p' => []]],
			'required-child-absent' => [['parent' => $parent, 'children' => [['bodyKey' => 'c', 'schema' => 'contact', 'required' => true]]], ['p' => []]],
			'required-child-without-key' => [['parent' => $parent, 'children' => [['schema' => 'contact', 'required' => true]]], ['p' => []]],
			'sibling-parent-ref' => [['parent' => $parent, 'children' => [['bodyKey' => 'b', 'schema' => 'betrokkene', 'parentField' => 'ticket'], ['bodyKey' => 'd', 'schema' => 'adres', 'parentField' => 'owner', 'parentRef' => 'b']]], ['p' => [], 'b' => ['n' => 1], 'd' => ['m' => 2]]],
			'unresolved-parent-ref' => [['parent' => $parent, 'children' => [['bodyKey' => 'd', 'schema' => 'adres', 'parentField' => 'owner', 'parentRef' => 'b']]], ['p' => [], 'd' => ['m' => 2]]],
			'child-save-fails-rollback' => [['parent' => $parent, 'children' => [['bodyKey' => 'b', 'schema' => 'betrokkene'], ['bodyKey' => 'fail', 'schema' => 'boom']]], ['p' => [], 'b' => [], 'fail' => []]],
			'rollback-delete-fails' => [['parent' => $parent, 'children' => [['bodyKey' => 'fail', 'schema' => 'boom']]], ['p' => [], 'fail' => [], 'deletefails' => true]],
		];

		$actual = [];
		foreach ($cases as $name => [$configuration, $body]) {
			$calls = [];
			$counter = 0;
			$service = $this->createMock(ORObjectService::class);
			$service->method('saveObject')->willReturnCallback(
				function ($object, ObjectSaveOptions $options = new ObjectSaveOptions()) use (&$calls, &$counter): ObjectEntity {
					$register = $options->target->register;
					$schema = $options->target->schema;
					$calls[] = ['save', $object, $register, $schema];
					if ($schema === 'boom') {
						throw new Exception('write refused');
					}

					$counter++;
					return $this->makeObject('uuid-' . $counter, ['saved' => $schema]);
				}
			);
			$service->method('deleteObject')->willReturnCallback(
				function (...$args) use (&$calls, $body) {
					$args = LegacyObjectArgs::positional(method: 'deleteObject', args: $args);
					$calls[] = ['delete', $args];
					if (isset($body['deletefails']) === true) {
						throw new Exception('delete refused');
					}

					return true;
				}
			);
			$logger = $this->createMock(LoggerInterface::class);
			$logger->method('error')->willReturnCallback(
				function (string $message) use (&$calls) {
					$calls[] = ['log', $message];
				}
			);

			try {
				$outcome = ['result' => (new CompositeFanoutRule($service, $logger))->apply(rule: $this->makeRule($configuration), data: ['body' => $body, 'keep' => 'me'])];
			} catch (Exception $exception) {
				$outcome = ['throws' => $exception->getMessage(), 'previous' => ($exception->getPrevious() === null ? null : $exception->getPrevious()->getMessage())];
			}

			$actual[$name] = ['outcome' => $outcome, 'calls' => $calls];
		}//end foreach

		$golden = __DIR__ . '/../../fixtures/rule/composite-fanout.json';
		$encoded = json_encode($actual, (JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) . "\n";
		if (getenv('COMPOSITE_FANOUT_GOLDEN') === '1') {
			if (is_dir(dirname($golden)) === false) {
				mkdir(dirname($golden), 0777, true);
			}

			file_put_contents($golden, $encoded);
		}

		$this->assertSame(json_decode((string)file_get_contents($golden), true), json_decode($encoded, true));
	}//end testEveryFanoutOutcomeMatchesTheGoldenFile()
}//end class

<?php

/**
 * Unit tests for IBabsAgendaItemNode (`openconnector.ibabs-agenda-item`).
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Flow;

use OCA\Integriq\Flow\FlowNodeException;
use OCA\Integriq\Flow\FlowNodeSupport;
use OCA\Integriq\Flow\IBabsAgendaItemNode;
use OCA\Integriq\Service\IBabsConnectorServiceInterface;
use OCA\Integriq\Service\Security\RawSourceResolver;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\Flow\FlowNodeCall;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IL10N;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use UnexpectedValueException;

/**
 * The iBabs agenda item node places each item's document on an agenda (#1497).
 */
class IBabsAgendaItemNodeTest extends TestCase {

	/**
	 * The connector calls, as [documentId, meetingId].
	 *
	 * @var list<array{0: string, 1: string|null}>
	 */
	private array $calls = [];

	/**
	 * What the connector answers.
	 *
	 * @var array<string, mixed>
	 */
	private array $answer = ['success' => true, 'message' => 'Agendapunt created', 'agendapuntId' => 'ap-1'];

	/**
	 * A node whose OpenRegister finds the source `ibabs` and whose connector records its calls.
	 *
	 * @param ObjectEntity|null $source What OpenRegister answers for the source.
	 *
	 * @return IBabsAgendaItemNode
	 */
	private function node(?ObjectEntity $source=null): IBabsAgendaItemNode {
		$source ??= new ObjectEntity();
		$objects = $this->createMock(ObjectService::class);
		$objects->method('find')->willReturnCallback(
			function ($id, $options=null, $rbac=true) use ($source) {
				$this->assertFalse($rbac, 'sources are admin-only: the node reads its source as the engine');
				if ($id === 'unreadable') {
					throw new \RuntimeException('database down');
				}

				return ($id === 'ibabs') ? $source : null;
			}
		);

		$ibabs = $this->createMock(IBabsConnectorServiceInterface::class);
		$ibabs->method('createAgendaItem')->willReturnCallback(
			function (ObjectEntity $src, string $vergaderstukId, ?string $meetingId=null) {
				$this->calls[] = [$vergaderstukId, $meetingId];
				return $this->answer;
			}
		);

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnMap([
			[ObjectService::class, $objects],
			[IBabsConnectorServiceInterface::class, $ibabs],
		]);

		$raw = $this->createMock(RawSourceResolver::class);
		$raw->method('resolveRaw')->willReturnArgument(0);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $text, $parameters=[]) => (is_array($parameters) === true && $parameters !== []) ? vsprintf($text, $parameters) : $text
		);

		return new IBabsAgendaItemNode(
			container: $container,
			rawSources: $raw,
			l10n: $l10n,
			urlGenerator: $this->createMock(IURLGenerator::class),
			logger: $this->createMock(LoggerInterface::class)
		);
	}//end node()

	/**
	 * Each item's document goes on the agenda, and the result lands under the output key.
	 *
	 * @return void
	 */
	public function testEachItemsDocumentIsPlacedOnTheAgenda(): void {
		$out = $this->node()->execute(new FlowNodeCall(
			items: [
				['json' => ['vergaderstukId' => 'doc-1']],
				['json' => ['voorstel' => ['document' => 'doc-2'], 'meeting' => 'm-9']],
			],
			config: ['source' => 'ibabs', 'document' => '{{vergaderstukId}}{{voorstel.document}}', 'meeting' => '{{meeting}}'],
			context: []
		));

		$this->assertSame([['doc-1', null], ['doc-2', 'm-9']], $this->calls);
		$this->assertSame(['agendaItemId' => 'ap-1', 'message' => 'Agendapunt created'], $out[0]['json']['ibabsAgendaItem']);
		$this->assertSame(['item' => 1], $out[1]['pairedItem']);
	}//end testEachItemsDocumentIsPlacedOnTheAgenda()

	/**
	 * An iBabs refusal fails the step, or is carried on the item with onError continue.
	 *
	 * @return void
	 */
	public function testARefusalFailsTheStepUnlessOnErrorContinues(): void {
		$this->answer = ['success' => false, 'message' => 'No upcoming vergadering available', 'agendapuntId' => null];

		$out = $this->node()->execute(new FlowNodeCall(
			items: [['json' => ['vergaderstukId' => 'doc-1']]],
			config: ['source' => 'ibabs', 'onError' => 'continue'],
			context: []
		));
		$this->assertTrue($out[0]['json'][FlowNodeSupport::ERROR_KEY]['failed']);
		$this->assertArrayNotHasKey('ibabsAgendaItem', $out[0]['json']);

		$this->expectException(FlowNodeException::class);
		$this->expectExceptionMessageMatches('/No upcoming vergadering/');
		$this->node()->execute(new FlowNodeCall(items: [['json' => ['vergaderstukId' => 'doc-1']]], config: ['source' => 'ibabs'], context: []));
	}//end testARefusalFailsTheStepUnlessOnErrorContinues()

	/**
	 * An item without a document id is never sent to iBabs.
	 *
	 * @return void
	 */
	public function testAnItemWithoutADocumentIsNotSent(): void {
		$out = $this->node()->execute(new FlowNodeCall(items: [['json' => ['title' => 'x']]], config: ['source' => 'ibabs', 'onError' => 'continue'], context: []));

		$this->assertSame([], $this->calls);
		$this->assertTrue($out[0]['json'][FlowNodeSupport::ERROR_KEY]['failed']);
	}//end testAnItemWithoutADocumentIsNotSent()

	/**
	 * A config without a source is refused, an unknown source fails the step, and no items do nothing.
	 *
	 * @return void
	 */
	public function testSourceIsRequiredAndMustExist(): void {
		$this->assertSame([], $this->node()->execute(new FlowNodeCall(items: [], config: [], context: [])));

		try {
			$this->node()->validateConfig(config: []);
			$this->fail('a config without a source must be refused');
		} catch (UnexpectedValueException $expected) {
			$this->assertStringContainsString('iBabs source', $expected->getMessage());
		}

		$this->expectException(FlowNodeException::class);
		$this->node()->execute(new FlowNodeCall(items: [['json' => ['vergaderstukId' => 'd']]], config: ['source' => 'missing'], context: []));
	}//end testSourceIsRequiredAndMustExist()

	/**
	 * An empty output key is refused, and a source whose read throws fails the step like a missing one.
	 *
	 * @return void
	 */
	public function testAnEmptyOutputKeyIsRefusedAndAnUnreadableSourceFails(): void {
		try {
			$this->node()->validateConfig(config: ['source' => 'ibabs', 'output' => ' ']);
			$this->fail('an empty output key must be refused');
		} catch (UnexpectedValueException $expected) {
			$this->assertSame('The "output" field must name a non-empty item key.', $expected->getMessage());
		}

		$this->expectException(FlowNodeException::class);
		$this->node()->execute(new FlowNodeCall(items: [['json' => ['vergaderstukId' => 'd']]], config: ['source' => 'unreadable'], context: []));
	}//end testAnEmptyOutputKeyIsRefusedAndAnUnreadableSourceFails()
}//end class

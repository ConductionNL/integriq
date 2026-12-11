<?php

/**
 * Unit tests for DsoAdviesverzoekNode (`openconnector.dso-adviesverzoek`).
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

use OCA\Integriq\Flow\DsoAdviesverzoekNode;
use OCA\Integriq\Flow\FlowNodeException;
use OCA\Integriq\Flow\FlowNodeSupport;
use OCA\Integriq\Service\DSOSamenwerkingService;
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
 * The DSO-SWF adviesverzoek node sends one advice request per item (#1536).
 */
class DsoAdviesverzoekNodeTest extends TestCase {

	private const OIN = '00000001234567890000';

	/**
	 * The service calls, as their named arguments.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $calls = [];

	/**
	 * What the service answers.
	 *
	 * @var array<string, mixed>
	 */
	private array $answer = ['success' => true, 'adviesverzoekId' => 'avz-1', 'message' => 'verzonden'];

	/**
	 * A source object with the given data.
	 *
	 * @param array<string, mixed> $data The source data.
	 *
	 * @return ObjectEntity
	 */
	private function source(array $data): ObjectEntity {
		$source = new ObjectEntity();
		$source->setObject($data);
		return $source;
	}//end source()

	/**
	 * A node whose OpenRegister finds the source `dso` and whose service records its calls.
	 *
	 * @param ObjectEntity|null $source What OpenRegister answers for the source.
	 *
	 * @return DsoAdviesverzoekNode
	 */
	private function node(?ObjectEntity $source=null): DsoAdviesverzoekNode {
		$source ??= $this->source(['location' => 'https://swf.example.nl/api/', 'configuration' => ['cert' => "-----BEGIN CERTIFICATE-----\nX\n-----END CERTIFICATE-----"]]);
		$objects = $this->createMock(ObjectService::class);
		$objects->method('find')->willReturnCallback(
			function ($id, $options=null, $rbac=true) use ($source) {
				$this->assertFalse($rbac, 'sources are admin-only: the node reads its source as the engine');
				if ($id === 'broken') {
					throw new \RuntimeException('database gone');
				}

				return ($id === 'dso') ? $source : null;
			}
		);

		$dso = $this->createMock(DSOSamenwerkingService::class);
		$dso->method('sendAdviesverzoekWithCertificate')->willReturnCallback(
			function (array $case, string $partnerOin, string $term, string $dsoSwfUrl, ?string $certificate=null) {
				$this->calls[] = compact('case', 'partnerOin', 'term', 'dsoSwfUrl', 'certificate');
				return $this->answer;
			}
		);

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnMap([
			[ObjectService::class, $objects],
			[DSOSamenwerkingService::class, $dso],
		]);

		$raw = $this->createMock(RawSourceResolver::class);
		$raw->method('resolveRaw')->willReturnArgument(0);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $text, $parameters=[]) => (is_array($parameters) === true && $parameters !== []) ? vsprintf($text, $parameters) : $text
		);

		return new DsoAdviesverzoekNode(
			container: $container,
			rawSources: $raw,
			l10n: $l10n,
			urlGenerator: $this->createMock(IURLGenerator::class),
			logger: $this->createMock(LoggerInterface::class)
		);
	}//end node()

	/**
	 * The base config.
	 *
	 * @param array<string, mixed> $extra Extra keys.
	 *
	 * @return array<string, mixed>
	 */
	private function config(array $extra=[]): array {
		return array_merge(['source' => 'dso', 'partnerOin' => '{{partner}}', 'term' => '{{deadline}}'], $extra);
	}//end config()

	/**
	 * Each item's case goes to the source's address with the source's certificate.
	 *
	 * @return void
	 */
	public function testEachCaseIsSentThroughTheSource(): void {
		$out = $this->node()->execute(new FlowNodeCall(
			items: [['json' => ['zaak' => ['id' => 'z-1', 'documenten' => ['d1']], 'partner' => self::OIN, 'deadline' => '2027-01-15']]],
			config: $this->config(['case' => 'zaak']),
			context: []
		));

		$this->assertCount(1, $this->calls);
		$this->assertSame(['id' => 'z-1', 'documenten' => ['d1']], $this->calls[0]['case']);
		$this->assertSame(self::OIN, $this->calls[0]['partnerOin']);
		$this->assertSame('2027-01-15', $this->calls[0]['term']);
		$this->assertSame('https://swf.example.nl/api', $this->calls[0]['dsoSwfUrl']);
		$this->assertStringContainsString('BEGIN CERTIFICATE', (string)$this->calls[0]['certificate']);
		$this->assertSame(['adviesverzoekId' => 'avz-1', 'message' => 'verzonden'], $out[0]['json']['adviesverzoek']);
		$this->assertSame(['item' => 0], $out[0]['pairedItem']);
	}//end testEachCaseIsSentThroughTheSource()

	/**
	 * A bad OIN or date is never sent, and a refusal fails the step unless onError continues.
	 *
	 * @return void
	 */
	public function testBadInputAndRefusals(): void {
		$out = $this->node()->execute(new FlowNodeCall(
			items: [
				['json' => ['id' => 'z-1', 'partner' => '123', 'deadline' => '2027-01-15']],
				['json' => ['id' => 'z-2', 'partner' => self::OIN, 'deadline' => 'soon']],
			],
			config: $this->config(['onError' => 'continue']),
			context: []
		));
		$this->assertSame([], $this->calls);
		$this->assertTrue($out[0]['json'][FlowNodeSupport::ERROR_KEY]['failed']);
		$this->assertTrue($out[1]['json'][FlowNodeSupport::ERROR_KEY]['failed']);

		$this->answer = ['success' => false, 'adviesverzoekId' => 'avz-2', 'message' => 'DSO-SWF responded with HTTP 502'];
		$this->expectException(FlowNodeException::class);
		$this->expectExceptionMessageMatches('/HTTP 502/');
		$this->node()->execute(new FlowNodeCall(items: [['json' => ['id' => 'z-1', 'partner' => self::OIN, 'deadline' => '2027-01-15']]], config: $this->config(), context: []));
	}//end testBadInputAndRefusals()

	/**
	 * A source without an https address is refused before anything is sent.
	 *
	 * @return void
	 */
	public function testThePlainHttpSourceIsRefused(): void {
		$this->expectException(FlowNodeException::class);
		$this->expectExceptionMessageMatches('/https/');
		try {
			$this->node($this->source(['location' => 'http://169.254.169.254/']))->execute(new FlowNodeCall(
				items: [['json' => ['id' => 'z-1', 'partner' => self::OIN, 'deadline' => '2027-01-15']]],
				config: $this->config(),
				context: []
			));
		} finally {
			$this->assertSame([], $this->calls);
		}
	}//end testThePlainHttpSourceIsRefused()

	/**
	 * The config needs a source, an OIN and a term; an unknown source fails the step; no items do nothing.
	 *
	 * @return void
	 */
	public function testConfigIsValidated(): void {
		$this->assertSame([], $this->node()->execute(new FlowNodeCall(items: [], config: [], context: [])));

		foreach ([[], ['source' => 'dso'], ['source' => 'dso', 'partnerOin' => 'x']] as $config) {
			try {
				$this->node()->validateConfig(config: $config);
				$this->fail('an incomplete config must be refused');
			} catch (UnexpectedValueException $expected) {
				$this->assertNotSame('', $expected->getMessage());
			}
		}

		$this->expectException(FlowNodeException::class);
		$this->node()->execute(new FlowNodeCall(items: [['json' => ['id' => 'z']]], config: $this->config(['source' => 'missing']), context: []));
	}//end testConfigIsValidated()
	/**
	 * A complete config passes; an output key must be a usable, unreserved item key.
	 *
	 * @return void
	 */
	public function testTheOutputKeyIsValidated(): void {
		$this->node()->validateConfig(config: $this->config(['output' => 'advice']));

		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessageMatches('/output/');
		$this->node()->validateConfig(config: $this->config(['output' => '  ']));
	}//end testTheOutputKeyIsValidated()

	/**
	 * An item without anything at the case path is never sent and fails that item.
	 *
	 * @return void
	 */
	public function testAnItemWithoutACaseIsNotSent(): void {
		$out = $this->node()->execute(new FlowNodeCall(
			items: [['json' => ['partner' => self::OIN, 'deadline' => '2027-01-15']]],
			config: $this->config(['case' => 'zaak', 'onError' => 'continue']),
			context: []
		));

		$this->assertSame([], $this->calls);
		$this->assertTrue($out[0]['json'][FlowNodeSupport::ERROR_KEY]['failed']);
		$this->assertSame('The item has no case at "zaak".', $out[0]['json'][FlowNodeSupport::ERROR_KEY]['message']);
	}//end testAnItemWithoutACaseIsNotSent()

	/**
	 * A certificate stored as a list sends its first entry; a blank one sends none.
	 *
	 * @return void
	 */
	public function testTheCertificateIsReadFromAListAndBlankMeansNone(): void {
		$item = [['json' => ['id' => 'z-1', 'partner' => self::OIN, 'deadline' => '2027-01-15']]];
		$this->node($this->source(['location' => 'https://swf.example.nl', 'configuration' => ['cert' => ['PEM-ONE', 'PEM-TWO']]]))
			->execute(new FlowNodeCall(items: $item, config: $this->config(), context: []));
		$this->node($this->source(['location' => 'https://swf.example.nl', 'configuration' => ['cert' => '   ']]))
			->execute(new FlowNodeCall(items: $item, config: $this->config(), context: []));

		$this->assertSame('PEM-ONE', $this->calls[0]['certificate']);
		$this->assertNull($this->calls[1]['certificate']);
	}//end testTheCertificateIsReadFromAListAndBlankMeansNone()

	/**
	 * A source lookup that throws is reported as a missing source, not leaked.
	 *
	 * @return void
	 */
	public function testAFailingSourceLookupReadsAsNotFound(): void {
		$this->expectException(FlowNodeException::class);
		$this->expectExceptionMessage('The DSO-SWF source "broken" was not found.');
		$this->node()->execute(new FlowNodeCall(items: [['json' => ['id' => 'z']]], config: $this->config(['source' => 'broken']), context: []));
	}//end testAFailingSourceLookupReadsAsNotFound()
}//end class

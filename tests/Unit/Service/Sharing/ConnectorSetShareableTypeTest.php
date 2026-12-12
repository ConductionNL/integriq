<?php

/**
 * Tests for the connector set as an OpenRegister shareable configuration type.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Sharing
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/specs/configuration-export-import/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Sharing;

use InvalidArgumentException;
use OCA\Integriq\Service\ActionAuthServiceInterface;
use OCA\Integriq\Service\ConfigurationHandlers\EndpointHandler;
use OCA\Integriq\Service\ConfigurationHandlers\JobHandler;
use OCA\Integriq\Service\ConfigurationHandlers\MappingHandler;
use OCA\Integriq\Service\ConfigurationHandlers\RuleHandler;
use OCA\Integriq\Service\ConfigurationHandlers\SourceHandler;
use OCA\Integriq\Service\ConfigurationHandlers\SynchronizationHandler;
use OCA\Integriq\Service\ConfigurationImportPreviewServiceInterface;
use OCA\Integriq\Service\ConfigurationService;
use OCA\Integriq\Service\ConfigurationServiceInterface;
use OCA\Integriq\Service\Security\SensitiveFieldRegistry;
use OCA\Integriq\Service\Sharing\ConnectorSetShareableType;
use OCA\Integriq\Service\Sharing\ConnectorSetShareListener;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Service\Config\RegisterShareableConfigTypesEvent;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\EventDispatcher\Event;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;

/**
 * @spec openspec/changes/archive/2026-12-10-platform-connector-set-sharing/tasks.md#task-2-a-shareable-type-for-connector-sets-blocked-on-task-1
 */
class ConnectorSetShareableTypeTest extends TestCase {

	/**
	 * The configuration service mock.
	 *
	 * @var ConfigurationServiceInterface&MockObject
	 */
	private ConfigurationServiceInterface $configuration;

	/**
	 * The preview service mock.
	 *
	 * @var ConfigurationImportPreviewServiceInterface&MockObject
	 */
	private ConfigurationImportPreviewServiceInterface $preview;

	/**
	 * The action gate mock.
	 *
	 * @var ActionAuthServiceInterface&MockObject
	 */
	private ActionAuthServiceInterface $actionAuth;

	/**
	 * The session mock.
	 *
	 * @var IUserSession&MockObject
	 */
	private IUserSession $session;

	protected function setUp(): void {
		$this->configuration = $this->createMock(ConfigurationServiceInterface::class);
		$this->preview       = $this->createMock(ConfigurationImportPreviewServiceInterface::class);
		$this->actionAuth    = $this->createMock(ActionAuthServiceInterface::class);
		$this->session       = $this->createMock(IUserSession::class);
		$this->session->method('getUser')->willReturn($this->createMock(IUser::class));
	}//end setUp()

	private function type(?ConfigurationServiceInterface $configuration = null): ConnectorSetShareableType {
		return new ConnectorSetShareableType(
			($configuration ?? $this->configuration),
			$this->preview,
			$this->actionAuth,
			$this->session
		);
	}//end type()

	public function testTheTypeNamesItself(): void {
		$type = $this->type();

		$this->assertSame('integriq.connectorset', $type->getId());
		$this->assertSame('Connector set', $type->getDisplayName());
		$this->assertSame('integriq-connectorset', $type->getTopic());
	}//end testTheTypeNamesItself()

	public function testSerialiseIsTheExportDocumentWithTypeAndVersion(): void {
		$document = ['components' => ['sources' => ['a' => ['slug' => 'a']]]];
		$this->configuration->expects($this->once())->method('exportConfiguration')
			->with('cfg-1')->willReturn($document);
		$this->actionAuth->expects($this->once())->method('requireAction')
			->with($this->anything(), 'configuration.export');

		$bundle = $this->type()->serialise(['configuration' => 'cfg-1']);

		$this->assertSame(
			['type' => 'integriq.connectorset', 'version' => '1.0.0'] + $document,
			$bundle
		);
	}//end testSerialiseIsTheExportDocumentWithTypeAndVersion()

	public function testSerialiseWithoutAConfigurationIsRefused(): void {
		$this->configuration->expects($this->never())->method('exportConfiguration');

		$this->expectException(InvalidArgumentException::class);
		$this->type()->serialise([]);
	}//end testSerialiseWithoutAConfigurationIsRefused()

	/**
	 * REQ-CSHR-003: no secret value in the bundle, the credentialRef unresolved.
	 *
	 * Runs the real export pipeline, so the bundle carries exactly what a
	 * downloaded export carries.
	 *
	 * @return void
	 */
	public function testASharedSetCarriesNoSecretAndKeepsTheCredentialRef(): void {
		$store   = [
			'source' => [
				'src-1' => [
					'configurations' => ['cfg-1'],
					'slug' => 'keyed-api',
					'type' => 'api',
					'location' => 'https://keyed.invalid',
					'apikey' => 'sk-live-0123456789',
					'password' => 'hunter2-plain',
					'configuration' => ['headers.Authorization' => 'Bearer tok-abcdef-secret'],
				],
				'src-2' => [
					'configurations' => ['cfg-1'],
					'slug' => 'brokered-api',
					'type' => 'api',
					'location' => 'https://brokered.invalid',
					'configuration' => [
						'authentication' => [
							'credentialRef' => ['credentialId' => '550e8400-e29b-41d4-a716-446655440000'],
						],
					],
				],
			],
		];
		$objects = ObjectServiceMockBuilder::make($this);
		$objects->method('findAll')->willReturnCallback(
			function (array $config = []) use ($store): array {
				$schema  = (string)($config['filters']['schema'] ?? '');
				$results = [];
				foreach (($store[$schema] ?? []) as $uuid => $data) {
					$results[] = ObjectServiceMockBuilder::objectEntity($this, $data, (string)$uuid);
				}

				return ['results' => $results, 'total' => count($results)];
			}
		);
		$registry = new SensitiveFieldRegistry();
		$service  = new ConfigurationService(
			$objects,
			$this->createMock(RegisterMapper::class),
			$this->createMock(SchemaMapper::class),
			new EndpointHandler($objects, $registry),
			new SynchronizationHandler($objects, $registry),
			new MappingHandler($objects, $registry),
			new JobHandler($objects, $registry),
			new SourceHandler($objects, $registry),
			new RuleHandler($objects, $registry),
		);

		$encoded = (string)json_encode($this->type(configuration: $service)->serialise(['configuration' => 'cfg-1']));

		$this->assertStringNotContainsString('sk-live-0123456789', $encoded);
		$this->assertStringNotContainsString('hunter2-plain', $encoded);
		$this->assertStringNotContainsString('tok-abcdef-secret', $encoded);
		$this->assertStringContainsString('550e8400-e29b-41d4-a716-446655440000', $encoded);
		$this->assertStringContainsString('keyed-api', $encoded);
	}//end testASharedSetCarriesNoSecretAndKeepsTheCredentialRef()

	public function testADryRunBundleAnswersThePreviewAndWritesNothing(): void {
		$this->preview->expects($this->once())->method('preview')
			->with(['components' => ['sources' => []]])->willReturn(['creates' => 1]);
		$this->configuration->expects($this->never())->method('importConfiguration');

		$result = $this->type()->deserialise(
			['type' => 'integriq.connectorset', 'version' => '1.0.0', 'confirmed' => false, 'components' => ['sources' => []]]
		);

		$this->assertSame(['preview' => ['creates' => 1], 'installed' => []], $result);
	}//end testADryRunBundleAnswersThePreviewAndWritesNothing()

	/**
	 * A bundle as OpenRegister publishes and installs it: signed, with no
	 * `confirmed` flag. OpenRegister's install is the confirmation.
	 */
	public function testAPublishedBundleImportsTheDocumentWithoutTheEnvelope(): void {
		$this->actionAuth->expects($this->once())->method('requireAction')
			->with($this->anything(), 'configuration.import');
		$this->preview->expects($this->once())->method('preview')
			->with(['components' => ['sources' => []]])->willReturn(['creates' => 1]);
		$this->configuration->expects($this->once())->method('importConfiguration')
			->with(['components' => ['sources' => []]])->willReturn(['sources' => ['a' => 'x']]);

		$result = $this->type()->deserialise(
			[
				'type' => 'integriq.connectorset',
				'version' => '1.0.0',
				'components' => ['sources' => []],
				'provenance' => ['alg' => 'ed25519', 'publicKey' => 'pk', 'signature' => 'sig'],
			]
		);

		$this->assertSame(['preview' => ['creates' => 1], 'installed' => ['sources' => ['a' => 'x']]], $result);
	}//end testAPublishedBundleImportsTheDocumentWithoutTheEnvelope()

	public function testAConfirmedBundleImportsTheDocumentWithoutTheEnvelope(): void {
		$this->actionAuth->expects($this->once())->method('requireAction')
			->with($this->anything(), 'configuration.import');
		$this->preview->method('preview')->willReturn(['creates' => 1]);
		$this->configuration->expects($this->once())->method('importConfiguration')
			->with(['components' => ['sources' => []]])->willReturn(['sources' => ['a' => 'x']]);

		$result = $this->type()->deserialise(
			['type' => 'integriq.connectorset', 'version' => '1.0.0', 'confirmed' => true, 'components' => ['sources' => []]]
		);

		$this->assertSame(['preview' => ['creates' => 1], 'installed' => ['sources' => ['a' => 'x']]], $result);
	}//end testAConfirmedBundleImportsTheDocumentWithoutTheEnvelope()

	public function testAConfirmationThatIsNotTrueIsADryRun(): void {
		$this->configuration->expects($this->never())->method('importConfiguration');

		$result = $this->type()->deserialise(['confirmed' => 'yes', 'components' => []]);

		$this->assertSame([], $result['installed']);
	}//end testAConfirmationThatIsNotTrueIsADryRun()

	public function testABundleOfAnotherTypeIsRefused(): void {
		$this->preview->expects($this->never())->method('preview');

		$this->expectException(InvalidArgumentException::class);
		$this->type()->deserialise(['type' => 'openregister.flows', 'confirmed' => true]);
	}//end testABundleOfAnotherTypeIsRefused()

	public function testNobodySignedInIsRefused(): void {
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn(null);
		$type = new ConnectorSetShareableType($this->configuration, $this->preview, $this->actionAuth, $session);
		$this->configuration->expects($this->never())->method('importConfiguration');

		$this->expectException(RuntimeException::class);
		$type->deserialise(['confirmed' => true, 'components' => []]);
	}//end testNobodySignedInIsRefused()

	public function testTheActionGateRefusalStands(): void {
		$this->actionAuth->method('requireAction')->willThrowException(new OCSForbiddenException('no'));
		$this->configuration->expects($this->never())->method('exportConfiguration');

		$this->expectException(OCSForbiddenException::class);
		$this->type()->serialise(['configuration' => 'cfg-1']);
	}//end testTheActionGateRefusalStands()

	/**
	 * REQ-CSHR-001 and 002: the type has no way to open a connection of its own.
	 *
	 * @return void
	 */
	public function testTheTypeHoldsNoHttpClientOrCallService(): void {
		$constructor = (new ReflectionClass(ConnectorSetShareableType::class))->getConstructor();
		$this->assertNotNull($constructor);

		foreach ($constructor->getParameters() as $parameter) {
			$typeName = (string)$parameter->getType();
			$this->assertDoesNotMatchRegularExpression('/Http|Client|CallService|Guzzle|GitHub/i', $typeName);
		}

		$source = (string)file_get_contents(__DIR__ . '/../../../../lib/Service/Sharing/ConnectorSetShareableType.php');
		$this->assertDoesNotMatchRegularExpression('/github\.com|IClientService|CallService|Guzzle/i', $source);
	}//end testTheTypeHoldsNoHttpClientOrCallService()

	public function testTheListenerContributesTheType(): void {
		$type  = $this->type();
		$event = $this->createMock(RegisterShareableConfigTypesEvent::class);
		$event->expects($this->once())->method('registerType')->with($type);

		(new ConnectorSetShareListener($type))->handle($event);
	}//end testTheListenerContributesTheType()

	public function testTheListenerIgnoresOtherEvents(): void {
		(new ConnectorSetShareListener($this->type()))->handle(new Event());

		$this->addToAssertionCount(1);
	}//end testTheListenerIgnoresOtherEvents()
}//end class

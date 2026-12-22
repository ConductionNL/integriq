<?php

/**
 * Integriq CallService: a source's lifecycle settings never reach a call (REQ-SRL-001).
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\BrokeredCallService;
use OCA\Integriq\Service\Call\CallPreparation;
use OCA\Integriq\Service\Call\CallRequest;
use OCA\Integriq\Service\Call\SourceConfiguration;
use OCA\Integriq\Service\CallService;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

/**
 * A webhook secret or an app registration on a source is resolved by its own
 * reader; the call engine hydrates only the request part of the configuration,
 * so no lifecycle placeholder is sent to the broker and no secret reaches the
 * Guzzle options (regression from #4990, found by the WP7 Jira dry run).
 *
 * @spec openspec/changes/source-request-lifecycle-split/specs/http-call-engine/spec.md#requirement-only-a-sources-request-options-reach-a-call-req-srl-001
 */
class CallServiceLifecycleSettingsHydrationTest extends TestCase {

	/**
	 * A credential placeholder for a field.
	 *
	 * @param string $field The credential field.
	 *
	 * @return array The placeholder.
	 */
	private static function ref(string $field): array {
		return ['credentialRef' => ['credentialId' => 'uuid-'.$field, 'field' => $field]];
	}//end ref()

	/**
	 * A CallService with only the broker set.
	 *
	 * @param BrokeredCallService $broker The broker.
	 *
	 * @return CallService The service.
	 */
	private function service(BrokeredCallService $broker): CallService {
		$service  = (new ReflectionClass(CallService::class))->newInstanceWithoutConstructor();
		$property = new ReflectionProperty(CallService::class, 'brokeredCallService');
		$property->setAccessible(true);
		$property->setValue($service, $broker);

		return $service;
	}//end service()

	/**
	 * A broker that sees a placeholder anywhere in a config and records what it hydrates.
	 *
	 * @param array $seen Every config handed to hydrateInjectableConfiguration, by reference.
	 *
	 * @return BrokeredCallService The broker.
	 */
	private function recordingBroker(array &$seen): BrokeredCallService {
		$broker = $this->createMock(BrokeredCallService::class);
		$broker->method('hasInjectableConfiguration')->willReturnCallback(
			static fn (array $config): bool => str_contains((string) json_encode($config), 'credentialRef')
		);
		$broker->method('hydrateInjectableConfiguration')->willReturnCallback(
			static function (array $config) use (&$seen): array {
				$seen[] = $config;
				array_walk_recursive(
					$config,
					static function (mixed &$value, string|int $key): void {
						if ($key === 'field') {
							$value = 'resolved';
						}
					}
				);

				return $config;
			}
		);

		return $broker;
	}//end recordingBroker()

	/**
	 * Run hydrateReadableConfiguration for a source configuration.
	 *
	 * @param BrokeredCallService $broker        The broker.
	 * @param array               $configuration The source's configuration.
	 *
	 * @return CallPreparation The prepared call.
	 */
	private function hydrate(BrokeredCallService $broker, array $configuration): CallPreparation {
		$source = new ObjectEntity();
		$source->setObject(['location' => 'https://tracker.example.org', 'configuration' => $configuration]);

		$run             = new CallPreparation(source: $source, request: new CallRequest());
		$run->sourceData = $source->getObject();
		$run->config     = ['headers' => []];

		$method = new ReflectionMethod(CallService::class, 'hydrateReadableConfiguration');
		$method->setAccessible(true);
		$this->assertFalse($method->invoke($this->service(broker: $broker), $run));

		return $run;
	}//end hydrate()

	/**
	 * Only the request part is hydrated; the webhook secret and the registration stay placeholders.
	 *
	 * @return void
	 */
	public function testOnlyTheRequestPartIsHydrated(): void {
		$seen          = [];
		$configuration = [
			'headers'      => ['Authorization' => self::ref(field: 'token')],
			'request'      => ['query' => ['scope' => self::ref(field: 'scope')]],
			'webhook'      => ['secret' => self::ref(field: 'webhookSecret')],
			'registration' => ['clientSecret' => self::ref(field: 'clientSecret')],
		];

		$run = $this->hydrate(broker: $this->recordingBroker(seen: $seen), configuration: $configuration);

		// First the source's request part, then the merged call config.
		$this->assertSame(['headers', 'request'], array_keys($seen[0]));
		$this->assertSame(['headers' => []], $seen[1]);
		$this->assertStringNotContainsString('webhookSecret', (string) json_encode($seen));
		$this->assertStringNotContainsString('clientSecret', (string) json_encode($seen));

		$stored = $run->sourceData['configuration'];
		$this->assertSame('resolved', $stored['headers']['Authorization']['credentialRef']['field']);
		$this->assertSame(self::ref(field: 'webhookSecret'), $stored['webhook']['secret']);
		$this->assertSame(self::ref(field: 'clientSecret'), $stored['registration']['clientSecret']);
	}//end testOnlyTheRequestPartIsHydrated()

	/**
	 * No lifecycle key and no secret reaches the options a call is built from.
	 *
	 * @return void
	 */
	public function testNoLifecycleKeyReachesTheGuzzleOptions(): void {
		$seen = [];
		$run  = $this->hydrate(
			broker: $this->recordingBroker(seen: $seen),
			configuration: [
				'headers'      => ['Authorization' => self::ref(field: 'token')],
				'webhook'      => ['secret' => self::ref(field: 'webhookSecret')],
				'registration' => ['clientSecret' => self::ref(field: 'clientSecret')],
			]
		);

		$options = (new SourceConfiguration())->requestOptions(configuration: $run->sourceData['configuration']);

		$this->assertSame(['headers'], array_keys($options));
		$this->assertStringNotContainsString('webhookSecret', (string) json_encode($options));
		$this->assertStringNotContainsString('clientSecret', (string) json_encode($options));
	}//end testNoLifecycleKeyReachesTheGuzzleOptions()

	/**
	 * A source whose only placeholders are lifecycle settings asks the broker for nothing.
	 *
	 * @return void
	 */
	public function testLifecyclePlaceholdersAloneHydrateNothing(): void {
		$broker = $this->createMock(BrokeredCallService::class);
		$broker->method('hasInjectableConfiguration')->willReturnCallback(
			static fn (array $config): bool => str_contains((string) json_encode($config), 'credentialRef')
		);
		$broker->expects($this->never())->method('hydrateInjectableConfiguration');

		$configuration = [
			'headers' => ['Accept' => 'application/json'],
			'webhook' => ['secret' => self::ref(field: 'webhookSecret')],
		];
		$run           = $this->hydrate(broker: $broker, configuration: $configuration);

		$this->assertSame($configuration, $run->sourceData['configuration']);
	}//end testLifecyclePlaceholdersAloneHydrateNothing()
}//end class

<?php

/**
 * CallServiceTail2Test
 *
 * A soap source is answered in-process by the SOAP service, never sent over
 * plain HTTP: a soap source without a WSDL fails with the SOAP service's own
 * refusal.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/http-call-engine/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Outbound\Call\BodyCapturePolicy;
use OCA\Integriq\Service\AuthenticationService;
use OCA\Integriq\Service\BrokeredCallService;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\Security\SensitiveFieldRegistry;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Twig\Loader\ArrayLoader;

/**
 * Covers CallService's in-process soap branch.
 */
#[CoversClass(\OCA\Integriq\Service\CallService::class)]
class CallServiceTail2Test extends TestCase {

	/**
	 * The real CallService over a mock object store.
	 *
	 * @return CallService
	 */
	private function callService(): CallService {
		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('saveObject')->willReturnCallback(
			static function ($object = []) {
				$entity = new ObjectEntity();
				$entity->setObject(is_array($object) === true ? $object : []);

				return $entity;
			}
		);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('hasKey')->willReturn(false);
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);

		return new CallService(
			$objectService,
			new ArrayLoader([]),
			$this->createMock(AuthenticationService::class),
			$appConfig,
			$this->createMock(LoggerInterface::class),
			$brokered,
			new SensitiveFieldRegistry(),
			new BodyCapturePolicy(appConfig: $appConfig),
		);
	}//end callService()

	/**
	 * A soap source goes to the SOAP service: with no WSDL configured, the
	 * SOAP service's "No wsdl provided" refusal surfaces, proving no HTTP
	 * request was attempted against the (unresolvable) location.
	 *
	 * @return void
	 */
	public function testASoapSourceIsHandedToTheSoapService(): void {
		$source = new ObjectEntity();
		$source->setUuid('eeeeeeee-0000-4000-8000-000000000002');
		$source->setObject(
			[
				'name' => 'StUF soap source',
				'type' => 'soap',
				'location' => 'https://soap.invalid/service',
				'isEnabled' => true,
				'configuration' => [],
			]
		);

		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('No wsdl provided');

		$this->callService()->call(source: $source, endpoint: 'urn:QueryExecute', method: 'POST', config: ['body' => '{}']);
	}//end testASoapSourceIsHandedToTheSoapService()
}//end class

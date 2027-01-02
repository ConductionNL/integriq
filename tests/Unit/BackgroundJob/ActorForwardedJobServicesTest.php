<?php

/**
 * ActorForwardedJobServices names the parent arguments per OpenRegister version.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\BackgroundJob
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\BackgroundJob;

use OCA\Integriq\BackgroundJob\ActorForwardedJobServices;
use OCA\OpenRegister\BackgroundJob\Support\ActorForwardingServices;
use OCA\OpenRegister\Service\OrganisationService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Both constructor shapes of OpenRegister's ActorForwardedJob.
 *
 * @spec openspec/specs/job-scheduling/spec.md#requirement-work-deferred-off-a-request-runs-on-the-cron-worker-with-its-dispatch-time-context-req-007
 */
class ActorForwardedJobServicesTest extends TestCase {

	/**
	 * The four services, keyed by their argument names.
	 *
	 * @return array<string, object>
	 */
	private function services(): array {
		return [
			'userSession'  => $this->createMock(IUserSession::class),
			'userManager'  => $this->createMock(IUserManager::class),
			'organisation' => $this->createMock(OrganisationService::class),
			'logger'       => $this->createMock(LoggerInterface::class),
		];
	}//end services()

	/**
	 * Where the bundle exists (OpenRegister 2.2.0-beta.17 and later), the services travel in it.
	 *
	 * @return void
	 */
	public function testTheServicesTravelInTheBundleWhereItExists(): void {
		$time     = $this->createMock(ITimeFactory::class);
		$services = $this->services();

		$arguments = (new ActorForwardedJobServices(...$services))->parentArguments(time: $time);

		$this->assertSame(['time', 'actor'], array_keys($arguments));
		$this->assertSame($time, $arguments['time']);
		$this->assertInstanceOf(ActorForwardingServices::class, $arguments['actor']);
		$this->assertSame($services['userSession'], $arguments['actor']->userSession);
		$this->assertSame($services['userManager'], $arguments['actor']->userManager);
		$this->assertSame($services['organisation'], $arguments['actor']->organisation);
		$this->assertSame($services['logger'], $arguments['actor']->logger);
		$this->assertNull($arguments['actor']->entryStore);
	}//end testTheServicesTravelInTheBundleWhereItExists()

	/**
	 * Where the job takes separate services (OpenRegister 2.2.0-beta.13 to beta.16,
	 * which already ship the bundle class), each service is its own named argument.
	 *
	 * @return void
	 */
	public function testEachServiceIsANamedArgumentWhereTheJobTakesThemSeparately(): void {
		$time     = $this->createMock(ITimeFactory::class);
		$services = $this->services();
		// The constructor signature of ActorForwardedJob in OpenRegister 2.2.0-beta.13.
		$beta13 = new class {
			public array $received = [];

			public function __construct(
				?ITimeFactory $time = null,
				?IUserSession $userSession = null,
				?IUserManager $userManager = null,
				?OrganisationService $organisation = null,
				?LoggerInterface $logger = null,
				?object $entryStore = null,
			) {
				$this->received = [$time, $userSession, $userManager, $organisation, $logger, $entryStore];
			}
		};

		$arguments = (new ActorForwardedJobServices(...$services, jobClass: $beta13::class))->parentArguments(time: $time);

		$this->assertSame(['time' => $time] + $services, $arguments);
		$this->assertSame([$time, ...array_values($services), null], (new ($beta13::class)(...$arguments))->received);
	}//end testEachServiceIsANamedArgumentWhereTheJobTakesThemSeparately()
}//end class

<?php

/**
 * Integriq — the services OpenRegister's ActorForwardedJob runs with.
 *
 * @category Cron
 * @package  OCA\Integriq\BackgroundJob
 *
 * @author    Conduction <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://github.com/ConductionNL/integriq
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\BackgroundJob;

use OCA\OpenRegister\Service\OrganisationService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUserManager;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use ReflectionMethod;

/**
 * Hands OpenRegister's ActorForwardedJob its services in the shape the installed version takes.
 *
 * OpenRegister 2.2.0-beta.17 and later take the session, user manager,
 * organisation resolver and logger as one ActorForwardingServices bundle
 * (`time`, `actor`); earlier versions take them as separate named arguments.
 * The bundle class already ships in versions whose job does not take it yet,
 * so the job's own constructor decides. A subclass spreads
 * {@see parentArguments()} into `parent::__construct()`.
 *
 * @spec openspec/specs/job-scheduling/spec.md#requirement-work-deferred-off-a-request-runs-on-the-cron-worker-with-its-dispatch-time-context-req-007
 */
final class ActorForwardedJobServices {

	/**
	 * The job class whose constructor is read.
	 *
	 * @var string
	 */
	public const JOB = 'OCA\\OpenRegister\\BackgroundJob\\ActorForwardedJob';

	/**
	 * The bundle class the job takes from OpenRegister 2.2.0-beta.17 on.
	 *
	 * @var string
	 */
	public const BUNDLE = 'OCA\\OpenRegister\\BackgroundJob\\Support\\ActorForwardingServices';

	/**
	 * Constructor.
	 *
	 * @param IUserSession        $userSession  Session used to re-establish the acting user.
	 * @param IUserManager        $userManager  Resolver for the captured user id.
	 * @param OrganisationService $organisation Active-organisation resolver (drift logging).
	 * @param LoggerInterface     $logger       The logger.
	 * @param string              $jobClass     The job class whose constructor is read.
	 *
	 * @spec openspec/specs/job-scheduling/spec.md#requirement-work-deferred-off-a-request-runs-on-the-cron-worker-with-its-dispatch-time-context-req-007
	 */
	public function __construct(
		private readonly IUserSession $userSession,
		private readonly IUserManager $userManager,
		private readonly OrganisationService $organisation,
		private readonly LoggerInterface $logger,
		private readonly string $jobClass=self::JOB,
	) {
	}//end __construct()

	/**
	 * The named arguments for ActorForwardedJob's constructor.
	 *
	 * @param ITimeFactory $time The time factory.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/specs/job-scheduling/spec.md#requirement-work-deferred-off-a-request-runs-on-the-cron-worker-with-its-dispatch-time-context-req-007
	 */
	public function parentArguments(ITimeFactory $time): array {
		$services = [
			'userSession'  => $this->userSession,
			'userManager'  => $this->userManager,
			'organisation' => $this->organisation,
			'logger'       => $this->logger,
		];
		if ($this->takesBundle() === false) {
			return ['time' => $time] + $services;
		}

		$bundle = self::BUNDLE;
		return ['time' => $time, 'actor' => new $bundle(...$services)];
	}//end parentArguments()

	/**
	 * Whether the job's constructor takes the services as one `actor` bundle.
	 *
	 * @return bool
	 */
	private function takesBundle(): bool {
		$constructor = new ReflectionMethod($this->jobClass, '__construct');
		foreach ($constructor->getParameters() as $parameter) {
			if ($parameter->getName() === 'actor') {
				return true;
			}
		}

		return false;
	}//end takesBundle()
}//end class

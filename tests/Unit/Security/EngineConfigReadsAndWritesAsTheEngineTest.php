<?php

/**
 * Engine code reads and writes the locked engine-config schemas as the engine.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Security
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/action-authorization/spec.md#requirement-configuration-objects-are-written-by-administrators-unless-delegated-req-arc-005
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Security;

use OCA\Integriq\Command\DedupeContracts;
use OCA\Integriq\Controller\EventsController;
use OCA\Integriq\Flow\SelfUrlHalNode;
use OCA\Integriq\Repair\MigrateStoredJobClasses;
use OCA\Integriq\Service\EnvironmentService;
use OCA\Integriq\Service\EventService;
use OCA\Integriq\Service\FeedDeclarationService;
use OCA\Integriq\Service\JobService;
use OCA\Integriq\Service\Lti\LtiCustomParameterReader;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\NotificatiesSubscriberService;
use OCA\Integriq\Service\Synchronization\RunPrerequisiteGuard;
use OCA\Integriq\Service\SynchronizationContractService;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Service\Zgw\ZgwNotificationPullListener;
use OCA\Integriq\Service\Zgw\ZgwSetInstaller;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * 99-engine-config-lockdown.json makes every write to the engine-config
 * schemas admin-only and their read signed-in only. These methods run without
 * a user (cron, a public endpoint, the ZGW and LTI callbacks, occ, a repair
 * step), or write after a controller or ActionAuth gate let a non-admin
 * through. Each OpenRegister call in them must pass `_rbac: false`, or the
 * lockdown would stop the engine instead of the generic object API.
 *
 * @spec openspec/specs/action-authorization/spec.md#requirement-configuration-objects-are-written-by-administrators-unless-delegated-req-arc-005
 */
final class EngineConfigReadsAndWritesAsTheEngineTest extends TestCase {

	/**
	 * Every engine path, with the OpenRegister call it makes.
	 *
	 * @return array<string, array{class-string, string, string}>
	 */
	public static function enginePaths(): array {
		return [
			'flow node finds its endpoint' => [SelfUrlHalNode::class, 'resolveEndpoint', 'find'],
			'feed sync saves an endpoint' => [FeedDeclarationService::class, 'upsert', 'saveObject'],
			'feed sync deletes an endpoint' => [FeedDeclarationService::class, 'deleteUnserved', 'deleteObject'],
			'environment is created behind its action' => [EnvironmentService::class, 'create', 'saveObject'],
			'subscription is created behind its action' => [EventsController::class, 'subscribe', 'saveObject'],
			'subscription is updated behind its action' => [EventsController::class, 'updateSubscription', 'saveObject'],
			'subscription is deleted behind its action' => [EventsController::class, 'unsubscribe', 'deleteObject'],
			'signing secret is generated' => [EventsController::class, 'generateSigningSecret', 'saveObject'],
			'signing secret is rotated' => [EventsController::class, 'rotateSigningSecret', 'saveObject'],
			'event dispatch finds its synchronization or job' => [EventService::class, 'findActionTarget', 'find'],
			'repair lists the stored jobs' => [MigrateStoredJobClasses::class, 'jobPage', 'findAll'],
			'repair rewrites a stored job' => [MigrateStoredJobClasses::class, 'migrateOne', 'saveObject'],
			'cron lists the jobs' => [JobService::class, 'run', 'findAll'],
			'a job is scheduled' => [JobService::class, 'scheduleJob', 'saveObject'],
			'a mapping is found' => [MappingService::class, 'getMapping', 'find'],
			'the mappings are listed' => [MappingService::class, 'getMappings', 'findAll'],
			'a run checks its mapping' => [RunPrerequisiteGuard::class, 'mappingValues', 'find'],
			'a synchronization is found' => [SynchronizationService::class, 'findSynchronizationObject', 'find'],
			'synchronizations are listed for an object event' => [SynchronizationService::class, 'findAllSynchronizationObjects', 'findAll'],
			'a synchronization is saved' => [SynchronizationService::class, 'persistSynchronization', 'saveObject'],
			'contracts are listed without the contract service' => [SynchronizationService::class, 'findAllContractObjects', 'findAll'],
			'a contract is found without the contract service' => [SynchronizationService::class, 'findContractObject', 'find'],
			'a contract is saved' => [SynchronizationService::class, 'persistContract', 'saveObject'],
			'a contract is created' => [SynchronizationService::class, 'createContractFromArray', 'saveObject'],
			'a contract is updated' => [SynchronizationService::class, 'updateContractFromArray', 'saveObject'],
			'the source-target mapping is found' => [SynchronizationService::class, 'findSourceTargetMapping', 'find'],
			'contract service finds a contract' => [SynchronizationContractService::class, 'findObject', 'find'],
			'contract service lists contracts' => [SynchronizationContractService::class, 'findAllObjects', 'findAll'],
			'contract service saves a contract' => [SynchronizationContractService::class, 'persist', 'saveObject'],
			'contract service saves a batch' => [SynchronizationContractService::class, 'persistBulk', 'saveObjects'],
			'contract service creates a contract' => [SynchronizationContractService::class, 'createFromArray', 'saveObject'],
			'contract service updates a contract' => [SynchronizationContractService::class, 'updateFromArray', 'saveObject'],
			'abonnement is created behind its action' => [NotificatiesSubscriberService::class, 'persistPendingAbonnement', 'saveObject'],
			'abonnement is saved behind its action' => [NotificatiesSubscriberService::class, 'persistAbonnement', 'saveObject'],
			'occ lists synchronizations to dedupe' => [DedupeContracts::class, 'synchronizationIds', 'findAll'],
			'LTI launch reads its synchronization' => [LtiCustomParameterReader::class, 'declaredParameter', 'find'],
			'ZGW notification finds its pull synchronization' => [ZgwNotificationPullListener::class, 'handle', 'find'],
			'ZGW set install saves its synchronizations' => [ZgwSetInstaller::class, 'install', 'saveObject'],
		];
	}//end enginePaths()

	/**
	 * Each OpenRegister call in the method passes `_rbac: false`.
	 *
	 * @param class-string $class  The class.
	 * @param string       $method The engine method.
	 * @param string       $call   The ObjectService method it calls.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/action-authorization/spec.md#requirement-configuration-objects-are-written-by-administrators-unless-delegated-req-arc-005
	 */
	#[DataProvider('enginePaths')]
	public function testTheCallDoesNotDependOnTheCaller(string $class, string $method, string $call): void {
		$calls = self::callsIn(body: self::bodyOf(class: $class, method: $method), call: $call);

		$this->assertNotSame([], $calls, $class . '::' . $method . ' makes no ' . $call . ' call any more; update this list.');
		foreach ($calls as $arguments) {
			$this->assertMatchesRegularExpression(
				'/\b_rbac:\s*false\b/',
				$arguments,
				$class . '::' . $method . ' calls ' . $call . ' as the caller, which the engine-config lockdown refuses.'
			);
		}
	}//end testTheCallDoesNotDependOnTheCaller()

	/**
	 * The source of one method.
	 *
	 * @param class-string $class  The class.
	 * @param string       $method The method.
	 *
	 * @return string
	 */
	private static function bodyOf(string $class, string $method): string {
		$reflection = new ReflectionMethod($class, $method);
		$lines      = file((string)$reflection->getFileName());

		return implode('', array_slice($lines, ($reflection->getStartLine() - 1), ($reflection->getEndLine() - $reflection->getStartLine() + 1)));
	}//end bodyOf()

	/**
	 * The argument lists of every `->$call(` in a body.
	 *
	 * @param string $body The method source.
	 * @param string $call The method name called.
	 *
	 * @return list<string>
	 */
	private static function callsIn(string $body, string $call): array {
		$found  = [];
		$offset = 0;
		$needle = '->' . $call . '(';
		while (($start = strpos($body, $needle, $offset)) !== false) {
			$depth = 1;
			$index = ($start + strlen($needle));
			while ($depth > 0 && $index < strlen($body)) {
				$depth += match ($body[$index]) {
					'(' => 1,
					')' => -1,
					default => 0,
				};
				$index++;
			}

			$found[] = substr($body, ($start + strlen($needle)), ($index - $start - strlen($needle) - 1));
			$offset  = $index;
		}

		return $found;
	}//end callsIn()
}//end class

<?php

/**
 * Integriq: ending a registry subscription, and roster writes that do not lose each other (#2706).
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @spec openspec/specs/registry-subscription-connector/spec.md#requirement-a-subscription-request-is-turned-into-a-live-subscription-req-rsc-002
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Registry;

use OCA\Integriq\EventListener\RegistrySubscriptionEndedListener;
use OCA\Integriq\Service\Registry\RegistryUpdateClient;
use OCA\Integriq\Service\Registry\SubscriptionProviderInterface;
use OCA\Integriq\Service\Registry\SubscriptionRegistry;
use OCA\Integriq\Service\Registry\SubscriptionRequestHandler;
use OCA\Integriq\Service\Registry\SubscriptionRequestHandlerInterface;
use OCA\Integriq\Service\Registry\SubscriptionResult;
use OCA\Integriq\Service\Registry\SubscriptionRoster;
use OCA\OpenRegister\Event\RegistrySubscriptionEndedEvent;
use OCP\IAppConfig;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The last object to end its subscription ends the following; roster writes re-read under a lock.
 */
final class SubscriptionReleaseTest extends TestCase {

	/**
	 * The stored app config ("the database").
	 *
	 * @var array<string,string>
	 */
	private array $stored = [];

	/**
	 * Lock calls: [acquire|release, path].
	 *
	 * @var array<int,array{0:string,1:string}>
	 */
	private array $locks = [];

	/**
	 * A roster whose app config caches per instance, like Nextcloud's does per process.
	 *
	 * @return SubscriptionRoster
	 */
	private function roster(): SubscriptionRoster {
		$cache = new \ArrayObject();
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			function (string $app, string $key, string $default = '') use ($cache): string {
				if ($cache->offsetExists($key) === false) {
					$cache[$key] = ($this->stored[$key] ?? $default);
				}

				return $cache[$key];
			}
		);
		$appConfig->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value) use ($cache): bool {
				$this->stored[$key] = $value;
				$cache[$key] = $value;
				return true;
			}
		);
		$appConfig->method('clearCache')->willReturnCallback(
			static function () use ($cache): void {
				$cache->exchangeArray([]);
			}
		);

		$locking = $this->createMock(ILockingProvider::class);
		$locking->method('acquireLock')->willReturnCallback(
			function (string $path, int $type): void {
				$this->assertSame(ILockingProvider::LOCK_EXCLUSIVE, $type);
				$this->locks[] = ['acquire', $path];
			}
		);
		$locking->method('releaseLock')->willReturnCallback(
			function (string $path): void {
				$this->locks[] = ['release', $path];
			}
		);

		return new SubscriptionRoster($appConfig, $locking);
	}//end roster()

	/**
	 * A provider double that records unsubscribe calls.
	 *
	 * @param array<int,string> $unsubscribed Filled with each unsubscribed identity.
	 * @param bool              $refuses      Whether unsubscribe throws.
	 *
	 * @return SubscriptionProviderInterface
	 */
	private function provider(array &$unsubscribed, bool $refuses = false): SubscriptionProviderInterface {
		$provider = $this->createMock(SubscriptionProviderInterface::class);
		$provider->method('registryId')->willReturn('brp');
		$provider->method('subscribe')->willReturnCallback(
			static fn (string $identity): SubscriptionResult => SubscriptionResult::active(identity: $identity, reference: 'ref-' . $identity)
		);
		$provider->method('unsubscribe')->willReturnCallback(
			static function (string $identity) use (&$unsubscribed, $refuses): void {
				if ($refuses === true) {
					throw new RuntimeException('registry down');
				}

				$unsubscribed[] = $identity;
			}
		);

		return $provider;
	}//end provider()

	/**
	 * A handler over the provider and roster.
	 *
	 * @param SubscriptionProviderInterface $provider The binding.
	 * @param SubscriptionRoster            $roster   The roster.
	 *
	 * @return SubscriptionRequestHandler
	 */
	private function handler(SubscriptionProviderInterface $provider, SubscriptionRoster $roster): SubscriptionRequestHandler {
		$updateClient = $this->getMockBuilder(RegistryUpdateClient::class)
			->disableOriginalConstructor()
			->onlyMethods(['postUpdate'])
			->getMock();
		$updateClient->method('postUpdate')->willReturn(200);

		return new SubscriptionRequestHandler(
			registry: new SubscriptionRegistry(providers: [$provider]),
			roster: $roster,
			updateClient: $updateClient,
			logger: $this->createMock(LoggerInterface::class)
		);
	}//end handler()

	/**
	 * Two objects follow a BSN. The first to end keeps it followed; the last one
	 * unsubscribes at the registry and takes the BSN off the roster and the targets map.
	 *
	 * @return void
	 */
	public function testTheLastSubscriberToEndUnsubscribesAndForgetsTheBsn(): void {
		$unsubscribed = [];
		$roster = $this->roster();
		$handler = $this->handler(provider: $this->provider(unsubscribed: $unsubscribed), roster: $roster);
		$handler->handle(['registry' => 'brp', 'identityValue' => '999993653', 'schema' => 'zaak', 'objectUuid' => 'case-1']);
		$handler->handle(['registry' => 'brp', 'identityValue' => '999993653', 'schema' => 'zaak', 'objectUuid' => 'case-2']);

		$this->assertTrue($handler->release(['registry' => 'brp', 'identityValue' => '999993653', 'objectUuid' => 'case-1']));
		$this->assertSame([], $unsubscribed, 'Another case still follows the BSN.');
		$this->assertArrayHasKey('999993653', $roster->identities('brp'));
		$this->assertSame(['case-2'], $roster->followers('brp', '999993653'));

		$this->assertTrue($handler->release(['registry' => 'brp', 'identityValue' => '999993653', 'objectUuid' => 'case-2']));
		$this->assertSame(['999993653'], $unsubscribed);
		$this->assertSame([], $roster->identities('brp'));
		$this->assertSame([], $roster->targets('brp', '999993653'));
		$this->assertSame([], $roster->followers('brp', '999993653'));
		$this->assertStringNotContainsString('999993653', implode('', $this->stored), 'The BSN is stored nowhere any more.');
	}//end testTheLastSubscriberToEndUnsubscribesAndForgetsTheBsn()

	/**
	 * When the registry refuses to unsubscribe, the identity stays on the roster so a later release can retry.
	 *
	 * @return void
	 */
	public function testARefusedUnsubscribeKeepsTheIdentity(): void {
		$unsubscribed = [];
		$roster = $this->roster();
		$roster->add('brp', '999993653', 'ref');

		$handler = $this->handler(provider: $this->provider(unsubscribed: $unsubscribed, refuses: true), roster: $roster);

		$this->assertFalse($handler->release(['registry' => 'brp', 'identity' => '999993653']));
		$this->assertArrayHasKey('999993653', $roster->identities('brp'));
	}//end testARefusedUnsubscribeKeepsTheIdentity()

	/**
	 * Releasing an identity nobody follows asks the registry nothing.
	 *
	 * @return void
	 */
	public function testReleasingAnUnfollowedIdentityAsksNothing(): void {
		$unsubscribed = [];
		$handler = $this->handler(provider: $this->provider(unsubscribed: $unsubscribed), roster: $this->roster());

		$this->assertTrue($handler->release(['registry' => 'brp', 'identity' => '999993653', 'objectUuid' => 'case-1']));
		$this->assertSame([], $unsubscribed);
	}//end testReleasingAnUnfollowedIdentityAsksNothing()

	/**
	 * Two requests interleave: each roster has read the blob before the other wrote.
	 * Both additions stay, because a write re-reads under the lock.
	 *
	 * @return void
	 */
	public function testInterleavedAdditionsBothStay(): void {
		$first = $this->roster();
		$second = $this->roster();
		// Both processes have read (and cached) the roster before either writes.
		$first->identities('brp');
		$second->identities('brp');

		$first->add('brp', '999993653', 'ref-a');
		$second->add('brp', '999990342', 'ref-b');
		$first->addTarget('brp', '999993653', 'zaak');
		$second->addTarget('brp', '999993653', 'persoon');

		$reader = $this->roster();
		$this->assertSame(['999993653' => 'ref-a', '999990342' => 'ref-b'], $reader->identities('brp'));
		$this->assertSame(['zaak', 'persoon'], $reader->targets('brp', '999993653'));
		$this->assertContains(['acquire', 'integriq/registry-subscription/brp'], $this->locks);
		$this->assertSame(
			count(array_filter($this->locks, static fn (array $call): bool => $call[0] === 'acquire')),
			count(array_filter($this->locks, static fn (array $call): bool => $call[0] === 'release')),
			'Every lock is released.'
		);
	}//end testInterleavedAdditionsBothStay()

	/**
	 * OpenRegister's subscription-ended event releases the object's subscription.
	 *
	 * @return void
	 */
	public function testTheEndedEventReleasesTheObject(): void {
		$handler = $this->createMock(SubscriptionRequestHandlerInterface::class);
		$handler->expects($this->once())->method('release')->with(
			['objectUuid' => 'case-1', 'registry' => 'brp', 'identityValue' => '999993653']
		)->willReturn(true);

		$listener = new RegistrySubscriptionEndedListener(handler: $handler, logger: $this->createMock(LoggerInterface::class));
		$listener->handle(new RegistrySubscriptionEndedEvent(objectUuid: 'case-1', registry: 'brp', identityValue: '999993653'));
	}//end testTheEndedEventReleasesTheObject()

	/**
	 * A failure while releasing is logged, never thrown into OpenRegister's save.
	 *
	 * @return void
	 */
	public function testTheListenerSwallowsAFailure(): void {
		$handler = $this->createMock(SubscriptionRequestHandlerInterface::class);
		$handler->method('release')->willThrowException(new RuntimeException('boom'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error');

		$listener = new RegistrySubscriptionEndedListener(handler: $handler, logger: $logger);
		$listener->handle(new RegistrySubscriptionEndedEvent(objectUuid: 'case-1', registry: 'brp', identityValue: '999993653'));
	}//end testTheListenerSwallowsAFailure()
	/**
	 * With a schema and no object, only that target schema stops; the last schema to stop unsubscribes.
	 *
	 * @return void
	 */
	public function testReleasingBySchemaStopsOnlyThatTargetUntilTheLastOne(): void {
		$unsubscribed = [];
		$roster = $this->roster();
		$handler = $this->handler(provider: $this->provider(unsubscribed: $unsubscribed), roster: $roster);
		$handler->handle(['registry' => 'brp', 'identity' => '999993653', 'schema' => 'zaak']);
		$handler->handle(['registry' => 'brp', 'identity' => '999993653', 'schema' => 'besluit']);

		$this->assertTrue($handler->release(['registry' => 'brp', 'identity' => '999993653', 'schema' => 'zaak']));
		$this->assertSame([], $unsubscribed, 'Another schema still follows the BSN.');
		$this->assertSame(['besluit'], $roster->targets('brp', '999993653'));

		$this->assertTrue($handler->release(['registry' => 'brp', 'identity' => '999993653', 'schema' => 'besluit']));
		$this->assertSame(['999993653'], $unsubscribed);
		$this->assertSame([], $roster->identities('brp'));
	}//end testReleasingBySchemaStopsOnlyThatTargetUntilTheLastOne()

	/**
	 * A release without a registry or identity is refused.
	 *
	 * @return void
	 */
	public function testAnIncompleteReleaseIsRefused(): void {
		$unsubscribed = [];
		$handler = $this->handler(provider: $this->provider(unsubscribed: $unsubscribed), roster: $this->roster());

		$this->assertFalse($handler->release(['registry' => 'brp']));
		$this->assertFalse($handler->release(['identity' => '999993653']));
		$this->assertSame([], $unsubscribed);
	}//end testAnIncompleteReleaseIsRefused()

	/**
	 * An identity on the roster of a registry nothing answers to stays there and the release reports false.
	 *
	 * @return void
	 */
	public function testReleasingAtAnUnknownRegistryKeepsTheIdentity(): void {
		$unsubscribed = [];
		$roster = $this->roster();
		$roster->add('kvk', '12345678', 'ref');
		$handler = $this->handler(provider: $this->provider(unsubscribed: $unsubscribed), roster: $roster);

		$this->assertFalse($handler->release(['registry' => 'kvk', 'identity' => '12345678']));
		$this->assertSame([], $unsubscribed);
		$this->assertArrayHasKey('12345678', $roster->identities('kvk'));
	}//end testReleasingAtAnUnknownRegistryKeepsTheIdentity()

	/**
	 * The listener releases nothing for another event.
	 *
	 * @return void
	 */
	public function testTheListenerIgnoresAnotherEvent(): void {
		$handler = $this->createMock(SubscriptionRequestHandlerInterface::class);
		$handler->expects($this->never())->method('release');

		(new RegistrySubscriptionEndedListener(handler: $handler, logger: $this->createMock(LoggerInterface::class)))->handle(new \OCP\EventDispatcher\Event());
	}//end testTheListenerIgnoresAnotherEvent()
}//end class

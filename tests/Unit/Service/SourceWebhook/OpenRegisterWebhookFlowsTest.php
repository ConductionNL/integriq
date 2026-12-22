<?php

/**
 * The flow lookup over OpenRegister's catalogue: a missing flow is absent, an
 * unreadable catalogue is an error, never absence.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\SourceWebhook
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\SourceWebhook;

use OCA\Integriq\Service\FlowReferenceResolver;
use OCA\Integriq\Service\SourceWebhook\OpenRegisterWebhookFlows;
use OCA\Integriq\Service\SourceWebhook\WebhookFlowsUnreadable;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Found, missing, unresolvable catalogue and the hook address.
 */
class OpenRegisterWebhookFlowsTest extends TestCase {
	/**
	 * What the catalogue's find() answers: a flow, or a throwable it throws.
	 *
	 * @var object|Throwable
	 */
	private object $answer;

	/**
	 * What the container throws instead of the catalogue, null when it resolves.
	 *
	 * @var Throwable|null
	 */
	private ?Throwable $unresolvable = null;

	/**
	 * The errors logged.
	 *
	 * @var list<string>
	 */
	private array $logged = [];

	/**
	 * Whether OpenRegister offers the organisation-scoped lookup.
	 *
	 * @var bool
	 */
	private bool $lookupBound = false;

	/**
	 * The services read from the container, by id, in order.
	 *
	 * @var list<string>
	 */
	public array $read = [];

	/**
	 * A flow entity with nodes.
	 *
	 * @param bool         $enabled Whether the flow is enabled.
	 * @param array<mixed> $nodes   The nodes.
	 *
	 * @return object
	 */
	private static function flow(bool $enabled, array $nodes): object {
		return new class($enabled, $nodes) {
			/**
			 * Constructor.
			 *
			 * @param bool         $enabled Whether it is enabled.
			 * @param array<mixed> $nodes   The nodes.
			 */
			public function __construct(private bool $enabled, private array $nodes) {
			}//end __construct()

			/**
			 * Whether it is enabled.
			 *
			 * @return bool
			 */
			public function getEnabled(): bool {
				return $this->enabled;
			}//end getEnabled()

			/**
			 * The nodes.
			 *
			 * @return array<mixed>
			 */
			public function getNodes(): array {
				return $this->nodes;
			}//end getNodes()
		};
	}//end flow()

	/**
	 * The lookup over the fakes.
	 *
	 * @return OpenRegisterWebhookFlows
	 */
	private function flows(): OpenRegisterWebhookFlows {
		$catalogue = new class($this) {
			/**
			 * Constructor.
			 *
			 * @param OpenRegisterWebhookFlowsTest $test The test holding the answer.
			 */
			public function __construct(private OpenRegisterWebhookFlowsTest $test) {
			}//end __construct()

			/**
			 * The flow, or the configured throwable.
			 *
			 * @param string $uuid The uuid.
			 *
			 * @return object
			 */
			public function find(string $uuid): object {
				$this->test->read[] = 'catalogue:'.$uuid;
				return $this->test->catalogueAnswer();
			}//end find()

			/**
			 * The flow in an organisation, or the configured throwable.
			 *
			 * @param string $uuid         The uuid.
			 * @param string $organisation The organisation.
			 *
			 * @return object
			 */
			public function findInOrganisation(string $uuid, string $organisation): object {
				$this->test->read[] = 'organisation:'.$uuid.'@'.$organisation;
				return $this->test->catalogueAnswer();
			}//end findInOrganisation()
		};

		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(fn (string $id): bool => $this->lookupBound);
		$container->method('get')->willReturnCallback(
			function () use ($catalogue): object {
				if ($this->unresolvable !== null) {
					throw $this->unresolvable;
				}

				return $catalogue;
			}
		);

		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('getAbsoluteURL')->willReturnCallback(fn (string $path): string => 'https://cloud.example'.$path);

		$references = $this->createMock(FlowReferenceResolver::class);
		$references->method('resolve')->willReturn('flow-uuid');

		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('error')->willReturnCallback(
			function (string $message): void {
				$this->logged[] = $message;
			}
		);

		return new OpenRegisterWebhookFlows(container: $container, urls: $urls, references: $references, logger: $logger);
	}//end flows()

	/**
	 * The catalogue's answer: the flow, or the throwable thrown.
	 *
	 * @return object
	 */
	public function catalogueAnswer(): object {
		if ($this->answer instanceof Throwable) {
			throw $this->answer;
		}

		return $this->answer;
	}//end catalogueAnswer()

	/**
	 * A found flow answers its state and the absolute hook address of its webhook trigger.
	 *
	 * @return void
	 */
	public function testAFoundFlowAnswersItsHookAddress(): void {
		$this->answer = self::flow(
			enabled: true,
			nodes: [['type' => 'openregister.trigger-manual'], ['type' => 'openregister.trigger-webhook', 'config' => ['token' => 'abc']]]
		);

		self::assertSame(
			['enabled' => true, 'hookUrl' => 'https://cloud.example/index.php/apps/openregister/api/v1/flows/hooks/abc'],
			$this->flows()->find(flowId: 'flow-uuid')
		);

		$this->answer = self::flow(enabled: false, nodes: [['type' => 'openregister.trigger-webhook', 'config' => []]]);
		self::assertSame(['enabled' => false, 'hookUrl' => ''], $this->flows()->find(flowId: 'flow-uuid'));
	}//end testAFoundFlowAnswersItsHookAddress()

	/**
	 * A flow the catalogue says does not exist is absent, and nothing is logged.
	 *
	 * @return void
	 */
	public function testAMissingFlowIsAbsent(): void {
		$this->answer = new DoesNotExistException('No flow.');

		self::assertNull($this->flows()->find(flowId: 'flow-uuid'));
		self::assertSame([], $this->logged);
	}//end testAMissingFlowIsAbsent()

	/**
	 * A catalogue that does not resolve (the unbound interface) is an error, logged, never absence.
	 *
	 * @return void
	 */
	public function testAnUnresolvableCatalogueIsAnErrorNotAbsence(): void {
		$this->unresolvable = new RuntimeException('Could not resolve FlowCatalogueInterface! Class can not be instantiated');

		try {
			$this->flows()->find(flowId: 'flow-uuid');
			self::fail('An unresolvable catalogue must not read as a missing flow.');
		} catch (WebhookFlowsUnreadable $error) {
			self::assertSame($this->unresolvable, $error->getPrevious());
			self::assertStringNotContainsString('FlowCatalogueInterface', $error->getMessage());
		}

		self::assertCount(1, $this->logged);
	}//end testAnUnresolvableCatalogueIsAnErrorNotAbsence()

	/**
	 * Without a session the registration still finds its flow: a source with an organisation
	 * reads it through OpenRegister's organisation-scoped lookup, not the session's catalogue.
	 *
	 * @return void
	 */
	public function testASourceWithAnOrganisationFindsItsFlowWithoutASession(): void {
		$this->lookupBound = true;
		$this->answer      = self::flow(enabled: true, nodes: [['type' => 'openregister.trigger-webhook', 'config' => ['token' => 'abc']]]);

		self::assertSame(true, $this->flows()->find(flowId: 'flow-uuid', organisation: 'org-a')['enabled']);
		self::assertSame(['organisation:flow-uuid@org-a'], $this->read);
	}//end testASourceWithAnOrganisationFindsItsFlowWithoutASession()

	/**
	 * Without an organisation, or on an OpenRegister without the lookup, the catalogue answers.
	 *
	 * @return void
	 */
	public function testTheCatalogueAnswersWithoutOrganisationOrLookup(): void {
		$this->answer = self::flow(enabled: true, nodes: []);

		$this->lookupBound = true;
		$this->flows()->find(flowId: 'flow-uuid');
		$this->lookupBound = false;
		$this->flows()->find(flowId: 'flow-uuid', organisation: 'org-a');

		self::assertSame(['catalogue:flow-uuid', 'catalogue:flow-uuid'], $this->read);
	}//end testTheCatalogueAnswersWithoutOrganisationOrLookup()

	/**
	 * A flow of another organisation is absent through the lookup, as through the catalogue.
	 *
	 * @return void
	 */
	public function testAnotherOrganisationsFlowIsAbsent(): void {
		$this->lookupBound = true;
		$this->answer      = new DoesNotExistException('No such flow');

		self::assertNull($this->flows()->find(flowId: 'flow-uuid', organisation: 'org-b'));
		self::assertSame([], $this->logged);
	}//end testAnotherOrganisationsFlowIsAbsent()

	/**
	 * Any other catalogue failure is an error too.
	 *
	 * @return void
	 */
	public function testACatalogueFailureIsAnError(): void {
		$this->answer = new RuntimeException('Database gone.');

		$this->expectException(WebhookFlowsUnreadable::class);
		$this->flows()->find(flowId: 'flow-uuid');
	}//end testACatalogueFailureIsAnError()
}//end class

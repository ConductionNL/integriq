<?php

/**
 * A Teams message from the inbound endpoint's path to the owning app's offer.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Intake
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/intake-channels/spec.md#requirement-a-teams-message-arrives-as-an-intake-channel-req-ic-006
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Intake;

use OCA\Integriq\Event\IntakeMessageRoutedEvent;
use OCA\Integriq\Intake\Adapter\TeamsChannelAdapter;
use OCA\Integriq\Intake\HeldMessageFiles;
use OCA\Integriq\Intake\IntakeChannelSourceResolver;
use OCA\Integriq\Intake\IntakeRoutingService;
use OCA\Integriq\Intake\IntakeRoutingServiceInterface;
use OCA\Integriq\Service\Mail\CaseReferenceDetector;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\SchemaMapper;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Http\Client\IClientService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Runs the real Teams adapter into the real router, the two calls the inbound
 * endpoint makes (`receive`, then `routeOnce`), and reads what the owning app
 * is offered.
 *
 * @spec openspec/specs/intake-channels/spec.md#requirement-a-teams-message-arrives-as-an-intake-channel-req-ic-006
 */
class TeamsIntakeRoutingTest extends TestCase {

	/**
	 * Every object the router saved, in order.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $saved = [];

	/**
	 * Every offer made to an owning app.
	 *
	 * @var array<int,IntakeMessageRoutedEvent>
	 */
	private array $offers = [];

	/**
	 * The router under test.
	 *
	 * @var IntakeRoutingService
	 */
	private IntakeRoutingService $router;

	/**
	 * The Teams adapter under test.
	 *
	 * @var TeamsChannelAdapter
	 */
	private TeamsChannelAdapter $adapter;

	/**
	 * Wire the adapter and router over one `teams` routing rule.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->saved = [];
		$this->offers = [];

		$rule = [
			'name' => 'Teams-berichten',
			'channelId' => 'teams',
			'targetSchema' => 'algemene_vraag',
			'fieldMapping' => [
				'vraag' => 'text',
				'zaaknummer' => 'fields.caseReference',
				'correspondent' => 'correspondent.name',
			],
			'isEnabled' => true,
			'order' => 10,
		];

		$objectService = ObjectServiceMockBuilder::make($this);
		$objectService->method('findAll')->willReturnCallback(
			function (array $config = []) use ($rule): array {
				// Earlier deliveries of this message: none. Routing rules: the one above.
				if (($config['filters']['schema'] ?? '') !== IntakeRoutingServiceInterface::SCHEMA_RULE) {
					return ['results' => [], 'total' => 0];
				}

				return ['results' => [ObjectServiceMockBuilder::objectEntity($this, $rule, 'rule-teams')], 'total' => 1];
			}
		);
		$objectService->method('saveObject')->willReturnCallback(
			function (array $object) {
				$this->saved[] = $object;
				return ObjectServiceMockBuilder::objectEntity($this, $object, 'intake-uuid');
			}
		);

		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(
			function (Event $event): void {
				if (($event instanceof IntakeMessageRoutedEvent) === true) {
					$this->offers[] = $event;
					$event->setCreatedRef('zaak/1');
				}
			}
		);

		$heldFiles = $this->createMock(HeldMessageFiles::class);
		$heldFiles->method('keep')->willReturnArgument(2);

		$schemaMapper = $this->getMockBuilder(SchemaMapper::class)
			->disableOriginalConstructor()
			->onlyMethods(['find'])
			->getMock();

		$this->router = new IntakeRoutingService(
			$objectService,
			$dispatcher,
			$schemaMapper,
			$this->createMock(LoggerInterface::class),
			$heldFiles,
		);

		$resolver = $this->createMock(IntakeChannelSourceResolver::class);
		$resolver->method('configurationFor')->willReturn(null);

		$this->adapter = new TeamsChannelAdapter(
			sourceResolver: $resolver,
			clientService: $this->createMock(IClientService::class),
			referenceDetector: new CaseReferenceDetector()
		);

	}//end setUp()

	/**
	 * One Teams channel activity with the given text.
	 *
	 * @param string $text The message text.
	 *
	 * @return array<string,mixed> The activity.
	 */
	private function activity(string $text): array {
		return [
			'type' => 'message',
			'id' => '1485983408511',
			'timestamp' => '2026-09-22T10:11:12.437Z',
			'serviceUrl' => 'https://smba.trafficmanager.net/emea/',
			'channelId' => 'msteams',
			'from' => ['id' => '29:author', 'name' => 'Jamila Bakker', 'aadObjectId' => 'aad-1'],
			'conversation' => ['id' => '19:thread@thread.tacv2', 'conversationType' => 'channel'],
			'text' => $text,
			'channelData' => ['tenant' => ['id' => 'tenant-1'], 'teamsTeamId' => '19:team'],
		];

	}//end activity()

	/**
	 * A message naming a case number is normalised, its reference detected,
	 * and the owning app is offered the link to that case.
	 *
	 * @spec openspec/specs/intake-channels/spec.md#scenario-a-message-naming-a-case-number-links-to-it
	 *
	 * @return void
	 */
	public function testAMessageNamingACaseNumberOffersTheLink(): void {
		$message = $this->adapter->receive(
			$this->activity('<at>Zaakbot</at> graag een update op ZAAK-2026-0042 &amp; dank')
		);
		$this->router->routeOnce($message);

		$this->assertCount(1, $this->offers, 'the owning app is offered the message once');
		$offer = $this->offers[0];
		$this->assertSame('algemene_vraag', $offer->getTargetSchema());
		// Normalised: mention markup gone, entities decoded, channel and id carried.
		$this->assertSame('teams', $offer->getMessage()['channelId']);
		$this->assertSame('1485983408511', $offer->getMessage()['externalId']);
		$this->assertSame('Zaakbot graag een update op ZAAK-2026-0042 & dank', $offer->getMessage()['text']);
		// Detected and offered: the reference reaches the owning app as the link.
		$this->assertSame('ZAAK-2026-0042', $offer->getMessage()['fields']['caseReference']);
		$this->assertSame('ZAAK-2026-0042', $offer->getTargetPayload()['zaaknummer']);

		$final = end($this->saved);
		$this->assertSame(IntakeRoutingService::STATUS_ROUTED, $final['status']);
		$this->assertSame('zaak/1', $final['targetRef']);

	}//end testAMessageNamingACaseNumberOffersTheLink()

	/**
	 * A message naming no case number is offered as the start of a case, the
	 * author as its correspondent, with no reference invented.
	 *
	 * @spec openspec/specs/intake-channels/spec.md#scenario-a-message-naming-nothing-is-offered-as-a-new-case
	 *
	 * @return void
	 */
	public function testAMessageNamingNothingIsOfferedAsANewCase(): void {
		$message = $this->adapter->receive($this->activity('kan iemand hier even naar kijken?'));
		$this->router->routeOnce($message);

		$this->assertCount(1, $this->offers, 'the owning app is offered the message once');
		$offer = $this->offers[0];
		$this->assertSame('algemene_vraag', $offer->getTargetSchema());
		$this->assertSame(
			['vraag' => 'kan iemand hier even naar kijken?', 'zaaknummer' => '', 'correspondent' => 'Jamila Bakker'],
			$offer->getTargetPayload()
		);
		$this->assertSame('29:author', $offer->getMessage()['correspondent']['id']);
		$this->assertSame('Jamila Bakker', $offer->getMessage()['correspondent']['name']);
		$this->assertSame('', $offer->getMessage()['fields']['caseReference']);

		$final = end($this->saved);
		$this->assertSame(IntakeRoutingService::STATUS_ROUTED, $final['status']);

	}//end testAMessageNamingNothingIsOfferedAsANewCase()

}//end class

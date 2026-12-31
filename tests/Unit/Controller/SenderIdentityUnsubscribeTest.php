<?php

/**
 * SenderIdentityController: the public unsubscribe pages (confirm, short link, stop).
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-10-07-opt-out-before-send/specs/outbound-opt-out-authority/spec.md#requirement-the-unsubscribe-link-fits-the-channel-and-changes-nothing-on-get-req-ooa-006
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\SenderIdentityController;
use OCA\Integriq\Outbound\Identity\DomainAlignmentCheckerInterface;
use OCA\Integriq\Outbound\Identity\HoldQueueInterface;
use OCA\Integriq\Outbound\Identity\OptOutCategoriesInterface;
use OCA\Integriq\Outbound\Identity\OptOutRegistryInterface;
use OCA\Integriq\Outbound\Identity\SenderIdentityServiceInterface;
use OCA\Integriq\Outbound\Identity\UnsubscribeTokenServiceInterface;
use OCA\Integriq\Service\ActionAuthServiceInterface;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Opening a link changes nothing; confirming stops exactly what the link names.
 */
#[CoversClass(SenderIdentityController::class)]
final class SenderIdentityUnsubscribeTest extends TestCase {

	/**
	 * The token service.
	 *
	 * @var UnsubscribeTokenServiceInterface&MockObject
	 */
	private UnsubscribeTokenServiceInterface&MockObject $tokens;

	/**
	 * The opt-out registry.
	 *
	 * @var OptOutRegistryInterface&MockObject
	 */
	private OptOutRegistryInterface&MockObject $optOuts;

	/**
	 * The request.
	 *
	 * @var IRequest&MockObject
	 */
	private IRequest&MockObject $request;

	/**
	 * The controller under test.
	 *
	 * @var SenderIdentityController
	 */
	private SenderIdentityController $controller;

	/**
	 * Build the controller.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->tokens = $this->createMock(UnsubscribeTokenServiceInterface::class);
		$this->optOuts = $this->createMock(OptOutRegistryInterface::class);
		$this->request = $this->createMock(IRequest::class);

		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(
			static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters)
		);

		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRoute')->willReturnCallback(
			static fn (string $route, array $args): string => $route . '/' . $args['token']
		);

		$this->controller = new SenderIdentityController(
			'integriq',
			$this->request,
			$this->createMock(IUserSession::class),
			$this->createMock(ActionAuthServiceInterface::class),
			$this->createMock(SenderIdentityServiceInterface::class),
			$this->createMock(DomainAlignmentCheckerInterface::class),
			$this->tokens,
			$this->optOuts,
			$this->createMock(HoldQueueInterface::class),
			$l,
			$urls
		);
	}//end setUp()

	/**
	 * A valid claim, overridable per test.
	 *
	 * @param array<string, mixed> $overrides Fields to change.
	 *
	 * @return array<string, mixed> The claim.
	 */
	private static function claim(array $overrides = []): array {
		return array_merge(
			[
				'status' => UnsubscribeTokenServiceInterface::STATUS_VALID,
				'address' => 'jan@example.com',
				'format' => 'v2',
				'scope' => OptOutRegistryInterface::SCOPE_CASE,
				'channel' => 'email',
				'ref' => 'case-1',
				'caseRef' => 'case-1',
				'purpose' => OptOutCategoriesInterface::PURPOSE_SERVICE,
			],
			$overrides
		);
	}//end claim()

	/**
	 * Opening a case link shows the confirm page and changes nothing.
	 *
	 * @return void
	 */
	public function testOpeningACaseLinkShowsTheConfirmPageAndChangesNothing(): void {
		$this->tokens->method('inspect')->with('tok-1')->willReturn(self::claim());
		$this->optOuts->expects($this->never())->method('record');
		$this->optOuts->expects($this->never())->method('add');

		$response = $this->controller->unsubscribe(token: 'tok-1');
		$params = $response->getParams();

		$this->assertSame('unsubscribe', $response->getTemplateName());
		$this->assertSame(TemplateResponse::RENDER_AS_GUEST, $response->getRenderAs());
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('confirm', $params['state']);
		$this->assertFalse($params['stopped']);
		$this->assertSame(
			'You will no longer receive updates about this case. Statutory notices, such as a besluit, are still sent. Nothing has changed yet.',
			$params['message']
		);
		$this->assertSame('integriq.senderIdentity.unsubscribeConfirm/tok-1', $params['action']);
		$this->assertTrue($params['offerAll']);
	}//end testOpeningACaseLinkShowsTheConfirmPageAndChangesNothing()

	/**
	 * What each link says it stops, and whether it offers to stop everything.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: string, 2: bool}>
	 */
	public static function descriptions(): array {
		return [
			'marketing by channel' => [
				['purpose' => OptOutCategoriesInterface::PURPOSE_MARKETING, 'scope' => OptOutRegistryInterface::SCOPE_CHANNEL, 'channel' => 'sms'],
				'You will no longer receive newsletters and campaigns by sms. Other messages, such as appointment reminders, still arrive.',
				true,
			],
			'marketing everywhere' => [
				['purpose' => OptOutCategoriesInterface::PURPOSE_MARKETING, 'scope' => OptOutRegistryInterface::SCOPE_INSTANCE],
				'You will no longer receive newsletters and campaigns from us. Other messages, such as appointment reminders, still arrive.',
				true,
			],
			'a channel' => [
				['scope' => OptOutRegistryInterface::SCOPE_CHANNEL, 'channel' => 'email'],
				'You will no longer receive these messages by email.',
				true,
			],
			'a list' => [
				['scope' => OptOutRegistryInterface::SCOPE_LIST],
				'You will no longer receive messages from this list.',
				true,
			],
			'everything' => [
				['scope' => OptOutRegistryInterface::SCOPE_INSTANCE, 'purpose' => OptOutCategoriesInterface::PURPOSE_ALL],
				'You will no longer receive messages from us.',
				false,
			],
		];
	}//end descriptions()

	/**
	 * The confirm page says what the link stops; only a stop-everything link offers no wider stop.
	 *
	 * @param array<string, mixed> $claim Claim fields.
	 * @param string $expected The description.
	 * @param bool $offerAll Whether stopping everything is offered.
	 *
	 * @return void
	 */
	#[DataProvider('descriptions')]
	public function testTheConfirmPageSaysWhatTheLinkStops(array $claim, string $expected, bool $offerAll): void {
		$this->tokens->method('inspect')->willReturn(self::claim($claim));

		$params = $this->controller->unsubscribe(token: 'tok')->getParams();

		$this->assertStringStartsWith($expected . ' Statutory notices', $params['message']);
		$this->assertSame($offerAll, $params['offerAll']);
	}//end testTheConfirmPageSaysWhatTheLinkStops()

	/**
	 * Claims a link is refused for, with the page state and status.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: string, 2: int}>
	 */
	public static function refusedClaims(): array {
		return [
			'expired' => [['status' => UnsubscribeTokenServiceInterface::STATUS_EXPIRED], 'expired', Http::STATUS_GONE],
			'invalid' => [['status' => 'invalid'], 'invalid', Http::STATUS_BAD_REQUEST],
			'no address' => [['address' => ''], 'invalid', Http::STATUS_BAD_REQUEST],
		];
	}//end refusedClaims()

	/**
	 * A refused link shows why and changes nothing, on opening and on confirming.
	 *
	 * @param array<string, mixed> $claim Claim fields.
	 * @param string $state The page state.
	 * @param int $status The HTTP status.
	 *
	 * @return void
	 */
	#[DataProvider('refusedClaims')]
	public function testARefusedLinkChangesNothing(array $claim, string $state, int $status): void {
		$this->tokens->method('inspect')->willReturn(self::claim($claim));
		$this->optOuts->expects($this->never())->method('record');
		$this->optOuts->expects($this->never())->method('add');

		foreach ([$this->controller->unsubscribe(token: 't'), $this->controller->unsubscribeConfirm(token: 't', choice: 'all')] as $response) {
			$this->assertSame($state, $response->getParams()['state']);
			$this->assertSame($status, $response->getStatus());
			$this->assertStringContainsString('Nothing was changed.', $response->getParams()['message']);
		}
	}//end testARefusedLinkChangesNothing()

	/**
	 * An unknown short link is refused without opening a token.
	 *
	 * @return void
	 */
	public function testAnUnknownShortLinkIsRefused(): void {
		$this->tokens->method('resolveShort')->with('abc')->willReturn(null);
		$this->tokens->expects($this->never())->method('inspect');

		$response = $this->controller->shortLink(shortToken: 'abc');

		$this->assertSame('invalid', $response->getParams()['state']);
		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame('This link is not valid. Nothing was changed.', $response->getParams()['message']);
	}//end testAnUnknownShortLinkIsRefused()

	/**
	 * A known short link opens the confirm page of its full token.
	 *
	 * @return void
	 */
	public function testAKnownShortLinkOpensItsToken(): void {
		$this->tokens->method('resolveShort')->with('abc')->willReturn('full-token');
		$this->tokens->method('inspect')->with('full-token')->willReturn(self::claim());

		$params = $this->controller->shortLink(shortToken: 'abc')->getParams();

		$this->assertSame('confirm', $params['state']);
		$this->assertSame('integriq.senderIdentity.unsubscribeConfirm/full-token', $params['action']);
	}//end testAKnownShortLinkOpensItsToken()

	/**
	 * Choosing all stops everything for the address, except statutory notices.
	 *
	 * @return void
	 */
	public function testChoosingAllStopsEverything(): void {
		$this->tokens->method('inspect')->willReturn(self::claim());
		$this->optOuts->expects($this->never())->method('add');
		$this->optOuts->expects($this->once())->method('record')->with([
			'address' => 'jan@example.com',
			'state' => 'opted-out',
			'scope' => OptOutRegistryInterface::SCOPE_INSTANCE,
			'purpose' => OptOutCategoriesInterface::PURPOSE_ALL,
			'source' => 'unsubscribe-link',
			'sourceApp' => 'integriq',
		]);

		$response = $this->controller->unsubscribeConfirm(token: 'tok', choice: 'all');

		$this->assertSame('stopped', $response->getParams()['state']);
		$this->assertTrue($response->getParams()['stopped']);
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(
			'Done. You will no longer receive messages from us, except statutory notices such as a besluit.',
			$response->getParams()['message']
		);
	}//end testChoosingAllStopsEverything()

	/**
	 * A v1 case link stops that case, recorded as a v1 link.
	 *
	 * @return void
	 */
	public function testAV1CaseLinkStopsThatCase(): void {
		$this->tokens->method('inspect')->willReturn(self::claim(['format' => 'v1', 'caseRef' => 'zaak-7']));
		$this->optOuts->expects($this->never())->method('record');
		$this->optOuts->expects($this->once())->method('add')
			->with('jan@example.com', OptOutRegistryInterface::SCOPE_CASE, 'zaak-7', 'unsubscribe-link-v1');

		$response = $this->controller->unsubscribeConfirm(token: 'tok');

		$this->assertSame('stopped', $response->getParams()['state']);
		$this->assertSame(
			'You will no longer receive updates about this case. Statutory notices, such as a besluit, are still sent.',
			$response->getParams()['message']
		);
	}//end testAV1CaseLinkStopsThatCase()

	/**
	 * A v3 one-click unsubscribe records exactly the scope, channel, ref and purpose the link names.
	 *
	 * @return void
	 */
	public function testAV3OneClickStopsWhatTheLinkNames(): void {
		$this->request->method('getParam')->with('List-Unsubscribe', '')->willReturn('One-Click');
		$this->tokens->method('inspect')->willReturn(self::claim([
			'format' => UnsubscribeTokenServiceInterface::PREFIX_V3,
			'scope' => OptOutRegistryInterface::SCOPE_LIST,
			'ref' => 'list-3',
			'purpose' => OptOutCategoriesInterface::PURPOSE_MARKETING,
		]));
		$this->optOuts->expects($this->never())->method('add');
		$this->optOuts->expects($this->once())->method('record')->with([
			'address' => 'jan@example.com',
			'state' => 'opted-out',
			'scope' => OptOutRegistryInterface::SCOPE_LIST,
			'channel' => 'email',
			'ref' => 'list-3',
			'purpose' => OptOutCategoriesInterface::PURPOSE_MARKETING,
			'source' => 'one-click',
			'sourceApp' => 'integriq',
		]);

		$this->assertSame('stopped', $this->controller->unsubscribeConfirm(token: 'tok')->getParams()['state']);
	}//end testAV3OneClickStopsWhatTheLinkNames()
}//end class

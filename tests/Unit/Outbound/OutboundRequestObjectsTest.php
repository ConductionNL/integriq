<?php

/**
 * Unit tests for outbound request objects: HandFiredCall, CallReplayRequest, PreCheckRun, ComposedMessage, RecipientResolution and ZgwTranslationRequest.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Outbound
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Outbound;

use DateTimeImmutable;
use OCA\Integriq\Outbound\Call\CallReplayRequest;
use OCA\Integriq\Outbound\Call\HandFiredCall;
use OCA\Integriq\Outbound\Call\PreCheckRun;
use OCA\Integriq\Outbound\Call\PreCheckService;
use OCA\Integriq\Outbound\Identity\ComposedMessage;
use OCA\Integriq\Service\Recipients\RecipientResolution;
use OCA\Integriq\Service\ZgwTranslationRequest;
use PHPUnit\Framework\TestCase;

/**
 * Defaults: nothing is a dry run unless asked; derived values.
 */
class OutboundRequestObjectsTest extends TestCase {

	public function testAHandFiredCallIsRealByDefault(): void {
		$call = new HandFiredCall(target: 'source-1', request: ['method' => 'POST']);
		$this->assertSame('source-1', $call->target);
		$this->assertSame(['method' => 'POST'], $call->request);
		$this->assertFalse($call->dryRun);
		$this->assertSame('', $call->actorUid);

	}//end testAHandFiredCallIsRealByDefault()

	public function testAReplayIsRealAndOnTheOriginalMappingByDefault(): void {
		$replay = new CallReplayRequest(uuid: 'u-1', actorUid: 'admin');
		$this->assertSame('u-1', $replay->uuid);
		$this->assertSame('admin', $replay->actorUid);
		$this->assertFalse($replay->dryRun);
		$this->assertNull($replay->mappingVersion);

	}//end testAReplayIsRealAndOnTheOriginalMappingByDefault()

	public function testAPreCheckUsesItsConfiguredTimeoutOrTheDefault(): void {
		$this->assertSame(9, (new PreCheckRun(configuration: ['timeoutSeconds' => '9'], payload: []))->timeout());
		$default = new PreCheckRun(configuration: [], payload: ['a' => 1]);
		$this->assertSame(PreCheckService::DEFAULT_TIMEOUT_SECONDS, $default->timeout());
		$this->assertSame(0, $default->statusCode);
		$this->assertSame(['a' => 1], $default->payload);

	}//end testAPreCheckUsesItsConfiguredTimeoutOrTheDefault()

	public function testAComposedMessageResultCarriesBodyLevelLinkAndHeaders(): void {
		$message = new ComposedMessage(body: 'Hello', level: 'quoted-printable');
		$message->body .= ' there';
		$this->assertSame(
			['body' => 'Hello there', 'quotingLevel' => 'quoted-printable', 'unsubscribeLink' => 'https://u/1', 'headers' => ['List-Unsubscribe' => '<https://u/1>']],
			$message->result('https://u/1', ['List-Unsubscribe' => '<https://u/1>'])
		);
		$this->assertNull($message->result(null, [])['unsubscribeLink']);

	}//end testAComposedMessageResultCarriesBodyLevelLinkAndHeaders()

	public function testARecipientResolutionFormatsItsMomentAsAtom(): void {
		$resolution = new RecipientResolution(user: 'alice', moment: new DateTimeImmutable('2026-12-19T13:45:00+01:00'), suppressions: ['email']);
		$this->assertSame('2026-12-19T13:45:00+01:00', $resolution->timestamp());
		$this->assertSame(['email'], $resolution->suppressions);
		$this->assertSame('alice', $resolution->user);

	}//end testARecipientResolutionFormatsItsMomentAsAtom()

	public function testAZgwTranslationRequestStartsWithoutVersions(): void {
		$request = new ZgwTranslationRequest(resource: 'zaken', payload: ['url' => 'x']);
		$this->assertSame('zaken', $request->resource);
		$this->assertSame(['url' => 'x'], $request->payload);
		$this->assertSame('', $request->fromVersion);
		$this->assertSame('', $request->toVersion);

	}//end testAZgwTranslationRequestStartsWithoutVersions()
}//end class

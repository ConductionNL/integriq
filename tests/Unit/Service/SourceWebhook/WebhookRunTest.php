<?php

/**
 * Unit tests for reading one source's webhook block during a registration run.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\SourceWebhook
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\SourceWebhook;

use OCA\Integriq\Service\SourceWebhook\WebhookRegistration;
use OCA\Integriq\Service\SourceWebhook\WebhookRun;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Registration keys, stored ids, the provider id and secret, and the state write-back.
 *
 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
 */
#[CoversClass(WebhookRun::class)]
final class WebhookRunTest extends TestCase {

	/**
	 * A run over the given webhook block.
	 *
	 * @param array<string, mixed> $webhook The source's webhook block.
	 *
	 * @return WebhookRun
	 */
	private static function webhookRun(array $webhook): WebhookRun {
		return new WebhookRun(source: new ObjectEntity(), webhook: $webhook);

	}//end webhookRun()

	/**
	 * A named request is read from the registration block; a missing or malformed one is empty.
	 *
	 * @return void
	 */
	public function testRequestReadsTheNamedRegistrationRequest(): void {
		$run = self::webhookRun(webhook: ['registration' => ['create' => ['method' => 'POST'], 'delete' => 'oops']]);

		self::assertSame(expected: ['method' => 'POST'], actual: $run->request(name: 'create'));
		self::assertSame(expected: [], actual: $run->request(name: 'delete'));
		self::assertSame(expected: [], actual: $run->request(name: 'update'));

	}//end testRequestReadsTheNamedRegistrationRequest()

	/**
	 * Without perValue or perEvent a source registers one webhook under the single key.
	 *
	 * @return void
	 */
	public function testKeysDefaultToOneRegistration(): void {
		self::assertSame(expected: [WebhookRegistration::SINGLE], actual: self::webhookRun(webhook: [])->keys());
		self::assertSame(
			expected: [WebhookRegistration::SINGLE],
			actual: self::webhookRun(webhook: ['registration' => ['perEvent' => ['', '']]])->keys()
		);

	}//end testKeysDefaultToOneRegistration()

	/**
	 * perEvent registers one webhook per non-empty event.
	 *
	 * @return void
	 */
	public function testKeysPerEvent(): void {
		$run = self::webhookRun(webhook: ['registration' => ['perEvent' => ['push', '', 'issues']]]);

		self::assertSame(expected: ['push', 'issues'], actual: $run->keys());

	}//end testKeysPerEvent()

	/**
	 * perValue registers one webhook per distinct scalar value at its path, ahead of perEvent.
	 *
	 * @return void
	 */
	public function testKeysPerValueWinOverPerEvent(): void {
		$run = self::webhookRun(webhook: ['registration' => ['perValue' => ' config.projects ', 'perEvent' => ['push']]]);

		$keys = $run->keys(context: ['config' => ['projects' => ['a', 'b', 'a', '', ['nested'], 7]]]);

		self::assertSame(expected: ['a', 'b', '7'], actual: $keys);
		self::assertSame(expected: [], actual: $run->keys(context: []));

	}//end testKeysPerValueWinOverPerEvent()

	/**
	 * Stored ids keep only non-empty ones, as text, and the fingerprint reads back as text.
	 *
	 * @return void
	 */
	public function testStoredIdsAndFingerprint(): void {
		$run = self::webhookRun(
			webhook: [
				'registration' => ['fingerprint' => ['url', 'events']],
				'state'        => ['ids' => ['push' => 12, 'issues' => '', 'default' => 'h-1'], 'fingerprint' => 'abc'],
			]
		);

		self::assertSame(expected: ['push' => '12', 'default' => 'h-1'], actual: $run->ids());
		self::assertSame(expected: 'abc', actual: $run->fingerprint());
		self::assertSame(expected: ['url', 'events'], actual: $run->fingerprintPaths());
		self::assertSame(expected: [], actual: self::webhookRun(webhook: [])->ids());
		self::assertSame(expected: '', actual: self::webhookRun(webhook: [])->fingerprint());

	}//end testStoredIdsAndFingerprint()

	/**
	 * The provider's id is read at idPath, by default `id`, and cut by idPattern's first group.
	 *
	 * @return void
	 */
	public function testIdOfReadsAndCutsTheProviderId(): void {
		self::assertSame(expected: '42', actual: self::webhookRun(webhook: [])->idOf(body: ['id' => 42]));
		self::assertSame(expected: '', actual: self::webhookRun(webhook: [])->idOf(body: ['id' => ['x']]));

		$nested = self::webhookRun(webhook: ['registration' => ['idPath' => 'hook.self']]);
		self::assertSame(expected: 'h', actual: $nested->idOf(body: ['hook' => ['self' => 'h']]));

		$cut = self::webhookRun(webhook: ['registration' => ['idPath' => 'url', 'idPattern' => '#/hooks/(\d+)$#']]);
		self::assertSame(expected: '77', actual: $cut->idOf(body: ['url' => 'https://api.test/hooks/77']));
		self::assertSame(expected: '', actual: $cut->idOf(body: ['url' => 'https://api.test/other']));

	}//end testIdOfReadsAndCutsTheProviderId()

	/**
	 * Without a credential target there is no secret to read; with one, a missing secret is null.
	 *
	 * @return void
	 */
	public function testSecretOfDependsOnTheCredentialTarget(): void {
		$none = self::webhookRun(webhook: ['registration' => ['secretFrom' => ['path' => 'secret', 'credentialRef' => []]]]);
		self::assertNull(actual: $none->secretTarget());
		self::assertSame(expected: '', actual: $none->secretOf(body: ['secret' => 's']));

		$ref  = ['credential' => 'c-1', 'field' => 'secret'];
		$with = self::webhookRun(webhook: ['registration' => ['secretFrom' => ['path' => 'config.secret', 'credentialRef' => $ref]]]);
		self::assertSame(expected: $ref, actual: $with->secretTarget());
		self::assertSame(expected: 's3cr3t', actual: $with->secretOf(body: ['config' => ['secret' => 's3cr3t']]));
		self::assertNull(actual: $with->secretOf(body: ['config' => ['secret' => '']]));
		self::assertNull(actual: $with->secretOf(body: []));

	}//end testSecretOfDependsOnTheCredentialTarget()

	/**
	 * The new state replaces the old one and the rest of the block is kept.
	 *
	 * @return void
	 */
	public function testWithStateReplacesOnlyTheState(): void {
		$run = self::webhookRun(webhook: ['registration' => ['perEvent' => ['push']], 'state' => ['ids' => ['push' => '1']]]);

		self::assertSame(
			expected: ['registration' => ['perEvent' => ['push']], 'state' => ['ids' => ['push' => '2']]],
			actual: $run->withState(state: ['ids' => ['push' => '2']])
		);
		self::assertSame(expected: ['push' => '1'], actual: $run->ids());

	}//end testWithStateReplacesOnlyTheState()

	/**
	 * A dotted path walks nested arrays and is null for an empty path or a missing segment.
	 *
	 * @return void
	 */
	public function testValueAtWalksDottedPaths(): void {
		$run  = self::webhookRun(webhook: []);
		$data = ['a' => ['b' => ['c' => null, 'd' => 'x']], 'e' => 'text'];

		self::assertSame(expected: 'x', actual: $run->valueAt(data: $data, path: 'a.b.d'));
		self::assertSame(expected: ['c' => null, 'd' => 'x'], actual: $run->valueAt(data: $data, path: 'a.b'));
		self::assertNull(actual: $run->valueAt(data: $data, path: ''));
		self::assertNull(actual: $run->valueAt(data: $data, path: 'a.z'));
		self::assertNull(actual: $run->valueAt(data: $data, path: 'e.f'));

	}//end testValueAtWalksDottedPaths()
}//end class

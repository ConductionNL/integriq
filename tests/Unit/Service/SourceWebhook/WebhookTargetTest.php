<?php

/**
 * Tests for WebhookTarget.
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service\SourceWebhook
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\SourceWebhook;

use OCA\Integriq\Service\SourceWebhook\WebhookFlows;
use OCA\Integriq\Service\SourceWebhook\WebhookFlowsUnreadable;
use OCA\Integriq\Service\SourceWebhook\WebhookTarget;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;

/**
 * Whether a source's webhook registration should exist, and where it points.
 *
 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
 */
class WebhookTargetTest extends TestCase {
	private const HOOK = 'https://cloud.example/index.php/apps/openregister/api/v1/flows/hooks/abc';

	/**
	 * A source with the given data, in organisation `org-1`.
	 *
	 * @param array<string, mixed> $data The source object.
	 *
	 * @return ObjectEntity
	 */
	private static function source(array $data): ObjectEntity {
		$source = new ObjectEntity();
		$source->setOrganisation('org-1');
		$source->setObject($data);
		return $source;
	}//end source()

	/**
	 * A flow catalogue that answers the given flow for `jira-sync` in `org-1`.
	 *
	 * @param array{enabled: bool, hookUrl: string}|null $flow The flow, or null when absent.
	 *
	 * @return WebhookFlows
	 */
	private function flows(?array $flow): WebhookFlows {
		$flows = $this->createMock(originalClassName: WebhookFlows::class);
		$flows->method('find')->with('jira-sync', 'org-1')->willReturn($flow);
		return $flows;
	}//end flows()

	/**
	 * An enabled flow gives its trigger address.
	 *
	 * @return void
	 */
	public function testEnabledFlowIsActiveWithItsHookUrl(): void {
		$target = new WebhookTarget(flows: $this->flows(flow: ['enabled' => true, 'hookUrl' => self::HOOK]));
		$result = $target->read(source: self::source(data: ['configuration' => ['webhook' => ['flow' => 'jira-sync']]]), options: []);
		$this->assertSame(expected: ['active' => true, 'hookUrl' => self::HOOK], actual: $result);
	}//end testEnabledFlowIsActiveWithItsHookUrl()

	/**
	 * A missing or disabled flow, a disabled source and a caller switch-off are all inactive.
	 *
	 * @return void
	 */
	public function testInactiveCases(): void {
		$inactive = ['active' => false, 'hookUrl' => ''];
		$webhook  = ['configuration' => ['webhook' => ['flow' => 'jira-sync']]];
		$absent   = new WebhookTarget(flows: $this->flows(flow: null));
		$this->assertSame(expected: $inactive, actual: $absent->read(source: self::source(data: $webhook), options: []));
		$disabled = new WebhookTarget(flows: $this->flows(flow: ['enabled' => false, 'hookUrl' => self::HOOK]));
		$this->assertSame(expected: $inactive, actual: $disabled->read(source: self::source(data: $webhook), options: []));

		$untouched = $this->createMock(originalClassName: WebhookFlows::class);
		$untouched->expects($this->never())->method('find');
		$target = new WebhookTarget(flows: $untouched);
		$this->assertSame(expected: $inactive, actual: $target->read(source: self::source(data: $webhook + ['isEnabled' => false]), options: []));
		$this->assertSame(expected: $inactive, actual: $target->read(source: self::source(data: $webhook), options: ['active' => false]));
	}//end testInactiveCases()

	/**
	 * Without a flow, the fixed `url` is the address.
	 *
	 * @return void
	 */
	public function testFixedUrlWithoutFlow(): void {
		$untouched = $this->createMock(originalClassName: WebhookFlows::class);
		$untouched->expects($this->never())->method('find');
		$source = self::source(data: ['configuration' => ['webhook' => ['url' => ' https://fixed.example/hook ']]]);
		$result = (new WebhookTarget(flows: $untouched))->read(source: $source, options: []);
		$this->assertSame(expected: ['active' => true, 'hookUrl' => 'https://fixed.example/hook'], actual: $result);
	}//end testFixedUrlWithoutFlow()

	/**
	 * An unreadable flow catalogue answers `flow-unreadable`, not inactive.
	 *
	 * @return void
	 */
	public function testUnreadableCatalogue(): void {
		$flows = $this->createMock(originalClassName: WebhookFlows::class);
		$flows->method('find')->willThrowException(new WebhookFlowsUnreadable(message: 'unreadable'));
		$source = self::source(data: ['configuration' => ['webhook' => ['flow' => 'jira-sync']]]);
		$result = (new WebhookTarget(flows: $flows))->read(source: $source, options: []);
		$this->assertSame(expected: ['outcome' => 'flow-unreadable', 'error' => 'unreadable'], actual: $result);
	}//end testUnreadableCatalogue()
}//end class

<?php

/**
 * WebhookRefresh: which kept webhook registrations are refreshed at the provider.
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
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\SourceWebhook;

use OCA\Integriq\Service\SourceWebhook\SourceRequests;
use OCA\Integriq\Service\SourceWebhook\WebhookRefresh;
use OCA\Integriq\Service\SourceWebhook\WebhookRun;
use OCA\Integriq\Service\SourceWebhook\WebhookTemplates;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;

/**
 * A kept registration is refreshed when `refresh.when` holds on its `read` answer, or always without a condition.
 */
class WebhookRefreshTest extends TestCase {

	/**
	 * The requests sent, as rendered.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $sent = [];

	/**
	 * The answer each `read` request gets, by path.
	 *
	 * @var array<string, array{status: int, body: array<mixed>, error: string}>
	 */
	private array $answers = [];

	/**
	 * Without a `refresh` request every registration is kept and nothing is sent.
	 *
	 * @return void
	 */
	public function testWithoutARefreshRequestTheRegistrationIsKept(): void {
		$run = $this->registration(registration: ['read' => ['method' => 'GET', 'path' => '/hooks/{{ id }}']], ids: ['push' => 'h-1']);

		$this->assertSame(['outcome' => 'kept'], $this->refresher()->refresh(run: $run, context: []));
		$this->assertSame([], $this->sent);
	}//end testWithoutARefreshRequestTheRegistrationIsKept()

	/**
	 * A refresh without a `when` condition refreshes every kept id, rendered with its id and key.
	 *
	 * @return void
	 */
	public function testARefreshWithoutAConditionRefreshesEveryId(): void {
		$run = $this->registration(
			registration: ['refresh' => ['method' => 'PATCH', 'path' => '/hooks/{{ id }}', 'body' => ['event' => '{{ event }}', 'by' => '{{ who }}']]],
			ids: ['push' => 'h-1', 'issues' => 'h-2', 'empty' => '']
		);

		$this->assertSame(['outcome' => 'refreshed'], $this->refresher()->refresh(run: $run, context: ['who' => 'integriq']));
		$this->assertSame(
			[
				['method' => 'PATCH', 'path' => '/hooks/h-1', 'body' => ['event' => 'push', 'by' => 'integriq']],
				['method' => 'PATCH', 'path' => '/hooks/h-2', 'body' => ['event' => 'issues', 'by' => 'integriq']],
			],
			$this->sent
		);
	}//end testARefreshWithoutAConditionRefreshesEveryId()

	/**
	 * With a `when` condition, only the id whose `read` answer holds the value is refreshed.
	 *
	 * @return void
	 */
	public function testOnlyTheIdWhoseReadAnswerHoldsTheConditionIsRefreshed(): void {
		$this->answers = [
			'/hooks/h-1' => ['status' => 200, 'body' => ['config' => ['active' => false]], 'error' => ''],
			'/hooks/h-2' => ['status' => 200, 'body' => ['config' => ['active' => true]], 'error' => ''],
		];
		$run = $this->registration(
			registration: [
				'read'    => ['method' => 'GET', 'path' => '/hooks/{{ id }}'],
				'refresh' => ['method' => 'PATCH', 'path' => '/hooks/{{ id }}', 'when' => ['path' => 'config.active', 'equals' => false]],
			],
			ids: ['push' => 'h-1', 'issues' => 'h-2']
		);

		$this->assertSame(['outcome' => 'refreshed'], $this->refresher()->refresh(run: $run, context: []));
		$this->assertSame(['GET /hooks/h-1', 'PATCH /hooks/h-1', 'GET /hooks/h-2'], $this->sentLines());
	}//end testOnlyTheIdWhoseReadAnswerHoldsTheConditionIsRefreshed()

	/**
	 * A `read` that fails, or a condition that holds nowhere, keeps the registration.
	 *
	 * @return void
	 */
	public function testAFailedReadOrAConditionThatDoesNotHoldKeepsTheRegistration(): void {
		$this->answers = [
			'/hooks/h-1' => ['status' => 500, 'body' => ['config' => ['active' => false]], 'error' => 'Server error'],
			'/hooks/h-2' => ['status' => 200, 'body' => ['config' => ['active' => true]], 'error' => ''],
		];
		$run = $this->registration(
			registration: [
				'read'    => ['method' => 'GET', 'path' => '/hooks/{{ id }}'],
				'refresh' => ['method' => 'PATCH', 'path' => '/hooks/{{ id }}', 'when' => ['path' => 'config.active', 'equals' => false]],
			],
			ids: ['push' => 'h-1', 'issues' => 'h-2']
		);

		$this->assertSame(['outcome' => 'kept'], $this->refresher()->refresh(run: $run, context: []));
		$this->assertSame(['GET /hooks/h-1', 'GET /hooks/h-2'], $this->sentLines());
	}//end testAFailedReadOrAConditionThatDoesNotHoldKeepsTheRegistration()

	/**
	 * A `when` condition without a `read` request to check it on refreshes as if there were none.
	 *
	 * @return void
	 */
	public function testAConditionWithoutAReadRequestRefreshes(): void {
		$run = $this->registration(
			registration: ['refresh' => ['method' => 'PATCH', 'path' => '/hooks/{{ id }}', 'when' => ['path' => 'active', 'equals' => false]]],
			ids: ['push' => 'h-1']
		);

		$this->assertSame(['outcome' => 'refreshed'], $this->refresher()->refresh(run: $run, context: []));
		$this->assertSame(['PATCH /hooks/h-1'], $this->sentLines());
	}//end testAConditionWithoutAReadRequestRefreshes()

	/**
	 * No kept ids: nothing to refresh.
	 *
	 * @return void
	 */
	public function testNoKeptIdsIsKept(): void {
		$run = $this->registration(registration: ['refresh' => ['method' => 'PATCH', 'path' => '/hooks/{{ id }}']], ids: []);

		$this->assertSame(['outcome' => 'kept'], $this->refresher()->refresh(run: $run, context: []));
		$this->assertSame([], $this->sent);
	}//end testNoKeptIdsIsKept()

	/**
	 * The refresher over real templates and recorded source requests.
	 *
	 * @return WebhookRefresh
	 */
	private function refresher(): WebhookRefresh {
		$requests = $this->createMock(SourceRequests::class);
		$requests->method('send')->willReturnCallback(
			function (ObjectEntity $source, array $request): array {
				$this->sent[] = $request;
				return ($this->answers[(string) ($request['path'] ?? '')] ?? ['status' => 200, 'body' => [], 'error' => '']);
			}
		);

		return new WebhookRefresh(requests: $requests, templates: new WebhookTemplates());
	}//end refresher()

	/**
	 * A registration being ensured, with its request templates and kept ids.
	 *
	 * @param array<string, mixed>  $registration The `create`, `read`, `refresh` and `delete` templates.
	 * @param array<string, string> $ids          The kept ids by key.
	 *
	 * @return WebhookRun
	 */
	private function registration(array $registration, array $ids): WebhookRun {
		return new WebhookRun(source: new ObjectEntity(), webhook: ['registration' => $registration, 'state' => ['ids' => $ids]]);
	}//end registration()

	/**
	 * The requests sent as `METHOD path` lines.
	 *
	 * @return array<int, string>
	 */
	private function sentLines(): array {
		return array_map(static fn (array $request): string => $request['method'].' '.$request['path'], $this->sent);
	}//end sentLines()
}//end class

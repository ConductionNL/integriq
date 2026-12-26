<?php

/**
 * Tests for WebhookRefresh.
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

use OCA\Integriq\Service\SourceWebhook\SourceRequests;
use OCA\Integriq\Service\SourceWebhook\WebhookRefresh;
use OCA\Integriq\Service\SourceWebhook\WebhookRun;
use OCA\Integriq\Service\SourceWebhook\WebhookTemplates;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;

/**
 * A kept registration is refreshed when `refresh.when` holds on its `read` answer, or always without a condition.
 *
 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
 */
final class WebhookRefreshTest extends TestCase {

	/**
	 * The requests sent, in order.
	 *
	 * @var list<array<string, mixed>>
	 */
	public array $sent = [];

	/**
	 * Without a refresh request the registration is kept and nothing is sent.
	 *
	 * @return void
	 */
	public function testWithoutARefreshRequestItIsKept(): void {
		$refresh = new WebhookRefresh(requests: $this->requests(answers: []), templates: new WebhookTemplates());
		$run     = $this->registration(registration: [], ids: ['push' => 'a']);

		$this->assertSame(expected: ['outcome' => 'kept'], actual: $refresh->refresh(run: $run, context: []));
		$this->assertSame(expected: [], actual: $this->sent);
	}//end testWithoutARefreshRequestItIsKept()

	/**
	 * Without a condition every kept id is refreshed, its id rendered into the path.
	 *
	 * @return void
	 */
	public function testWithoutAConditionEveryIdIsRefreshed(): void {
		$refresh = new WebhookRefresh(requests: $this->requests(answers: []), templates: new WebhookTemplates());
		$renew   = ['refresh' => ['method' => 'PUT', 'path' => '/hooks/{{ id }}/renew']];
		$run     = $this->registration(registration: $renew, ids: ['push' => 'a', 'tag' => 'b']);

		$this->assertSame(expected: ['outcome' => 'refreshed'], actual: $refresh->refresh(run: $run, context: []));
		$this->assertSame(expected: ['/hooks/a/renew', '/hooks/b/renew'], actual: array_column($this->sent, 'path'));
	}//end testWithoutAConditionEveryIdIsRefreshed()

	/**
	 * With a condition only the id whose read answer matches it is refreshed.
	 *
	 * @return void
	 */
	public function testOnlyTheIdWhoseReadAnswerMatchesIsRefreshed(): void {
		$answers = [
			'/hooks/a' => ['status' => 200, 'body' => ['state' => ['active' => false]], 'error' => ''],
			'/hooks/b' => ['status' => 200, 'body' => ['state' => ['active' => true]], 'error' => ''],
		];
		$refresh = new WebhookRefresh(requests: $this->requests(answers: $answers), templates: new WebhookTemplates());
		$run     = $this->registration(registration: $this->conditional(), ids: ['push' => 'a', 'tag' => 'b']);

		$this->assertSame(expected: ['outcome' => 'refreshed'], actual: $refresh->refresh(run: $run, context: []));
		$this->assertSame(expected: ['/hooks/a', '/hooks/a/renew', '/hooks/b'], actual: array_column($this->sent, 'path'));
	}//end testOnlyTheIdWhoseReadAnswerMatchesIsRefreshed()

	/**
	 * A read that fails refreshes nothing, and no matching answer keeps the registration.
	 *
	 * @return void
	 */
	public function testAFailedOrNonMatchingReadKeepsIt(): void {
		$answers = [
			'/hooks/a' => ['status' => 500, 'body' => ['state' => ['active' => false]], 'error' => 'Server error'],
			'/hooks/b' => ['status' => 200, 'body' => ['state' => ['active' => true]], 'error' => ''],
		];
		$refresh = new WebhookRefresh(requests: $this->requests(answers: $answers), templates: new WebhookTemplates());
		$run     = $this->registration(registration: $this->conditional(), ids: ['push' => 'a', 'tag' => 'b']);

		$this->assertSame(expected: ['outcome' => 'kept'], actual: $refresh->refresh(run: $run, context: []));
		$this->assertSame(expected: ['/hooks/a', '/hooks/b'], actual: array_column($this->sent, 'path'));
	}//end testAFailedOrNonMatchingReadKeepsIt()

	/**
	 * A refresh when the hook's `state.active` reads false, read from `/hooks/{{ id }}`.
	 *
	 * @return array<string, mixed>
	 */
	private function conditional(): array {
		return [
			'read'    => ['method' => 'GET', 'path' => '/hooks/{{ id }}'],
			'refresh' => ['method' => 'PUT', 'path' => '/hooks/{{ id }}/renew', 'when' => ['path' => 'state.active', 'equals' => false]],
		];
	}//end conditional()

	/**
	 * A registration with its request templates and kept ids.
	 *
	 * @param array<string, mixed>  $registration The request templates.
	 * @param array<string, string> $ids          The kept ids by key.
	 *
	 * @return WebhookRun
	 */
	private function registration(array $registration, array $ids): WebhookRun {
		return new WebhookRun(source: new ObjectEntity(), webhook: ['registration' => $registration, 'state' => ['ids' => $ids]]);
	}//end registration()

	/**
	 * A source that answers by path and records what it was sent.
	 *
	 * @param array<string, array{status: int, body: array<mixed>, error: string}> $answers The answer per path.
	 *
	 * @return SourceRequests
	 */
	private function requests(array $answers): SourceRequests {
		$test = $this;
		return new class($answers, $test) implements SourceRequests {
			/**
			 * Constructor.
			 *
			 * @param array<string, array<string, mixed>> $answers The answer per path.
			 * @param WebhookRefreshTest                  $test    Records the requests.
			 */
			public function __construct(private readonly array $answers, private readonly WebhookRefreshTest $test) {
			}//end __construct()

			/**
			 * Records the request and answers it.
			 *
			 * @param ObjectEntity         $source  The source.
			 * @param array<string, mixed> $request The request.
			 *
			 * @return array{status: int, body: array<mixed>, error: string}
			 */
			public function send(ObjectEntity $source, array $request): array {
				$this->test->sent[] = $request;
				return ($this->answers[$request['path']] ?? ['status' => 200, 'body' => [], 'error' => '']);
			}//end send()
		};
	}//end requests()
}//end class

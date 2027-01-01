<?php

/**
 * Tests for WebhookDeletes.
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
use OCA\Integriq\Service\SourceWebhook\WebhookDeletes;
use OCA\Integriq\Service\SourceWebhook\WebhookRun;
use OCA\Integriq\Service\SourceWebhook\WebhookTemplates;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;

/**
 * Deleting registrations at the provider, and the outcome of an undone registration.
 *
 * @spec openspec/changes/fix-webhook-registration-paths-and-refusals/specs/source-webhooks/spec.md#requirement-a-provider-secret-is-stored-by-credential-name-or-the-registration-is-undone
 */
final class WebhookDeletesTest extends TestCase {

	/**
	 * The requests sent, in order.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $sent = [];

	/**
	 * A delete per id renders the id into the path; a refused delete is left, a gone one (404) is not.
	 *
	 * @return void
	 */
	public function testEachIdIsDeletedAndOnlyARealRefusalIsLeft(): void {
		$answers = [
			'/hooks/a' => ['status' => 204, 'body' => [], 'error' => ''],
			'/hooks/b' => ['status' => 404, 'body' => [], 'error' => 'Not found'],
			'/hooks/c' => ['status' => 403, 'body' => [], 'error' => 'Forbidden'],
		];
		$deletes = new WebhookDeletes(requests: $this->requests(answers: $answers), templates: new WebhookTemplates());

		$left = $deletes->all(run: $this->registration(), ids: ['push' => 'a', 'tag' => 'b', 'issue' => 'c'], variables: []);

		$this->assertSame(expected: ['issue' => 'c'], actual: $left);
		$this->assertSame(expected: ['/hooks/a', '/hooks/b', '/hooks/c'], actual: array_column($this->sent, 'path'));
		$this->assertSame(expected: ['DELETE', 'DELETE', 'DELETE'], actual: array_column($this->sent, 'method'));
	}//end testEachIdIsDeletedAndOnlyARealRefusalIsLeft()

	/**
	 * No ids send nothing and leave nothing.
	 *
	 * @return void
	 */
	public function testNoIdsSendNothing(): void {
		$deletes = new WebhookDeletes(requests: $this->requests(answers: []), templates: new WebhookTemplates());

		$this->assertSame(expected: [], actual: $deletes->all(run: $this->registration(), ids: [], variables: []));
		$this->assertSame(expected: [], actual: $this->sent);
	}//end testNoIdsSendNothing()

	/**
	 * An undone registration says whether the provider refused removing one.
	 *
	 * @return void
	 */
	public function testAFailedStoreNamesARefusedRemoval(): void {
		$deletes = new WebhookDeletes(requests: $this->requests(answers: []), templates: new WebhookTemplates());

		$clean   = $deletes->failedStore(left: []);
		$refused = $deletes->failedStore(left: ['push' => 'a']);

		$this->assertSame(expected: 'secret-store-failed', actual: $clean['outcome']);
		$this->assertSame(expected: 'secret-store-failed', actual: $refused['outcome']);
		$this->assertStringContainsString(needle: 'were removed again', haystack: $clean['error']);
		$this->assertStringContainsString(needle: 'refused removing', haystack: $refused['error']);
	}//end testAFailedStoreNamesARefusedRemoval()

	/**
	 * A registration whose delete request renders its id into the path.
	 *
	 * @return WebhookRun
	 */
	private function registration(): WebhookRun {
		return new WebhookRun(
			source: new ObjectEntity(),
			webhook: ['registration' => ['delete' => ['method' => 'DELETE', 'path' => '/hooks/{{ id }}']]]
		);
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
			 * @param WebhookDeletesTest                  $test    Records the requests.
			 */
			public function __construct(private readonly array $answers, private readonly WebhookDeletesTest $test) {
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
				$this->test->record(request: $request);
				return ($this->answers[$request['path']] ?? ['status' => 500, 'body' => [], 'error' => 'unexpected']);
			}//end send()
		};
	}//end requests()

	/**
	 * Keep one sent request.
	 *
	 * @param array<string, mixed> $request The request.
	 *
	 * @return void
	 */
	public function record(array $request): void {
		$this->sent[] = $request;
	}//end record()
}//end class

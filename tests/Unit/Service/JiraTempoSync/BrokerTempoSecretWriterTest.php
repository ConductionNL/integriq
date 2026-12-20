<?php

/**
 * The Tempo secret writer over the credential broker.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\JiraTempoSync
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

namespace OCA\Integriq\Tests\Unit\Service\JiraTempoSync;

use OCA\Integriq\Service\JiraTempoSync\BrokerTempoSecretWriter;
use OCA\OpenRegister\Service\Credential\InjectableSecretRequest;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * REQ-JTS-016: the subscriptions' secrets are written over the broker credential as one JSON object, as integriq.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-worklogs-arrive-by-webhook-req-jts-016
 */
class BrokerTempoSecretWriterTest extends TestCase {
	/**
	 * The secrets go to rewriteInjectable as a JSON object under integriq's app id; a refusal answers false.
	 *
	 * @return void
	 */
	public function testTheSecretsAreRewrittenInPlace(): void {
		$broker = new class {
			/**
			 * The writes seen.
			 *
			 * @var list<array{0: InjectableSecretRequest, 1: string}>
			 */
			public array $writes = [];

			/**
			 * Whether to refuse.
			 *
			 * @var bool
			 */
			public bool $refuse = false;

			/**
			 * Record a rewrite.
			 *
			 * @param InjectableSecretRequest $request The request.
			 * @param string                  $secret  The secret.
			 *
			 * @return void
			 */
			public function rewriteInjectable(InjectableSecretRequest $request, string $secret): void {
				if ($this->refuse === true) {
					throw new RuntimeException('refused');
				}

				$this->writes[] = [$request, $secret];
			}//end rewriteInjectable()
		};
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturn($broker);
		$writer = new BrokerTempoSecretWriter(container: $container);

		self::assertTrue(condition: $writer->write(credentialId: 'credential-2', secrets: ['worklog.created' => 's-1']));
		self::assertSame(expected: ['credential-2', 'integriq'], actual: [$broker->writes[0][0]->credentialId, $broker->writes[0][0]->appId]);
		self::assertSame(expected: '{"worklog.created":"s-1"}', actual: $broker->writes[0][1]);

		self::assertFalse(condition: $writer->write(credentialId: ' ', secrets: ['worklog.created' => 's-1']));
		$broker->refuse = true;
		self::assertFalse(condition: $writer->write(credentialId: 'credential-2', secrets: ['worklog.created' => 's-1']));
		self::assertCount(expectedCount: 1, haystack: $broker->writes);
	}//end testTheSecretsAreRewrittenInPlace()
}//end class

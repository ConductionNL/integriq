<?php

/**
 * RegistrationRulesTest: required variables and explained refusals come from the package.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\SourceWebhook
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\SourceWebhook;

use OCA\Integriq\Service\SourceWebhook\RegistrationRules;
use OCA\Integriq\Service\SourceWebhook\WebhookRun;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 *
 * @spec openspec/changes/fix-webhook-registration-paths-and-refusals/specs/source-webhooks/spec.md#requirement-a-registration-with-an-empty-required-variable-is-refused
 */
#[CoversClass(\OCA\Integriq\Service\SourceWebhook\RegistrationRules::class)]
final class RegistrationRulesTest extends TestCase {

	/**
	 * A run over a registration.
	 *
	 * @param array<string, mixed> $registration The registration configuration.
	 *
	 * @return WebhookRun
	 */
	private static function webhookRun(array $registration): WebhookRun {
		return new WebhookRun(source: new ObjectEntity(), webhook: ['registration' => $registration]);
	}//end webhookRun()

	/**
	 * Without `requires` nothing is missing; an empty string, list or absent value is.
	 *
	 * @return void
	 */
	public function testTheFirstEmptyRequiredVariableIsNamed(): void {
		$rules = new RegistrationRules();

		self::assertSame('', $rules->missingVariable(run: self::webhookRun(registration: []), variables: []));
		self::assertSame('site', $rules->missingVariable(run: self::webhookRun(registration: ['requires' => ['projects', 'site']]), variables: ['projects' => ['A'], 'site' => '']));
		self::assertSame('projects', $rules->missingVariable(run: self::webhookRun(registration: ['requires' => ['projects']]), variables: []));
		self::assertSame('', $rules->missingVariable(run: self::webhookRun(registration: ['requires' => ['projects']]), variables: ['projects' => ['A']]));
	}//end testTheFirstEmptyRequiredVariableIsNamed()

	/**
	 * A refusal reads only a text explanation for the exact status.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/fix-webhook-registration-paths-and-refusals/specs/source-webhooks/spec.md#requirement-a-refused-registration-explains-itself-from-configuration
	 */
	public function testARefusalIsExplainedOnlyByText(): void {
		$rules = new RegistrationRules();
		$run   = self::webhookRun(registration: ['refusals' => ['403' => 'Needs permission.', '409' => ['x']]]);

		self::assertSame('Needs permission.', $rules->refusalFor(run: $run, status: 403));
		self::assertSame('', $rules->refusalFor(run: $run, status: 409));
		self::assertSame('', $rules->refusalFor(run: $run, status: 500));
	}//end testARefusalIsExplainedOnlyByText()
}//end class

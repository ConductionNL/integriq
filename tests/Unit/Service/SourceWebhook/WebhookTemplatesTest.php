<?php

/**
 * A webhook request is rendered through a sandboxed template: only the allowed tags and filters work.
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

use OCA\Integriq\Service\SourceWebhook\WebhookTemplates;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Twig\Error\SyntaxError;
use Twig\Sandbox\SecurityNotAllowedFilterError;

/**
 * Rendering of the strings of a webhook request, nested ones included.
 */
#[CoversClass(WebhookTemplates::class)]
final class WebhookTemplatesTest extends TestCase {

	// phpcs:disable PEAR.Commenting.FunctionComment.Missing -- arrange/act/assert PHPUnit conventions.

	public function testStringsAreRenderedWithTheContext(): void {
		$rendered = (new WebhookTemplates())->render(
			request: ['url' => 'https://example.test/hooks/{{ id }}'],
			context: ['id' => 7]
		);

		$this->assertSame(expected: ['url' => 'https://example.test/hooks/7'], actual: $rendered);
	}//end testStringsAreRenderedWithTheContext()

	public function testNestedArraysAreRenderedToo(): void {
		$rendered = (new WebhookTemplates())->render(
			request: ['headers' => ['X-Name' => '{{ name|upper }}', 'X-Tags' => "{{ tags|join(',') }}"]],
			context: ['name' => 'ada', 'tags' => ['a', 'b']]
		);

		$this->assertSame(expected: ['headers' => ['X-Name' => 'ADA', 'X-Tags' => 'a,b']], actual: $rendered);
	}//end testNestedArraysAreRenderedToo()

	public function testValuesThatAreNotStringsAreLeftAlone(): void {
		$request = ['retries' => 3, 'verify' => true, 'timeout' => 1.5, 'note' => null];

		$this->assertSame(expected: $request, actual: (new WebhookTemplates())->render(request: $request, context: []));
	}//end testValuesThatAreNotStringsAreLeftAlone()

	public function testAnUnknownVariableRendersEmptyInsteadOfFailing(): void {
		$rendered = (new WebhookTemplates())->render(request: ['body' => 'id={{ missing }}'], context: []);

		$this->assertSame(expected: ['body' => 'id='], actual: $rendered);
	}//end testAnUnknownVariableRendersEmptyInsteadOfFailing()

	public function testTheValueIsNotHtmlEscaped(): void {
		$rendered = (new WebhookTemplates())->render(request: ['body' => '{{ text }}'], context: ['text' => 'a & <b>']);

		$this->assertSame(expected: ['body' => 'a & <b>'], actual: $rendered);
	}//end testTheValueIsNotHtmlEscaped()

	public function testAFilterOutsideTheAllowListIsRefused(): void {
		$this->expectException(exception: SecurityNotAllowedFilterError::class);

		(new WebhookTemplates())->render(request: ['body' => '{{ name|raw }}'], context: ['name' => 'x']);
	}//end testAFilterOutsideTheAllowListIsRefused()

	public function testNoFunctionCanBeCalled(): void {
		$this->expectException(exception: SyntaxError::class);

		(new WebhookTemplates())->render(request: ['body' => '{{ dump() }}'], context: []);
	}//end testNoFunctionCanBeCalled()
}//end class

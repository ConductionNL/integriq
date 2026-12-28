<?php

/**
 * Unit tests for SynchronizationRunConfigForm: the five config fields of the
 * synchronization-run flow step, their keys, types and required flags, and
 * that every label and help text goes through the translator.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Flow;

use OCA\Integriq\Flow\SynchronizationRunConfigForm;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Integriq\Flow\SynchronizationRunConfigForm::class)]
class SynchronizationRunConfigFormTest extends TestCase {

	private function form(): SynchronizationRunConfigForm {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text): string => 'nl:' . $text);

		return new SynchronizationRunConfigForm($l10n);
	}

	public function testFieldsAreInFormOrder(): void {
		$keys = array_column($this->form()->fields(), 'key');

		$this->assertSame(['synchronization', 'force', 'output', 'maxItems', 'onError'], $keys);
	}

	public function testFieldTypes(): void {
		$types = array_column($this->form()->fields(), 'type', 'key');

		$this->assertSame(
			[
				'synchronization' => 'select',
				'force' => 'boolean',
				'output' => 'text',
				'maxItems' => 'number',
				'onError' => 'text',
			],
			$types
		);
	}

	public function testOnlyTheSynchronizationIsRequiredAndItLoadsItsOptions(): void {
		$fields = array_column($this->form()->fields(), null, 'key');

		$this->assertTrue($fields['synchronization']['required']);
		$this->assertSame(
			'/apps/openregister/api/objects/integriq/synchronization',
			$fields['synchronization']['optionsFrom']
		);
		foreach (['force', 'output', 'maxItems', 'onError'] as $key) {
			$this->assertArrayNotHasKey('required', $fields[$key], $key);
		}
	}

	public function testLabelsAndHelpAreTranslated(): void {
		foreach ($this->form()->fields() as $field) {
			$this->assertStringStartsWith('nl:', $field['label'], $field['key']);
			$this->assertStringStartsWith('nl:', $field['help'], $field['key']);
		}
	}

	public function testOnErrorHelpNamesTheThreeModes(): void {
		$fields = array_column($this->form()->fields(), null, 'key');

		foreach (['stop', 'continue', 'dead_letter'] as $mode) {
			$this->assertStringContainsString('"' . $mode . '"', $fields['onError']['help']);
		}
	}
}

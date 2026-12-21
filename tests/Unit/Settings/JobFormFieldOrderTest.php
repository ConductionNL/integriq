<?php

/**
 * The job form's field sequence comes from the effective `job` schema.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Settings
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/specs/endpoint-job-editor-ui/spec.md#requirement-job-form-fields-req-epjobui-002
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Settings;

use PHPUnit\Framework\TestCase;

/**
 * Every authorable job property carries an `order` in the effective register,
 * and sorting on it gives the sequence the Jobs form renders.
 */
final class JobFormFieldOrderTest extends TestCase {

	/**
	 * The `job` schema of the effective register: the base descriptor with every
	 * fragment merged over it in file order, as InitializeRegister does.
	 *
	 * @return array<string, mixed>
	 */
	private function jobSchema(): array {
		$root = dirname(__DIR__, 3);
		$descriptor = json_decode((string)file_get_contents($root . '/lib/Settings/integriq_register.json'), true);

		$fragments = glob($root . '/lib/Settings/register.d/*.json');
		sort($fragments);
		foreach ($fragments as $fragmentPath) {
			$fragment = json_decode((string)file_get_contents($fragmentPath), true);
			if (is_array($fragment) === true) {
				$descriptor = $this->deepMerge(base: $descriptor, overlay: $fragment);
			}
		}

		return $descriptor['components']['schemas']['job'];

	}//end jobSchema()

	/**
	 * Recursive deep merge, mirroring InitializeRegister::deepMergeConfig().
	 *
	 * @param array<mixed> $base    The base.
	 * @param array<mixed> $overlay The overlay.
	 *
	 * @return array<mixed> The merged result.
	 */
	private function deepMerge(array $base, array $overlay): array {
		foreach ($overlay as $key => $value) {
			if (is_array($value) === true && isset($base[$key]) === true && is_array($base[$key]) === true) {
				$baseIsList = ($base[$key] === [] || array_keys($base[$key]) === range(0, (count($base[$key]) - 1)));
				$overlayIsList = ($value === [] || array_keys($value) === range(0, (count($value) - 1)));
				if ($baseIsList === true && $overlayIsList === true) {
					$base[$key] = array_merge($base[$key], $value);
				} else {
					$base[$key] = $this->deepMerge(base: $base[$key], overlay: $value);
				}
			} else {
				$base[$key] = $value;
			}
		}

		return $base;

	}//end deepMerge()

	/**
	 * Name, description, job class, interval, the four scheduling flags,
	 * schedule-after, user id, log retention and error retention: in that order,
	 * by the schema's `order`, not alphabetically.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/endpoint-job-editor-ui/spec.md#scenario-every-authorable-property-is-on-the-form
	 */
	public function testEveryAuthorablePropertyIsOrderedOnTheForm(): void {
		$ordered = [];
		foreach ($this->jobSchema()['properties'] as $name => $property) {
			if (is_array($property) === true && isset($property['order']) === true) {
				$ordered[$name] = (int)$property['order'];
			}
		}

		asort($ordered);
		$expected = [
			'name',
			'description',
			'jobClass',
			'interval',
			'timeSensitive',
			'allowParallelRuns',
			'isEnabled',
			'singleRun',
			'scheduleAfter',
			'userId',
			'logRetention',
			'errorRetention',
		];

		// Later changes add their own fields (the calendar schedule); the
		// authorable properties keep this relative sequence among them.
		$this->assertSame(
			expected: $expected,
			actual: array_values(array_intersect(array_keys($ordered), $expected))
		);
		$this->assertCount(expectedCount: count(array_unique($ordered)), haystack: $ordered, message: 'No two fields share an order.');

	}//end testEveryAuthorablePropertyIsOrderedOnTheForm()
}//end class

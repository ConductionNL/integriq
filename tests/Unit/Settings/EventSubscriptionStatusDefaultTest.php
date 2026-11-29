<?php

/**
 * A new event subscription starts active.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Settings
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

namespace OCA\Integriq\Tests\Unit\Settings;

use PHPUnit\Framework\TestCase;

/**
 * `EventService::hasActiveSubscriptions()` and `activeSubscriptions()` read
 * only subscriptions whose `status` is `active`. Neither the subscribe route
 * nor the Webhooks page sends a status, so before the schema declared a
 * default every new subscription was stored with none and never received an
 * event: walked live on Nextcloud 34, a Forms submission reached the listener
 * and stopped at the firehose gate. OpenRegister fills a declared default on
 * create, so the default is the one place that covers both paths.
 *
 * @spec openspec/specs/events-cloudevents/spec.md
 * @spec openspec/changes/archive/2026-11-29-nextcloud-event-hub-verification/tasks.md#task-1-confirm-tablesforms-event-class-names-on-a-live-instance
 */
class EventSubscriptionStatusDefaultTest extends TestCase {
	/**
	 * The event_subscription status property as the register declares it.
	 *
	 * @return array<string, mixed>
	 */
	private function statusProperty(): array {
		$path = (__DIR__ . '/../../../lib/Settings/integriq_register.json');
		$this->assertFileExists(filename: $path);

		$register = json_decode(file_get_contents($path), true);
		$this->assertIsArray(actual: $register, message: 'the register must be readable JSON');

		$status = ($register['components']['schemas']['event_subscription']['properties']['status'] ?? null);
		$this->assertIsArray(actual: $status, message: 'event_subscription.status must exist');

		return $status;
	}//end statusProperty()

	/**
	 * A subscription saved without a status is stored as active.
	 *
	 * @return void
	 */
	public function testANewSubscriptionDefaultsToActive(): void {
		$this->assertSame(expected: 'active', actual: ($this->statusProperty()['default'] ?? null));
	}//end testANewSubscriptionDefaultsToActive()

	/**
	 * The default is the exact value the dispatch reads filter on.
	 *
	 * Read from the source, so renaming the filter value without the default
	 * (or the other way round) fails here.
	 *
	 * @return void
	 */
	public function testTheDefaultIsTheStatusDispatchReads(): void {
		$path = (__DIR__ . '/../../../lib/Service/EventService.php');
		$this->assertFileExists(filename: $path);

		$source = file_get_contents($path);
		$count  = preg_match_all(
			"/'schema' => 'event_subscription',\\s*'status' => '([a-z]+)'/",
			$source,
			$matches
		);

		$this->assertGreaterThanOrEqual(
			expected: 2,
			actual: $count,
			message: 'hasActiveSubscriptions() and activeSubscriptions() both filter on status'
		);
		foreach ($matches[1] as $read) {
			$this->assertSame(expected: $this->statusProperty()['default'], actual: $read);
		}
	}//end testTheDefaultIsTheStatusDispatchReads()
}//end class

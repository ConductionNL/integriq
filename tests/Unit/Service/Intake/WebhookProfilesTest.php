<?php

/**
 * Tests for the instance lookups of the fixed webhook profiles.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Intake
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

namespace OCA\Integriq\Tests\Unit\Service\Intake;

use OCA\Integriq\Service\Intake\IntakeGroupsInterface;
use OCA\Integriq\Service\Intake\WebhookProfiles;
use OCA\Integriq\Service\Intake\WebhookProfilesInterface;
use OCA\Integriq\Tests\Helpers\RegisterSchemaValidator;
use PHPUnit\Framework\TestCase;

/**
 * Injected callers get the same profiles the static lookups give.
 */
class WebhookProfilesTest extends TestCase {

	/**
	 * The profile list matches, key for key.
	 *
	 * @return void
	 */
	public function testProfilesMatchTheStaticList(): void {
		$profiles = new WebhookProfiles();

		$this->assertInstanceOf(WebhookProfilesInterface::class, $profiles);
		$this->assertEquals(expected: WebhookProfiles::all(), actual: $profiles->profiles());
		$this->assertArrayHasKey(WebhookProfilesInterface::PEPPOL, $profiles->profiles());

	}//end testProfilesMatchTheStaticList()

	/**
	 * Lookups by authorization type, intake channel and alert channel match.
	 *
	 * @return void
	 */
	public function testLookupsMatchTheStaticLookups(): void {
		$profiles = new WebhookProfiles();

		$this->assertEquals(
			expected: WebhookProfiles::byAuthorizationType(authorizationType: 'PEPPOL-WEBHOOK'),
			actual: $profiles->forAuthorizationType(authorizationType: 'PEPPOL-WEBHOOK')
		);
		$this->assertEquals(
			expected: WebhookProfiles::byAuthorizationType(authorizationType: WebhookProfiles::INTAKE_CHANNEL_PREFIX . 'teams'),
			actual: $profiles->forAuthorizationType(authorizationType: WebhookProfiles::INTAKE_CHANNEL_PREFIX . 'teams')
		);
		$this->assertNull($profiles->forAuthorizationType(authorizationType: 'unknown'));

		$channel = WebhookProfiles::peppol()->channel;
		$this->assertEquals(expected: WebhookProfiles::byChannel(channel: $channel), actual: $profiles->forChannel(channel: $channel));
		$this->assertNull($profiles->forChannel(channel: 'no-such-channel'));

	}//end testLookupsMatchTheStaticLookups()

	/**
	 * Each CloudEvents source has its own profile, found by its authorization type in any case.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-20-cloudevents-receiver/specs/events-cloudevents/spec.md#requirement-outside-systems-shall-send-cloudevents-to-a-receiver-that-checks-and-routes-them-req-017
	 */
	public function testEachCloudEventsSourceHasItsOwnProfile(): void {
		$profile = WebhookProfiles::byAuthorizationType(authorizationType: 'CloudEvents-Source-WebShop');

		$this->assertNotNull($profile);
		$this->assertSame('cloudevents-source-webshop', $profile->authorizationType);
		$this->assertSame('event', $profile->schema);
		$this->assertSame(['create'], $profile->requiredActions);
		$this->assertNotEquals($profile, WebhookProfiles::byAuthorizationType(authorizationType: 'cloudevents-source-crm'));
		$this->assertNull(WebhookProfiles::byAuthorizationType(authorizationType: WebhookProfiles::CLOUDEVENTS_SOURCE_PREFIX));

	}//end testEachCloudEventsSourceHasItsOwnProfile()

	/**
	 * SMS delivery receipts have their own connection, read and update on sms_message, found by channel.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-30-sms-status-callback-on-the-consumer-model/specs/notifynl-sms-channel/spec.md#requirement-a-vendor-delivery-receipt-acts-as-the-sms-status-connections-account-req-smsp-006
	 */
	public function testSmsDeliveryReceiptsHaveTheirOwnConnection(): void {
		$profile = WebhookProfiles::all()[WebhookProfilesInterface::SMS_STATUS];

		$this->assertSame(expected: 'sms-status-webhook', actual: $profile->authorizationType);
		$this->assertSame(expected: 'sms_message', actual: $profile->schema);
		$this->assertSame(expected: ['read', 'update'], actual: $profile->requiredActions);
		$this->assertMatchesRegularExpression(pattern: '/^[a-z]+$/', string: $profile->channel, message: 'the alerts keep only a-z of a channel');
		$this->assertEquals(expected: $profile, actual: WebhookProfiles::byChannel(channel: $profile->channel));
		$this->assertNotSame(expected: WebhookProfiles::notifyNl()->channel, actual: $profile->channel);

	}//end testSmsDeliveryReceiptsHaveTheirOwnConnection()

	/**
	 * The SMS and Peppol logs are admin-written; their webhook accounts get the
	 * profile's rights from the group they join, and the merged register grants
	 * that group exactly those rights (INTEGRIQ-FIXES batch 7 parts 10 and 12, #2145).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/notifynl-sms-channel/spec.md#requirement-a-vendor-delivery-receipt-acts-as-the-sms-status-connections-account-req-smsp-006
	 */
	public function testAdminWrittenLogsGrantTheirWebhookAccountsThroughAGroup(): void {
		$expected = [
			WebhookProfilesInterface::NOTIFYNL => IntakeGroupsInterface::SMS_INTAKE,
			WebhookProfilesInterface::SMS_STATUS => IntakeGroupsInterface::SMS_INTAKE,
			WebhookProfilesInterface::PEPPOL => IntakeGroupsInterface::PEPPOL_INTAKE,
		];
		$schemas = RegisterSchemaValidator::descriptor()['components']['schemas'];

		foreach ($expected as $type => $group) {
			$profile = WebhookProfiles::all()[$type];
			$this->assertSame(expected: $group, actual: $profile->intakeGroup, message: $type);
			$this->assertContains(needle: $group, haystack: IntakeGroupsInterface::ALL, message: $group . ' is provisioned');

			$block = $schemas[$profile->schema]['authorization'];
			foreach (['create', 'update', 'delete'] as $action) {
				$this->assertContains(needle: 'admin', haystack: $block[$action], message: $profile->schema . ' ' . $action);
				$this->assertNotContains(needle: 'authenticated', haystack: $block[$action], message: $profile->schema . ' ' . $action);
			}

			foreach ($profile->requiredActions as $action) {
				$granted = ($action === 'read' && in_array('authenticated', $block['read'], true) === true) || in_array($group, $block[$action], true) === true;
				$this->assertTrue($granted, $type . ' account gets ' . $action . ' on ' . $profile->schema);
			}

			$this->assertNotContains(needle: $group, haystack: $block['delete'], message: $group . ' never deletes');
		}

	}//end testAdminWrittenLogsGrantTheirWebhookAccountsThroughAGroup()
}//end class

<?php

/**
 * Contract tests for the messaging source templates.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Settings
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/changes/connector-templates-not-sources/specs/connector-templates-not-sources/spec.md#requirement-a-fresh-install-seeds-no-sources-req-cts-001
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Settings;

use OCA\Integriq\Repair\InitializeRegister;
use OCA\Integriq\Service\CatalogRegistryService;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;
use ReflectionMethod;

/**
 * The SMS, WhatsApp and e-mail sources the OpenRegister message dispatch reaches
 * by slug are templates: each validates against the real source schema,
 * answers from its mock fixture, carries no credential, sits in the catalogue
 * under Messaging, and is no longer seeded by the register.
 */
class MessagingSourceTemplatesTest extends TestCase {

	/**
	 * The messaging template slugs.
	 *
	 * @return array<string, array{string}>
	 */
	public static function templates(): array {
		return [
			'cmcom-sms'          => ['cmcom-sms'],
			'messagebird-sms'    => ['messagebird-sms'],
			'twilio-sms'         => ['twilio-sms'],
			'whatsapp-cloud-api' => ['whatsapp-cloud-api'],
			'whatsapp-bsp'       => ['whatsapp-bsp'],
			'smtp-mail'          => ['smtp-mail'],
		];
	}//end templates()

	/**
	 * The register as InitializeRegister imports it: base plus every fragment.
	 *
	 * @return array<string, mixed>
	 */
	private static function mergedRegister(): array {
		$root = dirname(path: __DIR__, levels: 3);
		$base = (string)file_get_contents(filename: $root . '/lib/Settings/integriq_register.json');
		$descriptor = json_decode(json: $base, associative: true, flags: JSON_THROW_ON_ERROR);

		$merge = new ReflectionMethod(objectOrMethod: InitializeRegister::class, method: 'deepMergeConfig');
		$fragments = glob(pattern: $root . '/lib/Settings/register.d/*.json');
		sort(array: $fragments);
		foreach ($fragments as $fragmentPath) {
			$fragment = json_decode(json: (string)file_get_contents(filename: $fragmentPath), associative: true);
			if (is_array(value: $fragment) === false) {
				continue;
			}

			$descriptor = $merge->invoke(null, $descriptor, $fragment);
		}

		return $descriptor;
	}//end mergedRegister()

	/**
	 * The template file of one slug, decoded.
	 *
	 * @param string $slug The template slug.
	 *
	 * @return array<string, mixed>
	 */
	private static function template(string $slug): array {
		$path = dirname(path: __DIR__, levels: 3) . '/lib/Settings/connector-templates/messaging/' . $slug . '.json';
		self::assertFileExists(filename: $path);

		return json_decode(json: (string)file_get_contents(filename: $path), associative: true, flags: JSON_THROW_ON_ERROR);
	}//end template()

	/**
	 * The template's slug is the slug Instantiate creates, which the dispatch reaches.
	 *
	 * @param string $slug The template slug.
	 *
	 * @return void
	 */
	#[DataProvider('templates')]
	public function testTemplateCarriesTheSlugTheDispatchReaches(string $slug): void {
		$meta = self::template(slug: $slug)['x-template'];

		$this->assertSame(expected: $slug, actual: $meta['slug']);
		$this->assertSame(expected: 'curated', actual: $meta['tier']);
		$this->assertSame(expected: 'Messaging', actual: $meta['category']);
		$this->assertStringStartsWith(prefix: 'https://', string: $meta['verifiedAgainst']);
	}//end testTemplateCarriesTheSlugTheDispatchReaches()

	/**
	 * The template's source passes the real source schema.
	 *
	 * @param string $slug The template slug.
	 *
	 * @return void
	 */
	#[DataProvider('templates')]
	public function testTemplateValidatesAgainstTheSourceSchema(string $slug): void {
		$source = self::template(slug: $slug)['source'];
		$schema = self::mergedRegister()['components']['schemas']['source'];

		$result = (new Validator())->validate(
			json_decode(json: json_encode(value: $source, flags: JSON_THROW_ON_ERROR)),
			json_encode(value: $schema, flags: JSON_THROW_ON_ERROR)
		);
		$errors = [];
		if ($result->isValid() === false) {
			$errors = (new ErrorFormatter())->format(error: $result->error());
		}

		$this->assertSame(expected: [], actual: $errors);
	}//end testTemplateValidatesAgainstTheSourceSchema()

	/**
	 * The template ships disabled, keyed by API key, and answers from a mock
	 * fixture whose body carries a MOCK message id, so an instantiated source
	 * never reaches the real provider until an administrator turns mock off.
	 *
	 * @param string $slug The template slug.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/source-management/spec.md#scenario-smswhatsapp-sources-return-a-canned-send-success-in-mock-mode
	 * @spec openspec/specs/source-management/spec.md#scenario-sms-whatsapp-sources-return-a-canned-send-success-in-mock-mode
	 */
	#[DataProvider('templates')]
	public function testTemplateIsDormantAndAnswersFromItsMockFixture(string $slug): void {
		$source = self::template(slug: $slug)['source'];

		$this->assertFalse(condition: $source['isEnabled']);
		$this->assertSame(expected: 'apikey', actual: $source['auth']);
		$this->assertStringStartsWith(prefix: 'https://', string: $source['location']);
		$this->assertTrue(condition: $source['configuration']['mock'], message: $slug . ' is mock flagged.');
		$this->assertMatchesRegularExpression(
			pattern: '/MOCK/',
			string: json_encode(value: $source['configuration']['mockResponse'], flags: JSON_THROW_ON_ERROR),
			message: $slug . ' carries a mock message id.'
		);
	}//end testTemplateIsDormantAndAnswersFromItsMockFixture()

	/**
	 * Twilio's HTTP Basic pair is named by a credential reference with no sibling field, never written in the template.
	 *
	 * @return void
	 */
	public function testTwilioNamesItsBasicPairByCredentialReference(): void {
		$authentication = self::template(slug: 'twilio-sms')['source']['configuration']['authentication'];

		$this->assertSame(expected: ['credentialRef' => ['credentialName' => 'twilio-sms']], actual: $authentication);
	}//end testTwilioNamesItsBasicPairByCredentialReference()

	/**
	 * The register no longer seeds the source (REQ-CTS-001).
	 *
	 * @param string $slug The template slug.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/source-management/spec.md#scenario-messaging-sources-materialise-on-install
	 * @spec openspec/specs/source-management/spec.md#scenario-messaging-seed-re-import-is-idempotent
	 */
	#[DataProvider('templates')]
	public function testTheRegisterDoesNotSeedIt(string $slug): void {
		foreach ((self::mergedRegister()['components']['objects'] ?? []) as $object) {
			$this->assertNotSame(expected: $slug, actual: ($object['@self']['slug'] ?? null), message: $slug . ' is still seeded by the register');
		}
	}//end testTheRegisterDoesNotSeedIt()

	/**
	 * The catalogue lists the template under Messaging.
	 *
	 * @param string $slug The template slug.
	 *
	 * @return void
	 */
	#[DataProvider('templates')]
	public function testTemplateIsListedUnderMessaging(string $slug): void {
		$overrides = (new ReflectionClassConstant(class: CatalogRegistryService::class, constant: 'SLUG_CATEGORY_OVERRIDES'))->getValue();

		$this->assertSame(expected: 'Messaging', actual: ($overrides[$slug] ?? null));
	}//end testTemplateIsListedUnderMessaging()
}//end class

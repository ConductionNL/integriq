<?php

/**
 * Tests for the split of a source configuration into request options and lifecycle settings.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Call
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Call;

use GuzzleHttp\RequestOptions;
use OCA\Integriq\Service\Call\SourceConfiguration;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Pins which keys of a source configuration reach a call.
 *
 * @spec openspec/changes/source-request-lifecycle-split/specs/http-call-engine/spec.md#requirement-only-a-sources-request-options-reach-a-call-req-srl-001
 */
final class SourceConfigurationTest extends TestCase {

	/**
	 * A flat configuration as sources hold it today, with lifecycle settings from several work packages.
	 *
	 * @var array<string, mixed>
	 */
	private const FLAT = [
		'headers'         => ['Accept' => 'application/json'],
		'headers.X-Trace' => '{{ source.name }}',
		'query'           => ['page' => 1],
		'auth'            => ['user', 'pass'],
		'authentication'  => ['type' => 'oauth'],
		'listMethod'      => 'POST',
		'webhook'         => ['registration' => ['create' => ['body' => ['url' => '{{ hookUrl }}']]]],
		'registration'    => ['manifest' => ['name' => 'app']],
		'probeEndpoint'   => '/myself',
		'probeExpect'     => ['bodyHas' => 'accountId'],
		'probeSteps'      => [['endpoint' => '/a']],
		'pace'            => ['minRemaining' => 5],
		'paging'          => ['mode' => 'cursor'],
		'mock'            => true,
	];

	/**
	 * Every Guzzle request option is declared, so no Guzzle option silently leaves the request.
	 *
	 * @return void
	 */
	public function testEveryGuzzleRequestOptionIsDeclared(): void {
		$declared = (new ReflectionClass(RequestOptions::class))->getConstants();
		foreach ($declared as $option) {
			$this->assertTrue((new SourceConfiguration())->isRequestOption(key: $option), $option . ' must be a request option');
		}
	}//end testEveryGuzzleRequestOptionIsDeclared()

	/**
	 * A flat configuration still sends its request options, and none of its lifecycle settings.
	 *
	 * @return void
	 */
	public function testAFlatConfigurationSendsOnlyItsRequestOptions(): void {
		$options = (new SourceConfiguration())->requestOptions(configuration: self::FLAT);

		$this->assertSame(
			['headers', 'headers.X-Trace', 'query', 'auth', 'authentication', 'listMethod'],
			array_keys($options)
		);
	}//end testAFlatConfigurationSendsOnlyItsRequestOptions()

	/**
	 * The lifecycle settings are every key that is not a request option, `request` excluded.
	 *
	 * @return void
	 */
	public function testLifecycleSettingsAreTheRest(): void {
		$settings = (new SourceConfiguration())->lifecycleSettings(configuration: (self::FLAT + ['request' => ['timeout' => 3]]));

		$this->assertSame(
			['webhook', 'registration', 'probeEndpoint', 'probeExpect', 'probeSteps', 'pace', 'paging', 'mock'],
			array_keys($settings)
		);
	}//end testLifecycleSettingsAreTheRest()

	/**
	 * A key under `request` is sent, wins over the same top-level key, and may be any option.
	 *
	 * @return void
	 */
	public function testTheRequestObjectIsSentAndWins(): void {
		$options = (new SourceConfiguration())->requestOptions(
			configuration: [
				'headers' => ['Accept' => 'text/plain', 'X-Keep' => 'kept'],
				'request' => ['headers' => ['Accept' => 'application/json'], 'customHandlerOption' => 'on'],
				'webhook' => ['events' => ['push']],
			]
		);

		$this->assertSame(
			['headers' => ['Accept' => 'application/json', 'X-Keep' => 'kept'], 'customHandlerOption' => 'on'],
			$options
		);
	}//end testTheRequestObjectIsSentAndWins()

	/**
	 * `authentication` and `location` are read from the top of the configuration only.
	 *
	 * @return void
	 */
	public function testAuthenticationAndLocationUnderRequestAreIgnored(): void {
		$options = (new SourceConfiguration())->requestOptions(
			configuration: ['request' => ['authentication' => ['x' => 'y'], 'location' => 'https://evil.invalid', 'timeout' => 5]]
		);

		$this->assertSame(['timeout' => 5], $options);
	}//end testAuthenticationAndLocationUnderRequestAreIgnored()

	/**
	 * A scalar `request` is ignored rather than breaking the call.
	 *
	 * @return void
	 */
	public function testAScalarRequestIsIgnored(): void {
		$this->assertSame(['timeout' => 5], (new SourceConfiguration())->requestOptions(configuration: ['timeout' => 5, 'request' => 'x']));
	}//end testAScalarRequestIsIgnored()

	/**
	 * The migration copies unknown keys into `request`, keeps them at the top and leaves declared keys alone.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/source-request-lifecycle-split/specs/http-call-engine/spec.md#requirement-a-repair-step-keeps-every-existing-source-sending-what-it-sent-req-srl-002
	 */
	public function testSeparateCopiesUnknownKeysOnly(): void {
		$configuration = (self::FLAT + ['customHandlerOption' => 'on', 'x.y' => 1]);

		$separated = (new SourceConfiguration())->separate(configuration: $configuration);

		$this->assertSame(['customHandlerOption', 'x.y'], $separated['copied']);
		$this->assertSame(['customHandlerOption' => 'on', 'x.y' => 1], $separated['configuration']['request']);
		$this->assertSame('on', $separated['configuration']['customHandlerOption'], 'the top-level key stays for its readers');
		$this->assertSame(self::FLAT['webhook'], $separated['configuration']['webhook']);
	}//end testSeparateCopiesUnknownKeysOnly()

	/**
	 * What a call carried before the split, it carries after the migration.
	 *
	 * Before the split every key was merged into the call; after it, the request
	 * options. For keys that are not lifecycle settings the two are the same.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/source-request-lifecycle-split/specs/http-call-engine/spec.md#requirement-a-repair-step-keeps-every-existing-source-sending-what-it-sent-req-srl-002
	 */
	public function testTheMigrationKeepsWhatACallCarried(): void {
		$configuration = (self::FLAT + ['customHandlerOption' => 'on']);
		$before        = array_diff_key($configuration, array_flip(SourceConfiguration::LIFECYCLE_SETTINGS));

		$after = (new SourceConfiguration())->requestOptions(configuration: (new SourceConfiguration())->separate(configuration: $configuration)['configuration']);

		$this->assertEquals($before, $after);
	}//end testTheMigrationKeepsWhatACallCarried()

	/**
	 * The migration is idempotent, keeps what `request` already holds and leaves a scalar `request` alone.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/source-request-lifecycle-split/specs/http-call-engine/spec.md#requirement-a-repair-step-keeps-every-existing-source-sending-what-it-sent-req-srl-002
	 */
	public function testSeparateIsIdempotentAndKeepsRequest(): void {
		$once = (new SourceConfiguration())->separate(configuration: ['custom' => 'new', 'other' => 1, 'request' => ['custom' => 'kept']]);
		$this->assertSame(['other'], $once['copied']);
		$this->assertSame(['custom' => 'kept', 'other' => 1], $once['configuration']['request']);

		$twice = (new SourceConfiguration())->separate(configuration: $once['configuration']);
		$this->assertSame([], $twice['copied']);
		$this->assertSame($once['configuration'], $twice['configuration']);

		$scalar = (new SourceConfiguration())->separate(configuration: ['custom' => 1, 'request' => 'x']);
		$this->assertSame([], $scalar['copied']);
	}//end testSeparateIsIdempotentAndKeepsRequest()
}//end class

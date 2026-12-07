<?php

/**
 * Tests for the move of a source's login from the deprecated fields into its configuration.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Repair;

use OCA\Integriq\Repair\MigrateSourceLoginToConfiguration;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * The rules of MigrateSourceLoginToConfiguration::migrate().
 *
 * @spec openspec/specs/http-call-engine/spec.md#requirement-logins-in-deprecated-fields-are-moved-into-configuration-req-sdl-002
 */
class MigrateSourceLoginToConfigurationTest extends TestCase {

	/**
	 * The step under test.
	 *
	 * @var MigrateSourceLoginToConfiguration
	 */
	private MigrateSourceLoginToConfiguration $step;

	/**
	 * Build the step.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->step = new MigrateSourceLoginToConfiguration(
			$this->createMock(ContainerInterface::class),
			$this->createMock(LoggerInterface::class)
		);
	}//end setUp()

	/**
	 * An API key moves into the header the source names, and the fields are cleared.
	 *
	 * @return void
	 */
	public function testAnApiKeyMovesIntoItsHeader(): void {
		$migrated = $this->step->migrate(
			source: ['auth' => 'apikey', 'apikey' => 'sleutel-123', 'authorizationHeader' => 'API-KEY', 'configuration' => ['headers.Accept' => '*/*']]
		);

		$this->assertSame('sleutel-123', $migrated['configuration']['headers']['API-KEY']);
		$this->assertSame('*/*', $migrated['configuration']['headers.Accept'], 'existing configuration is kept');
		$this->assertNull($migrated['apikey']);
		$this->assertNull($migrated['authorizationHeader']);
		$this->assertNull($migrated['auth']);
	}//end testAnApiKeyMovesIntoItsHeader()

	/**
	 * An API key without a header name goes in Authorization, as the engine sent it.
	 *
	 * @return void
	 */
	public function testAnApiKeyWithoutAHeaderNameGoesInAuthorization(): void {
		$migrated = $this->step->migrate(source: ['auth' => 'apikey', 'apikey' => 'sleutel-123']);

		$this->assertSame('sleutel-123', $migrated['configuration']['headers']['Authorization']);
	}//end testAnApiKeyWithoutAHeaderNameGoesInAuthorization()

	/**
	 * A Basic login moves into configuration.auth.
	 *
	 * @return void
	 */
	public function testABasicLoginMovesIntoConfigurationAuth(): void {
		$migrated = $this->step->migrate(source: ['auth' => 'basic', 'username' => 'koppeling', 'password' => 'geheim']);

		$this->assertSame(['koppeling', 'geheim'], $migrated['configuration']['auth']);
		$this->assertNull($migrated['username']);
		$this->assertNull($migrated['password']);
	}//end testABasicLoginMovesIntoConfigurationAuth()

	/**
	 * The deprecated headers move beneath what configuration already says.
	 *
	 * @return void
	 */
	public function testDeprecatedHeadersNeverOverwriteTheConfiguration(): void {
		$migrated = $this->step->migrate(
			source: [
				'headers' => ['X-Tenant' => 'oud', 'authorization' => 'oud', 'X-New' => 'nieuw'],
				'configuration' => ['headers.X-Tenant' => 'huidig', 'headers' => ['Authorization' => 'Bearer huidig']],
			]
		);

		$this->assertSame('huidig', $migrated['configuration']['headers.X-Tenant']);
		$this->assertSame('Bearer huidig', $migrated['configuration']['headers']['Authorization']);
		$this->assertArrayNotHasKey('X-Tenant', $migrated['configuration']['headers'], 'a header the dot key sets is not added twice');
		$this->assertArrayNotHasKey('authorization', $migrated['configuration']['headers'], 'header names are case-insensitive');
		$this->assertSame('nieuw', $migrated['configuration']['headers']['X-New']);
		$this->assertNull($migrated['headers']);
	}//end testDeprecatedHeadersNeverOverwriteTheConfiguration()

	/**
	 * A configured Basic login wins over the deprecated one.
	 *
	 * @return void
	 */
	public function testAConfiguredBasicLoginWins(): void {
		$migrated = $this->step->migrate(
			source: ['auth' => 'basic', 'username' => 'oud', 'password' => 'oud', 'configuration' => ['auth' => ['beheer', 'huidig']]]
		);

		$this->assertSame(['beheer', 'huidig'], $migrated['configuration']['auth']);
	}//end testAConfiguredBasicLoginWins()

	/**
	 * Nothing to move, nothing written; a key the broker holds is left alone; and a second run changes nothing.
	 *
	 * @return void
	 */
	public function testItIsIdempotentAndLeavesBrokeredKeysAlone(): void {
		$this->assertNull($this->step->migrate(source: ['name' => 'leeg', 'auth' => 'none', 'configuration' => []]));
		$this->assertNull($this->step->migrate(source: ['auth' => 'apikey', 'apikey' => ['credentialRef' => ['credentialId' => 'x']]]));

		$once = $this->step->migrate(source: ['auth' => 'apikey', 'apikey' => 'sleutel-123', 'headers' => ['X-A' => 'b']]);
		$this->assertNull($this->step->migrate(source: $once), 'a migrated source has nothing left to move');
	}//end testItIsIdempotentAndLeavesBrokeredKeysAlone()
}//end class

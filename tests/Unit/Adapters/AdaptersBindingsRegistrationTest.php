<?php

/**
 * Unit tests: what AdaptersBindings registers, and what each factory resolves to.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Adapters
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Adapters;

use OCA\Integriq\Adapters\AdaptersBindings;
use OCA\Integriq\Adapters\Berichtenbox\BerichtenboxClient;
use OCA\Integriq\Adapters\Berichtenbox\BerichtenboxClientHttp;
use OCA\Integriq\Adapters\Berichtenbox\BerichtenboxClientMock;
use OCA\Integriq\Adapters\Berichtenbox\BerichtenboxLetterBuilder;
use OCA\Integriq\Adapters\Berichtenbox\LetterBuilderInterface;
use OCA\Integriq\Adapters\Digikoppeling\PkiOverheidCredentialResolver;
use OCA\Integriq\Adapters\Digikoppeling\PkiOverheidCredentialResolverInterface;
use OCA\Integriq\Adapters\Digikoppeling\SignedSoapProfileInterface;
use OCA\Integriq\Adapters\Digikoppeling\WusProfileService;
use OCA\Integriq\Adapters\LearningMaterial\EdurepHttpTransport;
use OCA\Integriq\Adapters\LearningMaterial\EdurepSourceHttp;
use OCA\Integriq\Adapters\LearningMaterial\EdurepSourceMock;
use OCA\Integriq\Adapters\LearningMaterial\LearningMaterialService;
use OCA\Integriq\Adapters\LearningMaterial\LearningMaterialServiceInterface;
use OCA\Integriq\Adapters\LearningMaterial\LearningMaterialSource;
use OCA\Integriq\Adapters\LearningMaterial\MaterialFileFetcher;
use OCA\Integriq\Adapters\LearningMaterial\MaterialFileFetcherHttp;
use OCA\Integriq\Adapters\LearningMaterial\MaterialFileFetcherMock;
use OCA\Integriq\Adapters\LearningMaterial\SruTransport;
use OCA\Integriq\Adapters\Lvs\UwlrResultImportClient;
use OCA\Integriq\Adapters\Lvs\UwlrResultImportClientHttp;
use OCA\Integriq\Adapters\Lvs\UwlrResultImportClientMock;
use OCA\Integriq\Adapters\Pdok\PdokGeocodingClient;
use OCA\Integriq\Adapters\Pdok\PdokGeocodingClientHttp;
use OCA\Integriq\Adapters\Pdok\PdokGeocodingClientMock;
use OCA\Integriq\Adapters\Pdok\PdokWfsClient;
use OCA\Integriq\Adapters\Pdok\PdokWfsClientHttp;
use OCA\Integriq\Adapters\Pdok\PdokWfsClientMock;
use OCA\Integriq\Adapters\Pdok\PdokWmsClient;
use OCA\Integriq\Adapters\Pdok\PdokWmsClientHttp;
use OCA\Integriq\Adapters\Pdok\PdokWmsClientMock;
use OCA\Integriq\Adapters\Roster\RosterImportClient;
use OCA\Integriq\Adapters\Roster\RosterImportClientMock;
use OCA\Integriq\Adapters\Roster\RosterImportClientZermelo;
use OCA\Integriq\Adapters\Slo\SloCurriculumClient;
use OCA\Integriq\Adapters\Slo\SloCurriculumClientHttp;
use OCA\Integriq\Adapters\Slo\SloCurriculumClientMock;
use OCA\Integriq\Adapters\Slo\SloCurriculumMapper;
use OCA\Integriq\Adapters\Slo\SloCurriculumMapperInterface;
use OCA\Integriq\Adapters\Slo\SloCurriculumPresetRegistry;
use OCA\Integriq\Adapters\Slo\SloCurriculumPresetRegistryInterface;
use OCA\Integriq\Adapters\Slo\SloCurriculumTreeWalker;
use OCA\Integriq\Adapters\Slo\SloCurriculumTreeWalkerInterface;
use OCA\Integriq\Adapters\Swv\SwvHandoffClient;
use OCA\Integriq\Adapters\Swv\SwvHandoffClientHttp;
use OCA\Integriq\Adapters\Swv\SwvHandoffClientMock;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Every alias and factory AdaptersBindings registers, resolved against a recording container.
 */
#[CoversClass(AdaptersBindings::class)]
#[UsesClass(PdokGeocodingClientHttp::class)]
#[UsesClass(PdokWmsClientHttp::class)]
#[UsesClass(PdokWfsClientHttp::class)]
class AdaptersBindingsRegistrationTest extends TestCase {

	/**
	 * The registered aliases, alias => target.
	 *
	 * @var array<string, string>
	 */
	private array $aliases = [];

	/**
	 * The registered factories, service => factory.
	 *
	 * @var array<string, callable>
	 */
	private array $factories = [];

	/**
	 * Register the bindings into a recording context.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$context = $this->createMock(IRegistrationContext::class);
		$context->method('registerServiceAlias')->willReturnCallback(
			function (string $alias, string $target): void {
				$this->assertArrayNotHasKey($alias, $this->aliases, 'alias registered twice: ' . $alias);
				$this->aliases[$alias] = $target;
			}
		);
		$context->method('registerService')->willReturnCallback(
			function (string $name, callable $factory): void {
				$this->assertArrayNotHasKey($name, $this->factories, 'service registered twice: ' . $name);
				$this->factories[$name] = $factory;
			}
		);

		(new AdaptersBindings())->register($context);
	}//end setUp()

	/**
	 * A container whose app config answers one flag value for every key, and that names every other id it is asked for.
	 *
	 * @param string|null $flag    The flag value, or null to answer each key's default.
	 * @param array       $asked   The (key, default) pairs the config was asked for.
	 *
	 * @return ContainerInterface
	 */
	private function container(?string $flag, array &$asked = []): ContainerInterface {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			function (string $app, string $key, string $default) use ($flag, &$asked): string {
				$this->assertSame('integriq', $app);
				$asked[] = [$key, $default];
				return $flag ?? $default;
			}
		);
		$logger = $this->createMock(LoggerInterface::class);

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static fn (string $id): mixed => match ($id) {
				'OCP\IAppConfig' => $config,
				'Psr\Log\LoggerInterface' => $logger,
				default => 'resolved:' . $id,
			}
		);

		return $container;
	}//end container()

	/**
	 * The interfaces are aliased to their one implementation.
	 *
	 * @return void
	 */
	public function testTheInterfacesAreAliasedToTheirImplementation(): void {
		$this->assertSame(
			[
				LetterBuilderInterface::class => BerichtenboxLetterBuilder::class,
				SignedSoapProfileInterface::class => WusProfileService::class,
				SloCurriculumTreeWalkerInterface::class => SloCurriculumTreeWalker::class,
				SloCurriculumPresetRegistryInterface::class => SloCurriculumPresetRegistry::class,
				SloCurriculumMapperInterface::class => SloCurriculumMapper::class,
				PkiOverheidCredentialResolverInterface::class => PkiOverheidCredentialResolver::class,
				LearningMaterialServiceInterface::class => LearningMaterialService::class,
				SruTransport::class => EdurepHttpTransport::class,
			],
			$this->aliases
		);
	}//end testTheInterfacesAreAliasedToTheirImplementation()

	/**
	 * Each flagged client: the flag it reads and its default, then the live and the mock implementation.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: string}>
	 */
	public static function flaggedClients(): array {
		return [
			'pdok wms' => [PdokWmsClient::class, 'pdok.feature_flag', '0', PdokWmsClientHttp::class, PdokWmsClientMock::class],
			'pdok wfs' => [PdokWfsClient::class, 'pdok.feature_flag', '0', PdokWfsClientHttp::class, PdokWfsClientMock::class],
			'pdok geocoding' => [PdokGeocodingClient::class, 'pdok.feature_flag', '0', PdokGeocodingClientHttp::class, PdokGeocodingClientMock::class],
			'slo' => [SloCurriculumClient::class, SloCurriculumClient::FLAG_KEY, '0', SloCurriculumClientHttp::class, SloCurriculumClientMock::class],
			'roster' => [RosterImportClient::class, 'roster.import.feature_flag', '0', RosterImportClientZermelo::class, RosterImportClientMock::class],
			'uwlr' => [UwlrResultImportClient::class, 'lvs.import.feature_flag', '0', UwlrResultImportClientHttp::class, UwlrResultImportClientMock::class],
			'swv' => [SwvHandoffClient::class, 'swv.handoff.feature_flag', '0', SwvHandoffClientHttp::class, SwvHandoffClientMock::class],
			'berichtenbox' => [BerichtenboxClient::class, 'logius.berichtenbox.feature_flag', '0', BerichtenboxClientHttp::class, BerichtenboxClientMock::class],
			'edurep source' => [LearningMaterialSource::class, 'edurep.feature_flag', '1', EdurepSourceHttp::class, EdurepSourceMock::class],
			'edurep files' => [MaterialFileFetcher::class, 'edurep.feature_flag', '1', MaterialFileFetcherHttp::class, MaterialFileFetcherMock::class],
		];
	}//end flaggedClients()

	/**
	 * The flag's default picks the documented side, '1' and 'TRUE' pick live, '0' and 'false' pick the mock.
	 *
	 * @param string $abstract The bound abstract.
	 * @param string $flag     The flag key it reads.
	 * @param string $default  The flag's default.
	 * @param string $live     The live implementation.
	 * @param string $mock     The mock implementation.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/digital-post-adapter/spec.md#scenario-the-flag-actually-changes-the-binding
	 *
	 * @spec openspec/specs/digital-post-adapter/spec.md#scenario-the-flag-and-a-complete-source-select-the-live-binding
	 */
	#[DataProvider('flaggedClients')]
	public function testAFlaggedClientFollowsItsFlag(string $abstract, string $flag, string $default, string $live, string $mock): void {
		$this->assertArrayHasKey($abstract, $this->factories);
		$factory = $this->factories[$abstract];

		$asked = [];
		$byDefault = $live;
		if ($default === '0') {
			$byDefault = $mock;
		}

		$this->assertSame('resolved:' . $byDefault, $factory($this->container(null, $asked)));
		$this->assertSame([[$flag, $default]], $asked);

		$this->assertSame('resolved:' . $live, $factory($this->container('1')));
		$this->assertSame('resolved:' . $live, $factory($this->container('TRUE')));
		$this->assertSame('resolved:' . $mock, $factory($this->container('0')));
		$this->assertSame('resolved:' . $mock, $factory($this->container('false')));
	}//end testAFlaggedClientFollowsItsFlag()

	/**
	 * The PDOK HTTP clients are built with the container's logger.
	 *
	 * @return void
	 */
	public function testThePdokHttpClientsAreBuiltWithTheLogger(): void {
		foreach ([PdokGeocodingClientHttp::class, PdokWmsClientHttp::class, PdokWfsClientHttp::class] as $class) {
			$this->assertArrayHasKey($class, $this->factories);
			$this->assertInstanceOf($class, $this->factories[$class]($this->container(null)));
		}
	}//end testThePdokHttpClientsAreBuiltWithTheLogger()

	/**
	 * Nothing else is registered.
	 *
	 * @return void
	 */
	public function testNothingElseIsRegistered(): void {
		$this->assertCount(13, $this->factories);
	}//end testNothingElseIsRegistered()
}//end class

<?php

/**
 * Tests for the BRK and WOZ bindings over their HAL registries.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\PropertySource\Provider
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\PropertySource\Provider;

use OCA\Integriq\PropertySource\Exception\SourceUnreachableException;
use OCA\Integriq\PropertySource\Provider\BrkPropertySource;
use OCA\Integriq\PropertySource\Provider\WozPropertySource;
use OCA\Integriq\PropertySource\PropertySourceRegistry;
use OCA\Integriq\PropertySource\PropertySourceResolver;
use OCA\Integriq\PropertySource\RegistrySourceGateway;
use OCP\ICache;
use OCP\ICacheFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * REQ-RFS-009: BRK and WOZ resolve a record by identifier and suggest from their search.
 *
 * @spec openspec/specs/registry-field-source/spec.md#requirement-brk-and-woz-bind-to-their-hal-registries-req-rfs-009
 */
#[CoversClass(\OCA\Integriq\PropertySource\Provider\HalRecordPropertySource::class)]
#[CoversClass(\OCA\Integriq\PropertySource\Provider\BrkPropertySource::class)]
#[CoversClass(\OCA\Integriq\PropertySource\Provider\WozPropertySource::class)]
#[UsesClass(\OCA\Integriq\PropertySource\Provider\HalRegistry::class)]
#[UsesClass(\OCA\Integriq\PropertySource\Exception\SourceUnreachableException::class)]
#[UsesClass(\OCA\Integriq\PropertySource\Exception\PropertySourceException::class)]
#[UsesClass(\OCA\Integriq\PropertySource\PropertySourceRegistry::class)]
#[UsesClass(\OCA\Integriq\PropertySource\PropertySourceResolver::class)]
#[UsesClass(\OCA\Integriq\PropertySource\ResolvedValue::class)]
class HalRecordPropertySourceTest extends TestCase {
	/**
	 * A gateway that records each read and answers the given body.
	 *
	 * @param array<string,mixed> $body  The body the gateway answers.
	 * @param array<int,array>    $calls The reads made, by reference.
	 *
	 * @return RegistrySourceGateway The double.
	 */
	private function gateway(array $body, ?array &$calls=null): RegistrySourceGateway {
		$calls   = [];
		$gateway = $this->getMockBuilder(RegistrySourceGateway::class)
			->disableOriginalConstructor()
			->onlyMethods(['read'])
			->getMock();
		$gateway->method('read')->willReturnCallback(
			static function (string $providerId, string $slug, string $endpoint, array $query=[]) use (&$calls, $body): array {
				$calls[] = [$providerId, $slug, $endpoint, $query];
				return $body;
			}
		);

		return $gateway;
	}//end gateway()

	/**
	 * A BRK parcel resolves by its identification on the seeded source.
	 *
	 * @return void
	 */
	public function testABrkParcelResolvesThroughTheSeededSource(): void {
		$parcel = ['identificatie' => '76870487970000', 'kadastraleAanduiding' => 'ASD04 K 1234'];
		$source = new BrkPropertySource($this->gateway($parcel, $calls));

		$this->assertSame($parcel, $source->resolve('76870487970000'));
		$this->assertSame([['brk', 'brk', '/kadastraalonroerendezaken/76870487970000', []]], $calls);
		$this->assertSame('brk', $source->describe()['id']);
	}//end testABrkParcelResolvesThroughTheSeededSource()

	/**
	 * A WOZ object resolves by its number, with its values, and a declared source overrides the slug.
	 *
	 * @return void
	 */
	public function testAWozObjectResolvesWithItsValues(): void {
		$object = ['wozobjectnummer' => '036300012345', 'wozWaarden' => [['vastgesteldeWaarde' => 350000, 'waardepeildatum' => '2026-01-01']]];
		$source = new WozPropertySource($this->gateway($object, $calls));

		$this->assertSame($object, $source->resolve('036300012345', ['source' => 'woz-test']));
		$this->assertSame([['woz', 'woz-test', '/wozobjecten/036300012345', []]], $calls);
	}//end testAWozObjectResolvesWithItsValues()

	/**
	 * An answer for another identifier, or none, is refused as unreachable so the registry degrades.
	 *
	 * @return void
	 */
	public function testAnAnswerWithoutTheRecordIsUnreachable(): void {
		$this->expectException(SourceUnreachableException::class);
		(new WozPropertySource($this->gateway(['title' => 'Not found'])))->resolve('036300012345');
	}//end testAnAnswerWithoutTheRecordIsUnreachable()

	/**
	 * A kadastrale aanduiding searches BRK by its parts; other text asks nothing.
	 *
	 * @return void
	 */
	public function testBrkSuggestsFromAKadastraleAanduiding(): void {
		$body   = ['_embedded' => ['kadastraalonroerendezaken' => [['identificatie' => '1', 'kadastraleAanduiding' => 'ASD04 K 1234'], 'not a record', ['kadastraleAanduiding' => 'no id']]]];
		$source = new BrkPropertySource($this->gateway($body, $calls));

		$this->assertSame([['identifier' => '1', 'label' => 'ASD04 K 1234']], $source->suggest('asd04 k 1234'));
		$this->assertSame([['brk', 'brk', '/kadastraalonroerendezaken', ['kadastraleGemeenteCode' => 'ASD04', 'sectie' => 'K', 'perceelnummer' => '1234']]], $calls);
		$this->assertSame([], $source->suggest('Kerkewijk'));
		$this->assertCount(1, $calls);
	}//end testBrkSuggestsFromAKadastraleAanduiding()

	/**
	 * A nummeraanduiding searches WOZ and labels the hit by its address.
	 *
	 * @return void
	 */
	public function testWozSuggestsFromANummeraanduiding(): void {
		$body   = ['_embedded' => ['wozobjecten' => [['wozobjectnummer' => '0363', 'adressen' => [['straatnaam' => 'Kerkewijk', 'huisnummer' => 119, 'woonplaatsnaam' => 'Veenendaal']]]]]];
		$source = new WozPropertySource($this->gateway($body, $calls));

		$this->assertSame([['identifier' => '0363', 'label' => 'Kerkewijk 119 Veenendaal']], $source->suggest('0345200000012345'));
		$this->assertSame([], $source->suggest('3904JB'));
	}//end testWozSuggestsFromANummeraanduiding()

	/**
	 * A postcode and house number search WOZ by address; a postcode alone asks nothing.
	 *
	 * @spec openspec/changes/outside-clients-to-integriq/specs/registry-field-source/spec.md#requirement-a-woz-search-takes-an-address
	 *
	 * @return void
	 */
	public function testWozSuggestsFromAnAddress(): void {
		$body   = ['_embedded' => ['wozobjecten' => [['wozobjectnummer' => '0363', 'adressen' => [['straatnaam' => 'Kerkewijk', 'huisnummer' => 119, 'woonplaatsnaam' => 'Veenendaal']]]]]];
		$calls  = [];
		$source = new WozPropertySource($this->gateway($body, $calls));

		$this->assertSame([['identifier' => '0363', 'label' => 'Kerkewijk 119 Veenendaal']], $source->suggest('3904 jb 119'));
		$source->suggest('3904JB 119a-2');
		$source->suggest(' 3904JB 119 a ');
		$this->assertSame([], $source->suggest('3904JB'));

		$this->assertSame(
			[
				['woz', 'woz', '/wozobjecten', ['postcode' => '3904JB', 'huisnummer' => '119']],
				['woz', 'woz', '/wozobjecten', ['postcode' => '3904JB', 'huisnummer' => '119', 'huisletter' => 'A', 'huisnummertoevoeging' => '2']],
				['woz', 'woz', '/wozobjecten', ['postcode' => '3904JB', 'huisnummer' => '119', 'huisletter' => 'A']],
			],
			$calls
		);
	}//end testWozSuggestsFromAnAddress()

	/**
	 * A WOZ source that stops answering degrades, through the resolver, to the last value, labelled.
	 *
	 * @return void
	 */
	public function testAnUnreachableWozSourceDegradesToTheLastValue(): void {
		$last  = ['wozobjectnummer' => '036300012345', 'wozWaarden' => [['vastgesteldeWaarde' => 340000]]];
		$store = ['woz:' . sha1('036300012345') => ['value' => $last, 'readAt' => (time() - 172800)]];
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturnCallback(static fn (string $key) => ($store[$key] ?? null));
		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('createDistributed')->willReturn($cache);

		$resolver = new PropertySourceResolver(
			new PropertySourceRegistry([new WozPropertySource($this->gateway(['title' => 'Service unavailable']))]),
			$factory,
			$this->createMock(LoggerInterface::class)
		);
		$resolved = $resolver->resolve('woz', '036300012345');

		$this->assertSame($last, $resolved->getValue());
		$this->assertTrue($resolved->isUnreachable());
		$this->assertFalse($resolved->isLive());
	}//end testAnUnreachableWozSourceDegradesToTheLastValue()
}//end class

<?php

/**
 * Unit tests for PaymentSourceResolver: which payment source and which provider binding a payment runs on.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Payment
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Payment;

use OCA\Integriq\Exception\PaymentProviderException;
use OCA\Integriq\Exception\PaymentSourceMissingException;
use OCA\Integriq\Service\Payment\PaymentProviderInterface;
use OCA\Integriq\Service\Payment\PaymentProviderRegistry;
use OCA\Integriq\Service\Payment\PaymentSourceResolver;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

/**
 * Source lookup with its metadata-slug fallback, and provider resolution.
 */
class PaymentSourceResolverTest extends TestCase {

	/**
	 * The filters each findAll call received.
	 *
	 * @var list<array<string,mixed>>
	 */
	private array $calls = [];

	/**
	 * Build a resolver whose object service answers $answers in turn.
	 *
	 * @param list<array<int,ObjectEntity>>       $answers  One result list per findAll call.
	 * @param PaymentProviderRegistry|null        $registry The provider registry.
	 * @param array<string,PaymentProviderInterface> $builtIns The built-in providers.
	 *
	 * @return PaymentSourceResolver The resolver.
	 */
	private function resolver(array $answers=[], ?PaymentProviderRegistry $registry=null, array $builtIns=[]): PaymentSourceResolver {
		$objects = $this->createMock(ObjectService::class);
		$objects->method('findAll')->willReturnCallback(
			function (array $config, bool $_rbac, bool $_multitenancy) use (&$answers): array {
				$this->assertFalse($_rbac);
				$this->assertFalse($_multitenancy);
				$this->assertSame(1, $config['limit']);
				$this->calls[] = $config['filters'];
				return ['results' => (array_shift($answers) ?? [])];
			}
		);
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);
		return new PaymentSourceResolver(
			objectService: $objects,
			providers: ($registry ?? $this->createMock(PaymentProviderRegistry::class)),
			builtIns: $builtIns,
			l: $l,
		);

	}//end resolver()

	public function testWithoutASlugTheFirstEnabledSourceIsUsed(): void {
		$source = new ObjectEntity();
		$this->assertSame($source, $this->resolver([[$source]])->source(null));
		$this->assertCount(1, $this->calls);
		$this->assertTrue($this->calls[0]['isEnabled']);
		$this->assertArrayNotHasKey('slug', $this->calls[0]);

	}//end testWithoutASlugTheFirstEnabledSourceIsUsed()

	public function testANamedSourceIsLookedUpBySlugWithoutTheEnabledFilter(): void {
		$source = new ObjectEntity();
		$this->assertSame($source, $this->resolver([[$source]])->source('ideal'));
		$this->assertSame('ideal', $this->calls[0]['slug']);
		$this->assertArrayNotHasKey('isEnabled', $this->calls[0]);

	}//end testANamedSourceIsLookedUpBySlugWithoutTheEnabledFilter()

	public function testAMetadataSlugIsTheFallback(): void {
		$source = new ObjectEntity();
		$this->assertSame($source, $this->resolver([[], [$source]])->source('ideal-ouderbijdrage'));
		$this->assertCount(2, $this->calls);
		$this->assertSame(['slug' => 'ideal-ouderbijdrage'], $this->calls[1]['@self']);
		$this->assertArrayNotHasKey('slug', $this->calls[1]);

	}//end testAMetadataSlugIsTheFallback()

	public function testNoSourceWithoutASlugIsRefusedWithoutAFallbackLookup(): void {
		try {
			$this->resolver([[]])->source('');
			$this->fail('Expected PaymentSourceMissingException');
		} catch (PaymentSourceMissingException $e) {
			$this->assertStringContainsString('No active payment source is configured', $e->getMessage());
			$this->assertStringContainsString('isEnabled=true', $e->getMessage());
		}

		$this->assertCount(1, $this->calls);

	}//end testNoSourceWithoutASlugIsRefusedWithoutAFallbackLookup()

	public function testAMissingNamedSourceNamesItsSlug(): void {
		$this->expectException(PaymentSourceMissingException::class);
		$this->expectExceptionMessage('slug "ghost"');
		$this->resolver([[], []])->source('ghost');

	}//end testAMissingNamedSourceNamesItsSlug()

	public function testNoProviderMeansTheLogProvider(): void {
		$log = $this->createMock(PaymentProviderInterface::class);
		$resolver = $this->resolver(builtIns: ['log' => $log]);
		$this->assertSame($log, $resolver->provider([]));
		$this->assertSame($log, $resolver->provider(['provider' => '']));
		$this->assertSame($log, $resolver->provider(['provider' => 'log']));

	}//end testNoProviderMeansTheLogProvider()

	public function testARegisteredProviderWins(): void {
		$registered = $this->createMock(PaymentProviderInterface::class);
		$builtIn = $this->createMock(PaymentProviderInterface::class);
		$registry = $this->createMock(PaymentProviderRegistry::class);
		$registry->method('find')->with('mollie')->willReturn($registered);
		$this->assertSame($registered, $this->resolver(registry: $registry, builtIns: ['mollie' => $builtIn])->provider(['provider' => 'mollie']));

	}//end testARegisteredProviderWins()

	public function testTheBuiltInBindingAnswersWhenTheRegistryLacksIt(): void {
		$builtIn = $this->createMock(PaymentProviderInterface::class);
		$registry = $this->createMock(PaymentProviderRegistry::class);
		$registry->method('find')->willReturn(null);
		$this->assertSame($builtIn, $this->resolver(registry: $registry, builtIns: ['mollie' => $builtIn])->provider(['provider' => 'mollie']));

	}//end testTheBuiltInBindingAnswersWhenTheRegistryLacksIt()

	public function testAnUnknownProviderIsRefusedAndNamed(): void {
		$registry = $this->createMock(PaymentProviderRegistry::class);
		$registry->method('find')->willReturn(null);
		$registry->method('nameOf')->willReturn('stripe');
		$this->expectException(PaymentProviderException::class);
		$this->expectExceptionMessage('Unknown payment provider: "stripe". Known providers: log, mollie.');
		$this->resolver(registry: $registry)->provider(['provider' => 'stripe']);

	}//end testAnUnknownProviderIsRefusedAndNamed()

	public function testANonStringProviderIsRefused(): void {
		$registry = $this->createMock(PaymentProviderRegistry::class);
		$registry->expects($this->never())->method('find');
		$registry->method('nameOf')->willReturn('array');
		$this->expectException(PaymentProviderException::class);
		$this->resolver(registry: $registry)->provider(['provider' => ['mollie']]);

	}//end testANonStringProviderIsRefused()
}//end class

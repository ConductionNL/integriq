<?php

/**
 * Tests for the CTI intake's source lookup and header allowlist.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service\Kiss
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Kiss;

use OCA\Integriq\Service\Kiss\CallContextService;
use OCA\Integriq\Service\Kiss\CallEventDeduplicator;
use OCA\Integriq\Service\Kiss\CallEventLog;
use OCA\Integriq\Service\Kiss\CtiEventIntake;
use OCA\Integriq\Service\Kiss\CtiSourceResolver;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A source is looked up through the resolver; only allowlisted, non-empty headers are handed on.
 */
#[CoversClass(\OCA\Integriq\Service\Kiss\CtiEventIntake::class)]
class CtiEventIntakeSourceAndHeadersTest extends TestCase {

	/**
	 * The intake over the given resolver.
	 *
	 * @param CtiSourceResolver $resolver The resolver.
	 *
	 * @return CtiEventIntake
	 */
	private function intake(CtiSourceResolver $resolver): CtiEventIntake {
		return new CtiEventIntake(
			sources: $resolver,
			deduplicator: $this->createMock(originalClassName: CallEventDeduplicator::class),
			context: $this->createMock(originalClassName: CallContextService::class),
			dispatcher: $this->createMock(originalClassName: IEventDispatcher::class),
			logger: $this->createMock(originalClassName: LoggerInterface::class),
			callEvents: $this->createMock(originalClassName: CallEventLog::class)
		);

	}//end intake()

	/**
	 * The source configuration comes from the resolver, null included.
	 *
	 * @return void
	 */
	public function testASourceIsFoundThroughTheResolver(): void {
		$resolver = $this->createMock(originalClassName: CtiSourceResolver::class);
		$resolver->method('find')->willReturnMap(
			[
				['cti-1', ['provider' => 'webhook']],
				['missing', null],
			]
		);
		$intake = $this->intake(resolver: $resolver);

		$this->assertSame(expected: ['provider' => 'webhook'], actual: $intake->findSource('cti-1'));
		$this->assertNull(actual: $intake->findSource('missing'));

	}//end testASourceIsFoundThroughTheResolver()

	/**
	 * Allowlisted headers with a value are handed over; empty ones are left out.
	 *
	 * @return void
	 */
	public function testOnlyAllowlistedHeadersWithAValueAreHandedOver(): void {
		$request = $this->createMock(originalClassName: IRequest::class);
		$request->method('getHeader')->willReturnCallback(
			static fn (string $name): string => match ($name) {
				'authorization' => 'Bearer abc',
				'x-signature'   => 'sig',
				'x-forwarded-for' => '10.0.0.1',
				default         => '',
			}
		);

		$this->assertSame(
			expected: ['authorization' => 'Bearer abc', 'x-signature' => 'sig'],
			actual: $this->intake(resolver: $this->createMock(originalClassName: CtiSourceResolver::class))->headersFrom($request)
		);

	}//end testOnlyAllowlistedHeadersWithAValueAreHandedOver()

}//end class

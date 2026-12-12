<?php

/**
 * Tail unit tests for RouteDistanceService.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\EventListener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\EventListener;

use OCA\Integriq\Adapters\Pdok\PdokGeocodingClient;
use OCA\Integriq\EventListener\ConnectionCallService;
use OCA\Integriq\EventListener\RouteDistanceService;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * A refused planner call, geocoder entries for other postcodes or without coordinates,
 * and planner answers without a usable length.
 */
#[CoversClass(RouteDistanceService::class)]
class RouteDistanceServiceTail2Test extends TestCase {

	/**
	 * Connections that link an openrouteservice source.
	 *
	 * @return ConnectionCallService&MockObject
	 */
	private function connections(): ConnectionCallService&MockObject {
		$source = new ObjectEntity();
		$source->setObject(['slug' => 'openrouteservice-nl']);
		$connections = $this->createMock(ConnectionCallService::class);
		$connections->method('linkedSource')->willReturn(['source' => $source, 'title' => 'Route planner']);

		return $connections;

	}//end connections()

	/**
	 * A geocoder answering each postcode with a matching place.
	 *
	 * @return PdokGeocodingClient&MockObject
	 */
	private function geocoder(): PdokGeocodingClient&MockObject {
		$geocoder = $this->createMock(PdokGeocodingClient::class);
		$geocoder->method('find')->willReturnCallback(
			static fn (string $query): array => [
				['postalCode' => '9999ZZ', 'location' => ['coordinates' => [1.0, 1.0]], 'addressLocality' => 'Elders'],
				[
					'postalCode' => substr($query, strlen('postcode:')),
					'location' => ['coordinates' => [5.1, 52.1]],
					'addressLocality' => ($query === 'postcode:1234AB' ? 'Utrecht' : 'Zeist'),
				],
			]
		);

		return $geocoder;

	}//end geocoder()

	/**
	 * Entries for another postcode are skipped; the matching one is used.
	 *
	 * @return void
	 */
	public function testOtherPostcodesAreSkipped(): void {
		$connections = $this->connections();
		$connections->method('call')->willReturn(
			['status' => 200, 'body' => ['routes' => [['summary' => ['distance' => 12345.0]]]], 'sourceSlug' => 'x']
		);

		$answer = (new RouteDistanceService(connections: $connections, geocoder: $this->geocoder()))
			->distance(app: 'myapp', fromPostcode: '1234 ab', toPostcode: '3700AA');

		$this->assertSame(
			['distanceKmOneWay' => 12.3, 'routeProvider' => 'openrouteservice', 'fromMunicipality' => 'Utrecht', 'toMunicipality' => 'Zeist'],
			$answer
		);

	}//end testOtherPostcodesAreSkipped()

	/**
	 * A refused planner call is passed on unchanged.
	 *
	 * @return void
	 */
	public function testRefusedPlannerCallIsPassedOn(): void {
		$refusal = ['refusal' => ['code' => ConnectionCallService::CALL_FAILED, 'reason' => 'down']];
		$connections = $this->connections();
		$connections->method('call')->willReturn($refusal);

		$this->assertSame(
			$refusal,
			(new RouteDistanceService(connections: $connections, geocoder: $this->geocoder()))
				->distance(app: 'myapp', fromPostcode: '1234AB', toPostcode: '3700AA')
		);

	}//end testRefusedPlannerCallIsPassedOn()

	/**
	 * A matching entry without coordinates cannot place the postcode.
	 *
	 * @return void
	 */
	public function testEntryWithoutCoordinatesIsUnknown(): void {
		$geocoder = $this->createMock(PdokGeocodingClient::class);
		$geocoder->method('find')->willReturn([['postalCode' => '1234AB', 'location' => ['coordinates' => ['x', 52.1]]]]);
		$connections = $this->connections();
		$connections->expects($this->never())->method('call');

		$answer = (new RouteDistanceService(connections: $connections, geocoder: $geocoder))
			->distance(app: 'myapp', fromPostcode: '1234AB', toPostcode: '3700AA');

		$this->assertSame(RouteDistanceService::UNKNOWN_POSTCODE, $answer['refusal']['code']);
		$this->assertSame('The postcode 1234AB cannot be placed.', $answer['refusal']['reason']);

	}//end testEntryWithoutCoordinatesIsUnknown()

	/**
	 * Answers without a usable length.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public static function unusableBodies(): array {
		return [
			'text body' => ['<html>error</html>'],
			'negative length' => [['routes' => [['summary' => ['distance' => -1]]]]],
		];

	}//end unusableBodies()

	/**
	 * A successful answer without a usable length is no route.
	 *
	 * @param mixed $body The planner's body.
	 *
	 * @return void
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('unusableBodies')]
	public function testUnusableLengthIsNoRoute(mixed $body): void {
		$connections = $this->connections();
		$connections->method('call')->willReturn(['status' => 200, 'body' => $body, 'sourceSlug' => 'x']);

		$answer = (new RouteDistanceService(connections: $connections, geocoder: $this->geocoder()))
			->distance(app: 'myapp', fromPostcode: '1234AB', toPostcode: '3700AA');

		$this->assertSame(
			['refusal' => ['code' => RouteDistanceService::NO_ROUTE, 'reason' => 'The route planner gave no route (HTTP 200).']],
			$answer
		);

	}//end testUnusableLengthIsNoRoute()
}//end class

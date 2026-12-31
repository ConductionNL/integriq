<?php

/**
 * EndpointService::replaceUuidsInArray: which entries become URLs, which stay, and how the
 * extend specification descends. A golden test for the helpers it was split into.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/specs/endpoint-runtime/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\EndpointService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * Pins the entry-by-entry behaviour of the reference rewriter.
 */
class EndpointServiceReplaceUuidsTest extends TestCase
{
	private const MAP = ['u1' => 'https://api/u1', 'u2' => 'https://api/u2'];

	/**
	 * Run replaceUuidsInArray on an instance built without its constructor.
	 *
	 * @param array $data      The input.
	 * @param bool  $related   Whether the data belongs to a related object.
	 * @param array $extend    The extend specification.
	 *
	 * @return array The rewritten data.
	 */
	private function replace(array $data, bool $related = false, array $extend = []): array {
		$service = (new ReflectionClass(EndpointService::class))->newInstanceWithoutConstructor();
		$method  = new ReflectionMethod(EndpointService::class, 'replaceUuidsInArray');

		return $method->invoke($service, $data, self::MAP, $related, $extend);
	}//end replace()

	/**
	 * A string uuid and an object carrying a mapped id become URLs; id, uuid and @self stay.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md#scenario-internal-uuids-are-rewritten-to-public-urls-on-output
	 */
	public function testMappedValuesBecomeUrlsAndIdentityFieldsStay(): void {
		$result = $this->replace(
			[
				'id'     => 'u1',
				'uuid'   => 'u1',
				'zaak'   => 'u2',
				'rol'    => ['id' => 'u1', 'naam' => 'x'],
				'onbekend' => 'u9',
				'@self'  => ['id' => 'u1'],
			]
		);

		$this->assertSame('u1', $result['id']);
		$this->assertSame('u1', $result['uuid']);
		$this->assertSame('https://api/u2', $result['zaak']);
		$this->assertSame('https://api/u1', $result['rol']);
		$this->assertSame('u9', $result['onbekend']);
		$this->assertSame(['id' => 'u1'], $result['@self']);
	}//end testMappedValuesBecomeUrlsAndIdentityFieldsStay()

	/**
	 * The id of a related object is rewritten, the id of the top object is not.
	 *
	 * @return void
	 */
	public function testARelatedObjectIdIsRewrittenButAnExtendedKeyIsNot(): void {
		$this->assertSame(['id' => 'https://api/u1'], $this->replace(['id' => 'u1'], true));
		$this->assertSame(['id' => 'u1'], $this->replace(['id' => 'u1'], false));
		$this->assertSame(['id' => 'u1'], $this->replace(['id' => 'u1'], true, ['id' => true]));
		// An extended key keeps its object, whose own id is then rewritten as a related object.
		$this->assertSame(
			['rol' => ['id' => 'https://api/u1']],
			$this->replace(['rol' => ['id' => 'u1']], false, ['rol' => true])
		);
	}//end testARelatedObjectIdIsRewrittenButAnExtendedKeyIsNot()

	/**
	 * Nested objects are rewritten as related objects; the extend entry of a key reaches its list items.
	 *
	 * @return void
	 */
	public function testNestedObjectsDescendWithTheirOwnExtend(): void {
		$result = $this->replace(
			[
				'zaak'  => ['id' => 'u2', 'titel' => 'u1', 'kind' => ['id' => 'u1', 'tag' => 'u2']],
				'rollen' => [['id' => 'u9', 'sub' => ['id' => 'u1', 'x' => 1]], ['id' => 'u9', 'sub' => ['id' => 'u2']]],
				'leeg'  => [],
			],
			false,
			['zaak' => ['kind' => true], 'rollen' => ['sub' => true]]
		);

		$this->assertSame('https://api/u2', $result['zaak']['id']);
		$this->assertSame('https://api/u1', $result['zaak']['titel']);
		$this->assertSame(['id' => 'https://api/u1', 'tag' => 'https://api/u2'], $result['zaak']['kind']);
		// The extend entry of the list reaches every item, so an extended object stays an object.
		$this->assertSame('https://api/u1', $result['rollen'][0]['sub']['id']);
		$this->assertSame(['id' => 'https://api/u2'], $result['rollen'][1]['sub']);
		$this->assertSame([], $result['leeg']);
	}//end testNestedObjectsDescendWithTheirOwnExtend()
}//end class

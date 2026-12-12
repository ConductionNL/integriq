<?php

/**
 * Unit tests: local JSON references are replaced by what they point at, loops and dangling ones are left alone.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\ApiDesign
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/changes/archive/2026-11-25-gateway-api-design-rules-check/specs/api-design-rules/spec.md#requirement-an-api-description-is-checked-against-rule-sets-req-adrc-001
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\ApiDesign;

use OCA\Integriq\Service\ApiDesign\JsonRefInliner;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The inliner on small hand-written documents.
 */
#[CoversClass(JsonRefInliner::class)]
class JsonRefInlinerTest extends TestCase {

	/**
	 * The inliner under test.
	 *
	 * @var JsonRefInliner
	 */
	private JsonRefInliner $inliner;

	protected function setUp(): void {
		$this->inliner = new JsonRefInliner();
	}//end setUp()

	public function testADocumentWithoutReferencesIsReturnedUnchanged(): void {
		$document = ['openapi' => '3.0.0', 'info' => ['title' => 'x', 'version' => 1], 'tags' => ['a', null, true]];

		$this->assertSame($document, $this->inliner->inlined(document: $document));
	}//end testADocumentWithoutReferencesIsReturnedUnchanged()

	public function testALocalReferenceIsReplacedByItsTargetIncludingNestedReferences(): void {
		$document = [
			'paths' => ['/a' => ['schema' => ['$ref' => '#/components/schemas/Lijst']]],
			'components' => ['schemas' => [
				'Lijst' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Item']],
				'Item' => ['type' => 'string'],
			]],
		];

		$inlined = $this->inliner->inlined(document: $document);

		$this->assertSame(['type' => 'array', 'items' => ['type' => 'string']], $inlined['paths']['/a']['schema']);
		$this->assertSame(['type' => 'array', 'items' => ['type' => 'string']], $inlined['components']['schemas']['Lijst']);
	}//end testALocalReferenceIsReplacedByItsTargetIncludingNestedReferences()

	public function testSiblingMembersOfAReferenceAreDropped(): void {
		$document = ['a' => ['$ref' => '#/b', 'description' => 'gone'], 'b' => ['type' => 'object']];

		$this->assertSame(['type' => 'object'], $this->inliner->inlined(document: $document)['a']);
	}//end testSiblingMembersOfAReferenceAreDropped()

	public function testAReferenceToAScalarOrListIsInlined(): void {
		$document = ['a' => ['$ref' => '#/b/1'], 'b' => ['x', 'y']];

		$this->assertSame('y', $this->inliner->inlined(document: $document)['a']);
	}//end testAReferenceToAScalarOrListIsInlined()

	public function testEscapedPointerSegmentsAreDecoded(): void {
		$document = [
			'paths' => ['/zaken' => ['get' => 'list'], 'a~b' => 'tilde'],
			'one' => ['$ref' => '#/paths/~1zaken/get'],
			'two' => ['$ref' => '#/paths/a~0b'],
		];

		$inlined = $this->inliner->inlined(document: $document);

		$this->assertSame('list', $inlined['one']);
		$this->assertSame('tilde', $inlined['two']);
	}//end testEscapedPointerSegmentsAreDecoded()

	public function testADanglingReferenceIsLeftAsWritten(): void {
		$document = [
			'missing' => ['$ref' => '#/components/schemas/Nope'],
			'throughScalar' => ['$ref' => '#/leaf/deeper'],
			'leaf' => 'text',
		];

		$inlined = $this->inliner->inlined(document: $document);

		$this->assertSame(['$ref' => '#/components/schemas/Nope'], $inlined['missing']);
		$this->assertSame(['$ref' => '#/leaf/deeper'], $inlined['throughScalar']);
	}//end testADanglingReferenceIsLeftAsWritten()

	public function testExternalAndNonTextReferencesAreNotFollowed(): void {
		$document = [
			'external' => ['$ref' => 'other.yaml#/a'],
			'root' => ['$ref' => '#'],
			'number' => ['$ref' => 5],
		];

		$this->assertSame($document, $this->inliner->inlined(document: $document));
	}//end testExternalAndNonTextReferencesAreNotFollowed()

	public function testALoopingReferenceStopsAtTheFirstRepeat(): void {
		$document = ['a' => ['$ref' => '#/b'], 'b' => ['next' => ['$ref' => '#/a']]];

		$inlined = $this->inliner->inlined(document: $document);

		// From a: #/b is followed, its #/a is followed, then #/b repeats and is left as written.
		$this->assertSame(['next' => ['$ref' => '#/b']], $inlined['a']);
		$this->assertSame(['next' => ['next' => ['$ref' => '#/a']]], $inlined['b']);
	}//end testALoopingReferenceStopsAtTheFirstRepeat()

	public function testASelfReferenceIsLeftAsWritten(): void {
		$document = ['a' => ['$ref' => '#/a']];

		$this->assertSame($document, $this->inliner->inlined(document: $document));
	}//end testASelfReferenceIsLeftAsWritten()

	public function testAChainLongerThanTheDepthLimitStopsAtThirtyTwoHops(): void {
		$document = [];
		for ($i = 0; $i < 40; $i++) {
			$document['n'.$i] = ['$ref' => '#/n'.($i + 1)];
		}

		$document['n40'] = 'end';

		$inlined = $this->inliner->inlined(document: $document);

		$this->assertSame(['$ref' => '#/n33'], $inlined['n0'], 'after 32 followed references the 33rd is left as written');
		$this->assertSame('end', $inlined['n8'], 'a chain of exactly 32 hops still resolves');
		$this->assertSame(['$ref' => '#/n40'], $inlined['n7'], 'a chain of 33 hops does not');
		$this->assertSame('end', $inlined['n39']);
	}//end testAChainLongerThanTheDepthLimitStopsAtThirtyTwoHops()
}//end class

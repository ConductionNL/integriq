<?php

/**
 * Unit tests for SourceCredentialRefs.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/environments-and-promotion/spec.md#requirement-credentialref-placeholders-are-re-bound-per-target-environment-never-resolved-to-a-secret-req-004
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\SourceCredentialRefs;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The scan and the rebinding of one Source's credentialRef placeholders.
 *
 * @spec openspec/specs/environments-and-promotion/spec.md#requirement-credentialref-placeholders-are-re-bound-per-target-environment-never-resolved-to-a-secret-req-004
 */
#[CoversClass(SourceCredentialRefs::class)]
class SourceCredentialRefsTest extends TestCase {

	/**
	 * An authentication subtree with two placeholders at different depths,
	 * two look-alikes that are not placeholders, and a plain value.
	 *
	 * @return array<string,mixed>
	 */
	private function authentication(): array {
		return [
			'type'    => 'oauth2',
			'client'  => ['credentialRef' => ['credentialName' => 'erp-client']],
			'headers' => [
				'x-api-key' => ['credentialRef' => ['credentialId' => '17']],
				'x-note'    => ['credentialRef' => 'not-an-array'],
				'x-mixed'   => ['credentialRef' => ['credentialId' => '9'], 'extra' => 'kept'],
			],
		];
	}//end authentication()

	/**
	 * The scan lists every placeholder's field path in walk order, and
	 * nothing that only looks like one.
	 *
	 * @return void
	 */
	public function testCollectListsEveryPlaceholderPathInWalkOrder(): void {
		$refs = new SourceCredentialRefs(slug: 'erp');
		$refs->collect(node: $this->authentication(), parentPath: 'configuration.authentication');

		$this->assertSame(
			expected: [
				['type' => 'source', 'slug' => 'erp', 'field' => 'configuration.authentication.client.credentialRef'],
				['type' => 'source', 'slug' => 'erp', 'field' => 'configuration.authentication.headers.x-api-key.credentialRef'],
			],
			actual: $refs->flagged
		);
	}//end testCollectListsEveryPlaceholderPathInWalkOrder()

	/**
	 * A subtree that is itself a placeholder is flagged once, at its own path.
	 *
	 * @return void
	 */
	public function testCollectFlagsARootPlaceholder(): void {
		$refs = new SourceCredentialRefs(slug: 'crm');
		$refs->collect(node: ['credentialRef' => ['credentialId' => '3']], parentPath: 'configuration.authentication');

		$this->assertSame(
			expected: [['type' => 'source', 'slug' => 'crm', 'field' => 'configuration.authentication.credentialRef']],
			actual: $refs->flagged
		);
	}//end testCollectFlagsARootPlaceholder()

	/**
	 * A subtree without placeholders flags nothing.
	 *
	 * @return void
	 */
	public function testCollectFlagsNothingWithoutPlaceholders(): void {
		$refs = new SourceCredentialRefs(slug: 'erp');
		$refs->collect(node: ['type' => 'basic', 'options' => ['realm' => 'x']], parentPath: 'configuration.authentication');

		$this->assertSame(expected: [], actual: $refs->flagged);
	}//end testCollectFlagsNothingWithoutPlaceholders()

	/**
	 * Without bindings, the rewrite returns the subtree unchanged.
	 *
	 * @return void
	 */
	public function testRewriteWithoutBindingsKeepsTheSubtreeUnchanged(): void {
		$refs = new SourceCredentialRefs(slug: 'erp');

		$this->assertSame(
			expected: $this->authentication(),
			actual: $refs->rewrite(node: $this->authentication(), parentPath: 'configuration.authentication')
		);
	}//end testRewriteWithoutBindingsKeepsTheSubtreeUnchanged()

	/**
	 * A field binding replaces only its own placeholder; the others and
	 * every other value stay as they were.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/environments-and-promotion/spec.md#scenario-an-operator-supplied-rebinding-replaces-the-reference-before-the-target-ever-sees-the-original
	 */
	public function testAFieldBindingReplacesOnlyItsOwnPlaceholder(): void {
		$refs = new SourceCredentialRefs(
			slug: 'erp',
			index: [
				'bySlugField' => [
					'erp|configuration.authentication.headers.x-api-key.credentialRef' => ['credentialName' => 'prod-key'],
				],
				'bySlug'      => [],
			]
		);

		$result = $refs->rewrite(node: $this->authentication(), parentPath: 'configuration.authentication');

		$expected = $this->authentication();
		$expected['headers']['x-api-key'] = ['credentialRef' => ['credentialName' => 'prod-key']];
		$this->assertSame(expected: $expected, actual: $result);
	}//end testAFieldBindingReplacesOnlyItsOwnPlaceholder()

	/**
	 * A slug-wide binding replaces every placeholder of the Source, and a
	 * field binding wins over it where both match.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/environments-and-promotion/spec.md#scenario-an-operator-supplied-rebinding-replaces-the-reference-before-the-target-ever-sees-the-original
	 */
	public function testAFieldBindingWinsOverASlugWideOne(): void {
		$refs = new SourceCredentialRefs(
			slug: 'erp',
			index: [
				'bySlugField' => [
					'erp|configuration.authentication.client.credentialRef' => ['credentialId' => '42'],
				],
				'bySlug'      => ['erp' => ['credentialName' => 'erp-prod']],
			]
		);

		$result = $refs->rewrite(node: $this->authentication(), parentPath: 'configuration.authentication');

		$this->assertSame(expected: ['credentialRef' => ['credentialId' => '42']], actual: $result['client']);
		$this->assertSame(expected: ['credentialRef' => ['credentialName' => 'erp-prod']], actual: $result['headers']['x-api-key']);
		$this->assertSame(expected: ['credentialRef' => 'not-an-array'], actual: $result['headers']['x-note']);
		$this->assertSame(
			expected: ['credentialRef' => ['credentialId' => '9'], 'extra' => 'kept'],
			actual: $result['headers']['x-mixed']
		);
		$this->assertSame(expected: 'oauth2', actual: $result['type']);
	}//end testAFieldBindingWinsOverASlugWideOne()

	/**
	 * A binding for another Source changes nothing here.
	 *
	 * @return void
	 */
	public function testABindingForAnotherSourceChangesNothing(): void {
		$refs = new SourceCredentialRefs(
			slug: 'erp',
			index: [
				'bySlugField' => [
					'crm|configuration.authentication.client.credentialRef' => ['credentialId' => '1'],
				],
				'bySlug'      => ['crm' => ['credentialId' => '2']],
			]
		);

		$this->assertSame(
			expected: $this->authentication(),
			actual: $refs->rewrite(node: $this->authentication(), parentPath: 'configuration.authentication')
		);
	}//end testABindingForAnotherSourceChangesNothing()
}//end class

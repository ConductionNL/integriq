<?php

/**
 * FlowReferenceResolver: a source's flow named by uuid or slug.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/portable-flows/specs/configuration-export-import/spec.md#requirement-a-configuration-names-flows-by-slug
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\FlowReferenceResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

#[CoversClass(\OCA\Integriq\Service\FlowReferenceResolver::class)]
class FlowReferenceResolverTest extends TestCase {

	private const UUID = '22222222-2222-4222-8222-222222222222';

	/**
	 * A resolver over a container that answers the given FlowReferences, or nothing.
	 *
	 * @param object|null $references The FlowReferences double.
	 *
	 * @return FlowReferenceResolver
	 */
	private function resolver(?object $references): FlowReferenceResolver {
		$container = $this->createMock(ContainerInterface::class);
		if ($references === null) {
			$container->method('get')->willThrowException(new RuntimeException('no openregister'));
		} else {
			$container->method('get')->with(FlowReferenceResolver::REFERENCES_CLASS)->willReturn($references);
		}

		return new FlowReferenceResolver(container: $container);
	}//end resolver()

	/**
	 * A slug is looked up in the source's organisation, preferring integriq's flows.
	 *
	 * @return void
	 */
	public function testASlugResolvesThroughOpenRegister(): void {
		$references = new class {
			/** @var list<array{0: string, 1: ?string, 2: ?string}> */
			public array $calls = [];

			/**
			 * @param string      $reference    The reference.
			 * @param string|null $organisation The organisation.
			 * @param string|null $preferApp    The preferred app.
			 *
			 * @return string|null
			 */
			public function resolve(string $reference, ?string $organisation, ?string $preferApp=null): ?string {
				$this->calls[] = [$reference, $organisation, $preferApp];
				return ($reference === 'jira-webhook' && $organisation === 'org-1') ? '22222222-2222-4222-8222-222222222222' : null;
			}
		};

		$resolver = $this->resolver(references: $references);

		$this->assertSame(self::UUID, $resolver->resolve(reference: ' jira-webhook ', organisation: 'org-1'));
		$this->assertNull($resolver->resolve(reference: 'jira-webhook', organisation: 'org-2'));
		$this->assertNull($resolver->resolve(reference: '', organisation: 'org-1'));
		$this->assertSame(['jira-webhook', 'org-1', 'integriq'], $references->calls[0]);
	}//end testASlugResolvesThroughOpenRegister()

	/**
	 * Without OpenRegister a uuid is still answered and a slug is not.
	 *
	 * @return void
	 */
	public function testWithoutOpenRegisterOnlyAUuidResolves(): void {
		$resolver = $this->resolver(references: null);

		$this->assertSame(self::UUID, $resolver->resolve(reference: strtoupper(self::UUID), organisation: null));
		$this->assertNull($resolver->resolve(reference: 'jira-webhook', organisation: 'org-1'));
	}//end testWithoutOpenRegisterOnlyAUuidResolves()
}//end class

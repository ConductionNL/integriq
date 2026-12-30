<?php

/**
 * The MCP tool surface as declared: derived reads from the register dialect, six curated actions.
 *
 * Reads the shipped register descriptor (every register.d fragment merged in)
 * and the curated tool class through OpenRegister's own attribute scanner, so
 * it asserts what an agent can find, not what a test double says.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Mcp
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.conduction.nl
 *
 * @spec openspec/specs/openconnector-mcp-tool-surface/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Mcp;

use OCA\Integriq\Mcp\IntegriqAgentTools;
use OCA\Integriq\Tests\Helpers\RegisterSchemaValidator;
use OCA\OpenRegister\Mcp\AttributeToolScanner;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * Which tools exist, and that none of them writes configuration.
 */
class McpToolSurfaceDeclarationTest extends TestCase {

	/**
	 * The eight operational schemas REQ-MCP-102 exposes.
	 */
	private const EXPOSED = ['call_log', 'endpoint', 'job', 'job_log', 'mapping', 'synchronization', 'synchronization_contract', 'synchronization_log'];

	/**
	 * Every argument a curated tool may take: target ids, the acting agent,
	 * the approval handshake, the refused override, and list filters.
	 */
	private const ALLOWED_ARGUMENTS = [
		'synchronizationId', 'sourceId', 'ids', 'agentId', 'proposalId', 'approvalId', 'forceDeletion', 'store',
		'synchronization', 'status', 'limit',
	];

	/**
	 * The derived tool ids, `integriq.{schema}.{verb}`, with their declaration.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function derivedTools(): array {
		$tools = [];
		foreach (RegisterSchemaValidator::descriptor()['components']['schemas'] as $slug => $schema) {
			$dialect = ($schema['x-openregister-mcp'] ?? ($schema['configuration']['x-openregister-mcp'] ?? null));
			if (is_array($dialect) === false || ($dialect['enabled'] ?? false) !== true) {
				continue;
			}

			foreach (($dialect['tools'] ?? []) as $verb => $tool) {
				$tools['integriq.' . $slug . '.' . $verb] = $tool;
			}
		}

		ksort($tools);

		return $tools;
	}

	/**
	 * The curated tools as OpenRegister's scanner finds them, keyed by id.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function curatedTools(): array {
		$tools = (new AttributeToolScanner())->scanClasses(appId: 'integriq', classNames: [IntegriqAgentTools::class], logger: new NullLogger());

		return array_column($tools, null, 'id');
	}

	/**
	 * Every derived tool comes from the register dialect: 8 schemas x search + get,
	 * all read; lib/Mcp holds no tool provider and no 3-segment curated id.
	 *
	 * @spec openspec/specs/openconnector-mcp-tool-surface/spec.md#scenario-the-read-surface-is-still-schema-declared-not-coded
	 * @spec openspec/specs/openconnector-mcp-tool-surface/spec.md#scenario-the-curated-surface-is-exactly-six-tools-with-the-declared-metadata
	 * @spec openspec/specs/openconnector-mcp-tool-surface/spec.md#scenario-the-derived-surface-is-16-read-tools-and-nothing-else
	 *
	 * @return void
	 */
	public function testTheReadSurfaceIsSixteenDeclaredReadsAndNothingCoded(): void {
		$derived  = $this->derivedTools();
		$expected = [];
		foreach (self::EXPOSED as $slug) {
			$expected[] = 'integriq.' . $slug . '.get';
			$expected[] = 'integriq.' . $slug . '.search';
		}

		sort($expected);
		$this->assertSame($expected, array_keys($derived));
		foreach ($derived as $id => $tool) {
			$this->assertSame('read', ($tool['scope'] ?? null), $id);
			$this->assertTrue(($tool['readOnlyHint'] ?? false), $id);
		}

		foreach (glob(__DIR__ . '/../../../lib/Mcp/*.php') as $file) {
			$code = (string)file_get_contents($file);
			$this->assertDoesNotMatchRegularExpression('/implements[^{]*IMcpToolProvider/', $code, basename($file) . ' must not provide tools in code.');
			$this->assertStringNotContainsString('getTools(', $code, basename($file) . ' must not list tools in code.');
		}

		foreach (array_keys($this->curatedTools()) as $id) {
			$this->assertMatchesRegularExpression('/^integriq\.[A-Za-z]+$/', $id, $id . ' would shadow a derived read.');
		}
	}

	/**
	 * No create/update/delete tool is derivable or curated, and no curated tool
	 * takes an argument outside ids, the agent, the approval handshake and list filters.
	 *
	 * @spec openspec/specs/openconnector-mcp-tool-surface/spec.md#scenario-no-integriq-object-write-tool-is-derivable-or-curated
	 *
	 * @return void
	 */
	public function testNoObjectWriteToolIsDerivableOrCurated(): void {
		$ids = array_merge(array_keys($this->derivedTools()), array_keys($this->curatedTools()));
		foreach ($ids as $id) {
			$this->assertDoesNotMatchRegularExpression('/\.(create|update|delete|patch|save)$/i', $id, $id . ' is a write tool.');
		}

		foreach ($this->curatedMethods() as $method) {
			foreach ($method->getParameters() as $parameter) {
				$this->assertContains($parameter->getName(), self::ALLOWED_ARGUMENTS, $method->getName() . ' takes ' . $parameter->getName());
			}
		}
	}

	/**
	 * Nothing repoints a source, adds an endpoint, toggles a job or deletes a mapping:
	 * the tools that change state take ids (strings), the agent and the approval
	 * handshake only, never a property value to store.
	 *
	 * @spec openspec/specs/openconnector-mcp-tool-surface/spec.md#scenario-an-agent-still-cannot-redirect-create-toggle-or-destroy-a-data-flow
	 *
	 * @return void
	 */
	public function testNoToolRedirectsCreatesTogglesOrDestroysADataFlow(): void {
		$curated = $this->curatedTools();
		$this->assertSame(
			['integriq.discardDeadLetters', 'integriq.listDeadLetters', 'integriq.replayDeadLetters', 'integriq.runSynchronization', 'integriq.testSource', 'integriq.testSynchronization'],
			$this->sortedKeys($curated)
		);
		foreach (array_merge(array_keys($this->derivedTools()), array_keys($curated)) as $id) {
			$this->assertDoesNotMatchRegularExpression('/enable|disable|toggle|repoint|location|endpoint\.(create|update)|mapping\.delete|source\./i', $id, $id);
		}

		$changing = ['runSynchronization', 'replayDeadLetters', 'discardDeadLetters'];
		foreach ($this->curatedMethods() as $method) {
			if (in_array($method->getName(), $changing, true) === false) {
				continue;
			}

			$this->assertNotSame('read', $curated['integriq.' . $method->getName()]['scope']);
			foreach ($method->getParameters() as $parameter) {
				$type = $parameter->getType();
				$this->assertInstanceOf(ReflectionNamedType::class, $type);
				$this->assertContains($type->getName(), ['string', 'array', 'bool'], $method->getName() . '::' . $parameter->getName());
				$this->assertContains($parameter->getName(), ['synchronizationId', 'ids', 'store', 'agentId', 'proposalId', 'approvalId', 'forceDeletion'], $method->getName() . '::' . $parameter->getName());
			}
		}
	}

	/**
	 * The ids of a tool map, sorted.
	 *
	 * @param array<string,mixed> $tools The tools by id.
	 *
	 * @return array<int,string>
	 */
	private function sortedKeys(array $tools): array {
		$keys = array_keys($tools);
		sort($keys);

		return $keys;
	}

	/**
	 * The public methods of IntegriqAgentTools that carry the McpTool attribute.
	 *
	 * @return array<int,ReflectionMethod>
	 */
	private function curatedMethods(): array {
		$methods = [];
		foreach ((new ReflectionClass(IntegriqAgentTools::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
			if ($method->getAttributes() !== []) {
				$methods[] = $method;
			}
		}

		$this->assertCount(6, $methods);

		return $methods;
	}
}

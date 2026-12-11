<?php

/**
 * The OpenRegister stubs keep the real signatures (integriq#1241).
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Stubs
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Stubs;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;

/**
 * Compares every stub under tests/stubs/OCA/OpenRegister with the real class.
 *
 * The stubs stand in for OpenRegister when it is not installed. When a stub
 * falls behind, a call with a named argument the stub lacks fails with
 * "Unknown named parameter", and the stack trace points at production code,
 * never at the stub. This test names the stub instead.
 *
 * It needs the real OpenRegister source: INTEGRIQ_OPENREGISTER_PATH, or an
 * `openregister` checkout beside this app (apps-extra, or a workspace). Without
 * one it skips and says so: drift is only measurable where the real class is.
 *
 * A method whose public parameter names differ from the real ones is drift.
 * KNOWN_DRIFT lists the drift that existed when this check landed (measured
 * against OpenRegister main 06e1f13e, 8 Dec 2026); a new entry fails, and an
 * entry that no longer drifts must be removed.
 */
class OpenRegisterStubDriftTest extends TestCase {

	/**
	 * Drift known when the check landed: "<path below the stub root>::<method>".
	 *
	 * @var list<string>
	 */
	private const KNOWN_DRIFT = [
		'AppHost/Controller/GenericHealthController.php::__construct',
		'AppHost/Controller/GenericMetricsController.php::__construct',
		'Contract/ObjectServiceInterface.php::countSearchObjects',
		'Contract/ObjectServiceInterface.php::searchObjects',
		'Contract/ObjectServiceInterface.php::searchObjectsBySlug',
		'Contract/ObjectServiceInterface.php::searchObjectsPaginated',
		'Db/RegisterMapper.php::findAll',
		'Db/SchemaMapper.php::findAll',
		'Db/SchemaMapper.php::findBySlug',
		'Dto/DeletionAnalysis.php::__construct',
		'Exception/ReferentialIntegrityException.php::__construct',
		'Mcp/Attribute/McpTool.php::__construct',
		'Mcp/AttributeToolScanner.php::scanClass',
		'Mcp/AttributeToolScanner.php::scanClasses',
		'Service/AuthorizationService.php::__construct',
		'Service/Consumer/JwtValidator.php::verifyPinned',
		'Service/Consumer/JwtValidator.php::verifySignature',
		'Service/Consumer/RsaJwsVerifier.php::verify',
		'Service/Deferral/DeferredListenerContext.php::__construct',
		'Service/FileService.php::addFile',
		'Service/FileService.php::saveFile',
		'Service/Flow/FlowConcurrency.php::map',
		'Service/Flow/FlowItems.php::item',
		'Service/Flow/FlowNodeRegistry.php::all',
		'Service/Flow/FlowResumeState.php::storableWhen',
		'Service/Form/FormSubmission.php::__construct',
		'Service/Handoff/HandoffService.php::listAvailability',
		'Service/Task/TaskService.php::offer',
	];

	/**
	 * Return-type drift known when that check landed: "<path below the stub root>::<method>".
	 * Filled from the first run against OpenRegister main; shrink it, never grow it.
	 *
	 * @var list<string>
	 */
	private const KNOWN_RETURN_DRIFT = [
		'Db/RegisterMapper.php::find',
		'Db/SchemaMapper.php::find',
		'Db/SchemaMapper.php::findBySlug',
		'Exception/ValidationException.php::getErrors',
		'Service/Flow/FlowService.php::run',
		'Service/OrganisationService.php::getActiveOrganisation',
	];

	/**
	 * The real OpenRegister lib/ folder, or null.
	 *
	 * @return string|null
	 */
	private function realLib(): ?string {
		$appRoot    = dirname(__DIR__, 3);
		$candidates = [
			(string)getenv('INTEGRIQ_OPENREGISTER_PATH'),
			dirname($appRoot) . '/openregister',
		];
		foreach ($candidates as $candidate) {
			if ($candidate !== '' && is_file($candidate . '/lib/Service/ObjectService.php') === true) {
				return $candidate . '/lib';
			}
		}

		return null;
	}//end realLib()

	/**
	 * Public method parameter names per class in one file.
	 *
	 * @param string $file The PHP file.
	 *
	 * @return array<string,array<string,list<string>>> class => method => parameter names
	 */
	private function signatures(string $file): array {
		$parser = (new ParserFactory())->createForHostVersion();
		$ast    = $parser->parse((string)file_get_contents($file));
		$found  = [];
		foreach ((new NodeFinder())->findInstanceOf($ast ?? [], Node\Stmt\ClassLike::class) as $class) {
			foreach ($class->getMethods() as $method) {
				if ($method->isPublic() === false) {
					continue;
				}

				$found[(string)$class->name][$method->name->toString()] = array_map(
					static fn (Node\Param $param): string => (string)$param->var->name,
					$method->params
				);
			}
		}

		return $found;
	}//end signatures()

	/**
	 * Every drifted stub method, with what differs.
	 *
	 * @param string $realLib The real lib/ folder.
	 *
	 * @return array<string,string> "<path>::<method>" => description
	 */
	private function drift(string $realLib): array {
		$stubRoot = dirname(__DIR__, 2) . '/stubs/OCA/OpenRegister';
		$files    = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($stubRoot, \FilesystemIterator::SKIP_DOTS));
		$drift    = [];
		foreach ($files as $file) {
			if ($file->getExtension() !== 'php') {
				continue;
			}

			$relative = ltrim(substr($file->getPathname(), strlen($stubRoot)), '/');
			if (is_file($realLib . '/' . $relative) === false) {
				continue;
			}

			$real = $this->signatures(file: $realLib . '/' . $relative);
			foreach ($this->signatures(file: $file->getPathname()) as $class => $methods) {
				foreach ($methods as $name => $params) {
					if (isset($real[$class][$name]) === false) {
						continue;
					}

					$lacks = array_values(array_diff($real[$class][$name], $params));
					$extra = array_values(array_diff($params, $real[$class][$name]));
					if ($lacks !== [] || $extra !== []) {
						$drift[$relative . '::' . $name] = 'tests/stubs/OCA/OpenRegister/' . $relative . ' ' . $class . '::' . $name
							. ' lacks [' . implode(', ', $lacks) . '], has extra [' . implode(', ', $extra) . ']';
					}
				}
			}
		}//end foreach

		ksort($drift);
		return $drift;
	}//end drift()

	/**
	 * No stub drifts further from the real OpenRegister than it did.
	 *
	 * @return void
	 */
	public function testNoNewStubDrift(): void {
		$realLib = $this->realLib();
		if ($realLib === null) {
			$this->markTestSkipped('OpenRegister is not checked out beside integriq (or at INTEGRIQ_OPENREGISTER_PATH): stub drift can only be measured against the real classes.');
		}

		$new = array_diff_key($this->drift(realLib: $realLib), array_flip(self::KNOWN_DRIFT));

		$this->assertSame(
			[],
			array_values($new),
			'These OpenRegister stubs no longer match the real class. Update the stub (not the caller): '
			. 'a named argument the stub lacks fails as "Unknown named parameter" in production code.'
		);
	}//end testNoNewStubDrift()

	/**
	 * The known-drift list does not rot: a stub brought back in line leaves it.
	 *
	 * @return void
	 */
	public function testTheKnownDriftListIsNotStale(): void {
		$realLib = $this->realLib();
		if ($realLib === null) {
			$this->markTestSkipped('OpenRegister is not checked out beside integriq (or at INTEGRIQ_OPENREGISTER_PATH): stub drift can only be measured against the real classes.');
		}

		$stale = array_values(array_diff(self::KNOWN_DRIFT, array_keys($this->drift(realLib: $realLib))));

		$this->assertSame([], $stale, 'These stubs match the real class again; remove them from KNOWN_DRIFT.');
	}//end testTheKnownDriftListIsNotStale()
	/**
	 * A declared type as one comparable string: short class names, lower case,
	 * `?T` as `T|null`, union members sorted. Null when nothing is declared.
	 *
	 * @param Node|null $type The type node.
	 *
	 * @return string|null
	 */
	private function typeString(?Node $type): ?string {
		if ($type === null) {
			return null;
		}

		$parts = [];
		if ($type instanceof Node\NullableType) {
			$parts = [(string)$this->typeString(type: $type->type), 'null'];
		} else if ($type instanceof Node\UnionType) {
			$parts = array_map(fn (Node $member): string => (string)$this->typeString(type: $member), $type->types);
		} else if ($type instanceof Node\IntersectionType) {
			$members = array_map(fn (Node $member): string => (string)$this->typeString(type: $member), $type->types);
			sort($members);
			return '(' . implode('&', $members) . ')';
		} else if ($type instanceof Node\Name) {
			$parts = [$type->getLast()];
		} else if ($type instanceof Node\Identifier) {
			$parts = [$type->toString()];
		}

		$parts = array_values(array_unique(array_map('strtolower', explode('|', implode('|', $parts)))));
		sort($parts);
		return implode('|', $parts);
	}//end typeString()

	/**
	 * Public method return types per class in one file.
	 *
	 * @param string $file The PHP file.
	 *
	 * @return array<string,array<string,string|null>> class => method => declared return type
	 */
	private function returnTypes(string $file): array {
		$parser = (new ParserFactory())->createForHostVersion();
		$ast    = $parser->parse((string)file_get_contents($file));
		$found  = [];
		foreach ((new NodeFinder())->findInstanceOf($ast ?? [], Node\Stmt\ClassLike::class) as $class) {
			foreach ($class->getMethods() as $method) {
				if ($method->isPublic() === true) {
					$found[(string)$class->name][$method->name->toString()] = $this->typeString(type: $method->returnType);
				}
			}
		}

		return $found;
	}//end returnTypes()

	/**
	 * Every stub method whose declared return type differs from the real one.
	 * A stub without a declared type is permissive and not counted.
	 *
	 * @param string $realLib The real lib/ folder.
	 *
	 * @return array<string,string> "<path>::<method>" => description
	 */
	private function returnDrift(string $realLib): array {
		$stubRoot = dirname(__DIR__, 2) . '/stubs/OCA/OpenRegister';
		$files    = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($stubRoot, \FilesystemIterator::SKIP_DOTS));
		$drift    = [];
		foreach ($files as $file) {
			$relative = ltrim(substr($file->getPathname(), strlen($stubRoot)), '/');
			if ($file->getExtension() !== 'php' || is_file($realLib . '/' . $relative) === false) {
				continue;
			}

			$real = $this->returnTypes(file: $realLib . '/' . $relative);
			foreach ($this->returnTypes(file: $file->getPathname()) as $class => $methods) {
				foreach ($methods as $name => $stubType) {
					$realType = ($real[$class][$name] ?? null);
					if ($stubType === null || array_key_exists($name, ($real[$class] ?? [])) === false || $realType === $stubType) {
						continue;
					}

					$drift[$relative . '::' . $name] = 'tests/stubs/OCA/OpenRegister/' . $relative . ' ' . $class . '::' . $name
						. ' returns ' . $stubType . ', OpenRegister returns ' . ($realType ?? '(undeclared)');
				}
			}
		}

		ksort($drift);
		return $drift;
	}//end returnDrift()

	/**
	 * No stub declares a return type the real OpenRegister method does not
	 * (cov-unit-6: a stub typed `string` for a real `?string` hid the null path).
	 *
	 * @return void
	 */
	public function testNoNewReturnTypeDrift(): void {
		$realLib = $this->realLib();
		if ($realLib === null) {
			$this->markTestSkipped('OpenRegister is not checked out beside integriq (or at INTEGRIQ_OPENREGISTER_PATH): stub drift can only be measured against the real classes.');
		}

		$new = array_diff_key($this->returnDrift(realLib: $realLib), array_flip(self::KNOWN_RETURN_DRIFT));

		$this->assertSame(
			[],
			array_values($new),
			'These OpenRegister stubs declare another return type than the real class. Update the stub: '
			. 'a test against a narrower type passes where production code meets the wider one.'
		);
	}//end testNoNewReturnTypeDrift()

	/**
	 * The known return-type drift list does not rot.
	 *
	 * @return void
	 */
	public function testTheKnownReturnDriftListIsNotStale(): void {
		$realLib = $this->realLib();
		if ($realLib === null) {
			$this->markTestSkipped('OpenRegister is not checked out beside integriq (or at INTEGRIQ_OPENREGISTER_PATH): stub drift can only be measured against the real classes.');
		}

		$stale = array_values(array_diff(self::KNOWN_RETURN_DRIFT, array_keys($this->returnDrift(realLib: $realLib))));

		$this->assertSame([], $stale, 'These stubs return the real type again; remove them from KNOWN_RETURN_DRIFT.');
	}//end testTheKnownReturnDriftListIsNotStale()
}//end class

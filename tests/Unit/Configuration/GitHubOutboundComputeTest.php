<?php

/**
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Configuration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Configuration;

use JWadhams\JsonLogic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The compute step of the outbound GitHub flows hands the case and its changed fields to the mapping.
 *
 * Evaluates the `case` node of `github-case-outbound` and `github-case-publish` as written in the
 * package, so a change to its expressions shows up in every pull request and not only in the
 * nightly Newman run (scenarios S.60 and S.63).
 *
 * @spec openspec/changes/issue-tracker-story-structure/specs/issue-tracker-sync/spec.md#requirement-dossiq-changes-to-a-story-reach-github-req-its-032
 */
final class GitHubOutboundComputeTest extends TestCase {

	private const FLOWS = __DIR__ . '/../../../configurations/github-issues/flows';

	/**
	 * The two outbound flows.
	 *
	 * @return array<string, array{string}> The flow slugs.
	 */
	public static function flows(): array {
		return [
			'github-case-outbound' => ['github-case-outbound'],
			'github-case-publish'  => ['github-case-publish'],
		];
	}//end flows()

	/**
	 * Run the flow's compute node over a run state.
	 *
	 * @param string $flow The flow slug.
	 * @param array  $data The run state: `json` (the trigger's payload) and `context`.
	 *
	 * @return array The fields the node sets, keyed by field name.
	 */
	private static function compute(string $flow, array $data): array {
		$path = self::FLOWS . '/' . $flow . '.json';
		self::assertFileExists(filename: $path);
		$definition = json_decode(json: (string)file_get_contents(filename: $path), associative: true, depth: 512, flags: JSON_THROW_ON_ERROR);

		$nodes = array_values(array: array_filter(
			array: $definition['nodes'],
			callback: static fn (array $node): bool => $node['type'] === 'openregister.set-fields'
				&& isset($node['config']['compute']['case'])
		));
		self::assertCount(expectedCount: 1, haystack: $nodes, message: $flow . ' has one compute node that builds the case');

		$result = [];
		foreach ($nodes[0]['config']['compute'] as $field => $rule) {
			$result[$field] = JsonLogic::apply($rule, $data);
		}

		return $result;
	}//end compute()

	/**
	 * A case that is the trigger's item, with no `object` key, reaches the mapping as `case`.
	 *
	 * @param string $flow The flow slug.
	 *
	 * @return void
	 */
	#[DataProvider('flows')]
	public function testTheCaseIsTheItemWhenThePayloadHasNoObject(string $flow): void {
		$item = ['id' => 'case-1', 'title' => 'Fix the login', 'externalReference' => 'gh-7'];

		$result = self::compute(flow: $flow, data: ['json' => $item, 'context' => []]);

		$this->assertSame(expected: $item, actual: $result['case']);
	}//end testTheCaseIsTheItemWhenThePayloadHasNoObject()

	/**
	 * A payload that wraps the case in `object` hands that case on, not the wrapper.
	 *
	 * @param string $flow The flow slug.
	 *
	 * @return void
	 */
	#[DataProvider('flows')]
	public function testTheCaseIsTheObjectWhenThePayloadWrapsOne(string $flow): void {
		$case = ['id' => 'case-2', 'title' => 'Ship it'];

		$result = self::compute(flow: $flow, data: ['json' => ['object' => $case, 'event' => 'updated'], 'context' => []]);

		$this->assertSame(expected: $case, actual: $result['case']);
	}//end testTheCaseIsTheObjectWhenThePayloadWrapsOne()

	/**
	 * The changed fields in the run context reach the mapping unchanged.
	 *
	 * @param string $flow The flow slug.
	 *
	 * @return void
	 */
	#[DataProvider('flows')]
	public function testTheChangedFieldsOfTheContextReachTheMapping(string $flow): void {
		$result = self::compute(flow: $flow, data: [
			'json'    => ['id' => 'case-3'],
			'context' => ['changedFields' => ['title', 'status']],
		]);

		$this->assertSame(expected: ['title', 'status'], actual: $result['changedFields']);
	}//end testTheChangedFieldsOfTheContextReachTheMapping()

	/**
	 * Without changed fields in the context the mapping gets an empty list, not null.
	 *
	 * @param string $flow The flow slug.
	 *
	 * @return void
	 */
	#[DataProvider('flows')]
	public function testTheChangedFieldsAreAnEmptyListWhenTheContextHasNone(string $flow): void {
		$result = self::compute(flow: $flow, data: ['json' => ['id' => 'case-4'], 'context' => []]);

		$this->assertSame(expected: [], actual: $result['changedFields']);
	}//end testTheChangedFieldsAreAnEmptyListWhenTheContextHasNone()
}//end class

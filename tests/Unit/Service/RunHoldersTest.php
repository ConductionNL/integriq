<?php

/**
 * Unit tests for the run holders the upload, table-sync and form-resolution
 * services work through.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/tables-bridge/spec.md#requirement-nextcloud-table-as-a-synchronization-target-req-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\OpenFormulieren\FieldResolution;
use OCA\Integriq\Service\Tables\RowWriteRun;
use OCA\Integriq\Service\UploadPlan;
use OCP\Files\File;
use OCP\Files\Folder;
use PHPUnit\Framework\TestCase;

/**
 * Tests the run holders keep what the services write into them.
 */
class RunHoldersTest extends TestCase
{
	/**
	 * An upload plan names its target and parts folder and starts with no parts and no object.
	 *
	 * @return void
	 */
	public function testUploadPlanStartsEmpty(): void
	{
		$target = $this->createMock(File::class);
		$parts  = $this->createMock(Folder::class);

		$plan = new UploadPlan(target: $target, partsFolder: $parts);

		self::assertSame($target, $plan->target);
		self::assertSame($parts, $plan->partsFolder);
		self::assertSame(0.0, $plan->numParts);
		self::assertNull($plan->objectId);
	}//end testUploadPlanStartsEmpty()

	/**
	 * The part count and object id a service writes are kept on the plan.
	 *
	 * @return void
	 */
	public function testUploadPlanKeepsPartCountAndObjectId(): void
	{
		$plan = new UploadPlan(target: $this->createMock(File::class), partsFolder: $this->createMock(Folder::class));

		$plan->numParts = 3.0;
		$plan->objectId = 'obj-7';

		self::assertSame(3.0, $plan->numParts);
		self::assertSame('obj-7', $plan->objectId);
	}//end testUploadPlanKeepsPartCountAndObjectId()

	/**
	 * A row write run keeps the columns, mapped object and table id it was given.
	 *
	 * @return void
	 */
	public function testRowWriteRunKeepsItsInputs(): void
	{
		$columns = [['id' => 1, 'title' => 'Name']];
		$mapped  = ['name' => 'Alice'];

		$run = new RowWriteRun(columns: $columns, mappedObject: $mapped, tableId: 42);

		self::assertSame($columns, $run->columns);
		self::assertSame($mapped, $run->mappedObject);
		self::assertSame(42, $run->tableId);
	}//end testRowWriteRunKeepsItsInputs()

	/**
	 * A field resolution keeps the field name and every value submitted for it.
	 *
	 * @return void
	 */
	public function testFieldResolutionKeepsFieldAndSubmittedValues(): void
	{
		$resolution = new FieldResolution(field: 'email', submittedValues: ['a@example.org', 'b@example.org']);

		self::assertSame('email', $resolution->field);
		self::assertSame(['a@example.org', 'b@example.org'], $resolution->submittedValues);
	}//end testFieldResolutionKeepsFieldAndSubmittedValues()
}//end class

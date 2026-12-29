<?php

/**
 * Unit tests for UploadPlan: one multipart upload being set up.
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
 * @link https://www.conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\UploadPlan;
use OCP\Files\File;
use OCP\Files\Folder;
use PHPUnit\Framework\TestCase;

/**
 * A plan starts with its target file and parts folder, zero parts and no object.
 *
 * @spec openspec/specs/storage-uploads/spec.md
 */
final class UploadPlanTest extends TestCase {

	/**
	 * Builds a plan over stub files.
	 *
	 * @return UploadPlan
	 */
	private function plan(): UploadPlan {
		return new UploadPlan(
			target: $this->createStub(originalClassName: File::class),
			partsFolder: $this->createStub(originalClassName: Folder::class),
		);
	}//end plan()

	/**
	 * The target and the parts folder are kept as given; nothing else is decided yet.
	 *
	 * @return void
	 */
	public function testStartsWithItsFilesAndNoPartsOrObject(): void {
		$target = $this->createStub(originalClassName: File::class);
		$parts  = $this->createStub(originalClassName: Folder::class);

		$plan = new UploadPlan(target: $target, partsFolder: $parts);

		$this->assertSame(expected: $target, actual: $plan->target);
		$this->assertSame(expected: $parts, actual: $plan->partsFolder);
		$this->assertSame(expected: 0.0, actual: $plan->numParts);
		$this->assertNull(actual: $plan->objectId);
	}//end testStartsWithItsFilesAndNoPartsOrObject()

	/**
	 * The number of parts and the owning object are set once the upload is planned.
	 *
	 * @return void
	 */
	public function testThePartCountAndTheObjectCanBeSet(): void {
		$plan = $this->plan();

		$plan->numParts = 3.0;
		$plan->objectId = 'object-uuid';

		$this->assertSame(expected: 3.0, actual: $plan->numParts);
		$this->assertSame(expected: 'object-uuid', actual: $plan->objectId);
	}//end testThePartCountAndTheObjectCanBeSet()

	/**
	 * The target file is fixed once the plan exists.
	 *
	 * @return void
	 */
	public function testTheTargetIsReadOnly(): void {
		$plan = $this->plan();

		$this->expectException(exception: \Error::class);
		$plan->target = $this->createStub(originalClassName: File::class);
	}//end testTheTargetIsReadOnly()
}//end class

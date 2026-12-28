<?php

/**
 * Test doubles that carry methods the mocked collaborator does not declare.
 *
 * PHPUnit 13 removed MockBuilder::addMethods(), so a mock can only configure a method its
 * class or interface declares. Each double below declares the extra methods a test needs.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Helpers
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Helpers;

/**
 * An object mapper with only a find() method.
 */
class FindableDouble
{
	/**
	 * Find an object.
	 *
	 * @param mixed $id The id.
	 *
	 * @return mixed
	 */
	public function find($id)
	{
		return null;
	}//end find()
}//end class

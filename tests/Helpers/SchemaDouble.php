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
 * A schema entity as the endpoint code reads it.
 */
class SchemaDouble
{
	/**
	 * Return the properties.
	 *
	 * @return array
	 */
	public function getProperties()
	{
		return [];
	}//end getProperties()

	/**
	 * Return the title.
	 *
	 * @return string
	 */
	public function getTitle()
	{
		return '';
	}//end getTitle()

	/**
	 * Return the required property names.
	 *
	 * @return array
	 */
	public function getRequired()
	{
		return [];
	}//end getRequired()
}//end class

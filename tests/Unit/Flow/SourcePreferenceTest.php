<?php

/**
 * Unit tests for a source's preference for a connected source.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Flow;

use OCA\Integriq\Flow\SourcePreference;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Integriq\Flow\SourcePreference::class)]
class SourcePreferenceTest extends TestCase
{
    /**
     * A source with no rule, or a blank one, prefers nothing.
     *
     * @return void
     */
    public function testNoRuleMeansNoPreference(): void
    {
        $this->assertNull(SourcePreference::preferred(sourceData: []));
        $this->assertNull(SourcePreference::preferred(sourceData: ['configuration' => ['preferSource' => 'app']]));
        $this->assertNull(SourcePreference::preferred(sourceData: ['configuration' => ['preferSource' => ['source' => ' ']]]));
    }//end testNoRuleMeansNoPreference()

    /**
     * The rule's source is the preferred reference.
     *
     * @return void
     */
    public function testTheRuleNamesThePreferredSource(): void
    {
        $data = ['configuration' => ['preferSource' => ['source' => 'example-app']]];

        $this->assertSame('example-app', SourcePreference::preferred(sourceData: $data));
    }//end testTheRuleNamesThePreferredSource()

    /**
     * The preferred source is connected only once its `whenSet` path holds a value.
     *
     * @return void
     */
    public function testConnectedFollowsTheWhenSetPath(): void
    {
        $data = ['configuration' => ['preferSource' => ['source' => 'example-app', 'whenSet' => 'registration.state.installed']]];

        $this->assertFalse(SourcePreference::connected(sourceData: $data, preferredData: []));
        $this->assertFalse(SourcePreference::connected(sourceData: $data, preferredData: ['configuration' => ['registration' => ['state' => []]]]));
        $this->assertFalse(SourcePreference::connected(sourceData: $data, preferredData: ['configuration' => ['registration' => 'x']]));
        $this->assertFalse(SourcePreference::connected(sourceData: $data, preferredData: ['configuration' => ['registration' => ['state' => ['installed' => false]]]]));
        $this->assertTrue(SourcePreference::connected(sourceData: $data, preferredData: ['configuration' => ['registration' => ['state' => ['installed' => true]]]]));
    }//end testConnectedFollowsTheWhenSetPath()

    /**
     * Without `whenSet` the source's credential reference is the proof.
     *
     * @return void
     */
    public function testConnectedDefaultsToTheCredential(): void
    {
        $data = ['configuration' => ['preferSource' => ['source' => 'example-app']]];

        $this->assertFalse(SourcePreference::connected(sourceData: $data, preferredData: ['configuration' => ['authentication' => ['credential' => '']]]));
        $this->assertTrue(SourcePreference::connected(sourceData: $data, preferredData: ['configuration' => ['authentication' => ['credential' => ['credentialRef' => ['credentialId' => 'c-1']]]]]));
    }//end testConnectedDefaultsToTheCredential()
}//end class

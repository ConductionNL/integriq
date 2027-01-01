<?php

/**
 * Tests for ChannelNames.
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
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\ChannelNames;
use PHPUnit\Framework\TestCase;

/**
 * Tests the mapping between channel names and kanalen.
 */
class ChannelNamesTest extends TestCase
{
    /**
     * Names become kanalen with empty filters, blanks are dropped.
     *
     * @return void
     */
    public function testNamesBecomeKanalen(): void
    {
        $result = (new ChannelNames())->intoKanalen(['name' => 'A', 'channelNames' => ['zaken', ' documenten ', '', 7]]);

        $this->assertSame(
            ['name' => 'A', 'kanalen' => [['naam' => 'zaken', 'filters' => []], ['naam' => 'documenten', 'filters' => []]]],
            $result
        );
    }//end testNamesBecomeKanalen()

    /**
     * Explicit kanalen win, so their filters are kept.
     *
     * @return void
     */
    public function testExplicitKanalenAreKept(): void
    {
        $kanalen = [['naam' => 'zaken', 'filters' => ['bron' => 'x']]];
        $result  = (new ChannelNames())->intoKanalen(['kanalen' => $kanalen, 'channelNames' => ['other']]);

        $this->assertSame(['kanalen' => $kanalen], $result);
    }//end testExplicitKanalenAreKept()

    /**
     * A body without names is left as it is.
     *
     * @return void
     */
    public function testBodyWithoutNamesIsUnchanged(): void
    {
        $this->assertSame(['name' => 'A'], (new ChannelNames())->intoKanalen(['name' => 'A']));
    }//end testBodyWithoutNamesIsUnchanged()

    /**
     * An abonnement gets the names of its kanalen.
     *
     * @return void
     */
    public function testWithNamesReadsKanalen(): void
    {
        $result = (new ChannelNames())->withNames(['kanalen' => [['naam' => 'zaken'], ['filters' => []], 'bad']]);

        $this->assertSame(['zaken'], $result['channelNames']);
        $this->assertSame([], (new ChannelNames())->withNames([])['channelNames']);
    }//end testWithNamesReadsKanalen()
}//end class

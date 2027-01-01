<?php

/**
 * Tests for KanaalNames.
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

use OCA\Integriq\Service\KanaalNames;
use PHPUnit\Framework\TestCase;

/**
 * Tests the mapping between kanaal names and kanalen.
 */
class KanaalNamesTest extends TestCase
{
    /**
     * Names become kanalen with empty filters, blanks are dropped.
     *
     * @return void
     */
    public function testNamesBecomeKanalen(): void
    {
        $result = (new KanaalNames())->intoKanalen(['name' => 'A', 'kanaalNames' => ['zaken', ' documenten ', '', 7]]);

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
        $result  = (new KanaalNames())->intoKanalen(['kanalen' => $kanalen, 'kanaalNames' => ['other']]);

        $this->assertSame(['kanalen' => $kanalen], $result);
    }//end testExplicitKanalenAreKept()

    /**
     * A body without names is left as it is.
     *
     * @return void
     */
    public function testBodyWithoutNamesIsUnchanged(): void
    {
        $this->assertSame(['name' => 'A'], (new KanaalNames())->intoKanalen(['name' => 'A']));
    }//end testBodyWithoutNamesIsUnchanged()

    /**
     * An abonnement gets the names of its kanalen.
     *
     * @return void
     */
    public function testWithNamesReadsKanalen(): void
    {
        $result = (new KanaalNames())->withNames(['kanalen' => [['naam' => 'zaken'], ['filters' => []], 'bad']]);

        $this->assertSame(['zaken'], $result['kanaalNames']);
        $this->assertSame([], (new KanaalNames())->withNames([])['kanaalNames']);
    }//end testWithNamesReadsKanalen()
}//end class

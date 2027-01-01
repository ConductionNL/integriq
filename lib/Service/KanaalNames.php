<?php

/**
 * Integriq KanaalNames.
 *
 * Converts between an abonnement's kanalen (`[{naam, filters}]`) and the plain
 * list of kanaal names a form edits, so the subscriptions page can be a
 * manifest index page with a tags field instead of a hand-written form.
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/specs/notificaties-api-connector/spec.md#requirement-abonnementen-config-ui-req-008
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

/**
 * Maps kanaal names to kanalen and back.
 */
final class KanaalNames
{
    /**
     * Fill `kanalen` from `kanaalNames` when the input carries names only.
     *
     * An input that already has `kanalen` keeps it, so the filters a caller
     * set are never dropped. `kanaalNames` is removed either way.
     *
     * @param array $data The request body.
     *
     * @return array The body with `kanalen` and without `kanaalNames`.
     *
     * @spec openspec/specs/notificaties-api-connector/spec.md#requirement-abonnementen-config-ui-req-008
     */
    public function intoKanalen(array $data): array
    {
        if (array_key_exists('kanaalNames', $data) === false) {
            return $data;
        }

        $names = $data['kanaalNames'];
        unset($data['kanaalNames']);
        if (array_key_exists('kanalen', $data) === true || is_array($names) === false) {
            return $data;
        }

        $kanalen = [];
        foreach ($names as $name) {
            if (is_string($name) === true && trim($name) !== '') {
                $kanalen[] = ['naam' => trim($name), 'filters' => []];
            }
        }

        $data['kanalen'] = $kanalen;
        return $data;
    }//end intoKanalen()

    /**
     * Add `kanaalNames` to an abonnement, read from its kanalen.
     *
     * @param array $abonnement The abonnement object.
     *
     * @return array The abonnement with `kanaalNames`.
     *
     * @spec openspec/specs/notificaties-api-connector/spec.md#requirement-abonnementen-config-ui-req-008
     */
    public function withNames(array $abonnement): array
    {
        $names = [];
        foreach ((array)($abonnement['kanalen'] ?? []) as $kanaal) {
            if (is_array($kanaal) === true && is_string($kanaal['naam'] ?? null) === true && $kanaal['naam'] !== '') {
                $names[] = $kanaal['naam'];
            }
        }

        $abonnement['kanaalNames'] = $names;
        return $abonnement;
    }//end withNames()
}//end class

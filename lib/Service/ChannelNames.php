<?php

/**
 * Integriq ChannelNames.
 *
 * Converts between an abonnement's kanalen (`[{naam, filters}]`) and the plain
 * list of channel names a form edits, so the subscriptions page can be a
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
 * Maps channel names to kanalen and back.
 */
final class ChannelNames
{
    /**
     * Fill `kanalen` from `channelNames` when the input carries names only.
     *
     * An input that already has `kanalen` keeps it, so the filters a caller
     * set are never dropped. `channelNames` is removed either way.
     *
     * @param array $data The request body.
     *
     * @return array The body with `kanalen` and without `channelNames`.
     *
     * @spec openspec/specs/notificaties-api-connector/spec.md#requirement-abonnementen-config-ui-req-008
     */
    public function intoKanalen(array $data): array
    {
        if (array_key_exists('channelNames', $data) === false) {
            return $data;
        }

        $names = $data['channelNames'];
        unset($data['channelNames']);
        if (array_key_exists('kanalen', $data) === true || is_array($names) === false) {
            return $data;
        }

        $data['kanalen'] = $this->kanalenOf(names: $names);
        return $data;
    }//end intoKanalen()

    /**
     * The kanalen of a list of names: each usable name once, with no filters.
     *
     * @param array $names The names as posted.
     *
     * @return array The kanalen.
     */
    private function kanalenOf(array $names): array
    {
        $kanalen = [];
        foreach ($names as $name) {
            $clean = is_string($name) === true ? trim($name) : '';
            if ($clean !== '') {
                $kanalen[] = ['naam' => $clean, 'filters' => []];
            }
        }

        return $kanalen;
    }//end kanalenOf()

    /**
     * Add `channelNames` to an abonnement, read from its kanalen.
     *
     * @param array $abonnement The abonnement object.
     *
     * @return array The abonnement with `channelNames`.
     *
     * @spec openspec/specs/notificaties-api-connector/spec.md#requirement-abonnementen-config-ui-req-008
     */
    public function withNames(array $abonnement): array
    {
        $names = [];
        foreach ((array)($abonnement['kanalen'] ?? []) as $channel) {
            $name = $this->nameOf(channel: $channel);
            if ($name !== '') {
                $names[] = $name;
            }
        }

        $abonnement['channelNames'] = $names;
        return $abonnement;
    }//end withNames()

    /**
     * The name of a stored kanaal.
     *
     * @param mixed $channel One entry of `kanalen`.
     *
     * @return string The name, or '' when the entry has none.
     */
    private function nameOf(mixed $channel): string
    {
        if (is_array($channel) === true && is_string($channel['naam'] ?? null) === true) {
            return $channel['naam'];
        }

        return '';
    }//end nameOf()
}//end class

<?php

/**
 * The names of the Talk (spreed) classes TalkMessageSource checks for, as empty classes.
 *
 * Required only from tests that run in a separate process, so the names never
 * leak into the rest of the suite (where Talk is absent and other tests rely on that).
 *
 * @category Test
 * @package  OCA\Integriq\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Talk\Search {
	if (class_exists(MessageSearch::class, false) === false) {
		/**
		 * Stands in for Talk's message search provider.
		 */
		class MessageSearch {
		}
	}
}

namespace OCA\Talk {
	if (class_exists(Manager::class, false) === false) {
		/**
		 * Stands in for Talk's room manager.
		 */
		class Manager {
		}
	}
}

namespace OCA\Talk\Service {
	if (class_exists(ParticipantService::class, false) === false) {
		/**
		 * Stands in for Talk's participant service.
		 */
		class ParticipantService {
		}
	}
}

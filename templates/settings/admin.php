<?php

/**
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

use OCP\Util;

$appId = OCA\Integriq\AppInfo\Application::APP_ID;
// The library stylesheet (css/nextcloud-vue.css, copied by webpack's
// LibraryStylesheetCopy): the admin bundle does not inline it, so without this
// link the shell's board look and the underline tab strip draw as unstyled
// buttons (admin-settings-tabs pixel pass, board IqBeheerinstellingen).
Util::addStyle($appId, 'nextcloud-vue');
Util::addScript($appId, $appId . '-adminSettings');
Util::addStyle($appId, 'main');

?>

<div id="settings"></div>
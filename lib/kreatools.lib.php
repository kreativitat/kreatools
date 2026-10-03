<?php
/* Copyright (C) 2024-2026 Kreativität Works <mail@kreativitat.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    kreatools/lib/kreatools.lib.php
 * \ingroup kreatools
 * \brief   Library files with common functions for KreaTools
 */

/**
 * Prepare admin pages header
 *
 * @return array
 */
function kreatoolsAdminPrepareHead()
{
	global $langs, $conf;

	// global $db;
	// $extrafields = new ExtraFields($db);
	// $extrafields->fetch_name_optionals_label('myobject');

	$langs->load("kreatools@kreatools");

	$h = 0;
	$head = array();

	$head[$h][0] = dol_buildpath("/kreatools/admin/setup.php", 1);
	$head[$h][1] = $langs->trans("Settings");
	$head[$h][2] = 'settings';
	$h++;

	$head[$h][0] = dol_buildpath('/kreatools/admin/intelligence.php', 1);
	$head[$h][1] = $langs->trans('KreaToolsIntelligence');
	$head[$h][2] = 'intelligence';
	$h++;

	/*
	$head[$h][0] = dol_buildpath("/kreatools/admin/myobject_extrafields.php", 1);
	$head[$h][1] = $langs->trans("ExtraFields");
	$nbExtrafields = is_countable($extrafields->attributes['myobject']['label']) ? count($extrafields->attributes['myobject']['label']) : 0;
	if ($nbExtrafields > 0) {
		$head[$h][1] .= ' <span class="badge">' . $nbExtrafields . '</span>';
	}
	$head[$h][2] = 'myobject_extrafields';
	$h++;
	*/

	$head[$h][0] = dol_buildpath("/kreatools/admin/about.php", 1);
	$head[$h][1] = $langs->trans("About");
	$head[$h][2] = 'about';
	$h++;

	// Show more tabs from modules
	// Entries must be declared in modules descriptor with line
	//$this->tabs = array(
	//	'entity:+tabname:Title:@kreatools:/kreatools/mypage.php?id=__ID__'
	//); // to add new tab
	//$this->tabs = array(
	//	'entity:-tabname:Title:@kreatools:/kreatools/mypage.php?id=__ID__'
	//); // to remove a tab
	complete_head_from_modules($conf, $langs, null, $head, $h, 'kreatools@kreatools');

	complete_head_from_modules($conf, $langs, null, $head, $h, 'kreatools@kreatools', 'remove');

	return $head;
}

/**
 * Return an admin label with a Dolibarr-native clickable help pictogram.
 *
 * @param Form      $form        Form helper
 * @param Translate $langs       Language handler
 * @param string    $labelKey    Translation key for the visible label
 * @param string    $helpKey     Translation key for the help text
 * @param string    $triggerKey  Stable tooltip trigger key
 * @return string
 */
function kreatoolsAdminHelpLabel($form, $langs, $labelKey, $helpKey = '', $triggerKey = '')
{
	$helpKey = $helpKey ?: $labelKey . 'Help';
	$triggerKey = $triggerKey ?: $labelKey;
	$helpText = $langs->trans($helpKey);

	if ($helpText === $helpKey) {
		return $langs->trans($labelKey);
	}

	return $form->textwithpicto(
		$langs->trans($labelKey),
		dol_escape_htmltag($helpText, 1),
		1,
		'info',
		'valignmiddle',
		1,
		3,
		'tooltip' . $triggerKey
	);
}

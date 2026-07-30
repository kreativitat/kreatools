<?php
/* Copyright (C) 2024-2026 Kreativität Works <mail@kreativitat.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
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
 * \file    kreatools/admin/about.php
 * \ingroup kreatools
 * \brief   About page of module KreaTools.
 */

// Load Dolibarr environment
$res = 0;
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
	$res = @include $_SERVER["CONTEXT_DOCUMENT_ROOT"] . "/main.inc.php";
}
$tmp = empty($_SERVER['SCRIPT_FILENAME']) ? '' : $_SERVER['SCRIPT_FILENAME'];
$tmp2 = realpath(__FILE__);
$i = strlen($tmp) - 1;
$j = strlen($tmp2) - 1;
while ($i > 0 && $j > 0 && isset($tmp[$i]) && isset($tmp2[$j]) && $tmp[$i] == $tmp2[$j]) {
	$i--;
	$j--;
}
if (!$res && $i > 0 && file_exists(substr($tmp, 0, ($i + 1)) . "/main.inc.php")) {
	$res = @include substr($tmp, 0, ($i + 1)) . "/main.inc.php";
}
if (!$res && $i > 0 && file_exists(dirname(substr($tmp, 0, ($i + 1))) . "/main.inc.php")) {
	$res = @include dirname(substr($tmp, 0, ($i + 1))) . "/main.inc.php";
}
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

// Libraries
require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';
require_once DOL_DOCUMENT_ROOT . '/core/lib/functions2.lib.php';
require_once DOL_DOCUMENT_ROOT . '/core/class/html.form.class.php';
require_once '../lib/kreatools.lib.php';

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 */

$langs->loadLangs(array("errors", "admin", "kreatools@kreatools"));

if (!$user->admin) {
	accessforbidden();
}

$backtopage = GETPOST('backtopage', 'alpha');
$form = new Form($db);

$help_url = '';
$title = 'KreaToolsAbout';

dol_include_once('/kreatools/core/modules/modKreaTools.class.php');
$tmpmodule = new modKreaTools($db);

$moduleName = $tmpmodule->getName();
$moduleVersion = $tmpmodule->getVersion();
$editorName = $tmpmodule->editor_name;
$editorUrl = $tmpmodule->editor_url;
$supportEmail = 'mail@kreativitat.com';
$logoUrl = dol_buildpath('/kreatools/img/kreatools_320.png', 1);

$aboutCapabilitySections = array(
	array(
		'title' => 'KreaToolsAboutCapabilityExportEngineTitle',
		'items' => array(
			'KreaToolsAboutCapabilityExportSwitch',
			'KreaToolsAboutCapabilityExportBlob',
			'KreaToolsAboutCapabilityExportCleanup',
			'KreaToolsAboutCapabilityExportFallback',
		),
	),
	array(
		'title' => 'KreaToolsAboutCapabilityFullListTitle',
		'items' => array(
			'KreaToolsAboutCapabilityFullListContract',
			'KreaToolsAboutCapabilityFullListPunchClock',
			'KreaToolsAboutCapabilityFullListFiltering',
		),
	),
	array(
		'title' => 'KreaToolsAboutCapabilityProductTitle',
		'items' => array(
			'KreaToolsAboutCapabilityProductSeparator',
			'KreaToolsAboutCapabilityProductNative',
			'KreaToolsAboutCapabilityProductScope',
		),
	),
	array(
		'title' => 'KreaToolsAboutCapabilitySafeguardsTitle',
		'items' => array(
			'KreaToolsAboutCapabilitySafeguardsNative',
			'KreaToolsAboutCapabilitySafeguardsEntity',
			'KreaToolsAboutCapabilitySafeguardsNoBusinessWrites',
		),
	),
);

$aboutAdminSurfaces = array(
	'KreaToolsAboutAdminSetup',
	'KreaToolsAboutAdminAbout',
);

$aboutRequirements = array(
	'KreaToolsAboutRequirementDolibarr',
	'KreaToolsAboutRequirementJavascript',
	'KreaToolsAboutRequirementListMarkup',
);

$aboutGoLiveSteps = array(
	'KreaToolsAboutGoLiveCopy',
	'KreaToolsAboutGoLiveEnable',
	'KreaToolsAboutGoLiveConfigureExport',
	'KreaToolsAboutGoLiveMarkFullLists',
	'KreaToolsAboutGoLiveValidate',
);

$aboutConfigConstants = array(
	array('KREATOOLS_EXCEL_EXPORT_ENABLED', 'KreaToolsAboutConfigExcelEnabled'),
);

$aboutPermissions = array(
	'KreaToolsAboutPermissionAdmin',
	'KreaToolsAboutPermissionInternalUsers',
);

llxHeader('', $langs->trans($title), $help_url, '', 0, 0, '', '', '', 'mod-kreatools page-admin_about');

$linkback = '<a href="' . ($backtopage ? $backtopage : DOL_URL_ROOT . '/admin/modules.php?restore_lastsearch_values=1') . '">' . $langs->trans("BackToModuleList") . '</a>';

print load_fiche_titre($langs->trans($title), $linkback, 'title_setup');

$head = kreatoolsAdminPrepareHead();
print dol_get_fiche_head($head, 'about', $langs->trans($title), 0, 'kreatools@kreatools');

print '<div class="moduledesclong">';
print '<h1>' . dol_escape_htmltag($langs->trans('KreaToolsAboutModuleTitle')) . '</h1>';
print '<p>' . dol_escape_htmltag($langs->trans('KreaToolsAboutIntro')) . '</p>';
print '<p>' . dol_escape_htmltag($langs->trans('KreaToolsAboutPitch')) . '</p>';
print '<p>' . dol_escape_htmltag($langs->trans('KreaToolsAboutForText')) . '</p>';

print '<h2>' . kreatoolsAdminHelpLabel($form, $langs, 'KreaToolsAboutCoreCapabilitiesTitle') . '</h2>';
foreach ($aboutCapabilitySections as $sectionIndex => $section) {
	print '<h3>' . ($sectionIndex + 1) . ') ' . dol_escape_htmltag($langs->trans($section['title'])) . '</h3>';
	print '<ul>';
	foreach ($section['items'] as $translationKey) {
		print '<li>' . dol_escape_htmltag($langs->trans($translationKey)) . '</li>';
	}
	print '</ul>';
}

print '<h2>' . kreatoolsAdminHelpLabel($form, $langs, 'KreaToolsAboutAdminSurfacesTitle') . '</h2>';
print '<ul>';
foreach ($aboutAdminSurfaces as $translationKey) {
	print '<li>' . dol_escape_htmltag($langs->trans($translationKey)) . '</li>';
}
print '</ul>';

print '<h2>' . kreatoolsAdminHelpLabel($form, $langs, 'KreaToolsAboutRequirementsTitle') . '</h2>';
print '<ul>';
foreach ($aboutRequirements as $translationKey) {
	print '<li>' . dol_escape_htmltag($langs->trans($translationKey)) . '</li>';
}
print '</ul>';

print '<h2>' . kreatoolsAdminHelpLabel($form, $langs, 'KreaToolsAboutGoLiveTitle') . '</h2>';
print '<ol>';
foreach ($aboutGoLiveSteps as $translationKey) {
	print '<li>' . dol_escape_htmltag($langs->trans($translationKey)) . '</li>';
}
print '</ol>';

print '<h2>' . kreatoolsAdminHelpLabel($form, $langs, 'KreaToolsAboutConfigurationTitle') . '</h2>';
print '<table>';
print '<thead><tr><th>' . dol_escape_htmltag($langs->trans('KreaToolsAboutConstantHeader')) . '</th><th>' . dol_escape_htmltag($langs->trans('KreaToolsAboutDescriptionHeader')) . '</th></tr></thead>';
print '<tbody>';
foreach ($aboutConfigConstants as $constant) {
	print '<tr><td><code>' . dol_escape_htmltag($constant[0]) . '</code></td><td>' . dol_escape_htmltag($langs->trans($constant[1])) . '</td></tr>';
}
print '</tbody>';
print '</table>';

print '<h2>' . kreatoolsAdminHelpLabel($form, $langs, 'KreaToolsAboutPermissionsTitle') . '</h2>';
print '<ul>';
foreach ($aboutPermissions as $translationKey) {
	print '<li>' . dol_escape_htmltag($langs->trans($translationKey)) . '</li>';
}
print '</ul>';

print '<h2>' . kreatoolsAdminHelpLabel($form, $langs, 'KreaToolsAboutLicense') . '</h2>';
print '<ul>';
print '<li>' . dol_escape_htmltag($langs->trans('KreaToolsAboutLicenseValue')) . '</li>';
print '<li>' . dol_escape_htmltag($langs->trans('KreaToolsAboutCommercialSupportValue')) . '</li>';
print '</ul>';

print '<h2>' . kreatoolsAdminHelpLabel($form, $langs, 'KreaToolsAboutSupportLinksTitle') . '</h2>';
print '<ul>';
print '<li>' . dol_escape_htmltag($langs->trans('KreaToolsAboutWebsite')) . ': <a target="_blank" rel="noopener noreferrer" href="' . dol_escape_htmltag($editorUrl) . '">' . dol_escape_htmltag($editorUrl) . '</a></li>';
print '<li>' . dol_escape_htmltag($langs->trans('KreaToolsAboutSupport')) . ': <a href="mailto:' . dol_escape_htmltag($supportEmail) . '">' . dol_escape_htmltag($supportEmail) . '</a></li>';
print '</ul>';

print '<h2>' . kreatoolsAdminHelpLabel($form, $langs, 'KreaToolsAboutDisclaimerTitle') . '</h2>';
print '<p>' . dol_escape_htmltag($langs->trans('KreaToolsAboutDisclaimerText')) . '</p>';
print '</div>';

print '<div class="fichecenter" style="margin-top: 18px; display:flex; gap:24px; align-items:flex-start; flex-wrap:wrap;">';

print '<div style="flex:1 1 260px; max-width:320px; text-align:center;">';
print '<img src="' . $logoUrl . '" alt="' . dol_escape_htmltag($editorName) . '" style="max-width: 260px; height: auto;">';
print '</div>';

print '<div style="flex:2 1 340px; min-width:320px;">';
print '<table class="border centpercent tableforfield">';
print '<tr><td class="titlefield">' . kreatoolsAdminHelpLabel($form, $langs, 'KreaToolsAboutModuleInfo') . '</td><td>' . dol_escape_htmltag($moduleName) . '</td></tr>';
print '<tr><td class="titlefield">' . kreatoolsAdminHelpLabel($form, $langs, 'KreaToolsAboutVersion') . '</td><td>' . dol_escape_htmltag($moduleVersion) . '</td></tr>';
print '<tr><td class="titlefield">' . kreatoolsAdminHelpLabel($form, $langs, 'KreaToolsAboutPublisher') . '</td><td><a href="' . dol_escape_htmltag($editorUrl) . '" target="_blank" rel="noopener noreferrer">' . dol_escape_htmltag($editorName) . '</a></td></tr>';
print '<tr><td class="titlefield">' . kreatoolsAdminHelpLabel($form, $langs, 'KreaToolsAboutLicense') . '</td><td>GPL-3.0-or-later</td></tr>';
print '<tr><td class="titlefield">' . kreatoolsAdminHelpLabel($form, $langs, 'KreaToolsAboutSupport') . '</td><td><a href="mailto:' . dol_escape_htmltag($supportEmail) . '">' . dol_escape_htmltag($supportEmail) . '</a></td></tr>';
print '<tr><td class="titlefield">' . kreatoolsAdminHelpLabel($form, $langs, 'KreaToolsAboutWebsite') . '</td><td><a href="' . dol_escape_htmltag($editorUrl) . '" target="_blank" rel="noopener noreferrer">' . dol_escape_htmltag($editorUrl) . '</a></td></tr>';
print '</table>';
print '</div>';
print '</div>';

print dol_get_fiche_end();
llxFooter();
$db->close();

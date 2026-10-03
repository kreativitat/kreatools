<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */


// Load Dolibarr environment
$res = 0;
// Try main.inc.php into web root known defined into CONTEXT_DOCUMENT_ROOT (not always defined)
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
	$res = @include $_SERVER["CONTEXT_DOCUMENT_ROOT"] . "/main.inc.php";
}
// Try main.inc.php into web root detected using web root calculated from SCRIPT_FILENAME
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
// Try main.inc.php using relative path
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}


require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once __DIR__.'/../lib/kreatools.lib.php';
require_once __DIR__.'/../class/kreatoolsintelligence.class.php';
$langs->loadLangs(array('admin', 'kreatools@kreatools'));
if (empty($user->admin) || !empty($user->socid) || !isModEnabled('kreatools')) {
    accessforbidden();
}
$service = new KreaToolsIntelligence($db);
$action = GETPOST('action', 'aZ09');
if ($action === 'save' || $action === 'test') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_SESSION['token'])
        || !hash_equals($_SESSION['token'], (string) GETPOST('token', 'alphanohtml'))) {
        accessforbidden();
    }
    try {
        if ($action === 'save') {
            $service->saveSettings(array(
                'enabled' => GETPOSTINT('enabled') ? 1 : 0,
                'provider' => GETPOST('provider', 'aZ09'),
                'base_url' => GETPOST('base_url', 'alphanohtml'),
                'model' => GETPOST('model', 'alphanohtml'),
                'allow_local' => GETPOSTINT('allow_local') ? 1 : 0,
                'timeout' => GETPOSTINT('timeout'),
                'max_tokens' => GETPOSTINT('max_tokens')
            ), GETPOST('api_key', 'none'), (bool) GETPOSTINT('clear_key'));
            setEventMessages($langs->trans('SetupSaved'), null, 'mesgs');
        } else {
            $result = $service->chat(array(array('role' => 'user', 'content' => 'Reply with OK.')));
            setEventMessages($langs->trans($result['ok'] ? 'KreaToolsLLMTestOK' : $result['error']), null, $result['ok'] ? 'mesgs' : 'errors');
        }
    } catch (RuntimeException $e) {
        setEventMessages($langs->trans(preg_match('/^KreaToolsLLM[A-Za-z]+$/', $e->getMessage()) ? $e->getMessage() : 'KreaToolsLLMConfigError'), null, 'errors');
    }
}
try {
    $settings = $service->getSettings();
} catch (RuntimeException $e) {
    accessforbidden($langs->trans(preg_match('/^KreaToolsLLM[A-Za-z]+$/', $e->getMessage()) ? $e->getMessage() : 'KreaToolsLLMConfigError'));
}
llxHeader('', $langs->trans('KreaToolsIntelligence'));
print load_fiche_titre($langs->trans('KreaToolsIntelligence'), '', 'title_setup');
print dol_get_fiche_head(kreatoolsAdminPrepareHead(), 'intelligence', $langs->trans('KreaToolsSetup'), -1, 'kreatools@kreatools');
print '<p>'.$langs->trans('KreaToolsLLMHelp').'</p>';
print '<form method="post" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="save">';
print '<table class="noborder centpercent">';
foreach (array('enabled', 'provider', 'base_url', 'model', 'allow_local', 'timeout', 'max_tokens') as $field) {
    print '<tr class="oddeven"><td><label for="'.$field.'">'.$langs->trans('KreaToolsLLM_'.$field).'</label></td><td>';
    if ($field === 'provider') {
        print '<select class="flat" id="provider" name="provider">';
        foreach (array('openrouter' => 'OpenRouter', 'ollama' => 'Ollama', 'compatible' => 'OpenAI-compatible') as $value => $label) {
            print '<option value="'.$value.'"'.($settings[$field] === $value ? ' selected' : '').'>'.$label.'</option>';
        }
        print '</select>';
    } elseif ($field === 'enabled' || $field === 'allow_local') {
        print '<input type="checkbox" id="'.$field.'" name="'.$field.'" value="1"'.(!empty($settings[$field]) ? ' checked' : '').'>';
    } else {
        $numeric = in_array($field, array('timeout', 'max_tokens'), true);
        print '<input class="flat minwidth300" type="'.($numeric ? 'number' : 'text').'" id="'.$field.'" name="'.$field.'" value="'.dol_escape_htmltag((string) $settings[$field]).'"'.($numeric ? ' min="1" max="'.($field === 'timeout' ? '300' : '32768').'"' : '').'>';
    }
    print '</td></tr>';
}
print '<tr class="oddeven"><td><label for="api_key">'.$langs->trans('KreaToolsLLMKey').'</label></td><td>';
print '<input type="password" id="api_key" name="api_key" value="" autocomplete="new-password"> ';
print $langs->trans($settings['has_key'] ? 'KreaToolsLLMKeySaved' : 'KreaToolsLLMKeyMissing');
print '<br><label><input type="checkbox" name="clear_key" value="1"> '.$langs->trans('KreaToolsLLMClearKey').'</label></td></tr>';
print '</table><p>'.$langs->trans('KreaToolsLLMEndpoints').'</p>';
print '<input class="button button-save" type="submit" value="'.$langs->trans('Save').'"></form>';
print '<form method="post" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'">';
print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="test">';
print '<p><button class="button" type="submit">'.$langs->trans('KreaToolsLLMTest').'</button></p></form>';
print dol_get_fiche_end();
llxFooter();
$db->close();

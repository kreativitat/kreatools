<?php
/*
 * Copyright (C) 2023 Kreativität Works <mail@kreativitat.com>
 *
 * This software is the property of Kreativitat. Use of this software is subject
 * to authorization and payment as stipulated by Kreativitat. Unauthorized use,
 * duplication, distribution, or modification of this software is strictly
 * prohibited and may be subject to legal action.
 *
 * This software is provided "as is" without any express or implied warranty.
 * In no event shall Kreativitat be liable for any damages arising from the
 * use of this software.
 *
 * For licensing information and authorization for use, please contact Kreativitat at
 * <mail@kreativitat.com>.
 */

// Load Dolibarr environment
$res = 0;
// Try several paths to find the main.inc.php file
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
if (!$res && file_exists("../main.inc.php")) {
	$res = @include "../main.inc.php";
}
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die("Include of main.inc.php fails");
}

// Include the DoliZSynch class file
require_once './kreatools.class.php';



$toolUpdatePrice = new Kreatools($db);
$result = $toolUpdatePrice->updateProductPrices();

// Main
echo "Starting updating purchase prices...\n";

// Output the result
if ($result > 0) {
	echo '<div style="color: green;">Success: Product prices have been updated.</div>';
} else {
	echo '<div style="color: red;">Error: Failed to update product prices.</div>';
}

// Include Dolibarr's footer to adhere to its UI standards
llxFooter();

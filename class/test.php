<?php
/*
 * Copyright (C) 2023 Kreativitat <mail@kreativitat.com>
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

// Include your controller class file here
require_once DOL_DOCUMENT_ROOT . '/product/class/product.class.php';



// Define the product ID and quantity for the simulation
$productId = 7603;
$qty = 6;

// Create a Product instance and fetch the product details
$product = new Product($db); // Use $db instead of $this->db
if ($product->fetch($productId) <= 0) {
	echo "Product with ID $productId not found";
	exit;
}

// Instantiate your controller

require_once DOL_DOCUMENT_ROOT . '/custom/kreatools/class/productDismantle.class.php';
$controller = new ProductDismantleController($db);

// Assuming your controller has a method to find a BOM ID for a given product ID
// Note: The findBom method should ideally take $productId as a parameter, not the entire product object
//       unless the method definition specifically requires it.
$bomId = $controller->findBom($product->id); // Assuming findBom expects a product ID

if (!$bomId) {
	echo "No BOM found for product ID $productId";
	exit;
} else {
	echo "Found for product ID $productId with id $bomId";
}

// Simulate stock movement by calling your method
try {
	$controller->produceAndConsume($bomId); // Assuming produceAndConsume also needs a User object
	echo "Stock movement simulation for product ID $productId with quantity $qty completed successfully.";
} catch (Exception $e) {
	echo "Error during stock movement simulation: " . $e->getMessage();
}

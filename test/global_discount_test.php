<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit(1);
}
require_once __DIR__.'/../class/kreatoolsglobaldiscount.class.php';

define('DOL_VERSION', '24.0.5');
define('MAIN_DB_PREFIX', 'fixture_');
function isModEnabled($module) { return $module === 'kreatools' && $GLOBALS['active']; }
function newToken() { return 'fixture'; }
function currentToken() { return newToken(); }
function dol_escape_htmltag($value) { return htmlspecialchars($value); }
function dol_syslog($message, $level) { throw new Exception($message); }
function checkDiscount($ok, $description) { if (!$ok) throw new Exception($description); }

class DiscountActor
{
    public $id = 7, $socid = 0, $grant = true;
    public function hasRight(...$keys) { return $this->grant && end($keys) === 'creer'; }
    public function load($lang) {}
    public function trans($key, ...$args) { return $key; }
}

class DiscountDB
{
    public $source, $writes = array(), $rollback = false, $fail = 0, $saved = array();
    public function begin() { $this->rollback = false; $this->writes = array(); return 1; }
    public function query($sql) { return strpos($sql, 'FOR UPDATE') !== false; }
    public function num_rows($result) { return 1; }
    public function commit() { $this->saved = $this->writes; return 1; }
    public function rollback() { $this->rollback = true; return 1; }
}

class DiscountDraft
{
    public $db, $element, $lines, $id = 9, $type = 0, $status = 0, $entity = 5, $socid = 15;
    public $table_element = 'head', $table_element_line = 'lines', $fk_element = 'parent';
    public function __construct($db) { $this->db = $db; }
    public function fetch($id)
    {
        foreach ($this->db->source as $key => $value) $this->$key = $value;
        return 1;
    }
    public function fetch_thirdparty() { return 1; }
    public function updateline(...$args)
    {
        $this->db->writes[] = $args;
        return $this->db->fail === count($this->db->writes) ? -1 : 1;
    }
    public function update_price($mode, $rounding) { return $this->db->fail === -1 ? -1 : 1; }
}

class DiscountItem
{
    public $id = 1, $qty = 2, $subprice = 100, $subprice_ttc = 123, $remise_percent = 10, $product_type = 0;
    public $special_code = 0, $fk_remise_except, $fk_product, $tva_tx = 23, $vat_src_code = 'STD';
    public $desc = 'Item', $label = 'Service', $fk_unit = 3, $pa_ht = 12, $fk_fournprice, $fk_parent_line;
    public $localtax1_tx = 0, $localtax2_tx = 0, $date_start, $date_end, $info_bits = 0, $rang = 8;
    public $ref_ext = 'ext', $ref_supplier = 'vendor', $multicurrency_subprice = 85;
    public function wasEnteredIncludingTax() { return true; }
}

function discountRequest($context, $doc)
{
    $html = KreaToolsGlobalDiscount::render($context, $doc);
    checkDiscount(preg_match('/name="ktrevision" value="([a-f0-9]+)"/', $html, $matches), 'missing revision');
    return array('ktrevision' => $matches[1], 'ktconfirm' => '1', 'token' => currentToken(), 'ktrate' => '10,00');
}

$active = true;
$_SERVER['REQUEST_METHOD'] = 'POST';
$conf = (object) array('entity' => 5);
$langs = $user = new DiscountActor();
foreach (KreaToolsGlobalDiscount::CARDS as $context => $element) {
    $db = new DiscountDB();
    $doc = $db->source = new DiscountDraft($db);
    $doc->element = $element;
    $doc->lines = array();
    checkDiscount(strpos(KreaToolsGlobalDiscount::render($context, $doc), '<form') === false, 'empty draft');
    foreach (array(array(), array('remise_percent'=>0), array('qty'=>-1), array('special_code'=>4),
        array('subprice'=>0), array('remise_percent'=>100), array('fk_remise_except'=>1), array('product_type'=>9)) as $i => $options) {
        $item = new DiscountItem();
        $item->id = $i + 1;
        foreach ($options as $key => $value) $item->$key = $value;
        $doc->lines[] = $item;
    }
    $post = discountRequest($context, $doc);
    $run = static function ($overrides = array()) use ($context, $doc, $post) {
        return KreaToolsGlobalDiscount::apply($context, $doc, $overrides + $post);
    };
    foreach (array(array($conf,'entity',9),array($user,'grant',false),array($user,'socid',2),array($doc,'status',1)) as $change) {
        list($target, $name, $value) = $change;
        $before = $target->$name;
        $target->$name = $value;
        checkDiscount(KreaToolsGlobalDiscount::render($context, $doc) === '' && $run() === 'KreaToolsDiscountDenied', $name);
        $target->$name = $before;
    }
    $active = false;
    checkDiscount(KreaToolsGlobalDiscount::render($context, $doc) === '' && $run() === 'KreaToolsDiscountDenied', 'inactive');
    $active = true;
    if ($element === 'facture') {
        $doc->type = 2;
        checkDiscount($run() === 'KreaToolsDiscountDenied', 'credit note');
        $doc->type = 0;
    }
    foreach (array('', '0', '-1', '100.01', '1e2', '1.999', array()) as $invalid) {
        checkDiscount($run(array('ktrate'=>$invalid)) === 'KreaToolsDiscountInvalid', 'invalid percentage');
    }
    checkDiscount($run(array('ktconfirm'=>'0')) === 'KreaToolsDiscountDenied', 'confirmation');
    checkDiscount($run(array('token'=>'bad')) === 'KreaToolsDiscountDenied', 'csrf');
    foreach (array(2, -1) as $failure) {
        $db->fail = $failure;
        checkDiscount($run() === 'KreaToolsDiscountFailed' && $db->rollback && !$db->saved, 'rollback');
    }
    $db->fail = 0;
    checkDiscount($run() === 'KreaToolsDiscountApplied' && count($db->saved) === 2, 'eligible lines');
    list($first, $second) = $db->saved;
    checkDiscount($first['remise_percent'] === 19.0 && $second['remise_percent'] === 10.0, 'compound');
    checkDiscount(empty($first['skip_update_total']), 'native line totals must be recalculated');
    checkDiscount($first['txtva'] === '23 (STD)' && $first['pu_ht_devise'] === 85, 'vat and currency');
    checkDiscount($element === 'order_supplier' ? $first['ref_supplier'] === 'vendor' : $first['rang'] === 8, 'line references');
    checkDiscount($element === 'propal' ? $first['pu'] === 123 : $first['pu'] === 100, 'entered price');
    $doc->lines[0]->remise_percent = 19;
    checkDiscount($run() === 'KreaToolsDiscountStale' && $db->rollback && !$db->writes, 'duplicate');
}
echo "Global discount checks passed for all four draft types.\n";

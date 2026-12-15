<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Run the actual cron class against isolated doubles, with no ERP bootstrap.
const MAIN_DB_PREFIX = 'synthetic_';
class CommonObject {}
function isModEnabled($module)
{
    return $module === 'kreaproducts' && !empty($GLOBALS['ownerEnabled']);
}
function check($condition, $message)
{
    if (!$condition) { throw new RuntimeException($message); }
    echo 'PASS '.$message.PHP_EOL;
}
class CostOwnerDb
{
    public $calls = array();
    public $failure = '';
    public $queryResult;
    public $sql = '';
    public function __construct() { $this->queryResult = new stdClass(); }
    public function begin() { $this->calls[] = 'begin'; return $this->failure !== 'begin'; }
    public function query($sql)
    {
        $this->calls[] = 'query';
        $this->sql = $sql;
        return $this->failure === 'query' ? false : $this->queryResult;
    }
    public function affected_rows($result)
    {
        check($result === $this->queryResult, 'affected count uses the actual query result');
        $this->calls[] = 'affected_rows';
        return 17;
    }
    public function commit() { $this->calls[] = 'commit'; return $this->failure !== 'commit'; }
    public function rollback() { $this->calls[] = 'rollback'; return true; }
}
$source = file_get_contents(getenv('KREATOOLS_TEST_SOURCE') ?: __DIR__.'/../class/kreatools.class.php');
eval(substr($source, strpos($source, "\nclass Kreatools")));
$conf = (object) array('global' => new stdClass());

foreach (array(0, 1) as $autoEnabled) {
    $ownerEnabled = true;
    $conf->global->KREAPRODUCTS_AUTO_SYNCH_BUY_PRICE = $autoEnabled;
    $db = new CostOwnerDb();
    $cron = new Kreatools($db);
    $cron->error = 'Previous failure';
    $cron->output = 'Previous result';
    check($cron->updateProductPrices() === 0 && $db->calls === array(),
        'KreaProducts ownership prevents every database call with auto-sync '.$autoEnabled);
    check($cron->error === '' && $cron->output === 'Legacy bulk cost refresh skipped: KreaProducts owns automatic cost synchronization.',
        'ownership skip reports native scheduler success and an honest result');
}

$ownerEnabled = false;
$db = new CostOwnerDb();
$cron = new Kreatools($db);
check($cron->updateProductPrices() === 0 && $db->calls === array('begin', 'query', 'affected_rows', 'commit'),
    'legacy fallback remains one committed native success transaction');
check($cron->output === 'Product cost prices updated: 17.' && $cron->error === '', 'legacy result includes affected products');
foreach (array('product', 'facture_fourn_det', 'facture_fourn') as $table) {
    check(strpos($db->sql, '`synthetic_'.$table.'`') !== false, 'legacy '.$table.' uses the active database prefix');
}
check(strpos($db->sql, 'llxnm_') === false && strpos($db->sql, 'ORDER BY `f`.`datec` DESC') !== false
    && strpos($db->sql, 'SELECT `d`.`pu_ht`') !== false,
    'unowned legacy calculation retains its existing latest-created raw purchase-price semantics');

$failures = array('begin' => array('begin'), 'query' => array('begin', 'query', 'rollback'),
    'commit' => array('begin', 'query', 'affected_rows', 'commit', 'rollback'));
foreach ($failures as $failure => $calls) {
    $db = new CostOwnerDb();
    $db->failure = $failure;
    $cron = new Kreatools($db);
    $cron->output = 'Previous success';
    check($cron->updateProductPrices() === -1 && $db->calls === $calls, $failure.' failure preserves transaction and rollback behavior');
    check($cron->error !== '' && $cron->output === '' && strpos($cron->error, 'synthetic_') === false,
        $failure.' failure has a sanitized error and cannot retain a success result');
}

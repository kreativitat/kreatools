<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */
require_once __DIR__.'/../class/kreatoolsmonthlysettlement.class.php';
define('MAIN_DB_PREFIX', 'test_');
date_default_timezone_set('Europe/Lisbon');
function isModEnabled($name) { return true; }
function getEntity($name) { return '1'; }
function dol_syslog($message, $level) {}
function dol_mktime($h, $m, $s, $month, $day, $year, $tz = 'tzserver')
{
    if (!$month || !$day || $month > 12 || $day > 31) { return ''; }
    return mktime($h, $m, $s, $month, $day, $year);
}
function dol_print_date($date, $format, $tz) { return date('Y-m-d', $date); }
function dol_get_last_day($year, $month, $tz) { return mktime(23, 59, 59, $month + 1, 0, $year); }
function dol_get_first_hour($date, $tz) { return strtotime(date('Y-m-d', $date)); }

class SettlementTestActor
{
    public $socid = 0;
    public $allow = true;
    public function hasRight($module, $right) { return $this->allow; }
}
class SettlementTestDb
{
    public $transaction_opened = 0;
    public $scenario = '';
    public $corrected = false;
    public $writes = 0;
    public $committed = false;
    public $rolledBack = false;
    public $queries = array();
    public function begin() { $this->transaction_opened++; return 1; }
    public function commit() { $this->transaction_opened--; $this->committed = true; return 1; }
    public function rollback() { $this->transaction_opened = 0; $this->writes = 0; $this->rolledBack = true; return 1; }
    public function escape($s) { return addslashes($s); }
    public function idate($t) { return date('Y-m-d H:i:s', $t); }
    public function fetch_object($result) { return $result->rows ? (object) array_shift($result->rows) : false; }
    public function isOld() { return in_array($this->scenario, array('correct','correction_failure','reconciled','posted')) && !$this->corrected; }
    public function query($sql)
    {
        $this->queries[] = $sql;
        $rows = array();
        if (strpos($sql, 'FROM test_user ') !== false) {
            if (strpos($sql, 'entity IN (0,5)') === false) { throw new Exception('Employee entity scope missing'); }
            $rows = $this->scenario === 'foreign_employee' ? array() : array(array('rowid' => 427));
        } elseif (strpos($sql, 'FROM test_bank_account ') !== false) {
            if (strpos($sql, 'entity=5') === false) { throw new Exception('Account entity scope missing'); }
            $rows = $this->scenario === 'missing_account' ? array() : array(array('rowid' => 47));
        } elseif (strpos($sql, 'FROM test_c_paiement ') !== false) {
            $rows = array(array('id' => 4));
        } elseif (strpos($sql, 'SELECT rowid, label') === 0) {
            if (strpos($sql, 'entity=5 AND fk_user=427') === false) { throw new Exception('Salary entity scope missing'); }
            if (in_array($this->scenario, array('replay', 'conflict', 'correct', 'correction_failure', 'reconciled', 'posted'))) {
                $rows = array(array('rowid' => 99, 'label' => 'Monthly Settlement', 'note' => 'MONTHLY_SETTLEMENT:5:427:2026-08',
                    'amount' => $this->scenario === 'conflict' ? '11.00' : '10.00'));
            }
        } elseif (strpos($sql, 'SELECT s.paye') === 0) {
            if (strpos($sql, 'b.fk_type as type') === false) { throw new Exception('Native bank payment code must use fk_type'); }
            $rows = array(array('paye' => 1, 'amount' => '10.00', 'datesp' => '2026-08-01 00:00:00', 'dateep' => '2026-08-31 00:00:00',
                'fk_user' => 427, 'label' => 'Monthly Settlement', 'note' => 'MONTHLY_SETTLEMENT:5:427:2026-08',
                'payment_id' => 100, 'payment_amount' => '10.00', 'datep' => ($this->isOld() ? '2026-08-01' : '2026-09-01').' 00:00:00', 'fk_typepayment' => 4,
                'bank_id' => 101, 'bank_amount' => $this->scenario === 'bad_readback' ? '-11.00' : '-10.00', 'fk_account' => 47,
                'dateo' => $this->isOld() ? '2026-08-01' : '2026-09-01', 'datev' => $this->isOld() ? '2026-08-01' : '2026-09-01', 'type' => 'LIQ', 'bank_label' => 'Monthly Settlement'));
        } elseif (strpos($sql, 'SELECT datep FROM test_payment_salary') === 0) {
            $rows = array(array('datep' => $this->isOld() ? '2026-08-01' : '2026-09-01'));
        } elseif (strpos($sql, 'SELECT rowid, rappro') === 0) {
            $rows = array(array('rowid' => 101, 'rappro' => $this->scenario === 'reconciled' ? 1 : 0));
        } elseif (strpos($sql, 'FROM test_accounting_bookkeeping') !== false) {
            $rows = $this->scenario === 'posted' ? array(array('rowid' => 1)) : array();
        } elseif (strpos($sql, 'SELECT fk_bank FROM test_bank_url') === 0) {
            $rows = array(array('fk_bank' => 101));
        } elseif (strpos($sql, 'FROM test_payment_salary ') !== false) {
            $rows = array(array('rowid' => 100));
        } elseif (strpos($sql, 'FROM test_bank_url ') !== false) {
            $rows = array(array('type' => 'payment_salary', 'url_id' => 100), array('type' => 'user', 'url_id' => 427));
        } else { throw new Exception('Unexpected query'); }
        return (object) array('rows' => $rows);
    }
}
#[AllowDynamicProperties]
class Salary
{
    public $id = 99;
    private $db;
    public function __construct($db) { $this->db = $db; }
    public function create($actor)
    {
        check($this->datesp > 0 && $this->dateep > 0 && date('Y-m-d', $this->dateep) === '2026-08-31', 'Invalid native salary period');
        $this->db->writes++; return $this->id;
    }
}
#[AllowDynamicProperties]
class PaymentSalary
{
    private $db;
    public function __construct($db) { $this->db = $db; }
    public function create($actor, $close)
    {
        if ($close !== 1 || date('Y-m-d', $this->datep) !== '2026-09-01' || $this->fk_typepayment !== 4) {
            throw new Exception('Wrong payment contract');
        }
        $this->db->writes++;
        return $this->db->scenario === 'payment_failure' ? -1 : 100;
    }
    public function fetch($id) { return 1; }
    public function updatePaymentDate($date)
    {
        check(date('Y-m-d', $date) === '2026-09-01', 'Wrong corrected date');
        $this->db->writes++;
        if ($this->db->scenario === 'correction_failure') { return -1; }
        $this->db->corrected = true;
        return 0;
    }
    public function addPaymentToBank($actor, $type, $label, $account, $sender, $bank)
    {
        if ($type !== 'payment_salary' || $label !== 'Monthly Settlement' || $account !== 47) { throw new Exception('Wrong bank contract'); }
        $this->db->writes++;
        return $this->db->scenario === 'bank_failure' ? -1 : 1;
    }
}
function check($condition, $message) { if (!$condition) { throw new Exception($message); } }
$conf = (object) array('entity' => 5, 'currency' => 'EUR');
$input = array('employee_id' => 427, 'period' => '2026-08', 'amount' => '10.00', 'preview' => false);
$actor = new SettlementTestActor();
foreach (array('foreign_employee', 'missing_account', 'conflict', 'payment_failure', 'bank_failure', 'bad_readback') as $scenario) {
    $db = new SettlementTestDb(); $db->scenario = $scenario;
    try { (new KreaToolsMonthlySettlement($db))->execute($actor, $input); throw new Exception('Expected rejection'); }
    catch (RuntimeException $e) { check($db->rolledBack && $db->writes === 0 && !$db->committed, 'Rollback failed: '.$scenario); }
}
foreach (array('' => 'created', 'replay' => 'existing') as $scenario => $status) {
    $db = new SettlementTestDb(); $db->scenario = $scenario;
    $result = (new KreaToolsMonthlySettlement($db))->execute($actor, $input);
    check($result['status'] === $status && $result['paid'] && $db->committed, 'Success verification failed');
    check($db->writes === ($scenario === 'replay' ? 0 : 3), 'Replay wrote data');
    check(strpos($db->queries[0], 'FOR UPDATE') !== false, 'Employee serialization lock missing');
}
$db = new SettlementTestDb();
$preview = $input; unset($preview['preview']);
check((new KreaToolsMonthlySettlement($db))->execute($actor, $preview)['status'] === 'ready' && $db->writes === 0, 'Preview mutated');
foreach (array(array('amount' => '0.00'), array('amount' => '1.234'), array('employee_id' => true), array('period' => '2026-13'), array('preview' => 'false'), array('entity' => 1)) as $bad) {
    $db = new SettlementTestDb();
    try { (new KreaToolsMonthlySettlement($db))->execute($actor, array_merge($input, $bad)); throw new Exception('Expected validation rejection'); }
    catch (InvalidArgumentException $e) { check(!$db->queries, 'Invalid input reached database'); }
}
$actor->allow = false;
try { (new KreaToolsMonthlySettlement(new SettlementTestDb()))->execute($actor, $input); throw new Exception('Expected rights rejection'); }
catch (RuntimeException $e) { check($e->getCode() === 403, 'Wrong permission error'); }
echo "PASS: rollback, entity scope, duplicate replay/conflict, payment contract, preview, validation, permissions\n";

$actor->allow = true;
foreach (array('correct','reconciled','posted','correction_failure') as $scenario) {
    $db = new SettlementTestDb(); $db->scenario=$scenario;
    $data=$input; $data['correct_payment_date']=true;
    try {
        $r=(new KreaToolsMonthlySettlement($db))->execute($actor,$data);
        check($scenario==='correct' && $r['status']==='corrected' && $db->writes===1,'Correction failed');
    } catch (RuntimeException $e) {
        check($scenario!=='correct' && $db->rolledBack && $db->writes===0,'Unsafe correction');
    }
}
$db = new SettlementTestDb(); $db->scenario='correct';
$r=(new KreaToolsMonthlySettlement($db))->execute($actor,array_merge($input,array('correct_payment_date'=>true,'preview'=>true)));
check($r['status']==='ready_to_correct' && $db->writes===0,'Correction preview wrote data');
$db = new SettlementTestDb();
$r=(new KreaToolsMonthlySettlement($db))->execute($actor,array_merge($input,array('period'=>'2026-12','preview'=>true)));
check($r['payment_date']==='2027-01-01','December rollover failed');
echo "PASS: next-month dates, December rollover, correction, reconciliation/accounting guards and rollback\n";

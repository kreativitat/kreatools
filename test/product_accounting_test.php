<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */
require_once __DIR__.'/../class/kreatoolsproductaccounting.class.php';
define('MAIN_DB_PREFIX', 'test_');
if (!defined('LOG_INFO')) define('LOG_INFO', 6);
$conf = (object) array('entity'=>5);
$perEntity = false;
function isModEnabled($module) { return true; }
function getDolGlobalString($name) { global $perEntity; return $perEntity ? '1' : ''; }
function getEntity($name) { return '1,5,8'; }
function dol_syslog($message, $level) {}
function check($ok, $message) { if (!$ok) throw new Exception($message); }
function codes($value='') { return array_fill_keys(KreaToolsProductAccounting::FIELDS, $value); }

class AccountingTestActor
{
    public $id = 7;
    public $socid = 0;
    public $denied = '';
    public function hasRight($module, $a, $b=null) { return $this->denied !== $module; }
}

class AccountingAccount
{
    public $id = 51;
    public $active = 1;
    private $db;
    public function __construct($db) { $this->db=$db; }
    public function fetch($id, $code, $currentChart)
    {
        check($id===0 && $currentChart===1, 'Native active chart lookup not requested');
        if ($this->db->scenario==='inactive') $this->active=0;
        return in_array($code,array('312','7121'),true) && $this->db->scenario!=='foreign_account' ? $this->id : 0;
    }
}

class AccountingTestDb
{
    public $transaction_opened = 0;
    public $scenario = '';
    public $products = array();
    public $perentity = array();
    public $queries = array();
    public $writes = 0;
    public $rolledBack = false;
    private $original;
    public function __construct()
    {
        foreach (array(10,11) as $id) $this->products[$id]=array_merge(array('rowid'=>(string)$id,'entity'=>'5','ref'=>'P'.$id,
            'label'=>'Fixture','price'=>'12.50000000','stockable_product'=>'1','duration'=>'h','tms'=>'original'),codes());
    }
    public function begin() { $this->original=array($this->products,$this->perentity); $this->transaction_opened++; return 1; }
    public function commit() { if ($this->scenario==='commit_failure') return 0; $this->transaction_opened--; return 1; }
    public function rollback()
    {
        if ($this->original) list($this->products,$this->perentity)=$this->original;
        $this->transaction_opened=0; $this->rolledBack=true; return 1;
    }
    public function escape($value) { return addslashes($value); }
    public function fetch_object($r) { return $r->rows ? (object)array_shift($r->rows) : false; }
    public function query($sql)
    {
        $this->queries[]=$sql;
        $rows=array();
        if (strpos($sql,'SELECT rowid FROM test_accounting_account')===0) {
            check(strpos($sql,'entity=5 AND active=1 FOR UPDATE')!==false,'Account lock scope missing');
            $rows=array(array('rowid'=>'51'));
        } elseif (strpos($sql,'SELECT * FROM test_product_perentity')===0) {
            check(strpos($sql,'entity=5')!==false,'Per-entity read scope missing');
            preg_match('/fk_product=(\d+)/',$sql,$m);
            if (isset($this->perentity[$m[1]])) $rows=array($this->perentity[$m[1]]);
        } elseif (strpos($sql,'SELECT * FROM test_product ')===0) {
            preg_match('/rowid=(\d+)/',$sql,$m);
            if (isset($this->products[$m[1]])) {
                $row=$this->products[$m[1]];
                if ($this->scenario==='bad_readback' && $this->writes && strpos($sql,'FOR UPDATE')===false) $row['accountancy_code_buy']='999';
                $rows=array($row);
            }
        } elseif (strpos($sql,'UPDATE test_product')===0) {
            check(strpos($sql,' AND entity=5')!==false,'Write ownership scope missing');
            preg_match('/(?:rowid|fk_product)=(\d+)/',$sql,$m); $id=(int)$m[1];
            if ($this->scenario==='write_failure' && $id===11) return false;
            preg_match('/ SET (.+) WHERE /',$sql,$set);
            preg_match_all("/(accountancy_code_[a-z_]+)='([^']*)'/",$set[1],$fields,PREG_SET_ORDER);
            $per=strpos($sql,'test_product_perentity')!==false;
            foreach ($fields as $field) {
                check(in_array($field[1],KreaToolsProductAccounting::FIELDS,true),'Uncontrolled SQL column');
                if ($per) $this->perentity[$id][$field[1]]=$field[2]; else $this->products[$id][$field[1]]=$field[2];
            }
            $this->writes++;
        } elseif (strpos($sql,'INSERT INTO test_product_perentity')===0) {
            preg_match('/\(fk_product,entity,(.+)\) VALUES \((\d+),5,(.+)\)/',$sql,$m);
            check(!empty($m),'Per-entity insert scope missing');
            $fields=explode(',',$m[1]); $values=str_getcsv($m[3],',',"'"); $id=(int)$m[2];
            $this->perentity[$id]=array_merge(array('rowid'=>'99','fk_product'=>(string)$id,'entity'=>'5'),array_fill_keys(KreaToolsProductAccounting::FIELDS,null),array_combine($fields,$values));
            $this->writes++;
        } else throw new Exception('Unexpected fixture query: '.$sql);
        return (object)array('rows'=>$rows);
    }
}

function input($ids=array(10))
{
    $updates=array();
    foreach ($ids as $id) $updates[]=array('product_id'=>$id,'accounts'=>array('accountancy_code_buy'=>'312'),'expected'=>codes());
    return array('updates'=>$updates,'preview'=>false);
}
function rejected($db,$actor,$data,$code)
{
    try { (new KreaToolsProductAccounting($db))->execute($actor,$data); throw new Exception('Expected rejection'); }
    catch (RuntimeException $e) { check($e->getCode()===$code,'Wrong rejection: '.$e->getMessage()); }
    catch (InvalidArgumentException $e) { check($e->getCode()===$code,'Wrong validation rejection'); }
}
$actor=new AccountingTestActor();
foreach (array('produit','accounting') as $denied) {
    $db=new AccountingTestDb(); $actor->denied=$denied; rejected($db,$actor,input(),403); check(!$db->queries,'Denied request reached DB');
}
$actor->denied=''; $actor->socid=9; $db=new AccountingTestDb(); rejected($db,$actor,input(),403); $actor->socid=0;

$db=new AccountingTestDb(); $data=input(); unset($data['preview']);
$r=(new KreaToolsProductAccounting($db))->execute($actor,$data);
check($r['status']==='preview' && $db->writes===0 && $db->rolledBack,'Default preview wrote');
check(!array_filter($db->queries,function($s){return strpos($s,'FOR UPDATE')!==false;}),'Preview locks rows');

$db=new AccountingTestDb(); $original=$db->products[10];
$r=(new KreaToolsProductAccounting($db))->execute($actor,input());
check($r['changed_products']===1 && $db->writes===1,'Expected assignment missing');
check($db->products[10]===array_merge($original,array('accountancy_code_buy'=>'312')),'Unrelated metadata changed');
$r=(new KreaToolsProductAccounting($db))->execute($actor,input());
check($r['changed_products']===0 && $db->writes===1,'Identical replay wrote');
check(strpos($db->queries[0],'FOR UPDATE')!==false,'Product lock missing');

foreach (array('inactive'=>409,'foreign_account'=>409,'write_failure'=>500,'bad_readback'=>500,'commit_failure'=>500) as $scenario=>$code) {
    $db=new AccountingTestDb(); $original=$db->products; $db->scenario=$scenario;
    rejected($db,$actor,input(array(10,11)),$code);
    check($db->rolledBack && $db->products===$original && !$db->transaction_opened,'Atomic rollback failed: '.$scenario);
}
$db=new AccountingTestDb(); $db->products[10]['entity']='8'; rejected($db,$actor,input(),403); check(!$db->writes,'Global shared product changed outside owner');
$db=new AccountingTestDb(); $db->products[10]['entity']='12'; rejected($db,$actor,input(),403);
$db=new AccountingTestDb(); $db->products[10]['accountancy_code_sell']='7121'; rejected($db,$actor,input(),409);
$db=new AccountingTestDb(); $db->transaction_opened=1; rejected($db,$actor,input(),409); check(!$db->queries,'Nested transaction accepted');

$bad=array();
$d=input();$d['entity']=8;$bad[]=$d;
$d=input();$d['preview']='false';$bad[]=$d;
$d=input();$d['updates'][0]['product_id']=true;$bad[]=$d;
$d=input(array(10,10));$bad[]=$d;
$d=input();$d['updates'][0]['accounts']=array('price'=>'99');$bad[]=$d;
$d=input();$d['updates'][0]['accounts']['accountancy_code_buy']="312' OR 1=1";$bad[]=$d;
$d=input();unset($d['updates'][0]['expected']['accountancy_code_sell']);$bad[]=$d;
$d=input();$d['updates']=array_fill(0,101,$d['updates'][0]);$bad[]=$d;
foreach ($bad as $d) { $db=new AccountingTestDb(); rejected($db,$actor,$d,400); check(!$db->queries,'Malformed input reached DB'); }

$perEntity=true; $db=new AccountingTestDb(); $db->products[10]['entity']='8';$original=$db->products;
$d=input();$d['updates'][0]['expected']=array_fill_keys(KreaToolsProductAccounting::FIELDS,null);
$r=(new KreaToolsProductAccounting($db))->execute($actor,$d);
check($db->products===$original && $db->perentity[10]['entity']==='5' && $db->perentity[10]['accountancy_code_buy']==='312','Per-entity insert escaped parent scope');
$r=(new KreaToolsProductAccounting($db))->execute($actor,$d);check($r['changed_products']===0,'Per-entity replay wrote');
$d['updates'][0]['expected']['accountancy_code_buy']='312';$d['updates'][0]['accounts']['accountancy_code_buy']='';
$r=(new KreaToolsProductAccounting($db))->execute($actor,$d);check($db->perentity[10]['accountancy_code_buy']==='','Explicit account clearing failed');
echo "PASS: permission denial, native chart validation, preview, owner/shared isolation, scoped clearing, replay/conflict, bounded input and atomic failure/rollback\n";

<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */
// Run only in an explicitly selected non-production Dolibarr container. All
// fixture writes use connection-local TEMPORARY tables shadowing core names.
if (PHP_SAPI !== 'cli' || getenv('KREATOOLS_RUN_TEMPORARY_TESTS') !== '1' || empty($argv[1])) {
    throw new RuntimeException('Explicit non-production root and temporary-fixture opt-in required');
}
require rtrim($argv[1], '/').'/master.inc.php';
require_once DOL_DOCUMENT_ROOT.'/accountancy/class/accountingaccount.class.php';
require_once __DIR__.'/../class/kreatoolsproductaccounting.class.php';
set_exception_handler(function ($error) { fwrite(STDERR,$error->getMessage()."\n"); exit(1); });
function fixtureQuery($sql) { global $db; $r=$db->query($sql); if (!$r) throw new RuntimeException($db->lasterror()); return $r; }
function fixtureCodes($value='') { return array_fill_keys(KreaToolsProductAccounting::FIELDS,$value); }
function fixtureAssert($ok,$message) { if (!$ok) throw new RuntimeException($message); }
function fixtureInput($id,$expected,$account='312') { return array('product_id'=>$id,'accounts'=>array('accountancy_code_buy'=>$account),'expected'=>$expected); }
class AccountingIntegrationActor
{
    public $id=1;
    public $socid=0;
    public function hasRight($module,$a,$b=null) { return true; }
}
$conf->entity=5;
$conf->global->MAIN_PRODUCT_PERENTITY_SHARED=0;
$chart=fixtureQuery('SELECT rowid,pcg_version FROM '.MAIN_DB_PREFIX.'accounting_system ORDER BY rowid LIMIT 1');
$chart=$db->fetch_object($chart);
fixtureAssert((bool)$chart,'A native accounting-system fixture source is required');
$conf->global->CHARTOFACCOUNTS=$chart->rowid;
$columns=implode(',',array_map(function($field){return $field.' varchar(32) NULL';},KreaToolsProductAccounting::FIELDS));
$created=array();
try {
    fixtureQuery('CREATE TEMPORARY TABLE '.MAIN_DB_PREFIX.'product (rowid int PRIMARY KEY,entity int,ref varchar(128),label varchar(128),price decimal(24,8),stockable_product int,duration varchar(16),tms timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,'.$columns.') ENGINE=InnoDB');
    $created[]='product';
    fixtureQuery('CREATE TEMPORARY TABLE '.MAIN_DB_PREFIX.'product_perentity (rowid int AUTO_INCREMENT PRIMARY KEY,fk_product int,entity int,'.$columns.',UNIQUE KEY fixture_scope(fk_product,entity)) ENGINE=InnoDB');
    $created[]='product_perentity';
    fixtureQuery('CREATE TEMPORARY TABLE '.MAIN_DB_PREFIX.'accounting_account (rowid int PRIMARY KEY,entity int,datec datetime,tms timestamp DEFAULT CURRENT_TIMESTAMP,fk_pcg_version varchar(32),pcg_type varchar(32),account_number varchar(32),account_parent int,label varchar(128),labelshort varchar(128),fk_accounting_category int,fk_user_author int,fk_user_modif int,active int,reconcilable int) ENGINE=InnoDB');
    $created[]='accounting_account';
    // Every CREATE must succeed before any INSERT is attempted. No permanent
    // table can receive a fixture if shadow-table creation is denied.
    foreach (array(11=>5,12=>5,13=>1,14=>999) as $id=>$owner) {
        $fields=implode(',',KreaToolsProductAccounting::FIELDS);
        fixtureQuery('INSERT INTO '.MAIN_DB_PREFIX.'product (rowid,entity,ref,label,price,stockable_product,duration,'.$fields.") VALUES (".$id.','.$owner.",'FIXTURE-".$id."','Fixture',12.50000000,1,'h','".implode("','",fixtureCodes())."')");
    }
    foreach (array(array(91,5,'312',1,$chart->pcg_version),array(92,5,'999',0,$chart->pcg_version),array(93,8,'714',1,$chart->pcg_version),array(94,5,'777',1,'other-fixture-chart')) as $a) {
        fixtureQuery('INSERT INTO '.MAIN_DB_PREFIX."accounting_account (rowid,entity,account_number,active,fk_pcg_version,label,reconcilable) VALUES (".$a[0].','.$a[1].",'".$a[2]."',".$a[3].",'".$db->escape($a[4])."','Fixture',0)");
    }
    $actor=new AccountingIntegrationActor(); $service=new KreaToolsProductAccounting($db);
    $r=$service->execute($actor,array('updates'=>array(fixtureInput(11,fixtureCodes()))));
    fixtureAssert($r['status']==='preview','Native preview failed');
    $r=$service->execute($actor,array('preview'=>false,'updates'=>array(fixtureInput(11,fixtureCodes()))));
    fixtureAssert($r['changed_products']===1,'Native assignment failed');
    $r=$service->execute($actor,array('preview'=>false,'updates'=>array(fixtureInput(11,fixtureCodes()))));
    fixtureAssert($r['changed_products']===0,'Native replay changed data');
    $expected=fixtureCodes();$expected['accountancy_code_buy']='312';
    $wrong=fixtureCodes();$wrong['accountancy_code_sell']='stale';
    try {
        $service->execute($actor,array('preview'=>false,'updates'=>array(fixtureInput(11,$expected,''),fixtureInput(12,$wrong))));
        throw new RuntimeException('Concurrent conflict was accepted');
    } catch (RuntimeException $error) { fixtureAssert($error->getCode()===409,'Wrong concurrency rejection'); }
    $row=$db->fetch_object(fixtureQuery('SELECT * FROM '.MAIN_DB_PREFIX.'product WHERE rowid=11'));
    fixtureAssert($row->accountancy_code_buy==='312' && $row->price==='12.50000000' && (int)$row->stockable_product===1 && $row->duration==='h','Rollback or metadata preservation failed');
    foreach (array('999','714','777') as $invalid) {
        try { $service->execute($actor,array('preview'=>false,'updates'=>array(fixtureInput(12,fixtureCodes(),$invalid)))); throw new RuntimeException('Invalid native account accepted'); }
        catch (RuntimeException $error) { fixtureAssert($error->getCode()===409,'Wrong chart/entity/activation rejection'); }
    }
    try { $service->execute($actor,array('preview'=>false,'updates'=>array(fixtureInput(14,fixtureCodes())))); throw new RuntimeException('Foreign product accepted'); }
    catch (RuntimeException $error) { fixtureAssert($error->getCode()===403,'Wrong product isolation rejection'); }
    $conf->global->MAIN_PRODUCT_PERENTITY_SHARED=1;
    fixtureQuery('INSERT INTO '.MAIN_DB_PREFIX."product_perentity (fk_product,entity,accountancy_code_buy) VALUES (13,8,'714')");
    $service->execute($actor,array('preview'=>false,'updates'=>array(fixtureInput(13,fixtureCodes(null)))));
    $rows=fixtureQuery('SELECT entity,accountancy_code_buy FROM '.MAIN_DB_PREFIX.'product_perentity WHERE fk_product=13 ORDER BY entity');
    $a=$db->fetch_object($rows);$b=$db->fetch_object($rows);
    fixtureAssert((int)$a->entity===5 && $a->accountancy_code_buy==='312' && (int)$b->entity===8 && $b->accountancy_code_buy==='714','Native per-entity isolation failed');
    echo "PASS: native MariaDB transactions, AccountingAccount chart/entity/activation checks, duplicate replay, concurrent rollback, metadata and per-entity isolation\n";
} finally {
    foreach (array_reverse($created) as $table) fixtureQuery('DROP TEMPORARY TABLE '.MAIN_DB_PREFIX.$table);
}

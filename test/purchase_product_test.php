<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */
require_once __DIR__.'/../class/kreatoolspurchaseproduct.class.php';
define('MAIN_DB_PREFIX', 'test_');
if (!defined('LOG_INFO')) define('LOG_INFO', 6);
$conf = (object) array('entity'=>8);
$purchaseModuleEnabled = true;
$auditMessages = array();
$checks = 0;
function getEntity($element) { return '1,8'; }
function isModEnabled($module) { global $purchaseModuleEnabled; return $module==='kreatools' && $purchaseModuleEnabled; }
function dol_syslog($message, $level) { global $auditMessages; $auditMessages[] = $message; }
function purchaseCheck($condition, $message)
{
    global $checks;
    $checks++;
    if (!$condition) throw new Exception($message);
}

class PurchaseTestActor
{
    public $id = 7;
    public $admin = 1;
    public $socid = 0;
    public $denied = array();
    public function hasRight(...$path) { return !in_array(implode('/', $path), $this->denied, true); }
}

/** Only explicitly allowed purchase identity SQL exists in this disposable fixture. */
class PurchaseTestDb
{
    public $transaction_opened = 0;
    public $store;
    public $queries = array();
    public $writes = 0;
    public $scenario = '';
    public $commits = 0;
    public $rollbacks = 0;
    private $original;
    private $affected = 0;

    public function __construct()
    {
        $this->store = array(
            'product'=>array(
                500=>array('rowid'=>'500','entity'=>'8','fk_product_type'=>'0','price'=>'19.00000000','stock'=>'37.50'),
                600=>array('rowid'=>'600','entity'=>'8','fk_product_type'=>'0','price'=>'1.00000000','stock'=>null),
            ),
            'societe'=>array(102=>array('rowid'=>'102','entity'=>'1')),
            'product_fournisseur_price'=>array(765=>array('rowid'=>'765','entity'=>'1','fk_soc'=>'102',
                'ref_fourn'=>'CA21297','fk_product'=>'600','status'=>'1','price'=>'9.00000000')),
            'facture_fourn'=>array(
                100=>array('rowid'=>'100','entity'=>'8','fk_soc'=>'102','fk_statut'=>'2','paye'=>'1','total_ht'=>'38.00000000'),
                101=>array('rowid'=>'101','entity'=>'8','fk_soc'=>'102','fk_statut'=>'1','paye'=>'0','total_ht'=>'18.00000000'),
            ),
            'commande_fournisseur'=>array(
                200=>array('rowid'=>'200','entity'=>'8','fk_soc'=>'102','fk_statut'=>'2','total_ht'=>'38.00000000'),
                201=>array('rowid'=>'201','entity'=>'8','fk_soc'=>'102','fk_statut'=>'2','total_ht'=>'18.00000000'),
            ),
            'facture_fourn_det'=>array(), 'commande_fournisseurdet'=>array(),
        );
        foreach (array('facture_fourn_det'=>'fk_facture_fourn','commande_fournisseurdet'=>'fk_commande') as $table=>$parentField) {
            $base = $table === 'facture_fourn_det' ? 100 : 200;
            foreach (array(0,1) as $offset) {
                $lineId = $base * 10 + $offset;
                $this->store[$table][$lineId] = array('rowid'=>(string) $lineId, $parentField=>(string) ($base+$offset),
                    'fk_product'=>'500','ref'=>'CA21297','description'=>'Original supplier text', 'label'=>null,
                    'qty'=>'10','pu_ht'=>'3.80000000','subprice'=>'3.80000000','total_ht'=>'38.00000000',
                    'tva'=>'2.28000000','total_ttc'=>'40.28000000','fk_code_ventilation'=>'91','fk_unit'=>null,
                    'multicurrency_subprice'=>'3.80000000','extraparams'=>null,'special_code'=>'0');
            }
        }
    }
    public function begin() { $this->original=$this->store; $this->transaction_opened++; return 1; }
    public function commit()
    {
        if ($this->scenario==='commit_failure') return 0;
        $this->transaction_opened--; $this->commits++; return 1;
    }
    public function rollback()
    {
        $this->rollbacks++;
        if ($this->scenario==='rollback_failure') return 0;
        $this->store=$this->original; $this->transaction_opened=0; return 1;
    }
    public function escape($value) { return addslashes($value); }
    public function affected_rows($result) { return $this->affected; }
    public function fetch_object($result) { return $result->rows ? (object) array_shift($result->rows) : false; }
    public function query($sql)
    {
        $this->queries[]=$sql;
        $this->affected=0;
        $rows=array();
        if (preg_match('/^SELECT \* FROM test_([a-z_]+) WHERE rowid=(\d+)( FOR UPDATE)?$/D', $sql, $m)) {
            $table=$m[1]; $id=(int) $m[2];
            purchaseCheck(isset($this->store[$table]), 'Query escaped permitted fixture tables');
            if ($this->scenario==='read_failure' && $table==='facture_fourn_det') return false;
            if (isset($this->store[$table][$id])) {
                $row=$this->store[$table][$id];
                if ($this->scenario==='bad_readback' && $this->writes && empty($m[3]) && $table==='facture_fourn_det') {
                    $row['total_ht']='999.00000000';
                }
                $rows=array($row);
            }
        } elseif (strpos($sql,'SELECT * FROM test_product_fournisseur_price WHERE ')===0) {
            $byTarget = strpos($sql,'fk_soc=102 AND fk_product=600 AND entity IN (1,8) ORDER BY rowid')!==false;
            purchaseCheck($byTarget || strpos($sql,"fk_soc=102 AND ref_fourn='CA21297' AND entity IN (1,8) ORDER BY rowid")!==false,
                'Supplier mapping read lost native entity or exact-reference scope');
            $rows=array_values(array_filter($this->store['product_fournisseur_price'],function($row) use ($byTarget) {
                return $row['fk_soc']==='102' && in_array($row['entity'],array('1','8'),true)
                    && (!$byTarget || $row['fk_product']==='600');
            }));
        } elseif (preg_match("/^UPDATE test_(facture_fourn_det|commande_fournisseurdet) SET fk_product=600 WHERE rowid=(\d+) AND (fk_facture_fourn|fk_commande)=(\d+) AND fk_product=500 AND ref='(CA21297|)'$/D",$sql,$m)) {
            purchaseCheck($this->transaction_opened===1, 'Write occurred outside outer transaction');
            $table=$m[1]; $id=(int) $m[2];
            if ($this->scenario==='write_failure' && $id===1001) return false;
            if ($this->scenario==='zero_affected') return (object) array('rows'=>array());
            $row=&$this->store[$table][$id];
            purchaseCheck($row[$m[3]]===$m[4] && $row['fk_product']==='500' && $row['ref']===$m[5], 'Write guard failed');
            $row['fk_product']='600'; $this->writes++; $this->affected=1;
        } else {
            throw new Exception('Unexpected or unrelated mutation: '.$sql);
        }
        return (object) array('rows'=>$rows);
    }
}

function purchaseInput($updates=null)
{
    return array('supplier_id'=>102,'supplier_ref'=>'CA21297','source_product_id'=>500,'target_product_id'=>600,
        'reason'=>'Correct reviewed historical supplier product identity', 'updates'=>$updates ?: array(
            array('document_type'=>'supplier_invoice','document_id'=>100,'line_id'=>1000)));
}
function purchaseBlankInput($updates=null)
{
    $input=purchaseInput($updates); $input['supplier_ref']=''; $input['confirm_unreferenced']=true;
    return $input;
}
function purchaseBlankDb()
{
    $db=new PurchaseTestDb();
    $db->store['facture_fourn_det'][1000]['ref']='';
    $db->store['facture_fourn_det'][1001]['ref']='';
    $db->store['product_fournisseur_price'][765]['ref_fourn']='DIFFERENT-STORED-SUPPLIER-CODE';
    return $db;
}
function purchasePreview($db, $actor, $input)
{
    unset($input['preview']);
    return (new KreaToolsPurchaseProduct($db))->execute($actor, $input);
}
function purchaseApplyInput($preview, $input)
{
    $input['preview']=false;
    $input['updates']=array();
    foreach ($preview['lines'] as $line) {
        $input['updates'][]=array('document_type'=>$line['document_type'],'document_id'=>$line['document_id'],
            'line_id'=>$line['line_id'],'expected_hash'=>$line['before_hash']);
    }
    return $input;
}
function purchaseReject($db, $actor, $input, $code)
{
    try {
        (new KreaToolsPurchaseProduct($db))->execute($actor,$input);
    } catch (Throwable $error) {
        purchaseCheck($error->getCode()===$code, 'Wrong rejection '.$error->getCode().': '.$error->getMessage());
        return;
    }
    throw new Exception('Expected rejection '.$code);
}

$actor=new PurchaseTestActor();
foreach (array(array('produit/lire'),array('produit/creer'),array('fournisseur/facture/creer'),
    array('fournisseur/commande/creer','supplier_order/creer')) as $denied) {
    $actor->denied=$denied; $db=new PurchaseTestDb(); purchaseReject($db,$actor,purchaseInput(),403);
    purchaseCheck(!$db->queries, 'Permission denial reached database');
}
$actor->denied=array();
$purchaseModuleEnabled=false; $db=new PurchaseTestDb(); purchaseReject($db,$actor,purchaseInput(),409);
purchaseCheck(!$db->queries,'Disabled module reached database'); $purchaseModuleEnabled=true;
foreach (array('admin'=>0,'socid'=>42) as $field=>$value) {
    $old=$actor->$field; $actor->$field=$value; $db=new PurchaseTestDb(); purchaseReject($db,$actor,purchaseInput(),403);
    purchaseCheck(!$db->queries,'External/nonadmin caller reached database'); $actor->$field=$old;
}

$db=new PurchaseTestDb(); $original=$db->store; $input=purchaseInput();
$preview=purchasePreview($db,$actor,$input);
purchaseCheck($preview['status']==='preview' && $preview['changed_lines']===1 && $db->store===$original && !$db->writes && $db->rollbacks===1,
    'Default preview changed data');
purchaseCheck(!array_filter($db->queries,function($sql){return strpos($sql,'FOR UPDATE')!==false;}),'Preview acquired write locks');
purchaseCheck($preview['lines'][0]['source_hash']===$preview['lines'][0]['before_hash']
    && $preview['lines'][0]['after_hash']!==$preview['lines'][0]['before_hash'],'Preview did not fingerprint desired identity');
$apply=purchaseApplyInput($preview,$input);
$result=(new KreaToolsPurchaseProduct($db))->execute($actor,$apply);
$expected=$original; $expected['facture_fourn_det'][1000]['fk_product']='600';
purchaseCheck($result['status']==='applied' && $result['changed_lines']===1 && $db->store===$expected && $db->commits===1,
    'Identity correction changed money, status, units or unrelated data');
purchaseCheck($result['lines'][0]['after_hash']===$preview['lines'][0]['after_hash'],'Applied state differs from preview');
$writes=$db->writes; $replay=(new KreaToolsPurchaseProduct($db))->execute($actor,$apply);
purchaseCheck($replay['changed_lines']===0 && $db->writes===$writes,'Exact retry duplicated writes');
$targetPreview=purchasePreview($db,$actor,$input);
$targetApply=purchaseApplyInput($targetPreview,$input);
purchaseCheck((new KreaToolsPurchaseProduct($db))->execute($actor,$targetApply)['changed_lines']===0,'Desired-state preview could not replay');
$db->store['facture_fourn_det'][1000]['description']='Concurrent correction';
purchaseReject($db,$actor,$apply,409);
purchaseCheck($db->writes===$writes,'Replay accepted an unrelated post-correction change');

// Approved orders are corrected without reopening them or recalculating prices.
$db=new PurchaseTestDb(); $original=$db->store;
$input=purchaseInput(array(
    array('document_type'=>'supplier_invoice','document_id'=>101,'line_id'=>1001),
    array('document_type'=>'supplier_order','document_id'=>201,'line_id'=>2001),
    array('document_type'=>'supplier_invoice','document_id'=>100,'line_id'=>1000),
    array('document_type'=>'supplier_order','document_id'=>200,'line_id'=>2000),
));
$preview=purchasePreview($db,$actor,$input); $apply=purchaseApplyInput($preview,$input); $db->queries=array();
$result=(new KreaToolsPurchaseProduct($db))->execute($actor,$apply);
purchaseCheck($result['changed_lines']===4 && $db->store['commande_fournisseur']===$original['commande_fournisseur'],
    'Approved orders were reopened or otherwise modified');
$locks=array_values(array_filter($db->queries,function($sql){return strpos($sql,'FOR UPDATE')!==false;}));
purchaseCheck(strpos($locks[0],'product WHERE rowid=500')!==false && strpos($locks[1],'product WHERE rowid=600')!==false,
    'Product locks are not stable');
purchaseCheck(strpos($locks[4],'commande_fournisseur WHERE rowid=200')!==false
    && strpos($locks[5],'commande_fournisseur WHERE rowid=201')!==false
    && strpos($locks[6],'facture_fourn WHERE rowid=100')!==false
    && strpos($locks[7],'facture_fourn WHERE rowid=101')!==false, 'Parents not locked before lines in stable order');
purchaseCheck(strpos($locks[8],'commande_fournisseurdet WHERE rowid=2000')!==false
    && strpos($locks[11],'facture_fourn_det WHERE rowid=1001')!==false, 'Line lock order is unstable');
foreach (array('facture_fourn_det'=>array(1000,1001),'commande_fournisseurdet'=>array(2000,2001)) as $table=>$ids) {
    foreach ($ids as $id) $original[$table][$id]['fk_product']='600';
}
purchaseCheck($db->store===$original,'Batch touched fields other than product identity');

// Each failure must roll back earlier writes, including a valid first line.
foreach (array('write_failure'=>409,'zero_affected'=>409,'bad_readback'=>500,'commit_failure'=>500,'read_failure'=>500) as $scenario=>$code) {
    $db=new PurchaseTestDb(); $input=purchaseInput(array(
        array('document_type'=>'supplier_invoice','document_id'=>100,'line_id'=>1000),
        array('document_type'=>'supplier_invoice','document_id'=>101,'line_id'=>1001),
    ));
    $apply=purchaseApplyInput(purchasePreview($db,$actor,$input),$input); $original=$db->store; $db->scenario=$scenario;
    purchaseReject($db,$actor,$apply,$code);
    purchaseCheck($db->store===$original && !$db->transaction_opened && $db->rollbacks>=2,'Atomic rollback failed: '.$scenario);
}

foreach (array('foreign_product','foreign_parent','foreign_supplier','wrong_supplier','wrong_parent','wrong_reference',
    'wrong_product','different_type','missing_mapping','conflicting_mapping','inactive_mapping','reference_case','reference_space') as $scenario) {
    $db=new PurchaseTestDb(); $code=409;
    if ($scenario==='foreign_product') { $db->store['product'][500]['entity']='1'; $code=403; }
    if ($scenario==='foreign_parent') { $db->store['facture_fourn'][100]['entity']='1'; $code=403; }
    if ($scenario==='foreign_supplier') { $db->store['societe'][102]['entity']='9'; $code=403; }
    if ($scenario==='wrong_supplier') { $db->store['facture_fourn'][100]['fk_soc']='103'; $code=403; }
    if ($scenario==='wrong_parent') { $db->store['facture_fourn_det'][1000]['fk_facture_fourn']='101'; $code=403; }
    if ($scenario==='wrong_reference') $db->store['facture_fourn_det'][1000]['ref']='BA21379';
    if ($scenario==='wrong_product') $db->store['facture_fourn_det'][1000]['fk_product']='999';
    if ($scenario==='different_type') $db->store['product'][600]['fk_product_type']='1';
    if ($scenario==='missing_mapping') $db->store['product_fournisseur_price']=array();
    if ($scenario==='conflicting_mapping') $db->store['product_fournisseur_price'][765]['fk_product']='500';
    if ($scenario==='inactive_mapping') $db->store['product_fournisseur_price'][765]['status']='0';
    if ($scenario==='reference_case') $db->store['product_fournisseur_price'][765]['ref_fourn']='ca21297';
    if ($scenario==='reference_space') $db->store['product_fournisseur_price'][765]['ref_fourn']='CA21297 ';
    $original=$db->store; purchaseReject($db,$actor,purchaseInput(),$code);
    purchaseCheck($db->store===$original && !$db->writes && !$db->transaction_opened,'Unsafe ownership/mapping acceptance: '.$scenario);
}

$db=new PurchaseTestDb(); $input=purchaseInput(); $preview=purchasePreview($db,$actor,$input);
$apply=purchaseApplyInput($preview,$input); $db->store['facture_fourn_det'][1000]['qty']='11';
purchaseReject($db,$actor,$apply,409); purchaseCheck(!$db->writes,'Changed preview state was accepted');
$db=new PurchaseTestDb(); $db->transaction_opened=1;
purchaseReject($db,$actor,purchaseInput(),409); purchaseCheck(!$db->queries && $db->transaction_opened===1,'Nested transaction changed outer state');

// Empty stored references require an explicit choice, without inventing a code.
$db=purchaseBlankDb(); $original=$db->store; $input=purchaseBlankInput();
$preview=purchasePreview($db,$actor,$input); $apply=purchaseApplyInput($preview,$input);
purchaseCheck($preview['changed_lines']===1 && !$db->writes && $db->store===$original,'Blank-reference preview changed data');
$result=(new KreaToolsPurchaseProduct($db))->execute($actor,$apply);
$expected=$original; $expected['facture_fourn_det'][1000]['fk_product']='600';
purchaseCheck($result['changed_lines']===1 && $db->store===$expected && $db->store['facture_fourn_det'][1000]['ref']==='',
    'Explicit blank correction changed reference or unrelated fields');
$writes=$db->writes; $replay=(new KreaToolsPurchaseProduct($db))->execute($actor,$apply);
purchaseCheck($replay['changed_lines']===0 && $db->writes===$writes,'Blank correction replay wrote twice');
$message=end($auditMessages); $audit=json_decode(substr($message,strpos($message,' ')+1),true,512,JSON_THROW_ON_ERROR);
purchaseCheck($audit['confirm_unreferenced']===true && $audit['supplier_ref']==='', 'Explicit blank confirmation missing from audit');
foreach (array('missing','inactive','wrong_product','foreign_entity','wrong_supplier','stored_nonblank','stored_null','stored_space') as $scenario) {
    $db=purchaseBlankDb();
    if ($scenario==='missing') $db->store['product_fournisseur_price']=array();
    if ($scenario==='inactive') $db->store['product_fournisseur_price'][765]['status']='0';
    if ($scenario==='wrong_product') $db->store['product_fournisseur_price'][765]['fk_product']='500';
    if ($scenario==='foreign_entity') $db->store['product_fournisseur_price'][765]['entity']='9';
    if ($scenario==='wrong_supplier') $db->store['product_fournisseur_price'][765]['fk_soc']='103';
    if ($scenario==='stored_nonblank') $db->store['facture_fourn_det'][1000]['ref']='CA21297';
    if ($scenario==='stored_null') $db->store['facture_fourn_det'][1000]['ref']=null;
    if ($scenario==='stored_space') $db->store['facture_fourn_det'][1000]['ref']=' ';
    $original=$db->store; purchaseReject($db,$actor,purchaseBlankInput(),409);
    purchaseCheck($db->store===$original && !$db->writes && !$db->transaction_opened, 'Unsafe blank-reference acceptance: '.$scenario);
}
$db=purchaseBlankDb(); $input=purchaseBlankInput(array(
    array('document_type'=>'supplier_invoice','document_id'=>100,'line_id'=>1000),
    array('document_type'=>'supplier_invoice','document_id'=>101,'line_id'=>1001),
));
$apply=purchaseApplyInput(purchasePreview($db,$actor,$input),$input); $original=$db->store; $db->scenario='write_failure';
purchaseReject($db,$actor,$apply,409);
purchaseCheck($db->store===$original && !$db->transaction_opened && $db->writes===1,'Blank correction did not roll back its first write');
$db=new PurchaseTestDb(); $input=purchaseInput(); $input['confirm_unreferenced']=false;
purchaseCheck(purchasePreview($db,$actor,$input)['status']==='preview','Explicit false changed normal reference behavior');

$bad=array();
$d=purchaseInput(); $d['entity']=1; $bad[]=$d;
$d=purchaseInput(); $d['preview']=null; $bad[]=$d;
$d=purchaseInput(); $d['preview']='false'; $bad[]=$d;
$d=purchaseInput(); $d['supplier_id']=true; $bad[]=$d;
$d=purchaseInput(); $d['target_product_id']=500; $bad[]=$d;
$d=purchaseInput(); $d['reason']=' '; $bad[]=$d;
$d=purchaseInput(); $d['reason']="text\nforged log"; $bad[]=$d;
$d=purchaseInput(); $d['reason']=str_repeat('x',256); $bad[]=$d;
$d=purchaseInput(); $d['supplier_ref']="CA21297\0"; $bad[]=$d;
$d=purchaseInput(); $d['updates'][0]['document_type']='stock_mouvement'; $bad[]=$d;
$d=purchaseInput(); $d['updates'][0]['line_id']='1000'; $bad[]=$d;
$d=purchaseInput(); $d['updates'][0]['fk_product']=999; $bad[]=$d;
$d=purchaseInput(); $d['updates'][0]['expected_hash']='not-a-hash'; $bad[]=$d;
$d=purchaseInput(); $d['preview']=false; $bad[]=$d;
$d=purchaseInput(); $d['updates'][]=$d['updates'][0]; $bad[]=$d;
$d=purchaseInput(); $d['updates']=array_fill(0,101,$d['updates'][0]); $bad[]=$d;
$d=purchaseInput(); $d['updates']=array(1=>$d['updates'][0]); $bad[]=$d;
$d=purchaseBlankInput(); unset($d['confirm_unreferenced']); $bad[]=$d;
$d=purchaseBlankInput(); $d['confirm_unreferenced']=false; $bad[]=$d;
$d=purchaseBlankInput(); $d['confirm_unreferenced']='true'; $bad[]=$d;
$d=purchaseBlankInput(); $d['confirm_unreferenced']='false'; $bad[]=$d;
$d=purchaseBlankInput(); $d['confirm_unreferenced']=null; $bad[]=$d;
$d=purchaseInput(); $d['confirm_unreferenced']=true; $bad[]=$d;
$d=purchaseBlankInput(); $d['preview']=false; $bad[]=$d;
$d=purchaseBlankInput(); $d['supplier_ref']=' '; $bad[]=$d;
foreach ($bad as $input) {
    $db=new PurchaseTestDb(); purchaseReject($db,$actor,$input,400); purchaseCheck(!$db->queries,'Malformed input reached database');
}
$db=new PurchaseTestDb(); $input=purchaseInput(); $input['reason']=str_repeat('x',255);
purchaseCheck(purchasePreview($db,$actor,$input)['status']==='preview','Maximum permitted reason was rejected');

$last=end($auditMessages); $json=substr($last,strpos($last,' ')+1); $audit=json_decode($json,true,512,JSON_THROW_ON_ERROR);
purchaseCheck($audit['operation']==='purchase_product_identity' && $audit['actor_id']===7 && $audit['entity']===8
    && $audit['reason']!=='' && !empty($audit['lines'][0]['before_hash']), 'Audit lacks actor, entity, reason or evidence hashes');
echo 'PASS: '.$checks." checks; permissions, exact scope, raw hashes, replay/conflict, approved orders, lock order, identity-only SQL and atomic rollback\n";

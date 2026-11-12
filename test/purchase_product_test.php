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
$purchaseMulticompanyEnabled = false;
$purchaseVisibleProductEntities = '1,8';
$auditMessages = array();
$checks = 0;
function getEntity($element) { global $purchaseVisibleProductEntities; return $element==='product' ? $purchaseVisibleProductEntities : '1,8'; }
function isModEnabled($module)
{
    global $purchaseModuleEnabled, $purchaseMulticompanyEnabled;
    return ($module==='kreatools' && $purchaseModuleEnabled) || ($module==='multicompany' && $purchaseMulticompanyEnabled);
}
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
    public $entity = 8;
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
    public $nativeCalls = array();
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
            if ($this->scenario==='mapping_read_failure' && $table==='product_fournisseur_price') return false;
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

class PurchaseMappingTestService extends KreaToolsPurchaseProduct
{
    private $fixtureDb;
    public function __construct($db) { parent::__construct($db); $this->fixtureDb=$db; }
    protected function createSupplierPriceRecord() { return new PurchaseMappingNativeRecord($this->fixtureDb); }
}

/** Models the native setter contract without loading Dolibarr or writing business data. */
class PurchaseMappingNativeRecord
{
    private $db;
    public $id;
    public $entity;
    public $fk_soc;
    public $fk_product;
    public $ref_fourn;
    public function __construct($db) { $this->db=$db; }
    public function fetch($id)
    {
        if ($this->db->scenario==='native_fetch_failure') return 0;
        $row=$this->db->store['product_fournisseur_price'][$id];
        $this->id=(int) $row['rowid'];
        foreach (array('entity','fk_soc','fk_product','ref_fourn') as $field) $this->$field=$row[$field];
        return 1;
    }
    public function setValueFrom(...$args)
    {
        purchaseCheck(count($args)===9 && $args[0]==='fk_product' && $args[1]===600 && $args[2]==='' && $args[3]===null
            && $args[4]==='int' && $args[5]==='' && $args[6] instanceof PurchaseTestActor
            && $args[7]==='PRODUCTFOURNISSEURPRICE_MODIFY' && $args[8]==='', 'Unsafe native setter signature or disabled native trigger');
        purchaseCheck($this->db->transaction_opened===1,'Native setter called outside atomic outer transaction');
        $this->db->nativeCalls[]=$args;
        if ($this->db->scenario==='native_nochange') return 1;
        $row=&$this->db->store['product_fournisseur_price'][$this->id];
        $row['fk_product']='600'; $row['tms']='Native automatic timestamp'; $this->db->writes++;
        if ($this->db->scenario==='native_change_price') $row['unitprice']='99.00000000';
        if ($this->db->scenario==='native_trigger_failure') return -2;
        return 1;
    }
}

function purchaseMappingDb()
{
    $db=new PurchaseTestDb();
    $db->store['product_fournisseur_price'][765]+=array('tms'=>'Original timestamp','datec'=>'2024-05-24 00:00:00',
        'unitprice'=>'9.00000000','quantity'=>'1','fk_user'=>'12','packaging'=>null,'remise_percent'=>'0',
        'multicurrency_code'=>'EUR','multicurrency_price'=>'9.00000000','import_key'=>null);
    $db->store['product_fournisseur_price_log']=array(1=>array('rowid'=>'1','fk_product_fournisseur'=>'765',
        'price'=>'9.00000000','quantity'=>'1','datec'=>'2024-05-24 00:00:00'));
    return $db;
}
function purchaseMappingInput()
{
    return array('price_id'=>765,'supplier_id'=>102,'supplier_ref'=>'CA21297','source_product_id'=>500,
        'target_product_id'=>600,'reason'=>'Correct explicitly reviewed supplier mapping identity');
}
function purchaseMappingPreview($db,$actor,$input)
{
    unset($input['preview']);
    return (new PurchaseMappingTestService($db))->executeSupplierMapping($actor,$input);
}
function purchaseMappingApply($preview,$input)
{
    $input['preview']=false; $input['expected_hash']=$preview['before_hash']; return $input;
}
function purchaseMappingReject($db,$actor,$input,$code)
{
    try { (new PurchaseMappingTestService($db))->executeSupplierMapping($actor,$input); }
    catch (Throwable $error) {
        purchaseCheck($error->getCode()===$code, 'Wrong mapping rejection (expected '.$code.', got '.$error->getCode().'): '.$error->getMessage());
        return;
    }
    throw new Exception('Expected supplier mapping rejection '.$code);
}

$conf->entity=1; // Price owner is company 1; both products belong to visible company 8.
$db=purchaseMappingDb(); $db->store['product_fournisseur_price'][765]['fk_product']='500'; $original=$db->store;
$input=purchaseMappingInput(); $preview=purchaseMappingPreview($db,$actor,$input);
purchaseCheck($preview['status']==='preview' && $preview['entity']===1 && $preview['changed']===true
    && $db->store===$original && !$db->writes && !$db->nativeCalls,'Mapping preview wrote or required the native DAO');
purchaseCheck(!array_filter($db->queries,function($sql){return strpos($sql,'FOR UPDATE')!==false;}),'Mapping preview took write locks');
$apply=purchaseMappingApply($preview,$input);
$db->store['product_fournisseur_price'][765]['tms']='Changed after preview';
$result=(new PurchaseMappingTestService($db))->executeSupplierMapping($actor,$apply);
$expected=$original; $expected['product_fournisseur_price'][765]['fk_product']='600';
$expected['product_fournisseur_price'][765]['tms']='Native automatic timestamp';
purchaseCheck($result['changed']===true && $result['after_hash']===$preview['after_hash'] && $db->store===$expected,
    'Native mapping changed prices/history/ownership or rejected volatile timestamp');
purchaseCheck(count($db->nativeCalls)===1,'Mapping did not invoke the native setter exactly once');
$locks=array_values(array_filter($db->queries,function($sql){return strpos($sql,'FOR UPDATE')!==false;}));
purchaseCheck(strpos($locks[0],'product WHERE rowid=500')!==false && strpos($locks[1],'product WHERE rowid=600')!==false
    && strpos($locks[2],'societe WHERE rowid=102')!==false && strpos($locks[3],'product_fournisseur_price WHERE rowid=765')!==false,
    'Mapping lock order differs from product/supplier/price ordering');
$db->store['product_fournisseur_price'][765]['tms']='Changed again before retry';
$replay=(new PurchaseMappingTestService($db))->executeSupplierMapping($actor,$apply);
purchaseCheck(!$replay['changed'] && $db->writes===1 && count($db->nativeCalls)===1,'Mapping retry wrote again or failed timestamp independence');
$currentPreview=purchaseMappingPreview($db,$actor,$input);
purchaseCheck(!(new PurchaseMappingTestService($db))->executeSupplierMapping($actor,purchaseMappingApply($currentPreview,$input))['changed'],
    'Already desired mapping preview could not be applied');
$message=end($auditMessages); $audit=json_decode(substr($message,strpos($message,' ')+1),true,512,JSON_THROW_ON_ERROR);
purchaseCheck($audit['operation']==='supplier_product_identity' && $audit['actor_id']===7 && $audit['price_id']===765
    && $audit['entity']===1 && $audit['reason']!=='' && $audit['after_product_id']===600,'Supplier mapping audit lacks identity and reason');
$db->store['product_fournisseur_price'][765]['price']='8.00000000';
purchaseMappingReject($db,$actor,$apply,409); purchaseCheck($db->writes===1,'Mapping replay accepted unrelated price mutation');

foreach (array('native_fetch_failure'=>409,'native_trigger_failure'=>500,'native_change_price'=>500,
    'native_nochange'=>500,'commit_failure'=>500,'mapping_read_failure'=>500) as $scenario=>$code) {
    $db=purchaseMappingDb(); $db->store['product_fournisseur_price'][765]['fk_product']='500';
    $input=purchaseMappingInput(); $apply=purchaseMappingApply(purchaseMappingPreview($db,$actor,$input),$input);
    $original=$db->store; $db->scenario=$scenario; purchaseMappingReject($db,$actor,$apply,$code);
    purchaseCheck($db->store===$original && !$db->transaction_opened && $db->rollbacks>=2,'Native mapping rollback failed: '.$scenario);
}
foreach (array('wrong_owner','source_hidden','target_hidden','supplier_hidden','wrong_supplier','wrong_reference',
    'reference_case','wrong_product','different_type','missing_price') as $scenario) {
    $db=purchaseMappingDb(); $db->store['product_fournisseur_price'][765]['fk_product']='500'; $code=409;
    if ($scenario==='wrong_owner') { $db->store['product_fournisseur_price'][765]['entity']='8'; $code=403; }
    if ($scenario==='source_hidden') { $db->store['product'][500]['entity']='9'; $code=403; }
    if ($scenario==='target_hidden') { $db->store['product'][600]['entity']='9'; $code=403; }
    if ($scenario==='supplier_hidden') { $db->store['societe'][102]['entity']='9'; $code=403; }
    if ($scenario==='wrong_supplier') $db->store['product_fournisseur_price'][765]['fk_soc']='103';
    if ($scenario==='wrong_reference') $db->store['product_fournisseur_price'][765]['ref_fourn']='DIFFERENT';
    if ($scenario==='reference_case') $db->store['product_fournisseur_price'][765]['ref_fourn']='ca21297';
    if ($scenario==='wrong_product') $db->store['product_fournisseur_price'][765]['fk_product']='999';
    if ($scenario==='different_type') $db->store['product'][600]['fk_product_type']='1';
    // Missing and foreign-owned prices share the same non-disclosing access denial.
    if ($scenario==='missing_price') { unset($db->store['product_fournisseur_price'][765]); $code=403; }
    $original=$db->store; purchaseMappingReject($db,$actor,purchaseMappingInput(),$code);
    purchaseCheck($db->store===$original && !$db->writes && !$db->transaction_opened,'Unsafe mapping scope acceptance: '.$scenario);
}
foreach (array(array('produit/lire'),array('produit/creer'),array('fournisseur/facture/creer'),
    array('fournisseur/commande/creer','supplier_order/creer')) as $denied) {
    $actor->denied=$denied; $db=purchaseMappingDb(); purchaseMappingReject($db,$actor,purchaseMappingInput(),403);
    purchaseCheck(!$db->queries,'Mapping permission denial reached database');
}
$actor->denied=array();
foreach (array('admin'=>0,'socid'=>42) as $field=>$value) {
    $old=$actor->$field; $actor->$field=$value; $db=purchaseMappingDb(); purchaseMappingReject($db,$actor,purchaseMappingInput(),403);
    purchaseCheck(!$db->queries,'Mapping external/nonadmin denial reached database'); $actor->$field=$old;
}
$purchaseModuleEnabled=false; $db=purchaseMappingDb(); purchaseMappingReject($db,$actor,purchaseMappingInput(),409);
purchaseCheck(!$db->queries,'Disabled module allowed mapping database access'); $purchaseModuleEnabled=true;
$db=purchaseMappingDb(); $db->transaction_opened=1; purchaseMappingReject($db,$actor,purchaseMappingInput(),409);
purchaseCheck(!$db->queries && $db->transaction_opened===1,'Mapping disturbed existing transaction');
$db=purchaseMappingDb(); $db->store['product_fournisseur_price'][765]['fk_product']='500';
$input=purchaseMappingInput(); $apply=purchaseMappingApply(purchaseMappingPreview($db,$actor,$input),$input);
$db->store['product_fournisseur_price'][765]['quantity']='2';
purchaseMappingReject($db,$actor,$apply,409); purchaseCheck(!$db->writes,'Mapping accepted stale raw quantity');
$bad=array();
$d=purchaseMappingInput(); $d['entity']=8; $bad[]=$d;
$d=purchaseMappingInput(); $d['updates']=array(); $bad[]=$d;
$d=purchaseMappingInput(); $d['confirm_unreferenced']=true; $bad[]=$d;
$d=purchaseMappingInput(); $d['price_id']='765'; $bad[]=$d;
$d=purchaseMappingInput(); $d['supplier_ref']=''; $bad[]=$d;
$d=purchaseMappingInput(); $d['supplier_ref']="BAD\0"; $bad[]=$d;
$d=purchaseMappingInput(); $d['target_product_id']=500; $bad[]=$d;
$d=purchaseMappingInput(); $d['reason']=str_repeat('x',256); $bad[]=$d;
$d=purchaseMappingInput(); $d['preview']='false'; $bad[]=$d;
$d=purchaseMappingInput(); $d['preview']=null; $bad[]=$d;
$d=purchaseMappingInput(); $d['preview']=false; $bad[]=$d;
$d=purchaseMappingInput(); $d['expected_hash']='bad'; $bad[]=$d;
foreach ($bad as $input) {
    $db=purchaseMappingDb(); purchaseMappingReject($db,$actor,$input,400); purchaseCheck(!$db->queries,'Malformed mapping input reached database');
}

// Global administrators may repair an existing legacy cross-catalog mapping,
// without moving its owning price entity or changing catalog sharing/products.
$purchaseVisibleProductEntities='1'; $purchaseMulticompanyEnabled=true; $actor->entity=0;
$db=purchaseMappingDb(); $db->store['product_fournisseur_price'][765]['fk_product']='500'; $original=$db->store;
$input=purchaseMappingInput(); $preview=purchaseMappingPreview($db,$actor,$input);
purchaseCheck($preview['global_catalog_override']===true && $preview['catalog_entity']===8 && $preview['entity']===1,
    'Global legacy catalog exception was not explicit');
$apply=purchaseMappingApply($preview,$input);
$result=(new PurchaseMappingTestService($db))->executeSupplierMapping($actor,$apply);
$expected=$original; $expected['product_fournisseur_price'][765]['fk_product']='600';
$expected['product_fournisseur_price'][765]['tms']='Native automatic timestamp';
purchaseCheck($result['global_catalog_override']===true && $db->store===$expected
    && $db->store['product_fournisseur_price'][765]['entity']==='1', 'Global exception changed price ownership/catalog/history');
purchaseCheck(!(new PurchaseMappingTestService($db))->executeSupplierMapping($actor,$apply)['changed'],
    'Global legacy catalog correction was not idempotent');
foreach (array(8,1,null,false,'invalid','00') as $actorEntity) {
    $actor->entity=$actorEntity; $db=purchaseMappingDb(); $db->store['product_fournisseur_price'][765]['fk_product']='500';
    purchaseMappingReject($db,$actor,purchaseMappingInput(),403); purchaseCheck(!$db->writes,'Nonglobal actor used hidden catalog exception');
}
$actor->entity=0; $purchaseMulticompanyEnabled=false; $db=purchaseMappingDb();
$db->store['product_fournisseur_price'][765]['fk_product']='500';
purchaseMappingReject($db,$actor,purchaseMappingInput(),403); purchaseCheck(!$db->writes,'Hidden catalog exception ran without MultiCompany');
$purchaseMulticompanyEnabled=true; $db=purchaseMappingDb(); $db->store['product_fournisseur_price'][765]['fk_product']='500';
$db->store['product'][600]['entity']='9'; purchaseMappingReject($db,$actor,purchaseMappingInput(),403);
purchaseCheck(!$db->writes,'Global actor crossed distinct hidden catalog owners');
$db=purchaseMappingDb(); $db->store['product_fournisseur_price'][765]['fk_product']='999';
purchaseMappingReject($db,$actor,purchaseMappingInput(),409); purchaseCheck(!$db->writes,'Global exception accepted an unanchored mapping');
$db=purchaseMappingDb(); $db->store['product_fournisseur_price'][765]['fk_product']='500';
$db->store['product_fournisseur_price'][765]['entity']='8'; purchaseMappingReject($db,$actor,purchaseMappingInput(),403);
purchaseCheck(!$db->writes,'Global actor bypassed direct supplier-price ownership');
$actor->entity='0'; $db=purchaseMappingDb(); $db->store['product_fournisseur_price'][765]['fk_product']='500';
purchaseCheck(purchaseMappingPreview($db,$actor,purchaseMappingInput())['global_catalog_override']===true,
    'Explicit native string-zero global administrator was rejected');
$purchaseVisibleProductEntities='1,8'; $db=purchaseMappingDb(); $db->store['product_fournisseur_price'][765]['fk_product']='500';
$db->store['product'][600]['entity']='1'; purchaseMappingReject($db,$actor,purchaseMappingInput(),403);
purchaseCheck(!$db->writes,'Global actor moved a price mapping to a different visible catalog owner');
$actor->entity=8; $purchaseVisibleProductEntities='1,8'; $purchaseMulticompanyEnabled=false;
$conf->entity=8;
echo 'PASS: '.$checks." checks; purchase and supplier mapping permissions/scope, raw hashes, replay, native setter/trigger, unchanged prices/history, approved orders and atomic rollback\n";

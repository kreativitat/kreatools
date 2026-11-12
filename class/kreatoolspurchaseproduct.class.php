<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */

/** Administrative, identity-only repair of explicitly identified purchase lines. */
class KreaToolsPurchaseProduct
{
    /** Fixed native storage names; request data never selects SQL identifiers. */
    const DOCUMENTS = array(
        'supplier_invoice' => array('facture_fourn', 'facture_fourn_det', 'fk_facture_fourn'),
        'supplier_order' => array('commande_fournisseur', 'commande_fournisseurdet', 'fk_commande'),
    );

    /** @var DoliDB */
    private $db;

    public function __construct($db)
    {
        $this->db = $db;
    }

    /**
     * Repair product identity without financial, stock or document lifecycle changes.
     *
     * Native invoice updateline recalculates historical amounts; native order-line
     * update cannot change fk_product. Neither is an identity-only operation.
     * Consequently this narrowly guarded correction changes that one column and
     * intentionally emits no invoice, order, product, price or stock triggers.
     * A caller must retain its reviewed preview and private before/after backup.
     *
     * @param User $actor Authenticated internal administrator
     * @param array $data Explicit line IDs, identities, reason and optional preview
     * @return array
     */
    public function execute($actor, $data)
    {
        global $conf;
        $this->authorize($actor);
        $updates = $this->validate($data);
        $preview = !array_key_exists('preview', $data) || $data['preview'];
        $confirmUnreferenced = !empty($data['confirm_unreferenced']);
        $entity = (int) $conf->entity;
        if ($entity < 1) throw new RuntimeException('Select a company before correcting purchases', 409);
        if (!empty($this->db->transaction_opened)) {
            throw new RuntimeException('Purchase product correction requires its own outer transaction', 409);
        }
        if (!$this->db->begin()) throw new RuntimeException('Could not start purchase correction transaction', 500);
        $open = true;
        try {
            $lock = $preview ? '' : ' FOR UPDATE';
            $source = $data['source_product_id'];
            $target = $data['target_product_id'];
            $productIds = array($source, $target);
            sort($productIds, SORT_NUMERIC);
            $products = array();
            $visibleProducts = $this->entities('product');
            foreach ($productIds as $id) {
                $rows = $this->rows('SELECT * FROM '.MAIN_DB_PREFIX.'product WHERE rowid='.$id.$lock);
                if (count($rows) !== 1 || (int) $rows[0]->entity !== $entity
                    || !in_array((int) $rows[0]->entity, $visibleProducts, true)) {
                    throw new RuntimeException('Both products must belong to and be visible in the selected company', 403);
                }
                $products[$id] = $rows[0];
            }
            if ((int) $products[$source]->fk_product_type !== (int) $products[$target]->fk_product_type) {
                throw new RuntimeException('Source and target product types differ', 409);
            }
            $supplier = $this->rows('SELECT * FROM '.MAIN_DB_PREFIX.'societe WHERE rowid='.$data['supplier_id'].$lock);
            if (count($supplier) !== 1 || !in_array((int) $supplier[0]->entity, $this->entities('societe'), true)) {
                throw new RuntimeException('Supplier is not visible in the selected company', 403);
            }
            // Explicitly unreferenced lines retain their empty reference; require a
            // real supplier relationship for the target without inventing a code.
            $mappingFilter = $confirmUnreferenced ? 'fk_product='.$target : "ref_fourn='".$this->db->escape($data['supplier_ref'])."'";
            $mapping = $this->rows('SELECT * FROM '.MAIN_DB_PREFIX.'product_fournisseur_price WHERE fk_soc='.$data['supplier_id']
                .' AND '.$mappingFilter.' AND entity IN ('
                .implode(',', $this->entities('productsupplierprice')).') ORDER BY rowid'.$lock);
            $mapped = false;
            foreach ($mapping as $row) {
                if (isset($row->status) && (int) $row->status !== 1) continue;
                if ($confirmUnreferenced) {
                    if ((int) $row->fk_product === $target) $mapped = true;
                    continue;
                }
                // SQL collations may ignore case or trailing spaces; identity is exact.
                if ((string) $row->ref_fourn !== $data['supplier_ref']) continue;
                if ((int) $row->fk_product !== $target) {
                    throw new RuntimeException('Supplier reference has a conflicting active product mapping', 409);
                }
                $mapped = true;
            }
            if (!$mapped) throw new RuntimeException($confirmUnreferenced
                ? 'Target product requires an active supplier price in the selected company scope'
                : 'Exact active supplier reference must already map to the target product', 409);

            // Lock all parents before any lines, in deterministic table/ID order.
            $parents = array();
            foreach ($updates as $update) {
                $key = $update['document_type'].':'.$update['document_id'];
                $parents[$key] = $update;
            }
            uasort($parents, array($this, 'compareUpdates'));
            foreach ($parents as $update) {
                $storage = self::DOCUMENTS[$update['document_type']];
                $rows = $this->rows('SELECT * FROM '.MAIN_DB_PREFIX.$storage[0].' WHERE rowid='.$update['document_id'].$lock);
                if (count($rows) !== 1 || (int) $rows[0]->entity !== $entity || (int) $rows[0]->fk_soc !== $data['supplier_id']) {
                    throw new RuntimeException('Purchase document does not belong to the selected company and supplier', 403);
                }
            }
            $locked = array();
            foreach ($updates as $i => $update) {
                $storage = self::DOCUMENTS[$update['document_type']];
                $rows = $this->rows('SELECT * FROM '.MAIN_DB_PREFIX.$storage[1].' WHERE rowid='.$update['line_id'].$lock);
                if (count($rows) !== 1 || (int) $rows[0]->{$storage[2]} !== $update['document_id']) {
                    throw new RuntimeException('Purchase line does not belong to the specified document', 403);
                }
                $line = $rows[0];
                if ($line->ref !== $data['supplier_ref']
                    || !in_array((int) $line->fk_product, array($source, $target), true)) {
                    throw new RuntimeException('Purchase line product or exact supplier reference does not match', 409);
                }
                $beforeHash = $this->hashRow($line);
                $sourceRow = clone $line;
                $sourceRow->fk_product = (string) $source;
                $sourceHash = $this->hashRow($sourceRow);
                if (!$preview && !hash_equals($update['expected_hash'], $beforeHash)
                    && !((int) $line->fk_product === $target && hash_equals($update['expected_hash'], $sourceHash))) {
                    throw new RuntimeException('Purchase line changed since the reviewed preview', 409);
                }
                $locked[$i] = array($line, $beforeHash, $sourceHash);
            }

            $results = array();
            $changed = 0;
            foreach ($updates as $i => $update) {
                list($line, $beforeHash, $sourceHash) = $locked[$i];
                $storage = self::DOCUMENTS[$update['document_type']];
                $desired = clone $line;
                $desired->fk_product = (string) $target;
                $willChange = (int) $line->fk_product !== $target;
                if ($willChange) {
                    $changed++;
                    if (!$preview) {
                        $sql = 'UPDATE '.MAIN_DB_PREFIX.$storage[1].' SET fk_product='.$target.' WHERE rowid='.$update['line_id']
                            .' AND '.$storage[2].'='.$update['document_id'].' AND fk_product='.$source
                            ." AND ref='".$this->db->escape($data['supplier_ref'])."'";
                        $result = $this->db->query($sql);
                        if (!$result || (int) $this->db->affected_rows($result) !== 1) {
                            throw new RuntimeException('Purchase identity update failed or conflicted', 409);
                        }
                        $readback = $this->rows('SELECT * FROM '.MAIN_DB_PREFIX.$storage[1].' WHERE rowid='.$update['line_id']);
                        if (count($readback) !== 1 || !hash_equals($this->hashRow($desired), $this->hashRow($readback[0]))) {
                            throw new RuntimeException('Purchase readback changed fields other than product identity', 500);
                        }
                    }
                }
                $results[] = array('document_type'=>$update['document_type'], 'document_id'=>$update['document_id'],
                    'line_id'=>$update['line_id'], 'before_product_id'=>(int) $line->fk_product, 'after_product_id'=>$target,
                    'before_hash'=>$beforeHash, 'after_hash'=>$this->hashRow($desired), 'source_hash'=>$sourceHash, 'changed'=>$willChange);
            }
            if ($preview) {
                if (!$this->db->rollback()) throw new RuntimeException('Purchase preview rollback failed', 500);
            } elseif (!$this->db->commit()) {
                throw new RuntimeException('Purchase correction commit failed; reconcile state before retrying', 500);
            }
            $open = false;
            $audit = array('operation'=>'purchase_product_identity', 'actor_id'=>(int) $actor->id, 'entity'=>$entity,
                'supplier_id'=>$data['supplier_id'], 'supplier_ref'=>$data['supplier_ref'], 'source_product_id'=>$source,
                'target_product_id'=>$target, 'preview'=>$preview, 'confirm_unreferenced'=>$confirmUnreferenced,
                'reason'=>$data['reason'], 'changed_lines'=>$changed, 'lines'=>$results);
            dol_syslog(__METHOD__.' '.json_encode($audit, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), LOG_INFO);
            return array('status'=>$preview ? 'preview' : 'applied', 'entity'=>$entity, 'changed_lines'=>$changed, 'lines'=>$results);
        } catch (Throwable $error) {
            if ($open && !$this->db->rollback()) {
                throw new RuntimeException('Purchase correction rollback failed; reconcile state before retrying', 500, $error);
            }
            throw $error;
        }
    }

    /**
     * Move one owned supplier-price identity using the native selective setter.
     * All raw price fields participate in concurrency checks except automatic
     * tms. The original price-row ID and its linked price-history rows remain.
     * Shared products may belong to another company; the price row itself must
     * belong directly to the selected company. Only a global administrator in
     * MultiCompany may read an otherwise hidden catalog for an existing legacy
     * mapping, and both products must then have the same catalog owner.
     *
     * @param User $actor Authenticated internal administrator
     * @param array $data Price/supplier/product identities, reason and preview/hash
     * @return array
     */
    public function executeSupplierMapping($actor, $data)
    {
        global $conf;
        $this->authorize($actor);
        $this->validateMapping($data);
        $preview = !array_key_exists('preview', $data) || $data['preview'];
        $entity = (int) $conf->entity;
        if ($entity < 1) throw new RuntimeException('Select the company owning the supplier price', 409);
        if (!empty($this->db->transaction_opened)) {
            throw new RuntimeException('Supplier mapping correction requires its own outer transaction', 409);
        }
        if (!$this->db->begin()) throw new RuntimeException('Could not start supplier mapping transaction', 500);
        $open = true;
        try {
            $lock = $preview ? '' : ' FOR UPDATE';
            $source = $data['source_product_id'];
            $target = $data['target_product_id'];
            $ids = array($source, $target);
            sort($ids, SORT_NUMERIC);
            $products = array();
            $visibleProducts = $this->entities('product');
            $hiddenCatalog = false;
            foreach ($ids as $id) {
                $rows = $this->rows('SELECT * FROM '.MAIN_DB_PREFIX.'product WHERE rowid='.$id.$lock);
                if (count($rows) !== 1) throw new RuntimeException('Supplier mapping product is unavailable', 403);
                if (!in_array((int) $rows[0]->entity, $visibleProducts, true)) $hiddenCatalog = true;
                $products[$id] = $rows[0];
            }
            if ((int) $products[$source]->fk_product_type !== (int) $products[$target]->fk_product_type) {
                throw new RuntimeException('Source and target product types differ', 409);
            }
            if ((int) $products[$source]->entity !== (int) $products[$target]->entity) {
                throw new RuntimeException('Supplier mapping correction cannot move to a different catalog owner', 403);
            }
            $supplier = $this->rows('SELECT * FROM '.MAIN_DB_PREFIX.'societe WHERE rowid='.$data['supplier_id'].$lock);
            if (count($supplier) !== 1 || !in_array((int) $supplier[0]->entity, $this->entities('societe'), true)) {
                throw new RuntimeException('Supplier is not visible in the selected company', 403);
            }
            $rows = $this->rows('SELECT * FROM '.MAIN_DB_PREFIX.'product_fournisseur_price WHERE rowid='.$data['price_id'].$lock);
            if (count($rows) !== 1 || (int) $rows[0]->entity !== $entity) {
                throw new RuntimeException('Supplier price must belong directly to the selected company', 403);
            }
            $before = $rows[0];
            if ((int) $before->fk_soc !== $data['supplier_id'] || $before->ref_fourn !== $data['supplier_ref']
                || !in_array((int) $before->fk_product, array($source, $target), true)) {
                throw new RuntimeException('Supplier price identity does not match the reviewed supplier, reference and products', 409);
            }
            $catalogOverride = false;
            if ($hiddenCatalog) {
                // This is a read-only catalog exception for repairing an already
                // anchored mapping, never authority to change product ownership,
                // sharing rules or the owning entity of the supplier-price row.
                if (!isset($actor->entity) || !in_array($actor->entity, array(0, '0'), true) || !isModEnabled('multicompany')
                    || (int) $products[$source]->entity < 1
                    || (int) $products[$source]->entity !== (int) $products[$target]->entity) {
                    throw new RuntimeException('Hidden catalog repair requires a global MultiCompany administrator and one catalog owner', 403);
                }
                $catalogOverride = true;
            }
            $beforeHash = $this->mappingHash($before);
            $sourceRow = clone $before;
            $sourceRow->fk_product = (string) $source;
            $sourceHash = $this->mappingHash($sourceRow);
            if (!$preview && !hash_equals($data['expected_hash'], $beforeHash)
                && !((int) $before->fk_product === $target && hash_equals($data['expected_hash'], $sourceHash))) {
                throw new RuntimeException('Supplier price changed since the reviewed preview', 409);
            }
            $desired = clone $before;
            $desired->fk_product = (string) $target;
            $changed = (int) $before->fk_product !== $target;
            if (!$preview && $changed) {
                $record = $this->createSupplierPriceRecord();
                if ($record->fetch($data['price_id']) <= 0 || (int) $record->id !== $data['price_id']
                    || (int) $record->entity !== $entity || (int) $record->fk_soc !== $data['supplier_id']
                    || $record->ref_fourn !== $data['supplier_ref'] || (int) $record->fk_product !== $source) {
                    throw new RuntimeException('Native supplier-price identity could not be verified', 409);
                }
                // Native CommonObject setter writes only fk_product, builds oldcopy
                // and emits the same native MODIFY event as DAO update(). The empty
                // final argument preserves fk_user and avoids fk_user_modif, which
                // does not exist on this native table. No price recalculation occurs.
                if ($record->setValueFrom('fk_product', $target, '', null, 'int', '', $actor, 'PRODUCTFOURNISSEURPRICE_MODIFY', '') <= 0) {
                    throw new RuntimeException('Native supplier mapping update failed; transaction rolled back', 500);
                }
                $readback = $this->rows('SELECT * FROM '.MAIN_DB_PREFIX.'product_fournisseur_price WHERE rowid='.$data['price_id']);
                if (count($readback) !== 1 || !hash_equals($this->mappingHash($desired), $this->mappingHash($readback[0]))) {
                    throw new RuntimeException('Supplier mapping readback changed fields other than product identity and timestamp', 500);
                }
            }
            if ($preview) {
                if (!$this->db->rollback()) throw new RuntimeException('Supplier mapping preview rollback failed', 500);
            } elseif (!$this->db->commit()) {
                throw new RuntimeException('Supplier mapping commit failed; reconcile state before retrying', 500);
            }
            $open = false;
            $result = array('status'=>$preview ? 'preview' : 'applied', 'entity'=>$entity, 'price_id'=>$data['price_id'],
                'catalog_entity'=>(int) $products[$target]->entity, 'global_catalog_override'=>$catalogOverride,
                'before_product_id'=>(int) $before->fk_product, 'after_product_id'=>$target, 'before_hash'=>$beforeHash,
                'after_hash'=>$this->mappingHash($desired), 'source_hash'=>$sourceHash, 'changed'=>$changed);
            $audit = array_merge(array('operation'=>'supplier_product_identity', 'actor_id'=>(int) $actor->id,
                'supplier_id'=>$data['supplier_id'], 'supplier_ref'=>$data['supplier_ref'], 'source_product_id'=>$source,
                'reason'=>$data['reason']), $result);
            dol_syslog(__METHOD__.' '.json_encode($audit, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), LOG_INFO);
            return $result;
        } catch (Throwable $error) {
            if ($open && !$this->db->rollback()) {
                throw new RuntimeException('Supplier mapping rollback failed; reconcile state before retrying', 500, $error);
            }
            throw $error;
        }
    }

    /** Native DAO factory; fixtures override it without loading Dolibarr. */
    protected function createSupplierPriceRecord()
    {
        if (!class_exists('ProductFournisseurPrice')) {
            if (!defined('DOL_DOCUMENT_ROOT') || !is_file(DOL_DOCUMENT_ROOT.'/product/class/productfournisseurprice.class.php')) {
                throw new RuntimeException('Native supplier-price DAO is unavailable', 500);
            }
            require_once DOL_DOCUMENT_ROOT.'/product/class/productfournisseurprice.class.php';
        }
        return new ProductFournisseurPrice($this->db);
    }

    private function authorize($actor)
    {
        if (!$actor || empty($actor->admin) || empty($actor->id) || !empty($actor->socid)
            || !$actor->hasRight('produit', 'lire') || !$actor->hasRight('produit', 'creer')
            || !$actor->hasRight('fournisseur', 'facture', 'creer')
            || (!$actor->hasRight('fournisseur', 'commande', 'creer') && !$actor->hasRight('supplier_order', 'creer'))) {
            throw new RuntimeException('Internal administrator with product and supplier invoice/order write permissions required', 403);
        }
        if (!isModEnabled('kreatools')) throw new RuntimeException('KreaTools must be enabled in the selected company', 409);
    }

    private function validateMapping($data)
    {
        if (!is_array($data) || array_diff(array_keys($data), array('price_id','supplier_id','supplier_ref',
            'source_product_id','target_product_id','reason','preview','expected_hash'))) {
            throw new InvalidArgumentException('Unsupported supplier mapping correction fields', 400);
        }
        foreach (array('price_id','supplier_id','source_product_id','target_product_id') as $field) {
            if (!isset($data[$field]) || !is_int($data[$field]) || $data[$field] < 1) {
                throw new InvalidArgumentException('Supplier mapping IDs must be positive integers', 400);
            }
        }
        if ($data['source_product_id'] === $data['target_product_id']) {
            throw new InvalidArgumentException('Source and target products must differ', 400);
        }
        foreach (array('supplier_ref'=>128,'reason'=>255) as $field=>$limit) {
            if (!isset($data[$field]) || !is_string($data[$field]) || trim($data[$field]) === '' || strlen($data[$field]) > $limit
                || !preg_match('//u', $data[$field]) || preg_match('/[\x00-\x1F\x7F]/', $data[$field])) {
                throw new InvalidArgumentException('Supplier mapping reference and reason require bounded nonempty text', 400);
            }
        }
        if ((array_key_exists('preview', $data) && !is_bool($data['preview']))
            || (array_key_exists('expected_hash', $data) && (!is_string($data['expected_hash']) || !preg_match('/^[a-f0-9]{64}$/D', $data['expected_hash'])))
            || (isset($data['preview']) && !$data['preview'] && !isset($data['expected_hash']))) {
            throw new InvalidArgumentException('Require boolean preview and a reviewed SHA-256 hash when applying supplier mappings', 400);
        }
    }

    private function mappingHash($row)
    {
        $stable = clone $row;
        unset($stable->tms);
        return $this->hashRow($stable);
    }

    private function validate($data)
    {
        $keys = array('supplier_id','supplier_ref','source_product_id','target_product_id','updates','preview','reason','confirm_unreferenced');
        if (!is_array($data) || array_diff(array_keys($data), $keys)) {
            throw new InvalidArgumentException('Unsupported purchase correction fields', 400);
        }
        foreach (array('supplier_id','source_product_id','target_product_id') as $field) {
            if (!isset($data[$field]) || !is_int($data[$field]) || $data[$field] < 1) {
                throw new InvalidArgumentException('Supplier and product IDs must be positive integers', 400);
            }
        }
        if ($data['source_product_id'] === $data['target_product_id']) {
            throw new InvalidArgumentException('Source and target products must differ', 400);
        }
        if (array_key_exists('confirm_unreferenced', $data) && !is_bool($data['confirm_unreferenced'])) {
            throw new InvalidArgumentException('confirm_unreferenced must be a boolean', 400);
        }
        $confirmUnreferenced = !empty($data['confirm_unreferenced']);
        foreach (array('supplier_ref'=>128,'reason'=>255) as $field => $limit) {
            if (!isset($data[$field]) || !is_string($data[$field])
                || (trim($data[$field]) === '' && !($field === 'supplier_ref' && $data[$field] === '' && $confirmUnreferenced))
                || strlen($data[$field]) > $limit
                || !preg_match('//u', $data[$field]) || preg_match('/[\x00-\x1F\x7F]/', $data[$field])) {
                throw new InvalidArgumentException('Supplier reference and reason require bounded text; empty references require explicit confirmation', 400);
            }
        }
        if (($data['supplier_ref'] === '') !== $confirmUnreferenced) {
            throw new InvalidArgumentException('confirm_unreferenced is required only for an exactly empty supplier reference', 400);
        }
        if ((array_key_exists('preview', $data) && !is_bool($data['preview'])) || empty($data['updates'])
            || !is_array($data['updates']) || count($data['updates']) > 100
            || array_keys($data['updates']) !== range(0, count($data['updates']) - 1)) {
            throw new InvalidArgumentException('Require 1 to 100 purchase lines and optional boolean preview', 400);
        }
        $preview = !array_key_exists('preview', $data) || $data['preview'];
        $updates = array();
        $seen = array();
        foreach ($data['updates'] as $update) {
            if (!is_array($update) || array_diff(array_keys($update), array('document_type','document_id','line_id','expected_hash'))
                || !isset($update['document_type']) || !is_string($update['document_type']) || !isset(self::DOCUMENTS[$update['document_type']])
                || !isset($update['document_id'], $update['line_id']) || !is_int($update['document_id']) || $update['document_id'] < 1
                || !is_int($update['line_id']) || $update['line_id'] < 1
                || (array_key_exists('expected_hash', $update) && (!is_string($update['expected_hash']) || !preg_match('/^[a-f0-9]{64}$/D', $update['expected_hash'])))
                || (!$preview && !isset($update['expected_hash']))) {
                throw new InvalidArgumentException('Each line requires a supported document type, positive IDs and a preview hash when applying', 400);
            }
            $key = $update['document_type'].':'.$update['line_id'];
            if (isset($seen[$key])) throw new InvalidArgumentException('Purchase lines must be unique', 400);
            $seen[$key] = true;
            $updates[] = $update;
        }
        usort($updates, array($this, 'compareUpdates'));
        return $updates;
    }

    private function compareUpdates($a, $b)
    {
        $order = strcmp(self::DOCUMENTS[$a['document_type']][0], self::DOCUMENTS[$b['document_type']][0]);
        if ($order) return $order;
        if ($a['document_id'] !== $b['document_id']) return $a['document_id'] <=> $b['document_id'];
        return $a['line_id'] <=> $b['line_id'];
    }

    /** Stable raw-storage fingerprint: sorted column names, null retained, other values strings. */
    private function hashRow($row)
    {
        $values = get_object_vars($row);
        foreach ($values as $key => $value) $values[$key] = $value === null ? null : (string) $value;
        ksort($values, SORT_STRING);
        return hash('sha256', json_encode($values, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private function entities($element)
    {
        $entities = array_map('intval', explode(',', getEntity($element)));
        $entities = array_values(array_unique(array_filter($entities, function ($id) { return $id > 0; })));
        if (!$entities) throw new RuntimeException('No company scope is available for purchase correction', 403);
        return $entities;
    }

    private function rows($sql)
    {
        $result = $this->db->query($sql);
        if (!$result) throw new RuntimeException('Purchase correction database read failed', 500);
        $rows = array();
        while ($row = $this->db->fetch_object($result)) $rows[] = $row;
        return $rows;
    }
}

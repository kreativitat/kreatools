<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */

/** Bounded accounting assignments using the native accounting screen's lifecycle. */
class KreaToolsProductAccounting
{
    const FIELDS = array('accountancy_code_sell', 'accountancy_code_sell_intra', 'accountancy_code_sell_export',
        'accountancy_code_buy', 'accountancy_code_buy_intra', 'accountancy_code_buy_export');

    /** @var DoliDB */
    private $db;

    public function __construct($db)
    {
        $this->db = $db;
    }

    /**
     * Preview or apply one atomic batch. Replays already at the desired state do not write.
     *
     * @param User $actor Authenticated caller
     * @param array $data Updates and optional boolean preview (default true)
     * @return array
     */
    public function execute($actor, $data)
    {
        global $conf;
        if (!$actor || !empty($actor->socid) || !$actor->hasRight('produit', 'lire')
            || !$actor->hasRight('produit', 'creer') || !$actor->hasRight('accounting', 'bind', 'write')) {
            throw new RuntimeException('Product read/write and accounting binding write permissions required', 403);
        }
        if (!isModEnabled('accounting') || (int) $conf->entity < 1) {
            throw new RuntimeException('Select an entity with double-entry accounting enabled', 409);
        }
        $updates = $this->validate($data);
        $preview = !isset($data['preview']) || $data['preview'];
        $entity = (int) $conf->entity;
        $perEntity = (bool) getDolGlobalString('MAIN_PRODUCT_PERENTITY_SHARED');
        $visibleEntities = array_map('intval', explode(',', getEntity('product')));
        if (!empty($this->db->transaction_opened)) {
            throw new RuntimeException('Product accounting requires its own outer transaction', 409);
        }
        if (!$this->db->begin()) {
            throw new RuntimeException('Could not start product accounting transaction', 500);
        }
        try {
            // Stable product lock ordering serializes overlapping batches and missing per-entity rows.
            ksort($updates, SORT_NUMERIC);
            $locked = array();
            foreach ($updates as $id => $update) {
                $products = $this->rows('SELECT * FROM '.MAIN_DB_PREFIX.'product WHERE rowid='.$id.($preview ? '' : ' FOR UPDATE'));
                if (count($products) !== 1 || !in_array((int) $products[0]->entity, $visibleEntities, true)
                    || (!$perEntity && (int) $products[0]->entity !== $entity)) {
                    throw new RuntimeException('Product is not writable in the selected entity', 403);
                }
                $locked[$id] = $products[0];
            }
            // Native AccountingAccount::fetch constrains account number lookup to the selected
            // entity and, with the third argument, the currently selected chart of accounts.
            $codes = array();
            foreach ($updates as $update) {
                foreach ($update['accounts'] as $code) {
                    if ($code !== '') $codes[$code] = $code;
                }
            }
            ksort($codes, SORT_STRING);
            foreach ($codes as $code) {
                $account = new AccountingAccount($this->db);
                if ($account->fetch(0, $code, 1) <= 0 || (int) $account->active !== 1) {
                    throw new RuntimeException('Target account is not active in the selected entity and chart', 409);
                }
                if (!$preview && count($this->rows('SELECT rowid FROM '.MAIN_DB_PREFIX.'accounting_account WHERE rowid='.(int) $account->id
                    .' AND entity='.$entity.' AND active=1 FOR UPDATE')) !== 1) {
                    throw new RuntimeException('Target account changed during validation', 409);
                }
            }
            $results = array();
            $changed = 0;
            foreach ($updates as $id => $update) {
                $product = $locked[$id];
                $storage = $product;
                if ($perEntity) {
                    $existing = $this->rows('SELECT * FROM '.MAIN_DB_PREFIX.'product_perentity WHERE fk_product='.$id
                        .' AND entity='.$entity.($preview ? '' : ' FOR UPDATE'));
                    if (count($existing) > 1) throw new RuntimeException('Ambiguous per-entity accounting row', 409);
                    $storage = $existing ? $existing[0] : new stdClass();
                }
                $before = $this->accounts($storage);
                $after = array_merge($before, $update['accounts']);
                $already = $before === $after;
                foreach (self::FIELDS as $field) {
                    if ($before[$field] !== $update['expected'][$field]
                        && !($already && array_key_exists($field, $update['accounts']) && $before[$field] === $update['accounts'][$field])) {
                        throw new RuntimeException('Product accounting changed since the supplied expected state', 409);
                    }
                }
                if (!$already) {
                    $changed++;
                    if (!$preview) {
                        $assignments = array();
                        foreach ($update['accounts'] as $field => $value) {
                            $assignments[] = $field."='".$this->db->escape($value)."'";
                        }
                        if ($perEntity && !$existing) {
                            $fields = array_keys($update['accounts']);
                            $values = array();
                            foreach ($update['accounts'] as $value) $values[] = "'".$this->db->escape($value)."'";
                            $sql = 'INSERT INTO '.MAIN_DB_PREFIX.'product_perentity (fk_product,entity,'.implode(',', $fields)
                                .') VALUES ('.$id.','.$entity.','.implode(',', $values).')';
                        } else {
                            $sql = 'UPDATE '.MAIN_DB_PREFIX.($perEntity ? 'product_perentity' : 'product').' SET '.implode(',', $assignments)
                                .' WHERE '.($perEntity ? 'fk_product' : 'rowid').'='.$id.' AND entity='.$entity;
                        }
                        if (!$this->db->query($sql)) throw new RuntimeException('Product accounting update failed', 500);
                        $table = $perEntity ? 'product_perentity' : 'product';
                        $readback = $this->rows('SELECT * FROM '.MAIN_DB_PREFIX.$table.' WHERE '.($perEntity ? 'fk_product' : 'rowid')
                            .'='.$id.' AND entity='.$entity);
                        if (count($readback) !== 1 || $this->accounts($readback[0]) !== $after) {
                            throw new RuntimeException('Product accounting readback failed', 500);
                        }
                        // This is intentionally the same selective SQL lifecycle as native
                        // accountancy/admin/productaccount.php: no product/price triggers.
                        foreach (get_object_vars($storage) as $field => $value) {
                            if ($field === 'tms' || in_array($field, self::FIELDS, true)) continue;
                            if (!property_exists($readback[0], $field) || $readback[0]->$field !== $value) {
                                throw new RuntimeException('Unexpected non-accounting storage change', 500);
                            }
                        }
                    }
                }
                $results[] = array('product_id'=>$id, 'product_entity'=>(int) $product->entity, 'entity'=>$entity,
                    'ref'=>$product->ref, 'before'=>$before, 'after'=>$after, 'changed'=>!$already);
            }
            if ($preview) {
                if (!$this->db->rollback()) throw new RuntimeException('Preview rollback failed', 500);
            } elseif (!$this->db->commit()) {
                throw new RuntimeException('Product accounting commit failed; reconcile before retrying', 500);
            }
            dol_syslog(__METHOD__.' actor='.(int) $actor->id.' entity='.$entity.' preview='.(int) $preview.' changed='.$changed, LOG_INFO);
            return array('status'=>$preview ? 'preview' : 'applied', 'entity'=>$entity, 'per_entity'=>$perEntity,
                'changed_products'=>$changed, 'products'=>$results);
        } catch (Throwable $error) {
            $this->db->rollback();
            throw $error;
        }
    }

    /** Reject client entity selection, dynamic columns and unbounded/ambiguous payloads. */
    private function validate($data)
    {
        if (!is_array($data) || array_diff(array_keys($data), array('updates','preview'))
            || (isset($data['preview']) && !is_bool($data['preview'])) || empty($data['updates']) || !is_array($data['updates'])
            || count($data['updates']) > 100 || array_keys($data['updates']) !== range(0, count($data['updates'])-1)) {
            throw new InvalidArgumentException('Require 1 to 100 updates and optional boolean preview', 400);
        }
        $updates = array();
        foreach ($data['updates'] as $update) {
            if (!is_array($update) || array_diff(array_keys($update), array('product_id','accounts','expected'))
                || !isset($update['product_id']) || !is_int($update['product_id']) || $update['product_id'] < 1
                || isset($updates[$update['product_id']]) || empty($update['accounts']) || !is_array($update['accounts'])
                || array_diff(array_keys($update['accounts']), self::FIELDS) || !isset($update['expected']) || !is_array($update['expected'])
                || array_diff(self::FIELDS, array_keys($update['expected'])) || array_diff(array_keys($update['expected']), self::FIELDS)) {
                throw new InvalidArgumentException('Each unique product_id requires account fields and all six expected values', 400);
            }
            foreach ($update['accounts'] as $value) {
                if (!is_string($value) || ($value !== '' && !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,31}$/D', $value))) {
                    throw new InvalidArgumentException('Account assignments must be account-number strings or an empty string', 400);
                }
            }
            foreach ($update['expected'] as $value) {
                if ($value !== null && (!is_string($value) || strlen($value)>32)) {
                    throw new InvalidArgumentException('Expected accounts must be strings or null', 400);
                }
            }
            $updates[$update['product_id']] = $update;
        }
        return $updates;
    }

    private function accounts($object)
    {
        $values = array();
        foreach (self::FIELDS as $field) $values[$field] = isset($object->$field) ? (string) $object->$field : null;
        return $values;
    }

    private function rows($sql)
    {
        $result = $this->db->query($sql);
        if (!$result) throw new RuntimeException('Product accounting database read failed', 500);
        $rows = array();
        while ($row = $this->db->fetch_object($result)) $rows[] = $row;
        return $rows;
    }
}

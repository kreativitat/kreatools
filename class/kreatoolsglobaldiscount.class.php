<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/** A draft-wide edit of native line discounts. Never maintain a parallel total. */
final class KreaToolsGlobalDiscount
{
    const ACTION = 'kreatoolsdiscount';
    const CARDS = array(
        'ordercard' => 'commande',
        'invoicecard' => 'facture',
        'propalcard' => 'propal',
        'ordersuppliercard' => 'order_supplier',
    );

    public static function allowed($context, $doc)
    {
        global $user, $conf;

        // Native named line arguments and tax-inclusive proposal prices require this contract.
        if (PHP_VERSION_ID < 80100 || (int) DOL_VERSION < 24 || !isModEnabled('kreatools')
            || empty($user->id) || !empty($user->socid) || empty($doc->id)
            || !isset(self::CARDS[$context]) || $doc->element !== self::CARDS[$context]
            || empty($doc->entity) || (int) $doc->entity !== (int) $conf->entity
            || !isset($doc->status) || (int) $doc->status !== 0) {
            return false;
        }
        if ($doc->element === 'order_supplier') {
            return $user->hasRight('fournisseur', 'commande', 'creer') || $user->hasRight('supplier_order', 'creer');
        }
        if ($doc->element === 'facture' && (!isset($doc->type) || (int) $doc->type !== 0)) {
            return false;
        }
        return $user->hasRight($doc->element, 'creer');
    }

    private static function eligible($doc)
    {
        return array_filter($doc->lines ?: array(), static function ($line) {
            return $line->id > 0 && $line->qty > 0 && $line->subprice > 0
                && in_array((int) $line->product_type, array(0, 1), true)
                && $line->remise_percent >= 0 && $line->remise_percent < 100
                && empty($line->special_code) && empty($line->fk_remise_except);
        });
    }

    private static function revision($doc)
    {
        $items = array();
        foreach (self::eligible($doc) as $line) {
            $items[(int) $line->id] = array((int) $line->fk_product, (string) $line->desc, (string) $line->qty,
                (string) $line->subprice, (string) $line->tva_tx, (string) $line->remise_percent,
                (string) $line->multicurrency_subprice);
        }
        ksort($items);
        return hash('sha256', serialize(array($doc->element, (int) $doc->entity, (int) $doc->id, (int) $doc->socid, $items)));
    }

    public static function render($context, $doc)
    {
        global $langs;
        if (!self::allowed($context, $doc)) {
            return '';
        }
        $langs->load('kreatools@kreatools');
        $items = self::eligible($doc);
        $title = $langs->trans('KreaToolsGlobalDiscount');
        $row = '<tr class="kreatools-discount"><td>'.$title.'</td><td>';
        if (!$items) {
            return $row.'<span class="opacitymedium">'.$langs->trans('KreaToolsDiscountEmpty').'</span></td></tr>';
        }
        return $row.'<details><summary class="cursorpointer">'.$langs->trans('KreaToolsDiscountAdd').'</summary>'
            .'<form method="post" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'?id='.(int) $doc->id.'">'
            .'<input type="hidden" name="token" value="'.dol_escape_htmltag(newToken()).'">'
            .'<input type="hidden" name="action" value="'.self::ACTION.'">'
            .'<input type="hidden" name="ktrevision" value="'.self::revision($doc).'">'
            .'<p><label><input class="width75" name="ktrate" aria-label="'.dol_escape_htmltag($title).'"'
            .' inputmode="decimal" maxlength="6" required> %</label> <span class="opacitymedium">'
            .$langs->trans('KreaToolsDiscountRange').'</span></p>'
            .'<label><input type="checkbox" name="ktconfirm" value="1" required> '
            .$langs->trans(count($items) === 1 ? 'KreaToolsDiscountSingle' : 'KreaToolsDiscountConfirm', count($items)).'</label>'
            .'<p><button class="button small" type="submit">'.$langs->trans('Apply').'</button></p>'
            .'</form></details></td></tr>';
    }

    /** Return a translation key. The native card checks resource access before doActions. */
    public static function apply($context, $doc, $post)
    {
        if (!self::allowed($context, $doc) || $_SERVER['REQUEST_METHOD'] !== 'POST'
            || empty($post['token']) || !is_string($post['token']) || !hash_equals(currentToken(), $post['token'])
            || ($post['ktconfirm'] ?? '') !== '1' || !is_string($post['ktrevision'] ?? null)) {
            return 'KreaToolsDiscountDenied';
        }
        $rate = $post['ktrate'] ?? '';
        if (!is_string($rate) || !preg_match('/^[0-9]{1,3}([.,][0-9]{1,2})?$/D', $rate)) {
            return 'KreaToolsDiscountInvalid';
        }
        $rate = (float) str_replace(',', '.', $rate);
        if ($rate <= 0 || $rate > 100) {
            return 'KreaToolsDiscountInvalid';
        }

        $db = $doc->db;
        if (!empty($db->transaction_opened) || !$db->begin()) {
            return 'KreaToolsDiscountFailed';
        }
        $committed = false;
        try {
            $id = (int) $doc->id;
            $parent = $db->query('SELECT rowid FROM '.MAIN_DB_PREFIX.$doc->table_element
                .' WHERE rowid = '.$id.' AND entity = '.(int) $doc->entity.' AND fk_statut = 0 FOR UPDATE');
            if (!$parent || $db->num_rows($parent) !== 1) {
                return 'KreaToolsDiscountStale';
            }
            $lines = $db->query('SELECT rowid FROM '.MAIN_DB_PREFIX.$doc->table_element_line
                .' WHERE '.$doc->fk_element.' = '.$id.' ORDER BY rowid FOR UPDATE');
            $class = get_class($doc);
            $fresh = new $class($db);
            if (!$lines || $fresh->fetch($id) <= 0 || !self::allowed($context, $fresh)
                || (int) $doc->socid !== (int) $fresh->socid || !self::eligible($fresh)
                || !hash_equals(self::revision($fresh), $post['ktrevision'])) {
                return 'KreaToolsDiscountStale';
            }
            if ($fresh->fetch_thirdparty() <= 0) {
                return 'KreaToolsDiscountFailed';
            }
            $updates = array();
            foreach (self::eligible($fresh) as $line) {
                // Compose the two percentages before Dolibarr rounds any monetary amounts.
                $combined = round($line->remise_percent + (100 - $line->remise_percent) * $rate / 100, 8);
                $args = self::lineArguments($fresh, $line, $combined);
                if (!self::respectsMinimum($fresh, $line, $args)) {
                    return 'KreaToolsDiscountMinimum';
                }
                $updates[] = $args;
            }
            foreach ($updates as $args) {
                if ($fresh->updateline(...$args) <= 0) {
                    return 'KreaToolsDiscountFailed';
                }
            }
            if ($fresh->update_price(1, 'auto') <= 0 || ($db->transaction_opened ?? 1) !== 1) {
                return 'KreaToolsDiscountFailed';
            }
            $committed = (bool) $db->commit();
            return $committed ? 'KreaToolsDiscountApplied' : 'KreaToolsDiscountFailed';
        } catch (Throwable $error) {
            dol_syslog(__METHOD__.' '.get_class($error), LOG_ERR);
            return 'KreaToolsDiscountFailed';
        } finally {
            if (!$committed) {
                // A throwing native line trigger may leave a nested transaction open.
                $depth = $db->transaction_opened ?? 1;
                while ($depth-- > 0) {
                    if (!$db->rollback()) {
                        dol_syslog(__METHOD__.' rollback failed', LOG_ERR);
                        break;
                    }
                }
            }
        }
    }

    private static function respectsMinimum($doc, $line, $args)
    {
        global $mysoc, $user;
        if ($doc->element === 'order_supplier' || empty($line->fk_product)
            || (getDolGlobalString('MAIN_USE_ADVANCED_PERMS') && $user->hasRight('produit', 'ignore_price_min_advance'))) {
            return true;
        }
        require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
        $product = new Product($doc->db);
        if ($product->fetch($line->fk_product) <= 0) {
            return false;
        }
        $prices = $product->getSellPrice($mysoc, $doc->thirdparty);
        $key = $args['price_base_type'] === 'TTC' ? 'price_min_ttc' : 'price_min';
        if (!is_array($prices) || !array_key_exists($key, $prices)) {
            return false;
        }
        $net = price2num($args['pu'] * (100 - $args['remise_percent']) / 100, 'MU');
        return $net >= price2num($prices[$key] ?: 0, 'MU');
    }

    /** Named arguments preserve each card's distinct native signature. */
    private static function lineArguments($doc, $line, $rate)
    {
        $ttc = $doc->element === 'propal' && $line->wasEnteredIncludingTax();
        $vat = $line->tva_tx;
        if (!empty($line->vat_src_code)) {
            $vat .= ' ('.$line->vat_src_code.')';
        }
        $args = array(
            'rowid' => $line->id, 'desc' => $line->desc, 'qty' => $line->qty, 'remise_percent' => $rate,
            'price_base_type' => $ttc ? 'TTC' : 'HT', 'pu' => $ttc ? $line->subprice_ttc : $line->subprice,
            'txtva' => $vat, 'txlocaltax1' => $line->localtax1_tx, 'txlocaltax2' => $line->localtax2_tx,
            'info_bits' => $line->info_bits, 'type' => $line->product_type, 'date_start' => $line->date_start,
            'date_end' => $line->date_end, 'array_options' => $line->array_options ?? array(),
            'fk_unit' => $line->fk_unit, 'pu_ht_devise' => $line->multicurrency_subprice,
        );
        if ($doc->element === 'order_supplier') {
            $args['ref_supplier'] = $line->ref_supplier;
            return $args;
        }
        // Skipping native line totals also leaves the document total stale.
        $args += array(
            'fk_parent_line' => $line->fk_parent_line, 'fk_fournprice' => $line->fk_fournprice,
            'pa_ht' => $line->pa_ht, 'label' => $line->label, 'special_code' => $line->special_code,
            'rang' => $line->rang, 'skip_update_total' => 0,
        );
        if ($doc->element !== 'propal') {
            $args['ref_ext'] = $line->ref_ext ?? '';
        }
        if ($doc->element === 'facture') {
            $args['situation_percent'] = $line->situation_percent ?? 100;
        }
        return $args;
    }
}

<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */

use Luracast\Restler\RestException;

require_once DOL_DOCUMENT_ROOT.'/core/lib/date.lib.php';
require_once DOL_DOCUMENT_ROOT.'/salaries/class/salary.class.php';
require_once DOL_DOCUMENT_ROOT.'/salaries/class/paymentsalary.class.php';
require_once __DIR__.'/kreatoolsmonthlysettlement.class.php';
require_once DOL_DOCUMENT_ROOT.'/accountancy/class/accountingaccount.class.php';
require_once __DIR__.'/kreatoolsproductaccounting.class.php';
require_once __DIR__.'/kreatoolspurchaseproduct.class.php';

/**
 * KreaTools transactional business operations.
 * @access protected
 * @class DolibarrApiAccess {@requires user}
 */
class KreatoolsApi extends DolibarrApi
{
    /** Constructor */
    public function __construct()
    {
        global $db;
        $this->db = $db;
    }

    /**
     * Preview or atomically change product accounting assignments only.
     *
     * @param array $request_data updates (1-100 product_id/accounts/expected records), optional boolean preview
     * @return array
     * @url POST productaccounting
     */
    public function productAccounting($request_data = null)
    {
        try {
            return (new KreaToolsProductAccounting($this->db))->execute(DolibarrApiAccess::$user, $request_data);
        } catch (Throwable $error) {
            $code = (int) $error->getCode();
            if (!in_array($code, array(400, 403, 409, 500), true)) {
                dol_syslog(__METHOD__.' unexpected product accounting failure', LOG_ERR);
                throw new RestException(500, 'Product accounting failed; reconcile state before retrying');
            }
            throw new RestException($code, $error->getMessage());
        }
    }

    /**
     * Preview or atomically correct product links on existing purchase records.
     * Preserves financial values, document status and historical stock evidence.
     *
     * @param array $request_data supplier_id, supplier_ref, source_product_id, target_product_id, updates, reason, optional preview/confirm_unreferenced
     * @return array
     * @url POST purchaseproductlinks
     */
    public function purchaseProductLinks($request_data = null)
    {
        try {
            return (new KreaToolsPurchaseProduct($this->db))->execute(DolibarrApiAccess::$user, $request_data);
        } catch (Throwable $error) {
            $code = (int) $error->getCode();
            if (!in_array($code, array(400, 403, 409, 500), true)) {
                dol_syslog(__METHOD__.' unexpected purchase product correction failure', LOG_ERR);
                throw new RestException(500, 'Purchase product correction failed; reconcile before retrying');
            }
            throw new RestException($code, $error->getMessage());
        }
    }

    /**
     * Correct one company-owned supplier-price product link without repricing.
     *
     * @param array $request_data price_id, supplier_id, supplier_ref, source_product_id, target_product_id, reason, optional preview/expected_hash
     * @return array
     * @url POST supplierproductlink
     */
    public function supplierProductLink($request_data = null)
    {
        try {
            return (new KreaToolsPurchaseProduct($this->db))->executeSupplierMapping(DolibarrApiAccess::$user, $request_data);
        } catch (Throwable $error) {
            $code = (int) $error->getCode();
            if (!in_array($code, array(400, 403, 409, 500), true)) {
                dol_syslog(__METHOD__.' unexpected supplier product link correction failure', LOG_ERR);
                throw new RestException(500, 'Supplier product link correction failed; reconcile before retrying');
            }
            throw new RestException($code, $error->getMessage());
        }
    }

    /**
     * Preview or create a paid Monthly Settlement receipt in the selected entity.
     * Defaults to preview. Payment date is the first day of the month following the supplied period.
     *
     * @param array $request_data employee_id, period (YYYY-MM), amount (decimal string), preview (boolean), correct_payment_date (boolean)
     * @return array
     * @url POST monthlysettlements
     */
    public function monthlySettlement($request_data = null)
    {
        try {
            $service = new KreaToolsMonthlySettlement($this->db);
            return $service->execute(DolibarrApiAccess::$user, $request_data);
        } catch (Throwable $error) {
            $code = (int) $error->getCode();
            if (!in_array($code, array(400, 403, 409, 500), true)) {
                dol_syslog(__METHOD__.' unexpected settlement failure', LOG_ERR);
                throw new RestException(500, 'Settlement failed; verify state before retrying');
            }
            throw new RestException($code, $error->getMessage());
        }
    }
}

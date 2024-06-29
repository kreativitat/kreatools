<?php
/*
 * This software is based on work originally developed by:
 * - Laurent Destailleur <eldy@users.sourceforge.net> (2017)
 * - Frédéric France <frederic.france@netlogic.fr> (2023)
 *
 * The contributions by the above authors are subject to the GNU General Public License.
 * Subsequent modifications and extensions in 2023 are the property of Kreativität Works <mail@kreativitat.com>.
 *
 * This modified software is the property of Kreativitat. Use of this software is subject
 * to authorization and payment as stipulated by Kreativitat. Unauthorized use, duplication,
 * distribution, or modification of this software is strictly prohibited and may be subject to
 * legal action.
 *
 * This software is provided "as is" without any express or implied warranty.
 * In no event shall Kreativitat be liable for any damages arising from the use of this software.
 *
 * For licensing information and authorization for use, please contact Kreativitat at
 * <mail@kreativitat.com>.
 */


/**
 * \file        class/test.class.php
 * \ingroup     ZSAPISync
 * \brief       This file is a CRUD class file for Test (Create/Read/Update/Delete)
 */

// Put here all includes required by your class file


require_once DOL_DOCUMENT_ROOT . '/core/class/commonobject.class.php';
require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';



/**
 * API Logic for ZoneSoft integration in Dolibarr
 */
class Kreatools extends CommonObject
{
	public $db;

	/**
	 * Constructor for ZSAPISync.
	 *
	 * Initializes the API connection settings and loads configuration options.
	 *
	 * @param object $db Database connection object.
	 * @param object $conf Configuration object.
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	public function updateProductPrices()
	{
		$sql = "UPDATE `llxnm_product` AS `p`
                SET `p`.`cost_price` = (
                    SELECT `d`.`pu_ht`
                    FROM `llxnm_facture_fourn_det` AS `d`
                    JOIN `llxnm_facture_fourn` AS `f` ON `d`.`fk_facture_fourn` = `f`.`rowid`
                    WHERE `d`.`fk_product` = `p`.`rowid`
                    ORDER BY `f`.`datec` DESC
                    LIMIT 1
                )
                WHERE EXISTS (
                    SELECT 1
                    FROM `llxnm_facture_fourn_det` AS `d`
                    WHERE `d`.`fk_product` = `p`.`rowid`
                );";

		$this->db->begin();
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->db->rollback();
			return -1; // Error
		} else {
			$this->db->commit();
			return 1; // Success
		}
	}
}

<?php
/* Copyright (C) 2024-2026 Kreativität Works <mail@kreativitat.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    kreatools/class/actions_kreatools.class.php
 * \ingroup kreatools
 * \brief   Example hook overload.
 *
 * Put detailed description here.
 */

require_once DOL_DOCUMENT_ROOT . '/core/class/commonhookactions.class.php';
require_once DOL_DOCUMENT_ROOT . '/core/class/html.form.class.php';

/**
 * Class ActionsKreaTools
 */
class ActionsKreaTools extends CommonHookActions
{
	/**
	 * @var DoliDB Database handler.
	 */
	public $db;

	/**
	 * @var string Error code (or message)
	 */
	public $error = '';

	/**
	 * @var array Errors
	 */
	public $errors = array();


	/**
	 * @var array Hook results. Propagated to $hookmanager->resArray for later reuse
	 */
	public $results = array();

	/**
	 * @var string String displayed by executeHook() immediately after return
	 */
	public $resprints;

	/**
	 * @var int		Priority of hook (50 is used if value is not defined)
	 */
	public $priority;


	/**
	 * Constructor
	 *
	 *  @param		DoliDB		$db      Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}


	/**
	 * Execute action
	 *
	 * @param	array			$parameters		Array of parameters
	 * @param	CommonObject    $object         The object to process (an invoice if you are in invoice module, a propale in propale's module, etc...)
	 * @param	string			$action      	'add', 'update', 'view'
	 * @return	int         					Return integer <0 if KO,
	 *                           				=0 if OK but we want to process standard actions too,
	 *                            				>0 if OK and we want to replace standard actions.
	 */
	public function getNomUrl($parameters, &$object, &$action)
	{
		global $db, $langs, $conf, $user;
		$this->resprints = '';
		return 0;
	}

	/**
	 * Overloading the doActions function : replacing the parent's function with the one below
	 *
	 * @param   array           $parameters     Hook metadatas (context, etc...)
	 * @param   CommonObject    $object         The object to process (an invoice if you are in invoice module, a propale in propale's module, etc...)
	 * @param   string          $action         Current action (if set). Generally create or edit or null
	 * @param   HookManager     $hookmanager    Hook manager propagated to allow calling another hook
	 * @return  int                             Return integer < 0 on error, 0 on success, 1 to replace standard code
	 */
	public function doActions($parameters, &$object, &$action, $hookmanager)
	{
		global $langs;

		$this->resprints = '';
		if ($action !== 'kreatoolsdiscount') {
			return 0;
		}
		require_once __DIR__.'/kreatoolsglobaldiscount.class.php';
		$langs->load('kreatools@kreatools');
		$result = KreaToolsGlobalDiscount::apply($parameters['currentcontext'], $object, $_POST);
		setEventMessages($langs->trans($result), null, $result === 'KreaToolsDiscountApplied' ? 'mesgs' : 'errors');
		header('Location: '.dol_sanitizeUrl($_SERVER['PHP_SELF']).'?id='.(int) $object->id, true, 303);
		exit;
	}

	/**
	 * Render the product separator or the draft discount control.
	 *
	 * @param array $parameters Hook parameters
	 * @param CommonObject $object Current object
	 * @param string $action Current action
	 * @param HookManager $hookmanager Hook manager
	 * @return int
	 */
	public function formObjectOptions($parameters, &$object, &$action, $hookmanager)
	{
		$this->resprints = '';
		if (!$this->isNativeProductCardContext($parameters, $object)) {
			if (in_array($action, array('', 'view', 'show', null), true)) {
				require_once __DIR__.'/kreatoolsglobaldiscount.class.php';
				$this->resprints = KreaToolsGlobalDiscount::render($parameters['currentcontext'], $object);
			}
			return 0;
		}

		$this->resprints = $this->buildProductCardSeparatorScriptRow('KreaTools', array('kreatools_'), 2, 'kreatools');
		return 0;
	}

	/**
	 * Check if current hook call is native product card context.
	 *
	 * @param array $parameters Hook parameters
	 * @param mixed $object Current object
	 * @return bool
	 */
	private function isNativeProductCardContext($parameters, $object)
	{
		if (!is_object($object)) {
			return false;
		}

		$element = '';
		if (property_exists($object, 'element')) {
			$element = $object->element;
		} elseif (method_exists($object, 'getElement')) {
			$element = $object->getElement();
		}
		if ($element !== 'product') {
			return false;
		}

		$context = '';
		if (!empty($parameters['context'])) {
			$context = (string) $parameters['context'];
		} elseif (!empty($parameters['currentcontext'])) {
			$context = (string) $parameters['currentcontext'];
		}
		if (strpos($context, 'productcard') === false) {
			return false;
		}

		$scriptPath = isset($_SERVER['PHP_SELF']) ? (string) $_SERVER['PHP_SELF'] : '';
		if ($scriptPath === '' && isset($_SERVER['SCRIPT_NAME'])) {
			$scriptPath = (string) $_SERVER['SCRIPT_NAME'];
		}

		return (strpos($scriptPath, '/product/card.php') !== false);
	}

	/**
	 * Build a hidden hook row that injects a non-gray section separator on product card.
	 *
	 * @param string $title Section title
	 * @param array $prefixes Exrafield key prefixes
	 * @param int $colspan Table colspan
	 * @param string $marker Marker key
	 * @return string
	 */
	private function buildProductCardSeparatorScriptRow($title, $prefixes, $colspan, $marker)
	{
		$nonce = function_exists('getNonce') ? getNonce() : '';
		$nonceAttr = $nonce !== '' ? ' nonce="' . dol_escape_htmltag($nonce) . '"' : '';
		$titleJson = json_encode((string) $title);
		$prefixesJson = json_encode(array_values($prefixes));
		$markerJson = json_encode((string) $marker);
		$colspanInt = (int) $colspan;

		$script = '(function(){'
			. 'var title=' . $titleJson . ';'
			. 'var prefixes=' . $prefixesJson . ';'
			. 'var marker=' . $markerJson . ';'
			. 'var colspan=' . $colspanInt . ';'
			. 'function insertSeparator(){'
			. 'if(!Array.isArray(prefixes)||!prefixes.length){return;}'
			. 'var firstRow=null;'
			. 'for(var i=0;i<prefixes.length&&!firstRow;i++){'
			. 'var selector=\'[name^="options_\'+prefixes[i]+\'"],[id^="options_\'+prefixes[i]+\'"]\';'
			. 'var nodes=document.querySelectorAll(selector);'
			. 'for(var n=0;n<nodes.length;n++){'
			. 'var row=nodes[n].closest?nodes[n].closest("tr"):null;'
			. 'if(row){firstRow=row;break;}'
			. '}'
			. '}'
			. 'if(!firstRow||!firstRow.parentNode){return;}'
			. 'if(firstRow.parentNode.querySelector(\'tr.krea-module-separator-\'+marker)){return;}'
			. 'var tr=document.createElement("tr");'
			. 'tr.className=\'liste_titre krea-module-separator-\'+marker;'
			. 'tr.style.setProperty("background","transparent","important");'
			. 'var td=document.createElement("td");'
			. 'td.setAttribute("colspan",String(colspan));'
			. 'td.textContent=title;'
			. 'td.style.setProperty("background","transparent","important");'
			. 'tr.appendChild(td);'
			. 'firstRow.parentNode.insertBefore(tr,firstRow);'
			. '}'
			. 'if(document.readyState==="loading"){document.addEventListener("DOMContentLoaded",insertSeparator);}else{insertSeparator();}'
			. 'setTimeout(insertSeparator,250);'
			. '})();';

		return '<tr class="krea-module-separator-hook-' . dol_escape_htmltag((string) $marker) . '" style="display:none;"><td colspan="' . $colspanInt . '"><script' . $nonceAttr . '>' . $script . '</script></td></tr>';
	}


	/**
	 * Overloading the doMassActions function : replacing the parent's function with the one below
	 *
	 * @param   array           $parameters     Hook metadatas (context, etc...)
	 * @param   CommonObject    $object         The object to process (an invoice if you are in invoice module, a propale in propale's module, etc...)
	 * @param   string          $action         Current action (if set). Generally create or edit or null
	 * @param   HookManager     $hookmanager    Hook manager propagated to allow calling another hook
	 * @return  int                             Return integer < 0 on error, 0 on success, 1 to replace standard code
	 */
	public function doMassActions($parameters, &$object, &$action, $hookmanager)
	{
		global $conf, $user, $langs;

		$error = 0; // Error counter

		/* print_r($parameters); print_r($object); echo "action: " . $action; */
		if (in_array($parameters['currentcontext'], array('somecontext1', 'somecontext2'))) {		// do something only for the context 'somecontext1' or 'somecontext2'
			foreach ($parameters['toselect'] as $objectid) {
				// Do action on each object id
			}
		}

		if (!$error) {
			$this->results = array('myreturn' => 999);
			$this->resprints = 'A text to show';
			return 0; // or return 1 to replace standard code
		} else {
			$this->errors[] = 'Error message';
			return -1;
		}
	}


	/**
	 * Overloading the addMoreMassActions function : replacing the parent's function with the one below
	 *
	 * @param   array           $parameters     Hook metadatas (context, etc...)
	 * @param   CommonObject    $object         The object to process (an invoice if you are in invoice module, a propale in propale's module, etc...)
	 * @param   string          $action         Current action (if set). Generally create or edit or null
	 * @param   HookManager     $hookmanager    Hook manager propagated to allow calling another hook
	 * @return  int                             Return integer < 0 on error, 0 on success, 1 to replace standard code
	 */
	public function addMoreMassActions($parameters, &$object, &$action, $hookmanager)
	{
		global $conf, $user, $langs;

		$error = 0; // Error counter
		$disabled = 1;

		/* print_r($parameters); print_r($object); echo "action: " . $action; */
		if (in_array($parameters['currentcontext'], array('somecontext1', 'somecontext2'))) {		// do something only for the context 'somecontext1' or 'somecontext2'
			$this->resprints = '<option value="0"' . ($disabled ? ' disabled="disabled"' : '') . '>' . $langs->trans("KreaToolsMassAction") . '</option>';
		}

		if (!$error) {
			return 0; // or return 1 to replace standard code
		} else {
			$this->errors[] = 'Error message';
			return -1;
		}
	}



	/**
	 * Execute action
	 *
	 * @param	array	$parameters     Array of parameters
	 * @param   Object	$object		   	Object output on PDF
	 * @param   string	$action     	'add', 'update', 'view'
	 * @return  int 		        	Return integer <0 if KO,
	 *                          		=0 if OK but we want to process standard actions too,
	 *  	                            >0 if OK and we want to replace standard actions.
	 */
	public function beforePDFCreation($parameters, &$object, &$action)
	{
		global $conf, $user, $langs;
		global $hookmanager;

		$outputlangs = $langs;

		$ret = 0;
		$deltemp = array();
		dol_syslog(get_class($this) . '::executeHooks action=' . $action);

		/* print_r($parameters); print_r($object); echo "action: " . $action; */
		if (in_array($parameters['currentcontext'], array('somecontext1', 'somecontext2'))) {		// do something only for the context 'somecontext1' or 'somecontext2'
		}

		return $ret;
	}

	/**
	 * Execute action
	 *
	 * @param	array	$parameters     Array of parameters
	 * @param   Object	$pdfhandler     PDF builder handler
	 * @param   string	$action         'add', 'update', 'view'
	 * @return  int 		            Return integer <0 if KO,
	 *                                  =0 if OK but we want to process standard actions too,
	 *                                  >0 if OK and we want to replace standard actions.
	 */
	public function afterPDFCreation($parameters, &$pdfhandler, &$action)
	{
		global $conf, $user, $langs;
		global $hookmanager;

		$outputlangs = $langs;

		$ret = 0;
		$deltemp = array();
		dol_syslog(get_class($this) . '::executeHooks action=' . $action);

		/* print_r($parameters); print_r($object); echo "action: " . $action; */
		if (in_array($parameters['currentcontext'], array('somecontext1', 'somecontext2'))) {
			// do something only for the context 'somecontext1' or 'somecontext2'
		}

		return $ret;
	}



	/**
	 * Overloading the loadDataForCustomReports function : returns data to complete the customreport tool
	 *
	 * @param   array           $parameters     Hook metadatas (context, etc...)
	 * @param   string          $action         Current action (if set). Generally create or edit or null
	 * @param   HookManager     $hookmanager    Hook manager propagated to allow calling another hook
	 * @return  int                             Return integer < 0 on error, 0 on success, 1 to replace standard code
	 */
	public function loadDataForCustomReports($parameters, &$action, $hookmanager)
	{
		global $conf, $user, $langs;

		$langs->load("kreatools@kreatools");

		$this->results = array();

		$head = array();
		$h = 0;

		if ($parameters['tabfamily'] == 'kreatools') {
			$head[$h][0] = dol_buildpath('/module/index.php', 1);
			$head[$h][1] = $langs->trans("Home");
			$head[$h][2] = 'home';
			$h++;

			$this->results['title'] = $langs->trans("KreaTools");
			$this->results['picto'] = 'kreatools@kreatools';
		}

		$head[$h][0] = 'customreports.php?objecttype=' . $parameters['objecttype'] . (empty($parameters['tabfamily']) ? '' : '&tabfamily=' . $parameters['tabfamily']);
		$head[$h][1] = $langs->trans("CustomReports");
		$head[$h][2] = 'customreports';

		$this->results['head'] = $head;

		return 1;
	}



	/**
	 * Overloading the restrictedArea function : check permission on an object
	 *
	 * @param   array           $parameters     Hook metadatas (context, etc...)
	 * @param   string          $action         Current action (if set). Generally create or edit or null
	 * @param   HookManager     $hookmanager    Hook manager propagated to allow calling another hook
	 * @return  int 		      			  	Return integer <0 if KO,
	 *                          				=0 if OK but we want to process standard actions too,
	 *  	                            		>0 if OK and we want to replace standard actions.
	 */
	public function restrictedArea($parameters, &$action, $hookmanager)
	{
		global $user;

		if ($parameters['features'] == 'myobject') {
			if ($user->hasRight('kreatools', 'myobject', 'read')) {
				$this->results['result'] = 1;
				return 1;
			} else {
				$this->results['result'] = 0;
				return 1;
			}
		}

		return 0;
	}

	/**
	 * Execute action completeTabsHead
	 *
	 * @param   array           $parameters     Array of parameters
	 * @param   CommonObject    $object         The object to process (an invoice if you are in invoice module, a propale in propale's module, etc...)
	 * @param   string          $action         'add', 'update', 'view'
	 * @param   Hookmanager     $hookmanager    hookmanager
	 * @return  int                             Return integer <0 if KO,
	 *                                          =0 if OK but we want to process standard actions too,
	 *                                          >0 if OK and we want to replace standard actions.
	 */
	public function completeTabsHead(&$parameters, &$object, &$action, $hookmanager)
	{
		global $langs, $conf, $user;

		if (!isset($parameters['object']->element)) {
			return 0;
		}
		if ($parameters['mode'] == 'remove') {
			// used to make some tabs removed
			return 0;
		} elseif ($parameters['mode'] == 'add') {
			$langs->load('kreatools@kreatools');
			// used when we want to add some tabs
			$counter = count($parameters['head']);
			$element = $parameters['object']->element;
			$id = $parameters['object']->id;
			// verifier le type d'onglet comme member_stats où ça ne doit pas apparaitre
			// if (in_array($element, ['societe', 'member', 'contrat', 'fichinter', 'project', 'propal', 'commande', 'facture', 'order_supplier', 'invoice_supplier'])) {
			if (in_array($element, ['context1', 'context2'])) {
				$datacount = 0;

				$parameters['head'][$counter][0] = dol_buildpath('/kreatools/kreatools_tab.php', 1) . '?id=' . $id . '&amp;module=' . $element;
				$parameters['head'][$counter][1] = $langs->trans('KreaToolsTab');
				if ($datacount > 0) {
					$parameters['head'][$counter][1] .= '<span class="badge marginleftonlyshort">' . $datacount . '</span>';
				}
				$parameters['head'][$counter][2] = 'kreatoolsemails';
				$counter++;
			}
			if ($counter > 0 && (int) DOL_VERSION < 14) {
				$this->results = $parameters['head'];
				// return 1 to replace standard code
				return 1;
			} else {
				// en V14 et + $parameters['head'] est modifiable par référence
				return 0;
			}
		} else {
			// Bad value for $parameters['mode']
			return -1;
		}
	}

	/* Add here any other hooked methods... */

	function printTopRightMenu($parameters)
	{
		global $langs, $conf, $db;

		$excelExportEnabled = isset($conf->global->KREATOOLS_EXCEL_EXPORT_ENABLED) ? (int) $conf->global->KREATOOLS_EXCEL_EXPORT_ENABLED : 1;
		if (!$excelExportEnabled) {
			$this->resprints = '';
			return 0;
		}

		$langs->load("kreatools@kreatools");

		$this->resprints = "";

		$conf->global->MAIN_HTML_FOOTER = (!empty($conf->global->MAIN_HTML_FOOTER) ? $conf->global->MAIN_HTML_FOOTER : '');
		$conf->global->MAIN_HTML_FOOTER .= '<script src="' . dol_buildpath("/kreatools/js/jquery.tableToExcel.js", 1) . '"></script>

				<script type="text/javascript">
					function cleantable(table)
					{
						$("thead:first, tbody:first", table).children("tr").children("td, th").each(function() {
							cleantd(this);
						});
					}
					function cleantd(td)
					{
						var tdval = "";
						var istable = false;

						$(td).children().each(function() {
							if (this.tagName == "TABLE") {
								cleantable(this);
								tdval += this.outerHTML;
								istable = true;
							}
							else if (this.tagName == "INPUT" && $(this).attr("type") == "checkbox") tdval += $(this).prop("checked")?"X":" ";
							else if (this.tagName == "INPUT") tdval += $(this).val();
							else if (this.tagName == "SELECT") tdval += $("option:selected", this).text();
						});

						if ( ! istable) $(td).html(tdval + $(td).text());
						else if (tdval != "") $(td).html(tdval);

						var str = $(td).html();
						var regex = /<br[^>]*>/gi;
						$(td).html(str.replace(regex, "\n"));

					}
					function prepareExcelTable(table)
					{
						var tableclone = $(table).clone();

						$("script, dl, img, input[type=hidden], input[type=image], input[type=button], input[type=submit], button", tableclone).remove();
						$("tr.liste_titre_filter", tableclone).remove();
						$("tr.liste_titre", tableclone).each(function() {if ($(this).find("td.filtre, select, input:not(:checkbox)").length > 0) $(this).remove();});

						cleantable(tableclone);

						return tableclone.get(0);
					}
					function downloadExcelTable(table, title)
					{
						if (!window.KreaToolsExcelExport || typeof window.KreaToolsExcelExport.downloadTable !== "function") {
							alert("' . $langs->trans("ExcelExportEngineMissing") . '");
							return;
						}

						window.KreaToolsExcelExport.downloadTable(table, { "title": title || document.title });
					}
					function loadExcelExportTable(table)
					{
						var exportUrl = $(table).attr("data-kreatools-export-url");
						var exportSource = $(table).attr("data-kreatools-export-source");

						if (!exportUrl) {
							return $.Deferred().resolve(table).promise();
						}

						return $.ajax({
							url: exportUrl,
							type: "GET",
							dataType: "html"
						}).then(function(html) {
							var doc = new DOMParser().parseFromString(html, "text/html");
							var tables = $("table.liste", doc).not(".formdoc");
							if (exportSource) {
								tables = tables.filter(function() {
									return $(this).attr("data-kreatools-export-source") === exportSource;
								});
							}
							if (!tables.length) {
								return $.Deferred().reject("' . $langs->trans("ExcelExportFullListNotFound") . '").promise();
							}

							return tables.get(0);
						});
					}
					function excel(link) {

						var list_tables = $("table.liste").not(".formdoc");

						if ($(list_tables).length == 0) { alert("' . $langs->trans("NoListToExport") . '"); return false; }

						$(list_tables).each(function() {
							var sourceTable = this;
							loadExcelExportTable(sourceTable).done(function(exportTable) {
								try {
									var table = prepareExcelTable(exportTable);
									var title = $(sourceTable).attr("data-kreatools-export-title") || document.title;
									downloadExcelTable(table, title);
								} catch (error) {
									alert(error && error.message ? error.message : "' . $langs->trans("ExcelExportFullListFailed") . '");
								}
							}).fail(function(jqXHR, textStatus, errorThrown) {
								var message = (typeof jqXHR === "string") ? jqXHR : (errorThrown || textStatus);
								alert(message || "' . $langs->trans("ExcelExportFullListFailed") . '");
							});
						});

						return false;
					}
				</script>';
		$text = '<a href="#" onclick="return excel(this);">';
		$text .= '<span id="excel" class="fa fa-file-excel atoplogin valignmiddle"></span>';
		$text .= '</a>';

		//$this->resprints .= @Form::textwithtooltip('', $langs->trans("ExcelExport"), 2, 1, $text, 'login_block_elem', 2);
		$form = new Form($db);
		$this->resprints .= $form->textwithtooltip('', $langs->trans("ExcelExport"), 2, 1, $text, 'login_block_elem', 2);


		return 0;
	}
}

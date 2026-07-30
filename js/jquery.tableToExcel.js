/*
 * Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * KreaTools Excel export helper.
 * The $.fn.tblToExcel wrapper is kept for backward compatibility.
 */
(function ($, window, document) {
	'use strict';

	var EXCEL_MIME = 'application/vnd.ms-excel;charset=utf-8';
	var MAX_WORKSHEET_NAME_LENGTH = 31;

	function sanitizeFilename(value)
	{
		var filename = String(value || document.title || 'export')
			.replace(/[\\/:*?"<>|]+/g, ' ')
			.replace(/\s+/g, ' ')
			.trim();

		if (!filename) {
			filename = 'export';
		}

		if (!/\.xls$/i.test(filename)) {
			filename += '.xls';
		}

		return filename;
	}

	function sanitizeWorksheetName(value)
	{
		var worksheet = String(value || document.title || 'Export')
			.replace(/[\[\]:*?/\\]+/g, ' ')
			.replace(/\s+/g, ' ')
			.trim();

		if (!worksheet) {
			worksheet = 'Export';
		}

		return worksheet.substring(0, MAX_WORKSHEET_NAME_LENGTH);
	}

	function buildWorkbookHtml(table, worksheetName)
	{
		return [
			'<!DOCTYPE html>',
			'<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel" xmlns="http://www.w3.org/TR/REC-html40">',
			'<head>',
			'<meta charset="utf-8">',
			'<!--[if gte mso 9]><xml><x:ExcelWorkbook><x:ExcelWorksheets><x:ExcelWorksheet>',
			'<x:Name>' + $('<div>').text(worksheetName).html() + '</x:Name>',
			'<x:WorksheetOptions><x:DisplayGridlines/></x:WorksheetOptions>',
			'</x:ExcelWorksheet></x:ExcelWorksheets></x:ExcelWorkbook></xml><![endif]-->',
			'</head>',
			'<body><table>',
			table.innerHTML,
			'</table></body></html>'
		].join('');
	}

	function triggerDownload(blob, filename, anchor)
	{
		if (window.navigator && window.navigator.msSaveOrOpenBlob) {
			window.navigator.msSaveOrOpenBlob(blob, filename);
			return;
		}

		var link = anchor || document.createElement('a');
		var objectUrl = (window.URL || window.webkitURL).createObjectURL(blob);
		link.href = objectUrl;
		link.download = filename;

		if (!anchor) {
			document.body.appendChild(link);
		}

		link.click();

		if (!anchor) {
			document.body.removeChild(link);
		}

		window.setTimeout(function () {
			(window.URL || window.webkitURL).revokeObjectURL(objectUrl);
		}, 1000);
	}

	function downloadTable(table, options)
	{
		options = options || {};
		if (table && table.jquery) {
			table = table.get(0);
		}

		if (!table || !table.nodeType) {
			throw new Error('KreaToolsExcelExport requires a table element.');
		}

		var title = options.title || options.fileName || document.title || 'export';
		var filename = sanitizeFilename(options.fileName || title);
		var worksheetName = sanitizeWorksheetName(options.worksheet || title);
		var workbookHtml = buildWorkbookHtml(table, worksheetName);
		var blob = new Blob([workbookHtml], { type: EXCEL_MIME });

		triggerDownload(blob, filename, options.anchor || null);
	}

	window.KreaToolsExcelExport = {
		downloadTable: downloadTable,
		sanitizeFilename: sanitizeFilename,
		sanitizeWorksheetName: sanitizeWorksheetName
	};

	$.fn.tblToExcel = function (options) {
		options = options || {};
		return this.each(function () {
			downloadTable(this, options);
		});
	};
})(jQuery, window, document);

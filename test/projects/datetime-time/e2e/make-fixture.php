<?php

/**
 * Writes the spreadsheet of the datetime-time spec: one meeting whose start is a DATETIME cell with a time.
 * Runs inside the prototype container, with the framework's bundled PhpSpreadsheet.
 *
 * Usage: php make-fixture.php <out.xlsx>
 */

require_once '/var/www/backend/lib/autoload.php';

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

$book = new Spreadsheet();
$sheet = $book->getActiveSheet();
$sheet->setTitle('Relations'); // not the name of an interface, so the importer reads it relation by relation
$sheet->fromArray([['[Meeting]', 'startsAt'], ['Meeting', 'Moment'], ['retro', null]], null, 'A1', true);
// Excel stores 2026-12-21 10:45 as 46377.447916666664 days; its fraction lies just below 10:45:00.
$serial = Date::PHPToExcel(new DateTime('2026-12-21 10:45:00', new DateTimeZone('UTC')));
$sheet->setCellValueExplicit('B3', $serial, DataType::TYPE_NUMERIC);
$sheet->getStyle('B3')->getNumberFormat()->setFormatCode('yyyy-mm-dd hh:mm');
(new Xlsx($book))->save($argv[1]);

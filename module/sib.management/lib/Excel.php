<?php
declare(strict_types=1);
namespace Sib\Management;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\SheetView;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

final class Excel
{
    private const MONEY = '#,##0.00';
    private const QUANTITY = '#,##0.######';
    private const PERCENT = '0.00%';

    public static function create(array $table, string $tempDir = Queue::DIR): string
    {
        $autoload = dirname(__DIR__) . '/vendor/autoload.php';
        if (!is_file($autoload)) { throw new \RuntimeException('Excel library not installed'); }
        require_once $autoload;
        $report = ($table['kind'] ?? '') === 'report' ? $table : [
            'title'=>Report::sourceName($table['source']), 'organization'=>'Отбор по организации не задан',
            'tables'=>[$table], 'comparison'=>null, 'warnings'=>[]
        ];
        $book = new Spreadsheet();
        $main = $book->getActiveSheet();
        $main->setTitle('Отчёт');
        $precisionWarning = false;
        $comparative = $report['comparison'] ?? null;
        $wide = $comparative===null ? 1 : 7;
        if ($comparative === null) {
            foreach ($report['tables'] as $input) {
                $visible=Report::visibleFields($input);
                $numericOnly=isset($input['total_row']) && array_diff(array_keys($visible),$input['number_fields']??[])===[];
                $wide=max($wide,count($visible)+($numericOnly?1:0));
            }
        }
        $lastColumn = Coordinate::stringFromColumnIndex($wide);
        self::line($main,1,$lastColumn,$report['title'],true);
        self::line($main,2,$lastColumn,'Организация: '.$report['organization']);
        $currencies = array_values(array_unique(array_filter(array_column($report['tables'],'currency'),'is_string')));
        self::line($main,3,$lastColumn,'Валюта: '.($currencies === [] ? 'см. показатели источника' : implode(', ',$currencies)));
        $warnings = $report['warnings'] ?? [];
        foreach ($report['tables'] as $input) {
            if ($input['partial']) { $warnings[] = 'Неполная выборка. Итог по ней не рассчитан.'; }
            if (($input['methodology_note'] ?? '') !== '') { $warnings[] = $input['methodology_note']; }
            if ($input['rows'] === []) { $warnings[] = 'По одному из отборов 1С не вернула строк; это не нулевой итог.'; }
        }
        $r = 5;
        foreach ($report['scope_labels'] ?? [] as $scope) {
            self::line($main,$r++,$lastColumn,'Отбор: '.$scope);
        }
        if (isset($report['group_label'])) { self::line($main,$r++,$lastColumn,'Разрез: '.$report['group_label']); }
        foreach (array_unique($warnings) as $warning) { self::line($main,$r++,$lastColumn,$warning); }
        if ($comparative !== null) {
            self::line($main,$r++,$lastColumn,'Предыдущий период: '.$comparative['previous_label']);
            self::line($main,$r++,$lastColumn,'Текущий период: '.$comparative['current_label']);
            self::line($main,$r++,$lastColumn,'Процент рассчитан от модуля значения предыдущего периода. При нулевой базе процент не рассчитывается.');
            self::heading($main,$r++,['Разрез','Показатель','Валюта / единица','Предыдущий период','Текущий период','Изменение','Изменение, %']);
            $main->freezePane('D'.$r);
            foreach ($comparative['rows'] as $line) {
                self::text($main,$r,1,$line['name']);
                self::text($main,$r,2,$line['metric']);
                self::text($main,$r,3,$line['unit'] ?? '');
                $format = Report::isMoney($line['field']) ? self::MONEY : self::QUANTITY;
                foreach (['previous','current','change','ratio'] as $index=>$field) {
                    if ($line[$field] === null) { self::text($main,$r,$index+4,'н/д'); }
                    else { self::number($main,$r,$index+4,$line[$field],$field==='ratio' ? self::PERCENT : $format,$precisionWarning); }
                }
                $r++;
            }
        } else {
            foreach ($report['tables'] as $input) {
                self::line($main,$r++,$lastColumn,Report::sourceName($input['source']).' / '.Report::period($input)['text']);
                $fields = Report::visibleFields($input);
                if ($fields === []) { continue; }
                $numericOnly=isset($input['total_row']) && array_diff(array_keys($fields),$input['number_fields']??[])===[];
                if ($numericOnly) { $fields=['СтрокаИтога'=>'Строка']+$fields; }
                self::heading($main,$r++,array_values($fields));
                $rows=$input['rows'];
                if (isset($input['total_row'])) { $rows[]=($numericOnly?['СтрокаИтога'=>'Итого']:[])+$input['total_row']; }
                foreach ($rows as $index=>$row) {
                    $i = 1;
                    foreach ($fields as $field=>$_) {
                        $value = $row[$field] ?? null;
                        if ($value !== null && in_array($field,$input['number_fields'] ?? [],true)) {
                            $format = Report::isMoney($field) ? self::MONEY : self::QUANTITY;
                            self::number($main,$r,$i++,(string)$value,$format,$precisionWarning);
                        } else { self::text($main,$r,$i++,self::displayValue($value)); }
                    }
                    if (isset($input['total_row']) && $index===count($rows)-1) {
                        $main->getStyle('A'.$r.':'.Coordinate::stringFromColumnIndex(count($fields)).$r)->getFont()->setBold(true);
                    }
                    $r++;
                }
                $r++;
            }
            $main->freezePane('A5');
        }
        if ($precisionWarning) {
            self::line($main,4,$lastColumn,'Часть значений сохранена текстом. Числовые ячейки Excel не сохраняют исходную точность этих значений.');
        }
        for ($i=1;$i<=$wide;$i++) { $main->getColumnDimension(Coordinate::stringFromColumnIndex($i))->setAutoSize(true); }
        if ($wide===1) { $main->getColumnDimension('A')->setAutoSize(false)->setWidth(56); }
        $main->calculateColumnWidths();
        $sheetWidth = array_sum(array_map(static fn($column)=>max(0,$column->getWidth()),$main->getColumnDimensions()));
        $orientation = $wide>=6 || $sheetWidth>100 ? PageSetup::ORIENTATION_LANDSCAPE : PageSetup::ORIENTATION_PORTRAIT;
        $main->getSheetView()->setView(SheetView::SHEETVIEW_NORMAL);
        $main->getPageSetup()->setPaperSize(PageSetup::PAPERSIZE_A4)
            ->setOrientation($orientation)
            ->setFitToPage(true)->setFitToWidth(1)->setFitToHeight(0)
            ->setPrintArea('A1:'.$main->getHighestDataColumn().$main->getHighestDataRow());
        $tmp = tempnam($tempDir,'excel-');
        if (!$tmp) { throw new \RuntimeException('Excel temp file unavailable'); }
        try {
            chmod($tmp,0600);
            (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($tmp);
            if (filesize($tmp) > 5000000) { throw new \RuntimeException('Excel file too large'); }
            $bytes = file_get_contents($tmp);
            if ($bytes === false) { throw new \RuntimeException('Excel read failed'); }
            return $bytes;
        } finally { $book->disconnectWorksheets(); unlink($tmp); }
    }

    private static function displayValue(mixed $value): string
    {
        if ($value === null || Report::isGuid($value)) { return ''; }
        return is_bool($value) ? ($value?'Да':'Нет') : (string)$value;
    }

    private static function text(Worksheet $sheet,int $r,int $c,string $value): void
    {
        $sheet->setCellValueExplicit(Coordinate::stringFromColumnIndex($c).$r,mb_substr(Report::publicText($value),0,32000),DataType::TYPE_STRING);
    }

    private static function number(Worksheet $sheet,int $r,int $c,string $value,string $format,bool &$warn): void
    {
        $digits = ltrim(str_replace(['.','-'],'',$value),'0');
        if (!preg_match('/^-?[0-9]+(?:\.[0-9]{1,8})?$/D',$value) || strlen(rtrim($digits,'0'))>15) {
            $warn = true;
            self::text($sheet,$r,$c,$value);
            return;
        }
        $cell = Coordinate::stringFromColumnIndex($c).$r;
        $sheet->setCellValueExplicit($cell,(float)$value,DataType::TYPE_NUMERIC);
        $sheet->getStyle($cell)->getNumberFormat()->setFormatCode($format);
    }

    private static function line(Worksheet $sheet,int $r,string $last,string $text,bool $title=false): void
    {
        if ($last!=='A') { $sheet->mergeCells('A'.$r.':'.$last.$r); }
        self::text($sheet,$r,1,$text);
        $sheet->getStyle('A'.$r)->getAlignment()->setWrapText(true);
        $sheet->getRowDimension($r)->setRowHeight(mb_strlen($text)>120 ? 32 : 20);
        if ($title) { $sheet->getStyle('A'.$r)->getFont()->setBold(true)->setSize(14); }
    }

    private static function heading(Worksheet $sheet,int $r,array $fields): void
    {
        foreach ($fields as $i=>$heading) { self::text($sheet,$r,$i+1,$heading); }
        $style = $sheet->getStyle('A'.$r.':'.Coordinate::stringFromColumnIndex(count($fields)).$r);
        $style->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('214464');
    }
}

<?php
declare(strict_types=1);
require __DIR__ . '/../module/ooosib.management/lib/Queue.php';
require __DIR__ . '/../module/ooosib.management/lib/Report.php';
require __DIR__ . '/../module/ooosib.management/lib/Excel.php';
require __DIR__ . '/../module/ooosib.management/vendor/autoload.php';
use Sib\Management\Excel;
use Sib\Management\Report;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\SheetView;
$dir = sys_get_temp_dir() . '/sib-xlsx-test-' . bin2hex(random_bytes(6));
mkdir($dir,0700);
$read = static function(array $report) use ($dir) {
    $path = $dir . '/check.xlsx';
    file_put_contents($path,Excel::create($report,$dir));
    return IOFactory::load($path);
};
try {
    $id = '12345678-9abc-4def-8123-456789abcdef';
    $book = $read(['source'=>'synthetic','filters'=>[],'skip'=>0,'row_count'=>1,'partial'=>true,
        'number_fields'=>['Amount','Exact'],'rows'=>[['Name'=>'=1+1','Amount'=>'42.15','Code'=>'00123',
            'Exact'=>'123456789012345.123456','Ref_Key'=>$id]]]);
    $s = $book->getActiveSheet();
    $checks = [
        'safe text'=>$s->getCell('A8')->getDataType()===DataType::TYPE_STRING && $s->getCell('A8')->getValue()==='=1+1',
        'number'=>$s->getCell('B8')->getDataType()===DataType::TYPE_NUMERIC && (float)$s->getCell('B8')->getValue()===42.15,
        'code'=>$s->getCell('C8')->getValue()==='00123',
        'precision'=>$s->getCell('D8')->getValue()==='123456789012345.123456',
        'partial'=>str_contains((string)$s->getCell('A5')->getValue(),'Неполная'),
        'single public worksheet'=>!str_contains(json_encode($s->toArray()),$id) && $book->getSheetNames()===['Отчёт'],
        'actual print area'=>$s->getPageSetup()->getPrintArea()==='A1:D8',
    ];
    if (in_array(false,$checks,true)) {
        throw new RuntimeException('Single XLSX verification failed: '.implode(', ',array_keys($checks,false,true)));
    }
    $book->disconnectWorksheets();
    $previous=['source'=>'sales_by_org','filters'=>['conditions'=>[['field'=>'Организация_Key','op'=>'eq','value'=>$id]]],
        'period'=>['start'=>'2025-11-01','end_inclusive'=>'2025-11-30'],'skip'=>0,'row_count'=>1,'partial'=>false,
        'dimensions'=>['Организация'],'number_fields'=>['СтоимостьTurnover','НДСTurnover'],
        'currency'=>'RUB','rows'=>[['Организация_Key'=>$id,'СтоимостьTurnover'=>'12.80','НДСTurnover'=>'0']]];
    $current=$previous;
    $current['period']=['start'=>'2026-11-01','end_inclusive'=>'2026-11-30'];
    $current['rows'][0]['СтоимостьTurnover']='19.20';
    $current['rows'][0]['НДСTurnover']='1.00';
    $comparison=Report::compare($current,$previous,['СтоимостьTurnover','НДСTurnover'],true,
        [['СтоимостьTurnover'=>'19.20','НДСTurnover'=>'1.00'],['СтоимостьTurnover'=>'12.80','НДСTurnover'=>'0']]);
    $report = ['kind'=>'report','title'=>'Сравнение продаж','organization'=>'Тестовая организация',
        'tables'=>[$current,$previous],'comparison'=>$comparison,'warnings'=>[]];
    $book=$read($report);
    $s=$book->getActiveSheet();
    if ($s->getCell('D9')->getDataType()!==DataType::TYPE_NUMERIC ||
        (float)$s->getCell('D9')->getValue()!==12.8 || (float)$s->getCell('E9')->getValue()!==19.2 ||
        (float)$s->getCell('F9')->getValue()!==6.4 || (float)$s->getCell('G9')->getValue()!==0.5 ||
        $s->getStyle('G9')->getNumberFormat()->getFormatCode()!=='0.00%' ||
        $s->getCell('G10')->getValue()!=='н/д' || str_contains(json_encode($s->toArray()),$id) ||
        $book->getSheetNames()!==['Отчёт'] || str_contains(json_encode($s->toArray()),'sales_by_org') ||
        !$s->getPageSetup()->getFitToPage() || $s->getPageSetup()->getFitToWidth()!==1 ||
        $s->getPageSetup()->getFitToHeight()!==0 || $s->getPageSetup()->getPrintArea()!=='A1:G10' ||
        $s->getPageSetup()->getPaperSize()!==PageSetup::PAPERSIZE_A4 ||
        $s->getPageSetup()->getOrientation()!==PageSetup::ORIENTATION_LANDSCAPE ||
        $s->getSheetView()->getView()!==SheetView::SHEETVIEW_NORMAL) {
        throw new RuntimeException('Comparative XLSX verification failed');
    }
    $text=implode("\n",Report::comparisonText($report));
    if (!str_contains($text,Report::number((string)$s->getCell('D9')->getValue(),2)) ||
        !str_contains($text,Report::number((string)$s->getCell('E9')->getValue(),2)) ||
        !str_contains($text,Report::number((string)$s->getCell('F9')->getValue(),2))) {
        throw new RuntimeException('Workbook values diverge from chat');
    }
    $book->disconnectWorksheets();
    $current=['source'=>'management_summary','period'=>['start'=>'2026-09-01','end_inclusive'=>'2026-09-30'],
        'partial'=>false,'currency'=>'RUB','dimensions'=>['Показатель'],'metric_dimension'=>'Показатель',
        'number_fields'=>['ЗначениеПоказателя'],'rows'=>[
            ['Показатель'=>'Остаток денег','ЗначениеПоказателя'=>'18.50'],
            ['Показатель'=>'Закупки','ЗначениеПоказателя'=>'2.25'],
            ['Показатель'=>'Продажи','ЗначениеПоказателя'=>'4.20'],
        ]];
    $previous=array_replace($current,['period'=>['start'=>'2025-09-01','end_inclusive'=>'2025-09-30'],'rows'=>[
        ['Показатель'=>'Продажи','ЗначениеПоказателя'=>'0'],
        ['Показатель'=>'Остаток денег','ЗначениеПоказателя'=>'20.00'],
    ]]);
    $report=['kind'=>'report','title'=>'Управленческая сводка','organization'=>'Тестовая организация',
        'tables'=>[$current,$previous],'comparison'=>Report::compare($current,$previous,['ЗначениеПоказателя'],false),'warnings'=>[]];
    $book=$read($report);
    $s=$book->getActiveSheet();
    $text=implode("\n",Report::comparisonText($report));
    if ($book->getSheetNames()!==['Отчёт'] || $s->getCell('B9')->getValue()!=='Остаток денег'
        || $s->getCell('F9')->getDataType()!==DataType::TYPE_NUMERIC
        || (float)$s->getCell('F9')->getValue()!==-1.5 || !str_contains($text,'−7,5%')
        || $s->getCell('D10')->getValue()!=='н/д' || $s->getCell('F10')->getValue()!=='н/д'
        || $s->getCell('D11')->getDataType()!==DataType::TYPE_NUMERIC || (float)$s->getCell('D11')->getValue()!==0.0
        || (float)$s->getCell('F11')->getValue()!==4.2 || $s->getCell('G11')->getValue()!=='н/д') {
        throw new RuntimeException('Director comparison workbook does not preserve aligned metrics and nulls');
    }
    $book->disconnectWorksheets();
    echo "PASS XLSX reopen, safe text, numeric cells, precision warning, single sheet, comparisons and chat agreement\n";
} finally {
    foreach (glob($dir.'/*') ?: [] as $f) { unlink($f); }
    rmdir($dir);
}

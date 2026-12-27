<?php
declare(strict_types=1);
namespace Sib\Management;

/** Reproduces the UPP stock-analysis discrepancy columns at the native report grain. */
final class StockDiscrepancy
{
    private const DIMENSIONS=['Склад_Key','Номенклатура_Key','ХарактеристикаНоменклатуры_Key',
        'СерияНоменклатуры_Key','Качество_Key'];
    private const FIELDS=['КоличествоOpeningBalance','КоличествоReceipt','КоличествоExpense',
        'КоличествоTurnover','КоличествоClosingBalance'];
    private const SOURCES=[
        'stock_diff_free'=>[1,false],
        'stock_diff_reserved'=>[1,true],
        'stock_diff_transfer'=>[1,true],
        'stock_diff_warehouse'=>[-1,false],
        'stock_diff_retail'=>[-1,false],
    ];

    public function __construct(private OData $odata) {}

    public function read(array $filters,array $period): array
    {
        $quality=$this->odata->newStockQuality();
        if ($quality===null) {
            throw new \InvalidArgumentException('Расхождение не рассчитано. Не удалось определить качество «Новый» в 1С.');
        }
        $rows=[];
        $received=false;
        foreach (self::SOURCES as $alias=>[$sign,$invertMovement]) {
            $fields=$alias==='stock_diff_reserved'?array_slice(self::DIMENSIONS,0,4):self::DIMENSIONS;
            $data=$this->odata->readVirtual($alias,[...$fields,...self::FIELDS],$filters,$period[0],$period[1],
                min(100,$this->odata->rowLimit()));
            if ($data['partial']) {
                throw new \InvalidArgumentException('Расхождение не рассчитано. Один из регистров вернул неполную выборку для склада и товара.');
            }
            $received=$received || $data['rows']!==[];
            $seen=[];
            foreach ($data['rows'] as $row) {
                if ($alias==='stock_diff_reserved') { $row['Качество_Key']=$quality; }
                $dimensions=[];
                foreach (self::DIMENSIONS as $field) {
                    if (!Report::isGuid($row[$field] ?? null)) {
                        throw new \InvalidArgumentException('Расхождение не рассчитано. В регистре отсутствует обязательный разрез.');
                    }
                    $dimensions[$field]=strtolower($row[$field]);
                }
                $key=implode('|',$dimensions);
                if (isset($seen[$key])) {
                    throw new \InvalidArgumentException('Расхождение не рассчитано. Регистр вернул повторяющиеся строки.');
                }
                $seen[$key]=true;
                $rows[$key] ??= $dimensions+array_fill_keys(self::FIELDS,'0');
                foreach (self::FIELDS as $field) {
                    $input=$field;
                    $coefficient=$sign;
                    if ($invertMovement && in_array($field,['КоличествоReceipt','КоличествоExpense'],true)) {
                        $input=$field==='КоличествоReceipt'?'КоличествоExpense':'КоличествоReceipt';
                        $coefficient=-1;
                    }
                    $number=$row[$input] ?? null;
                    if ((!is_string($number) && !is_int($number))
                        || !preg_match('/^-?[0-9]{1,15}(?:\.[0-9]{1,6})?$/D',(string)$number)) {
                        throw new \InvalidArgumentException('Расхождение не рассчитано. В регистре отсутствует количество или его формат несовместим.');
                    }
                    $rows[$key][$field]=bcadd($rows[$key][$field],bcmul((string)$number,(string)$coefficient,6),6);
                }
            }
        }
        ksort($rows);
        $rows=array_values(array_filter($rows,static fn(array $row): bool=>array_filter(self::FIELDS,
            static fn(string $field): bool=>bccomp($row[$field],'0',6)!==0)!==[]));
        $note='Показатель «Расхождение (количество)» сопоставлен со штатным анализом регистра на контрольных позициях. '
            .'Расчёт выполнен по складу, товару, характеристике, серии и качеству в единицах хранения.';
        if ($received && $rows===[]) {
            $note.=' Во всех полученных сочетаниях сверяемых аналитик расхождение отсутствует.';
        }
        return ['source'=>'stock_discrepancy','rows'=>$rows,'row_count'=>count($rows),'partial'=>false,
            'confirmed_empty'=>$received && $rows===[],
            'period'=>['start'=>$period[0],'end_inclusive'=>$period[1]],
            'filters'=>['conditions'=>$filters],'number_fields'=>self::FIELDS,'methodology_note'=>$note];
    }
}

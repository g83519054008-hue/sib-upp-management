<?php
declare(strict_types=1);
namespace Sib\Management;

/** Business terms may select only published, explicitly configured document aliases. */
final class DocumentCatalog
{
    private const TYPES = [
        'purchase_receipt'=>['Поступление товаров и услуг','поступлени\p{L}*\s+(?:товар\p{L}*|услуг\p{L}*)|приходн\p{L}*\s+накладн\p{L}*'],
        'purchase_expense'=>['Поступление дополнительных расходов','доп\.?\s*расход|дополнительн\p{L}*\s+расход'],
        'supplier_return'=>['Возврат товаров поставщику','возврат\p{L}*\s+(?:товар\p{L}*\s+)?поставщик'],
        'sales_shipment'=>['Реализация товаров и услуг','реализаци\p{L}*|отгрузк\p{L}*|расходн\p{L}*\s+накладн\p{L}*|упд'],
        'customer_return'=>['Возврат товаров от покупателя','возврат\p{L}*\s+(?:товар\p{L}*\s+)?от\s+покупател'],
        'sales_adjustment'=>['Корректировка реализации','корректировк\p{L}*\s+реализаци'],
        'purchase_adjustment'=>['Корректировка поступления','корректировк\p{L}*\s+поступлени'],
        'bank_payment_in'=>['Входящее платёжное поручение','входящ\p{L}*\s+плат[её]ж|плат[её]ж\p{L}*\s+поручени\p{L}*\s+входящ'],
        'bank_payment_out'=>['Исходящее платёжное поручение','исходящ\p{L}*\s+плат[её]ж|плат[её]ж\p{L}*\s+поручени\p{L}*\s+исходящ'],
        'bank_order_in'=>['Платёжный ордер на поступление денег','плат[её]ж\p{L}*\s+ордер\p{L}*\s+(?:на\s+)?поступлени'],
        'bank_order_out'=>['Платёжный ордер на списание денег','плат[её]ж\p{L}*\s+ордер\p{L}*\s+(?:на\s+)?списани'],
        'cash_order_in'=>['Приходный кассовый ордер','приходн\p{L}*\s+кассов|кассов\p{L}*\s+приход|\bпко\b'],
        'cash_order_out'=>['Расходный кассовый ордер','расходн\p{L}*\s+кассов|кассов\p{L}*\s+расход|\bрко\b'],
        'debt_adjustment'=>['Корректировка долга','корректировк\p{L}*\s+(?:долга|задолженност)|взаимозач[её]т'],
        'shift_production'=>['Отчёт производства за смену','отч[её]т\p{L}*\s+производства|сменн\p{L}*\s+отч[её]т|выпуск\p{L}*\s+продукци'],
        'material_issue'=>['Требование-накладная','требовани\p{L}*[\s-]*накладн|отпуск\s+материал'],
        'stock_transfer'=>['Перемещение товаров','перемещени\p{L}*|межскладск\p{L}*\s+перевод'],
        'stock_receipt'=>['Оприходование товаров','оприходовани\p{L}*'],
        'stock_writeoff'=>['Списание товаров','списани\p{L}*\s+(?:товар|материал)|складск\p{L}*\s+списани'],
        'stock_inventory'=>['Инвентаризация товаров на складе','инвентаризаци\p{L}*'],
        'stock_assembly'=>['Комплектация номенклатуры','комплектаци\p{L}*|разборк\p{L}*\s+комплект'],
        'customer_order_closure'=>['Документы закрытия заказов покупателей','закрыти\p{L}*\s+заказ\p{L}*\s+покупател'],
        'supplier_order_closure'=>['Документы закрытия заказов поставщикам','закрыти\p{L}*\s+заказ\p{L}*\s+поставщик'],
    ];
    private const EXPLICIT = [
        'sales_adjustment','purchase_adjustment','supplier_return','customer_return','debt_adjustment',
        'bank_order_in','bank_order_out','bank_payment_in','bank_payment_out','cash_order_in','cash_order_out',
        'shift_production','material_issue','stock_transfer','stock_receipt','stock_writeoff','stock_inventory','stock_assembly',
        'purchase_expense',
    ];
    private const FAMILIES = [
        'bank'=>['bank_payment_in','bank_payment_out','bank_order_in','bank_order_out'],
        'cash'=>['cash_order_in','cash_order_out'],
        'inbound_money'=>['bank_payment_in','bank_order_in','cash_order_in'],
        'outbound_money'=>['bank_payment_out','bank_order_out','cash_order_out'],
        'stock'=>['stock_transfer','stock_receipt','stock_writeoff','stock_inventory','stock_assembly'],
        'production'=>['shift_production','material_issue','production_orders'],
        'purchases'=>['purchase_receipt','purchase_expense','supplier_return','purchase_adjustment'],
        'sales'=>['sales_shipment','customer_return','sales_adjustment'],
    ];

    public static function title(string $alias): ?string { return self::TYPES[$alias][0] ?? null; }

    public static function planningAliases(): array
    {
        return array_keys(self::TYPES);
    }

    public static function asksForDocuments(string $text): bool
    {
        return preg_match('/\b(?:документ\pL*|реестр\pL*|перечень|список|накладн\pL*|плат[её]жк\pL*|'
            .'поручени\pL*|ордер\pL*|пко|рко|упд)\b/iu',$text)===1;
    }

    public static function tradeRows(string $text): ?array
    {
        if (!preg_match('/\b(?:строк\p{L}*|позици\p{L}*|состав|расшифруй)\b/iu',$text)
            || preg_match('/\b(?:корректировк\p{L}*|возврат\p{L}*|заказ\p{L}*)\s+(?:поступлени|реализаци|отгрузк)/iu',$text)
            || !preg_match('/\b(?<type>поступлени\p{L}*|реализаци\p{L}*|отгрузк\p{L}*|УПД)\s*'
                .'(?:товаров\s+и\s+услуг\s*)?(?:№|номер)\s*(?<number>\S*)/iu',$text,$match)) {
            return null;
        }
        $number=trim($match['number']," \t«»\".!?,;");
        $parts=match(true) {
            preg_match('/\bтолько\s+товар\p{L}*\b/iu',$text)===1=>['goods'],
            preg_match('/\bтолько\s+услуг\p{L}*\b/iu',$text)===1=>['services'],
            default=>['goods','services'],
        };
        $source=str_starts_with(mb_strtolower($match['type']),'поступлени')?'purchase_receipt':'sales_shipment';
        return ['source'=>$source,'parts'=>$parts,'number'=>preg_match('/^[\pL\d][\pL\d_-]{0,21}$/uD',$number)
            && preg_match_all('/№|\bномер\b/iu',$text)===1?$number:null,'clause'=>$match[0]];
    }

    public static function shiftRows(string $text): ?array
    {
        if (!preg_match('/\b(?:сменн\pL*\s+отч[её]т\pL*|отч[её]т\pL*\s+производства\s+за\s+смену)\s*(?:№|номер)\s*(\S*)/iu',$text,$match)) {
            return null;
        }
        $parts=[];
        if (preg_match('/\bпродукци\pL*\b/iu',$text)) { $parts[]='products'; }
        if (preg_match('/\bматериал\pL*\b/iu',$text)) { $parts[]='materials'; }
        if ($parts===[]) { return null; }
        $number=trim($match[1]," \t«»\".!?,;");
        return ['parts'=>$parts,'number'=>preg_match('/^[\pL\d][\pL\d_-]{0,21}$/uD',$number)
            && preg_match_all('/№|\bномер\b/iu',$text)===1?$number:null,'clause'=>$match[0]];
    }

    public static function linkedClosure(string $text): ?array
    {
        if (!preg_match('/\bзакры\p{L}*\b/iu',$text)
            || !preg_match('/\bзаказ\p{L}*\s+(покупател\p{L}*|поставщик\p{L}*)\s*(?:№|\bномер\b)\s*(\S*)/iu',
                $text,$match)) {
            return null;
        }
        $alias=str_starts_with(mb_strtolower($match[1]),'покупател')?'customer_order_closure':'supplier_order_closure';
        $number=preg_replace('/^[«"]+|[»".,!?]+$/u','',$match[2]) ?? '';
        return ['source'=>$alias,'number'=>preg_match('/^[\pL\d][\pL\d_-]{0,21}$/uD',$number)
            && preg_match_all('/№|\bномер\b/iu',$text)===1?$number:null,'clause'=>$match[0]];
    }

    public static function select(string $text): ?array
    {
        if (($trade=self::tradeRows($text))!==null) { return [$trade['source']]; }
        if (self::shiftRows($text)!==null) { return ['shift_production']; }
        $linked=self::linkedClosure($text);
        if ($linked!==null) { return [$linked['source']]; }
        if (preg_match('/\b(?:документ\p{L}*|реестр|перечень|список)\s+закрыти\p{L}*\s+заказ/iu',$text)) {
            $closures=[];
            foreach (['customer_order_closure','supplier_order_closure'] as $alias) {
                if (preg_match('/'.self::TYPES[$alias][1].'/iu',$text)) { $closures[]=$alias; }
            }
            return $closures;
        }
        // Settlement and order reporting have their own semantics and sources.
        if (preg_match('/взаиморасч[её]т|заказ\p{L}*\s+(?:покупател|поставщик|на\s+производство)/iu',$text)
            && !preg_match('/корректировк\p{L}*\s+долга|взаимозач[её]т/iu',$text)) { return null; }
        $document = (bool)preg_match('/документ\p{L}*|реестр|список|перечень|накладн\p{L}*|плат[её]жк\p{L}*|поручени\p{L}*|ордер\p{L}*|\b(?:пко|рко|упд)\b|(?:^|покажи\s+)платежи\s+за\s/iu',$text);
        $indicator = (bool)preg_match('/оборот\p{L}*|сальдо|остат\p{L}*|задолженност|итогов\p{L}*\s+выручк/iu',$text);
        if ($indicator && !$document) { return null; }
        if ($indicator && !preg_match('/список|перечень|реестр|покажи\s+документы/iu',$text)) { return null; }
        foreach (self::EXPLICIT as $alias) {
            if (preg_match('/'.self::TYPES[$alias][1].'/iu',$text)) {
                if ($alias==='shift_production' && !$document && preg_match('/выпуск\p{L}*\s+продукци/iu',$text)) { return null; }
                return [$alias];
            }
        }
        if (!$document) { return null; }
        if (preg_match('/поступлени\p{L}*\s+(?:денег|денежн)|оплат\p{L}*\s+от\s+покупател/iu',$text)) { return self::FAMILIES['inbound_money']; }
        if (preg_match('/списани\p{L}*\s+(?:денег|денежн)|оплат\p{L}*\s+поставщик/iu',$text)) { return self::FAMILIES['outbound_money']; }
        if (preg_match('/плат[её]ж\p{L}*|банк\p{L}*\s+документ/iu',$text)) { return self::FAMILIES['bank']; }
        if (preg_match('/кассов\p{L}*\s+(?:ордер|документ)|документ\p{L}*\s+касс/iu',$text)) { return self::FAMILIES['cash']; }
        if (preg_match('/поступлени\p{L}*|'.self::TYPES['purchase_receipt'][1].'/iu',$text)) { return ['purchase_receipt']; }
        if (preg_match('/'.self::TYPES['sales_shipment'][1].'/iu',$text)) { return ['sales_shipment']; }
        if (preg_match('/закуп(?:к\p{L}*|ок)|снабжени\p{L}*/iu',$text)) { return self::FAMILIES['purchases']; }
        if (preg_match('/продаж\p{L}*/iu',$text)) { return self::FAMILIES['sales']; }
        if (preg_match('/производств\p{L}*/iu',$text)) { return self::FAMILIES['production']; }
        if (preg_match('/склад\p{L}*/iu',$text)) { return self::FAMILIES['stock']; }
        return [];
    }
}

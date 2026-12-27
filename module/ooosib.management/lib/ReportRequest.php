<?php
declare(strict_types=1);
namespace Sib\Management;

/** Session descriptor contains parameters and labels, never rows returned from 1C. */
final class ReportRequest
{
    private const PLAN_DOMAINS = ['sales','purchases','cash','cash_flow','stock','free_stock','stock_reserve','stock_discrepancy','documents',
        'customer_orders','supplier_orders','production_orders','settlements','management_summary','unsupported','clarify'];
    private const PLAN_DETAILS = ['organizations','parties','contracts','documents','settlement_documents',
        'projects','warehouses','products','departments','movement','balance','cash_accounts'];
    private const PLAN_METRICS = ['turnover','net_cash','net_sales','opening','closing','undiscounted','quantity',
        'receivable','payable','advances_received','advances_paid','debt_all','debt_unspecified'];
    private const PLAN_SCOPES = ['organizations','counterparties','contracts','projects','warehouses','products','departments'];
    private const EXCEL_FORMAT='(?:excel|xlsx|эксел[ьяею]?)';
    private const FILE_COMMAND='(?:выведи|выгрузи|сохрани|сделай|скачай|пришли|отправь|экспортируй)(?:те)?';
    private const PROJECT_KIND='/\b(?:по\s+виду|вид)\s+номенклатуры\s*[:=]?\s*[«"„“]([^»"“”]+)[»"“”]/iu';

    public static function formatPreference(string $text): ?bool
    {
        if (preg_match('/\b(?:без\s+(?:'.self::EXCEL_FORMAT.'|файла)|только\s+текст(?:ом)?)\b/iu',$text)) { return false; }
        if (preg_match('/\b(?:'.self::EXCEL_FORMAT.'|выгруз\pL*|'.self::FILE_COMMAND.'\s+(?:(?:этот|мне)\s+)?файл)\b/iu',$text)) {
            return true;
        }
        return null;
    }

    public static function formatOnly(string $text): ?bool
    {
        $text=preg_replace('/\s+/u',' ',trim($text))??'';
        $command='(?:(?:'.self::FILE_COMMAND.'|экспорт)\s+(?:(?:отч[её]т|результат|детализацию)\s+)?)?';
        $excel=$command.'(?:в\s+)?'.self::EXCEL_FORMAT;
        $file=self::FILE_COMMAND.'\s+(?:(?:этот|мне)\s+)?файл';
        $plain='(?:'.self::FILE_COMMAND.'\s+)?(?:только\s+текст(?:ом)?|текстом|без\s+(?:'.self::EXCEL_FORMAT.'|файла))';
        if (!preg_match('/^(?:(?:пожалуйста[, ]*|можно\s+))?(?:'.$excel.'|'.$file.'|(?<plain>'.$plain.'))'
            .'(?:[, ]+пожалуйста)?[\s.!?]*$/iu',$text,$match)) { return null; }
        return empty($match['plain']);
    }

    private static function withoutFormatSuffix(string $text): string
    {
        preg_match_all('/[,;]\s*|\s+и\s+|\s+(?='.self::FILE_COMMAND.'\b|(?:в\s+)?'.self::EXCEL_FORMAT.'\b)/iu',$text,$separators,PREG_OFFSET_CAPTURE);
        foreach ($separators[0] as [$separator,$offset]) {
            if ($offset>0 && self::formatOnly(substr($text,$offset+strlen($separator)))!==null) {
                return rtrim(substr($text,0,$offset));
            }
        }
        return $text;
    }

    public static function isAccounting(string $text): bool
    {
        return self::isAccountAnalysis($text) || self::isAccountCard($text) || self::isAccountMatrix($text)
            || preg_match('/\b(?:осв|оборотк\p{L}*|оборотно[-–\s]+сальдов\p{L}*\s+ведомост\p{L}*|'
            .'анализ\s+(?:сч[её]та|субконто|\d{2,3}(?:[.-]\p{L}*)?)|'
            .'карточк\p{L}*\s+(?:сч[её]та|субконто|\d{2,3})|'
            .'проводк\p{L}*|субконто|шахматн\p{L}*\s+ведомост\p{L}*|корреспонденци\p{L}*\s+сч[её]т\p{L}*|'
            .'оборот\p{L}*\s+между\s+счетами|по\s+бухгалтерии|бухгалтерск\p{L}*\s+уч[её]т\p{L}*|бух\.?\s*уч[её]т\p{L}*|'
            .'в\s+бу|по\s+бу)\b/iu',$text)===1 || preg_match('/\bБУ\b/u',$text)===1;
    }

    public static function accountingReference(string $text): ?array
    {
        $text=preg_replace('/\s+/u',' ',trim($text))??'';
        if (preg_match('/^(?:(?:покажи|выведи)\s+(?:мне\s+)?)?(?:план\s+сч[её]тов|список\s+(?:бухгалтерских\s+)?сч[её]тов|'
            .'какие\s+сч[её]та\s+(?:есть\s+)?в\s+плане\s+сч[её]тов)[.!?]*$/iu',$text)) {
            return ['kind'=>'chart','query'=>''];
        }
        $code='[\pL\d]{2,3}(?:\.[\pL\d]{1,3}){0,2}';
        if (preg_match('/^(?:(?:какое|какие)\s+(?:виды\s+)?субконто\s+(?:настроен\pL*\s+)?(?:у|на|для)\s+'
            .'|(?:покажи\s+)?(?:виды\s+)?субконто\s+(?:по\s+)?)сч[её]т[аеуы]?\s*(?:№\s*)?('.$code.')[.!?]*$/iu',$text,$match)) {
            return ['kind'=>'subconto','query'=>mb_strtoupper($match[1])];
        }
        if (preg_match('/^(?:(?:найди|покажи)\s+сч[её]т\s+(?:по\s+коду\s+)?|что\s+за\s+сч[её]т\s+|сч[её]т\s+)(?:№\s*)?'
            .'('.$code.')[.!?]*$/iu',$text,$match)) {
            return ['kind'=>'code','query'=>mb_strtoupper($match[1])];
        }
        if (preg_match('/^(?:найди|покажи)\s+сч[её]т\s+(?:по\s+названию\s+)?(?:«([^»]{2,100})»|"([^"]{2,100})")[.!?]*$/iu',$text,$match)) {
            return ['kind'=>'name','query'=>$match[1]!==''?$match[1]:$match[2]];
        }
        return null;
    }

    public static function projectSearch(string $text): ?string
    {
        if (!preg_match('/^(?:(?:найди|поищи|найдите)\s+(?:мне\s+)?проект\s+|есть\s+ли\s+(?:такой\s+)?проект\s+)(.+)$/iuD',
            trim($text),$match)) { return null; }
        return self::name(rtrim($match[1],'.!?'));
    }

    public static function normalizeQuotes(string $text): string
    {
        return strtr($text,['„'=>'"','“'=>'"','”'=>'"','″'=>'"']);
    }

    public static function standaloneObjectName(string $text): ?string
    {
        $text=trim($text," \t\r\n.!?");
        if (self::isFollowup($text) || self::formatPreference($text)!==null
            || preg_match('/^(?:покажи|найди|расскажи|сколько|откуда|когда|какие|почему|сделай|сформируй|сопоставь|сравни)\b/iu',$text)
            || !preg_match('/^[«"]?\pL[\pL\pN .–-]{2,94}[»"]?$/uD',$text)
            || !str_contains($text,' ')) { return null; }
        return self::name($text);
    }

    public static function catalogueChoice(string $text,array $names): ?string
    {
        $text=trim($text," \t\r\n.!?");
        $ordinals=['первый'=>1,'второй'=>2,'третий'=>3,'четвёртый'=>4,'четвертый'=>4,'пятый'=>5,'шестой'=>6];
        $position=$ordinals[mb_strtolower($text)]??(preg_match('/^[1-6]$/D',$text)?(int)$text:null);
        if ($position!==null) { return $names[$position-1]??null; }
        $normalize=static fn(string $name):string=>mb_strtolower(trim(preg_replace('/\s+/u',' ',
            preg_replace('/^\s*[«"]|[»"]\s*$/u','',self::normalizeQuotes($name))??$name)??''));
        $normalized=$normalize($text);
        if ($normalized==='') { return null; }
        $matches=array_values(array_filter($names,static fn(string $name):bool=>$normalize($name)===$normalized));
        return count($matches)===1?$matches[0]:null;
    }

    public static function projectReference(string $text): bool
    {
        return preg_match('/^(?:есть\s+(?:ли\s+)?такой\s+проект|он\s+есть\s+в\s+1с)[.!?]*$/iu',trim($text))===1
            || preg_match('/\b(?:этот\s+проект|этому\s+проекту|данному\s+проекту|данный\s+проект)\b/iu',$text)===1
            || preg_match('/\b(?:по\s+проекту|на\s+проект)(?=\s*(?:$|[.!?]|за\b|с\s+(?:\d|детализац)|'
                .'по\s+(?:организаци|виду)|в\s+разрезе|и\s+выгрузи))/iu',$text)===1;
    }

    public static function projectPurpose(string $text): ?string
    {
        $text=self::withoutProjectKind($text);
        return match (true) {
            preg_match('/\b(?:фактическ\pL*\s+(?:материальн\pL*\s+)?затрат\pL*|(?:фактическ\pL*\s+)?расход\pL*\s+материал\pL*|списан\pL*\s+материал\pL*|израсходован\pL*\s+материал\pL*)\b/iu',$text)===1=>'materials_used',
            preg_match('/\bзакуп\pL*\b/iu',$text)===1 && preg_match('/\bпо\s+видам\s+номенклатуры\b|\bв\s+разрезе\s+видов\s+номенклатуры\b/iu',$text)===1=>'purchase_kinds',
            preg_match('/\bотдельно\b/iu',$text)===1 && preg_match('/\bоборудован\pL*\b/iu',$text)===1
                && preg_match('/\bматериал\pL*\b/iu',$text)===1=>'purchase_groups',
            preg_match('/\bзакуп\pL*\b/iu',$text)===1 && preg_match('/\bстроительн\pL*\s+материал\pL*\b/iu',$text)===1=>'construction_materials',
            preg_match('/\bзакуп\pL*\b/iu',$text)===1 && preg_match('/\bматериал\pL*\b/iu',$text)===1=>'material_purchases',
            preg_match('/\b(?:движени\pL*\s+денег|ддс|денежн\pL*\s+поток)\b/iu',$text)===1=>'cash_flow',
            preg_match('/\b(?:платеж\pL*|платёж\pL*|оплат\pL*|заплат\pL*)\b/iu',$text)===1=>'payments',
            preg_match('/\bзакуп\pL*\b/iu',$text)===1=>'purchases',
            preg_match('/\b(?:потрачен\pL*|затрат\pL*|расход\pL*)\b/iu',$text)===1=>'expenses',
            default=>null,
        };
    }

    public static function projectPurchaseView(string $text): ?string
    {
        $purpose=self::projectPurpose($text);
        return match($purpose) {
            'materials_used'=>'unsupported',
            'material_purchases'=>self::projectKind($text)===null?'materials':null,
            'construction_materials'=>'construction',
            'purchase_kinds'=>'kinds',
            'purchase_groups'=>'groups',
            default=>null,
        };
    }

    public static function projectPaymentIntent(string $text): bool
    {
        $intent=preg_replace('/«[^»]+»|"[^"]+"/u',' ',$text)??$text;
        return self::projectPurpose($intent)==='payments' && !DocumentCatalog::asksForDocuments($intent)
            && in_array(self::cashDirection($intent),[null,'outgoing'],true);
    }

    public static function cashDirection(string $text): ?string
    {
        $intent=preg_replace('/«[^»]+»|"[^"]+"/u',' ',self::normalizeQuotes($text))??$text;
        if (DocumentCatalog::asksForDocuments($intent)) { return null; }
        if (preg_match('/\b(?:ожидаем|планируем)\pL*\b/iu',$intent)) { return 'forecast'; }
        $incoming=preg_match('/\b(?:входящ|полученн|поступивш)\pL*\b/iu',$intent)===1;
        $outgoing=preg_match('/\bисходящ\pL*\b/iu',$intent)===1;
        return match (true) {
            $incoming && $outgoing=>'both',
            $incoming=>'incoming',
            $outgoing=>'outgoing',
            default=>null,
        };
    }

    public static function cashDirectionOnly(string $text): bool
    {
        return preg_match('/^(?:а\s+)?(?:только\s+)?(?:входящ\pL*|исходящ\pL*)'
            .'(?:\s+и\s+(?:входящ\pL*|исходящ\pL*))?(?:\s+плат[её]ж\pL*)?[.!?]*$/iu',trim($text))===1;
    }

    public static function projectChoice(string $text): bool
    {
        return preg_match('/^(?:а|нужн[ыо]|только)\s+(?:(?:все|общие)\s+)?'
            .'(?:закупки|платежи|платёжи|оплаты|движение денег|ддс|фактические затраты)[.!?]*$/iu',trim($text))===1;
    }

    public static function projectMetricReply(string $text): bool
    {
        return preg_match('/^(?:а\s+)?(?:(?:исходящ\pL*\s+)?плат[её]ж\pL*|оплат\pL*|закуп\pL*|'
            .'фактическ\pL*\s+(?:расход\pL*|материальн\pL*\s+затрат\pL*))(?=\s+|[.!?]?$)/iu',trim($text))===1
            && self::projectPurpose($text)!==null;
    }

    public static function openPeriod(string $text): bool
    {
        return preg_match('/\b(?:за\s+(?:весь\s+период|вс[её]\s+время)|с\s+начала\s+проекта)\b/iu',$text)===1;
    }

    public static function projectKind(string $text): ?string
    {
        if (!preg_match(self::PROJECT_KIND,$text,$match)) {
            return null;
        }
        return self::name($match[1]);
    }

    public static function withoutProjectKind(string $text): string
    {
        return preg_replace(self::PROJECT_KIND,' ',$text)??$text;
    }

    public static function accountingSchema(): array
    {
        $fields=[
            'report'=>['type'=>'string','enum'=>['statement','by_account','analysis','card','matrix','settlement_accounts','unsupported']],
            'organization'=>['type'=>['string','null']],
            'account_code'=>['type'=>['string','null']],
        ];
        return ['type'=>'object','additionalProperties'=>false,'properties'=>$fields,'required'=>array_keys($fields)];
    }

    public static function isAccountAnalysis(string $text): bool
    {
        return preg_match('/\bанализ\s+(?:(?:по\s+)?(?:суб)?сч[её]т[ауе]?\b|субконто\b|\d{2,3}(?!\d))/iu',$text)===1;
    }

    public static function isAccountCard(string $text): bool
    {
        return preg_match('/\bкарточк\pL*\s+(?:(?:по\s+)?(?:суб)?сч[её]т[ауе]?\b|субконто\b|\d{2,3}(?!\d))/iu',$text)===1;
    }

    public static function isAccountMatrix(string $text): bool
    {
        return preg_match('/\b(?:шахматк\pL*|шахматн\pL*\s+ведомост\pL*|'
            .'оборот\pL*\s+между\s+сч[её]тами|корреспонденци\pL*\s+сч[её]тов)\b/iu',$text)===1;
    }

    public static function isAccountingSettlementSummary(string $text): bool
    {
        return self::isAccounting($text) && preg_match('/\bаванс\pL*\b/iu',$text)===1
            && preg_match('/\b(?:взаиморасч[её]т\pL*|расч[её]т\pL*|задолженност\pL*)\b/iu',$text)===1;
    }

    public static function accountingPatch(string $text,\DateTimeImmutable $today): array
    {
        $changes=[];
        $scopeText=self::withoutFormatSuffix($text);
        if (preg_match('/\b(?:для\s+|по\s+организации\s+|организация\s*:\s*)('.self::NAME.')'
            .'(?=\s+(?:за\b|с\s+\d|(?:по\s+)?(?:дт|кт|дебету|кредиту)\b|по\s+(?:сч[её]т|субконто|контрагентам?|договорам?|контрагенту|договору)|'
            .'с\s+(?:разв[её]рнут|детализац)|и\s+выгруз)|[,;.!?]\s|[.!?]?$)/iu',$scopeText,$match)
            && !preg_match('/^(?:всех|каждой|каждого|выбранной)\b/iu',$match[1])) {
            $changes['organization']=self::name($match[1]);
        }
        foreach (['counterparties'=>'контрагенту','contracts'=>'договору'] as $catalog=>$role) {
            $count=preg_match_all('/\b(?:по|и)\s+'.$role.'\b/iu',$scopeText);
            if ($count===0) { continue; }
            if ($count!==1 || !preg_match('/\b(?:по|и)\s+'.$role.'\s+('.self::NAME.')(?=\s+(?:за\b|на\s+\d|с\s+\d|'
                .'(?:по|и)\s+(?:организации|контрагенту|договору|сч[её]ту|субсч[её]ту|субконто|контрагентам|договорам)\b|'
                .'(?:по\s+)?(?:дт|кт|дебету|кредиту)\b|'
                .'с\s+(?:разв[её]рнут|детализац)|в\s+разрезе)|[,;.!?]\s|[.!?]?$)/iu',$scopeText,$match)) {
                $changes['invalid_subledger']=true;
                continue;
            }
            $name=self::name($match[1]);
            if ($name==='' || mb_strlen($name)>100 || Report::isGuid($name)
                || preg_match('/^(?:всем|любому|каждому|за\b|по\b|на\b)/iu',$name)) { $changes['invalid_subledger']=true; }
            else { $changes['subledger'][$catalog]=$name; }
        }
        $code='((?:[А-ЯЁA-Z]?\d{1,3}|[А-ЯЁA-Z]{1,3}(?=\.))(?:\.[А-ЯЁA-Z0-9]{1,3}){0,3})';
        $accountText=preg_replace('/«[^»]+»|"[^"]+"/u',' ',$scopeText)??$scopeText;
        foreach (['Dr'=>'дт|дебет[уа]?','Cr'=>'кт|кредит[уа]?'] as $side=>$role) {
            $pattern='/\b(?:'.$role.')\s*[:=]?\s*(?:(?:суб)?сч[её]та?\s+)?№?\s*'.$code.'(?![\pL\d]|\.\d)/iu';
            $count=preg_match_all($pattern,$accountText,$matches,PREG_SET_ORDER);
            if ($count===1) { $changes['matrix_scope'][$side]=mb_strtoupper($matches[0][1]); }
            if (($count===0 && preg_match('/\b(?:'.$role.')\b/iu',$accountText)) || $count>1
                || ($count===1 && preg_match('/'.preg_quote($matches[0][0],'/').'\s*(?:,\s*|(?:и|или|либо)\s+)'.$code.'(?![\pL\d])/iu',$accountText))) {
                $changes['invalid_matrix_scope']=true;
            }
            $accountText=preg_replace($pattern,' ',$accountText)??$accountText;
        }
        $unoriented='(?:между\s+сч[её]тами|корреспонденци\pL*\s+сч[её]тов)';
        if (self::isAccountMatrix($text) && preg_match('/\b'.$unoriented.'\s+'.$code.'\s+(?:и|или|либо)\s+'.$code.'/iu',$accountText)) {
            $changes['invalid_matrix_scope']=true;
        }
        if (preg_match('/\b(?:суб)?сч[её]т[ауе]?\s*№?\s*'.$code.'(?![\pL\d]|\.\d)/iu',$accountText,$match)
            || preg_match('/\b'.$code.'(?:\s*-\s*(?:му|го))?\s+(?:суб)?сч[её]т/iu',$accountText,$match)
            || (self::isAccountMatrix($text) && preg_match('/\b'.$unoriented.'\s+'.$code.'(?![\pL\d]|\.\d)/iu',$accountText,$match))
            || preg_match('/\b(?:(?:осв|оборотк\pL*)\s+по|анализ|карточк\pL*)\s+'.$code.'(?![\pL\d]|\.\d)/iu',$accountText,$match)) {
            $changes['account_code']=mb_strtoupper($match[1]);
        }
        $period=self::period($text,$today);
        if ($period!==null) { $changes['period']=$period; }
        elseif (self::openPeriod($text)) { $changes['period']=null; }
        $format=self::formatPreference($text);
        if ($format!==null) { $changes['excel']=$format; }
        if (preg_match('/\bразв[её]рнут\pL*\s+сальдо\b/iu',$text)) { $changes['expanded']=true; }
        if (preg_match('/\bсв[её]рнут\pL*\s+сальдо\b/iu',$text)) { $changes['expanded']=false; }
        $axes=[];
        foreach (['bank_accounts'=>'банковским\s+счетам','cash_articles'=>'статьям(?:\s+ддс)?',
            'counterparties'=>'контрагентам','contracts'=>'договорам'] as $axis=>$label) {
            if (preg_match('/(?:\b(?:по|и)\s+|,\s*)'.$label.'\b/iu',$text)) { $axes[]=$axis; }
        }
        if ($axes!==[]) {
            $changes['axes']=$axes;
        } elseif (preg_match('/\bпо\s+субконто\b|\bс\s+детализацией\b/iu',$text)) {
            $changes['axes']=['all'];
        } elseif (preg_match('/\bбез\s+детализации\b|\bтолько\s+итог\pL*\b/iu',$text)) {
            $changes['axes']=[];
        }
        return $changes;
    }

    public static function accountingFromPlan(array $plan,string $text,\DateTimeImmutable $today,?array $local=null): ?array
    {
        $fields=self::accountingSchema()['properties'];
        if (array_diff_key($plan,$fields)!==[] || array_diff_key($fields,$plan)!==[]
            || !in_array($plan['report'],$fields['report']['enum'],true)) { return null; }
        $local??=self::accountingPatch($text,$today);
        foreach (['organization','account_code'] as $field) {
            $value=$plan[$field];
            if ($value!==null && (!is_string($value) || trim($value)!==$value || mb_strlen($value)>100
                || !mb_check_encoding($value,'UTF-8') || preg_match('/[\x00-\x1f]/',$value)
                || (mb_stripos($text,$value)===false && !($field==='organization' && isset($local['organization'])))
                || Report::isGuid($value))) { return null; }
        }
        if ($plan['organization']==='') { return null; }
        if (($local['invalid_subledger']??false) || ($local['invalid_matrix_scope']??false) || (isset($local['subledger'])
            && !in_array($plan['report'],['by_account','analysis','card','matrix','settlement_accounts'],true))) { return null; }
        if (isset($local['organization']) && mb_strtolower($plan['organization'] ?? '')!==mb_strtolower($local['organization'])) {
            return null;
        }
        if (self::isAccountAnalysis($text)!==($plan['report']==='analysis')) { return null; }
        if (self::isAccountCard($text)!==($plan['report']==='card')) { return null; }
        if (self::isAccountMatrix($text)!==($plan['report']==='matrix') || (isset($local['matrix_scope']) && $plan['report']!=='matrix')) { return null; }
        if (self::isAccountingSettlementSummary($text)!==($plan['report']==='settlement_accounts')) { return null; }
        if (isset($local['matrix_scope'],$local['account_code'])) { return null; }
        if (isset($local['account_code']) && (!in_array($plan['report'],['by_account','analysis','card','matrix'],true) ||
            mb_strtoupper($plan['account_code'] ?? '')!==$local['account_code'])) { return null; }
        if ($plan['account_code']!==null && (!in_array($plan['report'],['by_account','analysis','card','matrix'],true) || !isset($local['account_code']))) { return null; }
        return array_replace(['domain'=>'accounting','period'=>null,'excel'=>false,'axes'=>[],'expanded'=>false],$plan,$local);
    }

    public static function explicitWide(string $text): bool
    {
        return preg_match('/(?:^|\b)(?:по\s+всем\s+(?:контрагентам|организациям|складам|договорам|товарам|поставщикам|покупателям)|без\s+отборов|все\s+(?:контрагенты|организации|склады|договоры)|общий\s+отч[её]т)(?:[\s.!?,]|$)/iu',$text)===1;
    }

    public static function requiredFromText(string $text,?array $local): array
    {
        $required=$local['scopes'] ?? [];
        if (preg_match('/\bвзаиморасч[её]т\p{L}*\s+с\s+(?!покупателями\b|поставщиками\b|контрагентами\b|начала\b|\d)(.+?)(?=\s+за\s|\s+на\s|\s+в\s+разрезе|\s+по\s+организациям|\s+с\s+группировкой|\s+выгруз|\s+и\s+выгруз|[,!?]|$)/iu',$text,$match)) {
            $name=self::name(preg_replace('/^контрагентом\s+/iu','',trim($match[1])) ?? '');
            if ($name!=='') { $required['counterparties']=$name; }
        }
        return $required;
    }

    /** Detect explicit constraints outside the currently supported named scopes. */
    public static function hasUnboundScope(string $text,array $scopes,string $domain): bool
    {
        $text=self::normalizeQuotes($text);
        if (!isset($scopes['product_kinds']) && preg_match('/\b(?:по\s+виду|вид)\s+номенклатуры\b/iu',$text)) {
            return true;
        }
        $kind=self::projectKind($text);
        if ($kind!==null && $kind===($scopes['product_kinds']??null) && preg_match_all(self::PROJECT_KIND,$text)===1) {
            $text=self::withoutProjectKind($text);
        }
        $closure=DocumentCatalog::linkedClosure($text);
        $unbound=$closure===null?$text:str_replace($closure['clause'],' ',$text);
        $trade=DocumentCatalog::tradeRows($text);
        if ($trade!==null) { $unbound=str_replace($trade['clause'],' ',$unbound); }
        $shift=DocumentCatalog::shiftRows($text);
        if ($shift!==null) {
            $unbound=str_replace($shift['clause'],' ',$unbound);
            if (preg_match('/\b(?:по|для)\s+(?:производственн\pL*\s+)?заказ\pL*\b|\bпо\s+спецификаци\pL*/iu',$unbound)) { return true; }
        }
        $explicitScopes=self::scopeMentions(self::withoutFormatSuffix($unbound),true);
        if (self::missingScopeReplacements($unbound,$explicitScopes)!==[]) { return true; }
        foreach ($explicitScopes as $catalog=>$names) {
            $bound=$scopes[$catalog]??($domain==='accounting' && $catalog==='organizations'?($scopes['organization']??null):null);
            foreach ($names as $name) {
                if (!is_string($bound) || mb_strtolower($bound)!==mb_strtolower($name)) { return true; }
            }
        }
        foreach ($scopes as $name) {
            if (is_string($name) && $name!=='') {
                $entity=preg_quote($name,'~');
                $unbound=preg_replace('~(?<![\pL\pN])(?:«'.$entity.'»|"'.$entity.'"|'.$entity.')(?![\pL\pN])~iu',
                    ' ', $unbound) ?? $unbound;
            }
        }
        if (preg_match('/«[^»]+»|"[^"]+"|\b(?:ООО|АО|ПАО|ИП)\s+\pL/iu',$unbound)) { return true; }
        if ($domain!=='accounting' && preg_match('/\bбухгалтерск\pL*\s+уч[её]т\pL*/iu',$unbound)) { return true; }
        if (preg_match('/\b(?:без\s+(?:уч[её]та\s+)?(?:возвратов|переводов|аванса|авансов)|'
            .'в\s+(?:евро|долларах|юанях)|в\s+валюте\s+(?:договора|документа)|'
            .'по\s+(?:серии|характеристике|ставке|качеству|единице)\s+\pL|'
            .'кроме\s|исключи(?:ть)?\s|не\s+по\s|(?:больше|меньше|дороже|дешевле|не\s+менее|не\s+более)\s+\d)/iu',$unbound)) {
            return true;
        }
        if ($domain!=='documents' && !str_ends_with($domain,'_orders') &&
            preg_match('/\b(?:непровед[её]н\pL*|только\s+провед[её]н\pL*)\b/iu',$unbound)) { return true; }
        $role='(?:организаци(?:и|ю)|контрагент[уа]?|покупател[юя]|поставщик[уа]?|договору|контракту|проекту|складу|товару|номенклатуре|подразделению)';
        return preg_match('/\b(?:по|для)\s+'.$role.'\s+(?!(?:за|на|в|с|по|и|без|сравни\pL*|выгруз\pL*)\b)\pL/iu',$unbound)===1;
    }

    public static function debtSide(string $text,string $proposal): string
    {
        $supported=[];
        foreach ([
            'receivable'=>'дебитор\pL*|\bнам\s+долж\pL*|\bдолж\pL*\s+нам\b',
            'payable'=>'кредитор\pL*|\bмы\s+долж\pL*|\bдолг\pL*\s+перед\s+(?:поставщ\pL*|контрагент\pL*)',
            'advances_received'=>'полученн\pL*\s+аванс\pL*|аванс\pL*\s+полученн\pL*',
            'advances_paid'=>'выданн\pL*\s+аванс\pL*|аванс\pL*\s+выданн\pL*',
        ] as $side=>$pattern) {
            if (preg_match('/'.$pattern.'/iu',$text)) { $supported[]=$side; }
        }
        if (count($supported)===1) { return $supported[0]; }
        if (count($supported)>1 && $proposal==='debt_all' && preg_match('/\b(?:все\s+виды|долг\pL*\s+и\s+аванс\pL*)\b/iu',$text)) {
            return 'debt_all';
        }
        return 'debt_unspecified';
    }

    public static function planSchema(): array
    {
        $selection=static fn(array $values): array=>['type'=>['string','null'],'enum'=>array_merge([null],$values)];
        $date=['type'=>['string','null'],'description'=>'YYYY-MM-DD or null'];
        $props=['domain'=>['type'=>'string','enum'=>self::PLAN_DOMAINS],
            'metric'=>$selection(self::PLAN_METRICS),'detail'=>$selection(self::PLAN_DETAILS),
            'timing'=>$selection(['now','end_of_day','start_of_day','interval']),
            'start'=>$date,'end'=>$date,'previous_start'=>$date,'previous_end'=>$date,
            'scopes'=>['type'=>'object','additionalProperties'=>false,
                'properties'=>array_fill_keys(self::PLAN_SCOPES,['type'=>'string'])],
            'required_scopes'=>['type'=>'array','items'=>['type'=>'string','enum'=>self::PLAN_SCOPES]],
            'scope_mode'=>['type'=>'string','enum'=>['named','all','missing']],
            'accounting'=>$selection(['management','document','regulated'])];
        return ['type'=>'object','additionalProperties'=>false,'properties'=>$props,'required'=>array_keys($props)];
    }

    public static function fromPlan(array $plan,string $text,\DateTimeImmutable $now,array $groundedScopes=[]): ?array
    {
        $props=self::planSchema()['properties'];
        if (array_diff_key($plan,$props)!==[] || array_diff_key($props,$plan)!==[]) { return null; }
        foreach (['domain','metric','detail','timing','accounting'] as $member) {
            if (!in_array($plan[$member],$props[$member]['enum'],true)) { return null; }
        }
        if ($plan['accounting']==='regulated' && !in_array($plan['domain'],['unsupported','clarify'],true)) { return null; }
        if ($plan['domain']==='settlements' && $plan['accounting']==='document') { return null; }
        if (!is_array($plan['scopes']) || count($plan['scopes'])>4 || !is_array($plan['required_scopes'])
            || !array_is_list($plan['required_scopes']) || !in_array($plan['scope_mode'],$props['scope_mode']['enum'],true)) { return null; }
        $scopes=[];
        foreach ($plan['scopes'] as $catalog=>$name) {
            if (!in_array($catalog,self::PLAN_SCOPES,true) || !is_string($name) || trim($name)!==$name ||
                mb_strlen($name)<2 || mb_strlen($name)>160 || (mb_stripos($text,$name)===false && !isset($groundedScopes[$catalog])) ||
                Report::isGuid($name) || preg_match('/[\x00-\x1f]/',$name)) { return null; }
            $scopes[$catalog]=$name;
        }
        $required=$plan['required_scopes'];
        foreach ($required as $catalog) {
            if (!is_string($catalog) || !isset($scopes[$catalog])) { return null; }
        }
        if (count($required)!==count($scopes) || count(array_unique($required))!==count($required) ||
            ($scopes===[])===($plan['scope_mode']==='named') ||
            ($plan['scope_mode']==='all' && !self::explicitWide($text))) { return null; }
        $readDate=static function(mixed $value) use ($now): bool {
            if ($value===null) { return true; }
            if (!is_string($value) || !preg_match('/^20\d\d-\d\d-\d\d$/D',$value)) { return false; }
            $date=\DateTimeImmutable::createFromFormat('!Y-m-d',$value,$now->getTimezone());
            return $date!==false && $date->format('Y-m-d')===$value;
        };
        foreach (['start','end','previous_start','previous_end'] as $member) {
            if (!$readDate($plan[$member])) { return null; }
        }
        $timing=$plan['timing'];
        $period=$plan['start']===null && $plan['end']===null ? null : [$plan['start'],$plan['end']];
        if ($timing==='now') {
            if ($period!==null) { return null; }
            $period=[$now->format('Y-m-d'),$now->format('Y-m-d')];
        } elseif (in_array($timing,['start_of_day','end_of_day'],true)) {
            if ($plan['end']===null || ($plan['start']!==null && $plan['start']!==$plan['end'])) { return null; }
            $period=[$plan['end'],$plan['end']];
        } elseif ($period!==null && ($plan['start']===null || $plan['end']===null || $plan['start']>$plan['end'])) {
            return null;
        }
        $previous=$plan['previous_start']===null && $plan['previous_end']===null ? null : [$plan['previous_start'],$plan['previous_end']];
        if ($previous!==null && ($plan['previous_start']===null || $plan['previous_end']===null ||
            $plan['previous_start']>$plan['previous_end'] || $period===null || $timing!=='interval')) { return null; }
        $metric=$plan['metric'];
        $debt=in_array($metric,['receivable','payable','advances_received','advances_paid','debt_all','debt_unspecified'],true);
        if ($debt && $plan['domain']!=='settlements') { return null; }
        if ($plan['domain']==='settlements' && !$debt && $metric!==null &&
            !in_array($metric,['opening','closing','turnover'],true)) { return null; }
        if ($plan['domain']==='sales' && !in_array($metric,[null,'turnover','undiscounted','quantity','net_sales'],true)) { return null; }
        if ($plan['domain']==='cash_flow' && !in_array($metric,[null,'turnover','net_cash'],true)) { return null; }
        if (!in_array($plan['domain'],['settlements','sales','cash_flow'],true) &&
            !in_array($metric,[null,'turnover','opening','closing','quantity'],true)) { return null; }
        return ['domain'=>$plan['domain'],'metric'=>$debt?'debt':$metric,'debt_side'=>$debt?$metric:null,
            'detail'=>$plan['detail'],'period'=>$period,'previous'=>$previous,
            'scopes'=>$scopes,'required_scopes'=>$scopes,'wide_allowed'=>$plan['scope_mode']==='all',
            'accounting'=>$plan['accounting'],
            'as_of'=>in_array($timing,['now','end_of_day','start_of_day'],true),
            'opening'=>$timing==='start_of_day','snapshot_now'=>$timing==='now',
            'excel'=>self::formatPreference($text)??false,
            'limit'=>null];
    }

    private const MONTHS = [
        'январ(?:[ьяе]|[её]м)','феврал(?:[ьяе]|[её]м)','март(?:[ае]|ом)?','апрел(?:[ьяе]|ем)',
        'ма(?:[йяе]|ем)','июн(?:[ьяе]|ем)','июл(?:[ьяе]|ем)','август(?:[ае]|ом)?',
        'сентябр(?:[ьяе]|[её]м)','октябр(?:[ьяе]|[её]м)','ноябр(?:[ьяе]|[её]м)','декабр(?:[ьяе]|[её]м)',
    ];
    private const NAME = '(?:«[^»]+»|"[^"]+"|[^,;!?\r\n]+?)';
    private const SCOPE_ROLES = [
        'organizations'=>'организаци(?:и|я|ю)',
        'counterparties'=>'контрагент[уа]?|покупател[юя]|поставщик[уа]?',
        'contracts'=>'договору|контракту',
        'projects'=>'проекту',
        'warehouses'=>'складу|склад',
        'products'=>'товару|номенклатуре',
        'departments'=>'подразделению',
    ];
    private const REPLACEMENT = '(?:друг(?:ому|ой)|нов(?:ому|ой))';
    private const NAME_END = '(?=\s+(?:за\s+|с\s+\d|на\s+(?:начало|конец|\d|сегодня|вчера)|с\s+детализац|'
        .'по\s+(?:(?:планов\p{L}*\s+)?(?:дат[еаыу]|сроку)|документам|договорам)\b|'
        .'в\s+разрезе|с\s+группировкой|сравн\p{L}*\s|с\s+НДС|в\s+рубл|и\s+выгруз|выгруз)|[,;.!?]\s|[.!?]?$)';

    public static function missingScopeReplacements(string $text,?array $mentions=null): array
    {
        $mentions??=self::scopeMentions(self::withoutFormatSuffix($text),true);
        $missing=[];
        foreach (self::SCOPE_ROLES as $catalog=>$role) {
            if (!isset($mentions[$catalog]) && preg_match('/\b(?:по|для)\s+'.self::REPLACEMENT.'\s+(?:'.$role.')\b/iu',$text)) {
                $missing[]=$catalog;
            }
        }
        return $missing;
    }

    private static function scopeMentions(string $text,bool $qualified): array
    {
        $roles=implode('|',self::SCOPE_ROLES);
        $modifier='(?:'.self::REPLACEMENT.'\s+)?';
        $nextRole='(?=\s+(?:(?:и\s+)?(?:по|для)\s+|и\s+)'.$modifier.'(?:'.$roles.')\b)';
        $prefix=$qualified?'\b(?:по|для|и)\s+'.$modifier:'\b';
        $result=[];
        foreach (self::SCOPE_ROLES as $catalog=>$role) {
            preg_match_all('/'.$prefix.'(?:'.$role.')\b\s*[:=]?\s+('.self::NAME.')'
                .'(?:'.$nextRole.'|'.self::NAME_END.')/iu',$text,$matches);
            foreach ($matches[1] as $raw) {
                if (preg_match('/^(?:за|на|с|в|по|для|и|без|сравни\pL*|выгруз\pL*)\b/iu',$raw)) { continue; }
                $name=self::name($raw);
                if ($name!=='') { $result[$catalog][]=$name; }
            }
        }
        return $result;
    }

    public static function isFollowup(string $text): bool
    {
        return self::reportReference($text) || preg_match('/^(?:а\b|за\b|с\s+(?:\d|начала\s+проекта\b)|сравни\s+с\b|разверни|разбей|детализируй|уточни|сгруппируй|(?:выведи\s+)?в\s+разрезе|выгрузи\s+в\b|экспорт\s+в\b|покажи только|только|сальдо|остаток|без\s+|по\s+|следующ\p{L}*\s+страниц|20\d\d)/iu',trim($text))===1;
    }

    public static function reportReference(string $text): bool
    {
        return preg_match('/^(?:а\s+)?(?:(?:повтори|сформируй|покажи)\s+)?'
            .'(?:тот\s+же|предыдущий|этот\s+же)\s+(?:отч[её]т|расч[её]т)\b/iu',trim($text))===1;
    }

    public static function draft(string $domain): array
    {
        return ['domain'=>$domain,'period'=>null,'previous'=>null,'scopes'=>[],'detail'=>null,
            'metric'=>null,'excel'=>false,'as_of'=>false,'limit'=>null];
    }

    public static function restore(?array $state): ?array
    {
        if (($state['domain']??null)!=='project_lookup') { return $state; }
        $draft=array_replace(self::draft('clarify'),$state['project_draft']??[],['domain'=>'clarify']);
        $draft['selected_catalog']='projects';
        $draft['resolved']=$state['resolved']??$draft['resolved']??[];
        $draft['awaiting_project_metric']=($state['project_purpose']??null)==='expenses';
        if (isset($draft['resolved']['projects']['input'])) {
            $draft['scopes']['projects']??=$draft['resolved']['projects']['input'];
        }
        if (!empty($state['project_options'])) {
            $draft['choice']=['catalog'=>'projects','names'=>$state['project_options']];
        }
        if (isset($state['origin_message'])) { $draft['origin_message']=$state['origin_message']; }
        return $draft;
    }

    public static function parse(string $text,?array $previous=null,?\DateTimeImmutable $today=null): ?array
    {
        $today ??= new \DateTimeImmutable('today');
        $text = self::normalizeQuotes(trim($text));
        $low = mb_strtolower($text);
        $direction=self::cashDirection($text);
        $projectTurnover=preg_match('/\bпроект\pL*\b/iu',$text)===1 &&
            (self::projectPaymentIntent($text) || (self::projectPurpose($text)==='payments' && $direction!==null));
        $docTypes = $projectTurnover?null:DocumentCatalog::select(self::withoutProjectKind($text));
        if ($docTypes===[] && self::isFollowup($text)) { $docTypes=null; }
        $domain = $projectTurnover?'cash_flow':($docTypes!==null?'documents':self::domain($low));
        $patch = null;
        if ($domain===null && (self::isFollowup($text) || self::cashDirectionOnly($text))
            || $previous!==null && self::reportReference($text) && $domain===($previous['domain']??null)
                && ($docTypes===null || $docTypes===($previous['document_sources']??null))) {
            $patch = $previous;
        }
        if ($domain===null && $patch===null) { return null; }
        $request = $patch ?? self::draft($domain);
        if ($docTypes!==null) { $request['document_sources']=$docTypes; }
        $closure=DocumentCatalog::linkedClosure($text);
        if ($closure!==null) { $request['order_closure_link']=['source'=>$closure['source'],'number'=>$closure['number']]; }
        $shift=DocumentCatalog::shiftRows($text);
        if ($shift!==null) { $request['shift_rows']=['parts'=>$shift['parts'],'number'=>$shift['number']]; }
        $trade=DocumentCatalog::tradeRows($text);
        if ($trade!==null) { $request['trade_rows']=array_diff_key($trade,['clause'=>true]); }
        $periodText=$text;
        if ($request['domain']==='production_orders') {
            if (preg_match('/\bплан\b.*(?:складской\s+приход|приход\s+на\s+склад)/iu',$text)) {
                $request['production_receipts']=true;
            }
            if (preg_match('/(?:\bпроизводственн\pL*\s+заказ(?:а|у)?|\bзаказ(?:а|у)?\s+на\s+производство|\bпо\s+заказу)\s*(?:№|номер)\s*(\S*)'
                .'(?:\s+от\s+(\d\d\.\d\d\.\d{4}|\d{4}-\d\d-\d\d))?/iu',$text,$order)) {
                $number=trim($order[1]," \t«»\".!?,;");
                $request['production_order_date']=isset($order[2])?self::date($order[2]):null;
                $request['production_order_number']=preg_match('/^[\pL\d][\pL\d_-]{0,21}$/uD',$number)
                    && preg_match_all('/№|\bномер\b/iu',$text)===1
                    && (!isset($order[2]) || $request['production_order_date']!==null)?$number:null;
                if (isset($order[2])) { $periodText=str_replace($order[0],' ',$periodText); }
                if (!isset($order[2]) && preg_match('/'.preg_quote($order[0],'/').'\s+от\b/iu',$text)) {
                    $request['production_order_number']=null;
                }
            } elseif (preg_match('/\bпо\s+(?:производственному\s+)?заказу\s+(?!на\s+производство\b)/iu',$text)
                || preg_match('/№|\bномер\b/iu',$text)) { $request['production_order_number']=null; }
        }
        if (preg_match('/\b(?:топ(?:\s*[-–]?\s*(\d{1,3}))?|рейтинг|крупнейш\p{L}*)\b/iu',$text,$ranking)) {
            $party=$request['domain']==='sales'?'покупател':'поставщик';
            $products=preg_match('/\b(?:товар\p{L}*|номенклатур\p{L}*)\b/iu',$text)===1;
            $parties=preg_match('/\b'.$party.'\p{L}*\b/iu',$text)===1;
            $request['rank_limit']=isset($ranking[1])?(int)$ranking[1]:5;
            $request['rank_supported']=((in_array($request['domain'],['sales','purchases'],true) && $parties && !$products)
                || ($request['domain']==='sales' && $products && !$parties))
                && preg_match('/\b(?:марж\p{L}*|количеств\p{L}*|оплат\p{L}*|штук)\b/iu',$text)!==1;
            if ($request['rank_supported']) { $request['detail']=$products?'products':'parties'; }
        }
        if (in_array($request['domain'],['customer_orders','supplier_orders'],true)) {
            foreach (['shipment'=>'отгрузки','receipt'=>'поступления','payment'=>'оплаты','closure'=>'закрытия'] as $basis=>$word) {
                if (preg_match('/\bпо\s+(?:(?:планов\p{L}*\s+)?дат[еаыу]|сроку)\s+'.$word.'\b/iu',$text)) {
                    $request['order_date_basis']=$basis;
                    break;
                }
            }
            if (preg_match('/\b(?:планов\p{L}*\s+срок\p{L}*|по\s+плановым\s+датам|сроки\s+(?:отгрузки|поступления|оплаты))\b/iu',$text)) {
                $request['show_order_dates']=true;
            }
        }
        if ($request['domain']==='documents' || str_ends_with($request['domain'],'_orders')) {
            $request['page_requested']=preg_match('/следующ\p{L}*\s+страниц/iu',$text)===1;
            if ($request['page_requested']) {
                $request['offsets'] = $request['next_offsets'] ?? [];
            } else {
                $request['offsets'] = [];
            }
            if (preg_match('/непровед[её]н|не\s+провед[её]н/iu',$text)) { $request['posted']=false; }
            elseif (preg_match('/провед[её]н/iu',$text)) { $request['posted']=true; }
            if (preg_match('/количество\s+документов|сколько\s+документов/iu',$text)) { $request['metric']='document_count'; }
            if (preg_match('/сумм\p{L}*\s+документов|итог\p{L}*\s+по\s+документам/iu',$text)) { $request['metric']='document_amount'; }
            if (preg_match('/(?:все\s+документы|полн\p{L}*\s+выгрузк|весь\s+реестр)/iu',$text)) { $request['all_documents']=true; }
            if (preg_match('/(?:в\s+разрезе|(?:с\s+группировкой|сгруппируй)\s+по)\s+организаци/iu',$text)) { $request['detail']='organizations'; }
            if (preg_match('/(?:в\s+разрезе|(?:с\s+группировкой|сгруппируй)\s+по)\s+контрагент/iu',$text)) { $request['detail']='parties'; }
            if (preg_match('/(?:в\s+разрезе|(?:с\s+группировкой|сгруппируй)\s+по)\s+договор/iu',$text)) { $request['detail']='contracts'; }
        }
        $currentText = preg_split('/[,.]?\s*(?:сравн[иь][^\s]*\s+(?:(?:его|их)\s+)?с\s+|по\s+сравнению\s+с\s+)/iu',$periodText,2);
        if (count($currentText)===1 && preg_match('/^\s*сравн(?:и|ите|ить)\s+/iu',$periodText)) {
            $candidate=preg_split('/\s+с\s+/iu',$periodText,2);
            if (isset($candidate[1]) && self::period($candidate[0],$today)!==null && self::period($candidate[1],$today)!==null) {
                $currentText=$candidate;
            }
        }
        $period = self::period($currentText[0],$today);
        $hasComparison = isset($currentText[1]) || (bool)preg_match('/\bсравн\p{L}*\b|год к году/iu',$text);
        if ($period!==null) {
            $request['period'] = $period;
            $request['previous'] = null;
            unset($request['snapshot_now'],$request['snapshot_stamp']);
            $request['as_of'] = preg_match('/\bна\s+(?:начало|конец|сегодня|вчера|\d)/iu',$text)===1;
            if ($request['as_of'] && preg_match('/\bна\s+начало\b/iu',$text)) {
                $request['period'] = [$period[0],$period[0]];
                $request['opening'] = true;
            } else { unset($request['opening']); }
        } elseif (self::openPeriod($currentText[0])) {
            $request['period']=null;
            $request['period_needs_bounds']=true;
            $request['as_of']=false;
            $request['previous']=null;
            unset($request['opening'],$request['snapshot_now'],$request['snapshot_stamp'],$request['compare_requested']);
        }
        if ($period!==null) { unset($request['period_needs_bounds']); }
        if ($hasComparison) {
            $reference = $currentText[1] ?? $text;
            $request['previous'] = self::period($reference,$today);
            if ($request['period']!==null) {
                if (preg_match('/аналогичн|тем\s+же\s+(?:месяцем|кварталом|периодом)|год к году/iu',$reference)) {
                    $request['previous'] = self::priorYear($request['period']);
                } elseif (preg_match('/(?:прошл|предыдущ)\p{L}*\s+месяц/iu',$reference) &&
                    $request['previous']===$request['period']) {
                    $anchor = new \DateTimeImmutable($request['period'][0]);
                    $request['previous'] = self::range($anchor->modify('first day of previous month'),$anchor->modify('last day of previous month'));
                }
            }
            $request['compare_requested'] = true;
        } elseif ($period!==null || $patch===null) {
            unset($request['compare_requested']);
        }
        if (preg_match('/по\s+(?:документ\p{L}*|регистратора\p{L}*)|документальн\p{L}*\s+детализац/iu',$text)) { $request['detail']='documents'; }
        if (preg_match('/по\s+документам\s+расч[её]тов|по\s+расч[её]тным\s+документам/iu',$text)) { $request['detail']='settlement_documents'; }
        if (preg_match('/по\s+договорам|по\s+контрактам/iu',$text)) { $request['detail']='contracts'; }
        if (preg_match('/(?:по\s+организациям|в\s+разрезе\s+организаций)/iu',$text)) { $request['detail']='organizations'; }
        if (preg_match('/по\s+(?:контрагентам|покупателям|поставщикам)/iu',$text)) { $request['detail']='parties'; }
        if (preg_match('/по\s+проектам/iu',$text)) { $request['detail']='projects'; }
        foreach (['warehouses'=>'складам','products'=>'(?:товарам|номенклатуре)','departments'=>'подразделениям',
            'deals'=>'сделкам','days'=>'(?:дням|месяцам|неделям)'] as $detail=>$phrase) {
            if (preg_match('/\bпо\s+'.$phrase.'\b/iu',$text)) { $request['detail']=$detail; }
        }
        if (($request['rank_supported'] ?? false) && $request['detail']===null) { $request['detail']='parties'; }
        if (str_ends_with($request['domain'],'_orders') && preg_match('/остат\p{L}*|невыполн\p{L}*|неисполн\p{L}*|открыт\p{L}*/iu',$text)) {
            $request['detail']='balance';
        }
        if (in_array($request['domain'],['customer_orders','supplier_orders'],true)
            && preg_match('/оборот\p{L}*|движени\p{L}*|исполнени\p{L}*/iu',$text)
            && !preg_match('/остаток\s+исполнени/iu',$text)) { $request['detail']='movement'; }
        if ($request['domain']==='production_orders' && preg_match('/оборот\pL*|движени\pL*|приход\s+и\s+расход/iu',$text)) {
            $request['detail']='movement';
        }
        if ($request['domain']==='cash' && preg_match('/в\s+разрезе\s+(?:касс|счетов)|по\s+(?:(?:банковским|расч[её]тным)\s+)?(?:кассам|счетам)/iu',$text)) {
            $request['detail']='cash_accounts';
        }
        if (preg_match('/\b(?:только\s+)?(?:просроченн\p{L}*|дебитор\p{L}*|кредитор\p{L}*|задолженност\p{L}*|долг)\b/iu',$text) &&
            $request['domain']==='settlements') { $request['metric']='debt'; }
        if (preg_match('/(?:начальн|входящ)\p{L}*\s+сальдо|сальдо на начало/iu',$text)) { $request['metric']='opening'; }
        if (preg_match('/(?:конечн|исходящ)\p{L}*\s+сальдо|сальдо на конец/iu',$text)) { $request['metric']='closing'; }
        if (preg_match('/оборот\p{L}*|приход и расход/iu',$text)) { $request['metric']='turnover'; }
        if ($request['domain']==='stock' && preg_match('/движени\p{L}*|оборот\p{L}*|приход и расход/iu',$text)) { $request['metric']='turnover'; }
        if ($request['domain']==='cash_flow' && preg_match('/чист\p{L}*\s+(?:денежн\p{L}*\s+)?поток/iu',$text)) { $request['metric']='net_cash'; }
        if (preg_match('/без\s+скидок/iu',$text)) { $request['metric']='undiscounted'; }
        if ($request['domain']==='sales' && preg_match('/\bбез\s+ндс\b|за\s+вычетом\s+ндс/iu',$text)) {
            $request['metric']='net_sales';
            $request['include_gross_sales']=preg_match('/\bс\s+ндс\b/iu',$text)===1;
        }
        if (preg_match('/только\s+(?:количество|объ[её]м)|сколько\s+штук/iu',$text)) { $request['metric']='quantity'; }
        $format=self::formatPreference($text);
        if ($format!==null) { $request['excel']=$format; }
        if (preg_match('/\b(один|одну|\d{1,3})\s+(?:заказ|документ|строк|запис)/iu',$text,$m)) {
            $request['limit'] = ctype_digit($m[1]) ? max(1,(int)$m[1]) : 1;
        }

        $stop = '(?=\s+(?:за\s+|с\s+\d|на\s+(?:начало|конец|\d|сегодня|вчера)|с\s+детализац|по\s+(?:(?:планов\p{L}*\s+)?(?:дат[еаыу]|сроку)|документам|договорам|складу|товару|номенклатуре|проекту|подразделению|поставщику|покупателю|договору|контракту)\b|(?:по\s+)?(?:контрагент\p{L}*|организаци\p{L}*)\s|сравн\p{L}*\s|с\s+НДС|в\s+рубл|и\s+выгруз|выгруз)|[,;.!?]\s|[.!?]?$)';
        $scopeText=$closure===null?$text:str_replace($closure['clause'],' ',$text);
        if ($shift!==null) { $scopeText=str_replace($shift['clause'],' ',$scopeText); }
        if ($trade!==null) { $scopeText=str_replace($trade['clause'],' ',$scopeText); }
        $scopeText=self::withoutFormatSuffix($scopeText);
        foreach (self::scopeMentions($scopeText,false) as $key=>$names) {
            if (($request['scopes'][$key]??null)!==$names[0]) { unset($request['resolved'][$key]); }
            $request['scopes'][$key]=$names[0];
        }
        if (isset($request['scopes']['organizations']) || isset($request['scopes']['counterparties'])) { unset($request['scopes']['party']); }
        if ($request['domain']==='settlements' && !isset($request['scopes']['organizations']) && !isset($request['scopes']['counterparties']) &&
            preg_match('/\bпо\s+((?:ООО|АО|ПАО|ИП)\s+'.self::NAME.')'.$stop.'/iu',$text,$m)) {
            $request['scopes']['party'] = self::name($m[1]);
        }
        if ($request['domain']==='sales' && $request['scopes']===[] &&
            preg_match('/\bпродаж[иу]\s+('.self::NAME.')\s+за\s+/iu',$text,$m) &&
            !preg_match('/^(?:с|без|по|только|в|затем)\s/iu',$m[1])) {
            $request['scopes']['organizations'] = self::name(preg_replace('/\s+(?:без\s+ндс|за\s+вычетом\s+ндс)$/iu','',$m[1]) ?? $m[1]);
        }
        foreach (['organizations'=>'организаци','counterparties'=>'контраген','contracts'=>'договор','warehouses'=>'склад',
            'projects'=>'проект','products'=>'товар','departments'=>'подразделени'] as $key=>$stem) {
            if (preg_match('/без\s+(?:отбора\s+по\s+)?'.$stem.'\p{L}*/iu',$text)) { unset($request['scopes'][$key]); }
        }
        if ($request['domain']==='cash_flow') {
            if ($direction!==null) { $request['cash_direction']=$direction; }
            if (isset($request['scopes']['projects'])) {
                if ($direction!==null) { $request['project_payments']=$direction==='outgoing'; }
                elseif (self::projectPaymentIntent($text)) { $request['project_payments']=true; }
            }
        }
        if ($request['domain']==='purchases' && ($kind=self::projectKind($text))!==null) {
            $request['scopes']['product_kinds']=$kind;
        }
        if ($request['domain']==='purchases' && isset($request['scopes']['projects'])
            && ($view=self::projectPurchaseView($text))!==null) { $request['project_purchase_view']=$view; }
        return $request;
    }

    private static function name(string $value): string
    {
        $value=trim($value);
        if (preg_match('/^(?:«(.+)»|"(.+)")$/uD',$value,$quoted,PREG_UNMATCHED_AS_NULL)) {
            return mb_substr(trim($quoted[1]??$quoted[2]),0,100);
        }
        return mb_substr(trim(preg_replace('/^[\s«»"]+|[\s«»".!?]+$/u','',$value) ?? ''),0,100);
    }

    private static function domain(string $text): ?string
    {
        return match (true) {
            (bool)preg_match('/\b(?:(?:директорск|управленческ)\pL*\s+сводк\pL*|сводк\pL*\s+для\s+руководител\pL*)\b/u',$text) => 'management_summary',
            (bool)preg_match('/взаиморасч[её]т|сальдо\s+по|задолженност|дебитор|кредитор|расч[её]ты\s+с\s+(?:контрагент|поставщик|покупател)/u',$text)
                && !preg_match('/^(?:покажи\s+)?только\s+/u',$text) => 'settlements',
            (bool)preg_match('/заказ\p{L}*\s+покупател|покупательск\p{L}*\s+заказ/u',$text) => 'customer_orders',
            (bool)preg_match('/заказ\p{L}*\s+поставщик|заказ\p{L}*\s+на\s+закупк/u',$text) => 'supplier_orders',
            (bool)preg_match('/производственн\p{L}*\s+заказ|заказ\p{L}*\s+на\s+производство/u',$text) => 'production_orders',
            (bool)preg_match('/сколько\s+зарезервировано|остат\pL*\s+резерв|резерв\pL*\s+(?:товар|на\s+склад|по\s+склад|по\s+товар)/u',$text) => 'stock_reserve',
            (bool)preg_match('/расхожден/u',$text) && (bool)preg_match('/свободн\p{L}*\s+остат/u',$text) => 'stock_discrepancy',
            (bool)preg_match('/свободн\p{L}*\s+остат/u',$text) => 'free_stock',
            (bool)preg_match('/(?:остат|движени|оборот)\p{L}*\s+(?:товар|на\s+склад)|складск\p{L}*\s+(?:остат|оборот|движени)|запас\p{L}*\s+на\s+склад/u',$text) => 'stock',
            (bool)preg_match('/движени\p{L}*\s+(?:денег|денежн)|денежн\p{L}*\s+поток|чист\p{L}*\s+поток|\bддс\b|(?:поступлени|платеж)\p{L}*\s+(?:денег|денежн)/u',$text) => 'cash_flow',
            preg_match('/\bпроект\pL*\b/u',$text)===1 && self::projectPurpose($text)==='payments' => 'cash_flow',
            (bool)preg_match('/остат\p{L}*\s+(?:денег|денежн)|сколько\s+денег|сальдо\s+денежн|деньг\p{L}*\s+по\s+(?:кассам|счетам)/u',$text) => 'cash',
            (bool)preg_match('/продаж\p{L}*|выручк\p{L}*|реализаци\p{L}*/u',$text) => 'sales',
            preg_match('/\bпроект\pL*\b/u',$text)===1 && self::projectPurchaseView($text)!==null => 'purchases',
            self::projectKind($text)!==null && self::projectPurpose($text)==='material_purchases' => 'purchases',
            (bool)preg_match('/закуп(?:к\p{L}*|ок)|поступлени\p{L}*\s+товар/u',$text) => 'purchases',
            default => null,
        };
    }

    public static function period(string $text,\DateTimeImmutable $today): ?array
    {
        $year = (int)$today->format('Y');
        $datePattern = '(\d{4}-\d{2}-\d{2}|\d{2}\.\d{2}\.\d{4})';
        if (preg_match('/'.$datePattern.'\s*(?:по|до|\.\.|[–—-])\s*'.$datePattern.'/u',$text,$m)) {
            $start = self::date($m[1]); $end = self::date($m[2]);
            return $start!==null && $end!==null && $start<=$end ? [$start,$end] : null;
        }
        if (self::openPeriod($text)) { return null; }
        if (preg_match('/'.$datePattern.'/u',$text,$m)) {
            $d = self::date($m[1]);
            return $d===null ? null : [$d,$d];
        }
        if (preg_match('/\b(20\d{2})\s*(?:[–—-]|по)\s*(20\d{2})(?:\s*г(?:од\pL*)?\.?)?\b/iu',$text,$years)) {
            if ($years[1]>$years[2] || (int)$years[2]>$year) { return null; }
            return [$years[1].'-01-01',(int)$years[2]===$year?$today->format('Y-m-d'):$years[2].'-12-31'];
        }
        foreach (self::MONTHS as $n=>$month) {
            if (!preg_match('/(?<!\p{L})'.$month.'(?!\p{L})\s*(?:(20\d\d)|((?:прошл|предыдущ)\p{L}*\s+год\p{L}*))?/iu',$text,$m)) { continue; }
            $y = isset($m[1]) && $m[1]!=='' ? (int)$m[1] : $year-(isset($m[2])?1:0);
            $first = new \DateTimeImmutable(sprintf('%04d-%02d-01',$y,$n+1));
            $date = $today->format('Y-m')===$first->format('Y-m') ? $today : $first->modify('last day of this month');
            if (preg_match('/\b(\d{1,2})\s*(?:[–—-]|по)\s*(\d{1,2})\s+'.$month.'/iu',$text,$days)) {
                $a = self::date(sprintf('%04d-%02d-%02d',$y,$n+1,(int)$days[1]));
                $b = self::date(sprintf('%04d-%02d-%02d',$y,$n+1,(int)$days[2]));
                return $a!==null && $b!==null && $a<=$b ? [$a,$b] : null;
            }
            return self::range($first,$date);
        }
        if (preg_match('/(?<!\p{N})(20\d{2})\s*(?:год\p{L}*|г\.?)(?!\p{L})/iu',$text,$m)
            || preg_match('/\bза\s+(20\d{2})\b/u',$text,$m)) {
            return [$m[1].'-01-01',$m[1].'-12-31'];
        }
        if (preg_match('/\b([1-4])(?:-й|-ый)?\s+квартал\s*(20\d{2})?/iu',$text,$m)) {
            $first = new \DateTimeImmutable(sprintf('%04d-%02d-01',(int)($m[2]??$year),((int)$m[1]-1)*3+1));
            return self::range($first,$first->modify('+3 months -1 day'));
        }
        if (preg_match('/(прошл|предыдущ|текущ|этот|этом|этого|эту|этой|нынешн)\p{L}*\s+(год|месяц|квартал|недел)\p{L}*/iu',$text,$m)) {
            $past = in_array(mb_strtolower($m[1]),['прошл','предыдущ'],true);
            $quarter = (int)(floor(((int)$today->format('n')-1)/3)*3+1);
            $modes = [
                'год'=>[new \DateTimeImmutable("$year-01-01"),'1 year'],
                'квартал'=>[new \DateTimeImmutable(sprintf('%04d-%02d-01',$year,$quarter)),'3 months'],
                'месяц'=>[$today->modify('first day of this month'),'1 month'],
                'недел'=>[$today->modify('monday this week'),'1 week'],
            ];
            [$first,$duration] = $modes[mb_strtolower($m[2])];
            return $past ? self::range($first->modify('-'.$duration),$first->modify('-1 day')) : self::range($first,$today);
        }
        if (preg_match('/\b(сегодня|вчера)\b/iu',$text,$m)) {
            $day = mb_strtolower($m[1])==='вчера' ? $today->modify('-1 day') : $today;
            return self::range($day,$day);
        }
        return null;
    }

    private static function date(string $value): ?string
    {
        $format = str_contains($value,'.') ? 'd.m.Y' : 'Y-m-d';
        $date = \DateTimeImmutable::createFromFormat('!'.$format,$value);
        return $date && $date->format($format)===$value ? $date->format('Y-m-d') : null;
    }

    private static function range(\DateTimeImmutable $a,\DateTimeImmutable $b): array
    {
        return [$a->format('Y-m-d'),$b->format('Y-m-d')];
    }

    private static function priorYear(array $period): array
    {
        $dates = [];
        foreach ($period as $value) {
            $date = new \DateTimeImmutable($value);
            $start = $date->modify('first day of this month')->modify('-1 year');
            $dates[] = $start->setDate((int)$start->format('Y'),(int)$start->format('n'),
                min((int)$start->format('t'),(int)$date->format('d')))->format('Y-m-d');
        }
        return $dates;
    }
}

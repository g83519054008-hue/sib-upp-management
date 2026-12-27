<?php
declare(strict_types=1);
namespace Sib\Management;

/** Existing verified UPP calculations only, with explicit typed invocation.
 * No FunctionPlan, ReportRequest::parse, TemplateRegistry or routing by natural language.
 */
final class McpUppVerified
{
    public function __construct(private OData $odata) {}
    public static function definitions():array
    {
        $s=['type'=>'string'];$date=$s+['description'=>'YYYY-MM-DD'];$b=['type'=>'boolean'];
        $obj=static fn(array $p,array $r)=>['type'=>'object','properties'=>$p,'required'=>$r,'additionalProperties'=>false];
        $period=['from'=>$date,'to'=>$date];$common=['organization'=>$s]+$period+['excel'=>$b];
        $req=['organization','from','to'];
        return [
            'upp_management_summary'=>['Сверенная управленческая директорская сводка УПП, не бухгалтерская. previous только по явной просьбе сравнить периоды.', $obj($common+['previous'=>$obj($period,['from','to'])],$req)],
            'upp_project_purchases'=>['Сверенные закупки УПП по проекту и организации. view=materials только материалы, groups все закупки по категориям, kinds по видам, products по позициям, total итого. Не расход материалов.', $obj($common+['project'=>$s,'view'=>['type'=>'string','enum'=>['materials','groups','kinds','products','total','construction']]], [...$req,'project','view'])],
            'upp_cash_articles'=>['Сверенная управленческая расшифровка ДДС по статьям. direction=incoming поступления, outgoing платежи. Без отбора проекта.', $obj($common+['direction'=>['type'=>'string','enum'=>['incoming','outgoing']]], [...$req,'direction'])],
        ];
    }
    public function execute(string $name,array $a,callable $guard):array
    {
        $interval=static function($a):array {
            if(!McpQuery::day($a['from'])||!McpQuery::day($a['to'])||$a['from']>$a['to']) throw new \InvalidArgumentException('Нужен корректный период from/to YYYY-MM-DD.');
            return [$a['from'],$a['to']];
        };
        $domain=match($name){'upp_management_summary'=>'management_summary','upp_project_purchases'=>'purchases','upp_cash_articles'=>'cash_flow'};
        // Explicit parameters, no request interpretation or derived mandatory scopes.
        $request=['domain'=>$domain,'period'=>$interval($a),'previous'=>isset($a['previous'])?$interval($a['previous']):null,
            'scopes'=>['organizations'=>$a['organization']],'detail'=>null,'metric'=>null,'excel'=>true,'as_of'=>false,'limit'=>null];
        if($domain==='purchases'){
            $request['scopes']['projects']=$a['project'];
            if($a['view']!=='total'){
                $request['detail']='products';
                if($a['view']!=='products')$request['project_purchase_view']=$a['view'];
            }
        }
        if($domain==='cash_flow'){$request['detail']='cash_articles';$request['cash_direction']=$a['direction'];}
        $odata=clone $this->odata;$tools=new Tools($odata,true);
        $r=$domain==='management_summary'?(new ManagementSummary($odata,$tools))->answer($request,$guard):(new ManagedReport($odata,$tools))->answer($request);
        $ok=($r['context_kind']??'report')==='report'&&!$tools->noDataAfterFailure();
        return ['status'=>$ok?'ok':'method_unavailable','report'=>Report::publicText($r['text']??''),'attachment'=>$ok?($r['attachment']??null):null,'excel'=>!empty($a['excel'])];
    }
}

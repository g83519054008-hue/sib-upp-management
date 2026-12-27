<?php
declare(strict_types=1);
use Sib\Management\CapabilityGate;
require __DIR__.'/../module/ooosib.management/lib/CapabilityGate.php';

$map=json_decode(file_get_contents(__DIR__.'/../config/upp13.capabilities.json'),true,64,JSON_THROW_ON_ERROR);
$profile=json_decode(file_get_contents(__DIR__.'/../config/upp13.sources.json'),true,64,JSON_THROW_ON_ERROR);
$sources=$profile['sources']+$profile['virtual_sources'];
if (count($map['blocks'])!==17 || !in_array('regulated_accounting',array_column($map['blocks'],'id'),true)) {
    throw new RuntimeException('Scope inventory must cover 17 blocks including regulated accounting');
}
foreach ($map['blocks'] as $entry) {
    foreach ($entry['scenarios'] ?? [] as $scenario) {
        foreach ($scenario['aliases'] as $alias) {
            $fields=array_merge($scenario['fields'] ?? [],$scenario['fields_by_source'][$alias] ?? []);
            if (!isset($sources[$alias]) || array_diff($fields,array_keys($sources[$alias]['fields']))!==[]) {
                throw new RuntimeException('Capability schema differs from the profile for '.$alias);
            }
        }
    }
}
$cases=[
    'payment_calendar'=>['Покажи платёжный календарь на месяц','Где кассовый разрыв?','Есть ожидаемые платежи?','Расшифруй просрочку по срокам','Возраст задолженности по покупателям'],
    'manufacturing'=>['План-факт выпуска за ноябрь','Загрузка производства за квартал','Покажи выпуск продукции','Какие нормы расхода материалов?','Доля брака за месяц'],
    'project_performance'=>['Покажи КС-2 за этот год','Исполнение этапа проекта','Сметы по проекту Маяк','Авансы по объекту','Акты выполненных работ за ноябрь'],
    'profit'=>['Покажи прибыль','Нужна маржинальность','Покажи себестоимость РАУЗ','Сравни рентабельность','Сколько незавершённого производства?'],
    'balance'=>['Покажи управленческий баланс','Чистый оборотный капитал','Коэффициент ликвидности','Активы и обязательства','Остатки займов на конец месяца'],
    'budgets'=>['Покажи БДР','Исполнение бюджета за ноябрь','Лимиты бюджета','Отклонения бюджета','План-факт бюджета'],
    'assets'=>['Покажи основные средства','Амортизация за месяц','Капвложения за год','Остаточная стоимость парка','Ввод в эксплуатацию'],
    'labor'=>['ФОТ за этот год','Численность персонала','Покажи трудозатраты','Размер зарплат','Табели рабочих'],
    'kpi'=>['Посчитай DSO','Посчитай DPO','Оборачиваемость запасов','Покажи KPI'],
    'tax'=>['НДС к уплате','Налоги к уплате','Сальдо по налогам','Декларация НДС','Начисленные налоги'],
];
$count=0;
foreach ($cases as $id=>$inputs) {
    foreach ($inputs as $text) {
        if (CapabilityGate::match($text)!==$id || CapabilityGate::answer($id)['attachment']!==null) {
            throw new RuntimeException('Deferred capability gate: '.$id.' test '.($count+1));
        }
        $count++;
    }
}
echo "PASS 17 inventory blocks and $count explicit P1/P2 capability checks\n";

<?php
// Пример прежней конфигурации PHP. Предпочтителен неисполняемый файл .env, описанный в README.
// Если используется этот формат, размещайте файл только в /etc/sib-upp-management/config.php (0640, root:bitrix).
// Не храните секреты в репозитории. Источники отключены до проверки на фактической базе 1С.
$profile = ['sources' => [], 'virtual_sources' => []];
// После проверки бухгалтерской методики и прав чтения разместите профиль вне корня сайта:
// $profile = json_decode(file_get_contents('/etc/sib-upp-management/upp13.sources.json'), true, 512, JSON_THROW_ON_ERROR);
return [
    'enabled' => false,
    'allowed_users' => [], // Положительные целочисленные ID Битрикса; по умолчанию доступ запрещён.
    'context' => ['clarification'=>300,'report'=>300],
    'ai' => [
        'base_url' => 'https://ai.example.invalid/v1', // Уточните фактический префикс API провайдера.
        'api_key' => '',
        'model' => '', // Точный ID модели AI_STAR с поддержкой tool_calls.
        'allow_data_to_ai' => false, // Разрешение отправлять запрос, ограниченные аналитические строки и агрегаты настроенному провайдеру.
        'max_rounds' => 24,
    ],
    'odata' => [
        'base_url' => 'https://1c.example.invalid/upp/odata/standard.odata',
        'allow_internal_http' => false, // HTTP без шифрования — только в доверенной изолированной сети по явному решению.
        'username' => '',
        'password' => '',
        'max_rows' => 1000,
        'analytics_max_rows' => 50000,
        'sources' => $profile['sources'],
        'virtual_sources' => $profile['virtual_sources'],
    ],
];

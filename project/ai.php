<?php
declare(strict_types=1);

/**
 * ИИ-помощник поверх бесплатного OpenAI-совместимого API (точка входа — Groq
 * или Cerebras): ключ хранится только в приватном секрете на сервере, браузер
 * его никогда не видит, а запрос уходит внешним провайдеру только по явному
 * действию оператора. Выключенный помощник не меняет существующие потоки:
 * DaData-сверка, склонения Morphos и все остальные кнопки работают как раньше.
 *
 * Первая задача помощника — проверка кандидата сверки руководителей по ИНН:
 * модель определяет пол по ФИО, склоняет ФИО и должность и собирает вежливое
 * обращение, а сервер сравнивает результат с локально посчитанными формами
 * карточки и показывает расхождения. Применение — только по кнопке оператора.
 *
 * Бесплатные лимиты провайдеров (на момент добавления): Groq — 1 000
 * запросов/день у больших моделей и 14 400 у llama-3.1-8b-instant, Cerebras —
 * 14 400 запросов/день и 1 млн токенов/день. Лимиты меняются провайдерами;
 * журнал запросов (ai-requests.json) показывает фактический расход.
 *
 * Для тестов и отладки без ключа и сети есть стаб: DOCGEN_AI_STUB=1 заставляет
 * клиент отвечать локально построенным JSON той же формы (по образцу
 * DOCGEN_WEBINARS_TELEGRAM_STUB у вебинаров).
 */

/** Пресеты провайдеров: baseUrl и модели бесплатной витрины. */
function docgenAiProviders(): array
{
    return [
        'groq' => [
            'label' => 'Groq — бесплатно, очень быстро',
            'baseUrl' => 'https://api.groq.com/openai/v1',
            'models' => ['llama-3.3-70b-versatile', 'qwen/qwen3-32b', 'openai/gpt-oss-120b', 'llama-3.1-8b-instant'],
        ],
        'cerebras' => [
            'label' => 'Cerebras — бесплатно, большой дневной лимит',
            'baseUrl' => 'https://api.cerebras.ai/v1',
            'models' => ['gpt-oss-120b', 'llama3.1-8b'],
        ],
        'custom' => [
            'label' => 'Свой OpenAI-совместимый API',
            'baseUrl' => '',
            'models' => [],
        ],
    ];
}

function docgenAiStubMode(): bool
{
    return (string) getenv('DOCGEN_AI_STUB') === '1';
}

/**
 * Настройки без секрета. enabled по умолчанию false: помощник не должен
 * появиться в работе сам, пока оператор не задал ключ и не включил его.
 */
function docgenAiSettings(): array
{
    $stored = docgenReadJson(DOCGEN_AI_SETTINGS_FILE, []);
    $provider = (string) ($stored['provider'] ?? 'groq');
    $providers = docgenAiProviders();
    if (!isset($providers[$provider])) {
        $provider = 'groq';
    }
    $baseUrl = trim((string) ($stored['baseUrl'] ?? ''));
    if ($baseUrl === '') {
        $baseUrl = (string) $providers[$provider]['baseUrl'];
    }
    $model = trim((string) ($stored['model'] ?? ''));
    if ($model === '') {
        $model = (string) ($providers[$provider]['models'][0] ?? '');
    }
    return [
        'enabled' => !empty($stored['enabled']),
        'provider' => $provider,
        'baseUrl' => $baseUrl,
        'model' => $model,
    ];
}

function docgenAiApiKey(): string
{
    $secret = docgenReadJson(DOCGEN_AI_SECRET_FILE, []);
    return trim((string) ($secret['apiKey'] ?? ''));
}

/** Публичная картина для настроек: ключ только маской, провайдеры — целиком. */
function docgenAiPublicPayload(): array
{
    $settings = docgenAiSettings();
    $keyConfigured = docgenAiApiKey() !== '';
    return [
        'ok' => true,
        'enabled' => $settings['enabled'],
        'provider' => $settings['provider'],
        'providers' => docgenAiProviders(),
        'baseUrl' => $settings['baseUrl'],
        'model' => $settings['model'],
        'keyConfigured' => $keyConfigured,
        'keyMask' => $keyConfigured ? '••••••••' : '',
        'stub' => docgenAiStubMode(),
    ];
}

/**
 * Нормализует и сохраняет настройки + ключ. Используется и обработчиком
 * формы, и тестами. Пустой ключ оставляет прежний; $clearKey сбрасывает.
 */
function docgenAiWriteSettings(array $settings, string $apiKey, bool $clearKey): array
{
    $providers = docgenAiProviders();
    $provider = trim((string) ($settings['provider'] ?? 'groq'));
    if (!isset($providers[$provider])) {
        throw new InvalidArgumentException('Выберите провайдера ИИ из списка.');
    }
    $baseUrl = trim((string) ($settings['baseUrl'] ?? ''));
    if ($baseUrl === '') {
        $baseUrl = (string) $providers[$provider]['baseUrl'];
    }
    if ($baseUrl === '' || preg_match('#^https://[^\\s/]+#i', $baseUrl) !== 1 || preg_match('/[\\r\\n\\x00-\\x1F\\x7F]/', $baseUrl) === 1) {
        throw new InvalidArgumentException('Укажите HTTPS-адрес API провайдера.');
    }
    $model = trim((string) ($settings['model'] ?? ''));
    if ($model === '' || strlen($model) > 160 || preg_match('/[\\r\\n\\x00-\\x1F\\x7F]/', $model) === 1) {
        throw new InvalidArgumentException('Укажите модель провайдера.');
    }
    $apiKey = trim($apiKey);
    if (strlen($apiKey) > 4096 || preg_match('/[\\r\\n\\x00-\\x1F\\x7F]/', $apiKey) === 1) {
        throw new InvalidArgumentException('Проверьте API-ключ: он пустой либо содержит недопустимые символы.');
    }
    $clean = [
        'enabled' => !empty($settings['enabled']),
        'provider' => $provider,
        'baseUrl' => rtrim($baseUrl, '/'),
        'model' => $model,
    ];
    docgenWriteJson(DOCGEN_AI_SETTINGS_FILE, $clean);
    if ($clearKey) {
        docgenWriteJson(DOCGEN_AI_SECRET_FILE, ['apiKey' => '']);
    } elseif ($apiKey !== '') {
        docgenWriteJson(DOCGEN_AI_SECRET_FILE, ['apiKey' => $apiKey]);
    }
    return $clean;
}

/** POST ?action=save_ai_settings — форма настроек помощника. */
function docgenAiSaveSettingsAction(): never
{
    try {
        $clean = docgenAiWriteSettings([
            'enabled' => !empty($_POST['enabled']),
            'provider' => (string) ($_POST['provider'] ?? ''),
            'baseUrl' => (string) ($_POST['base_url'] ?? ''),
            'model' => (string) ($_POST['model'] ?? ''),
        ], (string) ($_POST['api_key'] ?? ''), !empty($_POST['clear_api_key']));
    } catch (InvalidArgumentException $e) {
        sendJson(['ok' => false, 'error' => $e->getMessage()], 422);
    }
    sendJson(docgenAiPublicPayload());
}

/** Журнал запросов: провайдер, модель, задача, итог и время. Без содержимого. */
function docgenAiLog(string $task, string $status, string $detail = ''): void
{
    try {
        $settings = docgenAiSettings();
        $log = docgenReadJson(DOCGEN_AI_LOG_FILE, []);
        if (!is_array($log)) {
            $log = [];
        }
        $log[] = [
            'at' => date(DATE_ATOM),
            'task' => substr($task, 0, 60),
            'status' => substr($status, 0, 40),
            'provider' => $settings['provider'],
            'model' => $settings['model'],
            'stub' => docgenAiStubMode(),
            'detail' => mb_substr(trim($detail), 0, 200, 'UTF-8'),
        ];
        docgenWriteJson(DOCGEN_AI_LOG_FILE, array_values(array_slice($log, -200)));
    } catch (Throwable $ignored) {
        // Журнал не должен ломать саму просьбу к ИИ.
    }
}

/**
 * Один запрос chat/completions. Возвращает текст ответа модели.
 * В стаб-режиме сеть и ключ не нужны, но включённость проверяет вызывающий.
 */
function docgenAiChat(array $messages, array $options = []): array
{
    $task = (string) ($options['task'] ?? 'chat');
    $settings = docgenAiSettings();
    $started = microtime(true);
    try {
        if (docgenAiStubMode()) {
            $content = docgenAiStubContent($messages, $options);
            docgenAiLog($task, 'ok', 'stub');
            return ['content' => $content, 'model' => 'stub', 'provider' => $settings['provider'], 'stub' => true, 'seconds' => round(microtime(true) - $started, 2)];
        }
        $apiKey = docgenAiApiKey();
        if ($apiKey === '') {
            throw new RuntimeException('ИИ не настроен: сохраните API-ключ провайдера в настройках помощника.');
        }
        $baseUrl = rtrim((string) $settings['baseUrl'], '/');
        if (preg_match('#^https://#i', $baseUrl) !== 1 || (string) $settings['model'] === '') {
            throw new RuntimeException('ИИ не настроен: проверьте адрес API и модель в настройках помощника.');
        }
        $payload = [
            'model' => $settings['model'],
            'messages' => array_values($messages),
            'temperature' => (float) ($options['temperature'] ?? 0.2),
            'max_tokens' => (int) ($options['maxTokens'] ?? 900),
        ];
        $response = docgenAiHttpPost(
            $baseUrl . '/chat/completions',
            (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ['Authorization: Bearer ' . $apiKey, 'Content-Type: application/json', 'Accept: application/json'],
            (int) ($options['timeout'] ?? 30)
        );
        $decoded = json_decode($response['body'], true);
        $content = '';
        if (is_array($decoded)) {
            $choice = $decoded['choices'][0]['message']['content'] ?? null;
            if (is_string($choice)) {
                $content = $choice;
            } elseif (is_array($choice)) {
                foreach ($choice as $part) {
                    if (is_array($part) && isset($part['text'])) {
                        $content .= (string) $part['text'];
                    }
                }
            }
        }
        if ($response['code'] < 200 || $response['code'] >= 300 || trim($content) === '') {
            $message = '';
            if (is_array($decoded)) {
                $error = $decoded['error']['message'] ?? $decoded['error'] ?? '';
                $message = is_string($error) ? trim($error) : '';
            }
            if ($message === '') {
                $message = 'Провайдер ИИ ответил HTTP ' . $response['code'] . ($response['code'] === 429 ? ' (дневной или минутный лимит исчерпан).' : '.');
            }
            throw new RuntimeException(mb_substr(preg_replace('/[\\r\\n\\x00-\\x1F\\x7F]+/', ' ', $message) ?? $message, 0, 300, 'UTF-8'));
        }
        docgenAiLog($task, 'ok');
        return ['content' => $content, 'model' => (string) $settings['model'], 'provider' => $settings['provider'], 'stub' => false, 'seconds' => round(microtime(true) - $started, 2)];
    } catch (Throwable $e) {
        docgenAiLog($task, 'error', $e->getMessage());
        throw $e instanceof RuntimeException ? $e : new RuntimeException('Не удалось выполнить запрос к ИИ.', 0, $e);
    }
}

/** POST-запрос провайдеру: curl, если есть, иначе поток (как у вебинаров). */
function docgenAiHttpPost(string $url, string $body, array $headers, int $timeout): array
{
    if (function_exists('curl_init')) {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ]);
        $raw = curl_exec($curl);
        $code = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        unset($curl);
        if (!is_string($raw) || $raw === '') {
            throw new RuntimeException('Нет связи с провайдером ИИ: ' . ($error !== '' ? $error : 'пустой ответ.'));
        }
        return ['body' => $raw, 'code' => $code];
    }
    $context = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => implode("\r\n", $headers),
        'content' => $body,
        'timeout' => $timeout,
        'ignore_errors' => true,
        'follow_location' => 0,
    ]]);
    $raw = @file_get_contents($url, false, $context);
    if ($raw === false) {
        throw new RuntimeException('Нет связи с провайдером ИИ.');
    }
    $code = 0;
    foreach (http_get_last_response_headers() ?: [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $match) === 1) {
            $code = (int) $match[1];
        }
    }
    return ['body' => $raw, 'code' => $code];
}

/** POST ?action=ai_test — короткий запрос «жив ли провайдер». */
function docgenAiTestAction(): never
{
    try {
        if (!docgenAiSettings()['enabled']) {
            throw new RuntimeException('ИИ выключен: включите помощника и сохраните настройки.');
        }
        $result = docgenAiChat([
            ['role' => 'system', 'content' => 'Ответь одним словом.'],
            ['role' => 'user', 'content' => 'Ты на связи?'],
        ], ['task' => 'test', 'maxTokens' => 16, 'temperature' => 0]);
        sendJson([
            'ok' => true,
            'answer' => mb_substr(trim(preg_replace('/\\s+/u', ' ', $result['content']) ?? $result['content']), 0, 120, 'UTF-8'),
            'model' => $result['model'],
            'provider' => $result['provider'],
            'stub' => $result['stub'],
            'seconds' => $result['seconds'],
        ]);
    } catch (Throwable $e) {
        sendJson(['ok' => false, 'error' => $e->getMessage()], 503);
    }
}

/**
 * Проверка кандидата сверки по ИНН: пол, склонения, обращение.
 * Вход — ФИО и должность (обычно из DaData) плюс локально посчитанные формы
 * карточки; выход валидируется и сравнивается с локальными значениями.
 */
function docgenAiAnalyzeManager(array $input): array
{
    $settings = docgenAiSettings();
    if (!$settings['enabled']) {
        throw new RuntimeException('ИИ выключен: включите помощника в настройках, чтобы проверять склонения.');
    }
    $fullName = trim((string) ($input['fullName'] ?? ''));
    if ($fullName === '' || mb_strlen($fullName, 'UTF-8') > 200) {
        throw new InvalidArgumentException('Укажите ФИО руководителя для проверки.');
    }
    $jobTitle = trim((string) ($input['jobTitle'] ?? ''));
    $local = [
        'gender' => trim((string) ($input['localGender'] ?? '')),
        'nameDative' => trim((string) ($input['localNameDative'] ?? '')),
        'salutation' => trim((string) ($input['localSalutation'] ?? '')),
        'jobTitleDative' => trim((string) ($input['localJobTitleDative'] ?? '')),
    ];
    $messages = [
        ['role' => 'system', 'content' =>
            'Ты проверяешь русские ФИО и должности руководителей организаций перед деловым письмом. '
            . 'Верни только JSON без пояснений, markdown и текста вокруг по схеме: '
            . '{"gender":"male|female|unknown","salutationWord":"Уважаемый","greeting":"Уважаемый Иван Петрович!",'
            . '"nameCases":{"nominative":"","genitive":"","dative":"","accusative":"","instrumental":"","prepositional":""},'
            . '"jobTitleDative":"","notes":[""]}. '
            . 'Пол определи по отчеству и имени. ФИО просклоняй полностью, сохраняя исходные слова. '
            . 'Обращение — вежливая форма с именем и отчеством в именительном падеже (с «!» в greeting). '
            . 'Должность в дательном падеже дай как обращение («директору», «заместителю директора»); если должности нет — пустую строку. '
            . 'Не выдумывай данные, которых нет во входе.'],
        ['role' => 'user', 'content' => (string) json_encode([
            'fullName' => $fullName,
            'jobTitle' => $jobTitle,
            'local' => $local,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)],
    ];
    $result = docgenAiChat($messages, ['task' => 'manager_check', 'maxTokens' => 900]);
    $analysis = docgenAiParseManagerAnalysis($result['content'], $fullName, $jobTitle);
    $analysis['mismatches'] = docgenAiManagerMismatches($local, $analysis);
    return [
        'ok' => true,
        'analysis' => $analysis,
        'model' => $result['model'],
        'provider' => $result['provider'],
        'stub' => ($result['stub'] ?? false),
    ];
}

/** Разбирает ответ модели и приводит его к одной форме, отсекая лишнее. */
function docgenAiParseManagerAnalysis(string $content, string $fullName = '', string $jobTitle = ''): array
{
    $text = trim($content);
    $text = preg_replace('/^```(?:json)?\\s*/i', '', $text) ?? $text;
    $text = preg_replace('/\\s*```$/', '', $text) ?? $text;
    $start = strpos($text, '{');
    $end = strrpos($text, '}');
    if ($start === false || $end === false || $end < $start) {
        throw new RuntimeException('ИИ вернул ответ не по формату. Попробуйте ещё раз.');
    }
    $data = json_decode(substr($text, $start, $end - $start + 1), true);
    if (!is_array($data)) {
        throw new RuntimeException('ИИ вернул ответ не по формату. Попробуйте ещё раз.');
    }
    $genderRaw = mb_strtolower(trim((string) ($data['gender'] ?? '')), 'UTF-8');
    $gender = match (true) {
        in_array($genderRaw, ['male', 'm', 'мужской'], true) => 'male',
        in_array($genderRaw, ['female', 'f', 'женский'], true) => 'female',
        default => 'unknown',
    };
    $rawCases = is_array($data['nameCases'] ?? null) ? $data['nameCases'] : [];
    $cases = [];
    foreach (['nominative', 'genitive', 'dative', 'accusative', 'instrumental', 'prepositional'] as $case) {
        $cases[$case] = mb_substr(trim((string) ($rawCases[$case] ?? '')), 0, 300, 'UTF-8');
    }
    if ($cases['nominative'] === '') {
        $cases['nominative'] = trim($fullName);
    }
    if ($cases['dative'] === '') {
        throw new RuntimeException('ИИ не вернул дательный падеж ФИО. Попробуйте ещё раз.');
    }
    $salutationWord = trim((string) ($data['salutationWord'] ?? ''));
    if ($salutationWord === '') {
        $salutationWord = $gender === 'female' ? 'Уважаемая' : ($gender === 'male' ? 'Уважаемый' : '');
    }
    $greeting = trim((string) ($data['greeting'] ?? ''));
    if ($greeting === '' && $salutationWord !== '') {
        $parts = preg_split('/\\s+/u', trim($fullName), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $given = implode(' ', array_slice($parts, 1));
        $greeting = trim($salutationWord . ' ' . $given) . '!';
    }
    $notes = [];
    foreach ((array) ($data['notes'] ?? []) as $note) {
        if (is_string($note) && trim($note) !== '') {
            $notes[] = mb_substr(trim($note), 0, 300, 'UTF-8');
        }
        if (count($notes) >= 5) {
            break;
        }
    }
    return [
        'gender' => $gender,
        'salutationWord' => $salutationWord,
        'greeting' => $greeting,
        'nameCases' => $cases,
        'jobTitleDative' => mb_substr(trim((string) ($data['jobTitleDative'] ?? '')), 0, 300, 'UTF-8'),
        'notes' => $notes,
    ];
}

/** Сравнение в духе DaData-сверки: регистр, ё и пунктуация не считаются различием. */
function docgenAiCompareKey(string $value): string
{
    if (function_exists('docgenManagerCompareKey')) {
        return docgenManagerCompareKey($value);
    }
    $value = mb_strtolower(trim($value), 'UTF-8');
    $value = str_replace('ё', 'е', $value);
    $value = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $value) ?? $value;
    return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
}

/** Расхождения локальных форм карточки с проверкой ИИ — для подсветки в интерфейсе. */
function docgenAiManagerMismatches(array $local, array $analysis): array
{
    $mismatches = [];
    $genderLabels = ['male' => 'мужской', 'female' => 'женский', 'unknown' => 'не определён'];
    $localGender = (string) ($local['gender'] ?? '');
    if (in_array($localGender, ['male', 'female'], true) && ($analysis['gender'] ?? 'unknown') !== 'unknown' && $localGender !== $analysis['gender']) {
        $mismatches[] = [
            'field' => 'gender',
            'label' => 'Пол',
            'local' => $genderLabels[$localGender],
            'suggested' => $genderLabels[(string) $analysis['gender']],
        ];
    }
    $comparisons = [
        'nameDative' => ['ФИО в дательном падеже', (string) ($local['nameDative'] ?? ''), (string) ($analysis['nameCases']['dative'] ?? '')],
        'jobTitleDative' => ['Должность в дательном падеже', (string) ($local['jobTitleDative'] ?? ''), (string) ($analysis['jobTitleDative'] ?? '')],
    ];
    foreach ($comparisons as $field => [$label, $localValue, $suggestedValue]) {
        if ($localValue !== '' && $suggestedValue !== '' && docgenAiCompareKey($localValue) !== docgenAiCompareKey($suggestedValue)) {
            $mismatches[] = ['field' => $field, 'label' => $label, 'local' => $localValue, 'suggested' => $suggestedValue];
        }
    }
    $expectedSalutation = trim((string) ($analysis['salutationWord'] ?? ''));
    $localSalutation = trim((string) ($local['salutation'] ?? ''));
    if ($localSalutation !== '' && $expectedSalutation !== '' && docgenAiCompareKey($localSalutation) !== docgenAiCompareKey($expectedSalutation)) {
        $mismatches[] = [
            'field' => 'salutation',
            'label' => 'Обращение',
            'local' => $localSalutation,
            'suggested' => $expectedSalutation . ',',
        ];
    }
    return $mismatches;
}

/** POST ?action=ai_manager_check — проверка ФИО/должности кандидата из сверки. */
function docgenAiManagerCheckAction(): never
{
    try {
        $result = docgenAiAnalyzeManager([
            'fullName' => (string) ($_POST['full_name'] ?? ''),
            'jobTitle' => (string) ($_POST['job_title'] ?? ''),
            'localGender' => (string) ($_POST['local_gender'] ?? ''),
            'localNameDative' => (string) ($_POST['local_name_dative'] ?? ''),
            'localSalutation' => (string) ($_POST['local_salutation'] ?? ''),
            'localJobTitleDative' => (string) ($_POST['local_job_title_dative'] ?? ''),
        ]);
        sendJson($result);
    } catch (InvalidArgumentException $e) {
        sendJson(['ok' => false, 'error' => $e->getMessage()], 422);
    } catch (Throwable $e) {
        sendJson(['ok' => false, 'error' => $e->getMessage()], 503);
    }
}

/**
 * Стаб-ответы без сети. Для проверки руководителя повторяет входные локальные
 * формы, а пол и обращение определяет простым правилом по отчеству — этого
 * достаточно, чтобы прогнать интерфейс и сравнение расхождений в тестах.
 */
function docgenAiStubContent(array $messages, array $options = []): string
{
    $task = (string) ($options['task'] ?? 'chat');
    if ($task === 'test') {
        return 'готово';
    }
    if ($task === 'manager_check') {
        $userText = '';
        foreach ($messages as $message) {
            if (($message['role'] ?? '') === 'user') {
                $userText = (string) ($message['content'] ?? '');
            }
        }
        $start = strpos($userText, '{');
        $end = strrpos($userText, '}');
        $input = [];
        if ($start !== false && $end !== false && $end >= $start) {
            $decoded = json_decode(substr($userText, $start, $end - $start + 1), true);
            $input = is_array($decoded) ? $decoded : [];
        }
        $fullName = trim((string) ($input['fullName'] ?? ''));
        $jobTitle = trim((string) ($input['jobTitle'] ?? ''));
        $local = is_array($input['local'] ?? null) ? $input['local'] : [];
        $parts = preg_split('/\s+/u', mb_strtolower($fullName), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $gender = 'unknown';
        if (count($parts) >= 3) {
            $patronymic = (string) end($parts);
            if (preg_match('/(ич|ович|евич)$/u', $patronymic) === 1) {
                $gender = 'male';
            } elseif (preg_match('/(на|вна|ична)$/u', $patronymic) === 1) {
                $gender = 'female';
            }
        }
        $salutationWord = $gender === 'female' ? 'Уважаемая' : ($gender === 'male' ? 'Уважаемый' : '');
        $nameParts = preg_split('/\s+/u', $fullName, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $given = implode(' ', array_slice($nameParts, 1));
        $dative = trim((string) ($local['nameDative'] ?? '')) !== '' ? (string) $local['nameDative'] : $fullName;
        return (string) json_encode([
            'gender' => $gender,
            'salutationWord' => $salutationWord,
            'greeting' => trim($salutationWord . ' ' . $given) . '!',
            'nameCases' => [
                'nominative' => $fullName,
                'genitive' => $fullName,
                'dative' => $dative,
                'accusative' => $fullName,
                'instrumental' => $fullName,
                'prepositional' => $fullName,
            ],
            'jobTitleDative' => trim((string) ($local['jobTitleDative'] ?? '')) !== '' ? (string) $local['jobTitleDative'] : $jobTitle,
            'notes' => [],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    return 'ИИ-стаб включён (DOCGEN_AI_STUB=1).';
}

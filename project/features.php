<?php
/** Local test-application features: private storage, templates, PDF queue, SMTP and login. */

define('DOCGEN_STORAGE_DIR', rtrim((string) (getenv('DOCGEN_STORAGE_DIR') ?: (dirname(__DIR__) . '/storage')), DIRECTORY_SEPARATOR));
define('RECORD_EDITS_FILE', DOCGEN_STORAGE_DIR . '/record_edits.json');
define('DOWNLOADS_DIR', DOCGEN_STORAGE_DIR . '/downloads');
define('DOCGEN_TEMPLATES_DIR', DOCGEN_STORAGE_DIR . '/templates');
define('DOCGEN_QUEUE_DIR', DOCGEN_STORAGE_DIR . '/queue');
define('DOCGEN_SETTINGS_DIR', DOCGEN_STORAGE_DIR . '/config');
define('DOCGEN_SECRETS_DIR', DOCGEN_STORAGE_DIR . '/secrets');
define('DOCGEN_SMTP_SETTINGS_FILE', DOCGEN_SETTINGS_DIR . '/smtp.json');
define('DOCGEN_SMTP_SECRET_FILE', DOCGEN_SECRETS_DIR . '/smtp-secret.json');
define('DOCGEN_SMTP_ACCOUNTS_FILE', DOCGEN_SETTINGS_DIR . '/smtp-accounts.json');
define('DOCGEN_SMTP_ACCOUNT_SECRETS_FILE', DOCGEN_SECRETS_DIR . '/smtp-account-secrets.json');
define('DOCGEN_SMTP_MAX_ACCOUNTS', 20);
define('DOCGEN_LETTER_TEMPLATE_FILE', DOCGEN_SETTINGS_DIR . '/letter-template.json');
define('DOCGEN_MAILING_SETTINGS_FILE', DOCGEN_SETTINGS_DIR . '/mailing.json');
define('DOCGEN_BATCH_DIR', DOCGEN_STORAGE_DIR . '/batches');
define('DOCGEN_CRON_LOCK_FILE', DOCGEN_STORAGE_DIR . '/mailer-cron.lock');
define('DOCGEN_CRON_STATE_FILE', DOCGEN_STORAGE_DIR . '/mailer-cron-state.json');
define('DOCGEN_CRON_ACCOUNT_DIR', DOCGEN_STORAGE_DIR . '/mailer-accounts');
define('DOCGEN_DADATA_SECRET_FILE', DOCGEN_SECRETS_DIR . '/dadata-api-key.json');
define('DOCGEN_AI_SETTINGS_FILE', DOCGEN_SETTINGS_DIR . '/ai.json');
define('DOCGEN_AI_SECRET_FILE', DOCGEN_SECRETS_DIR . '/ai-api-key.json');
define('DOCGEN_AI_LOG_FILE', DOCGEN_STORAGE_DIR . '/ai-requests.json');
define('DOCGEN_MANAGER_CHECKS_FILE', DOCGEN_STORAGE_DIR . '/manager_checks.json');
define('DOCGEN_TABLE_DATA_FILE', DOCGEN_STORAGE_DIR . '/table_data.json');
define('DOCGEN_EXCEL_IMPORT_DIR', DOCGEN_STORAGE_DIR . '/excel-imports');
define('DOCGEN_BACKUP_DIR', DOCGEN_STORAGE_DIR . '/backups');
define('DOCGEN_BACKUP_IMPORT_DIR', DOCGEN_STORAGE_DIR . '/backup-imports');
define('DOCGEN_PROGRESS_DIR', DOCGEN_STORAGE_DIR . '/progress');
define('DOCGEN_DATA_OVERRIDE_FILE', DOCGEN_STORAGE_DIR . '/records.json');
define('DOCGEN_DEMO_OVERRIDES_FILE', DOCGEN_STORAGE_DIR . '/demo_overrides.json');
// index.php объявляет эти константы для страницы. cron_send.php подключает
// только этот файл, поэтому те же значения определяются здесь с защитой от
// повторного объявления — иначе генерация рассылок в cron упадёт.
defined('DATA_FILE') || define('DATA_FILE', __DIR__ . '/data/records.json');
defined('DEMO_OVERRIDES_FILE') || define('DEMO_OVERRIDES_FILE', __DIR__ . '/data/demo_overrides.json');
defined('SAMPLE_TEMPLATE') || define('SAMPLE_TEMPLATE', __DIR__ . '/samples/letter_example.docx');
defined('DOWNLOAD_TTL_SECONDS') || define('DOWNLOAD_TTL_SECONDS', 86400);
defined('MAX_TEMPLATE_BYTES') || define('MAX_TEMPLATE_BYTES', 20_000_000);
defined('MAX_ROWS_PER_RUN') || define('MAX_ROWS_PER_RUN', 300);
define('DOCGEN_DADATA_API_URL', 'https://suggestions.dadata.ru/suggestions/api/4_1/rs/findById/party');
define('DOCGEN_DADATA_BATCH_SIZE', 20);
define('DOCGEN_TEMPLATE_INDEX', DOCGEN_TEMPLATES_DIR . '/index.json');
define('DOCGEN_TEMPLATE_LETTERS_FILE', DOCGEN_TEMPLATES_DIR . '/letters.json');
define('DOCGEN_DOWNLOAD_TTL_SECONDS', 86400);
define('DOCGEN_MAX_HTML_TEMPLATE_BYTES', 1_000_000);
// Only the interactive "Check SMTP" probe is time-boxed. Actual mail delivery
// keeps PHPMailer's normal timeout, so a slow server can still accept a letter.
define('DOCGEN_SMTP_CONNECT_TIMEOUT_SECONDS', 8);
// Вся проверка обязана уложиться в бюджет браузера (30 с), иначе модалка
// покажет таймаут вместо журнала. Бюджет делится: PHPMailer получает
// DOCGEN_SMTP_CONNECT_TIMEOUT_SECONDS, остальное — сетевые шаги и порты.
define('DOCGEN_SMTP_PROBE_BUDGET_SECONDS', 22.0);

function docgenEnsureDir(string $directory, int $mode = 0700): void
{
    if (!is_dir($directory)) {
        // Host mounts (PHP-wasm) can report mkdir()=false for a directory they
        // just created, and keep the failed stat cached. Re-check after the
        // cache is cleared instead of treating mkdir()'s return as the truth.
        @mkdir($directory, $mode, true);
        clearstatcache(true, $directory);
        if (!is_dir($directory)) {
            throw new RuntimeException('Не удалось создать приватную папку хранения: ' . $directory);
        }
    }
    @chmod($directory, $mode);
}

function docgenReadJson(string $path, array $fallback = []): array
{
    if (!is_file($path)) {
        return $fallback;
    }
    $raw = file_get_contents($path);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($data) ? $data : $fallback;
}

function docgenWriteJson(string $path, array $payload): void
{
    docgenEnsureDir(dirname($path));
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_string($json)) {
        throw new RuntimeException('Не удалось сериализовать данные приложения.');
    }
    $tmp = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
    if (file_put_contents($tmp, $json . PHP_EOL, LOCK_EX) === false) {
        @unlink($tmp);
        throw new RuntimeException('Не удалось записать приватные данные приложения.');
    }
    @chmod($tmp, 0600);
    if (!rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('Не удалось завершить сохранение приватных данных.');
    }
    @chmod($path, 0600);
}

function docgenEsc(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function safeFilename(string $value): string
{
    $value = preg_replace('/[\\\\\\/\\:\\*\\?\"<>\\|\\x00-\\x1F]+/u', ' ', $value) ?? '';
    $value = preg_replace('/\\s+/u', ' ', trim($value)) ?? trim($value);
    $value = trim($value, ' .-_');
    if ($value === '') {
        $value = 'Документ';
    }
    return mb_substr($value, 0, 110, 'UTF-8');
}

function docgenAuthHash(): string
{
    return trim((string) getenv('DOCGEN_ADMIN_PASSWORD_HASH'));
}

function docgenCsrfToken(): string
{
    // docgenBoot() closes the session before any network I/O. The page still
    // needs the token for its forms, so keep it in memory for this request.
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return '';
    }
    if (!isset($_SESSION['docgen_csrf']) || !is_string($_SESSION['docgen_csrf'])) {
        $_SESSION['docgen_csrf'] = bin2hex(random_bytes(32));
    }
    $cached = $_SESSION['docgen_csrf'];
    return $cached;
}

function docgenVerifyCsrf(): void
{
    $provided = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['csrf_token'] ?? '');
    $expected = docgenCsrfToken();
    if ($expected === '' || $provided === '' || !hash_equals($expected, $provided)) {
        sendJson(['ok' => false, 'error' => 'Сеанс проверки формы истёк. Обновите страницу и повторите действие.'], 403);
    }
}

function docgenRenderLogin(string $error = '', string $return = ''): never
{
    $token = docgenCsrfToken();
    http_response_code($error === '' ? 200 : 401);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $safeError = $error !== '' ? '<div class="error">' . docgenEsc($error) . '</div>' : '';
    echo '<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Вход — Формирование документов</title><style>*{box-sizing:border-box}body{margin:0;min-height:100vh;display:grid;place-items:center;background:#f2f5f9;color:#16283c;font:15px/1.5 system-ui,"Segoe UI",sans-serif}.box{width:min(420px,calc(100% - 28px));background:white;border:1px solid #dde5ee;border-radius:14px;padding:26px;box-shadow:0 12px 35px #16283c18}h1{font-size:20px;margin:0 0 8px;color:#123c61}.muted{color:#5b6b7f;font-size:13px;margin-bottom:18px}label{display:block;font-size:13px;font-weight:650;margin-bottom:6px}input{width:100%;height:42px;padding:8px 10px;border:1px solid #cbd7e3;border-radius:8px;font:inherit}button{width:100%;margin-top:14px;padding:10px;border:0;border-radius:8px;background:#0e4f8a;color:white;font:inherit;font-weight:700;cursor:pointer}.error{padding:9px 11px;margin:0 0 13px;background:#fdecea;color:#9f2e28;border-radius:7px;font-size:13px}</style></head><body><main class="box"><h1>Формирование документов</h1><div class="muted">Войдите, чтобы открыть тестовое приложение.</div>' . $safeError . '<form method="post" action="?action=login"><input type="hidden" name="csrf_token" value="' . docgenEsc($token) . '"><input type="hidden" name="return" value="' . docgenEsc($return) . '"><label for="password">Пароль администратора</label><input id="password" type="password" name="password" autocomplete="current-password" required autofocus><button type="submit">Войти</button></form></main></body></html>';
    exit;
}

function docgenBoot(string $action): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        $https = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off');
        $sessionDir = DOCGEN_STORAGE_DIR . '/sessions';
        docgenEnsureDir($sessionDir, 0700);
        session_save_path($sessionDir);
        session_name('DOCGENSESSID');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $https,
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
        session_start();
    }
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: same-origin');
    header('Cache-Control: no-store');

    $hash = docgenAuthHash();
    $authRequired = $hash !== '';
    if ($action === 'login') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            docgenRenderLogin('', (string) ($_GET['return'] ?? ''));
        }
        docgenVerifyCsrf();
        $password = (string) ($_POST['password'] ?? '');
        if ($authRequired && password_verify($password, $hash)) {
            session_regenerate_id(true);
            $_SESSION['docgen_authenticated'] = true;
            $_SESSION['docgen_csrf'] = bin2hex(random_bytes(32));
            // Возврат только на известные страницы приложения: открытый redirect недопустим.
            $target = (string) ($_POST['return'] ?? '');
            header('Location: ' . ($target === 'webinar.php' || $target === 'queue.php' ? $target : './'), true, 303);
            exit;
        }
        docgenRenderLogin('Неверный пароль. Попробуйте ещё раз.', (string) ($_POST['return'] ?? ''));
    }
    if ($action === 'logout') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            sendJson(['ok' => false, 'error' => 'Для выхода используйте POST.'], 405);
        }
        docgenVerifyCsrf();
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'] ?? '', (bool) $params['secure'], (bool) $params['httponly']);
        }
        session_destroy();
        header('Location: ./', true, 303);
        exit;
    }
    $authenticated = !$authRequired || !empty($_SESSION['docgen_authenticated']);
    if (!$authenticated) {
        // Пустое действие — это HTML-страница, которую можно показать формой входа:
        // главная (?), менеджер очереди и генератор вебинаров (webinar.php?).
        if ($action === '' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
            // Первый аргумент — текст ошибки, второй — адрес возврата после
            // входа. Раньше сюда попадал return, и страница отдавалась с 401.
            docgenRenderLogin('', (string) ($_GET['return'] ?? ''));
        }
        sendJson(['ok' => false, 'error' => 'Требуется вход администратора. Обновите страницу и войдите.'], 401);
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        docgenVerifyCsrf();
    }
    docgenEnsureDir(DOCGEN_STORAGE_DIR);
    // PHP keeps the session file locked until the request finishes. SMTP checks
    // and mail sending talk to a remote server, so without this the next click
    // (including "Save settings") waits for the whole network timeout. All
    // session data is already verified and loaded at this point; nothing below
    // needs to write to the session. Generate the token first: pages rendered
    // later in this request still need it after the session is closed.
    docgenCsrfToken();
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
}

function docgenUserTemplateIndex(): array
{
    $items = docgenReadJson(DOCGEN_TEMPLATE_INDEX, []);
    $result = [];
    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }
        $id = (string) ($item['id'] ?? '');
        $type = (string) ($item['type'] ?? '');
        $ext = $type === 'docx' ? 'docx' : ($type === 'html' ? 'html' : '');
        if (!preg_match('/^[a-f0-9]{32}$/', $id) || $ext === '') {
            continue;
        }
        $path = DOCGEN_TEMPLATES_DIR . '/' . $id . '.' . $ext;
        if (!is_file($path)) {
            continue;
        }
        $result[] = [
            'id' => $id,
            'name' => (string) ($item['name'] ?? ('Шаблон ' . $id)),
            'type' => $type,
            'createdAt' => (string) ($item['createdAt'] ?? ''),
            'updatedAt' => (string) ($item['updatedAt'] ?? ''),
            'path' => $path,
        ];
    }
    return $result;
}

function docgenTemplateList(): array
{
    $templates = [[
        'id' => 'sample-docx',
        'name' => 'Письмо-пример.docx',
        'type' => 'docx',
        'sample' => true,
    ]];
    $letters = docgenReadJson(DOCGEN_TEMPLATE_LETTERS_FILE, []);
    foreach (docgenUserTemplateIndex() as $template) {
        $own = isset($letters[$template['id']]) && is_array($letters[$template['id']]);
        $templates[] = [
            'id' => $template['id'],
            'name' => $template['name'],
            'type' => $template['type'],
            'sample' => false,
            'size' => (int) @filesize($template['path']),
            'createdAt' => $template['createdAt'],
            'updatedAt' => $template['updatedAt'],
            // The manager shows which templates already keep their own letter.
            'ownLetter' => $own,
            'hasHtmlDesign' => $own && trim((string) ($letters[$template['id']]['htmlPattern'] ?? '')) !== '',
        ];
    }
    return $templates;
}

function docgenResolveTemplate(): array
{
    if (isset($_FILES['template']) && is_array($_FILES['template']) && (int) ($_FILES['template']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $path = uploadedTemplatePath();
        if (!is_string($path)) {
            throw new RuntimeException('Не удалось прочитать загруженный DOCX.');
        }
        return [
            'id' => '__upload__',
            'name' => basename((string) ($_FILES['template']['name'] ?? 'Загруженный шаблон.docx')),
            'type' => 'docx',
            'path' => $path,
            'sample' => false,
        ];
    }
    $id = trim((string) ($_POST['template_id'] ?? ''));
    if ($id === '' && (string) ($_POST['use_sample'] ?? '') === '1') {
        $id = 'sample-docx';
    }
    if ($id === 'sample-docx') {
        // validateDocxPath() и SAMPLE_TEMPLATE объявлены в index.php. При прямом
        // require этого файла (cron, тесты) берём образец сами, не падая на
        // неопределённой функции.
        if (!function_exists('validateDocxPath')) {
            $samplePath = defined('SAMPLE_TEMPLATE') ? SAMPLE_TEMPLATE : __DIR__ . '/samples/letter_example.docx';
            if (!is_file($samplePath)) {
                throw new RuntimeException('Образец письма не найден.');
            }
            return ['id' => 'sample-docx', 'name' => 'Письмо-пример.docx', 'type' => 'docx', 'path' => $samplePath, 'sample' => true];
        }
        validateDocxPath(SAMPLE_TEMPLATE);
        return ['id' => $id, 'name' => 'Письмо-пример.docx', 'type' => 'docx', 'path' => SAMPLE_TEMPLATE, 'sample' => true];
    }
    foreach (docgenUserTemplateIndex() as $template) {
        if ($template['id'] !== $id) {
            continue;
        }
        if ($template['type'] === 'docx') {
            validateDocxPath($template['path']);
        } elseif (filesize($template['path']) > DOCGEN_MAX_HTML_TEMPLATE_BYTES) {
            throw new RuntimeException('HTML-шаблон превышает ограничение 1 МБ.');
        }
        $template['sample'] = false;
        if ($template['type'] === 'html') {
            $template['content'] = (string) file_get_contents($template['path']);
        }
        return $template;
    }
    throw new RuntimeException('Выбранный шаблон не найден. Обновите список шаблонов.');
}

function docgenScanHtmlVariables(string $html): array
{
    $variables = [];
    if (preg_match_all('/(?<!\{)\{([^{}:\n;]{1,120})\}(?!\})/u', $html, $matches)) {
        foreach ($matches[1] as $field) {
            $field = trim($field);
            if ($field !== '' && !isUuidLike($field)) {
                $variables[$field] = true;
            }
        }
    }
    $fields = array_keys($variables);
    return [
        'fields' => $fields,
        'syntax' => $fields ? 'filldocuments' : 'none',
        'syntaxLabel' => $fields ? 'HTML · коды {поле}' : 'Переменные не найдены',
    ];
}

function docgenScanTemplate(array $template): array
{
    $info = $template['type'] === 'docx'
        ? scanDocxVariables((string) $template['path'])
        : docgenScanHtmlVariables((string) ($template['content'] ?? file_get_contents((string) $template['path'])));
    $info['type'] = $template['type'];
    $info['templateName'] = $template['name'];
    $info['templateId'] = $template['id'];
    return $info;
}

/**
 * Отключённые переменные шаблона.
 *
 * Оператор может убрать код из документа: например, «{Полное наименование}»
 * в бланке не нужно — тогда код вырезается целиком, а не подставляется
 * пустым значением. Хранится по паре «шаблон + имя файла»: разовый DOCX
 * из очереди не имеет id библиотеки, но у него есть имя.
 */
function docgenTemplateExcludedFile(): string
{
    return DOCGEN_SETTINGS_DIR . '/template-excluded.json';
}

function docgenTemplateExclusionKey(?string $templateId, ?string $fileName = null): string
{
    $id = trim((string) $templateId);
    if ($id !== '' && $id !== '__upload__') {
        return 'id:' . $id;
    }
    $name = trim((string) $fileName);
    return $name !== '' ? 'file:' . mb_strtolower($name, 'UTF-8') : '';
}

/** @return list<string> имена отключённых переменных для шаблона */
function docgenTemplateExcluded(string $key): array
{
    if ($key === '') {
        return [];
    }
    $store = docgenReadJson(docgenTemplateExcludedFile(), []);
    $list = $store['templates'][$key] ?? [];
    if (!is_array($list)) {
        return [];
    }
    return array_values(array_unique(array_filter(array_map(
        static fn($name): string => trim((string) $name),
        $list
    ), static fn(string $name): bool => $name !== '')));
}

/** @param list<string> $names */
function docgenSaveTemplateExcluded(string $key, array $names): void
{
    if ($key === '') {
        return;
    }
    $store = docgenReadJson(docgenTemplateExcludedFile(), []);
    if (!is_array($store['templates'] ?? null)) {
        $store['templates'] = [];
    }
    $clean = array_values(array_unique(array_filter(array_map(
        static fn($name): string => trim((string) $name),
        $names
    ), static fn(string $name): bool => $name !== '')));
    if ($clean === []) {
        unset($store['templates'][$key]);
    } else {
        $store['templates'][$key] = $clean;
    }
    $store['updatedAt'] = date(DATE_ATOM);
    docgenWriteJson(docgenTemplateExcludedFile(), $store);
}

/** Отключённые переменные текущего шаблона: из запроса или из сохранённых настроек. */
function docgenExcludedFromRequest(array $template): array
{
    if (isset($_POST['excluded_fields'])) {
        $posted = trim((string) $_POST['excluded_fields']);
        $raw = json_decode($posted, true);
        if (!is_array($raw) && $posted !== '') {
            // Принимаем и список строкой через запятую: так проще из формы.
            $raw = array_map('trim', explode(',', $posted));
        }
        if (is_array($raw)) {
            return array_values(array_unique(array_filter(array_map(
                static fn($name): string => trim((string) $name),
                $raw
            ), static fn(string $name): bool => $name !== '')));
        }
    }
    $key = docgenTemplateExclusionKey((string) ($template['id'] ?? ''), (string) ($template['name'] ?? ''));
    return docgenTemplateExcluded($key);
}

/**
 * Вырезать коды отключённых переменных из текста (HTML-шаблоны).
 *
 * @param list<string> $excluded
 */
function docgenStripExcludedCodes(string $text, array $excluded): string
{
    foreach ($excluded as $name) {
        $text = str_replace(['${' . $name . '}', '{' . $name . '}'], '', $text);
    }
    return $text;
}

/**
 * Вырезать отключённые переменные из DOCX до подстановки значений.
 *
 * PHPWord заменил бы код пустой строкой, оставив абзац, пробелы и знаки
 * препинания вокруг. Здесь код удаляется вместе с осиротевшими знаками:
 * «(тел. {Телефон})» без телефона становится пустым, а не «(тел. )».
 * Шаблон при этом не меняется — правка идёт на копии в пакете.
 *
 * @param list<string> $excluded
 */
function docgenStripExcludedFromDocx(string $path, array $excluded): int
{
    if ($excluded === [] || !is_file($path)) {
        return 0;
    }
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        return 0;
    }
    $wordNs = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    $removed = 0;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $entry = $zip->getNameIndex($i);
        if (!is_string($entry) || !preg_match('#^word/(document|header\d+|footer\d+|footnotes|endnotes)\.xml$#', $entry)) {
            continue;
        }
        $xml = $zip->getFromName($entry);
        if (!is_string($xml) || $xml === '') {
            continue;
        }
        $updated = docgenStripExcludedXml($xml, $excluded, $wordNs, $removed);
        if ($updated !== null) {
            $zip->addFromString($entry, $updated);
        }
    }
    $zip->close();
    return $removed;
}

/**
 * Правка одной XML-части документа. Возвращает новый XML или null, когда
 * менять нечего. Код может быть разбит Word на несколько w:t, поэтому
 * работаем с текстом абзаца целиком и раскладываем результат обратно.
 *
 * @param list<string> $excluded
 */
function docgenStripExcludedXml(string $xml, array $excluded, string $wordNs, int &$removed): ?string
{
    $dom = new DOMDocument();
    $dom->preserveWhiteSpace = true;
    $dom->formatOutput = false;
    if (!@$dom->loadXML($xml, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR)) {
        return null;
    }
    $xpath = new DOMXPath($dom);
    $xpath->registerNamespace('w', $wordNs);
    $changed = false;
    // Word часто режет «{Полное наименование}» на несколько w:t. Тогда ни в
    // одном узле нет кода целиком, и построчная правка ничего не найдёт.
    // Поэтому сначала собираем текст абзаца, вырезаем код и раскладываем
    // результат обратно — в первый непустой прогон, остальные пустеют.
    foreach ($xpath->query('//w:p') as $paragraph) {
        $textNodes = [];
        foreach ($xpath->query('.//w:t', $paragraph) as $textNode) {
            $textNodes[] = $textNode;
        }
        if ($textNodes === []) {
            continue;
        }
        $joined = '';
        foreach ($textNodes as $textNode) {
            $joined .= $textNode->textContent;
        }
        $next = docgenStripExcludedCodes($joined, $excluded);
        if ($next === $joined) {
            continue;
        }
        $removed += 1;
        $changed = true;
        $textNodes[0]->nodeValue = $next;
        for ($index = 1; $index < count($textNodes); $index++) {
            $textNodes[$index]->nodeValue = '';
        }
        // xml:space="preserve" сохраняет значимые пробелы по краям абзаца.
        if (trim($next) === '' && $next !== '') {
            $textNodes[0]->setAttribute('xml:space', 'preserve');
        }
    }
    // Знаки препинания, оставшиеся без кода: «(тел. )» и «, ». Убираем их
    // только в абзацах, где реально что-то вырезали, чтобы не трогать текст.
    if ($changed) {
        docgenTidyLeftovers($xpath, $wordNs, $excluded);
    }
    if (!$changed) {
        return null;
    }
    return (string) $dom->saveXML();
}

/**
 * Убрать пустые скобки и висящие запятые, которые остались после вырезания.
 * Работает только с абзацами, где были отключённые коды.
 *
 * @param list<string> $excluded
 */
function docgenTidyLeftovers(DOMXPath $xpath, string $wordNs, array $excluded): void
{
    foreach ($xpath->query('//w:p') as $paragraph) {
        $textNodes = [];
        foreach ($xpath->query('.//w:t', $paragraph) as $textNode) {
            $textNodes[] = $textNode;
        }
        if ($textNodes === []) {
            continue;
        }
        $joined = '';
        foreach ($textNodes as $textNode) {
            $joined .= $textNode->textContent;
        }
        // Меняем только абзацы, где уже ничего не осталось от переменной.
        if ($joined === '' || !preg_match('/[()\[\]«»,;:]/u', $joined)) {
            continue;
        }
        $tidy = $joined;
        $tidy = (string) preg_replace('/\(\s*\)/u', '', $tidy);
        $tidy = (string) preg_replace('/\[\s*\]/u', '', $tidy);
        $tidy = (string) preg_replace('/«\s*»/u', '', $tidy);
        $tidy = (string) preg_replace('/[ \t]+([,;:])/u', '$1', $tidy);
        $tidy = (string) preg_replace('/([,;:])\s*(?=[,;:])/u', '', $tidy);
        // Знак препинания без кода остался в начале или в конце абзаца.
        $tidy = (string) preg_replace('/^[ \t]*[,;:][ \t]*/u', '', $tidy);
        $tidy = (string) preg_replace('/[ \t]*[,;:][ \t]*$/u', '', $tidy);
        $tidy = (string) preg_replace('/([.!?])[ \t]+[,;:]/u', '$1', $tidy);
        $tidy = (string) preg_replace('/[ \t]{2,}/u', ' ', $tidy);
        $tidy = trim($tidy);
        if ($tidy === $joined) {
            continue;
        }
        // Возврат текста в первый w:t, остальные пустеют: так сохраняется
        // оформление первого фрагмента и не появляются лишние разрывы.
        $textNodes[0]->nodeValue = $tidy;
        for ($index = 1; $index < count($textNodes); $index++) {
            $textNodes[$index]->nodeValue = '';
        }
    }
}

/**
 * Сохранить набор отключённых переменных для шаблона. Постоянный DOCX из
 * библиотеки запоминается между запусками; разовый файл — по имени.
 */
function docgenSaveTemplateExcluding(): never
{
    $templateId = trim((string) ($_POST['template_id'] ?? ''));
    $fileName = trim((string) ($_POST['template_name'] ?? ''));
    $key = docgenTemplateExclusionKey($templateId, $fileName);
    if ($key === '') {
        sendJson(['ok' => false, 'error' => 'Не удалось определить шаблон: откройте его ещё раз.'], 422);
    }
    $raw = json_decode((string) ($_POST['excluded_fields'] ?? '[]'), true);
    if (is_string($raw)) {
        $raw = array_map('trim', explode(',', $raw));
    }
    if (!is_array($raw)) {
        $raw = [];
    }
    $names = array_values(array_unique(array_filter(array_map(
        static fn($name): string => trim((string) $name),
        $raw
    ), static fn(string $name): bool => $name !== '')));
    if (count($names) > 200) {
        sendJson(['ok' => false, 'error' => 'Слишком много отключённых переменных.'], 422);
    }
    docgenSaveTemplateExcluded($key, $names);
    sendJson([
        'ok' => true,
        'key' => $key,
        'excluded' => docgenTemplateExcluded($key),
        'message' => $names === []
            ? 'Отключённых переменных нет: все коды подставляются.'
            : 'Отключено переменных: ' . count($names) . '. Их коды будут удалены из документа.',
    ]);
}

/** Данные для раздела 3: все переменные шаблона и отметки об отключении. */
function docgenTemplateVariablePayload(array $templateInfo, array $template): array
{
    $key = docgenTemplateExclusionKey((string) ($template['id'] ?? ''), (string) ($template['name'] ?? ''));
    $excluded = docgenTemplateExcluded($key);
    $fields = array_values((array) ($templateInfo['fields'] ?? []));
    $excluded = array_values(array_intersect($excluded, $fields));
    $result = [];
    foreach ($fields as $name) {
        $result[] = ['name' => (string) $name, 'excluded' => in_array((string) $name, $excluded, true)];
    }
    return [
        'key' => $key,
        'variables' => $result,
        'excluded' => $excluded,
        'templateName' => (string) ($template['name'] ?? ''),
    ];
}

function docgenSanitizeHtml(string $html): string
{
    // HTML templates are authored by the local operator. Strip executable content
    // and external fetches so conversions remain local and deterministic.
    $html = preg_replace('#<\s*(script|iframe|object|embed|form|applet)\b[^>]*>.*?<\s*/\s*\1\s*>#isu', '', $html) ?? $html;
    $html = preg_replace('#<\s*(script|iframe|object|embed|form|applet)\b[^>]*/?>#isu', '', $html) ?? $html;
    $html = preg_replace('/\s+on[a-z0-9_-]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/iu', '', $html) ?? $html;
    $html = preg_replace('/\s+(src|href|poster)\s*=\s*("|\')\s*(?:https?:|file:|data:|javascript:|\/\/)[^"\']*\2/iu', '', $html) ?? $html;
    $html = preg_replace('/@import\s+(?:url\()?[^;]+;?/iu', '', $html) ?? $html;
    $html = preg_replace('/url\(\s*("|\')?\s*(?:https?:|file:|data:|javascript:|\/\/)[^)]*\)/iu', 'none', $html) ?? $html;
    if (!preg_match('/<html\b/i', $html)) {
        $html = '<!doctype html><html lang="ru"><head><meta charset="utf-8"><title>Документ</title></head><body>' . $html . '</body></html>';
    } elseif (!preg_match('/<meta\s+charset=/i', $html)) {
        $html = preg_replace('/<head\b[^>]*>/i', '$0<meta charset="utf-8">', $html, 1) ?? $html;
    }
    return $html;
}

function docgenReplaceCodes(string $text, array $values, bool $htmlEscape = false): string
{
    foreach ($values as $name => $value) {
        $replacement = (string) $value;
        if ($htmlEscape) {
            $replacement = htmlspecialchars($replacement, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
        $text = str_replace('{' . $name . '}', $replacement, $text);
        $text = str_replace('${' . $name . '}', $replacement, $text);
    }
    return $text;
}

function docgenEmailAddresses(string $text): array
{
    if (!preg_match_all('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/iu', $text, $matches)) {
        return [];
    }
    $result = [];
    $seen = [];
    foreach ($matches[0] as $candidate) {
        $candidate = trim($candidate, ".,;:()[]{}<>\"' ");
        if ($candidate === '' || !filter_var($candidate, FILTER_VALIDATE_EMAIL)) {
            continue;
        }
        $key = mb_strtolower($candidate, 'UTF-8');
        if (!isset($seen[$key])) {
            $result[] = $candidate;
            $seen[$key] = true;
        }
    }
    return $result;
}

function docgenHasUnparsedEmailText(string $text): bool
{
    $pattern = '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/iu';
    preg_match_all($pattern, $text, $matches);
    $remaining = preg_replace($pattern, '', $text) ?? $text;
    $remaining = preg_replace('/[\s,;<>]+/u', '', $remaining) ?? $remaining;
    return trim($remaining) !== '';
}

function docgenSmtpDefaults(): array
{
    return [
        'host' => '',
        'port' => 587,
        'encryption' => 'tls',
        'username' => '',
        'fromEmail' => '',
        'fromName' => '',
        'replyTo' => '',
        'subjectTemplate' => 'Документ',
        'bodyTemplate' => "Добрый день.\n\nНаправляем документ во вложении.",
    ];
}

function docgenSmtpSettings(): array
{
    return array_merge(docgenSmtpDefaults(), docgenReadJson(DOCGEN_SMTP_SETTINGS_FILE, []));
}

function docgenSmtpSecret(): array
{
    return docgenReadJson(DOCGEN_SMTP_SECRET_FILE, []);
}

function docgenSmtpPublicPayload(): array
{
    $store = docgenSmtpAccountStore();
    $account = docgenSmtpAccount($store['defaultId']);
    $settings = $account;
    $publicAccounts = [];
    foreach ($store['accounts'] as $item) {
        $publicAccounts[] = docgenSmtpAccountPublic($item);
    }
    return [
        'ok' => true,
        'accounts' => $publicAccounts,
        'accountId' => $account['id'],
        'settings' => [
            'host' => (string) $settings['host'],
            'port' => (int) $settings['port'],
            'encryption' => (string) $settings['encryption'],
            'username' => (string) $settings['username'],
            'fromEmail' => (string) $settings['fromEmail'],
            'fromName' => (string) $settings['fromName'],
            'replyTo' => (string) $settings['replyTo'],
            'subjectTemplate' => (string) $settings['subjectTemplate'],
            'bodyTemplate' => (string) $settings['bodyTemplate'],
        ],
        'passwordConfigured' => docgenSmtpAccountSecret($account['id']) !== '',
        'passwordMask' => docgenSmtpAccountSecret($account['id']) !== '' ? '••••••••' : '',
    ];
}

/** All SMTP mailboxes. The legacy single settings file becomes the first account. */
function docgenSmtpAccountStore(): array
{
    $stored = docgenReadJson(DOCGEN_SMTP_ACCOUNTS_FILE, []);
    $raw = $stored['accounts'] ?? null;
    if (!is_array($raw) || $raw === []) {
        $raw = [array_merge(docgenSmtpSettings(), ['id' => 'default', 'label' => 'Основной'])];
    }
    $accounts = [];
    foreach ($raw as $item) {
        if (!is_array($item)) {
            continue;
        }
        $id = trim((string) ($item['id'] ?? ''));
        if ($id === '' || strlen($id) > 80 || preg_match('/^[A-Za-z0-9_-]+$/', $id) !== 1) {
            continue;
        }
        $label = trim((string) ($item['label'] ?? ''));
        $accounts[] = array_merge(docgenSmtpDefaults(), $item, [
            'id' => $id,
            'label' => $label !== '' ? mb_substr($label, 0, 100, 'UTF-8') : 'Ящик',
        ]);
    }
    if ($accounts === []) {
        $accounts = [array_merge(docgenSmtpDefaults(), ['id' => 'default', 'label' => 'Основной'])];
    }
    $defaultId = trim((string) ($stored['defaultId'] ?? ''));
    $ids = array_column($accounts, 'id');
    if (!in_array($defaultId, $ids, true)) {
        $defaultId = $accounts[0]['id'];
    }
    return ['accounts' => $accounts, 'defaultId' => $defaultId];
}

function docgenSmtpAccount(string $id): array
{
    $store = docgenSmtpAccountStore();
    foreach ($store['accounts'] as $account) {
        if ($account['id'] === $id) {
            return $account;
        }
    }
    return $store['accounts'][0];
}

function docgenSmtpAccountSecret(string $id): string
{
    $stored = docgenReadJson(DOCGEN_SMTP_ACCOUNT_SECRETS_FILE, []);
    $map = $stored['accounts'] ?? [];
    if (is_array($map) && array_key_exists($id, $map)) {
        return (string) $map[$id];
    }
    return $id === 'default' ? (string) (docgenSmtpSecret()['password'] ?? '') : '';
}

function docgenSmtpAccountPublic(array $account): array
{
    $public = [];
    foreach (array_keys(docgenSmtpDefaults()) as $key) {
        $public[$key] = $account[$key];
    }
    $public['id'] = $account['id'];
    $public['label'] = $account['label'];
    $public['passwordConfigured'] = docgenSmtpAccountSecret($account['id']) !== '';
    return $public;
}

function docgenSmtpWriteAccount(array $account, string $password, bool $clearPassword): array
{
    $store = docgenSmtpAccountStore();
    $found = false;
    foreach ($store['accounts'] as $index => $existing) {
        if ($existing['id'] === $account['id']) {
            $store['accounts'][$index] = array_merge($existing, $account);
            $found = true;
            break;
        }
    }
    if (!$found) {
        if (count($store['accounts']) >= DOCGEN_SMTP_MAX_ACCOUNTS) {
            throw new RuntimeException('Можно добавить не более ' . DOCGEN_SMTP_MAX_ACCOUNTS . ' SMTP-ящиков.');
        }
        $store['accounts'][] = $account;
    }
    docgenWriteJson(DOCGEN_SMTP_ACCOUNTS_FILE, $store);

    $secrets = docgenReadJson(DOCGEN_SMTP_ACCOUNT_SECRETS_FILE, []);
    $map = $secrets['accounts'] ?? [];
    if (!is_array($map)) {
        $map = [];
    }
    if ($clearPassword) {
        $map[$account['id']] = '';
    } elseif ($password !== '') {
        $map[$account['id']] = $password;
    } elseif (!array_key_exists($account['id'], $map)) {
        $map[$account['id']] = docgenSmtpAccountSecret($account['id']);
    }
    docgenWriteJson(DOCGEN_SMTP_ACCOUNT_SECRETS_FILE, ['accounts' => $map]);
    return $account;
}

/**
 * Letter layout per template: attachment name, recipients, subject and the
 * letter text (plain text part + optional HTML design). The global file keeps
 * the common defaults that other templates inherit until they save their own.
 */
define('DOCGEN_LETTER_HTML_MAX_BYTES', 1_000_000);

function docgenIsHtmlTemplateId(string $id): bool
{
    if ($id === 'sample-docx' || $id === '__upload__' || $id === '') {
        return false;
    }
    if (preg_match('/^[a-f0-9]{32}$/', $id) !== 1) {
        return false;
    }
    foreach (docgenUserTemplateIndex() as $template) {
        if ($template['id'] === $id) {
            return $template['type'] === 'html';
        }
    }
    return false;
}

function docgenLetterTemplateDefaults(): array
{
    $legacy = docgenSmtpAccount(docgenSmtpAccountStore()['defaultId']);
    return [
        'filenamePattern' => '{Регион} — {Фамилия И.О.} — {ИНН}',
        'toPattern' => '{Основной email}',
        'ccPattern' => '{Доп./старые email}',
        'subjectPattern' => (string) ($legacy['subjectTemplate'] ?? 'Документ'),
        'bodyPattern' => (string) ($legacy['bodyTemplate'] ?? "Добрый день.\n\nНаправляем документ во вложении."),
        'htmlPattern' => '',
        'htmlTextPattern' => '',
        'smtpAccountId' => 'default',
    ];
}

/** Global common letter defaults (config/letter-template.json). */
function docgenLetterTemplate(): array
{
    return array_merge(docgenLetterTemplateDefaults(), docgenReadJson(DOCGEN_LETTER_TEMPLATE_FILE, []));
}

/**
 * One template's own letter settings. A saved copy wins; otherwise the common
 * defaults apply — also for the built-in sample and one-off uploads.
 * The letter text may live in any of bodyPattern / htmlTextPattern / htmlPattern.
 */
function docgenTemplateLetterSettings(string $templateId): array
{
    $stored = docgenReadJson(DOCGEN_TEMPLATE_LETTERS_FILE, []);
    $own = preg_match('/^[a-f0-9]{32}$/', $templateId) === 1 ? ($stored[$templateId] ?? null) : null;
    $settings = is_array($own)
        ? array_merge(docgenLetterTemplateDefaults(), $own)
        : docgenLetterTemplate();
    $settings['templateId'] = $templateId;
    $settings['own'] = is_array($own);
    return $settings;
}

function docgenSaveTemplateLetterSettings(string $templateId, array $fields, string $accountId): void
{
    if ($templateId === '') {
        // No saved template yet: only the global default can keep these values.
        docgenWriteJson(DOCGEN_LETTER_TEMPLATE_FILE, array_merge(docgenLetterTemplateDefaults(), $fields, ['smtpAccountId' => $accountId]));
        return;
    }
    $store = docgenReadJson(DOCGEN_TEMPLATE_LETTERS_FILE, []);
    $store[$templateId] = array_merge($fields, [
        'smtpAccountId' => $accountId,
        'updatedAt' => date(DATE_ATOM),
    ]);
    docgenWriteJson(DOCGEN_TEMPLATE_LETTERS_FILE, $store);
}

/** Copy one template's saved letter to another (used by «Сохранить как…»). */
function docgenCopyTemplateLetterSettings(string $fromId, string $toId): bool
{
    if ($fromId === '' || $toId === '' || $fromId === $toId) {
        return false;
    }
    $store = docgenReadJson(DOCGEN_TEMPLATE_LETTERS_FILE, []);
    if (!isset($store[$fromId]) || !is_array($store[$fromId])) {
        return false;
    }
    $copy = $store[$fromId];
    $copy['updatedAt'] = date(DATE_ATOM);
    $store[$toId] = $copy;
    docgenWriteJson(DOCGEN_TEMPLATE_LETTERS_FILE, $store);
    return true;
}

function docgenCleanupTemplateLetters(string $templateId): void
{
    $store = docgenReadJson(DOCGEN_TEMPLATE_LETTERS_FILE, []);
    if (isset($store[$templateId]) && is_array($store[$templateId])) {
        unset($store[$templateId]);
        docgenWriteJson(DOCGEN_TEMPLATE_LETTERS_FILE, $store);
    }
}

/**
 * Strip executable and remote-fetching content. Hyperlinks stay clickable for
 * email bodies (buttons are the point of a design); the print path keeps the
 * stricter document rules that the PDF converter always used.
 */
function docgenNormalizeLetterHtml(string $html, bool $forPrint): string
{
    // Inbox preheaders are hidden inline; drop the block so the screen preview
    // starts at the visible headline instead of a blank strip.
    $html = preg_replace('#<div\b[^>]*\bclass\s*=\s*("[^"]*\bpreheader\b[^"]*"|\'[^\']*\bpreheader\b[^\']*\')[^>]*>.*?<\s*/\s*div\s*>#isu', '', $html) ?? $html;
    $html = preg_replace('#<\s*(script|iframe|object|embed|form|applet|base)\b[^>]*>.*?<\s*/\s*\1\s*>#isu', '', $html) ?? $html;
    $html = preg_replace('#<\s*(script|iframe|object|embed|form|applet|base)\b[^>]*/?>#isu', '', $html) ?? $html;
    $html = preg_replace('/\s+on[a-z0-9_-]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/iu', '', $html) ?? $html;
    // Images and other embedded content are never fetched from the network.
    $html = preg_replace('/\s+(src|poster|background|data)\s*=\s*("|\')\s*(?:https?:|file:|data:|javascript:|\/\/)[^"\']*\2/iu', '', $html) ?? $html;
    $html = preg_replace('/@import\s+(?:url\()?[^;]+;?/iu', '', $html) ?? $html;
    $html = preg_replace('/url\(\s*("|\')?\s*(?:https?:|file:|data:|javascript:|\/\/)[^)]*\)/iu', 'none', $html) ?? $html;
    if ($forPrint) {
        // PDF documents never need remote navigation; email designs keep buttons.
        $html = preg_replace('/\s+(href)\s*=\s*("|\')\s*(?:https?:|file:|data:|javascript:|\/\/)[^"\']*\2/iu', '', $html) ?? $html;
        if (!preg_match('/@page\b/i', $html)) {
            $css = '<style>@page{size:A4;margin:22mm 20mm}body{font-family:"Liberation Serif","Times New Roman",serif;font-size:12pt;line-height:1.45;color:#111}</style>';
            $html = preg_match('/<head\b[^>]*>/i', $html)
                ? (preg_replace('/<head\b[^>]*>/i', '$0' . $css, $html, 1) ?? $html)
                : $css . $html;
        }
        if (!preg_match('/<html\b/i', $html)) {
            $html = '<!doctype html><html lang="ru"><head><meta charset="utf-8"><title>Документ</title></head><body>' . $html . '</body></html>';
        } elseif (!preg_match('/<meta\s+charset=/i', $html)) {
            $html = preg_replace('/<head\b[^>]*>/i', '$0<meta charset="utf-8">', $html, 1) ?? $html;
        }
    } else {
        // Email links may point outside; local/script schemes are unsafe.
        $html = preg_replace('/\s+(href)\s*=\s*("|\')\s*(?:file:|data:|javascript:)[^"\']*\2/iu', '', $html) ?? $html;
    }
    return $html;
}

/** Preview page for the design: email layout with links kept, no page rules. */
function docgenLetterHtmlPreview(string $html): string
{
    $html = docgenNormalizeLetterHtml($html, false);
    // A fragment opens in a browser tab too, so it needs its own charset.
    if (stripos($html, '<meta charset') === false && preg_match('/<head\b[^>]*>/i', $html)) {
        $html = preg_replace('/<head\b[^>]*>/i', '$0<meta charset="utf-8">', $html, 1) ?? $html;
    } elseif (stripos($html, '<html') === false) {
        $html = '<!doctype html><html lang="ru"><head><meta charset="utf-8"><title>HTML-дизайн письма</title></head><body>' . $html . '</body></html>';
    }
    return $html;
}

/**
 * Hand-written plain text becomes email markup: escaped text, {nl} and real
 * line breaks, links clickable. URLs stop at braces and quotes so a following
 * code such as {nl} or {Регион} is never swallowed into the link.
 */
function docgenLetterPlainToHtml(string $text): string
{
    $escaped = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $escaped = preg_replace_callback(
        '/(?<![">=(])(?:https?:\/\/|www\.)[^\s<>"\'{}]+/iu',
        static function (array $match): string {
            $url = rtrim($match[0], '.,;:!?)]');
            $tail = substr($match[0], strlen($url));
            return '<a href="' . $url . '">' . $url . '</a>' . $tail;
        },
        $escaped
    ) ?? $escaped;
    $escaped = str_ireplace('{nl}', '<br>', $escaped);
    $escaped = str_replace(["\r\n", "\r"], "\n", $escaped);
    return nl2br($escaped, false);
}

/**
 * Parts of the outgoing letter. The text part is mandatory whenever a design
 * is present: mail servers and clients must get multipart/alternative, not an
 * HTML-only message. Errors are phrased for the operator, not for developers.
 */
function docgenLetterMailParts(array $item): array
{
    $text = trim((string) ($item['body'] ?? ''));
    $html = trim((string) ($item['bodyHtml'] ?? ''));
    if ($text === '' && $html === '') {
        throw new RuntimeException('Письмо пустое: нет ни текстовой версии, ни HTML-дизайна.');
    }
    if ($html !== '' && $text === '') {
        throw new RuntimeException('Нет текстовой версии письма. Письмо с HTML-дизайном отправляется как multipart/alternative, поэтому заполните «Текстовую версию» в карточке письма.');
    }
    return ['text' => $text, 'html' => $html];
}

/** Readable text from letter markup, used as the plain alternative. */
function docgenLetterHtmlToText(string $html): string
{
    $html = preg_replace('#<div\b[^>]*\bclass\s*=\s*("[^"]*\bpreheader\b[^"]*"|\'[^\']*\bpreheader\b[^\']*\')[^>]*>.*?<\s*/\s*div\s*>#isu', '', $html) ?? $html;
    $html = preg_replace('#<\s*(style|head|title)\b[^>]*>.*?<\s*/\s*\1\s*>#isu', '', $html) ?? $html;
    $html = preg_replace('#<\s*br\b[^>]*>#iu', "\n", $html) ?? $html;
    $html = preg_replace('#<\s*/\s*(p|div|li|h[1-6]|tr|blockquote|td|th)\s*>#iu', "\n\n", $html) ?? $html;
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = str_replace("\u{00A0}", ' ', $text);
    $text = preg_replace('/[ \t]+/u', ' ', $text) ?? $text;
    $text = preg_replace('/ *\n */u', "\n", $text) ?? $text;
    $text = preg_replace('/\n{3,}/u', "\n\n", $text) ?? $text;
    return trim($text);
}

/**
 * Plain-text part of multipart/alternative. Order: the letter text, its own
 * text variant, text derived from the design, and finally the common default.
 */
function docgenLetterTextAlternative(array $settings): string
{
    foreach (['bodyPattern', 'htmlTextPattern'] as $key) {
        $value = trim((string) ($settings[$key] ?? ''));
        if ($value !== '') {
            return str_ireplace('{nl}', "\n", $value);
        }
    }
    $derived = docgenLetterHtmlToText((string) ($settings['htmlPattern'] ?? ''));
    if ($derived !== '') {
        return $derived;
    }
    return trim((string) docgenLetterTemplateDefaults()['bodyPattern']);
}

/**
 * Columns of the active book plus supported letter codes. Design validation
 * uses them so {Регион} or {Фамилия И.О.} are recognised before generation.
 */
function docgenLetterKnownCodes(): array
{
    static $known = null;
    if (is_array($known)) {
        return $known;
    }
    $known = ['Наименование файла' => true, 'наименование файла' => true];
    foreach (loadDataset()['records'] ?? [] as $record) {
        if (is_array($record) && is_array($record['fields'] ?? null)) {
            foreach (array_keys($record['fields']) as $field) {
                $known[(string) $field] = true;
            }
            break;
        }
    }
    foreach (docgenTableData()['columns'] ?? [] as $column) {
        $known[(string) $column] = true;
    }
    return $known;
}

/**
 * The design must reach the queue as a valid, self-contained email: unknown
 * {codes} would otherwise be sent literally. Errors name the codes instead of
 * guessing values. With $allowKnownCodes the book's own columns are accepted,
 * so the design can be saved before records are picked.
 */
function docgenValidateLetterHtml(string $html, array $values, bool $allowKnownCodes = false): void
{
    if (trim($html) === '') {
        throw new RuntimeException('HTML-дизайн письма пуст.');
    }
    if (strlen($html) > DOCGEN_LETTER_HTML_MAX_BYTES) {
        throw new RuntimeException('HTML-дизайн письма больше 1 МБ.');
    }
    if (preg_match_all('/(?<!\{)\{([^{}:\n;]{1,120})\}(?!\})/u', $html, $matches)) {
        $known = $allowKnownCodes ? docgenLetterKnownCodes() : [];
        $unknown = [];
        foreach (array_unique($matches[1]) as $field) {
            $field = trim($field);
            // Word style GUIDs and double-brace mail placeholders are not codes.
            if ($field === '' || preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-/i', $field) === 1) {
                continue;
            }
            if (!array_key_exists($field, $values) && !isset($known[$field])) {
                $unknown[] = '{' . $field . '}';
            }
        }
        if ($unknown) {
            throw new RuntimeException('В HTML-дизайне письма остались незаполненные коды: ' . implode(', ', array_slice($unknown, 0, 8)) . '. Добавьте колонку в книгу или замените код текстом.');
        }
    }
    if (docgenLetterHtmlToText($html) === '' && preg_match('/<img\b/i', $html) !== 1) {
        throw new RuntimeException('В HTML-дизайне письма нет видимого текста — получатель увидит пустое письмо.');
    }
}

/** Remaining {{UnsubscribeUrl}}-style placeholders of an external mail service. */
function docgenLetterHtmlLeftoverPlaceholders(string $html): array
{
    if (!preg_match_all('/\{\{\s*([^{}\n]{1,80})\s*\}\}/u', $html, $matches)) {
        return [];
    }
    return array_values(array_unique(array_map('trim', $matches[1])));
}

/**
 * Save the letter layout: as this template's own copy (or the common defaults
 * when only the sample/upload is selected). The HTML design is optional; when
 * present it becomes the body and the text part is always kept for
 * multipart/alternative.
 */
function docgenSaveLetterTemplate(): never
{
    $fields = [
        'filenamePattern' => trim((string) ($_POST['filenamePattern'] ?? '')),
        'toPattern' => trim((string) ($_POST['toPattern'] ?? '')),
        'ccPattern' => trim((string) ($_POST['ccPattern'] ?? '')),
        'subjectPattern' => trim((string) ($_POST['subjectPattern'] ?? '')),
        'bodyPattern' => (string) ($_POST['bodyPattern'] ?? ''),
        'htmlPattern' => (string) ($_POST['htmlPattern'] ?? ''),
        'htmlTextPattern' => (string) ($_POST['htmlTextPattern'] ?? ''),
    ];
    $limits = ['filenamePattern' => 300, 'toPattern' => 1000, 'ccPattern' => 1000, 'subjectPattern' => 500, 'bodyPattern' => 20_000, 'htmlPattern' => DOCGEN_LETTER_HTML_MAX_BYTES, 'htmlTextPattern' => 20_000];
    $labels = ['filenamePattern' => 'имя вложенного файла', 'toPattern' => 'Кому', 'ccPattern' => 'копия', 'subjectPattern' => 'тема письма', 'bodyPattern' => 'текст письма', 'htmlPattern' => 'HTML-дизайн письма', 'htmlTextPattern' => 'текстовая версия'];
    foreach ($limits as $key => $limit) {
        if (mb_strlen($fields[$key], 'UTF-8') > $limit) {
            sendJson(['ok' => false, 'error' => 'Слишком длинное поле: ' . $labels[$key] . '.'], 422);
        }
    }
    if (trim($fields['bodyPattern']) === '' && trim($fields['htmlTextPattern']) === '' && trim($fields['htmlPattern']) === '') {
        sendJson(['ok' => false, 'error' => 'Письмо не может быть пустым: заполните текст письма, текстовую версию или HTML-дизайн.'], 422);
    }
    if ($fields['subjectPattern'] === '') {
        sendJson(['ok' => false, 'error' => 'Укажите тему письма.'], 422);
    }
    $notice = '';
    if (trim($fields['htmlPattern']) !== '') {
        try {
            docgenValidateLetterHtml($fields['htmlPattern'], [], true);
        } catch (Throwable $e) {
            sendJson(['ok' => false, 'error' => $e->getMessage()], 422);
        }
        $leftover = docgenLetterHtmlLeftoverPlaceholders($fields['htmlPattern']);
        if ($leftover) {
            $notice = 'В дизайне остались подстановки рассылки {{' . implode('}}, {{', array_slice($leftover, 0, 4)) . '}}. Для SMTP-отправки замените их настоящей ссылкой или удалите.';
        } elseif (trim($fields['bodyPattern']) === '' && trim($fields['htmlTextPattern']) === '') {
            $notice = 'Текстовая версия не заполнена: для multipart/alternative она будет собрана из HTML. Проверьте её в карточке письма — письма без текстовой версии нельзя отправить автоматически.';
        }
    }
    $templateId = trim((string) ($_POST['templateId'] ?? ''));
    if ($templateId !== '') {
        $known = false;
        foreach (docgenUserTemplateIndex() as $template) {
            if ($template['id'] === $templateId) {
                $known = true;
                break;
            }
        }
        if (!$known) {
            sendJson(['ok' => false, 'error' => 'Шаблон не найден. Обновите список и повторите сохранение.'], 404);
        }
    }
    $accountId = trim((string) ($_POST['smtpAccountId'] ?? ''));
    $store = docgenSmtpAccountStore();
    if ($accountId === '') {
        $accountId = $store['defaultId'];
    }
    if (!in_array($accountId, array_column($store['accounts'], 'id'), true)) {
        sendJson(['ok' => false, 'error' => 'Выберите существующий SMTP-ящик отправителя.'], 422);
    }
    try {
        docgenSaveTemplateLetterSettings($templateId, $fields, $accountId);
    } catch (Throwable $e) {
        sendJson(['ok' => false, 'error' => $e->getMessage()], 500);
    }
    $settings = docgenTemplateLetterSettings($templateId);
    sendJson([
        'ok' => true,
        'settings' => $settings,
        'accountId' => $settings['smtpAccountId'],
        'templateId' => $templateId,
        'own' => $settings['own'],
        'notice' => $notice,
    ]);
}

function docgenDadataSecret(): array
{
    return docgenReadJson(DOCGEN_DADATA_SECRET_FILE, []);
}

function docgenDadataToken(): string
{
    return trim((string) (docgenDadataSecret()['token'] ?? ''));
}

function docgenManagerChecks(): array
{
    $checks = docgenReadJson(DOCGEN_MANAGER_CHECKS_FILE, []);
    return array_filter($checks, static fn($value): bool => is_array($value));
}

function docgenDadataPublicPayload(): array
{
    $tokenConfigured = docgenDadataToken() !== '';
    $checks = docgenManagerChecks();
    $lastCheckedAt = '';
    foreach ($checks as $check) {
        $candidate = (string) ($check['checkedAt'] ?? '');
        if ($candidate > $lastCheckedAt) {
            $lastCheckedAt = $candidate;
        }
    }
    return [
        'ok' => true,
        'configured' => $tokenConfigured,
        'tokenMask' => $tokenConfigured ? '••••••••' : '',
        'checkedCount' => count($checks),
        'lastCheckedAt' => $lastCheckedAt,
    ];
}

function docgenSaveDadataSettings(): never
{
    $token = trim((string) ($_POST['token'] ?? ''));
    $token = preg_replace('/^Token\\s+/i', '', $token) ?? $token;
    if (strlen($token) > 4096 || preg_match('/[\\r\\n\\x00-\\x1F\\x7F]/', $token)) {
        sendJson(['ok' => false, 'error' => 'Проверьте API-ключ DaData: он пустой либо содержит недопустимые символы.'], 422);
    }
    $secret = docgenDadataSecret();
    if (!empty($_POST['clear_token'])) {
        $secret['token'] = '';
    } elseif ($token !== '') {
        $secret['token'] = $token;
    }
    try {
        docgenWriteJson(DOCGEN_DADATA_SECRET_FILE, ['token' => (string) ($secret['token'] ?? '')]);
    } catch (Throwable $e) {
        sendJson(['ok' => false, 'error' => $e->getMessage()], 500);
    }
    sendJson(docgenDadataPublicPayload());
}

function docgenManagerCompareKey(string $value): string
{
    $value = mb_strtolower(trim($value), 'UTF-8');
    $value = str_replace('ё', 'е', $value);
    $value = preg_replace('/[^\\p{L}\\p{N}]+/u', ' ', $value) ?? $value;
    return trim(preg_replace('/\\s+/u', ' ', $value) ?? $value);
}

function docgenLocalManagerValues(array $fields): array
{
    $name = trim((string) ($fields['Руководитель'] ?? ''));
    if ($name === '') {
        $name = trim((string) ($fields['ФИО'] ?? ''));
    }
    $position = trim((string) ($fields['Должность руководителя'] ?? ''));
    if ($position === '') {
        $position = trim((string) ($fields['Должность'] ?? ''));
    }
    return [$name, $position];
}

/** DaData returns epoch milliseconds in management.start_date. */
function docgenFormatDaDataDate($value): string
{
    $timestamp = 0;
    if (is_numeric($value) && (int) $value > 0) {
        $timestamp = intdiv((int) $value, 1000);
    } elseif (is_string($value) && trim($value) !== '') {
        $parsed = strtotime(trim($value));
        $timestamp = $parsed === false ? 0 : $parsed;
    }
    if ($timestamp <= 0) {
        return '';
    }
    $months = ['января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];
    $month = $months[(int) gmdate('n', $timestamp) - 1] ?? '';
    return trim(gmdate('j', $timestamp) . ' ' . $month . ' ' . gmdate('Y', $timestamp) . ' г.');
}

function docgenManagerCheckBase(string $status, string $message, string $recordId, string $inn, string $kpp, array $fields): array
{
    [$localName, $localPosition] = docgenLocalManagerValues($fields);
    return [
        'recordId' => $recordId,
        'status' => $status,
        'message' => $message,
        'inn' => $inn,
        'kpp' => $kpp,
        'localName' => $localName,
        'localPosition' => $localPosition,
        'managerName' => '',
        'managerPost' => '',
        'managerStartDate' => '',
        'organizationName' => '',
        'nameMatch' => null,
        'positionMatch' => null,
        'checkedAt' => date(DATE_ATOM),
    ];
}

/** Live progress for a long document-generation run. */
function docgenProgressPath(string $token): string
{
    if (preg_match('/^[a-f0-9]{32}$/', $token) !== 1) {
        throw new RuntimeException('Некорректный идентификатор прогресса.');
    }
    return DOCGEN_PROGRESS_DIR . '/' . $token . '.json';
}

function docgenProgressClear(string $token): void
{
    try {
        @unlink(docgenProgressPath($token));
    } catch (Throwable $ignored) {
    }
}

function docgenProgressWrite(string $token, string $stage, int $done, int $total, string $message, string $card = ''): void
{
    try {
        docgenEnsureDir(DOCGEN_PROGRESS_DIR);
        $path = docgenProgressPath($token);
        $previous = docgenReadJson($path, []);
        $lines = is_array($previous['lines'] ?? null) ? $previous['lines'] : [];
        $time = date('H:i:s');
        $label = $card !== '' ? $message . ' · ' . $card : $message;
        $lines[] = $time . ' · ' . mb_substr($label, 0, 240, 'UTF-8');
        $lines = array_slice($lines, -40);
        docgenWriteJson($path, [
            'stage' => mb_substr($stage, 0, 120, 'UTF-8'),
            'done' => $done,
            'total' => $total,
            'message' => mb_substr($message, 0, 300, 'UTF-8'),
            'card' => mb_substr($card, 0, 240, 'UTF-8'),
            'lines' => $lines,
            'updatedAt' => date(DATE_ATOM),
        ]);
    } catch (Throwable $ignored) {
        // Progress must never break document generation.
    }
}

function docgenCleanupOldProgress(int $ttlSeconds = 86400): void
{
    if (!is_dir(DOCGEN_PROGRESS_DIR)) {
        return;
    }
    foreach (glob(DOCGEN_PROGRESS_DIR . '/*.json') ?: [] as $path) {
        if (filemtime($path) !== false && filemtime($path) + $ttlSeconds < time()) {
            @unlink($path);
        }
    }
}

function docgenGenerateProgress(): never
{
    $token = trim((string) ($_GET['token'] ?? ''));
    try {
        $state = docgenReadJson(docgenProgressPath($token), []);
    } catch (Throwable $e) {
        sendJson(['ok' => false, 'error' => $e->getMessage()], 400);
    }
    sendJson(['ok' => true, 'progress' => (object) $state]);
}

/** Absolute path of the active book: a restored copy wins over the shipped one. */
function docgenActiveRecordsPath(): string
{
    if (is_file(DOCGEN_DATA_OVERRIDE_FILE)) {
        return DOCGEN_DATA_OVERRIDE_FILE;
    }
    if (defined('DATA_FILE')) {
        return DATA_FILE;
    }
    return __DIR__ . '/data/records.json';
}

/**
 * Allowlisted files included in a configuration/database backup. Paths inside
 * the ZIP are stable and never contain absolute or user-supplied locations.
 */
function docgenBackupFileMap(bool $includeSecrets): array
{
    $files = [
        'data/records.json' => ['path' => docgenActiveRecordsPath(), 'restore' => DOCGEN_DATA_OVERRIDE_FILE, 'label' => 'Книга адресатов', 'secret' => false],
        'storage/table_data.json' => ['path' => DOCGEN_TABLE_DATA_FILE, 'label' => 'Структура таблиц и добавленные записи', 'secret' => false],
        'storage/record_edits.json' => ['path' => RECORD_EDITS_FILE, 'label' => 'Правки карточек', 'secret' => false],
        'storage/demo_overrides.json' => ['path' => DOCGEN_DEMO_OVERRIDES_FILE, 'label' => 'Демо-переопределения', 'secret' => false],
        'storage/manager_checks.json' => ['path' => DOCGEN_MANAGER_CHECKS_FILE, 'label' => 'Результаты сверки DaData', 'secret' => false],
        'config/smtp.json' => ['path' => DOCGEN_SMTP_SETTINGS_FILE, 'label' => 'Настройки SMTP', 'secret' => false],
        'config/smtp-accounts.json' => ['path' => DOCGEN_SMTP_ACCOUNTS_FILE, 'label' => 'Дополнительные SMTP-ящики', 'secret' => false],
        'config/letter-template.json' => ['path' => DOCGEN_LETTER_TEMPLATE_FILE, 'label' => 'Шаблон письма', 'secret' => false],
        'config/mailing.json' => ['path' => DOCGEN_MAILING_SETTINGS_FILE, 'label' => 'Настройки рассылки', 'secret' => false],
        'config/ai.json' => ['path' => DOCGEN_AI_SETTINGS_FILE, 'label' => 'Настройки ИИ-помощника', 'secret' => false],
    ];
    if ($includeSecrets) {
        $files['secrets/smtp-secret.json'] = ['path' => DOCGEN_SMTP_SECRET_FILE, 'label' => 'Пароль основного SMTP (секрет)', 'secret' => true];
        $files['secrets/smtp-account-secrets.json'] = ['path' => DOCGEN_SMTP_ACCOUNT_SECRETS_FILE, 'label' => 'Пароли SMTP-ящиков (секреты)', 'secret' => true];
        $files['secrets/dadata-api-key.json'] = ['path' => DOCGEN_DADATA_SECRET_FILE, 'label' => 'API-ключ DaData (секрет)', 'secret' => true];
        $files['secrets/ai-api-key.json'] = ['path' => DOCGEN_AI_SECRET_FILE, 'label' => 'API-ключ ИИ-провайдера (секрет)', 'secret' => true];
    }
    $index = is_file(DOCGEN_TEMPLATE_INDEX) ? docgenReadJson(DOCGEN_TEMPLATE_INDEX, []) : [];
    $files['templates/index.json'] = ['path' => DOCGEN_TEMPLATE_INDEX, 'label' => 'Список шаблонов', 'secret' => false];
    $files['templates/letters.json'] = ['path' => DOCGEN_TEMPLATE_LETTERS_FILE, 'label' => 'Письма шаблонов (HTML-дизайн)', 'secret' => false];
    foreach (is_array($index) ? $index : [] as $item) {
        if (!is_array($item)) {
            continue;
        }
        $id = (string) ($item['id'] ?? '');
        $ext = (string) ($item['type'] ?? '') === 'docx' ? 'docx' : ((string) ($item['type'] ?? '') === 'html' ? 'html' : '');
        if (preg_match('/^[a-f0-9]{32}$/', $id) !== 1 || $ext === '') {
            continue;
        }
        $path = DOCGEN_TEMPLATES_DIR . '/' . $id . '.' . $ext;
        if (is_file($path)) {
            $files['templates/' . $id . '.' . $ext] = ['path' => $path, 'label' => 'Шаблон: ' . (string) ($item['name'] ?? $id), 'secret' => false];
        }
    }
    return $files;
}

function docgenBackupCollect(bool $includeSecrets): array
{
    $entries = [];
    foreach (docgenBackupFileMap($includeSecrets) as $name => $spec) {
        if (!is_file($spec['path'])) {
            continue;
        }
        $entries[$name] = [
            'path' => $spec['path'],
            'label' => $spec['label'],
            'secret' => (bool) $spec['secret'],
            'size' => (int) filesize($spec['path']),
        ];
    }
    return $entries;
}

function docgenWriteBytesAtomic(string $path, string $contents, int $mode = 0600): void
{
    $directory = dirname($path);
    docgenEnsureDir($directory, 0700);
    $temp = $path . '.' . bin2hex(random_bytes(5)) . '.tmp';
    if (file_put_contents($temp, $contents, LOCK_EX) === false) {
        @unlink($temp);
        throw new RuntimeException('Не удалось записать файл резервной копии.');
    }
    if (!rename($temp, $path)) {
        @unlink($temp);
        throw new RuntimeException('Не удалось завершить запись файла резервной копии.');
    }
    @chmod($path, $mode);
}

function docgenBuildBackupZip(bool $includeSecrets): array
{
    docgenEnsureDir(DOCGEN_BACKUP_DIR);
    $zipPath = DOCGEN_BACKUP_DIR . '/docgen-backup-' . date('Ymd_His') . '-' . bin2hex(random_bytes(3)) . '.zip';
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Не удалось создать ZIP архив резервной копии.');
    }
    $entries = docgenBackupCollect($includeSecrets);
    $manifest = [
        'format' => 'docgen-config-db',
        'version' => 1,
        'createdAt' => date(DATE_ATOM),
        'includeSecrets' => $includeSecrets,
        'files' => [],
    ];
    foreach ($entries as $name => $entry) {
        $zip->addFile($entry['path'], $name);
        $manifest['files'][$name] = ['size' => $entry['size'], 'label' => $entry['label'], 'secret' => $entry['secret']];
    }
    $zip->addFromString('manifest.json', (string) json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    $zip->close();
    return ['path' => $zipPath, 'entries' => $entries, 'manifest' => $manifest];
}

function docgenBackupExport(): never
{
    try {
        $includeSecrets = (string) ($_POST['include_secrets'] ?? '') === '1';
        $archive = docgenBuildBackupZip($includeSecrets);
        $downloadUrl = docgenRegisterDownload($archive['path'], basename($archive['path']), 'zip', count($archive['entries']), 0);
        sendJson([
            'ok' => true,
            'downloadUrl' => $downloadUrl,
            'filename' => basename($archive['path']),
            'fileCount' => count($archive['entries']),
            'includeSecrets' => $includeSecrets,
        ]);
    } catch (Throwable $e) {
        sendJson(['ok' => false, 'error' => $e->getMessage()], 500);
    }
}

function docgenBackupStagedPath(string $id): string
{
    if (preg_match('/^[a-f0-9]{32}$/', $id) !== 1) {
        throw new RuntimeException('Некорректный идентификатор загруженного архива.');
    }
    return DOCGEN_BACKUP_IMPORT_DIR . '/' . $id . '.zip';
}

function docgenBackupReadManifest(ZipArchive $zip): array
{
    $raw = $zip->getFromName('manifest.json');
    if (!is_string($raw)) {
        throw new RuntimeException('В архиве нет manifest.json — это не резервная копия docgen.');
    }
    $manifest = json_decode($raw, true);
    if (!is_array($manifest) || ($manifest['format'] ?? '') !== 'docgen-config-db' || (int) ($manifest['version'] ?? 0) !== 1) {
        throw new RuntimeException('Неизвестный формат архива или неподдерживаемая версия.');
    }
    if (!is_array($manifest['files'] ?? null)) {
        throw new RuntimeException('В манифесте нет списка файлов.');
    }
    return $manifest;
}

function docgenBackupImportPreview(): never
{
    $file = $_FILES['backup_file'] ?? null;
    if (!is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($file['tmp_name'] ?? ''))) {
        sendJson(['ok' => false, 'error' => 'Выберите ZIP-архив резервной копии.'], 422);
    }
    if ((int) ($file['size'] ?? 0) > 100_000_000) {
        sendJson(['ok' => false, 'error' => 'Архив больше 100 МБ.'], 422);
    }
    try {
        docgenEnsureDir(DOCGEN_BACKUP_IMPORT_DIR);
        $id = bin2hex(random_bytes(16));
        $staged = docgenBackupStagedPath($id);
        if (!copy((string) $file['tmp_name'], $staged)) {
            throw new RuntimeException('Не удалось временно сохранить архив.');
        }
        $zip = new ZipArchive();
        if ($zip->open($staged) !== true) {
            @unlink($staged);
            throw new RuntimeException('Не удалось открыть ZIP-архив.');
        }
        $manifest = docgenBackupReadManifest($zip);
        $allowed = docgenBackupFileMap(true);
        $entries = [];
        foreach ($manifest['files'] as $name => $info) {
            $name = (string) $name;
            if (!isset($allowed[$name]) || $zip->getFromName($name) === false) {
                $zip->close();
                @unlink($staged);
                throw new RuntimeException('Архив содержит неизвестный или отсутствующий файл: ' . $name);
            }
            $entries[] = [
                'name' => $name,
                'label' => is_array($info) && isset($info['label']) ? (string) $info['label'] : $allowed[$name]['label'],
                'size' => $zip->statName($name)['size'] ?? 0,
                'secret' => (bool) $allowed[$name]['secret'],
                'replace' => is_file($allowed[$name]['restore'] ?? $allowed[$name]['path']),
            ];
        }
        $zip->close();
        sendJson([
            'ok' => true,
            'importId' => $id,
            'entries' => $entries,
            'createdAt' => (string) ($manifest['createdAt'] ?? ''),
            'includeSecrets' => !empty($manifest['includeSecrets']),
        ]);
    } catch (Throwable $e) {
        sendJson(['ok' => false, 'error' => $e->getMessage()], 422);
    }
}

function docgenBackupImportCommit(): never
{
    $id = trim((string) ($_POST['import_id'] ?? ''));
    if ((string) ($_POST['confirm'] ?? '') !== '1') {
        sendJson(['ok' => false, 'error' => 'Подтвердите замену конфигурации и базы.'], 422);
    }
    try {
        $staged = docgenBackupStagedPath($id);
        if (!is_file($staged)) {
            throw new RuntimeException('Загруженный архив не найден. Повторите загрузку.');
        }
        $zip = new ZipArchive();
        if ($zip->open($staged) !== true) {
            throw new RuntimeException('Не удалось открыть загруженный архив.');
        }
        $manifest = docgenBackupReadManifest($zip);
        $allowed = docgenBackupFileMap(true);
        $incoming = [];
        foreach ($manifest['files'] as $name => $info) {
            $name = (string) $name;
            if (!isset($allowed[$name])) {
                throw new RuntimeException('Архив содержит неизвестный файл: ' . $name);
            }
            $contents = $zip->getFromName($name);
            if (!is_string($contents) || strlen($contents) > 100_000_000) {
                throw new RuntimeException('Не удалось прочитать файл из архива: ' . $name);
            }
            if (substr($name, -5) === '.json') {
                $decoded = json_decode($contents, true);
                if (!is_array($decoded) || json_last_error() !== JSON_ERROR_NONE) {
                    throw new RuntimeException('Файл ' . $name . ' в архиве повреждён или имеет неверный формат JSON.');
                }
            }
            $incoming[$name] = $contents;
        }
        $zip->close();

        // Always keep a restorable snapshot of the current state, including secrets.
        $safety = docgenBuildBackupZip(true);
        $safetyFilename = 'Перед_восстановлением_' . basename($safety['path']);
        $safetyDownloadUrl = docgenRegisterDownload($safety['path'], $safetyFilename, 'zip', count($safety['entries']), 0);

        foreach ($incoming as $name => $contents) {
            docgenWriteBytesAtomic($allowed[$name]['restore'] ?? $allowed[$name]['path'], $contents, $allowed[$name]['secret'] ? 0600 : 0640);
        }
        @unlink($staged);
        sendJson([
            'ok' => true,
            'restored' => count($incoming),
            'safetyDownloadUrl' => $safetyDownloadUrl,
            'safetyFilename' => $safetyFilename,
        ]);
    } catch (Throwable $e) {
        sendJson(['ok' => false, 'error' => $e->getMessage()], 500);
    }
}

function docgenDadataRequest(string $token, string $query): array
{
    if (!filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
        return ['ok' => false, 'stopBatch' => true, 'error' => 'В PHP выключен allow_url_fopen, поэтому подключение к DaData недоступно.'];
    }
    $body = json_encode(['query' => $query], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($body)) {
        return ['ok' => false, 'stopBatch' => true, 'error' => 'Не удалось подготовить запрос к DaData.'];
    }
    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\nAccept: application/json\r\nAuthorization: Token " . $token,
            'content' => $body,
            'timeout' => 15,
            'ignore_errors' => true,
            'follow_location' => 0,
        ],
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
        ],
    ]);
    $response = @file_get_contents(DOCGEN_DADATA_API_URL, false, $context);
    $statusCode = 0;
    foreach (($http_response_header ?? []) as $header) {
        if (preg_match('/^HTTP\\/\\S+\\s+(\\d{3})/i', (string) $header, $matches)) {
            $statusCode = (int) $matches[1];
        }
    }
    if (!is_string($response)) {
        return ['ok' => false, 'stopBatch' => true, 'error' => 'Не удалось связаться с DaData. Проверьте интернет-соединение и сертификаты PHP.'];
    }
    if ($statusCode === 401 || $statusCode === 403) {
        return ['ok' => false, 'stopBatch' => true, 'error' => 'DaData отклонила API-ключ или доступ к методу. Проверьте ключ и тариф.'];
    }
    if ($statusCode === 429) {
        return ['ok' => false, 'stopBatch' => true, 'error' => 'DaData сообщила о превышении лимита запросов. Остановили пакет; повторите позже.'];
    }
    if ($statusCode >= 500) {
        return ['ok' => false, 'stopBatch' => true, 'error' => 'DaData временно недоступна. Пакет остановлен; повторите позже.'];
    }
    if ($statusCode < 200 || $statusCode >= 300) {
        return ['ok' => false, 'stopBatch' => true, 'error' => 'DaData вернула ошибку запроса (HTTP ' . $statusCode . '). Проверьте API-ключ и параметры.'];
    }
    $decoded = json_decode($response, true);
    if (!is_array($decoded)) {
        return ['ok' => false, 'stopBatch' => true, 'error' => 'DaData вернула ответ в неожиданном формате.'];
    }
    return ['ok' => true, 'stopBatch' => false, 'data' => $decoded];
}

function docgenDadataMatchingParties(array $suggestions, string $inn, string $kpp): array
{
    $matches = [];
    foreach ($suggestions as $suggestion) {
        if (!is_array($suggestion) || !is_array($suggestion['data'] ?? null)) {
            continue;
        }
        $data = $suggestion['data'];
        $candidateInn = preg_replace('/\\D+/', '', (string) ($data['inn'] ?? '')) ?? '';
        $candidateKpp = preg_replace('/\\D+/', '', (string) ($data['kpp'] ?? '')) ?? '';
        if ($candidateInn !== $inn || ($kpp !== '' && $candidateKpp !== $kpp)) {
            continue;
        }
        $matches[] = $suggestion;
    }
    return $matches;
}

function docgenDadataPartyIsAmbiguous(array $suggestions, string $inn, string $kpp): bool
{
    $matches = docgenDadataMatchingParties($suggestions, $inn, $kpp);
    if (count($matches) > 1) {
        return true;
    }
    if ($matches === [] || $kpp !== '') {
        return false;
    }
    $data = $matches[0]['data'];
    return (int) ($data['branch_count'] ?? 0) > 0
        || strtoupper((string) ($data['branch_type'] ?? '')) === 'BRANCH';
}

function docgenDadataExactParty(array $suggestions, string $inn, string $kpp): ?array
{
    if (docgenDadataPartyIsAmbiguous($suggestions, $inn, $kpp)) {
        return null;
    }
    $matches = docgenDadataMatchingParties($suggestions, $inn, $kpp);
    return count($matches) === 1 ? $matches[0] : null;
}

function docgenCompareManager(array $record, string $inn, string $kpp, array $suggestion): array
{
    $recordId = (string) ($record['id'] ?? '');
    $fields = baseFields($record);
    $comparison = docgenManagerCheckBase('', '', $recordId, $inn, $kpp, $fields);
    $data = is_array($suggestion['data'] ?? null) ? $suggestion['data'] : [];
    $management = is_array($data['management'] ?? null) ? $data['management'] : [];
    $remoteName = trim((string) ($management['name'] ?? ''));
    $remotePost = trim((string) ($management['post'] ?? ''));
    $orgName = trim((string) ($data['name']['full_with_opf'] ?? $suggestion['value'] ?? ''));
    $comparison['managerName'] = $remoteName;
    $comparison['managerPost'] = $remotePost;
    $comparison['managerStartDate'] = docgenFormatDaDataDate($management['start_date'] ?? '');
    $comparison['organizationName'] = $orgName;
    if ($remoteName === '') {
        $comparison['status'] = 'no_manager';
        $comparison['message'] = 'DaData не вернула ФИО действующего руководителя для этой записи.';
        return $comparison;
    }
    $nameMatch = $comparison['localName'] !== ''
        ? docgenManagerCompareKey($comparison['localName']) === docgenManagerCompareKey($remoteName)
        : null;
    $positionMatch = ($comparison['localPosition'] !== '' && $remotePost !== '')
        ? docgenManagerCompareKey($comparison['localPosition']) === docgenManagerCompareKey($remotePost)
        : null;
    $comparison['nameMatch'] = $nameMatch;
    $comparison['positionMatch'] = $positionMatch;
    if ($nameMatch === null) {
        $comparison['status'] = 'local_missing';
        $comparison['message'] = 'В локальной записи не заполнено ФИО руководителя; сравнение имени невозможно.';
    } elseif ($nameMatch === false && $positionMatch === false) {
        $comparison['status'] = 'both_mismatch';
        $comparison['message'] = 'Не совпадают ФИО и должность руководителя. Проверьте запись вручную.';
    } elseif ($nameMatch === false) {
        $comparison['status'] = 'name_mismatch';
        $comparison['message'] = 'ФИО руководителя не совпадает с DaData. Проверьте запись вручную.';
    } elseif ($positionMatch === false) {
        $comparison['status'] = 'position_mismatch';
        $comparison['message'] = 'ФИО совпадает, должность отличается. Проверьте её вручную.';
    } else {
        $comparison['status'] = 'match';
        $comparison['message'] = $positionMatch === null
            ? 'ФИО совпадает; должность нельзя сравнить, так как одно из полей не заполнено.'
            : 'ФИО и должность совпадают после нормализации регистра, пробелов и знаков препинания.';
    }
    return $comparison;
}

/** Fields offered in the manual DaData update dialog. Nothing is applied automatically. */
function docgenDadataFieldCatalog(): array
{
    return [
        ['key' => 'name.full_with_opf', 'label' => 'Наименование организации (полное с ОПФ)'],
        ['key' => 'name.short_with_opf', 'label' => 'Краткое наименование с ОПФ'],
        ['key' => 'name.full', 'label' => 'Наименование организации (без ОПФ)'],
        ['key' => 'name.short', 'label' => 'Краткое наименование'],
        ['key' => 'inn', 'label' => 'ИНН'],
        ['key' => 'kpp', 'label' => 'КПП'],
        ['key' => 'ogrn', 'label' => 'ОГРН'],
        ['key' => 'ogrn_date', 'label' => 'Дата регистрации'],
        ['key' => 'address.unstructured', 'label' => 'Юридический адрес'],
        ['key' => 'address.full', 'label' => 'Адрес (структурированный)'],
        ['key' => 'management.name', 'label' => 'Руководитель'],
        ['key' => 'management.post', 'label' => 'Должность руководителя'],
        ['key' => 'management.start_date', 'label' => 'Дата назначения на должность'],
        ['key' => 'opf.full', 'label' => 'Организационно-правовая форма'],
        ['key' => 'okved', 'label' => 'Основной ОКВЭД'],
        ['key' => 'state.status', 'label' => 'Статус организации'],
        ['key' => 'type', 'label' => 'Тип организации'],
    ];
}

/** Flatten the exact DaData party into preview values keyed by catalog key. */
function docgenDadataFlattenValues(array $suggestion): array
{
    $data = is_array($suggestion['data'] ?? null) ? $suggestion['data'] : [];
    $values = [];
    $add = static function (string $key, $value) use (&$values): void {
        if (!is_scalar($value)) {
            return;
        }
        $text = trim((string) $value);
        if ($text !== '') {
            $values[$key] = mb_substr($text, 0, 5000, 'UTF-8');
        }
    };
    $name = is_array($data['name'] ?? null) ? $data['name'] : [];
    foreach (['full_with_opf', 'short_with_opf', 'full', 'short'] as $part) {
        $add('name.' . $part, $name[$part] ?? '');
    }
    foreach (['inn', 'kpp', 'ogrn', 'okved', 'type'] as $key) {
        $add($key, $data[$key] ?? '');
    }
    $add('ogrn_date', docgenFormatDaDataDate($data['ogrn_date'] ?? ''));
    $address = is_array($data['address'] ?? null) ? $data['address'] : [];
    $add('address.unstructured', $address['unstructured'] ?? '');
    $add('address.full', $address['full'] ?? '');
    $management = is_array($data['management'] ?? null) ? $data['management'] : [];
    $add('management.name', $management['name'] ?? '');
    $add('management.post', $management['post'] ?? '');
    $add('management.start_date', docgenFormatDaDataDate($management['start_date'] ?? ''));
    $opf = is_array($data['opf'] ?? null) ? $data['opf'] : [];
    $add('opf.full', $opf['full'] ?? '');
    $state = is_array($data['state'] ?? null) ? $data['state'] : [];
    $add('state.status', $state['status'] ?? '');
    return $values;
}

/** Read-only DaData fetch for the mapping dialog. Never writes record fields. */
function docgenDadataFetchForUpdate(): never
{
    set_time_limit(360);
    $token = docgenDadataToken();
    if ($token === '') {
        sendJson(['ok' => false, 'error' => 'Сначала сохраните API-ключ DaData в настройках.'], 422);
    }
    $ids = json_decode((string) ($_POST['selected_ids'] ?? '[]'), true);
    if (!is_array($ids)) {
        sendJson(['ok' => false, 'error' => 'Не удалось прочитать выбранные записи.'], 400);
    }
    $cleanIds = [];
    foreach ($ids as $id) {
        if (!is_scalar($id)) {
            continue;
        }
        $id = trim((string) $id);
        if ($id !== '' && strlen($id) <= 120) {
            $cleanIds[] = $id;
        }
    }
    $ids = array_values(array_unique($cleanIds));
    if ($ids === []) {
        sendJson(['ok' => false, 'error' => 'Отметьте записи для обновления через DaData.'], 422);
    }
    if (count($ids) > DOCGEN_DADATA_BATCH_SIZE) {
        sendJson(['ok' => false, 'error' => 'За один запрос можно обновить не более ' . DOCGEN_DADATA_BATCH_SIZE . ' записей.'], 422);
    }

    $dataset = loadDataset();
    $byId = [];
    foreach (($dataset['records'] ?? []) as $record) {
        if (is_array($record) && isset($record['id'])) {
            $byId[(string) $record['id']] = $record;
        }
    }
    $rows = [];
    $stopBatch = false;
    $stopReason = '';
    foreach ($ids as $id) {
        if (!isset($byId[$id])) {
            continue;
        }
        $record = $byId[$id];
        $fields = baseFields($record);
        $inn = preg_replace('/\D+/', '', (string) ($fields['ИНН'] ?? '')) ?? '';
        $rawKpp = preg_replace('/\D+/', '', (string) ($fields['КПП'] ?? '')) ?? '';
        $kpp = strlen($rawKpp) === 9 ? $rawKpp : '';
        $row = [
            'id' => $id,
            'label' => trim((string) ($fields['Наименование (ЕГРЮЛ/лист)'] ?? $fields['Наименование'] ?? $fields['ФИО'] ?? $fields['Руководитель'] ?? $id)),
            'inn' => $inn,
            'kpp' => $kpp,
            'status' => 'error',
            'message' => '',
            'values' => new stdClass(),
        ];
        if (!in_array(strlen($inn), [10, 12], true)) {
            $row['message'] = 'Корректный ИНН не заполнен — запрос к DaData не отправлялся.';
            $rows[$id] = $row;
            continue;
        }
        $api = docgenDadataRequest($token, $inn . ($kpp !== '' ? '/' . $kpp : ''));
        if (empty($api['ok'])) {
            $row['message'] = (string) ($api['error'] ?? 'Ошибка запроса DaData.');
            $rows[$id] = $row;
            if (!empty($api['stopBatch'])) {
                $stopBatch = true;
                $stopReason = $row['message'];
                break;
            }
            continue;
        }
        $rawSuggestions = $api['data']['suggestions'] ?? [];
        $suggestions = is_array($rawSuggestions) ? $rawSuggestions : [];
        $suggestion = docgenDadataExactParty($suggestions, $inn, $kpp);
        if ($suggestion === null) {
            $row['status'] = docgenDadataPartyIsAmbiguous($suggestions, $inn, $kpp) ? 'ambiguous' : 'not_found';
            $row['message'] = $row['status'] === 'ambiguous'
                ? 'Найдено несколько похожих записей или филиалов. Ничего не выбрано автоматически; уточните КПП.'
                : 'Точного совпадения по ИНН/КПП не найдено. Другая организация не подставлялась.';
            $rows[$id] = $row;
            continue;
        }
        $row['status'] = 'ok';
        $row['message'] = 'Данные загружены. Сопоставьте поля и сохраните карточки вручную.';
        $row['values'] = (object) docgenDadataFlattenValues($suggestion);
        $rows[$id] = $row;
        if ($id !== $ids[count($ids) - 1]) {
            usleep(100000);
        }
    }
    sendJson([
        'ok' => true,
        'fields' => docgenDadataFieldCatalog(),
        'rows' => (object) $rows,
        'processed' => count($rows),
        'total' => count($ids),
        'stop' => $stopBatch,
        'stopReason' => $stopReason,
    ]);
}

function docgenCheckManagers(): never
{
    set_time_limit(360);
    $token = docgenDadataToken();
    if ($token === '') {
        sendJson(['ok' => false, 'error' => 'Сначала сохраните API-ключ DaData в настройках.'], 422);
    }
    $ids = json_decode((string) ($_POST['selected_ids'] ?? '[]'), true);
    if (!is_array($ids)) {
        sendJson(['ok' => false, 'error' => 'Не удалось прочитать выбранные записи.'], 400);
    }
    $cleanIds = [];
    foreach ($ids as $id) {
        if (!is_scalar($id)) {
            continue;
        }
        $id = trim((string) $id);
        if ($id !== '' && strlen($id) <= 120) {
            $cleanIds[] = $id;
        }
    }
    $ids = array_values(array_unique($cleanIds));
    if ($ids === []) {
        sendJson(['ok' => false, 'error' => 'Отметьте записи для ручной сверки.'], 422);
    }
    if (count($ids) > DOCGEN_DADATA_BATCH_SIZE) {
        sendJson(['ok' => false, 'error' => 'За один запрос можно сверить не более ' . DOCGEN_DADATA_BATCH_SIZE . ' записей. Приложение отправляет выбранные записи пакетами автоматически.'], 422);
    }

    $dataset = loadDataset();
    $byId = [];
    foreach (($dataset['records'] ?? []) as $record) {
        if (is_array($record) && isset($record['id'])) {
            $byId[(string) $record['id']] = $record;
        }
    }
    $checks = docgenManagerChecks();
    $processed = 0;
    $updatedIds = [];
    $stopBatch = false;
    $stopReason = '';
    foreach ($ids as $id) {
        if (!isset($byId[$id])) {
            continue;
        }
        $record = $byId[$id];
        $fields = baseFields($record);
        $inn = preg_replace('/\\D+/', '', (string) ($fields['ИНН'] ?? '')) ?? '';
        $rawKpp = preg_replace('/\\D+/', '', (string) ($fields['КПП'] ?? '')) ?? '';
        $kpp = strlen($rawKpp) === 9 ? $rawKpp : '';
        if (!in_array(strlen($inn), [10, 12], true)) {
            $checks[$id] = docgenManagerCheckBase('invalid_inn', 'В записи отсутствует корректный ИНН; запрос в DaData не отправлялся.', $id, $inn, $kpp, $fields);
            docgenWriteJson(DOCGEN_MANAGER_CHECKS_FILE, $checks);
            $processed++;
            $updatedIds[] = $id;
            continue;
        }
        $query = $inn . ($kpp !== '' ? '/' . $kpp : '');
        $api = docgenDadataRequest($token, $query);
        if (empty($api['ok'])) {
            $checks[$id] = docgenManagerCheckBase('error', (string) ($api['error'] ?? 'Ошибка запроса DaData.'), $id, $inn, $kpp, $fields);
            docgenWriteJson(DOCGEN_MANAGER_CHECKS_FILE, $checks);
            $processed++;
            $updatedIds[] = $id;
            if (!empty($api['stopBatch'])) {
                $stopBatch = true;
                $stopReason = (string) ($api['error'] ?? 'Запрос остановлен.');
                break;
            }
            continue;
        }
        $rawSuggestions = $api['data']['suggestions'] ?? [];
        $suggestions = is_array($rawSuggestions) ? $rawSuggestions : [];
        $suggestion = docgenDadataExactParty($suggestions, $inn, $kpp);
        if ($suggestion === null) {
            if (docgenDadataPartyIsAmbiguous($suggestions, $inn, $kpp)) {
                $statusMessage = $kpp !== ''
                    ? 'DaData вернула несколько точных записей по ИНН/КПП. Сверка остановлена, проверьте реквизиты вручную.'
                    : 'По ИНН найдено несколько филиалов либо организация сообщает о филиалах, но КПП в карточке отсутствует. Сверка остановлена, укажите КПП и запустите её снова.';
                $checks[$id] = docgenManagerCheckBase('ambiguous', $statusMessage, $id, $inn, $kpp, $fields);
            } else {
                $statusMessage = $kpp !== ''
                    ? 'Точное совпадение по ИНН/КПП не найдено. Сверьте реквизиты; другая организация автоматически не выбиралась.'
                    : 'Организация с таким ИНН не найдена в ответе DaData.';
                $checks[$id] = docgenManagerCheckBase('not_found', $statusMessage, $id, $inn, $kpp, $fields);
            }
        } else {
            $checks[$id] = docgenCompareManager($record, $inn, $kpp, $suggestion);
        }
        docgenWriteJson(DOCGEN_MANAGER_CHECKS_FILE, $checks);
        $processed++;
        $updatedIds[] = $id;
        if ($processed < count($ids)) {
            usleep(100000);
        }
    }
    $selectedChecks = [];
    foreach ($ids as $id) {
        if (isset($checks[$id])) {
            $selectedChecks[$id] = $checks[$id];
        }
    }
    sendJson([
        'ok' => true,
        'checks' => (object) $selectedChecks,
        'updatedIds' => $updatedIds,
        'processed' => $processed,
        'total' => count($ids),
        'stop' => $stopBatch,
        'stopReason' => $stopReason,
    ]);
}

function docgenQueuePath(string $id): string
{
    if (!preg_match('/^[a-f0-9]{32}$/', $id)) {
        throw new RuntimeException('Идентификатор письма некорректен.');
    }
    return DOCGEN_QUEUE_DIR . '/' . $id;
}

function docgenQueueMetaPath(string $id): string
{
    return docgenQueuePath($id) . '/meta.json';
}

function docgenReadQueueItem(string $id): array
{
    $path = docgenQueueMetaPath($id);
    $meta = docgenReadJson($path, []);
    if (!$meta || (string) ($meta['id'] ?? '') !== $id) {
        throw new RuntimeException('Письмо в очереди не найдено.');
    }
    return $meta;
}

function docgenSaveQueueItem(array $meta): void
{
    $id = (string) ($meta['id'] ?? '');
    $path = docgenQueuePath($id);
    docgenWriteJson($path . '/meta.json', $meta);
    // Список перечитывается со сверки: письмо только что изменилось.
    docgenQueueList(true);
}

/**
 * Все письма очереди. На 20 000 писем это 20 000 небольших файлов, поэтому
 * список кэшируется на время одного процесса: cron за тик обращается к нему
 * несколько раз (отправка, подсчёт пачек, прогресс рассылки).
 */
function docgenQueueList(bool $fresh = false): array
{
    static $cache = null;
    if (!$fresh && is_array($cache)) {
        return $cache;
    }
    if (!is_dir(DOCGEN_QUEUE_DIR)) {
        return $cache = [];
    }
    $items = [];
    foreach (scandir(DOCGEN_QUEUE_DIR) ?: [] as $id) {
        if (!preg_match('/^[a-f0-9]{32}$/', $id)) {
            continue;
        }
        $meta = docgenReadJson(DOCGEN_QUEUE_DIR . '/' . $id . '/meta.json', []);
        if (($meta['id'] ?? '') === $id) {
            $items[] = $meta;
        }
    }
    usort($items, static fn(array $a, array $b): int => strcmp((string) ($b['createdAt'] ?? ''), (string) ($a['createdAt'] ?? '')));
    return $cache = $items;
}

/**
 * Свежая часть очереди для интерфейса. Отправка и подсчёты берут полный
 * список, но браузеру незачем получать 20 000 meta.json сразу: в таблице
 * очереди всё равно видно только последние письма.
 */
function docgenQueueRecent(int $limit = 500): array
{
    return array_slice(docgenQueueList(), 0, max(1, $limit));
}

function docgenBatchPath(string $id): string
{
    return DOCGEN_BATCH_DIR . '/' . $id;
}

function docgenBatchMeta(string $id): array
{
    if ($id === 'legacy') {
        $items = array_values(array_filter(docgenQueueList(), static fn(array $item): bool => empty($item['batchId'])));
        $state = docgenReadJson(DOCGEN_BATCH_DIR . '/legacy-status.json', []);
        return [
            'id' => 'legacy', 'name' => 'Письма без пачки', 'itemCount' => count($items), 'subject' => '',
            'status' => (string) ($state['status'] ?? 'review'),
            'mode' => (string) ($state['mode'] ?? ''),
            'createdAt' => $items[0]['createdAt'] ?? ($state['createdAt'] ?? date(DATE_ATOM)),
            'reviewedAt' => $state['reviewedAt'] ?? null,
            'priority' => (int) ($state['priority'] ?? 0),
            'resumeStatus' => (string) ($state['resumeStatus'] ?? ''),
            'sentCount' => 0, 'failedCount' => 0, 'lastError' => '',
        ];
    }
    if (preg_match('/^[a-f0-9]{32}$/', $id) !== 1) {
        return [];
    }
    $meta = docgenReadJson(docgenBatchPath($id) . '/meta.json', []);
    return ($meta['id'] ?? '') === $id ? $meta : [];
}

function docgenSaveBatch(array $batch): void
{
    $id = (string) ($batch['id'] ?? '');
    if (preg_match('/^[a-f0-9]{32}$/', $id) !== 1) {
        throw new RuntimeException('Некорректный идентификатор пачки.');
    }
    docgenEnsureDir(docgenBatchPath($id));
    docgenWriteJson(docgenBatchPath($id) . '/meta.json', $batch);
}

function docgenSaveLegacyBatchState(array $batch): void
{
    docgenEnsureDir(DOCGEN_BATCH_DIR);
    docgenWriteJson(DOCGEN_BATCH_DIR . '/legacy-status.json', [
        'status' => (string) ($batch['status'] ?? 'review'),
        'mode' => (string) ($batch['mode'] ?? ''),
        'createdAt' => (string) ($batch['createdAt'] ?? date(DATE_ATOM)),
        'reviewedAt' => $batch['reviewedAt'] ?? null,
        'priority' => (int) ($batch['priority'] ?? 0),
        'resumeStatus' => (string) ($batch['resumeStatus'] ?? ''),
    ]);
}

function docgenPersistBatch(array $batch): void
{
    if ((string) ($batch['id'] ?? '') === 'legacy') {
        docgenSaveLegacyBatchState($batch);
        return;
    }
    docgenSaveBatch($batch);
}

/**
 * Удаляет PDF и DOCX отправленного письма. meta.json остаётся: журнал
 * должен помнить, что и когда ушло. Возвращает true, только если файлов
 * действительно не осталось.
 */
function docgenCleanupSentFiles(string $dir): bool
{
    $ok = true;
    foreach (['document.pdf', 'document.docx'] as $name) {
        $path = $dir . '/' . $name;
        if (is_file($path) && !@unlink($path)) {
            $ok = false;
        }
    }
    return $ok;
}

function docgenRemoveTree(string $path): void
{
    if (is_link($path) || is_file($path)) {
        @unlink($path);
        return;
    }
    if (!is_dir($path)) {
        return;
    }
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        docgenRemoveTree($path . '/' . $entry);
    }
    @rmdir($path);
}

/** Old batches have no priority; keep their existing newest-first order. */
function docgenBatchOrder(array $a, array $b): int
{
    $priorityA = (int) ($a['priority'] ?? 0);
    $priorityB = (int) ($b['priority'] ?? 0);
    if ($priorityA !== $priorityB) {
        return $priorityA <=> $priorityB;
    }
    return strcmp((string) ($b['createdAt'] ?? ''), (string) ($a['createdAt'] ?? ''));
}

/**
 * Assign a definitive 1..N order so up/down moves are stable even for batches
 * created before priorities existed.
 */
function docgenNormalizeBatchPriorities(): array
{
    $batches = docgenBatchList();
    foreach ($batches as $index => $batch) {
        $batch['priority'] = $index + 1;
        docgenPersistBatch($batch);
        $batches[$index] = $batch;
    }
    usort($batches, 'docgenBatchOrder');
    return $batches;
}

function docgenNextBatchPriority(): int
{
    // Batches created before this field exist have priority 0; append after them.
    return count(docgenBatchList()) + 1;
}

function docgenBatchList(?string $status = null): array
{
    $batches = [];
    if (is_dir(DOCGEN_BATCH_DIR)) {
        foreach (scandir(DOCGEN_BATCH_DIR) ?: [] as $id) {
            if (preg_match('/^[a-f0-9]{32}$/', $id) !== 1) {
                continue;
            }
            $batch = docgenBatchMeta($id);
            if ($batch && ($status === null || ($batch['status'] ?? '') === $status)) {
                $batches[] = $batch;
            }
        }
    }
    $legacy = docgenBatchMeta('legacy');
    if (($legacy['itemCount'] ?? 0) > 0 && ($status === null || $status === 'review')) {
        $batches[] = $legacy;
    }
    usort($batches, 'docgenBatchOrder');
    return $batches;
}

function docgenBatchItems(string $batchId): array
{
    $items = docgenQueueList();
    if ($batchId === 'legacy') {
        return array_values(array_filter($items, static fn(array $item): bool => empty($item['batchId'])));
    }
    return array_values(array_filter($items, static fn(array $item): bool => ($item['batchId'] ?? '') === $batchId));
}

/** Mailbox limit: 1–6 letters per minute (Mail.ru blocks faster streams). */
function docgenClampPerMinute(int $value): int
{
    return max(1, min(6, $value));
}

/** Daily cap per mailbox: 0 means "no local cap", 1–300 otherwise. */
function docgenClampDailyCap(int $value): int
{
    return max(0, min(300, $value));
}

/**
 * Mailing settings. Besides the per-minute limit this keeps the "human"
 * shaping that makes a stream of letters look like normal operator work:
 * a daily cap, a sending window, jitter between letters and a pause after
 * the provider's rate-limit reply (Mail.ru answers 421 4.7.0).
 */
function docgenMailingSettings(): array
{
    $settings = docgenReadJson(DOCGEN_MAILING_SETTINGS_FILE, []);
    $limits = is_array($settings['accountLimits'] ?? null) ? $settings['accountLimits'] : [];
    $start = (string) ($settings['windowStart'] ?? '09:00');
    $end = (string) ($settings['windowEnd'] ?? '18:00');
    if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $start) !== 1) {
        $start = '09:00';
    }
    if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $end) !== 1) {
        $end = '18:00';
    }
    return [
        'lettersPerMinute' => docgenClampPerMinute((int) ($settings['lettersPerMinute'] ?? 1)),
        'accountLimits' => $limits,
        'dailyCap' => docgenClampDailyCap((int) ($settings['dailyCap'] ?? 0)),
        'windowStart' => $start,
        'windowEnd' => $end,
        'jitterSeconds' => max(0, min(300, (int) ($settings['jitterSeconds'] ?? 20))),
        'weekdaysOnly' => !empty($settings['weekdaysOnly']),
    ];
}

function docgenCronAccountLimit(string $accountId, ?array $settings = null): int
{
    $settings = $settings ?? docgenMailingSettings();
    $limits = is_array($settings['accountLimits'] ?? null) ? $settings['accountLimits'] : [];
    if (array_key_exists($accountId, $limits)) {
        $raw = (string) $limits[$accountId];
        if (ctype_digit($raw)) {
            return docgenClampPerMinute((int) $raw);
        }
    }
    return docgenClampPerMinute((int) ($settings['lettersPerMinute'] ?? 1));
}

function docgenMailingAccounts(): array
{
    $settings = docgenMailingSettings();
    $accounts = [];
    foreach (docgenSmtpPublicPayload()['accounts'] as $account) {
        $id = (string) ($account['id'] ?? '');
        $accounts[] = array_merge($account, [
            'limit' => docgenCronAccountLimit($id, $settings),
            'limitCustom' => array_key_exists($id, (array) ($settings['accountLimits'] ?? [])),
            // Quota visible next to the limit so the operator sees how much of
            // today's allowance this mailbox has already used.
            'dailyCap' => (int) ($settings['dailyCap'] ?? 0),
            'sentToday' => docgenCronSentToday($id),
        ]);
    }
    return $accounts;
}

function docgenSaveMailingSettings(): never
{
    $raw = (string) ($_POST['lettersPerMinute'] ?? '1');
    $perMinute = (int) $raw;
    // Mail.ru counts a stream faster than ~1 letter per minute as mass mailing;
    // 6 is a hard ceiling, the UI explains the safe values.
    if (!ctype_digit($raw) || $perMinute < 1 || $perMinute > 6) {
        sendJson(['ok' => false, 'error' => 'Укажите от 1 до 6 писем в минуту: почтовые сервисы считают быстрый поток массовой рассылкой.'], 422);
    }
    $dailyRaw = (string) ($_POST['dailyCap'] ?? '0');
    if (!ctype_digit($dailyRaw) || (int) $dailyRaw > 300) {
        sendJson(['ok' => false, 'error' => 'Дневной лимит: 0 (без локального ограничения) или от 1 до 300.'], 422);
    }
    $dailyCap = (int) $dailyRaw;
    $windowStart = trim((string) ($_POST['windowStart'] ?? '09:00'));
    $windowEnd = trim((string) ($_POST['windowEnd'] ?? '18:00'));
    if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $windowStart) !== 1 || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $windowEnd) !== 1) {
        sendJson(['ok' => false, 'error' => 'Окно отправки указывается как ЧЧ:ММ, например 09:00 и 18:00.'], 422);
    }
    if (strtotime('today ' . $windowEnd) <= strtotime('today ' . $windowStart)) {
        sendJson(['ok' => false, 'error' => 'Конец окна отправки должен быть позже начала (в пределах одного дня).'], 422);
    }
    $jitterRaw = (string) ($_POST['jitterSeconds'] ?? '20');
    if (!ctype_digit($jitterRaw) || (int) $jitterRaw > 300) {
        sendJson(['ok' => false, 'error' => 'Случайная задержка между письмами: от 0 до 300 секунд.'], 422);
    }
    $jitter = (int) $jitterRaw;
    $existingLimits = docgenMailingSettings()['accountLimits'];
    $limits = $existingLimits;
    if (array_key_exists('accountLimits', $_POST)) {
        $posted = $_POST['accountLimits'];
        if (!is_array($posted)) {
            sendJson(['ok' => false, 'error' => 'Некорректный список лимитов ящиков.'], 422);
        }
        $knownIds = array_column(docgenSmtpAccountStore()['accounts'], 'id');
        $limits = [];
        foreach ($posted as $accountId => $value) {
            $accountId = (string) $accountId;
            if (!in_array($accountId, $knownIds, true)) {
                sendJson(['ok' => false, 'error' => 'Неизвестный SMTP-ящик в лимитах: ' . $accountId], 422);
            }
            $text = (string) $value;
            $limit = (int) $text;
            if (!ctype_digit($text) || $limit < 1 || $limit > 6) {
                sendJson(['ok' => false, 'error' => 'Для каждого ящика укажите от 1 до 6 писем в минуту.'], 422);
            }
            $limits[$accountId] = $limit;
        }
    }
    $settings = [
        'lettersPerMinute' => $perMinute,
        'accountLimits' => $limits,
        'dailyCap' => $dailyCap,
        'windowStart' => $windowStart,
        'windowEnd' => $windowEnd,
        'jitterSeconds' => $jitter,
        'weekdaysOnly' => !empty($_POST['weekdaysOnly']),
    ];
    try {
        docgenWriteJson(DOCGEN_MAILING_SETTINGS_FILE, $settings);
    } catch (Throwable $e) {
        sendJson(['ok' => false, 'error' => $e->getMessage()], 500);
    }
    sendJson(['ok' => true, 'settings' => $settings, 'accounts' => docgenMailingAccounts()]);
}

/**
 * Назначить ящик пачке и всем её письмам. Вызывается только на этапе проверки
 * пачки: до этого очередь существует без отправителя и его можно выбрать
 * спокойно, зная, сколько писем и кому уйдёт.
 */
function docgenAssignBatchAccount(string $batchId, string $accountId): array
{
    $store = docgenSmtpAccountStore();
    if (!in_array($accountId, array_column($store['accounts'], 'id'), true)) {
        throw new RuntimeException('Выберите SMTP-ящик из списка: он определяет отправителя писем.');
    }
    $account = docgenSmtpAccount($accountId);
    foreach (docgenBatchItems($batchId) as $item) {
        if (($item['status'] ?? '') === 'sent') {
            continue;
        }
        $item['smtpAccountId'] = (string) $account['id'];
        $item['smtpAccountLabel'] = (string) ($account['label'] ?? '');
        docgenSaveQueueItem($item);
    }
    return $account;
}

function docgenReviewBatch(): never
{
    $batchId = trim((string) ($_POST['batch_id'] ?? ''));
    $mode = (string) ($_POST['mode'] ?? '');
    $accountId = trim((string) ($_POST['smtp_account_id'] ?? ''));
    if (!in_array($mode, ['manual', 'auto'], true)) {
        sendJson(['ok' => false, 'error' => 'Выберите режим очереди.'], 422);
    }
    if ((string) ($_POST['confirmed'] ?? '') !== '1') {
        sendJson(['ok' => false, 'error' => 'Подтвердите, что проверили все письма пачки.'], 422);
    }
    $batch = docgenBatchMeta($batchId);
    if (!$batch || ($batch['status'] ?? '') !== 'review') {
        sendJson(['ok' => false, 'error' => 'Пачка не найдена или уже передана в очередь.'], 404);
    }
    $items = docgenBatchItems($batchId);
    if (!$items) {
        sendJson(['ok' => false, 'error' => 'В пачке нет писем.'], 422);
    }
    // Очередь уже сформирована — теперь выбираем ящик, из которого пойдут письма.
    try {
        $account = docgenAssignBatchAccount($batchId, $accountId);
    } catch (Throwable $e) {
        sendJson(['ok' => false, 'error' => $e->getMessage()], 422);
    }
    $items = docgenBatchItems($batchId);
    if ($mode === 'auto') {
        $broken = 0;
        foreach ($items as $item) {
            $dir = docgenQueuePath((string) $item['id']);
            if (docgenEmailAddresses((string) ($item['to'] ?? '')) === []
                || !is_file($dir . '/document.pdf')
                || filesize($dir . '/document.pdf') === 0) {
                $broken++;
            }
        }
        if ($broken > 0) {
            sendJson(['ok' => false, 'error' => 'В ' . $broken . ' письмах нет получателя или PDF. Исправьте их перед автоотправкой.'], 422);
        }
        $missingText = 0;
        foreach ($items as $item) {
            if (trim((string) ($item['bodyHtml'] ?? '')) !== '' && trim((string) ($item['body'] ?? '')) === '') {
                $missingText++;
            }
        }
        if ($missingText > 0) {
            sendJson(['ok' => false, 'error' => 'В ' . $missingText . ' письмах с HTML-дизайном нет текстовой версии. Без неё письмо нельзя отправить как multipart/alternative — заполните текст в карточке письма.'], 422);
        }
    }
    $batch['status'] = $mode === 'auto' ? 'scheduled' : 'manual';
    $batch['mode'] = $mode;
    $batch['reviewedAt'] = date(DATE_ATOM);
    $batch['updatedAt'] = date(DATE_ATOM);
    $batch['smtpAccountId'] = (string) $account['id'];
    $batch['smtpAccountLabel'] = (string) ($account['label'] ?? '');
    foreach ($items as $item) {
        if (($item['status'] ?? '') !== 'queued') {
            continue;
        }
        if ($mode === 'auto') {
            $item['status'] = 'scheduled';
        }
        $item['batchReviewedAt'] = $batch['reviewedAt'];
        docgenSaveQueueItem($item);
    }
    if ($batchId !== 'legacy') {
        docgenSaveBatch($batch);
    } else {
        docgenSaveLegacyBatchState($batch);
    }
    sendJson([
        'ok' => true,
        'batch' => $batch,
        'itemCount' => count($items),
        'account' => ['id' => (string) $account['id'], 'label' => (string) ($account['label'] ?? ''), 'fromEmail' => (string) ($account['fromEmail'] ?? '')],
    ]);
}

/**
 * Сменить ящик у пачки, которая ещё не начала отправляться. Нужно, когда
 * оператор поставил пачку в очередь, а потом передумал насчёт отправителя.
 */
function docgenChangeBatchAccount(): never
{
    $batchId = trim((string) ($_POST['batch_id'] ?? ''));
    $accountId = trim((string) ($_POST['smtp_account_id'] ?? ''));
    $batch = docgenBatchMeta($batchId);
    if (!$batch) {
        sendJson(['ok' => false, 'error' => 'Пачка не найдена.'], 404);
    }
    if (!in_array(($batch['status'] ?? ''), ['review', 'manual', 'scheduled', 'paused'], true)) {
        sendJson(['ok' => false, 'error' => 'Ящик можно менять только до начала отправки пачки.'], 409);
    }
    try {
        $account = docgenAssignBatchAccount($batchId, $accountId);
    } catch (Throwable $e) {
        sendJson(['ok' => false, 'error' => $e->getMessage()], 422);
    }
    if ($batchId !== 'legacy') {
        $batch['smtpAccountId'] = (string) $account['id'];
        $batch['smtpAccountLabel'] = (string) ($account['label'] ?? '');
        $batch['updatedAt'] = date(DATE_ATOM);
        docgenSaveBatch($batch);
    }
    sendJson([
        'ok' => true,
        'batch' => $batch,
        'account' => ['id' => (string) $account['id'], 'label' => (string) ($account['label'] ?? ''), 'fromEmail' => (string) ($account['fromEmail'] ?? '')],
        'message' => 'Письма пачки будут отправлены из ящика «' . (string) ($account['label'] ?? $account['id']) . '».',
    ]);
}

function docgenCancelBatch(): never
{
    $batch = docgenBatchMeta(trim((string) ($_POST['batch_id'] ?? '')));
    if (!$batch || !in_array(($batch['status'] ?? ''), ['manual', 'scheduled', 'sending', 'paused'], true)) {
        sendJson(['ok' => false, 'error' => 'Пачку нельзя остановить.'], 404);
    }
    foreach (docgenBatchItems((string) $batch['id']) as $item) {
        if (in_array(($item['status'] ?? ''), ['sent', 'cancelled'], true)) {
            continue;
        }
        $item['status'] = 'cancelled';
        $item['lastError'] = 'Пачка остановлена оператором.';
        docgenSaveQueueItem($item);
    }
    $batch['status'] = 'cancelled';
    $batch['updatedAt'] = date(DATE_ATOM);
    if ($batch['id'] !== 'legacy') {
        docgenSaveBatch($batch);
    } else {
        docgenSaveLegacyBatchState($batch);
    }
    sendJson(['ok' => true, 'batch' => $batch]);
}

function docgenRetryBatch(): never
{
    $batch = docgenBatchMeta(trim((string) ($_POST['batch_id'] ?? '')));
    if (!$batch || !in_array(($batch['status'] ?? ''), ['done', 'cancelled', 'scheduled', 'manual', 'sending', 'paused'], true)) {
        sendJson(['ok' => false, 'error' => 'Для этой пачки повтор недоступен.'], 404);
    }
    $mode = ($batch['mode'] ?? 'manual') === 'auto' ? 'auto' : 'manual';
    $retried = 0;
    foreach (docgenBatchItems((string) $batch['id']) as $item) {
        if (($item['status'] ?? '') !== 'failed') {
            continue;
        }
        $item['status'] = $mode === 'auto' ? 'scheduled' : 'queued';
        $item['lastError'] = '';
        unset($item['failedAt'], $item['sendStartedAt']);
        docgenSaveQueueItem($item);
        $retried++;
    }
    $batch['status'] = $mode === 'auto' ? 'scheduled' : 'manual';
    $batch['updatedAt'] = date(DATE_ATOM);
    if ($batch['id'] !== 'legacy') {
        docgenSaveBatch($batch);
    } else {
        docgenSaveLegacyBatchState($batch);
    }
    sendJson(['ok' => true, 'batch' => $batch, 'retried' => $retried]);
}

function docgenPauseBatch(): never
{
    $batch = docgenBatchMeta(trim((string) ($_POST['batch_id'] ?? '')));
    if (!$batch || !in_array(($batch['status'] ?? ''), ['manual', 'scheduled'], true)) {
        sendJson(['ok' => false, 'error' => 'Пачку можно поставить на паузу только из ручной очереди или расписания.'], 404);
    }
    $previous = (string) $batch['status'];
    $batch['resumeStatus'] = $previous;
    $batch['status'] = 'paused';
    $batch['pausedAt'] = date(DATE_ATOM);
    $batch['updatedAt'] = date(DATE_ATOM);
    foreach (docgenBatchItems((string) $batch['id']) as $item) {
        if (!in_array(($item['status'] ?? ''), ['queued', 'scheduled'], true)) {
            continue;
        }
        $item['resumeItemStatus'] = (string) $item['status'];
        $item['status'] = 'paused';
        $item['lastError'] = '';
        docgenSaveQueueItem($item);
    }
    docgenPersistBatch($batch);
    sendJson(['ok' => true, 'batch' => $batch]);
}

function docgenResumeBatch(): never
{
    $batch = docgenBatchMeta(trim((string) ($_POST['batch_id'] ?? '')));
    if (!$batch || ($batch['status'] ?? '') !== 'paused') {
        sendJson(['ok' => false, 'error' => 'Пачка не на паузе.'], 404);
    }
    $mode = ($batch['mode'] ?? 'manual') === 'auto' ? 'auto' : 'manual';
    $resumeStatus = ($batch['resumeStatus'] ?? '') === 'manual' ? 'manual' : ($mode === 'auto' ? 'scheduled' : 'manual');
    $batch['status'] = $resumeStatus;
    $batch['resumeStatus'] = '';
    $batch['updatedAt'] = date(DATE_ATOM);
    unset($batch['pausedAt']);
    foreach (docgenBatchItems((string) $batch['id']) as $item) {
        if (($item['status'] ?? '') !== 'paused') {
            continue;
        }
        $itemStatus = ($item['resumeItemStatus'] ?? '') === 'queued' ? 'queued' : ($mode === 'auto' ? 'scheduled' : 'queued');
        if ($mode === 'auto' && ($item['resumeItemStatus'] ?? '') === 'queued') {
            $itemStatus = 'scheduled';
        }
        $item['status'] = $itemStatus;
        unset($item['resumeItemStatus']);
        docgenSaveQueueItem($item);
    }
    docgenPersistBatch($batch);
    sendJson(['ok' => true, 'batch' => $batch]);
}

function docgenDeleteBatch(): never
{
    $batch = docgenBatchMeta(trim((string) ($_POST['batch_id'] ?? '')));
    if (!$batch) {
        sendJson(['ok' => false, 'error' => 'Пачка не найдена.'], 404);
    }
    if (($batch['status'] ?? '') === 'sending') {
        sendJson(['ok' => false, 'error' => 'Пачка сейчас отправляется. Дождитесь завершения текущего письма.'], 409);
    }
    if ((string) ($_POST['confirm'] ?? '') !== '1') {
        sendJson(['ok' => false, 'error' => 'Подтвердите удаление пачки и всех её писем.'], 422);
    }
    foreach (docgenBatchItems((string) $batch['id']) as $item) {
        docgenRemoveTree(docgenQueuePath((string) $item['id']));
    }
    if ((string) $batch['id'] === 'legacy') {
        @unlink(DOCGEN_BATCH_DIR . '/legacy-status.json');
    } else {
        docgenRemoveTree(docgenBatchPath((string) $batch['id']));
    }
    sendJson(['ok' => true, 'deleted' => (string) $batch['id']]);
}

function docgenMoveBatch(): never
{
    $id = trim((string) ($_POST['batch_id'] ?? ''));
    $direction = (string) ($_POST['direction'] ?? '');
    if (!in_array($direction, ['up', 'down'], true)) {
        sendJson(['ok' => false, 'error' => 'Укажите направление перемещения.'], 422);
    }
    $batches = docgenNormalizeBatchPriorities();
    $index = -1;
    foreach ($batches as $position => $batch) {
        if ((string) ($batch['id'] ?? '') === $id) {
            $index = $position;
            break;
        }
    }
    if ($index < 0) {
        sendJson(['ok' => false, 'error' => 'Пачка не найдена.'], 404);
    }
    $other = $direction === 'up' ? $index - 1 : $index + 1;
    if (!isset($batches[$other])) {
        sendJson(['ok' => false, 'error' => 'Пачка уже крайняя в этом направлении.'], 422);
    }
    $current = $batches[$index];
    $neighbor = $batches[$other];
    $currentPriority = (int) $current['priority'];
    $current['priority'] = (int) $neighbor['priority'];
    $neighbor['priority'] = $currentPriority;
    docgenPersistBatch($current);
    docgenPersistBatch($neighbor);
    sendJson(['ok' => true, 'moved' => $id, 'direction' => $direction]);
}

function docgenRegisterDownload(string $sourcePath, string $filename, string $format, int $created, int $skipped): string
{
    if (!in_array($format, ['zip', 'docx', 'pdf'], true)) {
        throw new RuntimeException('Формат скачивания не поддерживается.');
    }
    docgenEnsureDir(DOWNLOADS_DIR);
    $id = bin2hex(random_bytes(16));
    $dir = DOWNLOADS_DIR . '/' . $id;
    docgenEnsureDir($dir);
    $stored = $dir . '/payload.' . $format;
    if (!copy($sourcePath, $stored)) {
        cleanupTree($dir);
        throw new RuntimeException('Не удалось сохранить сформированный файл для скачивания.');
    }
    docgenWriteJson($dir . '/meta.json', [
        'format' => $format,
        'filename' => safeFilename($filename),
        'created' => $created,
        'skipped' => $skipped,
        'expiresAt' => time() + DOCGEN_DOWNLOAD_TTL_SECONDS,
    ]);
    return '?action=download&id=' . $id;
}

function docgenStreamDownload(): never
{
    $id = (string) ($_GET['id'] ?? '');
    if (!preg_match('/^[a-f0-9]{32}$/', $id)) {
        sendJson(['ok' => false, 'error' => 'Ссылка на результат некорректна.'], 400);
    }
    $dir = DOWNLOADS_DIR . '/' . $id;
    $meta = docgenReadJson($dir . '/meta.json', []);
    if (!$meta || (int) ($meta['expiresAt'] ?? 0) < time()) {
        cleanupTree($dir);
        sendJson(['ok' => false, 'error' => 'Ссылка на результат истекла или файл удалён. Сформируйте документы снова.'], 410);
    }
    $format = (string) ($meta['format'] ?? '');
    if (!in_array($format, ['zip', 'docx', 'pdf'], true)) {
        sendJson(['ok' => false, 'error' => 'Неизвестный формат результата.'], 500);
    }
    $path = $dir . '/payload.' . $format;
    if (!is_file($path)) {
        sendJson(['ok' => false, 'error' => 'Файл результата не найден.'], 404);
    }
    $mime = match ($format) {
        'pdf' => 'application/pdf',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        default => 'application/zip',
    };
    $fallback = match ($format) {'pdf' => 'document.pdf', 'docx' => 'document.docx', default => 'documents.zip'};
    $filename = safeFilename((string) ($meta['filename'] ?? $fallback));
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: ' . $mime);
    header('Content-Disposition: attachment; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');
    readfile($path);
    exit;
}

function docgenQueueFile(): never
{
    $id = (string) ($_GET['id'] ?? '');
    $format = (string) ($_GET['format'] ?? 'pdf');
    if (!preg_match('/^[a-f0-9]{32}$/', $id) || !in_array($format, ['pdf', 'docx'], true)) {
        sendJson(['ok' => false, 'error' => 'Параметры файла очереди некорректны.'], 400);
    }
    try {
        $meta = docgenReadQueueItem($id);
    } catch (Throwable $e) {
        sendJson(['ok' => false, 'error' => $e->getMessage()], 404);
    }
    if ($format === 'pdf' && (string) ($_GET['design'] ?? '') === '1') {
        // The letter design preview is an HTML page, not the PDF attachment:
        // it must open even when this letter has no PDF (for example, when the
        // document conversion failed but the design is being checked).
        if (trim((string) ($meta['bodyHtml'] ?? '')) === '') {
            sendJson(['ok' => false, 'error' => 'У этого письма нет HTML-дизайна.'], 404);
        }
        header('Content-Type: text/html; charset=utf-8');
        header('Content-Disposition: inline; filename="design.html"');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo docgenLetterHtmlPreview((string) $meta['bodyHtml']);
        exit;
    }
    $path = docgenQueuePath($id) . '/document.' . $format;
    if (!is_file($path)) {
        sendJson(['ok' => false, 'error' => 'Файл документа не найден.'], 404);
    }
    $inline = (string) ($_GET['inline'] ?? '') === '1';
    $mime = $format === 'pdf' ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
    $name = safeFilename((string) ($meta['filename'] ?? 'document')) . '.' . $format;
    header('Content-Type: ' . $mime);
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="document.' . $format . '"; filename*=UTF-8\'\'' . rawurlencode($name));
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    readfile($path);
    exit;
}

function docgenConvertToPdf(array $inputPaths, string $outputDir, string $profileDir): array
{
    if (!$inputPaths) {
        return ['ok' => false, 'error' => 'Нет сформированных документов для PDF-конвертации.'];
    }
    $binary = trim((string) (getenv('DOCGEN_LIBREOFFICE_BIN') ?: 'libreoffice'));
    if ($binary === '') {
        $binary = 'libreoffice';
    }
    docgenEnsureDir($outputDir);
    docgenEnsureDir($profileDir);
    $command = [
        $binary,
        '-env:UserInstallation=file://' . $profileDir,
        '--headless',
        '--convert-to',
        'pdf',
        '--outdir',
        $outputDir,
    ];
    foreach ($inputPaths as $path) {
        $command[] = $path;
    }
    $pipes = [];
    $process = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
    if (!is_resource($process)) {
        return ['ok' => false, 'error' => 'Не удалось запустить LibreOffice. Установите libreoffice-writer.'];
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $stdout = '';
    $stderr = '';
    $started = microtime(true);
    $exitCode = -1;
    do {
        $stdout .= (string) stream_get_contents($pipes[1]);
        $stderr .= (string) stream_get_contents($pipes[2]);
        $status = proc_get_status($process);
        if (!$status['running']) {
            $exitCode = (int) $status['exitcode'];
            break;
        }
        if (microtime(true) - $started > 180) {
            proc_terminate($process, 15);
            usleep(500000);
            $status = proc_get_status($process);
            if ($status['running']) {
                proc_terminate($process, 9);
            }
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
            return ['ok' => false, 'error' => 'PDF-конвертация превысила лимит 180 секунд.'];
        }
        usleep(100000);
    } while (true);
    $stdout .= (string) stream_get_contents($pipes[1]);
    $stderr .= (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $closedCode = proc_close($process);
    if ($exitCode < 0) {
        $exitCode = $closedCode;
    }
    $missing = [];
    foreach ($inputPaths as $path) {
        $pdf = $outputDir . '/' . pathinfo($path, PATHINFO_FILENAME) . '.pdf';
        if (!is_file($pdf) || filesize($pdf) === 0) {
            $missing[] = basename($path);
        }
    }
    return [
        'ok' => $missing === [],
        'error' => $missing === [] ? '' : 'Не удалось создать PDF для: ' . implode(', ', array_slice($missing, 0, 8)) . (($exitCode !== 0) ? ' (код LibreOffice ' . $exitCode . ')' : '') . '. ' . trim($stderr . ' ' . $stdout),
        'missing' => $missing,
        'output' => trim($stdout . ' ' . $stderr),
    ];
}

function docgenBuildDocumentSource(array $template, array $templateInfo, array $values, string $sourcePath): void
{
    // Отключённые оператором переменные не подставляются: код вырезается.
    // Значения по ним уже отфильтрованы в docgenGenerate().
    $excluded = (array) ($templateInfo['excluded'] ?? []);
    if ($template['type'] === 'docx') {
        if ($excluded !== []) {
            // Правку делаем на копии: исходный шаблон остаётся нетронутым,
            // а мусор вокруг кода (скобки, запятые) убираем до подстановки.
            if (!copy((string) $template['path'], $sourcePath)) {
                throw new RuntimeException('Не удалось скопировать шаблон для правки.');
            }
            docgenStripExcludedFromDocx($sourcePath, $excluded);
            $processor = new \PhpOffice\PhpWord\TemplateProcessor($sourcePath);
        } else {
            $processor = new \PhpOffice\PhpWord\TemplateProcessor((string) $template['path']);
        }
        $syntax = (string) ($templateInfo['syntax'] ?? 'phpword');
        if ($syntax === 'mixed') {
            throw new RuntimeException('В одном DOCX смешаны переменные {поле} и ${поле}. Оставьте один формат.');
        }
        $macroOpen = $syntax === 'filldocuments' ? '{' : '${';
        $processor->setMacroChars($macroOpen, '}');
        foreach ($values as $key => $value) {
            if (in_array((string) $key, $excluded, true)) {
                continue;
            }
            $processor->setValue((string) $key, (string) $value);
        }
        $processor->saveAs($sourcePath);
        unset($processor);
        return;
    }
    $html = docgenSanitizeHtml((string) ($template['content'] ?? file_get_contents((string) $template['path'])));
    if ($excluded !== []) {
        $html = docgenStripExcludedCodes($html, $excluded);
    }
    $html = docgenReplaceCodes($html, $values, true);
    if (file_put_contents($sourcePath, $html, LOCK_EX) === false) {
        throw new RuntimeException('Не удалось записать HTML-документ.');
    }
}

function docgenManualFullName(array $fields): string
{
    $manual = trim((string) ($fields['Полное наименование'] ?? ''));
    if ($manual !== '') {
        return $manual;
    }
    return trim((string) ($fields['Наименование (ЕГРЮЛ/лист)'] ?? ''));
}

function docgenTemplateBaseName(string $name): string
{
    $base = pathinfo($name, PATHINFO_FILENAME);
    return $base !== '' ? $base : $name;
}

function docgenGenerate(): never
{
    set_time_limit(300);
    cleanupExpiredDownloads();
    docgenCleanupOldProgress();
    $dataset = loadDataset();
    $byId = [];
    foreach (($dataset['records'] ?? []) as $record) {
        if (isset($record['id'])) {
            $byId[(string) $record['id']] = $record;
        }
    }
    $ids = json_decode((string) ($_POST['selected_ids'] ?? '[]'), true);
    if (!is_array($ids)) {
        sendJson(['ok' => false, 'error' => 'Не удалось прочитать выбранные записи.'], 400);
    }
    $ids = array_values(array_unique(array_filter(array_map('strval', $ids), static fn(string $id): bool => $id !== '')));
    if (!$ids) {
        sendJson(['ok' => false, 'error' => 'Сначала отметьте хотя бы одну запись.'], 422);
    }
    if (count($ids) > MAX_ROWS_PER_RUN) {
        sendJson(['ok' => false, 'error' => 'За один запуск можно обработать не более ' . MAX_ROWS_PER_RUN . ' записей. Разделите пакет.'], 422);
    }
    $progressToken = trim((string) ($_POST['progress_token'] ?? ''));
    if (preg_match('/^[a-f0-9]{32}$/', $progressToken) !== 1) {
        $progressToken = '';
    }
    $totalSteps = count($ids);
    $progress = static function (string $stage, int $done, string $message, string $card = '') use ($progressToken, $totalSteps): void {
        if ($progressToken !== '') {
            docgenProgressWrite($progressToken, $stage, $done, $totalSteps, $message, $card);
        }
    };
    $progress('template', 0, 'Проверяем шаблон и переменные…');
    try {
        $template = docgenResolveTemplate();
        $templateInfo = docgenScanTemplate($template);
    } catch (Throwable $e) {
        sendJson(['ok' => false, 'error' => $e->getMessage()], 422);
    }
    if (($templateInfo['syntax'] ?? '') === 'mixed') {
        sendJson(['ok' => false, 'error' => 'В DOCX смешаны переменные {поле} и ${поле}. Оставьте один формат.'], 422);
    }
    if (empty($templateInfo['fields'])) {
        sendJson(['ok' => false, 'error' => 'В шаблоне не найдены коды полей.'], 422);
    }
    // Отключённые переменные не требуют данных: их коды вырезаются из документа.
    $excluded = docgenExcludedFromRequest($template);
    $excluded = array_values(array_intersect($excluded, (array) $templateInfo['fields']));
    $requiredFields = array_values(array_diff((array) $templateInfo['fields'], $excluded));
    $templateInfo['excluded'] = $excluded;
    if ($requiredFields === [] && $excluded !== []) {
        sendJson(['ok' => false, 'error' => 'Все переменные шаблона отключены. Оставьте хотя бы одну или загрузите другой DOCX.'], 422);
    }
    $overrides = json_decode((string) ($_POST['overrides'] ?? '{}'), true);
    if (!is_array($overrides)) {
        $overrides = [];
    }
    docgenEnsureDir(DOCGEN_STORAGE_DIR);
    $workRoot = DOCGEN_STORAGE_DIR . '/tmp';
    docgenEnsureDir($workRoot);
    $jobDir = $workRoot . '/' . bin2hex(random_bytes(16));
    docgenEnsureDir($jobDir);
    $sourceDir = $jobDir . '/sources';
    $pdfDir = $jobDir . '/pdf';
    docgenEnsureDir($sourceDir);
    docgenEnsureDir($pdfDir);

    $errors = [];
    $prepared = [];
    $sourceNumber = 0;
    $processed = 0;
    $progress('documents', 0, 'Готовим документы по карточкам…');
    foreach ($ids as $id) {
        $processed++;
        if (!isset($byId[$id])) {
            $errors[] = ['id' => $id, 'region' => '', 'reason' => 'Запись не найдена в наборе.'];
            continue;
        }
        $record = $byId[$id];
        $sourceNumber++;
        $extension = $template['type'] === 'docx' ? 'docx' : 'html';
        $sourcePath = $sourceDir . '/doc_' . str_pad((string) $sourceNumber, 4, '0', STR_PAD_LEFT) . '.' . $extension;
        try {
            $fields = docgenPrepareDocument($record, $template, $templateInfo, $requiredFields, $overrides, $sourcePath);
            $cardLabel = trim((string) ($fields['Наименование (ЕГРЮЛ/лист)'] ?? $fields['ФИО'] ?? $fields['Руководитель'] ?? $id));
            if ((string) ($fields['Регион'] ?? '') !== '') {
                $cardLabel = (string) $fields['Регион'] . ' · ' . $cardLabel;
            }
            $progress('documents', $processed, 'Карточка ' . $processed . '/' . $totalSteps . ' — документ готов', $cardLabel);
            $prepared[] = ['id' => $id, 'record' => $record, 'fields' => $fields, 'sourcePath' => $sourcePath, 'number' => $sourceNumber];
        } catch (InvalidArgumentException $e) {
            $errors[] = ['id' => $id, 'region' => (string) (baseFields($record)['Регион'] ?? ''), 'reason' => $e->getMessage()];
        } catch (Throwable $e) {
            $errors[] = ['id' => $id, 'region' => (string) (baseFields($record)['Регион'] ?? ''), 'reason' => 'Ошибка генерации документа: ' . $e->getMessage()];
        }
    }
    if (!$prepared) {
        $summary = array_map(static fn(array $item): string => ($item['region'] !== '' ? $item['region'] . ': ' : '') . ($item['id'] ?? '') . ' — ' . $item['reason'], $errors);
        cleanupTree($jobDir);
        sendJson(['ok' => false, 'error' => 'Не удалось подготовить документы.', 'details' => $summary], 422);
    }
    $sourcePaths = array_column($prepared, 'sourcePath');
    $progress('pdf', 0, 'Конвертируем ' . count($sourcePaths) . ' документов в PDF…');
    $conversion = docgenConvertToPdf($sourcePaths, $pdfDir, $jobDir . '/lo-profile');
    if (!empty($conversion['missing'])) {
        $missingSet = array_fill_keys($conversion['missing'], true);
        foreach ($prepared as $item) {
            if (isset($missingSet[basename($item['sourcePath'])])) {
                $errors[] = ['id' => $item['id'], 'region' => (string) ($item['fields']['Регион'] ?? ''), 'reason' => $conversion['error'] ?: 'Не удалось сформировать PDF.'];
            }
        }
    }
    if (empty($conversion['ok']) && empty($conversion['missing'])) {
        foreach ($prepared as $item) {
            $errors[] = ['id' => $item['id'], 'region' => (string) ($item['fields']['Регион'] ?? ''), 'reason' => $conversion['error'] ?: 'Ошибка PDF-конвертации.'];
        }
    }

    $batchId = bin2hex(random_bytes(16));
    docgenEnsureDir(docgenBatchPath($batchId));
    $sourceNames = [];
    foreach ($ids as $selectedId) {
        if (isset($byId[$selectedId])) {
            $sourceNames[(string) ($byId[$selectedId]['source'] ?? '')] = true;
        }
    }
    $sourceNames = array_values(array_filter(array_keys($sourceNames), static fn(string $name): bool => $name !== ''));
    $batchName = count($sourceNames) === 1 ? $sourceNames[0] : (count($sourceNames) > 1 ? 'Несколько наборов' : 'Все наборы');
    $batchSubject = '';
    $queueCreated = 0;
    $downloadedDocuments = 0;
    $archivePath = $jobDir . '/Пакет_документов.zip';
    $archive = new ZipArchive();
    if ($archive->open($archivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        cleanupTree($jobDir);
        sendJson(['ok' => false, 'error' => 'Не удалось собрать ZIP с документами.'], 500);
    }
    $usedArchiveNames = [];
    // Настройки письма (тема, получатели, дизайн) общие для всей пачки.
    [$letter, $letterTemplateId] = docgenLetterForTemplate($template);
    $queuedStep = 0;
    foreach ($prepared as $item) {
        $queuedStep++;
        $sourcePath = $item['sourcePath'];
        $pdfPath = $pdfDir . '/' . pathinfo($sourcePath, PATHINFO_FILENAME) . '.pdf';
        $region = (string) ($item['fields']['Регион'] ?? '');
        $progress('queue', $queuedStep, 'Очередь ' . $queuedStep . '/' . $totalSteps . ' — ' . $region, (string) ($item['id'] ?? ''));
        try {
            $queued = docgenQueueLetter($item, $template, $letter, $letterTemplateId, $pdfPath, $batchId);
            $queueCreated++;
            if ($batchSubject === '') {
                $batchSubject = trim((string) (docgenReadQueueItem($queued['id'])['subject'] ?? ''));
            }
            docgenAddToArchive($archive, $usedArchiveNames, $queued, $template);
            $downloadedDocuments++;
        } catch (Throwable $e) {
            $errors[] = ['id' => $item['id'], 'region' => $region, 'reason' => $e->getMessage()];
        }
    }
    if ($errors) {
        $lines = ['Результат формирования PDF и писем', 'Поставлено в очередь: ' . $queueCreated, 'Пропущено/ошибок: ' . count($errors), ''];
        foreach ($errors as $error) {
            $lines[] = ($error['region'] !== '' ? $error['region'] . ' · ' : '') . ($error['id'] ?? '') . ' — ' . $error['reason'];
        }
        $archive->addFromString('Отчет_по_ошибкам.txt', implode("\r\n", $lines));
    }
    $archive->close();
    if ($queueCreated === 0) {
        $summary = array_map(static fn(array $item): string => ($item['region'] !== '' ? $item['region'] . ': ' : '') . ($item['id'] ?? '') . ' — ' . $item['reason'], $errors);
        @rmdir(docgenBatchPath($batchId));
        cleanupTree($jobDir);
        sendJson(['ok' => false, 'error' => 'Ни один PDF не попал в очередь. Проверьте LibreOffice и обязательные поля.', 'details' => $summary], 422);
    }
    $downloadUrl = '';
    if (is_file($archivePath) && filesize($archivePath) > 0) {
        try {
            $downloadUrl = docgenRegisterDownload($archivePath, 'Пакет_документов_' . date('Ymd_His') . '.zip', 'zip', $downloadedDocuments, count($errors));
        } catch (Throwable $e) {
            $errors[] = ['id' => '', 'region' => '', 'reason' => $e->getMessage()];
        }
    }
    // Multipart/alternative: the text part is mandatory, so a generated-only
    // fallback must be visible while the batch is reviewed.
    $htmlFallbackCount = 0;
    $htmlLettersCount = 0;
    foreach (docgenQueueList() as $queuedLetter) {
        if ((string) ($queuedLetter['batchId'] ?? '') !== $batchId || trim((string) ($queuedLetter['bodyHtml'] ?? '')) === '') {
            continue;
        }
        $htmlLettersCount++;
        if (!empty($queuedLetter['htmlFallback'])) {
            $htmlFallbackCount++;
        }
    }
    cleanupTree($jobDir);
    $progress('done', $totalSteps, 'Готово: ' . $queueCreated . ' писем в очереди, ошибок/пропусков ' . count($errors) . '.');
    if ($progressToken !== '') {
        docgenProgressClear($progressToken);
    }
    docgenSaveBatch([
        'id' => $batchId,
        'name' => mb_substr($batchName, 0, 160, 'UTF-8'),
        'itemCount' => $queueCreated,
        'subject' => $batchSubject,
        'status' => 'review',
        'mode' => '',
        'priority' => docgenNextBatchPriority(),
        'createdAt' => date(DATE_ATOM),
        'reviewedAt' => null,
        'smtpAccountId' => '',
        'smtpAccountLabel' => '',
        'sentCount' => 0,
        'failedCount' => 0,
        'lastError' => '',
    ]);
    sendJson([
        'ok' => true,
        'downloadUrl' => $downloadUrl,
        'filename' => 'Пакет_документов.zip',
        'batchId' => $batchId,
        'created' => $queueCreated,
        'documents' => $downloadedDocuments,
        'skipped' => count($errors),
        'details' => array_slice(array_map(static fn(array $item): string => ($item['region'] !== '' ? $item['region'] . ': ' : '') . ($item['id'] ?? '') . ' — ' . $item['reason'], $errors), 0, 12),
        'htmlLetters' => $htmlLettersCount,
        'htmlTextFallback' => $htmlFallbackCount,
        'queueUrl' => '#emailQueue',
    ]);
}

/**
 * Настройки письма для шаблона: тема, получатели, текст и HTML-дизайн.
 * Один шаблон = документ + его собственное оформление письма. Шаблон без
 * сохранённой копии берёт общие значения. Одноразовый DOCX без сохранённого
 * шаблона всё равно должен получить дизайн, набранный в этом окне.
 */
function docgenLetterForTemplate(array $template): array
{
    $letterTemplateId = (string) ($template['id'] ?? '');
    if ($letterTemplateId === '__upload__' || $letterTemplateId === 'sample-docx') {
        $letterTemplateId = '';
    }
    $letter = docgenTemplateLetterSettings($letterTemplateId);
    if ($letterTemplateId === '' && (string) ($template['id'] ?? '') === '__upload__') {
        $draft = json_decode((string) ($_POST['letterDraft'] ?? '{}'), true);
        if (is_array($draft)) {
            $fields = [];
            foreach (['filenamePattern', 'toPattern', 'ccPattern', 'subjectPattern', 'bodyPattern', 'htmlPattern', 'htmlTextPattern'] as $key) {
                if (isset($draft[$key]) && is_scalar($draft[$key])) {
                    $fields[$key] = (string) $draft[$key];
                }
            }
            if ($fields) {
                $letter = array_merge($letter, $fields, ['own' => false]);
                if (trim((string) ($letter['subjectPattern'] ?? '')) === '') {
                    $letter['subjectPattern'] = (string) docgenLetterTemplateDefaults()['subjectPattern'];
                }
            }
        }
    }
    return [$letter, $letterTemplateId];
}

/**
 * Готовит документ по одной карточке: проверяет обязательные поля и собирает
 * исходник (DOCX/HTML) с подставленными значениями. Общая часть для разовой
 * генерации из браузера и для фоновой задачи рассылки.
 */
function docgenPrepareDocument(array $record, array $template, array $templateInfo, array $requiredFields, array $overrides, string $sourcePath): array
{
    $id = (string) ($record['id'] ?? '');
    $fields = baseFields($record);
    $rowOverrides = isset($overrides[$id]) && is_array($overrides[$id]) ? $overrides[$id] : [];
    $fields = array_merge($fields, $rowOverrides);
    // Ручное название письма необязательно: пустое значение откатывается к
    // названию организации из книги. Никогда не выводим его из DaData.
    $fields['Полное наименование'] = docgenManualFullName($fields);
    $missing = [];
    $values = [];
    foreach ($requiredFields as $fieldName) {
        $value = $fields[$fieldName] ?? '';
        if (!is_scalar($value) || trim((string) $value) === '') {
            $missing[] = $fieldName;
        } else {
            $values[$fieldName] = trim((string) $value);
        }
    }
    if ($missing) {
        throw new InvalidArgumentException('Не заполнены поля: ' . implode(', ', $missing));
    }
    docgenBuildDocumentSource($template, $templateInfo, $values, $sourcePath);
    $fields['__resolvedValues'] = $values;
    return $fields;
}

/**
 * Ставит одно письмо в очередь: копирует готовый PDF (и DOCX) в папку письма
 * и записывает meta.json. Вынесено из docgenGenerate(), чтобы одинаково
 * работать и для разовой генерации, и для фонового воркера.
 */
/**
 * Ставит одно письмо в очередь: копирует готовый PDF (и DOCX) в папку письма
 * и записывает meta.json. Вынесено из docgenGenerate(), чтобы одинаково
 * работать и для разовой генерации, и для фонового воркера.
 *
 * Возвращает сведения о письме, нужные вызывающему коду: id для проверки
 * пачки и имя файла для ZIP с документами.
 */
function docgenQueueLetter(array $item, array $template, array $letter, string $letterTemplateId, string $pdfPath, string $batchId): array
{
    $sourcePath = (string) ($item['sourcePath'] ?? '');
    if (!is_file($pdfPath) || filesize($pdfPath) === 0) {
        throw new RuntimeException('Не удалось сформировать PDF.');
    }
    $queueId = bin2hex(random_bytes(16));
    $queuePath = DOCGEN_QUEUE_DIR . '/' . $queueId;
    docgenEnsureDir($queuePath);
    try {
        if (!copy($pdfPath, $queuePath . '/document.pdf')) {
            throw new RuntimeException('Не удалось сохранить PDF в очереди.');
        }
        $hasDocx = $template['type'] === 'docx' && is_file($sourcePath);
        if ($hasDocx && !copy($sourcePath, $queuePath . '/document.docx')) {
            throw new RuntimeException('Не удалось сохранить DOCX в очереди.');
        }

        $fields = $item['fields'];
        $values = $fields['__resolvedValues'] ?? [];
        unset($fields['__resolvedValues']);
        $region = (string) ($fields['Регион'] ?? 'Без региона');
        $person = (string) ($fields['Фамилия И.О.'] ?? $fields['ФИО'] ?? $fields['Руководитель'] ?? 'Адресат');
        $inn = (string) ($fields['ИНН'] ?? '');
        $emailValues = array_merge($fields, $values);
        $templateBaseName = docgenTemplateBaseName((string) $template['name']);
        $emailValues['Наименование файла'] = $templateBaseName;
        $emailValues['наименование файла'] = $templateBaseName;
        $filenamePattern = docgenReplaceCodes((string) $letter['filenamePattern'], $emailValues);
        $filenamePattern = trim((string) (preg_replace('/\s+[—–-]\s*$/u', '', trim($filenamePattern)) ?? $filenamePattern));
        $baseName = $filenamePattern !== ''
            ? safeFilename($filenamePattern)
            : safeFilename($region . ' — ' . $person . ($inn !== '' ? ' — ' . $inn : ' — ' . $item['id']));

        $toPattern = trim((string) $letter['toPattern']);
        $ccPattern = trim((string) $letter['ccPattern']);
        $toSource = $toPattern !== '' ? docgenReplaceCodes($toPattern, $emailValues) : (string) ($fields['Основной email'] ?? '');
        $ccSource = $ccPattern !== '' ? docgenReplaceCodes($ccPattern, $emailValues) : (string) ($fields['Доп./старые email'] ?? '');
        $to = docgenEmailAddresses($toSource);
        $cc = docgenEmailAddresses($ccSource);
        $toKeys = array_fill_keys(array_map(static fn(string $email): string => mb_strtolower($email, 'UTF-8'), $to), true);
        $cc = array_values(array_filter($cc, static fn(string $email): bool => !isset($toKeys[mb_strtolower($email, 'UTF-8')])));
        $subject = docgenReplaceCodes((string) $letter['subjectPattern'], $emailValues);
        // Bodies for multipart/alternative: plain text first, then the
        // HTML design (when set) as the rich alternative.
        $body = docgenReplaceCodes(docgenLetterTextAlternative($letter), $emailValues);
        $bodyHtml = '';
        if (trim((string) ($letter['htmlPattern'] ?? '')) !== '') {
            $bodyHtml = docgenReplaceCodes((string) $letter['htmlPattern'], $emailValues);
            docgenValidateLetterHtml($bodyHtml, $emailValues);
            if (trim($body) === '') {
                $body = trim(docgenLetterHtmlToText($bodyHtml));
            }
        }
        if (trim($body) === '' && $bodyHtml === '') {
            throw new RuntimeException('Письмо пустое: заполните текст письма или HTML-дизайн.');
        }
        // A generated-only text part still works, but the operator must see it.
        $htmlFallback = $bodyHtml !== ''
            && trim((string) ($letter['bodyPattern'] ?? '')) === ''
            && trim((string) ($letter['htmlTextPattern'] ?? '')) === '';
        $meta = [
            'id' => $queueId,
            'batchId' => $batchId,
            'recordId' => $item['id'],
            'region' => $region,
            'recipientName' => (string) ($fields['ФИО'] ?? $fields['Руководитель'] ?? ''),
            'position' => (string) ($fields['Должность'] ?? $fields['Должность руководителя'] ?? ''),
            'templateName' => (string) $template['name'],
            'smtpAccountId' => '',
            'smtpAccountLabel' => '',
            'filename' => $baseName,
            'to' => implode('; ', $to),
            'cc' => implode('; ', $cc),
            'sourcePrimaryEmail' => (string) ($fields['Основной email'] ?? ''),
            'sourceAdditionalEmails' => (string) ($fields['Доп./старые email'] ?? ''),
            'subject' => trim(preg_replace('/[\r\n]+/u', ' ', $subject) ?? $subject),
            'body' => $body,
            'bodyHtml' => $bodyHtml,
            'htmlFallback' => $htmlFallback,
            'templateId' => (string) ($template['id'] ?? ''),
            'letterTemplateId' => $letterTemplateId,
            'hasDocx' => $hasDocx,
            'status' => 'queued',
            'lastError' => count($to) ? '' : 'В исходной записи не найден корректный основной email. Заполните получателя перед отправкой.',
            'createdAt' => date(DATE_ATOM),
            'sentAt' => null,
            'reviewedAt' => null,
        ];
        docgenSaveQueueItem($meta);
        return [
            'id' => $queueId,
            'pdfPath' => $pdfPath,
            'sourcePath' => $sourcePath,
            'baseName' => $baseName,
            'region' => $region,
            'person' => $person,
            'recordId' => (string) ($item['id'] ?? ''),
            'subject' => (string) ($meta['subject'] ?? ''),
        ];
    } catch (Throwable $e) {
        cleanupTree($queuePath);
        throw new RuntimeException($e->getMessage(), 0, $e);
    }
}


/**
 * Кладёт PDF (и DOCX) письма в ZIP «Пакет документов». Имена разводятся,
 * если у двух адресатов совпало название файла.
 */
function docgenAddToArchive(ZipArchive $archive, array &$usedNames, array $queued, array $template): void
{
    $region = (string) ($queued['region'] ?? '');
    $person = (string) ($queued['person'] ?? '');
    $recordId = (string) ($queued['recordId'] ?? '');
    $baseName = (string) ($queued['baseName'] ?? '');
    $pdfPath = (string) ($queued['pdfPath'] ?? '');
    $sourcePath = (string) ($queued['sourcePath'] ?? '');
    $zipName = $baseName . '.pdf';
    if (isset($usedNames[$zipName])) {
        $zipName = safeFilename($region . ' — ' . $person . ' — ' . $recordId) . '.pdf';
    }
    $usedNames[$zipName] = true;
    $archive->addFile($pdfPath, $zipName);
    if (($template['type'] ?? '') === 'docx' && is_file($sourcePath)) {
        $docxName = pathinfo($zipName, PATHINFO_FILENAME) . '.docx';
        if (isset($usedNames[$docxName])) {
            $docxName = safeFilename($region . ' — ' . $person . ' — ' . $recordId) . '.docx';
        }
        $usedNames[$docxName] = true;
        $archive->addFile($sourcePath, $docxName);
    }
}


function docgenSaveTemplate(): never
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        sendJson(['ok' => false, 'error' => 'Для сохранения шаблона используйте POST.'], 405);
    }
    $name = trim((string) ($_POST['name'] ?? ''));
    $type = (string) ($_POST['type'] ?? '');
    $id = trim((string) ($_POST['id'] ?? ''));
    if ($name === '' || mb_strlen($name, 'UTF-8') > 180) {
        sendJson(['ok' => false, 'error' => 'Укажите название шаблона (не более 180 символов).'], 422);
    }
    if (!in_array($type, ['docx', 'html'], true)) {
        sendJson(['ok' => false, 'error' => 'Поддерживаются DOCX- и HTML-шаблоны.'], 422);
    }
    $items = docgenUserTemplateIndex();
    $existing = null;
    if ($id !== '') {
        foreach ($items as $item) {
            if ($item['id'] === $id) {
                $existing = $item;
                break;
            }
        }
        if (!$existing) {
            sendJson(['ok' => false, 'error' => 'Редактируемый шаблон не найден.'], 404);
        }
        if ($existing['type'] !== $type) {
            sendJson(['ok' => false, 'error' => 'Нельзя менять тип уже сохранённого шаблона.'], 422);
        }
    } else {
        $id = bin2hex(random_bytes(16));
    }
    docgenEnsureDir(DOCGEN_TEMPLATES_DIR);
    $extension = $type === 'docx' ? 'docx' : 'html';
    $path = DOCGEN_TEMPLATES_DIR . '/' . $id . '.' . $extension;
    if ($type === 'docx') {
        $uploaded = uploadedTemplatePath();
        if ($uploaded === null) {
            sendJson(['ok' => false, 'error' => 'Выберите DOCX-файл для сохранения в шаблоны.'], 422);
        }
        if (!copy($uploaded, $path)) {
            sendJson(['ok' => false, 'error' => 'Не удалось сохранить DOCX-шаблон.'], 500);
        }
        validateDocxPath($path);
    } else {
        $content = (string) ($_POST['content'] ?? '');
        if (trim($content) === '') {
            sendJson(['ok' => false, 'error' => 'HTML-шаблон не должен быть пустым.'], 422);
        }
        if (strlen($content) > DOCGEN_MAX_HTML_TEMPLATE_BYTES) {
            sendJson(['ok' => false, 'error' => 'HTML-шаблон превышает ограничение 1 МБ.'], 422);
        }
        if (file_put_contents($path, $content, LOCK_EX) === false) {
            sendJson(['ok' => false, 'error' => 'Не удалось сохранить HTML-шаблон.'], 500);
        }
        @chmod($path, 0600);
    }
    $newItem = [
        'id' => $id,
        'name' => $name,
        'type' => $type,
        'createdAt' => $existing['createdAt'] ?? date(DATE_ATOM),
        'updatedAt' => date(DATE_ATOM),
    ];
    $next = [];
    $replaced = false;
    foreach (docgenReadJson(DOCGEN_TEMPLATE_INDEX, []) as $item) {
        if (is_array($item) && ($item['id'] ?? '') === $id) {
            $next[] = $newItem;
            $replaced = true;
        } elseif (is_array($item)) {
            $next[] = $item;
        }
    }
    if (!$replaced) {
        $next[] = $newItem;
    }
    try {
        docgenWriteJson(DOCGEN_TEMPLATE_INDEX, $next);
        $saved = docgenResolveTemplateFromId($id);
        $info = docgenScanTemplate($saved);
    } catch (Throwable $e) {
        sendJson(['ok' => false, 'error' => $e->getMessage()], 500);
    }
    sendJson(['ok' => true, 'template' => ['id' => $id, 'name' => $name, 'type' => $type], 'templates' => docgenTemplateList(), 'info' => $info]);
}

function docgenResolveTemplateFromId(string $id): array
{
    $_POST['template_id'] = $id;
    return docgenResolveTemplate();
}

/** Rename a saved template without touching its file or its letter. */
function docgenRenameTemplate(): never
{
    $id = trim((string) ($_POST['id'] ?? ''));
    $name = trim((string) ($_POST['name'] ?? ''));
    if (mb_strlen($name, 'UTF-8') > 180) {
        sendJson(['ok' => false, 'error' => 'Название шаблона — не более 180 символов.'], 422);
    }
    if ($name === '') {
        sendJson(['ok' => false, 'error' => 'Укажите название шаблона.'], 422);
    }
    $found = null;
    foreach (docgenUserTemplateIndex() as $item) {
        if ($item['id'] === $id) {
            $found = $item;
            break;
        }
    }
    if (!$found) {
        sendJson(['ok' => false, 'error' => 'Сохранённый шаблон не найден.'], 404);
    }
    $raw = docgenReadJson(DOCGEN_TEMPLATE_INDEX, []);
    $renamed = false;
    foreach ($raw as $index => $item) {
        if (is_array($item) && (string) ($item['id'] ?? '') === $id) {
            $raw[$index]['name'] = $name;
            $raw[$index]['updatedAt'] = date(DATE_ATOM);
            $renamed = true;
        }
    }
    if (!$renamed) {
        sendJson(['ok' => false, 'error' => 'Сохранённый шаблон не найден в списке.'], 404);
    }
    try {
        docgenWriteJson(DOCGEN_TEMPLATE_INDEX, $raw);
    } catch (Throwable $e) {
        sendJson(['ok' => false, 'error' => 'Не удалось переименовать шаблон: ' . $e->getMessage()], 500);
    }
    sendJson(['ok' => true, 'id' => $id, 'name' => $name, 'templates' => docgenTemplateList()]);
}

/** «Сохранить как…»: a copy of the document under a new name, letter included. */
function docgenCopyTemplate(): never
{
    $sourceId = trim((string) ($_POST['source_id'] ?? ''));
    $name = trim((string) ($_POST['name'] ?? ''));
    if ($name === '' || mb_strlen($name, 'UTF-8') > 180) {
        sendJson(['ok' => false, 'error' => 'Укажите название копии (не более 180 символов).'], 422);
    }
    if ($sourceId === 'sample-docx') {
        // The built-in sample is a normal DOCX file: copy it like any other.
        $source = ['id' => 'sample-docx', 'name' => 'Письмо-пример.docx', 'type' => 'docx', 'path' => SAMPLE_TEMPLATE];
    } else {
        $source = null;
        foreach (docgenUserTemplateIndex() as $item) {
            if ($item['id'] === $sourceId) {
                $source = $item;
                break;
            }
        }
        if (!$source) {
            sendJson(['ok' => false, 'error' => 'Исходный шаблон не найден. Обновите список.'], 404);
        }
    }
    docgenEnsureDir(DOCGEN_TEMPLATES_DIR);
    $id = bin2hex(random_bytes(16));
    $extension = $source['type'] === 'docx' ? 'docx' : 'html';
    $path = DOCGEN_TEMPLATES_DIR . '/' . $id . '.' . $extension;
    try {
        if ($source['type'] === 'docx') {
            if (!copy((string) $source['path'], $path)) {
                sendJson(['ok' => false, 'error' => 'Не удалось скопировать DOCX-файл шаблона.'], 500);
            }
            validateDocxPath($path);
        } else {
            $content = (string) file_get_contents((string) $source['path']);
            if (file_put_contents($path, $content, LOCK_EX) === false) {
                sendJson(['ok' => false, 'error' => 'Не удалось скопировать HTML-шаблон.'], 500);
            }
            @chmod($path, 0600);
        }
    } catch (Throwable $e) {
        @unlink($path);
        sendJson(['ok' => false, 'error' => 'Копия не создана: ' . $e->getMessage()], 422);
    }
    $raw = docgenReadJson(DOCGEN_TEMPLATE_INDEX, []);
    $raw[] = [
        'id' => $id,
        'name' => $name,
        'type' => $source['type'],
        'createdAt' => date(DATE_ATOM),
        'updatedAt' => date(DATE_ATOM),
    ];
    try {
        docgenWriteJson(DOCGEN_TEMPLATE_INDEX, $raw);
        $letterCopied = false;
        if ($sourceId !== 'sample-docx') {
            $letterCopied = docgenCopyTemplateLetterSettings($sourceId, $id);
        }
        $info = docgenScanTemplate(docgenResolveTemplateFromId($id));
    } catch (Throwable $e) {
        @unlink($path);
        sendJson(['ok' => false, 'error' => 'Копия не создана: ' . $e->getMessage()], 500);
    }
    $notice = $letterCopied
        ? 'Письмо и HTML-дизайн скопированы вместе с шаблоном.'
        : 'У копии общие настройки письма: сохраните их, когда будете готовы.';
    sendJson([
        'ok' => true,
        'template' => ['id' => $id, 'name' => $name, 'type' => $source['type']],
        'templates' => docgenTemplateList(),
        'info' => $info,
        'letterCopied' => $letterCopied,
        'notice' => $notice,
    ]);
}

function docgenDeleteTemplate(): never
{
    $id = trim((string) ($_POST['id'] ?? ''));
    $items = docgenUserTemplateIndex();
    $found = null;
    foreach ($items as $item) {
        if ($item['id'] === $id) {
            $found = $item;
            break;
        }
    }
    if (!$found) {
        sendJson(['ok' => false, 'error' => 'Сохранённый шаблон не найден.'], 404);
    }
    @unlink($found['path']);
    try {
        docgenCleanupTemplateLetters($id);
    } catch (Throwable $e) {
        // A stale letter config is harmless; the template itself is gone.
    }
    $raw = docgenReadJson(DOCGEN_TEMPLATE_INDEX, []);
    $raw = array_values(array_filter($raw, static fn($item): bool => !is_array($item) || (string) ($item['id'] ?? '') !== $id));
    docgenWriteJson(DOCGEN_TEMPLATE_INDEX, $raw);
    sendJson(['ok' => true, 'templates' => docgenTemplateList()]);
}

/**
 * Replace the file of a saved DOCX template. The template id, its name and its
 * letter (design included) stay untouched; the new file must still be a DOCX.
 */
function docgenReplaceTemplateFile(): never
{
    $id = trim((string) ($_POST['id'] ?? ''));
    $found = null;
    foreach (docgenUserTemplateIndex() as $item) {
        if ($item['id'] === $id) {
            $found = $item;
            break;
        }
    }
    if (!$found) {
        sendJson(['ok' => false, 'error' => 'Сохранённый шаблон не найден.'], 404);
    }
    if ($found['type'] !== 'docx') {
        sendJson(['ok' => false, 'error' => 'Для HTML-шаблона используйте HTML-редактор.'], 422);
    }
    try {
        $uploaded = uploadedTemplatePath();
    } catch (Throwable $e) {
        sendJson(['ok' => false, 'error' => $e->getMessage()], 422);
    }
    if ($uploaded === null) {
        sendJson(['ok' => false, 'error' => 'Выберите новый DOCX-файл.'], 422);
    }
    $backup = $found['path'] . '.bak';
    try {
        if (!copy($found['path'], $backup)) {
            sendJson(['ok' => false, 'error' => 'Не удалось сохранить копию текущего файла перед заменой.'], 500);
        }
        if (!copy($uploaded, $found['path'])) {
            sendJson(['ok' => false, 'error' => 'Не удалось заменить DOCX-файл шаблона.'], 500);
        }
        @chmod($found['path'], 0600);
        validateDocxPath($found['path']);
    } catch (Throwable $e) {
        if (is_file($backup)) {
            @copy($backup, $found['path']);
        }
        @unlink($backup);
        sendJson(['ok' => false, 'error' => 'Файл не заменён: ' . $e->getMessage()], 422);
    }
    @unlink($backup);
    $raw = docgenReadJson(DOCGEN_TEMPLATE_INDEX, []);
    foreach ($raw as $index => $item) {
        if (is_array($item) && (string) ($item['id'] ?? '') === $id) {
            $raw[$index]['updatedAt'] = date(DATE_ATOM);
        }
    }
    try {
        docgenWriteJson(DOCGEN_TEMPLATE_INDEX, $raw);
        $info = docgenScanTemplate(docgenResolveTemplateFromId($id));
    } catch (Throwable $e) {
        sendJson(['ok' => false, 'error' => 'Файл заменён, но шаблон не перечитан: ' . $e->getMessage()], 500);
    }
    sendJson([
        'ok' => true,
        'templates' => docgenTemplateList(),
        'info' => $info,
        'notice' => 'DOCX-файл заменён. Письмо и HTML-дизайн этого шаблона сохранены.',
    ]);
}

function docgenTemplateContent(): never
{
    $id = trim((string) ($_GET['id'] ?? ''));
    try {
        $template = docgenResolveTemplateFromId($id);
    } catch (Throwable $e) {
        sendJson(['ok' => false, 'error' => $e->getMessage()], 404);
    }
    if (($template['type'] ?? '') !== 'html') {
        sendJson(['ok' => false, 'error' => 'Редактор доступен только для HTML-шаблонов.'], 422);
    }
    sendJson(['ok' => true, 'id' => $id, 'name' => $template['name'], 'type' => 'html', 'content' => (string) ($template['content'] ?? '')]);
}

function docgenAnalyze(): never
{
    try {
        $template = docgenResolveTemplate();
        $info = docgenScanTemplate($template);
        if (($info['syntax'] ?? '') === 'mixed') {
            sendJson(['ok' => false, 'error' => 'В DOCX смешаны переменные {поле} и ${поле}. Используйте один формат.'], 422);
        }
        $dataset = loadDataset();
        $sourceKey = (string) ($_POST['source_key'] ?? '');
        $info['analysis'] = buildFieldAnalysis($info, $dataset['records'] ?? [], $sourceKey);
        $info['ok'] = true;
        $info['templateName'] = (string) ($template['name'] ?? '');
        // Раздел 3: все переменные шаблона и сохранённые отметки об отключении.
        $info['variables'] = docgenTemplateVariablePayload($info, $template);
        sendJson($info);
    } catch (Throwable $e) {
        sendJson(['ok' => false, 'error' => $e->getMessage()], 422);
    }
}

/**
 * Only a bare hostname (or a bracketed IPv6 literal) is accepted. A URL,
 * whitespace or a path here makes PHPMailer resolve a bogus name and can stall
 * the check for a long time, so reject it while saving instead.
 */
function docgenValidSmtpHost(string $host): bool
{
    if (preg_match('/^\[[0-9A-Fa-f:]+\]$/', $host) === 1) {
        return true;
    }
    return preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*$/', $host) === 1;
}

function docgenSaveSmtpSettings(): never
{
    $host = trim((string) ($_POST['host'] ?? ''));
    $port = (int) ($_POST['port'] ?? 587);
    $encryption = (string) ($_POST['encryption'] ?? 'tls');
    $username = trim((string) ($_POST['username'] ?? ''));
    $fromEmail = trim((string) ($_POST['fromEmail'] ?? ''));
    $fromName = trim((string) ($_POST['fromName'] ?? ''));
    $replyTo = trim((string) ($_POST['replyTo'] ?? ''));
    $accountId = trim((string) ($_POST['account_id'] ?? ''));
    if ($accountId === '') {
        $accountId = 'default';
    }
    if (preg_match('/^[A-Za-z0-9_-]{1,80}$/', $accountId) !== 1) {
        sendJson(['ok' => false, 'error' => 'Некорректный идентификатор SMTP-ящика.'], 422);
    }
    $existingAccount = docgenSmtpAccount($accountId);
    // Letter text is configured globally in the letter editor now. Keep old
    // per-account values intact when the simplified SMTP form omits them.
    $subjectTemplate = array_key_exists('subjectTemplate', $_POST)
        ? trim((string) $_POST['subjectTemplate'])
        : (string) ($existingAccount['subjectTemplate'] ?? 'Документ');
    $bodyTemplate = array_key_exists('bodyTemplate', $_POST)
        ? (string) $_POST['bodyTemplate']
        : (string) ($existingAccount['bodyTemplate'] ?? '');
    if ($port < 1 || $port > 65535) {
        sendJson(['ok' => false, 'error' => 'Порт SMTP должен быть числом от 1 до 65535.'], 422);
    }
    if ($host !== '' && !docgenValidSmtpHost($host)) {
        sendJson(['ok' => false, 'error' => 'Укажите SMTP-сервер в формате mail.example.org (без http:// и без пути).'], 422);
    }
    if (!in_array($encryption, ['tls', 'ssl', 'none'], true)) {
        sendJson(['ok' => false, 'error' => 'Выберите TLS, SSL или без шифрования.'], 422);
    }
    if ($fromEmail !== '' && !filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
        sendJson(['ok' => false, 'error' => 'Проверьте email отправителя.'], 422);
    }
    if ($replyTo !== '' && !filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
        sendJson(['ok' => false, 'error' => 'Проверьте Reply-To email.'], 422);
    }
    if (strlen($host) > 255 || mb_strlen($username, 'UTF-8') > 500 || mb_strlen($fromName, 'UTF-8') > 250 || mb_strlen($subjectTemplate, 'UTF-8') > 500 || mb_strlen($bodyTemplate, 'UTF-8') > 20_000) {
        sendJson(['ok' => false, 'error' => 'Одно из полей SMTP превышает допустимый размер.'], 422);
    }
    $settings = [
        'host' => $host,
        'port' => $port,
        'encryption' => $encryption,
        'username' => $username,
        'fromEmail' => $fromEmail,
        'fromName' => $fromName,
        'replyTo' => $replyTo,
        'subjectTemplate' => $subjectTemplate !== '' ? $subjectTemplate : 'Документ',
        'bodyTemplate' => $bodyTemplate,
    ];
    $secret = docgenSmtpSecret();
    $newPassword = (string) ($_POST['password'] ?? '');
    if (strlen($newPassword) > 4096) {
        sendJson(['ok' => false, 'error' => 'Пароль превышает допустимую длину.'], 422);
    }
    if (!empty($_POST['clear_password'])) {
        $secret['password'] = '';
    } elseif ($newPassword !== '') {
        $secret['password'] = $newPassword;
    }
    $label = trim((string) ($_POST['label'] ?? ''));
    if (mb_strlen($label, 'UTF-8') > 100) {
        sendJson(['ok' => false, 'error' => 'Название SMTP-ящика слишком длинное.'], 422);
    }
    $account = array_merge($settings, [
        'id' => $accountId,
        'label' => $label !== '' ? $label : (docgenSmtpAccount($accountId)['label'] ?? 'Основной'),
    ]);
    try {
        // Keep the legacy single-account files in sync for older installations.
        docgenWriteJson(DOCGEN_SMTP_SETTINGS_FILE, $settings);
        docgenWriteJson(DOCGEN_SMTP_SECRET_FILE, ['password' => (string) ($secret['password'] ?? '')]);
        docgenSmtpWriteAccount($account, $newPassword, !empty($_POST['clear_password']));
    } catch (Throwable $e) {
        sendJson(['ok' => false, 'error' => $e->getMessage()], 500);
    }
    $payload = docgenSmtpPublicPayload();
    $payload['accountId'] = $accountId;
    sendJson($payload);
}

/** Create an empty mailbox draft; the operator fills and saves it explicitly. */
function docgenAddSmtpAccount(): never
{
    $store = docgenSmtpAccountStore();
    if (count($store['accounts']) >= DOCGEN_SMTP_MAX_ACCOUNTS) {
        sendJson(['ok' => false, 'error' => 'Можно добавить не более ' . DOCGEN_SMTP_MAX_ACCOUNTS . ' SMTP-ящиков.'], 422);
    }
    $label = trim((string) ($_POST['label'] ?? ''));
    if ($label === '') {
        $label = 'Ящик ' . (count($store['accounts']) + 1);
    }
    try {
        do {
            $id = 'acc_' . bin2hex(random_bytes(5));
        } while (in_array($id, array_column($store['accounts'], 'id'), true));
        $account = array_merge(docgenSmtpDefaults(), ['id' => $id, 'label' => mb_substr($label, 0, 100, 'UTF-8')]);
        docgenSmtpWriteAccount($account, '', false);
    } catch (Throwable $e) {
        sendJson(['ok' => false, 'error' => $e->getMessage()], 500);
    }
    $payload = docgenSmtpPublicPayload();
    $payload['accountId'] = $id;
    sendJson($payload);
}

function docgenDeleteSmtpAccount(): never
{
    $store = docgenSmtpAccountStore();
    $id = trim((string) ($_POST['account_id'] ?? ''));
    if (count($store['accounts']) <= 1) {
        sendJson(['ok' => false, 'error' => 'Нельзя удалить единственный SMTP-ящик.'], 422);
    }
    $remaining = [];
    foreach ($store['accounts'] as $account) {
        if ($account['id'] !== $id) {
            $remaining[] = $account;
        }
    }
    if (count($remaining) === count($store['accounts'])) {
        sendJson(['ok' => false, 'error' => 'SMTP-ящик не найден.'], 404);
    }
    try {
        docgenWriteJson(DOCGEN_SMTP_ACCOUNTS_FILE, [
            'accounts' => $remaining,
            'defaultId' => $store['defaultId'] === $id ? $remaining[0]['id'] : $store['defaultId'],
        ]);
        $secrets = docgenReadJson(DOCGEN_SMTP_ACCOUNT_SECRETS_FILE, []);
        $map = $secrets['accounts'] ?? [];
        if (is_array($map)) {
            unset($map[$id]);
            docgenWriteJson(DOCGEN_SMTP_ACCOUNT_SECRETS_FILE, ['accounts' => $map]);
        }
    } catch (Throwable $e) {
        sendJson(['ok' => false, 'error' => $e->getMessage()], 500);
    }
    sendJson(docgenSmtpPublicPayload());
}

/**
 * @param array|null $override  optional unsaved settings from the "Check SMTP" form
 * @param string|null $overridePassword optional password from the same form ('' clears it)
 */
function docgenBuildMailer(?array $override = null, ?string $overridePassword = null): \PHPMailer\PHPMailer\PHPMailer
{
    if (!class_exists(\PHPMailer\PHPMailer\PHPMailer::class)) {
        throw new RuntimeException('PHPMailer не установлен. Проверьте vendor/ и composer.lock.');
    }
    $settings = $override === null ? docgenSmtpSettings() : array_merge(docgenSmtpDefaults(), $override);
    $secret = docgenSmtpSecret();
    if ($overridePassword !== null) {
        $secret['password'] = $overridePassword;
    }
    $host = trim((string) ($settings['host'] ?? ''));
    $fromEmail = trim((string) ($settings['fromEmail'] ?? ''));
    if ($host === '' || $fromEmail === '' || !filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Заполните SMTP-сервер и корректный email отправителя в настройках.');
    }
    $mailer = new \PHPMailer\PHPMailer\PHPMailer(true);
    // The X-Mailer header is informational only; it needlessly announces the
    // library version to every recipient. PHPMailer uses null to omit it.
    $mailer->XMailer = null;
    // Use the authenticated From domain for Message-ID instead of the short
    // container hostname (which otherwise produces IDs like <... @docgen>).
    $fromDomain = '';
    $fromAt = strrpos($fromEmail, '@');
    if ($fromAt !== false) {
        $fromDomain = strtolower(substr($fromEmail, $fromAt + 1));
    }
    if ($fromDomain !== '' && preg_match('/^[a-z0-9][a-z0-9.-]*$/i', $fromDomain) === 1) {
        try {
            $nonce = bin2hex(random_bytes(16));
        } catch (Throwable $e) {
            $nonce = md5(uniqid('docgen', true));
        }
        $mailer->MessageID = '<' . $nonce . '@' . $fromDomain . '>';
        // HELO/EHLO must be a real FQDN that resolves to this server's IP.
        // Without it PHPMailer sends the container hostname ("docgen"), which
        // SpamAssassin flags as SPF_HELO_NONE and some receivers reject.
        $mailer->Helo = $fromDomain;
        $mailer->Hostname = $fromDomain;
    }
    $mailer->isSMTP();
    $mailer->Host = $host;
    $mailer->Port = (int) ($settings['port'] ?? 587);
    $mailer->SMTPAuth = trim((string) ($settings['username'] ?? '')) !== '';
    $mailer->Username = (string) ($settings['username'] ?? '');
    $mailer->Password = (string) ($secret['password'] ?? '');
    // Normal delivery timeout, as before the UI fix. Only the connectivity
    // probe in docgenTestSmtp() gets the shorter 8-second limit.
    $mailer->Timeout = 30;
    $mailer->SMTPKeepAlive = false;
    $mailer->CharSet = 'UTF-8';
    $mailer->Encoding = 'base64';
    $mailer->SMTPDebug = 0;
    $mailer->SMTPSecure = match ((string) ($settings['encryption'] ?? 'tls')) {
        'ssl' => \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS,
        'tls' => \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS,
        default => '',
    };
    $mailer->setFrom($fromEmail, (string) ($settings['fromName'] ?? ''));
    $replyTo = trim((string) ($settings['replyTo'] ?? ''));
    if ($replyTo !== '') {
        $mailer->addReplyTo($replyTo);
    }
    $mailer->isHTML(false);
    return $mailer;
}

/** Settings typed in the form, used by the "Check SMTP" button without saving them. */
function docgenSmtpSettingsFromRequest(): array
{
    $host = trim((string) ($_POST['host'] ?? ''));
    $port = (int) ($_POST['port'] ?? 587);
    $encryption = (string) ($_POST['encryption'] ?? 'tls');
    $username = trim((string) ($_POST['username'] ?? ''));
    $fromEmail = trim((string) ($_POST['fromEmail'] ?? ''));
    if ($host === '' || !docgenValidSmtpHost($host)) {
        throw new RuntimeException('Укажите SMTP-сервер в формате mail.example.org (без http:// и без пути).');
    }
    if ($port < 1 || $port > 65535) {
        throw new RuntimeException('Порт SMTP должен быть числом от 1 до 65535.');
    }
    if (!in_array($encryption, ['tls', 'ssl', 'none'], true)) {
        throw new RuntimeException('Выберите TLS, SSL или без шифрования.');
    }
    if ($fromEmail === '' || !filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Укажите корректный email отправителя.');
    }
    // An empty password field means "keep the saved secret", exactly as in
    // docgenSaveSmtpSettings(). Only an explicit checkbox clears it.
    $password = null;
    if (!empty($_POST['clear_password'])) {
        $password = '';
    } elseif ((string) ($_POST['password'] ?? '') !== '') {
        $password = (string) $_POST['password'];
    }
    return [[
        'host' => $host,
        'port' => $port,
        'encryption' => $encryption,
        'username' => $username,
        'fromEmail' => $fromEmail,
        'fromName' => trim((string) ($_POST['fromName'] ?? '')),
        'replyTo' => trim((string) ($_POST['replyTo'] ?? '')),
    ], $password];
}

/**
 * Прятать пароль в протоколе SMTP: PHPMailer скрывает только штатную
 * авторизацию, а сам сервер может вернуть строку с логином.
 */
function docgenSmtpMaskSecrets(string $text, string $password, string $username = ''): string
{
    if ($password !== '' && strlen($password) >= 3) {
        $text = str_replace([$password, base64_encode($password)], '[пароль скрыт]', $text);
    }
    // base64 от «логин\0логин\0пароль» и от пароля в разных кодировках AUTH.
    if ($username !== '' && $password !== '') {
        $text = str_replace(base64_encode("\0" . $username . "\0" . $password), '[пароль скрыт]', $text);
        $text = str_replace(base64_encode($username . "\0" . $username . "\0" . $password), '[пароль скрыт]', $text);
    }
    return $text;
}

/**
 * Сетевой слой до SMTP: DNS, TCP и старт TLS. Нужен, чтобы отличить
 * «сервер не отвечает» от «сервер ответил, но TLS/авторизация не прошли»:
 * в браузере видно только «Could not connect to SMTP host».
 *
 * @return list<array{step: string, ok: bool, detail: string}>
 */
function docgenSmtpNetworkSteps(string $host, int $port, string $encryption, float $timeout = DOCGEN_SMTP_CONNECT_TIMEOUT_SECONDS): array
{
    $steps = [];
    $started = microtime(true);

    if (preg_match('/^\[[0-9A-Fa-f:]+\]$/', $host) === 1) {
        $steps[] = ['step' => 'DNS', 'ok' => true, 'detail' => 'адрес задан явно: ' . $host];
        $ips = [trim($host, '[]')];
    } else {
        $ips = [];
        try {
            $resolved = @gethostbynamel($host);
            if (is_array($resolved)) {
                $ips = $resolved;
            }
            if ($ips === []) {
                $records = @dns_get_record($host, DNS_AAAA);
                if (is_array($records)) {
                    foreach ($records as $record) {
                        if (!empty($record['ipv6'])) {
                            $ips[] = (string) $record['ipv6'];
                        }
                    }
                }
            }
        } catch (Throwable $error) {
            $steps[] = ['step' => 'DNS', 'ok' => false, 'detail' => 'ошибка резолвера: ' . $error->getMessage()];
        }
        if ($ips === [] && $steps === []) {
            $steps[] = ['step' => 'DNS', 'ok' => false, 'detail' => 'имя ' . $host . ' не разрешается в IP — проверьте написание и DNS контейнера'];
        } elseif ($ips !== []) {
            $steps[] = ['step' => 'DNS', 'ok' => true, 'detail' => $host . ' → ' . implode(', ', array_slice(array_unique($ips), 0, 4))];
        }
    }

    // Простой TCP с собственным дедлайном: fsockopen держит только свой
    // таймаут, а нам нужен общий бюджет на всю проверку.
    $errno = 0;
    $errstr = '';
    $tcpStarted = microtime(true);
    $deadline = $tcpStarted + max(0.5, $timeout);
    $socket = @stream_socket_client('tcp://' . $host . ':' . $port, $errno, $errstr, 0.0, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
    if (is_resource($socket)) {
        stream_set_blocking($socket, false);
        $opened = false;
        while (microtime(true) < $deadline) {
            $write = [$socket];
            $read = [];
            $except = [$socket];
            $left = max(0.02, $deadline - microtime(true));
            $ready = @stream_select($read, $write, $except, (int) $left, (int) (($left - (int) $left) * 1_000_000));
            if ($ready === false) {
                break;
            }
            if ($ready > 0) {
                $name = @stream_socket_get_name($socket, true);
                $opened = $name !== false && $name !== '';
                $errno = $opened ? 0 : 111;
                break;
            }
        }
        if (!$opened && $errno === 0) {
            // Дедлайн истёк без ответа — это и есть «молчащий» порт.
            $errno = 110;
            $errstr = 'Connection timed out';
        }
        if (!$opened) {
            fclose($socket);
            $socket = false;
        } else {
            stream_set_blocking($socket, true);
            stream_set_timeout($socket, 2);
        }
    }
    if (is_resource($socket)) {
        $elapsed = microtime(true) - $tcpStarted;
        $banner = @fgets($socket, 512);
        $steps[] = ['step' => 'TCP', 'ok' => true, 'detail' => sprintf('%s:%d открыт за %.2f с%s', $host, $port, $elapsed, $banner !== false ? '; приветствие: ' . trim($banner) : '')];
        if ($encryption === 'ssl') {
            // Порт 465 ждёт TLS сразу, до любого SMTP-диалога.
            $context = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'SNI_enabled' => true, 'peer_name' => $host]]);
            $tls = @stream_socket_client('ssl://' . $host . ':' . $port, $tlsErrno, $tlsErrstr, max(1.0, $deadline - microtime(true)), STREAM_CLIENT_CONNECT, $context);
            if (is_resource($tls)) {
                $steps[] = ['step' => 'TLS', 'ok' => true, 'detail' => 'согласование SSL/TLS на порту ' . $port . ' прошло' . (function_exists('stream_socket_get_name') ? '; узел: ' . (string) stream_socket_get_name($tls, true) : '')];
                fclose($tls);
            } else {
                $steps[] = ['step' => 'TLS', 'ok' => false, 'detail' => 'SSL/TLS на порту ' . $port . ' не согласовался: ' . ($tlsErrstr !== '' ? $tlsErrstr : 'сервер не ответил на приветствие TLS')];
            }
        }
        fclose($socket);
    } else {
        $explain = match (true) {
            $errno === 110 || $errno === 10060 || stripos($errstr, 'timed out') !== false => 'таймаут: сервер или сеть не отвечают, возможно порт закрыт провайдером',
            $errno === 111 || $errno === 10061 => 'соединение отклонено: на этом порту никто не слушает или порт не тот',
            $errno === 113 || $errno === 101 => 'сеть недоступна из контейнера: проверьте маршрут и DNS',
            default => 'соединение не открылось',
        };
        $steps[] = ['step' => 'TCP', 'ok' => false, 'detail' => sprintf('%s:%d — %s (%s%s)', $host, $port, $explain, $errstr !== '' ? $errstr : 'ошибка', $errno !== 0 ? ', errno ' . $errno : '')];
    }
    return $steps;
}

/**
 * Быстрая проверка соседних портов и режимов: когда 465 не отвечает,
 * оператору нужен не совет «проверьте порт», а список того, что реально
 * открывается из этого контейнера. Таймаут короткий, чтобы модалка не ждала.
 *
 * @return list<array{port: int, encryption: string, ok: bool, detail: string}>
 */
function docgenSmtpPortProbe(string $host, float $timeout = 2.5): array
{
    $targets = [
        ['port' => 465, 'encryption' => 'ssl'],
        ['port' => 587, 'encryption' => 'tls'],
        ['port' => 25, 'encryption' => 'none'],
        ['port' => 2525, 'encryption' => 'tls'],
    ];
    // Жёсткий предел на весь опрос: даже если каждый connect «залипнет»,
    // остальные порты честно помечаются «не проверялся».
    $hardDeadline = microtime(true) + max(1.0, min(4.0, $timeout * 2));
    $sockets = [];
    $skipped = [];
    $started = microtime(true);

    // Неблокирующий connect в PHP не гарантирован: некоторые сборки всё равно
    // ждут внутри stream_socket_client. Поэтому после каждого сокета сверяем
    // часы и при исчерпанном бюджете честно отмечаем остаток «не проверялось»,
    // а не висим четыре таймаута подряд.
    foreach ($targets as $target) {
        $port = (int) $target['port'];
        if (microtime(true) > $hardDeadline - 0.2) {
            $skipped[] = $port;
            continue;
        }
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client(
            'tcp://' . $host . ':' . $port,
            $errno,
            $errstr,
            $timeout,
            STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT
        );
        if (is_resource($socket)) {
            stream_set_blocking($socket, false);
            $sockets[$port] = ['socket' => $socket, 'encryption' => (string) $target['encryption'], 'errno' => 0, 'errstr' => '', 'opened' => null];
        } else {
            $sockets[$port] = ['socket' => null, 'encryption' => (string) $target['encryption'], 'errno' => $errno, 'errstr' => $errstr, 'opened' => false];
        }
    }

    $deadline = min(microtime(true) + $timeout, $hardDeadline);
    $pending = [];
    foreach ($sockets as $port => $item) {
        if (is_resource($item['socket'])) {
            $pending[$port] = $item['socket'];
            $sockets[$port]['opened'] = false;
        }
    }
    while ($pending !== [] && microtime(true) < $deadline) {
        $read = [];
        $write = [];
        $except = [];
        foreach ($pending as $port => $stream) {
            $write['p' . $port] = $stream;
            $except['p' . $port] = $stream;
        }
        $left = max(0.02, $deadline - microtime(true));
        $ready = @stream_select($read, $write, $except, (int) $left, (int) (($left - (int) $left) * 1_000_000));
        if ($ready === false) {
            break;
        }
        foreach ([$write, $except] as $set) {
            foreach ($set as $key => $stream) {
                $port = (int) substr((string) $key, 1);
                if (!isset($pending[$port])) {
                    continue;
                }
                $name = @stream_socket_get_name($stream, true);
                $sockets[$port]['opened'] = $name !== false && $name !== '';
                if ($sockets[$port]['opened'] === false) {
                    $sockets[$port]['errno'] = 111;
                }
                unset($pending[$port]);
            }
        }
    }
    foreach ($pending as $port => $stream) {
        $sockets[$port]['opened'] = false;
        $sockets[$port]['errno'] = 110;
    }

    $results = [];
    foreach ($sockets as $port => $item) {
        $ms = (int) round((microtime(true) - $started) * 1000);
        if (is_resource($item['socket'])) {
            if ($item['opened'] === true) {
                // Приветствие есть только у настоящего SMTP: это отличает его от
                // веб-сервера, который тоже может держать порт открытым.
                stream_set_blocking($item['socket'], true);
                stream_set_timeout($item['socket'], 1);
                $banner = @fgets($item['socket'], 512);
                $results[] = [
                    'port' => (int) $port,
                    'encryption' => $item['encryption'],
                    'ok' => true,
                    'detail' => sprintf('%d открыт за %d мс%s', $port, $ms, $banner !== false && trim((string) $banner) !== '' ? '; приветствие: ' . trim((string) $banner) : '; приветствия SMTP нет'),
                ];
            } else {
                $why = $item['errno'] === 111 ? 'отклонено' : 'таймаут';
                $results[] = ['port' => (int) $port, 'encryption' => $item['encryption'], 'ok' => false, 'detail' => sprintf('%d — %s (%d мс)', $port, $why, $ms)];
            }
            fclose($item['socket']);
        } else {
            $why = match (true) {
                $item['errno'] === 110 || $item['errno'] === 10060 || stripos((string) $item['errstr'], 'timed out') !== false => 'таймаут',
                $item['errno'] === 111 || $item['errno'] === 10061 => 'отклонено',
                $item['errno'] === 113 || $item['errno'] === 101 => 'сеть недоступна',
                default => $item['errstr'] !== '' ? (string) $item['errstr'] : 'нет соединения',
            };
            $results[] = ['port' => (int) $port, 'encryption' => $item['encryption'], 'ok' => false, 'detail' => sprintf('%d — %s (%d мс)', $port, $why, $ms)];
        }
    }
    foreach ($skipped as $port) {
        $results[] = ['port' => (int) $port, 'encryption' => '—', 'ok' => false, 'detail' => sprintf('%d — не проверялся: исчерпан бюджет времени проверки', $port)];
    }
    usort($results, static fn(array $a, array $b): int => $a['port'] <=> $b['port']);
    return $results;
}

/**
 * Полный журнал проверки SMTP для модалки: параметры, сетевой слой,
 * полный диалог PHPMailer без пароля и подсказка по конкретной ошибке.
 *
 * @return array<string, mixed>
 */
function docgenSmtpDiagnose(array $settings, string $password): array
{
    // Проверка — это тоже подключение. Если её жать подряд после бана,
    // firewall получит новую серию попыток и продлит блокировку.
    $probeStatePath = DOCGEN_STORAGE_DIR . '/smtp-probe-state.json';
    $probeState = docgenReadJson($probeStatePath, []);
    $lastProbe = (int) ($probeState['lastAt'] ?? 0);
    $probeCount = (int) ($probeState['count'] ?? 0);
    if ($lastProbe < time() - 600) {
        $probeCount = 0;
    }
    $probeCount++;
    docgenWriteJson($probeStatePath, ['lastAt' => time(), 'count' => $probeCount, 'host' => (string) ($settings['host'] ?? '')]);

    $host = (string) ($settings['host'] ?? '');
    $port = (int) ($settings['port'] ?? 587);
    $encryption = (string) ($settings['encryption'] ?? 'tls');
    $username = (string) ($settings['username'] ?? '');
    $fromEmail = (string) ($settings['fromEmail'] ?? '');

    // Журнал сохраняем до ответа: если браузер оборвёт запрос по таймауту,
    // его всё равно можно будет прочитать кнопкой «Последний журнал».
    $journalPath = DOCGEN_STORAGE_DIR . '/smtp-last-diagnose.json';
    $save = static function (array $payload) use ($journalPath): array {
        $payload['savedAt'] = date(DATE_ATOM);
        try {
            docgenWriteJson($journalPath, $payload);
        } catch (Throwable $ignored) {
            // Запись журнала не должна ломать саму проверку.
        }
        return $payload;
    };
    // Две одновременные проверки — двойная серия подключений к серверу.
    $lockPath = DOCGEN_STORAGE_DIR . '/smtp-probe.lock';
    $lock = @fopen($lockPath, 'c');
    if (is_resource($lock) && !flock($lock, LOCK_EX | LOCK_NB)) {
        fclose($lock);
        return $save([
            'ok' => false,
            'summary' => 'Проверка уже идёт в другой вкладке. Дождитесь её окончания: параллельные подключения только увеличивают число отказов.',
            'steps' => [],
            'ports' => [],
            'transcript' => '',
            'busy' => true,
            'probeWarn' => '',
            'context' => [],
        ]);
    }

    $transcript = '';
    $phpmailerError = '';
    $smtpError = [];
    $ok = false;
    $connectStarted = microtime(true);
    try {
        $mailer = docgenBuildMailer($settings, $password);
        // Только для этой проверки: полный диалог и собственная функция вывода.
        $mailer->SMTPDebug = 3;
        $mailer->Debugoutput = static function (string $line, int $level) use (&$transcript): void {
            $transcript .= rtrim($line) . "\n";
        };
        // PHPMailer получает меньший таймаут, чем общий бюджет: остаток нужен
        // сетевым шагам, чтобы журнал всё равно дошёл до браузера.
        $mailerTimeout = (int) min(6, max(2, DOCGEN_SMTP_CONNECT_TIMEOUT_SECONDS - 2));
        $mailer->Timeout = $mailerTimeout;
        $smtp = $mailer->getSMTPInstance();
        $smtp->Timelimit = $mailerTimeout;
        $ok = (bool) $mailer->smtpConnect();
        $smtpError = (array) $smtp->getError();
        if ($ok) {
            $mailer->smtpClose();
        }
        $phpmailerError = trim((string) $mailer->ErrorInfo);
    } catch (Throwable $error) {
        $phpmailerError = trim($error->getMessage());
    }
    $connectMs = (int) round((microtime(true) - $connectStarted) * 1000);

    $transcript = docgenSmtpMaskSecrets(docgenSmaskTranscript($transcript), $password, $username);
    if ($phpmailerError !== '') {
        $phpmailerError = docgenSmtpMaskSecrets($phpmailerError, $password, $username);
    }
    // Каждый следующий шаг берёт только остаток бюджета: лучше короткая
    // проверка с журналом, чем ответ браузера «сервер не ответил за 30 с».
    $spent = microtime(true) - $connectStarted;
    $left = max(1.0, DOCGEN_SMTP_PROBE_BUDGET_SECONDS - $spent);
    // Сетевые шаги при сбое полезны, но требуют до двух таймаутов; при
    // остатке меньше 5 с их пропускаем и говорим об этом прямо.
    $steps = ($left >= 3.0) ? docgenSmtpNetworkSteps($host, $port, $encryption, min(4.0, $left / 2)) : [];
    $spent = microtime(true) - $connectStarted;
    $left = max(0.0, DOCGEN_SMTP_PROBE_BUDGET_SECONDS - $spent);
    // Соседние порты — параллельно, с таймаутом не больше остатка.
    $ports = ($ok || $left < 1.0) ? [] : docgenSmtpPortProbe($host, min(1.5, $left));
    $budgetNote = ($steps === [] || $ports === []) && !$ok
        ? ' Проверка остановлена по бюджету времени: часть сетевых шагов пропущена, чтобы журнал дошёл до браузера.'
        : '';
    $payload = [
        'ok' => $ok,
        'phpmailer' => $phpmailerError,
        'summary' => $ok
            ? 'Соединение с SMTP установлено, сервер принял параметры авторизации.'
            : docgenSmtpExplain($phpmailerError, $encryption, $port, $steps) . $budgetNote,
        'steps' => $steps,
        'ports' => $ports,
        'transcript' => $transcript !== '' ? $transcript : 'PHPMailer не успел начать диалог.',
        'smtpError' => [
            'error' => docgenSmtpMaskSecrets((string) ($smtpError['error'] ?? ''), $password, $username),
            'detail' => docgenSmtpMaskSecrets((string) ($smtpError['detail'] ?? ''), $password, $username),
            'code' => (string) ($smtpError['smtp_code'] ?? ''),
            'codeEx' => (string) ($smtpError['smtp_code_ex'] ?? ''),
        ],
        'server' => $host . ':' . $port,
        'elapsedMs' => (int) round((microtime(true) - $connectStarted) * 1000),
        'probeCount' => $probeCount,
        'probeWarn' => (!$ok && $probeCount >= 3)
            ? 'Это ' . $probeCount . '-я проверка за 10 минут. Каждая попытка — новое подключение: если сервер банит по числу отказов, следующая проверка продлит бан. Сделайте паузу 10–15 минут и сначала разберитесь с блокировкой.'
            : '',
        'context' => [
            'PHP' => PHP_VERSION,
            'SAPI' => PHP_SAPI,
            'шифрование' => $encryption === 'ssl' ? 'SSL/TLS (implicit, 465)' : ($encryption === 'tls' ? 'STARTTLS (587)' : 'без шифрования'),
            'логин' => $username !== '' ? $username : 'без авторизации',
            'пароль' => $password !== '' ? 'задан, в журнале скрыт' : 'не задан',
            'отправитель' => $fromEmail,
            'таймаут' => DOCGEN_SMTP_CONNECT_TIMEOUT_SECONDS . ' с',
            'openssl' => extension_loaded('openssl') ? 'доступен' : 'НЕ ЗАГРУЖЕН',
            'проверка сертификата' => 'включена при подключении PHPMailer',
        ],
    ];
    if (is_resource($lock)) {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    return $save($payload);
}

/** Последний сохранённый журнал: спасает, когда запрос оборвался по таймауту. */
function docgenSmtpLastDiagnose(): array
{
    $payload = docgenReadJson(DOCGEN_STORAGE_DIR . '/smtp-last-diagnose.json', []);
    if ($payload === []) {
        return ['ok' => false, 'summary' => 'Сохранённого журнала пока нет: ни одна проверка ещё не завершилась.', 'steps' => [], 'ports' => [], 'transcript' => '', 'context' => []];
    }
    return $payload;
}

/** Полный диалог без пароля: он маскируется отдельной функцией. */
function docgenSmaskTranscript(string $transcript): string
{
    return (string) preg_replace('/CLIENT -> SERVER: [A-Za-z0-9+\/=]{16,}/', 'CLIENT -> SERVER: [base64 скрыт]', $transcript);
}

/** Понятная причина вместо технического текста PHPMailer. */
function docgenSmtpExplain(string $error, string $encryption, int $port, array $steps = []): string
{
    $errorText = mb_strtolower($error, 'UTF-8');
    // Порт открыт на уровне TCP, но SMTP-диалог не начался: так ведут себя
    // фильтр провайдера, прокси или не-SMTP сервис на этом порту.
    $tcpOpen = false;
    foreach ($steps as $step) {
        if (($step['step'] ?? '') === 'TCP') {
            $tcpOpen = (bool) ($step['ok'] ?? false);
        }
    }
    if ($tcpOpen && stripos($error, 'Could not connect to SMTP host') !== false) {
        return 'TCP-соединение с ' . $port . ' открылось, но SMTP-диалог не начался: сервер не прислал приветствие 220 или оборвал связь. Часто это фильтр провайдера, прокси или не SMTP-сервис на этом порту — проверьте порт и шифрование.';
    }
    // Таймаут на SMTP-порту — самая частая ситуация: провайдер или файрвол
    // молча отбрасывает пакеты. errno 110/10060 и текст «timed out» означают
    // именно это, а не загруженный сервер.
    $timedOut = stripos($error, 'timed out') !== false || stripos($error, 'errno 110') !== false
        || stripos($error, '(110)') !== false || stripos($error, '10060') !== false;
    if ($timedOut && in_array($port, [25, 465, 587], true)) {
        return 'Порт ' . $port . ' молчит: соединение ушло в таймаут, ответа не было вообще. Это не ошибка пароля и не ошибка сервера — трафик на этот порт не доходит. '
            . 'Частая причина — этот IP забанен firewall/fail2ban на почтовом сервере: тогда пакеты молча отбрасываются. '
            . 'Проверьте на сервере: fail2ban-client status, iptables -S | grep <IP>. '
            . 'Смотрите проверку соседних портов ниже: если открыт 587 — переключитесь на 587 + STARTTLS.';
    }
    if (stripos($error, 'Could not connect to SMTP host') !== false) {
        if ($encryption === 'ssl' && $port !== 465) {
            return 'Не удалось открыть SSL/TLS-соединение. Для SSL обычно нужен порт 465, для STARTTLS — 587. Проверьте порт и режим шифрования.';
        }
        if ($encryption === 'tls' && $port === 465) {
            return 'Порт 465 ждёт SSL/TLS сразу, а выбрано STARTTLS. Смените шифрование на SSL/TLS или порт на 587.';
        }
        return 'Сервер не открыл соединение: проверьте адрес, порт и доступность порта из контейнера (провайдер может блокировать исходящий SMTP).';
    }
    if (stripos($error, 'certificate') !== false || stripos($error, 'subjectAltName') !== false) {
        return 'Сертификат сервера не совпадает с именем: укажите в поле «SMTP-сервер» каноническое имя из сертификата.';
    }
    // PHPMailer пишет и «Could not authenticate», и «Authentication failed».
    if (stripos($error, 'authenticat') !== false || stripos($error, '535') !== false || stripos($error, '534') !== false) {
        return 'Сервер не принял логин или пароль. Для mail.ru нужен пароль для внешнего приложения, а не пароль от почты.';
    }
    if (stripos($error, 'timeout') !== false || stripos($error, 'timed out') !== false) {
        return 'Сервер не ответил за ' . DOCGEN_SMTP_CONNECT_TIMEOUT_SECONDS . ' секунд: порт закрыт, сеть медленная или адрес неверный.';
    }
    if ($errorText === '') {
        return 'Соединение не установлено, но PHPMailer не оставил текста ошибки — смотрите журнал ниже.';
    }
    return 'Соединение не установлено: ' . mb_substr($error, 0, 300, 'UTF-8');
}

function docgenTestSmtp(): never
{
    try {
        // Be explicit: even if this handler is ever called outside docgenBoot(),
        // no other request may be blocked by the session file while we connect.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $override = null;
        $overridePassword = null;
        $accountId = trim((string) ($_POST['account_id'] ?? ''));
        if (isset($_POST['host'])) {
            [$override, $formPassword] = docgenSmtpSettingsFromRequest();
            $overridePassword = $formPassword ?? ($accountId !== '' ? docgenSmtpAccountSecret($accountId) : null);
        } elseif ($accountId !== '') {
            $override = docgenSmtpAccount($accountId);
            $overridePassword = docgenSmtpAccountSecret($accountId);
        }
        $settings = $override === null ? docgenSmtpSettings() : array_merge(docgenSmtpDefaults(), $override);
        $password = (string) ($overridePassword ?? (string) (docgenSmtpSecret()['password'] ?? ''));
        $diagnostics = docgenSmtpDiagnose($settings, $password);
        $diagnostics['error'] = $diagnostics['ok'] ? '' : (string) $diagnostics['summary'];
        sendJson($diagnostics, $diagnostics['ok'] ? 200 : 502);
    } catch (Throwable $e) {
        sendJson([
            'ok' => false,
            'error' => 'Проверка SMTP не прошла: ' . mb_substr(docgenSmtpMaskSecrets($e->getMessage(), (string) ($overridePassword ?? '')), 0, 800, 'UTF-8'),
            'summary' => 'Проверка не запустилась.',
            'steps' => [],
            'transcript' => '',
        ], 502);
    }
}

function docgenUpdateQueueItem(): never
{
    $id = trim((string) ($_POST['id'] ?? ''));
    try {
        $meta = docgenReadQueueItem($id);
    } catch (Throwable $e) {
        sendJson(['ok' => false, 'error' => $e->getMessage()], 404);
    }
    if (($meta['status'] ?? '') === 'sent') {
        sendJson(['ok' => false, 'error' => 'Уже отправленное письмо нельзя изменить.'], 409);
    }
    $to = trim((string) ($_POST['to'] ?? ''));
    $cc = trim((string) ($_POST['cc'] ?? ''));
    $subject = trim((string) ($_POST['subject'] ?? ''));
    $body = (string) ($_POST['body'] ?? '');
    if (mb_strlen($to, 'UTF-8') > 2000 || mb_strlen($cc, 'UTF-8') > 4000 || mb_strlen($subject, 'UTF-8') > 500 || mb_strlen($body, 'UTF-8') > 20_000) {
        sendJson(['ok' => false, 'error' => 'Одно из полей письма превышает ограничение по длине.'], 422);
    }
    if (preg_match('/[\r\n]/u', $subject)) {
        sendJson(['ok' => false, 'error' => 'Тема письма не должна содержать переносы строк.'], 422);
    }
    $hasHtml = trim((string) ($meta['bodyHtml'] ?? '')) !== '';
    if ($hasHtml && trim($body) === '') {
        sendJson(['ok' => false, 'error' => 'У письма с HTML-дизайном должна быть текстовая версия. Заполните поле «Текстовая версия».'], 422);
    }
    $meta['to'] = $to;
    $meta['cc'] = $cc;
    $meta['subject'] = $subject;
    $meta['body'] = $body;
    if ($hasHtml) {
        // A hand-written text alternative is now the operator's own choice.
        $meta['htmlFallback'] = false;
    }
    $meta['lastError'] = '';
    docgenSaveQueueItem($meta);
    sendJson(['ok' => true, 'item' => $meta]);
}

/** Deliver one already validated queue item. Marks it sending/failed/sent. */
function docgenDeliverPreparedItem(array $meta, string $dir, string $pdfPath, array $to, array $cc): array
{
    $id = (string) ($meta['id'] ?? '');
    $lock = @fopen($dir . '/.send.lock', 'c');
    if (!is_resource($lock) || !flock($lock, LOCK_EX | LOCK_NB)) {
        if (is_resource($lock)) {
            fclose($lock);
        }
        throw new RuntimeException('Это письмо уже обрабатывается.');
    }
    try {
        $current = docgenReadQueueItem($id);
        if (($current['status'] ?? '') === 'sent' || ($current['status'] ?? '') === 'sending') {
            throw new RuntimeException('Статус письма уже изменился. Обновите очередь.');
        }
        $current['status'] = 'sending';
        $current['sendStartedAt'] = date(DATE_ATOM);
        $current['lastError'] = '';
        docgenSaveQueueItem($current);
        $queueAccountId = trim((string) ($current['smtpAccountId'] ?? ''));
        if ($queueAccountId !== '') {
            $queueAccount = docgenSmtpAccount($queueAccountId);
            if (($queueAccount['id'] ?? '') !== $queueAccountId) {
                throw new RuntimeException('SMTP-ящик, выбранный при формировании письма, был удалён. Восстановите его или сформируйте очередь заново.');
            }
            $mailer = docgenBuildMailer($queueAccount, docgenSmtpAccountSecret($queueAccountId));
        } else {
            $mailer = docgenBuildMailer();
        }
        foreach ($to as $email) {
            $mailer->addAddress($email);
        }
        $toKeys = array_fill_keys(array_map(static fn(string $email): string => mb_strtolower($email, 'UTF-8'), $to), true);
        foreach ($cc as $email) {
            if (!isset($toKeys[mb_strtolower($email, 'UTF-8')])) {
                $mailer->addCC($email);
            }
        }
        $mailer->Subject = trim((string) ($current['subject'] ?? ''));
        $parts = docgenLetterMailParts($current);
        if ($parts['html'] !== '') {
            // Always multipart/alternative: a text part goes with every HTML letter.
            $mailer->isHTML(true);
            $mailer->Body = $parts['html'];
            $mailer->AltBody = $parts['text'];
        } else {
            $mailer->isHTML(false);
            $mailer->Body = $parts['text'];
            $mailer->AltBody = '';
        }
        $mailer->addAttachment($pdfPath, safeFilename((string) ($current['filename'] ?? 'Документ')) . '.pdf', 'base64', 'application/pdf');
        $mailer->send();
        $current['status'] = 'sent';
        $current['sentAt'] = date(DATE_ATOM);
        $current['lastError'] = '';
        $current['reviewedAt'] = date(DATE_ATOM);
        // Файлы отправленного письма больше не нужны: на 20 000 писем это
        // несколько гигабайт. meta.json остаётся как запись в журнале.
        $current['filesCleaned'] = docgenCleanupSentFiles($dir);
        docgenSaveQueueItem($current);
        // Manual and scheduled letters share the provider quota, so both are
        // counted against the mailbox daily cap.
        try {
            docgenCronCountSent(docgenCronItemAccountId($current), 1);
        } catch (Throwable $ignored) {
            // Counting must never turn a sent letter into a failure.
        }
        return ['ok' => true, 'item' => $current];
    } catch (Throwable $e) {
        try {
            $failed = docgenReadQueueItem($id);
            $failed['status'] = 'failed';
            $failed['lastError'] = mb_substr($e->getMessage(), 0, 1000, 'UTF-8');
            $failed['failedAt'] = date(DATE_ATOM);
            docgenSaveQueueItem($failed);
        } catch (Throwable $ignored) {
        }
        throw $e;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function docgenSendQueueItem(): never
{
    if ((string) ($_POST['confirmed'] ?? '') !== '1') {
        sendJson(['ok' => false, 'error' => 'Перед отправкой подтвердите, что проверили PDF, получателей, тему и текст.'], 422);
    }
    $id = trim((string) ($_POST['id'] ?? ''));
    try {
        $dir = docgenQueuePath($id);
        $meta = docgenReadQueueItem($id);
    } catch (Throwable $e) {
        sendJson(['ok' => false, 'error' => $e->getMessage()], 404);
    }
    if (($meta['status'] ?? '') === 'sent') {
        sendJson(['ok' => false, 'error' => 'Это письмо уже отправлено.'], 409);
    }
    if (($meta['status'] ?? '') === 'sending') {
        sendJson(['ok' => false, 'error' => 'Статус отправки неизвестен. Не повторяйте её, пока не проверите папку «Отправленные».'], 409);
    }
    $pdfPath = $dir . '/document.pdf';
    if (!is_file($pdfPath) || filesize($pdfPath) === 0) {
        sendJson(['ok' => false, 'error' => 'PDF-вложение отсутствует.'], 404);
    }
    if (trim((string) ($meta['smtpAccountId'] ?? '')) === '') {
        sendJson(['ok' => false, 'error' => 'У письма не выбран ящик отправки. Передайте пачку в очередь на главной странице и выберите ящик при проверке.'], 422);
    }
    $toText = (string) ($meta['to'] ?? '');
    $ccText = (string) ($meta['cc'] ?? '');
    if (docgenHasUnparsedEmailText($toText) || docgenHasUnparsedEmailText($ccText)) {
        sendJson(['ok' => false, 'error' => 'Проверьте адреса: используйте email-адреса, разделённые запятыми или точками с запятой.'], 422);
    }
    $to = docgenEmailAddresses($toText);
    $cc = docgenEmailAddresses($ccText);
    if (!$to) {
        sendJson(['ok' => false, 'error' => 'Укажите хотя бы один корректный основной email (поле «Кому»).'], 422);
    }
    try {
        $result = docgenDeliverPreparedItem($meta, $dir, $pdfPath, $to, $cc);
        sendJson(['ok' => true, 'item' => $result['item'], 'message' => 'Письмо отправлено одному адресату/группе получателей.']);
    } catch (Throwable $e) {
        $message = mb_substr($e->getMessage(), 0, 800, 'UTF-8');
        if (docgenIsRateLimitError($message)) {
            // Put the mailbox on hold so the scheduler does not keep pushing.
            try {
                docgenCronNoteRateLimit(docgenCronItemAccountId($meta), $message);
            } catch (Throwable $ignored) {
            }
            sendJson([
                'ok' => false,
                'error' => 'Почтовый сервис ответил «слишком часто» (лимит отправки). Автоотправка этого ящика приостановлена на 30 минут, письмо можно повторить позже. Подождите 15–60 минут и не отправляйте подряд.',
                'rateLimited' => true,
                'pauseSeconds' => docgenCronRateLimitPauseSeconds(),
            ], 429);
        }
        sendJson(['ok' => false, 'error' => 'Отправка не удалась: ' . $message], 502);
    }
}
/** Per-mailbox clock: restore the first run from the old global state file. */
function docgenCronAccountPath(string $accountId, string $suffix): string
{
    if (preg_match('/^[A-Za-z0-9_-]{1,80}$/', $accountId) !== 1) {
        throw new RuntimeException('Некорректный идентификатор SMTP-ящика.');
    }
    return DOCGEN_CRON_ACCOUNT_DIR . '/' . $accountId . '.' . $suffix;
}

function docgenCronAccountLastSend(string $accountId): float
{
    $statePath = docgenCronAccountPath($accountId, 'state.json');
    $state = is_file($statePath) ? docgenReadJson($statePath, []) : [];
    if (isset($state['lastSendAt'])) {
        return (float) $state['lastSendAt'];
    }
    $legacy = docgenReadJson(DOCGEN_CRON_STATE_FILE, []);
    return (float) ($legacy['lastSendAt'] ?? 0);
}

function docgenCronItemAccountId(array $item): string
{
    $id = trim((string) ($item['smtpAccountId'] ?? ''));
    if (preg_match('/^[A-Za-z0-9_-]{1,80}$/', $id) === 1) {
        return $id;
    }
    return (string) docgenSmtpAccountStore()['defaultId'];
}

/** Mark "sending" letters whose delivery was interrupted as retryable. */
function docgenCronRecoverStale(?string $accountId): void
{
    $batchById = [];
    foreach (docgenBatchList() as $batch) {
        $batchById[(string) $batch['id']] = $batch;
    }
    foreach (docgenQueueList() as $item) {
        if (($item['status'] ?? '') !== 'sending') {
            continue;
        }
        if ($accountId !== null && docgenCronItemAccountId($item) !== $accountId) {
            continue;
        }
        $batch = $batchById[(string) ($item['batchId'] ?? '')] ?? [];
        // Письма задач рассылки не принадлежат пачкам: их готовность к отправке
        // определяет сама задача, а не статус пачки.
        $isMailingLetter = preg_match('/^[a-f0-9]{32}$/', (string) ($item['mailingTaskId'] ?? '')) === 1;
        if (!in_array(($batch['status'] ?? ''), ['scheduled', 'sending'], true) && !$isMailingLetter) {
            continue;
        }
        $started = strtotime((string) ($item['sendStartedAt'] ?? ''));
        if ($started !== false && time() - $started > 600) {
            $item['status'] = 'scheduled';
            $item['lastError'] = 'Отправка прервана, повтор по расписанию.';
            unset($item['sendStartedAt']);
            docgenSaveQueueItem($item);
        }
    }
}

/** Scheduled letters of one mailbox (or all of them for the coordinator). */
function docgenCronDueItems(?string $accountId): array
{
    $batchById = [];
    foreach (docgenBatchList() as $batch) {
        $batchById[(string) $batch['id']] = $batch;
    }
    $due = [];
    foreach (docgenQueueList() as $item) {
        if (($item['status'] ?? '') !== 'scheduled') {
            continue;
        }
        if ($accountId !== null && docgenCronItemAccountId($item) !== $accountId) {
            continue;
        }
        $batch = $batchById[(string) ($item['batchId'] ?? '')] ?? [];
        // Письма привязанной задачи рассылки идут в расписании без пачки:
        // задача создана уже с ящиком, поэтому отдельная проверка пачки не нужна.
        $isMailingLetter = preg_match('/^[a-f0-9]{32}$/', (string) ($item['mailingTaskId'] ?? '')) === 1;
        if (in_array(($batch['status'] ?? ''), ['scheduled', 'sending'], true) || $isMailingLetter) {
            $due[] = $item;
        }
    }
    usort($due, static function (array $a, array $b) use ($batchById): int {
        $priorityA = (int) ($batchById[(string) ($a['batchId'] ?? '')]['priority'] ?? 0);
        $priorityB = (int) ($batchById[(string) ($b['batchId'] ?? '')]['priority'] ?? 0);
        if ($priorityA !== $priorityB) {
            return $priorityA <=> $priorityB;
        }
        return strcmp((string) ($a['createdAt'] ?? ''), (string) ($b['createdAt'] ?? ''));
    });
    return $due;
}

function docgenCronRefreshBatch(string $batchId): array
{
    $batch = docgenBatchMeta($batchId);
    if (!$batch || $batchId === 'legacy') {
        return [];
    }
    $sent = 0;
    $failed = 0;
    $pending = 0;
    foreach (docgenBatchItems($batchId) as $batchItem) {
        $status = (string) ($batchItem['status'] ?? '');
        if ($status === 'sent') {
            $sent++;
        } elseif ($status === 'failed') {
            $failed++;
        } elseif (in_array($status, ['queued', 'scheduled', 'sending', 'paused'], true)) {
            $pending++;
        }
    }
    $batch['sentCount'] = $sent;
    $batch['failedCount'] = $failed;
    $batch['status'] = $pending > 0 ? 'scheduled' : 'done';
    $batch['updatedAt'] = date(DATE_ATOM);
    docgenSaveBatch($batch);
    return ['id' => $batchId, 'status' => $batch['status'], 'sent' => $sent, 'failed' => $failed];
}

/** Current time in the server's timezone, used for the sending window. */
function docgenNowMinutes(): int
{
    $now = getdate();
    return ((int) $now['hours']) * 60 + (int) $now['minutes'];
}

function docgenClockMinutes(string $hhmm): int
{
    [$hours, $minutes] = array_map('intval', explode(':', $hhmm));
    return $hours * 60 + $minutes;
}

/**
 * May the scheduler send right now? Outside the configured window letters wait
 * for the next working period instead of arriving at 3 a.m., and on weekends
 * nothing is sent when weekdaysOnly is checked. Manual one-by-one sending from
 * the review card is never blocked — the operator decides that himself.
 */
function docgenCronWithinWindow(?array $settings = null): array
{
    $settings = $settings ?? docgenMailingSettings();
    $now = docgenNowMinutes();
    $start = docgenClockMinutes((string) $settings['windowStart']);
    $end = docgenClockMinutes((string) $settings['windowEnd']);
    if ($now < $start || $now >= $end) {
        return [false, 'Вне окна отправки ' . $settings['windowStart'] . '–' . $settings['windowEnd'] . ' — письма ждут следующего рабочего периода.'];
    }
    if (!empty($settings['weekdaysOnly']) && (int) date('N') >= 6) {
        return [false, 'Выходной день: отправка по расписанию выключена до понедельника.'];
    }
    return [true, ''];
}

/** Letters sent by this mailbox since local midnight (shared send state). */
function docgenCronSentToday(string $accountId): int
{
    $statePath = docgenCronAccountPath($accountId, 'state.json');
    $state = is_file($statePath) ? docgenReadJson($statePath, []) : [];
    $day = (string) ($state['sentDay'] ?? '');
    if ($day !== date('Y-m-d')) {
        return 0;
    }
    return max(0, (int) ($state['sentToday'] ?? 0));
}

function docgenCronCountSent(string $accountId, int $sent): void
{
    $statePath = docgenCronAccountPath($accountId, 'state.json');
    $state = is_file($statePath) ? docgenReadJson($statePath, []) : [];
    $today = date('Y-m-d');
    $count = ((string) ($state['sentDay'] ?? '') === $today ? (int) ($state['sentToday'] ?? 0) : 0) + $sent;
    $state['sentDay'] = $today;
    $state['sentToday'] = $count;
    $state['updatedAt'] = date(DATE_ATOM);
    docgenWriteJson($statePath, $state);
}

/**
 * After the provider answers 421 4.7.0 / "too many messages" the mailbox is
 * put on hold: hammering it would extend the block and hurt the sender
 * reputation. 30 minutes is the conservative end of Mail.ru's rate-limit pause.
 */
function docgenCronRateLimitPauseSeconds(): int
{
    return 1800;
}

function docgenCronNoteRateLimit(string $accountId, string $message): void
{
    $statePath = docgenCronAccountPath($accountId, 'state.json');
    $state = is_file($statePath) ? docgenReadJson($statePath, []) : [];
    $state['pauseUntil'] = time() + docgenCronRateLimitPauseSeconds();
    $state['pauseReason'] = mb_substr($message, 0, 400, 'UTF-8');
    $state['updatedAt'] = date(DATE_ATOM);
    docgenWriteJson($statePath, $state);
}

/** Seconds left of a rate-limit hold (0 when the mailbox may send again). */
function docgenCronPauseRemaining(string $accountId): int
{
    $statePath = docgenCronAccountPath($accountId, 'state.json');
    $state = is_file($statePath) ? docgenReadJson($statePath, []) : [];
    $until = (int) ($state['pauseUntil'] ?? 0);
    return max(0, $until - time());
}

/**
 * Сетевой сбой: сервер не ответил вообще или соединение не открылось.
 * Так выглядит и бан fail2ban (пакеты молча отбрасываются), и упавший
 * хост. Повторять попытки в этом состоянии нельзя: именно серия
 * неудачных подключений и приводит к бану.
 */
function docgenIsNetworkError(string $message): bool
{
    return preg_match(
        '/Could not connect to SMTP host|Failed to connect to server|Connection (timed out|refused)|'
        . 'stream_socket_client|errno 1(10|11)|\b(110|111)\b|Network (is )?unreachable|'
        . 'SMTP Connect\(\) failed|Connection closed|Lost connection/i',
        $message
    ) === 1;
}

/** Пауза после сетевого сбоя: короче, чем после лимита, но достаточная, чтобы не долбить. */
function docgenCronNetworkPauseSeconds(): int
{
    return 900;
}

function docgenCronNoteNetworkFailure(string $accountId, string $message): void
{
    $statePath = docgenCronAccountPath($accountId, 'state.json');
    $state = is_file($statePath) ? docgenReadJson($statePath, []) : [];
    $state['networkPauseUntil'] = time() + docgenCronNetworkPauseSeconds();
    $state['networkPauseReason'] = mb_substr($message, 0, 400, 'UTF-8');
    $state['updatedAt'] = date(DATE_ATOM);
    docgenWriteJson($statePath, $state);
}

function docgenCronNetworkPauseRemaining(string $accountId): int
{
    $statePath = docgenCronAccountPath($accountId, 'state.json');
    $state = is_file($statePath) ? docgenReadJson($statePath, []) : [];
    return max(0, (int) ($state['networkPauseUntil'] ?? 0) - time());
}

/** Понятная причина для интерфейса: бан firewall выглядит именно так. */
function docgenSmtpNetworkErrorHint(): string
{
    return 'Сервер не отвечает по этому порту вообще: соединение уходит в таймаут или отбрасывается. '
        . 'Так выглядит и блокировка firewall/fail2ban, и запрет исходящей почты у провайдера. '
        . 'Отправка приостановлена, чтобы серия попыток не продлила бан. '
        . 'Проверьте, не забанен ли IP: iptables -S | grep <IP>, fail2ban-client status.';
}

/** True when a delivery error means "now is too fast" rather than "bad letter". */
function docgenIsRateLimitError(string $message): bool
{
    return preg_match('/\b421\b|4\.7\.0|ratelimit|rate limit|too many (messages|letters)|превышен лимит|слишком много/i', $message) === 1;
}

/** Send one mailbox's due letters at its own pace. */
function docgenCronSendAccount(string $accountId): array
{
    $result = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'reason' => '', 'batches' => [], 'id' => $accountId, 'accountId' => $accountId];
    docgenEnsureDir(DOCGEN_CRON_ACCOUNT_DIR);
    $lockPath = docgenCronAccountPath($accountId, 'lock');
    $lock = @fopen($lockPath, 'c');
    if (!is_resource($lock) || !flock($lock, LOCK_EX | LOCK_NB)) {
        if (is_resource($lock)) {
            fclose($lock);
        }
        $result['reason'] = 'already_running';
        return $result;
    }
    try {
        docgenCronRecoverStale($accountId);
        // A rate-limit hold wins over everything: sending into a 421 extends it.
        $pauseLeft = docgenCronPauseRemaining($accountId);
        if ($pauseLeft > 0) {
            $result['reason'] = 'rate_limit_pause';
            $result['pauseLeft'] = $pauseLeft;
            return $result;
        }
        // Сетевой сбой (в том числе бан fail2ban) — тоже пауза: пока сервер
        // молчит, любая попытка только подтверждает firewall, что мы «атакуем».
        $networkPauseLeft = docgenCronNetworkPauseRemaining($accountId);
        if ($networkPauseLeft > 0) {
            $result['reason'] = 'network_pause';
            $result['pauseLeft'] = $networkPauseLeft;
            $result['hint'] = docgenSmtpNetworkErrorHint();
            return $result;
        }
        $mailing = docgenMailingSettings();
        [$inWindow, $windowReason] = docgenCronWithinWindow($mailing);
        if (!$inWindow) {
            $result['reason'] = 'outside_window';
            $result['window'] = $windowReason;
            return $result;
        }
        $limit = docgenCronAccountLimit($accountId, $mailing);
        $dailyCap = (int) ($mailing['dailyCap'] ?? 0);
        if ($dailyCap > 0) {
            $alreadySent = docgenCronSentToday($accountId);
            if ($alreadySent >= $dailyCap) {
                $result['reason'] = 'daily_cap';
                $result['sentToday'] = $alreadySent;
                return $result;
            }
            $limit = min($limit, $dailyCap - $alreadySent);
        }
        $accountDue = docgenCronDueItems($accountId);
        if (!$accountDue) {
            $result['reason'] = 'no_due';
            return $result;
        }
        // Лимиты отдельных задач рассылки: внутри общего потока ящика задача
        // не может превысить собственные письма в минуту и в день. Ручная
        // отправка одного письма лимитами задачи не ограничивается.
        $taskLimits = [];
        $taskSentMinute = [];
        $taskSentToday = [];
        $taskSelectedMinute = [];
        $taskSelectedToday = [];
        if (function_exists('docgenMailingTaskAllowances') && function_exists('docgenMailingTask')) {
            $allowances = docgenMailingTaskAllowances(docgenQueueList());
            foreach ($accountDue as $candidate) {
                $candidateTaskId = trim((string) ($candidate['mailingTaskId'] ?? ''));
                if ($candidateTaskId === '' || isset($taskLimits[$candidateTaskId])) {
                    continue;
                }
                $candidateTask = docgenMailingTask($candidateTaskId);
                if (!$candidateTask) {
                    continue;
                }
                $taskLimits[$candidateTaskId] = [
                    'rate' => (int) ($candidateTask['ratePerMinute'] ?? 0),
                    'daily' => (int) ($candidateTask['dailyLimit'] ?? 0),
                ];
                $taskSentMinute[$candidateTaskId] = (int) ($allowances[$candidateTaskId]['sentLastMinute'] ?? 0);
                $taskSentToday[$candidateTaskId] = (int) ($allowances[$candidateTaskId]['sentToday'] ?? 0);
                $taskSelectedMinute[$candidateTaskId] = 0;
                $taskSelectedToday[$candidateTaskId] = 0;
            }
        }
        $due = [];
        $taskLimited = 0;
        foreach ($accountDue as $candidate) {
            if (count($due) >= $limit) {
                break;
            }
            $candidateTaskId = trim((string) ($candidate['mailingTaskId'] ?? ''));
            if ($candidateTaskId !== '' && isset($taskLimits[$candidateTaskId])) {
                $taskLimit = $taskLimits[$candidateTaskId];
                if ($taskLimit['rate'] > 0 && $taskSentMinute[$candidateTaskId] + $taskSelectedMinute[$candidateTaskId] >= $taskLimit['rate']) {
                    $taskLimited++;
                    continue;
                }
                if ($taskLimit['daily'] > 0 && $taskSentToday[$candidateTaskId] + $taskSelectedToday[$candidateTaskId] >= $taskLimit['daily']) {
                    $taskLimited++;
                    continue;
                }
                $taskSelectedMinute[$candidateTaskId]++;
                $taskSelectedToday[$candidateTaskId]++;
            }
            $due[] = $candidate;
        }
        if (!$due) {
            $result['reason'] = $taskLimited > 0 ? 'task_limit' : 'no_due';
            $result['skipped'] = $taskLimited;
            $result['taskLimited'] = $taskLimited;
            return $result;
        }
        $lastSendAt = docgenCronAccountLastSend($accountId);
        // Random gap on top of the fixed interval: an exactly periodic stream is
        // the clearest bot signature, so each letter waits a little longer.
        $jitterMax = (int) ($mailing['jitterSeconds'] ?? 0);
        $affected = [];
        foreach ($due as $index => $item) {
            $gap = 60.0 / $limit + ($jitterMax > 0 ? random_int(0, $jitterMax) : 0);
            $target = $lastSendAt + $gap;
            $wait = $target - microtime(true);
            if ($wait > 0) {
                if ($wait > 65) {
                    $result['skipped']++;
                    continue;
                }
                usleep((int) ($wait * 1_000_000));
            }
            $batchId = (string) ($item['batchId'] ?? '');
            $affected[$batchId] = true;
            $dir = docgenQueuePath((string) $item['id']);
            $pdfPath = $dir . '/document.pdf';
            $toText = (string) ($item['to'] ?? '');
            $ccText = (string) ($item['cc'] ?? '');
            $to = docgenHasUnparsedEmailText($toText) || docgenHasUnparsedEmailText($ccText) ? [] : docgenEmailAddresses($toText);
            $cc = docgenHasUnparsedEmailText($ccText) ? [] : docgenEmailAddresses($ccText);
            if (!$to || !is_file($pdfPath) || filesize($pdfPath) === 0) {
                $failed = docgenReadQueueItem((string) $item['id']);
                $failed['status'] = 'failed';
                $failed['lastError'] = 'Нет корректного получателя или PDF-вложения.';
                $failed['failedAt'] = date(DATE_ATOM);
                docgenSaveQueueItem($failed);
                $result['failed']++;
            } else {
                try {
                    docgenDeliverPreparedItem($item, $dir, $pdfPath, $to, $cc);
                    $result['sent']++;
                } catch (Throwable $e) {
                    $result['failed']++;
                    if (docgenIsNetworkError($e->getMessage())) {
                        // Письмо остаётся в расписании: дело не в адресе и не
                        // в тексте, а в том, что сервер сейчас недоступен.
                        docgenCronNoteNetworkFailure($accountId, $e->getMessage());
                        $result['reason'] = 'network_error';
                        $result['pauseLeft'] = docgenCronNetworkPauseSeconds();
                        $result['hint'] = docgenSmtpNetworkErrorHint();
                        try {
                            $again = docgenReadQueueItem((string) $item['id']);
                            $again['status'] = 'scheduled';
                            $again['lastError'] = 'Сервер не ответил: отправка приостановлена на 15 минут, письмо осталось в расписании. ' . docgenSmtpNetworkErrorHint();
                            docgenSaveQueueItem($again);
                        } catch (Throwable $ignored) {
                        }
                        break;
                    }
                    if (docgenIsRateLimitError($e->getMessage())) {
                        // The provider said "too fast": hold this mailbox and stop
                        // the run instead of burning the rest of the batch.
                        docgenCronNoteRateLimit($accountId, $e->getMessage());
                        $result['reason'] = 'rate_limit';
                        $result['pauseLeft'] = docgenCronRateLimitPauseSeconds();
                        // The letter stays retryable, it is not a bad address.
                        try {
                            $again = docgenReadQueueItem((string) $item['id']);
                            $again['status'] = 'scheduled';
                            $again['lastError'] = 'Почтовый сервис ответил «слишком часто» (лимит). Отправка приостановлена на 30 минут, письмо осталось в расписании.';
                            docgenSaveQueueItem($again);
                        } catch (Throwable $ignored) {
                        }
                        break;
                    }
                }
            }
            $lastSendAt = microtime(true);
            $statePath = docgenCronAccountPath($accountId, 'state.json');
            $state = is_file($statePath) ? docgenReadJson($statePath, []) : [];
            $state['lastSendAt'] = $lastSendAt;
            $state['updatedAt'] = date(DATE_ATOM);
            docgenWriteJson($statePath, $state);
        }
        foreach (array_keys($affected) as $affectedBatchId) {
            $info = docgenCronRefreshBatch((string) $affectedBatchId);
            if ($info) {
                $result['batches'][] = $info;
            }
        }
        if ($result['sent'] === 0 && $result['failed'] === 0 && $result['skipped'] > 0) {
            $result['reason'] = 'rate_limited';
        }
        return $result;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * One CLI run. The coordinator gives every mailbox its own worker process, so
 * different SMTP accounts really send in parallel, each at its own limit.
 * Direct calls (harnesses, CLI without process support) fall back to a
 * sequential loop with the same per-account locks and clocks.
 */
function docgenCronSend(?string $accountId = null, bool $spawnWorkers = false): array
{
    if ($accountId !== null && $accountId !== '') {
        return docgenCronSendAccount($accountId);
    }
    $result = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'reason' => '', 'batches' => [], 'accounts' => []];
    $lock = @fopen(DOCGEN_CRON_LOCK_FILE, 'c');
    if (!is_resource($lock) || !flock($lock, LOCK_EX | LOCK_NB)) {
        if (is_resource($lock)) {
            fclose($lock);
        }
        $result['reason'] = 'already_running';
        return $result;
    }
    try {
        docgenCronRecoverStale(null);
        $grouped = [];
        foreach (docgenCronDueItems(null) as $item) {
            $grouped[docgenCronItemAccountId($item)][] = $item;
        }
        if (!$grouped) {
            $result['reason'] = 'no_due';
            return $result;
        }
        $workers = [];
        if ($spawnWorkers && count($grouped) > 1 && function_exists('proc_open') && function_exists('proc_close')) {
            $phpBinary = PHP_BINARY !== '' ? PHP_BINARY : 'php';
            $script = __DIR__ . '/cron_send.php';
            foreach (array_keys($grouped) as $id) {
                $command = escapeshellarg($phpBinary) . ' ' . escapeshellarg($script) . ' --account=' . escapeshellarg((string) $id);
                $pipes = [];
                $process = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                if (!is_resource($process)) {
                    foreach ($workers as $opened) {
                        fclose($opened['pipes'][0]);
                        fclose($opened['pipes'][1]);
                        proc_close($opened['process']);
                    }
                    $workers = [];
                    break;
                }
                fclose($pipes[0]);
                $workers[] = ['id' => (string) $id, 'process' => $process, 'pipes' => [$pipes[1], $pipes[2]]];
            }
        }
        if ($workers) {
            foreach ($workers as $worker) {
                $out = stream_get_contents($worker['pipes'][0]);
                $err = stream_get_contents($worker['pipes'][1]);
                fclose($worker['pipes'][0]);
                fclose($worker['pipes'][1]);
                $code = proc_close($worker['process']);
                $parsed = json_decode(trim((string) $out), true);
                if (!is_array($parsed) || ($parsed['ok'] ?? false) !== true) {
                    $parsed = ['sent' => 0, 'failed' => 1, 'reason' => 'worker_error', 'error' => mb_substr(trim((string) $err), 0, 400)];
                }
                $result['accounts'][] = ['id' => $worker['id']] + $parsed;
                $result['sent'] += (int) ($parsed['sent'] ?? 0);
                $result['failed'] += (int) ($parsed['failed'] ?? 0);
                $result['skipped'] += (int) ($parsed['skipped'] ?? 0);
                foreach ($parsed['batches'] ?? [] as $info) {
                    $result['batches'][] = $info;
                }
                unset($code);
            }
        } else {
            foreach (array_keys($grouped) as $id) {
                $parsed = docgenCronSendAccount((string) $id);
                $result['accounts'][] = $parsed;
                $result['sent'] += $parsed['sent'];
                $result['failed'] += $parsed['failed'];
                $result['skipped'] += $parsed['skipped'];
                foreach ($parsed['batches'] as $info) {
                    $result['batches'][] = $info;
                }
            }
        }
        if ($result['sent'] === 0 && $result['failed'] === 0 && ($result['skipped'] > 0 || $result['accounts'])) {
            $result['reason'] = 'rate_limited';
        }
        return $result;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function docgenDispatch(string $action): void
{
    $postActions = ['save_table_view', 'template_excluded', 'save_template', 'rename_template', 'copy_template', 'replace_template_file', 'delete_template', 'analyze', 'generate', 'save_smtp_settings', 'add_smtp_account', 'delete_smtp_account', 'save_letter_template', 'test_smtp', 'save_dadata_settings', 'check_managers', 'dadata_fetch', 'save_records_bulk', 'update_queue_item', 'send_queue_item', 'mailing_create', 'mailing_action', 'review_batch', 'cancel_batch', 'retry_batch', 'pause_batch', 'resume_batch', 'delete_batch', 'move_batch', 'save_mailing_settings', 'save_ai_settings', 'ai_test', 'ai_models', 'ai_manager_check', 'preview_excel_import', 'commit_excel_import', 'export_excel', 'add_table_column', 'add_table_section', 'backup_export', 'backup_preview', 'backup_import'];
    $getActions = ['templates', 'template_content', 'smtp_settings', 'letter_template', 'mailing_settings', 'dadata_settings', 'queue', 'queue_file', 'download', 'generate_progress', 'records', 'records_ids', 'record', 'table_view', 'mailing_tasks', 'mailing_task', 'mailing_accounts', 'ai_settings'];
    $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if (in_array($action, $postActions, true) && $method !== 'POST') {
        sendJson(['ok' => false, 'error' => 'Для этого действия используйте POST.'], 405);
    }
    if (in_array($action, $getActions, true) && $method !== 'GET') {
        sendJson(['ok' => false, 'error' => 'Для этого действия используйте GET.'], 405);
    }
    switch ($action) {
        case 'mailing_tasks':
            docgenMailingTasksAction();
        case 'mailing_task':
            docgenMailingTaskAction();
        case 'mailing_accounts':
            docgenMailingAccountsAction();
        case 'table_view':
            sendJson(['ok' => true] + docgenTableView());
        case 'save_table_view':
            docgenSaveTableView();
        case 'record':
            docgenRecordById((string) ($_GET['id'] ?? ''));
        case 'records':
            docgenRecordsPage();
        case 'records_ids':
            docgenRecordsIds();
        case 'templates':
            sendJson(['ok' => true, 'templates' => docgenTemplateList()]);
        case 'save_template':
            docgenSaveTemplate();
        case 'rename_template':
            docgenRenameTemplate();
        case 'copy_template':
            docgenCopyTemplate();
        case 'replace_template_file':
            docgenReplaceTemplateFile();
        case 'delete_template':
            docgenDeleteTemplate();
        case 'template_content':
            docgenTemplateContent();
        case 'analyze':
            docgenAnalyze();
        case 'generate':
            docgenGenerate();
        case 'smtp_settings':
            sendJson(docgenSmtpPublicPayload());
        case 'letter_template':
            $letterTemplateId = trim((string) ($_GET['template_id'] ?? ''));
            if ($letterTemplateId === '__upload__' || $letterTemplateId === 'sample-docx') {
                $letterTemplateId = '';
            }
            if ($letterTemplateId !== '' && preg_match('/^[a-f0-9]{32}$/', $letterTemplateId) !== 1) {
                sendJson(['ok' => false, 'error' => 'Некорректный идентификатор шаблона.'], 400);
            }
            $letter = docgenTemplateLetterSettings($letterTemplateId);
            sendJson([
                'ok' => true,
                'settings' => $letter,
                'accountId' => $letter['smtpAccountId'],
                'templateId' => $letterTemplateId,
                'htmlAvailable' => docgenIsHtmlTemplateId($letterTemplateId),
            ]);
        case 'mailing_settings':
            sendJson(['ok' => true, 'settings' => docgenMailingSettings(), 'accounts' => docgenMailingAccounts()]);
        case 'save_mailing_settings':
            docgenSaveMailingSettings();
        case 'save_smtp_settings':
            docgenSaveSmtpSettings();
        case 'save_letter_template':
            docgenSaveLetterTemplate();
        case 'add_smtp_account':
            docgenAddSmtpAccount();
        case 'delete_smtp_account':
            docgenDeleteSmtpAccount();
        case 'test_smtp':
            docgenTestSmtp();
        case 'smtp_last_diagnose':
            sendJson(docgenSmtpLastDiagnose());
        case 'template_excluded':
            docgenSaveTemplateExcluding();
        case 'dadata_settings':
            sendJson(docgenDadataPublicPayload());
        case 'save_dadata_settings':
            docgenSaveDadataSettings();
        case 'ai_settings':
            sendJson(docgenAiPublicPayload());
        case 'save_ai_settings':
            docgenAiSaveSettingsAction();
        case 'ai_test':
            docgenAiTestAction();
        case 'ai_models':
            docgenAiModelsAction();
        case 'ai_manager_check':
            docgenAiManagerCheckAction();
        case 'check_managers':
            docgenCheckManagers();
        case 'generate_progress':
            docgenGenerateProgress();
        case 'backup_export':
            docgenBackupExport();
        case 'backup_preview':
            docgenBackupImportPreview();
        case 'backup_import':
            docgenBackupImportCommit();
        case 'dadata_fetch':
            docgenDadataFetchForUpdate();
        case 'save_records_bulk':
            handleBulkSaveRecords();
        case 'preview_excel_import':
            docgenExcelImportPreview();
        case 'commit_excel_import':
            docgenCommitExcelImport();
        case 'export_excel':
            docgenExportExcel();
        case 'add_table_column':
            docgenAddTableColumn();
        case 'add_table_section':
            docgenAddTableSection();
        case 'queue':
            sendJson(['ok' => true, 'items' => docgenQueueRecent(), 'batches' => docgenBatchList()]);
        case 'queue_file':
            docgenQueueFile();
        case 'update_queue_item':
            docgenUpdateQueueItem();
        case 'send_queue_item':
            docgenSendQueueItem();
        case 'mailing_create':
            docgenMailingCreateAction();
        case 'mailing_action':
            docgenMailingAction();
        case 'review_batch':
            docgenReviewBatch();
        case 'change_batch_account':
            docgenChangeBatchAccount();
        case 'cancel_batch':
            docgenCancelBatch();
        case 'retry_batch':
            docgenRetryBatch();
        case 'pause_batch':
            docgenPauseBatch();
        case 'resume_batch':
            docgenResumeBatch();
        case 'delete_batch':
            docgenDeleteBatch();
        case 'move_batch':
            docgenMoveBatch();
        case 'download':
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
                sendJson(['ok' => false, 'error' => 'Для скачивания используйте GET.'], 405);
            }
            docgenStreamDownload();
    }
}

/**
 * Доступ к книге записей и разбор DOCX.
 *
 * Эти функции раньше жили в index.php — рядом с HTML-страницей. Фоновой
 * генерации рассылок и cron-отправке они нужны без браузера, а index.php
 * в CLI не подключается, поэтому переехали сюда: features.php грузится и
 * веб-страницей, и cron_send.php.
 */

function loadJsonFile(string $path, array $fallback = []): array
{
    if (!is_file($path)) {
        return $fallback;
    }
    $decoded = json_decode((string) file_get_contents($path), true);
    return is_array($decoded) ? $decoded : $fallback;
}

function loadDataset(): array
{
    // A restored database lives in private storage and takes precedence over
    // the read-only book shipped with the application.
    $source = is_file(DOCGEN_DATA_OVERRIDE_FILE) ? DOCGEN_DATA_OVERRIDE_FILE : DATA_FILE;
    return docgenMergeUserTableData(loadJsonFile($source, ['origin' => '', 'sheets' => [], 'records' => []]));
}

function baseFields(array $record): array
{
    static $manualValues = null;
    static $savedEdits = null;
    static $customColumns = null;
    if ($manualValues === null) {
        $manualValues = loadDemoOverrides();
    }
    if ($savedEdits === null) {
        $savedEdits = loadRecordEdits();
    }
    $fields = recordFields($record);
    $id = (string) ($record['id'] ?? '');
    $manual = $manualValues[$id] ?? [];
    if (is_array($manual)) {
        foreach ($manual as $name => $value) {
            if (!array_key_exists($name, $fields)) {
                $fields[$name] = $value;
            }
        }
    }
    $edits = $savedEdits[$id] ?? [];
    if (is_array($edits)) {
        foreach ($edits as $name => $value) {
            $fields[$name] = $value;
        }
    }
    if ($customColumns === null) {
        $customColumns = docgenTableData()['columns'];
    }
    foreach ($customColumns as $column) {
        if (!array_key_exists($column, $fields)) {
            $fields[$column] = '';
        }
    }
    return $fields;
}

function scanDocxVariables(string $path): array
{
    $zip = new ZipArchive();
    $opened = $zip->open($path);
    if ($opened !== true || $zip->locateName('word/document.xml') === false) {
        if ($opened === true) {
            $zip->close();
        }
        throw new RuntimeException('Файл не похож на корректный DOCX-шаблон.');
    }

    $variables = [];
    $hasLegacy = false;
    $hasPhpWord = false;
    $wordNs = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        if (!is_string($name) || !preg_match('#^word/(document|header\d+|footer\d+|footnotes|endnotes)\.xml$#', $name)) {
            continue;
        }
        $xml = $zip->getFromName($name);
        if (!is_string($xml) || $xml === '') {
            continue;
        }
        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = true;
        $dom->formatOutput = false;
        if (!@$dom->loadXML($xml, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR)) {
            continue;
        }
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('w', $wordNs);
        foreach ($xpath->query('//w:p') as $paragraph) {
            $text = '';
            foreach ($xpath->query('.//w:t', $paragraph) as $textNode) {
                $text .= $textNode->textContent;
            }
            if ($text === '') {
                continue;
            }
            if (preg_match_all('/\$\{([^{}]+)\}/u', $text, $matches)) {
                $hasPhpWord = true;
                foreach ($matches[1] as $variable) {
                    $variable = trim($variable);
                    if ($variable !== '' && !isUuidLike($variable)) {
                        $variables[$variable] = true;
                    }
                }
            }
            if (preg_match_all('/(?<!\$)\{([^{}]+)\}/u', $text, $matches)) {
                foreach ($matches[1] as $variable) {
                    $variable = trim($variable);
                    if ($variable !== '' && !isUuidLike($variable)) {
                        $hasLegacy = true;
                        $variables[$variable] = true;
                    }
                }
            }
        }
    }
    $zip->close();

    $names = array_keys($variables);
    return [
        'fields' => $names,
        'syntax' => $hasLegacy && $hasPhpWord ? 'mixed' : ($hasLegacy ? 'filldocuments' : ($hasPhpWord ? 'phpword' : 'none')),
        'syntaxLabel' => $hasLegacy && $hasPhpWord ? 'Смешанный формат' : ($hasLegacy ? 'FillDocuments {поле}' : ($hasPhpWord ? 'PHPWord ${поле}' : 'переменные не найдены')),
    ];
}

function loadDemoOverrides(): array
{
    $source = is_file(DOCGEN_DEMO_OVERRIDES_FILE) ? DOCGEN_DEMO_OVERRIDES_FILE : DEMO_OVERRIDES_FILE;
    return loadJsonFile($source, []);
}

function loadRecordEdits(): array
{
    return loadJsonFile(RECORD_EDITS_FILE, []);
}

function isUuidLike(string $value): bool
{
    return (bool) preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i', trim($value));
}

function cleanupTree(string $path): void
{
    if (!is_dir($path)) {
        if (is_file($path)) {
            @unlink($path);
        }
        return;
    }
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $child = $path . DIRECTORY_SEPARATOR . $entry;
        if (is_dir($child)) {
            cleanupTree($child);
        } else {
            @unlink($child);
        }
    }
    @rmdir($path);
}

function recordFields(array $record): array
{
    $fields = $record['fields'] ?? [];
    return is_array($fields) ? $fields : [];
}

require_once __DIR__ . '/ai.php';

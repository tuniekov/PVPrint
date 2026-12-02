<?php
/**
 * Вёрстка печати под лист (03.12.2026): печатные формы нарядов → PDF на принт-сервере (POST /pdf, без печати).
 *
 *   php print_layout_pdf.php [<папка для html/pdf>] [<smena_id>]
 *   MODX_ROOT — корень сайта (по умолчанию дев vk-24); PRINTSERVER_URL / PRINTSERVER_KEY — принт-сервер
 *   (по умолчанию локальный http://127.0.0.1:3200 из PVPrint/printserver, ключ из его config.js).
 *
 * По смене (последняя, где есть наряды) — общая форма наряда gtsCraft (generate_print_html) нескольких типов,
 * Воздуховоды (CraftVozduhovod), Фланцы (CraftFlanec), Маркировка (секции gtsCraft); ориентации portrait / landscape /
 * auto. Проверки: в HTML есть @page и таблица с <colgroup> в мм, сумма ширин столбцов не больше ширины листа, ни один
 * столбец не уже 3 мм; PDF собран. Файлы html/pdf — в папку для глаз.
 */
define('MODX_API_MODE', true);
require (getenv('MODX_ROOT') ?: 'V:/OSPanel/home/modx.pl/public') . '/index.php';
$modx->setLogLevel(modX::LOG_LEVEL_ERROR); $modx->setLogTarget('ECHO');
$modx->initialize('web');
$modx->user = $modx->getObject('modUser', ['username' => 'ai']) ?: $modx->getObject('modUser', 1);
$modx->user->addSessionContext('web');
$out = rtrim($argv[1] ?? sys_get_temp_dir() . '/print_layout', '/\\');
if (!is_dir($out)) mkdir($out, 0777, true);
$psUrl = rtrim(getenv('PRINTSERVER_URL') ?: 'http://127.0.0.1:3200', '/');
$psKey = getenv('PRINTSERVER_KEY') ?: 'your-secret-api-key-here';
$fail = 0;
$check = function ($ok, $msg) use (&$fail) { echo ($ok ? 'OK   ' : 'FAIL ') . $msg . "\n"; if (!$ok) $fail++; };

$gc = $modx->getService('gtsCraft', 'gtsCraft', MODX_CORE_PATH . 'components/gtscraft/model/');
require_once MODX_CORE_PATH . 'components/gtscraft/model/naryads.class.php';
$nar = new Naryads($modx, $gc->config);
$L = $modx->getTableName('gcNaryadLink'); $S = $modx->getTableName('gcSmena');
$smenaId = (int)($argv[2] ?? 0) ?: (int)$modx->query("SELECT l.smena_id FROM $L l JOIN $S s ON s.id = l.smena_id
    WHERE s.date <= CURDATE() GROUP BY l.smena_id HAVING COUNT(DISTINCT l.naryad_id) >= 5 ORDER BY MAX(s.date) DESC LIMIT 1")->fetchColumn();
if (!$smenaId) { echo "SKIP нет смены с нарядами\n"; exit(0); }
$eq = function ($v) { return ['operator' => 'and', 'constraints' => [['value' => $v, 'matchMode' => 'equals']]]; };
$naryads = $modx->query("SELECT naryad_id, COUNT(*) c FROM $L WHERE smena_id = $smenaId GROUP BY naryad_id ORDER BY c DESC")->fetchAll(PDO::FETCH_KEY_PAIR);
echo "смена $smenaId, нарядов " . count($naryads) . " → $out\n";

$pdf = function ($html, $name, $opts) use ($psUrl, $psKey, $out) {
    $ch = curl_init($psUrl . '/pdf');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 90,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-API-Key: ' . $psKey],
        CURLOPT_POSTFIELDS => json_encode(['html' => $html, 'options' => $opts])]);
    $r = json_decode((string)curl_exec($ch), true);
    curl_close($ch);
    if (empty($r['success'])) return 'ошибка принт-сервера: ' . ($r['error'] ?? 'нет ответа');
    $bin = base64_decode($r['pdf']);
    file_put_contents("$out/$name.pdf", $bin);
    return preg_match_all('#/Type\s*/Page[^s]#', $bin);
};
// разбор вёрстки: @page, ширина таблиц и столбцов
$inspect = function ($html) {
    preg_match('/@page\s*\{\s*size:\s*(\w+)\s+(\w+)/', $html, $pg);
    $tables = [];
    if (preg_match_all('#<table class="gts-print-table"><colgroup>(.*?)</colgroup>#s', $html, $m)) {
        foreach ($m[1] as $cg) {
            preg_match_all('/width:([\d.]+)mm/', $cg, $w);
            $tables[] = array_map('floatval', $w[1]);
        }
    }
    preg_match_all('/\.gts-print-table \{ table-layout: fixed; width: ([\d.]+)mm;[^}]*font-size: (\d+)px/', $html, $tw);
    return ['size' => $pg[1] ?? '', 'orientation' => $pg[2] ?? '', 'tables' => $tables, 'W' => array_map('floatval', $tw[1]), 'font' => array_map('intval', $tw[2])];
};

$docs = [];
foreach (array_slice(array_keys($naryads), 0, 4) as $nid) {
    $docs["naryad$nid"] = function ($opts) use ($nar, $smenaId, $nid, $eq) {
        $r = $nar->generate_print_html(['filters' => ['smena_id' => $eq($smenaId), 'naryad_id' => $eq($nid)], 'is_virtual' => 1, 'print_options' => $opts]);
        return $r['data']['html'] ?? '';
    };
}
foreach (['craftvozduhovod' => 'CraftVozduhovod', 'craftflanec' => 'CraftFlanec'] as $pkg => $cls) {
    $path = MODX_CORE_PATH . "components/$pkg/model/";
    if (!is_dir($path)) continue;
    $svc = $modx->getService($pkg, $cls, $path);
    $nid = (int)$modx->query("SELECT s.naryad_id FROM {$modx->getTableName('gcNaryadSetting')} s WHERE s.component = '$cls'
        AND s.naryad_id IN (" . implode(',', array_keys($naryads) ?: [0]) . ") LIMIT 1")->fetchColumn();
    if (!$svc || !$nid) continue;
    $docs[$pkg] = function ($opts) use ($svc, $smenaId, $nid, $eq) {
        $r = $svc->print(['filters' => ['smena_id' => $eq($smenaId), 'naryad_id' => $eq($nid)], 'is_virtual' => 1, 'print_options' => $opts]);
        return $r['data']['html'] ?? '';
    };
}

// обычная печать таблицы PVTables — документ целиком (не no_html_tag): та же вёрстка под лист
$api = $modx->getService('gtsapi', 'gtsapi', MODX_CORE_PATH . 'components/gtsapi/model/', []);
$firstNaryad = (int)array_keys($naryads)[0];
$docs['table-gcNaryadLink'] = function ($opts) use ($api, $smenaId, $eq, $firstNaryad) {
    $r = $api->route(['', 'api', 'gcNaryadLink'], 'POST', ['api_action' => 'print', 'is_virtual' => 1, 'printOptions' => $opts,
        'filters' => ['smena_id' => $eq($smenaId), 'naryad_id' => $eq($firstNaryad)]]);
    return $r['data']['html'] ?? '';
};

foreach ($docs as $name => $make) {
    foreach (['portrait', 'landscape', 'auto'] as $o) {
        $opts = ['format' => 'A4', 'orientation' => $o];
        $html = $make($opts);
        if ($html === '') { echo "SKIP $name/$o — пустая форма\n"; continue; }
        file_put_contents("$out/$name-$o.html", $html);
        $l = $inspect($html);
        $ok = $l['size'] === 'A4' && $l['tables'];
        $msg = '';
        foreach ($l['tables'] as $i => $ws) {
            $W = $l['W'][$i] ?? 0;
            if (array_sum($ws) > $W + 1) { $ok = false; $msg .= " таблица $i шире листа (" . array_sum($ws) . " > $W мм)"; }
            foreach ($ws as $w) if ($w < 3) { $ok = false; $msg .= " столбец $w мм"; }
        }
        if ($o !== 'auto' && $l['orientation'] !== $o) { $ok = false; $msg .= " лист {$l['orientation']}"; }
        $pages = $pdf($html, "$name-$o", $opts);
        if (!is_int($pages) || $pages < 1) { $ok = false; $msg .= " PDF: $pages"; }
        $check($ok, sprintf('%-16s %-9s → лист %s, шрифт %s px, таблиц %d, PDF стр. %s%s', $name, $o, $l['orientation'],
            implode('/', array_unique($l['font'])), count($l['tables']), is_int($pages) ? $pages : '—', $msg));
    }
}

// PHP-путь кнопки «PDF» (PVPrint::pdfHTML → POST /pdf): принт-сервер в базе подменяем на тестовый — в транзакции
$pv = $modx->getService('PVPrint', 'PVPrint', MODX_CORE_PATH . 'components/pvprint/model/');
if ($pv && method_exists($pv, 'pdfHTML') && $docs) {
    $T = $modx->getTableName('pvPrintServer');
    $modx->beginTransaction();
    try {
        $modx->exec("UPDATE $T SET active = 0");
        $modx->exec("INSERT INTO $T (name, url, api_key, active) VALUES ('test', " . $modx->quote($psUrl) . ", " . $modx->quote($psKey) . ", 1)");
        $html = reset($docs)(['format' => 'A4', 'orientation' => 'auto']);
        $r = $pv->pdfHTML($html, ['format' => 'A4', 'orientation' => 'auto']);
        $bin = !empty($r['data']['pdf']) ? base64_decode($r['data']['pdf']) : '';
        if ($bin !== '') file_put_contents("$out/pvprint-pdf.pdf", $bin);
        $check(substr($bin, 0, 4) === '%PDF', 'PVPrint pvprint/pdf → PDF с принт-сервера (' . ($bin !== '' ? strlen($bin) . ' байт' : $r['message']) . ')');
    } finally { $modx->rollBack(); }
}
echo $fail ? "FAIL: $fail\n" : "всё OK\n";
exit($fail ? 1 : 0);

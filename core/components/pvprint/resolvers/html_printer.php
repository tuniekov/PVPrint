<?php
/**
 * Виртуальный HTML-принтер (03.12.2026): печатная форма открывается в браузере как страница — печать штатным диалогом
 * браузера (Ctrl+P, лист и поля — из @page), код — Ctrl+U. Как PDF-принтер: is_virtual = 1, без сервера, в группе
 * виртуальных. Заводится по short_name 'html', если его нет (id не задаём — у сайтов они заняты настоящими принтерами).
 *
 * @var xPDOTransport $transport
 * @var array $options
 */
if (!$transport->xpdo || !($transport instanceof xPDOTransport)) return false;
/** @var modX $modx */
$modx =& $transport->xpdo;
$action = $options[xPDOTransport::PACKAGE_ACTION] ?? null;
if ($action !== xPDOTransport::ACTION_INSTALL && $action !== xPDOTransport::ACTION_UPGRADE) return true;
$modx->addPackage('pvprint', MODX_CORE_PATH . 'components/pvprint/model/');
if ($modx->getCount('pvPrinter', ['short_name' => 'html'])) return true;
$group = $modx->getObject('pvPrinter', ['short_name' => 'pdf']);
$p = $modx->newObject('pvPrinter');
$p->fromArray([
    'server_id' => 0,
    'group_id' => $group ? (int)$group->get('group_id') : 1,
    'short_name' => 'html',
    'name' => 'Виртуальный HTML принтер',
    'description' => 'Открывает печатную форму страницей в браузере: печать — Ctrl+P (лист и поля из формы), код HTML — Ctrl+U.',
    'is_virtual' => 1,
    'active' => 1,
    'created_at' => date('Y-m-d H:i:s'),
]);
if ($p->save()) $modx->log(modX::LOG_LEVEL_INFO, '[PVPrint] заведён виртуальный HTML принтер #' . $p->get('id'));
return true;

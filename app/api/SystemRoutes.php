<?php
declare(strict_types=1);

namespace App\Api;

use App\Core\Response;
use Modules\System\Controller\SystemController;
use Modules\System\Service\SystemReadService;

/**
 * SystemRoutes — 系统导出中心、待处理摘要、标签打印数据、健康检查
 */
final class SystemRoutes
{
    public static function handle(string $method, array $user): void
    {
        $db      = \getDB();
        $uid     = (int)$user['id'];
        $dataUid = (int)\getDataUserId();

        switch ($method) {
            case 'export_overview':
                Response::ok(SystemController::prepareExportData($db, $uid, $dataUid));
                break;

            case 'export_download':
                if (!\hasPermission('can_export')) {
                    Response::forbidden('无导出权限');
                }
                if (!empty($_POST['ids']) && is_string($_POST['ids'])) {
                    $_POST['ids'] = array_filter(array_map('intval', explode(',', $_POST['ids'])));
                }
                SystemController::handleExportAction($db, $uid, $dataUid);
                Response::error('无效的导出类型', 400);
                break;

            case 'pending_summary':
                Response::ok((new SystemReadService($db, $uid, $dataUid))->getPendingSummary());
                break;

            case 'print_data':
                self::handlePrintData($db, $dataUid);
                break;

            case 'label_config_get':
                self::handleLabelConfigGet();
                break;

            case 'label_config_save':
                \verifyCsrfSafe();
                self::handleLabelConfigSave($uid);
                break;

            case 'receipt_config_get':
                self::handleReceiptConfigGet();
                break;

            case 'receipt_config_save':
                \verifyCsrfSafe();
                self::handleReceiptConfigSave($uid);
                break;

            default:
                Response::error('未知 system 方法：' . $method, 404);
        }
    }

    /** GET system.print_data — 返回标签打印所需物料与模板参数（纯前端渲染 QR 与 window.print） */
    private static function handlePrintData(\PDO $db, int $dataUid): void
    {
        if (!\hasFeature('print_label') || !\hasPermission('can_print')) {
            Response::forbidden('无打印标签权限');
        }

        $rawIds = $_GET['ids'] ?? ($_POST['ids'] ?? []);
        if (is_string($rawIds)) {
            $rawIds = explode(',', $rawIds);
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', is_array($rawIds) ? $rawIds : []), fn($v) => $v > 0)));
        if (empty($ids)) {
            Response::error('请选择需要打印标签的物料', 400);
        }

        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $db->prepare(
            "SELECT p.*, pl.name AS pname, pl.code AS pcode, pl.url_template, pl.platform_type
             FROM parts p LEFT JOIN platforms pl ON pl.id=p.platform_id
             WHERE p.id IN ($in) AND p.user_id=? ORDER BY p.id"
        );
        $stmt->execute([...$ids, $dataUid]);
        $parts = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $catMap = [];
        if (!empty($parts)) {
            $partIds = array_map(static fn(array $p): int => (int)$p['id'], $parts);
            $catIn = implode(',', array_fill(0, count($partIds), '?'));
            try {
                $cStmt = $db->prepare(
                    "SELECT pc.part_id, c.name
                     FROM part_categories pc
                     JOIN categories c ON c.id = pc.category_id
                     WHERE pc.part_id IN ($catIn)
                     ORDER BY c.parent_id DESC, c.id ASC"
                );
                $cStmt->execute($partIds);
                foreach ($cStmt->fetchAll(\PDO::FETCH_ASSOC) as $cr) {
                    $pid = (int)$cr['part_id'];
                    $catMap[$pid][] = (string)$cr['name'];
                }
            } catch (\Throwable $e) {
                $catMap = [];
            }
        }

        foreach ($parts as &$p) {
            $internalId = (int)($p['internal_id'] ?? 0);
            $p['part_code'] = \partCode($internalId);
            $pid = (int)$p['id'];
            $p['category_names'] = $catMap[$pid] ?? [];
        }
        unset($p);

        Response::ok([
            'parts'            => $parts,
            'label_template'   => \getSetting('label_template', 'default'),
            'label_qr_content' => \getSetting('label_qr_content', 'internal_id'),
            'label_config'     => self::readLabelConfig(),
        ]);
    }

    /** 读取已保存的自定义标签模板与打印机配置 */
    private static function readLabelConfig(): array
    {
        $rawTemplates = \getSetting('label_templates_json', '');
        $rawPrinter   = \getSetting('label_printer_json', '');
        $templates = json_decode((string)$rawTemplates, true);
        $printer   = json_decode((string)$rawPrinter, true);
        return [
            'templates' => is_array($templates) ? $templates : null,
            'printer'   => is_array($printer) ? $printer : null,
        ];
    }

    /** GET system.label_config_get — 获取标签模板与专用标签打印机配置 */
    private static function handleLabelConfigGet(): void
    {
        if (!\hasFeature('print_label')) {
            Response::forbidden('当前版本未开启标签打印功能');
        }
        Response::ok(self::readLabelConfig());
    }

    /** POST system.label_config_save — 保存标签模板与打印机配置（浓度/速度/DPI/品牌） */
    private static function handleLabelConfigSave(int $uid): void
    {
        if (!\hasFeature('print_label') || (!\hasPermission('can_print') && !\hasPermission('can_edit'))) {
            Response::forbidden('无保存标签配置权限');
        }

        $templatesIn = $_POST['templates'] ?? null;
        $printerIn   = $_POST['printer'] ?? null;

        if ($templatesIn !== null) {
            $templatesArr = is_string($templatesIn) ? json_decode($templatesIn, true) : $templatesIn;
            if (!is_array($templatesArr)) {
                Response::error('模板配置格式无效', 400);
            }
            $cleanTemplates = [];
            foreach (array_slice($templatesArr, 0, 20) as $tpl) {
                if (!is_array($tpl) || empty($tpl['id']) || !is_array($tpl['elements'] ?? null)) {
                    continue;
                }
                $cleanEls = [];
                foreach (array_slice($tpl['elements'], 0, 20) as $el) {
                    if (!is_array($el) || empty($el['key'])) {
                        continue;
                    }
                    $align = in_array($el['align'] ?? 'left', ['left', 'center', 'right'], true) ? (string)$el['align'] : 'left';
                    $cleanEls[] = [
                        'key'        => mb_substr(preg_replace('/[^a-zA-Z0-9_]/', '', (string)$el['key']) ?? '', 0, 32),
                        'label'      => mb_substr(trim((string)($el['label'] ?? '')), 0, 32),
                        'visible'    => !empty($el['visible']),
                        'prefix'     => mb_substr((string)($el['prefix'] ?? ''), 0, 24),
                        'x'          => max(0, min(200, (float)($el['x'] ?? 0))),
                        'y'          => max(0, min(200, (float)($el['y'] ?? 0))),
                        'width'      => max(1, min(200, (float)($el['width'] ?? 10))),
                        'height'     => max(1, min(200, (float)($el['height'] ?? 3))),
                        'fontSizeMm' => max(0, min(30, (float)($el['fontSizeMm'] ?? 2))),
                        'bold'       => !empty($el['bold']),
                        'align'      => $align,
                    ];
                }
                $cleanTemplates[] = [
                    'id'            => mb_substr(preg_replace('/[^a-zA-Z0-9_-]/', '', (string)$tpl['id']) ?? '', 0, 48),
                    'name'          => mb_substr(trim((string)($tpl['name'] ?? '自定义模板')), 0, 48),
                    'layoutVersion' => max(1, (int)($tpl['layoutVersion'] ?? 2)),
                    'widthMm'       => max(10, min(200, (float)($tpl['widthMm'] ?? 40))),
                    'heightMm'    => max(10, min(200, (float)($tpl['heightMm'] ?? 30))),
                    'showBorder'  => !empty($tpl['showBorder']),
                    'showDivider' => !empty($tpl['showDivider']),
                    'dividerY'    => max(0, min(200, (float)($tpl['dividerY'] ?? 5))),
                    'elements'    => $cleanEls,
                ];
            }
            $encodedTpl = (string)json_encode($cleanTemplates, JSON_UNESCAPED_UNICODE);
            if (strlen($encodedTpl) > 131072) {
                Response::error('模板配置过大（上限 128KB）', 400);
            }
            \setSetting('label_templates_json', $encodedTpl);
        }

        if ($printerIn !== null) {
            $printerArr = is_string($printerIn) ? json_decode($printerIn, true) : $printerIn;
            if (!is_array($printerArr)) {
                Response::error('打印机配置格式无效', 400);
            }
            $rawBrand = (string)($printerArr['brand'] ?? 'puqu');
            $brand = in_array($rawBrand, ['dtpweb', 'puqu', 'browser'], true) ? $rawBrand : 'puqu';
            $dpi = ((int)($printerArr['dpi'] ?? 203)) >= 300 ? 300 : 203;
            $rawGapType = (int)($printerArr['gapType'] ?? 3);
            $gapType = in_array($rawGapType, [0, 1, 2, 3, 4], true) ? $rawGapType : 3;
            $rawQtySource = (string)($printerArr['qtySource'] ?? 'op');
            $qtySource = in_array($rawQtySource, ['op', 'stock', 'both'], true) ? $rawQtySource : 'op';
            $rawPuquMode = (string)($printerArr['puquMode'] ?? 'usb');
            $puquMode = in_array($rawPuquMode, ['usb', 'bt_agent', 'ble'], true) ? $rawPuquMode : 'usb';
            $cleanPrinter = [
                'brand'            => $brand,
                'printerName'      => mb_substr(trim((string)($printerArr['printerName'] ?? '')), 0, 128),
                'puquMode'         => $puquMode,
                'puquPrinterName'  => mb_substr(trim((string)($printerArr['puquPrinterName'] ?? '')), 0, 128),
                'dpi'              => $dpi,
                'darkness'         => max(0, min(14, (int)($printerArr['darkness'] ?? 6))),
                'speed'            => max(0, min(4, (int)($printerArr['speed'] ?? 2))),
                'gapType'          => $gapType,
                'offsetX'          => max(-20.0, min(20.0, round((float)($printerArr['offsetX'] ?? 0), 2))),
                'activeTemplateId' => mb_substr(preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($printerArr['activeTemplateId'] ?? 'tpl_40x30')) ?? 'tpl_40x30', 0, 48),
                'qtySource'        => $qtySource,
            ];
            $encodedPrt = (string)json_encode($cleanPrinter, JSON_UNESCAPED_UNICODE);
            \setSetting('label_printer_json', $encodedPrt);
        }

        \traceLog($uid, 'label_config_save', 'setting', 0, '保存专用标签打印模板与设备参数');
        Response::ok(self::readLabelConfig(), '标签配置已保存');
    }

    /** 读取已保存的自定义小票模板与小票打印机配置 */
    private static function readReceiptConfig(): array
    {
        $rawTemplates = \getSetting('receipt_templates_json', '');
        $rawPrinter   = \getSetting('receipt_printer_json', '');
        $templates = json_decode((string)$rawTemplates, true);
        $printer   = json_decode((string)$rawPrinter, true);
        return [
            'templates' => is_array($templates) ? $templates : null,
            'printer'   => is_array($printer) ? $printer : null,
        ];
    }

    /** GET system.receipt_config_get — 获取出库小票模板与小票打印机配置 */
    private static function handleReceiptConfigGet(): void
    {
        if (!\hasFeature('print_label')) {
            Response::forbidden('当前版本未开启打印功能');
        }
        Response::ok(self::readReceiptConfig());
    }

    /** 清洗单套小票模板配置 */
    private static function sanitizeReceiptTemplate(array $tpl): ?array
    {
        if (empty($tpl['id'])) {
            return null;
        }
        $cleanId = mb_substr(preg_replace('/[^a-zA-Z0-9_-]/', '', (string)$tpl['id']) ?? '', 0, 48);
        if ($cleanId === '') {
            return null;
        }
        $cleanStr = static fn(mixed $val, int $maxLen, string $fallback = ''): string =>
            mb_substr(trim((string)($val ?? $fallback)), 0, $maxLen);

        $itemFields = is_array($tpl['itemFields'] ?? null) ? $tpl['itemFields'] : [];
        return [
            'id'            => $cleanId,
            'name'          => $cleanStr($tpl['name'] ?? '自定义小票模板', 48, '自定义小票模板'),
            'layoutVersion' => max(1, (int)($tpl['layoutVersion'] ?? 2)),
            'widthMm'      => max(30.0, min(120.0, round((float)($tpl['widthMm'] ?? 50), 1))),
            'marginXMm'    => max(0.0, min(15.0, round((float)($tpl['marginXMm'] ?? 1.5), 1))),
            'paddingTopMm' => max(0.0, min(20.0, round((float)($tpl['paddingTopMm'] ?? 2.0), 1))),
            'title'        => $cleanStr($tpl['title'] ?? '物料出库小票', 64, '物料出库小票'),
            'subtitle'     => $cleanStr($tpl['subtitle'] ?? '', 96),
            'footerText'   => $cleanStr($tpl['footerText'] ?? '请核对实物与数量后签收', 120),
            'titleFontMm'  => max(2.2, min(8.0, round((float)($tpl['titleFontMm'] ?? 3.6), 1))),
            'bodyFontMm'   => max(1.6, min(5.0, round((float)($tpl['bodyFontMm'] ?? 2.3), 1))),
            'metaFontMm'   => max(1.4, min(4.0, round((float)($tpl['metaFontMm'] ?? 1.9), 1))),
            'lineSpacing'  => max(1.05, min(2.0, round((float)($tpl['lineSpacing'] ?? 1.25), 2))),
            'showOrderMeta'=> !empty($tpl['showOrderMeta']),
            'showOperator' => !empty($tpl['showOperator']),
            'showRemark'   => !empty($tpl['showRemark']),
            'showSummary'  => !empty($tpl['showSummary']),
            'showQr'       => !empty($tpl['showQr']),
            'qrSizeMm'     => max(10.0, min(80.0, round((float)($tpl['qrSizeMm'] ?? 30.0), 1))),
            'itemFields'   => [
                'model'       => array_key_exists('model', $itemFields) ? !empty($itemFields['model']) : true,
                'productName' => array_key_exists('productName', $itemFields) ? !empty($itemFields['productName']) : true,
                'partNo'      => array_key_exists('partNo', $itemFields) ? !empty($itemFields['partNo']) : true,
                'packageName' => array_key_exists('packageName', $itemFields) ? !empty($itemFields['packageName']) : true,
                'brand'       => array_key_exists('brand', $itemFields) ? !empty($itemFields['brand']) : true,
                'location'    => array_key_exists('location', $itemFields) ? !empty($itemFields['location']) : true,
                'qty'         => array_key_exists('qty', $itemFields) ? !empty($itemFields['qty']) : true,
                'stockAfter'  => array_key_exists('stockAfter', $itemFields) ? !empty($itemFields['stockAfter']) : true,
                'remark'      => array_key_exists('remark', $itemFields) ? !empty($itemFields['remark']) : true,
            ],
        ];
    }

    /** POST system.receipt_config_save — 保存小票模板与小票打印机参数 */
    private static function handleReceiptConfigSave(int $uid): void
    {
        if (!\hasFeature('print_label') || (!\hasPermission('can_print') && !\hasPermission('can_edit'))) {
            Response::forbidden('无保存小票打印配置权限');
        }

        $templatesIn = $_POST['templates'] ?? null;
        $printerIn   = $_POST['printer'] ?? null;

        if ($templatesIn !== null) {
            $templatesArr = is_string($templatesIn) ? json_decode($templatesIn, true) : $templatesIn;
            if (!is_array($templatesArr)) {
                Response::error('小票模板配置格式无效', 400);
            }
            $cleanTemplates = [];
            foreach (array_slice($templatesArr, 0, 20) as $tpl) {
                if (!is_array($tpl)) {
                    continue;
                }
                $sanitized = self::sanitizeReceiptTemplate($tpl);
                if ($sanitized !== null) {
                    $cleanTemplates[] = $sanitized;
                }
            }
            $encodedTpl = (string)json_encode($cleanTemplates, JSON_UNESCAPED_UNICODE);
            if (strlen($encodedTpl) > 131072) {
                Response::error('小票模板配置过大（上限 128KB）', 400);
            }
            \setSetting('receipt_templates_json', $encodedTpl);
        }

        if ($printerIn !== null) {
            $printerArr = is_string($printerIn) ? json_decode($printerIn, true) : $printerIn;
            if (!is_array($printerArr)) {
                Response::error('小票打印机配置格式无效', 400);
            }
            $allowedBrands = ['dtpweb', 'puqu', 'escpos_serial', 'escpos_usb', 'browser'];
            $rawBrand = (string)($printerArr['brand'] ?? 'dtpweb');
            $brand = in_array($rawBrand, $allowedBrands, true) ? $rawBrand : 'dtpweb';
            $dpi = ((int)($printerArr['dpi'] ?? 203)) >= 300 ? 300 : 203;
            $allowedBaud = [9600, 19200, 38400, 57600, 115200];
            $baud = (int)($printerArr['serialBaudRate'] ?? 9600);
            if (!in_array($baud, $allowedBaud, true)) {
                $baud = 9600;
            }
            $rawGapType = (int)($printerArr['gapType'] ?? 1);
            $gapType = in_array($rawGapType, [0, 1, 2, 3, 4], true) ? $rawGapType : 1;
            $rawPuquMode = (string)($printerArr['puquMode'] ?? 'usb');
            $puquMode = in_array($rawPuquMode, ['usb', 'bt_agent', 'ble'], true) ? $rawPuquMode : 'usb';
            $cleanPrinter = [
                'brand'            => $brand,
                'printerName'      => mb_substr(trim((string)($printerArr['printerName'] ?? '')), 0, 128),
                'puquMode'         => $puquMode,
                'puquPrinterName'  => mb_substr(trim((string)($printerArr['puquPrinterName'] ?? '')), 0, 128),
                'dpi'              => $dpi,
                'darkness'         => max(0, min(14, (int)($printerArr['darkness'] ?? 6))),
                'speed'            => max(0, min(4, (int)($printerArr['speed'] ?? 2))),
                'gapType'          => $gapType,
                'offsetX'          => max(-20.0, min(20.0, round((float)($printerArr['offsetX'] ?? 0), 2))),
                'feedBottomMm'     => max(0.0, min(50.0, round((float)($printerArr['feedBottomMm'] ?? 6.0), 1))),
                'cutPaper'         => !empty($printerArr['cutPaper']),
                'serialBaudRate'   => $baud,
                'activeTemplateId' => mb_substr(preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($printerArr['activeTemplateId'] ?? 'rcpt_50_std')) ?? 'rcpt_50_std', 0, 48),
            ];
            $encodedPrt = (string)json_encode($cleanPrinter, JSON_UNESCAPED_UNICODE);
            \setSetting('receipt_printer_json', $encodedPrt);
        }

        \traceLog($uid, 'receipt_config_save', 'setting', 0, '保存小票打印模板与设备参数');
        Response::ok(self::readReceiptConfig(), '小票配置已保存');
    }
}

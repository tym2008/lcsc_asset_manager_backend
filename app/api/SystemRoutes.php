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

        foreach ($parts as &$p) {
            $internalId = (int)($p['internal_id'] ?? 0);
            $p['part_code'] = \partCode($internalId);
        }
        unset($p);

        Response::ok([
            'parts'            => $parts,
            'label_template'   => \getSetting('label_template', 'default'),
            'label_qr_content' => \getSetting('label_qr_content', 'internal_id'),
        ]);
    }
}

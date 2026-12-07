<?php
declare(strict_types=1);

namespace App\Api;

use App\Core\Response;
use Modules\Scan\Service\ScanQrDictService;
use Modules\Scan\Service\ScanService;

/**
 * ScanRoutes — 扫码出入库页面初始化数据 API
 */
final class ScanRoutes
{
    public static function handle(string $method, array $user): void
    {
        if (!\hasPermission('can_scan')) {
            Response::forbidden('缺少扫码权限');
        }

        if ($method !== 'overview') {
            Response::error('未知 scan 方法：' . $method, 404);
        }

        $db      = \getDB();
        $uid     = (int)$user['id'];
        $dataUid = (int)\getDataUserId();
        $wsId    = (int)\getWorkspaceId();

        \ensureImportTemplates($dataUid);

        $svc = new ScanService($db);
        $dict = new ScanQrDictService($db, $dataUid, $wsId);

        Response::ok([
            'today'        => $svc->getTodayStats($uid),
            'recent_scans' => $svc->getRecentScans($uid),
            'platforms'    => $svc->getPlatforms(),
            'qr_aliases'   => $dict->allPlatformFormats(),
            'enforce_unit_price' => \isEnforceUnitPrice(),
            'can_view_cost'      => \can_view_cost(),
        ]);
    }
}

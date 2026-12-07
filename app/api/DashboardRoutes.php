<?php
declare(strict_types=1);

namespace App\Api;

use App\Core\Edition;
use App\Core\Response;
use Modules\Inventory\Service\DashboardReadService;

/**
 * DashboardRoutes — 工作台概览 API
 */
final class DashboardRoutes
{
    public static function handle(string $method, array $user): void
    {
        if ($method !== 'overview') {
            Response::error('未知 dashboard 方法：' . $method, 404);
        }

        $db      = \getDB();
        $uid     = (int)$user['id'];
        $dataUid = (int)\getDataUserId();

        $svc = new DashboardReadService($db, $uid, $dataUid);
        $data = $svc->getDashboardData();
        DashboardReadService::fillDerived($data);

        $canViewCost = Edition::canViewCost();
        if (!$canViewCost) {
            $data['stats']['total_value'] = 0;
        }

        // 移动端自定义工作台卡片偏好
        $savedCardsRaw = \getUserSetting($uid, 'mobile_home_cards', '');
        $savedCards = json_decode($savedCardsRaw, true);
        if (!is_array($savedCards) || empty($savedCards)) {
            $savedCards = ['kinds', 'low', 'zero', 'week_in', 'week_out', 'stale'];
        }

        $modules = [
            ['key' => 'parts',       'title' => '物料管理', 'desc' => '元器件档案与库存台账', 'icon' => 'box',      'tone' => 'blue',   'route' => '/parts'],
            ['key' => 'import',      'title' => '导入中心', 'desc' => '对账单批量入库',       'icon' => 'import',   'tone' => 'green',  'route' => '/import',      'perm' => 'can_import'],
            ['key' => 'bom',         'title' => 'BOM 项目', 'desc' => '项目物料清单与核算',   'icon' => 'layers',   'tone' => 'purple', 'route' => '/bom',         'feature' => 'bom_basic', 'perm' => 'can_export'],
            ['key' => 'stock',       'title' => '流水中心', 'desc' => '出入库记录与对账',     'icon' => 'list',     'tone' => 'orange', 'route' => '/stock'],
            ['key' => 'data_health', 'title' => '数据质量', 'desc' => '完整性与一致性体检',   'icon' => 'activity', 'tone' => 'cyan',   'route' => '/data-health'],
            ['key' => 'assets',      'title' => '资产总览', 'desc' => '库存价值分析',         'icon' => 'pie',      'tone' => 'pink',   'route' => '/assets',      'feature' => 'feature_asset_stats', 'needCost' => true],
        ];
        $modules = array_values(array_filter($modules, static function (array $m) use ($canViewCost): bool {
            if (!empty($m['feature']) && !\hasFeature($m['feature'])) return false;
            if (!empty($m['needCost']) && !$canViewCost) return false;
            if (!empty($m['perm']) && !\hasPermission($m['perm'])) return false;
            return true;
        }));

        $data['modules']          = $modules;
        $data['can_view_cost']    = $canViewCost;
        $data['is_intranet']      = \App\Core\Http\WeatherResolver::isIntranetHost();
        $data['mobile_home_cards'] = $savedCards;
        $data['notices']          = \resolveWelcomeNotices($uid);

        Response::ok($data);
    }
}

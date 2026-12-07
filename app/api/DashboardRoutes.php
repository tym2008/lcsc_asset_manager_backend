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
            ['key' => 'parts', 'title' => '当前库存',   'desc' => '查看、检索与调整现有库存',       'icon' => 'box',    'tone' => 'blue',   'route' => '/parts'],
            ['key' => 'scan',  'title' => '出入库管理', 'desc' => '扫码弹窗改数量 / 手动填写入库', 'icon' => 'scan',   'tone' => 'green',  'route' => '/scan'],
            ['key' => 'bom',   'title' => 'BOM 匹配',   'desc' => 'BOM 清单导入、匹配与出库',     'icon' => 'layers', 'tone' => 'purple', 'route' => '/bom',  'feature' => 'bom_basic'],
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

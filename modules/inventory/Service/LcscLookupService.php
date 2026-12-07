<?php
declare(strict_types=1);

namespace Modules\Inventory\Service;

use App\Core\Http\ExternalCache;
use PDO;
use Throwable;

/**
 * LcscLookupService — 无需官方 API Key 的立创商城 C 编号物料参数自动抓取与缓存服务
 *
 * 参考 zlcsc_api 与 lcsc-part-params 的公开端点链路：
 *   1. wmsc.lcsc.com/ftps/wm/product/detail?productCode=C...（主数据源：型号/品牌/封装/分类/中英文参数/PDF手册）
 *   2. easyeda.com/api/products/C.../components（补充：中文厂商名/EDA标签/兜底封装与名称）
 *   3. easyeda.com/api/eda/product/search（当输入非 C 编号关键词时，反查首个匹配 C 编号）
 */
final class LcscLookupService
{
    private const CACHE_TTL = 7776000; // 90 天（器件规格参数极少变动）

    public static function lookup(PDO $db, string $rawInput): array
    {
        $raw = trim($rawInput);
        if ($raw === '') {
            return ['found' => false, 'reason' => '请输入立创 C 编号或物料型号'];
        }

        $cCode = self::extractCCode($raw);
        if ($cCode === '') {
            $cCode = self::searchCCodeByKeyword($raw);
        }
        if ($cCode === '') {
            return ['found' => false, 'reason' => '未识别或检索到有效的立创 C 编号'];
        }

        $cached = ExternalCache::remember(
            $db,
            'lcsc_part_v1:' . $cCode,
            self::CACHE_TTL,
            static fn(): ?array => self::fetchRemote($cCode)
        );

        $payload = $cached['payload'] ?? null;
        if (!is_array($payload) || empty($payload['model'])) {
            return ['found' => false, 'platform_part_no' => $cCode, 'reason' => '未查询到该 C 编号的公开参数'];
        }

        return $payload + [
            'found'  => true,
            'cached' => ($cached['source'] ?? '') === 'fresh' || ($cached['source'] ?? '') === 'stale',
        ];
    }

    public static function extractCCode(string $input): string
    {
        if (preg_match('/\b(C\d{4,})\b/i', $input, $m)) {
            return strtoupper($m[1]);
        }
        return '';
    }

    private static function searchCCodeByKeyword(string $keyword): string
    {
        $url = 'https://easyeda.com/api/eda/product/search?keyword=' . rawurlencode($keyword) . '&currPage=1&pageSize=3';
        $json = self::httpGetJson($url, 6);
        $list = $json['result']['productList'] ?? null;
        if (!is_array($list) || $list === []) {
            return '';
        }
        foreach ($list as $item) {
            $num = strtoupper(trim((string)($item['number'] ?? '')));
            if (preg_match('/^C\d{4,}$/', $num)) {
                return $num;
            }
        }
        return '';
    }

    private static function fetchRemote(string $cCode): ?array
    {
        $wmsc = self::httpGetJson('https://wmsc.lcsc.com/ftps/wm/product/detail?productCode=' . rawurlencode($cCode), 7);
        $wRes = is_array($wmsc['result'] ?? null) ? $wmsc['result'] : [];

        $eda = self::httpGetJson('https://easyeda.com/api/products/' . rawurlencode($cCode) . '/components?version=6.5.22', 6);
        $eRes = is_array($eda['result'] ?? null) ? $eda['result'] : [];

        if ($wRes === [] && $eRes === []) {
            return null;
        }

        $cPara = is_array($eRes['dataStr']['head']['c_para'] ?? null) ? $eRes['dataStr']['head']['c_para'] : [];

        $model = trim((string)($wRes['productModel'] ?? ''));
        if ($model === '') {
            $model = trim((string)($cPara['Manufacturer Part'] ?? ($eRes['title'] ?? '')));
        }
        if ($model === '') {
            return null;
        }

        $productName = trim((string)($wRes['productNameEn'] ?? ($wRes['productDescEn'] ?? ($wRes['title'] ?? ''))));
        if ($productName === '') {
            $productName = trim((string)($eRes['description'] ?? ($wRes['productIntroEn'] ?? '')));
        }

        $package = trim((string)($wRes['encapStandard'] ?? ''));
        if ($package === '') {
            $package = trim((string)($cPara['package'] ?? ''));
        }

        $brandEda  = trim((string)($cPara['Manufacturer'] ?? ''));
        $brandWmsc = trim((string)($wRes['brandNameEn'] ?? ''));
        $brand     = $brandEda !== '' ? $brandEda : $brandWmsc;

        $productType = trim((string)($wRes['catalogName'] ?? ''));
        if ($productType === '') {
            $productType = trim((string)($wRes['parentCatalogName'] ?? ''));
        }
        if ($productType === '' && !empty($eRes['tags']) && is_array($eRes['tags'])) {
            $productType = trim((string)($eRes['tags'][0] ?? ''));
        }

        $datasheet = trim((string)($wRes['pdfUrl'] ?? ($wRes['pdfLinkUrl'] ?? '')));
        if ($datasheet !== '' && str_starts_with($datasheet, '//')) {
            $datasheet = 'https:' . $datasheet;
        } elseif ($datasheet !== '' && !preg_match('#^https?://#i', $datasheet)) {
            $datasheet = 'https://atta.szlcsc.com/' . ltrim($datasheet, '/');
        }

        $paramsList = [];
        if (!empty($wRes['paramVOList']) && is_array($wRes['paramVOList'])) {
            $ordered = $wRes['paramVOList'];
            usort($ordered, static fn(array $a, array $b): int => (!empty($b['isMain']) ? 1 : 0) <=> (!empty($a['isMain']) ? 1 : 0));
            foreach ($ordered as $pv) {
                if (!is_array($pv)) continue;
                $name = trim((string)($pv['paramName'] ?? ($pv['paramNameEn'] ?? '')));
                $val  = trim((string)($pv['paramValue'] ?? ($pv['paramValueEn'] ?? '')));
                if ($name === '' || $val === '' || $val === '-') continue;
                $paramsList[] = "{$name}: {$val}";
                if (count($paramsList) >= 12) break;
            }
        }

        $imageUrl = '';
        if (!empty($wRes['productImages']) && is_array($wRes['productImages'])) {
            $imageUrl = trim((string)($wRes['productImages'][0] ?? ''));
        }
        if ($imageUrl === '' && !empty($eRes['thumb'])) {
            $thumb = trim((string)$eRes['thumb']);
            $imageUrl = str_starts_with($thumb, '//') ? ('https:' . $thumb) : $thumb;
        }

        return [
            'platform_part_no' => $cCode,
            'model'            => $model,
            'product_name'     => $productName,
            'package'          => $package,
            'brand'            => $brand,
            'product_type'     => $productType,
            'datasheet'        => $datasheet,
            'parameters'       => implode('; ', $paramsList),
            'image_url'        => $imageUrl,
            'source'           => $wRes !== [] ? 'wmsc.lcsc.com' : 'easyeda.com',
        ];
    }

    private static function httpGetJson(string $url, int $timeoutSec = 6): array
    {
        try {
            $body = '';
            if (function_exists('curl_init')) {
                $ch = curl_init($url);
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_MAXREDIRS      => 3,
                    CURLOPT_CONNECTTIMEOUT => $timeoutSec,
                    CURLOPT_TIMEOUT        => $timeoutSec,
                    CURLOPT_HTTPHEADER     => [
                        'User-Agent: Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36',
                        'Accept: application/json, text/plain, */*',
                    ],
                ]);
                $res = curl_exec($ch);
                $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
                if (is_string($res) && $code >= 200 && $code < 300) {
                    $body = $res;
                }
            } else {
                $ctx = stream_context_create([
                    'http' => [
                        'method'  => 'GET',
                        'timeout' => $timeoutSec,
                        'header'  => "User-Agent: Mozilla/5.0\r\nAccept: application/json\r\n",
                    ],
                ]);
                $res = @file_get_contents($url, false, $ctx);
                if (is_string($res)) {
                    $body = $res;
                }
            }
            if ($body === '') return [];
            $decoded = json_decode($body, true);
            return is_array($decoded) ? $decoded : [];
        } catch (Throwable $e) {
            error_log('LcscLookupService::httpGetJson: ' . $e->getMessage());
            return [];
        }
    }
}

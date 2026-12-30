<?php
declare(strict_types=1);

namespace app\command;

use app\service\channel\haomazhijia\HaomazhijiaChannel;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;

/**
 * 修复已导入的号码之家宽带产品：
 *  - 从详情 HTML 中移除 detailsAtlas 的背景图（beijingtu）
 *  - 从 upstream_raw 补齐上行速率 / 安装费 / 安装方式
 *  - 清理旧版写入 broadband_extra 的“上行/安装费”拼接文本
 *  - 按 cityCodes 重算可发地区（修正旧逻辑把「省码+市码」误扩成整省）
 *
 * 用法：
 *   php think haomazhijia:clean-detail [--dry-run]
 */
class HaomazhijiaCleanDetail extends Command
{
    protected function configure(): void
    {
        $this->setName('haomazhijia:clean-detail')
            ->addOption('dry-run', null, Option::VALUE_NONE, '只预览，不写入数据库')
            ->setDescription('修复号码之家已导入产品：清理背景图、补齐带宽字段并重算可发地区');
    }

    protected function execute(Input $input, Output $output): int
    {
        $dryRun = (bool) $input->getOption('dry-run');
        $channelIds = Db::name('channels')->where('code', 'haomazhijia')->column('id');
        if ($channelIds === []) {
            $output->writeln('没有找到号码之家渠道账户');
            return 0;
        }

        $rows = Db::name('products')
            ->whereIn('channel_id', $channelIds)
            ->field('id,title,detail_content,upstream_raw,service_regions,region_mode,broadband_up_rate,broadband_extra,broadband_install_cost,delivery_method')
            ->select()
            ->toArray();

        $changed = 0;
        foreach ($rows as $row) {
            $updates = [];
            $html = (string) ($row['detail_content'] ?? '');
            $raw = json_decode((string) ($row['upstream_raw'] ?? ''), true);
            $atlas = is_array($raw) && is_array($raw['detailsAtlas'] ?? null)
                ? array_values($raw['detailsAtlas'])
                : [];

            if ($html !== '') {
                $newHtml = self::stripBackground($html, $atlas);
                if ($newHtml !== null && $newHtml !== $html) {
                    $updates['detail_content'] = $newHtml;
                }
            }

            if (is_array($raw)) {
                $rawUp = trim((string) ($raw['upSpeed'] ?? ''));
                $up = $rawUp;
                if ($up !== '' && is_numeric($up)) {
                    $up .= 'M';
                }
                if ($up !== '' && trim((string) ($row['broadband_up_rate'] ?? '')) === '') {
                    $updates['broadband_up_rate'] = $up;
                }

                $installRaw = $raw['installCost'] ?? null;
                if ($installRaw !== null && $installRaw !== '' && is_numeric($installRaw) && (float) $installRaw > 0
                    && (string) ($row['broadband_install_cost'] ?? '') === '') {
                    $updates['broadband_install_cost'] = (float) $installRaw;
                }

                if (trim((string) ($row['delivery_method'] ?? '')) === '') {
                    $delivery = trim((string) ($raw['deliveryMethod'] ?? ''));
                    $updates['delivery_method'] = $delivery !== '' ? $delivery : '上门安装';
                }

                $lanType = trim((string) ($raw['lanType'] ?? ''));
                $typeLabel = ['000003' => '权益宽带', '000005' => '企业宽带'][$lanType] ?? '';
                $legacyParts = [];
                if ($typeLabel !== '') {
                    $legacyParts[] = $typeLabel;
                }
                if ($rawUp !== '') {
                    $legacyParts[] = '上行 ' . $rawUp . (is_numeric($rawUp) ? 'M' : '');
                }
                $rawInstall = (int) ($raw['installCost'] ?? 0);
                if ($rawInstall > 0) {
                    $legacyParts[] = '安装费 ' . $rawInstall . '元';
                }
                $legacyExtra = implode(' · ', $legacyParts);
                $currentExtra = trim((string) ($row['broadband_extra'] ?? ''));
                if ($currentExtra !== '' && $currentExtra === $legacyExtra) {
                    $updates['broadband_extra'] = $typeLabel !== '' ? $typeLabel : null;
                }

                // 重算可发地区：旧逻辑遇到「省码 + 市码」会把整省覆盖进来
                $newRegions = HaomazhijiaChannel::mapServiceRegions($raw);
                $oldRegions = json_decode((string) ($row['service_regions'] ?? ''), true);
                $oldRegions = is_array($oldRegions) ? $oldRegions : null;
                if (self::canonicalRegions($newRegions) !== self::canonicalRegions($oldRegions)) {
                    $updates['service_regions'] = $newRegions !== null
                        ? json_encode($newRegions, JSON_UNESCAPED_UNICODE) : null;
                    $updates['region_mode'] = is_array($newRegions) && count($newRegions) >= 15 ? 2 : 1;
                }
            }

            if ($updates === []) {
                continue;
            }
            $changed++;
            $output->writeln(($dryRun ? '[dry-run] ' : '') . "#{$row['id']} {$row['title']} [" . implode(',', array_keys($updates)) . ']');
            if (!$dryRun) {
                $updates['updated_at'] = date('Y-m-d H:i:s');
                Db::name('products')->where('id', (int) $row['id'])->update($updates);
            }
        }

        $output->writeln("扫描 " . count($rows) . " 个产品，" . ($dryRun ? "待修复 " : "已修复 ") . $changed . " 个");
        return 0;
    }

    /** 地区配置规范化后比较，避免键顺序/重复值导致无意义更新 */
    private static function canonicalRegions(?array $regions): ?array
    {
        if ($regions === null) {
            return null;
        }
        ksort($regions);
        foreach ($regions as $prov => $cities) {
            if (!is_array($cities)) {
                $regions[$prov] = [];
                continue;
            }
            $cities = array_values(array_unique(array_map('strval', $cities)));
            sort($cities);
            $regions[$prov] = $cities;
        }
        return $regions;
    }

    /**
     * 移除详情 HTML 中对应 detailsAtlas 背景图的图片。
     * 图片顺序与 detailsAtlas 一致时按位置移除（兼容图片已被转存为本地 URL 的情况）。
     */
    private static function stripBackground(string $html, array $atlas): ?string
    {
        preg_match_all('/<img\b[^>]*>/i', $html, $m);
        $imgs = $m[0] ?? [];
        if ($imgs === []) {
            return null;
        }

        $remove = [];
        if ($atlas !== [] && count($atlas) === count($imgs)) {
            foreach ($atlas as $i => $url) {
                if (is_string($url) && HaomazhijiaChannel::isBackgroundImageUrl($url)) {
                    $remove[$i] = true;
                }
            }
        }
        if ($remove === []) {
            // 兜底：原始 HTML 里的 URL 含 beijingtu，或中文「背景」（可能是 URL 编码形式）
            foreach ($imgs as $i => $tag) {
                if (stripos($tag, 'beijingtu') !== false) {
                    $remove[$i] = true;
                    continue;
                }
                if (preg_match("/\\bsrc=([\"'])([^\"']+)\\1/i", $tag, $m)) {
                    $src = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    if (HaomazhijiaChannel::isBackgroundImageUrl($src)) {
                        $remove[$i] = true;
                    }
                }
            }
        }
        if ($remove === []) {
            return null;
        }

        $kept = [];
        foreach ($imgs as $i => $tag) {
            if (!isset($remove[$i])) {
                $kept[] = $tag;
            }
        }
        if (count($kept) === count($imgs)) {
            return null;
        }

        // 详情正文只有图片段落时直接重建；混有其他内容时只做精确替换，避免误删文字
        $rest = preg_replace('#<p>\s*<img\b[^>]*>\s*</p>|<img\b[^>]*>#i', '', $html);
        if (trim((string) $rest) === '') {
            return implode('', array_map(static fn (string $tag): string => '<p>' . $tag . '</p>', $kept));
        }

        $out = $html;
        foreach ($remove as $i => $_) {
            $tag = preg_quote($imgs[$i], '#');
            $out = preg_replace('#<p>\s*' . $tag . '\s*</p>#i', '', $out) ?? $out;
            $out = preg_replace('#' . $tag . '#i', '', $out) ?? $out;
        }
        return trim($out);
    }
}

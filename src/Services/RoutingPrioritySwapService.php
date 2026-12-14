<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Encryption;
use App\Xui\XrayRoutingRules;
use App\Xui\XraySettingJson;
use App\Xui\XrayTemplateParser;

/**
 * Coordinated, compensating transaction for swapping routing priorities 5 and 6.
 * All eight panels are preflighted and backed up before the first write.
 */
final class RoutingPrioritySwapService
{
    private const REQUIRED_PANEL_COUNT = 8;

    /**
     * @param list<int|string> $panelIds
     * @param array<string, mixed> $config
     * @return array{ready: bool, panels: list<array<string, mixed>>, message: string}
     */
    public static function preview(array $panelIds, Encryption $encryption, array $config): array
    {
        $prepared = self::prepare($panelIds, $encryption);

        return [
            'ready' => $prepared['ready'],
            'panels' => $prepared['rows'],
            'message' => $prepared['message'],
            'write_enabled' => RoutingSaveGuard::fleetSwapEnabled($config),
        ];
    }

    /**
     * @param list<int|string> $panelIds
     * @param array<string, mixed> $config
     * @return array{results: list<array<string, mixed>>, stopped: bool, rolled_back: bool, critical: bool}
     */
    public static function apply(
        array $panelIds,
        Encryption $encryption,
        array $config,
        ?int $adminId = null,
    ): array {
        RoutingSaveGuard::assertFleetSwapAllowed($panelIds, $config);

        // Re-read and repeat every preflight check at the write boundary.
        $prepared = self::prepare($panelIds, $encryption);
        if (!$prepared['ready']) {
            return [
                'results' => $prepared['rows'],
                'stopped' => true,
                'rolled_back' => false,
                'critical' => false,
            ];
        }

        $items = $prepared['items'];

        // Back up every panel before changing any panel.
        foreach ($items as $index => $item) {
            try {
                $items[$index]['backup_file'] = RoutingBackupService::backupPanelSettings(
                    $item['panel_id'],
                    $item['original_raw'],
                    $config,
                );
            } catch (\Throwable $e) {
                $results = [];
                foreach ($items as $rowIndex => $pending) {
                    $results[] = [
                        'panel_id' => $pending['panel_id'],
                        'panel_name' => $pending['panel_name'],
                        'status' => $rowIndex === $index ? 'backup_failed' : 'not_started',
                        'message' => $rowIndex === $index
                            ? 'بک‌آپ ناموفق؛ هیچ پنلی تغییر نکرد: ' . $e->getMessage()
                            : 'به‌دلیل خطای بک‌آپ، عملیات نوشتن شروع نشد',
                    ];
                }

                return [
                    'results' => $results,
                    'stopped' => true,
                    'rolled_back' => false,
                    'critical' => false,
                ];
            }
        }

        $results = [];
        $committed = [];

        foreach ($items as $index => $item) {
            if ($item['new_raw'] === $item['original_raw']) {
                $results[] = [
                    'panel_id' => $item['panel_id'],
                    'panel_name' => $item['panel_name'],
                    'status' => 'no_change',
                    'message' => 'قوانین اولویت ۵ و ۶ از قبل یکسان بودند؛ تغییری لازم نبود',
                    'backup_file' => $item['backup_file'],
                ];
                continue;
            }

            $save = RoutingSaveWorkflow::persistAfterBackup(
                $item['client'],
                $item['original_raw'],
                $item['new_raw'],
                $item['outbound_test_url'],
                $item['backup_file'],
                $item['panel_id'],
                $adminId,
            );

            if (!($save['ok'] ?? false)) {
                $currentStatus = !empty($save['critical'])
                    ? 'critical'
                    : (!empty($save['rolled_back']) ? 'rolled_back' : 'failed');

                $results[] = [
                    'panel_id' => $item['panel_id'],
                    'panel_name' => $item['panel_name'],
                    'status' => $currentStatus,
                    'message' => (string) ($save['error'] ?? 'ذخیره routing ناموفق بود'),
                    'backup_file' => $item['backup_file'],
                ];

                $rollbackFailed = !empty($save['critical']);
                foreach (array_reverse($committed) as $entry) {
                    $previous = $entry['item'];
                    $restore = RoutingRollbackCoordinator::restoreOriginalAndVerify(
                        $previous['client'],
                        $previous['original_raw'],
                        $previous['outbound_test_url'],
                    );
                    $resultIndex = $entry['result_index'];
                    if ($restore['ok'] ?? false) {
                        $results[$resultIndex]['status'] = 'rolled_back';
                        $results[$resultIndex]['message'] = 'به‌دلیل شکست پنل دیگر، تنظیمات به نسخه قبل برگشت و سلامت Xray تأیید شد';
                    } else {
                        $rollbackFailed = true;
                        $results[$resultIndex]['status'] = 'critical';
                        $results[$resultIndex]['message'] = 'بازگردانی گروهی ناموفق: '
                            . (string) ($restore['error'] ?? 'وضعیت نامشخص');
                    }
                }

                foreach (array_slice($items, $index + 1) as $pending) {
                    $results[] = [
                        'panel_id' => $pending['panel_id'],
                        'panel_name' => $pending['panel_name'],
                        'status' => 'not_started',
                        'message' => 'به‌دلیل شکست پنل قبلی، روی این پنل تغییری اعمال نشد',
                    ];
                }

                AuditLogService::log('admin', $adminId, 'routing_priority_5_6_swap_failed', 'routing', null, [
                    'panel_ids' => self::normalizePanelIds($panelIds),
                    'results' => array_map(static fn ($row) => [
                        'panel_id' => $row['panel_id'] ?? 0,
                        'status' => $row['status'] ?? 'unknown',
                    ], $results),
                    'rollback_failed' => $rollbackFailed,
                ]);

                return [
                    'results' => $results,
                    'stopped' => true,
                    'rolled_back' => count($committed) > 0 && !$rollbackFailed,
                    'critical' => $rollbackFailed,
                ];
            }

            $resultIndex = count($results);
            $results[] = [
                'panel_id' => $item['panel_id'],
                'panel_name' => $item['panel_name'],
                'status' => 'success',
                'message' => 'اولویت ۵ و ۶ جابه‌جا شد؛ سلامت Xray تأیید شد',
                'backup_file' => $item['backup_file'],
            ];
            $committed[] = [
                'item' => $item,
                'result_index' => $resultIndex,
            ];
        }

        AuditLogService::log('admin', $adminId, 'routing_priority_5_6_swap', 'routing', null, [
            'panel_ids' => self::normalizePanelIds($panelIds),
            'results' => array_map(static fn ($row) => [
                'panel_id' => $row['panel_id'] ?? 0,
                'status' => $row['status'] ?? 'unknown',
            ], $results),
        ]);

        return [
            'results' => $results,
            'stopped' => false,
            'rolled_back' => false,
            'critical' => false,
        ];
    }

    /**
     * @param list<int|string> $panelIds
     * @return array{
     *   ready: bool,
     *   rows: list<array<string, mixed>>,
     *   items: list<array<string, mixed>>,
     *   message: string
     * }
     */
    private static function prepare(array $panelIds, Encryption $encryption): array
    {
        $ids = self::normalizePanelIds($panelIds);
        if (count($ids) !== self::REQUIRED_PANEL_COUNT) {
            return [
                'ready' => false,
                'rows' => [[
                    'panel_id' => 0,
                    'panel_name' => '',
                    'status' => 'invalid_selection',
                    'message' => 'برای این عملیات باید دقیقاً ۸ پنل انتخاب شوند',
                ]],
                'items' => [],
                'message' => 'تعداد پنل‌های انتخاب‌شده باید دقیقاً ۸ باشد',
            ];
        }

        $rows = [];
        $items = [];
        $commonPrefix = null;
        $prefixMismatch = false;

        foreach ($ids as $panelId) {
            $panel = PanelService::findById($panelId);
            if ($panel === null) {
                $rows[] = self::row($panelId, '', 'invalid', 'پنل یافت نشد');
                continue;
            }

            $name = (string) ($panel['name'] ?? ('#' . $panelId));
            try {
                $client = PanelRoutingService::clientForPanel($panel, $encryption);
                $status = $client->getServerStatus();
                if (!($status['ok'] ?? false)) {
                    $rows[] = self::row(
                        $panelId,
                        $name,
                        'connection_failed',
                        (string) ($status['error'] ?? 'اتصال به پنل ناموفق بود'),
                    );
                    continue;
                }

                $xray = $client->fetchXrayTemplate();
                if (!($xray['ok'] ?? false)) {
                    $rows[] = self::row(
                        $panelId,
                        $name,
                        'read_failed',
                        (string) ($xray['error'] ?? 'خواندن تنظیمات Xray ناموفق بود'),
                    );
                    continue;
                }

                $parsed = XrayTemplateParser::parseFromFetchPayload(
                    is_array($xray['data'] ?? null) ? $xray['data'] : [],
                    isset($xray['data_object']) && $xray['data_object'] instanceof \stdClass
                        ? $xray['data_object']
                        : null,
                );
                if (($parsed['error'] ?? null) !== null || !($parsed['xraySettingPersistable'] ?? false)) {
                    $rows[] = self::row(
                        $panelId,
                        $name,
                        'invalid_config',
                        (string) ($parsed['error'] ?? 'xraySetting قابل ذخیره type-safe نیست'),
                    );
                    continue;
                }

                $originalRaw = (string) ($parsed['xraySettingRaw'] ?? '');
                if ($originalRaw === '') {
                    $rows[] = self::row($panelId, $name, 'invalid_config', 'xraySetting خام دریافت نشد');
                    continue;
                }

                $rules = $parsed['rules'] ?? [];
                if (!is_array($rules) || count($rules) < 6) {
                    $rows[] = self::row($panelId, $name, 'missing_rules', 'این پنل حداقل ۶ قانون routing ندارد');
                    continue;
                }

                $root = XraySettingJson::decodeRoot($originalRaw);
                $validationConfig = XraySettingJson::configArrayForValidation($root);
                $rawRules = $validationConfig['routing']['rules'] ?? null;
                if (!is_array($rawRules) || count($rawRules) !== count($rules)) {
                    $rows[] = self::row($panelId, $name, 'invalid_config', 'ساختار آرایه قوانین routing قابل اعتماد نیست');
                    continue;
                }

                $prefix = XrayRoutingRules::prefixFingerprints($rules, 4);
                if ($prefix === null) {
                    $rows[] = self::row($panelId, $name, 'invalid_config', 'چهار قانون اول قابل بررسی نیستند');
                    continue;
                }
                if ($commonPrefix === null) {
                    $commonPrefix = $prefix;
                } elseif ($commonPrefix !== $prefix) {
                    $prefixMismatch = true;
                }

                $fifth = $rules[4];
                $sixth = $rules[5];
                if (XrayRoutingRules::isProtectedRoutingRule($fifth)
                    || XrayRoutingRules::isProtectedRoutingRule($sixth)) {
                    $rows[] = self::row($panelId, $name, 'protected_priority', 'اولویت ۵ یا ۶ قانون محافظت‌شده API/Metrics است');
                    continue;
                }

                $target5 = self::ruleTarget($fifth);
                $target6 = self::ruleTarget($sixth);
                if ($target5 === '' || $target6 === '') {
                    $rows[] = self::row($panelId, $name, 'invalid_priority', 'قانون اولویت ۵ و ۶ باید outboundTag یا balancerTag داشته باشند');
                    continue;
                }

                $swapped = XrayRoutingRules::swapPriorities($rules, 5, 6);
                $validation = XrayRoutingRules::validateRulesForConfig(
                    $validationConfig,
                    $swapped,
                    $parsed['inboundTags'] ?? [],
                    $rules,
                );
                if ($validation !== []) {
                    $rows[] = self::row($panelId, $name, 'invalid_priority', implode('؛ ', $validation));
                    continue;
                }

                $newRaw = XraySettingJson::replaceRoutingRules($originalRaw, $swapped);
                $noChange = $newRaw === $originalRaw;
                $rows[] = [
                    'panel_id' => $panelId,
                    'panel_name' => $name,
                    'status' => $noChange ? 'no_change' : 'ready',
                    'message' => $noChange
                        ? 'قوانین اولویت ۵ و ۶ از قبل یکسان هستند'
                        : 'آماده تعویض؛ چهار قانون اول بدون تغییر می‌مانند',
                    'priority_5_before' => $target5,
                    'priority_6_before' => $target6,
                    'priority_5_after' => $target6,
                    'priority_6_after' => $target5,
                ];
                $items[] = [
                    'panel_id' => $panelId,
                    'panel_name' => $name,
                    'client' => $client,
                    'original_raw' => $originalRaw,
                    'new_raw' => $newRaw,
                    'outbound_test_url' => $parsed['outboundTestUrl'] ?? null,
                ];
            } catch (\Throwable $e) {
                $rows[] = self::row($panelId, $name, 'invalid_config', $e->getMessage());
            }
        }

        if ($prefixMismatch) {
            foreach ($rows as &$row) {
                if (in_array($row['status'] ?? '', ['ready', 'no_change'], true)) {
                    $row['status'] = 'prefix_mismatch';
                    $row['message'] = 'چهار قانون اول این پنل با سایر پنل‌ها یکسان نیست؛ هیچ تغییری اعمال نمی‌شود';
                }
            }
            unset($row);
            $items = [];
        }

        $allReady = count($rows) === count($ids) && !$prefixMismatch;
        foreach ($rows as $row) {
            if (!in_array($row['status'] ?? '', ['ready', 'no_change'], true)) {
                $allReady = false;
                break;
            }
        }

        return [
            'ready' => $allReady,
            'rows' => $rows,
            'items' => $allReady ? $items : [],
            'message' => $allReady
                ? 'هر ۸ پنل آماده‌اند؛ چهار قانون اول یکسان است و فقط اولویت ۵ و ۶ جابه‌جا می‌شوند'
                : 'پیش‌بررسی کامل نشد؛ هیچ پنلی تغییر نکرد',
        ];
    }

    /** @param array<string, mixed> $rule */
    private static function ruleTarget(array $rule): string
    {
        $outbound = trim((string) ($rule['outboundTag'] ?? ''));
        if ($outbound !== '') {
            return $outbound;
        }
        $balancer = trim((string) ($rule['balancerTag'] ?? ''));

        return $balancer !== '' ? 'balancer:' . $balancer : '';
    }

    /** @return array<string, mixed> */
    private static function row(int $panelId, string $name, string $status, string $message): array
    {
        return [
            'panel_id' => $panelId,
            'panel_name' => $name,
            'status' => $status,
            'message' => $message,
        ];
    }

    /** @param list<int|string> $panelIds @return list<int> */
    private static function normalizePanelIds(array $panelIds): array
    {
        $ids = [];
        foreach ($panelIds as $rawId) {
            if (!(is_int($rawId) || (is_string($rawId) && ctype_digit($rawId)))) {
                continue;
            }
            $id = (int) $rawId;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        $ids = array_values($ids);
        sort($ids, SORT_NUMERIC);

        return $ids;
    }
}

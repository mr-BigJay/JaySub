<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Encryption;
use App\Xui\OutboundJsonTree;
use App\Xui\XrayOutbounds;

final class BulkOutboundService
{
    /**
     * @param list<int|string> $targetPanelIds
     * @param array<string, mixed> $config
     * @return array{panels: list<array<string, mixed>>}
     */
    public static function previewCopy(
        int $sourcePanelId,
        array $targetPanelIds,
        string $sourceTag,
        Encryption $encryption,
        array $config,
    ): array {
        $outbound = self::loadSourceOutbound($sourcePanelId, $sourceTag, $encryption);
        if ($outbound === null) {
            return ['panels' => [[
                'panel_id' => $sourcePanelId,
                'status' => 'invalid',
                'message' => 'Outbound مبدأ یافت نشد',
            ]]];
        }
        $outbound = OutboundJsonTree::withJaySubTag($outbound);

        return ['panels' => self::previewRows($targetPanelIds, $outbound, $encryption)];
    }

    /**
     * @param list<int|string> $targetPanelIds
     * @return array{panels: list<array<string, mixed>>}
     */
    public static function previewApplyJson(
        array $targetPanelIds,
        object $outbound,
        Encryption $encryption,
    ): array {
        try {
            $outbound = OutboundJsonTree::withJaySubTag($outbound);
        } catch (\InvalidArgumentException $e) {
            return ['panels' => [[
                'panel_id' => 0,
                'status' => 'invalid',
                'message' => $e->getMessage(),
            ]]];
        }
        $err = OutboundJsonTree::validateStructure($outbound);
        if ($err !== null) {
            return ['panels' => [[
                'panel_id' => 0,
                'status' => 'invalid',
                'message' => $err,
            ]]];
        }

        return ['panels' => self::previewRows($targetPanelIds, $outbound, $encryption)];
    }

    /**
     * @param list<int|string> $targetPanelIds
     * @param array<string, mixed> $config
     * @return array{results: list<array<string, mixed>>, stopped?: bool}
     */
    public static function applyCopy(
        int $sourcePanelId,
        array $targetPanelIds,
        string $sourceTag,
        Encryption $encryption,
        array $config,
        ?int $adminId = null,
    ): array {
        OutboundSaveGuard::assertTargetsAllowed($targetPanelIds, $config);

        $outbound = self::loadSourceOutbound($sourcePanelId, $sourceTag, $encryption);
        if ($outbound === null) {
            return ['results' => [[
                'panel_id' => $sourcePanelId,
                'status' => 'invalid',
                'message' => 'Outbound مبدأ یافت نشد',
            ]]];
        }
        $outbound = OutboundJsonTree::withJaySubTag($outbound);

        return self::applyToPanels($targetPanelIds, $outbound, $encryption, $config, $adminId);
    }

    /**
     * @param list<int|string> $targetPanelIds
     * @param array<string, mixed> $config
     * @return array{results: list<array<string, mixed>>, stopped?: bool}
     */
    public static function applyJson(
        array $targetPanelIds,
        object $outbound,
        Encryption $encryption,
        array $config,
        ?int $adminId = null,
    ): array {
        OutboundSaveGuard::assertTargetsAllowed($targetPanelIds, $config);

        try {
            $outbound = OutboundJsonTree::withJaySubTag($outbound);
        } catch (\InvalidArgumentException $e) {
            return ['results' => [[
                'panel_id' => 0,
                'status' => 'invalid',
                'message' => $e->getMessage(),
            ]]];
        }
        $err = OutboundJsonTree::validateStructure($outbound);
        if ($err !== null) {
            return ['results' => [[
                'panel_id' => 0,
                'status' => 'invalid',
                'message' => $err,
            ]]];
        }

        return self::applyToPanels($targetPanelIds, $outbound, $encryption, $config, $adminId);
    }

    /**
     * @param list<int|string> $targetPanelIds
     * @param array<string, mixed> $config
     * @return array{results: list<array<string, mixed>>, stopped?: bool}
     */
    private static function applyToPanels(
        array $targetPanelIds,
        object $outbound,
        Encryption $encryption,
        array $config,
        ?int $adminId,
    ): array {
        $ids = self::normalizePanelIds($targetPanelIds);
        $previews = self::previewRows($ids, $outbound, $encryption);
        $rowsById = [];
        foreach ($previews as $preview) {
            $pid = (int) ($preview['panel_id'] ?? 0);
            if ($pid > 0) {
                $rowsById[$pid] = $preview + [
                    'ok' => ($preview['status'] ?? '') === 'already_exists',
                ];
            }
        }

        // Full fleet preflight before creating backups or writing any panel.
        $prepared = [];
        $preflightFailed = false;
        foreach ($ids as $pid) {
            $row = $rowsById[$pid] ?? [
                'panel_id' => $pid,
                'status' => 'invalid',
                'message' => 'پیش‌بررسی پنل انجام نشد',
                'ok' => false,
            ];
            if (($row['status'] ?? '') === 'already_exists') {
                continue;
            }
            if (($row['status'] ?? '') !== 'ready') {
                $preflightFailed = true;
                continue;
            }

            $panel = PanelService::findById($pid);
            if ($panel === null) {
                $rowsById[$pid] = array_merge($row, ['status' => 'invalid', 'message' => 'پنل یافت نشد', 'ok' => false]);
                $preflightFailed = true;
                continue;
            }

            try {
                $client = PanelRoutingService::clientForPanel($panel, $encryption);
                $snapshot = PanelOutboundService::fetchPersistableSnapshot($client);
                if ($snapshot === null) {
                    $rowsById[$pid] = [
                        'panel_id' => $pid,
                        'panel_name' => $row['panel_name'] ?? '',
                        'status' => 'read_failed',
                        'message' => 'خواندن xraySetting برای آماده‌سازی بک‌آپ ناموفق بود',
                        'ok' => false,
                    ];
                    $preflightFailed = true;
                    continue;
                }

                $class = PanelOutboundService::classifyTagOnConfig(
                    $snapshot['raw'],
                    OutboundJsonTree::tag($outbound),
                    $outbound,
                    $snapshot['subscriptionOutboundTags'],
                );
                if ($class === 'exists') {
                    $rowsById[$pid] = array_merge($row, [
                        'status' => 'already_exists',
                        'message' => 'Outbound با همین Tag و تنظیمات از قبل وجود دارد',
                        'ok' => true,
                    ]);
                    continue;
                }
                if ($class !== 'ready') {
                    $rowsById[$pid] = [
                        'panel_id' => $pid,
                        'panel_name' => $row['panel_name'] ?? '',
                        'status' => $class === 'conflict' ? 'tag_conflict' : 'invalid',
                        'message' => $class === 'conflict'
                            ? 'Tag با تنظیمات متفاوت وجود دارد'
                            : 'Tag یا ساختار Outbound نامعتبر است',
                        'ok' => false,
                    ];
                    $preflightFailed = true;
                    continue;
                }

                $prepared[$pid] = [
                    'panel_id' => $pid,
                    'panel_name' => $row['panel_name'] ?? '',
                    'client' => $client,
                    'snapshot' => $snapshot,
                ];
            } catch (\Throwable $e) {
                $rowsById[$pid] = [
                    'panel_id' => $pid,
                    'panel_name' => $row['panel_name'] ?? '',
                    'status' => 'preflight_failed',
                    'message' => $e->getMessage(),
                    'ok' => false,
                ];
                $preflightFailed = true;
            }
        }

        if ($preflightFailed) {
            foreach ($ids as $pid) {
                if (($rowsById[$pid]['status'] ?? '') === 'ready' || !isset($rowsById[$pid])) {
                    $rowsById[$pid] = [
                        'panel_id' => $pid,
                        'panel_name' => $rowsById[$pid]['panel_name'] ?? '',
                        'status' => 'not_started',
                        'message' => 'به‌دلیل خطای پیش‌بررسی در پنل دیگر، هیچ تغییری اعمال نشد',
                        'ok' => false,
                    ];
                }
            }

            return [
                'results' => array_values(array_map(static fn (int $id) => $rowsById[$id], $ids)),
                'stopped' => true,
                'rolled_back' => false,
            ];
        }

        // Create every required backup before the first write.
        foreach ($prepared as $pid => $item) {
            try {
                $prepared[$pid]['backup_file'] = OutboundBackupService::backupPanelSettings(
                    $pid,
                    $item['snapshot']['raw'],
                    $config,
                );
            } catch (\Throwable $e) {
                $rowsById[$pid] = [
                    'panel_id' => $pid,
                    'panel_name' => $item['panel_name'],
                    'status' => 'backup_failed',
                    'message' => 'بک‌آپ ناموفق؛ هیچ پنلی تغییر نکرد: ' . $e->getMessage(),
                    'ok' => false,
                ];
                foreach ($ids as $otherId) {
                    if ($otherId !== $pid && ($rowsById[$otherId]['status'] ?? '') !== 'already_exists') {
                        $rowsById[$otherId] = [
                            'panel_id' => $otherId,
                            'panel_name' => $rowsById[$otherId]['panel_name'] ?? '',
                            'status' => 'not_started',
                            'message' => 'به‌دلیل خطای بک‌آپ، عملیات نوشتن شروع نشد',
                            'ok' => false,
                        ];
                    }
                }

                return [
                    'results' => array_values(array_map(static fn (int $id) => $rowsById[$id], $ids)),
                    'stopped' => true,
                    'rolled_back' => false,
                ];
            }
        }

        $committed = [];
        $stopped = false;
        $rollbackFailed = false;
        foreach ($ids as $position => $pid) {
            if (($rowsById[$pid]['status'] ?? '') === 'already_exists') {
                continue;
            }
            $item = $prepared[$pid] ?? null;
            if ($item === null) {
                continue;
            }

            $save = PanelOutboundService::addOutbound(
                $pid,
                OutboundJsonTree::cloneNode($outbound),
                $encryption,
                $config,
                $adminId,
                true,
                $item['snapshot']['raw'],
                $item['backup_file'],
            );

            if (!($save['ok'] ?? false)) {
                $rowsById[$pid] = [
                    'panel_id' => $pid,
                    'panel_name' => $item['panel_name'],
                    'status' => !empty($save['critical'])
                        ? 'critical'
                        : (!empty($save['rolled_back']) ? 'rolled_back' : 'failed'),
                    'message' => (string) ($save['error'] ?? 'ذخیره Outbound ناموفق بود'),
                    'backup_file' => $item['backup_file'],
                    'ok' => false,
                    'rolled_back' => (bool) ($save['rolled_back'] ?? false),
                ];
                $rollbackFailed = !empty($save['critical']);

                foreach (array_reverse($committed) as $entry) {
                    $previous = $entry['item'];
                    $restore = RoutingRollbackCoordinator::restoreOriginalAndVerify(
                        $previous['client'],
                        $previous['snapshot']['raw'],
                        $previous['snapshot']['outboundTestUrl'],
                    );
                    $previousId = $previous['panel_id'];
                    if ($restore['ok'] ?? false) {
                        $rowsById[$previousId]['status'] = 'rolled_back';
                        $rowsById[$previousId]['message'] = 'به‌دلیل شکست پنل دیگر، تنظیمات به نسخه قبل برگشت و سلامت Xray تأیید شد';
                        $rowsById[$previousId]['rolled_back'] = true;
                    } else {
                        $rollbackFailed = true;
                        $rowsById[$previousId]['status'] = 'critical';
                        $rowsById[$previousId]['message'] = 'بازگردانی گروهی ناموفق: '
                            . (string) ($restore['error'] ?? 'وضعیت نامشخص');
                        $rowsById[$previousId]['rolled_back'] = false;
                    }
                }

                foreach (array_slice($ids, $position + 1) as $laterId) {
                    if (($rowsById[$laterId]['status'] ?? '') !== 'already_exists') {
                        $rowsById[$laterId] = [
                            'panel_id' => $laterId,
                            'status' => 'not_started',
                            'message' => 'به‌دلیل شکست پنل قبلی، روی این پنل تغییری اعمال نشد',
                            'ok' => false,
                        ];
                    }
                }
                $stopped = true;
                break;
            }

            $status = ($save['skipped'] ?? false) ? 'already_exists' : 'success';
            $rowsById[$pid] = [
                'panel_id' => $pid,
                'panel_name' => $item['panel_name'],
                'status' => $status,
                'message' => (string) ($save['msg'] ?? ''),
                'backup_file' => $item['backup_file'],
                'ok' => true,
                'rolled_back' => false,
            ];
            if ($status === 'success' && !($save['noop'] ?? false)) {
                $committed[] = ['item' => $item];
            }
        }

        $results = array_values(array_map(static fn (int $id) => $rowsById[$id], $ids));
        AuditLogService::log('admin', $adminId, 'outbound_bulk_apply', 'vpn_panel', null, [
            'panel_ids' => $ids,
            'results' => array_map(static fn ($row) => [
                'panel_id' => $row['panel_id'] ?? 0,
                'status' => $row['status'] ?? 'unknown',
            ], $results),
            'rollback_failed' => $rollbackFailed,
        ]);

        return [
            'results' => $results,
            'stopped' => $stopped,
            'rolled_back' => $stopped && count($committed) > 0 && !$rollbackFailed,
            'critical' => $rollbackFailed,
        ];
    }

    /**
     * @param list<int|string> $targetPanelIds
     * @return list<array<string, mixed>>
     */
    private static function previewRows(array $targetPanelIds, object $outbound, Encryption $encryption): array
    {
        $rows = [];
        foreach (self::normalizePanelIds($targetPanelIds) as $pid) {
            $rows[] = self::previewRow($pid, $outbound, $encryption);
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    private static function previewRow(int $panelId, object $outbound, Encryption $encryption): array
    {
        $panel = PanelService::findById($panelId);
        $name = (string) ($panel['name'] ?? '');
        if ($panel === null) {
            return ['panel_id' => $panelId, 'panel_name' => $name, 'status' => 'invalid', 'message' => 'پنل یافت نشد'];
        }

        $client = PanelRoutingService::clientForPanel($panel, $encryption);
        $status = $client->getServerStatus();
        if (!($status['ok'] ?? false)) {
            return [
                'panel_id' => $panelId,
                'panel_name' => $name,
                'status' => 'connection_failed',
                'message' => (string) ($status['error'] ?? 'اتصال ناموفق'),
            ];
        }

        $snapshot = PanelOutboundService::fetchPersistableSnapshot($client);
        if ($snapshot === null) {
            return [
                'panel_id' => $panelId,
                'panel_name' => $name,
                'status' => 'connection_failed',
                'message' => 'خواندن xraySetting ناموفق',
            ];
        }

        $tag = OutboundJsonTree::tag($outbound);
        $class = PanelOutboundService::classifyTagOnConfig(
            $snapshot['raw'],
            $tag,
            $outbound,
            $snapshot['subscriptionOutboundTags'],
        );
        $statusMap = [
            'ready' => ['status' => 'ready', 'message' => 'آماده افزودن'],
            'exists' => ['status' => 'already_exists', 'message' => 'Already Exists'],
            'conflict' => ['status' => 'tag_conflict', 'message' => 'Conflict — Tag با تنظیمات متفاوت'],
            'invalid' => ['status' => 'invalid', 'message' => 'Tag نامعتبر یا محافظت‌شده'],
        ];
        $row = $statusMap[$class] ?? $statusMap['invalid'];

        return ['panel_id' => $panelId, 'panel_name' => $name] + $row;
    }

    private static function loadSourceOutbound(int $sourcePanelId, string $sourceTag, Encryption $encryption): ?object
    {
        $panel = PanelService::findById($sourcePanelId);
        if ($panel === null) {
            return null;
        }
        $client = PanelRoutingService::clientForPanel($panel, $encryption);
        $snapshot = PanelOutboundService::fetchPersistableSnapshot($client);
        if ($snapshot === null) {
            return null;
        }

        return PanelOutboundService::loadTemplateOutboundNode($snapshot['raw'], trim($sourceTag));
    }

    /** @param list<int|string> $ids @return list<int> */
    private static function normalizePanelIds(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $pid = (int) $id;
            if ($pid > 0) {
                $out[] = $pid;
            }
        }

        return array_values(array_unique($out));
    }
}

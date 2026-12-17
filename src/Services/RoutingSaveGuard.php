<?php

declare(strict_types=1);

namespace App\Services;

/** Gate routing writes; only the dedicated, confirmed eight-panel priority swap is enabled. */
final class RoutingSaveGuard
{
    /** Generic routing CRUD remains disabled. */
    public const PERSIST_ENABLED = false;
    private const FLEET_PANEL_COUNT = 8;

    public static function singlePanelAllowed(int $panelId, array $config): bool
    {
        $settings = $config['routing_single_editor'] ?? [];
        return is_array($settings) && ($settings['enabled'] ?? false) === true
            && is_array($settings['panel_ids'] ?? null)
            && $panelId > 0 && in_array($panelId, $settings['panel_ids'], true);
    }

    public static function assertPersistAllowed(): void
    {
        if (!self::PERSIST_ENABLED) {
            throw new \RuntimeException(
                'ذخیره عمومی مسیریابی غیرفعال است؛ فقط عملیات تعویض اولویت ۵ و ۶ با whitelist دقیق ۸ پنل مجاز است.',
            );
        }
    }

    /** @param array<string, mixed> $config @return list<int> */
    public static function fleetPanelIds(array $config): array
    {
        $settings = $config['routing_persistence'] ?? null;
        if (!is_array($settings)
            || ($settings['mode'] ?? '') !== 'fleet'
            || ($settings['production_confirmed'] ?? false) !== true) {
            return [];
        }

        $rawIds = $settings['panel_ids'] ?? null;
        if (!is_array($rawIds) || count($rawIds) !== self::FLEET_PANEL_COUNT) {
            return [];
        }

        $ids = [];
        foreach ($rawIds as $rawId) {
            if (!(is_int($rawId) || (is_string($rawId) && ctype_digit($rawId)))) {
                return [];
            }
            $id = (int) $rawId;
            if ($id <= 0 || isset($ids[$id])) {
                return [];
            }
            $ids[$id] = $id;
        }

        $ids = array_values($ids);
        sort($ids, SORT_NUMERIC);

        return count($ids) === self::FLEET_PANEL_COUNT ? $ids : [];
    }

    /** @param array<string, mixed> $config */
    public static function fleetSwapEnabled(array $config): bool
    {
        return count(self::fleetPanelIds($config)) === self::FLEET_PANEL_COUNT;
    }

    /**
     * @param list<int|string> $panelIds
     * @param array<string, mixed> $config
     */
    public static function assertFleetSwapAllowed(array $panelIds, array $config): void
    {
        $requested = [];
        foreach ($panelIds as $rawId) {
            if (!(is_int($rawId) || (is_string($rawId) && ctype_digit($rawId)))) {
                throw new \RuntimeException('شناسه پنل نامعتبر است.');
            }
            $id = (int) $rawId;
            if ($id <= 0 || isset($requested[$id])) {
                throw new \RuntimeException('فهرست پنل‌ها باید شامل ۸ شناسه یکتا باشد.');
            }
            $requested[$id] = $id;
        }
        $requested = array_values($requested);
        sort($requested, SORT_NUMERIC);

        $allowed = self::fleetPanelIds($config);
        if (count($allowed) !== self::FLEET_PANEL_COUNT || $requested !== $allowed) {
            throw new \RuntimeException(
                'تعویض گروهی فقط برای دقیقاً همان ۸ شناسه‌ای مجاز است که در routing_persistence تعریف و تأیید شده‌اند.',
            );
        }
    }
}

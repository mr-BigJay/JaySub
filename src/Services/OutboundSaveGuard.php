<?php

declare(strict_types=1);

namespace App\Services;

/** Fail-closed Outbound write gate: exact canary or exact eight-panel fleet only. */
final class OutboundSaveGuard
{
    public const PERSIST_ENABLED = false;
    private const FLEET_PANEL_COUNT = 8;

    public static function canaryPanelId(array $config): ?int
    {
        $settings = $config['outbound_persistence'] ?? null;
        if (!is_array($settings) || ($settings['mode'] ?? '') !== 'canary'
            || ($settings['nonproduction_confirmed'] ?? false) !== true) {
            return null;
        }
        $rawId = $settings['canary_panel_id'] ?? null;
        if (!(is_int($rawId) || (is_string($rawId) && ctype_digit($rawId)))) {
            return null;
        }
        $id = (int) $rawId;
        return $id > 0 ? $id : null;
    }

    /** @return list<int> */
    public static function fleetPanelIds(array $config): array
    {
        $settings = $config['outbound_persistence'] ?? null;
        if (!is_array($settings) || ($settings['mode'] ?? '') !== 'fleet'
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

    /** @return list<int> */
    public static function selectedPanelIds(array $config): array
    {
        $settings = $config['outbound_persistence'] ?? null;
        if (!is_array($settings) || ($settings['mode'] ?? '') !== 'selected'
            || ($settings['production_confirmed'] ?? false) !== true) return [];
        $rawIds = $settings['panel_ids'] ?? null;
        if (!is_array($rawIds) || count($rawIds)<1 || count($rawIds)>self::FLEET_PANEL_COUNT) return [];
        $ids=[];
        foreach ($rawIds as $raw) {
            if (!(is_int($raw) || (is_string($raw) && ctype_digit($raw)))) return [];
            $id=(int)$raw;
            if ($id<=0 || isset($ids[$id])) return [];
            $ids[$id]=$id;
        }
        $ids=array_values($ids);
        sort($ids,SORT_NUMERIC);
        return $ids;
    }

    public static function mode(array $config): string
    {
        if (self::canaryPanelId($config) !== null) return 'canary';
        if (self::fleetPanelIds($config) !== []) return 'fleet';
        if (self::selectedPanelIds($config) !== []) return 'selected';
        return 'disabled';
    }

    /** @return list<int> */
    public static function allowedPanelIds(array $config): array
    {
        $canary = self::canaryPanelId($config);
        return $canary !== null ? [$canary] : (self::fleetPanelIds($config) ?: self::selectedPanelIds($config));
    }

    public static function isEnabled(array $config): bool
    {
        return self::allowedPanelIds($config) !== [];
    }

    public static function isPanelAllowed(int $panelId, array $config): bool
    {
        return in_array($panelId, self::allowedPanelIds($config), true);
    }

    /** @param list<int|string> $targetIds */
    public static function assertTargetsAllowed(array $targetIds, array $config): void
    {
        $ids = [];
        foreach ($targetIds as $rawId) {
            if (!(is_int($rawId) || (is_string($rawId) && ctype_digit($rawId)))) {
                throw new \RuntimeException('شناسه پنل نامعتبر است.');
            }
            $id = (int) $rawId;
            if ($id <= 0 || isset($ids[$id])) throw new \RuntimeException('شناسه پنل نامعتبر یا تکراری است.');
            $ids[$id] = $id;
        }
        $ids = array_values($ids);
        sort($ids, SORT_NUMERIC);
        $allowed = self::allowedPanelIds($config);
        sort($allowed, SORT_NUMERIC);
        if ($allowed !== [] && $ids === $allowed) return;
        if (self::mode($config)==='selected' && $ids!==[] && array_diff($ids,$allowed)===[]) return;

        throw new \RuntimeException('ذخیره Outbound قفل است یا پنل انتخابی خارج از فهرست مجاز است.');
    }

    public static function assertPersistAllowed(?int $panelId = null, array $config = []): void
    {
        if ($panelId === null) throw new \RuntimeException('ذخیره سراسری Outbound غیرفعال است.');
        self::assertTargetsAllowed([$panelId], $config);
    }
}

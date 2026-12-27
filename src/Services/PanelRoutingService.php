<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Encryption;
use App\Xui\XrayRoutingRules;
use App\Xui\XraySettingJson;
use App\Xui\XrayTemplateParser;
use App\Xui\XuiClient;

final class PanelRoutingService
{
    /**
     * @param array<string, mixed> $config
     * @return list<array<string, mixed>>
     */
    public static function listPanelsSummary(array $config): array
    {
        $panels = DashboardService::allPanels();
        $out = [];
        foreach ($panels as $panel) {
            $id = (int) ($panel['id'] ?? 0);
            $out[] = [
                'id' => $id,
                'name' => (string) ($panel['name'] ?? ''),
                'customer_name' => (string) ($panel['customer_name'] ?? ''),
                'base_url' => (string) ($panel['base_url'] ?? ''),
                'is_active' => (int) ($panel['is_active'] ?? 1) === 1,
                'connection_status' => (string) ($panel['connection_status'] ?? 'unknown'),
                'last_error' => (string) ($panel['last_error'] ?? ''),
                'last_sync_at' => (string) ($panel['last_sync_at'] ?? ''),
            ];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public static function fetchPanelRouting(int $panelId, Encryption $encryption, array $config): array
    {
        $panel = PanelService::findById($panelId);
        if ($panel === null) {
            throw new \RuntimeException('پنل یافت نشد');
        }

        $client = self::clientForPanel($panel, $encryption, 12);
        $status = $client->getServerStatus();
        $connectionOk = (bool) ($status['ok'] ?? false);
        $connectionError = $connectionOk ? '' : (string) ($status['error'] ?? 'اتصال ناموفق');

        $xray = $client->fetchXrayTemplate();
        if (!($xray['ok'] ?? false)) {
            return [
                'ok' => false,
                'panel_id' => $panelId,
                'connection_ok' => $connectionOk,
                'connection_error' => $connectionError ?: (string) ($xray['error'] ?? ''),
                'error' => (string) ($xray['error'] ?? 'خواندن Xray ناموفق'),
            ];
        }

        $parsed = self::parseXrayFetch($xray);
        if ($parsed['error'] !== null) {
            return [
                'ok' => false,
                'panel_id' => $panelId,
                'connection_ok' => $connectionOk,
                'connection_error' => $connectionError,
                'error' => $parsed['error'],
            ];
        }

        $split = XrayRoutingRules::splitProtectedRules($parsed['rules']);
        $summaries = [];
        $nodes = [];
        if ($parsed['xraySettingPersistable'] ?? false) {
            $nodes = XraySettingJson::decodeRoot($parsed['xraySettingRaw'])->routing->rules ?? [];
        }
        $prio = 1;
        foreach ($parsed['rules'] as $rule) {
            $summary = XrayRoutingRules::summarizeRule($rule, $prio);
            if (isset($nodes[$prio - 1]) && is_object($nodes[$prio - 1])) {
                $summary['raw_json'] = json_encode($nodes[$prio - 1], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            }
            $summaries[] = $summary;
            $prio++;
        }

        return [
            'ok' => true,
            'panel_id' => $panelId,
            'connection_ok' => $connectionOk,
            'connection_error' => $connectionError,
            'outbound_test_url' => $parsed['outboundTestUrl'],
            'inbound_tags' => $parsed['inboundTags'],
            'outbound_tags' => XrayRoutingRules::outboundTagsFromConfig($parsed['config']),
            'balancer_tags' => XrayRoutingRules::balancerTagsFromConfig($parsed['config']),
            'rules' => $summaries,
            'protected_count' => count($split['protected']),
            'edit_enabled' => $connectionOk && ($parsed['xraySettingPersistable'] ?? false) && RoutingSaveGuard::singlePanelAllowed($panelId, $config),
            'revision' => hash('sha256', (string) ($parsed['xraySettingRaw'] ?? '')),
            'shared_edit_enabled' => ($config['routing_selected_editor']['enabled'] ?? false) === true,


        ];
    }

    /**
     * @param list<array<string, mixed>> $editableRules
     * @param array<string, mixed> $config
     * @return array{ok: bool, error?: string, backup_file?: string, msg?: string, rolled_back?: bool, critical?: bool}
     */
    public static function saveEditableRules(
        int $panelId,
        array $editableRules,
        Encryption $encryption,
        array $config,
        ?int $adminId = null,
    ): array {
        RoutingSaveGuard::assertPersistAllowed();

        $panel = PanelService::findById($panelId);
        if ($panel === null) {
            return ['ok' => false, 'error' => 'پنل یافت نشد'];
        }

        $client = self::clientForPanel($panel, $encryption);
        $xray = $client->fetchXrayTemplate();
        if (!($xray['ok'] ?? false)) {
            return ['ok' => false, 'error' => (string) ($xray['error'] ?? 'خواندن Xray ناموفق')];
        }

        $parsed = self::parseXrayFetch($xray);
        if ($parsed['error'] !== null) {
            return ['ok' => false, 'error' => $parsed['error']];
        }
        if (!($parsed['xraySettingPersistable'] ?? false)) {
            return ['ok' => false, 'error' => 'xraySetting از پنل قابل ذخیرهٔ type-safe نیست'];
        }

        $originalRaw = (string) ($parsed['xraySettingRaw'] ?? '');
        if ($originalRaw === '') {
            return ['ok' => false, 'error' => 'xraySetting خام از پنل دریافت نشد'];
        }

        $split = XrayRoutingRules::splitProtectedRules($parsed['rules']);
        $fixedEditableCount = max(0, 4 - count($split['protected']));
        if (!XrayRoutingRules::immutablePrefixMatches($split['editable'], $editableRules, $fixedEditableCount)) {
            return ['ok' => false, 'error' => 'چهار قانون اول مسیریابی قفل هستند و باید بدون تغییر و با همان ترتیب باقی بمانند'];
        }
        try {
            $merged = XrayRoutingRules::mergeRulesForSave($split['protected'], $editableRules);
        } catch (\InvalidArgumentException $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }

        $validationConfig = XraySettingJson::configArrayForValidation(XraySettingJson::decodeRoot($originalRaw));
        $validation = XrayRoutingRules::validateRulesForConfig(
            $validationConfig,
            $merged,
            $parsed['inboundTags'],
            $split['editable'],
        );
        if ($validation !== []) {
            return ['ok' => false, 'error' => implode('؛ ', $validation)];
        }

        try {
            $newRaw = self::rulesListUnchanged($parsed['rules'], $merged)
                ? $originalRaw
                : XraySettingJson::replaceRoutingRules($originalRaw, $merged);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }

        if ($newRaw === $originalRaw) {
            return ['ok' => true, 'msg' => 'تغییری در قوانین نبود — ذخیره انجام نشد'];
        }

        try {
            $backupFile = RoutingBackupService::backupPanelSettings($panelId, $originalRaw, $config);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'بک‌آپ قبل از ذخیره ناموفق: ' . $e->getMessage()];
        }

        return RoutingSaveWorkflow::persistAfterBackup(
            $client,
            $originalRaw,
            $newRaw,
            $parsed['outboundTestUrl'],
            $backupFile,
            $panelId,
            $adminId,
        );
    }

    /** Existing rules use original indexes; new/edited rules carry a JSON object. */
    public static function saveDraft(int $panelId, array $draft, string $revision, Encryption $encryption, array $config, ?int $adminId): array
    {
        if (!RoutingSaveGuard::singlePanelAllowed($panelId, $config)) {
            return ['ok' => false, 'error' => 'مجوز ویرایش تک‌پنل فعال نیست'];
        }
        $panel = PanelService::findById($panelId);
        if (!$panel) return ['ok'=>false,'error'=>'پنل یافت نشد'];
        $client = self::clientForPanel($panel, $encryption);
        $raw = RoutingSaveWorkflow::fetchPersistableRaw($client);
        if ($raw === null || !hash_equals(hash('sha256', $raw), $revision)) {
            return ['ok'=>false,'error'=>'تنظیمات تغییر کرده یا قابل خواندن نیست؛ ابتدا بروزرسانی کنید'];
        }
        try {
            $newRaw = self::buildDraftConfig($raw, $draft);
            if ($newRaw === $raw) return ['ok'=>true,'msg'=>'تغییری وجود ندارد'];
            $backup = RoutingBackupService::backupPanelSettings($panelId, $raw, $config);
            // Reject remote drift immediately before writing.
            $latest = RoutingSaveWorkflow::fetchPersistableRaw($client);
            if ($latest === null || !hash_equals(hash('sha256', $raw), hash('sha256', $latest))) {
                return ['ok'=>false,'error'=>'تنظیمات در حین آماده‌سازی تغییر کرد؛ بروزرسانی کنید'];
            }
            $parsed = self::parseXrayFetch($client->fetchXrayTemplate());
            if (!($parsed['xraySettingPersistable'] ?? false) || ($parsed['xraySettingRaw'] ?? '') !== $raw) {
                return ['ok'=>false,'error'=>'تنظیمات تغییر کرده است'];
            }
            $validation = XrayRoutingRules::validateRulesForConfig(
                XraySettingJson::configArrayForValidation(XraySettingJson::decodeRoot($raw)),
                XraySettingJson::rulesFromRoot(XraySettingJson::decodeRoot($newRaw)),
                $parsed['inboundTags'] ?? [],
                XraySettingJson::rulesFromRoot(XraySettingJson::decodeRoot($raw))
            );
            if ($validation) return ['ok'=>false,'error'=>implode('؛ ', $validation)];
            return RoutingSaveWorkflow::persistAfterBackup($client,$raw,$newRaw,$parsed['outboundTestUrl'] ?? null,$backup,$panelId,$adminId);
        } catch (\Throwable $e) {
            return ['ok'=>false,'error'=>$e->getMessage()];
        }
    }

    /** Compare complete typed rules in their original order, ignoring object key order only. */
    public static function orderedRulesMatch(string $a, string $b): bool
    {
        $left = XraySettingJson::decodeRoot($a)->routing->rules ?? null;
        $right = XraySettingJson::decodeRoot($b)->routing->rules ?? null;
        if (!is_array($left) || !is_array($right)) return false;
        return self::sameRules($left, $right);
    }

    private static function sameRules(array $left, array $right): bool
    {
        // Canonicalize keys but keep list order and JSON object/array types.
        $normalize = static function (mixed $v) use (&$normalize): mixed {
            if (is_object($v)) {
                $fields = get_object_vars($v);
                ksort($fields);
                return (object) array_map($normalize, $fields);
            }
            return is_array($v) ? array_map($normalize, $v) : $v;
        };
        return json_encode($normalize($left), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)
            === json_encode($normalize($right), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** The order is padded with fixed missing slots up to the longest selected list. */
    public static function buildSharedOrder(string $baseline, string $raw, array $order): string
    {
        $base = XraySettingJson::decodeRoot($baseline)->routing->rules ?? null;
        $rules = XraySettingJson::decodeRoot($raw)->routing->rules ?? null;
        if (!is_array($base) || !is_array($rules) || !array_is_list($order)
            || count($order) > 500 || count($order) < max(count($base), count($rules))) {
            throw new \InvalidArgumentException('ترتیب نامعتبر');
        }
        // A move may never cross a missing, different or protected row.
        $segment = [];
        $group = 0;
        foreach ($order as $i => $source) {
            if ($i < 4 || !isset($base[$i], $rules[$i])
                || !self::sameRules([$base[$i]], [$rules[$i]])
                || XrayRoutingRules::isProtectedRoutingRule(json_decode(json_encode($rules[$i], JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR))) {
                if ($source !== $i) throw new \InvalidArgumentException('قانون ثابت یا متفاوت است');
                ++$group;
                continue;
            }
            $segment[$i] = $group;
        }
        $entries = [];
        foreach ($order as $i => $source) {
            if (!is_int($source) || ($source !== $i && (!isset($segment[$source]) || $segment[$source] !== $segment[$i]))) {
                throw new \InvalidArgumentException('عبور از قانون ثابت یا اختصاصی مجاز نیست');
            }
            if ($i < count($rules)) $entries[] = ['index' => $source];
        }
        return self::buildDraftConfig($raw, $entries);
    }

    /** One draft, explicitly selected panel IDs, full preflight and compensating rollback. */
    public static function saveSelectedDraft(array $targets, array $draft, Encryption $encryption, array $config, ?int $adminId): array
    {
        if (($config['routing_selected_editor']['enabled'] ?? false) !== true || !array_is_list($targets) || count($targets)<2 || count($targets)>8) {
            return ['ok'=>false,'error'=>'مجوز ویرایش گروهی یا تعداد پنل‌ها نامعتبر است'];
        }
        $items=[]; $seen=[]; $baseline=null; $results=[];
        try {
            foreach ($targets as $target) {
                $id=$target['id'] ?? null; $revision=$target['revision'] ?? null;
                if (!is_int($id) || isset($seen[$id]) || !is_string($revision) || !RoutingSaveGuard::singlePanelAllowed($id,$config)) {
                    throw new \RuntimeException('شناسه تکراری یا پنل خارج از فهرست مجاز');
                }
                $seen[$id]=true;
                $panel=PanelService::findById($id);
                if (!$panel) throw new \RuntimeException("پنل {$id} یافت نشد");
                $client=self::clientForPanel($panel,$encryption);
                $health=$client->getServerStatus();
                if (!($health['ok'] ?? false)) throw new \RuntimeException("اتصال پنل {$id} ناموفق");
                $response=$client->fetchXrayTemplate();
                if (!($response['ok'] ?? false)) throw new \RuntimeException("خواندن پنل {$id} ناموفق");
                $parsed=self::parseXrayFetch($response);
                $raw=(string)($parsed['xraySettingRaw'] ?? '');
                if (!($parsed['xraySettingPersistable'] ?? false) || $raw==='' || !hash_equals(hash('sha256',$raw),$revision)) {
                    throw new \RuntimeException("پنل {$id} تغییر کرده یا قابل ذخیره نیست؛ بروزرسانی کنید");
                }
                $baseline ??= $raw;
                if (array_keys($draft) === ['shared_order'] && is_array($draft['shared_order'])) {
                    $next = self::buildSharedOrder($baseline, $raw, $draft['shared_order']);
                } else {
                    if (!self::orderedRulesMatch($baseline,$raw)) throw new \RuntimeException("ترتیب یا محتوای قوانین پنل {$id} متفاوت است");
                    $next=self::buildDraftConfig($raw,$draft);
                }
                $validation=XrayRoutingRules::validateRulesForConfig(
                    XraySettingJson::configArrayForValidation(XraySettingJson::decodeRoot($raw)),
                    XraySettingJson::rulesFromRoot(XraySettingJson::decodeRoot($next)),
                    $parsed['inboundTags'] ?? [],
                    XraySettingJson::rulesFromRoot(XraySettingJson::decodeRoot($raw))
                );
                if ($validation) throw new \RuntimeException("پنل {$id}: ".implode('؛ ',$validation));
                $items[]=['id'=>$id,'name'=>$panel['name'],'client'=>$client,'raw'=>$raw,'next'=>$next,'url'=>$parsed['outboundTestUrl'] ?? null];
            }
            // All panels must have a backup before the first write.
            foreach ($items as &$item) {
                $item['backup']=RoutingBackupService::backupPanelSettings($item['id'],$item['raw'],$config);
            }
            unset($item);
            foreach ($items as $item) {
                $current=RoutingSaveWorkflow::fetchPersistableRaw($item['client']);
                if ($current!==$item['raw']) throw new \RuntimeException("پنل {$item['id']} در حین آماده‌سازی تغییر کرد");
            }
        } catch (\Throwable $e) {
            return ['ok'=>false,'error'=>$e->getMessage(),'results'=>[]];
        }
        $committed=[]; $failure=null; $critical=false;
        foreach ($items as $item) {
            $writeAttempted=false;
            try {
                if (RoutingSaveWorkflow::fetchPersistableRaw($item['client'])!==$item['raw']) {
                    $save=['ok'=>false,'error'=>'تنظیمات بعد از پیش‌بررسی تغییر کرد'];
                } else {
                    $writeAttempted=true;
                    $save=RoutingSaveWorkflow::persistAfterBackup($item['client'],$item['raw'],$item['next'],$item['url'],$item['backup'],$item['id'],$adminId);
                }
            } catch (\Throwable $e) {
                // A thrown write can have an unknown outcome: inspect/restore this panel too.
                try {
                    if (!$writeAttempted) {
                        $save=['ok'=>false,'error'=>$e->getMessage()];
                    } else {
                        $current=RoutingSaveWorkflow::fetchPersistableRaw($item['client']);
                        $unchanged=$current!==null && XraySettingJson::configsStructurallyEqual($item['raw'],$current);
                        $matches=$current!==null && XraySettingJson::configsStructurallyEqual($item['next'],$current);
                        $restore=$matches ? RoutingRollbackCoordinator::restoreOriginalAndVerify($item['client'],$item['raw'],$item['url']) : ['ok'=>false];
                        $healthy=$unchanged && (XrayHealthVerifier::verify($item['client'])['ok'] ?? false);
                        $save=['ok'=>false,'error'=>$e->getMessage(),'rolled_back'=>!empty($restore['ok']),'critical'=>!$healthy && empty($restore['ok'])];
                    }
                } catch (\Throwable $ignored) {
                    $save=['ok'=>false,'error'=>$e->getMessage(),'critical'=>true];
                }
            }
            $results[$item['id']]=['panel_id'=>$item['id'],'panel_name'=>$item['name'],'status'=>($save['ok'] ?? false)?'success':(!empty($save['critical'])?'critical':(!empty($save['rolled_back'])?'rolled_back':'failed')),'message'=>$save['msg'] ?? $save['error'] ?? ''];
            if (!($save['ok'] ?? false)) {
                $failure=$item['id'];$critical=!empty($save['critical']);break;
            }
            if ($item['next']!==$item['raw']) $committed[]=$item;
        }
        if ($failure!==null) {
            foreach (array_reverse($committed) as $item) {
                try {
                    // Do not overwrite an unrelated third-party edit during rollback.
                    $current=RoutingSaveWorkflow::fetchPersistableRaw($item['client']);
                    $restored=$current!==null && XraySettingJson::configsStructurallyEqual($item['next'],$current)
                        && (RoutingRollbackCoordinator::restoreOriginalAndVerify($item['client'],$item['raw'],$item['url'])['ok'] ?? false);
                } catch (\Throwable $e) { $restored=false; }
                $critical=$critical || !$restored;
                $results[$item['id']]['status']=$restored?'rolled_back':'critical';
                $results[$item['id']]['message']=$restored?'بازگردانی تأیید شد':'بازگردانی تأیید نشد؛ بک‌آپ را بررسی کنید';
            }
            foreach ($items as $item) if (!isset($results[$item['id']])) $results[$item['id']]=['panel_id'=>$item['id'],'panel_name'=>$item['name'],'status'=>'not_started','message'=>'عملیات شروع نشد'];
            return ['ok'=>false,'error'=>$critical?'هشدار بحرانی: بازگردانی کامل تأیید نشد':'ذخیره گروهی متوقف شد؛ نتایج را بررسی کنید','critical'=>$critical,'results'=>array_values($results)];
        }
        return ['ok'=>true,'msg'=>'قوانین پنل‌های انتخاب‌شده ذخیره شد','results'=>array_values($results)];
    }

    /** Preserve original JSON nodes exactly, including nested empty objects. */
    public static function buildDraftConfig(string $raw, array $draft): string
    {
        $root = XraySettingJson::decodeRoot($raw);
        $original = $root->routing->rules ?? null;
        if (!is_array($original) || !array_is_list($draft) || count($draft)>500) {
            throw new \InvalidArgumentException('ساختار قوانین نامعتبر است');
        }
        $old = XraySettingJson::rulesFromRoot($root);
        if (count($old)!==count($original)) throw new \InvalidArgumentException('ساختار قوانین اصلی نامعتبر است');
        $locked = [];
        foreach ($old as $i=>$rule) {
            if ($i<4 || XrayRoutingRules::isProtectedRoutingRule($rule)) $locked[$i]=true;
        }
        $next=[]; $used=[];
        foreach ($draft as $i=>$entry) {
            if (!is_array($entry)) throw new \InvalidArgumentException('قانون نامعتبر');
            $idx=$entry['index'] ?? null;
            if (is_int($idx) && isset($original[$idx]) && !isset($used[$idx]) && !isset($entry['json'])) {
                if ((isset($locked[$i]) || isset($locked[$idx])) && $i!==$idx) throw new \InvalidArgumentException('قانون ثابت قابل جابه‌جایی نیست');
                $used[$idx]=true; $next[]=$original[$idx]; continue;
            }
            if (isset($locked[$i]) || !is_string($entry['json'] ?? null) || strlen($entry['json'])>65536) {
                throw new \InvalidArgumentException('قانون ثابت یا ساختار نامعتبر');
            }
            $node=json_decode($entry['json'],false,512,JSON_THROW_ON_ERROR);
            if (!$node instanceof \stdClass) throw new \InvalidArgumentException('قانون باید JSON object باشد');
            $arr=json_decode($entry['json'],true,512,JSON_THROW_ON_ERROR);
            if (($arr['type'] ?? '') !== 'field' || XrayRoutingRules::isProtectedRoutingRule($arr)) throw new \InvalidArgumentException('نوع قانون یا مقصد محافظت‌شده نامعتبر');
            $ob=$arr['outboundTag'] ?? ''; $bal=$arr['balancerTag'] ?? '';
            if (!is_string($ob) || !is_string($bal) || (($ob==='')===($bal===''))) throw new \InvalidArgumentException('دقیقاً یک مقصد انتخاب کنید');
            $next[]=$node;
        }
        foreach ($locked as $i=>$_) if (($draft[$i]['index'] ?? null)!==$i || isset($draft[$i]['json'])) throw new \InvalidArgumentException('قوانین ثابت باید محفوظ بمانند');
        if ($next===$original) return $raw;
        $root->routing->rules=$next;
        return json_encode($root,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $panel
     */
    public static function clientForPanel(array $panel, Encryption $encryption, int $timeoutSeconds = 45): XuiClient
    {
        return new XuiClient(
            (string) $panel['base_url'],
            $encryption->decrypt((string) $panel['api_token_encrypted']),
            $timeoutSeconds,
        );
    }

    /**
     * @param list<array<string, mixed>> $before
     * @param list<array<string, mixed>> $after
     */
    private static function rulesListUnchanged(array $before, array $after): bool
    {
        if (count($before) !== count($after)) {
            return false;
        }
        foreach ($before as $i => $rule) {
            if (!is_array($rule) || !isset($after[$i]) || !is_array($after[$i])) {
                return false;
            }
            if (XrayRoutingRules::fingerprint($rule) !== XrayRoutingRules::fingerprint($after[$i])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $apiData
     * @return array{
     *   config: array<string, mixed>,
     *   rules: list<array<string, mixed>>,
     *   xraySettingRaw: string,
     *   xraySettingPersistable: bool,
     *   inboundTags: list<string>,
     *   outboundTestUrl: ?string,
     *   error: ?string
     * }
     */
    public static function parseXrayResponse(array $apiData): array
    {
        return XrayTemplateParser::parseFromDecodedArray($apiData);
    }

    /**
     * @param array<string, mixed> $fetchResult
     * @return array{
     *   config: array<string, mixed>,
     *   rules: list<array<string, mixed>>,
     *   xraySettingRaw: string,
     *   xraySettingPersistable: bool,
     *   inboundTags: list<string>,
     *   outboundTestUrl: ?string,
     *   error: ?string
     * }
     */
    private static function parseXrayFetch(array $fetchResult): array
    {
        return XrayTemplateParser::parseFromFetchPayload(
            is_array($fetchResult['data'] ?? null) ? $fetchResult['data'] : [],
            isset($fetchResult['data_object']) && $fetchResult['data_object'] instanceof \stdClass
                ? $fetchResult['data_object']
                : null,
        );
    }
}

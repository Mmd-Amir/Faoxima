<?php

namespace Faoxima\Cron\Monitoring;

use Faoxima\Core\Cron\Schedules;
use Faoxima\Core\Database\Db;
use Faoxima\Cron\Runtime\CronRuntime;
use Faoxima\Services\Panels\PanelHttp;
use Faoxima\Telegram\Support\Texts;
use PDO;
use Throwable;

final class Uptime
{
    public static function rx_uptime_run_panels(array $admin_ids): array
    {
        $pdo = Db::runtimeReady() ? Db::getDatabaseConnection() : null;
        if (!($pdo instanceof PDO)) {
            return ['status' => 'deferred', 'reason' => 'db_unavailable'];
        }
        if (!PanelHealthStore::ensureTable($pdo)) {
            return ['status' => 'deferred', 'reason' => 'health_table_unavailable'];
        }

        $timeout = max(1, (int) PanelHttp::faoxima_panel_timeout_info()['timeout']);
        $schedules = Schedules::loadCronSchedules();
        $interval = Schedules::rx_cron_schedule_interval_seconds($schedules['uptime_panel'] ?? ['unit' => 'minute', 'value' => 15]);
        $dueAfter = max(0, $interval - 90);
        $budget = max(30, min(280, $timeout * 3 + 15));
        CronRuntime::rx_cron_deadline($budget);
        if (function_exists('set_time_limit')) {
            @set_time_limit($budget + 30);
        }

        if (method_exists(\Faoxima\Core\Database\SelectCache::class, 'clearSelectCache')) {
            \Faoxima\Core\Database\SelectCache::clearSelectCache('marzban_panel');
        }
        PanelHealthStore::purgeDeleted($pdo);
        $panels = PanelHealthStore::registeredPanels($pdo);
        $states = PanelHealthStore::loadStates($pdo);
        $now = time();
        $queue = [];
        foreach ($panels as $panelId => $panel) {
            $hash = PanelHealthStore::configHash($panel);
            $state = $states[$panelId] ?? null;
            $changed = $state === null || (string) $state['config_hash'] !== $hash;
            $checkedAt = $state === null ? 0 : (int) $state['checked_at'];
            if (!$changed && $now - $checkedAt < $dueAfter) {
                continue;
            }
            $queue[] = ['panel' => $panel, 'hash' => $hash, 'state' => $state, 'priority' => $changed ? 0 : 1, 'checked_at' => $checkedAt];
        }
        usort($queue, static function ($a, $b) {
            return [$a['priority'], $a['checked_at']] <=> [$b['priority'], $b['checked_at']];
        });

        foreach ($queue as $item) {
            if (CronRuntime::rx_cron_time_up() || CronRuntime::rx_cron_deadline() - microtime(true) < $timeout + 2) {
                return ['status' => 'deferred', 'reason' => 'time_budget'];
            }
            try {
                self::rx_uptime_check_panel($pdo, $item, $timeout, $admin_ids);
            } catch (Throwable $e) {
                error_log('[panel_health] check failed: ' . get_class($e));
            }
        }
        return ['status' => 'complete', 'reason' => ''];
    }

    private static function rx_uptime_check_panel(PDO $pdo, array $item, int $timeout, array $admin_ids): void
    {
        $panel = $item['panel'];
        $state = $item['state'];
        $hash = $item['hash'];
        $startedAt = time();
        $verify = PanelHealthStore::needsCredentialCheck($state, $hash, $startedAt);
        $result = PanelHealthCheck::run($panel, $timeout, $verify);

        $legacyNotified = '';
        if ($state === null && (string) ($panel['type'] ?? '') === 'x-ui_single') {
            $legacy = json_decode((string) ($panel['xui_monitor_state'] ?? ''), true);
            if (is_array($legacy) && ($legacy['token'] ?? '') === 'failed') {
                $legacyNotified = PanelHealthCheck::AUTH;
            }
        }

        $saved = PanelHealthStore::record($pdo, $panel, $hash, $result, $startedAt, time(), $timeout, $legacyNotified);
        if (empty($saved['applied'])) {
            return;
        }
        if (($result['status'] ?? '') === 'ok' && isset($result['xray']) && is_string($result['xray'])) {
            self::rx_uptime_xui_monitor($panel, $admin_ids, $result['xray']);
        }
        if (($saved['event'] ?? null) === 'alert') {
            self::rx_uptime_notify('dyn_uptime_panel_failure_tpl', self::rx_uptime_failure_default(), [
                'panel_name' => self::rx_uptime_html($saved['panel_name'] ?? ''),
                'category' => self::rx_uptime_html(PanelHealthCheck::categoryLabel((string) ($saved['category'] ?? ''))),
                'summary' => self::rx_uptime_html($saved['detail'] ?? ''),
            ]);
        } elseif (($saved['event'] ?? null) === 'recovery') {
            self::rx_uptime_notify('dyn_uptime_panel_recovered_tpl', self::rx_uptime_recovery_default(), [
                'panel_name' => self::rx_uptime_html($saved['panel_name'] ?? ''),
                'previous_category' => self::rx_uptime_html(PanelHealthCheck::categoryLabel((string) ($saved['previous_notified'] ?? ''))),
            ]);
        }
    }

    private static function rx_uptime_html($text): string
    {
        return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function rx_uptime_failure_default(): string
    {
        return "🚨 <b>خطا در سلامت پنل</b>\n\n🖥 پنل: <code>{panel_name}</code>\n⚠️ نوع خطا: <b>{category}</b>\n📝 خلاصه: {summary}\n\nتا زمان رفع مشکل یا تغییر نوع خطا، این هشدار دوباره ارسال نمی‌شود.";
    }

    private static function rx_uptime_recovery_default(): string
    {
        return "✅ <b>پنل دوباره سالم شد</b>\n\n🖥 پنل: <code>{panel_name}</code>\nخطای قبلی: {previous_category}";
    }

    private static function rx_uptime_notify(string $templateKey, string $default, array $vars): void
    {
        try {
            $setting = Db::select('setting', '*');
            $topic = Db::select('topicid', 'idreport', 'report', 'errorreport', 'select');
            $chatId = trim((string) ($setting['Channel_Report'] ?? ''));
            $threadId = trim((string) ($topic['idreport'] ?? ''));
            if (!preg_match('/^-[1-9]\d*$/', $chatId) || !ctype_digit($threadId) || (int) $threadId <= 1) {
                error_log('[panel_health] notify skipped: error report topic not configured');
                return;
            }
            $response = telegram('sendmessage', [
                'chat_id' => $chatId,
                'message_thread_id' => (int) $threadId,
                'text' => Texts::faoxima_render_text(Texts::faoxima_textbot_get($templateKey, $default), $vars),
                'parse_mode' => 'html',
            ]);
            if (empty($response['ok'])) {
                error_log('[panel_health] notify failed: ' . (int) ($response['error_code'] ?? 0));
            }
        } catch (Throwable $e) {
            error_log('[panel_health] notify failed: ' . get_class($e));
        }
    }

    public static function rx_uptime_xui_monitor($location, $admin_ids, $xrayState = null)
    {
        if (!is_string($xrayState) || $xrayState === '') {
            return;
        }
        $prevState = json_decode($location['xui_monitor_state'] ?? '', true);
        if (!is_array($prevState)) {
            $prevState = array('xray' => null, 'token' => 'ok', 'consec_fail' => 0);
        }
        $newState = $prevState;
        $panelName = htmlspecialchars((string)($location['name_panel'] ?? ''), ENT_QUOTES, 'UTF-8');

        if ($xrayState !== ($prevState['xray'] ?? null)) {
            if ($xrayState === 'stopped') {
                foreach ($admin_ids as $admin) {
                    sendmessage($admin, Texts::faoxima_render_text(Texts::faoxima_textbot_get('dyn_uptime_xray_stopped_tpl', '🚨 Xray روی پنل «{panel_name}» متوقف شده است؛ کاربران این پنل قطع هستند.'), ['panel_name' => $panelName]), null, 'html');
                }
            } elseif (($prevState['xray'] ?? null) === 'stopped') {
                foreach ($admin_ids as $admin) {
                    sendmessage($admin, Texts::faoxima_render_text(Texts::faoxima_textbot_get('dyn_uptime_xray_restored_tpl', '✅ Xray روی پنل «{panel_name}» دوباره فعال شد.'), ['panel_name' => $panelName]), null, 'html');
                }
            }
        }
        $newState['xray'] = $xrayState;
        $newState['token'] = 'ok';
        $newState['consec_fail'] = 0;

        if ($newState != $prevState) {
            Db::update("marzban_panel", "xui_monitor_state", json_encode($newState), "id", $location['id']);
        }
    }
}

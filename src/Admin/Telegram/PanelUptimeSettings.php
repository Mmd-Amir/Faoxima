<?php

namespace Faoxima\Admin\Telegram;

use Faoxima\Core\Cron\Eligibility;
use Faoxima\Core\Cron\Schedules;
use Faoxima\Core\Database\Db;
use Faoxima\Cron\Monitoring\PanelHealthCheck;
use Faoxima\Cron\Monitoring\PanelHealthStore;
use Faoxima\Services\Panels\PanelHttp;
use PDO;
use Throwable;

final class PanelUptimeSettings
{
    private const MAX_PANEL_BUTTONS = 90;

    public static function renderList($from_id, $message_id, $callback_query_id = null): void
    {
        [$text, $rows] = self::buildList();
        self::deliver($from_id, $message_id, $text, $rows, $callback_query_id);
    }

    public static function renderPanel($from_id, $message_id, int $panelId, $callback_query_id = null): void
    {
        $pdo = self::pdo();
        $panels = $pdo !== null ? PanelHealthStore::registeredPanels($pdo) : [];
        if (!isset($panels[$panelId])) {
            self::answer($callback_query_id, 'این پنل دیگر وجود ندارد؛ فهرست به‌روز شد.', true);
            self::renderList($from_id, $message_id, null);
            return;
        }
        PanelHealthStore::ensureTable($pdo);
        [$text, $rows] = self::buildPanel($panels[$panelId], PanelHealthStore::loadState($pdo, $panelId), self::monitoringEnabled());
        self::deliver($from_id, $message_id, $text, $rows, $callback_query_id);
    }

    public static function buildList(): array
    {
        $pdo = self::pdo();
        $enabled = self::monitoringEnabled();
        $panels = [];
        $states = [];
        if ($pdo !== null) {
            try {
                $panels = PanelHealthStore::registeredPanels($pdo);
                if (PanelHealthStore::ensureTable($pdo)) {
                    $states = PanelHealthStore::loadStates($pdo);
                }
            } catch (Throwable $e) {
                error_log('[panel_health] settings list: ' . get_class($e));
            }
        }
        $counts = ['ok' => 0, 'failed' => 0, 'pending' => 0, 'none' => 0];
        $rows = [];
        $shown = 0;
        foreach ($panels as $panelId => $panel) {
            [$emoji, , $bucket] = self::statusOf($panel, $states[$panelId] ?? null);
            $counts[$bucket]++;
            if ($shown < self::MAX_PANEL_BUTTONS) {
                $rows[] = [['text' => $emoji . ' ' . (string) $panel['name_panel'], 'callback_data' => 'upanel_v-' . $panelId]];
                $shown++;
            }
        }

        $text = "🎛 <b>تنظیمات آپتایم پنل</b>\n\n"
            . '▫️ پایش خودکار: <b>' . ($enabled ? 'روشن' : 'خاموش') . "</b>\n"
            . '▫️ بازهٔ بررسی: <b>' . self::htmlEscape(self::intervalLabel()) . "</b>\n"
            . '▫️ مهلت پاسخ پنل: <b>' . (int) PanelHttp::faoxima_panel_timeout_info()['timeout'] . " ثانیه</b> (همان «تایم پنل»)\n\n";
        if (empty($panels)) {
            $text .= 'هنوز پنلی ثبت نشده است.';
        } else {
            $text .= '✅ سالم: ' . $counts['ok'] . '   🚨 دارای خطا: ' . $counts['failed'] . '   ⏳ بررسی‌نشده: ' . $counts['pending'] . '   ➖ بدون API: ' . $counts['none'] . "\n\n"
                . 'برای دیدن جزئیات، یک پنل را انتخاب کنید.';
            if (count($panels) > self::MAX_PANEL_BUTTONS) {
                $text .= "\n⚠️ فقط " . self::MAX_PANEL_BUTTONS . ' پنل اول نمایش داده شد.';
            }
        }
        if (!$enabled) {
            $text .= "\n\nℹ️ پایش خودکار خاموش است؛ نتیجه‌های نمایش‌داده‌شده مربوط به آخرین بررسی قبلی است.";
        }
        $rows[] = [['text' => '🔄 به‌روزرسانی', 'callback_data' => 'upanel_settings']];
        $rows[] = [['text' => '🔙 کرون‌ها و زمان‌بندی', 'callback_data' => 'featcat_crons']];
        return [$text, $rows];
    }

    public static function buildPanel(array $panel, ?array $state, bool $enabled): array
    {
        [$emoji, $label] = self::statusOf($panel, $state);
        $type = (string) ($panel['type'] ?? '');
        $checked = $state !== null && (int) $state['checked_at'] > 0;
        $text = '🖥 <b>' . self::htmlEscape($panel['name_panel']) . "</b>\n\n"
            . '▫️ نوع پنل: <b>' . self::htmlEscape(PanelHealthCheck::typeLabel($type)) . "</b>\n"
            . '▫️ وضعیت: ' . $emoji . ' <b>' . self::htmlEscape($label) . "</b>\n";
        if ($type === 'Manualsale') {
            $text .= "▫️ این پنل API راه‌دور ندارد و در هشدارهای آپتایم نادیده گرفته می‌شود.\n";
        } elseif (!in_array($type, PanelHealthCheck::remoteTypes(), true)) {
            $text .= "▫️ بررسی خودکار برای این نوع پنل پشتیبانی نمی‌شود.\n";
        } elseif (!$checked) {
            $text .= "▫️ آخرین بررسی: <b>هنوز بررسی نشده</b>\n";
        } else {
            $text .= '▫️ آخرین بررسی: <b>' . self::formatTime((int) $state['checked_at']) . "</b>\n";
            $text .= '▫️ آخرین موفقیت: <b>' . ((int) $state['last_ok_at'] > 0 ? self::formatTime((int) $state['last_ok_at']) : 'ثبت نشده') . "</b>\n";
            if ((string) $state['status'] === 'failed' && (int) $state['failure_since'] > 0) {
                $text .= '▫️ شروع خطای فعلی: <b>' . self::formatTime((int) $state['failure_since']) . "</b>\n";
            }
            $text .= '▫️ مدت بررسی: <b>' . (int) $state['duration_ms'] . " میلی‌ثانیه</b>\n";
            if ((string) $state['status'] === 'failed' && trim((string) $state['detail']) !== '') {
                $text .= '▫️ دلیل: ' . self::htmlEscape($state['detail']) . "\n";
            } elseif ((string) $state['status'] === 'ok' && trim((string) $state['detail']) !== '') {
                $text .= '▫️ بررسی انجام‌شده: ' . self::htmlEscape($state['detail']) . "\n";
            }
            if (!hash_equals((string) $state['config_hash'], PanelHealthStore::configHash($panel))) {
                $text .= "\nℹ️ پیکربندی پنل پس از آخرین بررسی تغییر کرده؛ نتیجهٔ جدید در بررسی بعدی ثبت می‌شود.";
            }
        }
        if (!$enabled && $checked) {
            $text .= "\n\nℹ️ پایش خودکار خاموش است؛ این نتیجه مربوط به آخرین بررسی قبلی است.";
        }
        $rows = [
            [['text' => '🔄 به‌روزرسانی', 'callback_data' => 'upanel_v-' . (int) $panel['id']]],
            [['text' => '🔙 فهرست پنل‌ها', 'callback_data' => 'upanel_settings']],
        ];
        return [$text, $rows];
    }

    private static function statusOf(array $panel, ?array $state): array
    {
        $type = (string) ($panel['type'] ?? '');
        if ($type === 'Manualsale') {
            return ['➖', 'بدون API راه‌دور', 'none'];
        }
        if (!in_array($type, PanelHealthCheck::remoteTypes(), true)) {
            return ['❔', PanelHealthCheck::categoryLabel(PanelHealthCheck::UNSUPPORTED), 'none'];
        }
        if ($state === null || (int) $state['checked_at'] === 0) {
            return ['⏳', 'هنوز بررسی نشده', 'pending'];
        }
        $status = (string) $state['status'];
        if ($status === 'ok') {
            return ['✅', PanelHealthCheck::categoryLabel(PanelHealthCheck::HEALTHY), 'ok'];
        }
        if ($status === 'failed') {
            return ['🚨', PanelHealthCheck::categoryLabel((string) $state['category']), 'failed'];
        }
        return ['➖', PanelHealthCheck::categoryLabel((string) $state['category']), 'none'];
    }

    private static function monitoringEnabled(): bool
    {
        $setting = Db::runtimeReady() ? Db::select('setting', '*') : null;
        $status = is_array($setting) ? json_decode((string) ($setting['cron_status'] ?? ''), true) : null;
        return is_array($status) && !empty($status['uptime_panel']);
    }

    private static function intervalLabel(): string
    {
        $definitions = Schedules::getCronJobDefinitions();
        $default = $definitions['uptime_panel']['default'] ?? ['unit' => 'minute', 'value' => 15];
        $schedules = Schedules::loadCronSchedules();
        return Schedules::describeCronSchedule(Eligibility::configuredSchedule('uptime_panel', $schedules['uptime_panel'] ?? $default, $default));
    }

    private static function formatTime(int $timestamp): string
    {
        try {
            return (new \DateTime('@' . $timestamp))->setTimezone(new \DateTimeZone('Asia/Tehran'))->format('Y/m/d H:i:s');
        } catch (Throwable $e) {
            return (string) $timestamp;
        }
    }

    private static function htmlEscape($text): string
    {
        return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function pdo(): ?PDO
    {
        $pdo = Db::runtimeReady() ? Db::getDatabaseConnection() : null;
        return $pdo instanceof PDO ? $pdo : null;
    }

    private static function deliver($from_id, $message_id, string $text, array $rows, $callback_query_id): void
    {
        $keyboard = json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE);
        if ((int) $message_id > 0) {
            Editmessagetext($from_id, $message_id, $text, $keyboard);
        } else {
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $text, $keyboard, 'HTML');
        }
        self::answer($callback_query_id, '', false);
    }

    private static function answer($callback_query_id, string $text, bool $alert): void
    {
        if (empty($callback_query_id)) {
            return;
        }
        $payload = ['callback_query_id' => $callback_query_id, 'cache_time' => 1];
        if ($text !== '') {
            $payload['text'] = $text;
            $payload['show_alert'] = $alert;
        }
        telegram('answerCallbackQuery', $payload);
    }
}

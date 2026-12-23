<?php

namespace Faoxima\Core\Cron;

use Faoxima\Orders\Pricing\ExchangePricing;
use Faoxima\Payments\GatewayOrder;
use Faoxima\Services\Delivery\AutoFileQueue;
use Faoxima\Services\Renewal\Plans;
use Faoxima\Services\Renewal\ReservationStore;
use PDO;
use Throwable;

final class Eligibility
{
    private const GATEWAY_JOBS = [
        'plisio' => ['plisio', 'روشن بودن درگاه Plisio در بخش مالی'],
        'cryptocheck' => ['digitaltron', 'روشن بودن پرداخت ارزی آفلاین در بخش مالی'],
        'nowpaymentcheck' => ['nowpayment', 'روشن بودن درگاه NowPayments در بخش مالی'],
        'blupalcheck' => ['blupal', 'روشن بودن درگاه بلوپال در بخش مالی'],
        'resideshcheck' => ['residesh', 'روشن بودن درگاه رسیدش در بخش مالی'],
        'atlaspaycheck' => ['atlaspay', 'روشن بودن درگاه اطلس‌پی در بخش مالی'],
        'tronadocheck' => ['iranpay2', 'روشن بودن درگاه ترونادو در بخش مالی'],
        'tonpaycheck' => ['tonpay', 'روشن بودن درگاه تون‌پی در بخش مالی'],
        'rialitcheck' => ['rialit', 'روشن بودن درگاه ریالیت در بخش مالی'],
        'tetraminatorcheck' => ['tetraminator', 'روشن بودن درگاه تترامیناتور در بخش مالی'],
        'blufoxsync' => ['blufox', 'روشن بودن درگاه بلو فاکس'],
    ];

    private const PANEL_TYPE_JOBS = [
        'remnawave_usage' => [['remnawave'], 'ثبت حداقل یک پنل رمن‌ویو'],
        'ip_block_notify' => [['x-ui_single', 'rebecca'], 'ثبت حداقل یک پنل ثنایی (3x-ui) یا ربکا'],
        'xui_inbound_sync' => [['x-ui_single'], 'ثبت حداقل یک پنل ثنایی (3x-ui)'],
    ];

    private const FEATURE_JOBS = [
        'public_log_drain' => 'روشن بودن «فعال‌سازی گزارش عمومی خرید» در بخش کانال اعتماد پنل وب',
        'auto_file_delivery' => 'روشن بودن ارسال خودکار فایل در حداقل یک پنل پشتیبانی‌شده',
        'queued_renewal' => 'وجود حداقل یک پنل با روش تمدید «رزرو اشتراک» یا رزرو در جریانِ حل‌نشده یا خرید کیف پولِ در انتظار بازیابی',
        'uptime_panel' => 'روشن بودن «آپتایم پنل» در بخش کرون‌ها و زمان‌بندی',
        'fx_rate_sync' => 'روشن بودن «قیمت‌گذاری دلاری» در حداقل یک پنل',
        'customgatewaycheck' => 'فعال بودن حداقل یک درگاه سفارشی API یا وجود پرداخت باز آن',
        'dornapalcheck' => 'فعال بودن درناپال یا وجود پرداخت درناپال در پنجرهٔ بازیابی',
    ];

    private const FIXED_SCHEDULES = [
        'statusday' => [['unit' => 'day', 'value' => 1], 'همیشه فعال؛ روزی یک‌بار در ساعت اجرای تنظیم‌شده'],
        'pin_expire' => [['unit' => 'minute', 'value' => 5], 'همیشه فعال؛ هر 5 دقیقه'],
        'notification_expire' => [['unit' => 'minute', 'value' => 5], 'همیشه فعال؛ هر 5 دقیقه'],
        'fulfillment_recovery' => [['unit' => 'minute', 'value' => 1], 'همیشه فعال؛ هر 1 دقیقه'],
    ];

    public static function isManaged(string $jobKey): bool
    {
        return isset(self::GATEWAY_JOBS[$jobKey])
            || isset(self::PANEL_TYPE_JOBS[$jobKey])
            || isset(self::FEATURE_JOBS[$jobKey])
            || isset(self::FIXED_SCHEDULES[$jobKey]);
    }

    public static function fixedSchedule(string $jobKey): ?array
    {
        return self::FIXED_SCHEDULES[$jobKey][0] ?? null;
    }

    public static function dependency(string $jobKey): string
    {
        return (string) (self::GATEWAY_JOBS[$jobKey][1]
            ?? self::PANEL_TYPE_JOBS[$jobKey][1]
            ?? self::FEATURE_JOBS[$jobKey]
            ?? self::FIXED_SCHEDULES[$jobKey][1]
            ?? '');
    }

    public static function acceptsSchedule(string $jobKey, array $config): bool
    {
        if (isset(self::FIXED_SCHEDULES[$jobKey])) {
            return false;
        }
        return !(self::isManaged($jobKey) && strtolower((string) ($config['unit'] ?? '')) === 'disabled');
    }

    public static function configuredSchedule(string $jobKey, array $schedule, array $default): array
    {
        $fixed = self::fixedSchedule($jobKey);
        if ($fixed !== null) {
            return $fixed;
        }
        if (self::isManaged($jobKey) && strtolower((string) ($schedule['unit'] ?? 'minute')) === 'disabled') {
            return $default;
        }
        return $schedule;
    }

    public static function effectiveSchedules(array $schedules, array $eligibility): array
    {
        foreach (Schedules::getCronJobDefinitions() as $key => $definition) {
            $key = (string) $key;
            $default = $definition['default'] ?? ['unit' => 'minute', 'value' => 1];
            $schedule = self::configuredSchedule($key, $schedules[$key] ?? $default, $default);
            if (($eligibility[$key] ?? null) === false) {
                $schedule = ['unit' => 'disabled', 'value' => 1];
            }
            $schedules[$key] = $schedule;
        }
        return $schedules;
    }

    public static function evaluatePanelJob(string $jobKey, PDO $pdo): ?bool
    {
        return self::panelJobEligibility($jobKey, self::panelRows($pdo));
    }

    public static function evaluate(?PDO $pdo = null): array
    {
        $pdo = $pdo instanceof PDO ? $pdo : (\Faoxima\Core\Database\Db::runtimeReady() ? \Faoxima\Core\Database\Db::getDatabaseConnection() : null);
        $result = [];
        foreach (array_keys(self::FIXED_SCHEDULES) as $jobKey) {
            $result[$jobKey] = true;
        }
        $jobs = array_merge(array_keys(self::GATEWAY_JOBS), array_keys(self::PANEL_TYPE_JOBS), array_keys(self::FEATURE_JOBS));
        if (!($pdo instanceof PDO)) {
            foreach ($jobs as $jobKey) {
                $result[$jobKey] = null;
            }
            return $result;
        }

        $paySettings = self::gatewaySettings($pdo);
        foreach (self::GATEWAY_JOBS as $jobKey => $rule) {
            $result[$jobKey] = $paySettings === null ? null : GatewayOrder::isEnabled($rule[0], $paySettings);
        }

        $panels = self::panelRows($pdo);
        foreach (array_keys(self::PANEL_TYPE_JOBS) as $jobKey) {
            $result[$jobKey] = self::panelJobEligibility($jobKey, $panels);
        }

        $result['public_log_drain'] = self::publicReportsEnabled($pdo);
        $result['auto_file_delivery'] = AutoFileQueue::hasEnabledPanel($pdo);
        $result['queued_renewal'] = self::reservationsEligible($pdo, $panels);
        $result['uptime_panel'] = self::cronSwitchEnabled($pdo, 'uptime_panel');
        $result['fx_rate_sync'] = ExchangePricing::fxEnabledPanelConfigs($pdo) !== [];
        $result['customgatewaycheck'] = \Faoxima\Payments\Gateways\CustomGateway\Store::cronEligible($pdo);
        $result['dornapalcheck'] = \Faoxima\Payments\Gateways\Dornapal\Client::canVerify()
            && (\Faoxima\Payments\Gateways\Dornapal\Client::isReady() || Schedules::rx_cron_job_work_available('dornapalcheck', $pdo, false) !== false);
        return $result;
    }

    private static function cronSwitchEnabled(PDO $pdo, string $key): ?bool
    {
        try {
            $stmt = $pdo->query('SELECT cron_status FROM setting LIMIT 1');
            if ($stmt === false) {
                return null;
            }
            $raw = $stmt->fetchColumn();
            if ($raw === false) {
                return null;
            }
            $decoded = json_decode((string) $raw, true);
            return is_array($decoded) && !empty($decoded[$key]);
        } catch (Throwable $e) {
            return null;
        }
    }

    private static function gatewaySettings(PDO $pdo): ?array
    {
        $names = [];
        foreach (self::GATEWAY_JOBS as $rule) {
            $names[] = GatewayOrder::statusSettingName($rule[0]);
        }
        $names = array_values(array_unique($names));
        try {
            $stmt = $pdo->prepare('SELECT NamePay, ValuePay FROM PaySetting WHERE NamePay IN (' . implode(',', array_fill(0, count($names), '?')) . ')');
            $stmt->execute($names);
            $settings = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $settings[(string) $row['NamePay']] = (string) $row['ValuePay'];
            }
            return $settings;
        } catch (Throwable $e) {
            return null;
        }
    }

    private static function panelRows(PDO $pdo): ?array
    {
        try {
            $stmt = $pdo->query('SELECT DISTINCT type, Methodextend FROM marzban_panel');
            if ($stmt === false) {
                return null;
            }
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return null;
        }
    }

    private static function panelJobEligibility(string $jobKey, ?array $panels): ?bool
    {
        $types = self::PANEL_TYPE_JOBS[$jobKey][0] ?? null;
        if ($panels === null || $types === null) {
            return null;
        }
        foreach ($panels as $panel) {
            if (in_array(trim((string) ($panel['type'] ?? '')), $types, true)) {
                return true;
            }
        }
        return false;
    }

    private static function publicReportsEnabled(PDO $pdo): ?bool
    {
        try {
            $stmt = $pdo->query('SELECT PublicLog_Status FROM setting LIMIT 1');
            if ($stmt === false) {
                return null;
            }
            $value = $stmt->fetchColumn();
            return $value !== false && (string) $value === '1';
        } catch (Throwable $e) {
            return null;
        }
    }

    private static function reservationsEligible(PDO $pdo, ?array $panels): ?bool
    {
        if ($panels !== null) {
            foreach ($panels as $panel) {
                $mode = Plans::renewalMode($panel['Methodextend'] ?? '');
                if (is_array($mode) && !empty($mode['queued'])) {
                    return true;
                }
            }
        }
        $outstanding = Schedules::rx_cron_work_combine([
            static fn() => Schedules::rx_cron_work_probe(
                $pdo,
                'SELECT 1 FROM queued_renewal WHERE status IN (' . ReservationStore::unresolvedSql() . ') LIMIT 1',
                [],
                'queued_renewal'
            ),
            static fn() => Schedules::rx_cron_job_work_available('queued_renewal', $pdo),
        ]);
        if ($outstanding === true) {
            return true;
        }
        return ($panels === null || $outstanding === null) ? null : false;
    }
}

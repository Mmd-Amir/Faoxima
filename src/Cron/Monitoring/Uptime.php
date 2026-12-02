<?php

namespace Faoxima\Cron\Monitoring;

final class Uptime
{
    public static function rx_uptime_xui_monitor($location, $admin_ids)
    {
        $prevState = json_decode($location['xui_monitor_state'] ?? '', true);
        if (!is_array($prevState)) {
            $prevState = array('xray' => null, 'token' => 'ok', 'consec_fail' => 0);
        }
        $resp = \Faoxima\Services\Panels\Drivers\XuiSingle::xui_api_token_request($location, 'GET', '/panel/api/server/status', null, 6, 'uptime_monitor');
        $httpStatus = intval($resp['status'] ?? 0);
        $newState = $prevState;
        $panelName = htmlspecialchars((string)($location['name_panel'] ?? ''), ENT_QUOTES, 'UTF-8');

        if ($httpStatus === 401 || $httpStatus === 403) {
            $newState['consec_fail'] = intval($prevState['consec_fail'] ?? 0) + 1;
            if ($newState['consec_fail'] >= 2 && ($prevState['token'] ?? 'ok') !== 'failed') {
                foreach ($admin_ids as $admin) {
                    sendmessage($admin, \Faoxima\Telegram\Support\Texts::faoxima_render_text(\Faoxima\Telegram\Support\Texts::faoxima_textbot_get('dyn_uptime_api_access_error_tpl', "⚠️ خطای دسترسی API\n\nتوکن API پنل «{panel_name}» معتبر نیست یا دسترسی آن غیرفعال شده است.\nلطفاً اطلاعات اتصال پنل را بررسی و توکن جدید ثبت کنید."), ['panel_name' => $panelName]), null, 'html');
                }
                $newState['token'] = 'failed';
            }
        } elseif (!empty($resp['error']) || $httpStatus < 200 || $httpStatus >= 300) {
            $newState['consec_fail'] = intval($prevState['consec_fail'] ?? 0) + 1;
        } else {
            $newState['consec_fail'] = 0;
            if (($prevState['token'] ?? 'ok') === 'failed') {
                foreach ($admin_ids as $admin) {
                    sendmessage($admin, \Faoxima\Telegram\Support\Texts::faoxima_render_text(\Faoxima\Telegram\Support\Texts::faoxima_textbot_get('dyn_uptime_api_access_restored_tpl', '✅ دسترسی API پنل «{panel_name}» دوباره برقرار شد.'), ['panel_name' => $panelName]), null, 'html');
                }
            }
            $newState['token'] = 'ok';
            $decoded = json_decode($resp['body'] ?? '', true);
            $xrayState = is_array($decoded) ? ($decoded['obj']['xray']['state'] ?? null) : null;
            if ($xrayState !== null && $xrayState !== ($prevState['xray'] ?? null)) {
                if ($xrayState === 'stopped') {
                    foreach ($admin_ids as $admin) {
                        sendmessage($admin, \Faoxima\Telegram\Support\Texts::faoxima_render_text(\Faoxima\Telegram\Support\Texts::faoxima_textbot_get('dyn_uptime_xray_stopped_tpl', '🚨 Xray روی پنل «{panel_name}» متوقف شده است؛ کاربران این پنل قطع هستند.'), ['panel_name' => $panelName]), null, 'html');
                    }
                } elseif (($prevState['xray'] ?? null) === 'stopped') {
                    foreach ($admin_ids as $admin) {
                        sendmessage($admin, \Faoxima\Telegram\Support\Texts::faoxima_render_text(\Faoxima\Telegram\Support\Texts::faoxima_textbot_get('dyn_uptime_xray_restored_tpl', '✅ Xray روی پنل «{panel_name}» دوباره فعال شد.'), ['panel_name' => $panelName]), null, 'html');
                    }
                }
            }
            $newState['xray'] = $xrayState;
        }

        if ($newState != $prevState) {
            \Faoxima\Core\Database\Db::update("marzban_panel", "xui_monitor_state", json_encode($newState), "code_panel", $location['code_panel']);
        }
    }
}

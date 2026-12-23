<?php

namespace Faoxima\Admin\Web\Pages;

use Faoxima\Admin\Web\Support\GatewayOrdering;
use Faoxima\Payments\GatewayOrder;

/**
 * Handler stage. Inherited by value: $MENUS, $adminWebPage, $catalogSamples, $layoutGroup, $mkBtn, $mkCfgHead, $mkIndividual, $payValue, $serviceSampleActions, $textbotMap.
 * Inherited or exported by reference: $SCREENS, $addScreen, $label, $note, $role, $subRows.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class ServiceKeyboardScreenRegistry
{
    public static function handle(
        $MENUS,
        &$SCREENS,
        &$addScreen,
        $adminWebPage,
        $catalogSamples,
        &$label,
        $layoutGroup,
        $mkBtn,
        $mkCfgHead,
        $mkIndividual,
        &$note,
        $payValue,
        &$role,
        $serviceSampleActions,
        &$subRows,
        $textbotMap
    ) {
        if (($adminWebPage ?? null) !== 'service_keyboard.php') {
            return;
        }

        $addScreen = function (string $id, string $title, string $icon, string $desc, array $rows, array $opt = []) use (&$SCREENS): void {
            $SCREENS[$id] = array_merge([
                'id' => $id,
                'title' => $title,
                'icon' => $icon,
                'desc' => $desc,
                'rows' => $rows,
                'note' => '',
                'link' => null,
                'link_label' => '',
                'table' => false,
            ], $opt);
        };

        $svc = function (string $key, array $opt = []) use ($mkIndividual, $MENUS): array {
            return array_merge($mkIndividual(['_rxcolor' => 'service_template:' . $key], $opt['label'] ?? $MENUS['service']['buttons'][$key], 'service', $key), $opt);
        };
        $serviceButtons = [
            'updateinfo' => $svc('updateinfo', ['cond' => 'در منوی سرویس عادی نمایش داده می‌شود.']),
            'linksub' => $svc('linksub', ['cond' => 'در پنل‌هایی که لینک اشتراک فعال دارند.']),
            'config' => $svc('config', ['cond' => 'بسته به نوع پنل و تنظیم نمایش دریافت کانفیگ.']),
            'extend' => $svc('extend'),
            'changelink' => $svc('changelink', ['cond' => 'در پنل‌هایی که تغییر لینک فعال است.']),
            'removeservice' => $svc('removeservice', ['cond' => 'اگر حذف سرویس توسط کاربر مجاز باشد.']),
            'changenameconfig' => $svc('changenameconfig', ['cond' => 'اگر تغییر نام/یادداشت سرویس فعال باشد.']),
            'Extra_volume' => $svc('Extra_volume', ['cond' => 'اگر خرید حجم اضافه برای این پنل فعال باشد.']),
            'Extra_time' => $svc('Extra_time', ['cond' => 'اگر خرید زمان اضافه فعال باشد.']),
            'changestatus' => $svc('changestatus', ['cond' => 'اگر تغییر وضعیت سرویس مجاز باشد.']),
            'transfor' => $svc('transfor', ['cond' => 'برای سرویس تست و پنل رمنـاوِیو نمایش داده نمی‌شود.']),
            'change-location' => $svc('change-location', ['cond' => 'اگر تغییر لوکیشن در پنل فعال باشد.']),
            'ekhtelal' => $svc('ekhtelal', ['cond' => 'اگر ارسال گزارش اختلال فعال باشد.']),
            'remna_usage' => $svc('remna_usage', ['cond' => 'فقط برای پنل‌های رمنـاوِیو.']),
            'remna_picker' => $svc('remna_picker', ['cond' => 'فقط برای پنل‌های رمنـاوِیو با انتخاب سرور فعال.']),
            'backorder' => $svc('backorder'),
        ];
        $serviceRows = [
            $layoutGroup('service', 'نمونهٔ چیدمان مدیریت سرویس', $serviceButtons, [
                ['updateinfo'], ['linksub', 'config'], ['extend', 'changelink'], ['removeservice', 'changenameconfig'],
                ['Extra_volume', 'Extra_time'], ['changestatus', 'transfor'], ['change-location', 'ekhtelal'],
                ['remna_usage', 'remna_picker'], ['backorder'],
            ], ['note' => 'این نمونه، دکمه‌های انواع سرویس را یکجا نشان می‌دهد. چیدمان سفارشی روی دکمه‌های در دسترس هر سرویس اعمال می‌شود. پس از بازگردانی، ربات از ترتیب پیش‌فرض همان نوع سرویس استفاده می‌کند.']),
            ['_label' => 'بازگشت به اطلاعات سرویس — تنها دکمه پیام‌های تحویل کانفیگ و لینک؛ یک جایگاه دارد'],
            [$svc('productcheckdata', ['cond' => 'در پیام‌های تحویل کانفیگ و لینک اشتراک، به‌عنوان تنها دکمه پیام.'])],
            ['_label' => 'نمونه دکمه‌های سایر پیام‌های سرویس — فقط رنگ؛ جای آن‌ها در بخش همان پیام تنظیم می‌شود'],
        ];
        foreach ($serviceSampleActions as $serviceKey => [$serviceLabel, $fallbackMenu, $fallbackKey]) {
            $serviceRows[] = [$mkIndividual(['_rxcolor' => 'service_template:' . $serviceKey], $serviceLabel, $fallbackMenu, $fallbackKey)];
        }
        $addScreen('service', 'مدیریت سرویس', 'gear', 'یک نمونه از دکمه‌های مدیریت سرویس برای همه کاربران.', $serviceRows, [
            'note' => 'رنگ هر دکمه مستقل است و برای همان دکمه در سرویس‌های همه کاربران اعمال می‌شود. این نمونه به آیدی ادمین یا سرویس واقعی وابسته نیست.',
        ]);
        $op = function (string $role, string $label) use ($mkIndividual): array {
            $fallback = in_array($role, ['discount_volume', 'discount_time'], true) ? 'extra_purchase' : 'user_confirms';
            if ($role === 'renewal_product') $fallback = 'product_buy';
            if ($role === 'squad_select') $fallback = 'service_actions';
            if ($role === 'stock_confirm') $fallback = 'nmstock_actions';
            return $mkIndividual(['_rxcolor' => 'service_template:' . $role], $label, 'user_dynamic_lists', $fallback) + ['sample' => true];
        };
        $serviceInfoBack = $mkIndividual(['_rxcolor' => 'service_template:service_manage'], '↩️ بازگشت به اطلاعات سرویس', 'user_dynamic_lists', 'service_actions');
        $serviceOperationRows = [
            $layoutGroup('service_dispute_confirm', 'ارسال گزارش اختلال ← تأیید', [
                'confirm' => $op('confirm_report', '✅ تایید ارسال گزارش اختلال'),
                'back' => $serviceInfoBack,
            ], [['confirm'], ['back']]),
            $layoutGroup('service_location_confirm', 'تغییر لوکیشن ← تأیید', [
                'confirm' => $op('confirm_location', '✅ تایید تغییر لوکیشن'),
                'back' => $serviceInfoBack,
            ], [['confirm'], ['back']]),
            $layoutGroup('service_status_confirm', 'روشن / خاموش کردن اکانت ← تأیید', [
                'confirm' => $op('confirm_status', '✅ تایید تغییر وضعیت'),
                'back' => $serviceInfoBack,
            ], [['confirm'], ['back']], ['note' => 'همین چیدمان برای هر دو حالت خاموش کردن و روشن کردن اکانت استفاده می‌شود.']),
            $layoutGroup('service_link_confirm', 'تغییر لینک ← تأیید', [
                'confirm' => $op('confirm_link', '✅ تایید تغییر لینک'),
                'back' => $serviceInfoBack,
            ], [['confirm'], ['back']]),
            $layoutGroup('extra_volume_confirm', 'خرید حجم اضافه ← فاکتور', [
                'confirm' => $op('confirm_volume', '✅ تایید خرید حجم'),
                'discount' => $op('discount_volume', '🎁 تخفیف خرید حجم') + ['cond' => 'فقط وقتی کد تخفیف واجد شرایط برای خرید حجم وجود داشته باشد.'],
            ], [['confirm'], ['discount']]),
            $layoutGroup('extra_time_confirm', 'خرید زمان اضافه ← فاکتور', [
                'confirm' => $op('confirm_time', '✅ تایید خرید زمان'),
                'discount' => $op('discount_time', '🎁 تخفیف خرید زمان') + ['cond' => 'فقط وقتی کد تخفیف واجد شرایط برای خرید زمان وجود داشته باشد.'],
            ], [['confirm'], ['discount']]),
            ['_label' => 'کیبوردهای تک‌دکمه‌ای (یک جایگاه دارند؛ فقط رنگ)'],
            [$op('confirm_remove', '✅ تایید حذف سرویس'), $op('confirm_transfer', '✅ تایید انتقال سرویس')],
            [$op('confirm_volume_discount', '✅ تایید حجم با تخفیف'), $op('confirm_time_discount', '✅ تایید زمان با تخفیف')],
            [$op('confirm_external_volume', '✅ تایید خرید حجم برای سرویس دیگران'), $op('stock_confirm', '✅ تایید تمدید کالای دستی')],
            ['_label' => 'لیست‌های داینامیک (ترتیب از داده‌ها؛ فقط رنگ)'],
            [$op('squad_select', '🌍 نمونه سرور رمنـاوِیو')],
        ];
        $addScreen('service_operations', 'عملیات سرویس', 'circle-check', 'هر کیبورد تأیید در گروه پیام خودش؛ رنگ نمونه‌ها برای همان عملیات اعمال می‌شود.', $serviceOperationRows);

        $renewalRows = [
            $layoutGroup('renewal_confirm', 'تمدید سرویس ← تأیید فاکتور تمدید', [
                'confirm' => $mkBtn('misc_buttons', 'confirmserivce'),
                'discount' => $svc('discountextend', ['cond' => 'فقط وقتی کد تخفیف واجد شرایط برای تمدید وجود داشته باشد.']),
                'back' => $mkIndividual(['_rxcolor' => 'navigation:back'], '◀️ بازگشت', 'user_nav', 'nav_back'),
            ], [['confirm', 'discount'], ['back']], ['note' => 'دکمه «تمدید با کد تخفیف» متعلق به همین مرحله است. پیام‌های تأیید پس از تغییر قیمت فقط دکمه تأیید دارند.']),
            ['_label' => 'تمدید ← انتخاب محصول (لیست داینامیک؛ فقط رنگ)'],
            [$op('renewal_product', '📦 نمونه محصول تمدید'), $op('extend_current', '♻️ تمدید پلن فعلی')],
            ['_label' => 'تمدید ← تأیید پس از اعمال کد تخفیف (تک‌دکمه‌ای)'],
            [$mkBtn('misc_buttons', 'confirmserdiscount')],
        ];
        $addScreen('renewal', 'تمدید سرویس', 'rotate-cw', 'تأیید تمدید، تمدید با کد تخفیف و انتخاب محصول تمدید.', $renewalRows);

        $cfgRows = [];
        $cfgRows[] = $layoutGroup('config_columns', 'ترتیب ستون‌های جدول', [
            'download' => $mkCfgHead('cfg_header_action', '⚙️ کانفیگ'),
            'protocol' => $mkCfgHead('cfg_header_protocol', '🔌 پروتکل'),
            'name' => $mkCfgHead('cfg_header_name', '✏️ نام کانفیگ'),
        ], [['download', 'protocol', 'name']], [
            'note' => 'سرستون‌ها را در همین ردیف جابه‌جا کنید؛ خانه‌های دانلود، پروتکل و نام هر کانفیگ همراه سرستون خود جابه‌جا می‌شوند.',
            'follow' => [
                'download' => $mkIndividual(['_rxcolor' => 'config_cell:download'], '📥 نمونه دکمه دریافت کانفیگ', 'config_list', 'cfg_download_one'),
                'protocol' => $mkIndividual(['_rxcolor' => 'config_cell:protocol'], '🔌 نمونه خانه پروتکل', 'config_list', 'cfg_protocol_cell'),
                'name' => $mkIndividual(['_rxcolor' => 'config_cell:name'], '✏️ نمونه خانه نام کانفیگ', 'config_list', 'cfg_name_cell'),
            ],
        ]);
        $cfgRows[] = ['_label' => 'صفحه‌بندی (جای ثابت، فقط وقتی بیش از یک صفحه کانفیگ وجود دارد)'];
        $cfgRows[] = [
            $mkBtn('config_list', 'cfg_page_prev', ['label' => '◀️ قبلی']),
            $mkBtn('config_list', 'cfg_page_indicator', ['label' => '۱ / ۲']),
            $mkBtn('config_list', 'cfg_page_next', ['label' => 'بعدی ▶️']),
        ];
        $cfgRows[] = $layoutGroup('config_footer', 'دکمه‌های پایین جدول', [
            'download_all' => $mkBtn('config_list', 'cfg_download_all', ['label' => '⚙️ دریافت همه کانفیگ‌ها']),
            'back' => $mkBtn('config_list', 'cfg_back_service', ['label' => '↩️ بازگشت', 'cond' => 'فقط وقتی لیست از صفحه اطلاعات سرویس باز شده باشد.']),
        ], [['download_all'], ['back']]);
        $addScreen('config', 'لیست کانفیگ', 'key-round', 'جدول انتخاب کانفیگ در صفحه اطلاعات سرویس.', $cfgRows, [
            'note' => 'رنگ هر سرستون و هر دکمه مستقل است.',
            'table' => true,
        ]);

        $txRows = [
            $layoutGroup('tx_ranges', 'انتخاب بازه زمانی', [
                'tx_24h' => $mkBtn('tx_stats', 'tx_24h'),
                'tx_3d' => $mkBtn('tx_stats', 'tx_3d'),
                'tx_7d' => $mkBtn('tx_stats', 'tx_7d'),
                'tx_30d' => $mkBtn('tx_stats', 'tx_30d'),
                'tx_back' => $mkBtn('tx_stats', 'tx_back', ['cond' => 'هم در صفحه انتخاب بازه زمانی و هم در صفحه نتایج تراکنش‌ها نمایش داده می‌شود.']),
            ], [['tx_24h'], ['tx_3d'], ['tx_7d'], ['tx_30d'], ['tx_back']]),
            ['_label' => 'صفحه‌بندی نتایج (جای ثابت؛ فقط رنگ)'],
            [$mkBtn('tx_stats', 'tx_prev'), $mkBtn('tx_stats', 'tx_next')],
        ];
        $addScreen('transactions', 'تراکنش‌های من', 'clock', 'فیلتر بازه زمانی و صفحه‌بندی تراکنش‌های کاربر.', $txRows, [
            'note' => 'این ردیف‌ها فقط وقتی کاربر تراکنش ثبت‌شده دارد نمایش داده می‌شوند. دکمه بازگشت یک رنگ دارد که در صفحه انتخاب بازه و صفحه نتایج یکسان اعمال می‌شود.',
        ]);

        $rwAmounts = method_exists(\Faoxima\Wallet\Balance\ChargePrompts::class, 'rx_randomWalletAmounts') ? \Faoxima\Wallet\Balance\ChargePrompts::rx_randomWalletAmounts() : [];
        if (!is_array($rwAmounts) || empty($rwAmounts)) {
            $rwAmounts = [50000, 100000, 200000];
        }
        $rwAmounts = array_values($rwAmounts);
        $walletRows = [];
        $walletButtons = [];
        $walletDefault = [];
        for ($rwI = 0; $rwI < count($rwAmounts); $rwI += 2) {
            $rwRow = [];
            $rwDefaultRow = [];
            foreach ([$rwI, $rwI + 1] as $rwIndex) {
                if (!isset($rwAmounts[$rwIndex])) {
                    continue;
                }
                $rwId = 'rw_pick_' . (int) $rwAmounts[$rwIndex];
                $rwButton = $mkBtn('account', $rwId, [
                    'label' => number_format((int) $rwAmounts[$rwIndex]) . ' تومان',
                    'fallback_key' => 'rw_pick',
                    'scopes' => ['button'],
                ]);
                $rwRow[] = $rwButton;
                $rwDefaultRow[] = $rwId;
                if ($walletButtons === null || isset($walletButtons[$rwId]) || !\Faoxima\Telegram\Keyboard\ButtonLayouts::allows('wallet_amounts', $rwId)) {
                    $walletButtons = null;
                } else {
                    $walletButtons[$rwId] = $rwButton;
                }
            }
            $walletRows[] = $rwRow;
            $walletDefault[] = $rwDefaultRow;
        }
        $walletCustom = $mkBtn('account', 'rw_custom');
        $walletBack = $mkIndividual(['_rxcolor' => 'navigation:account_back'], '↩️ بازگشت زیر مبالغ شارژ / بازگشت به حساب کاربری', 'account', 'backinfo') + ['cond' => 'دکمه بازگشت زیر مبالغ پیشنهادی شارژ و رقم دلخواه؛ همین رنگ برای سایر دکمه‌های «بازگشت به حساب کاربری» هم اعمال می‌شود.'];
        if ($walletButtons !== null) {
            $walletRows = [$layoutGroup('wallet_amounts', 'مبالغ شارژ کیف پول', $walletButtons + ['rw_custom' => $walletCustom, 'account_back' => $walletBack], array_merge($walletDefault, [['rw_custom'], ['account_back']]), [
                'note' => 'مبالغ از تنظیمات شارژ کیف پول خوانده می‌شوند؛ مبلغ جدید یا حذف‌شده بدون از بین رفتن بقیه چیدمان در جای پیش‌فرض خود قرار می‌گیرد.',
            ])];
        } else {
            $walletRows[] = [$walletCustom];
            $walletRows[] = [$walletBack];
        }
        $walletRows[] = $layoutGroup('wallet_discount_choice', 'شارژ کیف پول ← انتخاب کد تخفیف', [
            'has_discount' => $mkBtn('payment', 'chargehasdiscount'),
            'no_discount' => $mkBtn('payment', 'chargenodiscount'),
        ], [['has_discount'], ['no_discount']], ['note' => 'فقط وقتی کد تخفیف واجد شرایط برای شارژ کیف پول وجود داشته باشد پرسیده می‌شود. این چیدمان مستقل از تأیید خرید است.']);
        $walletRows[] = $layoutGroup('wallet_transfer', 'تأیید انتقال موجودی', [
            'transferbal_confirm' => $mkBtn('account', 'transferbal_confirm'),
            'transferbal_cancel' => $mkBtn('account', 'transferbal_cancel'),
        ], [['transferbal_confirm', 'transferbal_cancel']]);
        $addScreen('wallet', 'انتقال و شارژ کیف پول', 'wallet', 'مبالغ پیشنهادی شارژ، رقم دلخواه و تأیید انتقال موجودی.', $walletRows, [
            'note' => 'هر دکمه مبلغ شارژ رنگ مستقل خود را دارد و تغییر رنگ هر کدام روی بقیه مبالغ اثری ندارد. دکمه بازگشت زیر مبالغ شارژ تنها یک تنظیم دارد و همان در صفحه تأیید پرداخت هم استفاده می‌شود.',
        ]);

        $checkoutRows = [
            $layoutGroup('checkout_choice', 'انتخاب روش پرداخت', [
                'ck_use_wallet' => $mkBtn('wallet_checkout', 'ck_use_wallet', ['cond' => 'فقط وقتی موجودی کیف پول کافی باشد.']),
                'ck_pay_external' => $mkBtn('wallet_checkout', 'ck_pay_external'),
                'ck_cancel' => $mkBtn('wallet_checkout', 'ck_cancel'),
            ], [['ck_use_wallet'], ['ck_pay_external'], ['ck_cancel']]),
            $layoutGroup('checkout_summary', 'تأیید چک‌اوت', [
                'ck_confirm' => $mkBtn('wallet_checkout', 'ck_confirm'),
                'ck_change' => $mkBtn('wallet_checkout', 'ck_change'),
                'ck_cancel' => $mkBtn('wallet_checkout', 'ck_cancel'),
            ], [['ck_confirm'], ['ck_change'], ['ck_cancel']]),
        ];
        $addScreen('checkout', 'چک‌اوت خرید', 'cart', 'انتخاب روش پرداخت و تأیید چک‌اوت.', $checkoutRows, [
            'note' => '«استفاده از کیف پول» فقط وقتی موجودی کافی باشد نمایش داده می‌شود. دکمه لغو در هر دو مرحله همین رنگ را دارد.',
        ]);

        $generalBack = $mkIndividual(['_rxcolor' => 'navigation:back'], '◀️ بازگشت', 'user_nav', 'nav_back');
        $confirmRows = [
            $layoutGroup('purchase_confirm', 'خرید ← تأیید فاکتور', [
                'confirm_pay' => $mkBtn('user_nav', 'confirm_pay'),
                'confirm_discount' => $mkBtn('user_nav', 'confirm_discount', ['cond' => 'در فاکتورهایی که ثبت کد تخفیف ممکن است.']),
                'confirm_back' => $mkIndividual(['_rxcolor' => 'navigation:confirm_back'], '↩️ بازگشت از تایید خرید', 'user_nav', 'confirm_back'),
            ], [['confirm_pay'], ['confirm_discount'], ['confirm_back']]),
            $layoutGroup('purchase_discounted', 'خرید ← تأیید پس از اعمال تخفیف', [
                'pay' => $mkBtn('user_nav', 'confirmandgetserviceDiscount'),
                'back' => $generalBack,
            ], [['pay'], ['back']], ['note' => 'پس از ثبت کد تخفیف یا وقتی تخفیف خودکار اعمال می‌شود. چیدمان آن مستقل از فاکتور اصلی است.']),
            ['_label' => 'خرید ← بازگشت از لیست پنل/لوکیشن (لیست داینامیک؛ فقط رنگ)'],
            [$mkBtn('misc_buttons', 'buyback')],
            ['_label' => 'دکمه بازگشت عمومی (رنگ مشترک در همه پیام‌ها)'],
            [$generalBack],
        ];
        $addScreen('confirm', 'تأیید خرید', 'circle-check', 'فاکتور خرید سرویس و تأیید پس از اعمال تخفیف.', $confirmRows, [
            'note' => 'دکمه «پرداخت و دریافت سرویس» در این صفحه با دکمه هم‌نام منوی سرویس متفاوت است. رنگ «بازگشت به حساب کاربری» در بخش «انتقال و شارژ کیف پول» تنظیم می‌شود.',
        ]);

        $onboardingRows = [
            ['_label' => 'پذیرش قوانین (تک‌دکمه‌ای؛ یک جایگاه دارد)'],
            [$mkBtn('user_nav', 'rules_accept')],
            $layoutGroup('phone_request', 'ارسال شماره تلفن', [
                'send_phone' => $mkBtn('user_nav', 'contact_phone'),
                'back' => $mkBtn('user_nav', 'contact_back'),
            ], [['send_phone'], ['back']], ['note' => 'کیبورد پایین صفحه (reply) هنگام درخواست تأیید شماره.']),
            $layoutGroup('channel_join', 'عضویت در کانال‌های الزامی', [
                'channels' => ['block' => [$catalogSamples['channels'][0]], 'block_label' => 'لیست کانال‌ها (به ترتیب تنظیمات کانال‌ها)'],
                'confirm' => $mkBtn('user_nav', 'confirmchannel'),
            ], [['channels'], ['confirm']], ['note' => 'کانال‌ها به‌صورت یک بلوک جابه‌جا می‌شوند؛ ترتیب خود کانال‌ها از تنظیمات کانال‌ها می‌آید.']),
            $layoutGroup('username_prompt', 'خرید ← وارد کردن نام کاربری', [
                'random' => $mkBtn('user_nav', 'gen_random_uname'),
                'back' => $generalBack,
            ], [['random'], ['back']], ['note' => 'وقتی ساخت نام کاربری رندوم مجاز باشد؛ در غیر این صورت فقط بازگشت نمایش داده می‌شود.']),
        ];
        $addScreen('onboarding', 'ورود، عضویت و نام کاربری', 'user', 'پذیرش قوانین، شماره تلفن، عضویت کانال و انتخاب نام کاربری.', $onboardingRows);

        $helpRows = [
            $layoutGroup('help_topics', 'آموزش ← آموزش‌های یک دسته', [
                'topics' => ['block' => [$catalogSamples['help'][0]], 'block_label' => 'لیست آموزش‌ها (به ترتیب آموزش‌ها)'],
                'back' => $mkIndividual(['_rxcolor' => 'navigation:help_back'], '📚 بازگشت به آموزش‌ها', 'user_nav', 'nav_back'),
            ], [['topics'], ['back']], ['note' => 'در صفحه متن یک آموزش، همین دکمه بازگشت تنها دکمه پیام است و همین رنگ را دارد.']),
        ];
        $addScreen('help', 'آموزش', 'circle-info', 'لیست آموزش‌ها و دکمه بازگشت به آموزش‌ها.', $helpRows);

        $gwRows = [];
        $gwButtons = [];
        foreach (GatewayOrder::keys() as $gateway) {
            $colorKey = $gateway === 'cart' ? 'cart_to_offline' : $gateway;
            $statusKey = GatewayOrder::statusSettingName($gateway);
            $active = GatewayOrder::isEnabled($gateway, [$statusKey => $payValue($statusKey)]);
            if ($gateway === 'abangateway') {
                $active = $active && stripos(trim($payValue('urlabangateway')), 'https://') === 0 && trim($payValue('apiabangateway')) !== '' && trim($payValue('apiabangateway')) !== '0';
            }
            if ($gateway === 'dornapal') {
                $active = $active && \Faoxima\Payments\Gateways\Dornapal\Client::isReady();
            }
            if ($gateway === 'residesh') {
                $active = $active && stripos(trim($payValue('urlresidesh')), 'https://') === 0 && trim($payValue('apiresidesh')) !== '' && trim($payValue('apiresidesh')) !== '0';
            }
            $note = $active
                ? 'این درگاه در تنظیمات پرداخت فعال است.'
                : 'این درگاه اکنون غیرفعال است؛ رنگ آن پس از فعال‌سازی اعمال می‌شود.';
            if ($gateway === 'cart' && $payValue('Cartstatuspv') === 'oncardpv') {
                $note .= ' در حالت آفلاین پیوی، دکمه به‌صورت لینک نمایش داده می‌شود.';
            }
            $gwLabel = (string) ($textbotMap[GatewayOrder::labelTextKey($gateway)] ?? '');
            if (trim($gwLabel) === '') {
                $gwLabel = $MENUS['payment']['buttons'][$colorKey] ?? GatewayOrder::fallbackLabel($gateway);
            }
            if ($gateway === 'blufox') {
                $gwLabel = \Faoxima\Payments\Gateways\Blufox\Settings::displayName();
            }
            $gwButtons[$gateway] = $mkBtn('payment', $colorKey, [
                'label' => $gwLabel,
                'cond' => $note,
                'badge' => $active ? 'فعال' : 'غیرفعال',
                'badge_class' => $active ? 'is-on' : 'is-off',
            ]);
        }
        $gwRows[] = $layoutGroup(GatewayOrdering::KEYBOARD, 'ترتیب درگاه‌ها', $gwButtons, GatewayOrdering::rows([]), [
            'mode' => 'vertical',
            'note' => 'ترتیب درگاه‌های فعال در ربات و مینی‌اپ از اینجا تنظیم می‌شود.',
        ]);
        $gwRows[] = ['_label' => 'دکمه پایانی لیست (جای ثابت)'];
        $gwRows[] = [
            $mkBtn('payment', 'colselist', [
                'label' => '❌ بستن لیست (انتخاب روش پرداخت)',
                'cond' => 'دکمه بستن در انتهای لیست انتخاب روش پرداخت. دکمه بستن انتخاب ارز در پرداخت کریپتو از این تنظیم جدا است.',
            ]),
        ];
        $addScreen('gateways', 'درگاه‌های پرداخت', 'dollar-sign', 'انتخاب روش پرداخت هنگام خرید.', $gwRows, [
            'note' => 'همه درگاه‌های پشتیبانی‌شده نمایش داده می‌شوند تا رنگ آن‌ها پیش از فعال‌سازی هم قابل تنظیم باشد. وضعیت فعال/غیرفعال از تنظیمات پرداخت خوانده می‌شود.',
        ]);

        $cardCancel = $mkBtn('pay_receipt', 'pay_cancel_active', ['fallback_key' => 'pay_cancel', 'cond' => 'دکمه لغو پرداخت فعال؛ در ادامه پرداخت قبلی بدون کارت مقصد، رنگ «لغو پرداخت قبلی» دارد.']);
        $receiptRows = [
            $layoutGroup('card_payment', 'کارت‌به‌کارت ← صفحه پرداخت', [
                'copy_card' => $mkIndividual(['_rxck' => 'card_num'], '📋 کپی شماره کارت', 'user_dynamic_lists', 'copy_card_num') + ['cond' => 'وقتی کپی شماره کارت فعال باشد.'],
                'copy_amount' => $mkIndividual(['_rxck' => 'card_amount'], '📋 کپی مبلغ', 'user_dynamic_lists', 'copy_card_amount'),
                'copy_card_2' => $mkIndividual(['_rxck' => 'card_num_2'], '📋 کپی کارت دوم', 'user_dynamic_lists', 'copy_text_btn') + ['cond' => 'فقط وقتی کارت دوم برای واریز مستقیم تنظیم شده باشد.'],
                'send_receipt' => $mkBtn('pay_receipt', 'pay_sendreceipt', ['cond' => 'وقتی ارسال رسید برای این پرداخت مجاز باشد.']),
                'cancel' => $cardCancel,
            ], [['copy_card', 'copy_amount'], ['copy_card_2'], ['send_receipt'], ['cancel']], ['note' => 'همین چیدمان در پرداخت جدید و در ادامه پرداخت قبلی استفاده می‌شود.']),
            $layoutGroup('verified_card_choice', 'کارت‌به‌کارت ← انتخاب کارت تاییدشده', [
                'cards' => ['block' => [$mkBtn('pay_receipt', 'cv_use', ['label' => '💳 **** **** **** 1234'])], 'block_label' => 'کارت‌های تاییدشده کاربر (حداکثر ۵ کارت)'],
                'new' => $mkBtn('pay_receipt', 'cv_new'),
                'cancel' => $cardCancel,
            ], [['cards'], ['new'], ['cancel']]),
            $layoutGroup('card_invoice_notice', 'کارت‌به‌کارت ← اعلان پرداخت در انتظار', [
                'resume' => $mkBtn('pay_receipt', 'pay_resume', ['cond' => 'وقتی ادامه پرداخت قبلی ممکن باشد.']),
                'cancel' => $mkBtn('pay_receipt', 'pay_cancel_previous', ['fallback_key' => 'pay_cancel', 'cond' => 'وقتی لغو پرداخت قبلی مجاز باشد.']),
            ], [['resume'], ['cancel']]),
            ['_label' => 'رنگ پایه لغو پرداخت (دو دکمه لغو بالا بدون رنگ اختصاصی از آن ارث می‌برند)'],
            [$mkBtn('pay_receipt', 'pay_cancel')],
        ];
        $addScreen('receipt', 'رسید و پرداخت کارت', 'receipt', 'ارسال رسید، کارت تأییدشده و مدیریت پرداخت در انتظار.', $receiptRows, [
            'note' => 'دکمه‌های «ادامه پرداخت قبلی» و دو دکمه لغو فقط وقتی پرداخت در انتظار وجود داشته باشد نمایش داده می‌شوند. «استفاده از کارت تاییدشده» و «پرداخت با کارت جدید» هم در انتخاب اولیه و هم در ادامه پرداخت قبلی همین رنگ‌ها را دارند.',
        ]);

        $cryptoCurrencyButtons = [];
        $cryptoCurrencyDefault = [];
        foreach ($MENUS['invoice_copy_buttons']['currency_preview'] as $currency => $label) {
            $cryptoCurrencyButtons[$currency] = $mkBtn('invoice_copy_buttons', 'currency_pick_' . $currency, [
                'label' => $label, 'fallback_key' => 'currency_pick',
            ]);
            $cryptoCurrencyDefault[] = [$currency];
        }
        $cryptoRows = [
            $layoutGroup('crypto_currency', 'انتخاب ارز', $cryptoCurrencyButtons, $cryptoCurrencyDefault, [
                'note' => 'فقط ارزهایی که کیف پول فعال دارند نمایش داده می‌شوند. دکمه «بستن» همیشه در انتهای لیست می‌ماند.',
            ]),
            $layoutGroup('crypto_invoice', 'فاکتور پرداخت کریپتو', [
                'copy_wallet' => $catalogSamples['crypto'][0],
                'copy_amount' => $catalogSamples['crypto'][1],
                'copy_memo' => $catalogSamples['crypto'][2] + ['cond' => 'فقط در شبکه تون و وقتی ممو وجود دارد.'],
                'paid_submit' => $catalogSamples['crypto'][3],
                'invoice_back' => $catalogSamples['crypto'][4],
            ], [['copy_wallet', 'copy_amount'], ['copy_memo'], ['paid_submit'], ['invoice_back']]),
            ['_label' => 'مرحله ورود هش (جای ثابت؛ فقط رنگ)'],
            [$mkBtn('invoice_copy_buttons', 'cancel_hash_input')],
        ];
        $addScreen('crypto', 'پرداخت کریپتو', 'coins', 'انتخاب ارز، کپی آدرس/مبلغ/ممو و ارسال هش پرداخت.', $cryptoRows, [
            'note' => 'هر دکمه انتخاب ارز رنگ مستقل خود را دارد و تغییر رنگ هر کدام روی بقیه ارزها اثری ندارد. دکمه «کپی ممو» فقط در شبکه تون نمایش داده می‌شود.',
        ]);

        $manualRows = [
            $layoutGroup('crypto_manual_detail', 'بررسی دستی هش ← جزئیات تراکنش رد شده', [
                'resubmit' => $catalogSamples['crypto'][6],
                'back' => $mkIndividual(['_rxcolor' => 'navigation:crypto_back'], '↩️ بازگشت به فهرست هش‌ها', 'recheckcrypto_buttons', 'recheckcrypto'),
            ], [['resubmit'], ['back']]),
            $layoutGroup('crypto_receipt_photo', 'بررسی دستی هش ← ارسال عکس رسید', [
                'skip_photo' => $mkBtn('recheckcrypto_buttons', 'rcc_skip_photo'),
                'cancel' => $mkBtn('recheckcrypto_buttons', 'rcc_cancel'),
            ], [['skip_photo'], ['cancel']]),
            ['_label' => 'فهرست هش‌ها (لیست داینامیک؛ فقط رنگ)'],
            [$catalogSamples['crypto'][5]],
        ];
        $addScreen('crypto_manual', 'بررسی دستی هش', 'rotate-cw', 'دکمه‌های بررسی مجدد هش و اقدامات دستی.', $manualRows, [
            'note' => 'از هر اقدام یک نمونه نمایش داده شده است؛ رنگ همان اقدام برای همه تراکنش‌ها اعمال می‌شود.',
        ]);

        $subRows = [];

        return true;
    }
}

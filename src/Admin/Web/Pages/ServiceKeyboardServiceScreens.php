<?php

namespace Faoxima\Admin\Web\Pages;

use stdClass;

/**
 * Handler stage. Inherited by value: $ALL_DB_KEYS, $CONFIG_ITEM_SECTION, $MENUS, $SCREENS, $addScreen, $adminWebPage, $catalogSamples, $factoryDefaultsMap, $layoutGroup, $mkBtn, $mkIndividual, $subRows, $userStylesRaw.
 * Inherited or exported by reference: $firstScreenId, $gateway, $gatewayInternalLabels, $gatewayInternalSamples, $key, $label, $role, $rxFactoryForJs, $rxStylesForJs.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class ServiceKeyboardServiceScreens
{
    public static function handle(
        $ALL_DB_KEYS,
        $CONFIG_ITEM_SECTION,
        $MENUS,
        $SCREENS,
        $addScreen,
        $adminWebPage,
        $catalogSamples,
        $factoryDefaultsMap,
        &$firstScreenId,
        &$gateway,
        &$gatewayInternalLabels,
        &$gatewayInternalSamples,
        &$key,
        &$label,
        $layoutGroup,
        $mkBtn,
        $mkIndividual,
        &$role,
        &$rxFactoryForJs,
        &$rxStylesForJs,
        $subRows,
        $userStylesRaw
    ) {
        if (($adminWebPage ?? null) !== 'service_keyboard.php') {
            return;
        }

        $subscriptionItems = [];
        $subscriptionDefault = [];
        foreach (['username', 'Status', 'expirationDate', 'daysleft', 'LastTraffic', 'usedtraffic', 'RemainingVolume'] as $field) {
            $fieldLabel = $MENUS['user_subscription']['buttons'][$field];
            $subscriptionItems['field_' . $field] = ['block' => [
                $mkIndividual(['_rxcolor' => 'subscription_field:' . $field . ':value'], 'مقدار · ' . $fieldLabel, 'user_subscription', $field),
                $mkIndividual(['_rxcolor' => 'subscription_field:' . $field . ':label'], 'عنوان · ' . $fieldLabel, 'user_subscription', $field),
            ], 'block_label' => $fieldLabel];
            $subscriptionDefault[] = ['field_' . $field];
        }
        $subscriptionItems['extend'] = $mkIndividual(['_rxcolor' => 'subscription_action:extend'], '🔄 تمدید اشتراک', 'user_subscription', 'exntedagei');
        $subscriptionItems['volume'] = $mkIndividual(['_rxcolor' => 'subscription_action:volume'], '➕ خرید حجم اشتراک', 'user_subscription', 'extravolunme') + ['cond' => 'فقط وقتی خرید حجم اضافه برای پنل فعال باشد.'];
        $subscriptionDefault[] = ['extend', 'volume'];
        $serviceSearch = $mkIndividual(['_rxcolor' => 'subscription_list:search'], '🔎 جستجوی سرویس', 'user_dynamic_lists', 'user_services_list');
        $serviceLookup = $mkBtn('user_subscription', 'notusernameme', ['cond' => 'وقتی جستجوی سرویس با نام کاربری فعال باشد.']);
        $serviceBack = $mkIndividual(['_rxcolor' => 'subscription_list:back'], '↩️ بازگشت به فهرست قبلی', 'user_dynamic_lists', 'user_services_list');
        $serviceBackMain = $mkIndividual(['_rxcolor' => 'navigation:back'], '🔙 بازگشت به منوی اصلی', 'user_nav', 'nav_back');
        $subRows = [
            $layoutGroup('services_home', 'سرویس‌های من ← انتخاب پنل', [
                'panels' => ['block' => [], 'block_label' => 'فهرست پنل‌ها و سرویس‌های دلخواه کاربر'],
                'lookup' => $serviceLookup,
                'search' => $serviceSearch,
                'back_main' => $serviceBackMain,
            ], [['panels'], ['lookup'], ['search'], ['back_main']]),
            $layoutGroup('services_products', 'سرویس‌های من ← انتخاب محصول پنل', [
                'products' => ['block' => [], 'block_label' => 'فهرست محصولات پنل'],
                'back' => $serviceBack,
                'back_main' => $serviceBackMain,
            ], [['products'], ['back'], ['back_main']]),
            $layoutGroup('services_results', 'سرویس‌های من ← فهرست سرویس‌ها', [
                'services' => ['block' => [], 'block_label' => 'سرویس‌های صفحهٔ فعلی'],
                'pagination' => ['block' => [
                    $mkIndividual(['_rxcolor' => 'subscription_list:previous'], '◀️ صفحه قبلی', 'user_dynamic_lists', 'user_services_list'),
                    $mkIndividual(['_rxcolor' => 'subscription_list:next'], '▶️ صفحه بعدی', 'user_dynamic_lists', 'user_services_list'),
                ], 'block_label' => 'ردیف صفحه‌بندی'],
                'search' => $serviceSearch,
                'lookup' => $serviceLookup,
                'back' => $serviceBack,
                'back_main' => $serviceBackMain,
            ], [['services'], ['pagination'], ['search'], ['lookup'], ['back'], ['back_main']], ['note' => 'ردیف صفحه‌بندی یکجا جابه‌جا می‌شود و فقط دکمه‌های صفحه‌های موجود نمایش داده می‌شوند.']),
            $layoutGroup('subscription_info', 'سرویس‌های من ← اطلاعات اشتراک', $subscriptionItems, $subscriptionDefault, ['note' => 'عنوان و مقدار هر فیلد با هم و در یک ردیف جابه‌جا می‌شوند.']),
            ['_label' => 'تمدید سرویس ← صفحه‌بندی (جای ثابت؛ فقط رنگ)'],
            [$mkIndividual(['_rxcolor' => 'subscription_list:renewal_previous'], '◀️ صفحه قبلی لیست تمدید', 'user_dynamic_lists', 'user_services_list'), $mkIndividual(['_rxcolor' => 'subscription_list:renewal_next'], '▶️ صفحه بعدی لیست تمدید', 'user_dynamic_lists', 'user_services_list')],
            ['_label' => 'سایر دکمه‌های این بخش (فقط رنگ)'],
            [$mkBtn('user_subscription', 'buy_service')],
            [$mkBtn('user_subscription', 'helpbtn')],
        ];
        $addScreen('subscription', 'اشتراک و سرویس‌های من', 'cart-check', 'چیدمان جستجو، بازگشت، صفحه‌بندی و اطلاعات اشتراک.', $subRows);

        $ticketBack = $mkIndividual(['_rxcolor' => 'navigation:ticket_back'], '↩️ بازگشت به تیکت‌ها', 'account', 'supporttickets');
        $ticketCountButtons = [];
        foreach ([1 => '۱', 2 => '۲', 3 => '۳', 4 => '۴', 5 => '۵'] as $mediaCount => $countLabel) {
            $ticketCountButtons['count_' . $mediaCount] = $mkIndividual(['callback_data' => 'tk_cnt_' . $mediaCount], $countLabel, 'user_dynamic_lists', 'ticket_list');
        }
        $ticketCountDefault = [array_keys($ticketCountButtons), ['cancel']];
        $ticketCountButtons['cancel'] = $mkBtn('user_nav', 'tk_cancel');
        $ticketRows = [
            $layoutGroup('ticket_list', 'پشتیبانی ← لیست تیکت‌ها', [
                'tickets' => ['block' => [$catalogSamples['tickets'][0]], 'block_label' => 'تیکت‌های کاربر (۲۰ تیکت آخر)'],
                'new' => $mkBtn('user_subscription', 'ticketnew'),
                'back' => $mkIndividual(['_rxcolor' => 'navigation:back'], '◀️ بازگشت', 'user_nav', 'nav_back'),
            ], [['tickets'], ['new'], ['back']]),
            $layoutGroup('ticket_detail', 'پشتیبانی ← مشاهده تیکت', [
                'media' => $catalogSamples['tickets'][3] + ['cond' => 'فقط وقتی تیکت رسانه داشته باشد.'],
                'message' => $catalogSamples['tickets'][1] + ['cond' => 'فقط برای تیکت باز.'],
                'close' => $catalogSamples['tickets'][2] + ['cond' => 'فقط برای تیکت باز.'],
                'back' => $ticketBack,
            ], [['media'], ['message'], ['close'], ['back']], ['note' => 'دکمه‌های پیام‌های قبلی/جدیدتر صفحه‌بندی هستند و همیشه بالای این دکمه‌ها می‌مانند.']),
            $layoutGroup('ticket_media_choice', 'تیکت جدید ← پیوست رسانه', [
                'yes' => $mkBtn('user_nav', 'tk_media_yes'),
                'no' => $mkBtn('user_nav', 'tk_media_no'),
                'cancel' => $mkBtn('user_nav', 'tk_cancel'),
            ], [['yes', 'no'], ['cancel']]),
            $layoutGroup('ticket_media_count', 'پیوست تیکت ← انتخاب تعداد رسانه', $ticketCountButtons, $ticketCountDefault),
            ['_label' => 'دکمه‌های تک‌دکمه‌ای و منوی حساب (فقط رنگ)'],
            [$mkBtn('account', 'supporttickets', ['cond' => 'جای این دکمه در «چیدمان پنل اکانت» تنظیم می‌شود.'])],
        ];
        $addScreen('tickets', 'تیکت و پشتیبانی', 'headset', 'دکمه‌های تیکت جدید، لیست تیکت‌ها و انتخاب رسانه.', $ticketRows, [
            'note' => 'دکمه‌های بله/خیر رسانه فقط در مرحله ارسال تیکت نمایش داده می‌شوند.',
        ]);

        $listRows = [
            [$mkIndividual(['_rxcolor' => 'product_header:name'], 'سرتیتر نام محصول', 'user_dynamic_lists', 'product_buy'), $mkIndividual(['_rxcolor' => 'product_header:duration'], 'سرتیتر زمان محصول', 'user_dynamic_lists', 'product_buy'), $mkIndividual(['_rxcolor' => 'product_header:price'], 'سرتیتر قیمت محصول', 'user_dynamic_lists', 'product_buy')],
            [$mkIndividual(['callback_data' => 'customsellvolume'], 'حجم دلخواه خرید', 'user_dynamic_lists', 'custom_volume'), $mkIndividual(['callback_data' => 'customsellvolumeom'], 'حجم دلخواه خرید دیگران', 'user_dynamic_lists', 'custom_volume')],
            [$mkBtn('user_dynamic_lists', 'product_back'), $mkBtn('user_dynamic_lists', 'category_back')],
            [$mkBtn('user_dynamic_lists', 'panel_back')],
            [$mkIndividual(['_rxck' => 'card_num'], 'کپی کارت اول', 'user_dynamic_lists', 'copy_card_num'), $mkIndividual(['_rxck' => 'card_num_2'], 'کپی کارت دوم', 'user_dynamic_lists', 'copy_text_btn')],
            [$mkIndividual(['_rxck' => 'card_amount'], 'کپی مبلغ کارت', 'user_dynamic_lists', 'copy_card_amount')],
        ];
        $addScreen('lists', 'لیست‌های داینامیک', 'server-stack', 'رنگ دکمه‌های محصولات و نمونه‌های پیش‌فرض هر بخش.', $listRows, [
            'note' => 'محصولات خودکار نمایش داده می‌شوند. نمونه‌های هر بخش، رنگ پیش‌فرض همان نوع دکمه را برای آیتم‌های فعلی و جدید تعیین می‌کنند. ترتیب محصولات، دسته‌بندی‌ها و پنل‌ها از صفحه‌های همان بخش‌ها تنظیم می‌شود و دکمه‌های بازگشت و صفحه‌بندی این لیست‌ها جای ثابت دارند.',
        ]);

        $cronRows = [
            $layoutGroup('cron_renewal_notice', 'یادآوری تمدید سرویس', [
                'extend' => $mkBtn('cron_notifications', 'cron_extend'),
                'link' => $mkBtn('cron_notifications', 'cron_extend_link', ['cond' => 'وقتی لینک مستقیم تمدید قابل ساخت باشد.']),
            ], [['extend'], ['link']]),
            ['_label' => 'دکمه‌های پیام‌های تک‌دکمه‌ای (فقط رنگ)'],
            [$mkBtn('cron_notifications', 'cron_buy_service')],
            [$mkBtn('cron_notifications', 'cron_start_bot')],
            [$mkBtn('cron_notifications', 'cron_usertest'), $mkBtn('cron_notifications', 'cron_help')],
            [$mkBtn('cron_notifications', 'cron_affiliates'), $mkBtn('cron_notifications', 'cron_addbalance')],
        ];
        $addScreen('cron', 'اعلان‌های کرون', 'bell', 'دکمه‌های پیام‌های خودکار کرون‌جاب.', $cronRows, [
            'note' => 'چیدمان هر دو دکمهٔ یادآوری تمدید قابل تنظیم است. لینک مستقیم فقط وقتی در دسترس باشد نمایش داده می‌شود.',
        ]);

        foreach (['tonpay' => 'تون‌پی', 'atlaspay' => 'اطلس‌پی'] as $gateway => $gatewayLabel) {
            $styleLabels = \Faoxima\Payments\Gateways\Tonpay\Templates::tonpayButtonStyleLabels();
            $pageButton = function (string $key) use ($mkIndividual, $gateway, $styleLabels): array {
                return $mkIndividual(['_rxcolor' => 'payment:' . $gateway . ':' . $key], $styleLabels[$key], 'tonpay_payment', $key);
            };
            $internalButton = function (string $role, string $label) use ($mkIndividual, $gateway): array {
                return $mkIndividual(['_rxcolor' => 'payment:' . $gateway . ':' . $role], $label, 'pay_receipt', rx_payment_color_fallback($role));
            };
            $used = [];
            $gatewayRows = [];
            if ($gateway === 'tonpay') {
                $gatewayRows[] = $layoutGroup('tonpay_page', 'صفحه پرداخت ← در انتظار واریز', [
                    'copy_card' => $pageButton('copy_card') + ['cond' => 'وقتی شماره کارت کامل باشد.'],
                    'copy_amount' => $pageButton('copy_amount'),
                    'change_card' => $pageButton('change_card') + ['cond' => 'وقتی تعویض کارت مجاز باشد.'],
                    'refund_card' => $pageButton('refund_card') + ['cond' => 'وقتی ثبت کارت عودت ممکن باشد.'],
                    'check_status' => $pageButton('check_status'),
                    'send_receipt' => $pageButton('send_receipt') + ['cond' => 'وقتی ارسال رسید مجاز باشد.'],
                    'cancel_transaction' => $pageButton('cancel_transaction') + ['cond' => 'وقتی لغو تراکنش مجاز باشد.'],
                    'back_main' => $pageButton('back_main'),
                ], [['copy_card', 'copy_amount'], ['change_card'], ['refund_card'], ['check_status', 'send_receipt'], ['cancel_transaction'], ['back_main']], ['note' => 'برای وضعیت‌های در انتظار واریز، تأیید و پایان‌یافته؛ دکمه‌های غیرمجاز هر وضعیت حذف می‌شوند.']);
                $gatewayRows[] = $layoutGroup('tonpay_page_remaining', 'صفحه پرداخت ← واریز باقی‌مانده (پرداخت کمتر از مبلغ)', [
                    'copy_card' => array_merge($pageButton('copy_card'), ['label' => '📋 کپی کارت باقی‌مانده', 'cond' => 'وقتی شماره کارت باقی‌مانده کامل باشد.']),
                    'copy_amount' => array_merge($pageButton('copy_amount'), ['label' => '📋 کپی مبلغ باقی‌مانده']),
                    'refund_card' => $pageButton('refund_card') + ['cond' => 'وقتی ثبت کارت عودت ممکن باشد.'],
                    'check_status' => $pageButton('check_status'),
                    'send_receipt' => $pageButton('send_receipt') + ['cond' => 'وقتی ارسال رسید مجاز باشد.'],
                    'cancel_transaction' => $pageButton('cancel_transaction') + ['cond' => 'وقتی لغو تراکنش مجاز باشد.'],
                    'back_main' => $pageButton('back_main'),
                ], [['copy_card', 'copy_amount'], ['refund_card'], ['check_status', 'send_receipt'], ['cancel_transaction'], ['back_main']]);
                $used = ['copy_card', 'copy_amount', 'change_card', 'refund_card', 'check_status', 'send_receipt', 'cancel_transaction', 'back_main'];
            } else {
                $gatewayRows[] = $layoutGroup('atlaspay_page', 'صفحه پرداخت', [
                    'pay_link' => $internalButton('pay_link', '💳 مشاهده اطلاعات پرداخت') + ['cond' => 'وقتی شماره کارت هنوز کامل نیست و لینک پرداخت وجود دارد.'],
                    'copy_card' => $pageButton('copy_card') + ['cond' => 'وقتی شماره کارت کامل باشد.'],
                    'copy_amount' => $pageButton('copy_amount'),
                    'check_status' => $pageButton('check_status'),
                    'send_receipt' => $pageButton('send_receipt') + ['cond' => 'وقتی لینک رسید رسمی وجود داشته باشد.'],
                    'cancel_transaction' => $pageButton('cancel_transaction') + ['cond' => 'وقتی لغو تراکنش مجاز باشد.'],
                    'back_main' => $pageButton('back_main'),
                ], [['pay_link'], ['copy_card', 'copy_amount'], ['check_status', 'send_receipt'], ['cancel_transaction'], ['back_main']]);
                $used = ['copy_card', 'copy_amount', 'check_status', 'send_receipt', 'cancel_transaction', 'back_main'];
            }
            $gatewayRows[] = $layoutGroup($gateway . '_cancel_confirm', 'لغو تراکنش ← تأیید', [
                'approve' => $pageButton('cancel_confirm_approve'),
                'back' => $pageButton('cancel_confirm_back'),
            ], [['approve'], ['back']], ['note' => $gateway === 'tonpay' ? 'دکمه بازگشت صفحه «ثبت کارت عودت» تنها دکمه آن پیام است و همین رنگ را دارد.' : '']);
            $gatewayRows[] = $layoutGroup($gateway . '_followup', 'اعلان پیگیری پرداخت', [
                'view_details' => $internalButton('view_details', '🔍 مشاهده جزئیات اعلان پرداخت'),
                'support' => $internalButton('support', '📞 پشتیبانی پرداخت') + ['cond' => 'وقتی آدرس پشتیبانی تنظیم شده باشد.'],
                'follow_link' => ['kind' => 'static', 'label' => '🔗 لینک پیگیری پرداخت (رنگ ثابت)'],
                'pending_list' => $internalButton('pending_list', '⏳ تراکنش‌های در انتظار'),
            ], [['view_details'], ['support'], ['follow_link'], ['pending_list']]);
            $pendingActions = [
                'list_view' => $internalButton('list_view', '🔍 مشاهده جزئیات'),
                'list_receipt' => $internalButton('list_receipt', '📤 ارسال یا مشاهده رسید'),
                'list_cancel' => $internalButton('list_cancel', '❌ لغو تراکنش'),
            ];
            if ($gateway === 'tonpay') {
                $pendingActions['list_refund'] = $internalButton('list_refund', '💳 ثبت کارت عودت');
                $pendingRows = [['list_view', 'list_receipt', 'list_refund', 'list_cancel']];
            } else {
                $pendingRows = [['list_view', 'list_receipt'], ['list_cancel']];
            }
            $gatewayRows[] = $layoutGroup($gateway . '_pending_actions', 'تراکنش‌های در انتظار ← دکمه‌های هر فاکتور', $pendingActions, $pendingRows);
            $used[] = 'cancel_confirm_approve';
            $used[] = 'cancel_confirm_back';
            $rest = [];
            foreach ($styleLabels as $key => $label) {
                if (!in_array($key, $used, true) && !($gateway === 'atlaspay' && $key === 'change_card')) {
                    $rest[] = [$pageButton($key)];
                }
            }
            if ($rest) {
                $gatewayRows[] = ['_label' => 'دکمه‌هایی که در صفحه پرداخت این درگاه نمایش داده نمی‌شوند (فقط رنگ)'];
                $gatewayRows = array_merge($gatewayRows, $rest);
            }
            $addScreen($gateway, 'پرداخت ' . $gatewayLabel, 'credit-card', 'صفحه پرداخت، تأیید لغو و اعلان پیگیری ' . $gatewayLabel . '؛ هر وضعیت در گروه خودش.', $gatewayRows);
        }

        $addScreen('gateway_invoice_notices', 'اعلان فاکتورهای درگاه‌ها', 'receipt', 'چیدمان پیام‌های مشترک درگاه‌هایی که فاکتور فعال دارند.', [
            $layoutGroup('gateway_pending_notice', 'فاکتور پرداخت‌نشده', [
                'pending_cancel' => ['kind' => 'static', 'label' => '♻️ لغو و دریافت فاکتور جدید'],
                'back_main' => ['kind' => 'static', 'label' => '🔙 بازگشت به منوی اصلی'],
            ], [['pending_cancel'], ['back_main']]),
            $layoutGroup('gateway_retry_notice', 'پس از لغو فاکتور ← دریافت فاکتور جدید', [
                'retry' => ['kind' => 'static', 'label' => '🔄 دریافت فاکتور جدید'],
                'back_main' => ['kind' => 'static', 'label' => '🔙 بازگشت به منوی اصلی'],
            ], [['retry'], ['back_main']]),
            $layoutGroup('gateway_pending_list', 'فهرست تراکنش‌های در انتظار', [
                'invoices' => ['block' => [['kind' => 'static', 'label' => 'ردیف‌های فاکتورهای کاربر']], 'block_label' => 'دکمه‌های فاکتورها'],
                'back_account' => $mkIndividual(['_rxcolor' => 'payment:pending:back_account'], '🔙 بازگشت به حساب', 'pay_receipt', 'pay_back'),
            ], [['invoices'], ['back_account']], ['note' => 'دکمه‌های فاکتورها در یک گروه می‌مانند. جای «بازگشت به حساب» می‌تواند بالا یا پایین این گروه باشد.']),
        ], ['note' => 'چیدمان پیام فاکتور پرداخت‌نشده و ساخت فاکتور جدید بین درگاه‌هایی که از همین پیام‌ها استفاده می‌کنند مشترک است. رنگ هر درگاه از «دکمه‌های داخلی درگاه‌ها» قابل تنظیم است.']);

        $gatewayInternalLabels = [
            'rialit' => 'ریالیت', 'tetraminator' => 'تترامیناتور', 'zarinpal' => 'زرین‌پال', 'plisio' => 'Plisio', 'nowpayment' => 'NowPayments',
            'iranpay2' => 'ترونادو', 'blupal' => 'بلوپال', 'cubepay' => 'کیوب‌پی',
            'variza' => 'واریزا', 'abangateway' => 'آبان گیت‌وی',
            'tonpay' => 'تون‌پی — لینک و پیگیری', 'atlaspay' => 'اطلس‌پی — لینک و پیگیری', 'blufox' => 'بلو فاکس',
            'startelegrams' => 'ستاره تلگرام', 'pending' => 'فهرست تراکنش‌های در انتظار',
        ];
        $gatewayCommonRoles = [
            'pay_link' => '💳 پرداخت', 'pending_cancel' => '♻️ لغو و دریافت فاکتور جدید',
            'retry' => '🔄 ساخت پرداخت جدید', 'back_main' => '🔙 بازگشت به منوی اصلی',
        ];
        $gatewayInternalSamples = [];
        foreach ($gatewayInternalLabels as $gateway => $gatewayLabel) {
            $roles = $gatewayCommonRoles;
            if ($gateway === 'rialit' || $gateway === 'tetraminator') {
                $roles = [
                    'pay_link' => '💳 پرداخت', 'continue_link' => '▶️ ادامه پرداخت', 'check_status' => '🔄 بررسی وضعیت',
                    'cancel_transaction' => '🚫 انصراف و پرداخت جدید', 'cancel_confirm_approve' => '✅ تایید انصراف',
                    'cancel_confirm_back' => '🔙 بازگشت از تایید انصراف', 'retry' => '💳 انتخاب روش پرداخت جدید',
                    'pending_list' => '⏳ تراکنش‌های در انتظار',
                    'list_view' => $gateway === 'rialit' ? '💚 پیگیری ریالیت در فهرست تراکنش‌ها' : '💎 پیگیری تترامیناتور در فهرست تراکنش‌ها',
                ];
            } elseif (in_array($gateway, ['tonpay', 'atlaspay'], true)) {
                unset($roles['back_main']);
                $roles += [
                    'view_details' => '🔍 مشاهده جزئیات اعلان پرداخت', 'support' => '📞 پشتیبانی پرداخت',
                    'pending_list' => '⏳ تراکنش‌های در انتظار', 'list_view' => '🔍 جزئیات تراکنش در فهرست',
                    'list_cancel' => '❌ لغو تراکنش در فهرست',
                ];
                $roles['list_receipt'] = '📤 ارسال رسید — فهرست تراکنش‌های در انتظار';
                if ($gateway === 'tonpay') {
                    $roles['list_refund'] = '💳 ثبت کارت عودت — فهرست تراکنش‌های در انتظار';
                    $roles['receipt_back'] = '🔙 بازگشت از ارسال رسید';
                }
            } elseif ($gateway === 'blufox') {
                $roles = [
                    'copy_card' => '📋 کپی شماره کارت', 'copy_amount' => '📋 کپی مبلغ به ریال',
                    'check_status' => '🔄 بررسی وضعیت پرداخت', 'send_receipt' => '📤 ارسال رسید',
                    'cancel_transaction' => '❌ لغو فاکتور', 'cancel_confirm_approve' => '✅ تایید لغو فاکتور',
                    'cancel_confirm_back' => '🔙 بازگشت از تایید لغو',
                ];
            } elseif ($gateway === 'startelegrams') {
                $roles = ['pay_link' => '⭐ پرداخت با ستاره تلگرام'];
            } elseif ($gateway === 'pending') {
                $roles = ['back_account' => '🔙 بازگشت به حساب از فهرست تراکنش‌ها'];
            }
            $buttons = [];
            foreach ($roles as $role => $label) {
                $buttons[$role] = $mkIndividual(
                    ['_rxcolor' => 'payment:' . $gateway . ':' . $role], $label,
                    'pay_receipt', rx_payment_color_fallback($role)
                ) + ['sample' => true];
            }
            $gatewayLayoutRows = [];
            $followLink = ['kind' => 'static', 'label' => '🔗 لینک پیگیری پرداخت', 'cond' => 'وقتی لینک پیگیری قابل ساخت باشد.'];
            if ($gateway === 'blufox') {
                $pageRoles = array_intersect_key($buttons, array_flip(['copy_card', 'copy_amount', 'check_status', 'send_receipt', 'cancel_transaction']));
                $pageRoles['follow_link'] = $followLink;
                $gatewayLayoutRows[] = $layoutGroup('blufox_page', 'صفحه پرداخت', $pageRoles, [
                    ['copy_card', 'copy_amount'], ['check_status'], ['follow_link'], ['send_receipt'], ['cancel_transaction'],
                ], ['note' => 'کپی کارت، ارسال رسید و لغو بر اساس وضعیت فاکتور نمایش داده می‌شوند.']);
            } elseif ($gateway === 'rialit' || $gateway === 'tetraminator') {
                $pageRoles = array_intersect_key($buttons, array_flip(['continue_link', 'check_status', 'cancel_transaction', 'pending_list']));
                $pageRoles['follow_link'] = $followLink;
                $gatewayLayoutRows[] = $layoutGroup($gateway . '_followup', 'جزئیات و پیگیری فاکتور', $pageRoles, [
                    ['continue_link'], ['check_status'], ['cancel_transaction'], ['follow_link'], ['pending_list'],
                ], ['note' => 'لینک پرداخت و دکمه لغو بر اساس وضعیت فاکتور نمایش داده می‌شوند.']);
                $pageRoles = array_intersect_key($buttons, ['retry' => true]);
                $pageRoles['back_account'] = $mkIndividual(['_rxcolor' => 'payment:pending:back_account'], '🔙 بازگشت به حساب', 'pay_receipt', 'pay_back');
                $gatewayLayoutRows[] = $layoutGroup($gateway . '_retry', 'پس از انصراف ← انتخاب روش پرداخت جدید', $pageRoles, [['retry'], ['back_account']]);
            }
            if ($gatewayLayoutRows !== []) {
                $cancelRoles = array_intersect_key($buttons, ['cancel_confirm_approve' => true, 'cancel_confirm_back' => true]);
                $gatewayLayoutRows[] = $layoutGroup($gateway . '_cancel_confirm', 'لغو فاکتور ← تأیید', $cancelRoles, [['cancel_confirm_approve'], ['cancel_confirm_back']]);
                $addScreen($gateway, 'پرداخت ' . $gatewayLabel, 'credit-card', 'چیدمان پیام‌های پرداخت و تأیید لغو ' . $gatewayLabel, $gatewayLayoutRows);
            }
            $gatewayInternalSamples[$gateway] = array_values($buttons);
        }
        $addScreen('gateway_internals', 'دکمه‌های داخلی درگاه‌ها', 'credit-card', 'رنگ مستقل دکمه‌های پرداخت، پیگیری و لغو برای هر درگاه.', [], [
            'note' => 'با قبلی و بعدی درگاه را انتخاب کنید. رنگ هر نمونه برای همان نقش در درگاه انتخاب‌شده اعمال می‌شود. گروه‌های قابل جابه‌جایی در صفحهٔ همان درگاه یا در «اعلان فاکتورهای درگاه‌ها» قرار دارند.',
        ]);

        $rxStylesForJs = [];
        foreach ($ALL_DB_KEYS as $_k) {
            $rxStylesForJs[$_k] = empty($userStylesRaw[$_k]) ? new stdClass() : $userStylesRaw[$_k];
        }
        $rxStylesForJs[$CONFIG_ITEM_SECTION] = empty($userStylesRaw[$CONFIG_ITEM_SECTION]) ? new stdClass() : $userStylesRaw[$CONFIG_ITEM_SECTION];

        $rxFactoryForJs = [];
        foreach ($ALL_DB_KEYS as $_k) {
            $rxFactoryForJs[$_k] = empty($factoryDefaultsMap[$_k]) ? new stdClass() : $factoryDefaultsMap[$_k];
        }

        $firstScreenId = array_key_first($SCREENS);

        return true;
    }
}

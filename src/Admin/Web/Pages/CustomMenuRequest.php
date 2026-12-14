<?php

namespace Faoxima\Admin\Web\Pages;

use Faoxima\Orders\Discounts\AutoDiscountRules;
use Faoxima\Telegram\Keyboard\CustomMenuSettings;
use PDO;
use RuntimeException;
use Throwable;

final class CustomMenuRequest
{
    public static function handle(
        $pdo,
        &$config,
        &$catalog,
        &$entryLabel,
        &$entryStyle,
        &$inLayout,
        &$errors,
        &$saved,
        &$csrfToken,
        &$discountRules,
        &$discountPanels,
        &$discountDraft
    ) {
        \Faoxima\Admin\Web\Support\Csrf::fx_admin_require_access($pdo);
        \Faoxima\Admin\Web\Support\Csrf::fx_csrf_guard();
        $errors = [];
        $saved = ($_GET['saved'] ?? '') === '1';
        $catalog = CustomMenuSettings::optionCatalog();
        $layoutJson = self::layoutJson($pdo);
        $discountPanels = $pdo->query("SELECT code_panel, name_panel FROM marzban_panel WHERE code_panel IS NOT NULL AND code_panel <> '' ORDER BY (position = 0), position, id")->fetchAll(PDO::FETCH_KEY_PAIR);
        $discountRules = self::volumeRules($pdo);
        $discountId = filter_var($_GET['discount'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $discountDraft = $discountRules[$discountId] ?? ['id' => 0, 'min_volume' => '', 'percent' => '', 'panels' => [], 'status' => true];
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            \Faoxima\Admin\Web\Support\Csrf::fx_admin_require_access($pdo, ['administrator'], $GLOBALS['adminnumber'] ?? null);
            if (($_POST['action'] ?? '') === 'save_volume_discount') {
                $errors = self::saveVolumeRule($pdo, $_POST, $discountRules, $discountPanels, $discountDraft);
                if ($errors === []) {
                    header('Location: custom_menu.php?volume_saved=1#cm-volume-discounts');
                    exit;
                }
            } else {
                $result = self::parse($_POST, $catalog, $layoutJson);
                if ($result['errors'] === []) {
                    try {
                        self::persist($pdo, $result['config'], $result['label']);
                        header('Location: custom_menu.php?saved=1');
                        exit;
                    } catch (Throwable $e) {
                        error_log('[custom_menu] save failed: ' . $e->getMessage());
                        $result['errors'][] = 'ذخیره‌سازی انجام نشد؛ جزئیات در لاگ سرور ثبت شد.';
                    }
                }
                $errors = $result['errors'];
                $config = $result['config'];
                $entryLabel = $result['label'];
                $entryStyle = $result['config']['entry_style'];
                $inLayout = CustomMenuSettings::layoutHasEntry($layoutJson);
                $csrfToken = \Faoxima\Admin\Web\Support\Csrf::fx_csrf_token();
                return true;
            }
        }
        $config = CustomMenuSettings::loadFrom($pdo);
        $entryLabel = self::storedLabel($pdo);
        $inLayout = CustomMenuSettings::layoutHasEntry($layoutJson);
        $entryStyle = CustomMenuSettings::layoutEntryStyle($layoutJson) ?? $config['entry_style'];
        $csrfToken = \Faoxima\Admin\Web\Support\Csrf::fx_csrf_token();
        return true;
    }

    private static function volumeRules(PDO $pdo): array
    {
        $rules = [];
        foreach (AutoDiscountRules::all($pdo) as $rule) {
            if ($rule['sections'] === ['buy'] && $rule['plan_scope'] === 'custom'
                && $rule['basis'] === 'data' && $rule['min_volume'] > 0) {
                $rules[$rule['id']] = $rule;
            }
        }
        uasort($rules, static fn (array $a, array $b): int => $a['min_volume'] <=> $b['min_volume']);
        return $rules;
    }

    private static function saveVolumeRule(PDO $pdo, array $post, array $existing, array $panelNames, array &$draft): array
    {
        $id = filter_var($post['discount_id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($id === false || ($id > 0 && !isset($existing[$id]))) {
            return ['پلهٔ تخفیف موردنظر پیدا نشد.'];
        }
        $panels = array_values(array_filter(is_array($post['discount_panels'] ?? null) ? $post['discount_panels'] : [], 'is_string'));
        $minimum = is_string($post['discount_volume'] ?? null) ? $post['discount_volume'] : '';
        $percent = is_string($post['discount_percent'] ?? null) ? $post['discount_percent'] : '';
        $draft = ['id' => $id, 'min_volume' => $minimum, 'percent' => $percent, 'panels' => $panels, 'status' => !empty($post['discount_enabled'])];
        $volume = AutoDiscountRules::parseVolume($minimum);
        if ($volume === null || $volume === 0) {
            return ['حداقل حجم را به گیگابایت و بزرگ‌تر از صفر وارد کنید.'];
        }
        if (array_diff($panels, array_keys($panelNames))) {
            return ['یکی از پنل‌های انتخاب‌شده معتبر نیست.'];
        }
        $result = AutoDiscountRules::normalizeInput([
            'title' => $existing[$id]['title'] ?? 'تخفیف حجمی سرویس دلخواه',
            'sections' => 'buy',
            'plan_scope' => 'custom',
            'basis' => 'data',
            'min_volume' => $volume,
            'percent' => $percent,
            'panel_scope' => $panels === [] ? 'all' : 'selected',
            'panels' => implode(',', $panels),
            'status' => $draft['status'],
        ], [], array_keys($panelNames));
        if ($result['errors'] !== []) {
            return $result['errors'];
        }
        try {
            if (AutoDiscountRules::save($pdo, $result['rule'], $id)) {
                return [];
            }
        } catch (Throwable $error) {
            error_log('[custom_menu] volume discount: ' . $error->getMessage());
        }
        return ['ذخیرهٔ پلهٔ تخفیف انجام نشد.'];
    }

    private static function layoutJson(PDO $pdo): string
    {
        $stmt = $pdo->query('SELECT keyboardmain FROM setting LIMIT 1');
        $value = $stmt ? $stmt->fetchColumn() : false;
        return is_string($value) ? $value : '';
    }

    private static function storedLabel(PDO $pdo): string
    {
        $stmt = $pdo->prepare('SELECT text FROM textbot WHERE id_text = ? LIMIT 1');
        $stmt->execute([CustomMenuSettings::ENTRY_KEY]);
        $value = $stmt->fetchColumn();
        return is_string($value) && trim($value) !== '' ? $value : CustomMenuSettings::ENTRY_DEFAULT;
    }

    private static function parse(array $post, array $catalog, string $layoutJson): array
    {
        $errors = [];
        $current = CustomMenuSettings::normalize(null);
        $config = [
            'enabled' => !empty($post['enabled']),
            'show_panels' => !empty($post['show_panels']),
            'auto_panel_colors' => !empty($post['auto_panel_colors']),
            'show_advanced' => !empty($post['show_advanced']),
            'show_savings' => !empty($post['show_savings']),
            'entry_style' => in_array($post['entry_style'] ?? null, CustomMenuSettings::STYLES, true) ? $post['entry_style'] : 'none',
            'day_presets' => $current['day_presets'],
            'gb_presets' => $current['gb_presets'],
            'buy_styles' => is_array($post['buy_styles'] ?? null) ? $post['buy_styles'] : [],
            'options' => [],
        ];
        $label = is_string($post['entry_label'] ?? null) ? $post['entry_label'] : '';
        $labelError = CustomMenuSettings::labelError($label);
        if ($labelError === null && \Faoxima\Admin\Web\Support\TextbotEdge::fx_textbot_edge_violation(CustomMenuSettings::ENTRY_KEY, $label) !== '') {
            $labelError = \Faoxima\Admin\Web\Support\TextbotEdge::fx_textbot_edge_error_message();
        }
        if ($labelError === null && self::labelTaken($label, $layoutJson)) {
            $labelError = 'این نام با نام یکی دیگر از دکمه‌های منوی اصلی یکسان است؛ نام متفاوتی انتخاب کنید.';
        }
        if ($labelError !== null) {
            $errors[] = 'نام دکمهٔ ورود: ' . $labelError;
        }
        foreach (['day_presets' => 'مقادیر پیش‌فرض روز', 'gb_presets' => 'مقادیر پیش‌فرض حجم'] as $key => $title) {
            $allowZero = $key === 'day_presets';
            $parsed = CustomMenuSettings::parsePresets((string) ($post[$key] ?? ''), $current[$key], $allowZero);
            if ($parsed === null) {
                $errors[] = $title . ' باید حداکثر ' . CustomMenuSettings::MAX_PRESETS . ' عدد صحیح ' . ($allowZero ? 'از صفر' : 'از یک') . ' تا ' . CustomMenuSettings::MAX_PRESET_VALUE . ' و جداشده با کاما باشد.';
            } else {
                $config[$key] = $parsed;
            }
        }
        $order = is_array($post['opt_id'] ?? null) ? $post['opt_id'] : [];
        $enabled = is_array($post['opt_enabled'] ?? null) ? $post['opt_enabled'] : [];
        $labels = is_array($post['opt_label'] ?? null) ? $post['opt_label'] : [];
        $styles = is_array($post['opt_style'] ?? null) ? $post['opt_style'] : [];
        $seen = [];
        foreach ($order as $id) {
            $id = is_string($id) ? $id : '';
            if (!isset($catalog[$id]) || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $optionLabel = is_string($labels[$id] ?? null) ? trim($labels[$id]) : '';
            if ($optionLabel === '') {
                $optionLabel = $catalog[$id]['label'];
            }
            $optionError = CustomMenuSettings::labelError($optionLabel);
            if ($optionError !== null) {
                $errors[] = 'گزینهٔ «' . $catalog[$id]['title'] . '»: ' . $optionError;
                $optionLabel = $catalog[$id]['label'];
            }
            $config['options'][] = [
                'id' => $id,
                'enabled' => !empty($enabled[$id]),
                'label' => $optionLabel,
                'style' => in_array($styles[$id] ?? null, CustomMenuSettings::STYLES, true) ? $styles[$id] : 'none',
            ];
        }
        $config = CustomMenuSettings::normalize($config);
        if ($config['enabled']) {
            $any = false;
            foreach ($config['options'] as $option) {
                $any = $any || !empty($option['enabled']);
            }
            if (!$any) {
                $errors[] = 'برای فعال‌سازی منوی سفارشی حداقل یک گزینه را فعال کنید.';
            }
        }
        return ['errors' => $errors, 'config' => $config, 'label' => $label];
    }

    private static function labelTaken(string $label, string $layoutJson): bool
    {
        $normalized = \Faoxima\Telegram\Keyboard\CustomLinkButtons::normalizeLabel($label);
        foreach (\Faoxima\Telegram\Keyboard\CustomLinkButtons::builtinLabels() as $key => $value) {
            if ($key !== CustomMenuSettings::ENTRY_KEY && $value !== '' && \Faoxima\Telegram\Keyboard\CustomLinkButtons::normalizeLabel($value) === $normalized) {
                return true;
            }
        }
        foreach (\Faoxima\Telegram\Keyboard\CustomLinkButtons::savedLinks($layoutJson) as $link) {
            if (\Faoxima\Telegram\Keyboard\CustomLinkButtons::normalizeLabel($link['label'] ?? '') === $normalized) {
                return true;
            }
        }
        return false;
    }

    private static function persist(PDO $pdo, array $config, string $label): void
    {
        if (!$pdo->beginTransaction()) {
            throw new RuntimeException('transaction_failed');
        }
        try {
            $stmt = $pdo->query('SELECT keyboardmain FROM setting LIMIT 1 FOR UPDATE');
            $layoutJson = $stmt ? $stmt->fetchColumn() : false;
            $layoutJson = is_string($layoutJson) ? $layoutJson : '';
            $layout = CustomMenuSettings::syncLayout($layoutJson, $config['entry_style']);
            CustomMenuSettings::store($pdo, $config);
            $text = $pdo->prepare('INSERT INTO textbot (id_text, text) VALUES (?, ?) ON DUPLICATE KEY UPDATE text = VALUES(text)');
            $text->execute([CustomMenuSettings::ENTRY_KEY, $label]);
            if ($layout !== null && $layout !== $layoutJson) {
                $update = $pdo->prepare('UPDATE setting SET keyboardmain = ?');
                $update->execute([$layout]);
            }
            if (!$pdo->commit()) {
                throw new RuntimeException('commit_failed');
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        foreach (['PaySetting', 'textbot', 'setting'] as $table) {
            try {
                \Faoxima\Core\Database\SelectCache::clearSelectCache($table);
                \Faoxima\Core\Database\SelectCache::faoxima_bust_bot_selectcache($table);
            } catch (Throwable $e) {
                error_log('[custom_menu] cache bust: ' . $e->getMessage());
            }
        }
    }
}

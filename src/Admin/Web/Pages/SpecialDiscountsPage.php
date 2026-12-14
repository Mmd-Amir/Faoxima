<?php

namespace Faoxima\Admin\Web\Pages;

use Faoxima\Orders\Discounts\AutoDiscountRules;
use PDO;

final class SpecialDiscountsPage
{
    public static function options(PDO $pdo): array
    {
        $products = $pdo->query("SELECT id, name_product, Location FROM product ORDER BY (position = 0) ASC, position ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $panels = $pdo->query("SELECT code_panel, name_panel FROM marzban_panel WHERE code_panel IS NOT NULL AND code_panel <> '' ORDER BY (position = 0) ASC, position ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return ['products' => $products, 'panels' => $panels];
    }

    public static function handlePost(PDO $pdo, array $post, array $options): void
    {
        $action = (string) ($post['_action'] ?? '');
        $id = (int) ($post['id'] ?? 0);
        $result = 'error';
        if ($action === 'save') {
            $normalized = AutoDiscountRules::normalizeInput(
                $post,
                array_map(static fn ($row) => (int) $row['id'], $options['products']),
                array_map(static fn ($row) => (string) $row['code_panel'], $options['panels'])
            );
            if ($normalized['errors']) {
                $_SESSION['special_discounts_errors'] = $normalized['errors'];
                $result = 'invalid';
            } else {
                $result = AutoDiscountRules::save($pdo, $normalized['rule'], $id) ? ($id > 0 ? 'updated' : 'created') : 'error';
            }
        } elseif ($action === 'toggle') {
            $result = AutoDiscountRules::setStatus($pdo, $id, ($post['status'] ?? '') === '1') ? 'updated' : 'error';
        } elseif ($action === 'delete') {
            $result = AutoDiscountRules::delete($pdo, $id) ? 'deleted' : 'error';
        }
        header('Location: special_discounts.php?r=' . rawurlencode($result));
        exit;
    }

    public static function flash(string $result): ?array
    {
        $messages = [
            'created' => ['success', 'تخفیف ویژه ثبت شد.'],
            'updated' => ['success', 'تخفیف ویژه به‌روزرسانی شد.'],
            'deleted' => ['success', 'تخفیف ویژه حذف شد.'],
            'error' => ['error', 'ذخیره‌سازی انجام نشد؛ جزئیات در لاگ سرور ثبت شد.'],
        ];
        if ($result === 'invalid') {
            $errors = $_SESSION['special_discounts_errors'] ?? [];
            unset($_SESSION['special_discounts_errors']);
            return ['error', $errors ? implode(' ', array_map('strval', $errors)) : 'اطلاعات واردشده معتبر نیست.'];
        }
        return $messages[$result] ?? null;
    }

    public static function sectionLabels(array $rule): string
    {
        if (in_array('all', $rule['sections'], true)) {
            return 'همه بخش‌ها';
        }
        $labels = [];
        foreach ($rule['sections'] as $section) {
            if (isset(AutoDiscountRules::SECTIONS[$section])) {
                $labels[] = AutoDiscountRules::SECTIONS[$section];
            }
        }
        return implode('، ', $labels);
    }

    public static function targetSummary(array $rule, array $options): array
    {
        $productNames = [];
        foreach ($options['products'] as $row) {
            $productNames[(int) $row['id']] = (string) $row['name_product'];
        }
        $panelNames = [];
        foreach ($options['panels'] as $row) {
            $panelNames[(string) $row['code_panel']] = (string) $row['name_panel'];
        }
        $all = in_array('all', $rule['sections'], true);
        $plans = $all || in_array('buy', $rule['sections'], true) || in_array('extend', $rule['sections'], true);
        $extras = $all || in_array('volume', $rule['sections'], true) || in_array('time', $rule['sections'], true);
        $lines = [];
        if ($plans && $rule['plan_scope'] !== 'custom') {
            $lines[] = 'پلن‌های کاتالوگ: ' . ($rule['product_scope'] === 'all' ? 'همه محصولات' : implode('، ', array_map(static fn ($id) => $productNames[$id] ?? ('#' . $id), $rule['products'])));
        }
        if (($plans && $rule['plan_scope'] !== 'catalog') || $extras) {
            $label = $plans && $rule['plan_scope'] !== 'catalog' ? ($extras ? 'سرویس دلخواه و افزودنی‌ها' : 'سرویس دلخواه') : 'حجم و زمان اضافه';
            $lines[] = $label . ': ' . ($rule['panel_scope'] === 'all' ? 'همه پنل‌ها' : implode('، ', array_map(static fn ($code) => $panelNames[$code] ?? $code, $rule['panels'])));
        }
        if ((int) ($rule['min_volume'] ?? 0) > 0) {
            $lines[] = 'حداقل حجم: ' . number_format((int) $rule['min_volume']) . ' گیگ';
        }
        if (($rule['basis'] ?? 'total') === 'data') {
            $lines[] = 'مبنا: ' . AutoDiscountRules::BASES['data'];
        }
        return $lines;
    }
}

<?php

namespace Faoxima\Orders\Discounts;

use Faoxima\Orders\Pricing\ExchangePricing;
use PDO;
use Throwable;

final class ProductDiscount
{
    public const MIN_PERCENT = 1;
    public const MAX_PERCENT = 99;
    public const INVOICE_ANCHOR_PATTERN = '~سفارش(?:\s|\x{00A0}|&nbsp;|\x{200C})+شما(?:\s|\x{00A0}|&nbsp;|\x{200C})+[آا]ماده(?:\s|\x{00A0}|&nbsp;|\x{200C})+(?:ی(?:\s|\x{00A0}|&nbsp;|\x{200C})+)?پرداخت~u';
    public const INVOICE_DISCOUNT_LINE = '🏷 قیمت پایه <del>{base_price} تومان</del> · 🔥 تخفیف ویژه {discount_percent}٪';

    private static array $columnMemo = [];

    public static function parsePercent($raw): ?int
    {
        if (is_int($raw)) {
            $text = (string) $raw;
        } elseif (is_string($raw)) {
            $text = trim(strtr($raw, [
                '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
                '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
                '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
                '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
                '%' => '', '٪' => '', ' ' => '',
            ]));
        } else {
            return null;
        }
        if (!preg_match('/^\d{1,3}$/', $text)) {
            return null;
        }
        $percent = (int) $text;
        return ($percent >= self::MIN_PERCENT && $percent <= self::MAX_PERCENT) ? $percent : null;
    }

    public static function percentOf($product): int
    {
        if (!is_array($product) || !array_key_exists('discount_percent', $product)) {
            return 0;
        }
        $raw = trim((string) $product['discount_percent']);
        if (!preg_match('/^\d{1,3}$/', $raw)) {
            return 0;
        }
        $percent = (int) $raw;
        return ($percent >= self::MIN_PERCENT && $percent <= self::MAX_PERCENT) ? $percent : 0;
    }

    public static function discountedPrice($price, int $percent): int
    {
        $value = is_numeric($price) ? (float) $price : 0.0;
        if (!is_finite($value) || $value <= 0) {
            return 0;
        }
        if ($percent < self::MIN_PERCENT || $percent > self::MAX_PERCENT) {
            return (int) round($value);
        }
        return (int) round(($value * (100 - $percent)) / 100);
    }

    public static function payable($price, int $percent): bool
    {
        return self::discountedPrice($price, $percent) >= 1;
    }

    public static function regularPrice(array $product, array $panel, $userDiscount, int $quantity = 1)
    {
        $total = (float) ($product['price_product'] ?? 0) * max(1, $quantity);
        return ExchangePricing::fxFinalizeAmount(ExchangePricing::fxApplyUserDiscount($total, (int) $userDiscount), $panel, 'product');
    }

    public static function percentFor(string $section, array $panel, ?array $product = null): int
    {
        $percent = AutoDiscountRules::bestPercent(
            $section,
            $product === null ? 'custom' : 'catalog',
            $product === null ? 0 : (int) ($product['id'] ?? 0),
            (string) ($panel['code_panel'] ?? '')
        );
        if ($section === 'buy' && $product !== null) {
            $percent = max($percent, self::percentOf($product));
        }
        return $percent;
    }

    public static function breakdown(string $section, $subtotal, ?array $product = null, int $quantity = 1, ?array $breakdown = null): array
    {
        $volume = null;
        $data = null;
        if (is_array($breakdown)) {
            $volume = isset($breakdown['volume']) && is_numeric($breakdown['volume']) ? (int) $breakdown['volume'] : null;
            $data = isset($breakdown['data']) && is_numeric($breakdown['data']) ? (float) $breakdown['data'] : null;
        } elseif ($section === 'volume') {
            $volume = max(1, $quantity);
            $data = is_numeric($subtotal) ? (float) $subtotal : null;
        } elseif ($product !== null && is_numeric($product['Volume_constraint'] ?? null) && (int) $product['Volume_constraint'] > 0) {
            $volume = (int) $product['Volume_constraint'];
        }
        return ['volume' => $volume, 'data' => $data];
    }

    public static function offerFor(string $section, array $panel, ?array $product, float $total, array $basis): array
    {
        $offer = AutoDiscountRules::bestOffer(
            $section,
            $product === null ? 'custom' : 'catalog',
            $product === null ? 0 : (int) ($product['id'] ?? 0),
            (string) ($panel['code_panel'] ?? ''),
            $basis['volume'] ?? null,
            $total,
            $basis['data'] ?? null
        );
        if ($section === 'buy' && $product !== null) {
            $own = self::percentOf($product);
            if ($own > 0 && $total * $own / 100 >= $offer['amount']) {
                $offer = ['percent' => $own, 'basis' => 'total', 'base' => $total, 'amount' => $total * $own / 100];
            }
        }
        return $offer;
    }

    public static function resolveFor(string $section, array $panel, $kinds, $subtotal, $regularFinal, ?array $product = null, int $quantity = 1, ?array $breakdown = null): array
    {
        $list = ExchangePricing::fxFinalizeAmount(is_numeric($subtotal) ? (float) $subtotal : 0.0, $panel, $kinds);
        $listValue = is_numeric($list) ? (float) $list : 0.0;
        $offer = self::offerFor($section, $panel, $product, $listValue, self::breakdown($section, $subtotal, $product, $quantity, $breakdown));
        $percent = (int) $offer['percent'];
        $result = [
            'applied' => false,
            'section' => $section,
            'percent' => 0,
            'offered_percent' => $percent,
            'quantity' => max(1, $quantity),
            'list_price' => $list,
            'final_price' => $regularFinal,
            'discount_amount' => 0,
        ];
        if ($offer['basis'] === 'data') {
            $result['basis'] = 'data';
        }
        if ($percent === 0 || !is_numeric($list) || (float) $list <= 0) {
            return $result;
        }
        $discounted = $offer['basis'] === 'data'
            ? (int) round($listValue - ($offer['base'] * $percent / 100))
            : self::discountedPrice($list, $percent);
        if ($discounted < 1) {
            return $result;
        }
        $final = ExchangePricing::fxFinalizeAmount($discounted, $panel, $kinds);
        if (!is_numeric($final) || (float) $final < 1 || (float) $final >= (float) $list) {
            return $result;
        }
        if (is_numeric($regularFinal) && (float) $final > (float) $regularFinal) {
            return $result;
        }
        $result['applied'] = true;
        $result['percent'] = $percent;
        $result['final_price'] = $final;
        $result['discount_amount'] = (float) $list - (float) $final;
        return $result;
    }

    public static function resolve(array $product, array $panel, $regularFinal, int $quantity = 1): array
    {
        $quantity = max(1, $quantity);
        $unit = is_numeric($product['price_product'] ?? null) ? (float) $product['price_product'] : 0.0;
        return self::resolveFor('buy', $panel, 'product', $unit * $quantity, $regularFinal, $product, $quantity);
    }

    public static function snapshot(array $resolution): ?array
    {
        if (empty($resolution['applied'])) {
            return null;
        }
        $snapshot = [
            'percent' => (int) $resolution['percent'],
            'section' => (string) ($resolution['section'] ?? 'buy'),
            'quantity' => (int) $resolution['quantity'],
            'list_price' => (float) $resolution['list_price'],
            'final_price' => (float) $resolution['final_price'],
            'discount_amount' => (float) $resolution['discount_amount'],
        ];
        if (($resolution['basis'] ?? 'total') === 'data') {
            $snapshot['basis'] = 'data';
        }
        return $snapshot;
    }

    public static function quoteKey(string $flow, string $reference): string
    {
        return ExchangePricing::fxQuoteContextKey('pd_' . $flow, $reference);
    }

    public static function storeQuote($userId, string $key, array $resolution, array $panel, $kinds = 'product'): bool
    {
        $meta = ['pct' => (int) $resolution['percent']];
        $context = ExchangePricing::fxContext($panel, $kinds);
        if ($context !== null) {
            $meta['f'] = ExchangePricing::fxContextFingerprint($context);
        }
        return ExchangePricing::fxQuotePut($userId, $key, $resolution['final_price'], $meta);
    }

    public static function quoteChanged($userId, string $key, array $resolution, array $panel, $kinds = 'product'): bool
    {
        $quote = ExchangePricing::fxQuoteGet($userId, $key);
        if ($quote === null) {
            return !empty($resolution['applied']);
        }
        if ($quote['amount'] !== (int) round((float) $resolution['final_price'])) {
            return true;
        }
        if ((int) ($quote['meta']['pct'] ?? 0) !== (int) $resolution['percent']) {
            return true;
        }
        $context = ExchangePricing::fxContext($panel, $kinds);
        if ($context !== null && !hash_equals(ExchangePricing::fxContextFingerprint($context), (string) ($quote['meta']['f'] ?? ''))) {
            return true;
        }
        return false;
    }

    public static function columnExists(PDO $pdo, string $table, string $column): bool
    {
        $table = preg_replace('/[^A-Za-z0-9_]/', '', $table);
        $column = preg_replace('/[^A-Za-z0-9_]/', '', $column);
        $key = $table . '.' . $column;
        if (!empty(self::$columnMemo[$key])) {
            return true;
        }
        try {
            $stmt = $pdo->query("SHOW COLUMNS FROM `{$table}` LIKE " . $pdo->quote($column));
            $exists = $stmt !== false && $stmt->fetch(PDO::FETCH_ASSOC) !== false;
        } catch (Throwable $e) {
            $exists = false;
        }
        if ($exists) {
            self::$columnMemo[$key] = true;
        }
        return $exists;
    }

    public static function productColumnReady(?PDO $pdo = null): bool
    {
        $pdo = $pdo ?: ExchangePricing::fxPdo();
        return $pdo instanceof PDO && self::columnExists($pdo, 'product', 'discount_percent');
    }

    public static function ensureSchema(PDO $pdo): bool
    {
        $columns = [
            ['product', 'discount_percent', 'TINYINT UNSIGNED NOT NULL DEFAULT 0'],
            ['product', 'discount_updated_at', 'INT UNSIGNED NOT NULL DEFAULT 0'],
        ];
        foreach ($columns as [$table, $column, $definition]) {
            if (self::columnExists($pdo, $table, $column)) {
                continue;
            }
            try {
                $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
            } catch (Throwable $e) {
                if (stripos($e->getMessage(), 'Duplicate column') === false) {
                    error_log('[product_discount] schema: ' . $e->getMessage());
                }
            }
            self::columnExists($pdo, $table, $column);
        }
        return self::columnExists($pdo, 'product', 'discount_percent');
    }

    public static function recordOnInvoice(string $idInvoice, int $percent, $listPrice, $finalPrice): void
    {
        if ($idInvoice === '' || $percent < self::MIN_PERCENT || $percent > self::MAX_PERCENT) {
            return;
        }
        $pdo = ExchangePricing::fxPdo();
        if (!($pdo instanceof PDO)) {
            return;
        }
        $sets = [];
        $params = [];
        if (self::columnExists($pdo, 'invoice', 'price_before_discount')) {
            $sets[] = 'price_before_discount = ?';
            $params[] = (string) $listPrice;
        }
        if (self::columnExists($pdo, 'invoice', 'discount_amount')) {
            $sets[] = 'discount_amount = ?';
            $params[] = (string) max(0, (float) $listPrice - (float) $finalPrice);
        }
        if (self::columnExists($pdo, 'invoice', 'product_discount_percent')) {
            $sets[] = 'product_discount_percent = ?';
            $params[] = $percent;
        }
        if (!$sets) {
            return;
        }
        $params[] = $idInvoice;
        try {
            $pdo->prepare('UPDATE invoice SET ' . implode(', ', $sets) . ' WHERE id_invoice = ?')->execute($params);
            if (method_exists(\Faoxima\Core\Database\SelectCache::class, 'clearSelectCache')) {
                \Faoxima\Core\Database\SelectCache::clearSelectCache('invoice');
            }
        } catch (Throwable $e) {
            error_log('[product_discount] invoice record failed for ' . $idInvoice . ': ' . $e->getMessage());
        }
    }

    public static function apiFields(array $resolution): array
    {
        $applied = !empty($resolution['applied']);
        return [
            'regular_price' => (float) $resolution['list_price'],
            'discount_percent' => $applied ? (int) $resolution['percent'] : 0,
            'auto_discount' => $applied,
        ];
    }

    public static function telegramSummary(array $resolution): string
    {
        if (empty($resolution['applied'])) {
            return '';
        }
        return "\n" . \Faoxima\Telegram\Support\MessageTemplates::get('service_preview_product_discount', [
            'base' => number_format((float) $resolution['list_price']),
            'percent' => (int) $resolution['percent'],
            'final' => number_format((float) $resolution['final_price']),
        ]) . self::dataDiscountNote($resolution);
    }

    private static function dataDiscountNote(array $resolution): string
    {
        if (($resolution['basis'] ?? 'total') !== 'data') {
            return '';
        }
        return "\n" . \Faoxima\Telegram\Support\MessageTemplates::get('service_preview_data_discount_note', [
            'savings' => number_format((float) $resolution['discount_amount']),
        ]);
    }

    public static function templateVariables(): array
    {
        return [
            'base_price' => 'قیمت پایه پیش از تخفیف ویژه؛ سطر حاوی آن فقط با تخفیف ویژه نمایش داده می‌شود',
            'discount_percent' => 'درصد تخفیف ویژه؛ سطر حاوی آن فقط با تخفیف ویژه نمایش داده می‌شود',
        ];
    }

    public static function renderTemplate(string $template, array $resolution): string
    {
        if (!preg_match('~\{(?:base_price|discount_percent)\}~', $template)) {
            return $template;
        }
        if (!empty($resolution['applied'])) {
            return strtr($template, [
                '{base_price}' => number_format((float) $resolution['list_price']),
                '{discount_percent}' => (string) (int) $resolution['percent'],
            ]) . self::dataDiscountNote($resolution);
        }
        return self::removeLines($template, '~\{(?:base_price|discount_percent)\}~');
    }

    public static function insertInvoiceDiscountLine(string $text, ?string $separator = null): ?array
    {
        if (preg_match('~\{(?:base_price|discount_percent)\}~', $text)) {
            return null;
        }
        if (!preg_match(self::INVOICE_ANCHOR_PATTERN, $text, $anchor, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $position = (int) $anchor[0][1];
        $start = 0;
        $boundary = null;
        if (preg_match_all('~<br\s*/?>|\r\n|\n|\r|<(?:td|th|p|div|li|blockquote|h[1-6]|caption|summary)\b[^>]*>~i', substr($text, 0, $position), $matches, PREG_OFFSET_CAPTURE) && $matches[0]) {
            $last = end($matches[0]);
            $boundary = (string) $last[0];
            $start = (int) $last[1] + strlen($boundary);
        }
        if ($separator === null) {
            if ($boundary !== null) {
                $separator = preg_match('~^(?:\r\n|\n|\r)$~', $boundary) ? "\n" : '<br>';
            } else {
                $separator = preg_match('~<(?:table|br|p|td)\b|<!--\s*rxrtl~i', $text) ? '<br>' : "\n";
            }
        }
        return [
            'text' => substr($text, 0, $start) . self::INVOICE_DISCOUNT_LINE . $separator . substr($text, $start),
            'separator' => $separator,
        ];
    }

    public static function upgradeInvoiceTemplate(PDO $pdo): ?string
    {
        $flagKey = \Faoxima\Admin\Web\Support\TextbotEdge::fx_textbot_rich_prefix() . '__upgrade.text_pishinvoice_discount';
        $upgraded = null;
        try {
            $flag = $pdo->prepare('SELECT 1 FROM textbot WHERE id_text = ? LIMIT 1');
            $flag->execute([$flagKey]);
            if ($flag->fetchColumn() !== false) {
                return null;
            }
            if (\Faoxima\Core\Database\TextbotTemporary::activeSession($pdo) !== null) {
                return null;
            }
            $select = $pdo->prepare('SELECT text FROM textbot WHERE id_text = ? LIMIT 1');
            $select->execute(['text_pishinvoice']);
            $current = $select->fetchColumn();
            if (!is_string($current)) {
                return null;
            }
            if (!preg_match('~\{(?:base_price|discount_percent)\}~', $current)) {
                $result = self::insertInvoiceDiscountLine($current);
                if ($result === null) {
                    return null;
                }
                $update = $pdo->prepare('UPDATE textbot SET text = ? WHERE id_text = ? AND text = ?');
                $update->execute([$result['text'], 'text_pishinvoice', $current]);
                if ($update->rowCount() !== 1) {
                    return null;
                }
                $upgraded = $result['text'];
                self::syncInvoiceRichState($pdo, $current, $result);
            }
            $pdo->prepare('INSERT IGNORE INTO textbot (id_text, text) VALUES (?, ?)')->execute([$flagKey, '1']);
            \Faoxima\Core\Database\TextbotTemporary::bustCaches();
        } catch (Throwable $e) {
            error_log('[product_discount] invoice template upgrade: ' . $e->getMessage());
        }
        return $upgraded;
    }

    private static function syncInvoiceRichState(PDO $pdo, string $previousText, array $result): void
    {
        $key = \Faoxima\Admin\Web\Support\TextbotEdge::fx_textbot_rich_prefix() . 'text_pishinvoice';
        $select = $pdo->prepare('SELECT text FROM textbot WHERE id_text = ? LIMIT 1');
        $select->execute([$key]);
        $raw = $select->fetchColumn();
        if (!is_string($raw) || $raw === '') {
            return;
        }
        $state = json_decode(\Faoxima\Admin\Web\Support\TextbotEdge::fx_textbot_rich_state_decode_storage($raw), true);
        if (!is_array($state) || !isset($state['blocks']) || !is_array($state['blocks'])) {
            return;
        }
        $normalize = static function (string $html): string {
            $html = trim(str_replace(["\r\n", "\r"], "\n", $html));
            return trim((string) preg_replace('~^\s*<!--\s*rxrtl:[01]\s*-->\s*~i', '', $html));
        };
        if ($normalize((string) ($state['html'] ?? '')) !== $normalize($previousText)) {
            return;
        }
        $changed = false;
        foreach ($state['blocks'] as &$block) {
            if (!is_array($block)) {
                continue;
            }
            if (($block['type'] ?? '') === 'table' && isset($block['rows']) && is_array($block['rows'])) {
                foreach ($block['rows'] as &$row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    foreach ($row as &$cell) {
                        if (!$changed && is_array($cell) && isset($cell['html']) && is_string($cell['html'])) {
                            $inserted = self::insertInvoiceDiscountLine($cell['html'], $result['separator']);
                            if ($inserted !== null) {
                                $cell['html'] = $inserted['text'];
                                $changed = true;
                            }
                        }
                    }
                    unset($cell);
                }
                unset($row);
            } elseif (!$changed && isset($block['html']) && is_string($block['html'])) {
                $inserted = self::insertInvoiceDiscountLine($block['html'], $result['separator']);
                if ($inserted !== null) {
                    $block['html'] = $inserted['text'];
                    $changed = true;
                }
            }
            if ($changed) {
                break;
            }
        }
        unset($block);
        if (!$changed) {
            return;
        }
        $state['html'] = $result['text'];
        $pdo->prepare('UPDATE textbot SET text = ? WHERE id_text = ? AND text = ?')
            ->execute([\Faoxima\Admin\Web\Support\TextbotEdge::fx_textbot_rich_state_encode($state), $key, $raw]);
    }

    public static function renderDiscountList(string $text, array $items): string
    {
        if (strpos($text, '{discounted_products}') === false) {
            return $text;
        }
        $lines = [];
        foreach ($items as $item) {
            $line = \Faoxima\Telegram\Support\MessageTemplates::get('service_plan_discount_item', [
                'product_name' => (string) ($item['name'] ?? ''),
                'discount_percent' => (int) ($item['percent'] ?? 0),
            ]);
            if (trim($line) !== '') {
                $lines[] = $line;
            }
        }
        if (!$lines) {
            return str_replace('{discounted_products}', '', self::removeLines($text, '~\{discounted_products\}~'));
        }
        $heading = \Faoxima\Telegram\Support\MessageTemplates::get('service_plan_discount_heading');
        if (trim($heading) !== '') {
            array_unshift($lines, $heading);
        }
        return str_replace('{discounted_products}', implode("\n", $lines), $text);
    }

    private static function removeLines(string $template, string $pattern): string
    {
        $parts = preg_split('~(<br\s*/?>|\r\n|\n|\r|</?(?:p|div|td|th|tr|table|tbody|thead|tfoot|caption|blockquote|h[1-6]|li|ul|ol|pre|details|summary|aside|figure|figcaption|footer)\b[^>]*>)~i', $template, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (!is_array($parts)) {
            return $template;
        }
        $count = count($parts);
        for ($i = 0; $i < $count; $i += 2) {
            if (!preg_match($pattern, $parts[$i])) {
                continue;
            }
            $parts[$i] = self::unbalancedTags($parts[$i]);
            if (trim($parts[$i]) === '' && $i > 0 && $i + 1 < $count
                && preg_match('~^<(p|div|li|blockquote|h[1-6])\b~i', $parts[$i - 1], $opening)
                && preg_match('~^</' . preg_quote(strtolower($opening[1]), '~') . '\s*>$~i', $parts[$i + 1])) {
                $parts[$i - 1] = '';
                $parts[$i + 1] = '';
                continue;
            }
            $removed = false;
            $j = $i + 1;
            while ($j < $count && self::isLineBreak($parts[$j])) {
                $parts[$j] = '';
                $removed = true;
                if ($j + 2 < $count && trim($parts[$j + 1]) === '' && self::isLineBreak($parts[$j + 2])) {
                    $j += 2;
                    continue;
                }
                break;
            }
            if ($removed) {
                continue;
            }
            $j = $i - 1;
            while ($j >= 0 && self::isLineBreak($parts[$j])) {
                $parts[$j] = '';
                if ($j - 2 >= 0 && trim($parts[$j - 1]) === '' && self::isLineBreak($parts[$j - 2])) {
                    $j -= 2;
                    continue;
                }
                break;
            }
        }
        return implode('', $parts);
    }

    private static function isLineBreak(string $part): bool
    {
        return $part !== '' && preg_match('~^(?:<br\s*/?>|\r\n|\n|\r)$~i', $part) === 1;
    }

    private static function unbalancedTags(string $segment): string
    {
        $tokens = preg_split('~(<[^>]*>)~', $segment, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        if (!is_array($tokens)) {
            return '';
        }
        $keep = [];
        $open = [];
        foreach ($tokens as $index => $token) {
            if (strncmp($token, '<!', 2) === 0) {
                $keep[$index] = $token;
                continue;
            }
            if ($token[0] !== '<' || !preg_match('~^<(/?)([a-zA-Z][\w-]*)~', $token, $match)) {
                continue;
            }
            $name = strtolower($match[2]);
            if ($match[1] === '/') {
                $matched = false;
                for ($k = count($open) - 1; $k >= 0; $k--) {
                    if ($open[$k][0] === $name) {
                        unset($keep[$open[$k][1]]);
                        array_splice($open, $k, 1);
                        $matched = true;
                        break;
                    }
                }
                if (!$matched) {
                    $keep[$index] = $token;
                }
                continue;
            }
            if (substr($token, -2) === '/>' || in_array($name, ['br', 'img', 'hr', 'wbr'], true)) {
                continue;
            }
            $keep[$index] = $token;
            $open[] = [$name, $index];
        }
        ksort($keep);
        return implode('', $keep);
    }

    public static function telegramBeatsCodeNotice(array $resolution): string
    {
        return \Faoxima\Telegram\Support\MessageTemplates::get('service_product_discount_beats_code', [
            'percent' => (int) $resolution['percent'],
        ]);
    }
}

<?php

namespace Faoxima\Admin\Web\Pages;

use PDO;

final class ProducteditRequestHelpers
{
    public static function fx_product_edit_save(PDO $pdo, $product, string $id_product, array $post): array
    {
        $catalog = \Faoxima\Orders\Catalog\ProductCatalog::class;
        $symbolicUsers = $catalog::parseInteger($post['symbolic_limit_users'] ?? '0', 0, $catalog::LIMIT_MAX);

        $draft = [
            'name'       => htmlspecialchars((string) ($post['name_product'] ?? ''), ENT_QUOTES, 'UTF-8'),
            'volume'     => (string) ($post['Volume_constraint'] ?? ''),
            'duration'   => (string) ($post['Service_time'] ?? ''),
            'price'      => (string) ($post['price_product'] ?? ''),
            'panels'     => explode(',', (string) ($post['Location_csv'] ?? '')),
            'group'      => (string) ($post['agent'] ?? ''),
            'categories' => array_merge(
                explode(',', (string) ($post['category_csv'] ?? '')),
                [(string) ($post['category_new'] ?? '')]
            ),
            'ip'         => (string) ($post['ip_limit'] ?? '0'),
            'hwid'       => (string) ($post['hwid_limit'] ?? '0'),
            'sym_on'     => !empty($post['symbolic_limit_enabled']) && $symbolicUsers !== null && $symbolicUsers > 0,
            'sym_users'  => $symbolicUsers ?? (string) ($post['symbolic_limit_users'] ?? '0'),
            'note'       => htmlspecialchars((string) ($post['note'] ?? ''), ENT_QUOTES, 'UTF-8'),
        ];

        $result = $catalog::save($pdo, $draft, (int) $id_product);
        if (!empty($result['ok'])) {
            if (array_key_exists('connector_plan', $post)) {
                self::fx_product_edit_save_connector_plan($pdo, (int) $id_product, (string) $post['connector_plan'], $draft['panels']);
            }
            return [false, ''];
        }

        $message = (string) $result['message'];
        foreach ((array) $result['errors'] as $error) {
            if (($error['code'] ?? '') === 'duplicate') {
                $message = 'نام محصول تکراری است.';
                break;
            }
        }
        return [true, htmlspecialchars($message, ENT_QUOTES, 'UTF-8')];
    }

    private static function fx_product_edit_save_connector_plan(PDO $pdo, int $productId, string $plan, array $panels): void
    {
        $plan = trim($plan);
        $names = array_values(array_filter(array_map('trim', $panels), static function ($name) {
            return $name !== '' && $name !== '/all';
        }));
        if (empty($names) || count($names) !== count(array_filter(array_map('trim', $panels), static function ($name) {
            return $name !== '';
        }))) {
            return;
        }
        if ($plan !== '' && !\Faoxima\Services\Panels\Drivers\Connector::validPlanId($plan)) {
            return;
        }
        $types = $pdo->prepare('SELECT type FROM marzban_panel WHERE name_panel = ?');
        foreach ($names as $name) {
            $types->execute([$name]);
            if ((string) $types->fetchColumn() !== 'connector') {
                return;
            }
        }
        $update = $pdo->prepare('UPDATE product SET inbounds = ? WHERE id = ?');
        $update->execute([$plan === '' ? null : $plan, $productId]);
        if (method_exists(\Faoxima\Core\Database\SelectCache::class, 'clearSelectCache')) {
            \Faoxima\Core\Database\SelectCache::clearSelectCache('product');
        }
    }
}

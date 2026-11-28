<?php

namespace Faoxima\Admin\Web\Pages;

use PDO;

final class ProductPage
{
    public static function fail2ban(PDO $pdo, string $panelName): array
    {
        $panelRow = null;
        if ($panelName !== '') {
            $stmtF = $pdo->prepare("SELECT * FROM marzban_panel WHERE name_panel = :n LIMIT 1");
            $stmtF->execute([':n' => $panelName]);
            $panelRow = $stmtF->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        if (!$panelRow || $panelRow['type'] !== 'x-ui_single' || !method_exists(\Faoxima\Services\Panels\Drivers\XuiSingle::class, 'xui_panel_uses_token') || !\Faoxima\Services\Panels\Drivers\XuiSingle::xui_panel_uses_token($panelRow)) {
            return ['ok' => false, 'message' => 'not_applicable'];
        }
        $status = \Faoxima\Services\Panels\Drivers\XuiSingle::xui_fail2ban_status($panelRow);
        if (empty($status['status'])) {
            return ['ok' => false, 'message' => 'unreachable'];
        }
        $data = $status['data'];
        $usable = !empty($data['usable']);
        return ['ok' => true, 'usable' => $usable, 'installed' => !empty($data['installed']), 'enabled' => !empty($data['enabled'])];
    }

    public static function delete(PDO $pdo, int $deleteId): void
    {
        if ($deleteId > 0) {
            $stmt = $pdo->prepare("DELETE FROM product WHERE id = :id");
            $stmt->bindValue(':id', $deleteId, PDO::PARAM_INT);
            $stmt->execute();
        }
    }

    public static function catalog(PDO $pdo, array $queryParams): array
    {
        $prodQ = (trim((string) ($queryParams['q'] ?? '')));
        $prodWhereSql = '1=1';
        $prodParams = [];
        if ($prodQ !== '') {
            $prodLike = '%' . $prodQ . '%';
            $prodWhereSql .= ' AND (id LIKE :pq1 OR name_product LIKE :pq2 OR Location LIKE :pq3 OR category LIKE :pq4)';
            $prodParams[':pq1'] = $prodLike;
            $prodParams[':pq2'] = $prodLike;
            $prodParams[':pq3'] = $prodLike;
            $prodParams[':pq4'] = $prodLike;
        }

        $pg = \Faoxima\Admin\Web\Support\Pagination::fx_paginate($pdo, "SELECT COUNT(*) FROM product WHERE $prodWhereSql", $prodParams, 5, query: $queryParams);
        $query = $pdo->prepare("SELECT * FROM product WHERE $prodWhereSql ORDER BY (position = 0) ASC, position ASC, id ASC LIMIT :perPage OFFSET :offset");
        foreach ($prodParams as $k => $v) $query->bindValue($k, $v, PDO::PARAM_STR);
        $query->bindValue(':perPage', $pg['perPage'], PDO::PARAM_INT);
        $query->bindValue(':offset', $pg['offset'], PDO::PARAM_INT);
        $query->execute();
        $listinvoice = $query->fetchAll();

        \Faoxima\Admin\Web\Support\Ordering::fx_order_ensure_schema($pdo, 'panel');
        \Faoxima\Admin\Web\Support\Ordering::fx_order_ensure_schema($pdo, 'category');
        $query = $pdo->prepare("SELECT * FROM marzban_panel ORDER BY (position = 0) ASC, position ASC, id ASC");
        $query->execute();
        $listpanel = $query->fetchAll();

        $panelTypeMap = [];
        foreach ($listpanel as $panelRow) {
            $panelTypeMap[$panelRow['name_panel']] = $panelRow['type'];
        }

        $catQuery = $pdo->prepare("SELECT remark FROM category ORDER BY (position = 0) ASC, position ASC, id ASC");
        $catQuery->execute();
        $listcategory = $catQuery->fetchAll(PDO::FETCH_COLUMN);

        return [$prodQ, $pg, $listinvoice, $listpanel, $panelTypeMap, $listcategory];
    }

    public static function create(PDO $pdo, array $post, $nameProduct): ?string
    {
        $catalog = \Faoxima\Orders\Catalog\ProductCatalog::class;
        $ipLimit = $catalog::parseInteger($post['ip_limit_product'] ?? '0', 0, $catalog::LIMIT_MAX) ?? 0;
        $hwidLimit = $catalog::parseInteger($post['hwid_limit_product'] ?? '0', 0, $catalog::LIMIT_MAX) ?? 0;
        $symbolicUsers = $catalog::parseInteger($post['symbolic_limit_users'] ?? '0', 0, $catalog::LIMIT_MAX) ?? 0;

        $draft = [
            'name'       => (string) $nameProduct,
            'volume'     => (string) ($post['volume_product'] ?? ''),
            'duration'   => (string) ($post['time_product'] ?? ''),
            'price'      => (string) ($post['price_product'] ?? ''),
            'panels'     => explode(',', (string) ($post['namepanel_csv'] ?? '')),
            'group'      => (string) ($post['agent_product'] ?? ''),
            'categories' => array_merge(
                explode(',', (string) ($post['cetegory_product_csv'] ?? '')),
                [(string) ($post['cetegory_product_new'] ?? '')]
            ),
            'ip'         => $ipLimit,
            'hwid'       => $hwidLimit,
            'sym_on'     => !empty($post['symbolic_limit_enabled']) && $symbolicUsers > 0,
            'sym_users'  => $symbolicUsers,
            'note'       => (string) ($post['note_product'] ?? ''),
        ];

        $result = $catalog::save($pdo, $draft);
        if (!empty($result['ok'])) {
            return null;
        }

        $message = (string) $result['message'];
        foreach ((array) $result['errors'] as $error) {
            if (($error['code'] ?? '') === 'duplicate') {
                $message = 'محصول از قبل وجود دارد';
                break;
            }
        }
        $encoded = json_encode($message, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        return "<script>alert(" . $encoded . "); window.location.href='product.php';</script>";
    }
}

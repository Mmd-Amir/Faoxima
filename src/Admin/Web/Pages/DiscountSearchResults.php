<?php

namespace Faoxima\Admin\Web\Pages;

use Faoxima\Orders\Discounts\CodeCatalogSupport;
use Faoxima\Orders\Discounts\DiscountCodeCatalog;
use Faoxima\Wallet\Gifts\GiftCodeCatalog;
use PDO;

/**
 * Handler stage. Inherited by value: $adminWebPage, $df1, $df2, $discDateKeep, $discFilterActive, $discQ, $giftDateKeep, $giftFilterActive, $giftQ, $pdo.
 * Inherited or exported by reference: $flash, $giftList, $list, $listcategory, $listpanel, $p, $panelNameByCode, $pg1, $pg2, $r, $v.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class DiscountSearchResults
{
    public static function handle(
        $adminWebPage,
        $df1,
        $df2,
        $discDateKeep,
        $discFilterActive,
        $discQ,
        &$flash,
        $giftDateKeep,
        $giftFilterActive,
        &$giftList,
        $giftQ,
        &$list,
        &$listcategory,
        &$listpanel,
        &$p,
        &$panelNameByCode,
        $pdo,
        &$pg1,
        &$pg2,
        &$r,
        &$v
    ) {
        if (($adminWebPage ?? null) !== 'discounts.php') {
            return;
        }

        try {
            $criteria1 = [
                'q' => $discQ,
                'from' => $df1['active'] ? $df1['from'] : null,
                'to' => $df1['active'] ? $df1['to'] : null,
            ];
            [$where1, $params1] = CodeCatalogSupport::listWhere('codeDiscount', 'time', $criteria1);
            if (\Faoxima\Admin\Web\Support\BulkDelete::fx_filter_delete_requested('1')) {
                $fd = $discFilterActive ? DiscountCodeCatalog::deleteMatching($pdo, $criteria1) : ['matched' => 0, 'deleted' => 0, 'failed' => false];
                $fdParams = array_merge(['q1' => $discQ !== '' ? $discQ : null, 'q2' => $giftQ !== '' ? $giftQ : null, 'p2' => isset($_GET['p2']) && (int)$_GET['p2'] > 1 ? (string)(int)$_GET['p2'] : null], $discDateKeep, $giftDateKeep);
                \Faoxima\Admin\Web\Support\BulkDelete::fx_filter_delete_redirect('discounts.php', $fdParams, $fd['matched'], $fd['deleted'], '1', $fd['failed']);
            }
            $pg1 = \Faoxima\Admin\Web\Support\Pagination::fx_paginate($pdo, "SELECT COUNT(*) FROM DiscountSell WHERE $where1", $params1, 5, 'p1');
            $list = DiscountCodeCatalog::rows($pdo, $criteria1, $pg1['perPage'], $pg1['offset']);
        } catch (\Throwable $e) {
            $flash['err'] = 'بارگذاری ناموفق: ' . $e->getMessage();
        }

        $giftList = [];
        $pg2 = ['page' => 1, 'perPage' => 5, 'offset' => 0, 'total' => 0, 'pages' => 1];
        try {
            $criteria2 = [
                'q' => $giftQ,
                'from' => $df2['active'] ? $df2['from'] : null,
                'to' => $df2['active'] ? $df2['to'] : null,
            ];
            [$where2, $params2] = CodeCatalogSupport::listWhere('code', 'expire_at', $criteria2);
            if (\Faoxima\Admin\Web\Support\BulkDelete::fx_filter_delete_requested('2')) {
                $fd = $giftFilterActive ? GiftCodeCatalog::deleteMatching($pdo, $criteria2) : ['matched' => 0, 'deleted' => 0, 'failed' => false];
                $fdParams = array_merge(['q1' => $discQ !== '' ? $discQ : null, 'q2' => $giftQ !== '' ? $giftQ : null, 'p1' => $pg1['page'] > 1 ? (string)$pg1['page'] : null], $discDateKeep, $giftDateKeep);
                \Faoxima\Admin\Web\Support\BulkDelete::fx_filter_delete_redirect('discounts.php', $fdParams, $fd['matched'], $fd['deleted'], '2', $fd['failed']);
            }
            $pg2 = \Faoxima\Admin\Web\Support\Pagination::fx_paginate($pdo, "SELECT COUNT(*) FROM Discount WHERE $where2", $params2, 5, 'p2');
            $giftList = GiftCodeCatalog::rows($pdo, $criteria2, $pg2['perPage'], $pg2['offset']);
        } catch (\Throwable $e) {  }

        $listcategory = [];
        try {
            $catQuery = $pdo->prepare("SELECT remark FROM category ORDER BY (position = 0) ASC, position ASC, id ASC");
            $catQuery->execute();
            $listcategory = $catQuery->fetchAll(PDO::FETCH_COLUMN);
        } catch (\Throwable $e) {  }

        $listpanel = [];
        $panelNameByCode = [];
        try {
            $panQuery = $pdo->prepare("SELECT * FROM marzban_panel ORDER BY (position = 0) ASC, position ASC, id ASC");
            $panQuery->execute();
            $listpanel = $panQuery->fetchAll(PDO::FETCH_ASSOC);
            foreach ($listpanel as $p) {
                $panelNameByCode[(string)($p['code_panel'] ?? '')] = (string)($p['name_panel'] ?? '');
            }
        } catch (\Throwable $e) {  }







        return true;
    }
}

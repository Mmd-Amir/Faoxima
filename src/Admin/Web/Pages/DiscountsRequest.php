<?php

namespace Faoxima\Admin\Web\Pages;

use Faoxima\Orders\Discounts\CodeCatalogSupport;
use Faoxima\Orders\Discounts\DiscountCodeCatalog;
use Faoxima\Wallet\Gifts\GiftCodeCatalog;
use PDO;

/**
 * Handler stage. Inherited by value: $pdo.
 * Inherited or exported by reference: $_csrf, $action, $df1, $df2, $discDateKeep, $discFilterActive, $discFilterCriteria, $discQ, $discountAgentOptions, $discountSectionOptions, $flash, $giftDateKeep, $giftFilterActive, $giftFilterCriteria, $giftQ, $list, $pg1, $query, $section, $stmt, $value.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class DiscountsRequest
{
    public static function handle(
        &$_csrf,
        &$action,
        &$df1,
        &$df2,
        &$discDateKeep,
        &$discFilterActive,
        &$discFilterCriteria,
        &$discQ,
        &$discountAgentOptions,
        &$discountSectionOptions,
        &$flash,
        &$giftDateKeep,
        &$giftFilterActive,
        &$giftFilterCriteria,
        &$giftQ,
        &$list,
        $pdo,
        &$pg1,
        &$query,
        &$section,
        &$stmt,
        &$value
    ) {
        $query = $pdo->prepare("SELECT * FROM admin WHERE username=:username");
        $query->bindValue(":username", $_SESSION["user"] ?? '', PDO::PARAM_STR);
        $query->execute();
        $adminRow = $query->fetch(PDO::FETCH_ASSOC);
        if (!isset($_SESSION["user"]) || !$adminRow) {
            header('Location: login.php');
            exit;
        }

        \Faoxima\Admin\Web\Support\Csrf::fx_csrf_guard();
        $_csrf = \Faoxima\Admin\Web\Support\Csrf::fx_csrf_token();

        $flash = ['ok' => '', 'err' => ''];

        $discountSectionOptions = DiscountCodeCatalog::sectionOptions();
        $discountAgentOptions = DiscountCodeCatalog::agentOptions();

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $action = $_POST['_action'] ?? '';

            if ($action === 'add') {
                $result = DiscountCodeCatalog::create($pdo, self::discountDraft($_POST, null));
                self::applyResult($flash, $result, 'کد تخفیف افزوده شد.');
            } elseif ($action === 'edit') {
                $id = (int)($_POST['id'] ?? 0);
                $existing = DiscountCodeCatalog::find($pdo, $id);
                if ($existing === null) {
                    $flash['err'] = 'کد تخفیف مورد نظر یافت نشد.';
                } else {
                    $result = DiscountCodeCatalog::update($pdo, $id, self::discountDraft($_POST, $existing), DiscountCodeCatalog::fingerprint($existing));
                    self::applyResult($flash, $result, 'کد تخفیف ویرایش شد.');
                }
            } elseif ($action === 'gift_add') {
                $result = GiftCodeCatalog::create($pdo, self::giftDraft($_POST, null));
                self::applyResult($flash, $result, 'کد هدیه افزوده شد.');
            } elseif ($action === 'gift_edit') {
                $id = (int)($_POST['id'] ?? 0);
                $existing = GiftCodeCatalog::find($pdo, $id);
                if ($existing === null) {
                    $flash['err'] = 'کد هدیه مورد نظر یافت نشد.';
                } else {
                    $result = GiftCodeCatalog::update($pdo, $id, self::giftDraft($_POST, $existing), GiftCodeCatalog::fingerprint($existing));
                    self::applyResult($flash, $result, 'کد هدیه ویرایش شد.');
                }
            } elseif ($action === 'gift_delete') {
                $id = (int)($_POST['id'] ?? 0);
                if ($id > 0) {
                    self::applyResult($flash, GiftCodeCatalog::delete($pdo, $id), 'کد هدیه حذف شد.');
                }
            } elseif ($action === 'delete') {
                $id = (int)($_POST['id'] ?? 0);
                if ($id > 0) {
                    self::applyResult($flash, DiscountCodeCatalog::delete($pdo, $id), 'کد تخفیف حذف شد.');
                }
            } elseif ($action === 'reset_usage') {
                $id = (int)($_POST['id'] ?? 0);
                if ($id > 0) {
                    self::applyResult($flash, DiscountCodeCatalog::resetUsage($pdo, $id), 'شمارنده استفاده صفر شد.');
                }
            } elseif ($action === 'bulk_delete') {
                $requestedIds = is_array($_POST['ids'] ?? null) ? $_POST['ids'] : [];
                $outcome = DiscountCodeCatalog::deleteMany($pdo, \Faoxima\Admin\Web\Support\BulkDelete::fx_bulk_positive_ids($requestedIds));
                \Faoxima\Admin\Web\Support\BulkDelete::fx_bulk_delete_redirect('discounts.php', count($requestedIds), $outcome['deleted'], '1', [], $outcome['failed']);
            } elseif ($action === 'gift_bulk_delete') {
                $requestedIds = is_array($_POST['ids'] ?? null) ? $_POST['ids'] : [];
                $outcome = GiftCodeCatalog::deleteMany($pdo, \Faoxima\Admin\Web\Support\BulkDelete::fx_bulk_positive_ids($requestedIds));
                \Faoxima\Admin\Web\Support\BulkDelete::fx_bulk_delete_redirect('discounts.php', count($requestedIds), $outcome['deleted'], '2', [], $outcome['failed']);
            }
        }

        $df1 = \Faoxima\Admin\Web\Support\DateFilter::fx_date_filter_resolve('1');
        $df2 = \Faoxima\Admin\Web\Support\DateFilter::fx_date_filter_resolve('2');
        $discQ = \Faoxima\Admin\Web\Support\SearchFilter::fx_search_current('q1');
        $giftQ = \Faoxima\Admin\Web\Support\SearchFilter::fx_search_current('q2');
        $discDateKeep = \Faoxima\Admin\Web\Support\BulkDelete::fx_filter_delete_date_params('1', $df1['active']);
        $giftDateKeep = \Faoxima\Admin\Web\Support\BulkDelete::fx_filter_delete_date_params('2', $df2['active']);
        $discFilterActive = $discQ !== '' || $df1['active'];
        $giftFilterActive = $giftQ !== '' || $df2['active'];
        $discFilterCriteria = \Faoxima\Admin\Web\Support\BulkDelete::fx_filter_delete_criteria('', $df1, $discQ);
        $giftFilterCriteria = \Faoxima\Admin\Web\Support\BulkDelete::fx_filter_delete_criteria('', $df2, $giftQ);

        $list = [];
        $pg1 = ['page' => 1, 'perPage' => 5, 'offset' => 0, 'total' => 0, 'pages' => 1];

        return true;
    }

    private static function discountDraft(array $post, ?array $existing): array
    {
        $draft = $existing !== null ? DiscountCodeCatalog::draftFromRow($existing) : DiscountCodeCatalog::defaults();
        $draft['code'] = trim((string)($post['codeDiscount'] ?? ''));
        $draft['vtype'] = (string)($post['type'] ?? 'percent');
        $draft['value'] = (string)($post['price'] ?? '0');
        $draft['limit'] = (int)($post['limitDiscount'] ?? 0);
        $draft['first'] = !empty($post['usefirst']);
        $draft['once'] = !empty($post['useuser']);
        $draft['target'] = CodeCatalogSupport::normalizeNumber($post['target_user'] ?? '');
        $draft['sections'] = CodeCatalogSupport::splitCsv($post['section_csv'] ?? 'all');
        $draft['agents'] = CodeCatalogSupport::splitCsv($post['agent_csv'] ?? 'allusers');
        $draft['tmode'] = (string)($post['targeting_mode'] ?? 'none');
        $draft['categories'] = $draft['tmode'] === 'category' ? CodeCatalogSupport::splitCsv($post['code_category_csv'] ?? '') : [];
        $draft['panels'] = $draft['tmode'] === 'panel' ? CodeCatalogSupport::splitCsv($post['code_panel_csv'] ?? '') : [];
        return self::withExpiry($draft, $post, 'expire_days', 'expire_days_orig', $existing !== null);
    }

    private static function giftDraft(array $post, ?array $existing): array
    {
        $draft = $existing !== null ? GiftCodeCatalog::draftFromRow($existing) : GiftCodeCatalog::defaults();
        $draft['code'] = trim((string)($post['code'] ?? ''));
        $draft['price'] = (string)($post['gift_price'] ?? '0');
        $draft['limit'] = (int)($post['gift_limit'] ?? 0);
        $draft['target'] = CodeCatalogSupport::normalizeNumber($post['gift_target'] ?? '');
        return self::withExpiry($draft, $post, 'gift_expire_days', 'gift_expire_days_orig', $existing !== null);
    }

    private static function withExpiry(array $draft, array $post, string $daysKey, string $originalKey, bool $editing): array
    {
        $days = (int)($post[$daysKey] ?? 0);
        $unchanged = $editing && isset($post[$originalKey]) && (int)$post[$originalKey] === $days;
        if (!$unchanged) {
            $draft['exp'] = CodeCatalogSupport::expiryFromDays($days);
            $draft['exp_set'] = true;
        }
        return $draft;
    }

    private static function applyResult(array &$flash, array $result, string $success): void
    {
        if (!empty($result['ok'])) {
            $flash['ok'] = $success;
            return;
        }
        $messages = [];
        foreach ((array)($result['errors'] ?? []) as $error) {
            $messages[] = '• ' . (string)($error['message'] ?? '');
        }
        $flash['err'] = $messages ? implode("\n", $messages) : (string)($result['message'] ?? 'عملیات ناموفق بود.');
    }
}

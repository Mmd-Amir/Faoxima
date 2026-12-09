<?php

namespace Faoxima\Admin\Telegram;

use Faoxima\Core\Database\Db;
use Faoxima\Payments\Recovery\RecoveryFlow;
use Faoxima\Payments\Recovery\RecoveryNotifier;
use Faoxima\Payments\Recovery\RecoveryStore;
use Throwable;

final class FulfillmentRecoveryReview
{
    public static function handle(array $update, array $setting, $provider): bool
    {
        $callback = $update['callback_query'] ?? [];
        if (!preg_match('/^pfr_(check|refund|confirm|cancel)_([0-9]{1,18})$/D', (string) ($callback['data'] ?? ''), $match)) {
            return false;
        }
        [, $action, $id] = $match;
        $message = $callback['message'] ?? [];
        $chat = (string) ($message['chat']['id'] ?? '');
        $topic = RecoveryNotifier::topicId();
        $sender = (string) ($callback['from']['id'] ?? '');
        $admin = $sender === '' ? null : Db::select('admin', 'rule', 'id_admin', $sender, 'select', ['cache' => false]);
        if (($admin['rule'] ?? '') !== 'administrator' || $chat === '' || $chat !== trim((string) ($setting['Channel_Report'] ?? ''))
            || ($topic > 1 && $topic !== (int) ($message['message_thread_id'] ?? 0))) {
            telegram('answerCallbackQuery', ['callback_query_id' => $callback['id'], 'text' => 'این عملیات در تاپیک گزارش خطا برای مدیر ربات قابل انجام است.', 'show_alert' => true]);
            return true;
        }
        telegram('answerCallbackQuery', ['callback_query_id' => $callback['id']]);
        try {
            $pdo = RecoveryStore::pdo();
            if ($pdo === null || !RecoveryStore::ensure($pdo)) {
                return true;
            }
            $row = RecoveryStore::findById($pdo, (int) $id);
            if ($row === null) {
                return true;
            }
            $provider = is_object($provider) ? $provider : \Faoxima\Services\Panels\PanelSetup::rxEnsureManagePanel();
            $note = '';
            $confirm = false;
            if ($action === 'check') {
                $note = RecoveryFlow::checkStatus((int) $id, $provider, dirname(__DIR__, 3) . '/images.jpg');
            } elseif ($action === 'refund') {
                if ((string) $row['state'] !== 'manual_review') {
                    $note = 'این پرونده دیگر باز نیست.';
                } elseif ((string) $row['operation'] === 'wallet') {
                    $note = 'بازگشت وجه برای شارژ کیف پول کاربرد ندارد. از «بررسی وضعیت» استفاده کنید.';
                } else {
                    $confirm = true;
                }
            } elseif ($action === 'confirm') {
                $note = RecoveryFlow::refund((int) $id, $sender, $provider);
            }
            $row = RecoveryStore::findById($pdo, (int) $id) ?? $row;
            $payment = RecoveryFlow::subject($pdo, $row);
            if ($payment === null) {
                return true;
            }
            telegram('editMessageText', [
                'chat_id' => $chat,
                'message_id' => $message['message_id'],
                'text' => RecoveryNotifier::content($pdo, $row, $payment, $note, $confirm),
                'parse_mode' => 'HTML',
                'reply_markup' => RecoveryNotifier::keyboard($row, $payment, $confirm),
            ]);
        } catch (Throwable $error) {
            error_log('Fulfillment recovery review action failed for ' . $id . ': ' . $error->getMessage());
        }
        return true;
    }
}

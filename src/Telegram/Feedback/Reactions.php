<?php

namespace Faoxima\Telegram\Feedback;

use Throwable;

final class Reactions
{
    private const EDIT_METHODS = ['editmessagetext', 'editmessagecaption', 'editmessagemedia', 'editmessagereplymarkup'];
    private const DELETE_METHOD = 'deletemessage';

    private static array $handled = [];
    private static ?string $section = null;
    private static bool $screen = false;
    private static ?array $edit = null;
    private static ?string $accepted = null;
    private static ?array $destination = null;
    private static bool $rejected = false;
    private static bool $deleted = false;
    private static bool $scheduled = false;

    public static function route($route, $handler = null): void
    {
        self::isolate(static function () use ($route, $handler): void {
            if (!is_string($route) || $route === '') {
                return;
            }
            $resolved = ReactionSections::forRoute($route, is_string($handler) ? $handler : null);
            self::$section = $resolved['section'] ?? null;
            self::$screen = $resolved['screen'] ?? false;
        });
    }

    public static function screen(string $section): void
    {
        if (ReactionSections::exists($section)) {
            self::$section = $section;
            self::$screen = true;
        }
    }

    public static function accepted(?string $section = null): void
    {
        self::isolate(static function () use ($section): void {
            if ($section !== null && ReactionSections::exists($section)) {
                self::$section = $section;
            }
            $message = self::userMessage();
            if ($message === null) {
                self::acceptCallback();
                return;
            }
            if (self::isStartCommand($message)) {
                self::react($message, ReactionSections::MAIN_MENU);
                return;
            }
            if (self::isMenuButton($message)) {
                self::react($message, self::$section);
            }
        });
    }

    public static function startAccepted(): void
    {
        self::isolate(static function (): void {
            self::$section = ReactionSections::MAIN_MENU;
            self::$screen = true;
            $message = self::userMessage();
            if ($message === null) {
                self::acceptCallback();
                return;
            }
            if (self::isStartCommand($message)) {
                self::react($message, ReactionSections::MAIN_MENU);
            }
        });
    }

    public static function submissionRecorded(?string $section = null): void
    {
        self::isolate(static function () use ($section): void {
            if ($section !== null && ReactionSections::exists($section)) {
                self::$section = $section;
            }
            $message = self::userMessage();
            if ($message === null) {
                self::acceptCallback();
                return;
            }
            self::react($message, self::$section);
        });
    }

    public static function contactAccepted(): void
    {
        self::isolate(static function (): void {
            $message = self::userMessage();
            if ($message !== null && isset($message['contact'])) {
                self::react($message, ReactionSections::MAIN_MENU);
            }
        });
    }

    public static function destination($result): void
    {
        self::isolate(static function () use ($result): void {
            $target = self::sentTarget($result);
            if (!isset($GLOBALS['update']['callback_query'])) {
                if ($target !== null) {
                    self::accepted();
                }
                return;
            }
            self::$destination = ['target' => $target, 'section' => self::$section];
            self::schedule();
        });
    }

    public static function delivered(bool $delivered, ?string $section = null): void
    {
        if ($delivered) {
            self::accepted($section);
        }
    }

    public static function rejected(): void
    {
        self::$rejected = true;
    }

    public static function transportStarted($method, $datas, $token): void
    {
        self::isolate(static function () use ($method, $datas, $token): void {
            if (in_array(strtolower((string) $method), self::EDIT_METHODS, true) && self::isCallbackTarget($datas, $token)) {
                self::recordEdit(false);
            }
        });
    }

    public static function transportFinished($method, $datas, $token, $result): void
    {
        self::isolate(static function () use ($method, $datas, $token, $result): void {
            $name = strtolower((string) $method);
            $isDelete = $name === self::DELETE_METHOD;
            if ((!$isDelete && !in_array($name, self::EDIT_METHODS, true)) || !self::isCallbackTarget($datas, $token)) {
                return;
            }
            $ok = is_array($result) && !empty($result['ok']);
            if (!$isDelete) {
                self::recordEdit($ok);
                return;
            }
            if ($ok || stripos((string) ($result['description'] ?? ''), 'message to delete not found') !== false) {
                self::$deleted = true;
                self::schedule();
            }
        });
    }

    public static function flush(): void
    {
        self::isolate(static function (): void {
            if (!ReactionSettings::enabled()) {
                return;
            }
            $message = self::callbackMessage();
            if (self::$deleted && $message !== null) {
                ReactionTargets::forget($message['chat']['id'], (int) $message['message_id']);
            }
            if (self::$destination !== null) {
                self::applyToDestination(self::$destination['target'], self::$destination['section']);
                return;
            }
            if ($message === null || self::$deleted) {
                return;
            }
            $chatId = $message['chat']['id'];
            $messageId = (int) $message['message_id'];
            $edit = self::$edit;
            if ($edit !== null && !$edit['ok']) {
                return;
            }
            $reused = $edit !== null;
            if (!self::$rejected && self::$accepted !== null) {
                self::applyToBotMessage($chatId, $messageId, self::$accepted, $reused);
                return;
            }
            if (!$reused) {
                return;
            }
            if (!self::$rejected && $edit['screen'] && $edit['section'] !== null) {
                self::applyToBotMessage($chatId, $messageId, $edit['section'], true);
                return;
            }
            $stored = ReactionTargets::find($chatId, $messageId);
            if ($stored !== null && $stored['section'] !== $edit['section']) {
                self::clear($chatId, $messageId);
            }
        });
    }

    private static function acceptCallback(): void
    {
        if (self::$section !== null && self::callbackMessage() !== null) {
            self::$accepted = self::$section;
            self::schedule();
        }
    }

    private static function recordEdit(bool $ok): void
    {
        self::$edit = [
            'ok' => $ok,
            'section' => self::$section,
            'screen' => self::$screen,
        ];
        self::schedule();
    }

    private static function schedule(): void
    {
        if (!self::$scheduled) {
            self::$scheduled = true;
            register_shutdown_function([self::class, 'flush']);
        }
    }

    private static function applyToDestination(?array $target, ?string $section): void
    {
        if ($target === null || $section === null || self::$rejected) {
            return;
        }
        $sender = $GLOBALS['update']['callback_query']['from']['id'] ?? '';
        if ((string) $target['chat_id'] !== (string) $sender) {
            return;
        }
        self::applyToBotMessage($target['chat_id'], $target['message_id'], $section, true);
    }

    private static function sentTarget($result): ?array
    {
        if (!is_array($result) || empty($result['ok']) || !is_array($result['result'] ?? null)) {
            return null;
        }
        $message = $result['result'];
        $messageId = (int) ($message['message_id'] ?? 0);
        $chatId = $message['chat']['id'] ?? null;
        if ($messageId <= 0 || empty($chatId) || ($message['chat']['type'] ?? '') !== 'private') {
            return null;
        }
        return ['chat_id' => $chatId, 'message_id' => $messageId];
    }

    private static function applyToBotMessage($chatId, int $messageId, string $section, bool $reused): void
    {
        $reaction = self::reaction($section);
        $stored = ReactionTargets::find($chatId, $messageId);
        if ($reaction !== null) {
            if ($stored !== null && $stored['reaction'] === json_encode($reaction)) {
                if ($stored['section'] !== $section) {
                    ReactionTargets::remember($chatId, $messageId, $section, $stored['reaction']);
                }
                return;
            }
            $result = self::send($chatId, $messageId, [$reaction]);
            if (is_array($result) && !empty($result['ok'])) {
                ReactionTargets::remember($chatId, $messageId, $section, json_encode($reaction));
                return;
            }
            if (!self::isReactionRejected($result)) {
                return;
            }
        }
        if ($reused && $stored !== null) {
            self::clear($chatId, $messageId);
        }
    }

    private static function clear($chatId, int $messageId): void
    {
        $result = self::send($chatId, $messageId, []);
        if (is_array($result) && (!empty($result['ok']) || (int) ($result['error_code'] ?? 0) === 400)) {
            ReactionTargets::forget($chatId, $messageId);
        }
    }

    private static function react(array $message, ?string $section): void
    {
        if ($section === null || !ReactionSettings::enabled()) {
            return;
        }
        $chatId = $message['chat']['id'];
        $messageId = (int) $message['message_id'];
        $key = $chatId . ':' . $messageId;
        if (isset(self::$handled[$key])) {
            return;
        }
        self::$handled[$key] = true;
        $reaction = self::reaction($section);
        if ($reaction !== null) {
            self::send($chatId, $messageId, [$reaction]);
        }
    }

    private static function reaction(string $section): ?array
    {
        if (!ReactionSettings::sectionEnabled($section)) {
            return null;
        }
        $emoji = ReactionSettings::regularEmoji($section);
        return $emoji === '' ? null : ['type' => 'emoji', 'emoji' => $emoji];
    }

    private static function send($chatId, int $messageId, array $reactions)
    {
        return telegram('setMessageReaction', [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'reaction' => json_encode($reactions, JSON_UNESCAPED_UNICODE),
            '_rx_no_network_retry' => true,
            '_rx_curl_timeout' => 3,
        ]);
    }

    private static function isReactionRejected($result): bool
    {
        return is_array($result)
            && ($result['ok'] ?? null) === false
            && in_array((int) ($result['error_code'] ?? 0), [400, 403], true)
            && preg_match('/REACTION_INVALID|REACTIONS_TOO_MANY/i', (string) ($result['description'] ?? '')) === 1;
    }

    private static function userMessage(): ?array
    {
        $update = $GLOBALS['update'] ?? null;
        if (!is_array($update) || isset($update['callback_query'])) {
            return null;
        }
        $message = $update['message'] ?? null;
        if (!is_array($message) || empty($message['message_id'])
            || !self::isPrivateSender($message, $message['from'] ?? null)) {
            return null;
        }
        return $message;
    }

    private static function callbackMessage(): ?array
    {
        $query = $GLOBALS['update']['callback_query'] ?? null;
        if (!is_array($query)) {
            return null;
        }
        $message = $query['message'] ?? null;
        $sender = $query['from'] ?? null;
        if (!is_array($message) || !is_array($sender) || empty($message['message_id']) || empty($message['date'])
            || empty($message['from']['is_bot']) || ($message['chat']['type'] ?? '') !== 'private'
            || (string) ($sender['id'] ?? '') !== (string) ($message['chat']['id'] ?? '')) {
            return null;
        }
        return $message;
    }

    private static function isCallbackTarget($datas, $token): bool
    {
        if ($token !== null && $token !== ($GLOBALS['APIKEY'] ?? null)) {
            return false;
        }
        $message = self::callbackMessage();
        return $message !== null && is_array($datas) && isset($datas['chat_id'], $datas['message_id'])
            && (string) $datas['chat_id'] === (string) $message['chat']['id']
            && (int) $datas['message_id'] === (int) $message['message_id'];
    }

    private static function isPrivateSender($message, $sender): bool
    {
        return is_array($message) && is_array($sender)
            && ($message['chat']['type'] ?? '') === 'private'
            && empty($sender['is_bot'])
            && !empty($sender['id'])
            && (string) $sender['id'] === (string) ($message['chat']['id'] ?? '');
    }

    private static function isStartCommand(array $message): bool
    {
        return preg_match('~^/start(?:@[A-Za-z0-9_]+)?(?:\s|$)~i', (string) ($message['text'] ?? '')) === 1;
    }

    private static function isMenuButton(array $message): bool
    {
        $text = (string) ($message['text'] ?? '');
        if ($text === '') {
            return false;
        }
        $labels = [trim((string) ($GLOBALS['textbotlang']['users']['backbtn'] ?? ''))];
        if (function_exists('rx_collectKeyboardLabels')) {
            rx_collectKeyboardLabels($GLOBALS['keyboard'] ?? null, $labels);
            if (!in_array((string) ($GLOBALS['user']['agent'] ?? 'f'), ['', 'f'], true)) {
                rx_collectKeyboardLabels($GLOBALS['keyboardagent'] ?? null, $labels);
            }
        }
        $candidates = [$text];
        if (function_exists('rx_restorePremiumReplyText')) {
            $candidates[] = rx_restorePremiumReplyText($text);
        }
        if (function_exists('stripReplyStyleEmoji')) {
            foreach ($candidates as $candidate) {
                $candidates[] = stripReplyStyleEmoji($candidate);
            }
        }
        foreach ($candidates as $candidate) {
            $candidate = trim($candidate);
            if ($candidate !== '' && in_array($candidate, $labels, true)) {
                return true;
            }
        }
        return false;
    }

    private static function isolate(callable $feedback): void
    {
        try {
            $feedback();
        } catch (Throwable $error) {
            error_log('[reactions] ' . $error->getMessage());
        }
    }
}

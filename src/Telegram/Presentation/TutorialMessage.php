<?php

namespace Faoxima\Telegram\Presentation;

use Faoxima\Services\Tutorials\TutorialCatalog;

final class TutorialMessage
{
    private const MEDIA_METHODS = ['photo' => 'sendphoto', 'video' => 'sendvideo', 'document' => 'sendDocument'];

    public static function send($chatId, array $tutorial, array $textbotlang, ?string $backCallback = null): bool
    {
        $media = (string) ($tutorial['Media_os'] ?? '');
        $description = (string) ($tutorial['Description_os'] ?? '');
        if ($media === '') {
            $result = sendmessage($chatId, $description, self::keyboard($tutorial, $textbotlang, $backCallback ?? 'helpbtns'), 'HTML');
            return is_array($result) && !empty($result['ok']);
        }
        $type = (string) ($tutorial['type_Media_os'] ?? '');
        if (!isset(self::MEDIA_METHODS[$type])) {
            return false;
        }
        $delivery = null;
        rxSendMediaWithCaption(self::MEDIA_METHODS[$type], [
            'chat_id' => $chatId,
            $type => $media,
            'caption' => $description,
            'reply_markup' => self::keyboard($tutorial, $textbotlang, $backCallback ?? 'helpbtn'),
            'parse_mode' => 'HTML',
        ], null, $delivery);
        return !in_array($delivery['delivery_status'] ?? 'failed', ['failed', 'partial'], true);
    }

    private static function keyboard(array $tutorial, array $textbotlang, string $backCallback): string
    {
        $rows = [];
        foreach (TutorialCatalog::buttons($tutorial) as $button) {
            $rows[] = [['text' => TutorialCatalog::buttonLabel($button), 'url' => $button['url']]];
        }
        $rows[] = [['text' => $textbotlang['users']['stateus']['backinfo'], 'callback_data' => $backCallback, '_rxcolor' => 'navigation:help_back']];
        return (string) json_encode(['inline_keyboard' => $rows]);
    }
}

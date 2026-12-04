<?php

namespace Faoxima\Telegram\Feedback;

use PDO;
use PDOStatement;
use Throwable;

final class ReactionTargets
{
    private const RETENTION = 7776000;
    private const PRUNE_CHANCE = 200;
    private const PRUNE_BATCH = 500;

    public static function find($chatId, int $messageId): ?array
    {
        $statement = self::run('SELECT section, reaction FROM reaction_targets WHERE chat_id = ? AND message_id = ?', [(string) $chatId, $messageId]);
        $row = $statement === null ? false : $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public static function remember($chatId, int $messageId, string $section, string $reaction): void
    {
        $now = time();
        self::run(
            'INSERT INTO reaction_targets (chat_id, message_id, section, reaction, updated_at) VALUES (?, ?, ?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE section = ?, reaction = ?, updated_at = ?',
            [(string) $chatId, $messageId, $section, $reaction, $now, $section, $reaction, $now],
        );
        if (random_int(1, self::PRUNE_CHANCE) === 1) {
            self::run('DELETE FROM reaction_targets WHERE updated_at < ? LIMIT ' . self::PRUNE_BATCH, [$now - self::RETENTION]);
        }
    }

    public static function forget($chatId, int $messageId): void
    {
        self::run('DELETE FROM reaction_targets WHERE chat_id = ? AND message_id = ?', [(string) $chatId, $messageId]);
    }

    private static function run(string $sql, array $values): ?PDOStatement
    {
        $pdo = $GLOBALS['pdo'] ?? null;
        if (!$pdo instanceof PDO) {
            return null;
        }
        try {
            $statement = $pdo->prepare($sql);
            return $statement !== false && $statement->execute($values) ? $statement : null;
        } catch (Throwable $error) {
            error_log('[reaction targets] ' . $error->getMessage());
            return null;
        }
    }
}

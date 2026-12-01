<?php

namespace Faoxima\Admin\Telegram\Handlers;

use PDO;

final class BroadcastQueueHelpers
{
    private const QUEUE_PAGE_SIZE = 1000;
    private const BUILD_FILE = 'cronbot/users.txt.new';
    private const INFO_FILE = 'cronbot/info';

    public static function nm_writeBroadcastQueueFromJson($jsonStr, bool $deferPublish = false) {
            $arr = is_string($jsonStr) ? json_decode($jsonStr) : $jsonStr;
            if (!is_array($arr)) {
                return 0;
            }
            $tmp = "cronbot/users.txt.new";
            $fh  = @fopen($tmp, 'w');
            if (!$fh) {
                return 0;
            }
            $count = 0;
            foreach ($arr as $row) {
                $id = null;
                if (is_object($row) && isset($row->id))     $id = $row->id;
                elseif (is_array($row) && isset($row['id']))$id = $row['id'];
                elseif (is_scalar($row))                    $id = $row;
                if ($id !== null && $id !== '' && is_numeric($id)) {
                    fwrite($fh, ((string) $id) . "\n");
                    $count++;
                }
            }
            fclose($fh);
            $arr = null;
            unset($arr);
            if ($deferPublish) {
                return $count;
            }
            @unlink('cronbot/users.json');
            @unlink('cronbot/users.txt');
            @rename($tmp, 'cronbot/users.txt');

            return $count;
        }

    public static function nm_buildFilePath(): string
    {
        return self::BUILD_FILE;
    }

    public static function nm_writeBroadcastQueueFromQuery($pdo, string $where, array $params = []): int
    {
        if (!$pdo instanceof PDO) {
            return -1;
        }
        $fh = @fopen(self::BUILD_FILE, 'w');
        if (!$fh) {
            return -1;
        }
        $count = 0;
        $ok = true;
        try {
            $limit = (int) self::QUEUE_PAGE_SIZE;
            $first = $pdo->prepare("SELECT u.id FROM user u WHERE ($where) ORDER BY u.id LIMIT $limit");
            $next = $pdo->prepare("SELECT u.id FROM user u WHERE ($where) AND u.id > :rx_after_id ORDER BY u.id LIMIT $limit");
            $after = null;
            do {
                $stmt = $after === null ? $first : $next;
                foreach ($params as $name => $value) {
                    $stmt->bindValue($name, $value, PDO::PARAM_STR);
                }
                if ($after !== null) {
                    $stmt->bindValue(':rx_after_id', $after, PDO::PARAM_STR);
                }
                $stmt->execute();
                $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
                $stmt->closeCursor();
                $fetched = is_array($ids) ? count($ids) : 0;
                if ($fetched > 0) {
                    $buffer = '';
                    foreach ($ids as $id) {
                        $after = (string) $id;
                        if ($id !== null && $id !== '' && is_numeric($id)) {
                            $buffer .= $after . "\n";
                            $count++;
                        }
                    }
                    $ids = null;
                    if ($buffer !== '' && @fwrite($fh, $buffer) !== strlen($buffer)) {
                        $ok = false;
                        break;
                    }
                }
            } while ($fetched === $limit);
        } catch (\Throwable $e) {
            error_log('[broadcast] queue build failed: ' . $e->getMessage());
            $ok = false;
        }
        if (!@fflush($fh)) {
            $ok = false;
        }
        if (!@fclose($fh)) {
            $ok = false;
        }
        if (!$ok) {
            @unlink(self::BUILD_FILE);
            return -1;
        }
        return $count;
    }

    public static function nm_publishBroadcastQueue(string $infoJson): bool
    {
        $lf = @fopen(self::INFO_FILE . '.wlock', 'c');
        if ($lf) {
            @flock($lf, LOCK_EX);
        }
        $ok = false;
        $tmp = self::INFO_FILE . '.publish.tmp';
        try {
            if (is_file(self::BUILD_FILE) && @file_put_contents($tmp, $infoJson) === strlen($infoJson)) {
                @unlink('cronbot/users.json');
                @unlink('cronbot/users.txt');
                if (@rename(self::BUILD_FILE, 'cronbot/users.txt')) {
                    $ok = @rename($tmp, self::INFO_FILE);
                    if (!$ok) {
                        @unlink('cronbot/users.txt');
                    }
                }
            }
        } finally {
            if (!$ok) {
                @unlink($tmp);
                @unlink(self::BUILD_FILE);
            }
            if ($lf) {
                @flock($lf, LOCK_UN);
                @fclose($lf);
            }
        }
        return $ok;
    }

    public static function nm_discardBroadcastBuild(): void
    {
        @unlink(self::BUILD_FILE);
    }
}

<?php

namespace Faoxima\Api\Management;

use PDO;

final class ServiceManagement
{
    public static function dispatch(PDO $pdo, string $method, array $data): void
    {
        switch ($data['actions']) {
            case 'services':
                self::services($pdo, $method, $data);
                return;
            default:
                echo json_encode(array(
            'status' => false,
            'msg' => "Action Invalid"
            ));
                return;
        }
    }

    private static function services(PDO $pdo, string $method, array $data): void
    {
        if($method != "GET"){
    echo json_encode(array(
        'status' => false,
        'msg' => "method invalid; is mthod must GET"
        ));
    return;
}


        if (isset($data['page']) && is_numeric($data['page'])) {
            self::servicesPage($pdo, $data);
            return;
        }

        $limitVal = 0;
        if (isset($data['limit']) && is_numeric($data['limit'])) {
            $limitVal = max(0, min((int) $data['limit'], 10000));
        }
        $staged = fopen('php://temp/maxmemory:1048576', 'w+b');
        if ($staged === false) {
            throw new \RuntimeException('service listing staging unavailable');
        }
        try {
            $encodable = fwrite($staged, '{"status":true,"msg":"Successful","obj":[') !== false;
            $written = 0;
            $after = -1;
            $chunk = 500;
            while ($encodable) {
                $take = $limitVal > 0 ? min($chunk, $limitVal - $written) : $chunk;
                if ($take <= 0) {
                    break;
                }
                $stmt = $pdo->prepare("SELECT id,id_user,username,time,price,type,status FROM service_other WHERE id > :after ORDER BY id LIMIT :lim");
                $stmt->bindValue(':after', $after, PDO::PARAM_INT);
                $stmt->bindValue(':lim', $take, PDO::PARAM_INT);
                $stmt->execute();
                $rows = $stmt->fetchAll();
                $stmt->closeCursor();
                $fetched = count($rows);
                $buffer = '';
                foreach ($rows as $row) {
                    $after = (int) $row['id'];
                    $encoded = json_encode($row);
                    if ($encoded === false) {
                        $encodable = false;
                        break;
                    }
                    $buffer .= ($written > 0 ? ',' : '') . $encoded;
                    $written++;
                }
                $rows = null;
                if ($encodable && $buffer !== '' && fwrite($staged, $buffer) === false) {
                    throw new \RuntimeException('service listing staging write failed');
                }
                if ($fetched < $take) {
                    break;
                }
            }
            if (!$encodable) {
                return;
            }
            if (fwrite($staged, ']}') === false) {
                throw new \RuntimeException('service listing staging write failed');
            }
            rewind($staged);
            while (!feof($staged)) {
                $out = fread($staged, 65536);
                if ($out === false) {
                    break;
                }
                echo $out;
            }
        } finally {
            fclose($staged);
        }
    }

    private static function servicesPage(PDO $pdo, array $data): void
    {
        $limit = 50;
        if (isset($data['limit']) && is_numeric($data['limit'])) {
            $limit = min(max((int) $data['limit'], 1), 1000);
        }
        $page = max((int) $data['page'], 1);
        $offset = ($page - 1) * $limit;
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM service_other");
        $stmt->execute();
        $totalRecord = (int) $stmt->fetchColumn();
        $stmt->closeCursor();
        $stmt = $pdo->prepare("SELECT id,id_user,username,time,price,type,status FROM service_other ORDER BY id LIMIT :lim OFFSET :off");
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll();
        echo json_encode(array(
        'status' => true,
        'msg' => "Successful",
        'obj' => $rows,
        'pagination' => array(
            'page' => $page,
            'per_page' => $limit,
            'total_record' => $totalRecord,
            'total_pages' => (int) ceil($totalRecord / $limit),
            'has_more' => ($offset + count($rows)) < $totalRecord
        )
        ));
    }
}

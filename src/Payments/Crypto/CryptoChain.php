<?php

namespace Faoxima\Payments\Crypto;

use Faoxima\Payments\Gateways\CryptoQuotes;

final class CryptoChain
{
    public const USDT_TRC20_CONTRACT = 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t';
    public const USDT_TON_MASTER = 'EQCxE6mUtQJKFnGfaROTKOt1lZbDiiX1kCixRv7Nw2Id_sDs';

    public static function lookup(string $currency, string $hash): array
    {
        $hash = strtolower(trim($hash));
        if (!preg_match('/^[0-9a-f]{64}$/', $hash)) {
            return self::result('failed', 'bad-hash-format');
        }
        switch ($currency) {
            case 'TRX':
                return self::lookupTron($hash, null);
            case 'USDT_TRC20':
                return self::lookupTron($hash, self::USDT_TRC20_CONTRACT);
            case 'TON':
            case 'USDT_TON':
                return self::lookupTon($hash, $currency);
        }
        return self::result('unsupported', 'unsupported-currency');
    }

    public static function listIncoming(string $currency, string $wallet, int $sinceTs): array
    {
        $wallet = trim($wallet);
        $since = max(0, $sinceTs);
        if ($wallet === '') {
            return ['ok' => false, 'items' => []];
        }
        $items = [];
        if ($currency === 'TRX' || $currency === 'USDT_TRC20') {
            $base = 'https://api.trongrid.io/v1/accounts/' . rawurlencode($wallet);
            $query = '?only_to=true&only_confirmed=true&limit=100&min_timestamp=' . ($since * 1000);
            if ($currency === 'TRX') {
                $url = $base . '/transactions' . $query . '&order_by=block_timestamp,desc';
            } else {
                $url = $base . '/transactions/trc20' . $query . '&contract_address=' . self::USDT_TRC20_CONTRACT;
            }
            $res = self::request($url, self::tronHeaders());
            if ($res['code'] !== 200 || !is_array($res['json']) || !isset($res['json']['data']) || !is_array($res['json']['data'])) {
                return ['ok' => false, 'items' => []];
            }
            foreach ($res['json']['data'] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                if ($currency === 'TRX') {
                    $type = (string) ($row['raw_data']['contract'][0]['type'] ?? '');
                    if ($type !== '' && $type !== 'TransferContract') {
                        continue;
                    }
                    $hash = strtolower((string) ($row['txID'] ?? ''));
                } else {
                    $hash = strtolower((string) ($row['transaction_id'] ?? ''));
                }
                if (!preg_match('/^[0-9a-f]{64}$/', $hash)) {
                    continue;
                }
                $items[$hash] = ['hash' => $hash, 'time' => (int) floor(((int) ($row['block_timestamp'] ?? 0)) / 1000), 'tx' => null];
            }
            return ['ok' => true, 'items' => array_values($items)];
        }
        if ($currency === 'TON' || $currency === 'USDT_TON') {
            $url = 'https://tonapi.io/v2/accounts/' . rawurlencode($wallet) . '/events?limit=50&subject_only=true&start_date=' . $since;
            $res = self::request($url, self::tonHeaders());
            if ($res['code'] !== 200 || !is_array($res['json']) || !isset($res['json']['events']) || !is_array($res['json']['events'])) {
                return ['ok' => false, 'items' => []];
            }
            foreach ($res['json']['events'] as $event) {
                if (!is_array($event)) {
                    continue;
                }
                $parsed = self::parseTonEvent($event, $currency, '');
                $hash = strtolower((string) ($event['event_id'] ?? ''));
                if (!preg_match('/^[0-9a-f]{64}$/', $hash)) {
                    continue;
                }
                $items[$hash] = ['hash' => $hash, 'time' => (int) ($event['timestamp'] ?? 0), 'tx' => $parsed];
            }
            return ['ok' => true, 'items' => array_values($items)];
        }
        return ['ok' => false, 'items' => []];
    }

    public static function transfersTo(array $tx, string $currency, string $wallet): array
    {
        $network = CryptoPolicy::network($currency);
        $out = [];
        foreach ((array) ($tx['transfers'] ?? []) as $transfer) {
            if (!is_array($transfer) || !CryptoPolicy::sameAddress($network, (string) ($transfer['to'] ?? ''), $wallet)) {
                continue;
            }
            $transfer['memo_ok'] = self::memoAccepted($currency, (string) ($transfer['memo'] ?? ''));
            $out[] = $transfer;
        }
        return $out;
    }

    public static function memoAccepted(string $currency, string $observed): bool
    {
        if (CryptoPolicy::network($currency) !== 'TON') {
            return true;
        }
        $walletRow = ManualCrypto::crypto_active_wallet($currency);
        $memo = is_array($walletRow) ? trim((string) ($walletRow['wallet_memo'] ?? '')) : '';
        return $memo === '' || CryptoQuotes::cryptoMemoMatches($memo, $observed);
    }

    private static function lookupTron(string $hash, ?string $tokenContract): array
    {
        $res = self::request('https://apilist.tronscanapi.com/api/transaction-info?hash=' . urlencode($hash), self::tronHeaders());
        if ($res['code'] === 0 || $res['code'] === 429 || $res['code'] >= 500) {
            return self::result('pending', 'provider-unavailable');
        }
        if ($res['code'] === 404) {
            return self::result('pending', 'tx-not-found');
        }
        if ($res['code'] < 200 || $res['code'] >= 300) {
            return self::result('pending', 'provider-unavailable');
        }
        $tx = $res['json'];
        if (!is_array($tx) || empty($tx['hash'])) {
            return self::result('pending', 'tx-not-found');
        }
        if ((isset($tx['contractRet']) && $tx['contractRet'] !== 'SUCCESS') || !empty($tx['revert'])) {
            return self::result('failed', 'tx-failed');
        }
        $confirmed = (int) ($tx['confirmed'] ?? 0) === 1;
        if (!$confirmed && empty($tx['confirmations'])) {
            return self::result('pending', 'tx-not-confirmed');
        }
        $time = (int) floor(((int) ($tx['timestamp'] ?? 0)) / 1000);
        $transfers = [];
        if ($tokenContract === null) {
            if ((int) ($tx['contractType'] ?? 1) === 1) {
                $transfers[] = [
                    'asset' => 'TRX',
                    'to' => trim((string) ($tx['toAddress'] ?? '')),
                    'from' => trim((string) ($tx['ownerAddress'] ?? $tx['contractData']['owner_address'] ?? '')),
                    'amount' => self::atomicString($tx['contractData']['amount'] ?? 0),
                    'memo' => '',
                ];
            }
        } else {
            $rows = $tx['tokenTransferInfo'] ?? null;
            if (is_array($rows)) {
                $rows = [$rows];
            } else {
                $rows = $tx['trc20TransferInfo'] ?? [];
                if (!is_array($rows)) {
                    $rows = [];
                }
                if (isset($rows['contract_address'])) {
                    $rows = [$rows];
                }
            }
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $contract = trim((string) ($row['contract_address'] ?? $row['contractAddress'] ?? ''));
                if ($contract === '' || strcasecmp($contract, $tokenContract) !== 0) {
                    continue;
                }
                $transfers[] = [
                    'asset' => 'USDT_TRC20',
                    'to' => trim((string) ($row['to_address'] ?? $row['toAddress'] ?? '')),
                    'from' => trim((string) ($row['from_address'] ?? $row['fromAddress'] ?? $tx['ownerAddress'] ?? '')),
                    'amount' => self::atomicString($row['amount_str'] ?? $row['amount'] ?? 0),
                    'memo' => '',
                ];
            }
        }
        return self::result('ok', 'verified', ['hash' => $hash, 'time' => $time, 'confirmed' => true, 'transfers' => $transfers]);
    }

    private static function lookupTon(string $hash, string $currency): array
    {
        $res = self::request('https://tonapi.io/v2/events/' . urlencode($hash), self::tonHeaders());
        if ($res['code'] === 0 || $res['code'] === 429 || $res['code'] >= 500) {
            return self::result('pending', 'provider-unavailable');
        }
        if ($res['code'] === 404) {
            return self::result('pending', 'tx-not-found');
        }
        if ($res['code'] < 200 || $res['code'] >= 300 || !is_array($res['json'])) {
            return self::result('pending', 'provider-unavailable');
        }
        return self::parseTonEvent($res['json'], $currency, $hash);
    }

    private static function parseTonEvent(array $event, string $currency, string $fallbackHash): array
    {
        $eventId = strtolower((string) ($event['event_id'] ?? ''));
        if (!preg_match('/^[0-9a-f]{64}$/', $eventId)) {
            $eventId = $fallbackHash;
        }
        $actions = $event['actions'] ?? [];
        if (!is_array($actions) || empty($actions)) {
            return self::result('pending', 'tx-not-found');
        }
        if (!empty($event['in_progress'])) {
            return self::result('pending', 'tx-not-confirmed');
        }
        $time = (int) ($event['timestamp'] ?? $event['utime'] ?? 0);
        $masterHash = CryptoQuotes::cryptoTonAddressHash(self::USDT_TON_MASTER);
        $transfers = [];
        $sawFailed = false;
        foreach ($actions as $action) {
            if (!is_array($action)) {
                continue;
            }
            $type = (string) ($action['type'] ?? '');
            $status = strtolower((string) ($action['status'] ?? 'ok'));
            if ($currency === 'TON' && $type === 'TonTransfer') {
                if ($status !== 'ok') {
                    $sawFailed = true;
                    continue;
                }
                $tt = $action['TonTransfer'] ?? $action['ton_transfer'] ?? null;
                if (!is_array($tt)) {
                    continue;
                }
                $transfers[] = [
                    'asset' => 'TON',
                    'to' => CryptoQuotes::cryptoTonExtractDest($tt['recipient'] ?? null),
                    'from' => CryptoQuotes::cryptoTonExtractDest($tt['sender'] ?? null),
                    'amount' => self::atomicString($tt['amount'] ?? 0),
                    'memo' => CryptoQuotes::cryptoExtractTonComment($tt),
                ];
            } elseif ($currency === 'USDT_TON' && $type === 'JettonTransfer') {
                $jt = $action['JettonTransfer'] ?? $action['jetton_transfer'] ?? null;
                if (!is_array($jt)) {
                    continue;
                }
                $jettonAddr = CryptoQuotes::cryptoTonExtractDest($jt['jetton']['address'] ?? ($jt['jetton'] ?? null));
                $jettonHash = CryptoQuotes::cryptoTonAddressHash($jettonAddr);
                if ($jettonHash === null || $masterHash === null || $jettonHash !== $masterHash) {
                    continue;
                }
                if ($status !== 'ok') {
                    $sawFailed = true;
                    continue;
                }
                $memo = CryptoQuotes::cryptoExtractTonComment($jt);
                if ($memo === '' && isset($jt['payload']) && is_string($jt['payload'])) {
                    $memo = trim($jt['payload']);
                }
                $transfers[] = [
                    'asset' => 'USDT_TON',
                    'to' => CryptoQuotes::cryptoTonExtractDest($jt['recipient'] ?? null),
                    'from' => CryptoQuotes::cryptoTonExtractDest($jt['sender'] ?? null),
                    'amount' => self::atomicString($jt['amount'] ?? 0),
                    'memo' => $memo,
                ];
            }
        }
        if (empty($transfers) && $sawFailed) {
            return self::result('failed', 'tx-failed');
        }
        return self::result('ok', 'verified', ['hash' => $eventId, 'time' => $time, 'confirmed' => true, 'transfers' => $transfers]);
    }

    private static function atomicString($value): string
    {
        if (is_float($value)) {
            return CryptoPolicy::cleanAtomic(sprintf('%.0f', $value));
        }
        return CryptoPolicy::cleanAtomic((string) $value);
    }

    private static function result(string $status, string $reason, array $tx = []): array
    {
        return ['status' => $status, 'reason' => $reason, 'tx' => $tx];
    }

    private static function tronHeaders(): array
    {
        $key = ManualCrypto::crypto_pay_setting('cryptocheck_trongrid_key', '');
        return $key !== '' ? ['TRON-PRO-API-KEY: ' . $key] : [];
    }

    private static function tonHeaders(): array
    {
        $key = ManualCrypto::crypto_pay_setting('cryptocheck_tonapi_key', '');
        return $key !== '' ? ['Authorization: Bearer ' . $key] : [];
    }

    private static function request(string $url, array $headers = [], int $timeoutMs = 8000): array
    {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_CONNECTTIMEOUT_MS => 4000,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_SSL_VERIFYPEER => 1,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => array_merge(['Accept: application/json', 'User-Agent: CryptoHashChecker/1.0'], $headers),
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        unset($ch);
        $json = is_string($body) ? json_decode($body, true) : null;
        return ['code' => $body === false ? 0 : $code, 'json' => is_array($json) ? $json : null];
    }
}

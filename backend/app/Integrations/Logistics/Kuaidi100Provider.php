<?php

declare(strict_types=1);

namespace App\Integrations\Logistics;

use App\Contracts\LogisticsProvider;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Kuaidi100 real-time query API. External calls are disabled until registered. */
final class Kuaidi100Provider implements LogisticsProvider
{
    private const ENDPOINT = 'https://poll.kuaidi100.com/poll/query.do';

    public function key(): string { return 'kuaidi100'; }

    public function query(string $carrierCode, string $trackingNumber, ?string $phoneLastFour, array $credentials): array
    {
        if (! preg_match('/^[a-z0-9]{2,32}$/i', $carrierCode)
            || ! preg_match('/^[A-Za-z0-9-]{6,32}$/', $trackingNumber)
            || empty($credentials['customer_code']) || empty($credentials['api_key'])) {
            throw new RuntimeException('Logistics query configuration or input is invalid.');
        }
        $paramData = [
            'com' => strtolower($carrierCode), 'num' => $trackingNumber,
            'resultv2' => '1', 'show' => '0', 'order' => 'desc', 'lang' => 'zh', 'needCourierInfo' => false,
        ];
        if (in_array(strtolower($carrierCode), ['shunfeng', 'zhongtong'], true)) {
            if (! is_string($phoneLastFour) || ! preg_match('/^\d{4}$/', $phoneLastFour)) {
                throw new RuntimeException('Carrier requires recipient phone verification.');
            }
            $paramData['phone'] = $phoneLastFour;
        }
        $param = json_encode($paramData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $sign = strtoupper(md5($param.($credentials['api_key']).($credentials['customer_code'])));
        try {
            $response = Http::connectTimeout(5)->timeout(10)->withOptions(['allow_redirects' => false])->asForm()->post(self::ENDPOINT, [
                'customer' => $credentials['customer_code'], 'sign' => $sign, 'param' => $param,
            ]);
        } catch (\Throwable) {
            throw new RuntimeException('Logistics query result is unavailable.');
        }
        if (! $response->successful() || strlen($response->body()) > 65536) throw new RuntimeException('Logistics query result is unavailable.');
        try { $body = json_decode($response->body(), true, 32, JSON_THROW_ON_ERROR); }
        catch (\Throwable) { throw new RuntimeException('Logistics provider returned an invalid response.'); }
        if (! is_array($body) || ($body['returnCode'] ?? '') !== '200' || ($body['result'] ?? true) !== true
            || ($body['com'] ?? '') !== strtolower($carrierCode) || ($body['nu'] ?? '') !== $trackingNumber
            || ! is_array($body['data'] ?? null)) {
            throw new RuntimeException('Logistics provider did not return a verified track result.');
        }
        $tracks = [];
        foreach (array_slice($body['data'], 0, 100) as $row) {
            if (! is_array($row)) continue;
            $context = $row['context'] ?? null;
            $time = $row['ftime'] ?? ($row['time'] ?? null);
            $status = $row['status'] ?? '';
            if (! is_string($context) || ! is_string($time)) continue;
            $tracks[] = [
                'time' => mb_substr(strip_tags($time), 0, 40),
                'status' => is_string($status) ? mb_substr(strip_tags($status), 0, 40) : '',
                'context' => mb_substr(strip_tags($context), 0, 500),
            ];
        }
        $state = $body['state'] ?? '0';
        if (! is_string($state) && ! is_int($state)) $state = '0';
        return ['status' => mb_substr((string) $state, 0, 16), 'tracks' => $tracks, 'checked_at' => now()->toIso8601String()];
    }
}

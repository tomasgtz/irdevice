<?php
declare(strict_types=1);

namespace App;

/**
 * Publishes commands to the device through MQTT.
 * Shared hosting can't hold a persistent MQTT connection, so we publish through the broker's
 * HTTPS REST API (drivers 'aws' = AWS IoT Core, SigV4-signed; 'emqx' = EMQX). Driver 'log' appends to storage/mqtt.log for local development
 * (tools/device-simulator.mjs tails that file).
 */
final class Mqtt
{
    public static function cmdTopic(string $deviceCode): string
    {
        return Config::get('mqtt.topic_prefix', 'irdev') . '/' . $deviceCode . '/cmd';
    }

    public static function publish(string $topic, array $payload): void
    {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $driver = Config::get('mqtt.driver', 'log');

        if ($driver === 'log') {
            $dir = dirname(__DIR__) . '/storage';
            @mkdir($dir, 0775, true);
            file_put_contents($dir . '/mqtt.log', json_encode(['topic' => $topic, 'payload' => $payload]) . "\n", FILE_APPEND | LOCK_EX);
            return;
        }

        if ($driver === 'aws') {
            [$url, $headers, $body] = self::awsRequest($topic, $json);
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 8,
                CURLOPT_HTTPHEADER     => $headers,
                CURLOPT_POSTFIELDS     => $body,
            ]);
        } else {
            $c = Config::get('mqtt.emqx', []);
            $ch = curl_init(rtrim((string) $c['api_url'], '/') . '/publish');
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 8,
                CURLOPT_USERPWD        => $c['app_id'] . ':' . $c['app_secret'],
                CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
                CURLOPT_POSTFIELDS     => json_encode(['topic' => $topic, 'payload' => $json, 'qos' => 1, 'retain' => false]),
            ]);
        }
        $errType = '';  // AWS names the failure in this header (e.g. ForbiddenException, InvalidSignatureException)
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($c, $h) use (&$errType) {
            if (stripos($h, 'x-amzn-errortype:') === 0) {
                $errType = trim(substr($h, 17));
            }
            return strlen($h);
        });
        $res = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($res === false || $code >= 300) {
            $dbg = '';
            if ($driver === 'aws') {  // non-secret signing inputs, to compare with tools/aws-publish-test.mjs
                $a = Config::get('mqtt.aws', []);
                $dbg = ' [v3 url=' . $url . ' region=' . ($a['region'] ?? '') . ' service=' . ($a['sign_service'] ?? 'iotdata')
                    . ' key=' . substr((string) ($a['access_key'] ?? ''), 0, 8) . '... keylen=' . strlen((string) ($a['access_key'] ?? ''))
                    . ' secretlen=' . strlen((string) ($a['secret_key'] ?? '')) . ']';
            }
            error_log("[irdevice] MQTT publish failed ($code): " . (string) $res . ($errType !== '' ? " errortype: $errType" : '')
                . ($err !== '' ? " curl: $err" : '') . $dbg);
            throw new ApiException(502, 'mqtt_unavailable');
        }
    }

    /**
     * AWS IoT Core data plane: POST https://<endpoint>/topics/<topic>?qos=1 (body = message payload),
     * signed with AWS Signature V4 (service "iotdata"). Dependency-free (no AWS SDK).
     * Returns [url, curl header lines, body].
     */
    private static function awsRequest(string $topic, string $body): array
    {
        $c = Config::get('mqtt.aws', []);
        $host = (string) ($c['endpoint'] ?? '');
        $region = (string) ($c['region'] ?? '');
        $access = (string) ($c['access_key'] ?? '');
        $secret = (string) ($c['secret_key'] ?? '');
        if ($host === '' || $region === '' || $access === '' || $secret === '') {
            error_log('[irdevice] mqtt.aws is not configured (endpoint, region, access_key, secret_key)');
            throw new ApiException(502, 'mqtt_unavailable');
        }

        $segments = explode('/', $topic);
        $path = '/topics/' . implode('/', array_map('rawurlencode', $segments));
        // SigV4 (non-S3): the canonical URI is the URI-encoded path, encoded a second time.
        $canonicalUri = '/topics/' . implode('/', array_map(static fn ($s) => rawurlencode(rawurlencode($s)), $segments));
        $query = 'qos=1';

        $amzDate = gmdate('Ymd\THis\Z');
        $day = gmdate('Ymd');
        // The IoT data-plane REST API is signed as "iotdata" (the AWS SDKs do this); "iotdevicegateway" is only
        // for MQTT over WebSocket. Overridable with mqtt.aws.sign_service in case AWS ever changes it.
        $service = (string) ($c['sign_service'] ?? 'iotdata');
        $scope = "$day/$region/$service/aws4_request";
        $signedHeaders = 'content-type;host;x-amz-date';
        $canonicalRequest = "POST\n$canonicalUri\n$query\n"
            . "content-type:application/json\nhost:$host\nx-amz-date:$amzDate\n\n"
            . "$signedHeaders\n" . hash('sha256', $body);
        $stringToSign = "AWS4-HMAC-SHA256\n$amzDate\n$scope\n" . hash('sha256', $canonicalRequest);

        $k = hash_hmac('sha256', $day, 'AWS4' . $secret, true);
        $k = hash_hmac('sha256', $region, $k, true);
        $k = hash_hmac('sha256', $service, $k, true);
        $k = hash_hmac('sha256', 'aws4_request', $k, true);
        $signature = hash_hmac('sha256', $stringToSign, $k);

        return [
            "https://$host$path?$query",
            [
                'Content-Type: application/json',
                'X-Amz-Date: ' . $amzDate,
                "Authorization: AWS4-HMAC-SHA256 Credential=$access/$scope, SignedHeaders=$signedHeaders, Signature=$signature",
            ],
            $body,
        ];
    }
}

<?php

declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';

use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Crypt\RSA;

class TelebirrService
{
    private string $baseUrl;
    private string $appId;
    private string $appSecret;
    private string $merchantAppId;
    private string $merchantCode;
    private string $privateKey;
    private string $publicKey;
    private string $notifyUrl;

    public function __construct(array $config = [])
    {
        self::loadEnv(__DIR__ . '/.env');

        $this->baseUrl = rtrim($config['base_url'] ?? self::env('TELEBIRR_API_URL'), '/');
        $this->appId = $config['app_id'] ?? self::env('TELEBIRR_APP_ID');
        $this->appSecret = $config['app_secret'] ?? self::env('TELEBIRR_APP_KEY');
        $this->merchantAppId = $config['merchant_app_id'] ?? self::env('TELEBIRR_MERCHANT_ID');
        $this->merchantCode = $config['merchant_code'] ?? self::env('TELEBIRR_SHORT_CODE');
        $this->privateKey = $config['private_key'] ?? self::env('TELEBIRR_PRIVATE_KEY');
        $this->publicKey = $config['public_key'] ?? self::env('TELEBIRR_PUBLIC_KEY');
        $this->notifyUrl = $config['notify_url'] ?? self::env('TELEBIRR_NOTIFY_URL', 'http://yourdomain.com/api/telebirr/notify');

        $this->assertConfigured();
    }

    public function getToken(): ?string
    {
        $response = $this->postJson('/payment/v1/token', [
            'appSecret' => $this->appSecret,
        ], [
            'X-APP-Key' => $this->appId,
        ]);

        return $response['token'] ?? null;
    }

    public function createOrder(string $title, float|int|string $amount): array
    {
        $token = $this->getToken();

        if (!$token) {
            throw new RuntimeException('Unable to get Telebirr token.');
        }

        return $this->postJson('/payment/v1/merchant/preOrder', $this->buildRequest($title, $amount), [
            'X-APP-Key' => $this->appId,
            'Authorization' => $token,
        ]);
    }

    public function generateRawRequest(string $prepayId): string
    {
        $data = [
            'appid' => $this->merchantAppId,
            'merch_code' => $this->merchantCode,
            'nonce_str' => uniqid('', true),
            'prepay_id' => $prepayId,
            'timestamp' => (string) time(),
            'sign_type' => 'SHA256WithRSA',
        ];

        $data['sign'] = $this->sign($data);

        return http_build_query($data, '', '&', PHP_QUERY_RFC3986);
    }

    public function generateCheckoutUrl(string $prepayId): string
    {
        return 'https://developerportal.ethiotelebirr.et:38443/payment/web/paygate?'
            . $this->generateRawRequest($prepayId)
            . '&version=1.0&trade_type=Checkout';
    }

    public function verify(array $data, string $signature): bool
    {
        $publicKey = PublicKeyLoader::load($this->readKey($this->publicKey, 'PUBLIC KEY'))
            ->withPadding(RSA::SIGNATURE_PSS)
            ->withHash('sha256')
            ->withMGFHash('sha256');

        return $publicKey->verify($this->buildSignString($data), base64_decode($signature, true) ?: '');
    }

    protected function buildRequest(string $title, float|int|string $amount): array
    {
        $request = [
            'nonce_str' => uniqid('', true),
            'method' => 'payment.preorder',
            'sign_type' => 'SHA256WithRSA',
            'timestamp' => (string) time(),
            'version' => '1.0',
        ];

        $request['biz_content'] = [
            'notify_url' => $this->notifyUrl,
            'business_type' => 'BuyGoods',
            'trade_type' => 'Checkout',
            'appid' => $this->merchantAppId,
            'merch_code' => $this->merchantCode,
            'merch_order_id' => (string) random_int(100000, 999999),
            'timeout_express' => '120m',
            'title' => $title,
            'total_amount' => (string) $amount,
            'trans_currency' => 'ETB',
            'payee_identifier' => '220311',
            'payee_identifier_type' => '04',
            'payee_type' => '5000',
        ];

        $request['sign'] = $this->sign($request);

        return $request;
    }

    protected function sign(array $data): string
    {
        $privateKey = PublicKeyLoader::loadPrivateKey($this->readKey($this->privateKey, 'PRIVATE KEY'))
            ->withPadding(RSA::SIGNATURE_PSS)
            ->withHash('sha256')
            ->withMGFHash('sha256');

        return base64_encode($privateKey->sign($this->buildSignString($data)));
    }

    protected function buildSignString(array $data): string
    {
        $excludeFields = [
            'sign',
            'sign_type',
            'header',
            'refund_info',
            'openType',
            'raw_request',
            'biz_content',
        ];

        $flat = $data;
        unset($flat['sign']);

        if (isset($data['biz_content']) && is_array($data['biz_content'])) {
            foreach ($data['biz_content'] as $key => $value) {
                $flat[$key] = $value;
            }

            unset($flat['biz_content']);
        }

        ksort($flat);

        $pairs = [];
        foreach ($flat as $key => $value) 
        {
            if (in_array($key, $excludeFields, true)) {
                continue;
            }

            $pairs[] = $key . '=' . (string) $value;
        }

        return implode('&', $pairs);
    }

    private function postJson(string $path, array $payload, array $headers = []): array
    {
        $url = $this->baseUrl . $path;
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES);

        if ($json === false) {
            throw new RuntimeException('Failed to encode Telebirr request JSON.');
        }

        $curlHeaders = ['Content-Type: application/json'];
        foreach ($headers as $name => $value) {
            $curlHeaders[] = $name . ': ' . $value;
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => $curlHeaders,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_TIMEOUT => 30,
        ]);

        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($body === false) {
            throw new RuntimeException('Telebirr HTTP request failed: ' . $error);
        }

        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Telebirr returned invalid JSON. HTTP status: ' . $status);
        }

        if ($status < 200 || $status >= 300) {
            throw new RuntimeException('Telebirr returned HTTP ' . $status . ': ' . $body);
        }

        return $decoded;
    }

    private function readKey(string $key, string $keyType): string
    {
        $key = trim($key);

        if ($key === '') {
            throw new RuntimeException('Telebirr ' . strtolower($keyType) . ' is not configured.');
        }

        if (str_contains($key, 'BEGIN ' . $keyType)) {
            return $key;
        }

        $paths = [$key, __DIR__ . DIRECTORY_SEPARATOR . $key];
        foreach ($paths as $path) {
            if (is_file($path)) {
                $contents = file_get_contents($path);
                if ($contents === false) {
                    throw new RuntimeException('Unable to read key file: ' . $path);
                }

                return $contents;
            }
        }

        $cleanKey = preg_replace('/\s+/', '', $key);

        return "-----BEGIN {$keyType}-----\n"
            . trim(chunk_split((string) $cleanKey, 64, "\n"))
            . "\n-----END {$keyType}-----";
    }

    private function assertConfigured(): void
    {
        $required = [
            'TELEBIRR_API_URL' => $this->baseUrl,
            'TELEBIRR_APP_ID' => $this->appId,
            'TELEBIRR_APP_KEY' => $this->appSecret,
            'TELEBIRR_MERCHANT_ID' => $this->merchantAppId,
            'TELEBIRR_SHORT_CODE' => $this->merchantCode,
            'TELEBIRR_PRIVATE_KEY' => $this->privateKey,
            'TELEBIRR_PUBLIC_KEY' => $this->publicKey,
        ];

        foreach ($required as $name => $value) {
            if (trim($value) === '') {
                throw new RuntimeException($name . ' is required.');
            }
        }
    }

    private static function env(string $key, string $default = ''): string
    {
        $value = getenv($key);

        return $value === false ? $default : $value;
    }

    private static function loadEnv(string $path): void
    {
        if (!is_file($path)) {
            return;
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return;
        }

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);
            $value = trim($value);

            if (
                (str_starts_with($value, '"') && str_ends_with($value, '"'))
                || (str_starts_with($value, "'") && str_ends_with($value, "'"))
            ) {
                $value = substr($value, 1, -1);
            }

            if ($key !== '' && getenv($key) === false) {
                putenv($key . '=' . $value);
                $_ENV[$key] = $value;
                $_SERVER[$key] = $value;
            }
        }
    }
}

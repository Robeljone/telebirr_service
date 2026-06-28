<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use phpseclib3\Crypt\RSA;
use phpseclib3\Crypt\PublicKeyLoader;
use Exception;

class TelebirrService
{
    protected $baseUrl;
    protected $appId;
    protected $appSecret;
    protected $merchantAppId;
    protected $merchantCode;
    protected $privateKey;
    protected $publicKey;

    public function __construct()
    {
        $this->baseUrl       = config('services.telebirr.base_url');
        $this->appId         = config('services.telebirr.app_id');
        $this->appSecret     = config('services.telebirr.app_secret');
        $this->merchantAppId = config('services.telebirr.merchant_app_id');
        $this->merchantCode  = config('services.telebirr.merchant_code');
        $this->privateKey    = config('services.telebirr.private_key');
        $this->publicKey     = config('services.telebirr.public_key');
    }

    /**
     * Get Telebirr Token
     */
    public function getToken()
    {
        $response = Http::withoutVerifying()
            ->withHeaders([
                'X-APP-Key'   => $this->appId,
                'Content-Type' => 'application/json',
            ])
            ->post($this->baseUrl . '/payment/v1/token', [
                'appSecret' => $this->appSecret,
            ]);

        return $response->json()['token'] ?? null;
    }

    /**
     * Create Order
     */
    public function createOrder($title, $amount)
    {
        $token = $this->getToken();

        $payload = $this->buildRequest($title, $amount);
        $response = Http::withoutVerifying()
            ->withHeaders([
                'X-APP-Key'    => $this->appId,
                'Authorization'=> $token,
                'Content-Type' => 'application/json',
            ])
            ->post(
                $this->baseUrl . '/payment/v1/merchant/preOrder',
                $payload
            );

        return $response->json();
    }


    public function generateRawRequest($prepayId)
{
    $data = [
        "appid"      => $this->merchantAppId,
        "merch_code" => $this->merchantCode,
        "nonce_str"  => uniqid(),
        "prepay_id"  => $prepayId,
        "timestamp"  => (string) time(),
        "sign_type"  => "SHA256WithRSA"
    ];

    $sign = $this->sign($data);

    $query = [];

    foreach ($data as $key => $value) {
        $query[] = $key . '=' . urlencode($value);
    }

    // IMPORTANT
    $query[] = 'sign=' . urlencode($sign);

    return implode('&', $query);
}


    public function generateCheckoutUrl(string $prepayId): string
     {
         $rawRequest = $this->generateRawRequest($prepayId);
         $otherParams = "&version=1.0&trade_type=Checkout";
         return "https://developerportal.ethiotelebirr.et:38443/payment/web/paygate?".$rawRequest.$otherParams;
     }



    /**
     * Build Request Payload
     */
    protected function buildRequest($title, $amount)
    {
        $req = [
            'nonce_str'  => uniqid(),
            'method'     => 'payment.preorder',
            'sign_type'  => 'SHA256WithRSA',
            'timestamp'  => (string) time(),
            'version'    => '1.0',
        ];

        $biz = [
            'notify_url'    => "http://yourdomain.com/api/telebirr/notify",
            'business_type' => 'BuyGoods',
            'trade_type'    => "Checkout",
            'appid'         => $this->merchantAppId,
            'merch_code'    => $this->merchantCode,
            'merch_order_id'=> (string) rand(100000, 999999),
            'timeout_express'=> '120m',
            'title'         => $title,
            'total_amount'  => (string) $amount,
            'trans_currency'=> 'ETB',
            'timeout_express' => '120m',
            'payee_identifier' => '220311',
            'payee_identifier_type' => '04',
            'payee_type' => '5000',
        ];

        $req['biz_content'] = $biz;
        $req['sign_type'] = 'SHA256WithRSA';
        $req['sign'] = $this->sign($req);

        return $req;
    }

    /**
     * RSA-PSS Sign
     */
    protected function sign(array $data)
    {
        $string = $this->buildSignString($data);

        $privateKeyPem = $this->getPrivateKey();
        $privateKey = PublicKeyLoader::loadPrivateKey($privateKeyPem)
            ->withPadding(RSA::SIGNATURE_PSS)
            ->withHash('sha256')
            ->withMGFHash('sha256');

        $signature = $privateKey->sign($string);

        return base64_encode($signature);
    }

    protected function buildSignString(array $data): string
    {
        unset($data['sign']);

        $excludeFields = [
            'sign',
            'sign_type',
            'header',
            'refund_info',
            'openType',
            'raw_request',
            'biz_content', // exclude container
        ];

        // Flatten biz_content
        $flat = $data;
        if (isset($data['biz_content']) && is_array($data['biz_content'])) {
            foreach ($data['biz_content'] as $k => $v) {
                $flat[$k] = $v;
            }
            unset($flat['biz_content']);
        }

        ksort($flat);

        $pairs = [];
        foreach ($flat as $key => $value) {
            if (in_array($key, $excludeFields, true)) {
                continue;
            }
            $pairs[] = $key . '=' . (string) $value;
        }

        return implode('&', $pairs);
    }

    protected function getPrivateKey()
    {
        $privateKey = trim($this->privateKey);

        if (empty($privateKey)) {
            throw new Exception('Telebirr private key is not configured.');
        }

        if (str_contains($privateKey, 'BEGIN PRIVATE KEY') || str_contains($privateKey, 'BEGIN RSA PRIVATE KEY')) {
            return $privateKey;
        }

        if (file_exists($privateKey)) {
            return file_get_contents($privateKey);
        }

        $relativePath = base_path($privateKey);
        if (file_exists($relativePath)) {
            return file_get_contents($relativePath);
        }

        $cleanKey = preg_replace('/\s+/', '', $privateKey);
        return "-----BEGIN PRIVATE KEY-----\n" . trim(chunk_split($cleanKey, 64, "\n")) . "\n-----END PRIVATE KEY-----";
    }

    protected function getPublicKey()
    {
        return $this->publicKey;
    }

    /**
     * Verify Signature
     */
    public function verify(array $data, string $signature)
    {
        $string = $this->buildSignString($data);

        $publicKeyPem = $this->getPublicKey();
        $publicKey = PublicKeyLoader::load($publicKeyPem)
            ->withPadding(RSA::SIGNATURE_PSS)
            ->withHash('sha256')
            ->withMGFHash('sha256');

        return $publicKey->verify($string, base64_decode($signature));
    }
}

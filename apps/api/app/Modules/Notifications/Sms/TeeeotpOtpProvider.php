<?php
declare(strict_types=1);

namespace Sanara\Modules\Notifications\Sms;

/** Codes générés et vérifiés par teeeotp (POST /v1/otp/send, /v1/otp/verify). La clé reste sur le serveur. */
final class TeeeotpOtpProvider implements OtpProvider
{
    /** @var callable(string, string, list<string>, ?string): array{status: int, body: string} */
    private $transport;

    /** @param (callable(string, string, list<string>, ?string): array{status: int, body: string})|null $transport */
    public function __construct(private readonly string $baseUrl, private readonly string $apiKey, ?callable $transport = null)
    {
        $this->transport = $transport ?? $this->curl(...);
    }

    public function start(string $phone, string $purpose): string
    {
        $body = $this->post('/v1/otp/send', ['phone' => TeeeotpSmsProvider::normalise($phone), 'purpose' => mb_substr($purpose, 0, 30), 'length' => 6]);
        $id = $body['requestId'] ?? null;
        if (!is_string($id) || $id === '') {
            throw new SmsException((string) ($body['error']['code'] ?? 'UNAVAILABLE'), 'envoi du code impossible', isset($body['error']['retryAfter']) ? (int) $body['error']['retryAfter'] : null);
        }
        return $id;
    }

    public function check(string $challengeId, string $code): bool
    {
        $body = $this->post('/v1/otp/verify', ['requestId' => $challengeId, 'code' => $code]);
        return ($body['valid'] ?? false) === true;
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function post(string $path, array $data): array
    {
        $res = ($this->transport)('POST', rtrim($this->baseUrl, '/') . $path, ['X-Api-Key: ' . $this->apiKey, 'Content-Type: application/json'], json_encode($data, JSON_UNESCAPED_UNICODE));
        if ($res['status'] >= 500 || $res['status'] === 0) {
            throw new SmsException('UNAVAILABLE', 'service de SMS injoignable');
        }
        return json_decode($res['body'], true) ?: [];
    }

    /** @param list<string> $headers @return array{status: int, body: string} */
    private function curl(string $method, string $url, array $headers, ?string $json): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_POSTFIELDS => $json, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['status' => $body === false ? 0 : $status, 'body' => $body === false ? '' : (string) $body];
    }
}

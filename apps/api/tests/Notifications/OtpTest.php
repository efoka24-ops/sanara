<?php
declare(strict_types=1);

namespace Sanara\Tests\Notifications;

use PHPUnit\Framework\TestCase;
use Sanara\Modules\Notifications\Sms\SmsException;
use Sanara\Modules\Notifications\Sms\TeeeotpOtpProvider;

/** Codes de vérification par teeeotp : appels conformes à la documentation, clé jamais dans les erreurs. */
final class OtpTest extends TestCase
{
    /** @param list<array{status: int, body: string}> $replies */
    private function provider(array $replies, array &$calls): TeeeotpOtpProvider
    {
        return new TeeeotpOtpProvider('https://trugroup.cm/teeeotp', 'sk_test_x', function (string $method, string $url, array $headers, ?string $json) use (&$replies, &$calls) {
            $calls[] = ['url' => $url, 'headers' => $headers, 'body' => json_decode((string) $json, true)];
            return array_shift($replies);
        });
    }

    public function testSendsThenVerifiesWithTheRequestIdentifier(): void
    {
        $calls = [];
        $otp = $this->provider([
            ['status' => 202, 'body' => '{"requestId":"9b2f","expiresIn":300,"status":"queued"}'],
            ['status' => 200, 'body' => '{"valid":false,"reason":"invalid_code","attemptsLeft":4}'],
            ['status' => 200, 'body' => '{"valid":true,"phone":"+237690112200","purpose":"activation"}'],
        ], $calls);
        $id = $otp->start('+237 690 11 22 00', 'activation');
        $this->assertSame('9b2f', $id);
        $this->assertSame('https://trugroup.cm/teeeotp/v1/otp/send', $calls[0]['url']);
        $this->assertSame(['phone' => '690112200', 'purpose' => 'activation', 'length' => 6], $calls[0]['body']);
        $this->assertContains('X-Api-Key: sk_test_x', $calls[0]['headers']);
        $this->assertFalse($otp->check($id, '111111'));
        $this->assertTrue($otp->check($id, '482913'));
        $this->assertSame(['requestId' => '9b2f', 'code' => '482913'], $calls[2]['body']);
    }

    public function testRefusalsBecomeErrorsWithoutTheKey(): void
    {
        $calls = [];
        $otp = $this->provider([['status' => 429, 'body' => '{"error":{"code":"TOO_MANY_REQUESTS","retryAfter":120}}']], $calls);
        try {
            $otp->start('690112200', 'activation');
            $this->fail();
        } catch (SmsException $e) {
            $this->assertSame(['TOO_MANY_REQUESTS', 120], [$e->errorCode, $e->retryAfter]);
            $this->assertStringNotContainsString('sk_test_x', $e->getMessage());
        }
    }
}

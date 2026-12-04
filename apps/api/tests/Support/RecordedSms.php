<?php
declare(strict_types=1);

namespace Sanara\Tests\Support;

use Sanara\Modules\Notifications\Sms\SmsProvider;

/** Double de test : garde les SMS envoyés au lieu de les envoyer réellement. */
final class RecordedSms implements SmsProvider
{
    /** @var list<array{0: string, 1: string}> */
    public array $sent = [];

    public function send(string $phone, string $message): string
    {
        $this->sent[] = [$phone, $message];
        return 'test-' . count($this->sent);
    }
}

<?php
declare(strict_types=1);

namespace Sanara\Tests\Applications;

use PHPUnit\Framework\TestCase;
use Sanara\Common\Auth\PasswordHasher;
use Sanara\Common\Clock;
use Sanara\Common\Errors\ApiException;
use Sanara\Common\Persistence\Db;
use Sanara\Common\Persistence\Seeder;
use Sanara\Common\Persistence\UserRepository;
use Sanara\Modules\Applications\ActivationService;
use Sanara\Modules\Notifications\Sms\LocalOtpProvider;
use Sanara\Modules\Notifications\Sms\SmsProvider;
use Sanara\Tests\Support\TestDb;

/** T284, maquette A6 : mot de passe, puis code à 6 chiffres envoyé par SMS au responsable. */
final class ActivationSmsTest extends TestCase
{
    private Db $db;
    private Clock $clock;
    private ActivationService $svc;
    /** @var list<array{0: string, 1: string}> */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->db = TestDb::create();
        Seeder::roles($this->db);
        $this->clock = Clock::fixed('2026-11-24T10:00:00Z');
        $users = new UserRepository($this->db, $this->clock);
        $users->create(['email' => 'o@x.cm', 'role_code' => 'owner', 'tenant_id' => 'T1', 'phone' => '+237 690 11 22 00', 'status' => 'pending_activation', 'password_hash' => '!x']);
        $users->create(['email' => 'sans@x.cm', 'role_code' => 'cashier', 'tenant_id' => 'T1', 'status' => 'pending_activation', 'password_hash' => '!x']);
        foreach (['tok-ok' => 'o@x.cm', 'tok-sans' => 'sans@x.cm'] as $token => $email) {
            $id = $this->db->one('SELECT id FROM users WHERE email = ?', [$email])['id'];
            $this->db->insert('activation_tokens', ['id' => 'A' . $token, 'user_id' => $id, 'token_hash' => hash('sha256', $token), 'expires_at' => '2026-11-26 10:00:00.000', 'created_at' => '2026-11-24 10:00:00.000']);
        }
        $sms = new class ($this->sent) implements SmsProvider {
            /** @param list<array{0: string, 1: string}> $sent */
            public function __construct(private array &$sent)
            {
            }

            public function send(string $phone, string $message): string
            {
                $this->sent[] = [$phone, $message];
                return 'x';
            }
        };
        $this->svc = new ActivationService($this->db, $this->clock, new PasswordHasher(), new LocalOtpProvider($this->db, $this->clock, $sms, true));
    }

    private function stateOf(string $email): string
    {
        return (string) $this->db->one('SELECT status FROM users WHERE email = ?', [$email])['status'];
    }

    public function testThePasswordIsKeptUntilTheSmsCodeIsConfirmed(): void
    {
        $step = $this->svc->start('tok-ok', 'Motdepasse#2026');
        $this->assertSame(['sms_required' => true, 'phone' => '+237 •• •• •• 00'], $step);
        $this->assertSame('pending_activation', $this->stateOf('o@x.cm'), 'pas encore actif');
        $this->assertCount(1, $this->sent);
        $this->assertStringContainsString('000000', $this->sent[0][1]);

        try {
            $this->svc->confirm('tok-ok', '123456');
            $this->fail();
        } catch (ApiException $e) {
            $this->assertSame('invalid_code', $e->errorCode);
        }
        $this->svc->confirm('tok-ok', '000000');
        $this->assertSame('active', $this->stateOf('o@x.cm'));
        $this->assertStringStartsWith('$argon2id$', (string) $this->db->one('SELECT password_hash FROM users WHERE email = ?', ['o@x.cm'])['password_hash']);
        $this->assertFalse($this->svc->isUsable('tok-ok'), 'lien à usage unique');
    }

    public function testACodeCanBeSentAgainAndOnlyTheLastOneCounts(): void
    {
        $this->svc->start('tok-ok', 'Motdepasse#2026');
        $this->svc->resend('tok-ok');
        $this->assertCount(2, $this->sent);
        $this->svc->confirm('tok-ok', '000000');
        $this->assertSame('active', $this->stateOf('o@x.cm'));
    }

    public function testAnAccountWithoutPhoneIsActivatedAtOnce(): void
    {
        $this->assertSame(['sms_required' => false], $this->svc->start('tok-sans', 'Motdepasse#2026'));
        $this->assertSame('active', $this->stateOf('sans@x.cm'));
        $this->assertSame([], $this->sent);
    }

    public function testNoCodeWithoutAPasswordFirst(): void
    {
        $this->expectException(ApiException::class);
        $this->svc->confirm('tok-ok', '000000');
    }
}

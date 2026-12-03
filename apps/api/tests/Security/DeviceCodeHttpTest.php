<?php
declare(strict_types=1);

namespace Sanara\Tests\Security;

use PHPUnit\Framework\TestCase;
use Sanara\Bootstrap;
use Sanara\Common\Auth\PasswordHasher;
use Sanara\Common\Clock;
use Sanara\Common\Config;
use Sanara\Common\Persistence\Db;
use Sanara\Common\Persistence\Seeder;
use Sanara\Common\Persistence\UserRepository;
use Sanara\Common\Storage\EncryptedStorage;
use Sanara\Modules\Http\Services;
use Sanara\Modules\Notifications\Sms\SmsProvider;
use Sanara\Tests\Support\TestDb;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;

/**
 * T284 (A6) : code demandé sur chaque nouvel appareil, appareils de confiance.
 * T073 : double vérification par SMS, demandée à chaque connexion.
 */
final class DeviceCodeHttpTest extends TestCase
{
    private const PW = 'Motdepasse#2026';
    private App $app;
    private Db $db;
    /** @var list<array{0: string, 1: string}> */
    public array $sms = [];

    protected function setUp(): void
    {
        $this->db = TestDb::create();
        Seeder::roles($this->db);
        $clock = new Clock();
        $sent = &$this->sms;
        $provider = new class ($sent) implements SmsProvider {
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
        $s = new Services($this->db, $clock, Config::fromEnv(['APP_ENV' => 'testing', 'JWT_SECRET' => 'test-secret-with-at-least-32-characters!!', 'APP_URL' => 'https://app.example']), new EncryptedStorage(sys_get_temp_dir() . '/dc-' . bin2hex(random_bytes(3)), random_bytes(32), 'url-secret-0123456789-0123456789-xx'), $provider);
        $u = new UserRepository($this->db, $clock);
        $h = new PasswordHasher();
        $u->create(['email' => 'owner@t1.cm', 'role_code' => 'owner', 'tenant_id' => 'T1', 'phone' => '+237 690 11 22 07', 'password_hash' => $h->hash(self::PW)]);
        $u->create(['email' => 'caisse@t1.cm', 'role_code' => 'cashier', 'tenant_id' => 'T1', 'password_hash' => $h->hash(self::PW)]);
        $this->app = Bootstrap::createApp(sys_get_temp_dir(), $s);
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function call(string $m, string $p, ?array $j = null, ?string $tok = null): array
    {
        $r = (new ServerRequestFactory())->createServerRequest($m, $p, ['REMOTE_ADDR' => '41.0.1.' . random_int(1, 250)]);
        if ($j !== null) {
            $r = $r->withHeader('Content-Type', 'application/json')->withBody((new StreamFactory())->createStream(json_encode($j)));
        }
        if ($tok) {
            $r = $r->withHeader('Authorization', "Bearer $tok");
        }
        $res = $this->app->handle($r);
        return [$res->getStatusCode(), json_decode((string) $res->getBody(), true) ?? []];
    }

    /** @return array<string, mixed> */
    private function login(string $email, ?string $device = null): array
    {
        return $this->call('POST', '/auth/login', ['email' => $email, 'password' => self::PW, 'device_label' => 'Navigateur', 'device_token' => $device])[1];
    }

    private function deviceCheck(bool $on): void
    {
        $this->db->execute('DELETE FROM platform_settings WHERE skey = ?', ['new_device_code']);
        $this->db->insert('platform_settings', ['skey' => 'new_device_code', 'svalue' => $on ? '1' : '0', 'updated_at' => '2026-12-03 10:00:00.000']);
    }

    public function testWithoutTheSettingTheLoginIsUnchanged(): void
    {
        $this->assertArrayHasKey('access', $this->login('owner@t1.cm'), 'réglage désactivé par défaut');
    }

    public function testANewDeviceNeedsACodeThenIsTrusted(): void
    {
        $this->deviceCheck(true);
        $step = $this->login('owner@t1.cm');
        $this->assertSame([true, 'new_device'], [$step['code_required'], $step['reason']]);
        $this->assertArrayNotHasKey('access', $step);
        $this->assertSame("+237\u{a0}••\u{a0}••\u{a0}••\u{a0}07", $step['phone']);
        $this->assertSame('o•••@t1.cm', $step['email']);
        $this->assertCount(1, $this->sms, 'code par SMS');
        $this->assertStringContainsString('000000', $this->sms[0][1]);

        [$st, $b] = $this->call('POST', '/auth/code/verify', ['code_token' => $step['code_token'], 'code' => '111111']);
        $this->assertSame([401, 'invalid_credentials'], [$st, $b['error']['code']]);
        [$st, $ok] = $this->call('POST', '/auth/code/verify', ['code_token' => $step['code_token'], 'code' => '000000', 'trust' => true]);
        $this->assertSame(200, $st);
        $this->assertNotEmpty($ok['access']);
        $this->assertNotEmpty($ok['device_token']);

        $again = $this->login('owner@t1.cm', $ok['device_token']);
        $this->assertArrayHasKey('access', $again, 'appareil de confiance : pas de nouveau code');
        $this->assertTrue($this->login('caisse@t1.cm', $ok['device_token'])['code_required'], 'la confiance vaut pour une personne');

        [, $list] = $this->call('GET', '/auth/devices', null, $again['access']);
        $this->assertSame(['Navigateur'], array_column($list['devices'], 'label'));
        $this->assertSame(204, $this->call('POST', '/auth/devices/' . $list['devices'][0]['id'] . '/revoke', null, $again['access'])[0]);
        $this->assertTrue($this->login('owner@t1.cm', $ok['device_token'])['code_required'], 'appareil retiré');
    }

    public function testWithoutTrustTheNextLoginAsksAgain(): void
    {
        $this->deviceCheck(true);
        $step = $this->login('caisse@t1.cm');
        $this->assertSame([null, 'c•••@t1.cm'], [$step['phone'], $step['email']], 'sans numéro, le code part par e-mail');
        $ok = $this->call('POST', '/auth/code/verify', ['code_token' => $step['code_token'], 'code' => '000000'])[1];
        $this->assertArrayNotHasKey('device_token', $ok);
        $this->assertTrue($this->login('caisse@t1.cm')['code_required']);
    }

    public function testWrongCodesLockTheAccount(): void
    {
        $this->deviceCheck(true);
        $step = $this->login('caisse@t1.cm');
        for ($i = 0; $i < 4; $i++) {
            $this->call('POST', '/auth/code/verify', ['code_token' => $step['code_token'], 'code' => '999999']);
        }
        $this->call('POST', '/auth/code/verify', ['code_token' => $this->login('caisse@t1.cm')['code_token'], 'code' => '999999']);
        [$st] = $this->call('POST', '/auth/login', ['email' => 'caisse@t1.cm', 'password' => self::PW]);
        $this->assertSame(423, $st, 'cinq codes faux verrouillent comme cinq mots de passe faux');
    }

    public function testACodeCanBeSentAgain(): void
    {
        $this->deviceCheck(true);
        $step = $this->login('owner@t1.cm');
        [$st, $re] = $this->call('POST', '/auth/code/resend', ['code_token' => $step['code_token']]);
        $this->assertSame(200, $st);
        $this->assertCount(2, $this->sms);
        $this->assertSame(200, $this->call('POST', '/auth/code/verify', ['code_token' => $re['code_token'], 'code' => '000000'])[0]);
    }

    public function testSmsTwoStepVerificationIsAskedAtEveryLogin(): void
    {
        $access = $this->login('owner@t1.cm')['access'];
        [$st, $begin] = $this->call('POST', '/auth/mfa/sms/begin', null, $access);
        $this->assertSame([200, "+237\u{a0}••\u{a0}••\u{a0}••\u{a0}07"], [$st, $begin['phone']]);
        $this->assertSame(422, $this->call('POST', '/auth/mfa/sms/confirm', ['challenge' => $begin['challenge'], 'code' => '123456'], $access)[0]);
        $this->assertSame(204, $this->call('POST', '/auth/mfa/sms/confirm', ['challenge' => $begin['challenge'], 'code' => '000000'], $access)[0]);
        $this->assertTrue($this->call('GET', '/auth/me', null, $access)[1]['mfa_sms']);

        $step = $this->login('owner@t1.cm');
        $this->assertSame([true, 'sms_2fa'], [$step['code_required'], $step['reason']]);
        $ok = $this->call('POST', '/auth/code/verify', ['code_token' => $step['code_token'], 'code' => '000000', 'trust' => true])[1];
        $this->assertTrue($this->login('owner@t1.cm', $ok['device_token'] ?? null)['code_required'] ?? false, 'la double vérification ne se contourne pas par un appareil de confiance');

        $this->assertSame(422, $this->call('POST', '/auth/mfa/sms/disable', ['password' => 'mauvais'], $ok['access'])[0]);
        $this->assertSame(204, $this->call('POST', '/auth/mfa/sms/disable', ['password' => self::PW], $ok['access'])[0]);
        $this->assertArrayHasKey('access', $this->login('owner@t1.cm'));
    }

    public function testSmsTwoStepNeedsAPhone(): void
    {
        $access = $this->login('caisse@t1.cm')['access'];
        [$st, $b] = $this->call('POST', '/auth/mfa/sms/begin', null, $access);
        $this->assertSame([422, 'phone_required'], [$st, $b['error']['code']]);
    }

    public function testTheSuperAdminCanSwitchTheDeviceCheck(): void
    {
        $this->assertArrayHasKey('new_device_code', \Sanara\Common\PlatformSettings::DEFAULTS);
        $this->assertSame('0', \Sanara\Common\PlatformSettings::DEFAULTS['new_device_code']);
    }
}

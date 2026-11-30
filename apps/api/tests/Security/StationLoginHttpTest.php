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
use Sanara\Tests\Support\TestDb;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;

/** T285, maquette A7 : connexion « Code PIN caisse » sur un poste reconnu de la pharmacie. */
final class StationLoginHttpTest extends TestCase
{
    private const PW = 'Motdepasse#2026';
    private App $app;
    private Db $db;
    /** @var array<string, string> */
    private array $ids = [];

    protected function setUp(): void
    {
        $this->db = TestDb::create();
        Seeder::roles($this->db);
        $clock = new Clock();
        $s = new Services($this->db, $clock, Config::fromEnv(['APP_ENV' => 'testing', 'JWT_SECRET' => 'test-secret-with-at-least-32-characters!!', 'APP_URL' => 'https://app.example']), new EncryptedStorage(sys_get_temp_dir() . '/st-' . bin2hex(random_bytes(3)), random_bytes(32), 'url-secret-0123456789-0123456789-xx'));
        $u = new UserRepository($this->db, $clock);
        $h = new PasswordHasher();
        foreach ([['owner@t1.cm', 'owner', 'T1', 'Dr Ngo'], ['caisse@t1.cm', 'cashier', 'T1', 'Awa Bello'], ['sanspin@t1.cm', 'cashier', 'T1', null], ['autre@t2.cm', 'cashier', 'T2', 'Autre']] as [$email, $role, $tenant, $name]) {
            $this->ids[$email] = $u->create(['email' => $email, 'role_code' => $role, 'tenant_id' => $tenant, 'password_hash' => $h->hash(self::PW)]);
            $this->db->execute('UPDATE users SET display_name = ? WHERE id = ?', [$name, $this->ids[$email]]);
        }
        $this->app = Bootstrap::createApp(sys_get_temp_dir(), $s);
        foreach (['owner@t1.cm' => '1234', 'caisse@t1.cm' => '4821', 'autre@t2.cm' => '1111'] as $email => $pin) {
            $this->call('PUT', '/auth/pin', ['pin' => $pin], $this->login($email));
        }
    }

    private function login(string $email): string
    {
        return $this->call('POST', '/auth/login', ['email' => $email, 'password' => self::PW])[1]['access'];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function call(string $m, string $p, ?array $j = null, ?string $tok = null): array
    {
        $r = (new ServerRequestFactory())->createServerRequest($m, $p, ['REMOTE_ADDR' => '41.0.0.' . random_int(1, 250)]);
        if ($j !== null) {
            $r = $r->withHeader('Content-Type', 'application/json')->withBody((new StreamFactory())->createStream(json_encode($j)));
        }
        if ($tok) {
            $r = $r->withHeader('Authorization', "Bearer $tok");
        }
        $res = $this->app->handle($r);
        return [$res->getStatusCode(), json_decode((string) $res->getBody(), true) ?? []];
    }

    private function station(): string
    {
        [$st, $b] = $this->call('POST', '/auth/station', ['label' => 'Caisse 1'], $this->login('owner@t1.cm'));
        $this->assertSame(201, $st);
        return $b['station_token'];
    }

    public function testARememberedStationListsTheTeamWithAPinAndOpensASession(): void
    {
        $token = $this->station();
        [$st, $b] = $this->call('POST', '/auth/station/staff', ['station_token' => $token]);
        $this->assertSame(200, $st);
        $this->assertSame(['Awa Bello', 'Dr Ngo'], array_column($b['staff'], 'name'), 'seuls les membres de cette pharmacie ayant choisi un PIN');
        $this->assertArrayNotHasKey('email', $b['staff'][0], "pas d'adresse affichée sur un poste partagé");

        [$st, $r] = $this->call('POST', '/auth/pin-login', ['station_token' => $token, 'user_id' => $this->ids['caisse@t1.cm'], 'pin' => '4821']);
        $this->assertSame(200, $st);
        [$st, $me] = $this->call('GET', '/auth/me', null, $r['access']);
        $this->assertSame([200, 'cashier', 'T1'], [$st, $me['role'], $me['tenant_id']]);
        $this->assertNotEmpty($r['refresh']);
    }

    public function testAWrongPinIsRefusedThenLocksAfterFiveTries(): void
    {
        $token = $this->station();
        $try = fn (string $pin) => $this->call('POST', '/auth/pin-login', ['station_token' => $token, 'user_id' => $this->ids['caisse@t1.cm'], 'pin' => $pin]);
        for ($i = 0; $i < 5; $i++) {
            [$st, $b] = $try('0000');
            $this->assertSame([401, 'invalid_credentials'], [$st, $b['error']['code']]);
        }
        [$st, $b] = $try('4821');
        $this->assertSame([423, 'account_locked'], [$st, $b['error']['code']], 'le bon PIN ne passe plus');
    }

    public function testNoPinLoginWithoutAValidStationOrForAnotherPharmacy(): void
    {
        $token = $this->station();
        $this->assertSame(401, $this->call('POST', '/auth/station/staff', ['station_token' => 'faux'])[0]);
        $this->assertSame(401, $this->call('POST', '/auth/pin-login', ['station_token' => 'faux', 'user_id' => $this->ids['caisse@t1.cm'], 'pin' => '4821'])[0]);
        $this->assertSame(401, $this->call('POST', '/auth/pin-login', ['station_token' => $token, 'user_id' => $this->ids['autre@t2.cm'], 'pin' => '1111'])[0], 'membre d\'une autre pharmacie');
        $this->assertSame(401, $this->call('POST', '/auth/pin-login', ['station_token' => $token, 'user_id' => $this->ids['sanspin@t1.cm'], 'pin' => '0000'])[0]);
    }

    public function testTheOwnerSeesAndForgetsStations(): void
    {
        $token = $this->station();
        $owner = $this->login('owner@t1.cm');
        [$st, $list] = $this->call('GET', '/app/stations', null, $owner);
        $this->assertSame([200, ['Caisse 1']], [$st, array_column($list['stations'], 'label')]);
        $this->assertSame(403, $this->call('GET', '/app/stations', null, $this->login('caisse@t1.cm'))[0], 'réservé à la gestion de l\'équipe');
        $this->assertSame(204, $this->call('POST', '/app/stations/' . $list['stations'][0]['id'] . '/revoke', null, $owner)[0]);
        $this->assertSame(401, $this->call('POST', '/auth/station/staff', ['station_token' => $token])[0], 'poste oublié');
    }

    public function testAccountsWithTwoStepVerificationMustUseTheirEmail(): void
    {
        $token = $this->station();
        $this->db->execute('UPDATE users SET totp_enabled = 1 WHERE id = ?', [$this->ids['owner@t1.cm']]);
        $staff = $this->call('POST', '/auth/station/staff', ['station_token' => $token])[1]['staff'];
        $this->assertSame(['Awa Bello'], array_column($staff, 'name'));
        $this->assertSame(401, $this->call('POST', '/auth/pin-login', ['station_token' => $token, 'user_id' => $this->ids['owner@t1.cm'], 'pin' => '1234'])[0]);
    }

    public function testInvitedMembersKeepTheirName(): void
    {
        $owner = $this->login('owner@t1.cm');
        [$st] = $this->call('POST', '/app/team', ['name' => 'Paul Eto', 'email' => 'paul@t1.cm', 'role' => 'cashier'], $owner);
        $this->assertSame(201, $st);
        $this->assertSame('Paul Eto', $this->db->one('SELECT display_name FROM users WHERE email = ?', ['paul@t1.cm'])['display_name']);
    }
}

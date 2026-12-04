<?php
declare(strict_types=1);

namespace Sanara\Tests\Requests;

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

/** US33 (T256, T259, T260) : avis des patients modérés avant publication, textes des SMS modifiables. */
final class ReviewAndSmsTemplatesTest extends TestCase
{
    private App $app;
    private Db $db;
    private Services $s;
    private string $admin = '';

    protected function setUp(): void
    {
        $this->db = TestDb::create();
        Seeder::roles($this->db);
        Seeder::cameroon($this->db);
        $clock = Clock::fixed('2026-12-04T09:00:00Z');
        $u = new UserRepository($this->db, $clock);
        $u->create(['email' => 'sa@x.cm', 'role_code' => 'super_admin', 'password_hash' => (new PasswordHasher())->hash('Motdepasse#2026')]);
        $this->db->insert('tenants', ['id' => 'T1', 'country_code' => 'CM', 'name' => 'Pharmacie T1', 'slug' => 't1', 'status' => 'active', 'phone' => '+237600000001', 'public_visible' => 1, 'currency' => 'XAF', 'autonomy_level' => 1, 'license_number' => 'AG-T1', 'created_at' => '2026-01-01 00:00:00.000', 'updated_at' => '2026-01-01 00:00:00.000']);
        foreach (['R1' => 'picked_up', 'R2' => 'quoted'] as $id => $status) {
            $this->db->insert('patient_requests', ['id' => $id, 'tenant_id' => 'T1', 'code' => str_repeat($id === 'R1' ? 'A' : 'B', 40), 'number' => "SAN-$id", 'first_name' => 'Awa', 'phone' => '+237690000006', 'status' => $status, 'urgent' => 0, 'locale' => 'fr', 'consent_version' => '1', 'consent_at' => '2026-12-01 10:00:00.000', 'consent_ip_hash' => str_repeat('0', 64), 'created_at' => '2026-12-01 10:00:00.000', 'updated_at' => '2026-12-02 10:00:00.000']);
        }
        $this->s = new Services($this->db, $clock, Config::fromEnv(['APP_ENV' => 'testing', 'MFA_ADMIN' => '0', 'JWT_SECRET' => 'test-secret-with-at-least-32-characters!!']), new EncryptedStorage(sys_get_temp_dir() . '/rv-' . bin2hex(random_bytes(3)), random_bytes(32), 'url-secret-0123456789-0123456789-xx'));
        $this->app = Bootstrap::createApp(sys_get_temp_dir(), $this->s);
        $this->s->publicProjection->refreshAll();
        $this->admin = (string) $this->call('POST', '/auth/login', ['email' => 'sa@x.cm', 'password' => 'Motdepasse#2026'])[1]['access'];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function call(string $method, string $path, ?array $json = null, ?string $token = null): array
    {
        $r = (new ServerRequestFactory())->createServerRequest($method, $path, ['REMOTE_ADDR' => '41.0.20.' . random_int(1, 250)]);
        parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
        $r = $r->withQueryParams($query);
        if ($json !== null) {
            $r = $r->withHeader('Content-Type', 'application/json')->withBody((new StreamFactory())->createStream(json_encode($json)));
        }
        if ($token) {
            $r = $r->withHeader('Authorization', "Bearer $token");
        }
        $res = $this->app->handle($r);
        return [$res->getStatusCode(), json_decode((string) $res->getBody(), true) ?? []];
    }

    public function testAReviewIsPublishedOnlyAfterModeration(): void
    {
        $pharmacy = (string) $this->db->one('SELECT id FROM public_pharmacies WHERE tenant_id = ?', ['T1'])['id'];
        $this->assertSame(409, $this->call('POST', '/public/requests/' . str_repeat('B', 40) . '/review', ['rating' => 5])[0], 'commande pas encore retirée');
        $this->assertSame(422, $this->call('POST', '/public/requests/' . str_repeat('A', 40) . '/review', ['rating' => 6])[0]);
        $this->assertSame(204, $this->call('POST', '/public/requests/' . str_repeat('A', 40) . '/review', ['rating' => 4, 'comment' => 'Accueil rapide, <b>merci</b>'])[0]);
        $this->assertSame(409, $this->call('POST', '/public/requests/' . str_repeat('A', 40) . '/review', ['rating' => 1])[0], 'un seul avis par commande');
        $this->assertSame(0, $this->call('GET', "/public/pharmacies/$pharmacy")[1]['reviews']['count'], 'pas publié avant modération');

        $queue = $this->call('GET', '/admin/reviews?status=pending', null, $this->admin)[1]['items'];
        $this->assertSame([['Pharmacie T1', 4, 'Accueil rapide, merci']], array_map(static fn ($r) => [$r['pharmacy'], $r['rating'], $r['comment']], $queue));
        $this->assertSame(204, $this->call('POST', "/admin/reviews/{$queue[0]['id']}", ['decision' => 'approved'], $this->admin)[0]);
        $reviews = $this->call('GET', "/public/pharmacies/$pharmacy")[1]['reviews'];
        $this->assertSame([4.0, 1, 'Accueil rapide, merci'], [(float) $reviews['average'], $reviews['count'], $reviews['latest'][0]['comment']]);
    }

    public function testSmsTextsAreEditableWithTheirVariables(): void
    {
        $list = $this->call('GET', '/admin/templates', null, $this->admin)[1]['items'];
        $sms = array_values(array_filter($list, static fn ($t) => $t['channel'] === 'sms' && $t['code'] === 'sms_code' && $t['locale'] === 'fr'))[0];
        $this->assertSame(['code'], $sms['variables']);
        $this->assertSame(422, $this->call('PUT', '/admin/templates/sms_code/fr', ['subject' => '', 'body' => 'Code {{inconnu}}'], $this->admin)[0]);
        $this->assertSame(422, $this->call('PUT', '/admin/templates/sms_code/fr', ['subject' => '', 'body' => str_repeat('x', 301)], $this->admin)[0]);
        $this->assertSame(204, $this->call('PUT', '/admin/templates/sms_code/fr', ['subject' => '', 'body' => 'Votre code Sanara : {{code}}'], $this->admin)[0]);
        $this->assertSame('Votre code Sanara : 123456', $this->s->smsTexts->render('sms_code', ['code' => '123456']));
    }
}

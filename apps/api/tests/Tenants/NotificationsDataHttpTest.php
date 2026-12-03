<?php
declare(strict_types=1);

namespace Sanara\Tests\Tenants;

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

/** US35 (T261 à T266) : préférences respectées, centre de notifications, export complet, consentements, conservation. */
final class NotificationsDataHttpTest extends TestCase
{
    private const PW = 'Motdepasse#2026';
    private App $app;
    private Db $db;
    private Clock $clock;
    private Services $s;
    private EncryptedStorage $storage;
    /** @var array<string, string> */
    private array $tokens = [];

    protected function setUp(): void
    {
        $this->db = TestDb::create();
        Seeder::roles($this->db);
        Seeder::cameroon($this->db);
        // Lundi 7 décembre 2026.
        $this->clock = Clock::fixed('2026-12-07T09:00:00Z');
        $users = new UserRepository($this->db, $this->clock);
        $hash = (new PasswordHasher())->hash(self::PW);
        foreach (['owner', 'cashier'] as $role) {
            $users->create(['email' => "$role@t.cm", 'role_code' => $role, 'tenant_id' => 'T1', 'password_hash' => $hash]);
        }
        $this->db->insert('tenants', ['id' => 'T1', 'country_code' => 'CM', 'name' => 'Pharmacie T1', 'slug' => 't1', 'status' => 'active', 'public_visible' => 1, 'currency' => 'XAF', 'autonomy_level' => 1, 'license_number' => 'AG-T1', 'created_at' => '2026-01-01 00:00:00.000', 'updated_at' => '2026-01-01 00:00:00.000']);
        $this->storage = new EncryptedStorage(sys_get_temp_dir() . '/nd-' . bin2hex(random_bytes(3)), random_bytes(32), 'url-secret-0123456789-0123456789-xx');
        $this->s = new Services($this->db, $this->clock, Config::fromEnv(['APP_ENV' => 'testing', 'JWT_SECRET' => 'test-secret-with-at-least-32-characters!!']), $this->storage);
        $this->app = Bootstrap::createApp(sys_get_temp_dir(), $this->s);
    }

    /** @return array{0: int, 1: array<string, mixed>, 2: string} */
    private function call(string $method, string $path, ?array $json = null, string $user = 'owner'): array
    {
        $r = (new ServerRequestFactory())->createServerRequest($method, $path, ['REMOTE_ADDR' => '41.0.18.' . random_int(1, 250)]);
        if ($json !== null) {
            $r = $r->withHeader('Content-Type', 'application/json')->withBody((new StreamFactory())->createStream(json_encode($json)));
        }
        if (!isset($this->tokens[$user])) {
            $login = (new ServerRequestFactory())->createServerRequest('POST', '/auth/login', ['REMOTE_ADDR' => '41.0.18.1'])
                ->withHeader('Content-Type', 'application/json')
                ->withBody((new StreamFactory())->createStream(json_encode(['email' => "$user@t.cm", 'password' => self::PW])));
            $this->tokens[$user] = (string) json_decode((string) $this->app->handle($login)->getBody(), true)['access'];
        }
        $res = $this->app->handle($r->withHeader('Authorization', "Bearer {$this->tokens[$user]}"));
        $body = (string) $res->getBody();
        return [$res->getStatusCode(), json_decode($body, true) ?? [], $body];
    }

    public function testPreferencesAreRespectedAndNotificationsLandInTheInbox(): void
    {
        $prefs = $this->call('GET', '/app/notifications/prefs')[1]['prefs'];
        $this->assertSame(['inapp' => true, 'email' => true, 'sms' => false], $prefs['weekly_report']);
        $this->assertArrayNotHasKey('weekly_report', $this->call('GET', '/app/notifications/prefs', null, 'cashier')[1]['prefs'], 'seulement les événements de son rôle');
        $this->assertSame(204, $this->call('PUT', '/app/notifications/prefs', ['event' => 'weekly_report', 'channel' => 'email', 'enabled' => false])[0]);
        $this->assertSame(422, $this->call('PUT', '/app/notifications/prefs', ['event' => 'inconnu', 'channel' => 'email', 'enabled' => true])[0]);

        $this->s->tenant->set('T1');
        $this->s->reports->sendWeekly();
        $this->assertNull($this->db->one("SELECT id FROM jobs WHERE payload LIKE '%weekly_report%'"), 'e-mail désactivé : rien n’est envoyé');
        $inbox = $this->call('GET', '/app/notifications')[1];
        $this->assertSame(1, $inbox['unread']);
        $this->assertStringStartsWith('Votre semaine du', $inbox['items'][0]['title']);
        $this->assertSame([], $this->call('GET', '/app/notifications', null, 'cashier')[1]['items'], 'le caissier n’a pas les rapports');
        $this->assertSame(204, $this->call('POST', '/app/notifications/read', [])[0]);
        $this->assertSame(0, $this->call('GET', '/app/notifications')[1]['unread']);
    }

    public function testTheFullExportIsAZipWithoutSecrets(): void
    {
        $this->call('POST', '/app/products', ['name' => 'Paracétamol', 'regulatory_status' => 'free', 'sale_price' => 500, 'purchase_price' => 300, 'vat_bp' => 0]);
        [$st, , $bytes] = $this->call('GET', '/app/export');
        $this->assertSame(200, $st);
        $path = tempnam(sys_get_temp_dir(), 'zip');
        file_put_contents($path, $bytes);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path));
        $this->assertNotFalse($zip->locateName('produits.csv'));
        $this->assertNotFalse($zip->locateName('registre_stupefiants.csv'));
        $this->assertStringContainsString('Paracétamol', (string) $zip->getFromName('produits.csv'));
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $this->assertStringNotContainsString('argon2', (string) $zip->getFromIndex($i), 'aucun mot de passe');
        }
        $zip->close();
        @unlink($path);
        $this->assertSame(403, $this->call('GET', '/app/export', null, 'cashier')[0]);
    }

    public function testConsentsAreJournalledAndRequestPhotosArePurgedAfterTheRetentionPeriod(): void
    {
        $this->call('POST', '/app/patients', ['first_name' => 'Awa', 'last_name' => 'Bello', 'consent' => true]);
        $customer = $this->call('POST', '/app/customers', ['name' => 'Mme Ekwalla', 'phone' => '+237 690 00 00 06', 'credit_limit' => 0, 'reminder_consent' => true])[1]['id'];
        $this->call('POST', "/app/customers/$customer", ['name' => 'Mme Ekwalla', 'phone' => '+237 690 00 00 06', 'credit_limit' => 0, 'reminder_consent' => false]);
        $journal = $this->call('GET', '/app/consents')[1]['items'];
        $rows = array_map(static fn ($c) => [$c['subject_type'], $c['purpose'], $c['granted']], $journal);
        $this->assertContains(['patient', 'data_storage', true], $rows);
        $this->assertContains(['customer', 'reminders', true], $rows);
        $this->assertContains(['customer', 'reminders', false], $rows, 'le retrait est noté');

        // Une demande retirée il y a plus de 90 jours : sa photo est effacée, la demande reste.
        $stored = $this->storage->put('%PDF-1.4 test', 'ordonnance.pdf');
        $this->db->insert('patient_requests', ['id' => 'R1', 'tenant_id' => 'T1', 'code' => str_repeat('A', 40), 'number' => 'SAN-00001', 'first_name' => 'Awa', 'phone' => '+237690000006', 'status' => 'picked_up', 'urgent' => 0, 'locale' => 'fr', 'consent_version' => '1', 'consent_at' => '2026-08-01 10:00:00.000', 'consent_ip_hash' => str_repeat('0', 64), 'created_at' => '2026-08-01 10:00:00.000', 'updated_at' => '2026-08-02 10:00:00.000']);
        $this->db->insert('request_documents', ['id' => 'D1', 'tenant_id' => 'T1', 'request_id' => 'R1', 'storage_id' => $stored['id'], 'original_name' => 'ordonnance.pdf', 'mime' => 'application/pdf', 'size_bytes' => 13, 'sha256' => $stored['sha256'], 'created_at' => '2026-08-01 10:00:00.000']);
        $this->assertContains(['patient_request', 'prescription_transmission', true], array_map(static fn ($c) => [$c['subject_type'], $c['purpose'], $c['granted']], $this->call('GET', '/app/consents')[1]['items']));
        $this->s->tenant->set('T1');
        $this->assertSame(1, $this->s->data->purgeRequestDocuments());
        $this->assertFileDoesNotExist($this->storage->pathFor($stored['id']));
        $this->assertNotNull($this->db->one('SELECT purged_at FROM request_documents WHERE id = ?', ['D1'])['purged_at']);
        $this->assertSame(0, $this->s->data->purgeRequestDocuments(), 'une seule fois');
    }
}

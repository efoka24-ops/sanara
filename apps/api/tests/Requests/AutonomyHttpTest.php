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
use Sanara\Modules\Requests\AutonomyPolicy;
use Sanara\Tests\Support\TestDb;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;

/**
 * US25 (T206 à T215) : niveaux N1 à N3, devis automatique seulement pour des produits non réglementés
 * lus avec assez de confiance, changement de niveau confirmé et audité, fiabilité et échantillonnage.
 */
final class AutonomyHttpTest extends TestCase
{
    private const PW = 'Motdepasse#2026';
    private const PDF = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF";
    private App $app;
    private Db $db;
    private Services $s;
    private string $pharmacy;
    /** @var array<string, string> */
    private array $tokens = [];

    protected function setUp(): void
    {
        $this->db = TestDb::create();
        Seeder::roles($this->db);
        Seeder::cameroon($this->db);
        $clock = Clock::fixed('2026-12-04T09:00:00Z');
        $users = new UserRepository($this->db, $clock);
        $hash = (new PasswordHasher())->hash(self::PW);
        foreach (['owner', 'pharmacist', 'cashier'] as $role) {
            $users->create(['email' => "$role@t.cm", 'role_code' => $role, 'tenant_id' => 'T1', 'password_hash' => $hash]);
        }
        $this->db->insert('tenants', ['id' => 'T1', 'country_code' => 'CM', 'name' => 'Pharmacie T1', 'slug' => 't1', 'status' => 'active', 'phone' => '+237600000001', 'public_visible' => 1, 'currency' => 'XAF', 'autonomy_level' => 1, 'license_number' => 'AG-T1', 'created_at' => '2026-01-01 00:00:00.000', 'updated_at' => '2026-01-01 00:00:00.000']);
        $this->s = new Services($this->db, $clock, Config::fromEnv(['APP_ENV' => 'testing', 'JWT_SECRET' => 'test-secret-with-at-least-32-characters!!']), new EncryptedStorage(sys_get_temp_dir() . '/au-' . bin2hex(random_bytes(3)), random_bytes(32), 'url-secret-0123456789-0123456789-xx'));
        $this->app = Bootstrap::createApp(sys_get_temp_dir(), $this->s);
        $this->s->publicProjection->refreshAll();
        $this->pharmacy = (string) $this->db->one('SELECT id FROM public_pharmacies WHERE tenant_id = ?', ['T1'])['id'];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function call(string $method, string $path, ?array $json = null, ?string $user = null): array
    {
        $r = (new ServerRequestFactory())->createServerRequest($method, $path, ['REMOTE_ADDR' => '41.0.25.' . random_int(1, 250)]);
        if ($json !== null) {
            $r = $r->withHeader('Content-Type', 'application/json')->withBody((new StreamFactory())->createStream(json_encode($json)));
        }
        if ($user !== null) {
            $this->tokens[$user] ??= (string) $this->call('POST', '/auth/login', ['email' => "$user@t.cm", 'password' => self::PW])[1]['access'];
            $r = $r->withHeader('Authorization', "Bearer {$this->tokens[$user]}");
        }
        $res = $this->app->handle($r);
        return [$res->getStatusCode(), json_decode((string) $res->getBody(), true) ?? []];
    }

    private function product(string $name, string $status, int $stock = 10): string
    {
        $id = $this->call('POST', '/app/products', ['name' => $name, 'regulatory_status' => $status, 'sale_price' => 1500, 'purchase_price' => 900, 'vat_bp' => 0], 'owner')[1]['id'];
        $this->assertSame(201, $this->call('POST', '/app/stock/receipts', ['product_id' => $id, 'lot_number' => 'L-' . $name, 'expiry' => '2030-01-01', 'quantity' => $stock, 'unit_cost' => 900], 'owner')[0]);
        return $id;
    }

    /** @return array{0: string, 1: string} identifiant et code de suivi */
    private function request(): array
    {
        $r = $this->call('POST', "/public/pharmacies/{$this->pharmacy}/requests", [
            'consent' => true, 'first_name' => 'Awa', 'phone' => '+237 690 11 22 33', 'documents' => [['name' => 'ordonnance.pdf', 'base64' => base64_encode(self::PDF)]],
        ])[1];
        $id = (string) $this->db->one('SELECT id FROM patient_requests WHERE code = ?', [$r['code']])['id'];
        return [$id, (string) $r['code']];
    }

    /** @param list<array<string, mixed>> $lines @return array{0: int, 1: array<string, mixed>} */
    private function auto(string $id, array $lines, array $anomalies = []): array
    {
        return $this->call('POST', "/app/requests/$id/auto-quote", ['lines' => $lines, 'anomalies' => $anomalies], 'pharmacist');
    }

    public function testThePureRuleMatchesThePackageRule(): void
    {
        $ok = ['confidence' => 95, 'regulatory' => 'free', 'available' => true];
        $this->assertSame(['mode' => 'human', 'reason' => 'level'], AutonomyPolicy::decide(2, 90, [$ok]));
        $this->assertSame(['mode' => 'auto'], AutonomyPolicy::decide(3, 90, [$ok, ['regulatory' => 'prescription_only'] + $ok]));
        foreach (['list_i', 'list_ii', 'narcotic'] as $status) {
            $this->assertSame('regulated', AutonomyPolicy::decide(3, 90, [['confidence' => 10, 'regulatory' => $status] + $ok])['reason']);
        }
        $this->assertSame('low_confidence', AutonomyPolicy::decide(3, 90, [['confidence' => 89] + $ok])['reason']);
        $this->assertSame('unmatched', AutonomyPolicy::decide(3, 90, [['regulatory' => null] + $ok])['reason']);
        $this->assertSame('unavailable', AutonomyPolicy::decide(3, 90, [['available' => false] + $ok])['reason']);
        $this->assertSame('anomaly', AutonomyPolicy::decide(3, 90, [$ok], ['low_confidence'])['reason']);
        $this->assertTrue(AutonomyPolicy::suggestDowngrade(3, 85, 40, 80.0));
        $this->assertFalse(AutonomyPolicy::suggestDowngrade(3, 85, 5, 40.0));
    }

    public function testLevelChangesNeedTheOwnerAnExplicitConfirmationAndAreAudited(): void
    {
        $this->assertSame(403, $this->call('PUT', '/app/assistant/autonomy/level', ['level' => 3, 'confirm' => true], 'pharmacist')[0]);
        $this->assertSame(422, $this->call('PUT', '/app/assistant/autonomy/level', ['level' => 3], 'owner')[0], 'monter exige une confirmation');
        $this->assertSame(204, $this->call('PUT', '/app/assistant/autonomy/level', ['level' => 3, 'confirm' => true, 'reason' => 'Essai décembre'], 'owner')[0]);
        $this->assertSame(204, $this->call('PUT', '/app/assistant/autonomy/level', ['level' => 1], 'owner')[0], 'redescendre est immédiat');
        $view = $this->call('GET', '/app/assistant/autonomy', null, 'pharmacist')[1];
        $this->assertSame(1, $view['level']);
        $this->assertSame([[3, 1], [1, 3]], array_map(static fn ($h) => [$h['from'], $h['to']], $view['history']));
        $this->assertSame(2, (int) $this->db->one("SELECT COUNT(*) AS n FROM audit_logs WHERE action = 'assistant.level'")['n']);
        $this->assertSame(422, $this->call('PUT', '/app/assistant/autonomy/rules', ['min_confidence' => 30, 'sampling_percent' => 10, 'alert_below' => 85], 'owner')[0]);
        $this->assertSame(204, $this->call('PUT', '/app/assistant/autonomy/rules', ['min_confidence' => 80, 'sampling_percent' => 100, 'alert_below' => 85], 'owner')[0]);
        $this->assertSame(80, $this->call('GET', '/app/assistant/autonomy', null, 'owner')[1]['rules']['min_confidence']);
    }

    public function testAnAutomaticQuoteLeavesOnlyAtLevelThreeAndNeverWithARegulatedProduct(): void
    {
        $free = $this->product('Paracétamol 500 mg', 'free');
        $narcotic = $this->product('Morphine 10 mg', 'narcotic');
        [$first, $code] = $this->request();
        $line = ['product_id' => $free, 'quantity' => 2, 'read_text' => 'Paracetamol 500', 'read_confidence' => 96];

        $this->assertSame(['mode' => 'human', 'reason' => 'level'], $this->auto($first, [$line])[1], 'N1 : rien ne part seul');
        $this->call('PUT', '/app/assistant/autonomy/level', ['level' => 3, 'confirm' => true], 'owner');
        $this->call('PUT', '/app/assistant/autonomy/rules', ['min_confidence' => 90, 'sampling_percent' => 100, 'alert_below' => 85], 'owner');

        $this->assertSame('regulated', $this->auto($first, [$line, ['product_id' => $narcotic, 'read_confidence' => 99] + $line])[1]['reason']);
        $this->assertSame('low_confidence', $this->auto($first, [['read_confidence' => 70] + $line])[1]['reason']);
        $this->assertSame('unavailable', $this->auto($first, [['quantity' => 50] + $line])[1]['reason']);
        $this->assertSame('received', $this->db->one('SELECT status FROM patient_requests WHERE id = ?', [$first])['status'], 'la demande reste au pharmacien');

        $this->assertSame(['mode' => 'auto', 'sampled' => true], $this->auto($first, [$line])[1]);
        $this->assertSame(409, $this->auto($first, [$line])[0], 'un seul devis');
        $patient = $this->call('GET', "/public/requests/$code")[1];
        $this->assertSame(['quoted', 3, 3000], [$patient['status'], $patient['quote']['auto_level'], $patient['quote']['total']], 'T213 : niveau mentionné');

        // T212 : le devis tiré au sort revient au pharmacien ; une erreur compte dans la fiabilité.
        $samples = $this->call('GET', '/app/assistant/samples', null, 'pharmacist')[1]['items'];
        $this->assertSame(['Paracétamol 500 mg'], array_column($samples[0]['lines'], 'label'));
        $this->assertSame(204, $this->call('POST', "/app/assistant/samples/{$samples[0]['quote_id']}", ['verdict' => 'wrong'], 'pharmacist')[0]);
        $stats = $this->call('GET', '/app/assistant/autonomy', null, 'owner')[1]['stats'];
        $this->assertSame([1, 0.0, 1, 1], [$stats['lines'], (float) $stats['accepted_rate'], $stats['errors']['product_changed'], $stats['auto_quotes']]);

        // T215 (SC-007) : aucun devis automatique ne contient de produit réglementé.
        $this->assertSame([], $this->s->autonomy->regulatedInAutoQuotes());
        $this->assertSame(403, $this->call('POST', "/app/requests/$first/auto-quote", ['lines' => [$line]], 'cashier')[0]);
    }

    public function testTheOwnerIsAlertedWhenReliabilityDropsAtAHigherLevel(): void
    {
        $p = $this->product('Amoxicilline 500 mg', 'prescription_only', 200);
        $this->call('PUT', '/app/assistant/autonomy/level', ['level' => 2, 'confirm' => true], 'owner');
        for ($i = 0; $i < 20; $i++) {
            // Demandes posées directement : le dépôt public est limité par numéro de téléphone.
            $id = sprintf('01REQ%021d', $i);
            $this->db->insert('patient_requests', ['id' => $id, 'tenant_id' => 'T1', 'code' => strtoupper(bin2hex(random_bytes(20))), 'number' => "SAN-A$i", 'first_name' => 'Awa', 'phone' => '+237690000006', 'status' => 'received', 'urgent' => 0, 'locale' => 'fr', 'consent_version' => '1', 'consent_at' => '2026-12-01 10:00:00.000', 'consent_ip_hash' => str_repeat('0', 64), 'created_at' => '2026-12-01 10:00:00.000', 'updated_at' => '2026-12-01 10:00:00.000']);
            $this->call('POST', "/app/requests/$id/take", [], 'pharmacist');
            // Une lecture sur quatre corrigée : 75 % acceptées, sous le seuil de 85 %.
            $read = $i % 4 === 0 ? 'Ampicilline' : 'Amoxicilline 500 mg';
            $this->assertSame(201, $this->call('POST', "/app/requests/$id/quote", ['lines' => [['product_id' => $p, 'quantity' => 1, 'read_text' => $read, 'read_confidence' => 80]]], 'pharmacist')[0]);
        }
        $view = $this->call('GET', '/app/assistant/autonomy', null, 'owner')[1];
        $this->assertSame([20, 75.0, true], [$view['stats']['lines'], (float) $view['stats']['accepted_rate'], $view['alert']]);
        $this->assertSame(75.0, (float) $view['stats']['trend'][0]['accepted_rate']);
    }

    public function testT306OnlyAllowedFamiliesLeaveAutomaticallyAtLevelThree(): void
    {
        $famA = $this->call('POST', '/app/families', ['name' => 'Antalgiques'], 'owner')[1]['id'];
        $famB = $this->call('POST', '/app/families', ['name' => 'Antibiotiques'], 'owner')[1]['id'];
        $inA = $this->call('POST', '/app/products', ['name' => 'Paracétamol 500 mg', 'regulatory_status' => 'free', 'sale_price' => 1000, 'purchase_price' => 600, 'vat_bp' => 0, 'family_id' => $famA], 'owner')[1]['id'];
        $inB = $this->call('POST', '/app/products', ['name' => 'Amoxicilline 500 mg', 'regulatory_status' => 'free', 'sale_price' => 1200, 'purchase_price' => 700, 'vat_bp' => 0, 'family_id' => $famB], 'owner')[1]['id'];
        $noFamily = $this->call('POST', '/app/products', ['name' => 'Sans famille', 'regulatory_status' => 'free', 'sale_price' => 900, 'purchase_price' => 500, 'vat_bp' => 0], 'owner')[1]['id'];
        foreach ([$inA, $inB, $noFamily] as $p) {
            $this->call('POST', '/app/stock/receipts', ['product_id' => $p, 'lot_number' => "L-$p", 'expiry' => '2030-01-01', 'quantity' => 10, 'unit_cost' => 500], 'owner');
        }
        $this->call('PUT', '/app/assistant/autonomy/level', ['level' => 3, 'confirm' => true], 'owner');
        $this->assertSame(204, $this->call('PUT', '/app/assistant/autonomy/rules', ['min_confidence' => 90, 'sampling_percent' => 0, 'alert_below' => 85, 'allowed_families' => [$famA]], 'owner')[0]);
        $this->assertSame([$famA], $this->call('GET', '/app/assistant/autonomy', null, 'owner')[1]['rules']['allowed_families']);

        [$reqA] = $this->request();
        $this->assertSame(['mode' => 'auto', 'sampled' => false], $this->auto($reqA, [['product_id' => $inA, 'quantity' => 1, 'read_text' => 'Paracétamol', 'read_confidence' => 96]])[1], 'famille autorisée : devis automatique');

        [$reqB] = $this->request();
        $this->assertSame('family', $this->auto($reqB, [['product_id' => $inB, 'quantity' => 1, 'read_text' => 'Amoxicilline', 'read_confidence' => 96]])[1]['reason'], 'famille non autorisée');

        [$reqC] = $this->request();
        $this->assertSame('family', $this->auto($reqC, [['product_id' => $noFamily, 'quantity' => 1, 'read_text' => 'Sans famille', 'read_confidence' => 96]])[1]['reason'], 'aucune famille : refusé par prudence');

        // Sans restriction (null), toutes les familles peuvent partir seules.
        $this->assertSame(204, $this->call('PUT', '/app/assistant/autonomy/rules', ['min_confidence' => 90, 'sampling_percent' => 0, 'alert_below' => 85, 'allowed_families' => null], 'owner')[0]);
        $this->assertNull($this->call('GET', '/app/assistant/autonomy', null, 'owner')[1]['rules']['allowed_families']);
        [$reqD] = $this->request();
        $this->assertSame(['mode' => 'auto', 'sampled' => false], $this->auto($reqD, [['product_id' => $inB, 'quantity' => 1, 'read_text' => 'Amoxicilline', 'read_confidence' => 96]])[1]);
    }
}

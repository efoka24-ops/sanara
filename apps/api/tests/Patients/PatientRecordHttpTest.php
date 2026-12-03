<?php
declare(strict_types=1);

namespace Sanara\Tests\Patients;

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

/** US17 (T234 à T239) : registre des stupéfiants, délivrance partielle, allergie bloquante, anonymisation. */
final class PatientRecordHttpTest extends TestCase
{
    private const PW = 'Motdepasse#2026';
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
    private App $app;
    private Db $db;
    private Clock $clock;
    /** @var array<string, string> */
    private array $tokens = [];

    protected function setUp(): void
    {
        $this->db = TestDb::create();
        Seeder::roles($this->db);
        Seeder::cameroon($this->db);
        $this->clock = Clock::fixed('2026-12-03T09:00:00Z');
        $users = new UserRepository($this->db, $this->clock);
        $hash = (new PasswordHasher())->hash(self::PW);
        foreach (['owner' => 'Dr Ngo', 'pharmacist' => 'Dr Ekane', 'cashier' => 'Paul', 'other' => null] as $role => $name) {
            $users->create(['email' => "$role@t.cm", 'role_code' => $role === 'other' ? 'owner' : $role, 'tenant_id' => $role === 'other' ? 'T2' : 'T1', 'password_hash' => $hash, 'display_name' => $name]);
        }
        foreach (['T1', 'T2'] as $t) {
            $this->db->insert('tenants', ['id' => $t, 'country_code' => 'CM', 'name' => "Pharmacie $t", 'slug' => strtolower($t), 'status' => 'active', 'public_visible' => 0, 'currency' => 'XAF', 'autonomy_level' => 1, 'license_number' => "AG-$t", 'created_at' => '2026-01-01 00:00:00.000', 'updated_at' => '2026-01-01 00:00:00.000']);
        }
        $s = new Services($this->db, $this->clock, Config::fromEnv(['APP_ENV' => 'testing', 'JWT_SECRET' => 'test-secret-with-at-least-32-characters!!']), new EncryptedStorage(sys_get_temp_dir() . '/pt-' . bin2hex(random_bytes(3)), random_bytes(32), 'url-secret-0123456789-0123456789-xx'));
        $this->app = Bootstrap::createApp(sys_get_temp_dir(), $s);
    }

    /** @return array{0: int, 1: array<string, mixed>, 2: string} */
    private function call(string $method, string $path, ?array $json = null, string $user = 'pharmacist'): array
    {
        $r = (new ServerRequestFactory())->createServerRequest($method, $path, ['REMOTE_ADDR' => '41.0.16.' . random_int(1, 250)]);
        parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
        $r = $r->withQueryParams($query);
        if ($json !== null) {
            $r = $r->withHeader('Content-Type', 'application/json')->withBody((new StreamFactory())->createStream(json_encode($json)));
        }
        if (!isset($this->tokens[$user])) {
            $login = (new ServerRequestFactory())->createServerRequest('POST', '/auth/login', ['REMOTE_ADDR' => '41.0.16.1'])
                ->withHeader('Content-Type', 'application/json')
                ->withBody((new StreamFactory())->createStream(json_encode(['email' => "$user@t.cm", 'password' => self::PW])));
            $this->tokens[$user] = (string) json_decode((string) $this->app->handle($login)->getBody(), true)['access'];
        }
        $res = $this->app->handle($r->withHeader('Authorization', "Bearer {$this->tokens[$user]}"));
        $body = (string) $res->getBody();
        return [$res->getStatusCode(), json_decode($body, true) ?? [], $body];
    }

    private function product(string $name, string $status, string $dci = ''): string
    {
        $id = $this->call('POST', '/app/products', ['name' => $name, 'dci' => $dci ?: null, 'regulatory_status' => $status, 'sale_price' => 1000, 'purchase_price' => 500, 'vat_bp' => 0], 'owner')[1]['id'];
        $this->call('POST', '/app/stock/receipts', ['product_id' => $id, 'lot_number' => "LOT-$name", 'expiry' => '2029-01-01', 'quantity' => 50, 'unit_cost' => 500], 'owner');
        return $id;
    }

    private function patient(array $allergies = []): string
    {
        [$st, $b] = $this->call('POST', '/app/patients', ['first_name' => 'Awa', 'last_name' => 'Bello', 'birth_date' => '1990-04-12', 'sex' => 'F', 'phone' => '+237 6 00 00 00 05', 'allergies' => $allergies, 'consent' => true]);
        $this->assertSame(201, $st, json_encode($b));
        return $b['id'];
    }

    public function testAPartlyDispensedPrescriptionOffersTheRestAndNarcoticsGoToTheRegister(): void
    {
        $morphine = $this->product('Morphine 10 mg', 'narcotic', 'morphine');
        $para = $this->product('Paracétamol 500', 'free', 'paracétamol');
        $patient = $this->patient();
        [$st, $p] = $this->call('POST', "/app/patients/$patient/prescriptions", [
            'prescriber' => 'Dr Tagne', 'prescriber_number' => 'ONMC-1201', 'issued_on' => '2026-12-01', 'renewals' => 0,
            'lines' => [['product_id' => $morphine, 'qty' => 6, 'posology' => '1 cp matin et soir'], ['product_id' => $para, 'qty' => 2]],
            'scan' => ['name' => 'ordonnance.png', 'base64' => self::PNG],
        ]);
        $this->assertSame(201, $st);
        $rx = $this->call('GET', "/app/prescriptions/{$p['id']}")[1];
        $this->assertSame([true, 'ORD-2026-00001', 'Awa Bello'], [$rx['has_scan'], $rx['number'], $rx['patient_name']]);
        $lines = array_column($rx['lines'], 'id', 'label');

        $this->call('POST', '/app/cash/open', ['station' => 'C1', 'opening_float' => 0]);
        // Plus que le reste à délivrer : refusé.
        $this->assertSame(422, $this->call('POST', '/app/sales', ['prescription_id' => $p['id'], 'lines' => [['product_id' => $morphine, 'qty' => 7, 'prescription_line_id' => $lines['Morphine 10 mg']]], 'payments' => [['method' => 'cash', 'amount' => 7000]]])[0]);
        // Première délivrance partielle : 2 morphines et le paracétamol ; l'ordonnance remplit les champs exigés.
        [$st, $sale] = $this->call('POST', '/app/sales', ['prescription_id' => $p['id'], 'lines' => [
            ['product_id' => $morphine, 'qty' => 2, 'prescription_line_id' => $lines['Morphine 10 mg']],
            ['product_id' => $para, 'qty' => 2, 'prescription_line_id' => $lines['Paracétamol 500']],
        ], 'payments' => [['method' => 'cash', 'amount' => 4000]]]);
        $this->assertSame(201, $st, json_encode($sale));
        $after = $this->call('GET', "/app/prescriptions/{$p['id']}")[1];
        $this->assertSame(['partial', [4, 0]], [$after['status'], array_column($after['lines'], 'remaining')], 'le reste est proposé au retour du patient');

        [, $reg] = $this->call('GET', '/app/register?from=2026-12-01&to=2026-12-31');
        $this->assertCount(1, $reg['items'], 'seul le stupéfiant est inscrit');
        $e = $reg['items'][0];
        $this->assertSame(['REG-2026-00001', 'Morphine 10 mg', 'LOT-Morphine 10 mg', 2, 'Awa Bello', 'Dr Tagne', 'ORD-2026-00001', 'Dr Ekane'], [$e['number'], $e['product_name'], $e['lot_number'], $e['qty'], $e['patient_name'], $e['prescriber'], $e['prescription_ref'], $e['pharmacist']]);
        [, , $csv] = $this->call('GET', '/app/register?from=2026-12-01&to=2026-12-31&format=csv');
        $this->assertStringContainsString('REG-2026-00001', $csv);
        $this->assertSame(403, $this->call('GET', '/app/register', null, 'cashier')[0]);

        $history = $this->call('GET', "/app/patients/$patient/history")[1]['items'];
        $this->assertEqualsCanonicalizing(['Morphine 10 mg', 'Paracétamol 500'], array_column($history, 'name'));
    }

    public function testAnAllergyBlocksTheSaleUntilItIsAcknowledged(): void
    {
        $amox = $this->product('Amoxicilline 500', 'free', 'amoxicilline');
        $para = $this->product('Paracétamol 500', 'free', 'paracétamol');
        $patient = $this->patient(['Pénicillines']);
        $check = $this->call('POST', "/app/patients/$patient/allergy-check", ['product_ids' => [$amox, $para]], 'cashier')[1]['matches'];
        $this->assertSame([['product_id' => $amox, 'product' => 'Amoxicilline 500', 'allergy' => 'Pénicillines']], $check, 'l’amoxicilline est une pénicilline');

        $this->call('POST', '/app/cash/open', ['station' => 'C1', 'opening_float' => 0], 'cashier');
        $sale = ['patient_id' => $patient, 'lines' => [['product_id' => $amox, 'qty' => 1]], 'payments' => [['method' => 'cash', 'amount' => 1000]]];
        [$st, $b] = $this->call('POST', '/app/sales', $sale, 'cashier');
        $this->assertSame([409, 'allergy_alert'], [$st, $b['error']['code']]);
        $this->assertSame(201, $this->call('POST', '/app/sales', $sale + ['allergy_ack' => true], 'cashier')[0], 'acquittée : la vente passe');
    }

    public function testAnonymisationKeepsTheAccountsAndRespectsTheRegisterRetention(): void
    {
        $para = $this->product('Paracétamol 500', 'free', 'paracétamol');
        $morphine = $this->product('Morphine 10 mg', 'narcotic', 'morphine');
        $plain = $this->patient();
        $this->call('POST', '/app/cash/open', ['station' => 'C1', 'opening_float' => 0]);
        $this->call('POST', '/app/sales', ['patient_id' => $plain, 'lines' => [['product_id' => $para, 'qty' => 1]], 'payments' => [['method' => 'cash', 'amount' => 1000]]]);
        $this->assertSame(204, $this->call('POST', "/app/patients/$plain/anonymize")[0]);
        $p = $this->call('GET', "/app/patients/$plain")[1];
        $this->assertSame([null, [], null], [$p['phone'], $p['allergies'], $p['birth_date']]);
        $this->assertStringStartsWith('Patient anonymisé', $p['last_name']);
        $sale = $this->db->one('SELECT total, patient_name FROM sales WHERE patient_id = ?', [$plain]);
        $this->assertSame([1000, $p['last_name']], [(int) $sale['total'], $sale['patient_name']], 'montants intacts, nom effacé');
        $this->assertSame([], $this->call('GET', '/app/patients?q=Bello')[1]['items']);

        $registered = $this->patient();
        $rx = $this->call('POST', "/app/patients/$registered/prescriptions", ['prescriber' => 'Dr Tagne', 'issued_on' => '2026-12-01', 'lines' => [['product_id' => $morphine, 'qty' => 1]]])[1]['id'];
        $this->call('POST', '/app/sales', ['prescription_id' => $rx, 'lines' => [['product_id' => $morphine, 'qty' => 1]], 'payments' => [['method' => 'cash', 'amount' => 1000]]]);
        [$st, $b] = $this->call('POST', "/app/patients/$registered/anonymize");
        $this->assertSame([409, 'retention_required'], [$st, $b['error']['code']], 'registre conservé 10 ans');
    }

    public function testPatientsStayInsideThePharmacy(): void
    {
        $id = $this->patient();
        $this->assertSame(404, $this->call('GET', "/app/patients/$id", null, 'other')[0]);
        $this->assertSame(403, $this->call('GET', '/app/patients', null, 'cashier')[0]);
        $this->assertSame(422, $this->call('POST', '/app/patients', ['first_name' => 'Sans', 'last_name' => 'Accord'])[0], 'consentement obligatoire');
    }
}

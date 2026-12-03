<?php
declare(strict_types=1);

namespace Sanara\Tests\Finance;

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

/** US31 (T246 à T250) : dépenses, TVA, clôtures verrouillées, écritures au plan comptable configuré. */
final class FinanceHttpTest extends TestCase
{
    private const PW = 'Motdepasse#2026';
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
        // Jeudi 3 décembre 2026, 10 h à Douala.
        $this->clock = Clock::fixed('2026-12-03T09:00:00Z');
        $users = new UserRepository($this->db, $this->clock);
        $hash = (new PasswordHasher())->hash(self::PW);
        foreach (['owner', 'accountant', 'cashier'] as $role) {
            $users->create(['email' => "$role@t.cm", 'role_code' => $role, 'tenant_id' => 'T1', 'password_hash' => $hash]);
        }
        $this->db->insert('tenants', ['id' => 'T1', 'country_code' => 'CM', 'name' => 'Pharmacie T1', 'slug' => 't1', 'status' => 'active', 'public_visible' => 0, 'currency' => 'XAF', 'autonomy_level' => 1, 'license_number' => 'AG-T1', 'created_at' => '2026-01-01 00:00:00.000', 'updated_at' => '2026-01-01 00:00:00.000']);
        $s = new Services($this->db, $this->clock, Config::fromEnv(['APP_ENV' => 'testing', 'JWT_SECRET' => 'test-secret-with-at-least-32-characters!!']), new EncryptedStorage(sys_get_temp_dir() . '/fi-' . bin2hex(random_bytes(3)), random_bytes(32), 'url-secret-0123456789-0123456789-xx'));
        $this->app = Bootstrap::createApp(sys_get_temp_dir(), $s);
    }

    /** @return array{0: int, 1: array<string, mixed>, 2: string} */
    private function call(string $method, string $path, ?array $json = null, string $user = 'accountant'): array
    {
        $r = (new ServerRequestFactory())->createServerRequest($method, $path, ['REMOTE_ADDR' => '41.0.17.' . random_int(1, 250)]);
        parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
        $r = $r->withQueryParams($query);
        if ($json !== null) {
            $r = $r->withHeader('Content-Type', 'application/json')->withBody((new StreamFactory())->createStream(json_encode($json)));
        }
        if (!isset($this->tokens[$user])) {
            $login = (new ServerRequestFactory())->createServerRequest('POST', '/auth/login', ['REMOTE_ADDR' => '41.0.17.1'])
                ->withHeader('Content-Type', 'application/json')
                ->withBody((new StreamFactory())->createStream(json_encode(['email' => "$user@t.cm", 'password' => self::PW])));
            $this->tokens[$user] = (string) json_decode((string) $this->app->handle($login)->getBody(), true)['access'];
        }
        $res = $this->app->handle($r->withHeader('Authorization', "Bearer {$this->tokens[$user]}"));
        $body = (string) $res->getBody();
        return [$res->getStatusCode(), json_decode($body, true) ?? [], $body];
    }

    private function sale(int $price, int $vatBp, string $method = 'cash', ?string $ref = null): void
    {
        $id = $this->call('POST', '/app/products', ['name' => "P$price", 'regulatory_status' => 'free', 'sale_price' => $price, 'purchase_price' => 1, 'vat_bp' => $vatBp], 'owner')[1]['id'];
        $this->call('POST', '/app/stock/receipts', ['product_id' => $id, 'lot_number' => "L$price", 'expiry' => '2030-01-01', 'quantity' => 5, 'unit_cost' => 1], 'owner');
        $this->assertSame(201, $this->call('POST', '/app/sales', ['lines' => [['product_id' => $id, 'qty' => 1]], 'payments' => [['method' => $method, 'amount' => $price] + ($ref ? ['reference' => $ref] : [])]], 'cashier')[0]);
    }

    public function testVatCollectedMinusDeductibleAndBalancedEntries(): void
    {
        $this->call('POST', '/app/cash/open', ['station' => 'C1', 'opening_float' => 0], 'cashier');
        $this->sale(11925, 1925);
        $this->sale(5000, 0, 'momo_mtn', 'TX1');
        [$st] = $this->call('POST', '/app/finance/expenses', ['spent_on' => '2026-12-02', 'category' => 'utilities', 'label' => 'Électricité ENEO', 'amount' => 23850, 'vat_amount' => 3850, 'method' => 'bank', 'reference' => 'F-ENEO-11']);
        $this->assertSame(201, $st);
        $this->call('POST', '/app/finance/expenses', ['spent_on' => '2026-12-03', 'category' => 'transport', 'label' => 'Taxi livraison', 'amount' => 2000, 'method' => 'cash']);

        $sum = $this->call('GET', '/app/finance/summary?from=2026-12-01&to=2026-12-31')[1];
        $this->assertSame(['collected' => 1925, 'deductible' => 3850, 'due' => -1925], $sum['vat']);
        $this->assertSame([11925 - 2000, 5000, -23850], [$sum['journals']['cash']['balance'], $sum['journals']['momo']['balance'], $sum['journals']['bank']['balance']]);

        $entries = $this->call('GET', '/app/finance/entries?from=2026-12-01&to=2026-12-31')[1]['items'];
        $this->assertSame(array_sum(array_column($entries, 'debit')), array_sum(array_column($entries, 'credit')), 'écritures équilibrées');
        $accounts = array_unique(array_column($entries, 'account'));
        foreach (['571', '5211', '7011', '4431', '605', '4452', '521', '618'] as $a) {
            $this->assertContains($a, $accounts);
        }
        $vente = array_values(array_filter($entries, static fn ($e) => $e['account'] === '7011'))[0];
        $this->assertSame([0, 11925 - 1925 + 5000], [$vente['debit'], $vente['credit']], 'chiffre d’affaires hors taxes');
    }

    public function testTheExportFollowsTheConfiguredPlan(): void
    {
        $this->call('POST', '/app/finance/expenses', ['spent_on' => '2026-12-02', 'category' => 'rent', 'label' => 'Loyer décembre', 'amount' => 150000, 'method' => 'bank']);
        $this->assertSame(204, $this->call('PUT', '/app/finance/plan', ['accounts' => ['rent' => '6222', 'bank' => '5211']])[0]);
        $this->assertSame(422, $this->call('PUT', '/app/finance/plan', ['accounts' => ['inconnu' => '1']])[0]);
        [$st, , $csv] = $this->call('GET', '/app/finance/entries?from=2026-12-01&to=2026-12-31&format=csv');
        $this->assertSame(200, $st);
        $this->assertStringStartsWith("\u{FEFF}journal;date;compte;libelle;debit;credit;piece", $csv);
        $this->assertStringContainsString('BQ;2026-12-02;6222;"Loyer décembre";150000;0;', $csv);
        $this->assertStringContainsString('BQ;2026-12-02;5211;"Loyer décembre";0;150000;', $csv);
    }

    public function testALockedPeriodRefusesAnyChange(): void
    {
        $id = $this->call('POST', '/app/finance/expenses', ['spent_on' => '2026-11-15', 'category' => 'supplies', 'label' => 'Sacs', 'amount' => 5000, 'method' => 'cash'])[1]['id'];
        $this->assertSame(422, $this->call('POST', '/app/finance/locks', ['period' => '2026-12'])[0], 'le mois n’est pas terminé');
        $this->assertSame(204, $this->call('POST', '/app/finance/locks', ['period' => '2026-11'])[0]);
        $this->assertSame(409, $this->call('POST', '/app/finance/locks', ['period' => '2026-11'])[0]);
        [$st, $b] = $this->call('POST', '/app/finance/expenses', ['spent_on' => '2026-11-20', 'category' => 'supplies', 'label' => 'Oubli', 'amount' => 1000, 'method' => 'cash']);
        $this->assertSame([409, 'period_locked'], [$st, $b['error']['code']]);
        $this->assertSame(409, $this->call('POST', "/app/finance/expenses/$id/cancel")[0], 'une écriture clôturée ne s’annule plus');
        $this->assertSame(201, $this->call('POST', '/app/finance/expenses', ['spent_on' => '2026-12-01', 'category' => 'supplies', 'label' => 'Décembre', 'amount' => 1000, 'method' => 'cash'])[0]);
        $this->assertSame(204, $this->call('POST', '/app/finance/locks', ['period' => '2025'])[0], 'clôture annuelle');
        $this->assertSame(409, $this->call('POST', '/app/finance/expenses', ['spent_on' => '2025-06-01', 'category' => 'supplies', 'label' => 'Ancien', 'amount' => 1000, 'method' => 'cash'])[0]);
    }

    public function testRights(): void
    {
        $this->assertSame(403, $this->call('GET', '/app/finance/summary', null, 'cashier')[0]);
        $this->assertSame(201, $this->call('POST', '/app/finance/expenses', ['spent_on' => '2026-12-01', 'category' => 'other', 'label' => 'Divers', 'amount' => 500, 'method' => 'cash'], 'owner')[0]);
        $this->assertSame(422, $this->call('POST', '/app/finance/expenses', ['spent_on' => '2026-12-01', 'category' => 'jeux', 'label' => '', 'amount' => 0, 'method' => 'troc'])[0]);
    }
}

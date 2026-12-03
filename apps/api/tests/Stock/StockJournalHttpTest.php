<?php
declare(strict_types=1);

namespace Sanara\Tests\Stock;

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

/** T304 : stock H5 (valeur, péremptions, import du stock de départ) et journal des mouvements H8. */
final class StockJournalHttpTest extends TestCase
{
    private const PW = 'Motdepasse#2026';
    private App $app;
    private Db $db;
    /** @var array<string, string> */
    private array $tokens = [];

    protected function setUp(): void
    {
        $this->db = TestDb::create();
        Seeder::roles($this->db);
        Seeder::cameroon($this->db);
        $clock = Clock::fixed('2026-12-03T09:00:00Z');
        $users = new UserRepository($this->db, $clock);
        $hash = (new PasswordHasher())->hash(self::PW);
        $users->create(['email' => 'owner@t.cm', 'role_code' => 'owner', 'tenant_id' => 'T1', 'password_hash' => $hash, 'display_name' => 'Dr Ngo']);
        $users->create(['email' => 'cashier@t.cm', 'role_code' => 'cashier', 'tenant_id' => 'T1', 'password_hash' => $hash]);
        $users->create(['email' => 'other@t.cm', 'role_code' => 'owner', 'tenant_id' => 'T2', 'password_hash' => $hash]);
        foreach (['T1', 'T2'] as $t) {
            $this->db->insert('tenants', ['id' => $t, 'country_code' => 'CM', 'name' => "Pharmacie $t", 'slug' => strtolower($t), 'status' => 'active', 'public_visible' => 0, 'currency' => 'XAF', 'autonomy_level' => 1, 'license_number' => "AG-$t", 'created_at' => '2026-01-01 00:00:00.000', 'updated_at' => '2026-01-01 00:00:00.000']);
        }
        $s = new Services($this->db, $clock, Config::fromEnv(['APP_ENV' => 'testing', 'JWT_SECRET' => 'test-secret-with-at-least-32-characters!!']), new EncryptedStorage(sys_get_temp_dir() . '/sj-' . bin2hex(random_bytes(3)), random_bytes(32), 'url-secret-0123456789-0123456789-xx'));
        $this->app = Bootstrap::createApp(sys_get_temp_dir(), $s);
    }

    /** @return array{0: int, 1: array<string, mixed>, 2: string} */
    private function call(string $method, string $path, ?array $json = null, ?string $user = null): array
    {
        $r = (new ServerRequestFactory())->createServerRequest($method, $path, ['REMOTE_ADDR' => '41.0.12.' . random_int(1, 250)]);
        parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
        $r = $r->withQueryParams($query);
        if ($json !== null) {
            $r = $r->withHeader('Content-Type', 'application/json')->withBody((new StreamFactory())->createStream(json_encode($json)));
        }
        if ($user !== null) {
            $this->tokens[$user] ??= (string) $this->call('POST', '/auth/login', ['email' => "$user@t.cm", 'password' => self::PW])[1]['access'];
            $r = $r->withHeader('Authorization', "Bearer {$this->tokens[$user]}");
        }
        $res = $this->app->handle($r);
        $body = (string) $res->getBody();
        return [$res->getStatusCode(), json_decode($body, true) ?? [], $body];
    }

    private function product(string $name, int $price, string $barcode = ''): string
    {
        return $this->call('POST', '/app/products', ['name' => $name, 'regulatory_status' => 'free', 'sale_price' => $price, 'purchase_price' => 100, 'vat_bp' => 0, 'min_stock' => 5] + ($barcode ? ['barcodes' => [$barcode]] : []), 'owner')[1]['id'];
    }

    public function testTheOverviewGivesTheValueOfEachProduct(): void
    {
        $id = $this->product('Paracétamol 500', 500);
        $this->call('POST', '/app/stock/receipts', ['product_id' => $id, 'lot_number' => 'P1', 'expiry' => '2027-01-15', 'quantity' => 10, 'unit_cost' => 300], 'owner');
        $this->call('POST', '/app/stock/receipts', ['product_id' => $id, 'lot_number' => 'P2', 'expiry' => '2028-01-15', 'quantity' => 4, 'unit_cost' => 350], 'owner');
        $row = $this->call('GET', '/app/stock/overview', null, 'owner')[1]['items'][0];
        $this->assertSame(10 * 300 + 4 * 350, $row['value'], 'valeur au coût d’achat de chaque lot');
        $this->assertSame('2027-01-15', $row['next_expiry']);
    }

    public function testTheJournalListsEveryMovementWithItsOriginAndAuthor(): void
    {
        $id = $this->product('Amoxicilline 500', 2800);
        $this->call('POST', '/app/stock/receipts', ['product_id' => $id, 'lot_number' => 'A1', 'expiry' => '2028-01-01', 'quantity' => 20, 'unit_cost' => 1700, 'reason' => 'BL-20871'], 'owner');
        $this->call('POST', '/app/cash/open', ['station' => 'C1', 'opening_float' => 0], 'cashier');
        $this->assertSame(201, $this->call('POST', '/app/sales', ['lines' => [['product_id' => $id, 'qty' => 3]], 'payments' => [['method' => 'cash', 'amount' => 8400]]], 'cashier')[0]);

        [$st, $j] = $this->call('GET', '/app/stock/journal?from=2026-12-03&to=2026-12-03', null, 'owner');
        $this->assertSame(200, $st);
        $rows = array_map(static fn ($m) => [$m['kind'], $m['product'], $m['lot'], $m['qty'], $m['by']], $j['items']);
        $this->assertSame([['sale', 'Amoxicilline 500', 'A1', -3, 'cashier'], ['receipt', 'Amoxicilline 500', 'A1', 20, 'Dr Ngo']], $rows, 'du plus récent au plus ancien');
        $this->assertStringStartsWith('V-C1-', (string) $j['items'][0]['origin'], 'la vente est nommée par son numéro');
        $this->assertSame('BL-20871', $j['items'][1]['origin']);

        $this->assertSame([], $this->call('GET', '/app/stock/journal?from=2026-12-04&to=2026-12-04', null, 'owner')[1]['items']);
        $this->assertSame([], $this->call('GET', '/app/stock/journal?from=2026-12-03&to=2026-12-03', null, 'other')[1]['items'], 'autre pharmacie');
        $this->assertSame(403, $this->call('GET', '/app/stock/journal', null, 'cashier')[0]);

        [$st, , $csv] = $this->call('GET', '/app/stock/journal?from=2026-12-03&to=2026-12-03&format=csv', null, 'owner');
        $this->assertSame(200, $st);
        $this->assertStringContainsString(';receipt;"Amoxicilline 500";A1;BL-20871;20;"Dr Ngo"', $csv);
        $this->assertStringStartsWith("\u{FEFF}date;type;produit", $csv, 'BOM pour Excel');
    }

    public function testTheStartingStockCanBeImportedFromAFile(): void
    {
        $this->product('Paracétamol 500', 500, '6000000001011');
        $this->product('Ibuprofène 400', 1200);
        $csv = "produit;lot;peremption;quantite;prix_achat\n"
            . "6000000001011;P9;2027-06-30;40;250\n"
            . "Ibuprofène 400;I3;30/09/2027;12;700\n"
            . "Inconnu;X1;2027-01-01;5;100\n"
            . "Ibuprofène 400;I4;bientôt;3;700\n";
        [$st, $r] = $this->call('POST', '/app/stock/import', ['csv' => $csv], 'owner');
        $this->assertSame(200, $st);
        $this->assertSame(2, $r['received']);
        $this->assertSame([['line' => 4, 'reason' => 'unknown_product'], ['line' => 5, 'reason' => 'expiry']], $r['rejected']);
        $rows = array_column($this->call('GET', '/app/stock/overview', null, 'owner')[1]['items'], 'available', 'name');
        $this->assertSame(['Ibuprofène 400' => 12, 'Paracétamol 500' => 40], $rows);
        $this->assertSame(403, $this->call('POST', '/app/stock/import', ['csv' => $csv], 'cashier')[0]);
    }
}

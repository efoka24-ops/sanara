<?php
declare(strict_types=1);

namespace Sanara\Tests\Purchases;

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

/** US15, US16 (T225 à T233, H9) : fournisseurs, commandes, réceptions, PMP, factures, dettes, suggestions, retours. */
final class PurchaseHttpTest extends TestCase
{
    private const PW = 'Motdepasse#2026';
    private App $app;
    private Db $db;
    private Clock $clock;
    private Services $s;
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
        foreach (['owner' => 'T1', 'storekeeper' => 'T1', 'cashier' => 'T1', 'other' => 'T2'] as $name => $tenant) {
            $users->create(['email' => "$name@t.cm", 'role_code' => $name === 'other' ? 'owner' : $name, 'tenant_id' => $tenant, 'password_hash' => $hash]);
        }
        foreach (['T1', 'T2'] as $t) {
            $this->db->insert('tenants', ['id' => $t, 'country_code' => 'CM', 'name' => "Pharmacie $t", 'slug' => strtolower($t), 'status' => 'active', 'public_visible' => 0, 'currency' => 'XAF', 'autonomy_level' => 1, 'license_number' => "AG-$t", 'created_at' => '2026-01-01 00:00:00.000', 'updated_at' => '2026-01-01 00:00:00.000']);
        }
        $this->s = new Services($this->db, $this->clock, Config::fromEnv(['APP_ENV' => 'testing', 'JWT_SECRET' => 'test-secret-with-at-least-32-characters!!']), new EncryptedStorage(sys_get_temp_dir() . '/pu-' . bin2hex(random_bytes(3)), random_bytes(32), 'url-secret-0123456789-0123456789-xx'));
        $this->app = Bootstrap::createApp(sys_get_temp_dir(), $this->s);
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function call(string $method, string $path, ?array $json = null, string $user = 'storekeeper'): array
    {
        $r = (new ServerRequestFactory())->createServerRequest($method, $path, ['REMOTE_ADDR' => '41.0.14.' . random_int(1, 250)]);
        if ($json !== null) {
            $r = $r->withHeader('Content-Type', 'application/json')->withBody((new StreamFactory())->createStream(json_encode($json)));
        }
        $this->tokens[$user] ??= $this->login($user);
        $res =$this->app->handle($r->withHeader('Authorization', "Bearer {$this->tokens[$user]}"));
        return [$res->getStatusCode(), json_decode((string) $res->getBody(), true) ?? []];
    }

    private function login(string $user): string
    {
        $req = (new ServerRequestFactory())->createServerRequest('POST', '/auth/login', ['REMOTE_ADDR' => '41.0.14.1'])
            ->withHeader('Content-Type', 'application/json')
            ->withBody((new StreamFactory())->createStream(json_encode(['email' => "$user@t.cm", 'password' => self::PW])));
        return (string) json_decode((string) $this->app->handle($req)->getBody(), true)['access'];
    }

    private function product(string $name, int $cost, int $min = 0): string
    {
        return $this->call('POST', '/app/products', ['name' => $name, 'regulatory_status' => 'free', 'sale_price' => $cost * 2, 'purchase_price' => $cost, 'vat_bp' => 0, 'min_stock' => $min], 'owner')[1]['id'];
    }

    private function supplier(string $name = 'Grossiste exemple', int $days = 30): string
    {
        [$st, $b] = $this->call('POST', '/app/purchases/suppliers', ['name' => $name, 'phone' => '+237 6 00 00 00 04', 'payment_days' => $days]);
        $this->assertSame(201, $st);
        return $b['id'];
    }

    public function testAnOrderIsReceivedInTwoDeliveriesWithLotsAndTheRemainderStaysOpen(): void
    {
        $amox = $this->product('Amoxicilline 500', 1500);
        $para = $this->product('Paracétamol 500', 300);
        $sup = $this->supplier();
        [$st, $o] = $this->call('POST', '/app/purchases/orders', ['supplier_id' => $sup, 'lines' => [['product_id' => $amox, 'qty' => 50, 'unit_cost' => 1500], ['product_id' => $para, 'qty' => 100, 'unit_cost' => 300]]]);
        $this->assertSame(201, $st);
        $order = $this->call('GET', "/app/purchases/orders/{$o['id']}")[1];
        $this->assertSame(['BC-2026-0001', 'draft'], [$order['number'], $order['status']]);
        $this->assertSame(409, $this->call('POST', '/app/purchases/receipts', ['order_id' => $o['id'], 'lines' => []])[0], 'brouillon : pas encore envoyé');
        $this->assertSame(204, $this->call('POST', "/app/purchases/orders/{$o['id']}/send")[0]);
        $lines = array_column($order['lines'], 'id', 'name');

        // Lot et péremption obligatoires ; pas plus que commandé.
        [$st, $b] = $this->call('POST', '/app/purchases/receipts', ['order_id' => $o['id'], 'lines' => [['order_line_id' => $lines['Amoxicilline 500'], 'qty' => 60, 'lot_number' => '', 'expiry' => '']]]);
        $this->assertSame(422, $st);
        $this->assertEqualsCanonicalizing(['lines.0.qty' => 'more_than_ordered', 'lines.0.lot_number' => 'required', 'lines.0.expiry' => 'required'], array_intersect_key($b['error']['details']['fields'], ['lines.0.qty' => 1, 'lines.0.lot_number' => 1, 'lines.0.expiry' => 1]));

        // Première livraison : toute l'amoxicilline (au nouveau prix), 40 paracétamols.
        [$st, $r] = $this->call('POST', '/app/purchases/receipts', ['order_id' => $o['id'], 'delivery_note' => 'BL-20871', 'lines' => [
            ['order_line_id' => $lines['Amoxicilline 500'], 'qty' => 50, 'lot_number' => 'L2308A', 'expiry' => '2028-03-31', 'unit_cost' => 1600],
            ['order_line_id' => $lines['Paracétamol 500'], 'qty' => 40, 'lot_number' => 'P7710C', 'expiry' => '2027-04-30'],
        ]]);
        $this->assertSame(200, $st);
        $this->assertSame([50 * 1600 + 40 * 300, 'BR-2026-0001'], [$r['total'], $r['number']]);
        $this->assertSame([['product' => 'Paracétamol 500', 'lot' => 'P7710C', 'expiry' => '2027-04-30']], $r['short_dated'], 'moins de 6 mois : avertissement');
        $after = $this->call('GET', "/app/purchases/orders/{$o['id']}")[1];
        $this->assertSame('partial', $after['status']);
        $this->assertSame([0, 60], array_column($after['lines'], 'remaining'), 'le reliquat reste ouvert');
        $stock = array_column($this->call('GET', '/app/stock/overview')[1]['items'], 'available', 'name');
        $this->assertSame(['Amoxicilline 500' => 50, 'Paracétamol 500' => 40], $stock);

        // Reliquat livré : la commande est soldée.
        $this->call('POST', '/app/purchases/receipts', ['order_id' => $o['id'], 'lines' => [['order_line_id' => $lines['Paracétamol 500'], 'qty' => 60, 'lot_number' => 'P8801', 'expiry' => '2028-01-31']]]);
        $this->assertSame('received', $this->call('GET', "/app/purchases/orders/{$o['id']}")[1]['status']);
    }

    public function testReceivingUpdatesThePurchasePriceAndTheWeightedAverageCost(): void
    {
        $id = $this->product('Ibuprofène 400', 700);
        $sup = $this->supplier();
        $this->call('POST', '/app/purchases/receipts', ['supplier_id' => $sup, 'lines' => [['product_id' => $id, 'qty' => 10, 'lot_number' => 'I1', 'expiry' => '2028-01-01', 'unit_cost' => 700]]]);
        $this->call('POST', '/app/purchases/receipts', ['supplier_id' => $sup, 'lines' => [['product_id' => $id, 'qty' => 30, 'lot_number' => 'I2', 'expiry' => '2028-06-01', 'unit_cost' => 900]]]);
        $p = $this->db->one('SELECT purchase_price, average_cost FROM products WHERE id = ?', [$id]);
        $this->assertSame([900, 850], [(int) $p['purchase_price'], (int) $p['average_cost']], 'PMP : (10 × 700 + 30 × 900) / 40');
    }

    public function testAnInvoiceIsMatchedToItsReceiptAndFeedsTheDebtSchedule(): void
    {
        $id = $this->product('Artéméther-Luméfantrine', 2200);
        $sup = $this->supplier('Laborex exemple', 30);
        $r = $this->call('POST', '/app/purchases/receipts', ['supplier_id' => $sup, 'lines' => [['product_id' => $id, 'qty' => 60, 'lot_number' => 'A4412Z', 'expiry' => '2028-06-30', 'unit_cost' => 1450]]])[1];
        [$st, $inv] = $this->call('POST', '/app/purchases/invoices', ['receipt_id' => $r['id'], 'number' => 'FA-9921', 'invoice_date' => '2026-11-04', 'total' => 88000]);
        $this->assertSame(201, $st);
        $this->assertSame([88000 - 87000, '2026-12-04'], [$inv['gap'], $inv['due_date']], 'écart signalé ; échéance à 30 jours');
        $this->assertSame(409, $this->call('POST', '/app/purchases/invoices', ['receipt_id' => $r['id'], 'number' => 'FA-9922', 'invoice_date' => '2026-11-05', 'total' => 1])[0]);

        $debts = $this->call('GET', '/app/purchases/debts')[1];
        $this->assertSame([88000, 1, 0], [$debts['total'], $debts['due_soon'], $debts['overdue']]);
        $this->assertSame(1, $debts['items'][0]['days_left']);

        // Rappel unique au titulaire.
        $this->s->tenant->set('T1');
        $this->assertSame(1, $this->s->purchases->remindDebts());
        $this->assertSame(0, $this->s->purchases->remindDebts());
        $mail = $this->db->one("SELECT payload FROM jobs WHERE payload LIKE '%supplier_due%'");
        $this->assertStringContainsString('FA-9921', (string) $mail['payload']);

        $this->assertSame(204, $this->call('POST', "/app/purchases/invoices/{$inv['id']}/pay", ['reference' => 'VIR-12'])[0]);
        $this->assertSame([], $this->call('GET', '/app/purchases/debts')[1]['items']);
    }

    public function testSuggestionsAddAMonthOfSalesToTheMinimumAndBecomeOneDraftPerSupplier(): void
    {
        $ibu = $this->product('Ibuprofène 400', 700, 30);
        $sirop = $this->product('Sirop toux enfant', 900, 10);
        $ok = $this->product('Vitamine C', 500, 5);
        $sup = $this->supplier();
        $this->call('PUT', "/app/purchases/products/$ibu/supplier", ['supplier_id' => $sup]);
        $this->call('POST', '/app/purchases/receipts', ['supplier_id' => $sup, 'lines' => [
            ['product_id' => $ibu, 'qty' => 95, 'lot_number' => 'I1', 'expiry' => '2028-01-01', 'unit_cost' => 700],
            ['product_id' => $sirop, 'qty' => 6, 'lot_number' => 'S1', 'expiry' => '2028-01-01', 'unit_cost' => 900],
            ['product_id' => $ok, 'qty' => 50, 'lot_number' => 'V1', 'expiry' => '2028-01-01', 'unit_cost' => 500],
        ]]);
        $this->call('POST', '/app/cash/open', ['station' => 'C1', 'opening_float' => 0], 'cashier');
        $this->assertSame(201, $this->call('POST', '/app/sales', ['lines' => [['product_id' => $ibu, 'qty' => 86]], 'payments' => [['method' => 'cash', 'amount' => 86 * 1400]]], 'cashier')[0]);

        $s = $this->call('GET', '/app/purchases/suggestions')[1]['items'];
        $rows = array_map(static fn ($x) => [$x['name'], $x['stock'], $x['min'], $x['sold_30d'], $x['suggested'], $x['supplier']], $s);
        $this->assertSame([
            ['Ibuprofène 400', 9, 30, 86, 110, 'Grossiste exemple'],
            ['Sirop toux enfant', 6, 10, 0, 10, null],
        ], $rows, '86 vendus + 30 minimum − 9 en stock = 107, arrondi à 110 ; la vitamine C est au-dessus de son seuil');

        [$st, $d] = $this->call('POST', '/app/purchases/suggestions/drafts');
        $this->assertSame(200, $st);
        $this->assertCount(1, $d['orders']);
        $this->assertSame(['Sirop toux enfant'], $d['without_supplier']);
        $draft = $this->call('GET', "/app/purchases/orders/{$d['orders'][0]}")[1];
        $this->assertSame(['draft', 110], [$draft['status'], $draft['lines'][0]['qty_ordered']]);
    }

    public function testASupplierReturnLowersTheStockAndCreatesAnExpectedCredit(): void
    {
        $id = $this->product('Amoxicilline 500', 1500);
        $sup = $this->supplier();
        $this->call('POST', '/app/purchases/receipts', ['supplier_id' => $sup, 'lines' => [['product_id' => $id, 'qty' => 20, 'lot_number' => 'L1', 'expiry' => '2028-01-01', 'unit_cost' => 1500]]]);
        $lot = $this->call('GET', "/app/stock/products/$id/lots")[1]['items'][0]['id'];
        [$st, $ret] = $this->call('POST', '/app/purchases/returns', ['supplier_id' => $sup, 'lot_id' => $lot, 'qty' => 4, 'reason' => 'Boîtes écrasées à la livraison']);
        $this->assertSame(201, $st);
        $this->assertSame(['RF-2026-0001', 6000], [$ret['number'], $ret['credit_amount']]);
        $this->assertSame(16, $this->call('GET', '/app/stock/overview')[1]['items'][0]['available']);
        $this->assertNull($this->call('GET', '/app/purchases/returns')[1]['items'][0]['credit_received_at'], 'avoir attendu');
        $this->assertSame(204, $this->call('POST', "/app/purchases/returns/{$ret['id']}/credit")[0]);
        $this->assertNotNull($this->call('GET', '/app/purchases/returns')[1]['items'][0]['credit_received_at']);
    }

    public function testPurchasesStayInsideThePharmacyAndNeedTheRight(): void
    {
        $this->supplier();
        $this->assertSame([], $this->call('GET', '/app/purchases/suppliers', null, 'other')[1]['items']);
        $this->assertSame(403, $this->call('GET', '/app/purchases/suppliers', null, 'cashier')[0]);
        $this->assertSame(422, $this->call('POST', '/app/purchases/suppliers', ['name' => '', 'payment_days' => 500])[0]);
    }
}

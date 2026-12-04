<?php
declare(strict_types=1);

namespace Sanara\Modules\Requests;

use Sanara\Common\Audit\AuditLogger;
use Sanara\Common\Clock;
use Sanara\Common\Errors\ApiException;
use Sanara\Common\Persistence\Db;
use Sanara\Common\Tenancy\TenantContext;
use Sanara\Common\Tenancy\TenantDb;
use Sanara\Common\Ulid;
use Sanara\Modules\Stock\StockService;

/**
 * US25 (T208 à T213) : niveau d'autonomie de l'assistant, statistiques de fiabilité, devis automatiques
 * et contrôles a posteriori par échantillonnage.
 *
 * Les ordonnances sont lues sur le poste de la pharmacie (rien ne part vers un service externe) : le
 * poste qui lit envoie ses lignes ici, et le serveur décide seul, avec les données du catalogue et du
 * stock, si le devis peut partir sans pharmacien.
 */
final class AutonomyService
{
    public const DEFAULTS = ['min_confidence' => 90, 'sampling_percent' => 10, 'alert_below' => 85, 'allowed_families' => null];
    private const WINDOW_DAYS = 30;

    /** @var \Closure(int): bool tirage de l'échantillon, remplaçable dans les tests */
    private \Closure $draw;

    public function __construct(
        private readonly Db $db,
        private readonly TenantDb $tdb,
        private readonly Clock $clock,
        private readonly TenantContext $ctx,
        private readonly ProcessingService $processing,
        private readonly StockService $stock,
        private readonly RequestLedger $ledger,
        ?\Closure $draw = null,
    ) {
        $this->draw = $draw ?? static fn (int $percent): bool => $percent > 0 && random_int(1, 100) <= $percent;
    }

    public function level(): int
    {
        return (int) ($this->db->one('SELECT autonomy_level FROM tenants WHERE id = ?', [$this->ctx->require()])['autonomy_level'] ?? 1);
    }

    /** @return array{min_confidence: int, sampling_percent: int, alert_below: int, allowed_families: ?list<string>} */
    public function rules(): array
    {
        $row = $this->tdb->select('autonomy_rules', [], null, 1)[0] ?? null;
        if ($row === null) {
            return self::DEFAULTS;
        }
        $families = $row['allowed_families'] === null ? null : json_decode((string) $row['allowed_families'], true);
        return [
            'min_confidence' => (int) $row['min_confidence'], 'sampling_percent' => (int) $row['sampling_percent'], 'alert_below' => (int) $row['alert_below'],
            'allowed_families' => is_array($families) ? array_values(array_map('strval', $families)) : null,
        ];
    }

    /** Tableau de bord du titulaire (T209) : niveau, règles, fiabilité, alerte, historique. @return array<string, mixed> */
    public function overview(): array
    {
        $level = $this->level();
        $rules = $this->rules();
        $stats = $this->reliability();
        $history = $this->db->all(
            'SELECT c.from_level, c.to_level, c.reason, c.created_at, u.email FROM autonomy_changes c LEFT JOIN users u ON u.id = c.user_id WHERE c.tenant_id = ? ORDER BY c.created_at DESC LIMIT 20',
            [$this->ctx->require()],
        );
        return [
            'level' => $level, 'rules' => $rules, 'stats' => $stats,
            'alert' => AutonomyPolicy::suggestDowngrade($level, $rules['alert_below'], $stats['lines'], $stats['accepted_rate']),
            'history' => array_map(static fn (array $h) => ['from' => (int) $h['from_level'], 'to' => (int) $h['to_level'], 'reason' => $h['reason'], 'by' => $h['email'], 'at' => $h['created_at']], $history),
            'samples_pending' => count($this->tdb->select('quotes', ['sample_status' => 'pending'])),
        ];
    }

    /**
     * T208 : lignes lues sur 30 jours, part acceptée sans correction, erreurs par catégorie, tendance par semaine.
     *
     * @return array<string, mixed>
     */
    public function reliability(): array
    {
        $now = $this->clock->now();
        $since = $this->clock->stamp($now->modify('-' . self::WINDOW_DAYS . ' days'));
        $trendSince = $now->modify('-8 weeks');
        $quotes = [];
        foreach ($this->tdb->select('quotes') as $q) {
            if ($q['created_at'] >= $this->clock->stamp($trendSince)) {
                $quotes[$q['id']] = $q;
            }
        }
        $lines = 0;
        $errors = ['product_changed' => 0, 'refused_by_patient' => 0, 'unavailable' => 0];
        $weeks = [];
        $auto = 0;
        foreach ($quotes as $q) {
            if ($q['created_at'] >= $since && $q['auto_level'] !== null) {
                $auto++;
            }
        }
        foreach ($this->tdb->select('quote_lines') as $l) {
            $q = $quotes[$l['quote_id']] ?? null;
            if ($q === null || $l['read_text'] === null) {
                continue;
            }
            $week = (new \DateTimeImmutable(substr((string) $q['created_at'], 0, 10)))->modify('monday this week')->format('Y-m-d');
            $weeks[$week] ??= ['week' => $week, 'lines' => 0, 'corrected' => 0];
            $weeks[$week]['lines']++;
            $weeks[$week]['corrected'] += (int) $l['corrected'];
            if ($q['created_at'] < $since) {
                continue;
            }
            $lines++;
            $errors['product_changed'] += (int) $l['corrected'];
            $errors['refused_by_patient'] += $l['accepted'] !== null && (int) $l['accepted'] === 0 ? 1 : 0;
            $errors['unavailable'] += (int) $l['available'] === 0 ? 1 : 0;
        }
        ksort($weeks);
        $rate = static fn (int $n, int $bad): ?float => $n > 0 ? round(100 * ($n - $bad) / $n, 1) : null;
        return [
            'days' => self::WINDOW_DAYS, 'lines' => $lines, 'accepted_rate' => $rate($lines, $errors['product_changed']), 'errors' => $errors, 'auto_quotes' => $auto,
            'trend' => array_map(static fn (array $w) => ['week' => $w['week'], 'lines' => $w['lines'], 'accepted_rate' => $rate($w['lines'], $w['corrected'])], array_values($weeks)),
        ];
    }

    /**
     * T210 : monter d'un niveau exige une confirmation explicite ; redescendre est immédiat. Tout est audité.
     */
    public function setLevel(int $level, bool $confirmed, ?string $reason, string $userId): void
    {
        if ($level < 1 || $level > 3) {
            throw new ApiException('validation_failed', 422, ['fields' => ['level' => 'invalid']]);
        }
        $from = $this->level();
        if ($level === $from) {
            return;
        }
        if ($level > $from && !$confirmed) {
            throw new ApiException('confirmation_required', 422, ['fields' => ['confirm' => 'required']]);
        }
        $tid = $this->ctx->require();
        $reason = $reason !== null && trim($reason) !== '' ? mb_substr(trim($reason), 0, 190) : null;
        $this->db->transaction(function () use ($tid, $from, $level, $reason, $userId): void {
            $this->db->execute('UPDATE tenants SET autonomy_level = ?, updated_at = ? WHERE id = ?', [$level, $this->clock->stamp(), $tid]);
            $this->tdb->insert('autonomy_changes', ['id' => Ulid::generate(), 'from_level' => $from, 'to_level' => $level, 'reason' => $reason, 'user_id' => $userId, 'created_at' => $this->clock->stamp()]);
            (new AuditLogger($this->db, $this->clock))->record('assistant.level', ['tenant_id' => $tid, 'user_id' => $userId, 'entity' => 'tenant', 'entity_id' => $tid, 'before' => ['level' => $from], 'after' => ['level' => $level, 'reason' => $reason]]);
        });
    }

    /** @param array<string, mixed> $in */
    public function saveRules(array $in, string $userId): void
    {
        $rules = [];
        foreach (['min_confidence' => [50, 100], 'sampling_percent' => [0, 100], 'alert_below' => [0, 100]] as $key => [$min, $max]) {
            $v = $in[$key] ?? null;
            if (!is_int($v) || $v < $min || $v > $max) {
                throw new ApiException('validation_failed', 422, ['fields' => [$key => 'range']]);
            }
            $rules[$key] = $v;
        }
        // T306 : familles autorisées au niveau 3. Null = toutes ; sinon liste d'identifiants non vide.
        $families = array_key_exists('allowed_families', $in) ? $in['allowed_families'] : null;
        if ($families !== null && (!is_array($families) || $families === [] || !array_is_list($families) || !array_reduce($families, static fn (bool $ok, $f) => $ok && is_string($f) && $f !== '', true))) {
            throw new ApiException('validation_failed', 422, ['fields' => ['allowed_families' => 'invalid']]);
        }
        $row = ['updated_by' => $userId, 'updated_at' => $this->clock->stamp(), 'allowed_families' => $families === null ? null : json_encode(array_values($families))] + $rules;
        $current = $this->tdb->select('autonomy_rules', [], null, 1)[0] ?? null;
        if ($current === null) {
            $this->tdb->insert('autonomy_rules', ['id' => Ulid::generate()] + $row);
        } else {
            $this->tdb->update('autonomy_rules', $row, ['id' => $current['id']]);
        }
        (new AuditLogger($this->db, $this->clock))->record('assistant.rules', ['tenant_id' => $this->ctx->require(), 'user_id' => $userId, 'after' => $rules + ['allowed_families' => $families]]);
    }

    /**
     * T207 : lignes lues par le poste. Le serveur retrouve chaque produit, son statut réglementaire et
     * son stock, applique la règle, et n'émet le devis que si elle le permet.
     *
     * @param array<int, mixed> $lines [{product_id?, quantity?, read_text, read_confidence}]
     * @param array<int, mixed> $anomalies
     * @return array{mode: string, reason?: string, sampled?: bool}
     */
    public function autoQuote(string $requestId, string $userId, array $lines, array $anomalies): array
    {
        $r = $this->tdb->select('patient_requests', ['id' => $requestId], null, 1)[0] ?? throw new ApiException('not_found', 404);
        if ($r['status'] !== 'received' || $this->tdb->select('quotes', ['request_id' => $requestId], null, 1) !== []) {
            throw new ApiException('conflict', 409);
        }
        if (count($lines) > 50) {
            throw new ApiException('validation_failed', 422, ['fields' => ['lines' => 'too_many']]);
        }
        $candidates = [];
        $quoteLines = [];
        $asked = [];
        foreach (array_values($lines) as $i => $l) {
            $l = is_array($l) ? $l : [];
            $qty = is_int($l['quantity'] ?? null) && $l['quantity'] >= 1 && $l['quantity'] <= 999 ? $l['quantity'] : 1;
            $productId = is_string($l['product_id'] ?? null) && $l['product_id'] !== '' ? $l['product_id'] : null;
            $p = $productId === null ? null : ($this->tdb->select('products', ['id' => $productId], null, 1)[0] ?? null);
            $available = false;
            if ($p !== null && (int) $p['active'] === 1) {
                $asked[$productId] = ($asked[$productId] ?? 0) + $qty;
                $available = $asked[$productId] <= $this->stock->availableQty($productId) - $this->ledger->reserved($productId, $requestId);
            }
            $candidates[] = [
                'confidence' => is_int($l['read_confidence'] ?? null) ? max(0, min(100, $l['read_confidence'])) : 0,
                'regulatory' => $p === null ? null : (string) $p['regulatory_status'], 'available' => $available,
                'family' => $p === null ? null : $p['family_id'],
            ];
            $read = is_string($l['read_text'] ?? null) ? trim($l['read_text']) : '';
            $quoteLines[] = ['product_id' => $productId, 'quantity' => $qty, 'read_text' => $read !== '' ? $read : ($p['name'] ?? ''), 'read_confidence' => $candidates[$i]['confidence']];
        }
        $flags = array_values(array_filter($anomalies, 'is_string'));
        $rules = $this->rules();
        $decision = AutonomyPolicy::decide($this->level(), $rules['min_confidence'], $candidates, $flags, $rules['allowed_families']);
        if ($decision['mode'] !== 'auto') {
            return $decision;
        }
        $sampled = ($this->draw)($rules['sampling_percent']);
        $this->processing->take($requestId, $userId);
        try {
            $this->processing->quote($requestId, $userId, $quoteLines);
        } catch (\Throwable $e) {
            $this->processing->release($requestId, $userId);
            throw $e;
        }
        $this->tdb->update('quotes', ['auto_level' => 3, 'sample_status' => $sampled ? 'pending' : null], ['request_id' => $requestId]);
        (new AuditLogger($this->db, $this->clock))->record('assistant.auto_quote', ['tenant_id' => $this->ctx->require(), 'user_id' => $userId, 'entity' => 'request', 'entity_id' => $requestId, 'after' => ['sampled' => $sampled]]);
        return ['mode' => 'auto', 'sampled' => $sampled];
    }

    /** T212 : devis automatiques tirés pour un contrôle a posteriori. @return list<array<string, mixed>> */
    public function samples(): array
    {
        $out = [];
        foreach ($this->tdb->select('quotes', ['sample_status' => 'pending'], 'created_at') as $q) {
            $r = $this->tdb->select('patient_requests', ['id' => $q['request_id']], null, 1)[0] ?? null;
            if ($r === null) {
                continue;
            }
            $out[] = [
                'quote_id' => $q['id'], 'request_id' => $r['id'], 'number' => $r['number'], 'status' => $r['status'], 'total' => (int) $q['total'], 'created_at' => $q['created_at'],
                'lines' => array_map(static fn (array $l) => ['label' => $l['label'], 'read_text' => $l['read_text'], 'confidence' => $l['read_confidence'] === null ? null : (int) $l['read_confidence'], 'quantity' => (int) $l['quantity']], $this->tdb->select('quote_lines', ['quote_id' => $q['id']], 'position')),
            ];
        }
        return $out;
    }

    /** Verdict du pharmacien : « juste » ou « erreur » ; une erreur compte comme une correction. */
    public function checkSample(string $quoteId, string $verdict, string $userId): void
    {
        if (!in_array($verdict, ['ok', 'wrong'], true)) {
            throw new ApiException('validation_failed', 422, ['fields' => ['verdict' => 'invalid']]);
        }
        $done = $this->tdb->update('quotes', ['sample_status' => $verdict, 'sample_checked_by' => $userId, 'sample_checked_at' => $this->clock->stamp()], ['id' => $quoteId, 'sample_status' => 'pending']);
        if ($done !== 1) {
            throw new ApiException('conflict', 409);
        }
        if ($verdict === 'wrong') {
            $this->tdb->update('quote_lines', ['corrected' => 1], ['quote_id' => $quoteId]);
        }
        (new AuditLogger($this->db, $this->clock))->record('assistant.sample', ['tenant_id' => $this->ctx->require(), 'user_id' => $userId, 'entity' => 'quote', 'entity_id' => $quoteId, 'after' => ['verdict' => $verdict]]);
    }

    /** T215 : contrôle de l'invariant SC-007 ; doit toujours rendre une liste vide. @return list<string> */
    public function regulatedInAutoQuotes(): array
    {
        $bad = [];
        foreach ($this->tdb->select('quotes') as $q) {
            if ($q['auto_level'] === null) {
                continue;
            }
            foreach ($this->tdb->select('quote_lines', ['quote_id' => $q['id']]) as $l) {
                $p = $l['product_id'] === null ? null : ($this->tdb->select('products', ['id' => $l['product_id']], null, 1)[0] ?? null);
                if ($p === null || !\Sanara\Modules\Catalog\ProductPolicy::autoQuoteAllowed((string) $p['regulatory_status'])) {
                    $bad[] = (string) $q['id'];
                }
            }
        }
        return array_values(array_unique($bad));
    }
}

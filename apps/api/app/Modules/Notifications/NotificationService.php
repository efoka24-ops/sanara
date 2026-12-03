<?php
declare(strict_types=1);

namespace Sanara\Modules\Notifications;

use Sanara\Common\Clock;
use Sanara\Common\Errors\ApiException;
use Sanara\Common\Persistence\Db;
use Sanara\Common\Rbac\Authorizer;
use Sanara\Common\Ulid;

/**
 * US35 (T261, T263) : centre de notifications et préférences par utilisateur et par canal.
 * Les alertes de sécurité et d'urgence patient ne se désactivent pas : elles ne passent pas par ces préférences.
 */
final class NotificationService
{
    /** Événement => droit nécessaire pour le recevoir. */
    public const EVENTS = [
        'stock_alert' => 'stock.read',
        'supplier_due' => 'purchases.write',
        'weekly_report' => 'reports.read',
        'new_request' => 'requests.process',
    ];
    public const CHANNELS = ['inapp', 'email', 'sms'];
    /** Valeurs par défaut : tout dans l'application, l'e-mail pour les rappels, pas de SMS (payant). */
    private const DEFAULTS = ['inapp' => true, 'email' => true, 'sms' => false];

    public function __construct(private readonly Db $db, private readonly Clock $clock, private readonly Authorizer $authz)
    {
    }

    /** @return array<string, array<string, bool>> préférences de l'utilisateur, événement par événement */
    public function prefs(string $userId): array
    {
        $out = [];
        foreach (array_keys(self::EVENTS) as $e) {
            if (!$this->authz->can($userId, self::EVENTS[$e])) {
                continue;
            }
            $out[$e] = self::DEFAULTS;
        }
        foreach ($this->db->all('SELECT event, channel, enabled FROM notification_prefs WHERE user_id = ?', [$userId]) as $p) {
            if (isset($out[$p['event']])) {
                $out[$p['event']][$p['channel']] = (int) $p['enabled'] === 1;
            }
        }
        return $out;
    }

    public function setPref(string $userId, string $event, string $channel, bool $enabled): void
    {
        if (!isset(self::EVENTS[$event]) || !in_array($channel, self::CHANNELS, true)) {
            throw new ApiException('validation_failed', 422, ['fields' => ['event' => 'invalid']]);
        }
        $n = $this->db->execute('UPDATE notification_prefs SET enabled = ? WHERE user_id = ? AND event = ? AND channel = ?', [$enabled ? 1 : 0, $userId, $event, $channel]);
        if ($n === 0) {
            $this->db->insert('notification_prefs', ['id' => Ulid::generate(), 'user_id' => $userId, 'event' => $event, 'channel' => $channel, 'enabled' => $enabled ? 1 : 0]);
        }
    }

    public function wants(string $userId, string $event, string $channel): bool
    {
        return $this->prefs($userId)[$event][$channel] ?? false;
    }

    /**
     * Notifie les membres actifs de la pharmacie qui ont le droit lié à l'événement et ne l'ont pas désactivé.
     *
     * @return list<string> utilisateurs prévenus dans l'application
     */
    public function notify(string $tenantId, string $event, string $title, ?string $body = null, ?string $link = null): array
    {
        $sent = [];
        foreach ($this->db->all("SELECT id FROM users WHERE tenant_id = ? AND status = 'active' AND deleted_at IS NULL", [$tenantId]) as $u) {
            $uid = (string) $u['id'];
            if (!$this->wants($uid, $event, 'inapp')) {
                continue;
            }
            $this->db->insert('user_notifications', [
                'id' => Ulid::generate(), 'tenant_id' => $tenantId, 'user_id' => $uid, 'kind' => $event, 'title' => mb_substr($title, 0, 190),
                'body' => $body !== null ? mb_substr($body, 0, 500) : null, 'link' => $link, 'created_at' => $this->clock->stamp(), 'read_at' => null,
            ]);
            $sent[] = $uid;
        }
        return $sent;
    }

    /** @return array{items: list<array<string, mixed>>, unread: int} */
    public function inbox(string $tenantId, string $userId): array
    {
        $items = $this->db->all('SELECT id, kind, title, body, link, created_at, read_at FROM user_notifications WHERE tenant_id = ? AND user_id = ? ORDER BY created_at DESC LIMIT 50', [$tenantId, $userId]);
        $unread = (int) ($this->db->one('SELECT COUNT(*) AS n FROM user_notifications WHERE tenant_id = ? AND user_id = ? AND read_at IS NULL', [$tenantId, $userId])['n'] ?? 0);
        return ['items' => $items, 'unread' => $unread];
    }

    public function markRead(string $tenantId, string $userId, ?string $id = null): void
    {
        $sql = 'UPDATE user_notifications SET read_at = ? WHERE tenant_id = ? AND user_id = ? AND read_at IS NULL';
        $params = [$this->clock->stamp(), $tenantId, $userId];
        if ($id !== null) {
            $sql .= ' AND id = ?';
            $params[] = $id;
        }
        $this->db->execute($sql, $params);
    }
}

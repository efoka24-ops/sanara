<?php
declare(strict_types=1);

namespace Sanara\Common\Persistence;

use Sanara\Common\Rbac\DefaultRoles;

/** Données de référence idempotentes (T019). */
final class Seeder
{
    public static function roles(Db $db): void
    {
        foreach (DefaultRoles::PERMISSIONS as $code => $desc) {
            if ($db->one('SELECT code FROM permissions WHERE code = ?', [$code]) === null) {
                $db->insert('permissions', ['code' => $code, 'description' => $desc]);
            }
        }
        foreach (DefaultRoles::roles() as $code => $r) {
            if ($db->one('SELECT code FROM roles WHERE code = ?', [$code]) === null) {
                $db->insert('roles', ['code' => $code, 'name' => $r['name'], 'scope' => $r['scope']]);
            }
            foreach ($r['permissions'] as $p) {
                if ($db->one('SELECT role_code FROM role_permissions WHERE role_code = ? AND permission_code = ?', [$code, $p]) === null) {
                    $db->insert('role_permissions', ['role_code' => $code, 'permission_code' => $p]);
                }
            }
        }
    }

    public static function cameroon(Db $db): void
    {
        if ($db->one('SELECT code FROM countries WHERE code = ?', ['CM']) === null) {
            $db->insert('countries', [
                'code' => 'CM', 'name_fr' => 'Cameroun', 'name_en' => 'Cameroon', 'currency' => 'XAF', 'minor_unit' => 0,
                'timezone' => 'Africa/Douala', 'default_locale' => 'fr', 'dial_code' => '+237', 'status' => 'active',
            ]);
        }
        // T147 : référentiel géographique officiel (régions puis départements), indépendant des pharmacies
        // déjà publiées. Fait partie de la définition du pays, pas des réglages modifiables par le super admin.
        if ($db->one('SELECT id FROM country_configs WHERE country_code = ? AND config_key = ?', ['CM', 'geography']) === null) {
            $db->insert('country_configs', [
                'id' => \Sanara\Common\Ulid::generate(), 'country_code' => 'CM', 'config_key' => 'geography',
                'config_value' => json_encode(self::CAMEROON_GEOGRAPHY, JSON_UNESCAPED_UNICODE),
            ]);
        }
    }

    /** Les 10 régions du Cameroun et leurs départements officiels. */
    private const CAMEROON_GEOGRAPHY = [
        'Adamaoua' => ['Djérem', 'Faro-et-Déo', 'Mayo-Banyo', 'Mbéré', 'Vina'],
        'Centre' => ['Haute-Sanaga', 'Lekié', 'Mbam-et-Inoubou', 'Mbam-et-Kim', 'Méfou-et-Akono', 'Méfou-et-Afamba', 'Mfoundi', 'Nyong-et-Kéllé', 'Nyong-et-Mfoumou', "Nyong-et-So'o"],
        'Est' => ['Boumba-et-Ngoko', 'Haut-Nyong', 'Kadey', 'Lom-et-Djérem'],
        'Extrême-Nord' => ['Diamaré', 'Logone-et-Chari', 'Mayo-Danay', 'Mayo-Kani', 'Mayo-Sava', 'Mayo-Tsanaga'],
        'Littoral' => ['Moungo', 'Nkam', 'Sanaga-Maritime', 'Wouri'],
        'Nord' => ['Bénoué', 'Faro', 'Mayo-Louti', 'Mayo-Rey'],
        'Nord-Ouest' => ['Boyo', 'Bui', 'Donga-Mantung', 'Menchum', 'Mezam', 'Momo', 'Ngo-Ketunjia'],
        'Ouest' => ['Bamboutos', 'Haut-Nkam', 'Hauts-Plateaux', 'Koung-Khi', 'Menoua', 'Mifi', 'Ndé', 'Noun'],
        'Sud' => ['Dja-et-Lobo', 'Mvila', 'Océan', 'Vallée-du-Ntem'],
        'Sud-Ouest' => ['Fako', 'Koupé-Manengouba', 'Lebialem', 'Manyu', 'Meme', 'Ndian'],
    ];

    /** Configuration du Cameroun (autorité, pièces exigées, conservation) et formules de départ, modifiables ensuite par le super admin. */
    public static function platformDefaults(Db $db): void
    {
        $cfg = [
            'authority' => 'Ordre National des Pharmaciens du Cameroun',
            'required_documents' => ['Agrément de l’officine', 'Diplôme de pharmacien', 'Carte de l’Ordre', 'Pièce d’identité'],
            'retention_years' => 10,
            // T155 : fêtes légales à date fixe ; les fêtes mobiles (Vendredi saint, Ascension, fêtes musulmanes)
            // sont ajoutées chaque année par le super admin.
            'public_holidays' => [
                ['month' => 1, 'day' => 1, 'name' => 'Jour de l’An'], ['month' => 2, 'day' => 11, 'name' => 'Fête de la Jeunesse'],
                ['month' => 5, 'day' => 1, 'name' => 'Fête du Travail'], ['month' => 5, 'day' => 20, 'name' => 'Fête nationale'],
                ['month' => 8, 'day' => 15, 'name' => 'Assomption'], ['month' => 12, 'day' => 25, 'name' => 'Noël'],
            ],
        ];
        foreach ($cfg as $k => $v) {
            if ($db->one('SELECT id FROM country_configs WHERE country_code = ? AND config_key = ?', ['CM', $k]) === null) {
                $db->insert('country_configs', ['id' => \Sanara\Common\Ulid::generate(), 'country_code' => 'CM', 'config_key' => $k, 'config_value' => json_encode($v, JSON_UNESCAPED_UNICODE)]);
            }
        }
        $now = gmdate('Y-m-d H:i:s') . '.000';
        foreach ([['essentiel', 'Essentiel', 15000, 1, 'Caisse, stock, catalogue'], ['standard', 'Standard', 35000, 3, 'Essentiel + postes multiples, achats, rapports'], ['pro', 'Pro', 75000, 10, 'Standard + assistant d’ordonnances et site public']] as [$code, $name, $price, $stations, $features]) {
            if ($db->one('SELECT id FROM plans WHERE code = ?', [$code]) === null) {
                $db->insert('plans', ['id' => \Sanara\Common\Ulid::generate(), 'code' => $code, 'name' => $name, 'price_month' => $price, 'max_stations' => $stations, 'features' => $features, 'active' => 1, 'created_at' => $now]);
            }
        }
    }
}

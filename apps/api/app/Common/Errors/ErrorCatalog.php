<?php
declare(strict_types=1);

namespace Sanara\Common\Errors;

/** Codes d'erreur stables et messages FR/EN (aucun texte en dur dans les contrôleurs). */
final class ErrorCatalog
{
    private const M = [
        'bad_request' => ['Requête invalide.', 'Invalid request.'],
        'validation_failed' => ['Certaines informations sont invalides.', 'Some information is invalid.'],
        'unauthorized' => ['Connexion requise.', 'Sign-in required.'],
        'forbidden' => ['Vous n\'avez pas le droit d\'effectuer cette action.', 'You are not allowed to do this.'],
        'not_found' => ['Ressource introuvable.', 'Resource not found.'],
        'method_not_allowed' => ['Méthode non autorisée.', 'Method not allowed.'],
        'insufficient_stock' => ['Stock insuffisant.', 'Insufficient stock.'],
        'discount_needs_approval' => ['Cette remise dépasse le plafond : validation d’un responsable requise.', 'This discount exceeds the cap: manager approval required.'],
        'prescription_required' => ['Produit réglementé : ordonnance et pharmacien délivrant requis.', 'Regulated product: prescription and dispensing pharmacist required.'],
        'regulated_validation_required' => ['Produit réglementé : confirmez explicitement cette ligne avant de l’ajouter au devis.', 'Regulated product: explicitly confirm this line before adding it to the quote.'],
        'cash_session_required' => ['Ouvrez votre caisse avant de vendre.', 'Open your cash register before selling.'],
        'cash_session_stale' => ['Clôturez la caisse du jour précédent avant de vendre.', 'Close the previous day cash session before selling.'],
        'cash_session_open' => ['Une caisse est déjà ouverte pour vous.', 'A cash session is already open for you.'],
        'payment_insufficient' => ['Le règlement ne couvre pas le total.', 'The payment does not cover the total.'],
        'tenant_suspended' => ['Cette pharmacie est suspendue. Contactez le support Sanara.', 'This pharmacy is suspended. Contact Sanara support.'],
        'conflict' => ['Cette opération entre en conflit avec une donnée existante.', 'This conflicts with existing data.'],
        'consent_required' => ['Votre accord est nécessaire avant tout envoi.', 'Your consent is required before sending anything.'],
        'request_locked' => ['Cette demande est prise en charge par une autre personne, ou n’est plus la vôtre.', 'This request is being handled by someone else.'],
        'pickup_mismatch' => ['La vente ne correspond pas au devis accepté.', 'The sale does not match the accepted quote.'],
        'https_required' => ['Envoi refusé : la connexion n’est pas sécurisée.', 'Upload refused: the connection is not secure.'],
        'reading_quota_reached' => ['Quota de lectures automatiques du mois atteint : saisissez les lignes à la main.', 'Monthly automatic reading quota reached: enter the lines by hand.'],
        'subscription_expired' => ['Abonnement échu : Sanara est en lecture seule. Réglez la facture pour reprendre.', 'Subscription expired: Sanara is read-only. Pay the invoice to resume.'],
        'sms_unavailable' => ['L’envoi du code par SMS est momentanément impossible. Réessayez dans quelques minutes.', 'The SMS code cannot be sent right now. Try again in a few minutes.'],
        'invalid_code' => ['Code incorrect ou expiré.', 'Incorrect or expired code.'],
        'maintenance' => ['Sanara est en maintenance. Réessayez dans quelques minutes.', 'Sanara is under maintenance. Try again in a few minutes.'],
        'too_many_requests' => ['Trop de tentatives, réessayez plus tard.', 'Too many attempts, try again later.'],
        'invalid_credentials' => ['Identifiants incorrects.', 'Invalid credentials.'],
        'account_locked' => ['Compte verrouillé temporairement.', 'Account temporarily locked.'],
        'mfa_required' => ['Activez la double vérification pour continuer.', 'Enable two-factor authentication to continue.'],
        'invalid_token' => ['Session invalide ou expirée.', 'Invalid or expired session.'],
        'invalid_refresh_token' => ['Session expirée, reconnectez-vous.', 'Session expired, sign in again.'],
        'file_type_not_allowed' => ['Type de fichier non autorisé.', 'File type not allowed.'],
        'file_too_large' => ['Fichier trop volumineux.', 'File too large.'],
        'server_error' => ['Une erreur est survenue de notre côté.', 'Something went wrong on our side.'],
    ];

    /** @return list<string> */
    public static function codes(): array
    {
        return array_keys(self::M);
    }

    public static function message(string $code, string $locale = 'fr'): string
    {
        return (self::M[$code] ?? self::M['server_error'])[$locale === 'en' ? 1 : 0];
    }
}

<?php
declare(strict_types=1);

/*
 * SENTIS — réception des formulaires (devis et contact).
 * Reçoit du JSON, valide, puis envoie un e-mail à l'équipe.
 * Protection anti-spam : champ piège, délai minimal, limite par adresse IP.
 */

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

$CONFIG = require __DIR__ . '/config.php';

function repondre(int $code, array $donnees): void
{
    http_response_code($code);
    echo json_encode($donnees, JSON_UNESCAPED_UNICODE);
    exit;
}

function erreur(int $code, string $message): void
{
    repondre($code, ['ok' => false, 'erreur' => $message]);
}

/** Texte brut : retire les caractères de contrôle, coupe à $max caractères. */
function nettoyer(mixed $valeur, int $max = 200): string
{
    if (!is_string($valeur)) {
        return '';
    }
    $valeur = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $valeur) ?? '';
    return mb_substr(trim($valeur), 0, $max);
}

/** Pour les champs placés dans les en-têtes du mail : aucun saut de ligne. */
function une_ligne(string $valeur): string
{
    return trim(str_replace(["\r", "\n"], ' ', $valeur));
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    erreur(405, 'Méthode non autorisée.');
}

$origine = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origine !== '' && !in_array($origine, $CONFIG['origines_autorisees'], true)) {
    erreur(403, 'Origine non autorisée.');
}

$brut = file_get_contents('php://input');
if ($brut === false || strlen($brut) > 20000) {
    erreur(400, 'Requête invalide.');
}
$donnees = json_decode($brut, true);
if (!is_array($donnees)) {
    erreur(400, 'Requête invalide.');
}

// Anti-spam : le champ piège doit rester vide, l'envoi ne peut pas être instantané.
// On répond « ok » aux robots pour qu'ils ne s'adaptent pas.
$duree = is_numeric($donnees['duree'] ?? null) ? (int) $donnees['duree'] : 0;
if (nettoyer($donnees['site_web'] ?? '') !== '' || $duree < 2500) {
    repondre(200, ['ok' => true]);
}

$type = $donnees['type'] ?? '';
if (!in_array($type, ['devis', 'contact'], true)) {
    erreur(400, 'Type de formulaire inconnu.');
}

$nom = une_ligne(nettoyer($donnees['nom'] ?? '', 100));
$email = une_ligne(nettoyer($donnees['email'] ?? '', 150));
$telephone = une_ligne(nettoyer($donnees['telephone'] ?? '', 40));

if ($nom === '') {
    erreur(422, 'Veuillez indiquer votre nom.');
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    erreur(422, 'Veuillez indiquer une adresse e-mail valide.');
}
if (($donnees['consentement'] ?? false) !== true) {
    erreur(422, 'Veuillez accepter le traitement de vos données.');
}

$lignes = [
    'Nom' => $nom,
    'E-mail' => $email,
    'Téléphone' => $telephone,
];

if ($type === 'devis') {
    $description = nettoyer($donnees['description'] ?? '', 3000);
    if ($telephone === '') {
        erreur(422, 'Veuillez indiquer un numéro de téléphone.');
    }
    if ($description === '') {
        erreur(422, 'Veuillez décrire votre besoin.');
    }
    $poles = array_map(fn ($p) => nettoyer($p, 30), is_array($donnees['poles'] ?? null) ? array_slice($donnees['poles'], 0, 6) : []);
    $lignes += [
        'Entreprise' => une_ligne(nettoyer($donnees['entreprise'] ?? '', 120)),
        'Pôle(s)' => implode(', ', array_filter($poles)),
        'Type de besoin' => nettoyer($donnees['besoin'] ?? '', 120),
        'Produit concerné' => nettoyer($donnees['produit'] ?? '', 150),
        'Type de site' => nettoyer($donnees['typeSite'] ?? '', 120),
        'Ville / localisation' => nettoyer($donnees['ville'] ?? '', 120),
        'Description du besoin' => $description,
    ];
    $sujet = 'Demande de devis — ' . $nom;
} else {
    $message = nettoyer($donnees['message'] ?? '', 3000);
    if ($message === '') {
        erreur(422, 'Veuillez écrire votre message.');
    }
    $objet = nettoyer($donnees['sujet'] ?? '', 120);
    $lignes += [
        'Sujet' => $objet,
        'Message' => $message,
    ];
    $sujet = 'Message du site — ' . ($objet !== '' ? $objet : $nom);
}

// Limite : 5 envois par heure et par adresse IP.
$ip = $_SERVER['REMOTE_ADDR'] ?? 'inconnue';
$fichier = sys_get_temp_dir() . '/sentis_rl_' . md5($ip) . '.json';
$maintenant = time();
$essais = [];
if (is_file($fichier)) {
    $lu = json_decode((string) file_get_contents($fichier), true);
    $essais = is_array($lu) ? $lu : [];
}
$essais = array_values(array_filter($essais, fn ($t) => is_int($t) && $t > $maintenant - 3600));
if (count($essais) >= 5) {
    erreur(429, 'Trop de demandes. Réessayez plus tard ou appelez-nous.');
}
$essais[] = $maintenant;
@file_put_contents($fichier, json_encode($essais), LOCK_EX);

// Corps du message
$corps = $type === 'devis' ? "NOUVELLE DEMANDE DE DEVIS\n\n" : "NOUVEAU MESSAGE\n\n";
foreach ($lignes as $etiquette => $valeur) {
    if ($valeur !== '') {
        $corps .= $etiquette . " :\n" . $valeur . "\n\n";
    }
}
$corps .= "—\nEnvoyé depuis sentis.sentechsn.com le " . date('d/m/Y à H:i') . " (IP " . $ip . ")\n";

$envoye = mail(
    $CONFIG['destinataire'],
    mb_encode_mimeheader('[SENTIS] ' . $sujet, 'UTF-8'),
    $corps,
    [
        'From' => 'SENTIS Site <' . $CONFIG['expediteur'] . '>',
        'Reply-To' => $email,
        'MIME-Version' => '1.0',
        'Content-Type' => 'text/plain; charset=UTF-8',
        'Content-Transfer-Encoding' => '8bit',
    ]
);

if (!$envoye) {
    erreur(500, "L'envoi a échoué. Réessayez ou contactez-nous par téléphone.");
}

repondre(200, ['ok' => true]);
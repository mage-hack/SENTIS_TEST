<?php
// Copier ce fichier en "config.php" sur le serveur et adapter les valeurs.
return [
    // Boîte qui reçoit les devis et messages
    'destinataire' => 'devis@votre-domaine.sn',
    // Adresse d'envoi : elle doit exister sur le domaine (créée dans cPanel)
    'expediteur' => 'noreply@sentis.votre-domaine.sn',
    // Seul ce site peut appeler le script
    'origines_autorisees' => ['https://sentis.sentechsn.com'],
];
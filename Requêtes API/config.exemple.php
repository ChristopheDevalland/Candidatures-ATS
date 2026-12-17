<?php
// ============================================================
// Réglages du webhook « candidature ATS ».
// À placer À LA RACINE de l'hébergement, À CÔTÉ du dossier www
// (et non dedans), pour qu'il ne soit pas accessible depuis le web.
// ============================================================

// Année de la démarche : reprise dans les textes ci-dessous (nom d'expéditeur,
// messages aux candidats, titre du tableau de bord). À changer chaque année.
$annee_demarche = 2027;

return [
    // ---------- Accès ----------
    // Jeton d'API de demarche.numerique.gouv.fr (droits en écriture)
    'api_token'         => 'VOTRE_JETON_API',

    // Numéro de la démarche ATS
    'demarche_number'   => 162824,
    
    // Année de la démarche (fixée en haut de ce fichier)
    'annee_demarche'   => $annee_demarche,

    // Le script agit au nom des instructeurs concernés :
    // - transfert : l'instructeur qui a refusé ;
    // - message au candidat : un instructeur du nouveau groupe ;
    // - doublons : un instructeur du groupe du dossier.
    // Votre propre compte n'a pas besoin d'être dans les groupes.

    // Code secret à mettre dans l'adresse du webhook (?cle=...).
    'cle_secrete'       => 'CHANGER_CE_CODE_SECRET',

    // Simulation ou réel, pour chaque fonction séparément :
    // false = simulation (rien n'est modifié, tout est écrit dans le journal)
    // true  = les actions sont vraiment faites
    'appliquer_doublon'   => true,   // chasse aux doublons
    'appliquer_transfert' => true,   // transferts au vœu suivant, mise en diffusion
    'appliquer_email_notifications' => true, // e-mails aux instructeurs : acceptation, refus, LS, diffusion
    'appliquer_annotation' => true, // lien du tableau de bord en annotation privée ('annotation_tableau')
                                      // (réel seulement si les transferts le sont aussi)

    // Fichier journal (à la racine de l'hébergement, hors www)
    'journal'           => __DIR__ . '/candidature_ats.log',

    // ---------- Alertes ----------
    // Adresse qui reçoit un e-mail quand le script rencontre une anomalie
    // (ERREUR, « à vérifier à la main », groupe ou label introuvable).
    // Chaque anomalie n'est signalée qu'une fois. Laisser vide = pas d'e-mail.
    'email_alerte'      => 'alertes@exemple.fr',

    // Expéditeur de ces e-mails : de préférence une adresse du domaine de
    // l'hébergement (ex. candidatures@votre-domaine.fr), sinon ils risquent de finir en spam.
    'email_expediteur'  => 'candidatures@exemple.fr',
    // Nom affiché dans la messagerie des destinataires ('' = l'adresse seule).
    'nom_expediteur'    => "Candidatures ATS $annee_demarche",

    // ---------- Envoi des e-mails par un serveur SMTP (recommandé) ----------
    // Les e-mails envoyés par l'hébergement OVH (mail()) depuis cmath.xyz sont filtrés par
    // les antispams académiques. Avec le serveur SMTP de l'académie, ils partent vraiment
    // de la boîte académique : mettre alors cette adresse dans 'email_expediteur'
    // (ex. adresse@exemple.fr). 'smtp_hote' vide = mail() d'OVH.
    // ATTENTION : le mot de passe est en clair ici ; ce fichier doit rester hors du site (pas dans cmath/).
    'smtp_hote'         => 'smtp.ac-normandie.fr',          // ex. 'smtp.ac-normandie.fr'
    'smtp_port'         => 465,         // 465 (TLS direct) ou 587 (STARTTLS)
    'smtp_utilisateur'  => 'identifiant',          // identifiant de la messagerie académique
    'smtp_mot_de_passe' => 'MOT_DE_PASSE',
    // Expéditeur utilisé si l'envoi passe par mail() d'OVH (secours des alertes, &ovh=1
    // de test_email.php) : une adresse du domaine de l'hébergement.
    'email_expediteur_ovh' => 'candidatures@votre-domaine.fr',

    // ---------- Doublons ----------
    // Message envoyé au candidat. {premier} = n° du dossier conservé.
    'message_doublon' =>
        "Bonjour,\n\n"
      . "Vous avez déposé plusieurs dossiers de candidature ATS $annee_demarche. "
      . "Un seul dossier est accepté par candidat : ce dossier-ci a donc été classé sans suite.\n\n"
      . "Votre premier dossier (n° {premier}) reste pris en compte. "
      . "Si vous souhaitez le modifier ou le compléter, connectez-vous à demarche.numerique.gouv.fr, "
      . "ouvrez « Mes dossiers » et modifiez le dossier n° {premier}, "
      . "plutôt que d'en créer un nouveau.\n\n"
      . "Cordialement.",

    // ---------- Transfert entre vœux ----------
    // Libellés EXACTS des champs du formulaire
    'champs_voeux'      => ['Vœu 1', 'Vœu 2', 'Vœu 3'],
    'champ_diffusion'   => 'Souhaitez-vous diffuser votre dossier à tous les lycées si votre troisième vœu est refusé ?',

    // Message envoyé au candidat après un transfert (remplace l'e-mail
    // automatique de remise en instruction, qui est désactivé).
    // {voeu} = numéro du vœu, {lycee} = nom du lycée qui reçoit le dossier.
    'message_transfert' =>
        "Bonjour,\n\n"
      . "Votre dossier de candidature ATS $annee_demarche a été transmis à votre vœu n° {voeu} : {lycee}.\n"
      . "Il est désormais en cours d'examen par cet établissement. "
      . "Vous serez informé(e) de sa décision sur demarche.numerique.gouv.fr.\n\n"
      . "Cordialement.",

    // Message envoyé au candidat quand le lycée qui refuse a posé le label 'label_ls'
    // (au nom de l'instructeur qui refuse, avant le message de transfert ou de diffusion).
    // {voeu} = numéro du vœu, {lycee} = nom du lycée qui le met en liste supplémentaire.
    // Sans cette clé, webhook.php utilise le même texte (MESSAGE_LS_DEFAUT).
    'message_ls' =>
        "Bonjour,\n\n"
      . "L'établissement de votre vœu n° {voeu} ({lycee}) n'a pas retenu votre candidature dans l'immédiat, "
      . "mais il l'a placée en liste supplémentaire : si une place se libère, il pourra vous contacter "
      . "directement pour vous la proposer.\n"
      . "Sur la plateforme, ce vœu apparaît comme « refusé » : c'est normal.\n\n"
      . "Cordialement.",

    // ---------- E-mail au lycée qui refuse ----------
    // Les instructeurs du groupe qui refuse un dossier reçoivent un e-mail
    // (candidat, décision, suite donnée) avec un lien vers le formulaire et les
    // pièces jointes (pieces.php, après connexion au tableau de bord). Expéditeur : 'email_expediteur'.
    // Adresse de pieces.php (déposé à côté de webhook.php)
    'url_pieces'        => 'https://votre-domaine.fr/CandidaturesATS/pieces.php',

    // ---------- Tableau de bord des lycées (tableau.php) ----------
    // Adresse de la page ('' = à côté de url_pieces).
    'url_tableau'       => 'https://votre-domaine.fr/CandidaturesATS/tableau.php',
    // Titre de la page web du tableau
    'titre_tableau'     => "Tableau de bord des candidatures ATS $annee_demarche",
    // Annotation privée (champ « texte court » à créer dans la démarche, rubrique
    // « Annotations privées ») où le script écrit l'adresse du tableau de bord dans
    // chaque dossier. '' = pas d'annotation.
    'annotation_tableau' => 'Tableau de bord ATS',
    // Annotations privées reprises dans le tableau de bord (colonne « Annotation ») :
    // une par vœu, dans l'ordre (chaque lycée voit celle du vœu où il figure), et celle
    // des dossiers diffusés à tous les lycées (visible de tous). Libellés EXACTS.
    'annotations_voeux'    => ['Vœu 1', 'Vœu 2', 'Vœu 3'],
    'annotation_diffusion' => 'Diffusion à toutes les ATS',
    // Adresses qui voient les tableaux de TOUS les lycées (coordination), en plus de
    // ceux dont elles sont instructeurs. Ex. ['adresse@exemple.fr'].
    'tableau_admins'    => ['coordination@exemple.fr'],
    // Rappel de sauvegarde (bandeau du tableau de bord, instructeurs) : valeurs par défaut, que chaque
    // lycée peut changer ou désactiver dans son tableau de bord (réglage commun au lycée, sauvegardes.json).
    // Rappel quand au moins N dossiers décidés ne sont pas dans la dernière sauvegarde complète,
    // ou quand le plus ancien d'entre eux attend depuis au moins N jours.
    'rappel_sauvegarde_dossiers' => 10,
    'rappel_sauvegarde_jours'    => 14,
    // Label posé par le lycée AVANT de refuser pour signaler une liste supplémentaire.
    // Au transfert, il est remplacé par 'label_ls_ailleurs' (le lycée suivant voit
    // que le candidat est en LS ailleurs, et peut lui-même poser « LS »).
    'label_ls'          => 'Liste supplémentaire',
    'label_ls_ailleurs' => 'Liste supplémentaire ailleurs',

    // ---------- E-mails aux instructeurs (acceptation, refus, LS, diffusion) ----------
    // Chaque instructeur choisit dans le tableau de bord : un e-mail par événement
    // (par défaut), un récapitulatif par jour, par semaine ou par mois (envoyé au
    // premier passage après cette heure, seulement s'il y a du nouveau), ou jamais.
    'heure_recap_quotidien' => '18:00',
    // Jour du récapitulatif par semaine : 1 = lundi ... 7 = dimanche (par mois : le 1er).
    'jour_recap_hebdomadaire' => 1,

    // ---------- Diffusion à tous les lycées ----------
    // Après le refus du dernier vœu, si le candidat a demandé la diffusion, le
    // dossier reste refusé ; il est annoncé à tous les instructeurs de la démarche.

    // TEST : true = TOUS les e-mails aux instructeurs (acceptation, refus, LS,
    // diffusion) partent seulement à 'email_alerte', tout de suite, avec les
    // destinataires prévus indiqués. Remettre à false pour la mise en service.
    'notifications_test' => false,

    // Informations rappelées pour chaque dossier dans le récapitulatif :
    // titre affiché => libellé du champ du formulaire (ponctuation, espaces, accents et casse ignorés)
    'champs_recap' => [
        'Bac'                     => 'Baccalauréat obtenu et spécialité',
        'BTS / BUT'               => 'Diplôme obtenu ou préparé : BTS + spécialité , BUT2 + spécialité, BUT3 + spécialité',
        'Établissement'           => 'Établissement et ville du BTS ou de l\'IUT',
    ],

    // Message envoyé au candidat quand son dossier est diffusé
    'message_diffusion' =>
        "Bonjour,\n\n"
      . "Votre candidature n'a pas été retenue par les lycées de vos vœux. "
      . "Comme vous l'avez souhaité, votre dossier a été proposé à l'ensemble des lycées "
      . "proposant une classe ATS.\n"
      . "Sur la plateforme, il reste au statut « refusé » : c'est normal. "
      . "Un établissement intéressé par votre candidature vous contactera directement.\n\n"
      . "Cordialement.",
];

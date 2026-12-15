<?php
// ============================================================
// Webhook « candidature ATS » pour demarche.numerique.gouv.fr
// À placer dans le dossier www de l'hébergement OVH.
//
// Adresse à déclarer dans la démarche :
//   https://votre-site.fr/webhook.php?cle=VOTRE_CODE_SECRET
//
// 1. DÉPÔT d'un dossier -> recherche des doublons (même e-mail de compte
//    ET même nom et prénom de candidat) :
//    on garde le plus ancien, les suivants reçoivent un message,
//    passent en instruction et sont classés sans suite.
//
// 2. REFUS d'un dossier -> transfert au vœu suivant :
//    vœu 1 refusé -> repassé en instruction, groupe du vœu 2
//    vœu 2 refusé -> repassé en instruction, groupe du vœu 3
//    dernier vœu refusé -> le dossier reste refusé. Si le candidat a répondu
//                    « oui » à la diffusion, il reçoit un message et son dossier
//                    est annoncé par e-mail à tous les instructeurs : nom, bac,
//                    BTS/BUT, établissement d'origine (pièces : tableau de bord).
//    Les instructeurs du lycée qui refuse reçoivent un e-mail ; ceux du lycée
//    qui accepte aussi. Si le label « LS » est posé, l'e-mail indique un refus
//    avec liste supplémentaire. Ces e-mails ne contiennent pas de lien vers le
//    dossier, seulement celui du tableau de bord (tableau.php), où l'instructeur
//    ouvre les pièces (pieces.php). Chacun choisit dans le tableau de bord un
//    e-mail par événement ou un récapitulatif par jour (evenements.php).
//
// Lancé sans état (cron-job.org toutes les 5 minutes, test dans le
// navigateur), il fait les deux vérifications sur toute la démarche.
// La page n'affiche que « ok » et « Terminé. » ; ajouter &detail=1 à
// l'adresse pour y voir aussi les lignes du journal (noms, e-mails).
//
// Journal : une ligne déjà écrite n'est pas réécrite (un dossier bloqué
// n'y apparaît qu'une fois, pas toutes les 5 minutes) et les lignes de
// plus de six mois sont effacées.
//
// Simulation ou réel se règle séparément pour chaque fonction dans
// config.php : 'appliquer_doublon', 'appliquer_transfert' et
// 'appliquer_email_notifications' (e-mails aux instructeurs : acceptation, refus, LS, diffusion ;
// l'ancien nom 'appliquer_email_refus' est encore accepté).
// ============================================================

// config.php est deux niveaux plus haut : /home/devallt/config.php pour /home/devallt/cmath/CandidaturesATS/
$config = require dirname(__DIR__, 2) . '/config.php';
require __DIR__ . '/courriel.php';   // envoyer_courriel() : SMTP de l'académie ou mail() d'OVH
require __DIR__ . '/registre.php';   // maj_registre() : dossiers.json, pour le tableau de bord des lycées
require __DIR__ . '/session.php';    // réglages des instructeurs (fréquence des e-mails), adresse du tableau de bord
require __DIR__ . '/evenements.php'; // e-mails aux instructeurs : acceptation, refus, LS, diffusion

// ---------- Contrôle d'accès ----------
$cle = $_GET['cle'] ?? ($argv[1] ?? '');
if (!hash_equals($config['cle_secrete'], (string)$cle)) {
    http_response_code(403);
    exit('Accès refusé');
}

$etat_recu    = $_POST['state'] ?? '';
$dossier_recu = (int)($_POST['dossier_id'] ?? 0);

// Seuls le dépôt et le refus nous intéressent. Les autres appels
// (dont ceux provoqués par nos propres actions) sont ignorés.
if ($etat_recu !== '' && !in_array($etat_recu, ['en_construction', 'refuse'], true)) {
    exit('ignoré');
}

// ---------- Simulation ou réel, fonction par fonction ----------
// (l'ancienne clé 'appliquer' sert encore de valeur par défaut)
$appliquer = [
    'doublon'   => (bool)($config['appliquer_doublon']   ?? $config['appliquer'] ?? false),
    'transfert' => (bool)($config['appliquer_transfert'] ?? $config['appliquer'] ?? false),
    'annotation'=> (bool)($config['appliquer_annotation'] ?? false),
];
// Les e-mails aux instructeurs ne sont vraiment envoyés que si les transferts sont
// eux aussi réels (sinon l'e-mail de refus repartirait à chaque passage, le dossier restant refusé)
$appliquer['email'] = (bool)($config['appliquer_email_notifications'] ?? $config['appliquer_email_refus'] ?? false) && $appliquer['transfert'];
$domaine = null;   // fonction en cours : 'doublon', 'transfert' ou null

function applique() {
    global $appliquer, $domaine;
    return $domaine !== null && $appliquer[$domaine];
}

// ---------- Réponse ----------
ignore_user_abort(true);
set_time_limit(300);

// Appel manuel (navigateur, tâche planifiée) : on affiche le journal sur la page.
// Appel de la plateforme (webhook) : on répond « ok » tout de suite et on travaille ensuite.
$affichage = ($etat_recu === '');
// Lignes du journal sur la page seulement avec &detail=1 (elles contiennent des
// noms et des e-mails, qu'un service comme cron-job.org n'a pas à recevoir)
$detail = $affichage && (($_GET['detail'] ?? '') === '1');
// &relecture=1 : relecture complète du registre tout de suite (bouton de l'onglet Admin du tableau de bord),
// au lieu d'attendre celle du lendemain (dossiers détruits sans trace dans l'API, ex. démarche en test remise à zéro)
$relecture = $affichage && (($_GET['relecture'] ?? '') === '1');

if ($affichage) {
    if (PHP_SAPI !== 'cli') header('Content-Type: text/plain; charset=utf-8');
    while (ob_get_level()) ob_end_flush();
    echo "ok\n";
    echo "Doublons : "   . ($appliquer['doublon']   ? 'RÉEL' : 'simulation')
       . "  |  Transferts : " . ($appliquer['transfert'] ? 'RÉEL' : 'simulation') . "\n\n";
    flush();
} else {
    echo 'ok';
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } else {
        header('Connection: close');
        header('Content-Length: 2');
        @ob_end_flush();
        flush();
    }
}

// ---------- Un seul traitement à la fois (les suivants attendent) ----------
$verrou = fopen(sys_get_temp_dir() . '/candidature_ats.lock', 'c');
flock($verrou, LOCK_EX);

// ============================================================
// Outils
// ============================================================
// Écrit une ligne dans le journal (et sur la page avec &detail=1).
// Une ligne identique à une ligne déjà présente dans le journal n'est pas réécrite :
// une situation qui ne change pas (dossier laissé refusé, anomalie en attente...)
// n'y figure qu'une fois au lieu de revenir à chaque passage.
// Les anomalies sont aussi mises de côté pour l'e-mail d'alerte envoyé en fin de traitement.
$alertes = [];
$entete  = null;   // ligne « Vérification complète », écrite seulement si une autre ligne suit
function journal($texte) {
    global $config, $domaine, $detail, $alertes, $entete;
    static $deja = null;
    if ($deja === null) {
        $deja = [];
        if (is_file($config['journal'])) {
            foreach (file($config['journal'], FILE_IGNORE_NEW_LINES) as $l) $deja[substr($l, 21)] = true;
        }
    }
    $mode  = ($domaine !== null && !applique()) ? '[SIMULATION] ' : '';
    $ligne = date('Y-m-d H:i:s') . "  $mode$texte\n";
    if ($detail) { echo $ligne; flush(); }
    if (!isset($deja["$mode$texte"])) {
        if ($entete !== null) { file_put_contents($config['journal'], $entete, FILE_APPEND); $entete = null; }
        file_put_contents($config['journal'], $ligne, FILE_APPEND);
        $deja["$mode$texte"] = true;
    }
    if (preg_match('/ERREUR|à vérifier|introuvable/u', $texte)) $alertes[] = ['texte' => $mode . $texte, 'ligne' => $ligne];
}

// Efface du journal les lignes de plus de six mois (vérifié sur la première ligne,
// le fichier n'est réécrit que s'il y a quelque chose à effacer)
function purger_journal() {
    global $config;
    $f = $config['journal'];
    if (!is_file($f)) return;
    $limite = date('Y-m-d H:i:s', strtotime('-6 months'));
    $h = fopen($f, 'r'); $premiere = (string)fgets($h); fclose($h);
    if (substr($premiere, 0, 19) >= $limite) return;
    $garder = array_filter(file($f), fn($l) => substr($l, 0, 19) >= $limite);
    file_put_contents($f, implode('', $garder), LOCK_EX);
}

// Envoie par e-mail les anomalies du traitement (une seule fois chacune)
function envoyer_alertes() {
    global $config, $alertes, $detail;
    $dest = trim($config['email_alerte'] ?? '');
    if (!$alertes || $dest === '') return;

    // On ne renvoie pas une anomalie déjà signalée (sinon chaque rattrapage
    // renverrait les mêmes lignes). Mémoire : fichier à côté du journal.
    $memoire = dirname($config['journal']) . '/alertes_envoyees.txt';
    $deja    = is_file($memoire) ? file($memoire, FILE_IGNORE_NEW_LINES) : [];
    $nouvelles = [];
    foreach ($alertes as $a) {
        $empreinte = md5($a['texte']);
        if (!in_array($empreinte, $deja, true)) { $nouvelles[] = $a['ligne']; $deja[] = $empreinte; }
    }
    if (!$nouvelles) return;

    $sujet = 'Candidature ATS : ' . count($nouvelles) . ' anomalie(s) à vérifier';
    $corps = "Le script webhook.php n'a pas pu traiter normalement certains dossiers :\n\n"
           . implode('', $nouvelles)
           . "\nJournal complet : " . $config['journal'] . "\n";
    $ok = envoyer_courriel($dest, $sujet, $corps, [], true);
    $bilan = date('Y-m-d H:i:s') . '  ' . ($ok ? "E-mail d'alerte envoyé à $dest (" . count($nouvelles) . " anomalie(s))"
                                                 . ($GLOBALS['erreur_courriel'] !== '' ? ' – ' . $GLOBALS['erreur_courriel'] : '')
                                             : "ÉCHEC de l'envoi de l'e-mail d'alerte à $dest : " . $GLOBALS['erreur_courriel']) . "\n";
    file_put_contents($config['journal'], $bilan, FILE_APPEND);
    if ($detail) echo $bilan;
    if ($ok) file_put_contents($memoire, implode("\n", $deja) . "\n");
}

function api($query, $variables = []) {
    global $config;
    $ch = curl_init('https://demarche.numerique.gouv.fr/api/v2/graphql');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $config['api_token'],
        ],
        CURLOPT_POSTFIELDS     => json_encode(['query' => $query, 'variables' => (object)$variables]),
    ]);
    $reponse = curl_exec($ch);
    $erreur  = curl_error($ch);
    $code    = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($reponse === false) throw new Exception("Connexion impossible : $erreur");
    $data = json_decode($reponse, true);
    if ($code !== 200 || !empty($data['errors'])) {
        throw new Exception("Erreur API ($code) : " . substr($reponse, 0, 500));
    }
    return $data['data'];
}

// Exécute une mutation (seulement si la fonction en cours n'est pas en simulation)
function mutation($nom, $type, $input) {
    if (!applique()) return;
    $q = "mutation(\$input: $type!) { $nom(input: \$input) { errors { message } } }";
    $res = api($q, ['input' => $input])[$nom];
    if (!empty($res['errors'])) throw new Exception("$nom : " . json_encode($res['errors'], JSON_UNESCAPED_UNICODE));
}

// Comparaison de textes sans tenir compte des majuscules ni des espaces
function norm($txt) {
    return mb_strtolower(preg_replace('/\s+/u', ' ', trim((string)$txt)), 'UTF-8');
}

// Tous les dossiers de la démarche (par pages de 100)
function tous_les_dossiers($champs_en_plus = '', $etat = null) {
    global $config;
    $filtre = $etat ? ', state: $state' : '';
    $decl   = $etat ? ', $state: DossierState' : '';
    $q = "query(\$number: Int!, \$after: String$decl) {
      demarche(number: \$number) {
        dossiers(first: 100, after: \$after$filtre) {
          pageInfo { hasNextPage endCursor }
          nodes { id number state dateDepot usager { email } $champs_en_plus }
        }
      }
    }";
    $liste = [];
    $after = null;
    do {
        $vars = ['number' => (int)$config['demarche_number'], 'after' => $after];
        if ($etat) $vars['state'] = $etat;
        $page = api($q, $vars)['demarche']['dossiers'];
        $liste = array_merge($liste, $page['nodes']);
        $after = $page['pageInfo']['endCursor'];
    } while ($page['pageInfo']['hasNextPage']);
    return $liste;
}

// Groupes, instructeurs et labels de la démarche (chargés une fois)
function demarche_infos() {
    global $config;
    static $infos = null;
    if ($infos) return $infos;
    $d = api('query($number: Int!) { demarche(number: $number) {
        groupeInstructeurs { id number label instructeurs { id email } }
        labels { id name }
        activeRevision { annotationDescriptors { id label type } }
    } }', ['number' => (int)$config['demarche_number']])['demarche'];

    $infos = ['groupes' => [], 'labels' => [], 'ids' => [], 'annotations' => []];
    foreach ($d['activeRevision']['annotationDescriptors'] ?? [] as $a) $infos['annotations'][norm($a['label'])] = $a;
    foreach ($d['groupeInstructeurs'] as $g) {
        $infos['groupes'][norm($g['label'])] = $g;
        foreach ($g['instructeurs'] as $i) $infos['ids'][norm($i['email'])] = $i['id'];
    }
    foreach ($d['labels'] as $l) $infos['labels'][norm($l['name'])] = $l['id'];
    return $infos;
}

// Annotation privée « Tableau de bord ATS » ('annotation_tableau') : lien du tableau
// de bord, pour que les instructeurs le trouvent dans chaque dossier sur la plateforme.
// Appelé par maj_registre() pour chaque dossier lu (nouveaux et modifiés à chaque
// passage, tous une fois par jour) ; écrit seulement si la valeur diffère.
function annoter_tableau($d) {
    global $config, $domaine;
    $libelle = trim($config['annotation_tableau'] ?? '');
    if ($libelle === '' || in_array($d['state'], ['brouillon'], true)) return;
    $avant = $domaine;
    $domaine = 'annotation';
    try {
        $champ = demarche_infos()['annotations'][norm($libelle)] ?? null;
        if (!$champ) { journal("Annotation privée « $libelle » introuvable dans la démarche, à vérifier"); return; }
        // Champ « texte court » ou « texte long »
        $type = $champ['type'] === 'textarea' ? 'textarea' : 'text';
        $valeur = url_tableau();
        foreach ($d['annotations'] ?? [] as $a) {
            if (norm($a['label']) === norm($libelle) && trim((string)$a['stringValue']) === $valeur) return;
        }
        journal("   Annotation « $libelle » posée sur le dossier n°{$d['number']}");
        mutation('dossierModifierAnnotations', 'DossierModifierAnnotationsInput', [
            'dossierId'     => $d['id'],
            'instructeurId' => instructeur_du_groupe($d['groupeInstructeur']['label']),
            'annotations'   => [['id' => $champ['id'], 'value' => [$type => $valeur]]],
        ]);
    } catch (Exception $e) {
        journal("   ERREUR (n°{$d['number']}) : annotation « $libelle » non posée : " . $e->getMessage());
    } finally {
        $domaine = $avant;
    }
}

// Id d'un instructeur du groupe donné (on agit en son nom)
function instructeur_du_groupe($label_groupe) {
    $g = demarche_infos()['groupes'][norm($label_groupe)] ?? null;
    if (!$g || !$g['instructeurs']) throw new Exception("Aucun instructeur dans le groupe « $label_groupe »");
    return $g['instructeurs'][0]['id'];
}

// Id de l'instructeur au nom duquel part un message AU CANDIDAT pour ce groupe :
// l'expéditeur choisi par le lycée dans le tableau de bord (expediteurs.json), sinon
// $defaut (auteur de l'action), sinon le premier instructeur du groupe. Seuls les messages
// passent par ici ; les actions sur le dossier restent au nom de l'instructeur concerné.
// Adresse choisie qui n'est plus dans le groupe : mode automatique + ligne « à vérifier »
// (une seule alerte : le texte ne porte pas de numéro de dossier, le journal le dédoublonne).
function expediteur_message($label_groupe, $defaut = null) {
    $g = demarche_infos()['groupes'][norm($label_groupe)] ?? null;
    $choix = $g ? expediteur_choisi($g['number']) : '';
    if ($choix !== '') {
        foreach ($g['instructeurs'] as $i) if (norm_email($i['email']) === $choix) return $i['id'];
        journal("Expéditeur des messages de « {$g['label']} » à vérifier : $choix n'est plus instructeur du groupe, "
              . "messages envoyés en mode automatique");
    }
    return $defaut ?: instructeur_du_groupe($label_groupe);
}

// ============================================================
// 1. Doublons
// ============================================================
// Nom ou prénom simplifié pour la comparaison : minuscules, sans accents,
// tirets et apostrophes remplacés par des espaces (« Jean-Noël » = « jean noel »).
function norm_nom($txt) {
    $t = (string)$txt;
    if (class_exists('Normalizer')) {
        $t = preg_replace('/\p{Mn}/u', '', Normalizer::normalize($t, Normalizer::FORM_D));
    }
    $t = preg_replace("/[-'’]+/u", ' ', $t);
    return norm($t);
}

// Deux dossiers sont des doublons s'ils ont le même e-mail de compte ET
// le même nom et prénom de candidat. Ainsi, une personne qui dépose depuis
// son compte pour plusieurs candidats (dépôt pour un tiers) n'est pas concernée.
function traiter_doublons() {
    global $config, $domaine;
    $domaine = 'doublon';
    $groupes = [];
    $champs  = 'groupeInstructeur { label } demandeur { ... on PersonnePhysique { nom prenom } }';
    foreach (tous_les_dossiers($champs) as $d) {
        if (in_array($d['state'], ['sans_suite', 'refuse'], true)) continue;
        $nom    = $d['demandeur']['nom']    ?? '';
        $prenom = $d['demandeur']['prenom'] ?? '';
        $cle    = norm($d['usager']['email']) . '|' . norm_nom($nom) . '|' . norm_nom($prenom);
        $groupes[$cle][] = $d;
    }
    foreach ($groupes as $liste) {
        if (count($liste) < 2) continue;
        usort($liste, fn($a, $b) => strcmp($a['dateDepot'] ?? '', $b['dateDepot'] ?? ''));
        $premier = array_shift($liste);
        $qui = trim(($premier['demandeur']['prenom'] ?? '') . ' ' . ($premier['demandeur']['nom'] ?? ''))
             . ' <' . $premier['usager']['email'] . '>';
        foreach ($liste as $d) {
            if (!in_array($d['state'], ['en_construction', 'en_instruction'], true)) {
                journal("Doublon $qui : n°{$d['number']} ({$d['state']}) déjà traité, à vérifier à la main");
                continue;
            }
            journal("Doublon $qui : on garde n°{$premier['number']}, on classe sans suite n°{$d['number']}");
            $texte = str_replace('{premier}', $premier['number'], $config['message_doublon']);
            try {
                // On agit au nom d'un instructeur du groupe du dossier
                $instr = instructeur_du_groupe($d['groupeInstructeur']['label']);
                mutation('dossierEnvoyerMessage', 'DossierEnvoyerMessageInput',
                    ['dossierId' => $d['id'], 'instructeurId' => expediteur_message($d['groupeInstructeur']['label'], $instr),
                     'body' => $texte]);
                if ($d['state'] === 'en_construction') {
                    mutation('dossierPasserEnInstruction', 'DossierPasserEnInstructionInput',
                        ['dossierId' => $d['id'], 'instructeurId' => $instr, 'disableNotification' => true]);
                }
                mutation('dossierClasserSansSuite', 'DossierClasserSansSuiteInput',
                    ['dossierId' => $d['id'], 'instructeurId' => $instr,
                     'motivation' => $texte, 'disableNotification' => true]);
            } catch (Exception $e) {
                journal("   ERREUR (n°{$d['number']}) : " . $e->getMessage());
            }
        }
    }
}

// ============================================================
// 2. Transfert au vœu suivant après un refus
// ============================================================
const CHAMPS_DOSSIER = 'groupeInstructeur { id number label } champs { label stringValue }
    traitements { state emailAgentTraitant dateTraitement }
    usager { email } demandeur { ... on PersonnePhysique { nom prenom } } labels { id name }';

function transferer($d) {
    global $config, $domaine;
    $domaine = 'transfert';
    if ($d['state'] !== 'refuse') return;

    $infos   = demarche_infos();
    $groupe  = norm($d['groupeInstructeur']['label']);

    // Instructeur qui a refusé (dernier traitement « refuse »)
    $refuseur = null;
    $date_refus = '';
    foreach ($d['traitements'] as $t) {
        if ($t['state'] === 'refuse') {
            $date_refus = $t['dateTraitement'] ?? '';
            if (!empty($t['emailAgentTraitant'])) $refuseur = $t['emailAgentTraitant'];
        }
    }
    $instr = $refuseur ? ($infos['ids'][norm($refuseur)] ?? null) : null;
    $num     = $d['number'];

    // Valeurs des champs du dossier, indexées par libellé
    $valeurs = [];
    foreach ($d['champs'] as $c) $valeurs[norm($c['label'])] = trim((string)$c['stringValue']);
    $voeux = array_map(fn($l) => $valeurs[norm($l)] ?? '', $config['champs_voeux']);

    // Parcours du dossier : les vœux dans l'ordre, sans les vides ni les répétitions
    // (un candidat qui demande deux fois le même lycée n'y est refusé qu'une fois).
    // Clé = rang du vœu (0, 1, 2) dans le formulaire.
    $parcours = [];
    foreach ($voeux as $i => $v) {
        if ($v !== '' && !in_array(norm($v), array_map('norm', $parcours), true)) $parcours[$i] = $v;
    }
    $rangs = array_keys($parcours);

    // À quelle étape du parcours en est-on ?
    $etape = null;
    foreach ($rangs as $k => $i) {
        if (norm($parcours[$i]) === $groupe) { $etape = $k; break; }
    }
    if ($etape === null) {
        journal("Refus n°$num : le groupe « {$d['groupeInstructeur']['label']} » ne correspond à aucun vœu, à vérifier à la main");
        return;
    }
    $rang = $rangs[$etape];

    // Destination : vœu suivant (différent). Après le dernier, le dossier reste refusé.
    if (isset($rangs[$etape + 1])) {
        $rang_suivant = $rangs[$etape + 1];
        $suivant = $parcours[$rang_suivant];
        $cible = $infos['groupes'][norm($suivant)] ?? null;
        if (!$cible) {
            journal("Refus n°$num : aucun groupe nommé « $suivant » (vœu " . ($rang_suivant + 1) . "), à vérifier à la main");
            return;
        }
        $explication = "vœu " . ($rang + 1) . " refusé -> vœu " . ($rang_suivant + 1) . " ({$cible['label']})";
    } else {
        $reponse = norm($valeurs[norm($config['champ_diffusion'])] ?? '');
        if (!in_array($reponse, ['oui', 'true'], true)) {
            // Déjà traité (e-mail au lycée envoyé) : rien à redire à chaque passage
            if (refus_deja_signale($num, $date_refus)) return;
            journal("Refus n°$num au dernier vœu, diffusion non souhaitée : reste refusé");
            message_ls($d, $instr, $rang);
            // Le lycée garde l'accès au dossier, mais reçoit quand même l'e-mail (trace homogène)
            email_refus($d, $refuseur, $date_refus, $rang, "dernier vœu du candidat : le dossier reste refusé, "
                . "il reste visible dans vos dossiers traités sur la plateforme.");
            return;
        }
        // Diffusion : le dossier reste refusé (et visible pour ce lycée) ; il est
        // annoncé à tous les instructeurs (recap_diffusion, evenements.php).
        // Déjà mis en diffusion : le dossier reste refusé, il revient à chaque passage
        if (isset(lire_diffusions()['dossiers']["$num|$date_refus"])) return;
        journal("Refus n°$num au dernier vœu : reste refusé, proposé à tous les lycées");
        message_ls($d, $instr, $rang);
        email_refus($d, $refuseur, $date_refus, $rang, "dernier vœu du candidat, qui a demandé la diffusion : "
            . "le dossier reste refusé (il reste visible dans vos dossiers traités sur la plateforme) "
            . "et il est proposé à tous les lycées.");
        mettre_en_diffusion($d, $valeurs, $voeux, $date_refus, $instr);
        return;
    }

    journal("Refus n°$num par " . ($refuseur ?: 'inconnu') . " : $explication");
    try {
        // Si on ne retrouve pas l'auteur du refus, on prend un instructeur du groupe actuel
        if (!$instr) $instr = instructeur_du_groupe($d['groupeInstructeur']['label']);

        // 1. Remise en instruction SANS e-mail (sinon il partirait au nom du lycée qui refuse)
        mutation('dossierRepasserEnInstruction', 'DossierRepasserEnInstructionInput',
            ['dossierId' => $d['id'], 'instructeurId' => $instr, 'disableNotification' => true]);

        // 1 bis. Liste supplémentaire : message du lycée qui refuse, avant le transfert
        message_ls($d, $instr, $rang);

        // 2. Transfert au nouveau groupe
        mutation('dossierChangerGroupeInstructeur', 'DossierChangerGroupeInstructeurInput',
            ['dossierId' => $d['id'], 'groupeInstructeurId' => $cible['id']]);

        // 3. Message au candidat, envoyé par un instructeur du NOUVEAU groupe (le lycée qui refuse
        //    n'a plus accès au dossier) : son expéditeur choisi, sinon son premier instructeur
        $texte  = strtr($config['message_transfert'], ['{voeu}' => $rang_suivant + 1, '{lycee}' => $cible['label']]);
        $instr_cible = expediteur_message($cible['label'], $cible['instructeurs'][0]['id'] ?? $instr);
        mutation('dossierEnvoyerMessage', 'DossierEnvoyerMessageInput',
            ['dossierId' => $d['id'], 'instructeurId' => $instr_cible, 'body' => $texte]);

        // 4. E-mail aux instructeurs du lycée qui refuse (ils n'ont plus accès au dossier)
        $suite = "dossier transmis au vœu n° " . ($rang_suivant + 1) . " : {$cible['label']}. "
               . "Vous n'y avez plus accès sur la plateforme, mais il reste consultable depuis le tableau de bord.";
        $ls = email_refus($d, $refuseur, $date_refus, $rang, $suite);

        // 5. Label « LS » : il concernait le lycée qui refuse. On le remplace par
        //    « En LS ailleurs » pour que le lycée suivant parte d'un dossier sans « LS ».
        if ($ls) {
            try {
                mutation('dossierSupprimerLabel', 'DossierSupprimerLabelInput',
                    ['dossierId' => $d['id'], 'labelId' => $ls]);
            } catch (Exception $e) {
                journal("   Attention (n°$num) : label « {$config['label_ls']} » non retiré, à vérifier : " . $e->getMessage());
            }
            $ailleurs = $infos['labels'][norm($config['label_ls_ailleurs'] ?? '')] ?? null;
            if ($ailleurs) {
                poser_label($d, $ailleurs, $config['label_ls_ailleurs']);
            } else {
                journal("   Attention (n°$num) : label « " . ($config['label_ls_ailleurs'] ?? '') . " » introuvable, non posé");
            }
        }
    } catch (Exception $e) {
        journal("   ERREUR (n°$num) : " . $e->getMessage());
    }
}

// Message au candidat quand le lycée qui refuse a posé le label « LS » : sa candidature est
// en liste supplémentaire dans ce lycée (la plateforme lui a seulement annoncé un refus).
// Envoyé au nom de l'expéditeur choisi par le lycée (expediteur_message), sinon de l'instructeur
// qui a refusé, AVANT le message de transfert ou de diffusion.
// Un échec est signalé sans bloquer la suite (transfert, e-mail au lycée).
const MESSAGE_LS_DEFAUT = "Bonjour,\n\n"
    . "L'établissement de votre vœu n° {voeu} ({lycee}) n'a pas retenu votre candidature dans l'immédiat, "
    . "mais il l'a placée en liste supplémentaire : si une place se libère, il pourra vous contacter "
    . "directement pour vous la proposer.\n"
    . "Sur la plateforme, ce vœu apparaît comme « refusé » : c'est normal.\n\n"
    . "Cordialement.";

function a_label_ls($d) {
    global $config;
    $nom_ls = norm($config['label_ls'] ?? '');
    if ($nom_ls === '') return false;
    foreach ($d['labels'] ?? [] as $l) if (norm($l['name']) === $nom_ls) return true;
    return false;
}

function message_ls($d, $instr, $rang) {
    global $config;
    if (!a_label_ls($d)) return;
    $num = $d['number'];
    $texte = strtr($config['message_ls'] ?? MESSAGE_LS_DEFAUT,
                   ['{voeu}' => $rang + 1, '{lycee}' => $d['groupeInstructeur']['label']]);
    try {
        mutation('dossierEnvoyerMessage', 'DossierEnvoyerMessageInput',
            ['dossierId' => $d['id'], 'instructeurId' => expediteur_message($d['groupeInstructeur']['label'], $instr),
             'body' => $texte]);
        journal("   Message « liste supplémentaire » envoyé au candidat (n°$num, vœu " . ($rang + 1) . ")");
    } catch (Exception $e) {
        journal("   Message « liste supplémentaire » au candidat n°$num non envoyé, à vérifier : " . $e->getMessage());
    }
}

// Vrai si l'e-mail de ce refus a déjà été envoyé au lycée (mémoire de email_refus)
function refus_deja_signale($num, $date_refus) {
    global $config;
    $memoire = dirname($config['journal']) . '/emails_refus_envoyes.txt';
    return is_file($memoire) && in_array("$num|$date_refus", file($memoire, FILE_IGNORE_NEW_LINES), true);
}

// Pose un label, sauf s'il est déjà sur le dossier. Un échec est signalé
// dans le journal (et donc par alerte) sans interrompre le traitement.
function poser_label($d, $id_label, $nom) {
    if (in_array($id_label, array_column($d['labels'] ?? [], 'id'), true)) return;
    try {
        mutation('dossierAjouterLabel', 'DossierAjouterLabelInput',
            ['dossierId' => $d['id'], 'labelId' => $id_label]);
    } catch (Exception $e) {
        journal("   Attention (n°{$d['number']}) : label « $nom » non posé, à vérifier : " . $e->getMessage());
    }
}

// E-mail aux instructeurs du groupe qui a refusé le dossier (mis en file : evenements.php).
// Une seule fois par refus (mémoire : emails_refus_envoyes.txt, à côté du journal).
// Renvoie l'identifiant du label « LS » s'il est posé sur le dossier (sinon null).
function email_refus($d, $refuseur, $date_refus, $rang, $suite) {
    global $config, $domaine;
    $infos = demarche_infos();
    $num   = $d['number'];

    $ls = null;
    $nom_ls = norm($config['label_ls'] ?? '');
    foreach ($d['labels'] ?? [] as $l) if ($nom_ls !== '' && norm($l['name']) === $nom_ls) $ls = $l['id'];

    $groupe = $infos['groupes'][norm($d['groupeInstructeur']['label'])] ?? null;
    $dest   = $groupe ? array_column($groupe['instructeurs'], 'email') : [];
    // + le secrétariat du lycée (adresse inscrite dans le tableau de bord), s'il y en a un
    if ($dest) $dest = avec_secretariat($dest, (int)($d['groupeInstructeur']['number'] ?? 0));

    $avant = $domaine;
    $domaine = 'email';
    try {
        if (!$dest) { journal("   E-mail de refus n°$num : aucun instructeur trouvé dans le groupe, à vérifier"); return $ls; }

        $memoire = dirname($config['journal']) . '/emails_refus_envoyes.txt';
        $cle     = "$num|$date_refus";
        $deja    = is_file($memoire) ? file($memoire, FILE_IGNORE_NEW_LINES) : [];
        if (in_array($cle, $deja, true)) return $ls;

        $candidat = trim(($d['demandeur']['prenom'] ?? '') . ' ' . ($d['demandeur']['nom'] ?? ''));
        $decision = $ls ? 'refusé avec mise en liste supplémentaire (LS)' : 'refusé';
        $titre = ($ls ? "Candidature ATS en LS" : "Candidature ATS refusée") . " : $candidat";
        $texte = "Dossier " . mb_strtoupper($decision, 'UTF-8') . " par votre établissement ({$d['groupeInstructeur']['label']}).\n"
               . bloc_candidat($candidat, $d['usager']['email'] ?? '', $num)
               . "Vœu n° " . ($rang + 1) . "\n"
               . "Décision : $decision le " . date_fr_courte($date_refus) . ($refuseur ? " par $refuseur" : '') . "\n"
               . "Suite : $suite\n";

        journal("   E-mail de refus n°$num" . ($ls ? ' (LS)' : '') . " à " . implode(', ', $dest));
        if (!applique()) return $ls;

        ajouter_evenement(($ls ? 'ls' : 'refuse') . "|$cle", (int)($d['groupeInstructeur']['number'] ?? 0) ?: null,
                          $titre, $texte, $dest);
        file_put_contents($memoire, $cle . "\n", FILE_APPEND);
        return $ls;
    } finally {
        $domaine = $avant;
    }
}

// ============================================================
// 3. Diffusion à tous les lycées
// ============================================================
// Fichier diffusions.json (à côté du journal) : dossiers pas encore annoncés
// aux instructeurs et dossiers déjà annoncés (pour ne pas les reprendre à
// chaque passage, puisqu'ils restent refusés sur la plateforme).
function fichier_diffusions() {
    global $config;
    return dirname($config['journal']) . '/diffusions.json';
}
function lire_diffusions() {
    $vide = ['dernier_recap' => '', 'dossiers' => []];
    $f = fichier_diffusions();
    $data = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
    return is_array($data) ? $data + $vide : $vide;
}
// Fichier temporaire puis renommage : le tableau de bord ne lit jamais un fichier à moitié écrit
function ecrire_diffusions($data) {
    $f = fichier_diffusions();
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json !== false && file_put_contents("$f.tmp", $json, LOCK_EX) !== false) rename("$f.tmp", $f);
}

// Ajoute le dossier au prochain récapitulatif (une seule fois par refus)
// et prévient le candidat.
function mettre_en_diffusion($d, $valeurs, $voeux, $date_refus, $instr) {
    global $config;
    $num  = $d['number'];
    $cle  = "$num|$date_refus";
    $data = lire_diffusions();
    if (isset($data['dossiers'][$cle])) return;

    journal("   Diffusion n°$num : ajouté au prochain récapitulatif");
    if (!applique()) return;

    // Informations reprises dans le récapitulatif (libellés : 'champs_recap')
    $infos = [];
    foreach ($config['champs_recap'] ?? [] as $titre => $libelle) $infos[$titre] = valeur_champ($valeurs, $libelle);
    $refuses = [];
    foreach ($voeux as $v) if ($v !== '') $refuses[norm($v)] = $v;

    $data['dossiers'][$cle] = [
        'numero'    => $num,
        'candidat'  => trim(($d['demandeur']['prenom'] ?? '') . ' ' . ($d['demandeur']['nom'] ?? '')),
        'infos'     => $infos,
        'voeux'     => array_values($refuses),
        'ajoute_le' => date('Y-m-d'),
        'recap'     => null,
    ];
    ecrire_diffusions($data);

    // Message au candidat, au nom de l'expéditeur choisi par le lycée, sinon de l'instructeur qui a refusé
    // (le dossier reste « refusé » sur la plateforme, le message l'explique)
    try {
        mutation('dossierEnvoyerMessage', 'DossierEnvoyerMessageInput',
            ['dossierId' => $d['id'], 'instructeurId' => expediteur_message($d['groupeInstructeur']['label'], $instr),
             'body' => $config['message_diffusion']]);
    } catch (Exception $e) {
        journal("   ERREUR (n°$num) : message de diffusion au candidat non envoyé : " . $e->getMessage());
    }
}

// Dossiers diffusés pas encore annoncés : un événement « proposé à tous les lycées »
// pour tous les instructeurs de la démarche (envoi selon le réglage de chacun).
function recap_diffusion() {
    global $config, $domaine;
    $domaine = 'email';
    $data = lire_diffusions();

    // Après six mois, on ne garde d'un dossier diffusé que son numéro
    // (pour ne pas le diffuser de nouveau), sans les données personnelles
    $limite = date('Y-m-d', strtotime('-6 months'));
    $purge  = false;
    foreach ($data['dossiers'] as $cle => $x) {
        if (!empty($x['recap']) && $x['recap'] < $limite && isset($x['candidat'])) {
            $data['dossiers'][$cle] = ['recap' => $x['recap']];
            $purge = true;
        }
    }
    if ($purge && applique()) ecrire_diffusions($data);

    $a_envoyer = array_filter($data['dossiers'], fn($x) => empty($x['recap']));
    if (!$a_envoyer) return;

    // (mode test 'notifications_test' : l'envoi se limite à 'email_alerte', evenements.php)
    $dest = tous_les_instructeurs();
    if (!$dest) {
        journal("Diffusions non annoncées : aucun instructeur dans le registre, à vérifier");
        return;
    }
    foreach ($a_envoyer as $cle => $x) {
        journal("Diffusion n°{$x['numero']} annoncée à " . count($dest) . " instructeur(s)");
        if (!applique()) continue;
        ajouter_evenement("diffusion|$cle", null, "Candidature ATS proposée à tous les lycées : {$x['candidat']}",
            "Dossier PROPOSÉ À TOUS LES LYCÉES : candidat refusé à tous ses vœux, qui a demandé la diffusion.\n"
            . bloc_candidat($x['candidat'], '', $x['numero'], $x['infos'])
            . "Vœux refusés : " . implode(', ', $x['voeux']) . "\n"
            . "Le dossier n'apparaît pas dans vos listes sur la plateforme : il est dans le tableau de bord. "
            . "Si la candidature vous intéresse, contactez directement le candidat.\n",
            $dest);
        $data['dossiers'][$cle]['recap'] = date('Y-m-d');
    }
    if (applique()) ecrire_diffusions($data);
}

// ============================================================
// Aiguillage
// ============================================================
try {
    if ($etat_recu === 'en_construction') {
        traiter_doublons();

    } elseif ($etat_recu === 'refuse' && $dossier_recu) {
        $d = api('query($n: Int!) { dossier(number: $n) { id number state ' . CHAMPS_DOSSIER . ' } }',
                 ['n' => $dossier_recu])['dossier'];
        transferer($d);

    } else {
        // Tâche planifiée ou test : rattrapage complet
        // Cette ligne n'est écrite dans le journal que si le passage a quelque chose à dire
        $entete = date('Y-m-d H:i:s') . "  Vérification complète (doublons : " . ($appliquer['doublon'] ? 'réel' : 'simulation')
                . ", transferts : " . ($appliquer['transfert'] ? 'réel' : 'simulation') . ")\n";
        if ($detail) echo $entete;
        traiter_doublons();
        // Registre AVANT les transferts (il doit voir le label « LS » avant son remplacement).
        // Une panne du registre ne doit pas bloquer les transferts.
        try {
            maj_registre($relecture);
        } catch (Throwable $e) {
            journal("ERREUR registre des dossiers (dossiers.json) : " . $e->getMessage());
        }
        try {
            detecter_acceptations();
        } catch (Throwable $e) {
            journal("ERREUR acceptations (evenements.json) : " . $e->getMessage());
        }
        foreach (tous_les_dossiers(CHAMPS_DOSSIER, 'refuse') as $d) transferer($d);
        recap_diffusion();
        try {
            annoncer_concertations();
        } catch (Throwable $e) {
            journal("ERREUR concertations (concertations.json) : " . $e->getMessage());
        }
        envoyer_evenements();
    }
} catch (Throwable $e) {   // Throwable : aussi les erreurs PHP, pas seulement les exceptions
    journal("ERREUR" . ($dossier_recu ? " (dossier n°$dossier_recu)" : '') . " : " . $e->getMessage());
}

envoyer_alertes();
purger_journal();

// Sur la page, une ligne de fin : sans autre ligne au-dessus, il n'y avait rien à faire
if ($affichage) echo "\nTerminé.\n";

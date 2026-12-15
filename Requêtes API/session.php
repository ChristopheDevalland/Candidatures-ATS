<?php
// ============================================================
// Connexion des instructeurs : partagée par tableau.php et pieces.php
// (à placer à côté d'eux, avec registre.php).
//
// La session est ouverte par tableau.php (lien de connexion reçu par e-mail) ;
// son cookie vaut pour tout le dossier CandidaturesATS/, donc aussi pour pieces.php.
// Un instructeur ne peut ouvrir que (le secrétariat d'un lycée : seulement les premiers) :
//   - les dossiers qu'un de ses groupes a eus en instruction ou a décidés,
//     ou qui sont actuellement dans un de ses groupes (même en construction) ;
//   - les dossiers diffusés à tous les lycées (encore refusés).
// Fichiers à côté du journal (hors du site) : sessions.json, connexions.json,
// preferences.json, secretariat.json ; dossiers.json (registre) et diffusions.json sont lus.
// ============================================================

// Heure française pour toutes les dates (journal, e-mails, tableau, heures de récapitulatif),
// même si le serveur est réglé en UTC. session.php est chargé par webhook.php, tableau.php et pieces.php.
date_default_timezone_set('Europe/Paris');

const COOKIE = 'ats_tableau';
const DUREES = [0 => 'jusqu’à la fermeture du navigateur', 1 => '1 jour', 7 => '7 jours', 30 => '30 jours'];
const DUREE_DEFAUT = 7;
const FREQUENCES = [
    'evenement'    => 'un e-mail à chaque événement',
    'quotidien'    => 'un récapitulatif par jour',
    'hebdomadaire' => 'un récapitulatif par semaine',
    'mensuel'      => 'un récapitulatif par mois',
    'jamais'       => 'jamais',
];
const FREQUENCE_DEFAUT = 'jamais';
const JOURS = [1 => 'lundi', 2 => 'mardi', 3 => 'mercredi', 4 => 'jeudi', 5 => 'vendredi', 6 => 'samedi', 7 => 'dimanche'];

function norm_email($e) { return mb_strtolower(trim((string)$e), 'UTF-8'); }

function url_tableau() {
    global $config;
    if (!empty($config['url_tableau'])) return $config['url_tableau'];
    return preg_replace('~/[^/]*$~', '/tableau.php', $config['url_pieces'] ?? '');
}
function url_pieces() {
    global $config;
    if (!empty($config['url_pieces'])) return $config['url_pieces'];
    return preg_replace('~/[^/]*$~', '/pieces.php', url_tableau());
}
function lien_pieces($num) { return url_pieces() . '?d=' . (int)$num; }

function fichier_donnees($nom) {
    global $config;
    return dirname($config['journal']) . '/' . $nom;
}
// Lecture sous verrou partagé : attend la fin d'un json_modifier() en cours (qui vide puis réécrit le
// fichier), sinon une page affichée à cet instant lirait un fichier vide ou à moitié écrit.
function json_lire($nom) {
    $f = fichier_donnees($nom);
    $fp = is_file($f) ? @fopen($f, 'r') : false;
    if (!$fp) return [];
    flock($fp, LOCK_SH);
    $d = json_decode((string)stream_get_contents($fp), true);
    flock($fp, LOCK_UN);
    fclose($fp);
    return is_array($d) ? $d : [];
}
// Lecture-modification-écriture sous verrou (deux visites simultanées ne s'écrasent pas)
function json_modifier($nom, callable $modif) {
    $fp = fopen(fichier_donnees($nom), 'c+');
    if (!$fp) throw new Exception("fichier $nom inaccessible");
    flock($fp, LOCK_EX);
    $d = json_decode((string)stream_get_contents($fp), true);
    $d = is_array($d) ? $d : [];
    $resultat = $modif($d);
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return $resultat;
}

// ---------- Secrétariat : une adresse par lycée, inscrite par un instructeur dans le tableau de bord ----------
// secretariat.json (à côté du journal) : { "numéro du groupe": {email, par, le} }.
// Inconnue de la plateforme : elle ne sert qu'au tableau de bord, à pieces.php et aux e-mails
// d'acceptation, de refus et de LS. Le secrétariat voit les dossiers de son lycée, sans
// concertation, sans annotation, sans dossiers diffusés et sans le formulaire de la plateforme.
function secretariat() { return json_lire('secretariat.json'); }
function adresse_secretariat($g) { return norm_email(secretariat()[(int)$g]['email'] ?? ''); }

// ---------- Expéditeur des messages au candidat envoyés par le script ----------
// expediteurs.json (à côté du journal) : { "numéro du groupe": {email, par, le} }, choisi par un instructeur
// du groupe dans le tableau de bord (onglet Instructeurs). Absent = automatique : l'auteur de l'action
// (refus), sinon le premier instructeur du groupe. Sert à ne pas afficher de nom au candidat : le lycée
// choisit une adresse de service (ats-ville@…) inscrite comme instructeur sur la plateforme.
function expediteur_choisi($g) { return norm_email(json_lire('expediteurs.json')[(int)$g]['email'] ?? ''); }

// Destinataires d'un e-mail de lycée + son secrétariat (acceptation, refus, LS)
function avec_secretariat($dest, $g) {
    $s = $g ? adresse_secretariat($g) : '';
    if ($s !== '' && !in_array($s, array_map('norm_email', $dest), true)) $dest[] = $s;
    return $dest;
}

// Connexions au tableau de bord (acces.json : {email: {premiere, derniere}}, dates ISO), pour le suivi
// des lycées de l'onglet Admin. Notée à la connexion, puis à l'affichage du tableau au plus une fois par heure.
function noter_acces($email, $force = false) {
    $email = norm_email($email);
    $a = json_lire('acces.json')[$email] ?? null;
    if (!$force && $a && time() - strtotime($a['derniere']) < 3600) return;
    json_modifier('acces.json', function (&$d) use ($email) {
        $d[$email] = ['premiere' => $d[$email]['premiere'] ?? date('c'), 'derniere' => date('c')];
    });
}

// Administrateur du tableau de bord ('tableau_admins' dans config.php) : voit tous les groupes et l'onglet Admin
function est_admin($email) {
    global $config;
    return in_array(norm_email($email), array_map('norm_email', $config['tableau_admins'] ?? []), true);
}

// Rôle d'une adresse dans chaque groupe : [numéro => 'instructeur' | 'secretariat'].
// Instructeur l'emporte (une adresse inscrite au secrétariat d'un lycée dont elle est instructeur).
function roles_de($email, $registre) {
    global $config;
    $email = norm_email($email);
    $admin = est_admin($email);
    $res = [];
    foreach ($registre['groupes'] as $num => $g) {
        if ($admin || in_array($email, array_map('norm_email', $g['instructeurs']), true)) {
            $res[(int)$num] = 'instructeur';
        }
    }
    foreach (secretariat() as $num => $s) {
        if (isset($registre['groupes'][$num]) && !isset($res[(int)$num]) && norm_email($s['email'] ?? '') === $email) {
            $res[(int)$num] = 'secretariat';
        }
    }
    return $res;
}

// Groupes visibles par une adresse (instructeur ou secrétariat) : [numéro => libellé]
function groupes_de($email, $registre) {
    $res = [];
    foreach (roles_de($email, $registre) as $num => $r) $res[$num] = $registre['groupes'][$num]['label'];
    asort($res);
    return $res;
}

// Session en cours d'après le cookie : ['email', 'expire', 'debut'] ou null.
// Valable si elle existe, n'a pas expiré, et si l'adresse est toujours instructeur ou secrétariat.
function session_courante($registre) {
    $sid = (string)($_COOKIE[COOKIE] ?? '');
    if (!preg_match('/^[a-f0-9]{64}$/', $sid)) return null;
    $s = json_lire('sessions.json')[hash('sha256', $sid)] ?? null;
    return ($s && $s['expire'] > time() && groupes_de($s['email'], $registre)) ? $s : null;
}

// Dossier diffusé à tous les lycées et encore refusé ?
function dossier_diffuse($num, $registre) {
    $d = $registre['dossiers'][$num] ?? null;
    if (!$d || $d['etat'] !== 'refuse') return false;
    if (!empty($d['diffusion'])) return true;
    // Diffusé pendant le passage en cours (le registre le notera au passage suivant)
    foreach (array_keys(json_lire('diffusions.json')['dossiers'] ?? []) as $cle) {
        if ((int)explode('|', $cle)[0] === (int)$num) return true;
    }
    return false;
}

// Passage d'un dossier qu'un groupe voit dans son tableau de bord : instruit (ou décidé)
// par ce groupe, ou dossier actuellement chez lui (y compris en construction)
function passage_visible($p) {
    // Groupe hors des vœux quitté sans décision (réaffectation par erreur) : pas montré à ce lycée
    if (empty($p['actuel']) && ($p['statut'] ?? '') === 'reaffecte' && ($p['rang'] ?? null) === null) return false;
    return !empty($p['instruit']) || !empty($p['actuel']);
}

// Droit d'une adresse sur un dossier : 'instructeur', 'secretariat' (dossier de son lycée,
// sans le formulaire de la plateforme) ou false. Les dossiers diffusés : instructeurs seulement.
function acces_dossier($email, $num, $registre) {
    $d = $registre['dossiers'][$num] ?? null;
    if (!$d) return false;
    $roles = roles_de($email, $registre);
    $acces = false;
    foreach ($d['passages'] as $p) {
        $r = $roles[(int)$p['groupe']] ?? null;
        if (!$r || !passage_visible($p)) continue;
        if ($r === 'instructeur') return 'instructeur';
        $acces = 'secretariat';
    }
    if (in_array('instructeur', $roles, true) && dossier_diffuse($num, $registre)) return 'instructeur';
    return $acces;
}

// Cookie de session : seulement pour le dossier de ces pages, en HTTPS, illisible par les scripts
function poser_cookie($valeur, $expire) {
    setcookie(COOKIE, $valeur, [
        'expires'  => $expire,
        'path'     => preg_replace('~[^/]*$~', '', parse_url(url_tableau(), PHP_URL_PATH) ?: '/'),
        'secure'   => true,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

// Réglages d'un instructeur (preferences.json, modifiés dans le tableau de bord)
function preferences($email) {
    $p = json_lire('preferences.json')[norm_email($email)] ?? [];
    return [
        'duree'     => array_key_exists((int)($p['duree'] ?? -1), DUREES) ? (int)$p['duree'] : DUREE_DEFAUT,
        // Sans réglage enregistré : « jamais » (chacun active lui-même ses e-mails dans le tableau de bord)
        'frequence' => isset(FREQUENCES[$p['frequence'] ?? '']) ? $p['frequence'] : FREQUENCE_DEFAUT,
        'frequence_le' => substr((string)($p['frequence_le'] ?? ''), 0, 10),   // AAAA-MM-JJ du dernier changement
        // Accepte d'être contacté par des collègues d'autres lycées (onglet Instructeurs) : non par défaut
        'contact'   => !empty($p['contact']),
    ];
}

// Jour du récapitulatif hebdomadaire (1 = lundi ... 7 = dimanche)
function jour_hebdomadaire() {
    global $config;
    $j = (int)($config['jour_recap_hebdomadaire'] ?? 1);
    return isset(JOURS[$j]) ? $j : 1;
}

// Heure des récapitulatifs (HH:MM)
function heure_quotidien() {
    global $config;
    $h = trim((string)($config['heure_recap_quotidien'] ?? $config['heure_recap_diffusion'] ?? '18:00'));
    return preg_match('/^\d\d:\d\d$/', $h) ? $h : '18:00';
}

// ---------- Concertation : conversation d'un lycée sur un dossier ----------
// concertations.json (à côté du journal, hors du site) :
//   { "n°|groupe": { "messages": [{par, le, texte}, …], "annonce": nombre de messages déjà annoncés par e-mail } }
// Une conversation par dossier ET par lycée : le lycée suivant ne voit pas celle du précédent.
// lus.json : { email: { "n°|groupe": nombre de messages vus } } (pastilles « nouveaux » du tableau de bord).
const CONCERTATION_MAX = 4000;   // caractères par message

function cle_concertation($num, $groupe) { return (int)$num . '|' . (int)$groupe; }

// « prenom.nom@… » -> « Prénom Nom » (la plateforme ne donne que l'adresse des instructeurs)
function nom_instructeur($email) {
    $local = preg_replace('/\d+$/', '', explode('@', (string)$email)[0]);
    $mots = preg_split('/[._]+/', $local, -1, PREG_SPLIT_NO_EMPTY);
    if (count($mots) < 2) return (string)$email;
    return implode(' ', array_map(fn($m) => implode('-', array_map(
        fn($x) => mb_convert_case($x, MB_CASE_TITLE, 'UTF-8'), explode('-', $m))), $mots));
}

// Avis pressenti (tableau de bord) : provisoire, propre au lycée, jamais envoyé au candidat ni
// visible des autres lycées. Rangé dans la concertation du dossier comme une ligne de trace
// {par, le, texte: '', pressenti: 'admis'|'ls'|'refuse'|'' (retiré), avant} : la dernière trace
// donne l'avis actuel. Les traces ne comptent ni comme messages non lus ni dans les e-mails.
const PRESSENTIS = ['admis' => 'Admis', 'ls' => 'LS', 'refuse' => 'Refusé'];
function est_trace($m) { return is_array($m) && array_key_exists('pressenti', $m); }
function messages_reels($messages) { return array_values(array_filter($messages, fn($m) => !est_trace($m))); }
function pressenti_actuel($messages) {
    for ($i = count($messages) - 1; $i >= 0; $i--) if (est_trace($messages[$i])) return (string)$messages[$i]['pressenti'];
    return '';
}
// « Anne Martin a noté : pressenti LS (avant : Admis) » (sans la date)
function texte_trace($m, $qui = null) {
    $v = (string)$m['pressenti'];
    $avant = (string)($m['avant'] ?? '');
    return ($qui ?? nom_instructeur($m['par'])) . ($qui === 'Vous' ? ' avez' : ' a') . ' noté : '
         . ($v === '' ? 'avis pressenti retiré' : 'pressenti ' . (PRESSENTIS[$v] ?? $v))
         . ($avant !== '' && $v !== '' ? ' (avant : ' . (PRESSENTIS[$avant] ?? $avant) . ')' : ($v === '' && $avant !== '' ? ' (c’était : ' . (PRESSENTIS[$avant] ?? $avant) . ')' : ''));
}

// Messages pas encore vus par $email (ses propres messages et les traces d'avis pressenti ne comptent pas)
function messages_non_lus($messages, $vus, $email) {
    $n = 0;
    foreach (array_slice($messages, (int)$vus) as $m) if (!est_trace($m) && norm_email($m['par']) !== norm_email($email)) $n++;
    return $n;
}

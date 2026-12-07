<?php
// ============================================================
// Onglet « Admin » du tableau de bord (adresses de 'tableau_admins' dans config.php).
// Chargé par tableau.php seulement pour un administrateur. À placer à côté de tableau.php.
//
//   admin_etat()           état du système : dernier passage du cron, SMTP, file d'e-mails,
//                          interrupteurs de config.php (lecture seule)
//   admin_journal()        dernières lignes du journal et dernières anomalies
//   admin_email_test()     e-mail de test à l'administrateur connecté, par le même chemin que les
//                          notifications (remplace test_email.php)
//   admin_passage()        lance tout de suite un passage complet de webhook.php
//   admin_suivi_lycees()   par lycée : instructeurs connectés, e-mails activés, secrétariat,
//                          dossiers par statut, dernière sauvegarde ZIP
//   admin_sauvegarde_site() ZIP des scripts et des données (config.php avec le jeton d'API
//                          et le mot de passe SMTP masqués)
// Rien n'est modifié : config.php se change par FTP.
// ============================================================

const ADMIN_CRON_RETARD   = 15 * 60;   // au-delà : le cron ne passe plus (il passe toutes les 5 min)
const ADMIN_LIGNES        = 200;       // lignes du journal affichées
const ADMIN_ANOMALIES     = 100;       // anomalies affichées
const ADMIN_MOTIF_ANOMALIE = '/ERREUR|ÉCHEC|à vérifier|introuvable/u';   // mêmes mots que les alertes
// Valeurs masquées dans la copie de config.php (conservées ailleurs par l'administrateur)
const ADMIN_SECRETS = ['api_token', 'smtp_mot_de_passe'];

// Durée lisible : « 3 min », « 2 h 05 », « 4 j »
function admin_duree($s) {
    $s = max(0, (int)$s);
    if ($s < 3600) return max(1, intdiv($s, 60)) . ' min';
    if ($s < 86400) return intdiv($s, 3600) . ' h ' . sprintf('%02d', intdiv($s % 3600, 60));
    return intdiv($s, 86400) . ' j';
}

// État du système. Chaque élément : ['niveau' => vert|orange|rouge|gris, 'titre', 'texte'].
// Renvoie [elements, niveau le plus grave].
function admin_etat($registre) {
    global $config;
    $el = [];

    // Dernier passage du cron = dernière mise à jour du registre (faite à chaque passage)
    $maj = $registre['maj'] ? strtotime($registre['maj']) : 0;
    if (!$maj) {
        $el[] = ['rouge', 'Passages du cron', 'Aucun passage enregistré.'];
    } else {
        $age = time() - $maj;
        $el[] = [$age > ADMIN_CRON_RETARD ? 'rouge' : 'vert', 'Passages du cron',
            'Dernier passage le ' . date('d/m/Y à H:i', $maj) . ' (il y a ' . admin_duree($age) . ')'
            . ($age > ADMIN_CRON_RETARD ? ' : le cron ne passe plus (vérifier cron-job.org et le journal).' : '.')
            . ($registre['complet'] ? ' Dernière relecture complète : ' . date('d/m/Y', strtotime($registre['complet'])) . '.' : '')];
    }

    // Envoi des e-mails
    $ev = json_lire('evenements.json');
    $voie = admin_voie_courriel();
    $depuis = (int)($ev['smtp_echec_depuis'] ?? 0);
    $dernier = (int)($ev['smtp_echec_le'] ?? 0);
    if ($depuis && time() - $dernier <= 1800) {
        $el[] = ['rouge', 'Envoi des e-mails', "$voie : en échec depuis le " . date('d/m/Y à H:i', $depuis)
            . ' (dernier essai le ' . date('d/m/Y à H:i', $dernier) . '). Les e-mails attendent dans la file et repartiront seuls.'];
    } else {
        $el[] = ['vert', 'Envoi des e-mails', "$voie : pas de panne en cours."
            . ($depuis ? ' Dernier échec le ' . date('d/m/Y à H:i', $dernier) . '.' : '')];
    }

    // File d'attente des notifications (récapitulatifs quotidiens, hebdomadaires… en attente : normal)
    $attente = array_filter($ev['attente'] ?? []);
    $ids = [];
    foreach ($attente as $l) foreach ($l as $id) $ids[$id] = true;
    $el[] = ['gris', 'File des e-mails', $attente
        ? count($ids) . ' événement' . (count($ids) > 1 ? 's' : '') . ' en attente pour ' . count($attente) . ' destinataire'
          . (count($attente) > 1 ? 's' : '') . ' (récapitulatifs à venir, selon leur fréquence).'
        : 'Vide.'];

    // Interrupteurs de config.php
    $test = (bool)($config['notifications_test'] ?? $config['recap_test'] ?? false);
    $oui = fn($k, $repli = null) => (bool)($config[$k] ?? ($repli !== null ? ($config[$repli] ?? false) : false));
    $inter = [
        'appliquer_doublon'             => $oui('appliquer_doublon', 'appliquer'),
        'appliquer_transfert'           => $oui('appliquer_transfert', 'appliquer'),
        'appliquer_email_notifications' => $oui('appliquer_email_notifications'),
        'appliquer_annotation'          => $oui('appliquer_annotation'),
    ];
    $texte = [];
    foreach ($inter as $k => $v) $texte[] = "$k : " . ($v ? 'oui' : 'non (simulation)');
    $el[] = ['gris', 'Interrupteurs de config.php', implode(' · ', $texte) . '.'];
    $el[] = [$test ? 'orange' : 'vert', 'Mode test des notifications', $test
        ? 'notifications_test = true : les e-mails aux instructeurs partent seulement à ' . ($config['email_alerte'] ?? '?')
          . '. À remettre à false dans config.php pour la campagne.'
        : 'notifications_test = false : les e-mails partent aux instructeurs.'];

    $rang = ['gris' => 0, 'vert' => 0, 'orange' => 1, 'rouge' => 2];
    $pire = 'vert';
    foreach ($el as [$n]) if ($rang[$n] > $rang[$pire]) $pire = $n;
    return [$el, $pire];
}

// Ligne du journal à signaler ; un envoi réussi (« E-mail envoyé », courriel.php) n'en est jamais une,
// même si son objet contient « à vérifier ».
function admin_anomalie($l) {
    return preg_match(ADMIN_MOTIF_ANOMALIE, $l) && substr($l, 21, strlen(COURRIEL_JOURNAL)) !== COURRIEL_JOURNAL;
}

// Lignes du journal : [dernières lignes, dernières anomalies], les plus récentes en premier.
// Seuls les 4 derniers Mo sont lus (le journal est purgé au-delà de six mois).
function admin_journal() {
    global $config;
    $f = $config['journal'];
    if (!is_file($f)) return [[], []];
    $taille = filesize($f);
    $h = fopen($f, 'r');
    $lire = min($taille, 4 << 20);
    fseek($h, $taille - $lire);
    $texte = (string)fread($h, $lire);
    fclose($h);
    $lignes = explode("\n", rtrim($texte, "\n"));
    if ($lire < $taille) array_shift($lignes);   // première ligne coupée
    $lignes = array_values(array_filter($lignes, fn($l) => trim($l) !== ''));
    $anomalies = array_values(array_filter($lignes, 'admin_anomalie'));
    return [array_reverse(array_slice($lignes, -ADMIN_LIGNES)), array_reverse(array_slice($anomalies, -ADMIN_ANOMALIES))];
}

// Copie de config.php sans le jeton d'API ni le mot de passe SMTP. null si le masquage
// n'a pas pu être vérifié (la valeur se retrouverait encore dans le texte).
function admin_config_masquee($source) {
    global $config;
    foreach (ADMIN_SECRETS as $cle) {
        $source = preg_replace_callback(
            '/([\'"]' . preg_quote($cle, '/') . '[\'"]\s*=>\s*)([\'"])((?:\\\\.|(?!\2).)*)\2/s',
            fn($m) => $m[1] . "'*** masqué : à recopier depuis votre copie personnelle ***'", $source);
    }
    foreach (ADMIN_SECRETS as $cle) {
        $v = (string)($config[$cle] ?? '');
        if (strlen($v) >= 4 && strpos($source, $v) !== false) return null;
    }
    return $source;
}

// Fichiers d'un répertoire (sans sous-répertoire) dont le nom correspond au motif
function admin_fichiers($rep, $motif) {
    $res = [];
    foreach (scandir($rep) ?: [] as $n) {
        if ($n[0] === '.' && $n !== '.htaccess') continue;
        if (is_file("$rep/$n") && preg_match($motif, $n)) $res[] = $n;
    }
    sort($res);
    return $res;
}

// Envoie le ZIP du site. Les en-têtes HTTP sont envoyés ici.
//   LISEZMOI.txt
//   scripts/   tous les fichiers du répertoire des scripts (CandidaturesATS)
//   donnees/   config.php (masqué), journal, fichiers .json et .txt du répertoire des données
function admin_sauvegarde_site() {
    global $config;
    require_once __DIR__ . '/sauvegarde.php';   // ZipFlux, nom_sur
    @set_time_limit(0);
    @ini_set('zlib.output_compression', '0');
    while (ob_get_level()) ob_end_clean();

    $rep_scripts = __DIR__;
    $rep_donnees = dirname($config['journal']);
    $rep_config  = dirname(__DIR__, 2);
    $nom_zip = 'Site candidatures ATS - ' . date('Y-m-d H\hi') . '.zip';
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^\x20-\x7e]|"/', '_', $nom_zip)
         . '"; filename*=UTF-8\'\'' . rawurlencode($nom_zip));
    header('X-Accel-Buffering: no');

    $zip = new ZipFlux();
    $erreurs = [];
    $n = 0;
    $ajouter = function ($chemin_zip, $fichier) use ($zip, &$erreurs, &$n) {
        $c = @file_get_contents($fichier);
        if ($c === false) { $erreurs[] = "$chemin_zip : illisible."; return; }
        $zip->ajouter_texte($chemin_zip, $c);
        $n++;
    };

    foreach (admin_fichiers($rep_scripts, '/./') as $f) $ajouter("scripts/$f", "$rep_scripts/$f");

    $config_src = @file_get_contents("$rep_config/config.php");
    $masquee = $config_src === false ? null : admin_config_masquee($config_src);
    if ($masquee === null) $erreurs[] = 'donnees/config.php : non inclus (lecture ou masquage des secrets impossible).';
    else { $zip->ajouter_texte('donnees/config.php', $masquee); $n++; }

    $journal = basename($config['journal']);
    foreach (admin_fichiers($rep_donnees, '/(\.json|\.txt)$/') as $f) $ajouter("donnees/$f", "$rep_donnees/$f");
    if (is_file($config['journal'])) $ajouter("donnees/$journal", $config['journal']);

    $lisezmoi = "Sauvegarde du site des candidatures en CPGE ATS\n"
        . 'Faite le ' . date('d/m/Y à H:i') . " depuis le tableau de bord (onglet Admin).\n\n"
        . "scripts/  -> à remettre dans $rep_scripts\n"
        . "donnees/  -> à remettre dans $rep_donnees\n"
        . ($rep_config !== $rep_donnees ? "             (config.php : dans $rep_config)\n" : '')
        . "\nDans donnees/config.php, le jeton d'API (api_token) et le mot de passe SMTP (smtp_mot_de_passe)\n"
        . "sont masqués : recopiez-les depuis votre copie personnelle avant de remettre le fichier en place.\n\n"
        . "Les fichiers .json contiennent des données personnelles des candidats (noms, e-mails, décisions,\n"
        . "concertations) : conservez cette sauvegarde en lieu sûr.\n"
        . ($erreurs ? "\nNon sauvegardé :\n" . implode("\n", $erreurs) . "\n" : '');
    $zip->ajouter_texte('LISEZMOI.txt', "\xEF\xBB\xBF" . str_replace("\n", "\r\n", $lisezmoi));
    $zip->terminer();
    return ['fichiers' => $n, 'taille' => $zip->taille(), 'erreurs' => $erreurs];
}

// Suivi des lycées, dans l'ordre alphabétique. Par lycée : instructeurs (sans les administrateurs, qui sont
// dans tous les groupes) avec dernière connexion et fréquence d'e-mails, nombre de connectés et d'e-mails
// activés, secrétariat, dossiers visibles par statut, dernière sauvegarde ZIP et dossiers non sauvegardés.
// Connexions : acces.json (notées depuis le 05/12/2026), complétées par les sessions encore ouvertes.
function admin_suivi_lycees($registre) {
    $acces = json_lire('acces.json');
    foreach (json_lire('sessions.json') as $s) {
        $e = norm_email($s['email'] ?? '');
        $t = date('c', (int)($s['debut'] ?? 0));
        if ($e !== '' && (empty($acces[$e]['derniere']) || $acces[$e]['derniere'] < $t)) $acces[$e] = ['derniere' => $t];
    }
    $secretariats = secretariat();
    $sauvegardes = json_lire('sauvegardes.json');

    // Dossiers visibles par groupe (dernier passage visible, comme le tableau du lycée)
    $par_groupe = [];
    foreach ($registre['dossiers'] as $d) {
        $vus = [];
        foreach ($d['passages'] as $p) if (passage_visible($p)) $vus[(int)$p['groupe']] = $p;
        foreach ($vus as $g => $p) $par_groupe[$g][] = ['d' => $d, 'p' => $p];
    }

    $res = [];
    foreach ($registre['groupes'] as $g => $groupe) {
        $g = (int)$g;
        $instr = [];
        foreach ($groupe['instructeurs'] as $e) {
            $e = norm_email($e);
            if (est_admin($e)) continue;
            $instr[] = ['email' => $e, 'derniere' => $acces[$e]['derniere'] ?? null, 'frequence' => preferences($e)['frequence']];
        }
        usort($instr, fn($a, $b) => strcmp($a['email'], $b['email']));
        $sec = $secretariats[$g] ?? null;
        $lignes = $par_groupe[$g] ?? [];
        $sauve = $sauvegardes[$g]['derniere'] ?? null;
        $deja = array_flip($sauve['contenu'] ?? []);
        $non_sauves = 0;
        foreach ($lignes as $l) {
            if (isset(STATUTS_SAUVEGARDE[$l['p']['statut']]) && !isset($deja[cle_sauvegarde($l)])) $non_sauves++;
        }
        $res[] = [
            'g' => $g, 'label' => $groupe['label'], 'instructeurs' => $instr,
            'connectes' => count(array_filter($instr, fn($i) => $i['derniere'])),
            'emails'    => count(array_filter($instr, fn($i) => $i['frequence'] !== 'jamais')),
            'secretariat' => $sec ? ['email' => $sec['email'], 'derniere' => $acces[norm_email($sec['email'])]['derniere'] ?? null] : null,
            'statuts' => array_count_values(array_map(fn($l) => $l['p']['statut'], $lignes)),
            'sauvegarde' => $sauve, 'non_sauves' => $non_sauves,
        ];
    }
    $cle = fn($t) => strtr(mb_strtolower($t, 'UTF-8'), ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'à' => 'a', 'â' => 'a', 'î' => 'i', 'ô' => 'o', 'û' => 'u', 'ç' => 'c']);
    usort($res, fn($a, $b) => strcmp($cle($a['label']), $cle($b['label'])));
    return $res;
}

// Voie d'envoi des e-mails, pour l'affichage : « SMTP smtp.exemple.fr » ou « mail() d'OVH »
function admin_voie_courriel() {
    global $config;
    return trim($config['smtp_hote'] ?? '') !== '' ? 'SMTP ' . trim($config['smtp_hote']) : 'mail() d’OVH';
}

// E-mail de test à l'administrateur connecté, composé et envoyé comme une notification : même
// expéditeur, destinataire en Cci, lien du tableau de bord, pas d'envoi de secours par mail().
// Résultat noté au journal (ERREUR en cas d'échec). Renvoie true si le serveur d'envoi l'a accepté.
function admin_email_test($email) {
    global $config;
    $voie = admin_voie_courriel();
    $sujet = 'Candidature ATS : e-mail de test du tableau de bord – ' . date('d/m/Y H:i:s');
    $corps = "Bonjour,\n\n"
           . "Cet e-mail de test a été demandé depuis l'onglet Admin du tableau de bord. Il est composé et envoyé "
           . "comme les notifications aux instructeurs : si vous le lisez, elles partent correctement.\n\n"
           . "Voie d'envoi : $voie\n"
           . 'Expéditeur : ' . (trim($config['email_expediteur'] ?? '') ?: '(par défaut de l\'hébergement)') . "\n"
           . "Destinataire : $email (en copie cachée, comme les notifications)\n"
           . "Accents : é è à ç ô « » – €\n\n"
           . "Tableau de bord de votre lycée (dossiers, décisions, formulaires et pièces jointes) :\n" . url_tableau() . "\n\n"
           . "Message automatique – candidatures en CPGE ATS\n";
    $ok = envoyer_courriel([], $sujet, $corps, [$email]);
    file_put_contents($config['journal'], date('Y-m-d H:i:s') . '  ' . ($ok
        ? "Tableau de bord : e-mail de test envoyé à $email par $voie"
        : "ERREUR tableau de bord : e-mail de test non envoyé à $email par $voie : " . $GLOBALS['erreur_courriel']) . "\n", FILE_APPEND);
    return $ok;
}

// Lance un passage de webhook.php sans attendre le cron : appel de webhook.php?cle=… par le serveur
// lui-même (la clé ne passe jamais par le navigateur), en attendant la fin (« Terminé. »).
// webhook.php prend un verrou : si le cron est en train de passer, ce passage commence après lui.
// Renvoie ['ok' => bool, 'duree' => secondes, 'erreur' => texte]. Noté au journal.
const ADMIN_PASSAGE_DELAI = 290;
// $relecture : relecture complète du registre (retire les dossiers qui n'existent plus sur la plateforme).
function admin_passage($email, $relecture = false) {
    global $config;
    @set_time_limit(ADMIN_PASSAGE_DELAI + 30);
    $url = preg_replace('~/[^/]*$~', '/webhook.php', url_tableau()) . '?cle=' . rawurlencode($config['cle_secrete'])
         . ($relecture ? '&relecture=1' : '');
    $debut = microtime(true);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT        => ADMIN_PASSAGE_DELAI,
    ]);
    $reponse = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    $duree = (int)round(microtime(true) - $debut);
    $ok = $reponse !== false && $code === 200 && strpos($reponse, 'Terminé.') !== false;
    $erreur = $ok ? '' : ($reponse === false ? "pas de réponse ($err)"
                         : ($code !== 200 ? "réponse HTTP $code" : 'passage interrompu avant la fin (voir les lignes précédentes du journal)'));
    $quoi = $relecture ? 'passage avec relecture complète' : 'passage';
    file_put_contents($config['journal'], date('Y-m-d H:i:s') . '  ' . ($ok
        ? "Tableau de bord : $quoi lancé à la main par $email, terminé en $duree s"
        : "ERREUR tableau de bord : $quoi lancé à la main par $email non terminé après $duree s : $erreur") . "\n", FILE_APPEND);
    return ['ok' => $ok, 'duree' => $duree, 'erreur' => $erreur];
}

<?php
// ============================================================
// Envoi des e-mails de webhook.php et test_email.php (à placer à côté d'eux).
//
// Si 'smtp_hote' est renseigné dans config.php, l'e-mail part par ce serveur SMTP
// avec identification (ex. smtp.ac-normandie.fr et la boîte ats-rouen) : il est alors
// authentifié par le domaine de l'académie, ce qui devrait satisfaire les antispams académiques.
// Sinon : fonction mail() de l'hébergement OVH.
//
// envoyer_courriel($a, $sujet, $corps, $cci, $secours, $repondre) renvoie true ou false ; en cas d'échec,
// $GLOBALS['erreur_courriel'] contient la raison (jamais le mot de passe).
// $repondre : adresses de l'en-tête Reply-To (les réponses y vont au lieu de l'expéditeur).
// Chaque e-mail accepté par le serveur d'envoi est noté au journal (date, voie, objet, destinataires,
// sans le texte) : l'envoi par SMTP ne laisse aucune copie dans les « Envoyés » de la boîte.
// ============================================================

function courriel_entete_texte($texte) {
    // Encodage des en-têtes non ASCII (sujet, nom affiché)
    return preg_match('/[^\x20-\x7e]/', $texte) ? '=?UTF-8?B?' . base64_encode($texte) . '?=' : $texte;
}

function courriel_expediteur() {
    global $config;
    return trim($config['email_expediteur'] ?? '');
}

function courriel_from($adr = null) {
    global $config;
    if ($adr === null) $adr = courriel_expediteur();
    if ($adr === '') return '';
    $nom = trim($config['nom_expediteur'] ?? '');
    return $nom !== '' ? courriel_entete_texte($nom) . " <$adr>" : $adr;
}

// $secours = true : si l'envoi SMTP échoue, nouvel essai par mail() (e-mails d'alerte).
function envoyer_courriel($a, $sujet, $corps, $cci = [], $secours = false, $repondre = []) {
    global $config;
    $GLOBALS['erreur_courriel'] = '';
    $a   = array_values(array_filter(array_map('trim', (array)$a)));
    $cci = array_values(array_filter(array_map('trim', (array)$cci)));
    $repondre = array_values(array_filter(array_map('trim', (array)$repondre)));
    if (!$a && !$cci) { $GLOBALS['erreur_courriel'] = 'aucun destinataire'; return false; }
    foreach (array_merge($a, $cci, $repondre) as $adr) {
        if (!filter_var($adr, FILTER_VALIDATE_EMAIL)) { $GLOBALS['erreur_courriel'] = "adresse invalide : $adr"; return false; }
    }
    if (trim($config['smtp_hote'] ?? '') !== '') {
        if (courriel_smtp($a, $sujet, $corps, $cci, $repondre)) return courriel_noter('SMTP', $sujet, $a, $cci);
        if (!$secours) return false;
        $erreur_smtp = $GLOBALS['erreur_courriel'];
        $ok = courriel_mail($a, $sujet, $corps . "\n\n(Envoyé par mail() d'OVH : échec du SMTP – $erreur_smtp)\n", $cci, $repondre);
        $GLOBALS['erreur_courriel'] = $erreur_smtp . ($ok ? ' (envoyé quand même par mail())' : '');
        if ($ok) courriel_noter('mail() d’OVH après échec du SMTP', $sujet, $a, $cci);
        return $ok;
    }
    return courriel_mail($a, $sujet, $corps, $cci, $repondre) ? courriel_noter('mail() d’OVH', $sujet, $a, $cci) : false;
}

// Ligne de journal d'un envoi réussi ; renvoie true. Elle commence par COURRIEL_JOURNAL : l'onglet Admin
// ne la compte jamais comme anomalie, même si l'objet contient « à vérifier » (e-mail d'alerte).
const COURRIEL_JOURNAL = 'E-mail envoyé';
function courriel_noter($voie, $sujet, $a, $cci) {
    global $config;
    if (empty($config['journal'])) return true;
    $ligne = date('Y-m-d H:i:s') . '  ' . COURRIEL_JOURNAL . " ($voie) : « " . preg_replace('/\s+/u', ' ', $sujet) . ' »'
           . ($a ? ' à ' . implode(', ', $a) : '')
           . ($cci ? ($a ? ' ;' : '') . ' en copie cachée à ' . implode(', ', $cci) . ' (' . count($cci) . ')' : '') . "\n";
    @file_put_contents($config['journal'], $ligne, FILE_APPEND);
    return true;
}

// Échec passager du serveur d'envoi (code SMTP 4xx, connexion impossible, pas de réponse) :
// un nouvel essai a des chances de réussir. Les codes 5xx (mot de passe refusé, adresse rejetée…)
// et les erreurs de réglage sont définitifs.
function erreur_courriel_temporaire($erreur) {
    return (bool)preg_match('/^SMTP \([^)]*\) : (4\d\d\b|pas de réponse)|^SMTP : connexion à .* impossible/u', (string)$erreur);
}

// --- mail() de l'hébergement ---
// Expéditeur : 'email_expediteur_ovh' s'il est renseigné (adresse du domaine de l'hébergement,
// ex. candidatures@votre-domaine.fr), sinon 'email_expediteur'. Une adresse de l'académie
// envoyée depuis OVH serait rejetée comme usurpée.
function courriel_mail($a, $sujet, $corps, $cci, $repondre = []) {
    global $config;
    $exp = trim($config['email_expediteur_ovh'] ?? '') ?: courriel_expediteur();
    $entetes = "Content-Type: text/plain; charset=UTF-8\r\n";
    if ($exp !== '') $entetes .= 'From: ' . courriel_from($exp) . "\r\n";
    if ($cci) $entetes .= 'Bcc: ' . implode(', ', $cci) . "\r\n";
    if ($repondre) $entetes .= 'Reply-To: ' . implode(', ', $repondre) . "\r\n";
    $ok = mail($a ? implode(', ', $a) : 'undisclosed-recipients:;', courriel_entete_texte($sujet), $corps, $entetes,
               filter_var($exp, FILTER_VALIDATE_EMAIL) ? "-f$exp" : '');
    if (!$ok) $GLOBALS['erreur_courriel'] = 'mail() a refusé l\'envoi';
    return $ok;
}

// Corps en quoted-printable (07/12/2026, avant : base64) : texte lisible comme celui d'un logiciel de
// messagerie (un texte en base64 est un signe de spam pour certains filtres). Fins de ligne CRLF,
// lignes de 76 caractères au plus (coupures « = »), et « . » doublé en début de ligne (règle SMTP).
function courriel_qp($corps) {
    $texte = str_replace("\n", "\r\n", str_replace(["\r\n", "\r"], "\n", (string)$corps));
    $qp = quoted_printable_encode($texte);
    if (substr($qp, -2) !== "\r\n") $qp .= "\r\n";
    return preg_replace('/^\./m', '..', $qp);
}

// --- Envoi SMTP avec identification (TLS direct sur 465, STARTTLS sur 587) ---
function courriel_smtp($a, $sujet, $corps, $cci, $repondre = []) {
    global $config;
    $hote = trim($config['smtp_hote']);
    $port = (int)($config['smtp_port'] ?? 465);
    $util = (string)($config['smtp_utilisateur'] ?? '');
    $mdp  = (string)($config['smtp_mot_de_passe'] ?? '');
    $exp  = courriel_expediteur();
    if ($exp === '' || $util === '' || $mdp === '') {
        $GLOBALS['erreur_courriel'] = "SMTP : 'email_expediteur', 'smtp_utilisateur' ou 'smtp_mot_de_passe' vide";
        return false;
    }

    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $hote]]);
    $s = @stream_socket_client(($port === 465 ? 'ssl://' : 'tcp://') . "$hote:$port", $errno, $errstr, 20,
                               STREAM_CLIENT_CONNECT, $ctx);
    if (!$s) { $GLOBALS['erreur_courriel'] = "SMTP : connexion à $hote:$port impossible ($errstr)"; return false; }
    stream_set_timeout($s, 30);

    // Lit une réponse (éventuellement sur plusieurs lignes « 250-… ») ; renvoie [code, texte]
    $lire = function () use ($s) {
        $texte = '';
        while (($l = fgets($s, 1024)) !== false) {
            $texte .= $l;
            if (strlen($l) < 4 || $l[3] !== '-') break;
        }
        return [(int)substr($texte, 0, 3), trim($texte)];
    };
    $echec = function ($etape, $rep) use ($s) {
        $GLOBALS['erreur_courriel'] = "SMTP ($etape) : " . preg_replace('/\s+/', ' ', $rep[1] ?: 'pas de réponse');
        @fwrite($s, "QUIT\r\n");
        fclose($s);
        return false;
    };
    $cmd = function ($ligne, $attendu, $etape) use ($s, $lire, $echec) {
        fwrite($s, $ligne . "\r\n");
        $rep = $lire();
        return in_array($rep[0], (array)$attendu, true) ? $rep : $echec($etape, $rep);
    };

    $rep = $lire();
    if ($rep[0] !== 220) return $echec('accueil', $rep);
    $moi = gethostname() ?: 'localhost';
    if (!($rep = $cmd("EHLO $moi", 250, 'EHLO'))) return false;
    if ($port !== 465) {
        if (!$cmd('STARTTLS', 220, 'STARTTLS')) return false;
        if (!stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
            return $echec('TLS', [0, 'échec du chiffrement']);
        }
        if (!($rep = $cmd("EHLO $moi", 250, 'EHLO'))) return false;
    }
    // Identification : PLAIN si proposé, sinon LOGIN
    if (preg_match('/^250[ -]AUTH\b[^\r\n]*\bPLAIN\b/mi', $rep[1])) {
        if (!$cmd('AUTH PLAIN ' . base64_encode("\0$util\0$mdp"), 235, 'identification')) return false;
    } else {
        if (!$cmd('AUTH LOGIN', 334, 'identification')) return false;
        if (!$cmd(base64_encode($util), 334, 'identification')) return false;
        if (!$cmd(base64_encode($mdp), 235, 'identification')) return false;
    }

    if (!$cmd("MAIL FROM:<$exp>", 250, 'expéditeur')) return false;
    foreach (array_merge($a, $cci) as $dest) {
        if (!$cmd("RCPT TO:<$dest>", [250, 251], "destinataire $dest")) return false;
    }
    if (!$cmd('DATA', 354, 'DATA')) return false;

    $domaine = substr(strrchr($exp, '@'), 1);
    $message = 'Date: ' . date('r') . "\r\n"
             . 'From: ' . courriel_from() . "\r\n"
             . 'To: ' . ($a ? implode(', ', $a) : 'undisclosed-recipients:;') . "\r\n"
             . ($repondre ? 'Reply-To: ' . implode(', ', $repondre) . "\r\n" : '')
             . 'Subject: ' . courriel_entete_texte($sujet) . "\r\n"
             . 'Message-ID: <' . bin2hex(random_bytes(12)) . "@$domaine>\r\n"
             . "MIME-Version: 1.0\r\n"
             . "Content-Type: text/plain; charset=UTF-8\r\n"
             . "Content-Transfer-Encoding: quoted-printable\r\n\r\n"
             . courriel_qp($corps);
    fwrite($s, $message . ".\r\n");
    $rep = $lire();
    if ($rep[0] !== 250) return $echec('envoi', $rep);
    @fwrite($s, "QUIT\r\n");
    fclose($s);
    return true;
}

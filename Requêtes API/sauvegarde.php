<?php
// ============================================================
// Sauvegarde ZIP de tous les dossiers décidés par un lycée (acceptés, refusés, LS).
// Chargé par tableau.php (lien « Sauvegarder : tous les dossiers », instructeurs seulement).
// À placer à côté de tableau.php, avec fiche.php.
//
// Le ZIP est envoyé au navigateur au fur et à mesure : chaque fichier est demandé à la
// plateforme, recopié dans un fichier temporaire (pour connaître sa taille et son empreinte
// CRC avant de l'écrire dans le ZIP), envoyé, puis effacé. Rien n'est conservé sur l'hébergement.
// Fichiers non compressés (les PDF et images le sont déjà) : un ZIP lisible par tous les
// outils (Windows, macOS, LibreOffice, 7-Zip…), sans l'extension zip de PHP.
//
// Contenu :
//   liste.csv                              une ligne par dossier (colonnes de l'export + répertoire)
//   Admis Prénom Nom/                        un répertoire par dossier (Refusé…, LS…)
//      Fiche de candidature.pdf            fiche d'une page (fiche.php)
//      Formulaire complet.pdf              PDF de la plateforme (réponses, annotations, messagerie)
//      <rubrique> - <fichier>              chaque pièce jointe
//      concertation.txt                    messages de la concertation du lycée sur ce dossier
//   erreurs.txt                            seulement si des fichiers n'ont pas pu être récupérés
// ============================================================

function sauvegarde_api($query, $variables = []) {
    global $config;
    $ch = curl_init('https://demarche.numerique.gouv.fr/api/v2/graphql');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Authorization: Bearer ' . $config['api_token']],
        CURLOPT_POSTFIELDS     => json_encode(['query' => $query, 'variables' => (object)$variables]),
    ]);
    $reponse = curl_exec($ch);
    $code    = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $data = $reponse === false ? null : json_decode($reponse, true);
    if ($code !== 200 || !$data || !empty($data['errors'])) return null;
    return $data['data'];
}

// Même requête que pieces.php (la fiche a besoin de tous ces champs)
const SAUVEGARDE_PJ = 'files { filename url byteSizeBigInt contentType }';
const SAUVEGARDE_REQUETE = 'query($n: Int!) { dossier(number: $n) {
    number
    dateDepot
    demandeur { ... on PersonnePhysique { civilite nom prenom dateDeNaissance } }
    usager { email }
    pdf { filename url byteSizeBigInt contentType }
    champs {
      __typename label stringValue
      ... on DateChamp { date }
      ... on AddressChamp { address { streetAddress postalCode cityName } }
      ... on PieceJustificativeChamp { ' . SAUVEGARDE_PJ . ' }
      ... on RepetitionChamp { rows { champs { label stringValue ... on PieceJustificativeChamp { ' . SAUVEGARDE_PJ . ' } } } }
    }
} }';

// Nom de fichier ou de répertoire sans caractère interdit (Windows compris), longueur bornée
function nom_sur($t, $max = 120) {
    $t = preg_replace('~[\x00-\x1F\\\\/:*?"<>|]+~u', ' ', (string)$t);
    $t = trim(preg_replace('/\s+/u', ' ', $t), " .");
    if (mb_strlen($t, 'UTF-8') > $max) {
        // garder l'extension
        $ext = preg_match('/(\.[A-Za-z0-9]{1,5})$/', $t, $m) ? $m[1] : '';
        $t = rtrim(mb_substr($t, 0, $max - strlen($ext), 'UTF-8'), ' .') . $ext;
    }
    return $t !== '' ? $t : 'sans nom';
}

// Nom unique dans un ensemble : « nom (2).ext », « nom (3).ext »…
function nom_unique($nom, &$pris) {
    $base = $nom; $ext = '';
    if (preg_match('/^(.*)(\.[A-Za-z0-9]{1,5})$/u', $nom, $m)) { $base = $m[1]; $ext = $m[2]; }
    $n = 1;
    while (isset($pris[mb_strtolower($nom, 'UTF-8')])) $nom = $base . ' (' . ++$n . ')' . $ext;
    $pris[mb_strtolower($nom, 'UTF-8')] = true;
    return $nom;
}

// ---------- ZIP écrit au fil de l'eau (méthode « stockée », noms en UTF-8) ----------
class ZipFlux {
    private $position = 0, $central = '', $nombre = 0, $heure, $jour;

    function __construct() {
        $t = getdate();
        $this->heure = ($t['hours'] << 11) | ($t['minutes'] << 5) | intdiv($t['seconds'], 2);
        $this->jour  = (($t['year'] - 1980) << 9) | ($t['mon'] << 5) | $t['mday'];
    }
    private function sortir($octets) {
        echo $octets;
        $this->position += strlen($octets);
    }
    // Ajoute un fichier dont le contenu est dans le flux $f (taille et CRC déjà connus)
    function ajouter_flux($nom, $f, $taille, $crc) {
        $debut = $this->position;
        $commun = pack('vvvvVVVvv', 0x0800, 0, $this->heure, $this->jour, $crc, $taille, $taille, strlen($nom), 0);
        $this->sortir(pack('Vv', 0x04034b50, 20) . $commun . $nom);
        rewind($f);
        while (!feof($f)) {
            $morceau = fread($f, 1 << 16);
            if ($morceau === '' || $morceau === false) break;
            $this->sortir($morceau);
        }
        flush();
        $this->central .= pack('Vvv', 0x02014b50, 20, 20) . $commun . pack('vvvVV', 0, 0, 0, 0, $debut) . $nom;
        $this->nombre++;
    }
    function ajouter_texte($nom, $contenu) {
        $f = fopen('php://temp', 'w+');
        fwrite($f, $contenu);
        $this->ajouter_flux($nom, $f, strlen($contenu), crc32($contenu));
        fclose($f);
    }
    function terminer() {
        $taille = strlen($this->central);
        $this->sortir($this->central . pack('VvvvvVVv', 0x06054b50, 0, 0, $this->nombre, $this->nombre, $taille, $this->position, 0));
        flush();
    }
    function taille() { return $this->position; }
}

// Télécharge un fichier de la plateforme dans un fichier temporaire : [flux, taille, crc] ou null
function telecharger_temporaire($url) {
    $f = fopen('php://temp/maxmemory:2097152', 'w+');   // sur disque au-delà de 2 Mo
    $ctx = hash_init('crc32b');
    $taille = 0;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_FAILONERROR    => true,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT        => 300,
        CURLOPT_WRITEFUNCTION  => function ($ch, $morceau) use ($f, $ctx, &$taille) {
            hash_update($ctx, $morceau);
            $taille += strlen($morceau);
            return fwrite($f, $morceau);
        },
    ]);
    $ok = curl_exec($ch);
    curl_close($ch);
    if (!$ok) { fclose($f); return null; }
    return [$f, $taille, hexdec(hash_final($ctx))];
}

// Texte de la concertation d'un dossier (fins de ligne Windows, pour le Bloc-notes)
function texte_concertation($messages, $lycee, $num, $candidat) {
    $t = "Concertation des instructeurs de $lycee sur le dossier n° $num – $candidat\n"
       . "Sauvegarde du " . date('d/m/Y à H:i') . "\n\n";
    if (!$messages) $t .= "Aucun message.\n";
    foreach ($messages as $m) {
        if (est_trace($m)) { $t .= '-- ' . texte_trace($m) . ', le ' . date('d/m/Y à H:i', strtotime($m['le'])) . " --\n\n"; continue; }
        $t .= nom_instructeur($m['par']) . ' (' . $m['par'] . '), le ' . date('d/m/Y à H:i', strtotime($m['le'])) . " :\n"
            . preg_replace('/^/m', '    ', str_replace(["\r\n", "\r"], "\n", $m['texte'])) . "\n\n";
    }
    return "\xEF\xBB\xBF" . str_replace("\n", "\r\n", $t);
}

// Envoie le ZIP. $dossiers : [[d (registre), p (passage), repertoire], …] ; $csv : contenu de liste.csv.
// Les en-têtes HTTP sont envoyés ici : rien ne doit avoir été affiché avant.
function envoyer_sauvegarde($nom_zip, $g, $lycee, $dossiers, $csv) {
    global $registre;
    @set_time_limit(0);
    ignore_user_abort(false);
    @ini_set('zlib.output_compression', '0');
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^\x20-\x7e]|"/', '_', $nom_zip)
         . '"; filename*=UTF-8\'\'' . rawurlencode($nom_zip));
    header('X-Accel-Buffering: no');

    $zip = new ZipFlux();
    $zip->ajouter_texte('liste.csv', $csv);
    $concertations = json_lire('concertations.json');
    $erreurs = [];
    foreach ($dossiers as [$d, $p, $rep]) {
        if (connection_aborted()) return ['interrompue' => true, 'taille' => $zip->taille()];
        $num = (int)$d['numero'];
        $candidat = trim($d['prenom'] . ' ' . $d['nom']);
        $pris = ['concertation.txt' => true];
        $res = sauvegarde_api(SAUVEGARDE_REQUETE, ['n' => $num]);
        $api = $res['dossier'] ?? null;
        if (!$api) {
            $erreurs[] = "$rep : dossier n° $num introuvable sur la plateforme (supprimé ?) : seule la concertation est sauvegardée.";
        } else {
            // Fiche d'une page
            try {
                $zip->ajouter_texte("$rep/" . nom_unique('Fiche de candidature.pdf', $pris), fiche_candidature($api, $registre['dossiers'][$num] ?? null));
            } catch (Throwable $e) {
                $erreurs[] = "$rep : fiche de candidature non produite (" . $e->getMessage() . ').';
            }
            // Formulaire complet puis pièces jointes, dans l'ordre du formulaire
            $fichiers = [];
            if (!empty($api['pdf']['url'])) $fichiers[] = ['Formulaire complet.pdf', $api['pdf']];
            $ajouter = function ($champ) use (&$fichiers) {
                foreach ($champ['files'] ?? [] as $f) {
                    $fichiers[] = [nom_sur(mb_substr(nom_sur($champ['label'], 60), 0, 60, 'UTF-8') . ' - ' . $f['filename'], 140), $f];
                }
            };
            foreach ($api['champs'] as $c) {
                $ajouter($c);
                foreach ($c['rows'] ?? [] as $r) foreach ($r['champs'] as $c2) $ajouter($c2);
            }
            foreach ($fichiers as [$nom, $f]) {
                if (connection_aborted()) return ['interrompue' => true, 'taille' => $zip->taille()];
                $tmp = telecharger_temporaire($f['url']);
                if (!$tmp) { $erreurs[] = "$rep : « {$f['filename']} » non fourni par la plateforme."; continue; }
                [$flux, $taille, $crc] = $tmp;
                $zip->ajouter_flux("$rep/" . nom_unique($nom, $pris), $flux, $taille, $crc);
                fclose($flux);
            }
        }
        $messages = $concertations[cle_concertation($num, $g)]['messages'] ?? [];
        $zip->ajouter_texte("$rep/concertation.txt", texte_concertation($messages, $lycee, $num, $candidat));
    }
    if ($erreurs) {
        $zip->ajouter_texte('erreurs.txt', "\xEF\xBB\xBF" . str_replace("\n", "\r\n",
            "Fichiers non sauvegardés (relancer la sauvegarde plus tard, ou les récupérer sur la plateforme) :\n\n"
            . implode("\n", $erreurs) . "\n"));
    }
    $zip->terminer();
    return ['interrompue' => false, 'taille' => $zip->taille(), 'erreurs' => count($erreurs)];
}

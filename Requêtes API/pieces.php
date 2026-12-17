<?php
// ============================================================
// Pièces d'un dossier « candidature ATS »
// À placer à côté de webhook.php (dossier www de l'hébergement),
// avec trois bibliothèques libres utilisées pour l'assemblage :
//   pdf-lib.min.js (pdf-lib 1.17.1, licence MIT) ;
//   pdf.min.js et pdf.worker.min.js (PDF.js 4.10.38, licence Apache 2.0),
//   seulement pour les PDF protégés, que pdf-lib ne sait pas recopier.
//
// Adresse : https://votre-site.fr/CandidaturesATS/pieces.php?d=NUMERO
// (liens « Ouvrir » du tableau de bord). Réservée aux instructeurs connectés au
// tableau de bord (session.php) ; sans connexion, renvoi vers tableau.php, puis
// retour ici. Un instructeur n'ouvre que les dossiers qu'un de ses groupes a eus
// en instruction ou a décidés, et les dossiers diffusés à tous les lycées
// (registre dossiers.json, tenu par webhook.php). Le secrétariat d'un lycée (adresse
// inscrite dans le tableau de bord) n'ouvre que les dossiers de son lycée, sans le
// « Formulaire complet » de la plateforme (annotations privées et messagerie).
//
// En tête de la liste : une fiche de candidature d'une page (fiche.php), construite à
// chaque demande sur le modèle de la page 1 du dossier papier, avec les décisions des lycées.
// La page montre la liste des pièces à gauche et la pièce choisie à droite,
// dans le lecteur PDF du navigateur. Un bouton assemble tout le dossier en un
// seul PDF (dans le navigateur). Les PDF protégés (fréquents pour les
// relevés de notes) y sont insérés page par page sous forme d'images.
// Rien n'est stocké : à chaque visite, la page demande à la plateforme la liste
// à jour des fichiers, et chaque fichier est relayé tel quel depuis la
// plateforme (lien neuf à chaque fois, les liens de la plateforme expirant en
// une heure ; le formulaire PDF ne peut pas être affiché directement dans une
// page d'un autre site).
// ============================================================

// config.php est deux niveaux plus haut : /home/devallt/config.php pour /home/devallt/cmath/CandidaturesATS/
$config = require dirname(__DIR__, 2) . '/config.php';
require __DIR__ . '/registre.php';
require __DIR__ . '/session.php';
require __DIR__ . '/fiche.php';   // fiche de candidature d'une page, en tête de la liste

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');

// Types affichés dans la page ; les autres sont proposés en téléchargement
// (un fichier HTML ou SVG déposé par un candidat ne doit pas s'exécuter sur ce site)
const TYPES_AFFICHABLES = ['application/pdf', 'image/jpeg', 'image/png', 'image/gif', 'image/webp'];

function h($t) { return htmlspecialchars((string)$t, ENT_QUOTES, 'UTF-8'); }

function page($titre, $contenu, $code = 200) {
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    echo "<!doctype html><html lang=\"fr\"><head><meta charset=\"utf-8\">"
       . "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">"
       . "<meta name=\"robots\" content=\"noindex, nofollow\"><title>" . h($titre) . "</title>"
       . "<style>body{font-family:system-ui,sans-serif;max-width:720px;margin:2em auto;padding:0 1em;line-height:1.5;color:#222;background:#fff}"
       . "h1{font-size:1.3em}</style></head><body>"
       . "<h1>" . h($titre) . "</h1>$contenu</body></html>";
    exit;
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
    $code    = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $data = $reponse === false ? null : json_decode($reponse, true);
    if ($code !== 200 || !$data || !empty($data['errors'])) return null;
    return $data['data'];
}

function taille($octets) {
    $o = (float)$octets;
    if ($o <= 0) return '';   // taille inconnue (formulaire PDF, généré à la demande)
    if ($o >= 1048576) return number_format($o / 1048576, 1, ',', ' ') . ' Mo';
    return max(1, round($o / 1024)) . ' ko';
}

function type_de($f) {
    return strtolower(trim(explode(';', (string)($f['contentType'] ?? ''))[0]));
}

// Relaie un fichier de la plateforme vers le navigateur, morceau par morceau
// (rien n'est écrit sur le disque)
function relayer($f) {
    @set_time_limit(300);
    while (ob_get_level()) ob_end_clean();
    $type = type_de($f);
    $nom  = (string)($f['filename'] ?? 'fichier');
    $affichable = in_array($type, TYPES_AFFICHABLES, true);
    $ascii = preg_replace('/[^\x20-\x7E]|["\\\\]/', '_', $nom);
    $envoye = false;

    $ch = curl_init($f['url']);
    curl_setopt_array($ch, [
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_FAILONERROR    => true,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT        => 240,
        CURLOPT_WRITEFUNCTION  => function ($ch, $morceau) use (&$envoye, $type, $affichable, $nom, $ascii) {
            $taille = strlen($morceau);
            if (!$envoye) {
                header('Content-Type: ' . ($affichable ? $type : 'application/octet-stream'));
                header('Content-Disposition: ' . ($affichable ? 'inline' : 'attachment')
                     . "; filename=\"$ascii\"; filename*=UTF-8''" . rawurlencode($nom));
                $envoye = true;
            }
            echo $morceau;
            flush();
            return $taille;
        },
    ]);
    $ok = curl_exec($ch);
    curl_close($ch);
    if (!$ok && !$envoye) {
        page('Fichier indisponible', '<p>La plateforme n’a pas fourni ce fichier. Réessayez dans un instant.</p>', 502);
    }
    exit;
}

// ---------- Contrôle d'accès : session du tableau de bord + registre ----------
// (le paramètre j des anciens liens envoyés par e-mail est ignoré)
$num = (int)($_GET['d'] ?? 0);
if ($num <= 0) {
    page('Lien incomplet', '<p>Ouvrez les dossiers depuis le <a href="' . h(url_tableau()) . '">tableau de bord</a>.</p>', 400);
}
$registre = lire_registre();
$session = session_courante($registre);
if (!$session) {
    if (isset($_GET['f'])) {   // fichier demandé par la page alors que la session a expiré
        page('Connexion expirée', '<p>Votre connexion a expiré. <a href="' . h(lien_pieces($num))
           . '" target="_top">Se reconnecter</a>.</p>', 401);
    }
    header('Location: ' . url_tableau() . '?d=' . $num, true, 303);
    exit;
}
// 'instructeur' ou 'secretariat' (secrétariat d'un lycée : sans le formulaire de la plateforme)
$acces = acces_dossier($session['email'], $num, $registre);
if (!$acces) {
    page('Accès refusé', '<p>Le dossier n° ' . $num . ' n’est pas accessible avec l’adresse ' . h($session['email'])
       . ' : il n’a été instruit par aucun de vos lycées et n’est pas diffusé à tous les lycées. '
       . 'Un dossier qui vient d’arriver dans votre lycée apparaît sous cinq minutes.</p>'
       . '<p><a href="' . h(url_tableau()) . '">Tableau de bord</a></p>', 403);
}

// ---------- Fichiers du dossier, demandés à la plateforme ----------
$pj = 'files { filename url byteSizeBigInt contentType }';
$q = "query(\$n: Int!) { dossier(number: \$n) {
    number
    dateDepot
    demandeur { ... on PersonnePhysique { civilite nom prenom dateDeNaissance } }
    usager { email }
    pdf { filename url byteSizeBigInt contentType }
    champs {
      __typename label stringValue
      ... on DateChamp { date }
      ... on AddressChamp { address { streetAddress postalCode cityName } }
      ... on PieceJustificativeChamp { $pj }
      ... on RepetitionChamp { rows { champs { label stringValue ... on PieceJustificativeChamp { $pj } } } }
    }
} }";
$res = api($q, ['n' => $num]);
if (!$res || empty($res['dossier'])) {
    page('Dossier indisponible', '<p>Le dossier n° ' . $num . ' est introuvable sur la plateforme.</p>'
       . '<p>S’il a été supprimé ou mis à la corbeille, il disparaîtra du tableau de bord dans quelques minutes, '
       . 'au prochain passage du script. Sinon, la plateforme ne répond pas pour le moment : réessayez plus tard.</p>', 404);
}
$d = $res['dossier'];

// Liste ordonnée : la fiche de candidature, le formulaire, puis chaque pièce jointe
$nom = trim(($d['demandeur']['prenom'] ?? '') . ' ' . ($d['demandeur']['nom'] ?? ''));
$fichiers = [['rubrique' => 'Fiche de candidature (1 page)', 'fiche' => true,
              'f' => ['filename' => trim("Fiche $nom") . '.pdf', 'contentType' => 'application/pdf', 'byteSizeBigInt' => 0]]];
// Le PDF de la plateforme contient les annotations privées et la messagerie : pas pour le secrétariat
if (!empty($d['pdf']['url']) && $acces === 'instructeur') {
    $fichiers[] = ['rubrique' => 'Formulaire complet', 'f' => $d['pdf']];
}
$ajouter = function ($champ) use (&$fichiers) {
    foreach ($champ['files'] ?? [] as $f) $fichiers[] = ['rubrique' => $champ['label'], 'f' => $f];
};
foreach ($d['champs'] as $c) {
    $ajouter($c);
    foreach ($c['rows'] ?? [] as $r) foreach ($r['champs'] as $c2) $ajouter($c2);
}

// Demande d'un fichier (affichage dans le lecteur, ou assemblage)
if (isset($_GET['f'])) {
    $i = (int)$_GET['f'];
    if (!isset($fichiers[$i])) page('Fichier introuvable', '<p>Ce fichier n’existe plus dans le dossier. '
        . '<a href="?d=' . $num . '">Revenir à la liste</a>.</p>', 404);
    if (!empty($fichiers[$i]['fiche'])) {
        $pdf = fiche_candidature($d, $registre['dossiers'][$num] ?? null);
        $nom_pdf = $fichiers[$i]['f']['filename'];
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . preg_replace('/[^\x20-\x7E]|["\\\\]/', '_', $nom_pdf)
             . "\"; filename*=UTF-8''" . rawurlencode($nom_pdf));
        header('Content-Length: ' . strlen($pdf));
        echo $pdf;
        exit;
    }
    relayer($fichiers[$i]['f']);
}

// ---------- Page : liste à gauche, lecteur à droite ----------
$base = '?d=' . $num;
$liste = [];
foreach ($fichiers as $i => $x) {
    $liste[] = [
        'nom'        => (string)$x['f']['filename'],
        'rubrique'   => (string)$x['rubrique'],
        'taille'     => taille($x['f']['byteSizeBigInt'] ?? 0),
        'type'       => type_de($x['f']),
        'affichable' => in_array(type_de($x['f']), TYPES_AFFICHABLES, true),
        'url'        => $base . '&f=' . $i,
    ];
}
$json = json_encode($liste, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
// Nom proposé à l'enregistrement du dossier complet : « Candidature Prénom Nom »
// (sans les caractères interdits dans un nom de fichier ou gênants dans une adresse)
$nom_fichier = trim(preg_replace('~[\\\\/:*?"<>|#=&%]+~u', ' ', $nom !== '' ? "Candidature $nom" : "Candidature dossier $num"));
$nom_fichier = json_encode(preg_replace('/\s+/u', ' ', $nom_fichier), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);

header('Content-Type: text/html; charset=utf-8');
?><!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Dossier n° <?= $num ?> – Candidature ATS</title>
<style>
  :root { color-scheme: light dark; --fond:#fff; --texte:#1d1d1f; --doux:#666; --bord:#d9d9de; --panneau:#f5f5f7; --actif:#e3e8ff; --accent:#3a4fc4; }
  @media (prefers-color-scheme: dark) {
    :root { --fond:#1c1c1e; --texte:#eee; --doux:#aaa; --bord:#3a3a3c; --panneau:#242426; --actif:#2f3768; --accent:#9fb0ff; }
  }
  * { box-sizing: border-box; }
  html, body { height: 100%; margin: 0; }
  body { font-family: system-ui, sans-serif; color: var(--texte); background: var(--fond); }
  .appli { display: grid; grid-template-columns: 300px 1fr; height: 100vh; }
  aside { background: var(--panneau); border-right: 1px solid var(--bord); overflow-y: auto; padding: 16px; display: flex; flex-direction: column; gap: 12px; }
  aside > * { flex-shrink: 0; }
  h1 { font-size: 1.05em; margin: 0; }
  .candidat { margin: 2px 0 0; color: var(--doux); }
  ol { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 4px; }
  .piece { width: 100%; text-align: left; border: 1px solid transparent; border-radius: 8px; padding: 8px 10px;
           background: none; color: inherit; font: inherit; cursor: pointer; }
  .piece:hover { border-color: var(--bord); }
  .piece[aria-current="true"] { background: var(--actif); border-color: var(--accent); }
  .piece .nom { display: block; font-weight: 600; font-size: calc(1em - 1pt); overflow-wrap: anywhere; }
  .piece .info { display: block; font-size: .85em; color: var(--doux); overflow-wrap: anywhere; }
  .groupe { padding: 8px 10px 4px; }
  .rubrique { margin: 0 0 4px; font-weight: 600; font-size: calc(1em - 1pt); }
  .rubrique .nb { white-space: nowrap; font-weight: 400; font-size: .85em; color: var(--doux); }
  .groupe ol { gap: 2px; }
  .sous { width: 100%; display: flex; justify-content: space-between; align-items: baseline; gap: 8px; text-align: left;
          border: 1px solid transparent; border-left: 2px solid var(--bord); border-radius: 6px; padding: 5px 8px;
          background: none; color: inherit; font: inherit; font-size: .92em; cursor: pointer; }
  .sous:hover { border-color: var(--bord); }
  .sous[aria-current="true"] { background: var(--actif); border-color: var(--accent); }
  .sous .nom { overflow-wrap: anywhere; min-width: 0; }
  .sous .taille { color: var(--doux); font-size: .9em; white-space: nowrap; }
  .fusion { border: 1px solid var(--accent); color: var(--accent); background: none; border-radius: 8px;
            padding: 9px 10px; font: inherit; font-weight: 600; cursor: pointer; }
  .fusion[aria-current="true"] { background: var(--actif); }
  .fusion:disabled { opacity: .6; cursor: wait; }
  .etat { font-size: .85em; color: var(--doux); margin: 0; min-height: 1.2em; }
  .liens { font-size: .85em; display: flex; flex-direction: column; gap: 4px; }
  .liens a { color: var(--accent); }
  .avertissement { font-size: .8em; color: var(--doux); margin-top: auto; }
  main { position: relative; background: #525659; }
  iframe { border: 0; width: 100%; height: 100%; display: block; background: #525659; }
  @media (max-width: 760px) {
    .appli { grid-template-columns: 1fr; grid-template-rows: auto 85vh; height: auto; }
    aside { border-right: 0; border-bottom: 1px solid var(--bord); }
  }
</style>
</head>
<body>
<div class="appli">
  <aside>
    <div>
      <h1>Dossier n° <?= $num ?></h1>
      <?php if ($nom !== ''): ?><p class="candidat"><?= h($nom) ?></p><?php endif; ?>
    </div>
    <ol id="liste"></ol>
    <button type="button" class="fusion" id="fusion">Tout le dossier en un seul PDF</button>
    <p class="etat" id="etat" role="status"></p>
    <div class="liens">
      <a id="onglet" href="#" target="_blank" rel="noopener">Ouvrir dans un nouvel onglet</a>
      <a id="telecharger" href="#" hidden>Enregistrer le dossier complet (PDF)</a>
    </div>
    <p class="avertissement">Fichiers lus directement sur demarche.numerique.gouv.fr, dans leur dernière version.
      Flèches ↑ ↓ : pièce précédente ou suivante.
      Ces documents contiennent des données personnelles : ne les transmettez pas en dehors de l’équipe de recrutement.</p>
  </aside>
  <main><iframe id="lecteur" title="Pièce affichée"></iframe></main>
</div>
<script>
const FICHIERS = <?= $json ?>;
const NOM_FICHIER = <?= $nom_fichier ?> || 'Candidature';
const NUM = <?= $num ?>;
const liste = document.getElementById('liste');
const lecteur = document.getElementById('lecteur');
const etat = document.getElementById('etat');
const onglet = document.getElementById('onglet');
const btnFusion = document.getElementById('fusion');
const telecharger = document.getElementById('telecharger');
let courant = -1;
let urlFusion = null;      // adresse blob: (lien « Enregistrer »)
let adresseFusion = null;  // adresse affichée dans le lecteur

// ---- Dossier assemblé servi sous une vraie adresse (sw.js) ----
// Le lecteur PDF propose à l'enregistrement le nom qui termine l'adresse :
// avec .../dossier-assemble/N/Candidature Prénom Nom.pdf, c'est le bon nom.
// Le PDF est rangé dans le stockage du navigateur, effacé à la prochaine
// ouverture d'une page de dossier et à la fermeture de celle-ci.
const STOCKAGE = 'dossiers-assembles';
function effacerStockage() { if (window.caches) caches.delete(STOCKAGE).catch(() => {}); }
effacerStockage();
addEventListener('pagehide', effacerStockage);

function swActif(reg) {
  return new Promise((ok, ko) => {
    if (reg.active) return ok();
    const sw = reg.installing || reg.waiting;
    if (!sw) return ko(new Error('service worker absent'));
    sw.addEventListener('statechange', () => {
      if (sw.state === 'activated') ok();
      if (sw.state === 'redundant') ko(new Error('service worker refusé'));
    });
    setTimeout(() => ko(new Error('délai dépassé')), 5000);
  });
}

async function adresseNommee(octets) {
  try {
    if (!('serviceWorker' in navigator) || !window.caches) return null;
    const portee = new URL('dossier-assemble/', location.href).pathname;
    await swActif(await navigator.serviceWorker.register('sw.js', { scope: portee }));
    const nom = NOM_FICHIER + '.pdf';
    const url = new URL('dossier-assemble/' + NUM + '/' + encodeURIComponent(nom), location.href).href;
    const cache = await caches.open(STOCKAGE);
    await cache.put(url, new Response(octets, { headers: {
      'Content-Type': 'application/pdf',
      'Content-Disposition': "inline; filename*=UTF-8''" + encodeURIComponent(nom),
    } }));
    return url;
  } catch (e) {
    return null;   // navigation privée, navigateur ancien... : on garde l'adresse blob:
  }
}

// ---- Liste des pièces ----
// Une rubrique à un seul fichier : bouton à deux lignes (rubrique, puis fichier · taille).
// Plusieurs fichiers consécutifs de la même rubrique : le titre une seule fois, puis un bouton par fichier.
function span(classe, texte) { const e = document.createElement('span'); e.className = classe; e.textContent = texte; return e; }
const boutons = [];
function bouton(k, classe, ...contenu) {
  const b = document.createElement('button');
  b.type = 'button';
  b.className = classe;
  b.append(...contenu);
  b.addEventListener('click', () => {
    afficher(k);
    // Sur téléphone, le lecteur est sous la liste : on y descend
    if (matchMedia('(max-width: 760px)').matches) lecteur.scrollIntoView({ behavior: 'smooth' });
  });
  boutons[k] = b;
  return b;
}
for (let k = 0; k < FICHIERS.length; ) {
  let fin = k + 1;
  while (fin < FICHIERS.length && FICHIERS[fin].rubrique === FICHIERS[k].rubrique) fin++;
  const li = document.createElement('li');
  if (fin - k === 1) {
    const f = FICHIERS[k];
    li.append(bouton(k, 'piece', span('nom', f.rubrique),
      span('info', [f.nom, f.taille, f.affichable ? '' : 'à télécharger'].filter(Boolean).join(' · '))));
  } else {
    li.className = 'groupe';
    const titre = document.createElement('p');
    titre.className = 'rubrique';
    titre.append(FICHIERS[k].rubrique + ' ', span('nb', '· ' + (fin - k) + ' fichiers'));
    const ol = document.createElement('ol');
    for (let i = k; i < fin; i++) {
      const f = FICHIERS[i];
      const sli = document.createElement('li');
      sli.append(bouton(i, 'sous', span('nom', f.nom),
        span('taille', [f.taille, f.affichable ? '' : 'à télécharger'].filter(Boolean).join(' · '))));
      ol.append(sli);
    }
    li.append(titre, ol);
  }
  liste.append(li);
  k = fin;
}
if (!FICHIERS.length) { etat.textContent = 'Aucun fichier dans ce dossier.'; btnFusion.hidden = true; onglet.hidden = true; }

function marquer(k) {
  boutons.forEach((b, i) => b.setAttribute('aria-current', i === k ? 'true' : 'false'));
  btnFusion.setAttribute('aria-current', k === 'fusion' ? 'true' : 'false');
}

function afficher(k) {
  courant = k;
  marquer(k);
  const f = FICHIERS[k];
  onglet.href = f.url;
  if (f.affichable) {
    lecteur.removeAttribute('srcdoc');
    // #pagemode=none : certains PDF demandent l'ouverture du panneau latéral
    // (« /PageMode /UseOutlines », export de LibreOffice par exemple), que le
    // lecteur de Firefox respecte ; inutile pour une pièce d'une page.
    // (Chrome ouvre ce panneau selon son propre réglage, quel que soit le fichier.)
    lecteur.src = f.url + (f.type === 'application/pdf' ? '#pagemode=none' : '');
  } else {
    lecteur.removeAttribute('src');
    lecteur.srcdoc = '<p style="font-family:system-ui;color:#fff;padding:2em">Ce type de fichier ne peut pas être affiché ici. '
      + 'Utilisez « Ouvrir dans un nouvel onglet » pour le télécharger.</p>';
  }
  boutons[k].scrollIntoView({ block: 'nearest' });
}

document.addEventListener('keydown', e => {
  if (!FICHIERS.length || e.altKey || e.ctrlKey || e.metaKey) return;
  if (e.key === 'ArrowDown') { e.preventDefault(); afficher(courant < 0 || courant === 'fusion' ? 0 : Math.min(courant + 1, FICHIERS.length - 1)); }
  if (e.key === 'ArrowUp')   { e.preventDefault(); afficher(courant < 0 || courant === 'fusion' ? 0 : Math.max(courant - 1, 0)); }
});

// ---- Tout le dossier en un seul PDF (assemblé dans le navigateur) ----
function chargerScript(src) {
  return new Promise((ok, ko) => {
    const s = document.createElement('script');
    s.src = src; s.onload = ok; s.onerror = () => ko(new Error('chargement de ' + src));
    document.head.append(s);
  });
}

// Image dans un format que pdf-lib ne lit pas (ou PNG particulier) : conversion en JPEG par le navigateur
async function versJpeg(blob) {
  const img = await createImageBitmap(blob);
  const c = document.createElement('canvas');
  c.width = img.width; c.height = img.height;
  const ctx = c.getContext('2d');
  ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, c.width, c.height);
  ctx.drawImage(img, 0, 0);
  const jpeg = await new Promise(r => c.toBlob(r, 'image/jpeg', 0.9));
  return jpeg.arrayBuffer();
}

// PDF protégé : PDF.js (bibliothèque du lecteur de Firefox) dessine chaque
// page, qui est ajoutée au dossier sous forme d'image
let pdfjs = null;
async function ajouterEnImages(doc, octets, nom) {
  if (!pdfjs) {
    pdfjs = await import(new URL('pdf.min.js', location.href).href);
    pdfjs.GlobalWorkerOptions.workerSrc = new URL('pdf.worker.min.js', location.href).href;
  }
  const src = await pdfjs.getDocument({ data: new Uint8Array(octets.slice(0)) }).promise;
  try {
    for (let p = 1; p <= src.numPages; p++) {
      etat.textContent = 'Conversion de ' + nom + ' : page ' + p + ' / ' + src.numPages;
      const page = await src.getPage(p);
      const taille = page.getViewport({ scale: 1 });
      const vue = page.getViewport({ scale: 2 });
      const c = document.createElement('canvas');
      c.width = Math.ceil(vue.width); c.height = Math.ceil(vue.height);
      const ctx = c.getContext('2d');
      ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, c.width, c.height);
      await page.render({ canvasContext: ctx, viewport: vue }).promise;
      const jpeg = await (await new Promise(r => c.toBlob(r, 'image/jpeg', 0.85))).arrayBuffer();
      const img = await doc.embedJpg(jpeg);
      doc.addPage([taille.width, taille.height]).drawImage(img, { x: 0, y: 0, width: taille.width, height: taille.height });
    }
  } finally {
    await src.destroy();
  }
}

// Une image = une page A4 (portrait ou paysage selon l'image), image centrée
function ajouterImage(doc, img) {
  const paysage = img.width > img.height;
  const [L, H] = paysage ? [841.89, 595.28] : [595.28, 841.89];
  const marge = 20;
  const e = Math.min((L - 2 * marge) / img.width, (H - 2 * marge) / img.height);
  const w = img.width * e, h = img.height * e;
  doc.addPage([L, H]).drawImage(img, { x: (L - w) / 2, y: (H - h) / 2, width: w, height: h });
}

async function fusionner() {
  if (urlFusion) { montrerFusion(); return; }
  btnFusion.disabled = true;
  try {
    if (!window.PDFLib) await chargerScript('pdf-lib.min.js');
    const { PDFDocument } = PDFLib;
    const doc = await PDFDocument.create();
    doc.setTitle(NOM_FICHIER);
    // Ouvrir le dossier complet avec la colonne des vignettes (tous navigateurs)
    doc.catalog.set(PDFLib.PDFName.of('PageMode'), PDFLib.PDFName.of('UseThumbs'));
    const ecartes = [], images = [];
    for (const [k, f] of FICHIERS.entries()) {
      etat.textContent = 'Assemblage : ' + (k + 1) + ' / ' + FICHIERS.length + ' – ' + f.nom;
      try {
        if (!f.affichable) throw new Error('format');
        const rep = await fetch(f.url, { credentials: 'same-origin' });
        if (!rep.ok) throw new Error('HTTP ' + rep.status);
        const octets = await rep.arrayBuffer();
        if (f.type === 'application/pdf') {
          let src = null;
          try { src = await PDFDocument.load(octets, { ignoreEncryption: true }); } catch (e) { src = null; }
          if (src && !src.isEncrypted) {
            const pages = await doc.copyPages(src, src.getPageIndices());
            pages.forEach(p => doc.addPage(p));
          } else {
            // PDF protégé ou mal formé : recopié page par page en images
            await ajouterEnImages(doc, octets, f.nom);
            images.push(f.nom);
          }
        } else {
          let img = null;
          try {
            if (f.type === 'image/jpeg') img = await doc.embedJpg(octets);
            if (f.type === 'image/png')  img = await doc.embedPng(octets);
          } catch (e) { img = null; }
          if (!img) img = await doc.embedJpg(await versJpeg(new Blob([octets], { type: f.type })));
          ajouterImage(doc, img);
        }
      } catch (e) {
        ecartes.push(f.nom);
      }
    }
    if (!doc.getPageCount()) throw new Error('aucune pièce n’a pu être assemblée');
    const pdf = await doc.save();
    urlFusion = URL.createObjectURL(new Blob([pdf], { type: 'application/pdf' }));
    adresseFusion = await adresseNommee(pdf);
    telecharger.href = urlFusion;
    telecharger.download = NOM_FICHIER + '.pdf';
    telecharger.hidden = false;
    etat.textContent = doc.getPageCount() + ' pages assemblées.'
      + (images.length ? ' PDF protégés, insérés en images : ' + images.join(', ') + '.' : '')
      + (ecartes.length ? ' Non incluses (à ouvrir dans la liste) : ' + ecartes.join(', ') + '.' : '');
    montrerFusion();
  } catch (e) {
    etat.textContent = 'Assemblage impossible : ' + e.message + '. Les pièces restent consultables une par une.';
  } finally {
    btnFusion.disabled = false;
  }
}

function montrerFusion() {
  courant = 'fusion';
  marquer('fusion');
  lecteur.removeAttribute('srcdoc');
  // pagemode=thumbs : colonne des vignettes ouverte (Firefox)
  const adresse = (adresseFusion || urlFusion) + '#pagemode=thumbs';
  lecteur.src = adresse;
  onglet.href = adresse;
}

btnFusion.addEventListener('click', fusionner);
if (FICHIERS.length) afficher(0);
</script>
</body>
</html>

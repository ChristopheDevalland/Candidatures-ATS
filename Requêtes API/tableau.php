<?php
// ============================================================
// Tableau de bord des lycées — candidatures en CPGE ATS
// À placer à côté de webhook.php. Adresse unique pour tous :
//   https://cmath.xyz/CandidaturesATS/tableau.php
//
// Connexion sans mot de passe : l'instructeur saisit son adresse e-mail ; si elle
// est celle d'un instructeur de la démarche, il reçoit un lien de connexion valable
// 15 minutes. Le lien mène à un bouton « Se connecter » (les antispams qui ouvrent
// les liens des e-mails pour les analyser ne consomment donc pas le lien).
// La connexion dure ce que l'instructeur a choisi dans ses réglages.
//
// Chacun ne voit que les groupes (lycées) dont il est instructeur sur la plateforme
// (sauf les adresses de 'tableau_admins' dans config.php, qui voient tous les groupes) :
//   - les instructeurs du groupe et ses propres réglages ;
//   - les dossiers que ce groupe a eus en instruction ou a décidés, avec SA décision ;
//   - les dossiers diffusés à tous les lycées (encore refusés).
// Les données viennent du registre dossiers.json, tenu à jour par webhook.php
// (toutes les 5 minutes) : cette page n'interroge pas la plateforme.
//
// Fichiers à côté du journal (hors du site) : dossiers.json (lu), sessions.json,
// connexions.json (liens envoyés), preferences.json (réglages des instructeurs),
// echanges.json (e-mails « échanges entre instructeurs » envoyés depuis cette page).
// Un dossier en instruction dans le lycée affiché : cliquer sur « En instruction » propose
// d'écrire à tous les instructeurs du groupe pour en discuter (Répondre à tous).
// Secrétariat : un instructeur peut inscrire UNE adresse de secrétariat pour son lycée
// (secretariat.json, inconnue de la plateforme ; onglet « Secrétariat »). Elle se connecte
// de la même façon et voit les dossiers du lycée, sans concertation ni e-mail d'échanges, sans
// colonne Annotation, sans dossiers diffusés, sans lien vers la plateforme ; dans pieces.php, sans le
// formulaire de la plateforme. Chaque ajout ou retrait : ligne au journal et e-mail à email_alerte et au groupe.
// La session (session.php) vaut aussi pour pieces.php, qui renvoie ici pour se connecter
// (?d=NUMÉRO : après connexion, le lien reçu mène directement au dossier).
// ============================================================

// config.php est deux niveaux plus haut : /home/devallt/config.php pour /home/devallt/cmath/CandidaturesATS/
$config = require dirname(__DIR__, 2) . '/config.php';
require __DIR__ . '/courriel.php';
require __DIR__ . '/registre.php';
require __DIR__ . '/session.php';

const VALIDITE_LIEN = 900;                 // lien de connexion : 15 minutes
const STATUTS = [
    'en_instruction'  => 'En instruction',
    'en_construction' => 'En construction',
    'accepte'         => 'Admis',
    'refuse'          => 'Refusé',
    'ls'              => 'Liste supplémentaire',
    'sans_suite'      => 'Classé sans suite',
    'reaffecte'       => 'Réaffecté',
];

$nonce = base64_encode(random_bytes(16));
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; style-src 'nonce-$nonce'; script-src 'nonce-$nonce'; connect-src 'self'; "
     . "form-action 'self'; frame-ancestors 'none'; base-uri 'none'");

// ============================================================
// Outils
// ============================================================
function h($t) { return htmlspecialchars((string)$t, ENT_QUOTES, 'UTF-8'); }

function titre_tableau() {
    global $config;
    return trim($config['titre_tableau'] ?? '') ?: 'Tableau de bord des candidatures ATS';
}

function rediriger($params = []) {
    header('Location: ' . url_tableau() . ($params ? '?' . http_build_query($params) : ''), true, 303);
    exit;
}

function page($titre, $contenu, $code = 200) {
    global $nonce;
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="fr"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width, initial-scale=1">'
       . '<meta name="robots" content="noindex, nofollow"><title>' . h($titre) . '</title>'
       . '<style nonce="' . h($nonce) . '">' . STYLE . '</style></head><body>'
       . $contenu . '</body></html>';
    exit;
}

const STYLE = <<<'CSS'
/* Style 2 : couleurs du style 1 + principes « Fluid Functionalism » transposés à la main.
   Deux couleurs de texte, six rôles typographiques, trois graisses, deux hauteurs (36/28 px),
   trois vitesses de mouvement (transform et opacity seulement), reliefs selon la profondeur, survol qui glisse. */
:root{
  /* Couleurs (celles du style 1) */
  --fond:#eef3f6;--surface:#fff;--texte:#16222c;--doux:#56656f;--ligne:#d3dde4;--accent:#0a6a86;
  --bandeau:#0c4a5e;--bandeau-texte:#fff;--bandeau-doux:#b9d6e0;--entete:#e6eef2;
  /* Première ligne des trois encadrés : orangé (réglages), vert sauge (dossiers du lycée), mauve (diffusés) */
  --entete-reglages:#d1e7cc;--entete-dossiers:#d1e7cc;--entete-diffuses:#fcdcc0;
  --ok:#17703a;--ok-fond:#dff2e6;--non:#b42318;--non-fond:#fce6e3;--ls:#8f5300;--ls-fond:#fbedd5;
  --encours:#1857b6;--encours-fond:#e1ebfb;--constr:#5d4a9e;--constr-fond:#ece8f8;--gris:#5b6670;--gris-fond:#e9edf0;
  /* Graphiques de « Mes statistiques » : bleu = vous ; orange, violet, vert, vert d'eau, jaune ; gris = les autres */
  --st-vous:#2a78d6;--st-orange:#eb6834;--st-violet:#6250d6;--st-vert:#008300;--st-aqua:#1baf7a;--st-jaune:#eda100;--st-gris:#b4b2a9;--st-bulle:#1d1c1a;--st-bulle-texte:#f7f6f2;--st-bulle-bord:transparent;
  /* Survol et sélection : une teinte de l'accent, jamais un gris inventé */
  --survol:color-mix(in srgb,var(--accent) 9%,transparent);
  --actif:color-mix(in srgb,var(--accent) 16%,transparent);
  /* Reliefs : 1 = carte posée, 2 = fenêtre au-dessus */
  --relief-1:0 1px 2px rgba(16,40,56,.06),0 2px 6px rgba(16,40,56,.05);
  --relief-2:0 4px 12px rgba(16,40,56,.10),0 18px 48px rgba(16,40,56,.18);
  /* Rôles typographiques : taille / interligne */
  --t-display:1.75rem/2.2rem;--t-titre:1.25rem/1.75rem;--t-soustitre:1rem/1.5rem;
  --t-corps:.9375rem/1.4rem;--t-legende:.8125rem/1.15rem;--t-micro:.75rem/1rem;
  --g-normal:400;--g-semi:550;--g-gras:700;
  /* Hauteurs communes */
  --h:36px;--h-compact:28px;
  /* Rayons emboîtés : intérieur = extérieur - retrait */
  --r-conteneur:14px;--r-interieur:10px;--r-petit:8px;
  /* Vitesses (entrée en ressort court, sortie plus sèche) */
  --rapide:80ms cubic-bezier(.2,0,0,1);--moyen:160ms cubic-bezier(.2,0,0,1);
  --lent:240ms cubic-bezier(.3,1.25,.5,1);--sortie:60ms ease-in;
  --police:"Inter",system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
@media (prefers-color-scheme:dark){:root{--fond:#0e1519;--surface:#151f25;--texte:#e3eaee;--doux:#9aabb6;--ligne:#2a3943;
  --accent:#5ec3df;--bandeau:#0a3846;--bandeau-texte:#f1f7f9;--bandeau-doux:#93bccb;--entete:#1a2830;
  --entete-reglages:#1d3a22;--entete-dossiers:#1d3a22;--entete-diffuses:#45290f;
  --ok:#7fd69c;--ok-fond:#163524;--non:#ff9c90;--non-fond:#3d1a17;--ls:#f6be6b;--ls-fond:#3a2a10;
  --encours:#91b8ff;--encours-fond:#1a2a47;--constr:#c3b5f5;--constr-fond:#2a2445;--gris:#a7b2ba;--gris-fond:#252f36;
  --st-vous:#3987e5;--st-orange:#d95926;--st-violet:#9085e9;--st-vert:#0ca30c;--st-aqua:#199e70;--st-jaune:#c98500;--st-gris:#6b6a64;--st-bulle:#0b0b0a;--st-bulle-texte:#f7f6f2;--st-bulle-bord:#4a4944;
  --relief-1:0 0 0 1px rgba(255,255,255,.02);--relief-2:0 18px 48px rgba(0,0,0,.55);color-scheme:dark}}
*{box-sizing:border-box}
body{font:var(--g-normal) var(--t-corps) var(--police);margin:0;padding:0 0 3em;color:var(--texte);background:var(--fond)}
.interieur,main{max-width:1240px;margin:0 auto;padding-left:max(16px,env(safe-area-inset-left,0px));
  padding-right:max(16px,env(safe-area-inset-right,0px))}
a{color:var(--accent);text-underline-offset:2px}
:focus-visible{outline:2px solid var(--accent);outline-offset:2px}
h1{font:var(--g-semi) var(--t-titre) var(--police);margin:0;text-wrap:balance}
h2{font:var(--g-semi) var(--t-soustitre) var(--police);margin:0;display:flex;flex-wrap:wrap;align-items:baseline;gap:.25em 1.2em}
.doux{color:var(--doux);font:var(--t-legende) var(--police)}
form.ligne{display:inline}

/* Apparition de la page : léger glissé (sans déplacement si l'on a demandé moins d'animations) */
@keyframes apparait{from{opacity:.4;transform:translateY(8px)}}
main>*{animation:apparait var(--lent) backwards}
main>:nth-child(2){animation-delay:30ms}main>:nth-child(3){animation-delay:60ms}main>:nth-child(n+4){animation-delay:90ms}

/* En-tête */
header{background:var(--bandeau);color:var(--bandeau-texte)}
header .interieur{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:.5em 2em;padding-block:1em}
header .qui{font:var(--t-legende) var(--police);color:var(--bandeau-doux);display:flex;flex-wrap:wrap;align-items:center;gap:.6em}
header .qui strong{color:var(--bandeau-texte);font-weight:var(--g-semi)}
header .lycee{flex-basis:100%;display:flex;align-items:center;gap:.6em}
header .lycee .etiquette{font:var(--t-legende) var(--police);color:var(--bandeau-doux)}
header .lycee select,header .lycee strong{font:var(--g-semi) var(--t-soustitre) var(--police)}
header .lycee select{background:rgba(255,255,255,.12);color:var(--bandeau-texte);border-color:rgba(255,255,255,.3)}
header .lycee select option{color:#16222c;background:#fff}
header button.discret{color:var(--bandeau-texte);border-color:rgba(255,255,255,.4)}
header button.discret:hover{background:rgba(255,255,255,.12)}

/* Champs et boutons : deux hauteurs */
button,select,input[type=email]{font:var(--g-normal) var(--t-corps) var(--police);min-height:var(--h);border-radius:var(--r-petit)}
input[type=email],select{padding:0 .7em;border:1px solid var(--ligne);background:var(--surface);color:var(--texte);
  transition:border-color var(--rapide)}
input[type=email]{width:min(100%,24em)}
input[type=email]:hover,select:hover{border-color:var(--doux)}
button{padding:0 1em;border:1px solid var(--accent);background:var(--accent);color:var(--surface);cursor:pointer;
  font-weight:var(--g-semi);transition:transform var(--rapide),background-color var(--rapide)}
button:active{transform:scale(.97)}
button.discret{background:transparent;color:var(--accent);min-height:var(--h-compact);padding:0 .8em;font-weight:var(--g-normal)}
button.discret:hover{background:var(--survol)}
#form-passage button.discret{min-height:var(--h)}

/* Pages de connexion */
.carte{width:min(34em,calc(100% - 32px));margin:4em auto;padding:1.5em;background:var(--surface);border-radius:var(--r-conteneur);
  box-shadow:var(--relief-1);border-top:4px solid var(--bandeau)}
.carte p{margin:.8em 0}
.envoi{display:flex;flex-wrap:wrap;gap:.6em}   /* champ e-mail et bouton : espacés, côte à côte ou l'un sous l'autre */
.envoi input[type=email]{flex:1 1 16em;width:auto}

/* Réglages et groupe : un encadré de relief 1 à onglets (sans JavaScript : panneaux les uns sous les autres) */
section.reglages{margin-top:1.5em;background:var(--surface);border-radius:0;padding:1em 1.2em;
  box-shadow:var(--relief-1);min-width:0}
.reglages h2{margin-bottom:.4em}
.rg-panneau+.rg-panneau{margin-top:1.4em}
.reglages.avec-onglets .rg-panneau{margin-top:0}
.reglages.avec-onglets .rg-panneau>h2{display:none}   /* le titre est celui de l'onglet */
.reglages .onglets{margin:-1em -1.2em 1em;padding:0 1.2em;background:var(--entete-reglages);border-radius:0;
  overflow-x:auto;scrollbar-width:none}
.reglages .onglets::-webkit-scrollbar{display:none}
.reglages .onglets button{white-space:nowrap;flex:none;min-height:0;height:2rem;color:color-mix(in srgb,var(--texte) 80%,transparent)}
.reglages .onglets button:hover{color:var(--texte)}
.reglages .onglets button[aria-selected=true]{color:var(--accent)}
.pastille-onglet{flex:none;width:7px;height:7px;border-radius:50%;margin-left:.45em}
.pastille-onglet[hidden]{display:none}
.pastille-onglet.rouge{background:var(--non)}
.pastille-onglet.orange{background:var(--ls)}
.reglages .onglets button{display:inline-flex;align-items:center}
.reglages .onglets button svg{flex:none;width:1.15em;height:1.15em;margin-right:.45em;opacity:.75}
.reglages .onglets button[aria-selected=true] svg{opacity:1}
/* Onglet Admin */
.admin h3{font:var(--g-semi) var(--t-corps) var(--police);margin:1.2em 0 .5em}
/* Mes statistiques (statistiques.php) : SVG dessinés côté serveur, couleurs par classes */
.st-graphe{max-width:760px;margin:0 0 2em}
.st-graphe h3{font:var(--g-semi) var(--t-corps) var(--police);margin:0}
.st-graphe .st-aide{margin:.1em 0 .5em}
.st-graphe svg{display:block;width:100%;height:auto;overflow:visible}
.st-graphe text{font:11px var(--police);fill:var(--doux)}
.st-graphe text.st-nom{font-size:12px;fill:var(--texte)}
.st-graphe text.st-valeur{font-size:12px;font-weight:var(--g-semi);fill:var(--texte)}
.st-grille{stroke:var(--ligne);stroke-width:1}
.st-bande{fill:var(--st-gris);opacity:.3}
.st-graphe polyline{fill:none;stroke-width:2;stroke-linejoin:round;stroke-linecap:round}
.st-l-vous{stroke:var(--st-vous);stroke-width:2.5}
.st-l-med{stroke:var(--st-orange);stroke-width:2;stroke-dasharray:6 4}
.st-l-max{stroke:var(--st-vert);stroke-dasharray:2 3}
.st-l-min{stroke:var(--st-vert);stroke-dasharray:2 3}
.st-survol{fill:transparent}
.st-survol:hover{fill:var(--survol)}
.st-f-vous{fill:var(--st-vous)}.st-f-autre{fill:var(--st-gris)}.st-f-orange{fill:var(--st-orange)}
.st-f-aqua{fill:var(--st-aqua)}.st-f-jaune{fill:var(--st-jaune)}
.st-graphe rect[class^="st-f-"]:hover,.st-graphe circle:hover{opacity:.8}
.st-point-vous{fill:var(--st-vous);stroke:var(--surface);stroke-width:2}
.st-point-autre{fill:var(--st-gris);opacity:.75}
.st-legende{list-style:none;display:flex;flex-wrap:wrap;gap:.3em 1.2em;margin:0 0 .5em;padding:0;font:var(--t-legende) var(--police);color:var(--doux)}
.st-legende li{display:flex;align-items:center;gap:.45em}
.st-trait{display:inline-block;width:20px;border-top:3px solid var(--st-vous)}
.st-trait.med{border-top:2px dashed var(--st-orange)}.st-trait.max{border-top:2px dotted var(--st-vert)}
.st-trait.min{border-top:2px dotted var(--st-vert)}
.st-carre,.st-rond{display:inline-block;width:11px;height:11px;border-radius:3px;background:var(--st-gris)}
.st-rond{border-radius:50%}
.st-carre.vous,.st-rond.vous{background:var(--st-vous)}.st-carre.orange{background:var(--st-orange)}
.st-carre.aqua{background:var(--st-aqua)}.st-carre.jaune{background:var(--st-jaune)}
.st-carre.bande{background:color-mix(in srgb,var(--st-gris) 45%,transparent)}
.st-bulle{position:fixed;z-index:50;pointer-events:none;max-width:min(320px,calc(100vw - 24px));padding:.5em .7em;border-radius:8px;
  background:var(--st-bulle);color:var(--st-bulle-texte);border:1px solid var(--st-bulle-bord);box-shadow:0 4px 14px rgba(0,0,0,.25);
  font:var(--t-legende) var(--police);line-height:1.45}
.st-bulle .st-b-titre{font-weight:var(--g-semi);margin-bottom:.15em}
.st-bulle .st-b-ligne{display:flex;align-items:center;gap:.5em;white-space:nowrap}
.st-bulle .st-trait{width:16px}
.st-resume{margin:.3em 0 0;font:var(--t-legende) var(--police);color:var(--doux)}
.etat-systeme{list-style:none;margin:0;padding:0;display:grid;gap:.45em}
.etat-systeme li{display:flex;gap:.6em;align-items:baseline}
.etat-systeme .voyant{flex:none;width:9px;height:9px;border-radius:50%;background:var(--gris);transform:translateY(-.05em)}
.etat-systeme .vert .voyant{background:var(--ok)}
.etat-systeme .orange .voyant{background:var(--ls)}
.etat-systeme .rouge .voyant{background:var(--non)}
.etat-systeme .rouge strong{color:var(--non)}
.journal-choix{display:flex;flex-wrap:wrap;gap:.3em 1.2em;align-items:center;margin-bottom:.5em}
.reglages .journal-choix label{display:inline-flex;flex-direction:row;align-items:center;gap:.35em;color:var(--texte)}
.journal{max-height:22rem;overflow:auto;border:1px solid var(--ligne);border-radius:var(--r-petit);padding:.5em .7em;
  font:var(--t-micro) ui-monospace,"SFMono-Regular",Menlo,Consolas,monospace;background:var(--fond)}
.journal div{white-space:pre-wrap;overflow-wrap:anywhere;padding:.1em 0}
.journal div+div{border-top:1px solid color-mix(in srgb,var(--ligne) 50%,transparent)}
.journal .anomalie{color:var(--non)}
.journal[hidden]{display:none}
.suivi-defil{box-shadow:none;border:1px solid var(--ligne);border-radius:var(--r-petit);max-height:28rem;overflow:auto}
.suivi th{cursor:default;background:var(--entete-reglages)}
.suivi th:hover{color:color-mix(in srgb,var(--texte) 80%,transparent)}
.suivi td{font:var(--t-legende) var(--police);white-space:nowrap}
.suivi td.lycee{white-space:normal;min-width:16em}
.suivi summary{cursor:pointer;font-weight:var(--g-semi)}
.suivi details ul{margin:.4em 0 .2em;padding-left:1.1em;color:var(--doux)}
.suivi .statuts{display:flex;flex-wrap:wrap;gap:.25em}
.suivi .etat{font-size:var(--t-micro)}
.a-relancer{color:var(--ls);font-weight:var(--g-semi)}
.reglages .doux.explication{margin:0 0 .9em;max-width:75em}
.explication .commun{margin:0 .4em 0 0}
.rg-panneau .message{margin:0 0 .8em}
.reglages ul.liste{margin:0;padding:0;list-style:none;display:flex;flex-direction:column}
.reglages ul.liste li{display:flex;align-items:center;gap:.6em;min-height:var(--h-compact);overflow-wrap:anywhere}
.reglages ul.liste li::before{content:"";flex:none;width:6px;height:6px;border-radius:50%;background:var(--accent)}
.instr-colonnes{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,22em),1fr));gap:1.2em 2.5em;align-items:start}
.contacter h3,.expediteur h3{font:var(--g-semi) var(--t-corps) var(--police);margin:0}
.instr-gauche{display:grid;grid-template-columns:minmax(0,1fr);gap:1.6em;min-width:0}
.expediteur p.doux{margin:.2em 0 .7em}
.expediteur .commun{margin:0 .4em 0 0}
.expediteur select{flex:1 1 16em;max-width:100%;min-width:0}
.contacter p.doux{margin:.2em 0 .7em}
.contacter label{margin-bottom:.6em}
.contacter label select{max-width:100%}
.contacter [hidden]{display:none!important}   /* les listes ont un display:flex qui l'emporterait sur hidden */
.reglages ul.collegues li{align-items:flex-start;padding:.3em 0;flex-wrap:wrap}
.reglages ul.collegues li::before{margin-top:.6em}
.reglages label #contact{align-self:flex-start}
.collegues .qui{display:flex;flex-direction:column;flex:1 1 12em;min-width:0}
.collegues .adresse{font:var(--t-legende) var(--police);color:var(--doux);overflow-wrap:anywhere}
.collegues .actions{display:flex;align-items:center;gap:.4em}
.collegues a.ecrire{color:var(--accent);padding:0 .5em}
.reglages form{display:flex;flex-wrap:wrap;align-items:flex-end;gap:.7em 1em}
.reglages label{display:flex;flex-direction:column;gap:.25em;font:var(--t-legende) var(--police);color:var(--doux)}
.reglages label select{color:var(--texte)}
.reglages .doux{flex-basis:100%;margin:.1em 0 0}
.secretariat p{margin:.3em 0}
.secretariat form{display:block;margin-top:.5em}
.reglages select.alerte{color:var(--non);font-weight:var(--g-semi)}   /* « jamais » : aucun e-mail, à activer soi-même */
.reglages select.alerte option{color:var(--texte);font-weight:var(--g-normal)}

/* Titre d'un tableau */
.titre-section{margin:2em 0 .7em}
/* Icône du tableau : pastille carrée de la couleur de son en-tête */
.titre-icone{display:inline-grid;place-items:center;width:32px;height:32px;margin-right:.6em;border-radius:var(--r-petit);
  background:var(--entete-dossiers);color:var(--texte);vertical-align:middle}
.titre-icone.diffuses{background:var(--entete-diffuses)}
.titre-icone svg{width:26px;height:26px;stroke-width:1.2}
.titre-icone.diffuses svg{width:22px;height:22px;stroke-width:1.6}
/* Explications sous un tableau : repliées, ouvertes au clic sur la ligne (triangle) */
.aide{margin:.5em 0 0;color:var(--doux);font:var(--t-legende) var(--police)}
.aide summary{display:inline-flex;align-items:center;gap:.5em;min-height:var(--h-compact);padding:0 .7em 0 .5em;margin-left:-.5em;
  border-radius:var(--r-petit);cursor:pointer;list-style:none;color:var(--accent);font-weight:var(--g-semi);transition:background-color var(--rapide)}
.aide summary::-webkit-details-marker{display:none}
.aide summary::before{content:"";flex:none;border-left:6px solid currentColor;border-block:4.5px solid transparent;transition:transform var(--rapide)}
.aide[open] summary::before{transform:rotate(90deg)}
.aide summary:hover{background:var(--survol)}
.aide p{margin:.3em 0 0}
.export,.maj{font:var(--t-legende) var(--police);color:var(--doux)}
.maj a{margin-left:.6em;text-decoration:none;white-space:nowrap;font-weight:var(--g-semi)}
.maj a:hover span{text-decoration:underline}
.maj svg{width:1.1em;height:1.1em;vertical-align:-.22em;margin-right:.2em;transition:transform var(--moyen)}
.maj a:hover svg{transform:rotate(90deg)}
.compte{display:inline-grid;place-items:center;min-width:1.7em;padding:0 .45em;border-radius:999px;
  font:var(--g-semi) var(--t-micro) var(--police);line-height:1.5;background:var(--bandeau);color:var(--bandeau-texte);
  font-variant-numeric:tabular-nums;vertical-align:.1em}

/* Synthèse par statut */
.synthese{display:flex;flex-wrap:wrap;gap:6px;margin:0 0 .8em;padding:0;list-style:none}
.synthese li{display:flex;align-items:center;gap:.4em;min-height:var(--h-compact);padding:0 .8em;border-radius:999px;
  font:var(--g-semi) var(--t-legende) var(--police)}
.synthese b{font-weight:var(--g-gras);font-variant-numeric:tabular-nums}

/* Tableaux : relief 1, pas de zébrage ni de survol par ligne (le surlignage glisse, voir .survol) */
.defil{position:relative;overflow-x:auto;background:var(--surface);border-radius:0;box-shadow:var(--relief-1)}
table{position:relative;z-index:1;border-collapse:collapse;width:100%;font:var(--t-corps) var(--police)}
th,td{text-align:left;padding:.5em .75em;vertical-align:top}
td{border-top:1px solid color-mix(in srgb,var(--ligne) 70%,transparent)}
/* Titres : 2rem de haut, comme la barre d'onglets des réglages ; fond pastel propre à chaque tableau */
th{position:sticky;top:0;z-index:2;height:2rem;background:var(--entete);cursor:pointer;user-select:none;white-space:nowrap;
  font:var(--g-semi) var(--t-legende) var(--police);color:color-mix(in srgb,var(--texte) 80%,transparent);transition:color var(--rapide)}
.defil.dossiers th{background:var(--entete-dossiers)}
.defil.diffuses th{background:var(--entete-diffuses)}
th:hover{color:var(--texte)}
th[aria-sort]{color:var(--accent)}
th[aria-sort=ascending]::after{content:" ↑"}
th[aria-sort=descending]::after{content:" ↓"}
.survol{position:absolute;left:4px;top:0;height:100px;transform-origin:0 0;border-radius:6px;background:var(--survol);
  pointer-events:none;z-index:0;opacity:0;transition:transform var(--rapide),opacity var(--rapide)}
.survol.visible{opacity:1}
td.num,td.date{white-space:nowrap;font-variant-numeric:tabular-nums}
td.num a{font-weight:var(--g-semi)}
td.nom{font-weight:var(--g-semi)}
td.annot{white-space:pre-line;min-width:12em;max-width:28em}
a.apercu{display:inline-flex;align-items:center;gap:.3em;min-height:var(--h-compact);padding:0 .65em;border-radius:var(--r-petit);
  text-decoration:none;font:var(--g-semi) var(--t-legende) var(--police);white-space:nowrap;background:var(--survol);
  transition:background-color var(--rapide)}
a.apercu:hover{background:var(--actif)}
a.apercu svg{width:1em;height:1em}
.rang{display:inline-block;padding:0 .5em;border-radius:6px;background:var(--entete);font:var(--g-semi) var(--t-legende) var(--police);line-height:1.6}
.vide{padding:1.2em;color:var(--doux)}

/* Statuts : pastilles teintées, hauteur compacte */
.statut{white-space:nowrap}
.etat{display:inline-flex;align-items:center;min-height:24px;padding:0 .7em;border-radius:999px;font:var(--g-semi) var(--t-legende) var(--police)}
.s-accepte .etat,.synthese .s-accepte{color:var(--ok);background:var(--ok-fond)}
.s-refuse .etat,.synthese .s-refuse{color:var(--non);background:var(--non-fond)}
.s-ls .etat,.synthese .s-ls{color:var(--ls);background:var(--ls-fond)}
.s-en_instruction .etat,.synthese .s-en_instruction{color:var(--encours);background:var(--encours-fond)}
.s-en_construction .etat,.synthese .s-en_construction{color:var(--constr);background:var(--constr-fond)}
.s-sans_suite .etat,.synthese .s-sans_suite,.s-reaffecte .etat,.synthese .s-reaffecte{color:var(--gris);background:var(--gris-fond)}
button.etat{border:1px solid currentColor;min-height:24px;padding:0 .7em;font-weight:var(--g-semi)}
button.etat::after{content:"›";display:inline-block;margin-left:.35em;transition:transform var(--rapide)}
button.etat:hover::after{transform:translateX(2px)}
.lance{display:block;font:var(--t-micro) var(--police);color:var(--doux);margin-top:.3em}
.pastille{display:inline-flex;align-items:center;gap:.25em;margin-left:.4em;font:var(--g-semi) var(--t-micro) var(--police);
  color:var(--doux);white-space:nowrap;vertical-align:middle}
.pastille svg,.message svg{width:1.1em;height:1.1em;vertical-align:-.2em}
.pastille.nouveau{color:var(--surface);background:var(--non);min-height:20px;padding:0 .55em;border-radius:999px}

/* Messages */
.message{padding:.65em 1em;border-radius:var(--r-interieur);background:var(--encours-fond);color:var(--texte)}
.message.erreur{background:var(--non-fond);color:var(--non)}
p.message[hidden]{display:none}   /* .nouveaux et .rappel ont un display:flex qui l’emporterait sur hidden */
.message.nouveaux{background:var(--non-fond);margin:0 0 .8em;display:flex;flex-wrap:wrap;align-items:center;gap:.4em .6em}
.message.nouveaux svg{color:var(--non);flex:none}
.message.rappel{background:var(--ls-fond);margin:0 0 .8em;display:flex;flex-wrap:wrap;align-items:center;gap:.4em .8em}
.message.rappel svg{color:var(--ls);flex:none;width:1.2em;height:1.2em}
.message.rappel .rappel-texte{flex:1 1 18em}
a.bouton{display:inline-flex;align-items:center;min-height:var(--h-compact);padding:0 .9em;border-radius:var(--r-petit);
  background:var(--ls);color:var(--surface);text-decoration:none;font-weight:var(--g-semi)}
a.bouton:hover{filter:brightness(1.08)}
.rappel-sauvegarde form{display:block;margin-top:.4em}
.rappel-sauvegarde .regle{display:flex;flex-wrap:wrap;align-items:center;gap:.3em .5em;margin:.4em 0}
.rappel-sauvegarde .regle label{display:inline;font:inherit;color:inherit}
.rappel-sauvegarde input[type=number]{width:4.5em;min-height:var(--h-compact);padding:0 .4em;border:1px solid var(--ligne);
  border-radius:var(--r-petit);background:var(--surface);color:var(--texte);font:inherit}
.rappel-sauvegarde input[type=number]:disabled{opacity:.45}
.rappel-sauvegarde .regle label.off{color:var(--doux);font:var(--t-legende) var(--police);display:inline-flex;flex-direction:row;align-items:center;gap:.3em;margin-left:.3em}
.rappel-sauvegarde .doux{margin:.5em 0 0}
.commun{font:var(--t-legende) var(--police);color:var(--ls);background:var(--ls-fond);padding:.1em .5em;border-radius:var(--r-petit);margin-left:.4em;white-space:nowrap}
.commun svg{width:1.1em;height:1.1em;vertical-align:-.22em;margin-right:.3em}
.message.nouveaux #nouveaux-texte{flex:1 1 14em}
main>.message{margin:1.2em 0 0}

/* Fenêtre d'un dossier : relief 2, ouverture en ressort */
@keyframes ouvre{from{opacity:0;transform:translateY(10px) scale(.97)}}
@keyframes voile{from{opacity:0}}
dialog{width:min(44em,calc(100vw - 32px));max-height:calc(100vh - 32px);border:0;border-radius:16px;padding:0;
  background:var(--surface);color:var(--texte);box-shadow:var(--relief-2)}
/* Grille : la fenêtre prend la hauteur de l'onglet ouvert (changement animé par onglet()) */
dialog[open]{display:grid;grid-template-columns:minmax(0,1fr);grid-template-rows:auto auto minmax(0,1fr);animation:ouvre var(--lent)}
.dd-entete{grid-row:1}.onglets{grid-row:2}dialog section{grid-row:3;grid-column:1}
#panneau-email{display:block}
dialog[open]::backdrop{background:rgba(8,30,40,.45);animation:voile var(--moyen)}
.dd-entete{display:flex;justify-content:space-between;align-items:center;gap:1em;padding:.7em .8em .7em 1.1em;
  background:var(--bandeau);color:var(--bandeau-texte);font:var(--g-semi) var(--t-soustitre) var(--police)}
button.fermer{background:none;border:0;color:var(--bandeau-texte);min-height:var(--h-compact);width:var(--h-compact);padding:0;
  border-radius:50%;font-size:1.1em}
button.fermer:hover{background:rgba(255,255,255,.14)}
.onglets{position:relative;display:flex;gap:2px;padding:6px 1.1em 0;background:var(--entete)}
.onglets button{position:relative;z-index:1;background:none;border:0;border-radius:0;color:var(--doux);min-height:var(--h);
  padding:0 .9em;font-weight:var(--g-normal);transition:color var(--rapide)}
.onglets button:hover{color:var(--texte)}
.onglets button[aria-selected=true]{color:var(--accent);font-weight:var(--g-semi)}
.onglets .indicateur{position:absolute;left:0;bottom:0;width:100px;height:3px;border-radius:3px 3px 0 0;background:var(--accent);
  transform-origin:0 0;transition:transform var(--moyen)}
.onglets[hidden]{display:none}
dialog section{padding:1em 1.1em;overflow:auto}
#panneau-concertation{display:flex;flex-direction:column;gap:.7em;min-height:0}
/* Avis pressenti : contour en pointillés (provisoire) ; décision de la plateforme : pastille pleine */
.statut button.etat.p-admis,.statut button.etat.p-ls,.statut button.etat.p-refuse{border:1.5px dashed currentColor;background:var(--surface)}
.statut .p-admis,.synthese.pressentis .p-admis,.dd-pressenti select.p-admis{color:var(--ok)}
.statut .p-ls,.synthese.pressentis .p-ls,.dd-pressenti select.p-ls{color:var(--ls)}
.statut .p-refuse,.synthese.pressentis .p-refuse,.dd-pressenti select.p-refuse{color:var(--non)}
.synthese.pressentis li{background:transparent;border:1.5px dashed currentColor}
.synthese.pressentis li[hidden]{display:none}
.synthese.pressentis li.titre{border:0;padding-left:0;color:var(--doux)}
.synthese.pressentis .p-vide{color:var(--encours)}
.synthese.pressentis li.total{border:0;background:var(--ok-fond);color:var(--ok)}
.dd-pressenti{display:flex;flex-wrap:wrap;align-items:center;gap:.4em .8em}
.dd-pressenti[hidden],.dd-pressenti-fige[hidden]{display:none}
.dd-pressenti label{font-weight:var(--g-semi)}
.dd-pressenti select{width:auto;border:1.5px dashed var(--ligne);border-radius:999px;min-height:30px;padding:0 .8em}
.dd-pressenti select.p-admis,.dd-pressenti select.p-ls,.dd-pressenti select.p-refuse{border-color:currentColor}
.dd-pressenti .doux,.dd-pressenti-fige{margin:0;font-size:var(--t-legende)}
.bulle.trace{align-self:center;max-width:90%;background:transparent;box-shadow:none;color:var(--doux);font-style:italic;
  font-size:.88em;padding:.1em .6em;border:1px dashed var(--ligne);border-radius:16px}
dialog section[hidden],#panneau-concertation[hidden],#panneau-email[hidden]{display:none}
.saisie[hidden]{display:none}
dialog section:not([hidden]){animation:voile var(--moyen)}
.fil{display:flex;flex-direction:column;gap:6px;height:min(50vh,26em);overflow-y:auto;padding:10px;border-radius:var(--r-interieur);
  background:var(--fond)}
.fil .vide{margin:auto;padding:0;text-align:center}
@keyframes bulle{from{opacity:0;transform:translateY(6px)}}
.bulle{max-width:82%;padding:.45em .8em;border-radius:16px;white-space:pre-wrap;overflow-wrap:anywhere;animation:bulle var(--moyen)}
.bulle .qui{display:block;font:var(--t-micro) var(--police);opacity:.85;margin-bottom:.15em}
.bulle.moi{align-self:flex-end;background:var(--accent);color:var(--surface);border-bottom-right-radius:4px}
.bulle.autre{align-self:flex-start;background:var(--surface);box-shadow:var(--relief-1);border-bottom-left-radius:4px}
.saisie{display:flex;gap:.5em;align-items:flex-end;margin:0}
.saisie textarea{flex:1;font:var(--t-corps) var(--police);padding:.5em .9em;border:1px solid var(--ligne);border-radius:18px;resize:vertical;
  min-height:var(--h);max-height:30vh;background:var(--surface);color:var(--texte);transition:border-color var(--rapide)}
.saisie textarea:focus{border-color:var(--accent)}
button.envoyer{width:var(--h);height:var(--h);border-radius:50%;padding:0;display:grid;place-items:center;flex:none}
button.envoyer svg{width:1.2em;height:1.2em;transition:transform var(--rapide)}
button.envoyer:hover svg{transform:translateX(2px)}
button.envoyer:disabled{opacity:.5;cursor:wait}
#dd-info{margin:0}
#dd-info.erreur{color:var(--non)}
dialog .boutons{display:flex;gap:.6em;justify-content:flex-end;margin-top:1.2em}
/* Annotation du vœu : visible hors du lycée, d'où l'en-tête orange et l'avertissement */
.dd-entete.publique{background:var(--ls);color:var(--surface)}
.dd-entete.publique button.fermer{color:var(--surface)}
.da-alerte{grid-row:2;padding:.7em 1.1em;background:var(--ls-fond);color:var(--texte);font:var(--t-legende) var(--police)}
.da-alerte p{margin:.35em 0}
#form-annotation textarea{width:100%;font:var(--t-corps) var(--police);padding:.6em .8em;border:1px solid var(--ligne);
  border-radius:var(--r-interieur);background:var(--surface);color:var(--texte);resize:vertical;min-height:6em}
#form-annotation textarea:focus{border-color:var(--accent);outline:none}
#da-info{margin:.4em 0 0}
#da-info.erreur{color:var(--non)}
button.annoter{display:inline-flex;align-items:center;gap:.35em;min-height:24px;padding:0 .7em;background:transparent;color:var(--accent);
  border:1px dashed color-mix(in srgb,var(--accent) 50%,transparent);font:var(--g-semi) var(--t-legende) var(--police);white-space:nowrap}
button.annoter:hover{background:var(--survol);border-style:solid}
button.annoter svg{width:1.05em;height:1.05em;flex:none}
button.annoter.modifier{border:0;padding:0 .3em;margin-left:.3em;vertical-align:-.15em;opacity:.6}
tr:hover button.annoter.modifier,button.annoter.modifier:focus-visible{opacity:1}
.invisible{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}

/* Moins d'animations demandé : on garde les fondus, on retire les déplacements */
@media (prefers-reduced-motion:reduce){
  main>*,.bulle,dialog[open]{animation-name:voile}
  .survol,.onglets .indicateur{transition:opacity var(--rapide)}
  button:active{transform:none}
  .maj a:hover svg,button.etat:hover::after,button.envoyer:hover svg{transform:none}}
CSS;

// ============================================================
// Session en cours
// ============================================================
$registre = lire_registre();
$sid = (string)($_COOKIE[COOKIE] ?? '');
$session = session_courante($registre);
// Dossier demandé par pieces.php avant connexion : on y revient après
$dossier_demande = max(0, (int)($_POST['d'] ?? $_GET['d'] ?? 0));
$csrf = $session ? hash_hmac('sha256', "csrf|$sid", $config['cle_secrete']) : '';
$action = $_POST['action'] ?? '';
if ($action !== '' && $session && in_array($action, ['reglages', 'deconnecter', 'echanges', 'message', 'secretariat', 'annotation', 'pressenti', 'rappel_sauvegarde', 'email_test', 'passage', 'expediteur'], true)
    && !hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
    page('Session expirée', '<div class="carte"><p>Le formulaire a expiré. <a href="' . h(url_tableau()) . '">Recharger la page</a>.</p></div>', 403);
}

// ---------- Demande d'un lien de connexion ----------
if ($action === 'demander') {
    $email = norm_email($_POST['email'] ?? '');
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    $reponse = '<div class="carte"><h1>Vérifiez votre messagerie</h1>'
             . '<p>Si <strong>' . h($email) . '</strong> est l’adresse d’un instructeur de la démarche ou d’un secrétariat de lycée, '
             . 'un lien de connexion vient de lui être envoyé. Il est valable 15 minutes.</p>'
             . '<p class="doux">Pensez à regarder dans les indésirables. Rien reçu ? '
             . '<a href="' . h(url_tableau()) . '">Recommencer</a>.</p></div>';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) page('Connexion', $reponse);

    // Limites : 3 liens par adresse et 20 par connexion internet, par quart d'heure
    $jeton = bin2hex(random_bytes(32));
    $accepte = json_modifier('connexions.json', function (&$d) use ($email, $ip, $jeton, $dossier_demande) {
        $maintenant = time();
        $d['envois'] = array_values(array_filter($d['envois'] ?? [], fn($e) => $e['t'] > $maintenant - VALIDITE_LIEN));
        $d['liens']  = array_filter($d['liens'] ?? [], fn($l) => $l['expire'] > $maintenant);
        $par_adresse = count(array_filter($d['envois'], fn($e) => $e['email'] === hash('sha256', $email)));
        $par_ip      = count(array_filter($d['envois'], fn($e) => $e['ip'] === hash('sha256', $ip)));
        $d['envois'][] = ['t' => $maintenant, 'email' => hash('sha256', $email), 'ip' => hash('sha256', $ip)];
        if ($par_adresse >= 3 || $par_ip >= 20) return false;
        $d['liens'][hash('sha256', $jeton)] = ['email' => $email, 'expire' => $maintenant + VALIDITE_LIEN,
                                               'dossier' => $dossier_demande];
        return true;
    });
    if ($accepte && groupes_de($email, $registre)) {
        $lien = url_tableau() . '?connexion=' . $jeton;
        $corps = "Bonjour,\n\n"
               . "Pour ouvrir le tableau de bord des candidatures en CPGE ATS, utilisez ce lien "
               . "(valable 15 minutes, une seule fois) :\n\n$lien\n\n"
               . "Si vous n'avez rien demandé, ignorez cet e-mail : personne ne peut se connecter sans ce lien.\n\n"
               . "Message automatique – candidatures en CPGE ATS\n";
        if (!envoyer_courriel($email, 'Candidature ATS : votre lien de connexion au tableau de bord', $corps)) {
            file_put_contents($config['journal'], date('Y-m-d H:i:s') . "  ERREUR tableau de bord : lien de connexion non envoyé à $email : "
                . $GLOBALS['erreur_courriel'] . "\n", FILE_APPEND);
        }
    }
    // Même réponse dans tous les cas : la page ne révèle pas qui est instructeur
    page('Connexion', $reponse);
}

// ---------- Lien reçu par e-mail : bouton de confirmation ----------
if (isset($_GET['connexion']) && $action === '') {
    $jeton = (string)$_GET['connexion'];
    page('Connexion', '<div class="carte"><h1>' . h(titre_tableau()) . '</h1>'
        . '<form method="post" action="' . h(url_tableau()) . '"><input type="hidden" name="action" value="connecter">'
        . '<input type="hidden" name="jeton" value="' . h($jeton) . '">'
        . '<p><button type="submit">Se connecter</button></p></form>'
        . '<p class="doux">Sur un ordinateur partagé, pensez à vous déconnecter après usage.</p></div>');
}

// ---------- Connexion ----------
if ($action === 'connecter') {
    $jeton = (string)($_POST['jeton'] ?? '');
    $email = json_modifier('connexions.json', function (&$d) use ($jeton) {
        $cle = hash('sha256', $jeton);
        $l = $d['liens'][$cle] ?? null;
        unset($d['liens'][$cle]);   // lien à usage unique
        return ($l && $l['expire'] > time()) ? $l : null;
    });
    $dossier_demande = (int)($email['dossier'] ?? 0);
    $email = $email['email'] ?? null;
    if (!$email || !groupes_de($email, $registre)) {
        page('Lien expiré', '<div class="carte"><h1>Lien expiré ou déjà utilisé</h1>'
            . '<p>Les liens de connexion sont valables 15 minutes et une seule fois.</p>'
            . '<p><a href="' . h(url_tableau()) . '">Demander un nouveau lien</a></p></div>', 403);
    }
    $duree = preferences($email)['duree'];
    $sid = bin2hex(random_bytes(32));
    // Sans durée choisie (« fermeture du navigateur ») : 12 heures au plus côté serveur
    $expire = time() + ($duree > 0 ? $duree * 86400 : 12 * 3600);
    json_modifier('sessions.json', function (&$d) use ($sid, $email, $expire) {
        $d = array_filter($d, fn($s) => $s['expire'] > time());
        $d[hash('sha256', $sid)] = ['email' => $email, 'expire' => $expire, 'debut' => time()];
    });
    noter_acces($email, true);
    poser_cookie($sid, $duree > 0 ? $expire : 0);
    if ($dossier_demande > 0) {
        header('Location: ' . lien_pieces($dossier_demande), true, 303);
        exit;
    }
    rediriger();
}

// ---------- Pas connecté : formulaire ----------
if (!$session) {
    if ($sid !== '') poser_cookie('', time() - 3600);
    page(titre_tableau(), '<div class="carte"><h1>' . h(titre_tableau()) . '</h1>'
        . ($dossier_demande > 0 ? '<p class="message">Pour ouvrir le dossier n° ' . $dossier_demande
           . ', connectez-vous : le lien reçu vous y mènera directement.</p>' : '')
        . '<p>Réservé aux instructeurs de la démarche « Candidature en CPGE ATS » et au secrétariat des lycées. '
        . 'Saisissez l’adresse e-mail avec laquelle vous instruisez les dossiers sur demarche.numerique.gouv.fr '
        . '(secrétariat : celle que les instructeurs de votre lycée ont inscrite) : '
        . 'vous recevrez un lien de connexion.</p>'
        . '<form method="post" action="' . h(url_tableau()) . '"><input type="hidden" name="action" value="demander">'
        . ($dossier_demande > 0 ? '<input type="hidden" name="d" value="' . $dossier_demande . '">' : '')
        . '<p class="envoi"><input type="email" name="email" required autocomplete="email" placeholder="prenom.nom@ac-academie.fr" aria-label="Adresse e-mail">'
        . '<button type="submit">Recevoir le lien</button></p></form></div>');
}

$email = $session['email'];
// Déjà connecté et un dossier demandé (page de connexion ouverte avant) : on y va
if ($action === '' && $dossier_demande > 0) {
    header('Location: ' . lien_pieces($dossier_demande), true, 303);
    exit;
}

// ---------- Déconnexion ----------
if ($action === 'deconnecter') {
    json_modifier('sessions.json', function (&$d) use ($sid) { unset($d[hash('sha256', $sid)]); });
    poser_cookie('', time() - 3600);
    page('Déconnecté', '<div class="carte"><h1>Vous êtes déconnecté</h1>'
        . '<p><a href="' . h(url_tableau()) . '">Se reconnecter</a></p></div>');
}

// ---------- Réglages ----------
if ($action === 'reglages') {
    $duree = (int)($_POST['duree'] ?? DUREE_DEFAUT);
    $frequence = (string)($_POST['frequence'] ?? FREQUENCE_DEFAUT);
    if (!array_key_exists($duree, DUREES)) $duree = DUREE_DEFAUT;
    if (!isset(FREQUENCES[$frequence])) $frequence = FREQUENCE_DEFAUT;
    json_modifier('preferences.json', function (&$d) use ($email, $duree, $frequence) {
        $avant = $d[norm_email($email)] ?? [];
        // Contact par des collègues : seulement dans le formulaire des instructeurs (sinon réglage gardé)
        $contact = isset($_POST['contact']) ? $_POST['contact'] === 'oui' : !empty($avant['contact']);
        $d[norm_email($email)] = ['duree' => $duree, 'frequence' => $frequence, 'contact' => $contact, 'modifie' => date('c'),
            // date du dernier changement de fréquence (point de départ des récapitulatifs par semaine ou par mois)
            'frequence_le' => ($avant['frequence'] ?? FREQUENCE_DEFAUT) === $frequence ? ($avant['frequence_le'] ?? '') : date('c')];
    });
    // La nouvelle durée s'applique tout de suite à la connexion en cours
    $expire = ($duree > 0 ? $session['debut'] + $duree * 86400 : min($session['expire'], time() + 12 * 3600));
    if ($expire <= time()) $expire = time() + 3600;
    json_modifier('sessions.json', function (&$d) use ($sid, $expire) {
        if (isset($d[hash('sha256', $sid)])) $d[hash('sha256', $sid)]['expire'] = $expire;
    });
    poser_cookie($sid, $duree > 0 ? $expire : 0);
    rediriger(['g' => (int)($_POST['g'] ?? 0), 'enregistre' => 1]);
}

// ============================================================
// Tableau de bord
// ============================================================
$groupes = groupes_de($email, $registre);
$g = (int)($_GET['g'] ?? 0);
if (!isset($groupes[$g])) $g = array_key_first($groupes);
$groupe = $registre['groupes'][$g];
$prefs = preferences($email);
// Secrétariat du lycée affiché : vue réduite (ni concertation, ni annotation, ni dossiers diffusés)
$secretariat = (roles_de($email, $registre)[$g] ?? '') === 'secretariat';
$secretaire = secretariat()[$g] ?? null;   // adresse de secrétariat inscrite pour ce lycée
// Administrateur ('tableau_admins') : onglet « Admin » (admin.php)
$admin = est_admin($email);
if ($admin) require_once __DIR__ . '/admin.php';

// Collègues des autres lycées qui acceptent d'être contactés (onglet Instructeurs, instructeurs seulement) :
// [groupe => [label, [adresses]]], par ordre alphabétique des lycées. Les autres adresses ne sont jamais envoyées.
$collegues = [];
if (!$secretariat) {
    $prefs_tous = json_lire('preferences.json');
    foreach ($registre['groupes'] as $n => $gr) {
        if ((int)$n === $g) continue;
        $ok = array_values(array_filter($gr['instructeurs'] ?? [], fn($i) => norm_email($i) !== norm_email($email)
            && !empty($prefs_tous[norm_email($i)]['contact'])));
        sort($ok);
        $collegues[(int)$n] = [(string)$gr['label'], $ok];
    }
    $cle_lycee = fn($t) => strtr(mb_strtolower($t, 'UTF-8'), ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'à' => 'a', 'â' => 'a', 'î' => 'i', 'ô' => 'o', 'û' => 'u', 'ç' => 'c']);
    uasort($collegues, fn($a, $b) => strcmp($cle_lycee($a[0]), $cle_lycee($b[0])));
}

// E-mail de test (administrateurs) : envoyé à l'adresse connectée, comme une notification
if ($action === 'email_test') {
    if (!$admin) page('Accès refusé', '<div class="carte"><p>Réservé aux administrateurs.</p></div>', 403);
    rediriger(['g' => $g, 'email_test' => admin_email_test($email) ? 'ok' : 'echec']);
}

// Passage du script lancé à la main (administrateurs) : attend la fin, puis rouvre l'onglet Admin
if ($action === 'passage') {
    if (!$admin) page('Accès refusé', '<div class="carte"><p>Réservé aux administrateurs.</p></div>', 403);
    $r = admin_passage($email, ($_POST['relecture'] ?? '') === '1');
    rediriger(['g' => $g, 'passage' => $r['ok'] ? 'ok' : 'echec', 'duree' => $r['duree']]);
}

// Sauvegarde du site : ?sauvegarde_site=1 (administrateurs ; scripts + données, secrets masqués)
if (isset($_GET['sauvegarde_site'])) {
    if (!$admin) page('Accès refusé', '<div class="carte"><p>Réservé aux administrateurs.</p></div>', 403);
    $r = admin_sauvegarde_site();
    file_put_contents($config['journal'], date('Y-m-d H:i:s') . "  Tableau de bord : sauvegarde du site par $email ({$r['fichiers']} fichiers, "
        . round($r['taille'] / 1048576, 1) . ' Mo' . ($r['erreurs'] ? ', ' . count($r['erreurs']) . ' fichier(s) non sauvegardé(s), à vérifier' : '') . ")\n", FILE_APPEND);
    exit;
}

// Dossier sur demarche.numerique.gouv.fr (page instructeur ; accessible seulement au groupe qui l'a)
function lien_plateforme($num) {
    global $config;
    return 'https://demarche.numerique.gouv.fr/procedures/' . (int)$config['demarche_number'] . '/suivis/dossiers/' . (int)$num;
}

// Date affichée : décision, sinon arrivée dans le groupe, sinon dépôt du dossier
function date_passage($d, $p) { return $p['date'] ?: ($p['arrivee'] ?: ($d['depot'] ?? null)); }

// Annotation privée du vœu où figure ce lycée (vide si le rang est inconnu)
function annotation_passage($d, $p) {
    return $p['rang'] ? ($d['annot_voeux'][$p['rang'] - 1] ?? '') : '';
}

function date_fr($iso) { return $iso ? date('d/m/Y', strtotime($iso)) : ''; }
function cle_date($iso) { return $iso ? date('Y-m-d H:i', strtotime($iso)) : ''; }

// Dossiers du groupe : dernier passage du dossier dans ce groupe, s'il y a été instruit
// ou s'il y est actuellement (y compris en construction)
$lignes = [];
foreach ($registre['dossiers'] as $d) {
    $passage = null;
    foreach ($d['passages'] as $p) if ((int)$p['groupe'] === $g && passage_visible($p)) $passage = $p;
    if (!$passage) continue;
    $lignes[] = ['d' => $d, 'p' => $passage];
}
// Ordre initial : date décroissante (décision, sinon arrivée, sinon dépôt), puis nom
usort($lignes, fn($a, $b) => strcmp(cle_date(date_passage($b['d'], $b['p'])), cle_date(date_passage($a['d'], $a['p'])))
    ?: strcmp(mb_strtolower($a['d']['nom'] . ' ' . $a['d']['prenom']), mb_strtolower($b['d']['nom'] . ' ' . $b['d']['prenom'])));

// Dossiers diffusés à tous et encore refusés (un dossier diffusé puis accepté n'y figure plus)
$diffuses = array_filter($registre['dossiers'], fn($d) => !empty($d['diffusion']) && $d['etat'] === 'refuse');
uasort($diffuses, fn($a, $b) => strcmp($b['diffusion'], $a['diffusion']));

// Vœux refusés des diffusés : la ville seule (libellé « VILLE - Lycée … »), le libellé complet en bulle d'aide.
// Une ville qui a plusieurs ATS dans le registre (ex. PARIS) garde le libellé complet pour rester sans ambiguïté.
function ville_ats($label) {
    $p = preg_split('/\s+[-–]\s+/u', trim($label), 2);
    return count($p) === 2 ? $p[0] : trim($label);
}
$villes_ats = array_count_values(array_map(fn($g) => mb_strtolower(ville_ats($g['label'] ?? ''), 'UTF-8'), $registre['groupes'] ?? []));
function nom_court_ats($v) {
    global $villes_ats;
    return ($villes_ats[mb_strtolower(ville_ats($v), 'UTF-8')] ?? 1) > 1 ? $v : ville_ats($v);
}
function voeux_refuses_courts($voeux) {
    return implode(' ; ', array_map('nom_court_ats', $voeux));
}
// Annotation d'un dossier diffusé : celles que les lycées ont écrites pour leur vœu (« VILLE : texte », dans
// l'ordre des vœux ; la fenêtre d'annotation annonce au dernier vœu qu'elle sera visible de tous les lycées).
// Une ligne par annotation. (L'annotation « Diffusion à toutes les ATS » de la plateforme a été abandonnée le 17/12/2026.)
function annotations_diffuse($d) {
    $lignes = [];
    foreach ($d['annot_voeux'] ?? [] as $i => $texte) {
        $texte = trim((string)$texte);
        if ($texte === '') continue;
        $v = trim((string)($d['voeux'][$i] ?? ''));
        $lignes[] = ($v !== '' ? nom_court_ats($v) . ' : ' : '') . $texte;
    }
    return implode("\n", $lignes);
}

$titres_infos = array_keys($config['champs_recap'] ?? []);

// ============================================================
// Secrétariat du lycée : une adresse, inscrite ou retirée par un instructeur du groupe
// ============================================================
if ($action === 'secretariat') {
    if ($secretariat) rediriger(['g' => $g]);
    $nouvelle = isset($_POST['retirer']) ? '' : norm_email($_POST['adresse'] ?? '');
    if ($nouvelle !== '' && !filter_var($nouvelle, FILTER_VALIDATE_EMAIL)) rediriger(['g' => $g, 'secretariat' => 'invalide']);
    if ($nouvelle !== '' && in_array($nouvelle, array_map('norm_email', $groupe['instructeurs']), true)) {
        rediriger(['g' => $g, 'secretariat' => 'instructeur']);
    }
    $ancienne = json_modifier('secretariat.json', function (&$s) use ($g, $nouvelle, $email) {
        $avant = norm_email($s[$g]['email'] ?? '');
        if ($nouvelle === '') unset($s[$g]);
        elseif ($nouvelle !== $avant) $s[$g] = ['email' => $nouvelle, 'par' => norm_email($email), 'le' => date('c')];
        return $avant;
    });
    if ($ancienne === $nouvelle) rediriger(['g' => $g]);

    $lycee = $groupe['label'];
    $quoi = $nouvelle === '' ? "a retiré l'adresse de secrétariat $ancienne"
          : "a inscrit $nouvelle comme adresse de secrétariat" . ($ancienne !== '' ? " (à la place de $ancienne)" : '');
    file_put_contents($config['journal'], date('Y-m-d H:i:s') . "  Tableau de bord : $email $quoi pour $lycee\n", FILE_APPEND);

    // Alerte : à email_alerte et aux instructeurs du groupe ; accueil : à la nouvelle adresse
    $sujet = "Candidature ATS : secrétariat de $lycee " . ($nouvelle === '' ? 'retiré' : 'modifié');
    $corps = "Bonjour,\n\n$email $quoi pour le lycée $lycee, dans le tableau de bord des candidatures.\n\n"
           . ($nouvelle !== ''
              ? "Cette adresse peut désormais se connecter au tableau de bord : elle voit les dossiers du lycée et ouvre "
                . "leurs pièces (sans concertation, sans annotations, sans le formulaire de la plateforme ni les dossiers "
                . "diffusés à tous les lycées). Elle peut recevoir les e-mails d'admission, de refus et de liste "
                . "supplémentaire, après les avoir activés dans ses réglages.\n\n"
              : "Cette adresse n'a plus accès au tableau de bord.\n\n")
           . "Si ce changement n'est pas voulu, corrigez-le dans le tableau de bord (onglet « Secrétariat » de l'encadré des réglages) :\n"
           . url_tableau() . '?g=' . $g . "\n\nMessage automatique – candidatures en CPGE ATS\n";
    $alerte = array_values(array_unique(array_filter(array_merge(
        [norm_email($config['email_alerte'] ?? '')], array_map('norm_email', $groupe['instructeurs'])))));
    $accueil = "Bonjour,\n\n$email, instructeur du lycée $lycee, a inscrit votre adresse comme secrétariat du lycée "
             . "dans le tableau de bord des candidatures en CPGE ATS.\n\n"
             . "Vous y trouverez les dossiers de candidature du lycée, les décisions et les pièces des dossiers. "
             . "Pour vous connecter, saisissez votre adresse sur cette page : un lien de connexion vous sera envoyé.\n"
             . url_tableau() . "\n\nPour recevoir un e-mail à chaque admission, refus ou mise en liste supplémentaire (ou un "
             . "récapitulatif), choisissez la fréquence dans « Mes réglages » : aucun e-mail n'est envoyé tant que "
             . "vous ne l'avez pas activé.\n\nMessage automatique – candidatures en CPGE ATS\n";
    $test = ($config['notifications_test'] ?? $config['recap_test'] ?? false) ? trim($config['email_alerte'] ?? '') : '';
    $envois = [[$alerte, $sujet, $corps]];
    if ($nouvelle !== '') $envois[] = [[$nouvelle], "Candidature ATS : accès au tableau de bord de $lycee", $accueil];
    foreach ($envois as [$a, $suj, $txt]) {
        $ok = $test !== ''
            ? envoyer_courriel($test, "[TEST] $suj", '[TEST – destinataires prévus : ' . implode(', ', $a) . "]\n\n" . $txt)
            : envoyer_courriel($a, $suj, $txt);
        if (!$ok) file_put_contents($config['journal'], date('Y-m-d H:i:s') . "  ERREUR tableau de bord : e-mail « $suj » non envoyé : "
            . $GLOBALS['erreur_courriel'] . "\n", FILE_APPEND);
    }
    rediriger(['g' => $g, 'secretariat' => $nouvelle === '' ? 'retire' : 'inscrit']);
}

// ============================================================
// « Échanges entre instructeurs » : e-mail à tous les instructeurs du groupe
// sur un dossier en instruction chez lui (bouton sur « En instruction »)
// ============================================================
// Envois déjà faits : echanges.json { "n°|groupe": [{le, par}, …] }
$echanges = json_lire('echanges.json');

// Dossier actuellement en instruction dans ce groupe ?
function en_instruction_ici($p) { return !empty($p['actuel']) && $p['statut'] === 'en_instruction'; }

// ============================================================
// Concertation : conversation des instructeurs du lycée sur un dossier (concertations.json,
// une conversation par dossier ET par lycée ; fonctions communes dans session.php).
// Écriture tant que le dossier est en instruction chez ce lycée, puis lecture seule.
//   GET  ?g=N&concertation=NUMÉRO          -> messages (JSON), marqués comme vus
//   POST ?g=N  action=message, dossier, texte, csrf -> ajoute le message, renvoie les messages
// Les collègues sont prévenus par webhook.php (annoncer_concertations) selon leurs réglages d'e-mails.
// ============================================================
$concertations = json_lire('concertations.json');
$lus = json_lire('lus.json')[norm_email($email)] ?? [];

function ligne_dossier($lignes, $num) {
    foreach ($lignes as $l) if ((int)$l['d']['numero'] === (int)$num) return $l;
    return null;
}
function json_sortie($donnees, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($donnees, JSON_UNESCAPED_UNICODE);
    exit;
}
function reponse_concertation($num, $g, $ecriture, $erreur = '') {
    global $email, $lignes;
    $cle = cle_concertation($num, $g);
    $messages = json_lire('concertations.json')[$cle]['messages'] ?? [];
    json_modifier('lus.json', function (&$l) use ($email, $cle, $messages) { $l[norm_email($email)][$cle] = count($messages); });
    // Décision prise sur la plateforme : dernière ligne du fil (lecture seule)
    $p = ligne_dossier($lignes, $num)['p'] ?? null;
    $decision = ($p && !$ecriture && in_array($p['statut'], ['accepte', 'refuse', 'ls'], true))
        ? 'Décision prise sur la plateforme : ' . STATUTS[$p['statut']] . ($p['date'] ? ' · ' . date('d/m/Y à H:i', strtotime($p['date'])) : '')
        : '';
    json_sortie(['ok' => $erreur === '', 'erreur' => $erreur, 'ecriture' => $ecriture,
        'pressenti' => pressenti_actuel($messages), 'decision' => $decision,
        'messages' => array_map(function ($m) use ($email) {
            $moi = norm_email($m['par']) === norm_email($email);
            $r = ['qui' => nom_instructeur($m['par']), 'moi' => $moi, 'le' => date('d/m/Y à H:i', strtotime($m['le'])), 'texte' => $m['texte']];
            if (est_trace($m)) { $r['trace'] = texte_trace($m, $moi ? 'Vous' : null); $r['pressenti'] = (string)$m['pressenti']; }
            return $r;
        }, $messages)]);
}
// Ajoute un message ou une trace à la concertation, et purge les conversations sans rien de neuf depuis 6 mois
function ajouter_concertation($cle, $entree) {
    json_modifier('concertations.json', function (&$c) use ($cle, $entree) {
        $c[$cle]['messages'][] = $entree;
        foreach ($c as $k => $x) {
            $ms = $x['messages'] ?? [];
            $fin = $ms ? end($ms) : null;
            if (!$fin || strtotime($fin['le']) < time() - 183 * 86400) unset($c[$k]);
        }
    });
}
// Bulle d'aide de la pastille : nombre de messages et début du dernier (traces d'avis pressenti exclues)
// Bulle d'aide de l'étiquette d'un avis pressenti
function titre_pressenti($messages) {
    $t = null;
    foreach ($messages as $m) if (est_trace($m)) $t = $m;
    if (!$t || $t['pressenti'] === '') return '';
    return 'En instruction — pressenti ' . PRESSENTIS[$t['pressenti']] . ' (par ' . nom_instructeur($t['par']) . ', le '
         . date('d/m/Y', strtotime($t['le'])) . ') : provisoire, rien n’est envoyé au candidat.';
}
function resume_concertation($messages) {
    $messages = messages_reels($messages);
    if (!$messages) return 'Concertation : aucun message (seulement un avis pressenti).';
    $fin = end($messages);
    $extrait = preg_replace('/\s+/u', ' ', $fin['texte']);
    if (mb_strlen($extrait, 'UTF-8') > 90) $extrait = rtrim(mb_substr($extrait, 0, 90, 'UTF-8')) . '…';
    return 'Concertation : ' . count($messages) . ' message' . (count($messages) > 1 ? 's' : '') . '. Dernier : '
         . nom_instructeur($fin['par']) . ', le ' . date('d/m/Y à H:i', strtotime($fin['le'])) . ' — « ' . $extrait . ' »';
}

if (isset($_GET['concertation']) || $action === 'message' || $action === 'pressenti') {
    if ($secretariat) json_sortie(['ok' => false, 'erreur' => 'La concertation est réservée aux instructeurs.', 'messages' => []], 403);
    $num = (int)($_GET['concertation'] ?? $_POST['dossier'] ?? 0);
    $ligne = ligne_dossier($lignes, $num);
    if (!$ligne) json_sortie(['ok' => false, 'erreur' => 'Ce dossier n’est pas visible dans ce lycée.', 'messages' => []], 403);
    $ecriture = en_instruction_ici($ligne['p']);
    if ($action === 'message') {
        $texte = trim(str_replace(["\r\n", "\r"], "\n", (string)($_POST['texte'] ?? '')));
        if (!$ecriture) reponse_concertation($num, $g, false, 'Ce dossier n’est plus en instruction dans votre lycée : la concertation est en lecture seule.');
        if ($texte === '') reponse_concertation($num, $g, true, 'Message vide : rien n’a été envoyé.');
        if (mb_strlen($texte, 'UTF-8') > CONCERTATION_MAX) {
            reponse_concertation($num, $g, true, 'Message trop long (' . CONCERTATION_MAX . ' caractères au plus) : rien n’a été envoyé.');
        }
        ajouter_concertation(cle_concertation($num, $g), ['par' => norm_email($email), 'le' => date('c'), 'texte' => $texte]);
    }
    // Avis pressenti : seulement tant que le dossier est en instruction dans ce lycée
    if ($action === 'pressenti') {
        $valeur = (string)($_POST['valeur'] ?? '');
        if (!$ecriture) reponse_concertation($num, $g, false, 'Ce dossier n’est plus en instruction dans votre lycée : l’avis pressenti ne peut plus être modifié.');
        if ($valeur !== '' && !isset(PRESSENTIS[$valeur])) reponse_concertation($num, $g, true, 'Avis inconnu : rien n’a été enregistré.');
        $cle = cle_concertation($num, $g);
        $avant = pressenti_actuel(json_lire('concertations.json')[$cle]['messages'] ?? []);
        if ($valeur !== $avant) {
            ajouter_concertation($cle, ['par' => norm_email($email), 'le' => date('c'), 'texte' => '', 'pressenti' => $valeur, 'avant' => $avant]);
        }
    }
    reponse_concertation($num, $g, $ecriture);
}

// ============================================================
// Annotation du vœu (« Vœu 1 », « Vœu 2 », « Vœu 3 » : annotations privées de la plateforme)
// remplie depuis le tableau de bord : POST ?g=N action=annotation, dossier, texte, csrf -> JSON.
// Instructeurs seulement, tant que le dossier est dans ce lycée (la plateforme n'accepte
// l'écriture que par un instructeur du groupe qui a le dossier). Écrite au nom de l'instructeur
// connecté (premier instructeur du groupe pour un administrateur du tableau de bord).
// Visible des lycées suivants (et de tous si le dossier est diffusé) : ce n'est pas la concertation.
// ============================================================
const ANNOTATION_MAX = 2000;

// Annotation modifiable ici ? (dossier actuellement dans ce lycée, rang du vœu connu)
function annotation_modifiable($p) {
    global $secretariat, $config;
    return !$secretariat && !empty($p['actuel']) && $p['rang'] && isset(($config['annotations_voeux'] ?? [])[$p['rang'] - 1]);
}

// Dernier vœu distinct du candidat ? (après un refus, le dossier ne va plus dans aucun autre lycée)
function dernier_voeu($d, $p, $label) {
    $ici = mb_strtolower(trim($label), 'UTF-8');
    foreach (array_slice($d['voeux'] ?? [], (int)$p['rang']) as $v) {
        $v = mb_strtolower(trim((string)$v), 'UTF-8');
        if ($v !== '' && $v !== $ici) return false;
    }
    return true;
}

function api_tableau($query, $variables = []) {
    global $config;
    $ch = curl_init('https://demarche.numerique.gouv.fr/api/v2/graphql');
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $config['api_token']],
        CURLOPT_POSTFIELDS => json_encode(['query' => $query, 'variables' => (object)$variables]),
    ]);
    $reponse = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $data = $reponse === false ? null : json_decode($reponse, true);
    if ($code !== 200 || !is_array($data) || !empty($data['errors'])) {
        throw new Exception('la plateforme a répondu ' . ($reponse === false ? 'rien' : "($code) " . substr((string)$reponse, 0, 300)));
    }
    return $data['data'];
}

if ($action === 'annotation') {
    $num = (int)($_POST['dossier'] ?? 0);
    $ligne = ligne_dossier($lignes, $num);
    if (!$ligne || !annotation_modifiable($ligne['p'])) {
        json_sortie(['ok' => false, 'erreur' => 'Cette annotation ne peut pas être modifiée depuis votre lycée : le dossier n’y est plus.'], 403);
    }
    $texte = trim(str_replace(["\r\n", "\r"], "\n", (string)($_POST['texte'] ?? '')));
    if (mb_strlen($texte, 'UTF-8') > ANNOTATION_MAX) {
        json_sortie(['ok' => false, 'erreur' => 'Texte trop long (' . ANNOTATION_MAX . ' caractères au plus) : rien n’a été enregistré.']);
    }
    $p = $ligne['p'];
    $libelle = $config['annotations_voeux'][$p['rang'] - 1];
    try {
        $r = api_tableau('query($demarche: Int!, $n: Int!) {
            demarche(number: $demarche) {
                groupeInstructeurs { number instructeurs { id email } }
                activeRevision { annotationDescriptors { id label type } } }
            dossier(number: $n) { id state groupeInstructeur { number } } }',
            ['demarche' => (int)$config['demarche_number'], 'n' => $num]);
        $dossier = $r['dossier'] ?? null;
        if (!$dossier || (int)$dossier['groupeInstructeur']['number'] !== $g) {
            json_sortie(['ok' => false, 'erreur' => 'Le dossier n’est plus dans votre lycée sur la plateforme : rien n’a été enregistré.']);
        }
        $champ = null;
        foreach ($r['demarche']['activeRevision']['annotationDescriptors'] ?? [] as $a) {
            if (mb_strtolower(trim($a['label']), 'UTF-8') === mb_strtolower(trim($libelle), 'UTF-8')) $champ = $a;
        }
        if (!$champ) throw new Exception("annotation privée « $libelle » introuvable dans la démarche");
        $instructeurs = [];
        foreach ($r['demarche']['groupeInstructeurs'] as $gi) if ((int)$gi['number'] === $g) $instructeurs = $gi['instructeurs'];
        if (!$instructeurs) throw new Exception('aucun instructeur dans le groupe');
        $auteur = $instructeurs[0]['id'];
        foreach ($instructeurs as $i) if (norm_email($i['email']) === norm_email($email)) $auteur = $i['id'];
        // Texte court : une seule ligne
        $type = $champ['type'] === 'textarea' ? 'textarea' : 'text';
        $valeur = $type === 'text' ? preg_replace('/\s*\n\s*/u', ' / ', $texte) : $texte;
        $m = api_tableau('mutation($input: DossierModifierAnnotationsInput!) { dossierModifierAnnotations(input: $input) { errors { message } } }',
            ['input' => ['dossierId' => $dossier['id'], 'instructeurId' => $auteur,
                         'annotations' => [['id' => $champ['id'], 'value' => [$type => $valeur]]]]]);
        if (!empty($m['dossierModifierAnnotations']['errors'])) {
            throw new Exception(json_encode($m['dossierModifierAnnotations']['errors'], JSON_UNESCAPED_UNICODE));
        }
    } catch (Throwable $e) {
        file_put_contents($config['journal'], date('Y-m-d H:i:s') . "  ERREUR tableau de bord : annotation « $libelle » du dossier $num non enregistrée ($email) : "
            . $e->getMessage() . "\n", FILE_APPEND);
        json_sortie(['ok' => false, 'erreur' => 'La plateforme n’a pas accepté l’annotation. Réessayez plus tard ; l’incident est noté dans le journal.']);
    }
    // Registre mis à jour tout de suite (le passage suivant de webhook.php relira le dossier de toute façon)
    $reg = lire_registre();
    if (isset($reg['dossiers'][$num])) {
        $reg['dossiers'][$num]['annot_voeux'][$p['rang'] - 1] = $valeur;
        $f = fichier_registre();
        $json = json_encode($reg, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json !== false && file_put_contents("$f.tableau", $json, LOCK_EX) !== false) rename("$f.tableau", $f);
    }
    file_put_contents($config['journal'], date('Y-m-d H:i:s') . "  Tableau de bord : annotation « $libelle » du dossier $num "
        . ($valeur === '' ? 'effacée' : 'modifiée') . " par $email ({$groupe['label']})\n", FILE_APPEND);
    json_sortie(['ok' => true, 'texte' => $valeur]);
}

// Messages non lus de ce lycée (pastilles, compteur, titre de l'onglet)
$nonlus_total = 0;
$nonlus_dossiers = 0;
foreach ($secretariat ? [] : $lignes as ['d' => $d]) {
    $cle = cle_concertation($d['numero'], $g);
    $n = messages_non_lus($concertations[$cle]['messages'] ?? [], $lus[$cle] ?? 0, $email);
    $nonlus_total += $n;
    if ($n) $nonlus_dossiers++;
}

if ($action === 'echanges') {
    if ($secretariat) rediriger(['g' => $g]);
    $num = (int)($_POST['dossier'] ?? 0);
    $ligne = null;
    foreach ($lignes as $l) if ((int)$l['d']['numero'] === $num) $ligne = $l;
    if (!$ligne || !en_instruction_ici($ligne['p'])) rediriger(['g' => $g, 'echanges' => 'non']);
    ['d' => $d, 'p' => $p] = $ligne;

    $destinataires = array_values(array_unique(array_map('norm_email', $groupe['instructeurs'])));
    $candidat = trim($d['prenom'] . ' ' . $d['nom']);
    $sujet = "Dossier n° {$d['numero']} – $candidat : en instruction, échanges entre instructeurs ({$groupe['label']})";
    $champs = ['N°' => $d['numero'], 'Nom' => $d['nom'], 'Prénom' => $d['prenom']];
    foreach ($titres_infos as $t) $champs[$t] = $d['infos'][$t] ?? '';
    $champs['Vœu'] = $p['rang'] ? 'n° ' . (int)$p['rang'] : '–';
    $champs['Décision'] = STATUTS[$p['statut']];
    $champs['Annotation'] = annotation_passage($d, $p);
    $champs['Date'] = date_fr(date_passage($d, $p));
    $texte_ligne = '';
    foreach ($champs as $t => $v) {
        $v = trim(preg_replace('/\R+/u', ' / ', (string)$v));
        $texte_ligne .= "  $t : " . ($v !== '' ? $v : '–') . "\n";
    }
    $corps = "Bonjour,\n\n"
           . "Le dossier de $candidat est en instruction au lycée {$groupe['label']} : "
           . "les discussions entre instructeurs peuvent commencer.\n\n"
           . "Pour que tout le monde suive, utilisez « Répondre à tous » pour chaque réponse.\n\n"
           . $texte_ligne
           . "\nDossier sur la plateforme :\n" . lien_plateforme($d['numero']) . "\n"
           . "\nPièces du dossier (connexion au tableau de bord) :\n" . lien_pieces($d['numero']) . "\n\n"
           . "Échanges lancés depuis le tableau de bord par $email.\n"
           . "Tableau de bord : " . url_tableau() . '?g=' . $g . "\n\n"
           . "Message automatique – candidatures en CPGE ATS\n";
    // Mode test (notifications_test) : seulement à email_alerte, comme les autres notifications
    $test = ($config['notifications_test'] ?? $config['recap_test'] ?? false) ? trim($config['email_alerte'] ?? '') : '';
    $ok = $test !== ''
        ? envoyer_courriel($test, "[TEST] $sujet", '[TEST – destinataires prévus : ' . implode(', ', $destinataires) . "]\n\n" . $corps)
        // Instructeurs en destinataires visibles et en Reply-To : « Répondre à tous » atteint toute l'équipe,
        // pas la boîte d'envoi
        : envoyer_courriel($destinataires, $sujet, $corps, [], false, $destinataires);
    $journal = date('Y-m-d H:i:s') . '  ' . ($ok
        ? "Tableau de bord : échanges lancés par $email sur le dossier $num ({$groupe['label']}, "
          . count($destinataires) . ' instructeurs' . ($test !== '' ? ', mode test' : '') . ')'
        : "ERREUR tableau de bord : e-mail d'échanges non envoyé (dossier $num, {$groupe['label']}) : " . $GLOBALS['erreur_courriel']);
    file_put_contents($config['journal'], "$journal\n", FILE_APPEND);
    if (!$ok) rediriger(['g' => $g, 'echanges' => 'erreur']);
    json_modifier('echanges.json', function (&$e) use ($num, $g, $email) {
        $e["$num|$g"][] = ['le' => date('c'), 'par' => $email];
    });
    rediriger(['g' => $g, 'echanges' => $num]);
}

// ============================================================
// Sauvegarde : dossiers concernés et rappel (avant l'actualisation, qui en tient compte)
// ============================================================
const STATUTS_SAUVEGARDE = ['accepte' => 'Admis', 'refuse' => 'Refusé', 'ls' => 'LS'];
$a_sauvegarder = array_values(array_filter($lignes, fn($l) => isset(STATUTS_SAUVEGARDE[$l['p']['statut']])));

// ============================================================
// Rappel de sauvegarde (sauvegardes.json, par lycée) :
//   { groupe: { derniere: {le, par, n, contenu: ["n°|statut|date", …]},
//               rappel: {dossiers, dossiers_actif, jours, jours_actif, le, par} } }
// « derniere » : dernière sauvegarde ZIP envoyée jusqu'au bout. Un dossier décidé est « non sauvegardé »
// s'il n'y figure pas avec la même décision (ex. LS devenu accepté). Bandeau aux instructeurs quand
// au moins 'dossiers' dossiers ne sont pas sauvegardés, ou quand le plus ancien attend depuis plus de
// 'jours' jours. Réglage commun au lycée, modifiable par tout instructeur (défauts dans config.php).
// ============================================================
function cle_sauvegarde($l) { return (int)$l['d']['numero'] . '|' . $l['p']['statut'] . '|' . ($l['p']['date'] ?? ''); }

function rappel_sauvegarde_reglage($s) {
    global $config;
    $r = $s['rappel'] ?? [];
    return [
        'dossiers'       => max(1, (int)($r['dossiers'] ?? $config['rappel_sauvegarde_dossiers'] ?? 10)),
        'dossiers_actif' => (bool)($r['dossiers_actif'] ?? true),
        'jours'          => max(1, (int)($r['jours'] ?? $config['rappel_sauvegarde_jours'] ?? 14)),
        'jours_actif'    => (bool)($r['jours_actif'] ?? true),
        'le'             => $r['le'] ?? null,
        'par'            => $r['par'] ?? null,
    ];
}

$sauvegarde_lycee = json_lire('sauvegardes.json')[$g] ?? [];
$reglage_rappel = rappel_sauvegarde_reglage($sauvegarde_lycee);
$deja_sauves = array_flip($sauvegarde_lycee['derniere']['contenu'] ?? []);
$non_sauves = array_values(array_filter($a_sauvegarder, fn($l) => !isset($deja_sauves[cle_sauvegarde($l)])));
$plus_ancien = null;   // date de décision du plus ancien dossier non sauvegardé
foreach ($non_sauves as $l) {
    $t = strtotime($l['p']['date'] ?: date_passage($l['d'], $l['p']) ?: 'now');
    if ($plus_ancien === null || $t < $plus_ancien) $plus_ancien = $t;
}
$attente_jours = $plus_ancien === null ? 0 : (int)floor((time() - $plus_ancien) / 86400);
$rappel = !$secretariat && $non_sauves && (
       ($reglage_rappel['dossiers_actif'] && count($non_sauves) >= $reglage_rappel['dossiers'])
    || ($reglage_rappel['jours_actif'] && $attente_jours >= $reglage_rappel['jours']));

// ============================================================
// Expéditeur des messages au candidat envoyés par le script (expediteurs.json, réglage commun au lycée)
// ============================================================
if ($action === 'expediteur') {
    if ($secretariat) rediriger(['g' => $g]);
    $choix = norm_email($_POST['expediteur'] ?? '');
    if ($choix !== '' && !in_array($choix, array_map('norm_email', $groupe['instructeurs']), true)) rediriger(['g' => $g]);
    $avant = json_modifier('expediteurs.json', function (&$e) use ($g, $choix, $email) {
        $avant = norm_email($e[$g]['email'] ?? '');
        if ($choix === '') unset($e[$g]);
        elseif ($choix !== $avant) $e[$g] = ['email' => $choix, 'par' => norm_email($email), 'le' => date('c')];
        return $avant;
    });
    if ($avant !== $choix) {
        $decrire = fn($a) => $a === '' ? 'automatique' : $a;
        file_put_contents($config['journal'], date('Y-m-d H:i:s') . "  Tableau de bord : $email a changé l'expéditeur des messages "
            . "au candidat de {$groupe['label']} (" . $decrire($avant) . ' -> ' . $decrire($choix) . ")\n", FILE_APPEND);
    }
    rediriger(['g' => $g, 'expediteur' => 'enregistre']);
}

if ($action === 'rappel_sauvegarde') {
    if ($secretariat) rediriger(['g' => $g]);
    $nouveau = [
        'dossiers'       => min(500, max(1, (int)($_POST['dossiers'] ?? $reglage_rappel['dossiers']))),
        'dossiers_actif' => empty($_POST['dossiers_off']),
        'jours'          => min(365, max(1, (int)($_POST['jours'] ?? $reglage_rappel['jours']))),
        'jours_actif'    => empty($_POST['jours_off']),
    ];
    $avant = array_intersect_key($reglage_rappel, $nouveau);
    if ($avant != $nouveau) {
        json_modifier('sauvegardes.json', function (&$s) use ($g, $nouveau, $email) {
            $s[$g]['rappel'] = $nouveau + ['le' => date('c'), 'par' => norm_email($email)];
        });
        $decrire = fn($r) => 'dossiers : ' . ($r['dossiers_actif'] ? $r['dossiers'] : 'désactivé')
                           . ', jours : ' . ($r['jours_actif'] ? $r['jours'] : 'désactivé');
        file_put_contents($config['journal'], date('Y-m-d H:i:s') . "  Tableau de bord : $email a changé le rappel de sauvegarde de "
            . "{$groupe['label']} (" . $decrire($avant) . ' -> ' . $decrire($nouveau) . ")\n", FILE_APPEND);
    }
    rediriger(['g' => $g, 'rappel' => 'enregistre']);
}

// ============================================================
// Actualisation automatique : ?g=N&maj=1 (appelé chaque minute par la page quand l'onglet est visible)
// Empreinte de ce que la page affiche : la page ne se recharge que si elle change (le registre,
// lui, change de date à chaque passage de webhook.php, même sans nouveauté).
// ============================================================
function texte_maj() {
    global $registre;
    return 'Données mises à jour le ' . date('d/m/Y à H:i', strtotime($registre['maj'] ?: 'now'));
}
$signature = md5(json_encode([
    $lignes, $secretariat ? [] : array_keys($diffuses), $secretariat ? [] : array_map('annotations_diffuse', $diffuses),
    $groupe['instructeurs'], $secretaire, $collegues, $secretariat ? null : (json_lire('expediteurs.json')[$g] ?? null),
    // rappel de sauvegarde (une sauvegarde faite dans un autre onglet fait disparaître le bandeau)
    $secretariat ? [] : [$sauvegarde_lycee, $rappel],
    // concertation : nombre de messages et non-lus de chaque dossier, échanges par e-mail
    $secretariat ? [] : array_map(function ($l) use ($g, $concertations, $lus, $email, $echanges) {
        $cle = cle_concertation($l['d']['numero'], $g);
        $m = $concertations[$cle]['messages'] ?? [];
        return [count($m), messages_non_lus($m, $lus[$cle] ?? 0, $email), count($echanges[$cle] ?? [])];
    }, $lignes),
]));
if (isset($_GET['maj'])) json_sortie(['signature' => $signature, 'maj' => texte_maj()]);

// ============================================================
// Export des tableaux : ?export=csv|ods&table=dossiers|diffuses&g=N
// ============================================================
// Cellule : texte, ou ['date' => 'AAAA-MM-JJ'] / ['nombre' => n] / ['lien' => adresse, 'texte' => …]
// (lien cliquable dans le .ods ; dans le CSV : 'nombre' s'il est donné, sinon l'adresse)
function cellule_date($iso) { return $iso ? ['date' => date('Y-m-d', strtotime($iso))] : ''; }

// Fichier ZIP sans compression (format des fichiers .ods), sans dépendre de l'extension zip de PHP
function zip_stocke($fichiers) {
    $corps = ''; $central = ''; $n = 0;
    $t = getdate();
    $heure = ($t['hours'] << 11) | ($t['minutes'] << 5) | intdiv($t['seconds'], 2);
    $jour  = (($t['year'] - 1980) << 9) | ($t['mon'] << 5) | $t['mday'];
    foreach ($fichiers as $nom => $contenu) {
        $crc = crc32($contenu); $taille = strlen($contenu); $pos = strlen($corps);
        $commun = pack('vvvvVVVvv', 0x0800, 0, $heure, $jour, $crc, $taille, $taille, strlen($nom), 0);
        $corps   .= pack('Vv', 0x04034b50, 20) . $commun . $nom . $contenu;
        $central .= pack('Vvv', 0x02014b50, 20, 20) . $commun . pack('vvvVV', 0, 0, 0, 0, $pos) . $nom;
        $n++;
    }
    return $corps . $central . pack('VvvvvVVv', 0x06054b50, 0, 0, $n, $n, strlen($central), strlen($corps), 0);
}

function xml($t) { return htmlspecialchars((string)$t, ENT_QUOTES | ENT_XML1, 'UTF-8'); }

function ods($titre, $entetes, $lignes) {
    $x = '<?xml version="1.0" encoding="UTF-8"?>'
       . '<office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" '
       . 'xmlns:style="urn:oasis:names:tc:opendocument:xmlns:style:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0" '
       . 'xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0" xmlns:fo="urn:oasis:names:tc:opendocument:xmlns:xsl-fo-compatible:1.0" '
       . 'xmlns:number="urn:oasis:names:tc:opendocument:xmlns:datastyle:1.0" xmlns:xlink="http://www.w3.org/1999/xlink" office:version="1.2">'
       . '<office:automatic-styles>'
       . '<number:date-style style:name="N1"><number:day number:style="long"/><number:text>/</number:text>'
       . '<number:month number:style="long"/><number:text>/</number:text><number:year number:style="long"/></number:date-style>'
       . '<style:style style:name="col" style:family="table-column"><style:table-column-properties style:column-width="4cm"/></style:style>'
       . '<style:style style:name="titre" style:family="table-cell"><style:text-properties fo:font-weight="bold"/></style:style>'
       . '<style:style style:name="date" style:family="table-cell" style:data-style-name="N1"/>'
       . '</office:automatic-styles><office:body><office:spreadsheet>'
       . '<table:table table:name="' . xml(mb_substr(preg_replace('~[\[\]*?:/\\\']~u', ' ', $titre), 0, 31)) . '">'
       . '<table:table-column table:style-name="col" table:number-columns-repeated="' . count($entetes) . '"/>'
       . '<table:table-header-rows><table:table-row>';
    foreach ($entetes as $e) $x .= '<table:table-cell table:style-name="titre" office:value-type="string"><text:p>' . xml($e) . '</text:p></table:table-cell>';
    $x .= '</table:table-row></table:table-header-rows>';
    foreach ($lignes as $l) {
        $x .= '<table:table-row>';
        foreach ($l as $c) {
            if (is_array($c) && isset($c['date'])) {
                $x .= '<table:table-cell table:style-name="date" office:value-type="date" office:date-value="' . xml($c['date']) . '"><text:p>'
                    . xml(date('d/m/Y', strtotime($c['date']))) . '</text:p></table:table-cell>';
            } elseif (is_array($c) && isset($c['lien'])) {
                $x .= '<table:table-cell office:value-type="string"><text:p><text:a xlink:type="simple" xlink:href="'
                    . xml($c['lien']) . '">' . xml($c['texte'] ?? $c['lien']) . '</text:a></text:p></table:table-cell>';
            } elseif (is_array($c) && isset($c['nombre'])) {
                $x .= '<table:table-cell office:value-type="float" office:value="' . (0 + $c['nombre']) . '"><text:p>' . xml($c['nombre']) . '</text:p></table:table-cell>';
            } elseif ((string)$c === '') {
                $x .= '<table:table-cell/>';
            } else {
                // Un paragraphe par ligne (annotations sur plusieurs lignes)
                $x .= '<table:table-cell office:value-type="string">'
                    . implode('', array_map(fn($ligne) => '<text:p>' . xml($ligne) . '</text:p>', preg_split('/\R/u', (string)$c)))
                    . '</table:table-cell>';
            }
        }
        $x .= '</table:table-row>';
    }
    $x .= '</table:table></office:spreadsheet></office:body></office:document-content>';
    $manifest = '<?xml version="1.0" encoding="UTF-8"?>'
       . '<manifest:manifest xmlns:manifest="urn:oasis:names:tc:opendocument:xmlns:manifest:1.0" manifest:version="1.2">'
       . '<manifest:file-entry manifest:full-path="/" manifest:media-type="application/vnd.oasis.opendocument.spreadsheet"/>'
       . '<manifest:file-entry manifest:full-path="content.xml" manifest:media-type="text/xml"/>'
       . '</manifest:manifest>';
    // « mimetype » en premier et non compressé : exigé par le format OpenDocument
    return zip_stocke(['mimetype' => 'application/vnd.oasis.opendocument.spreadsheet',
                       'META-INF/manifest.xml' => $manifest, 'content.xml' => $x]);
}

function csv($entetes, $lignes) {
    // Séparateur « ; » et marque UTF-8 : ouverture directe dans Excel en français et dans LibreOffice
    $f = fopen('php://temp', 'w+');
    fwrite($f, "\xEF\xBB\xBF");
    fputcsv($f, $entetes, ';', '"', '');
    foreach ($lignes as $l) {
        fputcsv($f, array_map(fn($c) => is_array($c) ? (isset($c['date']) ? date('d/m/Y', strtotime($c['date'])) : ($c['nombre'] ?? $c['lien'])) : $c, $l), ';', '"', '');
    }
    rewind($f);
    return stream_get_contents($f);
}

// Lignes du tableau « Dossiers de votre lycée » pour l'export (et liste.csv de la sauvegarde)
function export_dossiers($lignes, $entetes) {
    global $secretariat, $titres_infos, $concertations, $g;
    $sortie = [];
    // Secrétariat : ni annotation, ni lien vers la plateforme (pas de compte)
    $entetes = array_merge($entetes, $secretariat ? ['Vœu n°', 'Décision', 'Date'] : ['Vœu n°', 'Décision', 'Pressenti', 'Annotation', 'Date']);
    foreach ($lignes as ['d' => $d, 'p' => $p]) {
        // N° : lien vers la plateforme (cellule texte ; les n° ayant tous le même nombre de chiffres, le tri reste juste)
        $l = [$secretariat ? ['nombre' => (int)$d['numero']]
              : ['lien' => lien_plateforme($d['numero']), 'texte' => (string)(int)$d['numero'], 'nombre' => (int)$d['numero']],
              ['lien' => lien_pieces($d['numero']), 'texte' => 'Ouvrir'], $d['nom'], $d['prenom']];
        foreach ($titres_infos as $t) $l[] = $d['infos'][$t] ?? '';
        $l[] = $p['rang'] ? ['nombre' => (int)$p['rang']] : '';
        $l[] = STATUTS[$p['statut']] ?? $p['statut'];
        if (!$secretariat) {
            // Avis pressenti : seulement tant que le dossier est en instruction dans ce lycée (comme à l'écran)
            $v = en_instruction_ici($p) ? pressenti_actuel($concertations[cle_concertation($d['numero'], $g)]['messages'] ?? []) : '';
            $l[] = $v ? PRESSENTIS[$v] : '';
            $l[] = annotation_passage($d, $p);
        }
        $l[] = cellule_date(date_passage($d, $p));
        $sortie[] = $l;
    }
    return [$entetes, $sortie];
}

$export = (string)($_GET['export'] ?? '');
if (in_array($export, ['csv', 'ods'], true)) {
    $table = ($_GET['table'] ?? '') === 'diffuses' ? 'diffuses' : 'dossiers';
    if ($secretariat && $table === 'diffuses') page('Accès refusé', '<div class="carte"><p>Réservé aux instructeurs.</p></div>', 403);
    $entetes = array_merge(['N°', 'Aperçu', 'Nom', 'Prénom'], $titres_infos);
    $sortie = [];
    if ($table === 'dossiers') {
        [$entetes, $sortie] = export_dossiers($lignes, $entetes);
        $titre = 'Dossiers ' . $groupe['label'];
    } else {
        $entetes = array_merge($entetes, ['Vœux refusés', 'Annotation', 'Diffusé le']);
        foreach ($diffuses as $d) {
            // N° : lien vers la plateforme (cellule texte ; les n° ayant tous le même nombre de chiffres, le tri reste juste)
            $l = [['lien' => lien_plateforme($d['numero']), 'texte' => (string)(int)$d['numero'], 'nombre' => (int)$d['numero']],
                  ['lien' => lien_pieces($d['numero']), 'texte' => 'Ouvrir'], $d['nom'], $d['prenom']];
            foreach ($titres_infos as $t) $l[] = $d['infos'][$t] ?? '';
            $l[] = implode(' ; ', array_unique(array_filter($d['voeux'])));
            $l[] = annotations_diffuse($d);
            $l[] = cellule_date($d['diffusion']);
            $sortie[] = $l;
        }
        $titre = 'Dossiers diffusés';
    }
    $nom = trim(preg_replace('~[\\/:*?"<>|]+~u', ' ', "Candidatures ATS - $titre - " . date('Y-m-d'))) . ".$export";
    $contenu = $export === 'ods' ? ods($titre, $entetes, $sortie) : csv($entetes, $sortie);
    header('Content-Type: ' . ($export === 'ods' ? 'application/vnd.oasis.opendocument.spreadsheet' : 'text/csv; charset=utf-8'));
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^\x20-\x7e]|"/', '_', $nom)
         . '"; filename*=UTF-8\'\'' . rawurlencode($nom));
    header('Content-Length: ' . strlen($contenu));
    echo $contenu;
    exit;
}

// ============================================================
// Sauvegarde ZIP : ?sauvegarde=1&g=N (instructeurs seulement ; sauvegarde.php)
// Dossiers acceptés, refusés ou en LS par ce lycée : pièces, fiche, formulaire, concertation.
// ============================================================

if (isset($_GET['sauvegarde'])) {
    if ($secretariat) page('Accès refusé', '<div class="carte"><p>La sauvegarde des dossiers est réservée aux instructeurs.</p></div>', 403);
    if (!$a_sauvegarder) rediriger(['g' => $g]);
    // Une seule sauvegarde à la fois sur le serveur (double clic, plusieurs lycées en même temps)
    $verrou = fopen(fichier_donnees('sauvegarde.lock'), 'c');
    if (!$verrou || !flock($verrou, LOCK_EX | LOCK_NB)) {
        page('Sauvegarde en cours', '<div class="carte"><h1>Une sauvegarde est déjà en cours</h1>'
            . '<p>Une autre sauvegarde est en préparation (peut-être la vôtre, après un double clic). '
            . 'Attendez qu’elle soit terminée, puis réessayez.</p>'
            . '<p><a href="' . h(url_tableau() . '?g=' . $g) . '">Retour au tableau de bord</a></p></div>', 409);
    }
    require_once __DIR__ . '/fiche.php';
    require_once __DIR__ . '/sauvegarde.php';

    // Répertoire de chaque dossier : « Admis Prénom Nom » (n° ajouté si deux candidats ont le même nom)
    $pris = [];
    $dossiers = [];
    foreach ($a_sauvegarder as ['d' => $d, 'p' => $p]) {
        $rep = nom_sur(STATUTS_SAUVEGARDE[$p['statut']] . ' ' . $d['prenom'] . ' ' . $d['nom'], 100);
        if (isset($pris[mb_strtolower($rep, 'UTF-8')])) $rep .= ' ' . (int)$d['numero'];
        $pris[mb_strtolower($rep, 'UTF-8')] = true;
        $dossiers[] = [$d, $p, $rep];
    }
    // liste.csv : colonnes de l'export, plus le répertoire de chaque dossier
    [$entetes, $sortie] = export_dossiers($a_sauvegarder, array_merge(['N°', 'Aperçu', 'Nom', 'Prénom'], $titres_infos));
    foreach ($sortie as $k => $l) $sortie[$k][] = $dossiers[$k][2];
    $csv = csv(array_merge($entetes, ['Répertoire dans la sauvegarde']), $sortie);

    $nom_zip = nom_sur($groupe['label'] . ' - ' . date('Y-m-d'), 150) . '.zip';
    $debut = time();
    file_put_contents($config['journal'], date('Y-m-d H:i:s') . "  Tableau de bord : sauvegarde de {$groupe['label']} lancée par $email ("
        . count($dossiers) . " dossiers)\n", FILE_APPEND);
    $r = envoyer_sauvegarde($nom_zip, $g, $groupe['label'], $dossiers, $csv);
    file_put_contents($config['journal'], date('Y-m-d H:i:s') . "  Tableau de bord : sauvegarde de {$groupe['label']} "
        . ($r['interrompue'] ? 'INTERROMPUE par le navigateur' : 'terminée') . ' en ' . (time() - $debut) . ' s, '
        . round($r['taille'] / 1048576, 1) . ' Mo' . (!empty($r['erreurs']) ? ", {$r['erreurs']} fichier(s) manquant(s) (voir erreurs.txt du ZIP)" : '')
        . "\n", FILE_APPEND);
    // Sauvegarde complète envoyée jusqu'au bout : elle sert de référence au rappel de sauvegarde
    if (!$r['interrompue']) {
        $contenu = array_map('cle_sauvegarde', $a_sauvegarder);
        json_modifier('sauvegardes.json', function (&$s) use ($g, $email, $contenu) {
            $s[$g]['derniere'] = ['le' => date('c'), 'par' => norm_email($email), 'n' => count($contenu), 'contenu' => $contenu];
        });
    }
    flock($verrou, LOCK_UN);
    exit;
}

// Liens « Exporter : tableur (.ods) · CSV » à côté du titre d'un tableau
function liens_export($g, $table, $donnees) {
    if (!$donnees) return '';
    $url = fn($f) => h(url_tableau() . '?' . http_build_query(['g' => $g, 'export' => $f, 'table' => $table]));
    return ' <span class="export">Exporter : <a href="' . $url('ods') . '">tableur (.ods)</a> · '
         . '<a href="' . $url('csv') . '">CSV</a></span>';
}

// « Sauvegarder : tous les dossiers » : ZIP des dossiers acceptés, refusés ou en LS (instructeurs)
function lien_sauvegarde($g, $n) {
    if (!$n) return '';
    return ' <span class="export">Sauvegarder : <a href="' . h(url_tableau() . '?' . http_build_query(['g' => $g, 'sauvegarde' => 1]))
         . '" id="lien-sauvegarde" class="lancer-sauvegarde" title="Fichier ZIP : pour chacun des ' . $n . ' dossiers admis, refusés ou en LS, '
         . 'la fiche, le formulaire complet, les pièces jointes et la concertation. Peut prendre plusieurs minutes.">tous les dossiers</a></span>';
}

const ICONE_BULLE = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" '
    . 'stroke-linejoin="round" aria-hidden="true"><path d="M21 11.5a8.5 8.5 0 0 1-12.4 7.6L3.5 20.5l1.4-4.8A8.5 8.5 0 1 1 21 11.5z"/></svg>';
const ICONE_APERCU = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" '
    . 'stroke-linejoin="round" aria-hidden="true"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/>'
    . '<path d="M14 3v5h5M9 13h6M9 17h4"/></svg>';
const ICONE_CRAYON = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" '
    . 'stroke-linejoin="round" aria-hidden="true"><path d="M4 20h4L19 9l-4-4L4 16z"/><path d="M13.5 6.5l4 4"/></svg>';
const ICONE_ALERTE = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" '
    . 'stroke-linejoin="round" aria-hidden="true"><path d="M12 3.5 2.5 20h19z"/><path d="M12 10v4.5M12 17.5v.01"/></svg>';
const ICONE_ENVOYER = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" '
    . 'stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>';

// Icônes des onglets (clés de $onglets) et des titres des deux tableaux
const ICONES_TITRES = [
    'vous' => '<path d="M4 7h9M19 7h1M4 17h1M11 17h9"/><circle cx="16" cy="7" r="3"/><circle cx="8" cy="17" r="3"/>',   // curseurs de réglage
    'instructeurs' => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0M16 4.8a3.5 3.5 0 0 1 0 6.4M18 14.2a6.5 6.5 0 0 1 3.5 5.8"/>',   // groupe de personnes
    'statistiques' => '<path d="M3 20.5h18M6.5 16.5v-5M12 16.5v-12M17.5 16.5v-8"/>',   // histogramme
    'sauvegarde' => '<path d="M3 4h18v5H3zM5 9v11h14V9M10 13h4"/>',   // boîte d’archives
    'secretariat' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3.5 7l8.5 6.5L20.5 7"/>',   // enveloppe
    'admin' => '<path d="M12 3l8 3v6c0 4.5-3.2 7.8-8 9-4.8-1.2-8-4.5-8-9V6z"/><path d="M8.8 12l2.3 2.3 4.2-4.4"/>',   // bouclier
    'dossiers' => '<path d="M5.6 10.2L12 3.8l6.4 6.4M8.9 6.9H4L1.2 10.2h4.4M15.1 6.9H20l2.8 3.3h-4.4M2.8 10.2v10.3M21.2 10.2v10.3M1.2 20.5h21.6M9.4 20.5v-5.2h5.2v5.2M12 15.3v5.2"/><circle cx="12" cy="10.2" r="2.3"/><path fill="currentColor" stroke="none" d="M4.9 12.5h2.3v2.3H4.9zM4.9 16.2h2.3v2.3H4.9zM16.8 12.5h2.3v2.3h-2.3zM16.8 16.2h2.3v2.3h-2.3z"/><path d="M12 9v1.3l-.8.8"/>',   // lycée : horloge, deux ailes, quatre fenêtres
    'diffuses' => '<path d="M4 10v4h3l9 4.5v-13L7 10zM8 14.5l1.2 5h2.6l-1-3.8M19.5 9.5a4 4 0 0 1 0 5"/>',   // porte-voix
];
function icone_titre($cle) {
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" '
         . 'stroke-linejoin="round" aria-hidden="true">' . (ICONES_TITRES[$cle] ?? '') . '</svg>';
}

// « Données mises à jour le … » à côté des liens d'export de chaque tableau (actualisée par la page)
function maj_tableau($g) {
    return ' <span class="maj" title="La page se met à jour toute seule quand de nouvelles données arrivent">' . h(texte_maj()) . '</span>';
}

noter_acces($email);   // suivi des lycées (onglet Admin), au plus une fois par heure
ob_start();
?>
<header><div class="interieur">
  <h1><?= h(titre_tableau()) ?></h1>
  <div class="qui"><?= $secretariat ? 'Secrétariat' : 'Instructeur' ?> <strong><?= h($email) ?></strong>
    <form class="ligne" method="post" action="<?= h(url_tableau()) ?>">
      <input type="hidden" name="action" value="deconnecter"><input type="hidden" name="csrf" value="<?= h($csrf) ?>">
      <button type="submit" class="discret">Se déconnecter</button>
    </form>
  </div>
  <div class="lycee"><span class="etiquette">Lycée</span>
    <?php if (count($groupes) > 1): ?>
    <form class="ligne" method="get" action="<?= h(url_tableau()) ?>" id="choix-groupe">
      <select name="g" aria-label="Lycée">
        <?php foreach ($groupes as $num => $label): ?>
        <option value="<?= $num ?>"<?= $num === $g ? ' selected' : '' ?>><?= h($label) ?></option>
        <?php endforeach ?>
      </select>
      <noscript><button type="submit" class="discret">Afficher</button></noscript>
    </form>
    <?php else: ?>
    <strong><?= h($groupe['label']) ?></strong>
    <?php endif ?>
  </div>
</div></header>
<main>
  <?php $retour = (string)($_GET['echanges'] ?? ''); if ($retour === 'erreur'): ?>
  <p class="message erreur">L’e-mail n’a pas pu être envoyé. Réessayez plus tard ; l’incident est noté dans le journal.</p>
  <?php elseif ($retour === 'non'): ?>
  <p class="message erreur">Ce dossier n’est plus en instruction dans votre lycée : aucun e-mail envoyé.</p>
  <?php elseif ((int)$retour > 0): ?>
  <p class="message">E-mail envoyé aux instructeurs de <?= h($groupe['label']) ?> pour le dossier n° <?= (int)$retour ?>.</p>
  <?php endif ?>
  <?php
    // Encadré à onglets : Mes réglages, Secrétariat, Sauvegarde (instructeurs), Instructeurs.
    // Après un formulaire, la page rouvre l'onglet du formulaire envoyé (sinon : dernier onglet choisi).
    $retour_secretariat = (string)($_GET['secretariat'] ?? '');
    $onglet_retour = !empty($_GET['enregistre']) ? 'vous'
                   : ($retour_secretariat !== '' ? 'secretariat'
                   : (($_GET['rappel'] ?? '') === 'enregistre' ? 'sauvegarde'
                   : (($_GET['expediteur'] ?? '') === 'enregistre' ? 'instructeurs'
                   : (isset($_GET['email_test']) || isset($_GET['passage']) ? 'admin' : ''))));
    // Ordre des onglets (choisi par Chris le 06/12/2026) : Mes réglages, Instructeurs, Mes statistiques, Sauvegarde,
    // Secrétariat, Admin ; le secrétariat n'a ni statistiques ni sauvegarde
    $onglets = ['vous' => 'Mes réglages', 'instructeurs' => 'Instructeurs (' . count($groupe['instructeurs']) . ')'];
    if (!$secretariat) {
        // Mes statistiques (instructeurs) : le lycée comparé aux autres, autres lycées anonymes
        require_once __DIR__ . '/statistiques.php';
        $onglets['statistiques'] = 'Mes statistiques';
        $onglets['sauvegarde'] = 'Sauvegarde';
    }
    $onglets['secretariat'] = 'Secrétariat';
    if ($admin) {
        $onglets['admin'] = 'Admin';
        [$etat_systeme, $etat_pire] = admin_etat($registre);
        [$journal_lignes, $journal_anomalies] = admin_journal();
        $suivi = admin_suivi_lycees($registre);
    }
    $pastilles = ['vous' => $prefs['frequence'] === 'jamais' ? 'rouge' : '', 'sauvegarde' => $rappel ? 'orange' : '',
                  'admin' => $admin && $etat_pire !== 'vert' ? $etat_pire : ''];
    $titres_pastilles = ['rouge' => 'Aucun e-mail : fréquence sur « jamais »', 'orange' => 'Des dossiers décidés ne sont pas sauvegardés'];
    $titres_admin = ['rouge' => 'Anomalie du système : voir l’onglet Admin', 'orange' => 'Point à vérifier : voir l’onglet Admin'];
  ?>
  <section class="reglages" id="reglages" data-retour="<?= h($onglet_retour) ?>">
    <div class="onglets" role="tablist" id="rg-onglets" aria-label="Réglages et groupe" hidden>
      <?php foreach ($onglets as $k => $t): $p = $pastilles[$k] ?? ''; ?>
      <button type="button" role="tab" id="rg-onglet-<?= $k ?>" aria-controls="rg-<?= $k ?>" aria-selected="false" tabindex="-1" data-onglet="<?= $k ?>"><?= icone_titre($k) . h($t) ?><span class="pastille-onglet <?= $p ?>"<?= $p ? ' title="' . h(($k === 'admin' ? $titres_admin : $titres_pastilles)[$p]) . '"' : ' hidden' ?>></span></button>
      <?php endforeach ?>
    </div>

    <div class="rg-panneau" id="rg-vous" role="tabpanel" aria-labelledby="rg-onglet-vous">
      <h2>Mes réglages</h2>
      <p class="doux explication">Ces réglages sont les vôtres, pour tous vos lycées. Récapitulatifs envoyés vers
        <?= h(heure_quotidien()) ?> (par semaine : le <?= h(JOURS[jour_hebdomadaire()]) ?> ; par mois : le 1er),
        seulement s’il y a du nouveau. « Jamais » (au départ) : vous ne recevez aucun e-mail, le tableau de bord reste à jour.
        <?php if (!$secretariat): ?>Contact : si vous répondez « Oui », votre nom et votre adresse sont proposés aux instructeurs
        des autres lycées dans leur onglet « Instructeurs » ; « Non » (au départ) : vous n’y figurez pas.<?php endif ?></p>
      <?php if (!empty($_GET['enregistre'])): ?><p class="message">Réglages enregistrés.</p><?php endif ?>
      <form method="post" action="<?= h(url_tableau()) ?>">
        <input type="hidden" name="action" value="reglages"><input type="hidden" name="csrf" value="<?= h($csrf) ?>">
        <input type="hidden" name="g" value="<?= $g ?>">
        <label>E-mails :
          <select name="frequence" id="frequence"<?= $prefs['frequence'] === 'jamais' ? ' class="alerte"' : '' ?>>
            <?php foreach (FREQUENCES as $k => $t): ?>
            <option value="<?= h($k) ?>"<?= $k === $prefs['frequence'] ? ' selected' : '' ?>><?= h($t) ?></option>
            <?php endforeach ?>
          </select>
        </label>
        <label>Rester connecté :
          <select name="duree">
            <?php foreach (DUREES as $k => $t): ?>
            <option value="<?= $k ?>"<?= $k === $prefs['duree'] ? ' selected' : '' ?>><?= h($t) ?></option>
            <?php endforeach ?>
          </select>
        </label>
        <?php if (!$secretariat): ?>
        <label>Acceptez-vous d’être contacté<br>par des collègues d’autres lycées ?
          <select name="contact" id="contact">
            <option value="non"<?= $prefs['contact'] ? '' : ' selected' ?>>Non</option>
            <option value="oui"<?= $prefs['contact'] ? ' selected' : '' ?>>Oui</option>
          </select>
        </label>
        <?php endif ?>
        <button type="submit">Enregistrer</button>
      </form>
    </div>

    <div class="rg-panneau secretariat" id="rg-secretariat" role="tabpanel" aria-labelledby="rg-onglet-secretariat">
      <h2>Secrétariat</h2>
      <?php if (!$secretariat): ?>
      <p class="doux explication">Une adresse par lycée, pour la gestion administrative (courriers d’acceptation, de refus, de liste supplémentaire).
        Elle voit les dossiers du lycée et leurs pièces, mais ni la concertation, ni les annotations, ni le formulaire
        de la plateforme, ni les dossiers diffusés ; elle peut recevoir les e-mails d’acceptation, de refus et de LS (à activer dans ses réglages).
        Chaque changement est signalé par e-mail aux instructeurs du lycée.</p>
      <?php else: ?>
      <p class="doux explication">Adresse de secrétariat du lycée, inscrite par un instructeur.</p>
      <?php endif ?>
      <?php if ($retour_secretariat === 'inscrit'): ?>
      <p class="message">Adresse de secrétariat enregistrée. Elle a reçu un e-mail expliquant comment se connecter ; les instructeurs du lycée sont prévenus.</p>
      <?php elseif ($retour_secretariat === 'retire'): ?>
      <p class="message">Adresse de secrétariat retirée : elle n’a plus accès au tableau de bord. Les instructeurs du lycée sont prévenus.</p>
      <?php elseif ($retour_secretariat === 'invalide'): ?>
      <p class="message erreur">Adresse e-mail non valide : rien n’a été enregistré.</p>
      <?php elseif ($retour_secretariat === 'instructeur'): ?>
      <p class="message erreur">Cette adresse est déjà celle d’un instructeur du lycée : rien n’a été enregistré.</p>
      <?php endif ?>
      <?php if ($secretaire): ?>
      <ul class="liste"><li><?= h($secretaire['email']) ?></li></ul>
      <p class="doux">Inscrite par <?= h($secretaire['par']) ?> le <?= h(date('d/m/Y', strtotime($secretaire['le']))) ?>.</p>
      <?php else: ?>
      <p class="doux">Aucune adresse pour l’instant.</p>
      <?php endif ?>
      <?php if (!$secretariat): ?>
      <form method="post" action="<?= h(url_tableau() . '?g=' . $g) ?>">
        <input type="hidden" name="action" value="secretariat"><input type="hidden" name="csrf" value="<?= h($csrf) ?>">
        <p class="envoi">
          <input type="email" name="adresse" required autocomplete="off" placeholder="adresse du secrétariat" aria-label="Adresse du secrétariat">
          <button type="submit"><?= $secretaire ? 'Remplacer' : 'Ajouter' ?></button>
          <?php if ($secretaire): ?><button type="submit" name="retirer" value="1" class="discret" formnovalidate>Retirer</button><?php endif ?>
        </p>
      </form>
      <?php endif ?>
    </div>

    <?php if (!$secretariat): $rr = $reglage_rappel; $derniere = $sauvegarde_lycee['derniere'] ?? null; ?>
    <div class="rg-panneau rappel-sauvegarde" id="rg-sauvegarde" role="tabpanel" aria-labelledby="rg-onglet-sauvegarde">
      <h2>Rappel de sauvegarde</h2>
      <p class="doux explication"><span class="commun"><?= ICONE_ALERTE ?>réglage commun au lycée</span> Un bandeau rappelle de faire une sauvegarde
        complète des dossiers (lien « Sauvegarder : tous les dossiers ») quand trop de dossiers décidés n’y figurent pas.
        Ce réglage vaut pour tous les instructeurs du lycée ; le secrétariat ne voit ni le bandeau ni ce réglage.</p>
      <?php if (($_GET['rappel'] ?? '') === 'enregistre'): ?><p class="message">Rappel de sauvegarde enregistré pour <?= h($groupe['label']) ?>.</p><?php endif ?>
      <form method="post" action="<?= h(url_tableau() . '?g=' . $g) ?>">
        <input type="hidden" name="action" value="rappel_sauvegarde"><input type="hidden" name="csrf" value="<?= h($csrf) ?>">
        <p class="regle"><label for="rs-dossiers">Rappeler quand</label>
          <input type="number" id="rs-dossiers" name="dossiers" min="1" max="500" required value="<?= (int)$rr['dossiers'] ?>"<?= $rr['dossiers_actif'] ? '' : ' disabled' ?>>
          <span>dossiers décidés ne sont pas sauvegardés</span>
          <label class="off"><input type="checkbox" name="dossiers_off" value="1" data-champ="rs-dossiers"<?= $rr['dossiers_actif'] ? '' : ' checked' ?>> désactiver ce rappel</label></p>
        <p class="regle"><label for="rs-jours">Rappeler quand un dossier décidé n’est pas sauvegardé depuis</label>
          <input type="number" id="rs-jours" name="jours" min="1" max="365" required value="<?= (int)$rr['jours'] ?>"<?= $rr['jours_actif'] ? '' : ' disabled' ?>>
          <span>jours</span>
          <label class="off"><input type="checkbox" name="jours_off" value="1" data-champ="rs-jours"<?= $rr['jours_actif'] ? '' : ' checked' ?>> désactiver ce rappel</label></p>
        <button type="submit">Enregistrer</button>
      </form>
      <p class="doux"><?php if ($derniere): ?>Dernière sauvegarde complète le <?= h(date('d/m/Y à H:i', strtotime($derniere['le']))) ?>
        par <?= h($derniere['par']) ?> (<?= (int)$derniere['n'] ?> dossier<?= $derniere['n'] > 1 ? 's' : '' ?>).<?php else: ?>Aucune sauvegarde complète pour l’instant.<?php endif ?>
        <?php if ($rr['le']): ?>Réglage modifié le <?= h(date('d/m/Y', strtotime($rr['le']))) ?> par <?= h($rr['par']) ?>.<?php endif ?></p>
    </div>
    <?php endif ?>

    <div class="rg-panneau" id="rg-instructeurs" role="tabpanel" aria-labelledby="rg-onglet-instructeurs">
      <h2>Instructeurs du groupe</h2>
      <p class="doux explication">La liste des instructeurs du lycée se gère sur
        <?php if ($secretariat): ?>demarche.numerique.gouv.fr, par les instructeurs ou l’administrateur de la démarche.
        <?php else: ?><a href="<?= h('https://demarche.numerique.gouv.fr/procedures/' . (int)$config['demarche_number']) ?>" target="_blank" rel="noopener">demarche.numerique.gouv.fr</a>
        (ou en le demandant à l’administrateur de la démarche).<?php endif ?>
        Un instructeur ajouté ou retiré sur la plateforme l’est aussi ici en quelques minutes, au passage suivant du script.</p>
      <div class="instr-colonnes">
      <div class="instr-gauche">
      <ul class="liste">
        <?php foreach ($groupe['instructeurs'] as $i): ?><li><?= h($i) ?></li><?php endforeach ?>
      </ul>
      <?php if (!$secretariat): ?>
      <?php $exp = json_lire('expediteurs.json')[$g] ?? null; $exp_mail = norm_email($exp['email'] ?? '');
            $exp_absent = $exp_mail !== '' && !in_array($exp_mail, array_map('norm_email', $groupe['instructeurs']), true); ?>
      <form class="expediteur" method="post" action="<?= h(url_tableau() . '?g=' . $g) ?>">
        <input type="hidden" name="action" value="expediteur"><input type="hidden" name="csrf" value="<?= h($csrf) ?>">
        <h3>Instructeur qui envoie les messages au candidat</h3>
        <p class="doux"><span class="commun"><?= ICONE_ALERTE ?>réglage commun au lycée</span> Nom affiché au candidat sur les messages
          envoyés par le script : transfert vers votre lycée, liste supplémentaire, diffusion, doublon. Pour qu’aucun nom n’apparaisse,
          choisissez une adresse de service (ex. ats-ville@…) ajoutée comme instructeur sur la plateforme. « Automatique » : l’instructeur
          qui a pris la décision, sinon le premier du groupe. Les messages écrits sur la plateforme restent signés par leur auteur.</p>
        <?php if (($_GET['expediteur'] ?? '') === 'enregistre'): ?><p class="message">Expéditeur des messages enregistré pour <?= h($groupe['label']) ?>.</p><?php endif ?>
        <?php if ($exp_absent): ?><p class="message erreur"><?= h($exp_mail) ?> n’est plus instructeur du lycée : les messages partent en mode automatique. Choisissez un autre expéditeur.</p><?php endif ?>
        <p class="envoi">
          <select name="expediteur" aria-label="Instructeur qui envoie les messages au candidat">
            <option value=""<?= $exp_mail === '' || $exp_absent ? ' selected' : '' ?>>Automatique (auteur de l’action)</option>
            <?php foreach ($groupe['instructeurs'] as $i): ?>
            <option value="<?= h($i) ?>"<?= norm_email($i) === $exp_mail ? ' selected' : '' ?>><?= h($i) ?></option>
            <?php endforeach ?>
          </select>
          <button type="submit">Enregistrer</button>
        </p>
        <?php if ($exp && !$exp_absent): ?><p class="doux">Choisi par <?= h($exp['par']) ?> le <?= h(date('d/m/Y', strtotime($exp['le']))) ?>.</p><?php endif ?>
      </form>
      <?php endif ?>
      </div>
      <?php if (!$secretariat): ?>
      <div class="contacter">
        <h3>Contacter un collègue d’un autre lycée</h3>
        <p class="doux">Seuls apparaissent les collègues qui l’ont accepté dans « Mes réglages ».
          Vous-même : <?= $prefs['contact'] ? 'vous acceptez d’être contacté.' : 'vous n’acceptez pas d’être contacté.' ?></p>
        <label>Lycée
          <select id="choix-collegues">
            <option value="">Choisir un lycée…</option>
            <?php foreach ($collegues as $n => [$label, $liste]): ?>
            <option value="<?= $n ?>"><?= h($label) ?> (<?= count($liste) ?>)</option>
            <?php endforeach ?>
          </select>
        </label>
        <?php foreach ($collegues as $n => [$label, $liste]): ?>
        <?php if ($liste): ?>
        <ul class="liste collegues" data-groupe="<?= $n ?>" hidden>
          <?php foreach ($liste as $i): ?>
          <li><span class="qui"><?= h(nom_instructeur($i)) ?><span class="adresse"><?= h($i) ?></span></span>
            <span class="actions"><button type="button" class="discret copier" data-adresse="<?= h($i) ?>">Copier</button>
            <a class="ecrire" href="mailto:<?= h($i) ?>">Écrire</a></span></li>
          <?php endforeach ?>
        </ul>
        <?php else: ?>
        <p class="doux collegues" data-groupe="<?= $n ?>" hidden>Aucun collègue de ce lycée n’accepte encore d’être contacté.</p>
        <?php endif ?>
        <?php endforeach ?>
      </div>
      <?php endif ?>
      </div>
    </div>

    <?php if (!$secretariat): ?>
    <div class="rg-panneau statistiques" id="rg-statistiques" role="tabpanel" aria-labelledby="rg-onglet-statistiques">
      <h2>Mes statistiques</h2>
      <p class="doux explication">Votre lycée comparé aux <?= count($registre['groupes']) - 1 ?> autres, d’après tous les dossiers
        déposés (doublons exclus), à jour au dernier passage du script. Les autres lycées restent anonymes : vous voyez votre
        position, jamais leur nom (sauf pour les lycées demandés avec le vôtre, qui ne reposent que sur les vœux). Une proportion,
        un délai ou un taux portant sur moins de <?= STATS_SEUIL ?> dossiers n’est pas affiché. Survolez un graphique pour lire les valeurs.</p>
      <?= stats_html($registre, $g) ?>
    </div>
    <?php endif ?>

    <?php if ($admin): ?>
    <div class="rg-panneau admin" id="rg-admin" role="tabpanel" aria-labelledby="rg-onglet-admin">
      <h2>Administration</h2>
      <p class="doux explication">Visible seulement des administrateurs (« tableau_admins » dans config.php). État relevé au chargement
        de la page, à <?= date('H:i') ?>. Rien ne se modifie ici : config.php se change par FTP.</p>
      <h3>État du système</h3>
      <ul class="etat-systeme">
        <?php foreach ($etat_systeme as [$niveau, $titre, $texte]): ?>
        <li class="<?= h($niveau) ?>"><span class="voyant" aria-hidden="true"></span><span><strong><?= h($titre) ?></strong> <?= h($texte) ?></span></li>
        <?php endforeach ?>
      </ul>
      <h3>Passage du script</h3>
      <p class="doux">Lance tout de suite un passage complet, sans attendre le cron : relecture des dossiers et des instructeurs
        (un instructeur ajouté sur la plateforme peut se connecter aussitôt après), doublons, transferts, e-mails. Si le cron est
        déjà en train de passer, celui-ci attend qu’il ait fini. Compter de quelques secondes à quelques minutes.
        « Relecture complète » relit en plus tous les dossiers (comme chaque jour au premier passage) et retire du tableau de
        bord ceux qui n’existent plus sur la plateforme : utile après une remise à zéro de la démarche en test.</p>
      <?php if (($_GET['passage'] ?? '') === 'ok'): ?>
      <p class="message">Passage terminé en <?= (int)($_GET['duree'] ?? 0) ?> s. Ses lignes sont dans le journal ci-dessous.</p>
      <?php elseif (($_GET['passage'] ?? '') === 'echec'):
        $err = '';
        foreach ($journal_lignes as $l) if (strpos($l, 'passage lancé à la main') !== false) { $err = $l; break; } ?>
      <p class="message erreur">Le passage ne s’est pas terminé normalement<?= $err !== '' ? ' : ' . h(substr($err, 21)) : '' ?></p>
      <?php endif ?>
      <form method="post" action="<?= h(url_tableau() . '?g=' . $g) ?>" id="form-passage">
        <input type="hidden" name="action" value="passage"><input type="hidden" name="csrf" value="<?= h($csrf) ?>">
        <p class="envoi"><button type="submit">Lancer un passage maintenant</button>
          <button type="submit" name="relecture" value="1" class="discret">Relecture complète</button></p>
      </form>
      <h3>Suivi des lycées</h3>
      <p class="doux">Instructeurs sans les administrateurs. « Connectés » : au moins une connexion au tableau de bord (notées
        depuis le 05/12/2026). « E-mails » : instructeurs qui ont choisi une fréquence autre que « jamais ». Dossiers : ceux que
        le lycée voit dans son tableau. Cliquez sur un lycée pour le détail de ses instructeurs.</p>
      <div class="defil suivi-defil">
      <table class="suivi">
        <thead><tr><th>Lycée</th><th>Connectés</th><th>E-mails</th><th>Secrétariat</th><th>Dossiers</th><th>Sauvegarde</th></tr></thead>
        <tbody>
        <?php foreach ($suivi as $l): $n = count($l['instructeurs']); ?>
        <tr>
          <td class="lycee"><details><summary><?= h($l['label']) ?></summary>
            <ul>
              <?php foreach ($l['instructeurs'] as $i): ?>
              <li><?= h($i['email']) ?> — <?= $i['derniere'] ? 'connecté le ' . h(date('d/m/Y', strtotime($i['derniere']))) : '<span class="a-relancer">jamais connecté</span>' ?>,
                e-mails : <?= h(mb_strtolower(FREQUENCES[$i['frequence']] ?? $i['frequence'])) ?></li>
              <?php endforeach ?>
              <?php if (!$n): ?><li>Aucun instructeur (hors administrateurs).</li><?php endif ?>
            </ul></details></td>
          <td class="<?= $l['connectes'] ? '' : 'a-relancer' ?>"><?= $l['connectes'] ?> / <?= $n ?></td>
          <td class="<?= $l['emails'] ? '' : 'a-relancer' ?>"><?= $l['emails'] ?> / <?= $n ?></td>
          <td><?= $l['secretariat'] ? h($l['secretariat']['email']) . ($l['secretariat']['derniere'] ? '' : ' <span class="doux">(jamais connecté)</span>') : '<span class="doux">—</span>' ?></td>
          <td><?php if (!$l['statuts']): ?><span class="doux">aucun</span><?php else: ?><span class="statuts"><?php foreach (STATUTS as $k => $t): if (empty($l['statuts'][$k])) continue; ?><span class="s-<?= h($k) ?>"><span class="etat"><?= h($t) ?> <?= (int)$l['statuts'][$k] ?></span></span><?php endforeach ?></span><?php endif ?></td>
          <td><?php if ($l['sauvegarde']): ?><?= h(date('d/m/Y', strtotime($l['sauvegarde']['le']))) ?><?php else: ?><span class="doux">jamais</span><?php endif ?>
            <?php if ($l['non_sauves']): ?><br><span class="doux"><?= $l['non_sauves'] ?> non sauvegardé<?= $l['non_sauves'] > 1 ? 's' : '' ?></span><?php endif ?></td>
        </tr>
        <?php endforeach ?>
        </tbody>
      </table>
      </div>
      <h3>E-mail de test</h3>
      <p class="doux">Envoyé comme les notifications aux instructeurs (même expéditeur, destinataire en copie cachée), par
        <?= h(admin_voie_courriel()) ?>. Remplace test_email.php, qui peut être retiré du serveur. Pensez à regarder dans les indésirables.</p>
      <?php if (($_GET['email_test'] ?? '') === 'ok'): ?>
      <p class="message">E-mail de test accepté par le serveur d’envoi pour <?= h($email) ?>. Il devrait arriver d’ici quelques minutes.</p>
      <?php elseif (($_GET['email_test'] ?? '') === 'echec'):
        $err = '';
        foreach ($journal_lignes as $l) if (strpos($l, 'e-mail de test non envoyé') !== false) { $err = $l; break; } ?>
      <p class="message erreur">Échec de l’envoi de l’e-mail de test<?= $err !== '' ? ' : ' . h(substr($err, 21)) : ' (voir le journal ci-dessous)' ?></p>
      <?php endif ?>
      <form method="post" action="<?= h(url_tableau() . '?g=' . $g) ?>">
        <input type="hidden" name="action" value="email_test"><input type="hidden" name="csrf" value="<?= h($csrf) ?>">
        <button type="submit">Envoyer un e-mail de test à <?= h($email) ?></button>
      </form>
      <h3>Sauvegarde du site</h3>
      <p class="doux">Fichier ZIP : les scripts, config.php (jeton d’API et mot de passe SMTP masqués), le journal et les fichiers
        de données (.json, .txt). Il contient des données personnelles des candidats : à conserver en lieu sûr.</p>
      <p><a class="bouton" href="<?= h(url_tableau() . '?' . http_build_query(['g' => $g, 'sauvegarde_site' => 1])) ?>">Télécharger la sauvegarde du site</a></p>
      <h3>Journal</h3>
      <div class="journal-choix" role="radiogroup" aria-label="Lignes du journal">
        <label><input type="radio" name="journal-vue" value="lignes" checked> <?= count($journal_lignes) ?> dernières lignes</label>
        <label><input type="radio" name="journal-vue" value="anomalies"> anomalies (<?= count($journal_anomalies) ?> dernières)</label>
        <span class="doux">les plus récentes en haut</span>
      </div>
      <?php foreach (['lignes' => $journal_lignes, 'anomalies' => $journal_anomalies] as $vue => $liste): ?>
      <div class="journal" id="journal-<?= $vue ?>" tabindex="0"<?= $vue === 'lignes' ? '' : ' hidden' ?>>
        <?php if (!$liste): ?><p class="doux">Aucune ligne.</p><?php endif ?>
        <?php foreach ($liste as $l): ?><div<?= admin_anomalie($l) ? ' class="anomalie"' : '' ?>><?= h($l) ?></div><?php endforeach ?>
      </div>
      <?php endforeach ?>
    </div>
    <?php endif ?>
  </section>

  <div class="titre-section"><h2><span><span class="titre-icone"><?= icone_titre('dossiers') ?></span>Dossiers de votre lycée <span class="compte"><?= count($lignes) ?></span></span><?= liens_export($g, 'dossiers', $lignes) . ($secretariat ? '' : lien_sauvegarde($g, count($a_sauvegarder))) . maj_tableau($g) ?></h2></div>
  <?php
    // Synthèse : nombre de dossiers par statut, dans l'ordre de STATUTS
    $par_statut = array_count_values(array_map(fn($l) => $l['p']['statut'], $lignes));
  ?>
  <?php if ($par_statut): ?>
  <ul class="synthese">
    <?php foreach (STATUTS as $k => $t): if (empty($par_statut[$k])) continue; ?>
    <li class="s-<?= h($k) ?>"><b><?= (int)$par_statut[$k] ?></b> <?= h($t) ?></li>
    <?php endforeach ?>
  </ul>
  <?php endif ?>
  <?php
    // Avis pressentis des dossiers en instruction ici (instructeurs) ; prévision = admis + pressentis admis
    $en_cours = $secretariat ? [] : array_filter($lignes, fn($l) => en_instruction_ici($l['p']));
    $par_pressenti = array_count_values(array_map(fn($l) => pressenti_actuel($concertations[cle_concertation($l['d']['numero'], $g)]['messages'] ?? []) ?: 'vide', $en_cours));
  ?>
  <?php if ($en_cours): ?>
  <ul class="synthese pressentis" id="pressentis" data-admis="<?= (int)($par_statut['accepte'] ?? 0) ?>">
    <li class="titre">Pressentis parmi les <span class="n-cours"><?= count($en_cours) ?></span> dossier<?= count($en_cours) > 1 ? 's' : '' ?> en instruction :</li>
    <?php foreach (PRESSENTIS + ['vide' => 'sans avis'] as $k => $t): ?>
    <li class="p-<?= h($k) ?>" data-p="<?= h($k) ?>"<?= empty($par_pressenti[$k]) ? ' hidden' : '' ?>><b><?= (int)($par_pressenti[$k] ?? 0) ?></b> <?= h($t) ?></li>
    <?php endforeach ?>
    <li class="total" title="Dossiers admis sur la plateforme + dossiers pressentis admis">Prévision : <b><span class="n-admis"><?= (int)($par_statut['accepte'] ?? 0) ?></span> admis + <span class="n-pressentis"><?= (int)($par_pressenti['admis'] ?? 0) ?></span> pressentis = <span class="n-total"><?= (int)($par_statut['accepte'] ?? 0) + (int)($par_pressenti['admis'] ?? 0) ?></span></b></li>
  </ul>
  <?php endif ?>
  <?php if ($rappel): $nb = count($non_sauves); $derniere = $sauvegarde_lycee['derniere'] ?? null; ?>
  <p class="message rappel" id="rappel-sauvegarde" data-cle="<?= h($g . '|' . $nb . '|' . ($derniere['le'] ?? '')) ?>"><?= ICONE_ALERTE ?>
    <span class="rappel-texte"><?= $nb ?> dossier<?= $nb > 1 ? 's' : '' ?> décidé<?= $nb > 1 ? 's' : '' ?>
      <?= $derniere ? ($nb > 1 ? 'ne sont pas' : 'n’est pas') . ' dans votre dernière sauvegarde (le ' . h(date('d/m/Y', strtotime($derniere['le']))) . ' par ' . h($derniere['par']) . ')'
                    : ($nb > 1 ? 'n’ont' : 'n’a') . ' encore jamais été sauvegardé' . ($nb > 1 ? 's' : '') ?><?= $attente_jours >= 1 ? ($nb > 1 ? ', le plus ancien depuis ' : ', depuis ') . $attente_jours . ' jour' . ($attente_jours > 1 ? 's' : '') : '' ?>.
      Une panne de la plateforme les rendrait inaccessibles.</span>
    <a class="lancer-sauvegarde bouton" href="<?= h(url_tableau() . '?' . http_build_query(['g' => $g, 'sauvegarde' => 1])) ?>">Sauvegarder maintenant</a>
    <button type="button" class="discret" id="rappel-plus-tard">Plus tard</button></p>
  <?php endif ?>
  <?php if ($nonlus_dossiers && !$secretariat): ?>
  <p class="message nouveaux" id="nouveaux"><?= ICONE_BULLE ?> <span id="nouveaux-texte"><?= $nonlus_dossiers ?> dossier<?= $nonlus_dossiers > 1 ? 's' : '' ?>
    avec de nouveaux messages dans la concertation.</span>
    <button type="button" class="discret" id="voir-nouveaux">Les afficher en premier</button></p>
  <?php endif ?>
  <?php if (!$lignes): ?>
  <div class="defil"><p class="vide">Aucun dossier pour l’instant.</p></div>
  <?php else: ?>
  <div class="defil dossiers"><table class="triable">
    <thead><tr>
      <th>N°</th><th>Aperçu</th><th>Nom</th><th>Prénom</th>
      <?php foreach ($titres_infos as $t): ?><th><?= h($t) ?></th><?php endforeach ?>
      <th>Vœu</th><th>Décision</th><?php if (!$secretariat): ?><th>Annotation</th><?php endif ?><th aria-sort="descending">Date</th>
    </tr></thead>
    <tbody>
    <?php foreach ($lignes as ['d' => $d, 'p' => $p]): ?>
      <tr>
        <td class="num"><?php if ($secretariat): ?><?= (int)$d['numero'] ?><?php else: ?><a href="<?= h(lien_plateforme($d['numero'])) ?>" target="_blank" rel="noopener" title="Ouvrir sur la plateforme pour agir sur ce dossier"><?= (int)$d['numero'] ?></a><?php endif ?></td>
        <td><a class="apercu" href="<?= h(lien_pieces($d['numero'])) ?>" target="_blank" rel="noopener" title="Visualiser rapidement ce dossier"><?= ICONE_APERCU ?>Ouvrir</a></td>
        <td class="nom"><?= h($d['nom']) ?></td>
        <td><?= h($d['prenom']) ?></td>
        <?php foreach ($titres_infos as $t): ?><td><?= h($d['infos'][$t] ?? '') ?></td><?php endforeach ?>
        <td class="num"><?= $p['rang'] ? '<span class="rang">n° ' . (int)$p['rang'] . '</span>' : '–' ?></td>
        <?php
          $cle = cle_concertation($d['numero'], $g);
          // Secrétariat : décision affichée sans accès à la concertation
          $conv = $secretariat ? [] : ($concertations[$cle]['messages'] ?? []);
          $nl = messages_non_lus($conv, $lus[$cle] ?? 0, $email);
          $ici = !$secretariat && en_instruction_ici($p);
          $libelle = STATUTS[$p['statut']] ?? $p['statut'];
          // Avis pressenti (dossier en instruction ici) : étiquette en pointillés à la place de « En instruction »
          $pres = $ici ? pressenti_actuel($conv) : '';
          $tri = $pres ? $libelle . ' · pressenti ' . (array_search($pres, array_keys(PRESSENTIS)) + 1) : $libelle;
          $reels = messages_reels($conv);
        ?>
        <td class="statut s-<?= h($p['statut']) ?>" data-tri="<?= h($tri) ?>" data-nonlus="<?= $nl ?>">
          <?php if ($ici || $conv): $envois = $echanges[$cle] ?? []; $dernier = end($envois); ?>
          <button type="button" class="etat ouvrir-dossier<?= $pres ? ' p-' . h($pres) : '' ?>" data-pressenti="<?= h($pres) ?>" data-dossier="<?= (int)$d['numero'] ?>"
                  data-candidat="<?= h(trim($d['prenom'] . ' ' . $d['nom'])) ?>" data-ecriture="<?= $ici ? '1' : '' ?>"
                  data-deja="<?= $dernier ? h('Un e-mail a déjà été envoyé le ' . date('d/m/Y à H:i', strtotime($dernier['le'])) . ' par ' . $dernier['par'] . '.') : '' ?>"
                  title="<?= h($ici ? ($pres ? titre_pressenti($conv) . ' Cliquer pour la concertation.' : 'Concertation entre les instructeurs du lycée, ou discussion par e-mail') : 'Concertation du lycée sur ce dossier (lecture seule)') ?>"><?= h($pres ? PRESSENTIS[$pres] : $libelle) ?></button>
          <?php if ($reels): ?><span class="pastille<?= $nl ? ' nouveau' : '' ?>" title="<?= h(resume_concertation($conv)) ?>"><?= ICONE_BULLE ?><span class="n"><?= $nl ? $nl . ' nouveau' . ($nl > 1 ? 'x' : '') : count($reels) ?></span></span><?php endif ?>
          <?php if ($dernier): ?><span class="lance">échanges par e-mail lancés le <?= h(date_fr($dernier['le'])) ?></span><?php endif ?>
          <?php else: ?><span class="etat"><?= h($libelle) ?></span><?php endif ?>
        </td>
        <?php if (!$secretariat): $annot = annotation_passage($d, $p); ?>
        <td class="annot" data-tri="<?= h($annot) ?>"><?php if (annotation_modifiable($p)): ?><span class="annot-texte"><?= h($annot) ?></span><button type="button" class="annoter<?= $annot === '' ? '' : ' modifier' ?>" data-dossier="<?= (int)$d['numero'] ?>" data-candidat="<?= h(trim($d['prenom'] . ' ' . $d['nom'])) ?>" data-voeu="<?= h($config['annotations_voeux'][$p['rang'] - 1]) ?>" data-dernier="<?= dernier_voeu($d, $p, $groupe['label']) ? '1' : '' ?>" title="<?= $annot === '' ? 'Écrire l’annotation de votre lycée' : 'Modifier l’annotation de votre lycée' ?> (visible des lycées suivants)"><?= ICONE_CRAYON ?><?= $annot === '' ? 'Ajouter' : '<span class="invisible">Modifier</span>' ?></button><?php else: ?><?= h($annot) ?><?php endif ?></td><?php endif ?>
        <td class="date" data-tri="<?= h(cle_date(date_passage($d, $p))) ?>"><?= h(date_fr(date_passage($d, $p))) ?></td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table></div>
  <details class="aide" id="aide-dossiers">
  <summary>Comprendre les colonnes de ce tableau</summary>
  <?php if ($secretariat): ?>
  <p>Pour un dossier transmis ensuite à un autre vœu, seule la décision de votre lycée est indiquée.
    Date : celle de la décision, sinon celle d’arrivée du dossier dans votre lycée (ou de son dépôt).
    Les dossiers en construction peuvent encore être modifiés par le candidat.
    « Ouvrir » affiche la fiche de candidature et les pièces jointes du dossier.</p>
  <?php else: ?>
  <p>Pour un dossier transmis ensuite à un autre vœu, seule la décision de votre lycée est indiquée.
    Annotation : celle du vœu de votre lycée (annotation privée « Vœu 1, 2 ou 3 » du dossier sur la plateforme),
    modifiable ici (« Ajouter » ou crayon) tant que le dossier est dans votre lycée ; elle sera visible des lycées suivants.
    Date : celle de la décision, sinon celle d’arrivée du dossier dans votre lycée (ou de son dépôt).
    Les dossiers en construction peuvent encore être modifiés par le candidat.
    Cliquez sur « En instruction » pour vous concerter avec les instructeurs du lycée (conversation visible d’eux seuls)
    ou leur écrire par e-mail. Une décision suivie d’une bulle donne accès à la concertation, en lecture seule.
    Une étiquette <strong>en pointillés</strong> (Admis, LS, Refusé) est un <strong>avis pressenti</strong> sur un dossier encore
    en instruction : choisi dans la fenêtre de concertation, partagé entre les instructeurs du lycée, jamais visible des autres
    lycées ni du candidat. La décision se prend ensuite sur la plateforme.</p>
  <?php endif ?>
  </details>
  <?php if (!$secretariat): ?>
  <dialog id="dialogue-dossier" aria-labelledby="dd-titre">
    <div class="dd-entete"><strong id="dd-titre"></strong><button type="button" class="fermer" aria-label="Fermer">✕</button></div>
    <div class="onglets" role="tablist" id="dd-onglets">
      <button type="button" role="tab" id="onglet-concertation" aria-controls="panneau-concertation" aria-selected="true">Concertation</button>
      <button type="button" role="tab" id="onglet-email" aria-controls="panneau-email" aria-selected="false">Discussion par e-mail</button>
    </div>
    <section id="panneau-concertation" role="tabpanel" aria-labelledby="onglet-concertation">
      <div class="dd-pressenti" id="dd-pressenti" hidden>
        <label for="dd-choix">Avis pressenti</label>
        <select id="dd-choix">
          <option value="">— aucun (En instruction)</option>
          <?php foreach (PRESSENTIS as $k => $t): ?><option value="<?= h($k) ?>"><?= h($t) ?></option><?php endforeach ?>
        </select>
        <p class="doux">Provisoire, visible seulement des instructeurs du lycée ; rien n’est envoyé au candidat.</p>
      </div>
      <p class="doux dd-pressenti-fige" id="dd-pressenti-fige" hidden></p>
      <div class="fil" id="dd-fil" aria-live="polite"></div>
      <form class="saisie" id="form-message">
        <textarea name="texte" rows="2" maxlength="<?= CONCERTATION_MAX ?>" placeholder="Votre message aux instructeurs du lycée…" aria-label="Votre message"></textarea>
        <button type="submit" class="envoyer" aria-label="Envoyer" title="Envoyer (Ctrl+Entrée)"><?= ICONE_ENVOYER ?></button>
      </form>
      <p class="doux" id="dd-info"></p>
    </section>
    <section id="panneau-email" role="tabpanel" aria-labelledby="onglet-email" hidden>
      <p>Voulez-vous envoyer un e-mail à tous les instructeurs pour commencer les échanges entre vous sur ce dossier ?</p>
      <p class="doux" id="dd-deja"></p>
      <form method="post" action="<?= h(url_tableau() . '?g=' . $g) ?>" id="form-echanges">
        <input type="hidden" name="action" value="echanges"><input type="hidden" name="csrf" value="<?= h($csrf) ?>">
        <input type="hidden" name="dossier" value="">
        <div class="boutons">
          <button type="button" id="email-non">Non</button>
          <button type="submit" class="discret">Oui</button>
        </div>
      </form>
    </section>
  </dialog>
  <dialog id="dialogue-annotation" aria-labelledby="da-titre">
    <div class="dd-entete publique"><strong id="da-titre"></strong><button type="button" class="fermer" aria-label="Fermer">✕</button></div>
    <div class="da-alerte" role="note">
      <p><strong>Attention, cette fenêtre ne doit pas servir à la concertation :</strong> cette annotation est enregistrée
        sur la plateforme, dans l’annotation privée <strong id="da-voeu"></strong> du dossier. Elle sera visible par les instructeurs
        de votre lycée <strong>et par ceux des lycées des vœux suivants</strong> si le dossier est refusé ; si tous ses vœux sont
        refusés et que le candidat a demandé la diffusion, <strong>par tous les lycées</strong>.</p>
      <p id="da-dernier" hidden><strong>C’est le dernier vœu du candidat :</strong> si votre lycée refuse le dossier et que le
        candidat a demandé la diffusion, cette annotation sera visible par tous les lycées.</p>
      <p>Pour échanger entre collègues sur l’instruction du dossier, veuillez utiliser la concertation (clic sur « En instruction ») :
        elle n’est visible que des instructeurs de votre lycée.</p>
    </div>
    <section>
      <form id="form-annotation">
        <textarea name="texte" rows="4" maxlength="<?= ANNOTATION_MAX ?>" aria-label="Annotation"></textarea>
        <p class="doux" id="da-info"></p>
        <div class="boutons">
          <button type="button" class="discret" id="da-annuler">Annuler</button>
          <button type="submit">Enregistrer sur la plateforme</button>
        </div>
      </form>
    </section>
  </dialog>
  <?php endif ?>
  <?php endif ?>

  <?php if (!$secretariat): ?>
  <div class="titre-section"><h2><span><span class="titre-icone diffuses"><?= icone_titre('diffuses') ?></span>Dossiers diffusés à tous les lycées <span class="compte"><?= count($diffuses) ?></span></span><?= liens_export($g, 'diffuses', $diffuses) . maj_tableau($g) ?></h2></div>
  <?php if (!$diffuses): ?>
  <div class="defil"><p class="vide">Aucun dossier diffusé pour l’instant.</p></div>
  <?php else: ?>
  <div class="defil diffuses"><table class="triable">
    <thead><tr>
      <th>N°</th><th>Aperçu</th><th>Nom</th><th>Prénom</th>
      <?php foreach ($titres_infos as $t): ?><th><?= h($t) ?></th><?php endforeach ?>
      <th>Vœux refusés</th><th>Annotation</th><th aria-sort="descending">Diffusé le</th>
    </tr></thead>
    <tbody>
    <?php foreach ($diffuses as $d): ?>
      <tr>
        <td class="num"><a href="<?= h(lien_plateforme($d['numero'])) ?>" target="_blank" rel="noopener" title="Ouvrir sur la plateforme pour agir sur ce dossier"><?= (int)$d['numero'] ?></a></td>
        <td><a class="apercu" href="<?= h(lien_pieces($d['numero'])) ?>" target="_blank" rel="noopener" title="Visualiser rapidement ce dossier"><?= ICONE_APERCU ?>Ouvrir</a></td>
        <td class="nom"><?= h($d['nom']) ?></td>
        <td><?= h($d['prenom']) ?></td>
        <?php foreach ($titres_infos as $t): ?><td><?= h($d['infos'][$t] ?? '') ?></td><?php endforeach ?>
        <?php $vr = array_unique(array_filter($d['voeux'])) ?>
        <td title="<?= h(implode("\n", $vr)) ?>"><?= h(voeux_refuses_courts($vr)) ?></td>
        <td class="annot"><?= h(annotations_diffuse($d)) ?></td>
        <td class="date" data-tri="<?= h(cle_date($d['diffusion'])) ?>"><?= h(date_fr($d['diffusion'])) ?></td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table></div>
  <p class="doux">Candidats refusés à tous leurs vœux qui ont demandé que leur dossier soit proposé à tous les lycées.
    Si une candidature vous intéresse, contactez directement le candidat (coordonnées dans le formulaire).</p>
  <?php endif ?>
  <?php endif ?>
</main>
<script nonce="<?= h($nonce) ?>">
// Sauvegarde : le téléchargement démarre tout de suite mais dure ; on évite le second clic
// (lien « tous les dossiers » et bouton « Sauvegarder maintenant » du bandeau de rappel)
const liensSauvegarde = [...document.querySelectorAll('.lancer-sauvegarde')];
const lienSauvegarde = liensSauvegarde[0] || null;   // occupe() teste dataset.lance
for (const lien of liensSauvegarde) lien.addEventListener('click', ev => {
  if (liensSauvegarde.some(l => l.dataset.lance)) { ev.preventDefault(); return; }
  const textes = liensSauvegarde.map(l => l.textContent);
  for (const l of liensSauvegarde) { l.dataset.lance = '1'; l.textContent = 'téléchargement lancé, patientez…'; }
  setTimeout(() => liensSauvegarde.forEach((l, i) => { l.textContent = textes[i]; delete l.dataset.lance; }), 60000);
});

// Bandeau de rappel de sauvegarde : « Plus tard » le masque jusqu'à la fermeture de l'onglet
// (il revient si le nombre de dossiers non sauvegardés change)
const rappelBandeau = document.getElementById('rappel-sauvegarde');
if (rappelBandeau) {
  const cle = 'ats-rappel-sauvegarde';
  try { if (sessionStorage.getItem(cle) === rappelBandeau.dataset.cle) rappelBandeau.hidden = true; } catch (e) {}
  document.getElementById('rappel-plus-tard').addEventListener('click', () => {
    rappelBandeau.hidden = true;
    try { sessionStorage.setItem(cle, rappelBandeau.dataset.cle); } catch (e) {}
  });
}

// Explications sous le tableau : repliées à l'arrivée ; ouvertes, elles le restent à l'actualisation automatique
const aideDossiers = document.getElementById('aide-dossiers');
if (aideDossiers) {
  try { aideDossiers.open = sessionStorage.getItem('ats-aide-dossiers') === '1'; } catch (e) {}
  aideDossiers.addEventListener('toggle', () => {
    try { sessionStorage.setItem('ats-aide-dossiers', aideDossiers.open ? '1' : ''); } catch (e) {}
  });
}

// Rappel de sauvegarde : « désactiver ce rappel » grise le nombre correspondant
for (const c of document.querySelectorAll('.rappel-sauvegarde input[type=checkbox]')) {
  c.addEventListener('change', () => { document.getElementById(c.dataset.champ).disabled = c.checked; });
}

// Fréquence des e-mails : « jamais » en rouge
const frequence = document.getElementById('frequence');
if (frequence) frequence.addEventListener('change', () => frequence.classList.toggle('alerte', frequence.value === 'jamais'));

// ---------- Encadré des réglages : onglets ----------
// Onglet ouvert : celui du formulaire qu'on vient d'envoyer, sinon le dernier choisi (sessionStorage,
// gardé à l'actualisation automatique), sinon « Mes réglages ». Flèches gauche/droite entre les onglets.
const reglages = document.getElementById('reglages');
const barreReglages = document.getElementById('rg-onglets');
if (reglages && barreReglages) {
  const boutons = [...barreReglages.querySelectorAll('[role=tab]')];
  // Changement de hauteur animé (pas au chargement, ni si « moins d'animations » est demandé)
  const sansAnimation = matchMedia('(prefers-reduced-motion: reduce)');
  let animation = null;
  const ouvrirReglage = (nom, focus, anime) => {
    if (!boutons.some(b => b.dataset.onglet === nom)) nom = 'vous';
    const avant = reglages.getBoundingClientRect().height;   // hauteur affichée (même en pleine animation)
    if (animation) { animation.cancel(); animation = null; }
    for (const b of boutons) {
      const choisi = b.dataset.onglet === nom;
      b.setAttribute('aria-selected', choisi ? 'true' : 'false');
      b.tabIndex = choisi ? 0 : -1;
      document.getElementById('rg-' + b.dataset.onglet).hidden = !choisi;
      if (choisi && focus) b.focus();
      // Petit écran : la barre défile ; l'onglet choisi y reste visible
      if (choisi && (b.offsetLeft < barreReglages.scrollLeft
          || b.offsetLeft + b.offsetWidth > barreReglages.scrollLeft + barreReglages.clientWidth)) {
        barreReglages.scrollLeft = b.offsetLeft - 16;
      }
    }
    try { sessionStorage.setItem('ats-onglet-reglages', nom); } catch (e) {}
    const apres = reglages.getBoundingClientRect().height;
    if (anime && !sansAnimation.matches && Math.abs(apres - avant) > 1 && reglages.animate) {
      const duree = Math.min(320, 160 + Math.abs(apres - avant) * 0.4);   // plus long pour un grand écart
      reglages.style.overflow = 'hidden';
      animation = reglages.animate([{ height: avant + 'px' }, { height: apres + 'px' }],
                                   { duration: duree, easing: 'cubic-bezier(.2,0,0,1)' });
      const panneau = document.getElementById('rg-' + nom);
      panneau.animate([{ opacity: 0 }, { opacity: 1 }], { duration: duree, easing: 'ease-out' });
      animation.onfinish = animation.oncancel = () => { reglages.style.overflow = ''; animation = null; };
    }
  };
  let depart = reglages.dataset.retour;
  if (!depart) { try { depart = sessionStorage.getItem('ats-onglet-reglages') || ''; } catch (e) { depart = ''; } }
  reglages.classList.add('avec-onglets');
  barreReglages.hidden = false;
  ouvrirReglage(depart || 'vous');
  // Onglet Admin : bouton de passage désactivé pendant l'attente (pas de second passage par double clic)
  const formPassage = document.getElementById('form-passage');
  if (formPassage) formPassage.addEventListener('submit', ev => {
    const b = ev.submitter || formPassage.querySelector('button');
    // Désactivés après l'envoi (setTimeout) : le nom et la valeur du bouton cliqué partent avec le formulaire
    setTimeout(() => {
      for (const x of formPassage.querySelectorAll('button')) x.disabled = true;
      b.textContent = (b.name === 'relecture' ? 'Relecture' : 'Passage') + ' en cours… (ne pas fermer la page)';
    }, 0);
  });
  // Onglet Admin : dernières lignes du journal ou anomalies seulement
  for (const r of document.querySelectorAll('input[name=journal-vue]')) {
    r.addEventListener('change', () => {
      for (const v of ['lignes', 'anomalies']) document.getElementById('journal-' + v).hidden = r.value !== v;
    });
  }
  for (const b of boutons) b.addEventListener('click', () => ouvrirReglage(b.dataset.onglet, false, true));
  barreReglages.addEventListener('keydown', ev => {
    const i = boutons.indexOf(document.activeElement);
    if (i < 0) return;
    const j = ev.key === 'ArrowRight' ? (i + 1) % boutons.length : ev.key === 'ArrowLeft' ? (i + boutons.length - 1) % boutons.length
            : ev.key === 'Home' ? 0 : ev.key === 'End' ? boutons.length - 1 : -1;
    if (j < 0) return;
    ev.preventDefault();
    ouvrirReglage(boutons[j].dataset.onglet, true, true);
  });
  // Pastille rouge de « Mes réglages » : suit le choix « jamais » avant même l'enregistrement
  const pastilleVous = barreReglages.querySelector('[data-onglet=vous] .pastille-onglet');
  if (frequence && pastilleVous) frequence.addEventListener('change', () => {
    const jamais = frequence.value === 'jamais';
    pastilleVous.hidden = !jamais;
    pastilleVous.classList.toggle('rouge', jamais);
    pastilleVous.title = jamais ? 'Aucun e-mail : fréquence sur « jamais »' : '';
  });
}

// Changement de lycée dès la sélection
const choix = document.querySelector('#choix-groupe select');
if (choix) choix.addEventListener('change', () => choix.form.submit());

// ---------- Fenêtre d'un dossier : concertation (bulles) ou discussion par e-mail ----------
const ADRESSE = <?= json_encode(url_tableau() . '?g=' . $g, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES) ?>;
const CSRF = <?= json_encode($csrf) ?>;
const LYCEE = <?= json_encode($groupe['label'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;
const ICONE_BULLE = <?= json_encode(ICONE_BULLE, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
const dlg = document.getElementById('dialogue-dossier');
const fil = document.getElementById('dd-fil');
const info = document.getElementById('dd-info');
const formMessage = document.getElementById('form-message');
const formEchanges = document.getElementById('form-echanges');
const titreBase = document.title.replace(/^\(\d+\) /, '');
const PRESSENTIS = <?= json_encode(PRESSENTIS, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;
const blocPressenti = document.getElementById('dd-pressenti');
const choixPressenti = document.getElementById('dd-choix');
const pressentiFige = document.getElementById('dd-pressenti-fige');
let courant = null, minuterie = null, nbAffiches = '';

let animationFenetre = null;
function onglet(nom, anime) {
  const avant = dlg.getBoundingClientRect().height;
  if (animationFenetre) { animationFenetre.cancel(); animationFenetre = null; }
  for (const n of ['concertation', 'email']) {
    document.getElementById('onglet-' + n).setAttribute('aria-selected', n === nom ? 'true' : 'false');
    document.getElementById('panneau-' + n).hidden = n !== nom;
  }
  // La fenêtre prend la hauteur du nouvel onglet : changement animé (sauf « moins d'animations »)
  const apres = dlg.getBoundingClientRect().height;
  if (anime && Math.abs(apres - avant) > 1 && dlg.animate && !matchMedia('(prefers-reduced-motion: reduce)').matches) {
    const duree = Math.min(320, 160 + Math.abs(apres - avant) * 0.4);
    dlg.style.overflow = 'hidden';
    animationFenetre = dlg.animate([{ height: avant + 'px' }, { height: apres + 'px' }], { duration: duree, easing: 'cubic-bezier(.2,0,0,1)' });
    animationFenetre.onfinish = animationFenetre.oncancel = () => { dlg.style.overflow = ''; animationFenetre = null; };
  }
  if (nom === 'email') document.getElementById('email-non').focus();       // « Non » par défaut
  else if (courant && courant.ecriture) formMessage.elements.texte.focus();
}

function majCompteurs() {
  let total = 0, dossiers = 0;
  document.querySelectorAll('td.statut[data-nonlus]').forEach(td => {
    const n = parseInt(td.dataset.nonlus || '0', 10); total += n; if (n) dossiers++;
  });
  document.title = (total ? '(' + total + ') ' : '') + titreBase;
  const bandeau = document.getElementById('nouveaux');
  if (bandeau) {
    bandeau.hidden = dossiers === 0;
    document.getElementById('nouveaux-texte').textContent =
      dossiers + ' dossier' + (dossiers > 1 ? 's' : '') + ' avec de nouveaux messages dans la concertation.';
  }
}

// Avis pressenti : étiquette de la ligne (pointillés) et compteurs au-dessus du tableau
function majPressenti(bouton, valeur, titre) {
  if (!bouton.dataset.ecriture) return;
  bouton.dataset.pressenti = valeur;
  bouton.classList.remove('p-admis', 'p-ls', 'p-refuse');
  if (valeur) bouton.classList.add('p-' + valeur);
  bouton.textContent = valeur ? PRESSENTIS[valeur] : 'En instruction';
  if (titre !== undefined) bouton.title = titre;
  bouton.closest('td').dataset.tri = 'En instruction' + (valeur ? ' · pressenti ' + (Object.keys(PRESSENTIS).indexOf(valeur) + 1) : '');
  const liste = document.getElementById('pressentis');
  if (!liste) return;
  const n = { admis: 0, ls: 0, refuse: 0, vide: 0 };
  document.querySelectorAll('button.ouvrir-dossier[data-ecriture="1"]').forEach(b => n[b.dataset.pressenti || 'vide']++);
  for (const li of liste.querySelectorAll('li[data-p]')) {
    li.querySelector('b').textContent = n[li.dataset.p];
    li.hidden = !n[li.dataset.p];
  }
  const admis = parseInt(liste.dataset.admis || '0', 10);
  liste.querySelector('.n-pressentis').textContent = n.admis;
  liste.querySelector('.n-total').textContent = admis + n.admis;
}
function couleurChoix() {
  choixPressenti.classList.remove('p-admis', 'p-ls', 'p-refuse');
  if (choixPressenti.value) choixPressenti.classList.add('p-' + choixPressenti.value);
}

function afficher(r) {
  const enBas = fil.scrollHeight - fil.scrollTop - fil.clientHeight < 40;
  // Avis pressenti : menu tant que le dossier est en instruction ici, sinon rappel en lecture seule
  const pres = r.pressenti || '';
  blocPressenti.hidden = !r.ecriture;
  if (r.ecriture && document.activeElement !== choixPressenti) { choixPressenti.value = pres; couleurChoix(); }
  pressentiFige.hidden = r.ecriture || !pres;
  pressentiFige.textContent = pres ? 'Pressenti : ' + PRESSENTIS[pres] + (r.decision ? ' — décision prise sur la plateforme, concertation en lecture seule.' : '.') : '';
  const derniere = [...r.messages].reverse().find(m => m.trace !== undefined);
  if (r.ecriture) majPressenti(courant.bouton, pres, pres && derniere
    ? 'En instruction — pressenti ' + PRESSENTIS[pres] + ' (par ' + derniere.qui + ', le ' + derniere.le.slice(0, 10) + ') : provisoire, rien n’est envoyé au candidat. Cliquer pour la concertation.'
    : 'Concertation entre les instructeurs du lycée, ou discussion par e-mail');
  const reels = r.messages.filter(m => m.trace === undefined);
  const cle = r.messages.length + '|' + (r.decision || '');
  if (cle !== nbAffiches) {
    const premier = nbAffiches === '';
    fil.replaceChildren();
    if (!r.messages.length && !r.decision) {
      const p = document.createElement('p');
      p.className = 'vide doux';
      p.textContent = r.ecriture ? 'Aucun message pour l’instant. Écrivez le premier : vos collègues seront prévenus.' : 'Aucun message.';
      fil.append(p);
    }
    const trace = texte => {
      const b = document.createElement('div');
      b.className = 'bulle trace';
      b.textContent = texte;
      fil.append(b);
    };
    for (const m of r.messages) {
      if (m.trace !== undefined) { trace(m.trace + ' · ' + m.le); continue; }
      const b = document.createElement('div');
      b.className = 'bulle ' + (m.moi ? 'moi' : 'autre');
      const qui = document.createElement('span');
      qui.className = 'qui';
      qui.textContent = (m.moi ? 'Vous' : m.qui) + ' · ' + m.le;
      b.append(qui, document.createTextNode(m.texte));
      fil.append(b);
    }
    if (r.decision) trace(r.decision);
    if (enBas || premier) fil.scrollTop = fil.scrollHeight;
    nbAffiches = cle;
  }
  formMessage.hidden = !r.ecriture;
  info.classList.toggle('erreur', !!r.erreur);
  info.textContent = r.erreur || (r.ecriture
    ? 'Visible seulement par les instructeurs de ' + LYCEE + ' (pas par les autres lycées). Vos collègues sont prévenus selon leurs réglages d’e-mails.'
    : 'Lecture seule : le dossier n’est plus en instruction dans votre lycée.');
  // Pastille de la ligne : messages vus
  const td = courant.bouton.closest('td');
  td.dataset.nonlus = '0';
  let pastille = td.querySelector('.pastille');
  if (reels.length) {
    if (!pastille) {
      pastille = document.createElement('span');
      pastille.innerHTML = ICONE_BULLE + '<span class="n"></span>';
      courant.bouton.after(pastille);
    }
    pastille.className = 'pastille';
    pastille.querySelector('.n').textContent = reels.length;
    const fin = reels[reels.length - 1];
    pastille.title = 'Concertation : ' + reels.length + ' message' + (reels.length > 1 ? 's' : '') + '. Dernier : '
      + fin.qui + ', le ' + fin.le;
  }
  majCompteurs();
}

async function demander(options) {
  try {
    const rep = await fetch(ADRESSE + (options ? '' : '&concertation=' + courant.dossier),
                            Object.assign({ credentials: 'same-origin', headers: { 'Accept': 'application/json' } }, options || {}));
    const type = rep.headers.get('Content-Type') || '';
    if (!type.includes('application/json')) throw new Error('session');
    const r = await rep.json();
    if (!courant) return false;   // fenêtre fermée entre-temps
    afficher(r);
    return true;
  } catch (e) {
    if (!courant) return false;
    info.classList.add('erreur');
    info.textContent = e.message === 'session'
      ? 'Votre connexion a expiré : rechargez la page (votre message n’a pas été envoyé).'
      : 'Le serveur ne répond pas. Réessayez dans un instant.';
    return false;
  }
}

document.querySelectorAll('button.ouvrir-dossier').forEach(b => b.addEventListener('click', () => {
  courant = { bouton: b, dossier: b.dataset.dossier, ecriture: !!b.dataset.ecriture };
  nbAffiches = '';
  blocPressenti.hidden = !courant.ecriture;
  pressentiFige.hidden = true;
  choixPressenti.value = b.dataset.pressenti || '';
  couleurChoix();
  document.getElementById('dd-titre').textContent = 'Dossier n° ' + b.dataset.dossier + ' – ' + b.dataset.candidat;
  document.getElementById('dd-onglets').hidden = !courant.ecriture;   // e-mail seulement pour un dossier en instruction
  document.getElementById('dd-deja').textContent = b.dataset.deja;
  formEchanges.elements.dossier.value = b.dataset.dossier;
  fil.replaceChildren(Object.assign(document.createElement('p'), { className: 'vide doux', textContent: 'Chargement…' }));
  info.textContent = '';
  formMessage.hidden = !courant.ecriture;
  dlg.showModal();
  onglet('concertation');
  demander();
  clearInterval(minuterie);
  minuterie = setInterval(() => { if (!document.getElementById('panneau-concertation').hidden) demander(); }, 20000);
}));

if (dlg) {
  document.getElementById('onglet-concertation').addEventListener('click', () => onglet('concertation', true));
  document.getElementById('onglet-email').addEventListener('click', () => onglet('email', true));
  dlg.querySelector('button.fermer').addEventListener('click', () => dlg.close());
  document.getElementById('email-non').addEventListener('click', () => dlg.close());
  dlg.addEventListener('click', ev => { if (ev.target === dlg) dlg.close(); });   // clic à côté : fermer
  dlg.addEventListener('close', () => { clearInterval(minuterie); courant = null; });
  formEchanges.addEventListener('submit', () => { formEchanges.querySelector('button[type=submit]').disabled = true; });

  // Avis pressenti : enregistré dès le choix (trace dans la concertation), sans recharger la page
  choixPressenti.addEventListener('change', async () => {
    if (!courant) return;
    couleurChoix();
    choixPressenti.disabled = true;
    const corps = new URLSearchParams({ action: 'pressenti', csrf: CSRF, dossier: courant.dossier, valeur: choixPressenti.value });
    const ok = await demander({ method: 'POST', body: corps });
    choixPressenti.disabled = false;
    // Le menu reprend l'avis enregistré (celui du serveur, ou l'ancien en cas d'échec)
    if (courant) { choixPressenti.value = courant.bouton.dataset.pressenti || ''; couleurChoix(); fil.scrollTop = fil.scrollHeight; choixPressenti.focus(); }
  });

  formMessage.addEventListener('submit', async ev => {
    ev.preventDefault();
    const zone = formMessage.elements.texte;
    if (!zone.value.trim() || !courant) return;
    const bouton = formMessage.querySelector('button.envoyer');
    bouton.disabled = true;
    const corps = new URLSearchParams({ action: 'message', csrf: CSRF, dossier: courant.dossier, texte: zone.value });
    const ok = await demander({ method: 'POST', body: corps });
    if (ok && !info.classList.contains('erreur')) { zone.value = ''; fil.scrollTop = fil.scrollHeight; }
    bouton.disabled = false;
    zone.focus();
  });
  // Ctrl+Entrée (ou Cmd+Entrée) : envoyer ; Entrée seule : nouvelle ligne
  formMessage.elements.texte.addEventListener('keydown', ev => {
    if (ev.key === 'Enter' && (ev.ctrlKey || ev.metaKey)) { ev.preventDefault(); formMessage.requestSubmit(); }
  });
}

// ---------- Annotation du vœu : fenêtre d'écriture (enregistrée sur la plateforme) ----------
const dlgAnnot = document.getElementById('dialogue-annotation');
if (dlgAnnot) {
  const formAnnot = document.getElementById('form-annotation');
  const infoAnnot = document.getElementById('da-info');
  const zoneAnnot = formAnnot.elements.texte;
  const boutonAnnot = formAnnot.querySelector('button[type=submit]');
  let annotCourante = null;
  const fermerAnnot = () => dlgAnnot.close();
  dlgAnnot.querySelector('button.fermer').addEventListener('click', fermerAnnot);
  document.getElementById('da-annuler').addEventListener('click', fermerAnnot);
  dlgAnnot.addEventListener('click', ev => { if (ev.target === dlgAnnot) fermerAnnot(); });
  dlgAnnot.addEventListener('close', () => { annotCourante = null; });

  document.querySelectorAll('button.annoter').forEach(b => b.addEventListener('click', () => {
    const td = b.closest('td');
    annotCourante = { bouton: b, td };
    document.getElementById('da-titre').textContent = 'Annotation « ' + b.dataset.voeu + ' » – dossier n° ' + b.dataset.dossier + ' – ' + b.dataset.candidat;
    document.getElementById('da-voeu').textContent = '« ' + b.dataset.voeu + ' »';
    document.getElementById('da-dernier').hidden = !b.dataset.dernier;
    zoneAnnot.value = td.querySelector('.annot-texte').textContent;
    infoAnnot.textContent = 'Texte visible tel quel dans la colonne « Annotation » des lycées concernés. Laisser vide pour l’effacer.';
    infoAnnot.classList.remove('erreur');
    boutonAnnot.disabled = false;
    dlgAnnot.showModal();
    zoneAnnot.focus();
  }));

  formAnnot.addEventListener('submit', async ev => {
    ev.preventDefault();
    if (!annotCourante) return;
    const { bouton, td } = annotCourante;
    boutonAnnot.disabled = true;
    infoAnnot.classList.remove('erreur');
    infoAnnot.textContent = 'Enregistrement sur la plateforme…';
    try {
      const rep = await fetch(ADRESSE, { method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json' },
        body: new URLSearchParams({ action: 'annotation', csrf: CSRF, dossier: bouton.dataset.dossier, texte: zoneAnnot.value }) });
      if (!(rep.headers.get('Content-Type') || '').includes('application/json')) throw new Error('session');
      const r = await rep.json();
      if (!r.ok) throw new Error(r.erreur);
      // Cellule mise à jour : texte, bouton « Ajouter » ou crayon
      td.querySelector('.annot-texte').textContent = r.texte;
      td.dataset.tri = r.texte;
      bouton.classList.toggle('modifier', r.texte !== '');
      bouton.lastChild.replaceWith(r.texte === ''
        ? document.createTextNode('Ajouter')
        : Object.assign(document.createElement('span'), { className: 'invisible', textContent: 'Modifier' }));
      bouton.title = (r.texte === '' ? 'Écrire' : 'Modifier') + ' l’annotation de votre lycée (visible des lycées suivants)';
      fermerAnnot();
    } catch (e) {
      infoAnnot.classList.add('erreur');
      infoAnnot.textContent = e.message === 'session'
        ? 'Votre connexion a expiré : rechargez la page (l’annotation n’a pas été enregistrée).'
        : (e.message && e.message !== 'Failed to fetch' ? e.message : 'Le serveur ne répond pas. Réessayez dans un instant.');
      boutonAnnot.disabled = false;
    }
  });
}

// « Les afficher en premier » : dossiers avec de nouveaux messages en tête du tableau
const voirNouveaux = document.getElementById('voir-nouveaux');
if (voirNouveaux) voirNouveaux.addEventListener('click', () => {
  const td = document.querySelector('td.statut[data-nonlus]');
  if (!td) return;
  const corps = td.closest('tbody');
  const n = tr => parseInt(tr.querySelector('td.statut').dataset.nonlus || '0', 10);
  [...corps.rows].map((tr, i) => [tr, i]).sort((a, b) => (n(b[0]) > 0) - (n(a[0]) > 0) || a[1] - b[1])
    .forEach(([tr]) => corps.appendChild(tr));
  corps.closest('table').querySelectorAll('th').forEach(x => x.removeAttribute('aria-sort'));
});

// Tri des tableaux en cliquant sur un titre de colonne
document.querySelectorAll('table.triable').forEach(table => {
  table.querySelectorAll('th').forEach((th, col) => {
    th.addEventListener('click', () => {
      const asc = th.getAttribute('aria-sort') !== 'ascending';
      table.querySelectorAll('th').forEach(x => x.removeAttribute('aria-sort'));
      th.setAttribute('aria-sort', asc ? 'ascending' : 'descending');
      const corps = table.tBodies[0];
      const val = tr => { const td = tr.children[col]; return td.dataset.tri ?? td.textContent.trim(); };
      [...corps.rows]
        .sort((a, b) => val(a).localeCompare(val(b), 'fr', { numeric: true, sensitivity: 'base' }) * (asc ? 1 : -1))
        .forEach(tr => corps.appendChild(tr));
    });
  });
});

// Style 2 : surlignage qui glisse d'une ligne à l'autre, indicateur d'onglet qui glisse
document.querySelectorAll('.defil').forEach(boite => {
  const corps = boite.querySelector('tbody');
  if (!corps) return;
  const s = document.createElement('div');
  s.className = 'survol';
  s.setAttribute('aria-hidden', 'true');
  boite.prepend(s);
  let ligne = null;
  const placer = (tr, sansMouvement) => {
    if (sansMouvement) s.style.transition = 'opacity 80ms';
    s.style.width = (tr.offsetWidth - 8) + 'px';   // toute la largeur du tableau, même au-delà de la zone visible
    s.style.transform = 'translateY(' + tr.offsetTop + 'px) scaleY(' + tr.offsetHeight / 100 + ')';
    if (sansMouvement) { s.offsetWidth; s.style.transition = ''; }   // première apparition : sur place, puis glisse
  };
  corps.addEventListener('pointerover', ev => {
    const tr = ev.target.closest('tr');
    if (!tr || tr === ligne) return;
    placer(tr, !s.classList.contains('visible'));
    ligne = tr;
    s.classList.add('visible');
  });
  boite.addEventListener('pointerleave', () => { s.classList.remove('visible'); ligne = null; });
  // Tri ou réordonnancement : on recale
  new MutationObserver(() => { if (ligne) placer(ligne, true); }).observe(corps, { childList: true });
});

for (const barre of document.querySelectorAll('.onglets')) {
  const ind = document.createElement('span');
  ind.className = 'indicateur';
  ind.setAttribute('aria-hidden', 'true');
  barre.append(ind);
  const caler = sansMouvement => {
    const b = barre.querySelector('[aria-selected=true]');
    if (!b || !b.offsetWidth) return;
    if (sansMouvement) ind.style.transition = 'none';
    ind.style.transform = 'translateX(' + b.offsetLeft + 'px) scaleX(' + b.offsetWidth / 100 + ')';
    if (sansMouvement) { ind.offsetWidth; ind.style.transition = ''; }
  };
  new MutationObserver(() => caler(false)).observe(barre, { subtree: true, attributes: true, attributeFilter: ['aria-selected'] });
  if (barre.id === 'dd-onglets') {
    document.querySelectorAll('button.ouvrir-dossier').forEach(b => b.addEventListener('click', () => requestAnimationFrame(() => caler(true))));
  } else {
    requestAnimationFrame(() => caler(true));   // onglets de la page : en place dès l'affichage
  }
  addEventListener('resize', () => caler(true));
}

// ---------- Actualisation automatique ----------
// Chaque minute, quand l'onglet est visible (et aussitôt quand on y revient) : la page demande
// l'empreinte de ses données ; si elle a changé, la page se recharge, au même endroit et avec le
// même tri, sauf si l'utilisateur est occupé (fenêtre ouverte, saisie, sélection, sauvegarde lancée).
const SIGNATURE = <?= json_encode($signature) ?>;
let formulaireModifie = false, actualiserArrete = false;
document.querySelectorAll('main form').forEach(f => { if (!f.closest('dialog')) f.addEventListener('input', () => { formulaireModifie = true; }); });

function occupe() {
  const actif = document.activeElement;
  return document.querySelector('dialog[open]') || formulaireModifie
    || (actif && actif.matches('input, textarea, select'))
    || (lienSauvegarde && lienSauvegarde.dataset.lance)
    || document.querySelector('#form-passage button:disabled')   // passage du script en cours (onglet Admin)
    || String(window.getSelection ? window.getSelection() : '').trim() !== '';
}

function memoriser() {
  const tris = [...document.querySelectorAll('table.triable')].map(t => {
    const th = t.querySelector('th[aria-sort]');
    return th ? [[...th.parentNode.children].indexOf(th), th.getAttribute('aria-sort')] : null;
  });
  try { sessionStorage.setItem('ats-actualisation', JSON.stringify({ y: scrollY, tris })); } catch (e) {}
}

async function verifier() {
  if (actualiserArrete || document.visibilityState !== 'visible') return;
  try {
    const rep = await fetch(ADRESSE + '&maj=1', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
    if (!(rep.headers.get('Content-Type') || '').includes('application/json')) { actualiserArrete = true; return; }   // connexion expirée
    const r = await rep.json();
    if (r.signature === SIGNATURE) {
      document.querySelectorAll('.maj').forEach(el => { el.textContent = r.maj; });
    } else if (!occupe()) {
      memoriser();
      location.replace(ADRESSE);   // sans les messages ponctuels (?enregistre=1…)
    }
  } catch (e) { /* serveur injoignable : nouvel essai à la minute suivante */ }
}
setInterval(verifier, 60000);
document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') verifier(); });

// Contacter un collègue d'un autre lycée : liste du lycée choisi, copie de l'adresse
(() => {
  const choix = document.getElementById('choix-collegues');
  if (!choix) return;
  const montrer = () => document.querySelectorAll('.contacter [data-groupe]').forEach(el => { el.hidden = el.dataset.groupe !== choix.value; });
  try { const v = sessionStorage.getItem('ats-collegues'); if (v && choix.querySelector('option[value="' + CSS.escape(v) + '"]')) choix.value = v; } catch (e) {}
  montrer();
  choix.addEventListener('change', () => { montrer(); try { sessionStorage.setItem('ats-collegues', choix.value); } catch (e) {} });
  document.querySelectorAll('button.copier').forEach(b => b.addEventListener('click', async () => {
    try {
      await navigator.clipboard.writeText(b.dataset.adresse);
      b.textContent = 'Copié ✓';
    } catch (e) {   // presse-papiers refusé : on sélectionne l'adresse pour Ctrl+C
      const s = b.closest('li').querySelector('.adresse');
      const r = document.createRange(); r.selectNodeContents(s);
      getSelection().removeAllRanges(); getSelection().addRange(r);
      b.textContent = 'Ctrl+C';
    }
    setTimeout(() => { b.textContent = 'Copier'; }, 1800);
  }));
})();

// Mes statistiques : bulle noire au survol (data-bulle = lignes « classe de pastille|texte », '' = titre)
(() => {
  const panneau = document.getElementById('rg-statistiques');
  if (!panneau) return;
  panneau.querySelectorAll('[data-bulle] > title').forEach(t => t.remove());   // pas de bulle native en double
  const bulle = document.createElement('div');
  bulle.className = 'st-bulle';
  bulle.setAttribute('role', 'tooltip');
  bulle.hidden = true;
  document.body.appendChild(bulle);
  let cible = null;
  function remplir(el) {
    bulle.replaceChildren();
    el.dataset.bulle.split('\n').forEach(ligne => {
      const i = ligne.indexOf('|');
      const classe = ligne.slice(0, i), texte = ligne.slice(i + 1);
      const div = document.createElement('div');
      if (classe) {
        div.className = 'st-b-ligne';
        const p = document.createElement('span');
        p.className = classe;
        div.append(p, texte);
      } else {
        div.className = 'st-b-titre';
        div.textContent = texte;
      }
      bulle.appendChild(div);
    });
  }
  function placer(x, y) {
    const l = bulle.offsetWidth, h = bulle.offsetHeight;
    let gx = x + 14, gy = y + 14;
    if (gx + l > innerWidth - 8) gx = Math.max(8, x - 14 - l);
    if (gy + h > innerHeight - 8) gy = Math.max(8, y - 14 - h);
    bulle.style.left = gx + 'px';
    bulle.style.top = gy + 'px';
  }
  panneau.addEventListener('pointermove', e => {
    const el = e.target.closest('[data-bulle]');
    if (!el) { cible = null; bulle.hidden = true; return; }
    if (el !== cible) { cible = el; remplir(el); bulle.hidden = false; }
    placer(e.clientX, e.clientY);
  });
  panneau.addEventListener('pointerleave', () => { cible = null; bulle.hidden = true; });
  addEventListener('scroll', () => { cible = null; bulle.hidden = true; }, { passive: true });
})();

// Après un rechargement automatique : même tri, même position
(() => {
  let etat = null;
  try { etat = JSON.parse(sessionStorage.getItem('ats-actualisation') || 'null'); sessionStorage.removeItem('ats-actualisation'); } catch (e) {}
  if (!etat) return;
  document.querySelectorAll('table.triable').forEach((t, k) => {
    const tri = (etat.tris || [])[k];
    const th = tri && t.querySelectorAll('th')[tri[0]];
    if (!th) return;
    for (let n = 0; n < 2 && th.getAttribute('aria-sort') !== tri[1]; n++) th.click();
  });
  scrollTo(0, etat.y || 0);
})();
</script>
<?php
page(($nonlus_total ? "($nonlus_total) " : '') . titre_tableau() . ' – ' . $groupe['label'], ob_get_clean());

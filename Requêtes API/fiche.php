<?php
// ============================================================
// Fiche de candidature d'une page (PDF A4), en tête de l'aperçu d'un dossier (pieces.php).
// À placer à côté de pieces.php.
//
// Reprend la présentation de la page 1 du dossier papier (dossier_candidature_ATS_2027_v0.pdf)
// avec les réponses du formulaire de la démarche, et, pour chaque vœu, la décision du lycée,
// sa date et la date de transfert au vœu suivant (registre dossiers.json).
// Construite à chaque demande : toujours à jour, rien n'est stocké.
// PDF écrit à la main (polices standard Helvetica et Times-Bold, codage WinAnsi : tous les
// accents français et « œ »), sans bibliothèque. Un caractère absent de ce codage devient « ? ».
// ============================================================

const FICHE_H = 841.89;   // hauteur A4 en points ; les positions sont comptées depuis le haut

// Largeurs (millièmes de corps) des caractères 32 à 255 en WinAnsi, polices standard du PDF
const FICHE_LARGEURS = [
    'F1' => '278,278,355,556,556,889,667,191,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,278,278,584,584,584,556,1015,667,667,722,722,667,611,778,722,278,500,667,556,833,722,778,667,778,722,667,611,722,667,944,667,667,611,278,278,278,469,556,333,556,556,500,556,556,278,556,556,222,222,500,222,833,556,556,556,556,333,500,278,556,500,722,500,500,500,334,260,334,584,761,556,0,222,556,333,1000,556,556,333,1000,667,333,1000,0,611,0,0,222,222,333,333,350,556,1000,333,1000,500,333,944,0,500,667,278,333,556,556,556,556,260,556,333,737,370,556,584,333,737,333,400,584,333,333,333,556,537,278,333,333,365,556,834,834,834,611,667,667,667,667,667,667,1000,722,667,667,667,667,278,278,278,278,722,722,778,778,778,778,778,584,778,722,722,722,722,667,667,611,556,556,556,556,556,556,889,500,556,556,556,556,278,278,278,278,556,556,556,556,556,556,556,584,611,556,556,556,556,500,556,500',
    'F2' => '278,333,474,556,556,889,722,238,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,333,333,584,584,584,611,975,722,722,722,722,667,611,778,722,278,556,722,611,833,722,778,667,778,722,667,611,722,667,944,667,667,611,333,278,333,584,556,333,556,611,556,611,556,333,611,611,278,278,556,278,889,611,611,611,611,389,556,333,611,556,778,556,556,500,389,280,389,584,761,556,0,278,556,500,1000,556,556,333,1000,667,333,1000,0,611,0,0,278,278,500,500,350,556,1000,333,1000,556,333,944,0,500,667,278,333,556,556,556,556,280,556,333,737,370,556,584,333,737,333,400,584,333,333,333,611,556,278,333,333,365,556,834,834,834,611,722,722,722,722,722,722,1000,722,667,667,667,667,278,278,278,278,722,722,778,778,778,778,778,584,778,722,722,722,722,667,667,611,556,556,556,556,556,556,889,556,556,556,556,556,278,278,278,278,611,611,611,611,611,611,611,584,611,611,611,611,611,556,611,556',
    'F3' => '250,333,555,500,500,1000,833,278,333,333,500,570,250,333,250,278,500,500,500,500,500,500,500,500,500,500,333,333,570,570,570,500,930,722,667,722,722,667,611,778,778,389,500,778,667,944,722,778,611,778,722,556,667,722,722,1000,722,722,667,333,278,333,581,500,333,500,556,444,556,444,333,500,556,278,333,556,278,833,556,500,556,556,444,389,333,556,500,722,500,500,444,394,220,394,520,761,500,0,333,500,500,1000,500,500,333,1000,556,333,1000,0,667,0,0,333,333,500,500,350,500,1000,333,1000,389,333,722,0,444,722,250,333,500,500,500,500,220,500,333,747,300,500,570,333,747,333,400,570,300,300,333,556,540,250,333,300,330,500,750,750,750,500,722,722,722,722,722,722,1000,722,667,667,667,667,389,389,389,389,722,722,778,778,778,778,778,570,778,722,722,722,722,722,611,556,500,500,500,500,500,500,722,444,444,444,444,444,278,278,278,278,500,556,500,500,500,500,500,570,500,556,556,556,556,500,556,500',
];

const FICHE_STATUTS = ['accepte' => 'Admis', 'refuse' => 'Refusé', 'ls' => 'Liste supplémentaire',
    'sans_suite' => 'Classé sans suite', 'en_instruction' => 'En instruction', 'en_construction' => 'En attente',
    'reaffecte' => 'Réaffecté'];

function fiche_norm($t) { return mb_strtolower(preg_replace('/\s+/u', ' ', trim((string)$t)), 'UTF-8'); }
// Texte en Windows-1252 (polices standard du PDF). Une lettre absente de cet encodage
// (ş, ł, ő, ğ…) perd son accent au lieu de devenir « ? » : Şahin -> Sahin.
function fiche_ansi($t) {
    $t = preg_replace('/\s+/u', ' ', (string)$t);
    $t = preg_replace_callback('/[^\x00-\x7F]/u', function ($m) {
        $c = $m[0];
        if (mb_convert_encoding(mb_convert_encoding($c, 'Windows-1252', 'UTF-8'), 'UTF-8', 'Windows-1252') === $c) return $c;
        $sans = ['ł' => 'l', 'Ł' => 'L', 'đ' => 'd', 'Đ' => 'D', 'ı' => 'i', 'ħ' => 'h', 'Ħ' => 'H', 'ŧ' => 't', 'Ŧ' => 'T'][$c] ?? null;
        if ($sans !== null) return $sans;
        $d = class_exists('Normalizer') ? preg_replace('/\p{Mn}+/u', '', (string)Normalizer::normalize($c, Normalizer::FORM_KD)) : '';
        return ($d !== '' && mb_convert_encoding(mb_convert_encoding($d, 'Windows-1252', 'UTF-8'), 'UTF-8', 'Windows-1252') === $d) ? $d : '?';
    }, $t);
    return trim(mb_convert_encoding($t, 'Windows-1252', 'UTF-8'));
}
function fiche_date($iso) { return $iso ? date('d/m/Y', strtotime($iso)) : ''; }

class FichePdf {
    public $ops = '';
    private $l = [];

    function __construct() {
        foreach (FICHE_LARGEURS as $f => $s) $this->l[$f] = array_map('intval', explode(',', $s));
    }
    function largeur($a, $f, $t) {
        $w = 0;
        for ($i = 0, $n = strlen($a); $i < $n; $i++) { $o = ord($a[$i]); if ($o >= 32) $w += $this->l[$f][$o - 32]; }
        return $w * $t / 1000;
    }
    // Texte sur une ligne ; $max : largeur au-delà de laquelle il est coupé avec « … » ($suite : « … » forcé)
    function texte($x, $y, $txt, $t = 9, $f = 'F1', $align = 'g', $max = 0, $suite = false, $blanc = false) {
        $a = fiche_ansi($txt);
        if ($a === '') return;
        if ($max > 0 && ($suite || $this->largeur($a, $f, $t) > $max)) {
            while ($a !== '' && $this->largeur($a . "\x85", $f, $t) > $max) $a = substr($a, 0, -1);
            $a = rtrim($a) . "\x85";
        }
        $w = $this->largeur($a, $f, $t);
        if ($align === 'c') $x -= $w / 2;
        elseif ($align === 'd') $x -= $w;
        $e = strtr($a, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']);
        $this->ops .= ($blanc ? '1 g ' : '0 g ') . sprintf("BT /%s %.1F Tf %.2F %.2F Td (%s) Tj ET\n", $f, $t, $x, FICHE_H - $y, $e);
    }
    // Texte sur plusieurs lignes (au plus $maxl, la dernière terminée par « … » si le texte est plus long)
    function paragraphe($x, $y, $txt, $larg, $t = 9, $f = 'F1', $inter = 11, $maxl = 3) {
        $lignes = [];
        $cour = '';
        foreach (preg_split('/\s+/u', trim((string)$txt), -1, PREG_SPLIT_NO_EMPTY) as $m) {
            $essai = $cour === '' ? $m : "$cour $m";
            if ($cour !== '' && $this->largeur(fiche_ansi($essai), $f, $t) > $larg) { $lignes[] = $cour; $cour = $m; }
            else $cour = $essai;
        }
        if ($cour !== '') $lignes[] = $cour;
        $coupe = count($lignes) > $maxl;
        $lignes = array_slice($lignes, 0, $maxl);
        foreach ($lignes as $i => $l) $this->texte($x, $y + $i * $inter, $l, $t, $f, 'g', $larg, $coupe && $i === $maxl - 1);
    }
    function cadre($x, $y, $w, $h, $ep = 0.6) {
        $this->ops .= sprintf("%.1F w %.2F %.2F %.2F %.2F re S\n", $ep, $x, FICHE_H - $y - $h, $w, $h);
    }
    function plein($x, $y, $w, $h, $gris = 0) {
        $this->ops .= sprintf("%.2F g %.2F %.2F %.2F %.2F re f 0 g\n", $gris, $x, FICHE_H - $y - $h, $w, $h);
    }
    function trait($x1, $y1, $x2, $y2, $ep = 0.6) {
        $this->ops .= sprintf("%.1F w %.2F %.2F m %.2F %.2F l S\n", $ep, $x1, FICHE_H - $y1, $x2, FICHE_H - $y2);
    }
    // Case de saisie (cadre fin) avec sa valeur
    function champ($x, $y, $w, $v, $t = 9, $h = 14) {
        $this->cadre($x, $y, $w, $h, 0.5);
        $this->texte($x + 3, $y + $h - 4, $v, $t, 'F1', 'g', $w - 6);
    }
    // Case à cocher (croix si $oui)
    function coche($x, $y, $oui, $c = 8) {
        $this->cadre($x, $y, $c, $c, 0.6);
        if ($oui) {
            $this->ops .= sprintf("1.2 w %.2F %.2F m %.2F %.2F l %.2F %.2F m %.2F %.2F l S\n",
                $x + 1.5, FICHE_H - $y - 1.5, $x + $c - 1.5, FICHE_H - $y - $c + 1.5,
                $x + $c - 1.5, FICHE_H - $y - 1.5, $x + 1.5, FICHE_H - $y - $c + 1.5);
        }
    }
    function pdf($titre) {
        $c = $this->ops;
        $objs = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595.28 841.89] '
               . '/Resources << /Font << /F1 5 0 R /F2 6 0 R /F3 7 0 R >> >> /Contents 4 0 R >>',
            4 => '<< /Length ' . strlen($c) . " >>\nstream\n$c\nendstream",
            5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            6 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
            7 => '<< /Type /Font /Subtype /Type1 /BaseFont /Times-Bold /Encoding /WinAnsiEncoding >>',
            8 => '<< /Title <FEFF' . strtoupper(bin2hex(mb_convert_encoding($titre, 'UTF-16BE', 'UTF-8')))
               . '> /Producer (Candidatures ATS) >>',
        ];
        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $pos = [];
        foreach ($objs as $i => $o) { $pos[$i] = strlen($out); $out .= "$i 0 obj\n$o\nendobj\n"; }
        $xref = strlen($out);
        $out .= "xref\n0 9\n0000000000 65535 f \n";
        foreach ($pos as $p) $out .= sprintf("%010d 00000 n \n", $p);
        return $out . "trailer\n<< /Size 9 /Root 1 0 R /Info 8 0 R >>\nstartxref\n$xref\n%EOF\n";
    }
}

// $d : dossier lu par l'API (pieces.php) ; $reg : dossier du registre (ou null) ; renvoie le PDF
function fiche_candidature($d, $reg) {
    // Champs du formulaire, rangés par rubrique (deux champs « Adresse » : candidat et responsable)
    $c = ['candidat' => [], 'responsable' => [], 'autre' => []];
    $rub = 'candidat';
    foreach ($d['champs'] as $x) {
        $l = fiche_norm($x['label']);
        if (($x['__typename'] ?? '') === 'TextChamp' && (string)($x['stringValue'] ?? '') === '') {
            if (strpos($l, 'responsable') !== false) { $rub = 'responsable'; continue; }
            if ($l === 'vœux' || $l === 'voeux') { $rub = 'autre'; continue; }
        }
        if (!isset($c[$rub][$l])) $c[$rub][$l] = $x;
    }
    // $lab : un libellé ou une liste (nouveau libellé d'abord, puis les anciens) ; ponctuation, espaces et accents ignorés
    $ch = function ($r, $lab) use ($c) {
        foreach ((array)$lab as $l) {
            if (isset($c[$r][fiche_norm($l)])) return $c[$r][fiche_norm($l)];
            foreach ($c[$r] as $k => $x) if (cle_libelle($k) === cle_libelle($l)) return $x;
        }
        return [];
    };
    $v = function ($r, $lab) use ($ch) { return trim((string)($ch($r, $lab)['stringValue'] ?? '')); };
    $dem = $d['demandeur'] ?? [];
    $num = (int)$d['number'];
    $nom_maj = mb_strtoupper((string)($dem['nom'] ?? ''), 'UTF-8');

    $p = new FichePdf();
    $X0 = 30; $X1 = 565;

    // ---- En-tête : trois colonnes ----
    $p->cadre($X0, 28, $X1 - $X0, 150); $p->trait(175, 28, 175, 178); $p->trait(380, 28, 380, 178);
    $p->texte(36, 42, "Académie d'origine du Bac + 2 :", 7.5);
    $p->champ(36, 48, 133, $v('candidat', "Académie d'origine"));
    $p->texte(36, 82, "Établissement et ville du BTS / IUT :", 7.5);
    $p->cadre(36, 88, 133, 82, 0.5);
    $p->paragraphe(40, 100, $v('candidat', ["Établissement et ville du BTS ou de l'IUT", "Établissement et ville d'origine"]), 125, 9, 'F1', 11, 6);
    $p->texte(277.5, 44, "MINISTÈRE DE L'ÉDUCATION NATIONALE", 7.5, 'F1', 'c');
    $p->texte(277.5, 72, "DEMANDE D'ADMISSION EN", 14, 'F3', 'c');
    $p->texte(277.5, 96, 'CLASSE PRÉPARATOIRE', 14, 'F3', 'c');
    $p->texte(277.5, 124, 'ATS Ingénierie Industrielle', 14, 'F3', 'c');
    $p->texte(277.5, 146, "Réservée aux titulaires d'un B.T.S., D.U.T. ou B.U.T. industriel", 6.5, 'F1', 'c');
    $p->texte(277.5, 168, "Dossier n° $num", 9, 'F2', 'c');
    $p->texte(386, 42, 'Baccalauréat obtenu (et spécialité) :', 7.5);
    $p->cadre(386, 48, 173, 38, 0.5);
    $p->paragraphe(390, 60, $v('candidat', 'Baccalauréat obtenu et spécialité'), 165, 9, 'F1', 11, 3);
    $p->texte(386, 102, 'Diplôme obtenu ou préparé (et spécialité) :', 7.5, 'F2');
    $p->cadre(386, 108, 173, 62, 0.5);
    $p->paragraphe(390, 120, $v('candidat', ['Diplôme obtenu ou préparé : BTS + spécialité , BUT2 + spécialité, BUT3 + spécialité', 'BTS, BUT2 ou BUT3 et spécialité']), 165, 9, 'F1', 11, 5);

    // ---- Candidat (gauche) et scolarité (droite) ----
    $Y = 178; $BAS = 548;
    $p->cadre($X0, $Y, $X1 - $X0, $BAS - $Y); $p->trait(380, $Y, 380, $BAS);
    $civ = ['M' => 'M.', 'Mme' => 'Mme'][$dem['civilite'] ?? ''] ?? (string)($dem['civilite'] ?? '');
    $y = $Y + 12;
    $p->texte(36, $y + 10, 'Civilité :', 8); $p->champ(72, $y, 32, $civ);
    $p->texte(112, $y + 10, 'NOM :', 8); $p->champ(138, $y, 236, $nom_maj);
    $y += 22;
    $p->texte(36, $y + 10, 'Prénom :', 8); $p->champ(72, $y, 302, $dem['prenom'] ?? '');
    $y += 22;
    $ne = $ch('candidat', 'Né(e) le');
    $p->texte(36, $y + 10, 'Né(e) le :', 8);
    $p->champ(72, $y, 62, fiche_date($ne['date'] ?? null) ?: (($ne['stringValue'] ?? '') ?: fiche_date($dem['dateDeNaissance'] ?? null)));
    $p->texte(140, $y + 10, 'à', 8); $p->champ(150, $y, 150, $v('candidat', 'Ville de naissance'));
    $p->texte(306, $y + 10, 'Départ. :', 8); $p->champ(340, $y, 34, explode(' - ', $v('candidat', 'Département de naissance'))[0]);
    $y += 26;
    $adr = $ch('candidat', 'Adresse')['address'] ?? [];
    $p->texte(36, $y, 'Adresse :', 8, 'F2'); $y += 6;
    $p->texte(36, $y + 10, 'Rue :', 8); $p->champ(72, $y, 302, ($adr['streetAddress'] ?? '') ?: $v('candidat', 'Adresse'));
    $y += 22;
    $p->texte(36, $y + 10, 'Code postal :', 8); $p->champ(86, $y, 50, $adr['postalCode'] ?? '');
    $p->texte(142, $y + 10, 'Ville :', 8); $p->champ(166, $y, 208, $adr['cityName'] ?? '');
    $y += 22;
    $p->texte(36, $y + 10, 'Tél. (portable) :', 8); $p->champ(100, $y, 274, $v('candidat', 'Numéro de téléphone portable'));
    $y += 22;
    $mel = $v('candidat', 'Adresse électronique') ?: (string)($d['usager']['email'] ?? '');
    $p->texte(36, $y + 10, 'Mél :', 8); $p->champ(72, $y, 302, $mel);
    $y += 30;
    $p->texte(36, $y, 'Personne responsable (responsable légal) :', 8, 'F2'); $y += 6;
    $p->texte(36, $y + 10, 'Civilité :', 8); $p->champ(72, $y, 32, $v('responsable', 'Civilité'));
    $p->texte(112, $y + 10, 'Prénom et nom :', 8); $p->champ(172, $y, 202, $v('responsable', 'Prénom et nom'));
    $y += 22;
    $ra = $ch('responsable', 'Adresse')['address'] ?? [];
    $p->texte(36, $y + 10, 'Rue :', 8); $p->champ(72, $y, 302, ($ra['streetAddress'] ?? '') ?: $v('responsable', 'Adresse'));
    $y += 22;
    $p->texte(36, $y + 10, 'Code postal :', 8); $p->champ(86, $y, 50, $ra['postalCode'] ?? '');
    $p->texte(142, $y + 10, 'Ville :', 8); $p->champ(166, $y, 208, $ra['cityName'] ?? '');
    $y += 22;
    $p->texte(36, $y + 10, 'Tél. :', 8); $p->champ(72, $y, 302, $v('responsable', 'Téléphone'));

    // Droite : qualité demandée, bourse, langue, autres formations
    $y = $Y + 16;
    $p->texte(386, $y, 'Qualité demandée :', 8, 'F2');
    $q = fiche_norm($v('candidat', 'Qualité demandée'));
    $connue = false;
    foreach (['Externe', 'Demi-pensionnaire', 'Interne', 'Interne-externé'] as $i => $opt) {
        $oui = $q === fiche_norm($opt);
        $connue = $connue || $oui;
        $p->coche(400, $y + 7 + $i * 13, $oui); $p->texte(413, $y + 14 + $i * 13, $opt, 8);
    }
    if ($q !== '' && !$connue) $p->texte(400, $y + 14 + 4 * 13, $v('candidat', 'Qualité demandée'), 8, 'F1', 'g', 155);
    $y += 76;
    $b = fiche_norm($v('candidat', 'Êtes-vous boursier ?'));
    $p->texte(386, $y, 'Boursier :', 8, 'F2');
    $p->coche(430, $y - 7, in_array($b, ['true', 'oui'], true)); $p->texte(441, $y, 'OUI', 8);
    $p->coche(465, $y - 7, in_array($b, ['false', 'non'], true)); $p->texte(476, $y, 'NON', 8);
    $y += 14;
    $p->texte(386, $y + 10, 'Échelon :', 8, 'F2'); $p->champ(426, $y, 60, $v('candidat', 'Échelon'));
    $y += 26; $p->trait(380, $y, $X1, $y);
    $p->texte(386, $y + 14, 'Langue vivante obligatoire pour cette C.P.G.E. :', 7.5);
    $p->texte(472.5, $y + 36, 'ANGLAIS', 12, 'F3', 'c');
    $y += 48; $p->trait(380, $y, $X1, $y);
    $p->texte(386, $y + 14, 'Autres formations demandées parallèlement', 7.5);
    $p->texte(386, $y + 23, 'sur dossier ou concours :', 7.5);
    $autres = [];
    foreach ($c['candidat'] as $l => $x) {
        if (strpos($l, 'autres formations') === false) continue;
        foreach ($x['rows'] ?? [] as $r) {
            $t = implode(' – ', array_filter(array_map(fn($z) => trim((string)($z['stringValue'] ?? '')), $r['champs'])));
            if ($t !== '') $autres[] = $t;
        }
    }
    for ($i = 0; $i < 5; $i++) $p->champ(386, $y + 30 + $i * 18, 173, $autres[$i] ?? '');
    if (count($autres) > 5) $p->texte(386, $y + 30 + 5 * 18 + 8, '+ ' . (count($autres) - 5) . ' autre(s)', 7);

    // ---- Date de la demande ----
    $y = $BAS;
    $p->cadre($X0, $y, $X1 - $X0, 30); $p->trait(200, $y, 200, $y + 30);
    $p->texte(36, $y + 12, "Date de la demande d'admission :", 7.5);
    $p->texte(36, $y + 24, fiche_date($d['dateDepot'] ?? null), 9, 'F2');
    $p->texte(206, $y + 12, 'Dossier déposé sur demarche.numerique.gouv.fr (un seul dossier par candidat, trois vœux au maximum).', 7.5);
    $p->texte(206, $y + 24, 'Fiche établie le ' . date('d/m/Y à H:i') . " d'après ce dossier et le suivi des décisions des lycées.", 7.5);

    // ---- Vœux, avec la décision de chaque lycée (registre) ----
    $y = $BAS + 40;
    $p->plein($X0, $y, $X1 - $X0, 16, 0.85); $p->cadre($X0, $y, $X1 - $X0, 16);
    $p->texte(297.5, $y + 11.5, "ÉTABLISSEMENTS D'ACCUEIL DEMANDÉS PAR ORDRE DE PRÉFÉRENCE (3 VŒUX MAXIMUM)", 8.5, 'F2', 'c');
    $y += 16;
    $cols = [$X0, 80, 300, 400, 475, $X1];
    $p->cadre($X0, $y, $X1 - $X0, 22);
    foreach (array_slice($cols, 1, -1) as $x) $p->trait($x, $y, $x, $y + 22 + 3 * 32);
    foreach (['', "Nom de l'établissement + ville", 'Décision du lycée', 'Date de la décision', 'Dossier transféré le'] as $i => $t) {
        $p->texte(($cols[$i] + $cols[$i + 1]) / 2, $y + 14, $t, 7.5, 'F1', 'c');
    }
    $y += 22;
    $passages = array_values($reg['passages'] ?? []);
    for ($r = 1; $r <= 3; $r++) {
        $p->cadre($X0, $y, $X1 - $X0, 32);
        $p->texte(36, $y + 19, ['1er', '2e', '3e'][$r - 1] . ' vœu :', 8);
        $p->paragraphe(86, $y + 13, $v('autre', "Vœu $r"), 208, 8.5, 'F1', 10, 2);
        $idx = null;
        foreach ($passages as $k => $pa) if ((int)($pa['rang'] ?? 0) === $r) $idx = $k;
        if ($idx !== null) {
            $pa = $passages[$idx];
            $decide = in_array($pa['statut'], ['accepte', 'refuse', 'ls', 'sans_suite'], true);
            $p->texte(($cols[2] + $cols[3]) / 2, $y + 19, FICHE_STATUTS[$pa['statut']] ?? $pa['statut'], 8.5, $decide ? 'F2' : 'F1', 'c', 96);
            if ($decide) $p->texte(($cols[3] + $cols[4]) / 2, $y + 19, fiche_date($pa['date'] ?? null), 8.5, 'F1', 'c');
            if (isset($passages[$idx + 1])) $p->texte(($cols[4] + $cols[5]) / 2, $y + 19, fiche_date($passages[$idx + 1]['arrivee'] ?? null), 8.5, 'F1', 'c');
        }
        $y += 32;
    }

    // ---- Diffusion à tous les lycées ----
    $y += 12;
    $dif = '';
    foreach ($c['autre'] as $l => $x) if (strpos($l, 'diffuser') !== false) $dif = fiche_norm($x['stringValue'] ?? '');
    $p->texte(36, $y + 8, "Dans le cas où aucun de mes 3 vœux ne recevrait de réponse positive d'intégration,", 8);
    $p->coche(36, $y + 14, in_array($dif, ['true', 'oui'], true)); $p->texte(48, $y + 21, "j'autorise", 8, 'F2');
    $p->coche(36, $y + 27, in_array($dif, ['false', 'non'], true)); $p->texte(48, $y + 34, "je n'autorise pas", 8, 'F2');
    $p->texte(122, $y + 34, "la diffusion de mon dossier à tous les lycées n'ayant pas finalisé leur recrutement.", 8);

    // ---- Bandeau ----
    $nom = trim(($dem['prenom'] ?? '') . ' ' . $nom_maj);
    $p->plein($X0, 798, $X1 - $X0, 22, 0);
    $p->texte(297.5, 813, "CANDIDATURE ATS – DOSSIER N° $num – $nom", 9.5, 'F2', 'c', 520, false, true);
    return $p->pdf("Fiche de candidature $nom");
}

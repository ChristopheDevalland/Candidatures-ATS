<?php
// Onglet « Mes statistiques » de tableau.php (instructeurs) : le lycée affiché comparé aux autres,
// calculé à partir du registre (dossiers.json) à chaque affichage. Graphiques en SVG écrits ici,
// sans bibliothèque (compatible avec la CSP de tableau.php) ; valeurs au survol : attribut data-bulle
// (lignes « classe de pastille|texte », bulle noire dessinée par le script de tableau.php), <title> en secours sans JS.
//
// Confidentialité : les autres lycées restent anonymes (position seulement), sauf « Lycées demandés
// avec le vôtre », qui ne repose que sur les vœux. Une proportion, un délai ou un taux n'est affiché
// que s'il porte sur au moins STATS_SEUIL dossiers (pour le lycée affiché comme pour les autres).
// Doublons (classés sans suite) exclus.
// « Reçues » = dossiers visibles dans le tableau « Dossiers de votre lycée » (passage_visible(), session.php),
// datés de leur arrivée chez le lycée ; les vœux (rang, lycées demandés avec le vôtre, part en vœu 1)
// décrivent la demande et comptent aussi les dossiers pas encore arrivés.

const STATS_SEUIL = 5;
const STATS_DECISIONS = ['accepte', 'refuse', 'ls'];
const STATS_EN_COURS = ['en_construction', 'en_instruction'];
const STATS_MOIS = ['janv', 'févr', 'mars', 'avr', 'mai', 'juin', 'juil', 'août', 'sept', 'oct', 'nov', 'déc'];
const STATS_ISSUES = ['accepte' => 'Acceptés ailleurs', 'ls' => 'En LS ailleurs',
                      'refuse' => 'Refusés partout', 'en_cours' => 'Encore en cours'];
const STATS_LARGEUR = 720;

function stats_h($t) { return htmlspecialchars((string)$t, ENT_QUOTES, 'UTF-8'); }
function stats_norm($t) { return mb_strtolower(preg_replace('/\s+/u', ' ', trim((string)$t)), 'UTF-8'); }

// Nombre à la française : entier, ou une décimale si besoin (« 4,5 »)
function stats_nb($x) {
    $x = round((float)$x, 1);
    return number_format($x, floor($x) == $x ? 0 : 1, ',', ' ');
}

// Valeur d'un indicateur : pourcentage entier, sinon une décimale au plus
function stats_val($x, $unite) { return ($unite === ' %' ? (string)round($x) : stats_nb($x)) . $unite; }

function stats_quantile(array $v, $q) {
    sort($v);
    $n = count($v);
    if (!$n) return 0;
    $p = ($n - 1) * $q;
    $i = (int)floor($p);
    return $i + 1 < $n ? $v[$i] + ($v[$i + 1] - $v[$i]) * ($p - $i) : $v[$i];
}

// Borne haute « ronde » d'un axe et son pas (1, 2, 5 × 10^k ; 5 graduations au plus)
function stats_axe($max) {
    $max = max(1, (float)$max);
    foreach ([1, 2, 5, 10, 20, 50, 100, 200, 500, 1000, 2000, 5000] as $pas) {
        if (ceil($max / $pas) <= 5) return [ceil($max / $pas) * $pas, $pas];
    }
    return [ceil($max / 10000) * 10000, 10000];
}

function stats_semaine($ts) {           // lundi 00:00 de la semaine de $ts
    return strtotime('monday this week', strtotime(date('Y-m-d', $ts)));
}

function stats_date_courte($ts) { return date('j', $ts) . ' ' . STATS_MOIS[(int)date('n', $ts) - 1]; }

// ------------------------------------------------------------------------------------------
// Calcul
// ------------------------------------------------------------------------------------------
function stats_calculer($registre, $g) {
    $g = (int)$g;
    $par_label = [];
    $labels = [];
    foreach ($registre['groupes'] as $num => $gr) {
        $par_label[stats_norm($gr['label'])] = (int)$num;
        $labels[(int)$num] = $gr['label'];
    }
    $nums = array_keys($labels);
    $cites = array_fill_keys($nums, []);      // groupe => [[rang, dépôt], …]  (vœux : la demande)
    $arrivees = array_fill_keys($nums, []);   // groupe => [arrivée chez le lycée, …]  (dossiers reçus)
    $delais = array_fill_keys($nums, []);     // groupe => [jours entre arrivée et décision, …]
    $decisions = array_fill_keys($nums, 0);
    $acceptes = array_fill_keys($nums, 0);
    $attente = array_fill_keys($nums, 0);
    $co = [];                                 // groupe cité avec le lycée affiché => nb de dossiers
    $issues_moi = array_fill_keys(array_keys(STATS_ISSUES), 0);
    $issues_tous = $issues_moi;

    foreach ($registre['dossiers'] as $d) {
        $etat = $d['etat'] ?? '';
        if ($etat === 'sans_suite') continue;   // doublons
        $depot = strtotime($d['depot'] ?? '') ?: null;

        // Vœux distincts, avec leur rang (1 à 3)
        $rangs = [];
        foreach (array_values($d['voeux'] ?? []) as $i => $v) {
            $n = $par_label[stats_norm($v)] ?? null;
            if ($n !== null && !isset($rangs[$n])) $rangs[$n] = $i + 1;
        }
        foreach ($rangs as $n => $r) $cites[$n][] = [$r, $depot];
        if (isset($rangs[$g])) {
            foreach ($rangs as $n => $r) if ($n !== $g) $co[$n] = ($co[$n] ?? 0) + 1;
        }
        $actuel = (int)($d['groupe'] ?? 0);
        if (in_array($etat, STATS_EN_COURS, true) && isset($attente[$actuel])) $attente[$actuel]++;

        // Dossiers reçus : passage visible dans le tableau du lycée, une fois par dossier (première arrivée)
        $arrive = [];
        foreach ($d['passages'] ?? [] as $p) {
            $pg = (int)$p['groupe'];
            if (!isset($labels[$pg]) || !passage_visible($p)) continue;
            $a = strtotime($p['arrivee'] ?? '') ?: $depot;
            if (!array_key_exists($pg, $arrive) || ($a && (!$arrive[$pg] || $a < $arrive[$pg]))) $arrive[$pg] = $a;
        }
        foreach ($arrive as $pg => $a) $arrivees[$pg][] = $a;

        // Décisions de chaque lycée, refus et LS
        $refuse_par = [];
        $ls_chez = [];
        foreach ($d['passages'] ?? [] as $p) {
            $pg = (int)$p['groupe'];
            if (!isset($labels[$pg])) continue;  // ancien groupe (diffusion)
            $st = $p['statut'] ?? '';
            if (in_array($st, STATS_DECISIONS, true) && !empty($p['date'])) {
                $decisions[$pg]++;
                if ($st === 'accepte') $acceptes[$pg]++;
                $a = strtotime($p['arrivee'] ?? '');
                $b = strtotime($p['date']);
                if ($a && $b && $b >= $a) $delais[$pg][] = ($b - $a) / 86400;
            }
            if ($st === 'refuse' || $st === 'ls') $refuse_par[$pg] = true;
            if ($st === 'ls') $ls_chez[$pg] = true;
        }
        foreach (array_keys($refuse_par) as $pg) {
            if ($etat === 'accepte' && $actuel === $pg) continue;   // finalement accepté par ce lycée
            if ($etat === 'accepte') $issue = 'accepte';
            elseif (in_array($etat, STATS_EN_COURS, true)) $issue = 'en_cours';
            elseif (array_diff_key($ls_chez, [$pg => true])) $issue = 'ls';
            else $issue = 'refuse';
            $issues_tous[$issue]++;
            if ($pg === $g) $issues_moi[$issue]++;
        }
    }

    $nb = array_map('count', $cites);         // dossiers qui citent le lycée
    $nbr = array_map('count', $arrivees);     // dossiers reçus
    $s = ['g' => $g, 'nb_lycees' => count($nums), 'recus' => $nbr[$g] ?? 0, 'cites' => $nb[$g] ?? 0];

    // C : cumul hebdomadaire des dossiers reçus (date d'arrivée chez le lycée), de la première à la dernière arrivée ;
    // min, quartiles, médiane et max sur TOUS les lycées (le vôtre compris : la courbe « Vous » reste dans [min, max])
    $depots = [];
    foreach ($arrivees as $liste) foreach ($liste as $a) if ($a) $depots[] = $a;
    $s['semaines'] = [];
    if ($depots) {
        $debut = stats_semaine(min($depots));
        $fin = stats_semaine(max($depots));
        $par_semaine = [];          // groupe => [indice de semaine => nb]
        foreach ($arrivees as $n => $liste) foreach ($liste as $a) {
            if (!$a) continue;
            $k = (int)round((stats_semaine($a) - $debut) / (7 * 86400));
            $par_semaine[$n][$k] = ($par_semaine[$n][$k] ?? 0) + 1;
        }
        $nk = (int)round(($fin - $debut) / (7 * 86400)) + 1;
        $cumul = array_fill_keys($nums, 0);
        for ($k = 0; $k < $nk; $k++) {
            foreach ($nums as $n) $cumul[$n] += $par_semaine[$n][$k] ?? 0;
            $v = [];
            foreach ($nums as $n) $v[] = $cumul[$n];   // tous les lycées, le vôtre compris
            $s['semaines'][] = [
                'label' => stats_date_courte(strtotime("+$k week", $debut)),
                'vous' => $cumul[$g] ?? 0,
                'min' => $v ? min($v) : 0, 'q1' => stats_quantile($v, .25), 'med' => stats_quantile($v, .5),
                'q3' => stats_quantile($v, .75), 'max' => $v ? max($v) : 0,
            ];
        }
    }

    // A : candidatures reçues par lycée
    $s['tous'] = $nbr;
    $s['mediane'] = stats_quantile(array_map(fn($n) => $nbr[$n] ?? 0, $nums), .5);   // tous les lycées

    // B : rangs de vœu, le lycée affiché et l'ensemble des autres
    $s['rangs_vous'] = [1 => 0, 2 => 0, 3 => 0];
    $s['rangs_autres'] = [1 => 0, 2 => 0, 3 => 0];
    foreach ($cites as $n => $liste) foreach ($liste as $c) {
        if ($c[0] < 1 || $c[0] > 3) continue;
        if ($n === $g) $s['rangs_vous'][$c[0]]++; else $s['rangs_autres'][$c[0]]++;
    }

    // F : lycées demandés dans les mêmes dossiers (8 premiers)
    uksort($co, fn($a, $b) => ($co[$b] <=> $co[$a]) ?: strcmp($labels[$a], $labels[$b]));
    $s['voisins'] = [];
    foreach (array_slice($co, 0, 8, true) as $n => $c) $s['voisins'][] = [$labels[$n], $c];

    // D : cinq indicateurs, tous lycées (null = moins de STATS_SEUIL dossiers)
    $ind = [
        ['Candidatures reçues', '', []],
        ['Part en vœu 1 (citations)', ' %', []],
        ['Délai médian de décision', ' j', []],
        ['Taux d’acceptation', ' %', []],
        ['Dossiers en attente', '', []],
    ];
    foreach ($nums as $n) {
        $r1 = count(array_filter($cites[$n], fn($c) => $c[0] === 1));
        $ind[0][2][$n] = $nbr[$n];
        $ind[1][2][$n] = $nb[$n] >= STATS_SEUIL ? 100 * $r1 / $nb[$n] : null;
        $ind[2][2][$n] = count($delais[$n]) >= STATS_SEUIL ? stats_quantile($delais[$n], .5) : null;
        $ind[3][2][$n] = $decisions[$n] >= STATS_SEUIL ? 100 * $acceptes[$n] / $decisions[$n] : null;
        $ind[4][2][$n] = $attente[$n];
    }
    $s['indicateurs'] = $ind;

    // E : devenir des candidats refusés
    $s['issues_vous'] = $issues_moi;
    $s['issues_tous'] = $issues_tous;
    return $s;
}

// ------------------------------------------------------------------------------------------
// Dessin
// ------------------------------------------------------------------------------------------
function stats_svg($h, $resume, $contenu) {
    return '<svg viewBox="0 0 ' . STATS_LARGEUR . " $h\" role=\"img\" aria-label=\"" . stats_h($resume) . '">' . $contenu . '</svg>';
}

function stats_trop_peu($quoi) {
    return '<p class="doux st-vide">Pas encore assez de dossiers pour ' . $quoi . ' (il en faut au moins ' . STATS_SEUIL . ').</p>';
}

function stats_legende(array $items) {
    $t = '<ul class="st-legende">';
    foreach ($items as [$classe, $texte]) $t .= '<li><span class="' . $classe . '"></span>' . stats_h($texte) . '</li>';
    return $t . '</ul>';
}

// Bulle de survol : $lignes = [[classe de pastille ('' = titre), texte]] -> [attribut data-bulle, <title> de secours]
function stats_bulle(array $lignes) {
    $data = []; $texte = [];
    foreach ($lignes as [$cle, $t]) { $data[] = $cle . '|' . $t; $texte[] = $t; }
    return [' data-bulle="' . stats_h(implode("\n", $data)) . '"', '<title>' . stats_h(implode("\n", $texte)) . '</title>'];
}

function stats_points(array $xs, array $ys) {
    $t = [];
    foreach ($xs as $i => $x) $t[] = round($x, 1) . ',' . round($ys[$i], 1);
    return implode(' ', $t);
}

function stats_graphe_c($s) {
    $sem = $s['semaines'];
    $n = count($sem);
    if (!$n) return '<p class="doux st-vide">Aucune candidature arrivée pour l’instant.</p>';
    [$W, $H, $L, $R, $T, $B] = [STATS_LARGEUR, 260, 40, 14, 12, 26];
    $pw = $W - $L - $R; $ph = $H - $T - $B;
    [$ymax, $pas] = stats_axe(max(max(array_column($sem, 'max')), max(array_column($sem, 'vous'))));
    $x = fn($i) => $n === 1 ? $L + $pw / 2 : $L + $i * $pw / ($n - 1);
    $y = fn($v) => $T + $ph - $v / $ymax * $ph;
    $c = '';
    for ($v = 0; $v <= $ymax; $v += $pas) {
        $c .= '<line class="st-grille" x1="' . $L . '" x2="' . ($W - $R) . '" y1="' . round($y($v), 1) . '" y2="' . round($y($v), 1) . '"/>'
            . '<text x="' . ($L - 6) . '" y="' . round($y($v) + 4, 1) . '" text-anchor="end">' . $v . '</text>';
    }
    $xs = array_map($x, range(0, $n - 1));
    $serie = fn($k) => array_map(fn($p) => $y($p[$k]), $sem);
    $c .= '<polygon class="st-bande" points="' . stats_points($xs, $serie('q3')) . ' '
        . stats_points(array_reverse($xs), array_reverse($serie('q1'))) . '"/>';
    foreach (['max' => 'st-l-max', 'med' => 'st-l-med', 'min' => 'st-l-min', 'vous' => 'st-l-vous'] as $k => $classe) {
        $c .= '<polyline class="' . $classe . '" points="' . stats_points($xs, $serie($k)) . '"/>';
    }
    $c .= '<circle class="st-point-vous" r="4" cx="' . round($xs[$n - 1], 1) . '" cy="' . round($y($sem[$n - 1]['vous']), 1) . '"/>';
    $pas_x = max(1, (int)ceil($n / 9));
    foreach ($sem as $i => $p) {
        if ($i % $pas_x === 0) $c .= '<text x="' . round($xs[$i], 1) . '" y="' . ($H - 6) . '" text-anchor="middle">' . stats_h($p['label']) . '</text>';
        $demi = $n === 1 ? $pw / 2 : $pw / ($n - 1) / 2;
        [$attr, $titre] = stats_bulle([['', "Semaine du {$p['label']}"], ['st-trait vous', "Vous : {$p['vous']}"],
            ['st-trait max', 'Maximum : ' . stats_nb($p['max'])], ['st-trait med', 'Médiane des lycées : ' . stats_nb($p['med'])],
            ['st-trait min', 'Minimum : ' . stats_nb($p['min'])],
            ['st-carre bande', 'Moitié centrale des lycées : de ' . stats_nb($p['q1']) . ' à ' . stats_nb($p['q3'])]]);
        $c .= '<rect class="st-survol"' . $attr . ' x="' . round(max($L, $xs[$i] - $demi), 1) . '" y="' . $T . '" width="'
            . round(min($W - $R, $xs[$i] + $demi) - max($L, $xs[$i] - $demi), 1) . '" height="' . $ph . '">' . $titre . '</rect>';
    }
    $der = $sem[$n - 1];
    $resume = "Candidatures reçues en cumul, semaine par semaine : vous {$der['vous']}, médiane des lycées "
            . stats_nb($der['med']) . ', minimum ' . stats_nb($der['min']) . ', maximum ' . stats_nb($der['max']) . '.';
    return stats_legende([['st-trait vous', 'Vous'], ['st-trait med', 'Médiane des lycées'], ['st-trait max', 'Maximum'],
                          ['st-trait min', 'Minimum'], ['st-carre bande', 'Moitié centrale des lycées (25 %–75 %)']])
         . stats_svg($H, $resume, $c);
}

function stats_rang($r) { return $r === 1 ? '1er' : $r . 'e'; }

function stats_graphe_a($s) {
    $g = $s['g'];
    $vals = $s['tous'];
    uksort($vals, fn($a, $b) => ($vals[$b] <=> $vals[$a]) ?: (($b === $g) <=> ($a === $g)));
    $n = count($vals);
    [$W, $H, $L, $R, $T, $B] = [STATS_LARGEUR, 180, 40, 14, 12, 8];
    $pw = $W - $L - $R; $ph = $H - $T - $B;
    [$ymax, $pas] = stats_axe(max($vals));
    $y = fn($v) => $T + $ph - $v / $ymax * $ph;
    $c = '';
    for ($v = 0; $v <= $ymax; $v += $pas) {
        $c .= '<line class="st-grille" x1="' . $L . '" x2="' . ($W - $R) . '" y1="' . round($y($v), 1) . '" y2="' . round($y($v), 1) . '"/>'
            . '<text x="' . ($L - 6) . '" y="' . round($y($v) + 4, 1) . '" text-anchor="end">' . $v . '</text>';
    }
    $bw = $pw / $n;
    $i = 0;
    $rang = 1 + count(array_filter($s['tous'], fn($v, $k) => $k !== $g && $v > $s['recus'], ARRAY_FILTER_USE_BOTH));
    foreach ($vals as $k => $v) {
        $moi = $k === $g;
        [$attr, $titre] = stats_bulle([['', ($moi ? 'Vous' : 'Un autre lycée') . ' (' . stats_rang($i + 1) . ')'],
            [$moi ? 'st-carre vous' : 'st-carre autre', $v . ' candidature' . ($v > 1 ? 's' : '')]]);
        $hb = max(0.5, $ph - ($y($v) - $T));
        $c .= '<rect class="' . ($moi ? 'st-f-vous' : 'st-f-autre') . '"' . $attr . ' rx="2" x="' . round($L + $i * $bw + $bw * .12, 1) . '" y="'
            . round($T + $ph - $hb, 1) . '" width="' . round($bw * .76, 1) . '" height="' . round($hb, 1) . '">' . $titre . '</rect>';
        $i++;
    }
    $ym = round($y($s['mediane']), 1);
    $c .= '<line class="st-l-med" x1="' . $L . '" x2="' . ($W - $R) . '" y1="' . $ym . '" y2="' . $ym . '"/>'
        . '<text x="' . ($W - $R) . '" y="' . ($ym - 5) . '" text-anchor="end">médiane des lycées : ' . stats_nb($s['mediane']) . '</text>';
    $phrase = 'Vous : ' . $s['recus'] . ' candidature' . ($s['recus'] > 1 ? 's' : '') . ', ' . stats_rang($rang)
            . ' rang sur ' . $n . ' lycées (médiane des lycées : ' . stats_nb($s['mediane']) . ').';
    return stats_svg($H, $phrase, $c) . '<p class="st-resume">' . stats_h($phrase) . ' Survolez une barre pour lire sa valeur.</p>';
}

// Barres empilées à 100 % (B et E) : $lignes = [[nom, [clé => nb]]], $cles = [clé => [classe, libellé]]
function stats_empile($lignes, $cles, $resume) {
    [$W, $L, $R] = [STATS_LARGEUR, 150, 14];
    $pw = $W - $L - $R;
    $H = count($lignes) * 34 + 24;
    $c = '';
    foreach ([0, 25, 50, 75, 100] as $p) {
        $x = round($L + $p / 100 * $pw, 1);
        $c .= '<line class="st-grille" x1="' . $x . '" x2="' . $x . '" y1="4" y2="' . ($H - 20) . '"/>'
            . '<text x="' . $x . '" y="' . ($H - 6) . '" text-anchor="middle">' . $p . ' %</text>';
    }
    foreach ($lignes as $j => [$nom, $vals]) {
        $tot = array_sum($vals);
        $yb = 8 + $j * 34;
        $c .= '<text class="st-nom" x="' . ($L - 10) . '" y="' . ($yb + 15) . '" text-anchor="end">' . stats_h($nom) . '</text>';
        $x = $L;
        foreach ($cles as $k => [$classe, $libelle]) {
            $v = $vals[$k] ?? 0;
            if (!$tot || !$v) continue;
            $w = $v / $tot * $pw;
            [$attr, $titre] = stats_bulle([['', $nom], [str_replace('st-f-', 'st-carre ', $classe), "$libelle : " . round(100 * $v / $tot) . " % ($v)"]]);
            $c .= '<rect class="' . $classe . '"' . $attr . ' x="' . round($x, 1) . '" y="' . $yb . '" width="' . round(max(0.5, $w - 2), 1)
                . '" height="22">' . $titre . '</rect>';
            $x += $w;
        }
    }
    return stats_svg($H, $resume, $c);
}

function stats_pourcents($vals, $cles) {
    $tot = array_sum($vals);
    $t = [];
    foreach ($cles as $k => [, $libelle]) $t[] = mb_strtolower($libelle, 'UTF-8') . ' : ' . ($tot ? round(100 * ($vals[$k] ?? 0) / $tot) : 0) . ' %';
    return implode(', ', $t);
}

function stats_graphe_b($s) {
    if (array_sum($s['rangs_vous']) < STATS_SEUIL) return stats_trop_peu('cette répartition');
    $cles = [1 => ['st-f-vous', 'Vœu 1'], 2 => ['st-f-orange', 'Vœu 2'], 3 => ['st-f-aqua', 'Vœu 3']];
    $resume = 'Vous : ' . stats_pourcents($s['rangs_vous'], $cles) . '. Les autres lycées : ' . stats_pourcents($s['rangs_autres'], $cles) . '.';
    return stats_legende([['st-carre vous', 'Vœu 1'], ['st-carre orange', 'Vœu 2'], ['st-carre aqua', 'Vœu 3']])
         . stats_empile([['Vous', $s['rangs_vous']], ['Les autres lycées', $s['rangs_autres']]], $cles, $resume)
         . '<p class="st-resume">' . stats_h($resume) . '</p>';
}

function stats_graphe_f($s) {
    if ($s['cites'] < STATS_SEUIL) return stats_trop_peu('ce graphique');
    if (!$s['voisins']) return '<p class="doux st-vide">Vos candidats ne demandent aucun autre lycée.</p>';
    [$W, $L, $R] = [STATS_LARGEUR, 300, 40];
    $pw = $W - $L - $R;
    $H = count($s['voisins']) * 26 + 6;
    $max = max(array_column($s['voisins'], 1));
    $c = '';
    foreach ($s['voisins'] as $j => [$label, $nb]) {
        $yb = 4 + $j * 26;
        $w = max(1, $nb / $max * $pw);
        $c .= '<text class="st-nom" x="' . ($L - 10) . '" y="' . ($yb + 13) . '" text-anchor="end">' . stats_h(mb_strimwidth($label, 0, 44, '…', 'UTF-8')) . '</text>'
            . (function () use ($label, $nb, $L, $yb, $w) {
                [$attr, $titre] = stats_bulle([['', $label], ['st-carre vous', "$nb dossier" . ($nb > 1 ? 's' : '') . ' en commun avec le vôtre']]);
                return '<rect class="st-f-vous"' . $attr . ' rx="3" x="' . $L . '" y="' . $yb . '" width="' . round($w, 1) . '" height="17">' . $titre . '</rect>';
            })()
            . '<text class="st-valeur" x="' . round($L + $w + 6, 1) . '" y="' . ($yb + 13) . '">' . $nb . '</text>';
    }
    $resume = 'Lycées les plus souvent demandés dans les mêmes dossiers que le vôtre : '
            . implode(', ', array_map(fn($v) => "{$v[0]} ({$v[1]})", $s['voisins'])) . '.';
    return stats_svg($H, $resume, $c);
}

function stats_graphe_d($s) {
    $g = $s['g'];
    [$W, $L, $R] = [STATS_LARGEUR, 190, 70];
    $pw = $W - $L - $R;
    $H = count($s['indicateurs']) * 46;
    $c = '';
    $resume = [];
    foreach ($s['indicateurs'] as $j => [$nom, $unite, $vals]) {
        $yb = 20 + $j * 46;
        $presents = array_filter($vals, fn($v) => $v !== null);
        $lo = $presents ? min($presents) : 0;
        $hi = $presents ? max($presents) : 1;
        $x = fn($v) => $hi > $lo ? $L + ($v - $lo) / ($hi - $lo) * $pw : $L + $pw / 2;
        $moi = $vals[$g] ?? null;
        $c .= '<text class="st-nom" x="0" y="' . ($yb + 4) . '">' . stats_h($nom) . '</text>'
            . '<line class="st-grille" x1="' . $L . '" x2="' . ($L + $pw) . '" y1="' . $yb . '" y2="' . $yb . '"/>'
            . '<text x="' . $L . '" y="' . ($yb + 18) . '" text-anchor="start">' . stats_val($lo, $unite) . '</text>'
            . '<text x="' . ($L + $pw) . '" y="' . ($yb + 18) . '" text-anchor="end">' . stats_val($hi, $unite) . '</text>';
        foreach ($presents as $k => $v) {
            if ($k === $g) continue;
            [$attr, $titre] = stats_bulle([['', $nom], ['st-rond autre', 'Un autre lycée : ' . stats_val($v, $unite)]]);
            $c .= '<circle class="st-point-autre"' . $attr . ' r="4" cx="' . round($x($v), 1) . '" cy="' . $yb . '">' . $titre . '</circle>';
        }
        if ($moi !== null) {
            [$attr, $titre] = stats_bulle([['', $nom], ['st-rond vous', 'Vous : ' . stats_val($moi, $unite)]]);
            $c .= '<circle class="st-point-vous"' . $attr . ' r="6.5" cx="' . round($x($moi), 1) . '" cy="' . $yb . '">' . $titre . '</circle>';
        }
        [$attr, $titre] = $moi === null ? stats_bulle([['', $nom], ['', 'Moins de ' . STATS_SEUIL . ' dossiers : non calculé']]) : ['', ''];
        $c .= '<text class="st-valeur"' . $attr . ' x="' . $W . '" y="' . ($yb + 4) . '" text-anchor="end">'
            . ($moi === null ? '—' . $titre : stats_val($moi, $unite)) . '</text>';
        $resume[] = $nom . ' : ' . ($moi === null ? 'non calculé' : stats_val($moi, $unite)) . ' (autres lycées de '
                  . stats_val($lo, $unite) . ' à ' . stats_val($hi, $unite) . ')';
    }
    return stats_legende([['st-rond vous', 'Vous'], ['st-rond autre', 'Un autre lycée']])
         . stats_svg($H, implode(' ; ', $resume) . '.', $c)
         . '<p class="st-resume">« — » : moins de ' . STATS_SEUIL . ' dossiers. Délai : de l’arrivée du dossier chez le lycée à sa décision.</p>';
}

function stats_graphe_e($s) {
    $nv = array_sum($s['issues_vous']);
    if ($nv < STATS_SEUIL) return stats_trop_peu('ce graphique');
    $cles = ['accepte' => ['st-f-aqua', STATS_ISSUES['accepte']], 'ls' => ['st-f-jaune', STATS_ISSUES['ls']],
             'refuse' => ['st-f-orange', STATS_ISSUES['refuse']], 'en_cours' => ['st-f-autre', STATS_ISSUES['en_cours']]];
    $resume = "Vos $nv refus : " . stats_pourcents($s['issues_vous'], $cles) . '. Tous les lycées : '
            . stats_pourcents($s['issues_tous'], $cles) . '.';
    return stats_legende([['st-carre aqua', STATS_ISSUES['accepte']], ['st-carre jaune', STATS_ISSUES['ls']],
                          ['st-carre orange', STATS_ISSUES['refuse']], ['st-carre autre', STATS_ISSUES['en_cours']]])
         . stats_empile([["Vos refusés ($nv)", $s['issues_vous']], ['Tous les lycées (' . array_sum($s['issues_tous']) . ')', $s['issues_tous']]], $cles, $resume)
         . '<p class="st-resume">' . stats_h($resume) . ' Refus avec ou sans liste supplémentaire.</p>';
}

// Contenu complet du panneau, dans l'ordre choisi : C, A, B, F, D, E
function stats_html($registre, $g) {
    $s = stats_calculer($registre, $g);
    $blocs = [
        ['Arrivée des candidatures', 'Dossiers arrivés chez vous (ceux de « Dossiers de votre lycée »), en cumul, selon leur date d’arrivée.', stats_graphe_c($s)],
        ['Candidatures reçues par lycée', 'Une barre par lycée : dossiers arrivés chez lui, du plus grand nombre au plus petit ; la vôtre en bleu.', stats_graphe_a($s)],
        ['À quel rang de vœu vous demande-t-on ?', 'Dossiers qui vous citent en vœu, arrivés chez vous ou pas encore. Un vœu 1 est un premier choix : c’est le meilleur signe d’attractivité.', stats_graphe_b($s)],
        ['Lycées demandés avec le vôtre', 'Lycées qui figurent le plus souvent dans les mêmes dossiers que le vôtre (vœux seulement, aucune décision).', stats_graphe_f($s)],
        ['Votre position sur cinq indicateurs', 'Un point par lycée ; le gros point bleu est le vôtre, sa valeur à droite.', stats_graphe_d($s)],
        ['Devenir des candidats que vous avez refusés', 'Ce que sont devenus, à ce jour, les dossiers après votre refus.', stats_graphe_e($s)],
    ];
    $t = '';
    foreach ($blocs as [$titre, $aide, $graphe]) {
        $t .= '<div class="st-graphe"><h3>' . stats_h($titre) . '</h3><p class="doux st-aide">' . stats_h($aide) . '</p>' . $graphe . '</div>';
    }
    return $t;
}

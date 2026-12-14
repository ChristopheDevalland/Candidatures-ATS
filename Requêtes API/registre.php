<?php
// ============================================================
// Registre des dossiers : dossiers.json (à côté du journal, hors du site).
// Inclus par webhook.php, qui le met à jour à chaque passage complet ; lu par le
// tableau de bord des lycées (tableau.php) et par pieces.php (contrôle d'accès).
//
// Pour chaque dossier déposé (en construction ou plus loin) : candidat, informations du récapitulatif
// ('champs_recap'), vœux, état actuel, et son PARCOURS : chaque groupe d'instructeurs
// qui l'a eu, avec le rang du vœu, la date d'arrivée et la décision de ce groupe.
// Le parcours se reconstitue avec l'API : réaffectations (« assignments ») et
// décisions (« traitements ») ; une décision appartient au groupe qui avait le
// dossier à ce moment-là.
//
// Seule la mise en LS n'est pas gardée par la plateforme (le label « Liste
// supplémentaire » est remplacé au transfert) : le registre la note dès qu'il voit
// le label sur un dossier refusé (marques 'ls', conservées d'un passage à l'autre).
//
// Mise à jour : seulement les dossiers modifiés depuis le passage précédent, et une
// relecture complète par jour (qui retire aussi les dossiers supprimés).
// Dossiers supprimés ou mis à la corbeille sur la plateforme : l'API ne les liste plus. À chaque
// passage, les listes deletedDossiers et pendingDeletedDossiers (depuis le passage précédent) les
// retirent aussitôt du registre. Leurs échanges, concertation et marques « lu » sont effacés à la
// relecture complète, sauf s'ils sont encore à la corbeille (restauration possible).
//
// Purge (cadre juridique de la démarche : copies de travail effacées douze mois après la fin de
// l'examen) : un dossier terminé (accepté, refusé, classé sans suite) et non modifié sur la
// plateforme depuis PURGE_REGISTRE_JOURS est retiré du registre, avec ses échanges, sa
// concertation et ses marques « lu ». Seul son numéro est gardé ('purges' : {n°: date}) pour
// qu'il ne soit pas relu ; s'il est modifié plus tard (repassé en instruction…), il revient.
// ============================================================

function fichier_registre() {
    global $config;
    return dirname($config['journal']) . '/dossiers.json';
}

function lire_registre() {
    $vide = ['maj' => '', 'complet' => '', 'groupes' => [], 'dossiers' => [], 'ls' => [], 'purges' => []];
    $f = fichier_registre();
    $data = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
    return is_array($data) ? $data + $vide : $vide;
}

// Écriture dans un fichier temporaire puis renommage : un lecteur (tableau de bord)
// ne voit jamais un fichier à moitié écrit.
function ecrire_registre($data) {
    $f = fichier_registre();
    $tmp = $f . '.tmp';
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false || file_put_contents($tmp, $json, LOCK_EX) === false || !rename($tmp, $f)) {
        throw new Exception("écriture impossible de " . basename($f));
    }
}

const CHAMPS_REGISTRE = 'id number state dateDepot dateDerniereModification
    groupeInstructeur { number label }
    assignments { ... on DossierAssignment { assignedAt groupeInstructeurNumber groupeInstructeurLabel } }
    traitements { state dateTraitement emailAgentTraitant }
    usager { email }
    demandeur { ... on PersonnePhysique { nom prenom } }
    champs { label stringValue }
    annotations { label stringValue }
    labels { name }';

// Dossiers de la démarche, tous ou seulement ceux modifiés depuis $depuis (ISO 8601)
function dossiers_registre($depuis = null) {
    global $config;
    $q = 'query($number: Int!, $after: String, $depuis: ISO8601DateTime) {
      demarche(number: $number) {
        dossiers(first: 100, after: $after, updatedSince: $depuis) {
          pageInfo { hasNextPage endCursor }
          nodes { ' . CHAMPS_REGISTRE . ' }
        }
      }
    }';
    $liste = [];
    $after = null;
    do {
        $page = api($q, ['number' => (int)$config['demarche_number'], 'after' => $after, 'depuis' => $depuis])['demarche']['dossiers'];
        $liste = array_merge($liste, $page['nodes']);
        $after = $page['pageInfo']['endCursor'];
    } while ($page['pageInfo']['hasNextPage']);
    return $liste;
}

// Numéros des dossiers supprimés ('deletedDossiers') ou à la corbeille ('pendingDeletedDossiers'),
// tous ou seulement depuis $depuis (ISO 8601)
function numeros_supprimes($liste, $depuis = null) {
    global $config;
    $q = 'query($number: Int!, $after: String, $depuis: ISO8601DateTime) {
      demarche(number: $number) {
        ' . $liste . '(first: 100, after: $after, deletedSince: $depuis) {
          pageInfo { hasNextPage endCursor }
          nodes { number }
        }
      }
    }';
    $nums = [];
    $after = null;
    do {
        $page = api($q, ['number' => (int)$config['demarche_number'], 'after' => $after, 'depuis' => $depuis])['demarche'][$liste];
        foreach ($page['nodes'] as $n) $nums[(int)$n['number']] = true;
        $after = $page['pageInfo']['endCursor'];
    } while ($page['pageInfo']['hasNextPage']);
    return $nums;
}

// Efface les traces des dossiers $garder(n°) === false dans les fichiers du tableau de bord
// (clés « n°|groupe » de echanges.json, concertations.json, lus.json). Renvoie les n° effacés.
function nettoyer_donnees_dossiers(callable $garder) {
    $effaces = [];
    $hors = function ($cle) use ($garder, &$effaces) {
        $n = (int)explode('|', (string)$cle)[0];
        if ($garder($n)) return false;
        $effaces[$n] = true;
        return true;
    };
    foreach (['echanges.json', 'concertations.json'] as $f) {
        if (is_file(fichier_donnees($f))) json_modifier($f, function (&$x) use ($hors) {
            foreach (array_keys($x) as $cle) if ($hors($cle)) unset($x[$cle]);
        });
    }
    if (is_file(fichier_donnees('lus.json'))) json_modifier('lus.json', function (&$x) use ($hors) {
        foreach ($x as $email => $cles) {
            foreach (array_keys($cles) as $cle) if ($hors($cle)) unset($x[$email][$cle]);
            if (!$x[$email]) unset($x[$email]);
        }
    });
    ksort($effaces);
    return array_keys($effaces);
}

// Parcours d'un dossier : liste des passages dans les groupes, dans l'ordre.
// Statut d'un passage : en_construction, en_instruction, accepte, refuse, ls, sans_suite.
function parcours_dossier($d, $voeux, $marques_ls) {
    $decisions = ['accepte', 'refuse', 'sans_suite'];

    // Périodes : une par réaffectation (la première est l'affectation au dépôt)
    $periodes = [];
    foreach ($d['assignments'] ?? [] as $a) {
        if (empty($a['assignedAt'])) continue;
        $periodes[] = ['debut' => strtotime($a['assignedAt']), 'arrivee' => $a['assignedAt'],
                       'groupe' => (int)$a['groupeInstructeurNumber'], 'libelle' => $a['groupeInstructeurLabel'],
                       'traitements' => []];
    }
    usort($periodes, fn($x, $y) => $x['debut'] <=> $y['debut']);
    if (!$periodes) {   // dossier sans historique d'affectation : un seul groupe
        $periodes[] = ['debut' => 0, 'arrivee' => null, 'groupe' => (int)$d['groupeInstructeur']['number'],
                       'libelle' => $d['groupeInstructeur']['label'], 'traitements' => []];
    }

    // Chaque décision va au groupe qui avait le dossier à ce moment-là
    // (à égalité de date, au nouveau groupe : le script repasse le dossier en
    // instruction et le réaffecte dans la même seconde)
    foreach ($d['traitements'] ?? [] as $t) {
        $quand = strtotime($t['dateTraitement'] ?? '');
        $k = 0;
        foreach ($periodes as $i => $p) if ($p['debut'] <= $quand) $k = $i;
        $periodes[$k]['traitements'][] = $t;
    }

    $passages = [];
    $dernier = count($periodes) - 1;
    foreach ($periodes as $i => $p) {
        $statut = null;
        $date = null;
        $par = null;
        $instruit = false;
        foreach ($p['traitements'] as $t) {
            if ($t['state'] === 'en_instruction') $instruit = true;
            if (in_array($t['state'], $decisions, true)) {
                $statut = $t['state']; $date = $t['dateTraitement']; $par = $t['emailAgentTraitant'] ?? null; $instruit = true;
            }
        }
        if ($i === $dernier) {
            // Groupe actuel : l'état actuel du dossier fait foi (une décision a pu être annulée)
            if (in_array($d['state'], $decisions, true)) {
                $statut = $d['state'];
            } else {
                $statut = $d['state'];
                $date = null;
                $par = null;
                if ($d['state'] === 'en_instruction') $instruit = true;
            }
        } elseif ($statut === null) {
            // Groupe quitté sans décision (réaffectation à la main sur la plateforme) : le dossier
            // n'est plus « en instruction » ici. Hors des vœux, il n'est pas montré au lycée (passage_visible).
            $statut = 'reaffecte';
        }
        if ($statut === 'refuse' && in_array($p['groupe'] . '|' . $date, $marques_ls, true)) $statut = 'ls';

        $rang = null;
        foreach ($voeux as $r => $v) {
            if ($v !== '' && norm($v) === norm($p['libelle'])) { $rang = $r + 1; break; }
        }
        $passages[] = ['groupe' => $p['groupe'], 'libelle' => $p['libelle'], 'rang' => $rang,
                       'arrivee' => $p['arrivee'], 'instruit' => $instruit, 'statut' => $statut, 'date' => $date, 'par' => $par,
                       'actuel' => $i === $dernier];
    }
    return $passages;
}

// Met le registre à jour. Appelé au début de chaque passage complet, AVANT les
// transferts : il voit ainsi le label « LS » des dossiers refusés avant son remplacement.
// Version du contenu : l'augmenter force une relecture complète au passage suivant
// Libellé de champ réduit à ses lettres et chiffres, sans accents ni casse : « Diplôme obtenu ou
// préparé : BTS + spécialité , BUT2+ spécialité… » se retrouve même si la ponctuation ou les espaces
// diffèrent entre config.php et la plateforme.
function cle_libelle($t) {
    $t = (string)$t;
    if (class_exists('Normalizer')) $t = preg_replace('/\p{Mn}/u', '', Normalizer::normalize($t, Normalizer::FORM_D));
    return preg_replace('/[^a-z0-9œæ]+/u', '', mb_strtolower($t, 'UTF-8'));
}

// Valeur du champ $libelle dans $valeurs (rangées par norm(libellé)) : libellé exact, sinon même cle_libelle().
function valeur_champ($valeurs, $libelle) {
    $k = mb_strtolower(preg_replace('/\s+/u', ' ', trim((string)$libelle)), 'UTF-8');
    if (isset($valeurs[$k])) return $valeurs[$k];
    $c = cle_libelle($libelle);
    foreach ($valeurs as $l => $x) if (cle_libelle($l) === $c) return $x;
    return '';
}

const VERSION_REGISTRE = 6;
const PURGE_REGISTRE_JOURS = 365;   // douze mois (dossier de mars : rentrée de septembre et au-delà)
const ETATS_TERMINES = ['accepte', 'refuse', 'sans_suite'];   // 2 : dossiers en construction, date de dépôt, passage actuel ; 3 : annotations ; 4 : titres de champs_recap renommés ; 5 : statut « reaffecte » ; 6 : libellés des champs BTS/BUT et établissement modifiés sur la plateforme (14/12/2026)

// $forcer_complet : relecture complète demandée à la main (onglet Admin, webhook.php?…&relecture=1)
function maj_registre($forcer_complet = false) {
    global $config;
    $data = lire_registre();
    // Relecture complète une fois par jour, et après un changement de version du registre
    $complet = $forcer_complet || $data['complet'] !== date('Y-m-d') || $data['maj'] === ''
            || ($data['version'] ?? 1) < VERSION_REGISTRE;
    // Marge de 10 minutes : un dossier modifié pendant le passage précédent est relu
    $depuis = $complet ? null : date('c', strtotime($data['maj']) - 600);
    $debut  = date('c');
    $liste  = dossiers_registre($depuis);

    $label_ls = norm($config['label_ls'] ?? '');
    $diffuses = [];
    foreach (array_keys(lire_diffusions()['dossiers']) as $cle) {
        [$n, $date_refus] = explode('|', $cle, 2) + [1 => ''];
        $diffuses[(int)$n] = $date_refus;
    }

    $vus = [];
    foreach ($liste as $d) {
        $num = (int)$d['number'];
        $vus[$num] = true;
        // Dossier purgé : ignoré, sauf s'il a été modifié sur la plateforme depuis la purge
        if (isset($data['purges'][$num])) {
            if (strtotime($d['dateDerniereModification']) <= strtotime($data['purges'][$num])) continue;
            unset($data['purges'][$num]);
        }
        $valeurs = [];
        foreach ($d['champs'] as $c) $valeurs[norm($c['label'])] = trim((string)$c['stringValue']);
        $voeux = array_map(fn($l) => $valeurs[norm($l)] ?? '', $config['champs_voeux']);

        // Marque LS : dossier refusé portant le label « LS » -> refus du groupe actuel
        $marques = $data['ls'][$num] ?? [];
        if ($d['state'] === 'refuse' && $label_ls !== ''
            && in_array($label_ls, array_map(fn($l) => norm($l['name']), $d['labels']), true)) {
            $date_refus = null;
            foreach ($d['traitements'] as $t) if ($t['state'] === 'refuse') $date_refus = $t['dateTraitement'];
            $marque = $d['groupeInstructeur']['number'] . '|' . $date_refus;
            if (!in_array($marque, $marques, true)) $marques[] = $marque;
        }
        if ($marques) $data['ls'][$num] = $marques;

        // Lien du tableau de bord en annotation privée (webhook.php seulement)
        if (function_exists('annoter_tableau')) annoter_tableau($d);

        $passages = parcours_dossier($d, $voeux, $marques);
        // Réaffectation maladroite à la main : dossier en cours dans un groupe qui n'est aucun de ses vœux
        $actuel = end($passages);
        if ($actuel && $actuel['rang'] === null && in_array($d['state'], ['en_construction', 'en_instruction'], true)
            && function_exists('journal')) {
            journal("Dossier n°$num à vérifier : il est dans le groupe « {$actuel['libelle']} », qui n'est aucun de ses vœux "
                  . "(réaffectation à la main ?). Le remettre sur la plateforme dans le groupe du bon vœu.");
        }
        $infos = [];
        foreach ($config['champs_recap'] ?? [] as $titre => $libelle) $infos[$titre] = valeur_champ($valeurs, $libelle);
        // Annotations privées affichées dans le tableau de bord : une par vœu, et celle de la diffusion
        $annots = [];
        foreach ($d['annotations'] ?? [] as $a) $annots[norm($a['label'])] = trim((string)$a['stringValue']);
        $annot_voeux = array_map(fn($l) => $annots[norm($l)] ?? '', $config['annotations_voeux'] ?? []);

        $data['dossiers'][$num] = [
            'numero'   => $num,
            'prenom'   => trim($d['demandeur']['prenom'] ?? ''),
            'nom'      => trim($d['demandeur']['nom'] ?? ''),
            'email'    => $d['usager']['email'] ?? '',
            'infos'    => $infos,
            'voeux'    => $voeux,
            'etat'     => $d['state'],
            'groupe'   => (int)$d['groupeInstructeur']['number'],
            'passages' => $passages,
            'diffusion'=> $diffuses[$num] ?? null,
            'annot_voeux'     => $annot_voeux,
            'annot_diffusion' => $annots[norm($config['annotation_diffusion'] ?? '')] ?? '',
            'depot'    => $d['dateDepot'] ?? null,
            'modifie'  => $d['dateDerniereModification'],
        ];
    }

    // Supprimés ou mis à la corbeille depuis le passage précédent : retirés tout de suite
    if (!$complet) {
        try {
            $partis = numeros_supprimes('deletedDossiers', $depuis) + numeros_supprimes('pendingDeletedDossiers', $depuis);
        } catch (Throwable $e) {   // ne bloque pas le passage : la relecture complète du jour les retirera
            $partis = [];
            if (function_exists('journal')) journal('Liste des dossiers supprimés à vérifier (registre) : ' . $e->getMessage());
        }
        $retires = array_keys(array_intersect_key($partis, $data['dossiers']));
        foreach ($retires as $num) unset($data['dossiers'][$num], $data['ls'][$num]);
        if ($retires && function_exists('journal')) {
            sort($retires);
            journal('Registre : dossier(s) supprimé(s) ou mis à la corbeille sur la plateforme retiré(s) (n° '
                  . implode(', ', $retires) . ')');
        }
    }

    // Relecture complète : les dossiers absents ont été supprimés de la plateforme (ou mis à la corbeille)
    if ($complet) {
        $absents = array_values(array_filter(array_keys($data['dossiers']), fn($num) => !isset($vus[$num])));
        if ($absents && function_exists('journal')) {
            journal('Registre : dossier(s) absent(s) de la plateforme retiré(s) (n° ' . implode(', ', $absents) . ')');
        }
        foreach (array_keys($data['dossiers']) as $num) if (!isset($vus[$num])) unset($data['dossiers'][$num]);
        foreach (array_keys($data['ls']) as $num) if (!isset($vus[$num])) unset($data['ls'][$num]);
        foreach (array_keys($data['purges']) as $num) if (!isset($vus[$num])) unset($data['purges'][$num]);
        purger_registre($data);
        // Traces orphelines (dossier ni sur la plateforme ni à la corbeille) : effacées
        try {
            $corbeille = numeros_supprimes('pendingDeletedDossiers');
            $effaces = nettoyer_donnees_dossiers(fn($n) => isset($vus[$n]) || isset($corbeille[$n]));
        } catch (Throwable $e) {   // corbeille inconnue : on n'efface rien
            $effaces = [];
            if (function_exists('journal')) journal('Dossiers à la corbeille à vérifier (registre) : ' . $e->getMessage());
        }
        if ($effaces && function_exists('journal')) {
            journal('Échanges et concertations de dossier(s) supprimé(s) effacés (n° ' . implode(', ', $effaces) . ')');
        }
        $data['complet'] = date('Y-m-d');
    }
    // Les diffusions peuvent changer sans que le dossier soit modifié
    foreach ($data['dossiers'] as $num => $x) $data['dossiers'][$num]['diffusion'] = $diffuses[$num] ?? null;

    // Groupes et leurs instructeurs (pour la connexion au tableau de bord et ses listes)
    $data['groupes'] = [];
    foreach (demarche_infos()['groupes'] as $g) {
        $data['groupes'][(int)$g['number']] = [
            'label'        => $g['label'],
            'instructeurs' => array_values(array_map(fn($i) => $i['email'], $g['instructeurs'])),
        ];
    }
    ksort($data['groupes']);

    ksort($data['dossiers']);
    $data['maj'] = $debut;
    $data['version'] = VERSION_REGISTRE;
    ecrire_registre($data);
}

// Retire du registre les dossiers terminés et inchangés depuis PURGE_REGISTRE_JOURS (appelée une
// fois par jour, à la relecture complète), puis leurs traces dans les fichiers du tableau de bord.
function purger_registre(&$data) {
    $limite = time() - PURGE_REGISTRE_JOURS * 86400;
    $purges = [];
    foreach ($data['dossiers'] as $num => $d) {
        $modifie = strtotime((string)($d['modifie'] ?? ''));
        if (in_array($d['etat'], ETATS_TERMINES, true) && $modifie && $modifie < $limite) $purges[] = (int)$num;
    }
    if (!$purges) return;
    $maintenant = date('c');
    foreach ($purges as $num) {
        unset($data['dossiers'][$num], $data['ls'][$num]);
        $data['purges'][$num] = $maintenant;
    }
    ksort($data['purges']);

    // Échanges, concertation et marques « lu » des dossiers purgés
    $a_retirer = array_flip($purges);
    nettoyer_donnees_dossiers(fn($n) => !isset($a_retirer[$n]));
    if (function_exists('journal')) {
        journal('Purge du registre : ' . count($purges) . ' dossier(s) terminé(s) et inchangé(s) depuis plus de '
              . PURGE_REGISTRE_JOURS . ' jours retiré(s) (n° ' . implode(', ', $purges) . ')');
    }
}

<?php
// ============================================================
// E-mails aux instructeurs : file d'événements (inclus par webhook.php,
// avec session.php pour les réglages des instructeurs).
//
// Événements : acceptation, refus, refus avec LS (aux instructeurs du lycée
// concerné et à son secrétariat, s'il est inscrit dans le tableau de bord) et dossier proposé à tous les lycées (à tous les instructeurs).
// Chaque événement est mis en attente pour chacun de ses destinataires ; en fin
// de passage, envoyer_evenements() envoie selon le réglage de chacun (tableau de bord) :
//   - « un e-mail à chaque événement » (par défaut) : tout de suite ;
//   - « un récapitulatif par jour / par semaine / par mois » : un seul e-mail,
//     au premier passage après heure_quotidien() (config 'heure_recap_quotidien',
//     18:00 par défaut) ; par semaine : le jour 'jour_recap_hebdomadaire' (lundi
//     par défaut) ; par mois : le 1er du mois. Seulement s'il y a du nouveau ;
//   - « jamais » : les événements sont abandonnés pour cet instructeur.
// 'quotidien' (dans evenements.json) = date du dernier récapitulatif de chacun.
// Mode test ('notifications_test' => true dans config.php) : tout part seulement à
// 'email_alerte', tout de suite, sans tenir compte des réglages ; chaque événement
// indique ses destinataires prévus. Les e-mails ainsi envoyés ne seront pas renvoyés
// aux vrais destinataires après le passage en service.

// Adresse du mode test ('' = mode test inactif). 'recap_test' : ancien nom.
function adresse_test() {
    global $config;
    $actif = $config['notifications_test'] ?? $config['recap_test'] ?? false;
    return $actif ? trim($config['email_alerte'] ?? '') : '';
}
// Les e-mails ne contiennent aucun lien vers les dossiers : seulement le lien du
// tableau de bord, où l'instructeur se connecte pour ouvrir les pièces.
//
// Mémoire : evenements.json, à côté du journal (hors du site).
// ============================================================

function fichier_evenements() {
    global $config;
    return dirname($config['journal']) . '/evenements.json';
}
// Panne passagère du serveur d'envoi (code 4xx…) : alerte seulement au-delà de ce délai (secondes)
const SMTP_DELAI_ALERTE = 3600;

function lire_evenements() {
    $vide = ['evenements' => [], 'attente' => [], 'quotidien' => [], 'acceptations' => null];
    $f = fichier_evenements();
    $data = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
    return is_array($data) ? $data + $vide : $vide;
}
function ecrire_evenements($data) {
    $f = fichier_evenements();
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false || file_put_contents($f . '.tmp', $json, LOCK_EX) === false || !rename($f . '.tmp', $f)) {
        throw new Exception("écriture impossible de evenements.json");
    }
}

// Met un événement en attente pour chacun des destinataires.
// $groupe : numéro du groupe concerné (null pour une diffusion à tous).
// $titre : une ligne (sujet si l'e-mail ne contient que cet événement) ; $texte : le détail.
function ajouter_evenement($id, $groupe, $titre, $texte, $destinataires) {
    $data = lire_evenements();
    if (isset($data['evenements'][$id])) return;
    $data['evenements'][$id] = ['groupe' => $groupe, 'titre' => $titre, 'texte' => $texte, 'ajoute' => date('c')];
    foreach ($destinataires as $e) {
        $e = norm_email($e);
        if ($e === '' || !filter_var($e, FILTER_VALIDATE_EMAIL)) continue;
        $data['attente'][$e][] = $id;
    }
    ecrire_evenements($data);
}

// Instructeurs d'un groupe d'après le registre (numéro => adresses)
function instructeurs_groupe($num_groupe) {
    return lire_registre()['groupes'][$num_groupe]['instructeurs'] ?? [];
}
function tous_les_instructeurs() {
    $res = [];
    foreach (lire_registre()['groupes'] as $g) foreach ($g['instructeurs'] as $e) $res[norm_email($e)] = $e;
    return array_values($res);
}

function date_fr_courte($iso) { return $iso ? date('d/m/Y', strtotime($iso)) : '?'; }

// Lignes communes : candidat, e-mail, informations du récapitulatif
function bloc_candidat($candidat, $email, $num, $infos = []) {
    $t = "Candidat : $candidat – dossier n° $num\n";
    if ($email !== '') $t .= "E-mail du candidat : $email\n";
    foreach ($infos as $titre => $v) $t .= "$titre : " . ($v !== '' ? $v : 'non renseigné') . "\n";
    return $t;
}

// ---------- Concertation : nouveaux messages (concertations.json, écrit par tableau.php) ----------
// Un événement par conversation et par lot de nouveaux messages, aux instructeurs du lycée,
// sauf à celui qui est l'auteur de tous ces nouveaux messages.
function annoncer_concertations() {
    global $domaine;
    $avant = $domaine;
    $domaine = 'email';
    try {
        if (!is_file(fichier_donnees('concertations.json'))) return;
        $registre = lire_registre();
        $annonces = [];
        foreach (json_lire('concertations.json') as $cle => $c) {
            $total = count($c['messages'] ?? []);
            $deja = (int)($c['annonce'] ?? 0);
            if ($total <= $deja) continue;
            [$num, $g] = array_map('intval', explode('|', $cle));
            $d = $registre['dossiers'][$num] ?? ['prenom' => '', 'nom' => ''];
            $candidat = trim("{$d['prenom']} {$d['nom']}");
            $lycee = $registre['groupes'][$g]['label'] ?? "groupe $g";
            // Les traces d'avis pressenti ne sont pas annoncées (seulement visibles dans la concertation)
            $nouveaux = messages_reels(array_slice($c['messages'], $deja));
            if (!$nouveaux) { if (applique()) $annonces[$cle] = $total; continue; }
            $auteurs = array_unique(array_map(fn($m) => norm_email($m['par']), $nouveaux));
            $dest = array_values(array_filter($registre['groupes'][$g]['instructeurs'] ?? [],
                fn($e) => $auteurs !== [norm_email($e)]));
            $texte = (count($nouveaux) > 1 ? count($nouveaux) . ' nouveaux messages' : 'Nouveau message')
                   . " dans la concertation de $lycee sur le dossier n° $num ($candidat) :\n\n";
            foreach ($nouveaux as $m) {
                $texte .= nom_instructeur($m['par']) . ', le ' . date('d/m/Y à H:i', strtotime($m['le'])) . " :\n"
                        . preg_replace('/^/m', '  ', $m['texte']) . "\n\n";
            }
            $texte .= "Pour répondre : tableau de bord, clic sur « En instruction » dans la ligne du dossier.\n";
            journal("   Concertation n°$num ($lycee) : " . count($nouveaux) . " message(s) annoncé(s) à " . implode(', ', $dest));
            if (!applique()) continue;
            if ($dest) ajouter_evenement("concertation|$cle|$total", $g, "Candidature ATS : concertation sur le dossier n° $num – $candidat", $texte, $dest);
            $annonces[$cle] = $total;
        }
        if ($annonces) json_modifier('concertations.json', function (&$c) use ($annonces) {
            foreach ($annonces as $cle => $n) if (isset($c[$cle])) $c[$cle]['annonce'] = max((int)($c[$cle]['annonce'] ?? 0), $n);
        });
    } finally {
        $domaine = $avant;
    }
}

// ---------- Acceptations : repérées dans le registre ----------
// Une acceptation par (dossier, groupe, date). Au tout premier passage, les
// acceptations déjà présentes sont seulement mémorisées (pas d'e-mail en rafale).
function detecter_acceptations() {
    global $domaine;
    $avant = $domaine;
    $domaine = 'email';
    try {
        $registre = lire_registre();
        $data = lire_evenements();
        $premier = !is_array($data['acceptations']);
        $vues = $premier ? [] : $data['acceptations'];
        $nouvelles = [];
        foreach ($registre['dossiers'] as $d) {
            foreach ($d['passages'] as $p) {
                if ($p['statut'] !== 'accepte' || empty($p['date'])) continue;
                $cle = "{$d['numero']}|{$p['groupe']}|{$p['date']}";
                if (in_array($cle, $vues, true)) continue;
                $vues[] = $cle;
                if (!$premier) $nouvelles[] = [$d, $p, $cle];
            }
        }
        if ($premier) {
            $data['acceptations'] = $vues;
            if (applique()) ecrire_evenements($data);
            return;
        }
        foreach ($nouvelles as [$d, $p, $cle]) {
            $candidat = trim("{$d['prenom']} {$d['nom']}");
            $dest = avec_secretariat($registre['groupes'][$p['groupe']]['instructeurs'] ?? [], (int)$p['groupe']);
            journal("   E-mail d'acceptation n°{$d['numero']} ({$p['libelle']}) à " . implode(', ', $dest));
            if (!applique()) continue;
            ajouter_evenement("accepte|$cle", (int)$p['groupe'], "Candidature ATS admise : $candidat",
                "Dossier ADMIS par votre établissement ({$p['libelle']}).\n"
                . bloc_candidat($candidat, $d['email'] ?? '', $d['numero'])
                . "Vœu n° " . ($p['rang'] ?: '?') . "\n"
                . "Décision : admis le " . date_fr_courte($p['date']) . (!empty($p['par']) ? " par {$p['par']}" : '') . "\n",
                $dest);
            $data = lire_evenements();
            $data['acceptations'][] = $cle;
            ecrire_evenements($data);
        }
    } finally {
        $domaine = $avant;
    }
}

// ---------- Envoi selon le réglage de chacun ----------
function envoyer_evenements() {
    global $config, $domaine;
    $avant = $domaine;
    $domaine = 'email';
    try {
        $data = lire_evenements();
        if (!$data['attente']) return;
        $heure = heure_quotidien();
        $aujourdhui = date('Y-m-d');
        // Jour à partir duquel chaque récapitulatif est dû : aujourd'hui, dernier jour
        // 'jour_recap_hebdomadaire' passé (ou aujourd'hui), 1er du mois
        $ecart = (int)date('N') - jour_hebdomadaire();
        $echeance = [
            'quotidien'    => $aujourdhui,
            'hebdomadaire' => date('Y-m-d', strtotime("-" . (($ecart + 7) % 7) . " days")),
            'mensuel'      => date('Y-m-01'),
        ];

        // Destinataires regroupés : même liste d'événements et même fréquence -> un seul e-mail (en Cci)
        $lots = [];
        $test = adresse_test();
        if ($test !== '') {
            // Mode test : un seul e-mail à 'email_alerte' avec tous les événements en attente
            $prevus = [];
            foreach ($data['attente'] as $email => $ids) {
                foreach ($ids as $i) if (isset($data['evenements'][$i])) $prevus[$i][] = $email;
            }
            if ($prevus) $lots['test'] = ['freq' => 'test', 'ids' => array_keys($prevus), 'dest' => [$test], 'prevus' => $prevus];
        }
        foreach ($test !== '' ? [] : $data['attente'] as $email => $ids) {
            $ids = array_values(array_unique(array_filter($ids, fn($i) => isset($data['evenements'][$i]))));
            if (!$ids) { unset($data['attente'][$email]); continue; }
            $prefs = preferences($email);
            $freq = $prefs['frequence'];
            if ($freq === 'jamais') { unset($data['attente'][$email]); continue; }
            if (isset($echeance[$freq])) {
                // Dû si le dernier récapitulatif date d'avant l'échéance, et à partir de l'heure le jour de l'échéance
                $dernier = $data['quotidien'][$email] ?? '';
                // Passage à la semaine ou au mois : premier récapitulatif à l'échéance suivante
                // (et non tout de suite parce que le précédent date d'avant l'échéance)
                if ($freq !== 'quotidien') $dernier = max($dernier, $prefs['frequence_le']);
                if ($dernier >= $echeance[$freq]) continue;
                if ($aujourdhui === $echeance[$freq] && date('H:i') < $heure) continue;
            }
            $cle = $freq . '#' . implode(',', $ids);
            $lots[$cle]['freq'] = $freq;
            $lots[$cle]['ids'] = $ids;
            $lots[$cle]['dest'][] = $email;
        }

        foreach ($lots as $lot) {
            $evts = array_map(fn($i) => $data['evenements'][$i], $lot['ids']);
            $n = count($evts);
            $recap = isset($echeance[$lot['freq']]);
            if ($recap) {
                $sujet = "Candidature ATS : récapitulatif " . ['quotidien' => 'du', 'hebdomadaire' => 'hebdomadaire du',
                         'mensuel' => 'mensuel du'][$lot['freq']] . ' ' . date('d/m/Y') . " ($n événement" . ($n > 1 ? 's' : '') . ")";
            } elseif ($n === 1) {
                $sujet = $evts[0]['titre'];
            } else {
                $sujet = "Candidature ATS : $n nouveaux événements";
            }
            $corps = "Bonjour,\n\n";
            if ($n > 1 || $recap) {
                $corps .= (['quotidien' => "Événements du jour", 'hebdomadaire' => "Événements de la semaine",
                           'mensuel' => "Événements du mois"][$lot['freq']] ?? "Nouveaux événements")
                        . " concernant les candidatures en CPGE ATS :\n\n";
            }
            foreach ($evts as $k => $e) {
                if ($n > 1) $corps .= ($k + 1) . ". {$e['titre']}\n";
                if (isset($lot['prevus'])) {
                    $p = $lot['prevus'][$lot['ids'][$k]];
                    $corps .= "[TEST – destinataires prévus : " . ($e['groupe'] === null
                        ? "tous les instructeurs de la démarche, " . count($p) . " adresse(s)"
                        : implode(', ', $p)) . "]\n";
                }
                $corps .= $e['texte'] . "\n";
            }
            // Lien du tableau de bord (sur le lycée concerné si tous les événements en concernent un seul)
            $groupes = array_unique(array_filter(array_map(fn($e) => $e['groupe'], $evts), fn($g) => $g !== null));
            $lien = url_tableau() . (count($groupes) === 1 ? '?g=' . reset($groupes) : '');
            $corps .= "Tableau de bord de votre lycée (dossiers, décisions, formulaires et pièces jointes) :\n$lien\n"
                    . "Connexion par un lien envoyé à votre adresse. Vous pouvez y choisir de recevoir "
                    . "un e-mail à chaque événement, un récapitulatif par jour, par semaine ou par mois, ou aucun e-mail.\n\n"
                    . "Message automatique – candidatures en CPGE ATS\n";

            if (isset($lot['prevus'])) $sujet = "[TEST] $sujet";
            journal("E-mail « $sujet » à " . implode(', ', $lot['dest']));
            $ok = true;
            foreach (array_chunk($lot['dest'], 50) as $morceau) {
                if (!envoyer_courriel([], $sujet, $corps, $morceau)) {
                    $erreur = $GLOBALS['erreur_courriel'];
                    if (erreur_courriel_temporaire($erreur)) {
                        // Panne passagère du serveur d'envoi : alerte seulement si elle dure plus d'une heure
                        // (heure de la première panne gardée jusqu'au prochain envoi réussi ; une panne
                        // dont le dernier échec date de plus de 30 min est considérée comme terminée)
                        $depuis = (int)($data['smtp_echec_depuis'] ?? 0);
                        if (!$depuis || time() - (int)($data['smtp_echec_le'] ?? 0) > 1800) $depuis = time();
                        $data['smtp_echec_depuis'] = $depuis;
                        $data['smtp_echec_le'] = time();
                        if (time() - $depuis < SMTP_DELAI_ALERTE) {
                            journal("   Envoi de « $sujet » reporté : $erreur (panne passagère du serveur d'envoi, "
                                  . "nouvel essai au prochain passage ; alerte si elle dure plus d'une heure)");
                        } else {
                            journal("ERREUR : échec de l'envoi de « $sujet », serveur d'envoi en panne depuis le "
                                  . date('d/m/Y à H:i', $depuis) . " : $erreur (nouvel essai à chaque passage)");
                        }
                    } else {
                        journal("ERREUR : échec de l'envoi de « $sujet » : $erreur");
                    }
                    $ok = false;
                    break;
                }
            }
            if (!$ok) continue;   // nouvel essai au passage suivant
            unset($data['smtp_echec_depuis'], $data['smtp_echec_le']);
            if (isset($lot['prevus'])) { $data['attente'] = []; continue; }
            foreach ($lot['dest'] as $email) {
                $data['attente'][$email] = array_values(array_diff($data['attente'][$email], $lot['ids']));
                if (!$data['attente'][$email]) unset($data['attente'][$email]);
                if ($recap) $data['quotidien'][$email] = $aujourdhui;
            }
        }

        // Événements envoyés à tous leurs destinataires : retirés
        $restants = [];
        foreach ($data['attente'] as $ids) foreach ($ids as $i) $restants[$i] = true;
        $data['evenements'] = array_intersect_key($data['evenements'], $restants);
        ecrire_evenements($data);
    } finally {
        $domaine = $avant;
    }
}

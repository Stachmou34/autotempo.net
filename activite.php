<?php
/**
 * Activité : nombre de contrats du jour, de la semaine, du mois et de l'année,
 * prévision de fin de période et comparaison avec l'an dernier.
 * Fonctions pures (aucune base de données), compatibles PHP 5.6 / 7.2.
 *
 * Méthode (détail des formules dans prevision.php) :
 *  - Jours à venir : régression de Poisson (effet du jour de semaine, tendance amortie si elle est significative,
 *    saisonnalité de l'an dernier), ajustée sur les 12 dernières semaines.
 *  - Aujourd'hui : mise à jour bayésienne de la prévision du modèle par ce qui est déjà fait à cette heure.
 *  - Fourchettes à 80 % : quantiles d'une binomiale négative de même moyenne et même variance
 *    (aléa de chaque jour + incertitude des paramètres, covariances comprises).
 *  - L'an dernier : même jour de semaine il y a 52 semaines (jour, semaine), même mois civil (mois, année).
 */
if (isset($_SERVER['SCRIPT_FILENAME']) && basename($_SERVER['SCRIPT_FILENAME']) === 'activite.php') { http_response_code(403); exit; }
require_once dirname(__FILE__) . '/prevision.php';

/** Décale une date de $jours jours calendaires (sûr aux changements d'heure), heure conservée. */
function actDecale($ts, $jours) {
    return mktime((int) date('G', $ts), (int) date('i', $ts), (int) date('s', $ts),
                  (int) date('n', $ts), (int) date('j', $ts) + $jours, (int) date('Y', $ts));
}
function actJour($ts) { return date('Y-m-d', $ts); }

/** Même date l'an dernier (le 29 février devient le 28). */
function actAnMoins1($ts) {
    $y = (int) date('Y', $ts) - 1; $m = (int) date('n', $ts);
    return mktime(0, 0, 0, $m, min((int) date('j', $ts), (int) date('t', mktime(0, 0, 0, $m, 1, $y))), $y);
}

/**
 * Iframeurs, jour par jour, sur la période choisie : ce qui s'est passé aux mêmes dates l'an dernier
 * (avec le détail par iframeur), et la même période cette année jusqu'à aujourd'hui.
 * $n1 : array(array('t' => timestamp, 'app' => id)) l'an dernier ; $n : timestamps cette année ;
 * $noms : id => nom de l'iframeur ; $deb / $fin : 'Y-m-d' ; $now : maintenant.
 */
function activiteIframeurs($n1, $n, $noms, $deb, $fin, $now, $maxDetail = 8) {
    $jSem = array(1 => 'lun.', 'mar.', 'mer.', 'jeu.', 'ven.', 'sam.', 'dim.');
    $mois = array(1 => 'janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.');
    $txt = function ($ts) use ($jSem, $mois) { return $jSem[(int) date('N', $ts)] . ' ' . (int) date('j', $ts) . ' ' . $mois[(int) date('n', $ts)] . ' ' . date('Y', $ts); };

    $parJourN1 = array(); $parJourApp = array(); $parApp = array(); $minutesN1 = array();
    foreach ($n1 as $r) {
        $d = date('Y-m-d', $r['t']);
        $parJourN1[$d] = (isset($parJourN1[$d]) ? $parJourN1[$d] : 0) + 1;
        $minutesN1[$d][] = (int) date('G', $r['t']) * 60 + (int) date('i', $r['t']);
        $parJourApp[$d][$r['app']] = (isset($parJourApp[$d][$r['app']]) ? $parJourApp[$d][$r['app']] : 0) + 1;
    }
    $parJourN = array();
    foreach ($n as $t) { if ($t <= $now) { $d = date('Y-m-d', $t); $parJourN[$d] = (isset($parJourN[$d]) ? $parJourN[$d] : 0) + 1; } }
    $nom = function ($id) use ($noms) { return isset($noms[$id]) ? $noms[$id] : 'Apporteur #' . $id; };

    $out = array('labels' => array(), 'titresN1' => array(), 'titresN' => array(), 'n1' => array(), 'n' => array(), 'detail' => array(),
                 'totN1' => 0, 'totN' => 0, 'totN1ADate' => 0, 'jours' => 0, 'actifs' => 0, 'top' => array());
    $aujourdhui = date('Y-m-d', $now);
    $M = (int) date('G', $now) * 60 + (int) date('i', $now);
    $x = strtotime($deb . ' 00:00:00'); $finTs = strtotime($fin . ' 00:00:00');
    for ($k = 0; $x <= $finTs && $k < 1000; $k++, $x = actDecale($x, 1)) {
        $dN = date('Y-m-d', $x); $xN1 = actAnMoins1($x); $dN1 = date('Y-m-d', $xN1);
        $v1 = isset($parJourN1[$dN1]) ? $parJourN1[$dN1] : 0;
        $out['labels'][] = date('d/m', $x);
        $out['titresN'][] = $txt($x);
        $out['titresN1'][] = $txt($xN1);
        $out['n1'][] = $v1;
        $out['totN1'] += $v1;
        $out['jours']++;
        if ($dN <= $aujourdhui) {
            $vN = isset($parJourN[$dN]) ? $parJourN[$dN] : 0;
            $out['n'][] = $vN; $out['totN'] += $vN;
            // Aujourd'hui n'est pas fini : l'an dernier, on ne compte ce jour-là que jusqu'à la même heure.
            if ($dN < $aujourdhui) { $out['totN1ADate'] += $v1; }
            elseif (isset($minutesN1[$dN1])) { foreach ($minutesN1[$dN1] as $mn) { if ($mn <= $M) { $out['totN1ADate']++; } } }
        } else { $out['n'][] = null; }
        // Détail du jour : les iframeurs les plus actifs, le reste regroupé.
        $det = array();
        if (isset($parJourApp[$dN1])) {
            $l = $parJourApp[$dN1];
            foreach ($l as $app => $c) { $parApp[$app] = (isset($parApp[$app]) ? $parApp[$app] : 0) + $c; } // période seulement
            arsort($l); $autres = 0; $i = 0;
            foreach ($l as $app => $c) { if ($i++ < $maxDetail) { $det[] = array($nom($app), $c); } else { $autres += $c; } }
            if ($autres) { $det[] = array('Autres iframeurs (' . (count($l) - $maxDetail) . ')', $autres); }
        }
        $out['detail'][] = $det;
    }
    arsort($parApp);
    $out['actifs'] = count($parApp);
    foreach (array_slice($parApp, 0, 10, true) as $app => $c) { $out['top'][] = array($nom($app), $c); }
    return $out;
}

/** Début de la plage à charger : l'an dernier entier, sa semaine alignée, et ce qu'il faut au modèle
 *  (fenêtre d'ajustement, validation glissante, contrôle de précision, saisonnalité à 52 semaines ± 3 jours). */
function activiteDebut($now) {
    $debutN1 = mktime(0, 0, 0, 1, 1, (int) date('Y', $now) - 1);
    $lundiN1 = actDecale($now, -364 - ((int) date('N', $now) - 1));
    $modele = actDecale($now, -PREV_HISTORIQUE);
    return date('Y-m-d 00:00:00', min($debutN1, $lundiN1, $modele));
}

/**
 * $stamps : horodatages (timestamps) des contrats ; $now : maintenant ;
 * $saison : comptes journaliers ('Y-m-d' => n) servant à la saisonnalité (null : les mêmes contrats).
 * Renvoie les quatre périodes (réalisé, prévision, fourchette à 80 %, an dernier), les séries des graphiques,
 * le résumé du modèle et sa précision mesurée.
 */
function activiteCalcul($stamps, $now, $saison = null, $cache = null) {
    $jours = array(); $avecHeure = false;
    foreach ($stamps as $t) {
        if ($t > $now) { continue; }
        $m = (int) date('G', $t) * 60 + (int) date('i', $t);
        $jours[actJour($t)][] = $m;
        if ($m > 0) { $avecHeure = true; }
    }
    $comptes = array();
    foreach ($jours as $d => $l) { sort($l); $jours[$d] = $l; $comptes[$d] = count($l); }

    // Nombre de contrats d'une date (Y-m-d), éventuellement jusqu'à une minute de la journée incluse.
    $nb = function ($d, $jusqua = 1440) use ($jours) {
        if (!isset($jours[$d])) { return 0; }
        if ($jusqua >= 1440) { return count($jours[$d]); }
        $c = 0;
        foreach ($jours[$d] as $m) { if ($m > $jusqua) { break; } $c++; }
        return $c;
    };
    $M = (int) date('G', $now) * 60 + (int) date('i', $now);
    $auj = actJour($now);
    $minuit = mktime(0, 0, 0, (int) date('n', $now), (int) date('j', $now), (int) date('Y', $now));
    $debutDonnees = strtotime(activiteDebut($now));

    // ── Modèle statistique (prevision.php), ajusté sur les jours complets avant aujourd'hui ──
    $mod = prevModele($comptes, $minuit, $debutDonnees, $saison);
    $ok = $mod['ok'];
    $cal = $ok ? prevCalibration($comptes, $minuit, $debutDonnees, $saison, $cache) : null;
    $ec = prevJourEnCours($mod, $jours, $minuit, $M, $avecHeure);
    $reel = $nb($auj);
    $profil = $ec['profil']; $p = $ec['p']; $mu0 = $ec['mu0']; $x0 = $ec['x0']; $bj = $ec['bj']; $jour = $ec['jour'];

    // Contrats encore à venir jusqu'à $fin incluse : reste du jour + jours suivants.
    // Var = Var(reste du jour) + Var(jours suivants) + 2·Cov(reste du jour, jours suivants)   (prevSomme)
    $aVenir = function ($fin) use ($mod, $ok, $minuit, $bj, $jour) {
        $mu = $bj['reste']; $var = $bj['var'];
        $dates = array(); for ($x = actDecale($minuit, 1); $x <= $fin; $x = actDecale($x, 1)) { $dates[] = $x; }
        if ($ok && $dates) { $s = prevSomme($mod, $dates, $jour); $mu += $s['mu']; $var += $s['var']; }
        return array($mu, $var);
    };
    $prevision = function ($reelPeriode, $fin) use ($aVenir, $ok, $cal, $minuit) {
        if (!$ok) { return array(null, null); }
        list($mu, $var) = $aVenir($fin);
        $k = prevKappa($cal, prevEcart($minuit, $fin) + 1); // horizon en jours, aujourd'hui compris
        $f = prevFourchette($mu, $k * $k * $var);
        return array($reelPeriode + $mu, array($reelPeriode + $f[0], $reelPeriode + $f[1]));
    };

    // Somme des contrats entre deux minuits (inclus).
    $somme = function ($deb, $fin) use ($nb) {
        $s = 0; for ($x = $deb; $x <= $fin; $x = actDecale($x, 1)) { $s += $nb(actJour($x)); } return $s;
    };
    // L'an dernier "au même moment" : jours complets avant $ref, plus le jour $ref jusqu'à la minute actuelle.
    $aDate = function ($deb, $ref) use ($somme, $nb, $M) {
        return ($ref > $deb ? $somme($deb, actDecale($ref, -1)) : 0) + $nb(actJour($ref), $M);
    };

    $jourN1 = actDecale($minuit, -364);
    $lundi = actDecale($minuit, -((int) date('N', $now) - 1)); $dimanche = actDecale($lundi, 6);
    $lundiN1 = actDecale($lundi, -364);
    $debMois = mktime(0, 0, 0, (int) date('n', $now), 1, (int) date('Y', $now));
    $finMois = mktime(0, 0, 0, (int) date('n', $now), (int) date('t', $now), (int) date('Y', $now));
    $an = (int) date('Y', $now); $mois = (int) date('n', $now);
    $debMoisN1 = mktime(0, 0, 0, $mois, 1, $an - 1);
    $dimN1 = (int) date('t', $debMoisN1);
    $memeJourN1 = mktime(0, 0, 0, $mois, min((int) date('j', $now), $dimN1), $an - 1);
    $debAn = mktime(0, 0, 0, 1, 1, $an); $debAnN1 = mktime(0, 0, 0, 1, 1, $an - 1); $finAn = mktime(0, 0, 0, 12, 31, $an);

    $reelSem = $somme($lundi, $minuit);
    $reelMois = $somme($debMois, $minuit);
    $reelAn = $somme($debAn, $minuit);
    list($pvJ, $fJ) = $prevision($reel, $minuit);
    list($pvS, $fS) = $prevision($reelSem, $dimanche);
    list($pvM, $fM) = $prevision($reelMois, $finMois);
    list($pvA, $fA) = $prevision($reelAn, $finAn);
    $periodes = array(
        'jour' => array('reel' => $reel, 'prevision' => $pvJ, 'fourchette' => $fJ,
            'n1Total' => $nb(actJour($jourN1)), 'n1Moment' => $nb(actJour($jourN1), $M), 'n1Date' => $jourN1),
        'semaine' => array('reel' => $reelSem, 'prevision' => $pvS, 'fourchette' => $fS,
            'n1Total' => $somme($lundiN1, actDecale($lundiN1, 6)), 'n1Moment' => $aDate($lundiN1, $jourN1), 'n1Date' => $lundiN1),
        'mois' => array('reel' => $reelMois, 'prevision' => $pvM, 'fourchette' => $fM,
            'n1Total' => $somme($debMoisN1, mktime(0, 0, 0, $mois, $dimN1, $an - 1)), 'n1Moment' => $aDate($debMoisN1, $memeJourN1), 'n1Date' => $debMoisN1),
        'annee' => array('reel' => $reelAn, 'prevision' => $pvA, 'fourchette' => $fA,
            'n1Total' => $somme($debAnN1, mktime(0, 0, 0, 12, 31, $an - 1)), 'n1Moment' => $aDate($debAnN1, mktime(0, 0, 0, $mois, min((int) date('j', $now), $dimN1), $an - 1)), 'n1Date' => $debAnN1),
    );

    // ── Graphique « aujourd'hui heure par heure » (cumul, axe en heures décimales) ──
    // Attendu : μ_jour × part habituelle de la journée écoulée ; prévision : réalisé + reste × (P(h) − p) / (1 − p).
    $hNow = $M / 60;
    $heures = array('reel' => array(), 'prevision' => array(), 'attendu' => array(), 'n1' => array());
    for ($h = 0; $h <= 24; $h++) {
        $lim = $h * 60 - 1; // contrats passés avant h:00
        $P = prevPartProfil($profil, $lim);
        if ($ok) { $heures['attendu'][] = array('x' => $h, 'y' => round($mu0 * $P, 1)); }
        $heures['n1'][] = array('x' => $h, 'y' => $nb(actJour($jourN1), $lim));
        if ($h <= $hNow) { $heures['reel'][] = array('x' => $h, 'y' => $nb($auj, $lim)); }
        elseif ($ok && $avecHeure) { $heures['prevision'][] = array('x' => $h, 'y' => round($reel + ($p < 1 ? $bj['reste'] * ($P - $p) / (1 - $p) : 0), 1)); }
    }
    $heures['reel'][] = array('x' => round($hNow, 2), 'y' => $reel);
    if ($heures['prevision']) { array_unshift($heures['prevision'], array('x' => round($hNow, 2), 'y' => $reel)); }

    // ── Graphique « ce mois-ci jour par jour » (cumul), avec la fourchette à 80 % ──
    $jNow = (int) date('j', $now); $dim = (int) date('t', $now);
    $moisG = array('labels' => array(), 'reel' => array(), 'prevision' => array(), 'bas' => array(), 'haut' => array(), 'n1' => array());
    $cum = 0; $cumN1 = 0; $futurs = array();
    for ($j = 1; $j <= max($dim, $dimN1); $j++) {
        $moisG['labels'][] = $j;
        $pv = null; $bas = null; $haut = null; $re = null;
        if ($j <= $dim) {
            $ts = mktime(0, 0, 0, $mois, $j, $an);
            if ($j < $jNow) { $cum += $nb(actJour($ts)); $re = $cum; if ($j === $jNow - 1 && $ok) { $pv = $bas = $haut = $cum; } }
            else {
                if ($j === $jNow) { $re = $cum + $reel; } else { $futurs[] = $ts; }
                if ($ok) {
                    $sf = $futurs ? prevSomme($mod, $futurs, $jour) : array('mu' => 0.0, 'var' => 0.0);
                    $k = prevKappa($cal, count($futurs) + 1);
                    $mu = $bj['reste'] + $sf['mu']; $var = $k * $k * ($bj['var'] + $sf['var']);
                    $f = prevFourchette($mu, $var);
                    $pv = round($cum + $reel + $mu, 1); $bas = $cum + $reel + $f[0]; $haut = $cum + $reel + $f[1];
                }
            }
        }
        $moisG['reel'][] = $re; $moisG['prevision'][] = $pv; $moisG['bas'][] = $bas; $moisG['haut'][] = $haut;
        if ($j <= $dimN1) { $cumN1 += $nb(actJour(mktime(0, 0, 0, $mois, $j, $an - 1))); $moisG['n1'][] = $cumN1; }
        else { $moisG['n1'][] = null; }
    }

    // Totaux par mois, année en cours et année précédente (pour les parts de marché).
    $parMoisN = array_fill(1, 12, 0); $parMoisN1 = array_fill(1, 12, 0);
    foreach ($jours as $d => $l) {
        $y = (int) substr($d, 0, 4); $mm = (int) substr($d, 5, 2);
        if ($y === $an) { $parMoisN[$mm] += count($l); } elseif ($y === $an - 1) { $parMoisN1[$mm] += count($l); }
    }

    $modele = prevResume($mod);
    $modele['precision'] = $ok ? prevPrecision($comptes, $minuit, $debutDonnees, $saison, $cal) : null;
    $modele['calibration'] = $cal;
    $modele['aujourdhui'] = array('mu' => $mu0, 'part' => $p, 'poidsObs' => $bj['poidsObs'], 'lambda' => $bj['lambda']);

    return array('periodes' => $periodes, 'avecHeure' => $avecHeure, 'heures' => $heures, 'mois' => $moisG,
                 'parMoisN' => $parMoisN, 'parMoisN1' => $parMoisN1, 'comptes' => $comptes, 'modele' => $modele);
}

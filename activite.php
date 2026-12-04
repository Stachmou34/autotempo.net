<?php
/**
 * Activité : nombre de contrats du jour, de la semaine, du mois et de l'année,
 * prévision de fin de période et comparaison avec l'an dernier.
 * Fonctions pures (aucune base de données), compatibles PHP 5.6 / 7.2.
 *
 * Méthode :
 *  - Jour de référence d'une date = les ACT_REF mêmes jours de semaine précédents (avant aujourd'hui).
 *  - Aujourd'hui : réalisé + reste habituel d'un tel jour à partir de cette heure,
 *    ajusté par le rythme du jour (réalisé / habituel à la même heure, borné entre 0,5 et 2).
 *  - Jours à venir : moyenne de leurs jours de référence.
 *  - L'an dernier : même jour de semaine il y a 52 semaines (jour, semaine), même mois civil (mois, année).
 */
if (isset($_SERVER['SCRIPT_FILENAME']) && basename($_SERVER['SCRIPT_FILENAME']) === 'activite.php') { http_response_code(403); exit; }

define('ACT_REF', 6);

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

    $parJourN1 = array(); $parJourApp = array(); $parApp = array();
    foreach ($n1 as $r) {
        $d = date('Y-m-d', $r['t']);
        $parJourN1[$d] = (isset($parJourN1[$d]) ? $parJourN1[$d] : 0) + 1;
        $parJourApp[$d][$r['app']] = (isset($parJourApp[$d][$r['app']]) ? $parJourApp[$d][$r['app']] : 0) + 1;
    }
    $parJourN = array();
    foreach ($n as $t) { if ($t <= $now) { $d = date('Y-m-d', $t); $parJourN[$d] = (isset($parJourN[$d]) ? $parJourN[$d] : 0) + 1; } }
    $nom = function ($id) use ($noms) { return isset($noms[$id]) ? $noms[$id] : 'Apporteur #' . $id; };

    $out = array('labels' => array(), 'titresN1' => array(), 'titresN' => array(), 'n1' => array(), 'n' => array(), 'detail' => array(),
                 'totN1' => 0, 'totN' => 0, 'totN1ADate' => 0, 'jours' => 0, 'actifs' => 0, 'top' => array());
    $aujourdhui = date('Y-m-d', $now);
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
            $out['n'][] = $vN; $out['totN'] += $vN; $out['totN1ADate'] += $v1;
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

/** Début de la plage à charger : couvre l'an dernier entier, sa semaine alignée et les jours de référence. */
function activiteDebut($now) {
    $debutN1 = mktime(0, 0, 0, 1, 1, (int) date('Y', $now) - 1);
    $lundiN1 = actDecale($now, -364 - ((int) date('N', $now) - 1));
    $refs = actDecale($now, -7 * ACT_REF);
    return date('Y-m-d 00:00:00', min($debutN1, $lundiN1, $refs));
}

/**
 * $stamps : horodatages (timestamps) des contrats ; $now : maintenant.
 * Renvoie les quatre périodes (réalisé, prévision, an dernier) et les séries des deux graphiques.
 */
function activiteCalcul($stamps, $now) {
    $jours = array(); $avecHeure = false;
    foreach ($stamps as $t) {
        if ($t > $now) { continue; }
        $m = (int) date('G', $t) * 60 + (int) date('i', $t);
        $jours[actJour($t)][] = $m;
        if ($m > 0) { $avecHeure = true; }
    }
    foreach ($jours as $d => $l) { sort($l); $jours[$d] = $l; }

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

    // Jours de référence d'une date : mêmes jours de semaine, strictement avant aujourd'hui.
    $refs = function ($ts) use ($minuit) {
        $r = array();
        for ($k = 1; count($r) < ACT_REF && $k < 60; $k++) {
            $x = actDecale($ts, -7 * $k);
            if ($x < $minuit) { $r[] = actJour($x); }
        }
        return $r;
    };
    $moyenne = function ($dates, $jusqua = 1440) use ($nb) {
        if (!$dates) { return 0.0; }
        $s = 0; foreach ($dates as $d) { $s += $nb($d, $jusqua); }
        return $s / count($dates);
    };
    $attendu = function ($ts) use ($refs, $moyenne) { return $moyenne($refs($ts)); };

    // ── Aujourd'hui ──
    $refAuj = $refs($minuit);
    $reel = $nb($auj);
    $typAvant = $moyenne($refAuj, $M);
    $typTotal = $moyenne($refAuj);
    $rythme = 1.0;
    if ($avecHeure) {
        if ($typAvant >= 2) { $rythme = max(0.5, min(2.0, $reel / $typAvant)); }
        $prevJour = $reel + max(0, $typTotal - $typAvant) * $rythme;
    } else {
        $prevJour = max($reel, $typTotal);
    }
    $resteJour = $prevJour - $reel;

    // Somme des contrats entre deux minuits (inclus), et prévision des jours restants jusqu'à $fin.
    $somme = function ($deb, $fin) use ($nb) {
        $s = 0; for ($x = $deb; $x <= $fin; $x = actDecale($x, 1)) { $s += $nb(actJour($x)); } return $s;
    };
    $aVenir = function ($fin) use ($minuit, $attendu) {
        $s = 0.0; for ($x = actDecale($minuit, 1); $x <= $fin; $x = actDecale($x, 1)) { $s += $attendu($x); } return $s;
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
    $debAn = mktime(0, 0, 0, 1, 1, $an); $debAnN1 = mktime(0, 0, 0, 1, 1, $an - 1);

    $reelSem = $somme($lundi, $minuit);
    $reelMois = $somme($debMois, $minuit);
    $periodes = array(
        'jour' => array('reel' => $reel, 'prevision' => $prevJour,
            'n1Total' => $nb(actJour($jourN1)), 'n1Moment' => $nb(actJour($jourN1), $M), 'n1Date' => $jourN1),
        'semaine' => array('reel' => $reelSem, 'prevision' => $reelSem + $resteJour + $aVenir($dimanche),
            'n1Total' => $somme($lundiN1, actDecale($lundiN1, 6)), 'n1Moment' => $aDate($lundiN1, $jourN1), 'n1Date' => $lundiN1),
        'mois' => array('reel' => $reelMois, 'prevision' => $reelMois + $resteJour + $aVenir($finMois),
            'n1Total' => $somme($debMoisN1, mktime(0, 0, 0, $mois, $dimN1, $an - 1)), 'n1Moment' => $aDate($debMoisN1, $memeJourN1), 'n1Date' => $debMoisN1),
        'annee' => array('reel' => $somme($debAn, $minuit), 'prevision' => null,
            'n1Total' => $somme($debAnN1, mktime(0, 0, 0, 12, 31, $an - 1)), 'n1Moment' => $aDate($debAnN1, mktime(0, 0, 0, $mois, min((int) date('j', $now), $dimN1), $an - 1)), 'n1Date' => $debAnN1),
    );

    // ── Graphique « aujourd'hui heure par heure » (cumul, axe en heures décimales) ──
    $hNow = $M / 60;
    $heures = array('reel' => array(), 'prevision' => array(), 'habituel' => array(), 'n1' => array());
    for ($h = 0; $h <= 24; $h++) {
        $lim = $h * 60 - 1; // contrats passés avant h:00
        $heures['habituel'][] = array('x' => $h, 'y' => round($moyenne($refAuj, $lim), 1));
        $heures['n1'][] = array('x' => $h, 'y' => $nb(actJour($jourN1), $lim));
        if ($h <= $hNow) { $heures['reel'][] = array('x' => $h, 'y' => $nb($auj, $lim)); }
        elseif ($avecHeure) { $heures['prevision'][] = array('x' => $h, 'y' => round($reel + max(0, $moyenne($refAuj, $lim) - $typAvant) * $rythme, 1)); }
    }
    $heures['reel'][] = array('x' => round($hNow, 2), 'y' => $reel);
    array_unshift($heures['prevision'], array('x' => round($hNow, 2), 'y' => $reel));

    // ── Graphique « ce mois-ci jour par jour » (cumul) ──
    $jNow = (int) date('j', $now); $dim = (int) date('t', $now);
    $moisG = array('labels' => array(), 'reel' => array(), 'prevision' => array(), 'n1' => array());
    $cum = 0; $cumN1 = 0; $cumPrev = null;
    for ($j = 1; $j <= max($dim, $dimN1); $j++) {
        $moisG['labels'][] = $j;
        if ($j <= $dim) {
            $ts = mktime(0, 0, 0, $mois, $j, $an);
            if ($j < $jNow) { $cum += $nb(actJour($ts)); $moisG['reel'][] = $cum; $moisG['prevision'][] = ($j === $jNow - 1) ? $cum : null; }
            elseif ($j === $jNow) { $moisG['reel'][] = $cum + $reel; $cumPrev = $cum + $prevJour; $moisG['prevision'][] = round($cumPrev, 1); }
            else { $moisG['reel'][] = null; $cumPrev += $attendu($ts); $moisG['prevision'][] = round($cumPrev, 1); }
        } else { $moisG['reel'][] = null; $moisG['prevision'][] = null; }
        if ($j <= $dimN1) { $cumN1 += $nb(actJour(mktime(0, 0, 0, $mois, $j, $an - 1))); $moisG['n1'][] = $cumN1; }
        else { $moisG['n1'][] = null; }
    }

    // Totaux par mois, année en cours et année précédente (pour les parts de marché).
    $parMoisN = array_fill(1, 12, 0); $parMoisN1 = array_fill(1, 12, 0);
    foreach ($jours as $d => $l) {
        $y = (int) substr($d, 0, 4); $mm = (int) substr($d, 5, 2);
        if ($y === $an) { $parMoisN[$mm] += count($l); } elseif ($y === $an - 1) { $parMoisN1[$mm] += count($l); }
    }

    return array('periodes' => $periodes, 'avecHeure' => $avecHeure, 'rythme' => $rythme,
                 'typTotal' => $typTotal, 'refsAuj' => $refAuj, 'heures' => $heures, 'mois' => $moisG,
                 'parMoisN' => $parMoisN, 'parMoisN1' => $parMoisN1);
}

<?php
/**
 * Calculs métier partagés (index.php, diag_prevision.php). Compatibles PHP 5.6 / 7.2.
 */
if (isset($_SERVER['SCRIPT_FILENAME']) && basename($_SERVER['SCRIPT_FILENAME']) === 'calculs.php') { http_response_code(403); exit; }

if (!function_exists('num')) {
    /** Nombre JLASSURE (texte « 1 234,56 » ou « 1234.56 ») → float. */
    function num($v) { return (float) str_replace(array(' ', ','), array('', '.'), (string) $v); }
}
if (!function_exists('catCam')) {
    /** Catégories véhicule soumises à la règle "1 € camion" en marque blanche. */
    function catCam($c) { return in_array((string) $c, array('TCP', 'CAM3', 'CAM4', 'REM2', 'REM3', 'TRA'), true); }
}
if (!function_exists('retroLigne')) {
    /** Rétro d'une ligne garantie + règlement, en deux parts : array(commission RC DR, honoraires) (même calcul que le bordereau). */
    function retroDetail($r, $mb) {
        $montant = num($r['note3']); if ($r['etat'] === 'A' || $r['etat'] === 'R') { $montant = 0; }
        $prime_esc = num($r['pa']); $pv = $prime_esc + num($r['r_marge']) + num($r['r_hono']);
        if ($mb == 1) { $base = catCam($r['categorie']) ? ($pv - 1) : $pv; $rcdr = round(($base - $prime_esc) * 0.4764, 2); $hono = round(num($r['id_lb2']), 2); }
        else          { $rcdr = round($montant - $pv - num($r['prix_assitance']) - num($r['prix_pj']), 2); $hono = 0; }
        return array(max(0, $rcdr), max(0, $hono));
    }
    /** Rétro totale d'une ligne (production, bordereau, prévisionnel). */
    function retroLigne($r, $mb) { $d = retroDetail($r, $mb); return $d[0] + $d[1]; }
}

/** Mois de référence des dépenses : les 6 derniers mois complets relevés par Qonto (array(année, mois, dépenses)). */
function pvMoisDepenses($depP, $depN, $an, $mc) {
    $ref = array();
    for ($m = 1; $m <= 12; $m++) { $ref[] = array($an - 1, $m, $depP[$m - 1]); }
    for ($m = 1; $m < $mc; $m++) { $ref[] = array($an, $m, $depN[$m - 1]); }
    while ($ref && !($ref[0][2] > 0)) { array_shift($ref); } // avant les premiers relevés Qonto
    return array_slice($ref, -6);
}

/** Part des dépenses de ces mois tombée après le jour $jc du mois (loyer, abonnements… ne sont pas uniformes). */
function pvPartDepensesApres($tx, $ref, $jc) {
    $cles = array(); $total = 0.0; $apres = 0.0;
    foreach ($ref as $x) { $cles[sprintf('%04d-%02d', $x[0], $x[1])] = 1; $total += $x[2]; }
    foreach ($tx as $t) {
        if ($t['interne'] || $t['sens'] !== 'debit' || !isset($cles[substr($t['date'], 0, 7)])) { continue; }
        if ((int) substr($t['date'], 8, 2) > $jc) { $apres += $t['montant']; }
    }
    return $total > 0 ? $apres / $total : null;
}

/**
 * Décalage d'encaissement de la rétro : encaissements du mois t ≈ k × rétro du mois t − L (L = 0, 1 ou 2),
 * k par moindres carrés (droite passant par 0) sur les mois complets relevés par Qonto où il y avait de la rétro ;
 * on garde le L de plus petite erreur quadratique moyenne. Séries sur 24 mois (index 0 = janvier N-1), $mc = mois en cours.
 * 'fiable' : au moins 4 mois et R² ≥ 0,5 (sinon les encaissements ne suivent pas la rétro : autres recettes, retards…).
 */
function pvDecalageEncaissement($R, $E, $D, $mc) {
    $premier = 0; while ($premier < 24 && !($D[$premier] > 0) && !($E[$premier] > 0)) { $premier++; }
    $dernier = 12 + $mc - 2; // dernier mois complet
    $meilleur = null;
    for ($L = 0; $L <= 2; $L++) {
        $ser = 0.0; $srr = 0.0; $paires = array();
        for ($t = max($premier, $L); $t <= $dernier; $t++) {
            if (!($R[$t - $L] > 0)) { continue; } // mois sans rétro : rien à encaisser au titre de JLASSURE
            $paires[] = array($E[$t], $R[$t - $L]); $ser += $E[$t] * $R[$t - $L]; $srr += $R[$t - $L] * $R[$t - $L];
        }
        if (count($paires) < 4 || $srr <= 0) { continue; }
        $k = $ser / $srr; $sse = 0.0; $me = 0.0;
        foreach ($paires as $pr) { $sse += ($pr[0] - $k * $pr[1]) * ($pr[0] - $k * $pr[1]); $me += $pr[0]; }
        $me /= count($paires); $sst = 0.0; foreach ($paires as $pr) { $sst += ($pr[0] - $me) * ($pr[0] - $me); }
        if ($k > 0 && ($meilleur === null || $sse / count($paires) < $meilleur['eqm'])) {
            $meilleur = array('L' => $L, 'k' => $k, 'n' => count($paires), 'eqm' => $sse / count($paires), 'r2' => $sst > 0 ? 1 - $sse / $sst : null);
        }
    }
    if ($meilleur !== null) { $meilleur['fiable'] = $meilleur['r2'] !== null && $meilleur['r2'] >= 0.5; }
    return $meilleur;
}

/**
 * Contrats (num_contrat renseigné, tous statuts : comme la Production) des apporteurs $ids, du $debut à aujourd'hui :
 * rétro par mois de l'année $an et de l'année précédente, et contrat par contrat array(horodatage, rétro).
 */
function pvContrats($pdo, $ids, $apMap, $debut, $now, $an) {
    $out = array('retroN' => array_fill(0, 12, 0.0), 'retroP' => array_fill(0, 12, 0.0), 'parContrat' => array());
    if (!$ids) { return $out; }
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("SELECT g.id AS gid, g.id_app, g.date_demande AS dd, DATE(g.date_demande) AS d, g.prix_assitance, g.prix_pj, g.id_lb2,
                                r.note3, r.pa, r.marge AS r_marge, r.honoraire AS r_hono, r.etat, v.categorie AS categorie
                         FROM jl_garantie g
                         JOIN jl_reglement r ON r.id_garantie = g.id
                         LEFT JOIN jl_vehicule v ON v.id = g.id_vehi
                         WHERE g.id_app IN ($in) AND g.num_contrat <> '' AND DATE(g.date_demande) BETWEEN ? AND ?");
    $p = $ids; $p[] = date('Y-m-d', $debut); $p[] = date('Y-m-d', $now);
    $st->execute($p);
    foreach ($st->fetchAll() as $r) {
        $mb = isset($apMap[(int) $r['id_app']]) ? $apMap[(int) $r['id_app']]['mb'] : 0;
        $rl = retroLigne($r, $mb); $y = (int) substr($r['d'], 0, 4);
        if ($y === $an || $y === $an - 1) { $out[$y === $an ? 'retroN' : 'retroP'][(int) substr($r['d'], 5, 2) - 1] += $rl; }
        $t = strtotime($r['dd']);
        if ($t && $t <= $now) {
            $g = (int) $r['gid'];
            if (!isset($out['parContrat'][$g])) { $out['parContrat'][$g] = array($t, 0.0); }
            $out['parContrat'][$g][1] += $rl;
        }
    }
    return $out;
}

/**
 * Prévisionnel : contrats à venir d'ici le 31/12 mois par mois (espérances, covariances calibrées, prevision.php)
 * et rétro par contrat (moyenne, écart-type, effectif) sur les 12 dernières semaines. array('ok' => false) si trop peu d'historique.
 */
function pvStatistiques($parContrat, $saison, $debutDonnees, $now, $cacheCal) {
    $minuit = mktime(0, 0, 0, (int) date('n', $now), (int) date('j', $now), (int) date('Y', $now));
    $minutes = array(); $avecHeure = false; $recents = array();
    foreach ($parContrat as $c) {
        $mn = (int) date('G', $c[0]) * 60 + (int) date('i', $c[0]);
        $minutes[date('Y-m-d', $c[0])][] = $mn; if ($mn > 0) { $avecHeure = true; }
        if ($c[0] >= prevDecale($minuit, -PREV_FENETRE)) { $recents[] = $c[1]; }
    }
    $comptes = array(); foreach ($minutes as $d => $l) { sort($l); $minutes[$d] = $l; $comptes[$d] = count($l); }
    $mod = prevModele($comptes, $minuit, $debutDonnees, $saison);
    $nr = count($recents);
    if (!$mod['ok'] || $nr < 10) { return array('ok' => false, 'jours' => $mod['jours'], 'nr' => $nr); }
    $cal = prevCalibration($comptes, $minuit, $debutDonnees, $saison, $cacheCal);
    $ec = prevJourEnCours($mod, $minutes, $minuit, (int) date('G', $now) * 60 + (int) date('i', $now), $avecHeure);
    $mens = prevMensuel($mod, $ec, $minuit, $cal);
    $rm = array_sum($recents) / $nr; $s2 = 0.0;
    foreach ($recents as $v) { $s2 += ($v - $rm) * ($v - $rm); }
    return array('ok' => true, 'nMoy' => $mens['moy'], 'nCov' => $mens['cov'], 'r' => $rm, 'sr' => sqrt($s2 / max(1, $nr - 1)), 'nr' => $nr,
                 'kappa' => $mens['kappa'], 'jours' => $mod['jours'], 'modele' => $mod, 'calibration' => $cal);
}

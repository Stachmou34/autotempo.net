<?php
/**
 * Moteur de prévision statistique — fonctions pures, compatibles PHP 5.6 / 7.2.
 *
 * 1. Modèle journalier : régression de Poisson log-linéaire (quasi-Poisson), ajustée par IRLS
 *      log E[N_t] = o_t + β0 + β1·τ_t + Σ δ_k·[jour(t) = k]
 *    - δ_k : effet du jour de la semaine (lundi = référence) ;
 *    - τ_t : tendance, en semaines ; dans le futur elle est amortie (Gardner & McKenzie) :
 *            τ(h) = ψ(1 − ψ^h) / (1 − ψ) / 7, ψ = 0,98 par jour ; gardée seulement si |β1 / σ(β1)| ≥ 2 ;
 *    - o_t : saisonnalité annuelle (offset) = log du niveau de l'an dernier à la même période
 *            (moyenne mobile centrée sur 7 jours, il y a 364 jours) rapporté à son niveau moyen sur la fenêtre.
 *    Variance : Var(N_t) = φ·μ_t (φ = surdispersion de Pearson, ≥ 1), plus l'incertitude des paramètres
 *    par la méthode delta : Var(Σ μ) ≈ gᵀ·Cov(β)·g avec g = Σ μ_t·x_t.
 * 2. Journée en cours : mise à jour bayésienne Gamma–Poisson. A priori Λ ~ Gamma(a, b) de moyenne μ et de
 *    variance Var(N) − μ ; on observe x contrats alors que la part p(h) de la journée est habituellement écoulée :
 *    Λ | x ~ Gamma(a + x, b + p) ; le reste R suit une binomiale négative :
 *      E[R] = (1 − p)(a + x)/(b + p),  Var[R] = E[R] + (1 − p)²(a + x)/(b + p)².
 * 3. Fourchettes à 80 % : quantiles 10 % et 90 % d'une binomiale négative de même moyenne et même variance.
 * 4. Calibration : la variance du modèle est multipliée par κ(h)², κ = √(moyenne des erreurs standardisées²)
 *    mesurée sur les prévisions qu'il aurait faites aux 20 origines hebdomadaires précédentes (κ ≥ 1, jamais rétrécie),
 *    pour 1 jour, 7 jours et 28 jours d'horizon (interpolée entre les deux).
 */
if (isset($_SERVER['SCRIPT_FILENAME']) && basename($_SERVER['SCRIPT_FILENAME']) === 'prevision.php') { http_response_code(403); exit; }

define('PREV_FENETRE', 84);           // jours d'ajustement (12 semaines)
define('PREV_MIN_JOURS', 21);         // en dessous : historique insuffisant
define('PREV_PSI', 0.98);             // amortissement journalier de la tendance
define('PREV_Z80', 1.2815515655446004); // quantile 90 % de la loi normale → intervalle central à 80 %
define('PREV_CAL_DE', 5);             // calibration : origines de 5 à 24 semaines en arrière
define('PREV_CAL_A', 24);             // (les 4 dernières semaines restent réservées au contrôle de précision)
// Historique à charger : fenêtre + validation glissante (4 sem.) + calibration (24 sem.) + an dernier ± 3 jours.
define('PREV_HISTORIQUE', PREV_FENETRE + 28 + 7 * PREV_CAL_A + 368);

function prevDecale($ts, $jours) {
    return mktime((int) date('G', $ts), (int) date('i', $ts), (int) date('s', $ts),
                  (int) date('n', $ts), (int) date('j', $ts) + $jours, (int) date('Y', $ts));
}
/** Écart en jours calendaires entre deux minuits (sûr aux changements d'heure). */
function prevEcart($de, $a) { return (int) round(($a - $de) / 86400); }

/** Résout A·x = b (élimination de Gauss, pivot partiel). null si la matrice est singulière. */
function prevResoudre($A, $b) {
    $n = count($b);
    for ($i = 0; $i < $n; $i++) { $A[$i][] = $b[$i]; }
    for ($c = 0; $c < $n; $c++) {
        $piv = $c;
        for ($r = $c + 1; $r < $n; $r++) { if (abs($A[$r][$c]) > abs($A[$piv][$c])) { $piv = $r; } }
        if (abs($A[$piv][$c]) < 1e-12) { return null; }
        if ($piv !== $c) { $t = $A[$c]; $A[$c] = $A[$piv]; $A[$piv] = $t; }
        for ($r = 0; $r < $n; $r++) {
            if ($r === $c) { continue; }
            $f = $A[$r][$c] / $A[$c][$c];
            if ($f == 0) { continue; }
            for ($k = $c; $k <= $n; $k++) { $A[$r][$k] -= $f * $A[$c][$k]; }
        }
    }
    $x = array();
    for ($i = 0; $i < $n; $i++) { $x[] = $A[$i][$n] / $A[$i][$i]; }
    return $x;
}
function prevInverse($A) {
    $n = count($A); $inv = array_fill(0, $n, array_fill(0, $n, 0.0));
    for ($j = 0; $j < $n; $j++) {
        $e = array_fill(0, $n, 0.0); $e[$j] = 1.0;
        $col = prevResoudre($A, $e);
        if ($col === null) { return null; }
        for ($i = 0; $i < $n; $i++) { $inv[$i][$j] = $col[$i]; }
    }
    return $inv;
}
function prevProduit($u, $v) { $s = 0.0; foreach ($u as $i => $x) { $s += $x * $v[$i]; } return $s; }
/** Forme quadratique gᵀ·C·g. */
function prevQuad($g, $C) { return prevBilin($g, $g, $C); }
/** Forme bilinéaire uᵀ·C·v (covariance entre deux combinaisons des paramètres). */
function prevBilin($u, $v, $C) { $s = 0.0; foreach ($u as $i => $ui) { foreach ($v as $j => $vj) { $s += $ui * $C[$i][$j] * $vj; } } return $s; }

/**
 * Régression de Poisson par moindres carrés repondérés itérés (IRLS).
 * $X : lignes de covariables, $y : comptages, $off : offsets. Renvoie beta, cov (= φ·(XᵀWX)⁻¹), phi, mu.
 */
function prevPoisson($X, $y, $off) {
    $n = count($y); $p = count($X[0]);
    $moy = array_sum($y) / $n; $moyOff = array_sum($off) / $n;
    $beta = array_fill(0, $p, 0.0); $beta[0] = log(max($moy, 0.05)) - $moyOff;
    $XtWX = null;
    for ($it = 0; $it < 50; $it++) {
        $XtWX = array_fill(0, $p, array_fill(0, $p, 0.0)); $XtWz = array_fill(0, $p, 0.0);
        for ($i = 0; $i < $n; $i++) {
            $eta = $off[$i] + prevProduit($X[$i], $beta);
            $mu = exp(max(-30, min(30, $eta)));
            $z = $eta - $off[$i] + ($y[$i] - $mu) / $mu;   // réponse de travail
            for ($a = 0; $a < $p; $a++) {
                $XtWz[$a] += $X[$i][$a] * $mu * $z;
                for ($b = $a; $b < $p; $b++) { $XtWX[$a][$b] += $X[$i][$a] * $mu * $X[$i][$b]; }
            }
        }
        for ($a = 0; $a < $p; $a++) { for ($b = 0; $b < $a; $b++) { $XtWX[$a][$b] = $XtWX[$b][$a]; } $XtWX[$a][$a] += 1e-9; }
        $nouv = prevResoudre($XtWX, $XtWz);
        if ($nouv === null) { return null; }
        $delta = 0.0; foreach ($nouv as $k => $v) { $delta = max($delta, abs($v - $beta[$k])); }
        $beta = $nouv;
        if ($delta < 1e-9) { break; }
    }
    $mus = array(); $pearson = 0.0;
    for ($i = 0; $i < $n; $i++) {
        $mu = exp(max(-30, min(30, $off[$i] + prevProduit($X[$i], $beta))));
        $mus[] = $mu; $pearson += ($y[$i] - $mu) * ($y[$i] - $mu) / $mu;
    }
    $phi = max(1.0, $pearson / max(1, $n - $p));
    $inv = prevInverse($XtWX);
    if ($inv === null) { return null; }
    foreach ($inv as $a => $ligne) { foreach ($ligne as $b => $v) { $inv[$a][$b] = $v * $phi; } }
    return array('beta' => $beta, 'cov' => $inv, 'phi' => $phi, 'mu' => $mus);
}

/**
 * Ajuste le modèle journalier. $comptes : 'Y-m-d' => nombre (jours complets) ; $minuit : aujourd'hui 00:00
 * (seuls les jours strictement antérieurs servent) ; $debutDonnees : premier jour chargé ;
 * $saison : série dont le niveau de l'an dernier sert de saisonnalité (par défaut $comptes).
 *
 * Choix de la tendance : gardée seulement si elle est significative (|t| ≥ 2) ET si elle prévoit mieux,
 * en validation glissante, la semaine suivant chacune des 4 dernières origines hebdomadaires
 * (sinon une hausse passagère serait prolongée à tort).
 * Effet semaine AR(1) : N_t ~ μ_t·(1 + L_k), k = bloc de 7 jours contenant t (k = 0 : semaine finissant hier),
 * Var(L) = σ²_L, Corr(L_k, L_l) = ρ^|k−l|. Estimation par la méthode des moments sur les résidus hebdomadaires :
 *   σ²_L = Σ_s [(Y_s − μ_s)² − φ·μ_s] / Σ_s μ_s²,  ρ = moyenne(r_s·r_s+1) / σ²_L  (r_s = (Y_s − μ_s)/μ_s).
 * Prévision (meilleur prédicteur linéaire) : L̂_0 = r_0·σ²_L/(σ²_L + φ/μ_0), E[L_k] = ρ^k·L̂_0,
 *   Cov(L_k, L_l | données) = σ²_L·(ρ^|k−l| − ρ^(k+l)) + ρ^(k+l)·Var(L_0 | données).
 */
function prevModele($comptes, $minuit, $debutDonnees, $saison = null) {
    if ($saison === null) { $saison = $comptes; }
    $m = array('ok' => false, 'minuit' => $minuit, 'jours' => 0, 'phi' => 1.0, 'niveau' => null, 'tendance' => null, 't' => null,
               'saison' => false, 'beta' => null, 'cov' => null, 'avecTendance' => false, 'validation' => null);
    // Jours d'ajustement pour une origine $o : la fenêtre avant $o, à partir du premier jour d'activité.
    $joursAvant = function ($o) use ($comptes) {
        $fin = prevDecale($o, -1); $premier = null;
        for ($x = prevDecale($o, -PREV_FENETRE); $x <= $fin; $x = prevDecale($x, 1)) { if (!empty($comptes[date('Y-m-d', $x)])) { $premier = $x; break; } }
        $l = array(); if ($premier !== null) { for ($x = $premier; $x <= $fin; $x = prevDecale($x, 1)) { $l[] = $x; } }
        return $l;
    };
    $jours = $joursAvant($minuit);
    $m['jours'] = count($jours);
    if (count($jours) < PREV_MIN_JOURS) { return $m; }

    // Saisonnalité annuelle : niveau lissé de l'an dernier (moyenne des 7 jours centrés il y a 52 semaines).
    $niveauN1 = function ($ts) use ($saison, $debutDonnees) {
        $s = 0;
        for ($k = -3; $k <= 3; $k++) {
            $x = prevDecale($ts, -364 + $k);
            if ($x < $debutDonnees) { return null; }
            $d = date('Y-m-d', $x); $s += isset($saison[$d]) ? $saison[$d] : 0;
        }
        return $s / 7;
    };
    $ref = 0.0; $complet = true;
    foreach ($jours as $x) { $c = $niveauN1($x); if ($c === null) { $complet = false; break; } $ref += $c; }
    if ($complet) {
        $ref /= count($jours);
        if ($ref >= 2) { $m['saison'] = true; $m['saisonRef'] = $ref; $m['niveauN1'] = $niveauN1; }
    }

    $avec = prevAjuste($m, $comptes, $jours, $minuit, true);
    $sans = prevAjuste($m, $comptes, $jours, $minuit, false);
    if ($sans === null) { return $m; }
    $choix = $sans;
    if ($avec !== null && abs($avec['t']) >= 2) {
        $eA = 0.0; $eS = 0.0; $n = 0;
        for ($k = 4; $k >= 1; $k--) {
            $o = prevDecale($minuit, -7 * $k);
            $jo = $joursAvant($o);
            if (count($jo) < PREV_MIN_JOURS) { continue; }
            $ma = prevAjuste($m, $comptes, $jo, $o, true); $ms = prevAjuste($m, $comptes, $jo, $o, false);
            if ($ma === null || $ms === null) { continue; }
            $y = 0; $ua = 0.0; $us = 0.0;
            for ($i = 0; $i < 7; $i++) {
                $x = prevDecale($o, $i); $d = date('Y-m-d', $x);
                $y += isset($comptes[$d]) ? $comptes[$d] : 0; $ua += prevMu($ma, $x); $us += prevMu($ms, $x);
            }
            $eA += ($ua - $y) * ($ua - $y); $eS += ($us - $y) * ($us - $y); $n++;
        }
        $m['validation'] = array('origines' => $n, 'eqmAvec' => $n ? $eA / $n : null, 'eqmSans' => $n ? $eS / $n : null);
        // Sans assez d'origines pour valider, on n'accepte qu'une tendance très nette (|t| ≥ 3).
        if ($n >= 2 ? $eA < $eS : abs($avec['t']) >= 3) { $choix = $avec; }
    }
    $choix['validation'] = $m['validation'];
    if ($avec !== null) { $choix['t'] = $avec['t']; }

    // Effet semaine AR(1), sur les blocs de 7 jours complets en remontant depuis hier.
    $S = (int) floor(count($jours) / 7); $bl = array(); $num = 0.0; $den = 0.0;
    for ($w = 0; $w < $S; $w++) {
        $y = 0; $u = 0.0;
        for ($i = 1; $i <= 7; $i++) { $x = prevDecale($minuit, -7 * $w - $i); $d = date('Y-m-d', $x); $y += isset($comptes[$d]) ? $comptes[$d] : 0; $u += prevMu($choix, $x); }
        $bl[$w] = array($y, $u);
        if ($u > 0) { $num += ($y - $u) * ($y - $u) - $choix['phi'] * $u; $den += $u * $u; }
    }
    $s2 = ($S >= 4 && $den > 0) ? max(0.0, $num / $den) : 0.0;
    $rho = 0.0; $L0 = 0.0; $v0 = $s2; $r0 = null;
    if ($s2 > 0) {
        $c = 0.0; $nc = 0;
        for ($w = 0; $w + 1 < $S; $w++) { if ($bl[$w][1] > 0 && $bl[$w + 1][1] > 0) { $c += ($bl[$w][0] / $bl[$w][1] - 1) * ($bl[$w + 1][0] / $bl[$w + 1][1] - 1); $nc++; } }
        $rho = $nc ? max(0.0, min(0.9, $c / $nc / $s2)) : 0.0;
        if ($bl[0][1] > 0) {
            $bruit = $choix['phi'] / $bl[0][1]; $r0 = $bl[0][0] / $bl[0][1] - 1;
            $L0 = $r0 * $s2 / ($s2 + $bruit); $v0 = $s2 * $bruit / ($s2 + $bruit);
        }
    }
    $choix['niveau'] = array('s2' => $s2, 'rho' => $rho, 'L0' => $L0, 'v0' => $v0, 'r0' => $r0);
    return $choix;
}

/** Ajuste la régression de Poisson sur $jours, la tendance étant centrée sur $minuit. null si impossible. */
function prevAjuste($base, $comptes, $jours, $minuit, $avecTendance) {
    $m = $base; $m['minuit'] = $minuit; $m['avecTendance'] = $avecTendance;
    $X = array(); $y = array(); $off = array();
    foreach ($jours as $x) {
        $o = prevOffset($m, $x);
        if ($o === null) { return null; } // niveau de l'an dernier inconnu pour ce jour
        $d = date('Y-m-d', $x);
        $X[] = prevX($m, $x); $y[] = isset($comptes[$d]) ? $comptes[$d] : 0; $off[] = $o;
    }
    $r = prevPoisson($X, $y, $off);
    if ($r === null) { return null; }
    $m['beta'] = $r['beta']; $m['cov'] = $r['cov']; $m['phi'] = $r['phi']; $m['niveau'] = null; $m['ok'] = true;
    $m['t'] = $avecTendance ? $r['beta'][1] / sqrt(max($r['cov'][1][1], 1e-12)) : null;
    $m['tendance'] = $avecTendance ? exp($r['beta'][1]) - 1 : null;
    return $m;
}

/** Bloc de 7 jours d'une date par rapport à l'origine du modèle : 0 dans le passé, 1 pour les 7 premiers jours, etc. */
function prevBloc($m, $ts) {
    $h = prevEcart($m['minuit'], mktime(0, 0, 0, (int) date('n', $ts), (int) date('j', $ts), (int) date('Y', $ts)));
    return $h < 0 ? 0 : (int) floor($h / 7) + 1;
}
/** Covariance des effets semaine L_k et L_l (k, l ≥ 1) sachant les données. */
function prevCovNiveau($m, $k, $l) {
    $n = $m['niveau'];
    if (empty($n) || $n['s2'] <= 0 || $k < 1 || $l < 1) { return 0.0; }
    $r = $n['rho'];
    return $n['s2'] * (pow($r, abs($k - $l)) - pow($r, $k + $l)) + pow($r, $k + $l) * $n['v0'];
}
/** Variance du nombre de contrats d'un jour futur : aléa φ·μ + paramètres μ²·xᵀCx + effet semaine μ²·Var(L). */
function prevVarJour($m, $ts) {
    if (!$m['ok']) { return 0.0; }
    $u = prevMu($m, $ts); $k = prevBloc($m, $ts);
    return $m['phi'] * $u + $u * $u * (prevQuad(prevX($m, $ts), $m['cov']) + prevCovNiveau($m, $k, $k));
}

/** Covariables d'une date : constante, [tendance], jours mardi → dimanche. */
function prevX($m, $ts, $avecTendance = null) {
    if ($avecTendance === null) { $avecTendance = $m['avecTendance']; }
    $x = array(1.0);
    if ($avecTendance) {
        $h = prevEcart($m['minuit'], mktime(0, 0, 0, (int) date('n', $ts), (int) date('j', $ts), (int) date('Y', $ts)));
        $x[] = $h <= 0 ? $h / 7 : PREV_PSI * (1 - pow(PREV_PSI, $h)) / (1 - PREV_PSI) / 7; // tendance amortie
    }
    $dow = (int) date('N', $ts);
    for ($k = 2; $k <= 7; $k++) { $x[] = $dow === $k ? 1.0 : 0.0; }
    return $x;
}
/** Offset saisonnier d'une date (0 sans saisonnalité, null si le niveau de l'an dernier est inconnu). */
function prevOffset($m, $ts) {
    if (empty($m['saison'])) { return 0.0; }
    $c = call_user_func($m['niveauN1'], $ts);
    return $c === null ? null : log(($c + 0.5) / ($m['saisonRef'] + 0.5));
}
/** Espérance du nombre de contrats d'une date. */
function prevMu($m, $ts) {
    if (!$m['ok']) { return 0.0; }
    $o = prevOffset($m, $ts);
    $mu = exp(max(-30, min(30, ($o === null ? 0.0 : $o) + prevProduit(prevX($m, $ts), $m['beta']))));
    if (!empty($m['niveau']) && $m['niveau']['L0'] != 0) {
        $k = prevBloc($m, $ts);
        if ($k >= 1) { $mu *= max(0.05, 1 + pow($m['niveau']['rho'], $k) * $m['niveau']['L0']); } // E[1 + L_k]
    }
    return $mu;
}
/**
 * Somme sur une liste de jours : espérance, variance et gradient g = Σ μ_t·x_t.
 * Var = φ·Σ μ_t + gᵀ·Cov(β)·g + Σ_k Σ_l M_k·M_l·Cov(L_k, L_l)   (M_k = Σ μ_t du bloc k).
 * $jour (facultatif) : array('g' => ∂E[reste du jour]/∂β, 'poids' => ∂E[reste du jour]/∂L_1) pour ajouter
 * 2·Cov(reste du jour, somme) quand la somme suit la journée en cours.
 */
function prevSomme($m, $dates, $jour = null) {
    $mu = 0.0; $proc = 0.0; $g = null; $blocs = array();
    foreach ($dates as $ts) {
        $u = prevMu($m, $ts); $x = prevX($m, $ts); $k = prevBloc($m, $ts);
        $mu += $u; $proc += $m['phi'] * $u;
        if ($g === null) { $g = array_fill(0, count($x), 0.0); }
        foreach ($x as $i => $v) { $g[$i] += $u * $v; }
        $blocs[$k] = (isset($blocs[$k]) ? $blocs[$k] : 0.0) + $u;
    }
    if ($g === null || !$m['ok']) { return array('mu' => $mu, 'var' => $proc, 'proc' => $proc, 'g' => $g, 'blocs' => $blocs); }
    $var = $proc + prevQuad($g, $m['cov']);
    foreach ($blocs as $k => $Mk) { foreach ($blocs as $l => $Ml) { $var += $Mk * $Ml * prevCovNiveau($m, $k, $l); } }
    if ($jour !== null) {
        $cross = prevBilin($jour['g'], $g, $m['cov']);
        foreach ($blocs as $l => $Ml) { $cross += $jour['poids'] * $Ml * prevCovNiveau($m, 1, $l); }
        $var += 2 * $cross;
    }
    return array('mu' => $mu, 'var' => max(0.0, $var), 'proc' => $proc, 'g' => $g, 'blocs' => $blocs);
}

/**
 * Profil horaire : minutes de souscription (triées) des mêmes jours de semaine que $minuit sur la fenêtre,
 * ou de tous les jours s'il y en a moins de 30. $minutes : 'Y-m-d' => liste des minutes. null si pas d'heure.
 */
function prevProfil($minutes, $minuit, $avecHeure) {
    if (!$avecHeure) { return null; }
    $dow = (int) date('N', $minuit);
    $collecte = function ($memeJour) use ($minutes, $minuit, $dow) {
        $l = array();
        for ($k = 1; $k <= PREV_FENETRE; $k++) {
            $x = prevDecale($minuit, -$k);
            if ($memeJour && (int) date('N', $x) !== $dow) { continue; }
            $d = date('Y-m-d', $x);
            if (!empty($minutes[$d])) { foreach ($minutes[$d] as $mn) { $l[] = $mn; } }
        }
        return $l;
    };
    $l = $collecte(true);
    if (count($l) < 30) { $l = $collecte(false); }
    if (!$l) { return null; }
    sort($l);
    return $l;
}
/** Part de la journée habituellement écoulée à la minute $M (fonction de répartition empirique du profil). */
function prevPartProfil($profil, $M) {
    if ($profil === null) { return min(1.0, max(0.0, $M / 1440)); }
    $lo = 0; $hi = count($profil);
    while ($lo < $hi) { $mid = ($lo + $hi) >> 1; if ($profil[$mid] <= $M) { $lo = $mid + 1; } else { $hi = $mid; } }
    return $lo / count($profil);
}
function prevPart($minutes, $minuit, $M, $avecHeure) { return prevPartProfil(prevProfil($minutes, $minuit, $avecHeure), $M); }

/**
 * Mise à jour bayésienne Gamma–Poisson de la journée en cours.
 * 'sens' = ∂E[reste]/∂μ (sensibilité du reste à l'espérance du modèle, pour les covariances avec les jours suivants).
 */
function prevAujourdhui($x, $p, $mu, $varN) {
    $mu = max($mu, 0.01); $p = max(0.0, min(1.0, $p));
    $a = $varN > $mu * 1.000001 ? $mu * $mu / ($varN - $mu) : 1e6;
    $b = $a / $mu;
    $a2 = $a + $x; $b2 = $b + $p;
    $reste = (1 - $p) * $a2 / $b2;
    $var = $reste + (1 - $p) * (1 - $p) * $a2 / ($b2 * $b2);
    return array('reste' => $reste, 'var' => $var, 'total' => $x + $reste, 'lambda' => $a2 / $b2,
                 'sens' => (1 - $p) * $b / $b2, 'poidsObs' => $p / $b2);
}

/**
 * Journée en cours : contrats déjà faits, part habituelle de la journée écoulée, mise à jour bayésienne,
 * et sensibilités du reste du jour (pour ses covariances avec les jours suivants).
 * $minutes : 'Y-m-d' => minutes de souscription (contrats déjà passés uniquement) ; $M : minute actuelle.
 */
function prevJourEnCours($mod, $minutes, $minuit, $M, $avecHeure) {
    $d = date('Y-m-d', $minuit); $x = 0;
    if (isset($minutes[$d])) { foreach ($minutes[$d] as $mn) { if ($mn <= $M) { $x++; } } }
    $profil = prevProfil($minutes, $minuit, $avecHeure);
    $p = prevPartProfil($profil, $M);
    $mu0 = prevMu($mod, $minuit); $x0 = prevX($mod, $minuit);
    $bj = $mod['ok'] ? prevAujourdhui($x, $p, $mu0, prevVarJour($mod, $minuit))
                     : array('reste' => 0.0, 'var' => 0.0, 'sens' => 0.0, 'lambda' => 0.0, 'poidsObs' => 0.0, 'total' => $x);
    $g = array(); foreach ($x0 as $k => $v) { $g[$k] = $bj['sens'] * $mu0 * $v; }
    return array('x' => $x, 'p' => $p, 'mu0' => $mu0, 'x0' => $x0, 'profil' => $profil, 'bj' => $bj,
                 'jour' => array('g' => $g, 'poids' => $bj['sens'] * $mu0));
}

/**
 * Contrats encore à venir d'ici le 31 décembre, mois par mois (reste du jour compris dans le mois en cours) :
 * espérances et matrice de covariance 12 × 12 (mois passés à 0), calibrée par κ(horizon)².
 * Cov(m, m') = [Var(m ∪ m') − Var(m) − Var(m')] / 2 (paramètres, effet semaine et journée en cours communs).
 */
function prevMensuel($mod, $ec, $minuit, $cal) {
    $an = (int) date('Y', $minuit); $mc = (int) date('n', $minuit);
    $moy = array_fill(0, 12, 0.0); $cov = array_fill(0, 12, array_fill(0, 12, 0.0));
    if (!$mod['ok']) { return array('moy' => $moy, 'cov' => $cov, 'kappa' => 1.0); }
    $S = array();
    for ($m = $mc; $m <= 12; $m++) {
        $S[$m] = array();
        $j0 = $m === $mc ? (int) date('j', $minuit) + 1 : 1;
        for ($j = $j0; $j <= (int) date('t', mktime(0, 0, 0, $m, 1, $an)); $j++) { $S[$m][] = mktime(0, 0, 0, $m, $j, $an); }
    }
    $V = function ($mois) use ($S, $mod, $ec, $mc) {
        $dates = array(); foreach ($mois as $m) { $dates = array_merge($dates, $S[$m]); }
        $avecJour = in_array($mc, $mois, true);
        $v = $avecJour ? $ec['bj']['var'] : 0.0;
        if ($dates) { $sm = prevSomme($mod, $dates, $avecJour ? $ec['jour'] : null); $v += $sm['var']; }
        return $v;
    };
    $var = array();
    for ($m = $mc; $m <= 12; $m++) {
        $sm = $S[$m] ? prevSomme($mod, $S[$m]) : array('mu' => 0.0);
        $moy[$m - 1] = $sm['mu'] + ($m === $mc ? $ec['bj']['reste'] : 0.0);
        $var[$m] = $V(array($m)); $cov[$m - 1][$m - 1] = $var[$m];
    }
    for ($m = $mc; $m <= 12; $m++) {
        for ($n = $m + 1; $n <= 12; $n++) { $c = ($V(array($m, $n)) - $var[$m] - $var[$n]) / 2; $cov[$m - 1][$n - 1] = $c; $cov[$n - 1][$m - 1] = $c; }
    }
    $k = prevKappa($cal, prevEcart($minuit, mktime(0, 0, 0, 12, 31, $an)) + 1);
    foreach ($cov as $i => $l) { foreach ($l as $j => $v) { $cov[$i][$j] = $v * $k * $k; } }
    return array('moy' => $moy, 'cov' => $cov, 'kappa' => $k);
}

/** Intervalle à 80 % (approximation normale), borné par le minimum connu (déjà réalisé). */
function prevIntervalle($moy, $var, $min = 0) {
    $e = PREV_Z80 * sqrt(max(0, $var));
    return array(max($min, $moy - $e), $moy + $e);
}

/**
 * Fourchette à 80 % d'un nombre de contrats à venir, de moyenne $moy et de variance $var :
 * quantiles 10 % et 90 % d'une loi binomiale négative de mêmes moyenne et variance (Poisson si var ≤ moy),
 * calculés exactement jusqu'à une moyenne de 200, puis par l'approximation normale.
 */
function prevFourchette($moy, $var) {
    $moy = max(0.0, $moy); $var = max($var, $moy);
    if ($moy < 1e-9) { return array(0, 0); }
    if ($moy > 200) {
        $e = PREV_Z80 * sqrt($var);
        return array(max(0, (int) ceil($moy - $e - 0.5)), (int) floor($moy + $e + 0.5));
    }
    // P(0) puis récurrence P(n+1) = P(n)·q(n), en logarithmes (pas de sous-dépassement).
    if ($var > $moy * 1.000001) {
        $k = $moy * $moy / ($var - $moy); $pr = $moy / ($k + $moy);
        $logP = $k * log(1 - $pr);
        $rec = function ($n) use ($k, $pr) { return log(($n + $k) / ($n + 1) * $pr); };
    } else {
        $logP = -$moy;
        $rec = function ($n) use ($moy) { return log($moy / ($n + 1)); };
    }
    $F = 0.0; $bas = null;
    for ($n = 0; $n < 100000; $n++) {
        $F += exp($logP);
        if ($bas === null && $F >= 0.1) { $bas = $n; }
        if ($F >= 0.9) { return array($bas, $n); }
        $logP += $rec($n);
    }
    return array($bas === null ? 0 : $bas, $n);
}

/** Résumé lisible du modèle : effets des jours de semaine (lundi = 1), tendance, saisonnalité, surdispersion. */
function prevResume($m) {
    if (!$m['ok']) { return array('ok' => false, 'jours' => $m['jours']); }
    $i = $m['avecTendance'] ? 2 : 1;
    $sem = array(1 => 1.0);
    for ($k = 2; $k <= 7; $k++) { $sem[$k] = exp($m['beta'][$i + $k - 2]); }
    return array('ok' => true, 'jours' => $m['jours'], 'phi' => $m['phi'], 'niveau' => $m['niveau'], 'tendance' => $m['tendance'],
                 't' => $m['t'], 'validation' => $m['validation'], 'saison' => !empty($m['saison']), 'semaine' => $sem);
}

/**
 * Calibration empirique des fourchettes : pour chaque origine hebdomadaire de PREV_CAL_DE à PREV_CAL_A semaines
 * en arrière, on ajuste le modèle avec les seules données d'avant, puis on standardise ses erreurs
 * z = (réel − prévu) / σ_prévue sur 1 jour, 7 jours et 28 jours. κ = max(1, √moyenne(z²)).
 * $cache : chemin de fichier facultatif (le résultat ne change qu'une fois par jour).
 */
function prevCalibration($comptes, $minuit, $debutDonnees, $saison = null, $cache = null) {
    if ($cache && is_file($cache) && filemtime($cache) > time() - 86400) {
        $d = json_decode((string) file_get_contents($cache), true);
        if (is_array($d) && isset($d['minuit']) && $d['minuit'] == $minuit) { return $d; }
    }
    $z1 = array(); $z7 = array(); $z28 = array(); $limite = prevDecale($minuit, -7 * (PREV_CAL_DE - 1));
    for ($k = PREV_CAL_DE; $k <= PREV_CAL_A; $k++) {
        $o = prevDecale($minuit, -7 * $k);
        $m = prevModele($comptes, $o, $debutDonnees, $saison);
        if (!$m['ok']) { continue; }
        foreach (array(7, 28) as $h) {
            if (prevDecale($o, $h - 1) >= $limite) { continue; } // n'utiliser que des jours antérieurs au contrôle de précision
            $dates = array(); $y = 0;
            for ($i = 0; $i < $h; $i++) {
                $x = prevDecale($o, $i); $dates[] = $x; $d = date('Y-m-d', $x); $v = isset($comptes[$d]) ? $comptes[$d] : 0; $y += $v;
                if ($h === 7) { $vj = prevVarJour($m, $x); if ($vj > 0) { $z1[] = ($v - prevMu($m, $x)) / sqrt($vj); } }
            }
            $sm = prevSomme($m, $dates);
            if ($sm['var'] > 0) { $z = ($y - $sm['mu']) / sqrt($sm['var']); if ($h === 7) { $z7[] = $z; } else { $z28[] = $z; } }
        }
    }
    // κ = max(1, √moyenne(z²)) × t_0,9(ν)/z_0,9 : la variance étant estimée sur peu de fenêtres indépendantes
    // (ν = nombre de fenêtres sans recouvrement), le quantile de Student remplace celui de la loi normale.
    $kappa = function ($z, $min, $nu) {
        if (count($z) < $min) { return 1.0; }
        $s = 0.0; foreach ($z as $v) { $s += $v * $v; }
        return max(1.0, sqrt($s / count($z))) * prevStudent90($nu) / PREV_Z80;
    };
    $r = array('minuit' => $minuit, 'k1' => $kappa($z1, 30, count($z1)), 'k7' => $kappa($z7, 6, count($z7)),
               'k28' => $kappa($z28, 6, count($z28) * 7 / 28), 'n7' => count($z7), 'n28' => count($z28));
    if ($cache) {
        $dir = dirname($cache);
        if ((is_dir($dir) || @mkdir($dir, 0700, true)) && is_writable($dir)) {
            @file_put_contents($cache, json_encode($r), LOCK_EX); @chmod($cache, 0600);
            foreach ((array) glob($dir . '/*.json') as $vieux) { if (@filemtime($vieux) < time() - 3 * 86400) { @unlink($vieux); } }
        }
    }
    return $r;
}
/** Quantile 90 % de la loi de Student à ν degrés de liberté (développement de Cornish-Fisher, erreur < 0,2 % dès ν = 3). */
function prevStudent90($nu) {
    $z = PREV_Z80; $nu = max(2.0, (float) $nu);
    return $z + ($z * $z * $z + $z) / (4 * $nu) + (5 * pow($z, 5) + 16 * pow($z, 3) + 3 * $z) / (96 * $nu * $nu)
         + (3 * pow($z, 7) + 19 * pow($z, 5) + 17 * pow($z, 3) - 15 * $z) / (384 * pow($nu, 3));
}
/** Facteur κ(h) pour une somme de $h jours (interpolation linéaire entre 1, 7 et 28 jours). */
function prevKappa($cal, $h) {
    if (!$cal) { return 1.0; }
    if ($h <= 1) { return $cal['k1']; }
    if ($h <= 7) { return $cal['k1'] + ($cal['k7'] - $cal['k1']) * ($h - 1) / 6; }
    if ($h <= 28) { return $cal['k7'] + ($cal['k28'] - $cal['k7']) * ($h - 7) / 21; }
    return $cal['k28'];
}

/**
 * Précision mesurée : on ajuste le modèle comme il y a 28 jours, puis on compare ses prévisions
 * aux 4 semaines réellement observées depuis. Renvoie l'écart moyen absolu sur les totaux hebdomadaires (%)
 * et la part des jours tombés dans l'intervalle à 80 %.
 */
function prevPrecision($comptes, $minuit, $debutDonnees, $saison = null, $cal = null) {
    $coupe = prevDecale($minuit, -28);
    $m = prevModele($comptes, $coupe, $debutDonnees, $saison);
    if (!$m['ok']) { return null; }
    $ecarts = array(); $dans = 0; $n = 0; $dansSem = 0;
    for ($s = 0; $s < 4; $s++) {
        $reel = 0; $dates = array();
        for ($k = 0; $k < 7; $k++) {
            $x = prevDecale($coupe, 7 * $s + $k); $d = date('Y-m-d', $x); $dates[] = $x;
            $v = isset($comptes[$d]) ? $comptes[$d] : 0; $u = prevMu($m, $x);
            $reel += $v;
            $k1 = prevKappa($cal, 1); $f = prevFourchette($u, $k1 * $k1 * prevVarJour($m, $x));
            if ($v >= $f[0] && $v <= $f[1]) { $dans++; }
            $n++;
        }
        $sm = prevSomme($m, $dates);
        $k7 = prevKappa($cal, 7); $f = prevFourchette($sm['mu'], $k7 * $k7 * $sm['var']);
        if ($reel >= $f[0] && $reel <= $f[1]) { $dansSem++; }
        if ($reel > 0) { $ecarts[] = abs($sm['mu'] - $reel) / $reel; }
    }
    if (!$ecarts) { return null; }
    return array('ecart' => array_sum($ecarts) / count($ecarts), 'couverture' => $dans / $n, 'semainesDans' => $dansSem);
}

/**
 * Valeur d'une somme d'éléments par contrat (ex. la rétro) sur une liste de jours :
 * N contrats (modèle journalier : E[N] = $sm['mu'], Var(N) = $sm['var']) × valeur par contrat de moyenne r̄,
 * d'écart-type s_r, estimées sur n_r contrats. Variance composée + incertitude de r̄ :
 *   E = E[N]·r̄ ;  Var = r̄²·Var(N) + E[N]·s_r² + E[N]²·s_r²/n_r.
 */
function prevValeur($sm, $r, $sr, $nr) {
    return array('mu' => $sm['mu'] * $r, 'var' => $r * $r * $sm['var'] + $sm['mu'] * $sr * $sr + ($nr > 0 ? $sm['mu'] * $sm['mu'] * $sr * $sr / $nr : 0.0));
}

/**
 * Précision mesurée de la prévision mensuelle d'une valeur par contrat (rétro) :
 * pour chacun des $nb derniers mois complets, on se place le 1er du mois à 0 h, on ajuste le modèle avec les seules
 * données d'avant, on prévoit le mois entier (contrats × valeur moyenne des 12 semaines précédentes) et on compare au réel.
 * $contrats : liste de array(timestamp, valeur) ; $avecCal : fourchettes calibrées à chaque origine (plus long).
 */
function prevBacktestMensuel($contrats, $saison, $debutDonnees, $now, $nb = 6, $avecCal = false) {
    $comptes = array();
    foreach ($contrats as $c) { $d = date('Y-m-d', $c[0]); $comptes[$d] = (isset($comptes[$d]) ? $comptes[$d] : 0) + 1; }
    $out = array();
    for ($k = $nb; $k >= 1; $k--) {
        $o = mktime(0, 0, 0, (int) date('n', $now) - $k, 1, (int) date('Y', $now));
        $fin = mktime(0, 0, 0, (int) date('n', $o) + 1, 1, (int) date('Y', $o)); // 1er du mois suivant
        $m = prevModele($comptes, $o, $debutDonnees, $saison);
        if (!$m['ok']) { continue; }
        $vals = array(); $reel = 0.0; $nReel = 0; $debR = prevDecale($o, -PREV_FENETRE);
        foreach ($contrats as $c) {
            if ($c[0] >= $debR && $c[0] < $o) { $vals[] = $c[1]; }
            if ($c[0] >= $o && $c[0] < $fin) { $reel += $c[1]; $nReel++; }
        }
        $nr = count($vals);
        if ($nr < 10) { continue; }
        $r = array_sum($vals) / $nr; $s2 = 0.0; foreach ($vals as $v) { $s2 += ($v - $r) * ($v - $r); } $sr = sqrt($s2 / ($nr - 1));
        $dates = array(); for ($x = $o; $x < $fin; $x = prevDecale($x, 1)) { $dates[] = $x; }
        $sm = prevSomme($m, $dates);
        $kap = 1.0;
        if ($avecCal) { $kap = prevKappa(prevCalibration($comptes, $o, $debutDonnees, $saison), count($dates)); }
        $sm['var'] *= $kap * $kap;
        $v = prevValeur($sm, $r, $sr, $nr);
        $e = PREV_Z80 * sqrt($v['var']);
        $out[] = array('mois' => date('Y-m', $o), 'prevu' => $v['mu'], 'bas' => max(0, $v['mu'] - $e), 'haut' => $v['mu'] + $e, 'reel' => $reel,
                       'nPrevu' => $sm['mu'], 'nReel' => $nReel, 'r' => $r, 'kappa' => $kap);
    }
    return $out;
}

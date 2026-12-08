<?php
/**
 * Vérification de l'onglet Activité sur les vraies données — à lancer en ligne de commande sur le serveur :
 *     php diag_prevision.php
 * Recalcule les chiffres des onglets Activité et Prévisionnel (mêmes fonctions qu'index.php), les recoupe avec des
 * requêtes SQL indépendantes, puis affiche les modèles de prévision et leur précision mesurée. Lecture seule, aucun secret affiché.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
date_default_timezone_set('Europe/Paris');
error_reporting(E_ALL); ini_set('display_errors', '1');
require dirname(__FILE__) . '/calculs.php';
require dirname(__FILE__) . '/qonto.php';
require dirname(__FILE__) . '/activite.php';

$t0 = microtime(true);
$db = @parse_ini_file(dirname(__FILE__) . '/db.ini');
if (!$db) { fwrite(STDERR, "db.ini introuvable : lance la commande depuis le dossier du site.\n"); exit(1); }
$pdo = new PDO('mysql:host=' . (isset($db['host']) ? $db['host'] : 'localhost') . ';dbname=' . $db['base'] . ';charset=utf8', $db['user'], $db['pass']);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$f = function ($v, $d = 0) { return number_format($v, $d, ',', ' '); };
$ok = 0; $ko = 0;
$verif = function ($lib, $page, $sql) use (&$ok, &$ko, $f) {
    $bon = (int) round($page) === (int) $sql; $bon ? $ok++ : $ko++;
    $n = preg_match_all('/./u', $lib); // largeur en caractères (accents compris)
    printf("  %s%s page %8s   SQL %8s   %s\n", $lib, str_repeat(' ', max(1, 50 - $n)), $f($page), $f($sql), $bon ? 'OK' : '<<< ÉCART');
};

// Apporteurs MCJ (même recherche qu'index.php)
$st = $pdo->prepare("SELECT id, societe, nom, prenom, commentaire FROM jl_app WHERE (nom LIKE :q OR prenom LIKE :q OR societe LIKE :q) AND status <> 'B'");
$st->execute(array(':q' => '%REYNARD%'));
$ids = array(); $socs = array(); $apMap = array();
foreach ($st->fetchAll() as $a) {
    $ids[] = (int) $a['id']; $socs[] = $a['societe'] !== '' ? $a['societe'] : trim($a['nom'] . ' ' . $a['prenom']);
    $com = explode('|', (string) $a['commentaire']);
    $apMap[(int) $a['id']] = array('mb' => (isset($com[2]) && $com[2] == '1') ? 1 : 0);
}
$now = time();
echo "Vérification Activité — " . date('d/m/Y H:i', $now) . "\n";
echo "Apporteurs MCJ : " . count($ids) . " (" . implode(', ', array_unique($socs)) . ")\n\n";
if (!$ids) { exit(1); }

$debut = activiteDebut($now);
$in = implode(',', array_fill(0, count($ids), '?'));
$horo = function ($sql, $p) use ($pdo) { $st = $pdo->prepare($sql); $st->execute($p); $o = array(); foreach ($st->fetchAll() as $r) { $t = strtotime($r['d']); if ($t) { $o[] = $t; } } return $o; };
$p = $ids; $p[] = $debut;
$mcj = $horo("SELECT g.date_demande AS d FROM jl_garantie g WHERE g.id_app IN ($in) AND g.num_contrat <> '' AND g.status = 'V' AND g.date_demande >= ?", $p);
$gp = $horo("SELECT g.date_demande AS d FROM jl_garantie g INNER JOIN jl_app a ON a.id = g.id_app
             WHERE a.lettrage = 'GP' AND g.num_contrat <> '' AND g.status = 'V' AND g.date_demande >= ?", array($debut));
$G = activiteCalcul($gp, $now);
$A = activiteCalcul($mcj, $now, $G['comptes']);
printf("Contrats chargés depuis le %s : MCJ %s, iframeurs GP %s\n\n", date('d/m/Y', strtotime($debut)), $f(count($mcj)), $f(count($gp)));

// ── 1. Recoupements SQL ──
$cMcj = function ($de, $a) use ($pdo, $ids, $in) {
    $st = $pdo->prepare("SELECT COUNT(*) FROM jl_garantie g WHERE g.id_app IN ($in) AND g.num_contrat <> '' AND g.status = 'V' AND g.date_demande BETWEEN ? AND ?");
    $p = $ids; $p[] = $de; $p[] = $a; $st->execute($p); return (int) $st->fetchColumn();
};
$cGp = function ($de, $a) use ($pdo) {
    $st = $pdo->prepare("SELECT COUNT(*) FROM jl_garantie g INNER JOIN jl_app a ON a.id = g.id_app
                         WHERE a.lettrage = 'GP' AND g.num_contrat <> '' AND g.status = 'V' AND g.date_demande BETWEEN ? AND ?");
    $st->execute(array($de, $a)); return (int) $st->fetchColumn();
};
$maint = date('Y-m-d H:i:59', $now);
$lundi = date('Y-m-d', strtotime('monday this week', $now));
$bornes = array('jour' => date('Y-m-d 00:00:00', $now), 'semaine' => $lundi . ' 00:00:00', 'mois' => date('Y-m-01 00:00:00', $now), 'annee' => date('Y-01-01 00:00:00', $now));
echo "1. Réalisé : page contre requêtes SQL indépendantes\n";
$libK = array('jour' => "aujourd'hui", 'semaine' => 'semaine', 'mois' => 'mois', 'annee' => 'année');
foreach ($bornes as $k => $de) {
    $verif('MCJ ' . $libK[$k] . ' (depuis le ' . date('d/m', strtotime($de)) . ')', $A['periodes'][$k]['reel'], $cMcj($de, $maint));
    $verif('Iframeurs GP ' . $libK[$k], $G['periodes'][$k]['reel'], $cGp($de, $maint));
}
$jN1 = strtotime('-364 days', strtotime(date('Y-m-d', $now)));
$verif('GP il y a 52 semaines, même heure (' . date('d/m/Y', $jN1) . ')', $G['periodes']['jour']['n1Moment'], $cGp(date('Y-m-d 00:00:00', $jN1), date('Y-m-d', $jN1) . date(' H:i:59', $now)));
$lN1 = strtotime('-364 days', strtotime($lundi));
$verif('GP semaine il y a 52 semaines, même moment', $G['periodes']['semaine']['n1Moment'], $cGp(date('Y-m-d 00:00:00', $lN1), date('Y-m-d', $jN1) . date(' H:i:59', $now)));
$mN1 = mktime(0, 0, 0, (int) date('n', $now), 1, (int) date('Y', $now) - 1);
$jMN1 = mktime(0, 0, 0, (int) date('n', $now), min((int) date('j', $now), (int) date('t', $mN1)), (int) date('Y', $now) - 1);
$verif('GP même mois l\'an dernier, même moment', $G['periodes']['mois']['n1Moment'], $cGp(date('Y-m-d 00:00:00', $mN1), date('Y-m-d', $jMN1) . date(' H:i:59', $now)));
echo "\n";

// ── 2. Prévisions ──
echo "2. Prévisions (fourchette : 80 % de chances)\n";
foreach (array('MCJ' => $A, 'Iframeurs GP' => $G) as $qui => $X) {
    foreach (array('jour' => "aujourd'hui", 'semaine' => 'cette semaine', 'mois' => 'ce mois-ci', 'annee' => 'au 31 décembre') as $k => $lib) {
        $v = $X['periodes'][$k];
        $lib = $lib . str_repeat(' ', max(1, 16 - preg_match_all('/./u', $lib)));
        if ($v['prevision'] === null) { printf("  %-13s %s réalisé %6s, pas de prévision (historique insuffisant)\n", $qui, $lib, $f($v['reel'])); continue; }
        printf("  %-13s %s réalisé %6s → prévu %7s  (entre %s et %s)\n", $qui, $lib, $f($v['reel']), $f($v['prevision']), $f($v['fourchette'][0]), $f($v['fourchette'][1]));
    }
}
echo "\n";

// ── 3. Modèle et précision ──
$jC = array(1 => 'lun', 'mar', 'mer', 'jeu', 'ven', 'sam', 'dim');
echo "3. Modèle et précision mesurée\n";
foreach (array('MCJ' => $A, 'Iframeurs GP' => $G) as $qui => $X) {
    $m = $X['modele'];
    echo "  ── $qui\n";
    if (!$m['ok']) { echo "     historique insuffisant : " . $m['jours'] . " jours d'activité (il en faut " . PREV_MIN_JOURS . ")\n"; continue; }
    $sem = array(); foreach ($m['semaine'] as $d => $v) { $sem[] = $jC[$d] . ' ' . round($v * 100); }
    echo "     ajusté sur " . $m['jours'] . " jours · effet du jour (lundi = 100) : " . implode(' · ', $sem) . "\n";
    echo "     tendance : " . ($m['tendance'] === null ? 'non retenue' : ($m['tendance'] >= 0 ? '+' : '') . $f($m['tendance'] * 100, 1) . ' % / semaine')
       . ($m['t'] !== null ? ' (|t| = ' . $f(abs($m['t']), 1) . ')' : '')
       . ($m['validation'] && $m['validation']['origines'] ? ' · validation glissante : erreur² ' . $f($m['validation']['eqmAvec']) . ' avec, ' . $f($m['validation']['eqmSans']) . ' sans' : '') . "\n";
    echo "     saisonnalité : " . ($m['saison'] ? ($qui === 'MCJ' ? 'celle des iframeurs l\'an dernier' : 'celle de l\'an dernier') : 'non') . " · φ jour = " . $f($m['phi'], 2);
    $nv = $m['niveau'];
    echo ($nv && $nv['s2'] > 0 ? ' · semaines ± ' . $f(sqrt($nv['s2']) * 100) . ' %, ρ = ' . $f($nv['rho'], 2) : ' · pas d\'effet semaine') . "\n";
    $au = $m['aujourdhui'];
    echo "     aujourd'hui : modèle " . $f($au['mu'], 1) . ", " . $f($au['part'] * 100) . " % d'une journée habituelle passée, poids du réalisé " . $f($au['poidsObs'] * 100) . " %\n";
    $c = $m['calibration'];
    if ($c) { echo "     calibration sur " . $c['n7'] . " semaines : fourchettes × " . $f($c['k7'], 2) . " à 7 jours, × " . $f($c['k28'], 2) . " à 28 jours\n"; }
    $pr = $m['precision'];
    echo "     précision (4 dernières semaines prévues à l'aveugle) : " . ($pr === null ? 'historique insuffisant'
         : 'écart moyen ' . $f($pr['ecart'] * 100, 1) . ' % sur la semaine, ' . round($pr['couverture'] * 28) . '/28 jours et ' . $pr['semainesDans'] . '/4 semaines dans la fourchette') . "\n";
}
echo "\n";

// ── 4. Bloc « iframeurs l'an dernier » du mois en cours ──
$deb = date('Y-m-01', $now); $fin = date('Y-m-t', $now);
$debN1 = date('Y-m-d', actAnMoins1(strtotime($deb))); $finN1 = date('Y-m-d', actAnMoins1(strtotime($fin)));
$st = $pdo->prepare("SELECT g.date_demande AS d, g.id_app FROM jl_garantie g INNER JOIN jl_app a ON a.id = g.id_app
                     WHERE a.lettrage = 'GP' AND g.num_contrat <> '' AND g.status = 'V' AND DATE(g.date_demande) BETWEEN ? AND ?");
$st->execute(array($debN1, $finN1));
$n1 = array(); foreach ($st->fetchAll() as $r) { $t = strtotime($r['d']); if ($t) { $n1[] = array('t' => $t, 'app' => (int) $r['id_app']); } }
$per = $horo("SELECT g.date_demande AS d FROM jl_garantie g INNER JOIN jl_app a ON a.id = g.id_app
              WHERE a.lettrage = 'GP' AND g.num_contrat <> '' AND g.status = 'V' AND DATE(g.date_demande) BETWEEN ? AND ?", array($deb, $fin));
$IF = activiteIframeurs($n1, $per, array(), $deb, $fin, $now);
echo "4. Bloc « iframeurs l'an dernier » (" . date('d/m', strtotime($deb)) . " → " . date('d/m', strtotime($fin)) . ")\n";
$verif('l\'an dernier sur la période', $IF['totN1'], $cGp($debN1 . ' 00:00:00', $finN1 . ' 23:59:59'));
$verif('cette année jusqu\'à maintenant', $IF['totN'], $cGp($deb . ' 00:00:00', $maint));
$verif('l\'an dernier, mêmes dates et même heure', $IF['totN1ADate'], $cGp($debN1 . ' 00:00:00', date('Y-m-d', actAnMoins1($now)) . date(' H:i:59', $now)));


// ── 5. Prévisionnel ──
$an = (int) date('Y', $now); $mc = (int) date('n', $now); $jc = (int) date('j', $now); $jm = (int) date('t', $now);
$minuit = mktime(0, 0, 0, $mc, $jc, $an);
$debutPv = min(mktime(0, 0, 0, 1, 1, $an - 1), prevDecale($minuit, -(PREV_HISTORIQUE + 190)));
$ct = pvContrats($pdo, $ids, $apMap, $debutPv, $now, $an);
echo "\n5. Prévisionnel\n  Rétro réalisée par mois : règle du bordereau (PHP) contre la même règle réécrite en SQL\n";
$n = function ($c) { return "CAST(REPLACE(REPLACE(COALESCE($c, ''), ' ', ''), ',', '.') AS DECIMAL(14,4))"; };
$mbSql = "((LENGTH(a.commentaire) - LENGTH(REPLACE(a.commentaire, '|', ''))) >= 2 AND TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(a.commentaire, '|', 3), '|', -1)) = '1')";
$sqlRetro = "SELECT MONTH(g.date_demande) AS m, COUNT(DISTINCT g.id) AS nb, SUM(CASE WHEN $mbSql
        THEN GREATEST(0, ROUND((" . $n('r.marge') . " + " . $n('r.honoraire') . " - (CASE WHEN v.categorie IN ('TCP','CAM3','CAM4','REM2','REM3','TRA') THEN 1 ELSE 0 END)) * 0.4764, 2))
             + GREATEST(0, ROUND(" . $n('g.id_lb2') . ", 2))
        ELSE GREATEST(0, ROUND((CASE WHEN r.etat IN ('A', 'R') THEN 0 ELSE " . $n('r.note3') . " END) - (" . $n('r.pa') . " + " . $n('r.marge') . " + " . $n('r.honoraire') . ")
             - " . $n('g.prix_assitance') . " - " . $n('g.prix_pj') . ", 2)) END) AS retro
    FROM jl_garantie g JOIN jl_app a ON a.id = g.id_app JOIN jl_reglement r ON r.id_garantie = g.id LEFT JOIN jl_vehicule v ON v.id = g.id_vehi
    WHERE g.id_app IN ($in) AND g.num_contrat <> '' AND YEAR(g.date_demande) = ? AND DATE(g.date_demande) <= ? GROUP BY MONTH(g.date_demande)";
$st = $pdo->prepare($sqlRetro); $p = $ids; $p[] = $an; $p[] = date('Y-m-d', $now); $st->execute($p);
$parMoisSql = array(); foreach ($st->fetchAll() as $r) { $parMoisSql[(int) $r['m']] = (float) $r['retro']; }
$moisNom = array(1 => 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre');
for ($m = 1; $m <= $mc; $m++) {
    $a = $ct['retroN'][$m - 1]; $b = isset($parMoisSql[$m]) ? $parMoisSql[$m] : 0.0; $bon = abs($a - $b) <= 0.02 + 0.0005 * $a; $bon ? $ok++ : $ko++;
    $lib = '  rétro ' . $moisNom[$m] . ' ' . $an; printf("%s%s PHP %12s €   SQL %12s €   %s\n", $lib, str_repeat(' ', max(1, 30 - preg_match_all('/./u', $lib))), $f($a, 2), $f($b, 2), $bon ? 'OK' : '<<< ÉCART');
}
printf("  total %d : %s € (l'an dernier : %s €)\n", $an, $f(array_sum($ct['retroN']), 2), $f(array_sum($ct['retroP']), 2));

$st = $pdo->prepare("SELECT DATE(g.date_demande) AS d, COUNT(*) AS n FROM jl_garantie g INNER JOIN jl_app a ON a.id = g.id_app
                     WHERE a.lettrage = 'GP' AND g.num_contrat <> '' AND g.status = 'V' AND g.date_demande >= ? GROUP BY DATE(g.date_demande)");
$st->execute(array(date('Y-m-d', $debutPv)));
$saisonGp = array(); foreach ($st->fetchAll() as $r) { $saisonGp[$r['d']] = (int) $r['n']; }
$S = pvStatistiques($ct['parContrat'], $saisonGp, $debutPv, $now, null);
if (!$S['ok']) { echo "  modèle : historique insuffisant\n"; }
else {
    // Stabilité de la rétro par contrat : les contrats très récents peuvent encore être annulés.
    $jeunes = array(); $vieux = array();
    foreach ($ct['parContrat'] as $c) { $age = ($now - $c[0]) / 86400; if ($age <= 84) { if ($age <= 14) { $jeunes[] = $c[1]; } else { $vieux[] = $c[1]; } } }
    printf("  rétro par contrat (12 semaines) : moyenne %s €, écart-type %s €, %d contrats · moins de 15 jours %s €, 15 jours à 12 semaines %s €\n",
        $f($S['r'], 2), $f($S['sr'], 2), $S['nr'], $jeunes ? $f(array_sum($jeunes) / count($jeunes), 2) : '—', $vieux ? $f(array_sum($vieux) / count($vieux), 2) : '—');
    $nTot = array_sum($S['nMoy']); $vTot = 0.0; foreach ($S['nCov'] as $l) { $vTot += array_sum($l); }
    printf("  contrats à venir d'ici le 31/12 : %s (80 %% : %s à %s) · par mois : ", $f($nTot, 1), $f(max(0, $nTot - PREV_Z80 * sqrt($vTot))), $f($nTot + PREV_Z80 * sqrt($vTot)));
    $parts = array(); for ($m = $mc; $m <= 12; $m++) { $parts[] = $moisNom[$m] . ' ' . $f($S['nMoy'][$m - 1], 1); } echo implode(', ', $parts) . "\n";

    // Rétro et dépenses à venir, résultat : mêmes formules que previsionnel.js, réécrites ici (double implémentation).
    $i0 = $mc - 1; $muR = array(); $CR = array_fill(0, 12, array_fill(0, 12, 0.0));
    for ($m = 0; $m < 12; $m++) { $muR[$m] = $m < $i0 ? $ct['retroN'][$m] : ($m === $i0 ? $ct['retroN'][$i0] : 0.0) + $S['nMoy'][$m] * $S['r']; }
    for ($a = $i0; $a < 12; $a++) { for ($b = $i0; $b < 12; $b++) {
        $CR[$a][$b] = $S['r'] * $S['r'] * $S['nCov'][$a][$b] + ($a === $b ? $S['nMoy'][$a] * $S['sr'] * $S['sr'] : 0) + $S['nMoy'][$a] * $S['nMoy'][$b] * $S['sr'] * $S['sr'] / $S['nr']; } }
    $muD = array_fill(0, 12, 0.0); $CD = array_fill(0, 12, array_fill(0, 12, 0.0)); $tresor = null; $solde = null; $encMc = 0.0; $depMc = 0.0; $resP = null;
    $cfgQ = qontoConfig();
    if ($cfgQ === null) { echo "  Qonto : non configuré (" . qontoProbleme() . ") — dépenses non vérifiées\n"; }
    else { try {
        $org = qontoOrganisation($cfgQ, false); $solde = 0.0; foreach ($org['comptes'] as $c) { $solde += $c['solde']; }
        $txN = qontoTransactions($cfgQ, $org, $an . '-01-01', date('Y-m-d', $now), false); $txP = qontoTransactions($cfgQ, $org, ($an - 1) . '-01-01', ($an - 1) . '-12-31', false);
        $agN = qontoAgreger($txN, array(), $an, '0', '0'); $agP = qontoAgreger($txP, array(), $an - 1, '0', '0');
        $depN = array(); $depP = array(); $encN = array(); $encP = array();
        for ($m = 1; $m <= 12; $m++) { $depN[] = $agN['mois'][$m]['dep']; $depP[] = $agP['mois'][$m]['dep']; $encN[] = $agN['mois'][$m]['enc']; $encP[] = $agP['mois'][$m]['enc']; }
        $ref = pvMoisDepenses($depP, $depN, $an, $mc); $vals = array(); foreach ($ref as $x) { $vals[] = $x[2]; }
        $nD = count($vals); $mD = $nD ? array_sum($vals) / $nD : 0.0; $sD = 0.0; foreach ($vals as $v) { $sD += ($v - $mD) * ($v - $mD); } $sD = $nD > 1 ? sqrt($sD / ($nD - 1)) : 0.0;
        $fD = pvPartDepensesApres(array_merge($txN, $txP), $ref, $jc); if ($fD === null) { $fD = ($jm - $jc) / $jm; }
        $depMc = $depN[$i0]; $encMc = $encN[$i0];
        for ($m = 0; $m < 12; $m++) { $muD[$m] = $m < $i0 ? $depN[$m] : ($m === $i0 ? $depN[$i0] + $fD * $mD : $mD); }
        $w = function ($i) use ($i0, $fD) { return $i === $i0 ? $fD : 1.0; };
        if ($nD) { for ($a = $i0; $a < 12; $a++) { for ($b = $i0; $b < 12; $b++) { $CD[$a][$b] = ($a === $b ? $w($a) * $sD * $sD : 0) + $w($a) * $w($b) * $sD * $sD / $nD; } } }
        $dec = pvDecalageEncaissement(array_merge($ct['retroP'], $ct['retroN']), array_merge($encP, $encN), array_merge($depP, $depN), $mc);
        $tresor = ($dec && $dec['fiable']) ? $dec : array('L' => 1, 'k' => 1.0, 'fiable' => false);
        printf("  Qonto : solde %s € · dépenses : %d mois de référence, moyenne %s €, écart-type %s €, %s %% après le %d du mois\n", $f($solde, 2), $nD, $f($mD, 2), $f($sD, 2), $f($fD * 100), $jc);
        echo "  encaissements ≈ k × rétro décalée : " . ($dec ? 'L = ' . $dec['L'] . ' mois, k = ' . $f($dec['k'], 3) . ', R² = ' . ($dec['r2'] === null ? '—' : $f($dec['r2'], 2)) . ' sur ' . $dec['n'] . ' mois'
             . ($dec['fiable'] ? ' (retenu)' : ' (pas assez net : décalage d\'un mois supposé)') : 'pas assez d\'historique (décalage d\'un mois supposé)') . "\n";
        if (count(array_filter($depP, function ($v) { return $v > 0; })) === 12) { $resP = array_sum($ct['retroP']) - array_sum($depP); }
    } catch (Exception $e) { // Qonto indisponible : on vérifie le reste sans les dépenses
        echo "  Qonto : lecture impossible (" . $e->getMessage() . ") — dépenses et trésorerie non vérifiées\n";
        $solde = null; $muD = array_fill(0, 12, 0.0); $CD = array_fill(0, 12, array_fill(0, 12, 0.0)); $resP = null;
    } }
    $lR = array_map('array_sum', $CR); $lD = array_map('array_sum', $CD);
    $mu = array_sum($muR) - array_sum($muD); $sig = sqrt(array_sum($lR) + array_sum($lD));
    $is = function ($r) { return $r <= 0 ? 0 : 0.15 * min($r, 42500) + 0.25 * max(0, $r - 42500); };
    printf("  résultat avant impôt : moyenne μ = %s €, écart-type σ = %s €\n", $f($mu, 2), $f($sig, 2));
    foreach (array('Prudent (10e centile)' => -PREV_Z80, 'Réaliste (médiane)' => 0.0, 'Ambitieux (90e centile)' => PREV_Z80) as $lib => $z) {
        $rs = array(); $ds = array();
        for ($m = 0; $m < 12; $m++) { $rs[$m] = max(0, $muR[$m] + ($sig > 0 ? $z * $lR[$m] / $sig : 0)); $ds[$m] = max(0, $muD[$m] - ($sig > 0 ? $z * $lD[$m] / $sig : 0)); }
        $res = array_sum($rs) - array_sum($ds);
        $tres = '—';
        if ($solde !== null) {
            $enc = 0.0;
            for ($m = $i0; $m < 12; $m++) { $j = $m - $tresor['L']; $att = $tresor['k'] * ($j >= 0 ? $rs[$j] : $ct['retroP'][12 + $j]); $enc += $m === $i0 ? max(0, $att - $encMc) : $att; }
            $tres = $f($solde + $enc - (($ds[$i0] - $depMc) + array_sum(array_slice($ds, $i0 + 1))), 0) . ' €';
        }
        $lib = '  ' . $lib; printf("%s%s CA %s € · dépenses %s € · résultat %s € · net %s € · trésorerie %s\n", $lib, str_repeat(' ', max(1, 26 - preg_match_all('/./u', $lib))),
            $f(array_sum($rs)), $f(array_sum($ds)), $f($res), $f($res - $is($res)), $tres);
    }
    if ($resP !== null && $sig > 0) {
        $zz = ($resP - $mu) / $sig; $t = 1 / (1 + 0.3275911 * abs($zz) / M_SQRT2);
        $e = 1 - (((((1.061405429 * $t - 1.453152027) * $t) + 1.421413741) * $t - 0.284496736) * $t + 0.254829592) * $t * exp(-$zz * $zz / 2);
        $phi = $zz >= 0 ? (1 + $e) / 2 : (1 - $e) / 2;
        printf("  probabilité de faire mieux qu'en %d (résultat %s €) : %s %%\n", $an - 1, $f($resP), $f((1 - $phi) * 100, 1));
    }

    // Précision mesurée : chaque mois prévu le 1er avec les seules données d'avant, fourchettes calibrées à chaque origine.
    echo "  Le modèle face à la réalité (rétro du mois prévue le 1er du mois) :\n";
    $bt = prevBacktestMensuel(array_values($ct['parContrat']), $saisonGp, $debutPv, $now, 6, true);
    $ea = 0.0; $dans = 0;
    foreach ($bt as $b) {
        $e = $b['reel'] > 0 ? ($b['prevu'] - $b['reel']) / $b['reel'] : 0; $ea += abs($e); $in80 = $b['reel'] >= $b['bas'] && $b['reel'] <= $b['haut']; $dans += $in80 ? 1 : 0;
        printf("    %s : prévu %8s € (80 %% : %s à %s) · réel %8s € · écart %s%s %% · contrats prévus %s, réels %d %s\n", $b['mois'], $f($b['prevu']), $f($b['bas']), $f($b['haut']),
            $f($b['reel']), $e >= 0 ? '+' : '−', $f(abs($e) * 100, 1), $f($b['nPrevu'], 1), $b['nReel'], $in80 ? '' : '← hors fourchette');
    }
    if ($bt) { printf("    écart moyen %s %% · %d mois sur %d dans la fourchette à 80 %%\n", $f($ea / count($bt) * 100, 1), $dans, count($bt)); }
}

// ── 6. Tableau de bord et bordereau : la liste des contrats du mois ──
echo "\n6. Liste des contrats du mois (tableau de bord, bordereau) : page contre SQL\n";
$dm = date('Y-m-01', $now); $fm = date('Y-m-t', $now);
$lg = contratsLignes($pdo, $ids, $apMap, $dm, $fm);
$sb = 0.0; $sr = 0.0; $gl = array(); foreach ($lg as $l) { $sb += $l['banque']; $sr += $l['rcdr'] + $l['hono']; $gl[$l['gid']] = 1; }
$st = $pdo->prepare("SELECT COUNT(*) AS n, COUNT(DISTINCT g.id) AS c, SUM(CASE WHEN r.etat IN ('A', 'R') THEN 0 ELSE " . $n('r.note3') . " END) AS banque
                     FROM jl_garantie g JOIN jl_reglement r ON r.id_garantie = g.id
                     WHERE g.id_app IN ($in) AND g.num_contrat <> '' AND DATE(g.date_demande) BETWEEN ? AND ?");
$p = $ids; $p[] = $dm; $p[] = $fm; $st->execute($p); $x = $st->fetch();
$verif('lignes (règlements) du mois', count($lg), (int) $x['n']);
$verif('contrats distincts du mois', count($gl), (int) $x['c']);
$bon = abs($sb - (float) $x['banque']) <= 0.02 + 0.0005 * $sb; $bon ? $ok++ : $ko++;
printf("  %-50s page %10s €  SQL %10s €   %s\n", 'total réglé (banque)', $f($sb, 2), $f((float) $x['banque'], 2), $bon ? 'OK' : '<<< ÉCART');
$rs = isset($parMoisSql[(int) date('n', $now)]) ? $parMoisSql[(int) date('n', $now)] : 0.0;
$bon = abs($sr - $rs) <= 0.02 + 0.0005 * $sr; $bon ? $ok++ : $ko++;
printf("  %-50s page %10s €  SQL %10s €   %s\n", 'rétro totale (à rétrocéder)', $f($sr, 2), $f($rs, 2), $bon ? 'OK' : '<<< ÉCART');
$sel = contratsFiltrer($lg, 'P', '', 'dr_desc'); $nP = 0; foreach ($lg as $l) { if ($l['etat'] === 'P') { $nP++; } }
$verif('filtre « Payé » de la liste', count($sel), $nP);

printf("\n%d recoupements OK, %d écart(s) · calcul en %s s\n", $ok, $ko, $f(microtime(true) - $t0, 1));
exit($ko ? 2 : 0);

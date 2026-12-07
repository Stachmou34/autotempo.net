<?php
/**
 * Vérification de l'onglet Activité sur les vraies données — à lancer en ligne de commande sur le serveur :
 *     php diag_prevision.php
 * Recalcule les chiffres de la page (mêmes fonctions qu'index.php) et les recoupe avec des requêtes SQL
 * indépendantes, puis affiche le modèle de prévision et sa précision mesurée. Lecture seule, aucun secret affiché.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
date_default_timezone_set('Europe/Paris');
error_reporting(E_ALL); ini_set('display_errors', '1');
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
$st = $pdo->prepare("SELECT id, societe, nom, prenom FROM jl_app WHERE (nom LIKE :q OR prenom LIKE :q OR societe LIKE :q) AND status <> 'B'");
$st->execute(array(':q' => '%REYNARD%'));
$ids = array(); $socs = array();
foreach ($st->fetchAll() as $a) { $ids[] = (int) $a['id']; $socs[] = $a['societe'] !== '' ? $a['societe'] : trim($a['nom'] . ' ' . $a['prenom']); }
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

printf("\n%d recoupements OK, %d écart(s) · calcul en %s s\n", $ok, $ko, $f(microtime(true) - $t0, 1));
exit($ko ? 2 : 0);

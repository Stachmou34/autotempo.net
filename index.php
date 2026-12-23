<?php
// ===================================================================
//  MCJ-Courtage — Portail sécurisé + Bordereau rétrocession REYNARD
//  Source JLASSURE. Fichier unique. Secrets dans db.ini / auth.ini (403).
// ===================================================================
error_reporting(E_ALL);
ini_set('display_errors', '0'); ini_set('log_errors', '1'); // jamais de détail technique (chemins, SQL) à l'écran : journal PHP du serveur
date_default_timezone_set('Europe/Paris'); // dates et heures du site à l'heure de Paris (le serveur est en UTC)
ini_set('serialize_precision', '-1'); // nombres JSON courts (159.37) quel que soit le php.ini
ini_set('session.cookie_httponly', '1');
session_start();
header('Content-Type: text/html; charset=utf-8');
ob_start('sortieCompressee'); // bufferise la sortie (permet de basculer en CSV à la demande) et compresse la page
register_shutdown_function(function () { // erreur fatale : un message clair plutôt qu'une page blanche
    $e = error_get_last();
    if ($e && in_array($e['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR), true)) {
        echo '<p style="font-family:sans-serif;padding:24px">Une erreur technique empêche d\'afficher cette page. Le détail est dans le journal d\'erreurs PHP du serveur.</p>';
    }
});
$EXPORT = isset($_GET['export']) ? $_GET['export'] : '';

$APPORTEUR = 'REYNARD';       // nom recherché dans la base JLASSURE
$LABEL     = 'MCJ COURTAGE';  // libellé affiché à l'écran
$DEPUIS    = '2026-01-01';   // n'afficher que les contrats depuis 2026
$DIR       = dirname(__FILE__);
$dbFile    = $DIR . '/db.ini';
$authFile  = $DIR . '/auth.ini';

/**
 * Compresse la page envoyée (gzip) si le navigateur l'accepte : le serveur ne le fait pas, et la liste de l'année dépasse 1 Mo.
 * Un tampon jeté (export CSV, téléchargement) n'est pas compressé ; rien non plus si PHP ou Apache compresse déjà.
 */
function sortieCompressee($html, $phase) {
    if ($phase & PHP_OUTPUT_HANDLER_CLEAN) { return ''; }
    $complet = ($phase & PHP_OUTPUT_HANDLER_START) && ($phase & PHP_OUTPUT_HANDLER_FINAL);
    $accepte = isset($_SERVER['HTTP_ACCEPT_ENCODING']) && strpos($_SERVER['HTTP_ACCEPT_ENCODING'], 'gzip') !== false;
    if (!$complet || !$accepte || strlen($html) < 1024 || headers_sent() || !function_exists('gzencode') || ini_get('zlib.output_compression')) { return $html; }
    foreach (headers_list() as $l) { if (stripos($l, 'Content-Encoding:') === 0) { return $html; } }
    $gz = gzencode($html, 5);
    if ($gz === false) { return $html; }
    header('Content-Encoding: gzip'); header('Vary: Accept-Encoding');
    return $gz;
}
function h($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
require dirname(__FILE__) . '/calculs.php'; // num(), catCam(), retroLigne()
require dirname(__FILE__) . '/qonto.php';
require dirname(__FILE__) . '/activite.php';
require dirname(__FILE__) . '/clics.php';
/** Tri concurrence (période) : nb de contrats desc puis CA desc. */
function concTriPer($x, $y) {
    if ($x['nb'] !== $y['nb']) { return $y['nb'] - $x['nb']; }
    if ($x['ca'] == $y['ca']) { return 0; }
    return ($y['ca'] < $x['ca']) ? -1 : 1;
}
/** Tri concurrence (année) : nb de contrats annuels desc puis CA annuel desc. */
function concTriAn($x, $y) {
    if ($x['nb_an'] !== $y['nb_an']) { return $y['nb_an'] - $x['nb_an']; }
    if ($x['ca_an'] == $y['ca_an']) { return 0; }
    return ($y['ca_an'] < $x['ca_an']) ? -1 : 1;
}
/** Décode la note JLASSURE (HTML : <br>, entités &laquo; &raquo; &hellip;…) en texte lisible. */
function noteFmt($n) {
    $n = (string) $n;
    if ($n === '') { return ''; }
    $n = preg_replace('#<br\s*/?>#i', "\n", $n);      // <br> -> sauts de ligne
    $n = html_entity_decode($n, ENT_QUOTES, 'UTF-8'); // &laquo; -> «, &hellip; -> …
    $n = strip_tags($n);                              // retire le HTML résiduel
    return trim($n);
}
/** Sort un CSV (jette le HTML bufferisé) et arrête le script. $rows[0] = entêtes. */
function csvOut($filename, $rows) {
    while (ob_get_level() > 0) { ob_end_clean(); }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // BOM pour Excel
    foreach ($rows as $r) { fputcsv($out, $r, ';'); }
    fclose($out);
    exit;
}
/** Lien "Exporter CSV" conservant les filtres courants. */
function lienCsv($extra = array()) {
    $q = array_merge($_GET, array('export' => 'csv'), $extra);
    return '?' . http_build_query($q);
}
function euros($v) { return number_format((float) $v, 2, ',', ' ') . ' €'; }
function dateFr($v) {
    if (empty($v) || $v === '0000-00-00') { return '—'; }
    $ts = strtotime($v);
    return $ts ? date('d/m/Y', $ts) : h($v);
}
function validDate($d, $def) {
    $d = trim((string) $d);
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : $def;
}
function jeton() {
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = function_exists('random_bytes')
            ? bin2hex(random_bytes(16)) : bin2hex(openssl_random_pseudo_bytes(16));
    }
    return $_SESSION['csrf'];
}
function jetonOk() {
    return isset($_POST['csrf']) && !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $_POST['csrf']);
}
function entete($titre) {
    $v = function ($f) { return (int) @filemtime(dirname(__FILE__) . '/' . $f); };
    echo '<!doctype html><html lang="fr"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">'
       . '<meta name="theme-color" content="#f4f5f7"><title>' . h($titre) . '</title>'
       // classes posées avant l'affichage : JavaScript actif, barre latérale repliée (choix mémorisé)
       . '<script>document.documentElement.className+=" js";try{if(localStorage.getItem("mcj_side")==="1"){document.documentElement.className+=" side-reduite"}}catch(e){}</script>'
       . '<link rel="stylesheet" href="app.css?v=' . $v('app.css') . '">'
       . '<script src="app.js?v=' . $v('app.js') . '" defer></script></head><body>';
}

// ── Deconnexion ───────────────────────────────────────────────────
if (isset($_GET['logout'])) {
    $_SESSION = array(); session_destroy();
    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?')); exit;
}

// ── Compte administrateur ─────────────────────────────────────────
$auth = is_file($authFile) ? parse_ini_file($authFile) : null;
$authUser = ($auth && isset($auth['user'])) ? $auth['user'] : '';
$authHash = ($auth && isset($auth['hash'])) ? base64_decode($auth['hash']) : '';
$erreurAuth = '';

if ($auth === null && isset($_POST['creer_compte'])) {
    if (!jetonOk()) { $erreurAuth = 'Session expirée, réessaie.'; }
    else {
        $u = trim(isset($_POST['user']) ? $_POST['user'] : '');
        $p = isset($_POST['pass']) ? $_POST['pass'] : '';
        $p2 = isset($_POST['pass2']) ? $_POST['pass2'] : '';
        if ($u === '' || strlen($p) < 6) { $erreurAuth = 'Identifiant requis, mot de passe 6 caractères min.'; }
        elseif ($p !== $p2) { $erreurAuth = 'Les mots de passe ne correspondent pas.'; }
        else {
            $contenu = 'user = "' . str_replace('"', '', $u) . '"' . "\n"
                     . 'hash = "' . base64_encode(password_hash($p, PASSWORD_DEFAULT)) . '"' . "\n";
            if (@file_put_contents($authFile, $contenu) !== false) {
                @chmod($authFile, 0600); session_regenerate_id(true); $_SESSION['user'] = $u;
                header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?')); exit;
            }
            $erreurAuth = 'Impossible d\'écrire auth.ini.';
        }
    }
}
if ($auth !== null && isset($_POST['connexion'])) {
    if (!jetonOk()) { $erreurAuth = 'Session expirée, réessaie.'; }
    else {
        $u = trim(isset($_POST['user']) ? $_POST['user'] : '');
        $p = isset($_POST['pass']) ? $_POST['pass'] : '';
        if (hash_equals($authUser, $u) && password_verify($p, $authHash)) {
            session_regenerate_id(true); $_SESSION['user'] = $authUser;
            header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?')); exit;
        }
        $erreurAuth = 'Identifiant ou mot de passe incorrect.';
    }
}
$connecte = !empty($_SESSION['user']);

// ── ECRAN création compte ─────────────────────────────────────────
if ($auth === null) {
    entete('MCJ-Courtage — Créer le compte');
    echo '<div class="card"><h1>Premier accès</h1><p class="muted">Crée le compte administrateur.</p>';
    if ($erreurAuth) { echo '<div class="alert err">' . h($erreurAuth) . '</div>'; }
    echo '<form method="post"><input type="hidden" name="csrf" value="' . h(jeton()) . '">'
       . '<label>Identifiant<input type="text" name="user" required autofocus></label>'
       . '<label>Mot de passe (6 min.)<input type="password" name="pass" required></label>'
       . '<label>Confirmer<input type="password" name="pass2" required></label>'
       . '<button type="submit" name="creer_compte" value="1">Créer le compte</button></form></div></body></html>';
    exit;
}
// ── ECRAN connexion ───────────────────────────────────────────────
if (!$connecte) {
    entete('MCJ-Courtage — Connexion');
    echo '<div class="card"><h1>Connexion</h1>';
    if ($erreurAuth) { echo '<div class="alert err">' . h($erreurAuth) . '</div>'; }
    echo '<form method="post"><input type="hidden" name="csrf" value="' . h(jeton()) . '">'
       . '<label>Identifiant<input type="text" name="user" required autofocus></label>'
       . '<label>Mot de passe<input type="password" name="pass" required></label>'
       . '<button type="submit" name="connexion" value="1">Se connecter</button></form></div></body></html>';
    exit;
}

// ================================================================
//  ZONE PROTEGEE
// ================================================================
entete('MCJ-Courtage');

// Config base
$messageEcriture = '';
if (isset($_POST['enregistrer_config'])) {
    if (!jetonOk()) { $messageEcriture = 'Session expirée.'; }
    else {
        $contenu = 'host = "' . str_replace('"', '', trim($_POST['host'])) . '"' . "\n"
                 . 'base = "' . str_replace('"', '', trim($_POST['base'])) . '"' . "\n"
                 . 'user = "' . str_replace('"', '', trim($_POST['user'])) . '"' . "\n"
                 . 'pass = "' . str_replace('"', '', $_POST['pass']) . '"' . "\n";
        if (@file_put_contents($dbFile, $contenu) !== false) {
            @chmod($dbFile, 0600); header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?')); exit;
        }
        $messageEcriture = "Impossible d'écrire db.ini.";
    }
}
$cfg = is_file($dbFile) ? parse_ini_file($dbFile) : null;
$pdo = null; $erreur = '';
if ($cfg !== null) {
    try {
        $pdo = new PDO('mysql:host=' . (isset($cfg['host']) ? $cfg['host'] : 'localhost')
            . ';dbname=' . (isset($cfg['base']) ? $cfg['base'] : '') . ';charset=utf8',
            isset($cfg['user']) ? $cfg['user'] : '', isset($cfg['pass']) ? $cfg['pass'] : '');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    } catch (Exception $e) { $erreur = $e->getMessage(); }
}

if ($cfg === null) {
    echo '<div class="page-simple"><h2>Configuration de la base JLASSURE</h2>';
    if ($messageEcriture) { echo '<div class="alert err">' . h($messageEcriture) . '</div>'; }
    echo '<form class="cfg" method="post"><input type="hidden" name="csrf" value="' . h(jeton()) . '">'
       . '<label>Serveur<input type="text" name="host" value="localhost" required></label>'
       . '<label>Nom de la base<input type="text" name="base" required></label>'
       . '<label>Utilisateur MySQL<input type="text" name="user" required></label>'
       . '<label>Mot de passe MySQL<input type="password" name="pass"></label>'
       . '<button type="submit" name="enregistrer_config" value="1">Enregistrer</button></form></div></body></html>';
    exit;
}
if ($erreur !== '') { echo '<div class="page-simple"><div class="box"><p class="no">✗ Connexion impossible</p><pre>' . h($erreur) . '</pre></div></div></body></html>'; exit; }

// Explorateur (?t=)
if (isset($_GET['t']) && $_GET['t'] !== '') {
    $sel = $_GET['t']; $tables = array();
    foreach ($pdo->query('SHOW TABLES') as $r) { $v = array_values($r); $tables[] = $v[0]; }
    echo '<div class="page-simple">';
    if (in_array($sel, $tables, true)) {
        $safe = str_replace('`', '', $sel);
        echo '<p><a href="?">← Retour</a></p><h2>' . h($sel) . '</h2><table><tr><th>Colonne</th><th>Type</th><th>Clé</th></tr>';
        foreach ($pdo->query('SHOW COLUMNS FROM `' . $safe . '`') as $c) {
            echo '<tr><td><strong>' . h($c['Field']) . '</strong></td><td>' . h($c['Type']) . '</td><td>' . h($c['Key']) . '</td></tr>';
        }
        echo '</table>';
    }
    echo '</div></body></html>'; exit;
}

// ── Apporteur(s) REYNARD + marque blanche ─────────────────────────
$stmt = $pdo->prepare("SELECT id, nom, prenom, societe, commentaire, proprietaire FROM jl_app
                       WHERE (nom LIKE :q OR prenom LIKE :q OR societe LIKE :q) AND status <> 'B' ORDER BY nom");
$stmt->execute(array(':q' => '%' . $APPORTEUR . '%'));
$apporteurs = $stmt->fetchAll();
if (!$apporteurs) {
    echo '<div class="page-simple"><p class="no">Aucun apporteur « ' . h($APPORTEUR) . ' » dans jl_app.</p></div></body></html>'; exit;
}
$ids = array(); $apMap = array(); $societes = array();
foreach ($apporteurs as $a) {
    $ids[] = (int) $a['id'];
    $com = explode('|', (string) $a['commentaire']);
    $soc = ($a['societe'] !== '' && $a['societe'] !== null) ? $a['societe'] : trim($a['nom'] . ' ' . $a['prenom']);
    $apMap[(int) $a['id']] = array(
        'mb'      => (isset($com[2]) && $com[2] == '1') ? 1 : 0, // rétro marque blanche
        'societe' => $soc,
    );
    if (!in_array($soc, $societes, true)) { $societes[] = $soc; }
}

// ── Page, période et société : communes à toutes les pages, mémorisées dans la session ──
$vues = array('tableau', 'bordereau', 'production', 'activite', 'previsionnel', 'compta', 'concurrence', 'clics', 'depenses', 'devis', 'renouvellements');
$vue = (isset($_GET['vue']) && in_array($_GET['vue'], $vues, true)) ? $_GET['vue'] : 'tableau';
$aujourdhuiIso = date('Y-m-d');
$periodes = array(
    'jour'    => array('Aujourd\'hui', $aujourdhuiIso, $aujourdhuiIso),
    'hier'    => array('Hier', date('Y-m-d', strtotime('-1 day')), date('Y-m-d', strtotime('-1 day'))),
    'semaine' => array('Semaine', date('Y-m-d', strtotime('monday this week')), $aujourdhuiIso),
    'mois'    => array('Mois', date('Y-m-01'), date('Y-m-t')),
    'annee'   => array('Année', date('Y-01-01'), date('Y-12-31')),
);
if (isset($_GET['per']) && isset($periodes[$_GET['per']])) {
    $_SESSION['per'] = $_GET['per'];
} elseif (isset($_GET['date_deb']) || isset($_GET['date_fin'])) { // période personnalisée (et anciens liens)
    $d1 = validDate(isset($_GET['date_deb']) ? $_GET['date_deb'] : '', isset($_SESSION['per_deb']) ? $_SESSION['per_deb'] : date('Y-m-01'));
    $d2 = validDate(isset($_GET['date_fin']) ? $_GET['date_fin'] : '', isset($_SESSION['per_fin']) ? $_SESSION['per_fin'] : date('Y-m-t'));
    if ($d2 < $d1) { $t = $d1; $d1 = $d2; $d2 = $t; }
    $_SESSION['per'] = 'perso'; $_SESSION['per_deb'] = $d1; $_SESSION['per_fin'] = $d2;
}
$per = isset($_SESSION['per']) ? $_SESSION['per'] : 'mois';
if ($per === 'perso' && !empty($_SESSION['per_deb'])) { $date_deb = $_SESSION['per_deb']; $date_fin = $_SESSION['per_fin']; }
else { if (!isset($periodes[$per])) { $per = 'mois'; } $date_deb = $periodes[$per][1]; $date_fin = $periodes[$per][2]; }
if (isset($_GET['soc'])) { $_SESSION['soc'] = ($_GET['soc'] === 'TOUTES' || in_array($_GET['soc'], $societes, true)) ? $_GET['soc'] : 'TOUTES'; }
$soc_filtre = (isset($_SESSION['soc']) && in_array($_SESSION['soc'], $societes, true)) ? $_SESSION['soc'] : 'TOUTES';
// Pages à l'année (Production, Concurrence, Dépenses, Compta) : l'année et le mois de la fin de période, sans dépasser aujourd'hui.
$finRef = min($date_fin, $aujourdhuiIso);
$annee = (isset($_GET['annee']) && preg_match('/^\d{4}$/', $_GET['annee'])) ? (int) $_GET['annee'] : (int) substr($finRef, 0, 4);
$moisSel = (isset($_GET['mois']) && preg_match('/^(1[0-2]|[1-9])$/', $_GET['mois'])) ? (int) $_GET['mois'] : (int) substr($finRef, 5, 2);
$etatLabels = array('P' => 'Payé', 'C' => 'En cours', 'N' => 'Non réglé', 'R' => 'Remboursé', 'A' => 'Annulé');
$etat_filtre = 'TOUS'; $tri = 'date_desc';
// Restreindre aux apporteurs de la société choisie
$idsUsed = $ids;
if ($soc_filtre !== 'TOUTES') {
    $idsUsed = array();
    foreach ($apMap as $aid => $info) { if ($info['societe'] === $soc_filtre) { $idsUsed[] = $aid; } }
}

// ── Barre latérale, barre du haut et barre du bas (téléphone) ──
$onglets = array(
    'tableau'         => array('Tableau de bord', 'Accueil', '<rect x="3" y="3" width="7" height="9" rx="1.5"/><rect x="14" y="3" width="7" height="5" rx="1.5"/><rect x="14" y="12" width="7" height="9" rx="1.5"/><rect x="3" y="16" width="7" height="5" rx="1.5"/>'),
    'activite'        => array('Activité', 'Activité', '<path d="M3 12h4l3-8 4 16 3-8h4"/>'),
    'production'      => array('Production', 'Production', '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>'),
    'devis'           => array('Devis', 'Devis', '<path d="M9 5H6v16h12V5h-3"/><path d="M9 3h6v4H9zM9 12h6M9 16h4"/>'),
    'renouvellements' => array('Renouvellements', 'Renouv.', '<path d="M20 11a8 8 0 0 0-14.5-4.5L3 9M4 13a8 8 0 0 0 14.5 4.5L21 15"/><path d="M3 4v5h5M21 20v-5h-5"/>'),
    'concurrence'     => array('Concurrence', 'Concurr.', '<path d="M8 21h8M12 17v4M7 4h10v5a5 5 0 0 1-10 0z"/><path d="M17 5h3v2a3 3 0 0 1-3 3M7 5H4v2a3 3 0 0 0 3 3"/>'),
    'clics'           => array('Clics partenaires', 'Clics', '<path d="M9 9l11 4-5 2-2 5z"/><path d="M5 3v3M3 5h3M10 4l-1 2M4 10l2-1"/>'),
    'bordereau'       => array('Bordereau', 'Bordereau', '<path d="M7 3h7l5 5v13H7z"/><path d="M14 3v5h5M10 13h6M10 17h6"/>'),
    'compta'          => array('Compta', 'Compta', '<path d="M4 4h16v16H4z"/><path d="M12 4v16M4 9h16M7 13.5h2M15 13.5h2M7 17h2M15 17h2"/>'),
    'depenses'        => array('Dépenses', 'Dépenses', '<rect x="3" y="6" width="18" height="13" rx="2"/><path d="M3 10h18M7 15h4"/>'),
    'previsionnel'    => array('Prévisionnel', 'Prévisions', '<path d="M3 17l6-6 4 4 8-8"/><path d="M15 7h6v6"/>'),
);
$espaces = array(
    'production' => array('Production', array('tableau', 'activite', 'production', 'devis', 'renouvellements', 'concurrence', 'clics')),
    'gestion'    => array('Gestion', array('bordereau', 'compta', 'depenses', 'previsionnel')),
);
$espaceVue = in_array($vue, $espaces['production'][1], true) ? 'production' : 'gestion';
$icone = function ($k) use ($onglets) { return '<svg class="i" viewBox="0 0 24 24" aria-hidden="true">' . $onglets[$k][2] . '</svg>'; };
$pagesToutesSocietes = array('concurrence', 'depenses', 'compta', 'previsionnel'); // portent sur toute l'activité
$sansPeriode = ($vue === 'previsionnel');
$qVue = array('vue' => $vue); if ($vue === 'renouvellements' && isset($_GET['sous'])) { $qVue['sous'] = $_GET['sous']; }
$lien = function ($extra) use ($qVue) { return '?' . http_build_query(array_merge($qVue, $extra)); };
$fmtCourt = function ($d) { return date('d/m', strtotime($d)) . (substr($d, 0, 4) !== date('Y') ? '/' . substr($d, 2, 2) : ''); };
$libPeriode = $per === 'perso' ? $fmtCourt($date_deb) . ' → ' . $fmtCourt($date_fin) : $periodes[$per][0];

echo '<div class="app"><aside class="side" aria-label="Navigation">'
   . '<div class="side-tete"><a class="logo" href="?vue=tableau"><span class="logo-m">M</span><span class="logo-txt">MCJ Courtage</span></a></div><nav class="side-nav">';
foreach ($espaces as $e => $es) {
    echo '<div class="side-groupe g-' . $e . '"><div class="side-titre"><span>' . $es[0] . '</span></div>';
    foreach ($es[1] as $k) {
        echo '<a href="?vue=' . $k . '" title="' . h($onglets[$k][0]) . '"' . ($vue === $k ? ' class="on" aria-current="page"' : '') . '>' . $icone($k) . '<span class="side-txt">' . h($onglets[$k][0]) . '</span></a>';
    }
    echo '</div>';
}
echo '</nav><div class="side-pied">'
   . '<span class="u" title="Connecté"><svg class="i" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21c1.5-4 4.5-6 8-6s6.5 2 8 6"/></svg><span class="side-txt">' . h($_SESSION['user']) . '</span></span>'
   . '<a href="?logout=1" title="Déconnexion"><svg class="i" viewBox="0 0 24 24" aria-hidden="true"><path d="M15 4h4v16h-4M10 8l-4 4 4 4M6 12h11"/></svg><span class="side-txt">Déconnexion</span></a>'
   . '<button type="button" class="side-bascule" aria-expanded="true" title="Réduire / déplier le menu"><svg class="i" viewBox="0 0 24 24" aria-hidden="true"><path d="M15 6l-6 6 6 6"/></svg><span class="side-txt">Réduire le menu</span></button>'
   . '</div></aside><div class="principal">';

// Barre du haut : titre de la page, période commune, société.
echo '<header class="barre"><div class="barre-titre"><small class="esp-' . $espaceVue . '">' . $espaces[$espaceVue][0] . '</small><h1>' . h($onglets[$vue][0]) . '</h1></div>';
echo '<button type="button" class="barre-per" aria-expanded="false" aria-label="Période et société">'
   . ($sansPeriode ? 'Année ' . date('Y') : h($libPeriode)) . ($soc_filtre !== 'TOUTES' && !in_array($vue, $pagesToutesSocietes, true) ? ' · ' . h($soc_filtre) : '')
   . '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg></button>';
echo '<div class="barre-outils">';
if ($sansPeriode) {
    echo '<span class="muted" style="font-size:14px">Année ' . date('Y') . ' complète</span>';
} else {
    echo '<div class="per" role="group" aria-label="Période">';
    foreach ($periodes as $k => $p) { echo '<a href="' . h($lien(array('per' => $k))) . '"' . ($per === $k ? ' class="on" aria-current="true"' : '') . '>' . h($p[0]) . '</a>'; }
    echo '<details class="per-perso' . ($per === 'perso' ? ' on' : '') . '"><summary title="Période personnalisée">' . ($per === 'perso' ? h($libPeriode) : 'Dates…') . '</summary>'
       . '<form class="pop" method="get">';
    foreach ($qVue as $k => $v) { echo '<input type="hidden" name="' . h($k) . '" value="' . h($v) . '">'; }
    echo '<label>Du<input type="date" name="date_deb" value="' . h($date_deb) . '" required></label>'
       . '<label>Au<input type="date" name="date_fin" value="' . h($date_fin) . '" required></label>'
       . '<button type="submit" class="btn">Appliquer</button></form></details></div>';
}
$socOff = in_array($vue, $pagesToutesSocietes, true);
echo '<form class="soc" method="get">';
foreach ($qVue as $k => $v) { echo '<input type="hidden" name="' . h($k) . '" value="' . h($v) . '">'; }
echo '<select name="soc" aria-label="Société" onchange="this.form.submit()"' . ($socOff ? ' disabled title="Cette page porte sur toutes les sociétés"' : '') . '>'
   . '<option value="TOUTES"' . ($soc_filtre === 'TOUTES' || $socOff ? ' selected' : '') . '>Toutes les sociétés</option>';
foreach ($societes as $s) { echo '<option value="' . h($s) . '"' . (!$socOff && $soc_filtre === $s ? ' selected' : '') . '>' . h($s) . '</option>'; }
echo '</select><noscript><button type="submit" class="btn btn-sec">OK</button></noscript></form></div></header>';

// Barre du bas (téléphone) : 2 pages de Production | 2 de Gestion + « Menu » avec tout.
$principaux = array('tableau', 'activite', 'bordereau', 'compta');
echo '<nav class="navm" aria-label="Onglets">';
foreach ($principaux as $i => $k) {
    if ($i === 2) { echo '<span class="navm-sep" aria-hidden="true"></span>'; }
    $g = in_array($k, $espaces['gestion'][1], true) ? 'g' : 'p';
    echo '<a href="?vue=' . $k . '" class="' . $g . ($vue === $k ? ' on" aria-current="page' : '') . '">' . $icone($k) . '<span>' . h($onglets[$k][1]) . '</span></a>';
}
$dansPlus = !in_array($vue, $principaux, true);
echo '<details class="navm-plus' . ($dansPlus ? ' on ' . ($espaceVue === 'gestion' ? 'g' : 'p') : '') . '"><summary>'
   . '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg>'
   . '<span>' . ($dansPlus ? h($onglets[$vue][1]) : 'Menu') . '</span></summary><div class="navm-feuille">';
foreach ($espaces as $e => $es) {
    echo '<div class="navm-groupe navm-' . $e . '"><div class="navm-titre">' . $es[0] . '</div>';
    foreach ($es[1] as $k) { echo '<a href="?vue=' . $k . '"' . ($vue === $k ? ' class="on"' : '') . '>' . $icone($k) . h($onglets[$k][0]) . '</a>'; }
    echo '</div>';
}
echo '</div></details></nav><main class="contenu">';
?>
<?php

// =================================================================
//  VUE PRODUCTION MENSUELLE
// =================================================================
if ($vue === 'production') {
    $anneePrec = $annee - 1;
    if (!$idsUsed) {
        $rows = array();
    } else {
        $in = implode(',', array_fill(0, count($idsUsed), '?'));
        $sql = "SELECT g.id AS gid, g.id_app, g.date_demande, g.prix_assitance, g.prix_pj, g.id_lb2,
                       r.note3, r.pa, r.marge AS r_marge, r.honoraire AS r_hono, r.etat, v.categorie AS categorie
                FROM jl_garantie g
                JOIN jl_reglement r ON r.id_garantie = g.id
                LEFT JOIN jl_vehicule v ON v.id = g.id_vehi
                WHERE g.id_app IN ($in) AND g.num_contrat <> '' AND YEAR(g.date_demande) IN (?, ?)";
        $st = $pdo->prepare($sql);
        $params = $idsUsed; $params[] = $annee; $params[] = $anneePrec;
        $st->execute($params);
        $rows = $st->fetchAll();
    }

    // Total à rétrocéder par mois (même calcul que le bordereau) + nb de contrats distincts
    $mN = array(); $mP = array(); $gN = array(); $gP = array();
    for ($i = 1; $i <= 12; $i++) { $mN[$i] = 0; $mP[$i] = 0; $gN[$i] = array(); $gP[$i] = array(); }
    // Année en cours : l'année précédente n'est comparée que jusqu'au même jour et à la même heure.
    $enCours = ($annee === (int) date('Y')); $repere = date('m-d H:i:s'); $totRetroPDate = 0;
    foreach ($rows as $r) {
        $ts = strtotime($r['date_demande']); if (!$ts) { continue; }
        $y = (int) date('Y', $ts); $m = (int) date('n', $ts);
        $mb = isset($apMap[(int) $r['id_app']]) ? $apMap[(int) $r['id_app']]['mb'] : 0;
        $etat = $r['etat'];
        $montant = num($r['note3']); if ($etat === 'A' || $etat === 'R') { $montant = 0; }
        $prime_esc = num($r['pa']); $pv = $prime_esc + num($r['r_marge']) + num($r['r_hono']);
        $prix_ass = num($r['prix_assitance']); $prix_dr = num($r['prix_pj']);
        if ($mb == 1) { $base = catCam($r['categorie']) ? ($pv - 1) : $pv; $rcdr = round(($base - $prime_esc) * 0.4764, 2); $hono = round(num($r['id_lb2']), 2); }
        else          { $rcdr = round($montant - $pv - $prix_ass - $prix_dr, 2); $hono = 0; }
        if ($rcdr <= 0) { $rcdr = 0; } if ($hono <= 0) { $hono = 0; }
        $retro = $rcdr + $hono;
        if ($y === $annee)         { $mN[$m] += $retro; $gN[$m][(int) $r['gid']] = 1; }
        elseif ($y === $anneePrec) {
            $mP[$m] += $retro; $gP[$m][(int) $r['gid']] = 1;
            if (!$enCours || date('m-d H:i:s', $ts) <= $repere) { $totRetroPDate += $retro; }
        }
    }
    $totRetroN = 0; $totRetroP = 0; $totNbN = 0; $totNbP = 0;
    for ($i = 1; $i <= 12; $i++) { $totRetroN += $mN[$i]; $totRetroP += $mP[$i]; $totNbN += count($gN[$i]); $totNbP += count($gP[$i]); }
    $evol = ($totRetroPDate > 0) ? round(($totRetroN - $totRetroPDate) / $totRetroPDate * 100, 1) : null;

    $moisLbl = array('Jan', 'Fév', 'Mar', 'Avr', 'Mai', 'Juin', 'Juil', 'Août', 'Sep', 'Oct', 'Nov', 'Déc');
    $retroN = array(); $retroP = array(); $nbN = array(); $nbP = array();
    for ($i = 1; $i <= 12; $i++) { $retroN[] = round($mN[$i], 2); $retroP[] = round($mP[$i], 2); $nbN[] = count($gN[$i]); $nbP[] = count($gP[$i]); }

    if ($EXPORT === 'csv') {
        $csv = array(array('Mois', 'Contrats ' . $annee, 'A retroceder ' . $annee, 'Contrats ' . $anneePrec, 'A retroceder ' . $anneePrec));
        for ($i = 1; $i <= 12; $i++) { $csv[] = array($moisLbl[$i - 1], count($gN[$i]), round($mN[$i], 2), count($gP[$i]), round($mP[$i], 2)); }
        $csv[] = array('Total', $totNbN, round($totRetroN, 2), $totNbP, round($totRetroP, 2));
        csvOut('production_' . $annee . '.csv', $csv);
    }

    // KPI "potentiel du mois" : projection fin de mois au rythme actuel (année en cours).
    $moisCourant = (int) date('n');
    $estAnneeCourante = ($annee === (int) date('Y'));
    $realiseMois = $estAnneeCourante ? $mN[$moisCourant] : 0;
    $joursEcoules = (int) date('j');
    $joursMois = (int) date('t');
    $projMois = ($estAnneeCourante && $joursEcoules > 0) ? ($realiseMois / $joursEcoules * $joursMois) : 0;
    $moisNom = $moisLbl[$moisCourant - 1];

    // Contrats par jour du mois SÉLECTIONNÉ (pour le graphique)
    $moisSelNom = $moisLbl[$moisSel - 1];
    $joursMoisSel = (int) date('t', mktime(0, 0, 0, $moisSel, 1, $annee));
    $joursLbl = array(); $nbJour = array();
    if ($idsUsed) {
        $parJour = array();
        for ($d = 1; $d <= $joursMoisSel; $d++) { $parJour[$d] = 0; }
        $inD = implode(',', array_fill(0, count($idsUsed), '?'));
        $sqlD = "SELECT DAY(date_demande) AS d, COUNT(*) AS nb FROM jl_garantie
                 WHERE id_app IN ($inD) AND num_contrat <> '' AND YEAR(date_demande) = ? AND MONTH(date_demande) = ?
                 GROUP BY d";
        $stD = $pdo->prepare($sqlD);
        $pD = $idsUsed; $pD[] = $annee; $pD[] = $moisSel;
        $stD->execute($pD);
        foreach ($stD->fetchAll() as $rowD) { $d = (int) $rowD['d']; if ($d >= 1 && $d <= $joursMoisSel) { $parJour[$d] = (int) $rowD['nb']; } }
        for ($d = 1; $d <= $joursMoisSel; $d++) { $joursLbl[] = $d; $nbJour[] = $parJour[$d]; }
    }

    // Comparaison "même jour" EN RÉTRO : mois sélectionné + 3 mois précédents
    $moisComp = array();
    $yy = $annee; $mm = $moisSel;
    for ($k = 0; $k < 4; $k++) { $moisComp[] = array('y' => $yy, 'm' => $mm); $mm--; if ($mm < 1) { $mm = 12; $yy--; } }
    $moisComp = array_reverse($moisComp);

    // Rétro cumulée par jour (même calcul que le bordereau, via règlement)
    $retroJour = array();
    if ($idsUsed) {
        $rangeStart = sprintf('%04d-%02d-01', $moisComp[0]['y'], $moisComp[0]['m']);
        $rangeEnd = date('Y-m-t', mktime(0, 0, 0, $moisSel, 1, $annee));
        $inC = implode(',', array_fill(0, count($idsUsed), '?'));
        $sqlC = "SELECT g.id_app, g.date_demande, g.prix_assitance, g.prix_pj, g.id_lb2,
                        r.note3, r.pa, r.marge AS r_marge, r.honoraire AS r_hono, r.etat, v.categorie AS categorie
                 FROM jl_garantie g
                 JOIN jl_reglement r ON r.id_garantie = g.id
                 LEFT JOIN jl_vehicule v ON v.id = g.id_vehi
                 WHERE g.id_app IN ($inC) AND g.num_contrat <> '' AND g.date_demande BETWEEN ? AND ?";
        $stC = $pdo->prepare($sqlC);
        $pC = $idsUsed; $pC[] = $rangeStart; $pC[] = $rangeEnd;
        $stC->execute($pC);
        foreach ($stC->fetchAll() as $rc) {
            $ts = strtotime($rc['date_demande']); if (!$ts) { continue; }
            $key = date('Y', $ts) . '-' . (int) date('n', $ts); $d = (int) date('j', $ts);
            $mb = isset($apMap[(int) $rc['id_app']]) ? $apMap[(int) $rc['id_app']]['mb'] : 0;
            $etat = $rc['etat'];
            $montant = num($rc['note3']); if ($etat === 'A' || $etat === 'R') { $montant = 0; }
            $prime_esc = num($rc['pa']); $pv = $prime_esc + num($rc['r_marge']) + num($rc['r_hono']);
            $prix_ass = num($rc['prix_assitance']); $prix_dr = num($rc['prix_pj']);
            if ($mb == 1) { $base = catCam($rc['categorie']) ? ($pv - 1) : $pv; $rcdr = round(($base - $prime_esc) * 0.4764, 2); $hono = round(num($rc['id_lb2']), 2); }
            else          { $rcdr = round($montant - $pv - $prix_ass - $prix_dr, 2); $hono = 0; }
            if ($rcdr <= 0) { $rcdr = 0; } if ($hono <= 0) { $hono = 0; }
            if (!isset($retroJour[$key][$d])) { $retroJour[$key][$d] = 0; }
            $retroJour[$key][$d] += $rcdr + $hono;
        }
    }
    $todayY = (int) date('Y'); $todayM = (int) date('n'); $todayD = (int) date('j');
    $selDim = (int) date('t', mktime(0, 0, 0, $moisSel, 1, $annee));
    $refDay = ($annee === $todayY && $moisSel === $todayM) ? min($todayD, $selDim) : $selDim;
    $compDatasets = array(); $compRef = array(); $refByKey = array();
    foreach ($moisComp as $mc) {
        $key = $mc['y'] . '-' . $mc['m'];
        $dim = (int) date('t', mktime(0, 0, 0, $mc['m'], 1, $mc['y']));
        // On coupe TOUTES les courbes au jour de référence : comparaison "au même jour" lisible (échelle non écrasée par les mois complets).
        $cum = 0; $arr = array();
        for ($d = 1; $d <= $refDay; $d++) {
            if ($d <= $dim) { $cum += isset($retroJour[$key][$d]) ? $retroJour[$key][$d] : 0; $arr[] = round($cum, 2); }
            else { $arr[] = null; }
        }
        $lbl = $moisLbl[$mc['m'] - 1] . ' ' . $mc['y'];
        $estSel = ($mc['y'] === $annee && $mc['m'] === $moisSel);
        $compDatasets[] = array('label' => $lbl, 'data' => $arr, 'sel' => $estSel);
        $dd = min($refDay, $dim);
        $refByKey[$key] = ($arr[$dd - 1] === null) ? 0 : $arr[$dd - 1];
        $compRef[] = array('label' => $lbl, 'val' => $refByKey[$key]);
    }
    // Résumé : mois sélectionné vs mois précédent, au même jour
    $refSel = isset($refByKey[$annee . '-' . $moisSel]) ? $refByKey[$annee . '-' . $moisSel] : 0;
    $bm = $moisSel - 1; $by = $annee; if ($bm < 1) { $bm = 12; $by--; }
    $refBase = isset($refByKey[$by . '-' . $bm]) ? $refByKey[$by . '-' . $bm] : null;
    $refEvol = ($refBase !== null && $refBase > 0) ? round(($refSel - $refBase) / $refBase * 100, 1) : null;
    ?>
    <p class="muted">Production <?php echo h($LABEL); ?> — année <strong><?php echo $annee; ?></strong> (comparée à <?php echo $anneePrec; ?>), basée sur la date de souscription. Montants = total à rétrocéder (commissions RC DR + honoraires).</p>
    <div class="stats">
        <div class="stat"><b><?php echo $totNbN; ?></b><span>Contrats <?php echo $annee; ?></span></div>
        <div class="stat hl"><b><?php echo euros($totRetroN); ?></b><span>À rétrocéder <?php echo $annee; ?></span></div>
        <div class="stat"><b><?php echo euros($totRetroP); ?></b><span>À rétrocéder <?php echo $anneePrec; ?></span></div>
        <div class="stat"><b style="color:<?php echo ($evol !== null && $evol < 0) ? '#c02b2b' : '#1a7d49'; ?>"><?php echo $evol === null ? '—' : ($evol > 0 ? '+' : '') . number_format($evol, 1, ',', ' ') . ' %'; ?></b><span>Évolution vs <?php echo $anneePrec; ?><?php echo $enCours && $totRetroPDate > 0 ? ' à la même date (' . euros($totRetroPDate) . ')' : ''; ?></span></div>
        <?php if ($estAnneeCourante): ?>
        <div class="stat" style="border-color:#d98a00"><b style="color:#d98a00"><?php echo euros($projMois); ?></b><span>Potentiel <?php echo $moisNom; ?> (projection) · réalisé <?php echo euros($realiseMois); ?> en <?php echo $joursEcoules; ?>/<?php echo $joursMois; ?> j</span></div>
        <?php endif; ?>
    </div>

    <p><a href="<?php echo h(lienCsv()); ?>" style="display:inline-block;background:#1a7d49;color:#fff;padding:8px 14px;border-radius:6px;text-decoration:none">⬇ Exporter en CSV</a></p>

    <div style="display:flex;flex-wrap:wrap;gap:20px;margin-top:16px">
        <div style="flex:1 1 420px;min-width:320px;background:#fff;border:1px solid #e3e8f0;border-radius:8px;padding:14px">
            <strong>Total à rétrocéder par mois</strong>
            <div style="height:300px;margin-top:8px"><canvas id="retroChart"></canvas></div>
        </div>
        <div style="flex:1 1 420px;min-width:320px;background:#fff;border:1px solid #e3e8f0;border-radius:8px;padding:14px">
            <strong>Nombre de contrats par mois</strong>
            <div style="height:300px;margin-top:8px"><canvas id="nbChart"></canvas></div>
        </div>
    </div>

    <div style="background:#fff;border:1px solid #e3e8f0;border-radius:8px;padding:14px;margin-top:20px">
        <strong>Contrats par jour — <?php echo $moisSelNom . ' ' . $annee; ?></strong>
        <div style="height:280px;margin-top:8px"><canvas id="dayChart"></canvas></div>
    </div>

    <div style="background:#fff;border:1px solid #e3e8f0;border-radius:8px;padding:14px;margin-top:20px">
        <strong>Progression cumulée (rétro) — comparaison au même jour</strong>
        <p class="muted" style="margin:4px 0 0">
            Au <strong>jour <?php echo $refDay; ?></strong> :
            <?php foreach ($compRef as $cr): ?>
                <span style="margin-right:14px"><?php echo h($cr['label']); ?> : <strong><?php echo euros($cr['val']); ?></strong></span>
            <?php endforeach; ?>
            <?php if ($refEvol !== null): ?>
                — <strong style="color:<?php echo $refEvol < 0 ? '#c02b2b' : '#1a7d49'; ?>"><?php echo ($refEvol > 0 ? '+' : '') . $refEvol; ?> %</strong> vs comparatif
            <?php endif; ?>
        </p>
        <div style="height:300px;margin-top:8px"><canvas id="compChart"></canvas></div>
    </div>

    <div style="overflow:auto;margin-top:20px">
    <table data-m="serree">
        <thead><tr>
            <th>Mois</th>
            <th class="num">Contrats <?php echo $annee; ?></th><th class="num">À rétrocéder <?php echo $annee; ?></th>
            <th class="num">Contrats <?php echo $anneePrec; ?></th><th class="num">À rétrocéder <?php echo $anneePrec; ?></th>
        </tr></thead>
        <tbody>
        <?php for ($i = 1; $i <= 12; $i++): ?>
            <tr>
                <td><?php echo $moisLbl[$i - 1]; ?></td>
                <td class="num"><?php echo count($gN[$i]); ?></td>
                <td class="num"><?php echo euros($mN[$i]); ?></td>
                <td class="num"><?php echo count($gP[$i]); ?></td>
                <td class="num"><?php echo euros($mP[$i]); ?></td>
            </tr>
        <?php endfor; ?>
        </tbody>
        <tfoot><tr style="font-weight:bold;background:#eef4ff">
            <td>Total</td>
            <td class="num"><?php echo $totNbN; ?></td>
            <td class="num"><?php echo euros($totRetroN); ?></td>
            <td class="num"><?php echo $totNbP; ?></td>
            <td class="num"><?php echo euros($totRetroP); ?></td>
        </tr></tfoot>
    </table>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
    <script>
    (function () {
        if (typeof Chart === 'undefined') { return; }
        var labels = <?php echo json_encode($moisLbl, JSON_UNESCAPED_UNICODE); ?>;
        var retroN = <?php echo json_encode($retroN); ?>, retroP = <?php echo json_encode($retroP); ?>;
        var nbN = <?php echo json_encode($nbN); ?>, nbP = <?php echo json_encode($nbP); ?>;
        var blue = '#1f5eff', gray = '#c9d3e6';
        new Chart(document.getElementById('retroChart'), {
            type: 'bar',
            data: { labels: labels, datasets: [
                { label: '<?php echo $annee; ?>', data: retroN, backgroundColor: blue },
                { label: '<?php echo $anneePrec; ?>', data: retroP, backgroundColor: gray }
            ]},
            options: { responsive: true, maintainAspectRatio: false,
                plugins: { tooltip: { callbacks: { label: function (c) { return c.dataset.label + ' : ' + c.parsed.y.toLocaleString('fr-FR', {minimumFractionDigits: 2}) + ' €'; } } } },
                scales: { y: { beginAtZero: true, ticks: { callback: function (v) { return v.toLocaleString('fr-FR') + ' €'; } } } } }
        });
        new Chart(document.getElementById('nbChart'), {
            type: 'line',
            data: { labels: labels, datasets: [
                { label: '<?php echo $annee; ?>', data: nbN, borderColor: blue, backgroundColor: blue, tension: 0.3 },
                { label: '<?php echo $anneePrec; ?>', data: nbP, borderColor: gray, backgroundColor: gray, tension: 0.3 }
            ]},
            options: { responsive: true, maintainAspectRatio: false, scales: { y: { beginAtZero: true } } }
        });
        var elDay = document.getElementById('dayChart');
        if (elDay) {
            new Chart(elDay, {
                type: 'bar',
                data: { labels: <?php echo json_encode($joursLbl); ?>, datasets: [
                    { label: 'Contrats', data: <?php echo json_encode($nbJour); ?>, backgroundColor: blue }
                ]},
                options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } },
                    scales: { x: { title: { display: true, text: 'Jour du mois' } }, y: { beginAtZero: true, ticks: { precision: 0 } } } }
            });
        }
        var elComp = document.getElementById('compChart');
        if (elComp) {
            var joursRef = []; for (var j = 1; j <= <?php echo (int) $refDay; ?>; j++) { joursRef.push(j); }
            var palette = ['#e05a5a', '#d98a00', '#1a9c5b', '#8a3bc0', '#0aa2c0', '#6f93da', '#b06f00', '#9db4e0', '#c95d9e', '#6c757d', '#2b8a3e', '#e8590c'];
            var eur = function (v) { return v.toLocaleString('fr-FR', { minimumFractionDigits: 2 }) + ' €'; };
            var ds = <?php echo json_encode($compDatasets); ?>.map(function (m, i) {
                var col = m.sel ? '#1f5eff' : palette[i % palette.length];
                return { label: m.label, data: m.data, borderColor: col, backgroundColor: col,
                         borderWidth: m.sel ? 3 : 1.5, tension: 0.2, spanGaps: false, pointRadius: 0 };
            });
            new Chart(elComp, {
                type: 'line',
                data: { labels: joursRef, datasets: ds },
                options: { responsive: true, maintainAspectRatio: false, interaction: { mode: 'index', intersect: false },
                    plugins: { tooltip: { callbacks: { label: function (c) { return c.dataset.label + ' : ' + eur(c.parsed.y); } } } },
                    scales: { x: { title: { display: true, text: 'Jour du mois' } }, y: { beginAtZero: true, ticks: { callback: function (v) { return v.toLocaleString('fr-FR') + ' €'; } }, title: { display: true, text: 'Rétro cumulée' } } } }
            });
        }
    })();
    </script>
    </body></html>
    <?php
    exit;
}

// =================================================================
//  VUE CONCURRENCE (positionnement de notre marque blanche
//  face aux autres apporteurs du groupe GP — jl_app.lettrage = 'GP')
// =================================================================
if ($vue === 'concurrence') {
    $moisLbl = array('Jan', 'Fév', 'Mar', 'Avr', 'Mai', 'Juin', 'Juil', 'Août', 'Sep', 'Oct', 'Nov', 'Déc');
    $debAn = sprintf('%04d-01-01', $annee);
    $finAn = sprintf('%04d-01-01', $annee + 1);

    // Toutes les demandes GP de l'année (devis + contrats), 1 ligne = 1 demande.
    // On classe ensuite en PHP : contrat validé (status 'V' + num_contrat) vs devis (sans num_contrat).
    $sqlG = "SELECT g.id_app, a.societe, a.nom, a.prenom,
                    MONTH(g.date_demande) AS m, DATE(g.date_demande) AS jour,
                    g.type_contrat, g.prix_formule, g.num_contrat, g.status,
                    v.categorie AS categorie
             FROM jl_garantie g
             INNER JOIN jl_app a ON a.id = g.id_app
             LEFT JOIN jl_vehicule v ON v.id = g.id_vehi
             WHERE a.lettrage = 'GP'
               AND g.date_demande >= ? AND g.date_demande < ?";
    $stG = $pdo->prepare($sqlG);
    $stG->execute(array($debAn, $finAn));
    $rowsG = $stG->fetchAll();

    // Agrégation par apporteur.
    $nousSet = array(); foreach ($ids as $iid) { $nousSet[(int) $iid] = 1; }
    $app = array();
    foreach ($rowsG as $r) {
        $aid = (int) $r['id_app'];
        if (!isset($app[$aid])) {
            $soc = ($r['societe'] !== '' && $r['societe'] !== null) ? $r['societe'] : trim($r['nom'] . ' ' . $r['prenom']);
            if ($soc === '') { $soc = 'Apporteur #' . $aid; }
            $app[$aid] = array('societe' => $soc, 'nb_an' => 0, 'ca_an' => 0.0,
                               'nbMois' => array_fill(1, 12, 0), 'nb_per' => 0, 'ca_per' => 0.0,
                               'mix' => array(), 'cat' => array(),
                               'dev_per' => 0, 'dev_an' => 0, 'nous' => isset($nousSet[$aid]));
        }
        $m = (int) $r['m'];
        $j = substr((string) $r['jour'], 0, 10);
        $dansPer = ($j >= $date_deb && $j <= $date_fin);
        $estContrat = (trim((string) $r['num_contrat']) !== '' && $r['status'] === 'V');
        $estDevis = (trim((string) $r['num_contrat']) === '' && $r['status'] === 'V');
        if ($estContrat) {
            $ca = num($r['prix_formule']);
            $app[$aid]['nb_an']++; $app[$aid]['ca_an'] += $ca;
            if ($m >= 1 && $m <= 12) { $app[$aid]['nbMois'][$m]++; }
            if ($dansPer) { $app[$aid]['nb_per']++; $app[$aid]['ca_per'] += $ca; }
            $tc = trim((string) $r['type_contrat']); if ($tc === '') { $tc = '(n.c.)'; }
            if (!isset($app[$aid]['mix'][$tc])) { $app[$aid]['mix'][$tc] = 0; }
            $app[$aid]['mix'][$tc]++;
            $cat = trim((string) $r['categorie']); if ($cat === '') { $cat = '(n.c.)'; }
            if (!isset($app[$aid]['cat'][$cat])) { $app[$aid]['cat'][$cat] = 0; }
            $app[$aid]['cat'][$cat]++;
        } elseif ($estDevis) {
            $app[$aid]['dev_an']++;
            if ($dansPer) { $app[$aid]['dev_per']++; }
        }
    }

    // Peer group = apporteurs GP ayant produit au moins un contrat validé cette année
    // (un apporteur qui n'a fait que des devis ne fausse pas le classement).
    foreach ($app as $aid => $a) { if ($a['nb_an'] == 0) { unset($app[$aid]); } }

    // Totaux GP + agrégat "nous".
    $nbApp = count($app);
    $totNbAn = 0; $totCaAn = 0; $totNbPer = 0; $totCaPer = 0; $totDevPer = 0; $totDevAn = 0;
    $gpMix = array(); $gpCat = array();
    $nousNbPer = 0; $nousCaPer = 0; $nousNbAn = 0; $nousCaAn = 0; $nousDevPer = 0;
    $nousMix = array(); $nousCat = array(); $nbNousApp = 0;
    foreach ($app as $a) {
        $totNbAn += $a['nb_an']; $totCaAn += $a['ca_an']; $totNbPer += $a['nb_per']; $totCaPer += $a['ca_per'];
        $totDevPer += $a['dev_per']; $totDevAn += $a['dev_an'];
        foreach ($a['mix'] as $t => $n) { if (!isset($gpMix[$t])) { $gpMix[$t] = 0; } $gpMix[$t] += $n; }
        foreach ($a['cat'] as $t => $n) { if (!isset($gpCat[$t])) { $gpCat[$t] = 0; } $gpCat[$t] += $n; }
        if ($a['nous']) {
            $nbNousApp++;
            $nousNbPer += $a['nb_per']; $nousCaPer += $a['ca_per']; $nousNbAn += $a['nb_an']; $nousCaAn += $a['ca_an'];
            $nousDevPer += $a['dev_per'];
            foreach ($a['mix'] as $t => $n) { if (!isset($nousMix[$t])) { $nousMix[$t] = 0; } $nousMix[$t] += $n; }
            foreach ($a['cat'] as $t => $n) { if (!isset($nousCat[$t])) { $nousCat[$t] = 0; } $nousCat[$t] += $n; }
        }
    }

    // Classement par période (nb de contrats desc, puis CA desc).
    $listPer = array();
    foreach ($app as $aid => $a) {
        $listPer[] = array('id' => $aid, 'societe' => $a['societe'], 'nb' => $a['nb_per'], 'ca' => $a['ca_per'],
                           'nb_an' => $a['nb_an'], 'ca_an' => $a['ca_an'], 'nous' => $a['nous'],
                           'panier' => ($a['nb_per'] > 0 ? $a['ca_per'] / $a['nb_per'] : 0));
    }
    usort($listPer, 'concTriPer');
    // Rang (période) : notre meilleur rang.
    $rangNous = null;
    foreach ($listPer as $i => $row) { if ($row['nous'] && ($rangNous === null || ($i + 1) < $rangNous)) { $rangNous = $i + 1; } }

    // Classement annuel (pour le rang annuel).
    $listAn = $listPer; usort($listAn, 'concTriAn');
    $rangNousAn = null;
    foreach ($listAn as $i => $row) { if ($row['nous'] && ($rangNousAn === null || ($i + 1) < $rangNousAn)) { $rangNousAn = $i + 1; } }

    $partPer = ($totNbPer > 0) ? round($nousNbPer / $totNbPer * 100, 1) : 0;
    $partAn = ($totNbAn > 0) ? round($nousNbAn / $totNbAn * 100, 1) : 0;
    $panierNous = ($nousNbPer > 0) ? $nousCaPer / $nousNbPer : 0;
    $panierGP = ($totNbPer > 0) ? $totCaPer / $totNbPer : 0;

    // Export CSV du classement (période).
    if ($EXPORT === 'csv') {
        $csv = array(array('Rang', 'Societe', 'Contrats periode', 'Part %', 'CA periode', 'Panier moyen', 'Contrats annee', 'CA annee', 'Nous'));
        foreach ($listPer as $i => $row) {
            $part = ($totNbPer > 0) ? round($row['nb'] / $totNbPer * 100, 1) : 0;
            $csv[] = array($i + 1, $row['societe'], $row['nb'], $part, round($row['ca'], 2),
                           round($row['panier'], 2), $row['nb_an'], round($row['ca_an'], 2), $row['nous'] ? 'OUI' : '');
        }
        csvOut('concurrence_gp_' . $annee . '.csv', $csv);
    }

    // ── Données graphiques ────────────────────────────────────────
    // 1) Part de marché (période) : top 10 par contrats + nos apporteurs.
    $topPer = array_slice($listPer, 0, 10);
    $inTop = array(); foreach ($topPer as $t) { $inTop[$t['id']] = 1; }
    foreach ($listPer as $row) { if ($row['nous'] && !isset($inTop[$row['id']])) { $topPer[] = $row; $inTop[$row['id']] = 1; } }
    $barLbl = array(); $barVal = array(); $barCol = array();
    foreach ($topPer as $row) {
        $barLbl[] = $row['societe'];
        $barVal[] = $row['nb'];
        $barCol[] = $row['nous'] ? '#1f5eff' : '#9db4e0';
    }

    // 2) Progression cumulée par mois (année) : top 5 par contrats annuels + nous.
    $listAnTop = $listAn;
    $sel5 = array(); $seen = array();
    foreach ($listAnTop as $row) { if (count($sel5) >= 5) { break; } $sel5[] = $row['id']; $seen[$row['id']] = 1; }
    foreach ($listAnTop as $row) { if ($row['nous'] && !isset($seen[$row['id']])) { $sel5[] = $row['id']; $seen[$row['id']] = 1; } }
    $maxMois = ($annee === (int) date('Y')) ? (int) date('n') : 12;
    $paletteC = array('#e05a5a', '#d98a00', '#1a9c5b', '#8a3bc0', '#0aa2c0', '#b06f00', '#c95d9e', '#6c757d');
    $lineDatasets = array(); $ci = 0;
    foreach ($sel5 as $aid) {
        if (!isset($app[$aid])) { continue; }
        $a = $app[$aid]; $cum = 0; $data = array();
        for ($m = 1; $m <= $maxMois; $m++) { $cum += $a['nbMois'][$m]; $data[] = $cum; }
        $estNous = $a['nous'];
        $lineDatasets[] = array('label' => $a['societe'], 'data' => $data, 'nous' => $estNous,
                                'col' => $estNous ? '#1f5eff' : $paletteC[$ci % count($paletteC)]);
        if (!$estNous) { $ci++; }
    }
    $lineLbl = array(); for ($m = 1; $m <= $maxMois; $m++) { $lineLbl[] = $moisLbl[$m - 1]; }

    // 3) Panier moyen (période) : top 10 volume, ordonné, nous en évidence.
    $panLbl = array(); $panVal = array(); $panCol = array();
    foreach ($topPer as $row) {
        $panLbl[] = $row['societe'];
        $panVal[] = round($row['panier'], 2);
        $panCol[] = $row['nous'] ? '#1f5eff' : '#9db4e0';
    }

    // 5) Taux de transformation devis → contrat (période) : nous vs moyenne GP (KPI).
    $txNous = ($nousNbPer + $nousDevPer > 0) ? round($nousNbPer / ($nousNbPer + $nousDevPer) * 100, 1) : 0;
    $txGP   = ($totNbPer + $totDevPer > 0) ? round($totNbPer / ($totNbPer + $totDevPer) * 100, 1) : 0;

    // 6) Mix catégorie de véhicule (année) : notre répartition vs moyenne GP.
    arsort($gpCat);
    $catTop = array_slice(array_keys($gpCat), 0, 6);
    $catLbl = array(); $catNous = array(); $catGP = array();
    foreach ($catTop as $t) {
        $catLbl[] = $t;
        $catNous[] = ($nousNbAn > 0) ? round((isset($nousCat[$t]) ? $nousCat[$t] : 0) / $nousNbAn * 100, 1) : 0;
        $catGP[] = ($totNbAn > 0) ? round($gpCat[$t] / $totNbAn * 100, 1) : 0;
    }

    // ── Rendu ─────────────────────────────────────────────────────
    ?>
    <p class="muted">Comparaison de notre marque blanche (<strong><?php echo h($LABEL); ?></strong>) aux autres apporteurs du groupe <strong>GP</strong> (jl_app.lettrage = 'GP'), sur les contrats validés (status « V »). Année <strong><?php echo $annee; ?></strong> pour les graphiques ; classement sur la période <strong><?php echo dateFr($date_deb); ?> → <?php echo dateFr($date_fin); ?></strong>.</p>

    <?php if ($nbApp === 0): ?>
        <div class="box"><p class="no">Aucun contrat GP trouvé pour <?php echo $annee; ?>.</p>
        <p class="muted">Vérifie que des apporteurs ont bien <code>lettrage = 'GP'</code> et des contrats <code>status = 'V'</code> sur l'année sélectionnée.</p></div>
    <?php else: ?>

    <div class="stats">
        <div class="stat hl"><b>#<?php echo $rangNous !== null ? $rangNous : '—'; ?><span style="font-size:14px;color:#666"> / <?php echo $nbApp; ?></span></b><span>Notre rang (période)<?php echo $nbNousApp > 1 ? ' · ' . $nbNousApp . ' comptes' : ''; ?></span></div>
        <div class="stat"><b><?php echo $nousNbPer; ?></b><span>Nos contrats (période) · <?php echo $partPer; ?> % du GP</span></div>
        <div class="stat"><b><?php echo $totNbPer; ?></b><span>Total contrats GP (période) · <?php echo $nbApp; ?> apporteurs</span></div>
        <div class="stat"><b style="color:<?php echo $panierNous >= $panierGP ? '#1a7d49' : '#c02b2b'; ?>"><?php echo euros($panierNous); ?></b><span>Notre panier moyen · moy. GP <?php echo euros($panierGP); ?></span></div>
        <div class="stat"><b style="color:<?php echo $txNous >= $txGP ? '#1a7d49' : '#c02b2b'; ?>"><?php echo $txNous; ?> %</b><span>Taux transfo devis→contrat · moy. GP <?php echo $txGP; ?> %</span></div>
        <div class="stat"><b>#<?php echo $rangNousAn !== null ? $rangNousAn : '—'; ?></b><span>Rang annuel · <?php echo $partAn; ?> % du GP (<?php echo $nousNbAn; ?>/<?php echo $totNbAn; ?>)</span></div>
    </div>

    <p><a href="<?php echo h(lienCsv()); ?>" style="display:inline-block;background:#1a7d49;color:#fff;padding:8px 14px;border-radius:6px;text-decoration:none">⬇ Exporter le classement (CSV)</a></p>

    <div style="display:flex;flex-wrap:wrap;gap:20px;margin-top:16px">
        <div style="flex:1 1 460px;min-width:320px;background:#fff;border:1px solid #e3e8f0;border-radius:8px;padding:14px">
            <strong>Contrats par apporteur — période (nous en bleu)</strong>
            <div style="height:320px;margin-top:8px"><canvas id="cMarket"></canvas></div>
        </div>
        <div style="flex:1 1 460px;min-width:320px;background:#fff;border:1px solid #e3e8f0;border-radius:8px;padding:14px">
            <strong>Progression cumulée des contrats — <?php echo $annee; ?></strong>
            <div style="height:320px;margin-top:8px"><canvas id="cLine"></canvas></div>
        </div>
        <div style="flex:1 1 460px;min-width:320px;background:#fff;border:1px solid #e3e8f0;border-radius:8px;padding:14px">
            <strong>Panier moyen (prix formule) — période</strong>
            <div style="height:320px;margin-top:8px"><canvas id="cPanier"></canvas></div>
        </div>
        <div style="flex:1 1 460px;min-width:320px;background:#fff;border:1px solid #e3e8f0;border-radius:8px;padding:14px">
            <strong>Mix catégorie véhicule — nous vs moyenne GP (<?php echo $annee; ?>)</strong>
            <div style="height:320px;margin-top:8px"><canvas id="cCat"></canvas></div>
        </div>
    </div>

    <h2>Classement des apporteurs GP — période</h2>
    <div style="overflow:auto">
    <table data-m="cartes" data-titre="1,2" data-fort="3">
        <thead><tr>
            <th>#</th><th>Apporteur</th>
            <th class="num">Contrats (période)</th><th class="num">Part %</th>
            <th class="num">CA période</th><th class="num">Panier moyen</th>
            <th class="num">Contrats <?php echo $annee; ?></th><th class="num">CA <?php echo $annee; ?></th>
        </tr></thead>
        <tbody>
        <?php foreach ($listPer as $i => $row): $part = ($totNbPer > 0) ? round($row['nb'] / $totNbPer * 100, 1) : 0; ?>
            <tr<?php echo $row['nous'] ? ' style="background:#eef3ff;font-weight:600"' : ''; ?>>
                <td class="ctr"><?php echo $i + 1; ?></td>
                <td><?php echo h($row['societe']); ?><?php echo $row['nous'] ? ' <span style="color:#1f5eff">◆ nous</span>' : ''; ?></td>
                <td class="num"><?php echo $row['nb']; ?></td>
                <td class="num"><?php echo $part; ?> %</td>
                <td class="num"><?php echo euros($row['ca']); ?></td>
                <td class="num"><?php echo euros($row['panier']); ?></td>
                <td class="num"><?php echo $row['nb_an']; ?></td>
                <td class="num"><?php echo euros($row['ca_an']); ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
    <script>
    (function () {
        var eur = function (v) { return v.toLocaleString('fr-FR', { minimumFractionDigits: 2 }) + ' €'; };
        var horiz = { indexAxis: 'y', responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } } };

        var elM = document.getElementById('cMarket');
        if (elM) {
            new Chart(elM, { type: 'bar',
                data: { labels: <?php echo json_encode($barLbl); ?>, datasets: [{ data: <?php echo json_encode($barVal); ?>, backgroundColor: <?php echo json_encode($barCol); ?> }] },
                options: { indexAxis: 'y', responsive: true, maintainAspectRatio: false,
                    plugins: { legend: { display: false }, tooltip: { callbacks: { label: function (c) { var t = <?php echo (int) $totNbPer; ?>; var p = t ? (c.parsed.x / t * 100).toFixed(1) : 0; return c.parsed.x + ' contrats (' + p + ' %)'; } } } },
                    scales: { x: { beginAtZero: true, ticks: { precision: 0 } } } } });
        }

        var elL = document.getElementById('cLine');
        if (elL) {
            var lds = <?php echo json_encode($lineDatasets); ?>.map(function (m) {
                return { label: m.label, data: m.data, borderColor: m.col, backgroundColor: m.col,
                         borderWidth: m.nous ? 3 : 1.5, tension: 0.2, pointRadius: 0 };
            });
            new Chart(elL, { type: 'line',
                data: { labels: <?php echo json_encode($lineLbl); ?>, datasets: lds },
                options: { responsive: true, maintainAspectRatio: false, interaction: { mode: 'index', intersect: false },
                    scales: { y: { beginAtZero: true, ticks: { precision: 0 }, title: { display: true, text: 'Contrats cumulés' } } } } });
        }

        var elP = document.getElementById('cPanier');
        if (elP) {
            new Chart(elP, { type: 'bar',
                data: { labels: <?php echo json_encode($panLbl); ?>, datasets: [{ data: <?php echo json_encode($panVal); ?>, backgroundColor: <?php echo json_encode($panCol); ?> }] },
                options: { indexAxis: 'y', responsive: true, maintainAspectRatio: false,
                    plugins: { legend: { display: false }, tooltip: { callbacks: { label: function (c) { return eur(c.parsed.x); } } } },
                    scales: { x: { beginAtZero: true, ticks: { callback: function (v) { return v.toLocaleString('fr-FR') + ' €'; } } } } } });
        }

        var elC = document.getElementById('cCat');
        if (elC) {
            new Chart(elC, { type: 'bar',
                data: { labels: <?php echo json_encode($catLbl); ?>, datasets: [
                    { label: 'MCJ COURTAGE', data: <?php echo json_encode($catNous); ?>, backgroundColor: '#1f5eff' },
                    { label: 'Moyenne GP', data: <?php echo json_encode($catGP); ?>, backgroundColor: '#9db4e0' } ] },
                options: { responsive: true, maintainAspectRatio: false,
                    plugins: { tooltip: { callbacks: { label: function (c) { return c.dataset.label + ' : ' + c.parsed.y + ' %'; } } } },
                    scales: { y: { beginAtZero: true, ticks: { callback: function (v) { return v + ' %'; } }, title: { display: true, text: '% des contrats' } } } } });
        }
    })();
    </script>
    <?php endif; ?>
    </body></html>
    <?php
    exit;
}

// =================================================================
//  VUE ACTIVITÉ : contrats du jour / semaine / mois / année,
//  prévision de fin de période et comparaison avec l'an dernier
//  (calculs dans activite.php)
// =================================================================
if ($vue === 'activite') {
    $now = time();
    // Horodatages des contrats validés (num_contrat + statut V) depuis une date donnée.
    $horodatages = function ($sql, $params) use ($pdo) {
        $st = $pdo->prepare($sql); $st->execute($params); $out = array();
        foreach ($st->fetchAll() as $r) { $t = strtotime($r['d']); if ($t) { $out[] = $t; } }
        return $out;
    };
    $debut = activiteDebut($now);
    $mcj = array();
    if ($idsUsed) {
        $in = implode(',', array_fill(0, count($idsUsed), '?'));
        $p = $idsUsed; $p[] = $debut;
        $mcj = $horodatages("SELECT g.date_demande AS d FROM jl_garantie g
                             WHERE g.id_app IN ($in) AND g.num_contrat <> '' AND g.status = 'V' AND g.date_demande >= ?", $p);
    }
    // Ensemble des courtiers iframeurs = groupe GP (MCJ inclus) : une seule lecture de la base pour le modèle, la période choisie
    // et les mêmes dates l'an dernier (détail par iframeur).
    $debN1 = date('Y-m-d', actAnMoins1(strtotime($date_deb)));
    $finN1 = date('Y-m-d', actAnMoins1(strtotime($date_fin)));
    $nomsGp = array();
    foreach ($pdo->query("SELECT id, societe, nom, prenom FROM jl_app WHERE lettrage = 'GP'")->fetchAll() as $r) {
        $nomsGp[(int) $r['id']] = ($r['societe'] !== '' && $r['societe'] !== null) ? $r['societe'] : trim($r['nom'] . ' ' . $r['prenom']);
    }
    $gp = array(); $gpN1 = array(); $gpPer = array();
    $st = $pdo->prepare("SELECT g.date_demande AS d, g.id_app FROM jl_garantie g INNER JOIN jl_app a ON a.id = g.id_app
                         WHERE a.lettrage = 'GP' AND g.num_contrat <> '' AND g.status = 'V' AND g.date_demande >= ?");
    $st->execute(array(min($debut, $debN1 . ' 00:00:00', $date_deb . ' 00:00:00')));
    while ($r = $st->fetch()) {
        $t = strtotime($r['d']); if (!$t) { continue; }
        $j = substr($r['d'], 0, 10);
        if ($r['d'] >= $debut) { $gp[] = $t; }
        if ($j >= $debN1 && $j <= $finN1) { $gpN1[] = array('t' => $t, 'app' => (int) $r['id_app']); }
        if ($j >= $date_deb && $j <= $date_fin) { $gpPer[] = $t; }
    }
    // GP d'abord : sa saisonnalité de l'an dernier (le marché) sert aussi au modèle de MCJ, sans historique N-1.
    // Calibration des fourchettes mise en cache pour la journée (hors public_html).
    $cacheCal = function ($qui) use ($now) { return dirname(dirname(__FILE__)) . '/mcj_api_data/prevision_cache/' . $qui . '-' . date('Y-m-d', $now) . '.json'; };
    $cacheMcj = dirname(dirname(__FILE__)) . '/mcj_api_data/prevision_cache/mcj-' . md5(implode(',', $idsUsed)) . '-' . date('Y-m-d', $now) . '.json'; // propre à la société choisie
    $G = activiteCalcul($gp, $now, null, $cacheCal('gp'));
    $A = activiteCalcul($mcj, $now, $G['comptes'], $cacheMcj);

    // ── Période choisie : iframeurs aux mêmes dates l'an dernier (détail par iframeur) et cette année ──
    $IF = activiteIframeurs($gpN1, $gpPer, $nomsGp, $date_deb, $date_fin, $now);

    // Rétro MCJ sur la période (même calcul que la Production), contrats validés.
    $retroPer = 0.0; $gidsPer = array();
    if ($idsUsed) {
        $in = implode(',', array_fill(0, count($idsUsed), '?'));
        $st = $pdo->prepare("SELECT g.id AS gid, g.id_app, g.prix_assitance, g.prix_pj, g.id_lb2,
                                    r.note3, r.pa, r.marge AS r_marge, r.honoraire AS r_hono, r.etat, v.categorie AS categorie
                             FROM jl_garantie g
                             JOIN jl_reglement r ON r.id_garantie = g.id
                             LEFT JOIN jl_vehicule v ON v.id = g.id_vehi
                             WHERE g.id_app IN ($in) AND g.num_contrat <> '' AND g.status = 'V' AND DATE(g.date_demande) BETWEEN ? AND ?");
        $p = $idsUsed; $p[] = $date_deb; $p[] = $date_fin;
        $st->execute($p);
        foreach ($st->fetchAll() as $r) {
            $mb = isset($apMap[(int) $r['id_app']]) ? $apMap[(int) $r['id_app']]['mb'] : 0;
            $retroPer += retroLigne($r, $mb);
            $gidsPer[(int) $r['gid']] = 1;
        }
    }
    $nbPer = count($gidsPer);
    $joursEcoules = 0;
    for ($x = strtotime($date_deb); $x <= strtotime(min($date_fin, date('Y-m-d', $now))); $x = actDecale($x, 1)) { $joursEcoules++; }
    $P = $A['periodes']; $PG = $G['periodes'];
    $mcjN1 = $P['annee']['n1Total'] > 0; // MCJ a-t-il un historique l'an dernier ?

    $jSem = array(1 => 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi', 'dimanche');
    $mNom = array(1 => 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre');
    $jourTxt = function ($ts) use ($jSem, $mNom) { return $jSem[(int) date('N', $ts)] . ' ' . (int) date('j', $ts) . ' ' . $mNom[(int) date('n', $ts)]; };
    $nbTxt = function ($v) { return number_format(round($v), 0, ',', ' '); };
    $s = function ($v) { return round($v) > 1 ? 's' : ''; }; // accord du pluriel
    $evol = function ($v, $ref, $lib) {
        if (!$ref) { return ''; }
        $e = round(($v - $ref) / $ref * 100);
        return '<span class="ac-evol ' . ($e >= 0 ? 'ac-bon' : 'ac-mauvais') . '">' . ($e >= 0 ? '▲ +' : '▼ ') . $e . ' % ' . h($lib) . '</span>';
    };
    $part = function ($a, $b) { return $b > 0 ? number_format($a / $b * 100, 1, ',', ' ') . ' %' : '—'; };
    $fourch = function ($f) use ($nbTxt) { return $f ? 'entre ' . $nbTxt($f[0]) . ' et ' . $nbTxt($f[1]) : ''; };
    $pct = function ($v, $dec = 0) { return number_format($v * 100, $dec, ',', ' ') . ' %'; };
    $jCourt = array(1 => 'lun', 'mar', 'mer', 'jeu', 'ven', 'sam', 'dim');
    $heure = date('G\hi', $now);
    $an = (int) date('Y', $now); $an1 = $an - 1;
    $moisCourant = $mNom[(int) date('n', $now)];
    $cles = array('jour', 'semaine', 'mois', 'annee');
    $titres = array(
        'jour'    => array('Aujourd\'hui', ucfirst($jourTxt($now)), 'à ' . $heure, 'à la même heure'),
        'semaine' => array('Cette semaine', 'du lundi au dimanche', 'à ce jour', 'au même moment'),
        'mois'    => array('Ce mois-ci', ucfirst($moisCourant) . ' ' . $an, 'à ce jour', 'au même moment'),
        'annee'   => array('Depuis le 1er janvier', 'année ' . $an, 'à ce jour', 'à la même date'),
    );
    // Part de MCJ dans les iframeurs, mois par mois de l'année en cours.
    $partLbl = array(); $partVal = array(); $moisCourt = array('Jan', 'Fév', 'Mar', 'Avr', 'Mai', 'Juin', 'Juil', 'Août', 'Sep', 'Oct', 'Nov', 'Déc');
    for ($m = 1; $m <= (int) date('n', $now); $m++) {
        $partLbl[] = $moisCourt[$m - 1];
        $partVal[] = $G['parMoisN'][$m] > 0 ? round($A['parMoisN'][$m] / $G['parMoisN'][$m] * 100, 2) : 0;
    }
    ?>
    <style>
    .ac h2{border:0;margin:0;padding:0;font-size:26px;letter-spacing:-.02em}
    .ac h3{margin:0 0 4px;font-size:15px;font-weight:650}
    .ac-tete{margin:22px 0 16px} .ac-tete p,.ac-sous{margin:4px 0 0;color:#52514e;font-size:13px}
    .ac-cartes{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px}
    .ac-carte{background:#fff;border:1px solid rgba(11,11,11,.08);border-radius:16px;padding:18px 20px;box-shadow:0 1px 2px rgba(16,24,40,.04),0 4px 14px rgba(16,24,40,.04)}
    .ac-carte.ac-une{background:linear-gradient(135deg,#0d2350 0%,#173f9e 60%,#1f5eff 100%);color:#fff;border:0;box-shadow:0 12px 30px rgba(23,63,158,.25)}
    .ac-lib{font-size:14px;font-weight:650} .ac-date{font-size:12px;color:#898781;margin-top:2px}
    .ac-une .ac-date,.ac-une .ac-n1,.ac-une .ac-ligne,.ac-une .ac-gp{color:rgba(255,255,255,.88)}
    .ac-val{font-size:40px;font-weight:700;letter-spacing:-.03em;line-height:1.1;margin:12px 0 2px}
    .ac-val small{font-size:14px;font-weight:500;letter-spacing:0;opacity:.75}
    .ac-ligne{font-size:14px;color:#0b0b0b;margin:4px 0 8px}
    .ac-gp,.ac-n1{font-size:12px;color:#52514e;line-height:1.6;border-top:1px solid rgba(11,11,11,.08);padding-top:10px;margin-top:10px}
    .ac-une .ac-gp,.ac-une .ac-n1{border-top-color:rgba(255,255,255,.2)}
    .ac-gp b,.ac-n1 b{font-weight:650}
    .ac-part{display:flex;justify-content:space-between;align-items:baseline;margin-top:6px;font-size:13px}
    .ac-part strong{font-size:16px}
    .ac-evol{display:inline-block;font-size:12px;font-weight:650;padding:3px 10px;border-radius:999px;background:#f3f5f9;margin-top:6px}
    .ac-une .ac-evol{background:#fff}
    .ac-bon{color:#006300} .ac-mauvais{color:#d03b3b}
    .ac-graphes{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px;margin-top:16px}
    .ac-graph{position:relative;height:280px;margin-top:12px}
    .ac-pied{margin-top:14px;font-size:12px;color:#898781}
    .ac-n1bloc,.ac-retro{margin-bottom:16px}
    .ac-resume{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin:14px 0 4px}
    .ac-resume b{display:block;font-size:24px;font-weight:700;letter-spacing:-.02em;color:#0b0b0b}
    .ac-resume span{font-size:12px;color:#52514e}
    .ac-n1grille{display:grid;grid-template-columns:minmax(0,3fr) minmax(0,1fr);gap:18px;align-items:start}
    .ac-top ol{margin:10px 0 0;padding:0;list-style:none;counter-reset:rang}
    .ac-top li{display:flex;justify-content:space-between;gap:8px;font-size:13px;padding:6px 0;border-bottom:1px solid #eef0f4;counter-increment:rang}
    .ac-top li span:before{content:counter(rang) ". ";color:#898781}
    .ac-top li b{font-variant-numeric:tabular-nums}
    .ac-fourch{font-size:13px;margin:0 0 6px;color:#52514e} .ac-une .ac-fourch{color:rgba(255,255,255,.88)}
    .ac-modele{margin-top:16px}
    .ac-tab{width:100%;border-collapse:collapse;margin-top:10px;font-size:13px}
    .ac-tab th,.ac-tab td{text-align:left;vertical-align:top;padding:8px 10px;border:0;border-bottom:1px solid #eef0f4;white-space:normal;line-height:1.5}
    .ac-tab th{font-size:12px;color:#52514e;font-weight:650;background:none}
    .ac-tab td:first-child{color:#52514e;width:22%}
    .ac-tab td:nth-child(2),.ac-tab td:nth-child(3){width:39%}
    .ac-tab small{color:#898781}
    @media (max-width:700px){
      .ac-tab thead{display:none}
      .ac-tab tr,.ac-tab td{display:block;width:auto!important}
      .ac-tab tr{padding:8px 0;border-bottom:1px solid #eef0f4}
      .ac-tab td{border:0;padding:2px 0}
      .ac-tab td:first-child{font-weight:650;color:#0b0b0b}
      .ac-tab td:nth-child(2):before{content:"MCJ : ";color:#52514e;font-weight:650}
      .ac-tab td:nth-child(3):before{content:"Tous les iframeurs : ";color:#52514e;font-weight:650}
    }
    @media (max-width:900px){.ac-resume{grid-template-columns:repeat(2,minmax(0,1fr))}.ac-n1grille{grid-template-columns:minmax(0,1fr)}}
    @media (max-width:1100px){.ac-cartes{grid-template-columns:repeat(2,minmax(0,1fr))}.ac-graphes{grid-template-columns:minmax(0,1fr)}}
    @media (max-width:600px){.ac-cartes{grid-template-columns:minmax(0,1fr)}}
    </style>

    <div class="ac">
        <div class="ac-tete">
            <h2>Activité</h2>
            <p>MCJ COURTAGE comparé à l'ensemble des courtiers iframeurs (groupe GP) · contrats validés (statut V), à la date de souscription ·
               mis à jour à <?php echo $heure; ?>, actualisation automatique toutes les 5 minutes</p>
        </div>

        <section class="ac-carte ac-n1bloc">
            <h3>Les iframeurs l'an dernier, du <?php echo dateFr($debN1); ?> au <?php echo dateFr($finN1); ?></h3>
            <p class="ac-sous">Mêmes dates qu'en <?php echo $an; ?>, jour par jour · survole un jour pour voir le détail par iframeur</p>
            <div class="ac-resume">
                <div><b><?php echo $nbTxt($IF['totN1']); ?></b><span>contrats l'an dernier sur la période</span></div>
                <div><b><?php echo $IF['jours'] ? number_format($IF['totN1'] / $IF['jours'], 1, ',', ' ') : '0'; ?></b><span>par jour en moyenne</span></div>
                <div><b><?php echo $IF['actifs']; ?></b><span>iframeurs actifs</span></div>
                <div><b><?php echo $nbTxt($IF['totN']); ?></b><span>cette année jusqu'à maintenant
                    (<?php echo $nbTxt($IF['totN1ADate']); ?> l'an dernier aux mêmes dates, jusqu'à la même heure)</span>
                    <?php echo $evol($IF['totN'], $IF['totN1ADate'], 'vs ' . $an1); ?></div>
            </div>
            <div class="ac-n1grille">
                <div class="ac-graph"><canvas id="acN1Jours" role="img" aria-label="Contrats des iframeurs par jour sur la période, l'an dernier et cette année"></canvas></div>
                <div class="ac-top">
                    <div class="ac-lib">Iframeurs les plus actifs</div>
                    <div class="ac-date">l'an dernier sur la période</div>
                    <ol>
                    <?php foreach ($IF['top'] as $tp): ?>
                        <li><span><?php echo h($tp[0]); ?></span><b><?php echo $nbTxt($tp[1]); ?></b></li>
                    <?php endforeach; ?>
                    <?php if (!$IF['top']): ?><li class="ac-date">Aucun contrat l'an dernier sur ces dates.</li><?php endif; ?>
                    </ol>
                </div>
            </div>
        </section>

        <section class="ac-carte ac-retro">
            <h3>Rétro MCJ du <?php echo dateFr($date_deb); ?> au <?php echo dateFr($date_fin); ?></h3>
            <div class="ac-resume">
                <div><b><?php echo $nbPer ? euros($retroPer / $nbPer) : '—'; ?></b><span>rétro moyenne par contrat</span></div>
                <div><b><?php echo euros($retroPer); ?></b><span>rétro totale</span></div>
                <div><b><?php echo $nbTxt($nbPer); ?></b><span>contrat<?php echo $s($nbPer); ?> validé<?php echo $s($nbPer); ?></span></div>
                <div><b><?php echo $joursEcoules ? euros($retroPer / $joursEcoules) : '—'; ?></b><span>rétro moyenne par jour (<?php echo $joursEcoules; ?> j écoulé<?php echo $s($joursEcoules); ?>)</span></div>
            </div>
        </section>

        <div class="ac-cartes">
        <?php foreach ($cles as $i => $k): $v = $P[$k]; $g = $PG[$k]; $t = $titres[$k]; $annee = $k === 'annee'; ?>
            <div class="ac-carte<?php echo $i === 0 ? ' ac-une' : ''; ?>">
                <div class="ac-lib"><?php echo h($t[0]); ?></div>
                <div class="ac-date"><?php echo h($t[1]); ?></div>
                <?php if ($annee || $v['prevision'] === null): ?>
                    <div class="ac-val"><?php echo $nbTxt($v['reel']); ?> <small>contrat<?php echo $s($v['reel']); ?> MCJ</small></div>
                    <div class="ac-ligne">réalisé<?php echo $s($v['reel']); ?> <?php echo h($t[2]); ?></div>
                    <?php if ($v['prevision'] !== null): ?>
                    <div class="ac-fourch">Prévu au 31 décembre : <b><?php echo $nbTxt($v['prevision']); ?></b> (<?php echo $fourch($v['fourchette']); ?>, 80 % de chances)</div>
                    <?php endif; ?>
                <?php else: ?>
                    <div class="ac-val"><?php echo $nbTxt($v['prevision']); ?> <small>contrat<?php echo $s($v['prevision']); ?> MCJ prévu<?php echo $s($v['prevision']); ?></small></div>
                    <div class="ac-fourch">80 % de chances <?php echo $fourch($v['fourchette']); ?></div>
                    <div class="ac-ligne"><strong><?php echo $nbTxt($v['reel']); ?></strong> réalisé<?php echo $s($v['reel']); ?> <?php echo h($t[2]); ?></div>
                <?php endif; ?>
                <?php if ($mcjN1): ?>
                    <?php echo $annee ? $evol($v['reel'], $v['n1Moment'], 'vs MCJ ' . $an1) : ($v['prevision'] !== null ? $evol($v['prevision'], $v['n1Total'], 'vs MCJ ' . $an1) : ''); ?>
                <?php endif; ?>
                <div class="ac-gp">
                    Tous les iframeurs : <b><?php echo $nbTxt($g['reel']); ?></b> <?php echo h($t[2]); ?>
                    <?php if ($g['prevision'] !== null): ?> · <b><?php echo $nbTxt($g['prevision']); ?></b> prévus<?php echo $annee ? ' au 31/12' : ''; ?>
                        <small>(<?php echo $fourch($g['fourchette']); ?>)</small><?php endif; ?><br>
                    Il y a un an : <b><?php echo $nbTxt($g['n1Moment']); ?></b> <?php echo h($t[3]); ?><br>
                    <?php echo $evol($g['reel'], $g['n1Moment'], 'marché vs ' . $an1); ?>
                    <div class="ac-part"><span>Part de MCJ</span><strong><?php echo $part($v['reel'], $g['reel']); ?></strong></div>
                </div>
            </div>
        <?php endforeach; ?>
        </div>

        <div class="ac-graphes">
            <?php if ($A['avecHeure']): ?>
            <section class="ac-carte">
                <h3>MCJ aujourd'hui, heure par heure</h3>
                <p class="ac-sous">Contrats cumulés depuis minuit</p>
                <div class="ac-graph"><canvas id="acHeures" role="img" aria-label="Contrats MCJ cumulés aujourd'hui heure par heure, comparés à la journée attendue par le modèle"></canvas></div>
            </section>
            <?php endif; ?>
            <section class="ac-carte">
                <h3>MCJ en <?php echo h($moisCourant); ?>, jour par jour</h3>
                <p class="ac-sous">Contrats cumulés depuis le 1er du mois · zone claire : fourchette à 80 %</p>
                <div class="ac-graph"><canvas id="acMois" role="img" aria-label="Contrats MCJ cumulés du mois, réel puis prévision"></canvas></div>
            </section>
            <section class="ac-carte">
                <h3>Iframeurs GP en <?php echo h($moisCourant); ?> : <?php echo $an; ?> vs <?php echo $an1; ?></h3>
                <p class="ac-sous">Contrats cumulés de tous les iframeurs, depuis le 1er du mois · zone claire : fourchette à 80 %</p>
                <div class="ac-graph"><canvas id="acMarche" role="img" aria-label="Contrats cumulés de tous les iframeurs ce mois-ci, comparés au même mois l'an dernier"></canvas></div>
            </section>
            <section class="ac-carte">
                <h3>Part de MCJ dans les iframeurs, mois par mois</h3>
                <p class="ac-sous">Contrats MCJ ÷ contrats de tous les iframeurs GP · mois en cours en clair</p>
                <div class="ac-graph"><canvas id="acPart" role="img" aria-label="Part de MCJ dans les contrats des iframeurs, mois par mois"></canvas></div>
            </section>
        </div>

        <section class="ac-carte ac-modele">
            <h3>Comment la prévision est calculée</h3>
            <p class="ac-sous">Modèle statistique recalculé à chaque affichage · sa précision est mesurée en le faisant prévoir les 4 dernières semaines sans les connaître</p>
            <table class="ac-tab">
                <thead><tr><th></th><th>MCJ</th><th>Tous les iframeurs</th></tr></thead>
                <tbody>
                <?php
                $lignes = array();
                foreach (array('mcj' => $A, 'gp' => $G) as $qui => $X) {
                    $md = $X['modele'];
                    if (!$md['ok']) {
                        $lignes['hist'][$qui] = $md['jours'] . ' jour' . $s($md['jours']) . ' d\'activité : il en faut ' . PREV_MIN_JOURS . ' pour prévoir';
                        foreach (array('sem', 'tend', 'saison', 'phi', 'auj', 'cal', 'prec') as $c) { $lignes[$c][$qui] = '—'; }
                        continue;
                    }
                    $lignes['hist'][$qui] = $md['jours'] . ' jours (régression de Poisson)';
                    $sem = array(); foreach ($md['semaine'] as $d => $f) { $sem[] = $jCourt[$d] . ' <b>' . round($f * 100) . '</b>'; }
                    $lignes['sem'][$qui] = implode(' · ', $sem);
                    $va = $md['validation'];
                    if ($md['tendance'] !== null) {
                        $lignes['tend'][$qui] = '<b>' . ($md['tendance'] >= 0 ? '+' : '') . number_format($md['tendance'] * 100, 1, ',', ' ') . ' % par semaine</b>'
                            . ' <small>(|t| = ' . number_format(abs($md['t']), 1, ',', ' ') . ($va && $va['origines'] >= 2 ? ', confirmée en validation glissante' : '') . ' ; amortie dans le futur)</small>';
                    } elseif ($va && $va['origines'] >= 2) {
                        $lignes['tend'][$qui] = 'non retenue <small>(|t| = ' . number_format(abs($md['t']), 1, ',', ' ') . ', mais elle aurait moins bien prévu les 4 dernières semaines : erreur quadratique '
                            . $nbTxt($va['eqmAvec']) . ' contre ' . $nbTxt($va['eqmSans']) . ' sans tendance)</small>';
                    } else {
                        $lignes['tend'][$qui] = 'non significative <small>(|t| = ' . number_format(abs((float) $md['t']), 1, ',', ' ') . ' &lt; 2)</small>';
                    }
                    $lignes['saison'][$qui] = !$md['saison'] ? 'non (pas d\'historique l\'an dernier)'
                        : ($qui === 'mcj' ? 'celle des iframeurs l\'an dernier' : 'celle de l\'an dernier');
                    $nv = $md['niveau'];
                    $lignes['phi'][$qui] = 'par jour : φ = <b>' . number_format($md['phi'], 2, ',', ' ') . '</b> <small>(variance = φ × moyenne)</small>';
                    if ($nv && $nv['s2'] > 0) {
                        $lignes['phi'][$qui] .= '<br>d\'une semaine à l\'autre : ± <b>' . $pct(sqrt($nv['s2'])) . '</b> autour du modèle, corrélation ρ = <b>' . number_format($nv['rho'], 2, ',', ' ') . '</b> avec la semaine suivante'
                            . ($nv['r0'] !== null ? '<br><small>7 derniers jours : ' . ($nv['r0'] >= 0 ? '+' : '') . $pct($nv['r0']) . ' par rapport au modèle → 7 prochains jours corrigés de '
                            . ($nv['rho'] * $nv['L0'] >= 0 ? '+' : '') . $pct($nv['rho'] * $nv['L0'], 1) . '</small>' : '');
                    } else {
                        $lignes['phi'][$qui] .= '<br>d\'une semaine à l\'autre : pas de variation au-delà du hasard journalier';
                    }
                    $au = $md['aujourdhui'];
                    $lignes['auj'][$qui] = 'modèle <b>' . number_format($au['mu'], 1, ',', ' ') . '</b> ; à ' . $heure . ', ' . $pct($au['part']) . ' d\'une journée habituelle est passée'
                        . ' → estimation = ' . $pct(1 - $au['poidsObs']) . ' modèle + ' . $pct($au['poidsObs']) . ' rythme observé';
                    $cl = $md['calibration'];
                    $lignes['cal'][$qui] = !$cl || !$cl['n7'] ? 'pas encore assez d\'historique (facteur 1)'
                        : 'écarts réels du modèle sur ' . $cl['n7'] . ' semaines passées : fourchettes × <b>' . number_format($cl['k7'], 2, ',', ' ') . '</b> à 7 jours, × <b>'
                          . number_format($cl['k28'], 2, ',', ' ') . '</b> à 28 jours <small>(1 = le modèle était déjà juste)</small>';
                    $pr = $md['precision'];
                    $lignes['prec'][$qui] = $pr === null ? 'pas encore assez d\'historique'
                        : 'écart moyen <b>' . $pct($pr['ecart'], 1) . '</b> sur le total de la semaine · <b>' . round($pr['couverture'] * 28) . '</b> jours sur 28 et <b>'
                          . $pr['semainesDans'] . '</b> semaine' . $s($pr['semainesDans']) . ' sur 4 dans la fourchette à 80 %';
                }
                $libLignes = array('hist' => 'Historique utilisé', 'sem' => 'Effet du jour (lundi = 100)', 'tend' => 'Tendance', 'saison' => 'Saisonnalité',
                                   'phi' => 'Variabilité', 'auj' => 'Aujourd\'hui', 'cal' => 'Calibration des fourchettes', 'prec' => 'Précision mesurée');
                foreach ($libLignes as $c => $lib): ?>
                    <tr><td><?php echo h($lib); ?></td><td><?php echo $lignes[$c]['mcj']; ?></td><td><?php echo $lignes[$c]['gp']; ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </section>

        <p class="ac-pied">Iframeurs : apporteurs du groupe GP (jl_app.lettrage = 'GP'), MCJ inclus.
            Prévision : régression de Poisson des contrats par jour sur les 12 dernières semaines — log E[N] = constante + effet du jour de la semaine
            + tendance (gardée seulement si elle est significative, |t| ≥ 2, et si elle prévoit mieux les 4 dernières semaines en validation glissante ; amortie de 2 % par jour dans le futur)
            + saisonnalité de l'an dernier.
            Effet semaine autocorrélé (AR(1)) : une semaine au-dessus du modèle annonce une semaine suivante plutôt au-dessus, avec une corrélation ρ estimée.
            En cours de journée, la prévision du jour est mise à jour par ce qui est déjà fait (loi Gamma–Poisson).
            Fourchette à 80 % : 8 chances sur 10 que le résultat final y tombe (aléa de chaque jour, effet semaine et incertitude du modèle comprises),
            élargie si besoin d'après les erreurs que le modèle aurait réellement commises sur les 20 semaines précédentes.
            « Il y a un an » : même jour de la semaine il y a 52 semaines (jour, semaine), même mois civil (mois, année).</p>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
    <script>
    (function () {
        var H = <?php echo json_encode($A['heures']); ?>, M = <?php echo json_encode($A['mois']); ?>, MG = <?php echo json_encode($G['mois']); ?>;
        var mcjN1 = <?php echo $mcjN1 ? 'true' : 'false'; ?>;
        var BLEU = '#2a78d6', ORANGE = '#eb6834', GRIS = '#a8a69e';
        Chart.defaults.font.family = 'system-ui, -apple-system, "Segoe UI", sans-serif';
        Chart.defaults.locale = 'fr-FR'; // séparateur de milliers français sur les axes
        Chart.defaults.color = '#898781';
        var tip = { backgroundColor: '#fff', titleColor: '#52514e', bodyColor: '#0b0b0b', borderColor: 'rgba(11,11,11,.12)', borderWidth: 1, padding: 10,
                    filter: function (it) { return it.raw !== null && it.parsed.y !== null && it.dataset.bande !== 'bas'; } };
        var legende = { position: 'bottom', labels: { usePointStyle: true, pointStyle: 'line', boxWidth: 18, filter: function (it) { return it.text !== ''; },
            // La fourchette s'affiche en carré plein (les courbes en trait).
            generateLabels: function (ch) {
                return Chart.defaults.plugins.legend.labels.generateLabels(ch).map(function (it) {
                    var d = ch.data.datasets[it.datasetIndex];
                    if (d && d.bande === 'haut') { it.pointStyle = 'rect'; it.fillStyle = BLEU + '55'; it.strokeStyle = BLEU + '55'; it.lineWidth = 0; }
                    return it;
                });
            } } };
        var ligne = function (label, data, coul, pointille, epais) {
            return { label: label, data: data, borderColor: coul, backgroundColor: coul, borderWidth: epais || 2, borderDash: pointille ? [6, 5] : [],
                     pointRadius: 0, pointHoverRadius: 4, tension: 0.2, spanGaps: false };
        };
        var axeY = { beginAtZero: true, border: { display: false }, grid: { color: '#e1e0d9' }, ticks: { precision: 0 } };
        var axeX = { grid: { display: false }, border: { color: '#c3c2b7' }, ticks: { autoSkip: true, maxTicksLimit: 16 } };
        var fr = function (v) { return Math.round(v).toLocaleString('fr-FR'); };
        var nombre = function (c) {
            if (c.dataset.bande === 'haut') { return ' Fourchette 80 % : ' + fr(c.chart.data.datasets[c.datasetIndex - 1].data[c.dataIndex]) + ' à ' + fr(c.parsed.y); }
            return ' ' + c.dataset.label + ' : ' + fr(c.parsed.y);
        };
        // Fourchette à 80 % : zone remplie entre la borne basse et la borne haute.
        var bande = function (bas, haut, coul) {
            return [{ label: '', data: bas, bande: 'bas', borderWidth: 0, pointRadius: 0, pointHoverRadius: 0, tension: 0.2, fill: false },
                    { label: 'Fourchette 80 %', data: haut, bande: 'haut', borderWidth: 0, borderColor: coul + '2e', backgroundColor: coul + '2e',
                      pointStyle: 'rect', pointRadius: 0, pointHoverRadius: 0, tension: 0.2, fill: '-1' }];
        };
        var options = function (titre) {
            return { responsive: true, maintainAspectRatio: false, interaction: { mode: 'index', intersect: false },
                     plugins: { legend: legende, tooltip: Object.assign({}, tip, { callbacks: { title: titre, label: nombre } }) },
                     scales: { x: axeX, y: axeY } };
        };
        var leJour = function (it) { return 'Le ' + it[0].label; };

        if (document.getElementById('acHeures')) {
            var dsH = [ligne('Aujourd\'hui', H.reel, BLEU, false, 2.5), ligne('Prévision', H.prevision, BLEU, true),
                       ligne(<?php echo json_encode('Attendu un ' . $jSem[(int) date('N', $now)] . ' (modèle)'); ?>, H.attendu, GRIS)];
            if (mcjN1) { dsH.push(ligne('Un an avant', H.n1, ORANGE)); }
            var oH = options(function (it) { var x = it[0].parsed.x, h = Math.floor(x), m = Math.round((x - h) * 60); return h + 'h' + (m ? String(m).padStart(2, '0') : ''); });
            oH.interaction = { mode: 'nearest', axis: 'x', intersect: false };
            oH.scales.x = { type: 'linear', min: 0, max: 24, grid: { display: false }, border: { color: '#c3c2b7' }, ticks: { stepSize: 3, callback: function (v) { return v + 'h'; } } };
            new Chart(document.getElementById('acHeures'), { type: 'line', data: { datasets: dsH }, options: oH });
        }

        var dsM = [ligne('Réel', M.reel, BLEU, false, 2.5), ligne('Prévision', M.prevision, BLEU, true)].concat(bande(M.bas, M.haut, BLEU));
        if (mcjN1) { dsM.push(ligne(<?php echo json_encode(ucfirst($moisCourant) . ' ' . $an1); ?>, M.n1, ORANGE)); }
        new Chart(document.getElementById('acMois'), { type: 'line', data: { labels: M.labels, datasets: dsM }, options: options(leJour) });

        new Chart(document.getElementById('acMarche'), { type: 'line', data: { labels: MG.labels, datasets: [
            ligne(<?php echo json_encode((string) $an); ?>, MG.reel, BLEU, false, 2.5), ligne('Prévision', MG.prevision, BLEU, true) ]
            .concat(bande(MG.bas, MG.haut, BLEU)).concat([ligne(<?php echo json_encode((string) $an1); ?>, MG.n1, ORANGE)]) }, options: options(leJour) });

        var parts = <?php echo json_encode($partVal); ?>;
        var oP = options(null);
        oP.plugins.legend = { display: false };
        oP.plugins.tooltip.callbacks = { label: function (c) { return ' Part de MCJ : ' + c.parsed.y.toLocaleString('fr-FR', { maximumFractionDigits: 1 }) + ' %'; } };
        oP.scales.y = Object.assign({}, axeY, { ticks: { callback: function (v) { return v.toLocaleString('fr-FR') + ' %'; } } });
        new Chart(document.getElementById('acPart'), { type: 'bar', data: { labels: <?php echo json_encode($partLbl); ?>, datasets: [{ label: 'Part de MCJ', data: parts,
            backgroundColor: parts.map(function (v, i) { return i === parts.length - 1 ? BLEU + '66' : BLEU; }), borderRadius: 4, borderSkipped: 'start', maxBarThickness: 24 }] }, options: oP });

        var IF = <?php echo json_encode($IF); ?>;
        new Chart(document.getElementById('acN1Jours'), {
            type: 'bar',
            data: { labels: IF.labels, datasets: [
                { type: 'bar', label: <?php echo json_encode('L\'an dernier (' . $an1 . ')'); ?>, data: IF.n1, backgroundColor: ORANGE, borderRadius: 4, borderSkipped: 'start', maxBarThickness: 22, order: 2 },
                { type: 'line', label: <?php echo json_encode('Cette année (' . $an . ')'); ?>, data: IF.n, borderColor: BLEU, backgroundColor: BLEU, borderWidth: 2.5,
                  pointRadius: 2, pointHoverRadius: 5, tension: 0.2, spanGaps: false, order: 1 } ] },
            options: { responsive: true, maintainAspectRatio: false, interaction: { mode: 'index', intersect: false },
                plugins: { legend: { position: 'bottom', labels: { usePointStyle: true, boxWidth: 14 } },
                    tooltip: Object.assign({}, tip, { callbacks: {
                        title: function (it) { var i = it[0].dataIndex; return IF.titresN1[i] + '  ↔  ' + IF.titresN[i]; },
                        label: function (c) { return ' ' + c.dataset.label + ' : ' + Math.round(c.parsed.y).toLocaleString('fr-FR') + ' contrats'; },
                        afterBody: function (it) {
                            var d = IF.detail[it[0].dataIndex];
                            if (!d.length) { return ['', 'Aucun contrat iframeur ce jour-là l\'an dernier']; }
                            return ['', 'Détail l\'an dernier :'].concat(d.map(function (x) { return '  ' + x[0] + ' : ' + x[1]; }));
                        } } }) },
                scales: { x: axeX, y: axeY } }
        });

        // Actualisation automatique toutes les 5 minutes, seulement si l'onglet est visible.
        setInterval(function () { if (!document.hidden) { location.reload(); } }, 300000);
    })();
    </script>
    </body></html>
    <?php
    exit;
}

// =================================================================
//  VUE PRÉVISIONNEL : projection dynamique et bilan potentiel au 31/12
//  (données réelles ici, calculs et graphiques dans previsionnel.js)
// =================================================================
if ($vue === 'previsionnel') {
    $an = (int) date('Y'); $anP = $an - 1;
    $zeros = array_fill(0, 12, 0.0);
    $pv = array('annee' => $an, 'mc' => (int) date('n'), 'jc' => (int) date('j'), 'jm' => (int) date('t'),
                'retroN' => $zeros, 'retroP' => $zeros, 'depN' => $zeros, 'depP' => $zeros, 'qonto' => false, 'solde' => null);

    // Rétro mensuelle N et N-1 (même calcul que la Production : date de souscription),
    // et contrat par contrat sur l'historique utile au modèle statistique (prevision.php).
    $now = time(); $minuit = mktime(0, 0, 0, (int) date('n', $now), (int) date('j', $now), (int) date('Y', $now));
    // Historique : N-1 entier + ce qu'il faut au modèle, y compris pour la précision mesurée sur 6 mois.
    $debutDonnees = min(mktime(0, 0, 0, 1, 1, $anP), prevDecale($minuit, -(PREV_HISTORIQUE + 190)));
    $ct = pvContrats($pdo, $ids, $apMap, $debutDonnees, $now, $an);
    $pv['retroN'] = $ct['retroN']; $pv['retroP'] = $ct['retroP']; $parContrat = $ct['parContrat'];

    // ── Modèle statistique : contrats à venir mois par mois × rétro par contrat (calculs.php, prevision.php) ──
    // (même moteur que l'onglet Activité ; saisonnalité : les iframeurs GP l'an dernier)
    $st = $pdo->prepare("SELECT DATE(g.date_demande) AS d, COUNT(*) AS n FROM jl_garantie g INNER JOIN jl_app a ON a.id = g.id_app
                         WHERE a.lettrage = 'GP' AND g.num_contrat <> '' AND g.status = 'V' AND g.date_demande >= ? GROUP BY DATE(g.date_demande)");
    $st->execute(array(date('Y-m-d', $debutDonnees)));
    $saisonGp = array(); foreach ($st->fetchAll() as $r) { $saisonGp[$r['d']] = (int) $r['n']; }
    $sta = pvStatistiques($parContrat, $saisonGp, $debutDonnees, $now, dirname(dirname(__FILE__)) . '/mcj_api_data/prevision_cache/pv-' . date('Y-m-d', $now) . '.json');
    $pv['stat'] = array('ok' => false);
    if ($sta['ok']) {
        $arr = function ($v) { return round($v, 4); };
        $pv['stat'] = array('ok' => true, 'nMoy' => array_map($arr, $sta['nMoy']),
            'nCov' => array_map(function ($l) use ($arr) { return array_map($arr, $l); }, $sta['nCov']),
            'r' => round($sta['r'], 4), 'sr' => round($sta['sr'], 4), 'nr' => $sta['nr'], 'kappa' => round($sta['kappa'], 3), 'jours' => $sta['jours']);
        // Précision mesurée : la rétro de chacun des 6 derniers mois, prévue le 1er du mois (mis en cache pour la journée).
        $fBt = dirname(dirname(__FILE__)) . '/mcj_api_data/prevision_cache/pv-bt-' . date('Y-m-d', $now) . '.json';
        $bt = (is_file($fBt) && filemtime($fBt) > $now - 86400) ? json_decode((string) file_get_contents($fBt), true) : null;
        if (!is_array($bt)) {
            $bt = prevBacktestMensuel(array_values($parContrat), $saisonGp, $debutDonnees, $now, 6, false);
            if ((is_dir(dirname($fBt)) || @mkdir(dirname($fBt), 0700, true)) && is_writable(dirname($fBt))) { @file_put_contents($fBt, json_encode($bt), LOCK_EX); @chmod($fBt, 0600); }
        }
        $pv['backtest'] = array_map(function ($b) { return array('mois' => $b['mois'], 'prevu' => round($b['prevu'], 2), 'reel' => round($b['reel'], 2),
                                                                  'nPrevu' => round($b['nPrevu'], 1), 'nReel' => $b['nReel']); }, $bt);
    }

    // Dépenses et solde depuis Qonto (sinon : saisie d'une estimation mensuelle).
    $msgQonto = '';
    $cfgQ = qontoConfig();
    if ($cfgQ === null) {
        $msgQonto = 'Qonto n\'est pas connecté : ' . qontoProbleme() . '.';
    } else {
        try {
            $org = qontoOrganisation($cfgQ, false);
            $solde = 0.0;
            foreach ($org['comptes'] as $c) { $solde += $c['solde']; }
            $txN = qontoTransactions($cfgQ, $org, $an . '-01-01', date('Y-m-d'), false);
            $txP = qontoTransactions($cfgQ, $org, $anP . '-01-01', $anP . '-12-31', false);
            $agN = qontoAgreger($txN, array(), $an, '0', '0');
            $agP = qontoAgreger($txP, array(), $anP, '0', '0');
            $pv['encN'] = $zeros; $pv['encP'] = $zeros;
            for ($m = 1; $m <= 12; $m++) {
                $pv['depN'][$m - 1] = $agN['mois'][$m]['dep']; $pv['depP'][$m - 1] = $agP['mois'][$m]['dep'];
                $pv['encN'][$m - 1] = $agN['mois'][$m]['enc']; $pv['encP'][$m - 1] = $agP['mois'][$m]['enc'];
            }
            $pv['solde'] = round($solde, 2);
            $pv['qonto'] = true;
            $pv['depPComplet'] = count(array_filter($pv['depP'], function ($v) { return $v > 0; })) === 12;

            // Dépenses du mois en cours : part qui tombe d'habitude après aujourd'hui (mêmes mois de référence que previsionnel.js).
            $pa = pvPartDepensesApres(array_merge($txN, $txP), pvMoisDepenses($pv['depP'], $pv['depN'], $an, $pv['mc']), $pv['jc']);
            $pv['depReste'] = $pa === null ? null : round($pa, 4);
            // Décalage d'encaissement de la rétro (trésorerie au 31/12).
            $meilleur = pvDecalageEncaissement(array_merge($pv['retroP'], $pv['retroN']), array_merge($pv['encP'], $pv['encN']),
                                               array_merge($pv['depP'], $pv['depN']), $pv['mc']);
            $pv['tresor'] = ($meilleur !== null && $meilleur['fiable']) ? array('L' => $meilleur['L'], 'k' => round($meilleur['k'], 4), 'n' => $meilleur['n'],
                                                       'r2' => round($meilleur['r2'], 3), 'estime' => true)
                                               : array('L' => 1, 'k' => 1, 'n' => 0, 'r2' => null, 'estime' => false);
        } catch (Exception $e) {
            $msgQonto = 'Lecture Qonto impossible : ' . $e->getMessage();
        }
    }
    foreach (array('retroN', 'retroP', 'depN', 'depP', 'encN', 'encP') as $k) { if (isset($pv[$k])) { $pv[$k] = array_map(function ($v) { return round($v, 2); }, $pv[$k]); } }
    $jsV = @filemtime(dirname(__FILE__) . '/previsionnel.js');
    ?>
    <style>
    .pv{--bleu:#2a78d6;--orange:#eb6834;--encre:#0b0b0b;--encre2:#52514e;--muet:#898781;--trait:rgba(11,11,11,.08);color:var(--encre)}
    .pv h2{border:0;margin:0;padding:0;font-size:26px;letter-spacing:-.02em}
    .pv h3{margin:0 0 4px;font-size:15px;font-weight:650}
    .pv-tete{display:flex;justify-content:space-between;align-items:flex-end;flex-wrap:wrap;gap:16px;margin:22px 0 16px}
    .pv-tete p{margin:4px 0 0;color:var(--encre2);font-size:13px}
    .pv-seg{display:inline-flex;background:#e6eaf2;border-radius:12px;padding:4px;gap:2px}
    .pv-seg button{border:0;background:transparent;padding:9px 18px;border-radius:9px;font:inherit;font-size:14px;font-weight:600;color:var(--encre2);cursor:pointer;transition:background .2s,box-shadow .2s}
    .pv-seg button[aria-pressed=true]{background:#fff;color:var(--encre);box-shadow:0 1px 4px rgba(16,24,40,.14)}
    .pv-info{background:#fff7e6;border:1px solid #f5d79a;color:#6b4e00;border-radius:12px;padding:10px 14px;margin-bottom:14px;font-size:14px}
    .pv-info input{width:120px;margin-left:8px;padding:5px 8px;border:1px solid #d5dbe6;border-radius:8px;font:inherit}
    .pv-hero{background:linear-gradient(120deg,#0d2350 0%,#173f9e 55%,#1f5eff 100%);color:#fff;border-radius:20px;padding:26px 30px;box-shadow:0 14px 34px rgba(23,63,158,.25)}
    .pv-hero-lib{font-size:14px;opacity:.85}
    .pv-hero-val{font-size:56px;font-weight:700;letter-spacing:-.03em;line-height:1.1;margin:6px 0 10px}
    .pv-hero .pv-evol{background:#fff;padding:5px 12px;border-radius:999px}
    .pv-hero-plage{margin-top:14px;font-size:15px;opacity:.92} .pv-hero-proba{margin-top:4px;font-size:14px;font-weight:600}
    .pv-hero-plage:empty,.pv-hero-proba:empty{display:none}
    .pv-scen{text-align:right} .pv-scen-aide{margin:6px 4px 0;font-size:12px;color:var(--muet)}
    @media (max-width:700px){.pv-scen{text-align:left}}
    .pv-evol{font-size:13px;font-weight:600} .pv-evol:empty{display:none} .pv-bon{color:#006300} .pv-mauvais{color:#d03b3b}
    .pv-chiffres{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px;margin:16px 0}
    .pv-carte{background:#fff;border:1px solid var(--trait);border-radius:16px;padding:18px 20px;box-shadow:0 1px 2px rgba(16,24,40,.04),0 4px 14px rgba(16,24,40,.04)}
    .pv-chiffre .pv-lib{font-size:13px;color:var(--encre2)}
    .pv-chiffre .pv-val{font-size:28px;font-weight:650;letter-spacing:-.02em;margin:6px 0 4px}
    .pv-bas{display:grid;grid-template-columns:minmax(0,2fr) minmax(0,1fr);gap:16px}
    @media (max-width:1000px){.pv-chiffres,.pv-bas{grid-template-columns:minmax(0,1fr)}}
    @media (max-width:700px){.pv-chiffres{grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:10px}.pv-chiffres .pv-carte:last-child{grid-column:1/-1}
      .pv-carte{padding:14px 16px}.pv-chiffre .pv-val{font-size:22px}.pv-hero{padding:20px 20px}.pv-hero-val{font-size:42px}.pv-graph{height:260px}}
    .pv-sous{margin:0;color:var(--encre2);font-size:13px}
    .pv-graph{position:relative;height:320px;margin-top:12px}
    .pv-bilan{width:100%;margin-top:12px;font-size:14px;border-collapse:collapse}
    .pv-bilan td{border:0;border-bottom:1px solid #eef0f4;padding:9px 2px;white-space:normal}
    .pv-bilan td.num{text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums}
    .pv-bilan tr.pv-total td{font-weight:650;border-bottom:2px solid #e1e0d9}
    .pv-bilan tr.pv-total:last-child td{font-size:17px;border-bottom:0;padding-top:12px}
    .pv-hyp{margin-top:14px;font-size:12px;color:var(--muet)}
    .pv-prec{margin-top:16px} .pv-bilan th{text-align:left;font-size:12px;color:var(--encre2);font-weight:650;border:0;border-bottom:1px solid #e1e0d9;background:none;padding:8px 2px}
    .pv-bilan th.num{text-align:right}
    </style>

    <div class="pv">
        <div class="pv-tete">
            <div>
                <h2>Prévisionnel <?php echo $an; ?></h2>
                <p>Où finit l'année : prévision statistique avec ses probabilités · données au <?php echo date('d/m/Y'); ?></p>
            </div>
            <div class="pv-scen">
                <div class="pv-seg" role="group" aria-label="Scénario">
                    <button type="button" data-scenario="prudent" title="10e centile : 9 chances sur 10 de faire mieux">Prudent</button>
                    <button type="button" data-scenario="realiste" title="Médiane : 1 chance sur 2">Réaliste</button>
                    <button type="button" data-scenario="ambitieux" title="90e centile : 1 chance sur 10 de faire mieux">Ambitieux</button>
                </div>
                <p class="pv-scen-aide" id="pvScenAide"></p>
            </div>
        </div>
        <?php if ($msgQonto !== ''): ?>
        <div class="pv-info">ℹ️ <?php echo h($msgQonto); ?>
            <label>Dépenses mensuelles estimées : <input type="number" id="pvDepManuelle" min="0" step="100" value="0"> €</label></div>
        <?php endif; ?>

        <section class="pv-hero" aria-live="polite">
            <div class="pv-hero-lib">Résultat net estimé au 31 décembre <?php echo $an; ?></div>
            <div class="pv-hero-val" id="pvNet">—</div>
            <span class="pv-evol" id="pvNetEvol"></span>
            <div class="pv-hero-plage" id="pvPlage"></div>
            <div class="pv-hero-proba" id="pvProba"></div>
        </section>

        <div class="pv-chiffres">
            <div class="pv-carte pv-chiffre"><div class="pv-lib">Chiffre d'affaires (rétro)</div><div class="pv-val" id="pvCa">—</div><div class="pv-evol" id="pvCaEvol"></div></div>
            <div class="pv-carte pv-chiffre"><div class="pv-lib">Dépenses</div><div class="pv-val" id="pvCharges">—</div></div>
            <div class="pv-carte pv-chiffre"><div class="pv-lib">Trésorerie au 31/12</div><div class="pv-val" id="pvTreso"><?php echo $pv['qonto'] ? '—' : 'Qonto requis'; ?></div></div>
        </div>

        <div class="pv-bas">
            <section class="pv-carte">
                <h3>Mois par mois</h3>
                <p class="pv-sous">Couleur pleine : réel · claire : estimé</p>
                <div class="pv-graph"><canvas id="pvMois" role="img" aria-label="Rétro et dépenses par mois, réelles puis estimées"></canvas></div>
            </section>
            <section class="pv-carte">
                <h3>Bilan au 31 décembre</h3>
                <p class="pv-sous">Du chiffre d'affaires au résultat net</p>
                <table class="pv-bilan"><tbody id="pvBilan"></tbody></table>
            </section>
        </div>
        <section class="pv-carte pv-prec">
            <h3>Le modèle face à la réalité</h3>
            <p class="pv-sous" id="pvPrecResume"></p>
            <table class="pv-bilan"><thead><tr><th>Mois</th><th class="num">Prévu le 1er</th><th class="num">Réel</th><th class="num">Écart</th></tr></thead><tbody id="pvPrec"></tbody></table>
        </section>
        <p class="pv-hyp" id="pvHyp"></p>
    </div>

    <script>window.PV = <?php echo json_encode($pv); ?>;</script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
    <script src="previsionnel.js?v=<?php echo (int) $jsV; ?>"></script>
    </body></html>
    <?php
    exit;
}

// =================================================================
//  VUE COMPTA : charges (dépenses Qonto) d'un côté, produits (production, rétro JLASSURE) de l'autre,
//  compte de résultat mensuel, rapprochement rétro ↔ encaissements, exports pour le comptable
// =================================================================
if ($vue === 'compta') {
    $moisLbl = array('Jan', 'Fév', 'Mar', 'Avr', 'Mai', 'Juin', 'Juil', 'Août', 'Sep', 'Oct', 'Nov', 'Déc');
    $moisLong = array('janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre');
    $anCourant = (int) date('Y');
    $anDeb = sprintf('%04d-01-01', $annee);
    $anFin = min(sprintf('%04d-12-31', $annee), date('Y-m-d'));
    $finP = min($date_fin, date('Y-m-d'));
    $maxMois = ($annee === $anCourant) ? (int) date('n') : 12;

    // ── Produits : rétro JLASSURE contrat par contrat (même calcul que la Production et le bordereau) ──
    $prodMois = array(); for ($m = 1; $m <= 12; $m++) { $prodMois[$m] = array('retro' => 0.0, 'rcdr' => 0.0, 'hono' => 0.0, 'gids' => array()); }
    $prodMoisP = array_fill(1, 12, 0.0); // année précédente (rapprochement de janvier)
    $prodPer = array('retro' => 0.0, 'rcdr' => 0.0, 'hono' => 0.0, 'gids' => array(), 'soc' => array(), 'etat' => array());
    $journalProd = array(); $retroRows = array();
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = $pdo->prepare("SELECT g.id AS gid, g.id_app, g.num_contrat AS nc, DATE(g.date_demande) AS d, g.prix_assitance, g.prix_pj, g.id_lb2,
                                    r.note3, r.pa, r.marge AS r_marge, r.honoraire AS r_hono, r.etat, v.categorie AS categorie,
                                    cl.nom AS cnom, cl.prenom AS cprenom
                             FROM jl_garantie g
                             JOIN jl_reglement r ON r.id_garantie = g.id
                             LEFT JOIN jl_vehicule v ON v.id = g.id_vehi
                             LEFT JOIN jl_client cl ON cl.id = g.id_cli
                             WHERE g.id_app IN ($in) AND g.num_contrat <> '' AND DATE(g.date_demande) BETWEEN ? AND ?");
        $p = $ids; $p[] = min(sprintf('%04d-01-01', $annee - 1), $date_deb); $p[] = max(sprintf('%04d-12-31', $annee), $date_fin);
        $st->execute($p);
        foreach ($st->fetchAll() as $r) {
            $mb = isset($apMap[(int) $r['id_app']]) ? $apMap[(int) $r['id_app']]['mb'] : 0;
            list($rc, $ho) = retroDetail($r, $mb); $tot = $rc + $ho;
            $y = (int) substr($r['d'], 0, 4); $m = (int) substr($r['d'], 5, 2); $gid = (int) $r['gid'];
            if ($y === $annee) {
                $prodMois[$m]['retro'] += $tot; $prodMois[$m]['rcdr'] += $rc; $prodMois[$m]['hono'] += $ho; $prodMois[$m]['gids'][$gid] = 1;
                $retroRows[] = array('date' => $r['d'], 'gid' => $gid, 'retro' => $tot);
            } elseif ($y === $annee - 1) { $prodMoisP[$m] += $tot; }
            if ($r['d'] >= $date_deb && $r['d'] <= $date_fin) {
                $soc = isset($apMap[(int) $r['id_app']]) ? $apMap[(int) $r['id_app']]['societe'] : '?';
                $et = isset($etatLabels[$r['etat']]) ? $etatLabels[$r['etat']] : ($r['etat'] !== '' ? $r['etat'] : '?');
                $prodPer['retro'] += $tot; $prodPer['rcdr'] += $rc; $prodPer['hono'] += $ho; $prodPer['gids'][$gid] = 1;
                if (!isset($prodPer['soc'][$soc])) { $prodPer['soc'][$soc] = array('montant' => 0.0, 'gids' => array()); }
                $prodPer['soc'][$soc]['montant'] += $tot; $prodPer['soc'][$soc]['gids'][$gid] = 1;
                if (!isset($prodPer['etat'][$et])) { $prodPer['etat'][$et] = array('montant' => 0.0, 'gids' => array()); }
                $prodPer['etat'][$et]['montant'] += $tot; $prodPer['etat'][$et]['gids'][$gid] = 1;
                $journalProd[] = array($r['d'], $r['nc'], trim($r['cnom'] . ' ' . $r['cprenom']), $soc, $et, $rc, $ho);
            }
        }
    }
    $nbcPer = count($prodPer['gids']);
    $triMontant = function ($a, $b) { return $a['montant'] == $b['montant'] ? 0 : ($a['montant'] < $b['montant'] ? 1 : -1); };
    uasort($prodPer['soc'], $triMontant); uasort($prodPer['etat'], $triMontant);

    // ── Charges : Qonto (lecture seule) ──
    $cfgQ = qontoConfig(); $qontoOk = false; $msgQ = ''; $tx = array(); $soldes = 0.0;
    if ($cfgQ === null) { $msgQ = 'Qonto n\'est pas connecté (' . qontoProbleme() . ') : les charges ne sont pas disponibles. Voir l\'onglet Dépenses pour le configurer.'; }
    else {
        try {
            $refresh = isset($_GET['rafraichir']);
            $org = qontoOrganisation($cfgQ, $refresh);
            foreach ($org['comptes'] as $c) { $soldes += $c['solde']; }
            $tx = qontoTransactions($cfgQ, $org, sprintf('%04d-01-01', $annee - 1), $anFin, $refresh);
            if ($date_deb < sprintf('%04d-01-01', $annee - 1) || $finP > $anFin) {
                foreach (qontoTransactions($cfgQ, $org, $date_deb, $finP, $refresh) as $t) { if ($t['date'] < sprintf('%04d-01-01', $annee - 1) || $t['date'] > $anFin) { $tx[] = $t; } }
            }
            $qontoOk = true;
        } catch (Exception $e) { $msgQ = 'Lecture Qonto impossible : ' . $e->getMessage(); }
    }
    $ag = qontoAgreger($tx, $retroRows, $annee, $date_deb, $date_fin);
    $agP = qontoAgreger($tx, array(), $annee - 1, '0', '0');
    $per = $ag['per'];
    // Encaissements de la période par payeur, et justificatifs manquants.
    $payeurs = array(); $sansJustif = array();
    foreach ($tx as $t) {
        if ($t['interne'] || $t['date'] < $date_deb || $t['date'] > $date_fin) { continue; }
        if ($t['sens'] !== 'debit') { qontoCumul($payeurs, $t['tiers'] !== '' ? $t['tiers'] : '(inconnu)', $t['montant']); }
        elseif (!$t['justif']) { $sansJustif[] = $t; }
    }
    uasort($payeurs, 'qontoTriMontant'); usort($sansJustif, 'qontoTriDate');

    // ── Compte de résultat mensuel de l'année ──
    $cr = array(); $cumul = 0.0; $totCr = array('retro' => 0.0, 'rcdr' => 0.0, 'hono' => 0.0, 'dep' => 0.0, 'enc' => 0.0, 'nbc' => 0);
    for ($m = 1; $m <= $maxMois; $m++) {
        $pr = $prodMois[$m]; $dep = $ag['mois'][$m]['dep']; $res = $pr['retro'] - $dep; $cumul += $res;
        $cr[$m] = array('retro' => $pr['retro'], 'rcdr' => $pr['rcdr'], 'hono' => $pr['hono'], 'dep' => $dep, 'res' => $res, 'cumul' => $cumul,
                        'enc' => $ag['mois'][$m]['enc'], 'nbc' => count($pr['gids']));
        foreach ($totCr as $k => $v) { $totCr[$k] += $cr[$m][$k]; }
    }
    $resPer = $prodPer['retro'] - $per['dep'];

    // ── Rapprochement : la rétro du mois M est-elle arrivée sur Qonto ? (délai L mesuré comme dans le Prévisionnel) ──
    $Rs = array(); $Es = array(); $Ds = array();
    for ($m = 1; $m <= 12; $m++) { $Rs[] = $prodMoisP[$m]; $Es[] = $agP['mois'][$m]['enc']; $Ds[] = $agP['mois'][$m]['dep']; }
    for ($m = 1; $m <= 12; $m++) { $Rs[] = $prodMois[$m]['retro']; $Es[] = $ag['mois'][$m]['enc']; $Ds[] = $ag['mois'][$m]['dep']; }
    $dec = ($qontoOk && $annee === $anCourant) ? pvDecalageEncaissement($Rs, $Es, $Ds, (int) date('n')) : null;
    $L = ($dec && $dec['fiable']) ? $dec['L'] : 1;
    $rappro = array(); $resteAPercevoir = 0.0;
    if ($qontoOk && $annee === $anCourant) { // fin de l'année précédente, payée cette année (en janvier : la rétro de décembre)
        for ($m = 13 - $L; $m <= 12; $m++) {
            $mp = $m + $L - 12; $du = $prodMoisP[$m];
            if ($mp < 1 || !($du > 0)) { continue; }
            $paye = $mp <= $maxMois ? $Es[12 + $mp - 1] : null;
            $echu = $mp < (int) date('n');
            if (!$echu) { $resteAPercevoir += $paye !== null ? max(0, $du - $paye) : $du; }
            $rappro[$m - 12] = array('du' => $du, 'mp' => $mp, 'paye' => $paye, 'echu' => $echu);
        }
    }
    if ($qontoOk) {
        for ($m = 1; $m <= $maxMois; $m++) {
            $mp = $m + $L; $du = $prodMois[$m]['retro'];
            $paye = $mp <= 12 ? $Es[12 + $mp - 1] : null;               // encaissements du mois de paiement attendu
            $echu = $annee < $anCourant ? $mp <= 12 : $mp < (int) date('n'); // mois de paiement terminé ?
            if (!$echu) { $resteAPercevoir += $mp <= $maxMois && $paye !== null ? max(0, $du - $paye) : $du; }
            $rappro[$m] = array('du' => $du, 'mp' => $mp, 'paye' => ($mp <= $maxMois) ? $paye : null, 'echu' => $echu);
        }
    }

    // ── Exports pour le comptable ──
    $journal = isset($_GET['journal']) ? $_GET['journal'] : '';
    if ($EXPORT === 'csv') {
        $f2 = function ($v) { return number_format($v, 2, ',', ''); };
        if ($journal === 'produits') {
            $csv = array(array('Date', 'N contrat', 'Client', 'Societe', 'Etat reglement', 'Commission RC DR', 'Honoraires', 'Total retro'));
            usort($journalProd, function ($a, $b) { return strcmp($a[0], $b[0]); });
            foreach ($journalProd as $j) { $csv[] = array($j[0], $j[1], $j[2], $j[3], $j[4], $f2($j[5]), $f2($j[6]), $f2($j[5] + $j[6])); }
            csvOut('compta_produits_' . $date_deb . '_' . $date_fin . '.csv', $csv);
        }
        if ($journal === 'resultat') {
            $csv = array(array('Mois', 'Produits (retro)', 'dont commissions RC DR', 'dont honoraires', 'Charges (depenses)', 'Resultat', 'Resultat cumule', 'Encaissements Qonto', 'Contrats'));
            foreach ($cr as $m => $v) { $csv[] = array($annee . '-' . sprintf('%02d', $m), $f2($v['retro']), $f2($v['rcdr']), $f2($v['hono']), $f2($v['dep']), $f2($v['res']), $f2($v['cumul']), $f2($v['enc']), $v['nbc']); }
            csvOut('compta_resultat_' . $annee . '.csv', $csv);
        }
        $csv = array(array('Date', 'Sens', 'Tiers', 'Categorie', 'Type', 'Compte', 'Montant', 'Justificatif', 'Virement interne', 'Note'));
        foreach ($ag['export'] as $t) {
            $csv[] = array($t['date'], $t['sens'] === 'debit' ? 'Depense' : 'Encaissement', $t['tiers'], $t['categorie'], qontoTypeLibelle($t['type']), $t['compte'],
                           ($t['sens'] === 'debit' ? '-' : '') . $f2($t['montant']), $t['justif'] ? 'oui' : 'non', $t['interne'] ? 'oui' : '', $t['note']);
        }
        csvOut('compta_charges_' . $date_deb . '_' . $date_fin . '.csv', $csv);
    }

    $pc = function ($a, $b) { return $b > 0 ? round($a / $b * 100, 1) : 0; };
    $barres = function ($liste, $total, $coul) use ($pc) {
        $h = '';
        foreach ($liste as $nom => $c) {
            $n = isset($c['gids']) ? count($c['gids']) : $c['nb'];
            $h .= '<li><div class="cp-ligne"><span>' . h($nom) . '</span><b>' . euros($c['montant']) . '</b></div>'
                . '<div class="cp-barre"><i style="width:' . max(1, $pc($c['montant'], $total)) . '%;background:' . $coul . '"></i></div>'
                . '<div class="cp-detail">' . number_format($pc($c['montant'], $total), 1, ',', ' ') . ' % · ' . $n . ' ' . (isset($c['gids']) ? 'contrat' : 'opération') . ($n > 1 ? 's' : '') . '</div></li>';
        }
        return $h;
    };
    $qR = $_GET; unset($qR['export'], $qR['journal']); $qR['rafraichir'] = 1;
    $cLbl = array(); $cProd = array(); $cDep = array(); $cCum = array();
    foreach ($cr as $m => $v) { $cLbl[] = $moisLbl[$m - 1]; $cProd[] = round($v['retro'], 2); $cDep[] = round($v['dep'], 2); $cCum[] = round($v['cumul'], 2); }
    ?>
    <style>
    .cp{--bleu:#2a78d6;--orange:#eb6834;--vert:#1a7d49;--rouge:#c02b2b;--encre:#0b0b0b;--encre2:#52514e;--muet:#898781;--trait:rgba(11,11,11,.08);color:var(--encre)}
    .cp h3{margin:0 0 4px;font-size:16px;font-weight:650}
    .cp-sous{margin:2px 0 0;color:var(--encre2);font-size:13px}
    .cp-carte{background:#fff;border:1px solid var(--trait);border-radius:16px;padding:18px 20px;box-shadow:0 1px 2px rgba(16,24,40,.04),0 4px 14px rgba(16,24,40,.04)}
    .cp-kpis{display:grid;grid-template-columns:repeat(6,minmax(0,1fr));gap:12px;margin:14px 0 16px}
    .cp-kpi{background:#fff;border:1px solid var(--trait);border-radius:14px;padding:14px 16px}
    .cp-kpi span{display:block;font-size:12px;color:var(--encre2)} .cp-kpi b{display:block;font-size:22px;letter-spacing:-.02em;margin:4px 0 2px}
    .cp-kpi small{font-size:12px;color:var(--muet)}
    .cp-kpi.cp-res{background:linear-gradient(120deg,#0d2350 0%,#173f9e 60%,#1f5eff 100%);border:0;color:#fff} .cp-kpi.cp-res span,.cp-kpi.cp-res small{color:rgba(255,255,255,.85)}
    .cp-bascule{display:none}
    .cp-t{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:16px}
    .cp-cote{border-top:4px solid var(--orange)} .cp-produits{border-top-color:var(--bleu)}
    .cp-total{display:flex;justify-content:space-between;align-items:baseline;margin:10px 0 4px;padding-bottom:10px;border-bottom:1px solid #eef0f4}
    .cp-total b{font-size:30px;letter-spacing:-.02em} .cp-charges .cp-total b{color:var(--orange)} .cp-produits .cp-total b{color:var(--bleu)}
    .cp-bloc{margin-top:16px} .cp-bloc h4{margin:0 0 8px;font-size:13px;font-weight:650;color:var(--encre2);text-transform:uppercase;letter-spacing:.04em}
    .cp-liste{list-style:none;margin:0;padding:0} .cp-liste li{padding:7px 0;border-bottom:1px solid #f1f2f5}
    .cp-ligne{display:flex;justify-content:space-between;gap:10px;font-size:14px} .cp-ligne b{font-variant-numeric:tabular-nums;white-space:nowrap}
    .cp-barre{height:6px;background:#f1f2f5;border-radius:3px;margin-top:5px;overflow:hidden} .cp-barre i{display:block;height:100%;border-radius:3px}
    .cp-detail{font-size:12px;color:var(--muet);margin-top:2px}
    .cp-deux{display:grid;grid-template-columns:1fr 1fr;gap:10px} .cp-deux div{background:#f7f9fd;border-radius:10px;padding:10px 12px}
    .cp-deux span{display:block;font-size:12px;color:var(--encre2)} .cp-deux b{font-size:17px}
    .cp-alerte{background:#fff7e6;border:1px solid #f5d79a;color:#6b4e00;border-radius:12px;padding:10px 14px;font-size:14px}
    .cp-lien{display:inline-block;margin-top:12px;font-size:14px;font-weight:600;text-decoration:none}
    .cp-exports{display:flex;flex-wrap:wrap;gap:8px;margin-top:10px}
    .cp-exports a{background:#1a7d49;color:#fff;padding:8px 14px;border-radius:8px;text-decoration:none;font-size:14px}
    .cp-bas{display:grid;grid-template-columns:minmax(0,3fr) minmax(0,2fr);gap:16px;margin-top:16px}
    .cp-graph{position:relative;height:300px;margin-top:10px}
    .cp table{font-size:13px} .cp td.neg{color:var(--rouge)} .cp td.pos{color:var(--vert)}
    @media (max-width:1100px){.cp-kpis{grid-template-columns:repeat(3,minmax(0,1fr))}.cp-bas{grid-template-columns:minmax(0,1fr)}}
    @media (max-width:700px){
      .cp-kpis{grid-template-columns:repeat(2,minmax(0,1fr));gap:10px} .cp-kpi{padding:12px} .cp-kpi b{font-size:19px}
      .cp-kpi.cp-res{grid-column:1/-1} .cp-expl{display:none}
      .cp-bascule{display:flex;background:#e6eaf2;border-radius:12px;padding:4px;gap:4px;margin:0 0 12px;position:sticky;top:48px;z-index:5}
      .cp-bascule button{flex:1;border:0;background:transparent;padding:10px;border-radius:9px;font:inherit;font-size:15px;font-weight:650;color:var(--encre2)}
      .cp-bascule button[aria-selected=true]{background:#fff;color:var(--encre);box-shadow:0 1px 4px rgba(16,24,40,.14)}
      .cp-t{grid-template-columns:minmax(0,1fr)}
      .js .cp-t[data-cote=charges] .cp-produits,.js .cp-t[data-cote=produits] .cp-charges{display:none}
      .cp-carte{padding:14px 16px} .cp-total b{font-size:26px} .cp-graph{height:240px}
    }
    </style>

    <div class="cp">
        <p class="cp-sous">Du <strong><?php echo dateFr($date_deb); ?></strong> au <strong><?php echo dateFr($date_fin); ?></strong> · compte de résultat mensuel : <strong><?php echo $annee; ?></strong>
            <span class="cp-expl">· produits = rétro JLASSURE à la date de souscription (même calcul que le bordereau), charges = dépenses Qonto (virements entre tes comptes exclus)</span>
            <?php if ($qontoOk): ?>· données Qonto du <?php echo date('d/m/Y à H:i', qontoDonneesDu()); ?> · <a href="<?php echo h('?' . http_build_query($qR)); ?>">Rafraîchir</a><?php endif; ?></p>
        <?php if ($msgQ !== ''): ?><p class="cp-alerte">ℹ️ <?php echo h($msgQ); ?></p><?php endif; ?>

        <div class="cp-kpis">
            <div class="cp-kpi"><span>Produits (rétro)</span><b style="color:var(--bleu)"><?php echo euros($prodPer['retro']); ?></b><small><?php echo $nbcPer; ?> contrat<?php echo $nbcPer > 1 ? 's' : ''; ?></small></div>
            <div class="cp-kpi"><span>Charges (dépenses)</span><b style="color:var(--orange)"><?php echo $qontoOk ? euros($per['dep']) : '—'; ?></b><small><?php echo $qontoOk ? $per['nbDep'] . ' opération' . ($per['nbDep'] > 1 ? 's' : '') : 'Qonto requis'; ?></small></div>
            <div class="cp-kpi cp-res"><span>Résultat (produits − charges)</span><b><?php echo $qontoOk ? euros($resPer) : '—'; ?></b><small><?php echo ($qontoOk && $prodPer['retro'] > 0) ? 'marge ' . number_format($resPer / $prodPer['retro'] * 100, 1, ',', ' ') . ' %' : '&nbsp;'; ?></small></div>
            <div class="cp-kpi"><span>Encaissé sur Qonto</span><b><?php echo $qontoOk ? euros($per['enc']) : '—'; ?></b><small>sur la période</small></div>
            <div class="cp-kpi"><span>Rétro à percevoir</span><b><?php echo $qontoOk && $annee === $anCourant ? euros($resteAPercevoir) : '—'; ?></b><small><?php echo $qontoOk && $annee === $anCourant ? 'pas encore arrivée sur Qonto' : '&nbsp;'; ?></small></div>
            <div class="cp-kpi"><span>Trésorerie</span><b><?php echo $qontoOk ? euros($soldes) : '—'; ?></b><small>solde Qonto actuel</small></div>
        </div>

        <div class="cp-bascule" role="tablist" aria-label="Côté du compte de résultat">
            <button type="button" role="tab" data-cote="charges" aria-selected="false">Charges</button>
            <button type="button" role="tab" data-cote="produits" aria-selected="true">Produits</button>
        </div>
        <div class="cp-t" data-cote="produits">
            <section class="cp-carte cp-cote cp-charges" aria-label="Charges">
                <h3>Charges</h3>
                <p class="cp-sous">Dépenses relevées sur Qonto</p>
                <?php if (!$qontoOk): ?>
                    <p class="cp-alerte" style="margin-top:12px">Qonto n'est pas connecté : configure-le depuis l'onglet <a href="?vue=depenses">Dépenses</a>.</p>
                <?php else: ?>
                <div class="cp-total"><span><?php echo $per['nbDep']; ?> opération<?php echo $per['nbDep'] > 1 ? 's' : ''; ?></span><b><?php echo euros($per['dep']); ?></b></div>
                <div class="cp-deux">
                    <div><span>Par contrat vendu</span><b><?php echo $nbcPer ? euros($per['dep'] / $nbcPer) : '—'; ?></b></div>
                    <div><span>Justificatifs manquants</span><b style="color:<?php echo $sansJustif ? '#d98a00' : 'var(--vert)'; ?>"><?php echo count($sansJustif); ?></b></div>
                </div>
                <div class="cp-bloc"><h4>Par catégorie</h4>
                    <ul class="cp-liste"><?php echo $barres($ag['cats'], $per['dep'], 'var(--orange)'); ?></ul>
                    <?php if (!$ag['cats']): ?><p class="muted">Aucune dépense sur la période.</p><?php endif; ?>
                </div>
                <div class="cp-bloc"><h4>Principaux fournisseurs</h4>
                    <ul class="cp-liste"><?php echo $barres(array_slice($ag['tiers'], 0, 6, true), $per['dep'], '#f2a07f'); ?></ul>
                </div>
                <?php if ($sansJustif): ?>
                <div class="cp-bloc"><h4>À justifier dans Qonto (<?php echo count($sansJustif); ?>)</h4>
                    <ul class="cp-liste">
                    <?php foreach (array_slice($sansJustif, 0, 12) as $t): ?>
                        <li><div class="cp-ligne"><span><?php echo dateFr($t['date']); ?> · <?php echo h($t['tiers']); ?></span><b><?php echo euros($t['montant']); ?></b></div></li>
                    <?php endforeach; ?>
                    </ul>
                    <?php if (count($sansJustif) > 12): ?><p class="cp-detail"><?php echo count($sansJustif) - 12; ?> autre(s) dans l'export des charges.</p><?php endif; ?>
                </div>
                <?php endif; ?>
                <?php if ($per['nbInterne']): ?><p class="cp-detail">Virements entre tes comptes exclus : <?php echo $per['nbInterne']; ?> (<?php echo euros($per['interne']); ?>).</p><?php endif; ?>
                <a class="cp-lien" href="?vue=depenses&amp;annee=<?php echo $annee; ?>&amp;date_deb=<?php echo h($date_deb); ?>&amp;date_fin=<?php echo h($date_fin); ?>">Toutes les opérations → Dépenses</a>
                <?php endif; ?>
            </section>

            <section class="cp-carte cp-cote cp-produits" aria-label="Produits">
                <h3>Produits</h3>
                <p class="cp-sous">Production : rétro JLASSURE des contrats souscrits sur la période</p>
                <div class="cp-total"><span><?php echo $nbcPer; ?> contrat<?php echo $nbcPer > 1 ? 's' : ''; ?></span><b><?php echo euros($prodPer['retro']); ?></b></div>
                <div class="cp-deux">
                    <div><span>Commissions RC DR</span><b><?php echo euros($prodPer['rcdr']); ?></b></div>
                    <div><span>Honoraires</span><b><?php echo euros($prodPer['hono']); ?></b></div>
                    <div><span>Rétro moyenne par contrat</span><b><?php echo $nbcPer ? euros($prodPer['retro'] / $nbcPer) : '—'; ?></b></div>
                    <div><span>Encaissé sur Qonto</span><b><?php echo $qontoOk ? euros($per['enc']) : '—'; ?></b></div>
                </div>
                <div class="cp-bloc"><h4>Par société</h4>
                    <ul class="cp-liste"><?php echo $barres($prodPer['soc'], $prodPer['retro'], 'var(--bleu)'); ?></ul>
                    <?php if (!$prodPer['soc']): ?><p class="muted">Aucun contrat sur la période.</p><?php endif; ?>
                </div>
                <div class="cp-bloc"><h4>Par état du règlement</h4>
                    <ul class="cp-liste"><?php echo $barres($prodPer['etat'], $prodPer['retro'], '#7fa8e6'); ?></ul>
                </div>
                <?php if ($payeurs): ?>
                <div class="cp-bloc"><h4>Encaissements reçus (période)</h4>
                    <ul class="cp-liste"><?php echo $barres(array_slice($payeurs, 0, 5, true), $per['enc'], '#1baf7a'); ?></ul>
                </div>
                <?php endif; ?>
                <a class="cp-lien" href="?vue=production&amp;annee=<?php echo $annee; ?>">Production mois par mois → Production</a> ·
                <a class="cp-lien" href="?vue=bordereau&amp;date_deb=<?php echo h($date_deb); ?>&amp;date_fin=<?php echo h($date_fin); ?>">Contrat par contrat → Bordereau</a>
            </section>
        </div>

        <div class="cp-bas">
            <section class="cp-carte">
                <h3>Compte de résultat <?php echo $annee; ?>, mois par mois</h3>
                <p class="cp-sous">Barres : produits et charges · courbe : résultat cumulé depuis janvier</p>
                <div class="cp-graph"><canvas id="cpGraph" role="img" aria-label="Produits, charges et résultat cumulé par mois"></canvas></div>
                <div style="overflow:auto;margin-top:8px">
                <table data-m="cartes" data-titre="1" data-fort="4">
                    <thead><tr><th>Mois</th><th class="num">Produits</th><th class="num">Charges</th><th class="num">Résultat</th><th class="num">Cumul</th><th class="num">Contrats</th></tr></thead>
                    <tbody>
                    <?php foreach ($cr as $m => $v): ?>
                        <tr><td><?php echo $moisLbl[$m - 1]; ?></td><td class="num"><?php echo euros($v['retro']); ?></td><td class="num"><?php echo $qontoOk ? euros($v['dep']) : '—'; ?></td>
                            <td class="num <?php echo $v['res'] < 0 ? 'neg' : 'pos'; ?>"><?php echo $qontoOk ? euros($v['res']) : '—'; ?></td>
                            <td class="num"><?php echo $qontoOk ? euros($v['cumul']) : '—'; ?></td><td class="num"><?php echo $v['nbc']; ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                    <tfoot><tr style="font-weight:650;background:#f7f9fd"><td>Total</td><td class="num"><?php echo euros($totCr['retro']); ?></td><td class="num"><?php echo $qontoOk ? euros($totCr['dep']) : '—'; ?></td>
                        <td class="num <?php echo $totCr['retro'] - $totCr['dep'] < 0 ? 'neg' : 'pos'; ?>"><?php echo $qontoOk ? euros($totCr['retro'] - $totCr['dep']) : '—'; ?></td><td></td><td class="num"><?php echo $totCr['nbc']; ?></td></tr></tfoot>
                </table>
                </div>
            </section>

            <section class="cp-carte">
                <h3>La rétro est-elle bien arrivée ?</h3>
                <?php if (!$qontoOk): ?>
                    <p class="cp-sous">Rapprochement disponible quand Qonto est connecté.</p>
                <?php else: ?>
                <p class="cp-sous">Rétro due de chaque mois face aux encaissements Qonto du mois où elle est payée
                    (<?php echo $L === 0 ? 'le mois même' : $L . ' mois plus tard'; ?><?php echo ($dec && $dec['fiable']) ? ', délai mesuré sur ton historique' : ', délai supposé'; ?>)</p>
                <div style="overflow:auto;margin-top:8px">
                <table data-m="cartes" data-titre="1" data-fort="4">
                    <thead><tr><th>Rétro de</th><th class="num">Due</th><th class="num">Encaissé</th><th class="num">Écart</th></tr></thead>
                    <tbody>
                    <?php foreach ($rappro as $m => $v): $ec = $v['paye'] === null ? null : $v['paye'] - $v['du']; ?>
                        <tr><td><?php echo $m >= 1 ? $moisLbl[$m - 1] : $moisLbl[$m + 11] . ' ' . ($annee - 1); ?> <span class="muted">→ <?php echo $v['mp'] <= 12 ? $moisLbl[$v['mp'] - 1] : $moisLbl[$v['mp'] - 13] . ' ' . ($annee + 1); ?></span></td>
                            <td class="num"><?php echo euros($v['du']); ?></td>
                            <td class="num"><?php echo $v['paye'] === null ? '<span class="muted">' . ($v['mp'] > 12 && $annee < $anCourant ? 'en ' . ($annee + 1) : 'à venir') . '</span>' : euros($v['paye']) . ($v['echu'] ? '' : ' <span class="muted">(en cours)</span>'); ?></td>
                            <td class="num <?php echo $ec !== null && $v['echu'] && $ec < -1 ? 'neg' : ''; ?>"><?php echo $ec === null || !$v['echu'] ? '—' : ($ec >= 0 ? '+' : '') . euros($ec); ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
                <p class="cp-detail">Les encaissements comptent tout ce qui arrive sur Qonto (hors virements entre tes comptes) : un écart peut venir d'une autre recette.
                    <?php if ($dec): ?>Ajustement encaissements ≈ <?php echo number_format($dec['k'], 2, ',', ' '); ?> × rétro, R² = <?php echo $dec['r2'] === null ? '—' : number_format($dec['r2'], 2, ',', ' '); ?> sur <?php echo $dec['n']; ?> mois.<?php endif; ?></p>
                <?php endif; ?>
            </section>
        </div>

        <section class="cp-carte" style="margin-top:16px">
            <h3>Pour le comptable</h3>
            <p class="cp-sous">Fichiers CSV (séparateur « ; », ouverture directe dans Excel)</p>
            <div class="cp-exports">
                <?php if ($qontoOk): ?><a href="<?php echo h(lienCsv(array('journal' => 'charges'))); ?>">⬇ Charges de la période</a><?php endif; ?>
                <a href="<?php echo h(lienCsv(array('journal' => 'produits'))); ?>">⬇ Produits de la période (contrat par contrat)</a>
                <a href="<?php echo h(lienCsv(array('journal' => 'resultat'))); ?>">⬇ Compte de résultat <?php echo $annee; ?> par mois</a>
            </div>
            <p class="cp-detail" style="margin-top:10px">Vue de gestion : produits à la date de souscription, charges à la date de l'opération Qonto ; ce n'est pas une comptabilité d'engagement
                (factures non payées, amortissements, TVA…) — à rapprocher de celle de ton expert-comptable.</p>
        </section>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
    <script>
    (function () {
        // Bascule Charges / Produits sur téléphone.
        var t = document.querySelector('.cp-t');
        Array.prototype.forEach.call(document.querySelectorAll('.cp-bascule button'), function (b) {
            b.addEventListener('click', function () {
                t.setAttribute('data-cote', b.getAttribute('data-cote'));
                Array.prototype.forEach.call(document.querySelectorAll('.cp-bascule button'), function (x) { x.setAttribute('aria-selected', x === b ? 'true' : 'false'); });
            });
        });
        var eur = function (v) { return Math.round(v).toLocaleString('fr-FR') + ' €'; };
        Chart.defaults.font.family = 'system-ui, -apple-system, "Segoe UI", sans-serif'; Chart.defaults.color = '#898781'; Chart.defaults.locale = 'fr-FR';
        var qonto = <?php echo $qontoOk ? 'true' : 'false'; ?>;
        var ds = [{ label: 'Produits (rétro)', data: <?php echo json_encode($cProd); ?>, backgroundColor: '#2a78d6', borderRadius: 4, borderSkipped: 'start', maxBarThickness: 18, order: 2 }];
        if (qonto) {
            ds.push({ label: 'Charges', data: <?php echo json_encode($cDep); ?>, backgroundColor: '#eb6834', borderRadius: 4, borderSkipped: 'start', maxBarThickness: 18, order: 2 });
            ds.push({ type: 'line', label: 'Résultat cumulé', data: <?php echo json_encode($cCum); ?>, borderColor: '#1baf7a', backgroundColor: '#1baf7a', borderWidth: 2.5,
                      pointRadius: 2, tension: 0.25, yAxisID: 'y2', order: 1 });
        }
        new Chart(document.getElementById('cpGraph'), { type: 'bar', data: { labels: <?php echo json_encode($cLbl); ?>, datasets: ds },
            options: { responsive: true, maintainAspectRatio: false, interaction: { mode: 'index', intersect: false },
                plugins: { legend: { position: 'bottom', labels: { usePointStyle: true, boxWidth: 12 } },
                    tooltip: { backgroundColor: '#fff', titleColor: '#52514e', bodyColor: '#0b0b0b', borderColor: 'rgba(11,11,11,.12)', borderWidth: 1, padding: 10,
                               callbacks: { label: function (c) { return ' ' + c.dataset.label + ' : ' + eur(c.parsed.y); } } } },
                scales: { x: { grid: { display: false }, border: { color: '#c3c2b7' } },
                          y: { beginAtZero: true, border: { display: false }, grid: { color: '#e1e0d9' }, ticks: { callback: function (v) { return v >= 10000 ? Math.round(v / 1000) + ' k€' : v.toLocaleString('fr-FR') + ' €'; } } },
                          y2: { display: qonto, position: 'right', grid: { display: false }, border: { display: false }, ticks: { callback: function (v) { return Math.round(v / 1000) + ' k€'; } } } } } });
    })();
    </script>
    </body></html>
    <?php
    exit;
}

// =================================================================
//  VUE DÉPENSES (Qonto, lecture seule) comparées à la rétro JLASSURE
// =================================================================
if ($vue === 'depenses') {
    $moisLbl = array('Jan', 'Fév', 'Mar', 'Avr', 'Mai', 'Juin', 'Juil', 'Août', 'Sep', 'Oct', 'Nov', 'Déc');
    $cfgQ = qontoConfig();
    if ($cfgQ === null) {
        $fq = qontoConfigFile(); $proprio = get_current_user();
        ?>
        <div class="box"><strong>Connexion Qonto à configurer</strong>
            <p class="no">Problème détecté : <?php echo h(qontoProbleme()); ?>.</p>
            <p>Crée le fichier <code><?php echo h($fq); ?></code> : il est hors du site, donc invisible depuis le web. Sur le serveur :</p>
            <pre>read -s -p "Clé secrète Qonto : " K; echo
printf 'login = "mcj-courtage-4402"\nsecret = "%s"\n' "$K" > <?php echo h($fq); ?>; unset K
chown <?php echo h($proprio . ':' . $proprio . ' ' . $fq); ?>; chmod 600 <?php echo h($fq); ?></pre>
            <p class="muted">Identifiant et clé : Qonto → Paramètres → Intégrations et partenariats → Clé API (lecture seule, aucun virement possible).</p>
        </div>
        </body></html>
        <?php
        exit;
    }

    $refresh = isset($_GET['rafraichir']);
    $anDeb = sprintf('%04d-01-01', $annee);
    $anFin = min(sprintf('%04d-12-31', $annee), date('Y-m-d'));
    $erreurQ = ''; $tx = array(); $soldes = 0.0; $nbComptes = 0;
    try {
        $org = qontoOrganisation($cfgQ, $refresh);
        foreach ($org['comptes'] as $c) { $soldes += $c['solde']; }
        $nbComptes = count($org['comptes']);
        $tx = qontoTransactions($cfgQ, $org, $anDeb, $anFin, $refresh);
        $finP = min($date_fin, date('Y-m-d'));
        if ($date_deb < $anDeb || $finP > $anFin) { // période hors de l'année affichée : chargée à part
            foreach (qontoTransactions($cfgQ, $org, $date_deb, $finP, $refresh) as $t) {
                if ($t['date'] < $anDeb || $t['date'] > $anFin) { $tx[] = $t; }
            }
        }
    } catch (Exception $e) { $erreurQ = $e->getMessage(); }

    if ($erreurQ !== '') {
        echo '<div class="box"><p class="no">✗ Lecture Qonto impossible</p><pre>' . h($erreurQ) . '</pre>'
           . '<p class="muted">Un « Invalid credentials » ou « invalid authorization header » vient de <code>' . h(qontoConfigFile())
           . '</code> : vérifier login et secret (copiés depuis Qonto, sans espace).</p></div></body></html>';
        exit;
    }

    // Rétro JLASSURE (même calcul que la Production : date de souscription, contrats avec num_contrat).
    $retroRows = array();
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = $pdo->prepare("SELECT g.id AS gid, g.id_app, DATE(g.date_demande) AS d, g.prix_assitance, g.prix_pj, g.id_lb2,
                                    r.note3, r.pa, r.marge AS r_marge, r.honoraire AS r_hono, r.etat, v.categorie AS categorie
                             FROM jl_garantie g
                             JOIN jl_reglement r ON r.id_garantie = g.id
                             LEFT JOIN jl_vehicule v ON v.id = g.id_vehi
                             WHERE g.id_app IN ($in) AND g.num_contrat <> '' AND DATE(g.date_demande) BETWEEN ? AND ?");
        $p = $ids; $p[] = min($anDeb, $date_deb); $p[] = max(sprintf('%04d-12-31', $annee), $date_fin);
        $st->execute($p);
        foreach ($st->fetchAll() as $r) {
            $mb = isset($apMap[(int) $r['id_app']]) ? $apMap[(int) $r['id_app']]['mb'] : 0;
            $retroRows[] = array('date' => $r['d'], 'gid' => (int) $r['gid'], 'retro' => retroLigne($r, $mb));
        }
    }

    $ag = qontoAgreger($tx, $retroRows, $annee, $date_deb, $date_fin);
    $per = $ag['per'];

    if ($EXPORT === 'csv') {
        $csv = array(array('Date', 'Sens', 'Tiers', 'Categorie', 'Type', 'Compte', 'Montant', 'Justificatif', 'Virement interne', 'Note'));
        foreach ($ag['export'] as $t) {
            $csv[] = array($t['date'], $t['sens'] === 'debit' ? 'Depense' : 'Encaissement', $t['tiers'], $t['categorie'],
                           qontoTypeLibelle($t['type']), $t['compte'], ($t['sens'] === 'debit' ? '-' : '') . number_format($t['montant'], 2, ',', ''),
                           $t['justif'] ? 'oui' : 'non', $t['interne'] ? 'oui' : '', $t['note']);
        }
        csvOut('depenses_' . $date_deb . '_' . $date_fin . '.csv', $csv);
    }

    $marge = $per['retro'] - $per['dep'];
    $coutContrat = $per['nbc'] > 0 ? $per['dep'] / $per['nbc'] : null;
    $maxMois = ($annee === (int) date('Y')) ? (int) date('n') : 12;
    $cDep = array(); $cRetro = array(); $cMarge = array(); $cLbl = array();
    for ($m = 1; $m <= $maxMois; $m++) {
        $cLbl[] = $moisLbl[$m - 1];
        $cDep[] = round($ag['mois'][$m]['dep'], 2);
        $cRetro[] = round($ag['mois'][$m]['retro'], 2);
        $cMarge[] = round($ag['mois'][$m]['retro'] - $ag['mois'][$m]['dep'], 2);
    }
    $qR = $_GET; unset($qR['export']); $qR['rafraichir'] = 1;
    ?>
    <p class="muted">Dépenses lues sur Qonto (lecture seule), comparées à la rétro JLASSURE (même calcul que la Production).
        Période <strong><?php echo dateFr($date_deb); ?> → <?php echo dateFr($date_fin); ?></strong> ; graphique et tableau mensuel : <strong><?php echo $annee; ?></strong>.
        Données Qonto du <?php echo date('d/m/Y à H:i', qontoDonneesDu()); ?> · <a href="<?php echo h('?' . http_build_query($qR)); ?>">Rafraîchir</a></p>

    <div class="stats">
        <div class="stat"><b style="color:#c02b2b"><?php echo euros($per['dep']); ?></b><span>Dépenses (période) · <?php echo $per['nbDep']; ?> opérations</span></div>
        <div class="stat"><b><?php echo euros($per['retro']); ?></b><span>Rétro JLASSURE (période) · <?php echo $per['nbc']; ?> contrats</span></div>
        <div class="stat hl"><b style="color:<?php echo $marge < 0 ? '#c02b2b' : '#1a7d49'; ?>"><?php echo euros($marge); ?></b><span>Marge estimée (rétro − dépenses)</span></div>
        <div class="stat"><b><?php echo $coutContrat === null ? '—' : euros($coutContrat); ?></b><span>Dépenses par contrat</span></div>
        <div class="stat"><b><?php echo euros($per['enc']); ?></b><span>Encaissements Qonto (période)</span></div>
        <div class="stat"><b><?php echo euros($soldes); ?></b><span>Solde actuel · <?php echo $nbComptes; ?> compte(s)</span></div>
    </div>
    <p class="muted">
        <?php if ($per['nbInterne']): ?>Virements entre vos comptes exclus : <?php echo $per['nbInterne']; ?> (<?php echo euros($per['interne']); ?>). <?php endif; ?>
        <?php if ($per['sansJustif']): ?><span style="color:#d98a00"><?php echo $per['sansJustif']; ?> dépense(s) sans justificatif dans Qonto sur la période.</span><?php endif; ?>
    </p>

    <p><a href="<?php echo h(lienCsv()); ?>" style="display:inline-block;background:#1a7d49;color:#fff;padding:8px 14px;border-radius:6px;text-decoration:none">⬇ Exporter les opérations de la période (CSV)</a></p>

    <div style="background:#fff;border:1px solid #e3e8f0;border-radius:8px;padding:14px;margin-top:16px">
        <strong>Dépenses vs rétro par mois — <?php echo $annee; ?></strong>
        <div style="height:300px;margin-top:8px"><canvas id="depChart"></canvas></div>
    </div>

    <div style="overflow:auto;margin-top:16px">
    <table data-m="cartes" data-titre="1" data-fort="5">
        <thead><tr><th>Mois</th><th class="num">Dépenses</th><th class="num">Encaissements</th><th class="num">Rétro JLASSURE</th>
            <th class="num">Marge estimée</th><th class="num">Contrats</th><th class="num">Dépenses / contrat</th></tr></thead>
        <tbody>
        <?php $tot = array('dep' => 0, 'enc' => 0, 'retro' => 0, 'nbc' => 0);
        for ($m = 1; $m <= $maxMois; $m++): $v = $ag['mois'][$m]; $mg = $v['retro'] - $v['dep'];
            foreach ($tot as $k => $x) { $tot[$k] += $v[$k]; } ?>
            <tr>
                <td><?php echo $moisLbl[$m - 1]; ?></td>
                <td class="num"><?php echo euros($v['dep']); ?></td>
                <td class="num"><?php echo euros($v['enc']); ?></td>
                <td class="num"><?php echo euros($v['retro']); ?></td>
                <td class="num" style="color:<?php echo $mg < 0 ? '#c02b2b' : '#1a7d49'; ?>"><?php echo euros($mg); ?></td>
                <td class="num"><?php echo $v['nbc']; ?></td>
                <td class="num"><?php echo $v['nbc'] ? euros($v['dep'] / $v['nbc']) : '—'; ?></td>
            </tr>
        <?php endfor; $mgT = $tot['retro'] - $tot['dep']; ?>
            <tr style="font-weight:600;background:#f7f9fd">
                <td>Total</td>
                <td class="num"><?php echo euros($tot['dep']); ?></td>
                <td class="num"><?php echo euros($tot['enc']); ?></td>
                <td class="num"><?php echo euros($tot['retro']); ?></td>
                <td class="num" style="color:<?php echo $mgT < 0 ? '#c02b2b' : '#1a7d49'; ?>"><?php echo euros($mgT); ?></td>
                <td class="num"><?php echo $tot['nbc']; ?></td>
                <td class="num"><?php echo $tot['nbc'] ? euros($tot['dep'] / $tot['nbc']) : '—'; ?></td>
            </tr>
        </tbody>
    </table>
    </div>

    <div style="display:flex;flex-wrap:wrap;gap:20px;margin-top:16px">
        <div style="flex:1 1 420px;min-width:320px;overflow:auto">
            <strong>Dépenses par catégorie — période</strong>
            <table data-m="serree">
                <thead><tr><th>Catégorie</th><th class="num">Montant</th><th class="num">Part</th><th class="num">Opérations</th></tr></thead>
                <tbody>
                <?php foreach ($ag['cats'] as $nom => $c): ?>
                    <tr><td><?php echo h($nom); ?></td><td class="num"><?php echo euros($c['montant']); ?></td>
                        <td class="num"><?php echo $per['dep'] > 0 ? round($c['montant'] / $per['dep'] * 100, 1) : 0; ?> %</td><td class="num"><?php echo $c['nb']; ?></td></tr>
                <?php endforeach; ?>
                <?php if (!$ag['cats']): ?><tr><td colspan="4" class="muted">Aucune dépense sur la période.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
        <div style="flex:1 1 420px;min-width:320px;overflow:auto">
            <strong>Top 10 fournisseurs — période</strong>
            <table data-m="serree">
                <thead><tr><th>Fournisseur / bénéficiaire</th><th class="num">Montant</th><th class="num">Part</th><th class="num">Opérations</th></tr></thead>
                <tbody>
                <?php foreach ($ag['tiers'] as $nom => $c): ?>
                    <tr><td><?php echo h($nom); ?></td><td class="num"><?php echo euros($c['montant']); ?></td>
                        <td class="num"><?php echo $per['dep'] > 0 ? round($c['montant'] / $per['dep'] * 100, 1) : 0; ?> %</td><td class="num"><?php echo $c['nb']; ?></td></tr>
                <?php endforeach; ?>
                <?php if (!$ag['tiers']): ?><tr><td colspan="4" class="muted">Aucune dépense sur la période.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <h2>Dépenses de la période</h2>
    <div style="overflow:auto">
    <table data-m="cartes" data-titre="2" data-fort="6" data-cache="5" data-large="8">
        <thead><tr><th>Date</th><th>Fournisseur / bénéficiaire</th><th>Catégorie</th><th>Type</th><th>Compte</th><th class="num">Montant</th><th class="ctr">Justificatif</th><th>Note</th></tr></thead>
        <tbody>
        <?php foreach (array_slice($ag['lignes'], 0, 300) as $t): ?>
            <tr>
                <td><?php echo dateFr($t['date']); ?></td>
                <td><?php echo h($t['tiers']); ?></td>
                <td><?php echo h($t['categorie']); ?></td>
                <td><?php echo h(qontoTypeLibelle($t['type'])); ?></td>
                <td><?php echo h($t['compte']); ?></td>
                <td class="num"><?php echo euros($t['montant']); ?></td>
                <td class="ctr"><?php echo $t['justif'] ? '<span class="ok">✓</span>' : '<span style="color:#d98a00">manquant</span>'; ?></td>
                <td style="white-space:normal;max-width:320px"><?php echo h($t['note']); ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$ag['lignes']): ?><tr><td colspan="8" class="muted">Aucune dépense sur la période.</td></tr><?php endif; ?>
        </tbody>
    </table>
    <?php if (count($ag['lignes']) > 300): ?><p class="muted">300 premières lignes affichées sur <?php echo count($ag['lignes']); ?> : l'export CSV contient tout.</p><?php endif; ?>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
    <script>
    (function () {
        var eur = function (v) { return v.toLocaleString('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' €'; };
        new Chart(document.getElementById('depChart'), {
            type: 'bar',
            data: { labels: <?php echo json_encode($cLbl); ?>, datasets: [
                { label: 'Dépenses', data: <?php echo json_encode($cDep); ?>, backgroundColor: '#e05a5a' },
                { label: 'Rétro JLASSURE', data: <?php echo json_encode($cRetro); ?>, backgroundColor: '#1f5eff' },
                { type: 'line', label: 'Marge estimée', data: <?php echo json_encode($cMarge); ?>, borderColor: '#1a7d49', backgroundColor: '#1a7d49', tension: 0.2 } ] },
            options: { responsive: true, maintainAspectRatio: false, interaction: { mode: 'index', intersect: false },
                plugins: { tooltip: { callbacks: { label: function (c) { return c.dataset.label + ' : ' + eur(c.parsed.y); } } } },
                scales: { y: { ticks: { callback: function (v) { return v.toLocaleString('fr-FR') + ' €'; } } } } }
        });
    })();
    </script>
    </body></html>
    <?php
    exit;
}

// =================================================================
//  VUE DEVIS (demandes non transformées en contrat)
// =================================================================
if ($vue === 'devis') {
    if (!$idsUsed) {
        $rows = array();
    } else {
        $in = implode(',', array_fill(0, count($idsUsed), '?'));
        $sql = "SELECT g.id, g.id_app, g.num_garantie, g.type_contrat, g.formule, g.date_demande, g.date_effet, g.prix_formule,
                       g.prix_achat AS g_pa, g.marge AS g_marge, g.honoraire AS g_hono, g.id_lb2, g.note AS note,
                       cl.nom AS cnom, cl.prenom AS cprenom, cl.ville AS cville, cl.mobile AS cmobile, cl.mail AS cmail,
                       v.immatriculation AS immat, v.marque AS marque, v.modele AS modele, v.categorie AS categorie
                FROM jl_garantie g
                LEFT JOIN jl_client cl ON cl.id = g.id_cli
                LEFT JOIN jl_vehicule v ON v.id = g.id_vehi
                WHERE g.id_app IN ($in) AND (g.num_contrat = '' OR g.num_contrat IS NULL)
                      AND g.status = 'V'
                      AND DATE(g.date_demande) BETWEEN ? AND ?
                ORDER BY g.date_demande DESC, g.id DESC";
        $st = $pdo->prepare($sql);
        $params = $idsUsed; $params[] = $date_deb; $params[] = $date_fin;
        $st->execute($params);
        $rows = $st->fetchAll();
    }

    $aujourdhui = strtotime(date('Y-m-d'));

    /** Rétro estimée d'un devis (pas encore payé) : basée sur les montants de la garantie. */
    $retroDevis = function ($r, $mb) {
        $primeEsc = num($r['g_pa']);
        $pv = $primeEsc + num($r['g_marge']) + num($r['g_hono']);
        if ($mb == 1) {
            $base = catCam($r['categorie']) ? ($pv - 1) : $pv;
            $rcdr = round(($base - $primeEsc) * 0.4764, 2);
            $hono = round(num($r['id_lb2']), 2);
        } else {
            $rcdr = round(num($r['id_lb2']), 2);
            $hono = 0;
        }
        if ($rcdr <= 0) { $rcdr = 0; } if ($hono <= 0) { $hono = 0; }
        return $rcdr + $hono;
    };

    // Croisement des plaques avec les contrats PAYÉS (règlement principal en état P), tous apporteurs confondus
    $immats = array();
    foreach ($rows as $r) { $im = trim((string) $r['immat']); if ($im !== '' && !in_array($im, $immats, true)) { $immats[] = $im; } }
    $payeParPlaque = array(); // immat => liste des contrats payés [nc, dd (date_demande), de (date_effet)]
    if ($immats) {
        $ph = implode(',', array_fill(0, count($immats), '?'));
        $stP = $pdo->prepare("SELECT v.immatriculation AS immat, g.num_contrat AS nc, g.date_demande AS dd, g.date_effet AS de
                              FROM jl_garantie g
                              JOIN jl_vehicule v ON v.id = g.id_vehi
                              JOIN jl_reglement r ON r.id = g.id_reglement
                              WHERE g.num_contrat <> '' AND r.etat = 'P' AND v.immatriculation IN ($ph)");
        $stP->execute($immats);
        foreach ($stP->fetchAll() as $p) { if ($p['immat'] !== '') { $payeParPlaque[$p['immat']][] = $p; } }
    }

    // Un devis est « payé ensuite » seulement s'il existe, pour la même plaque, un contrat payé
    // demandé APRÈS le devis (le client est revenu souscrire). On retourne le premier d'entre eux (ou null).
    $plaquePayee = function ($r) use ($payeParPlaque) {
        $im = $r['immat'];
        if ($im === '' || !isset($payeParPlaque[$im])) { return null; }
        $ts = strtotime($r['date_demande']);
        $best = null;
        foreach ($payeParPlaque[$im] as $c) {
            if (strtotime($c['dd']) > $ts) {
                if ($best === null || strtotime($c['dd']) < strtotime($best['dd'])) { $best = $c; }
            }
        }
        return $best;
    };

    $totRetro = 0;
    foreach ($rows as $r) {
        $mb = isset($apMap[(int) $r['id_app']]) ? $apMap[(int) $r['id_app']]['mb'] : 0;
        $totRetro += $retroDevis($r, $mb);
    }

    // URL JLASSURE (modifiable dans db.ini : jlassure_url = "..."). {id} est remplacé
    // par l'id de la garantie s'il est présent dans l'URL.
    $jlUrlTpl = (isset($cfg['jlassure_url']) && $cfg['jlassure_url'] !== '')
        ? $cfg['jlassure_url']
        : 'https://www.jlassure.com/sousfiche/gestion/index.php?view=GTEMRC';

    if ($EXPORT === 'csv') {
        $csv = array(array('Date', 'N devis', 'Societe', 'Client', 'Ville', 'Mobile', 'Mail', 'Immat', 'Vehicule', 'Retro estimee', 'Contrat paye apres le devis', 'Anciennete (j)', 'Note'));
        foreach ($rows as $r) {
            $age = floor(($aujourdhui - strtotime($r['date_demande'])) / 86400);
            $soc = isset($apMap[(int) $r['id_app']]) ? $apMap[(int) $r['id_app']]['societe'] : '';
            $mb = isset($apMap[(int) $r['id_app']]) ? $apMap[(int) $r['id_app']]['mb'] : 0;
            $pc = $plaquePayee($r); $paye = $pc ? $pc['nc'] : '';
            $csv[] = array(dateFr($r['date_demande']), $r['num_garantie'], $soc, trim($r['cnom'] . ' ' . $r['cprenom']), $r['cville'],
                $r['cmobile'], $r['cmail'], $r['immat'], trim($r['marque'] . ' ' . $r['modele']),
                $retroDevis($r, $mb), $paye, $age, noteFmt($r['note']));
        }
        csvOut('devis_' . $date_deb . '_' . $date_fin . '.csv', $csv);
    }
    ?>
    <p class="muted">Devis <?php echo h($LABEL); ?> (demandes sans n° de contrat) du
       <?php echo dateFr($date_deb); ?> au <?php echo dateFr($date_fin); ?>.</p>
    <?php $nbPaye = 0; foreach ($rows as $r) { if ($plaquePayee($r)) { $nbPaye++; } } ?>
    <div class="stats">
        <div class="stat"><b><?php echo count($rows); ?></b><span>Devis en attente</span></div>
        <div class="stat"><b><?php echo euros($totRetro); ?></b><span>Rétro estimée cumulée</span></div>
        <div class="stat"><b style="color:#1a7d49"><?php echo $nbPaye; ?></b><span>Dont contrat payé ensuite (même plaque)</span></div>
    </div>
    <p><a class="btn btn-vert" href="<?php echo h(lienCsv()); ?>">⬇ Exporter en CSV</a></p>

    <?php if (!$rows): ?>
        <p class="muted">Aucun devis en attente sur cette période.</p>
    <?php else: ?>
    <div style="overflow:auto">
    <table class="dv-table" data-m="cartes" data-titre="3" data-fort="6" data-large="4,5,8">
        <thead><tr>
            <th>Date</th><th>Devis</th><th>Client</th><th>Contact</th><th>Véhicule</th><th class="num">Rétro est.</th><th>Payé ensuite ?</th><th>Note</th>
        </tr></thead>
        <tbody>
        <?php foreach ($rows as $r):
            $veh = trim($r['marque'] . ' ' . $r['modele']);
            $age = max(0, (int) floor(($aujourdhui - strtotime(substr($r['date_demande'], 0, 10))) / 86400));
            $soc = isset($apMap[(int) $r['id_app']]) ? $apMap[(int) $r['id_app']]['societe'] : '';
            $mb = isset($apMap[(int) $r['id_app']]) ? $apMap[(int) $r['id_app']]['mb'] : 0;
            $paye = $plaquePayee($r);
            $bg = $paye ? '#dcf5e8' : (($age > 7) ? '#fff2d9' : '#fff');
            $note = noteFmt($r['note']);
        ?>
            <tr style="background:<?php echo $bg; ?>">
                <td class="dv-date"><?php echo dateFr($r['date_demande']); ?><small><?php echo $age === 0 ? 'aujourd\'hui' : ($age === 1 ? 'hier' : 'il y a ' . $age . ' j'); ?></small></td>
                <td><a href="#" onclick="chercherJl(this.getAttribute('data-ng'));return false;" data-ng="<?php echo h($r['num_garantie']); ?>" title="Rechercher ce devis dans JLASSURE"><?php echo h($r['num_garantie']); ?> ↗</a><small><?php echo h($soc); ?></small></td>
                <td><b><?php echo h(trim($r['cnom'] . ' ' . $r['cprenom'])); ?></b><small><?php echo h($r['cville']); ?></small></td>
                <td class="dv-contact"><?php echo ($r['cmobile'] !== '' && $r['cmobile'] !== null) ? '<a href="tel:' . h(preg_replace('/[^0-9+]/', '', $r['cmobile'])) . '">' . h($r['cmobile']) . '</a>' : ''; ?><?php echo ($r['cmail'] !== '' && $r['cmail'] !== null) ? '<small><a class="muted" href="mailto:' . h($r['cmail']) . '">' . h($r['cmail']) . '</a></small>' : ''; ?></td>
                <td><?php echo h($r['immat']); ?><?php echo $veh !== '' ? '<small>' . h($veh) . '</small>' : ''; ?></td>
                <td class="num dv-retro"><?php echo euros($retroDevis($r, $mb)); ?></td>
                <td><?php if ($paye): ?><span class="badge b-P" title="Contrat payé pour cette plaque, demandé le <?php echo h(dateFr($paye['dd'])); ?> (après ce devis), effet <?php echo h(dateFr($paye['de'])); ?>">Payé</span><small><?php echo h($paye['nc']); ?></small><?php else: ?><span class="muted">—</span><?php endif; ?></td>
                <td class="dv-note"><?php echo $note !== '' ? nl2br(h($note)) : '<span class="muted">—</span>'; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>

    <script>
    // Ouvre JLASSURE (GTEMRC) et lance la recherche "Projet N°" = num_garantie (POST).
    function chercherJl(ng) {
        var f = document.createElement('form');
        f.method = 'POST';
        f.action = <?php echo json_encode(str_replace('{id}', '', $jlUrlTpl)); ?>;
        f.target = '_blank';
        function add(n, v) { var i = document.createElement('input'); i.type = 'hidden'; i.name = n; i.value = v; f.appendChild(i); }
        add('numdemande', ng);
        add('Envoyer', 'Rechercher');
        document.body.appendChild(f);
        f.submit();
        document.body.removeChild(f);
    }
    </script>

    <p class="tools">Devis = garanties sans <code>num_contrat</code>, statut V.
        « Payé ensuite » = un contrat existe pour la même immatriculation, tous apporteurs confondus, avec son règlement principal payé (état P)
        et une date de demande postérieure à celle du devis. <a href="?t=jl_garantie">jl_garantie</a></p>
    </body></html>
    <?php
    exit;
}

// =================================================================
//  VUE RENOUVELLEMENTS
// =================================================================
if ($vue === 'renouvellements') {
    if (!$idsUsed) {
        $rows = array();
    } else {
        $in = implode(',', array_fill(0, count($idsUsed), '?'));
        // Jointure sur le règlement principal (g.id_reglement) pour connaître l'état.
        // On exclut les contrats annulés (etat = 'A').
        $sql = 'SELECT g.id AS gid, g.id_app, g.id_vehi, g.id_cli, g.num_contrat, g.type_contrat, g.formule, g.duree,
                       g.date_effet, g.date_fin, g.date_demande, g.prix_formule, r.etat AS etat,
                       cl.nom AS client_nom, cl.prenom AS client_prenom, cl.ville AS client_ville,
                       cl.telephone AS client_tel, cl.mobile AS client_mobile, cl.mail AS client_mail,
                       cl.adresse AS client_adresse, cl.code_postal AS client_cp,
                       v.immatriculation, v.marque, v.modele
                FROM jl_garantie g
                LEFT JOIN jl_client cl ON cl.id = g.id_cli
                LEFT JOIN jl_vehicule v ON v.id = g.id_vehi
                LEFT JOIN jl_reglement r ON r.id = g.id_reglement
                WHERE g.id_app IN (' . $in . ") AND g.num_contrat <> ''
                      AND (r.etat IS NULL OR r.etat <> 'A')
                      AND DATE(g.date_demande) BETWEEN ? AND ?
                ORDER BY g.id_vehi, g.date_effet";
        $st = $pdo->prepare($sql);
        $params = $idsUsed; $params[] = $date_deb; $params[] = $date_fin;
        $st->execute($params);
        $rows = $st->fetchAll();
    }

    // Regroupement par VÉHICULE (renouvellement même véhicule)
    $groupes = array();
    // Regroupement par CLIENT (fidélité, véhicule différent ou non)
    $parClient = array();
    foreach ($rows as $r) {
        $soc = isset($apMap[(int) $r['id_app']]) ? $apMap[(int) $r['id_app']]['societe'] : '';

        // — par véhicule —
        $k = (int) $r['id_vehi'];
        if ($k > 0) {
            if (!isset($groupes[$k])) {
                $groupes[$k] = array(
                    'id_vehi' => $k, 'immat' => $r['immatriculation'],
                    'vehicule' => trim($r['marque'] . ' ' . $r['modele']),
                    'client' => trim($r['client_nom'] . ' ' . $r['client_prenom']),
                    'ville' => $r['client_ville'], 'societe' => $soc,
                    'contrats' => array(), 'total' => 0,
                );
            }
            $groupes[$k]['contrats'][] = $r;
            $groupes[$k]['total'] += num($r['prix_formule']);
        }

        // — par client —
        $cid = (int) $r['id_cli'];
        if ($cid > 0) {
            if (!isset($parClient[$cid])) {
                $parClient[$cid] = array(
                    'client' => trim($r['client_nom'] . ' ' . $r['client_prenom']),
                    'ville' => $r['client_ville'], 'societe' => $soc,
                    'tel' => $r['client_tel'], 'mobile' => $r['client_mobile'], 'mail' => $r['client_mail'],
                    'adresse' => trim($r['client_adresse'] . ' ' . $r['client_cp'] . ' ' . $r['client_ville']),
                    'nb' => 0, 'vehs' => array(), 'total' => 0, 'contrats' => array(),
                );
            }
            $parClient[$cid]['nb']++;
            if ($k > 0) { $parClient[$cid]['vehs'][$k] = 1; }
            $parClient[$cid]['total'] += num($r['prix_formule']);
            $parClient[$cid]['contrats'][] = $r;
        }
    }

    $multi = array();
    foreach ($groupes as $g) { if (count($g['contrats']) >= 2) { $multi[] = $g; } }
    usort($multi, function ($a, $b) { return count($b['contrats']) - count($a['contrats']); });

    $fideles = array();
    foreach ($parClient as $c) { if ($c['nb'] >= 2) { $fideles[] = $c; } }
    usort($fideles, function ($a, $b) { return $b['nb'] - $a['nb']; });

    $nbVeh = count($multi); $nbContrats = 0; $totPrime = 0;
    foreach ($multi as $g) { $nbContrats += count($g['contrats']); $totPrime += $g['total']; }

    if ($EXPORT === 'vehicules') {
        $csv = array(array('Immat', 'Vehicule', 'Client', 'Ville', 'Societe', 'Nb contrats vehicule', 'N contrat', 'Type', 'Formule', 'Date effet', 'Echeance', 'Duree', 'Prime'));
        foreach ($multi as $g) {
            foreach ($g['contrats'] as $ct) {
                $csv[] = array($g['immat'], $g['vehicule'], $g['client'], $g['ville'], $g['societe'], count($g['contrats']),
                    $ct['num_contrat'], $ct['type_contrat'], $ct['formule'], dateFr($ct['date_effet']), dateFr($ct['date_fin']), $ct['duree'], num($ct['prix_formule']));
            }
        }
        csvOut('renouvellements_vehicules.csv', $csv);
    }
    if ($EXPORT === 'csv') {
        $csv = array(array('Client', 'Ville', 'Societe', 'Nb contrats', 'Nb vehicules', 'Primes cumulees', 'Telephone', 'Mobile', 'Mail'));
        foreach ($fideles as $c) {
            $csv[] = array($c['client'], $c['ville'], $c['societe'], $c['nb'], count($c['vehs']), round($c['total'], 2), $c['tel'], $c['mobile'], $c['mail']);
        }
        csvOut('clients_fideles.csv', $csv);
    }
    // Sous-vue choisie (bascule) : même véhicule OU par nombre de contrats
    $sous = (isset($_GET['sous']) && $_GET['sous'] === 'clients') ? 'clients' : 'vehicule';
    $baseQ = $_GET; unset($baseQ['export']);
    $lienVeh = '?' . http_build_query(array_merge($baseQ, array('vue' => 'renouvellements', 'sous' => 'vehicule')));
    $lienCli = '?' . http_build_query(array_merge($baseQ, array('vue' => 'renouvellements', 'sous' => 'clients')));
    ?>
    <p class="muted"><?php echo h($LABEL); ?> — souscriptions du <?php echo dateFr($date_deb); ?> au <?php echo dateFr($date_fin); ?> (contrats annulés exclus).</p>
    <div class="stats">
        <div class="stat"><b><?php echo $nbVeh; ?></b><span>Véhicules renouvelés</span></div>
        <div class="stat"><b><?php echo count($fideles); ?></b><span>Clients fidèles</span></div>
        <div class="stat"><b><?php echo $nbContrats; ?></b><span>Contrats (même véhicule)</span></div>
        <div class="stat"><b><?php echo euros($totPrime); ?></b><span>Primes cumulées (véhicule)</span></div>
    </div>

    <div style="display:inline-flex;border:1px solid #ccd4e2;border-radius:8px;overflow:hidden;margin:6px 0 4px;font-weight:600">
        <a href="<?php echo h($lienVeh); ?>" style="padding:9px 18px;text-decoration:none;<?php echo $sous === 'vehicule' ? 'background:#1f5eff;color:#fff' : 'color:#1f5eff;background:#fff'; ?>">🚗 Même véhicule (<?php echo $nbVeh; ?>)</a>
        <a href="<?php echo h($lienCli); ?>" style="padding:9px 18px;text-decoration:none;border-left:1px solid #ccd4e2;<?php echo $sous === 'clients' ? 'background:#1f5eff;color:#fff' : 'color:#1f5eff;background:#fff'; ?>">👥 Par nombre de contrats (<?php echo count($fideles); ?>)</a>
    </div>

    <?php if ($sous === 'vehicule'): ?>
    <h2>Renouvellements — même véhicule</h2>
    <p><a href="<?php echo h(lienCsv(array('export' => 'vehicules'))); ?>" style="display:inline-block;background:#1a7d49;color:#fff;padding:7px 13px;border-radius:6px;text-decoration:none;font-size:14px">⬇ Exporter (véhicules)</a></p>
    <?php if (!$multi): ?>
        <p class="muted">Aucun véhicule avec plusieurs contrats sur cette période.
        Élargis la période (ex. 01/01/2026 → 31/12/2026).</p>
    <?php else: ?>
    <div style="overflow:auto">
    <table data-m="cartes" data-titre="1" data-fort="7">
        <thead><tr>
            <th>N° contrat</th><th>Type</th><th>Formule</th><th>Date effet</th><th>Échéance</th><th class="ctr">Durée</th><th class="num">Prime</th>
        </tr></thead>
        <tbody>
        <?php foreach ($multi as $g): ?>
            <tr style="background:#eef4ff">
                <td colspan="7" style="padding:8px 10px">
                    🚗 <strong><?php echo h($g['immat'] !== '' && $g['immat'] !== null ? $g['immat'] : 'Véhicule #' . $g['id_vehi']); ?></strong>
                    <?php echo $g['vehicule'] !== '' ? '— ' . h($g['vehicule']) : ''; ?>
                    &nbsp;|&nbsp; Client : <strong><?php echo h($g['client']); ?></strong>
                    <?php echo $g['ville'] !== '' ? '(' . h($g['ville']) . ')' : ''; ?>
                    <?php echo $g['societe'] !== '' ? '&nbsp;|&nbsp; ' . h($g['societe']) : ''; ?>
                    &nbsp;|&nbsp; <strong style="color:#1f5eff"><?php echo count($g['contrats']); ?> contrats</strong>
                    &nbsp;|&nbsp; Total <?php echo euros($g['total']); ?>
                </td>
            </tr>
            <?php foreach ($g['contrats'] as $c): ?>
            <tr>
                <td><?php echo h($c['num_contrat']); ?></td>
                <td><?php echo h($c['type_contrat']); ?></td>
                <td><?php echo h($c['formule']); ?></td>
                <td><?php echo dateFr($c['date_effet']); ?></td>
                <td><?php echo dateFr($c['date_fin']); ?></td>
                <td class="ctr"><?php echo h($c['duree']); ?></td>
                <td class="num"><?php echo euros(num($c['prix_formule'])); ?></td>
            </tr>
            <?php endforeach; ?>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>
    <?php endif; /* fin sous=vehicule */ ?>

    <?php if ($sous === 'clients'): ?>
    <h2>Clients fidèles — plusieurs contrats (véhicule différent ou non)</h2>
    <p><a href="<?php echo h(lienCsv()); ?>" style="display:inline-block;background:#1a7d49;color:#fff;padding:7px 13px;border-radius:6px;text-decoration:none;font-size:14px">⬇ Exporter (clients fidèles)</a></p>
    <?php if (!$fideles): ?>
        <p class="muted">Aucun client avec plusieurs contrats sur cette période.</p>
    <?php else: ?>
    <p class="muted" style="margin-top:0">Clique sur un client pour afficher ses coordonnées et ses contrats.</p>
    <div style="overflow:auto">
    <table data-m="cartes" data-titre="1" data-fort="6">
        <thead><tr>
            <th>Client</th><th>Ville</th><th>Société</th>
            <th class="ctr">Nb contrats</th><th class="ctr">Nb véhicules</th><th class="num">Primes cumulées</th>
        </tr></thead>
        <tbody>
        <?php foreach ($fideles as $i => $c): ?>
            <tr onclick="toggleCli(<?php echo $i; ?>)" style="cursor:pointer">
                <td>▸ <strong><?php echo h($c['client']); ?></strong></td>
                <td><?php echo h($c['ville']); ?></td>
                <td><?php echo h($c['societe']); ?></td>
                <td class="ctr"><strong style="color:#1f5eff"><?php echo $c['nb']; ?></strong></td>
                <td class="ctr"><?php echo count($c['vehs']); ?></td>
                <td class="num"><?php echo euros($c['total']); ?></td>
            </tr>
            <tr id="cli-<?php echo $i; ?>" style="display:none">
                <td colspan="6" style="background:#f9fbff;padding:12px 16px">
                    <div style="margin-bottom:10px">
                        <strong>Coordonnées</strong> &nbsp;|&nbsp;
                        📞 <?php echo $c['tel'] !== '' && $c['tel'] !== null ? '<a href="tel:' . h($c['tel']) . '">' . h($c['tel']) . '</a>' : '<span class="muted">—</span>'; ?>
                        &nbsp; 📱 <?php echo $c['mobile'] !== '' && $c['mobile'] !== null ? '<a href="tel:' . h($c['mobile']) . '">' . h($c['mobile']) . '</a>' : '<span class="muted">—</span>'; ?>
                        &nbsp; ✉️ <?php echo $c['mail'] !== '' && $c['mail'] !== null ? '<a href="mailto:' . h($c['mail']) . '">' . h($c['mail']) . '</a>' : '<span class="muted">—</span>'; ?>
                        <?php echo $c['adresse'] !== '' ? '<br>🏠 ' . h($c['adresse']) : ''; ?>
                    </div>
                    <table style="margin-top:4px" data-m="serree">
                        <thead><tr><th>Date</th><th>N° contrat</th><th>Véhicule</th><th class="num">Prime</th></tr></thead>
                        <tbody>
                        <?php foreach ($c['contrats'] as $ct):
                            $veh = trim($ct['marque'] . ' ' . $ct['modele']); ?>
                            <tr>
                                <td><?php echo dateFr($ct['date_demande']); ?></td>
                                <td><?php echo h($ct['num_contrat']); ?></td>
                                <td><?php echo h($ct['immatriculation']); ?><?php echo $veh !== '' ? ' <span class="muted">' . h($veh) . '</span>' : ''; ?></td>
                                <td class="num"><?php echo euros(num($ct['prix_formule'])); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <script>
    function toggleCli(i){ var e=document.getElementById('cli-'+i); if(e){ e.style.display = (e.style.display==='none') ? '' : 'none'; } }
    </script>
    <?php endif; ?>
    <?php endif; /* fin sous=clients */ ?>

    <p class="tools">Contrat annulé = règlement principal en état « A ». <a href="?t=jl_garantie">jl_garantie</a> · <a href="?t=jl_vehicule">jl_vehicule</a></p>
    </body></html>
    <?php
    exit;
}

// =================================================================
//  VUE CLICS PARTENAIRES : clics des pages partenaires de jlassure.com (partenaires_clics.log)
//  rapprochés des signatures des contrats (jl_signatures, même adresse IP)
// =================================================================
if ($vue === 'clics') {
    date_default_timezone_set('Europe/Paris'); // heures du fichier de clics = heure de Paris ; signatures en secondes (absolues)
    // Accès au fichier de clics : chemin sur ce serveur, ou clics_export.php déposé sur jlassure.com (avec une clé propre à ce site).
    $msgChemin = ''; $reg = clicsReglages();
    if (isset($_POST['clics_chemin'])) {
        $ch = trim((string) $_POST['clics_chemin']);
        if (!jetonOk()) { $msgChemin = 'Session expirée, réessayez.'; }
        elseif (!preg_match('/\.log$/', $ch)) { $msgChemin = 'Le chemin doit se terminer par ' . CLICS_FICHIER . '.'; }
        elseif (($diag = clicsDiagChemin($ch)) !== 'ok') { $msgChemin = $ch . ' : ' . $diag . '. Utilisez plutôt la lecture par jlassure.com.'; }
        else { $reg['chemin'] = $ch; if (clicsEcrireReglages($reg)) { header('Location: ?vue=clics'); exit; } $msgChemin = 'Impossible d\'enregistrer le réglage (' . clicsReglage() . ').'; }
    }
    if (isset($_POST['clics_depuis_ok'])) { // début de l'analyse
        if (!jetonOk()) { $msgChemin = 'Session expirée, réessayez.'; }
        else {
            $d = isset($_POST['clics_tout']) ? 'tout' : trim((string) (isset($_POST['clics_depuis']) ? $_POST['clics_depuis'] : ''));
            if ($d !== 'tout' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) { $msgChemin = 'Date invalide.'; }
            else {
                $reg['depuis'] = $d;
                if (clicsEcrireReglages($reg)) { header('Location: ?' . http_build_query(array_merge(array('vue' => 'clics'), $_GET))); exit; }
                $msgChemin = 'Impossible d\'enregistrer le réglage (' . clicsReglage() . ').';
            }
        }
    }
    if (isset($_POST['clics_liens_ok'])) { // vos liens, cochés dans l'onglet
        if (!jetonOk()) { $msgChemin = 'Session expirée, réessayez.'; }
        else {
            $liens = array();
            foreach ((isset($_POST['clics_liens']) && is_array($_POST['clics_liens']) ? $_POST['clics_liens'] : array()) as $l) {
                $l = trim(str_replace(array('|', '"'), '', (string) $l)); if ($l !== '' && strlen($l) <= 80) { $liens[$l] = 1; }
            }
            $reg['liens'] = implode('|', array_keys($liens));
            if (clicsEcrireReglages($reg)) { header('Location: ?' . http_build_query(array_merge(array('vue' => 'clics'), $_GET))); exit; }
            $msgChemin = 'Impossible d\'enregistrer le réglage (' . clicsReglage() . ').';
        }
    }
    if (isset($_POST['clics_export'])) {
        $url = trim((string) $_POST['clics_url']);
        if (!jetonOk()) { $msgChemin = 'Session expirée, réessayez.'; }
        elseif (!preg_match('#^https?://[^/\s]+/\S*\.php$#', $url)) { $msgChemin = 'Adresse invalide : elle doit finir par clics_export.php.'; }
        else {
            if (empty($reg['cle'])) { $reg['cle'] = function_exists('random_bytes') ? bin2hex(random_bytes(16)) : bin2hex(openssl_random_pseudo_bytes(16)); }
            $reg['url'] = $url;
            if (!clicsEcrireReglages($reg)) { $msgChemin = 'Impossible d\'enregistrer le réglage (' . clicsReglage() . ').'; }
            else {
                while (ob_get_level() > 0) { ob_end_clean(); }
                header('Content-Type: application/octet-stream');
                header('Content-Disposition: attachment; filename="clics_export.php"');
                echo clicsScriptExport($reg['cle']); exit;
            }
        }
    }
    $fenetres = array(1 => '1 h', 6 => '6 h', 24 => '24 h', 72 => '3 jours');
    $fenH = (isset($_GET['fen']) && isset($fenetres[(int) $_GET['fen']])) ? (int) $_GET['fen'] : 24;
    // Période analysée : la période choisie, mais pas avant le début de l'analyse.
    $depuis = clicsDepuis();
    $clDeb = ($depuis !== '' && $depuis > $date_deb) ? $depuis : $date_deb;
    $src = clicsSource($clDeb, $date_fin);
    $hm = function ($t) { return date('d/m', $t) . ' ' . date('H:i', $t); };
    $duree = function ($s) {
        if ($s === null) { return '—'; }
        if ($s < 3600) { return max(1, (int) round($s / 60)) . ' min'; }
        if ($s < 86400) { return floor($s / 3600) . ' h ' . sprintf('%02d', floor(($s % 3600) / 60)); }
        return round($s / 86400, 1) . ' j';
    };
    $pc = function ($a, $b) { return $b ? number_format($a / $b * 100, $a / $b < 0.1 ? 1 : 0, ',', ' ') . ' %' : '—'; };
    echo '<div class="cl-tete"><div class="muted cl-intro">Clics sur les liens des partenaires de jlassure.com du ' . dateFr($clDeb) . ' au ' . dateFr($date_fin)
       . ', rapprochés des contrats signés depuis la même adresse IP dans les ';
    echo '<form method="get" class="cl-fen"><input type="hidden" name="vue" value="clics"><select name="fen" onchange="this.form.submit()" aria-label="Fenêtre">';
    foreach ($fenetres as $k => $l) { echo '<option value="' . $k . '"' . ($k === $fenH ? ' selected' : '') . '>' . $l . '</option>'; }
    echo '</select><noscript><button class="btn btn-sec">OK</button></noscript></form> qui suivent le clic.</div>';
    echo '<details class="cl-depuis"><summary>' . ($depuis !== '' ? 'Analyse à partir du <b>' . dateFr($depuis) . '</b>' : 'Analyse sur <b>tout l\'historique</b>') . ' <span class="muted">(modifier)</span></summary>'
       . '<form method="post" class="cl-form"><input type="hidden" name="csrf" value="' . h(jeton()) . '"><input type="hidden" name="clics_depuis_ok" value="1">'
       . '<label>Ne prendre les clics qu\'à partir du<input class="champ" type="date" name="clics_depuis" value="' . h($depuis !== '' ? $depuis : CLICS_DEPUIS_DEFAUT) . '"></label>'
       . '<button type="submit" class="btn">Enregistrer</button><button type="submit" name="clics_tout" value="1" class="btn btn-sec">Tout l\'historique</button></form></details></div>';
    if ($clDeb > $date_fin) {
        echo '<div class="box"><p>La période choisie se termine avant le début de l\'analyse (' . dateFr($depuis) . '). Choisissez « Semaine », « Mois » ou « Année » en haut.</p></div>';
        echo '</main></div></div></body></html>'; exit;
    }

    if ($src['chemin'] === '') {
        $urlReg = !empty($reg['url']) ? $reg['url'] : CLICS_URL_DEFAUT;
        echo '<div class="box cl-box"><h2>Le site n\'a pas encore accès au fichier de clics</h2><p class="no">' . h($src['erreur']) . '</p>';
        if ($msgChemin) { echo '<div class="alert err">' . h($msgChemin) . '</div>'; }
        if (empty($reg['url'])) {
            echo '<p>autotempo.net et jlassure.com sont deux comptes séparés du même serveur : ce site ne voit que ses propres dossiers.</p>';
        }
        echo '<h3>Solution conseillée : lire le fichier par jlassure.com</h3><ol class="cl-etapes">'
           . '<li>Téléchargez <b>clics_export.php</b> avec le bouton ci-dessous. Il contient une clé secrète propre à ce site'
           . (!empty($reg['cle']) ? ' (la même à chaque téléchargement)' : '') . '.</li>'
           . '<li>Déposez-le sur <b>jlassure.com</b>, dans le <b>même dossier que ' . CLICS_FICHIER . '</b> (public_html), avec le gestionnaire de fichiers cPanel du compte jlassure.</li>'
           . '<li>Revenez sur cette page : les clics s\'afficheront.</li></ol>'
           . '<form method="post" class="cl-form"><input type="hidden" name="csrf" value="' . h(jeton()) . '">'
           . '<label>Adresse du fichier une fois déposé<input class="champ" type="url" name="clics_url" value="' . h($urlReg) . '" required></label>'
           . '<button type="submit" name="clics_export" value="1" class="btn">Télécharger clics_export.php</button></form>'
           . '<p class="cl-aide muted">Il ne fait que lire ' . CLICS_FICHIER . ' et ne répond qu\'à une demande portant la clé ; sans elle, il répond « interdit ».</p>';
        echo '<details class="cl-plus"><summary>Autre solution : le chemin du fichier sur ce serveur</summary>'
           . '<form method="post" class="cl-form"><input type="hidden" name="csrf" value="' . h(jeton()) . '">'
           . '<label>Chemin complet (gestionnaire de fichiers cPanel)<input class="champ" type="text" name="clics_chemin" required placeholder="/home/…/public_html/' . CLICS_FICHIER . '"></label>'
           . '<button type="submit" class="btn btn-sec">Enregistrer</button></form>'
           . '<p class="cl-aide muted">Ne fonctionne que si ce compte a le droit de lire le dossier de jlassure.com.</p></details>';
        echo '<details class="cl-plus"><summary>Emplacements essayés</summary><ul class="cl-essais">';
        foreach ($src['essais'] as $f => $etat) { echo '<li><code>' . h($f) . '</code> : ' . h($etat) . '</li>'; }
        echo '</ul></details></div>';
        echo '</main></div></div></body></html>'; exit;
    }

    $lu = clicsLire($src['chemin'], $clDeb, $date_fin);
    $clics = $lu['clics'];
    $sch = signatureSchema($pdo);
    $reliees = array(); $apNoms = array(); $decalage = 0; $partagees = array();
    if ($sch['ok'] && $clics) {
        $ips = array(); foreach ($clics as $c) { $ips[] = $c['ip']; }
        $sigs = clicsSignatures($pdo, $sch, array_values(array_unique($ips)), $clics[0]['t'] - CLICS_TOLERANCE - 3600, $clics[count($clics) - 1]['t'] + $fenH * 3600 + 3600);
        // Adresses partagées (au moins 4 contrats de 3 clients différents) : on ne sait pas qui a signé, elles sont écartées.
        $partagees = clicsIpPartagees($sigs);
        if ($partagees) { $sigs = array_values(array_filter($sigs, function ($s) use ($partagees) { return !isset($partagees[$s['ip']]); })); }
        $decalage = clicsDecalage($clics, $sigs, $ids);
        if ($decalage) { foreach ($clics as $i => $c) { $clics[$i]['t'] += $decalage; } }
        $reliees = clicsRapprocher($clics, $sigs, $fenH * 3600, $ids);
        // Seulement les contrats demandés dans la période analysée : partout les mêmes contrats (tableaux, chiffres clés, production).
        $reliees = array_values(array_filter($reliees, function ($s) use ($clDeb, $date_fin) { $d = substr($s['dd'], 0, 10); return $d >= $clDeb && $d <= $date_fin; }));
        $idApps = array(); foreach ($reliees as $s) { $idApps[$s['id_app']] = 1; }
        if ($idApps) {
            $in = implode(',', array_fill(0, count($idApps), '?'));
            $st = $pdo->prepare("SELECT id, nom, prenom, societe FROM jl_app WHERE id IN ($in)"); $st->execute(array_keys($idApps));
            foreach ($st->fetchAll() as $a) { $apNoms[(int) $a['id']] = ($a['societe'] !== '' && $a['societe'] !== null) ? $a['societe'] : trim($a['nom'] . ' ' . $a['prenom']); }
        }
    }
    $mesLiens = clicsMesLiens();
    $A = clicsAnalyse($clics, $reliees, $ids, $mesLiens);
    $nomApp = function ($id) use ($apNoms, $apMap) { return isset($apMap[$id]) ? $apMap[$id]['societe'] : (isset($apNoms[$id]) ? $apNoms[$id] : 'apporteur ' . $id); };
    $usedSet = array_flip($idsUsed);
    $vosContrats = array_values(array_filter($reliees, function ($s) use ($usedSet) { return isset($usedSet[$s['id_app']]); }));
    $aVous = array(); foreach ($A['apps'] as $k => $v) { if ($v['aVous']) { $aVous[$k] = 1; } }
    // Vos contrats de la période (demandés du … au …) et part venue d'un clic ; contrats gagnés face à un concurrent cliqué.
    $totVos = 0;
    if ($idsUsed) {
        $in = implode(',', array_fill(0, count($idsUsed), '?'));
        $st = $pdo->prepare("SELECT COUNT(*) FROM jl_garantie WHERE id_app IN ($in) AND num_contrat <> '' AND DATE(date_demande) BETWEEN ? AND ?");
        $p = $idsUsed; $p[] = $clDeb; $p[] = $date_fin; $st->execute($p); $totVos = (int) $st->fetchColumn();
    }
    $vosPeriode = 0; $faceConc = 0;
    foreach ($vosContrats as $s) {
        $d = substr($s['dd'], 0, 10);
        if ($d >= $clDeb && $d <= $date_fin) { $vosPeriode++; }
        if ($aVous) { foreach ($s['parcours'] as $i) { if (!isset($aVous[$clics[$i]['app']])) { $faceConc++; break; } } } // seulement si vos liens sont cochés
    }
    // Production de chaque société (période analysée) et part signée après un clic sur chaque lien.
    $socAff = array(); $idSoc = array();
    foreach ($societes as $so) { if ($soc_filtre === 'TOUTES' || $soc_filtre === $so) { $socAff[$so] = 0; } }
    foreach ($apMap as $id => $info) { if (isset($socAff[$info['societe']])) { $idSoc[(int) $id] = $info['societe']; } }
    $totSoc = $socAff; $viaSoc = $socAff; $prodTot = array();
    if ($idSoc) {
        $in = implode(',', array_fill(0, count($idSoc), '?'));
        $st = $pdo->prepare("SELECT id_app, COUNT(*) AS n FROM jl_garantie WHERE id_app IN ($in) AND num_contrat <> '' AND DATE(date_demande) BETWEEN ? AND ? GROUP BY id_app");
        $p = array_keys($idSoc); $p[] = $clDeb; $p[] = $date_fin; $st->execute($p);
        foreach ($st->fetchAll() as $r) { $totSoc[$idSoc[(int) $r['id_app']]] += (int) $r['n']; }
    }
    $sigTot = array(); // lien => contrats signés (tous apporteurs) après un clic sur ce lien
    foreach ($reliees as $s) { $vus = array(); foreach ($s['parcours'] as $i) { $vus[$clics[$i]['app']] = 1; } foreach ($vus as $l => $x) { $sigTot[$l] = (isset($sigTot[$l]) ? $sigTot[$l] : 0) + 1; } }
    foreach ($reliees as $s) {
        if (!isset($idSoc[$s['id_app']])) { continue; }
        $d = substr($s['dd'], 0, 10); if ($d < $clDeb || $d > $date_fin) { continue; }
        $so = $idSoc[$s['id_app']]; $viaSoc[$so]++;
        $vus = array(); foreach ($s['parcours'] as $i) { $vus[$clics[$i]['app']] = 1; }
        foreach ($vus as $l => $x) { $prodTot[$l] = (isset($prodTot[$l]) ? $prodTot[$l] : 0) + 1; }
    }
    $puce = function ($c) { return '<span class="cl-puce">' . h($c['app']) . ($c['pos'] !== '' ? ' <b>' . h($c['pos']) . '</b>' : '') . '<small>' . h($c['zone']) . '</small></span>'; };
    $nb = function ($v) { return number_format($v, 0, ',', ' '); };
    $avecPc = function ($n, $sur) use ($nb, $pc) { return $nb($n) . ' <span class="muted">(' . $pc($n, $sur) . ')</span>'; };

    if (!$clics) {
        echo '<div class="box"><p>Aucun clic sur cette période dans le fichier.</p></div>';
    } else {
        ?>
        <div class="stats cl-stats">
            <div class="stat"><b><?php echo $nb($A['clics']); ?></b><span>Clics vers les partenaires · <?php echo $nb($A['visiteurs']); ?> visiteurs (adresses IP)</span></div>
            <div class="stat"><b><?php echo $pc($A['comparateurs'], $A['visiteurs']); ?></b><span>des visiteurs comparent plusieurs apporteurs (<?php echo $nb($A['comparateurs']); ?>)</span></div>
            <div class="stat"><b><?php echo $sch['ok'] ? $pc($A['signes'], $A['visiteurs']) : '—'; ?></b><span>des visiteurs signent un contrat, tous apporteurs (<?php echo $sch['ok'] ? $nb($A['signes']) : 'signatures non reliées'; ?>)</span></div>
            <div class="stat hl"><b><?php echo $sch['ok'] ? $nb(count($vosContrats)) : '—'; ?></b><span>contrats <?php echo $soc_filtre === 'TOUTES' ? 'chez vous' : 'chez ' . h($soc_filtre); ?> après un clic<?php
                if ($sch['ok'] && $totVos) { echo ' · ' . $pc($vosPeriode, $totVos) . ' de vos ' . $nb($totVos) . ' contrats de la période'; }
                if ($sch['ok'] && $faceConc) { echo ' · ' . $nb($faceConc) . ' après avoir aussi cliqué un concurrent'; } ?></span></div>
            <div class="stat hl"><b><?php echo ($sch['ok'] && $A['visVous']) ? $pc($A['iciVous'], $A['visVous']) : '—'; ?></b><span><?php echo ($sch['ok'] && $A['visVous'])
                ? 'des visiteurs de vos liens signent chez vous (' . $nb($A['iciVous']) . ' sur ' . $nb($A['visVous']) . ')' : ($mesLiens ? 'des visiteurs de vos liens signent chez vous' : 'transformation de vos liens : cochez vos liens ci-dessous'); ?></span></div>
            <div class="stat"><b><?php echo $duree($A['delaiMedian']); ?></b><span>délai médian entre le dernier clic et la signature</span></div>
        </div>
        <?php if (!$sch['ok']): ?>
            <div class="box"><p class="no">Les clics ne peuvent pas encore être reliés aux contrats (<a href="?t=<?php echo h($sch['table']); ?>"><?php echo h($sch['table']); ?></a>) : <?php echo h(implode(' ; ', $sch['manque'])); ?>.</p>
            <p>Colonnes trouvées : <code><?php echo h($sch['colonnes'] ? implode(', ', array_keys($sch['colonnes'])) : 'aucune'); ?></code><?php
                if ($sch['lien'] !== '' && $sch['exemples']) { echo ' · exemples de ' . h($sch['lien']) . ' : <code>' . h(implode(', ', $sch['exemples'])) . '</code>'; } ?>. Envoyez-moi ces informations pour que je les relie.</p></div>
        <?php endif; ?>

        <?php // Vos liens : à cocher (le fichier ne dit pas quels liens sont les vôtres, et les données ne permettent pas de le deviner).
        $tousLiens = array_keys($A['apps']); foreach ($mesLiens as $l) { if (!in_array($l, $tousLiens, true)) { $tousLiens[] = $l; } }
        $formLiens = '<form method="post" class="cl-liens"><input type="hidden" name="csrf" value="' . h(jeton()) . '"><input type="hidden" name="clics_liens_ok" value="1"><div class="cl-coches">';
        foreach ($tousLiens as $l) { $formLiens .= '<label><input type="checkbox" name="clics_liens[]" value="' . h($l) . '"' . (in_array($l, $mesLiens, true) ? ' checked' : '') . '> ' . h($l) . '</label>'; }
        $formLiens .= '</div><button type="submit" class="btn">Enregistrer</button></form>';
        if (!$mesLiens): ?>
            <div class="box cl-box cl-attention"><h2>Quels liens sont à vous ?</h2>
            <p>Cochez les liens de vos sites (MCJ COURTAGE, MCJ AUTO). Les autres sont ceux des concurrents. Ce choix est gardé et sert à mesurer la transformation de vos liens, les clients récupérés et ceux perdus.</p>
            <?php echo $formLiens; ?></div>
        <?php else: ?>
            <details class="box cl-box cl-vos-liens"><summary>Vos liens : <b><?php echo h(implode(' · ', $mesLiens)); ?></b> <span class="muted">(modifier)</span></summary><?php echo $formLiens; ?></details>
        <?php endif; ?>

        <?php // Vos liens d'abord, puis les liens qui vous ont apporté le plus de contrats, puis par clics.
        $liensTri = $A['apps'];
        uksort($liensTri, function ($x, $y) use ($liensTri, $prodTot) {
            if ($liensTri[$x]['aVous'] !== $liensTri[$y]['aVous']) { return $liensTri[$y]['aVous'] - $liensTri[$x]['aVous']; }
            $px = isset($prodTot[$x]) ? $prodTot[$x] : 0; $py = isset($prodTot[$y]) ? $prodTot[$y] : 0;
            return $px !== $py ? $py - $px : $liensTri[$y]['clics'] - $liensTri[$x]['clics'];
        }); ?>
        <div class="box cl-box"><h2>Par lien cliqué</h2>
        <p class="muted cl-aide">Tout est compté en contrats demandés du <?php echo dateFr($clDeb); ?> au <?php echo dateFr($date_fin); ?> et signés dans les <?php echo $fenetres[$fenH]; ?> après un clic sur le lien.
            « Contrats signés » : chez n'importe quel apporteur JLASSURE ; « dont chez vous » : chez <?php echo $soc_filtre === 'TOUTES' ? 'vos sociétés' : h($soc_filtre); ?> ;
            « Part de la prod » : ces contrats sur toute votre production de la période<?php echo $sch['ok'] && $totVos ? ' (' . $nb($totVos) . ' contrats)' : ''; ?>.</p>
        <div style="overflow:auto"><table data-m="cartes" data-titre="1" data-fort="6">
            <thead><tr><th>Lien cliqué</th><th>Position</th><th class="num">Clics</th><th class="num">Contrats signés</th><th class="num">dont chez vous</th><th class="num">Part de la prod</th></tr></thead><tbody>
            <?php foreach ($liensTri as $k => $v): $np = isset($prodTot[$k]) ? $prodTot[$k] : 0; $ns = isset($sigTot[$k]) ? $sigTot[$k] : 0; ?>
                <tr><td><b><?php echo h($k); ?></b><?php echo $v['aVous'] ? ' <span class="badge b-P">à vous</span>' : ''; ?></td>
                    <td><?php echo $v['positions'] ? h(implode(', ', $v['positions'])) : '—'; ?></td>
                    <td class="num"><?php echo $nb($v['clics']); ?></td>
                    <td class="num"><?php echo $sch['ok'] ? $nb($ns) : '—'; ?></td>
                    <td class="num"><?php echo $sch['ok'] ? '<b>' . $nb($np) . '</b>' : '—'; ?></td>
                    <td class="num"><?php echo !$sch['ok'] ? '—' : ($totVos ? ($np ? '<b>' . $pc($np, $totVos) . '</b>' : '<span class="muted">0 %</span>') : '<span class="muted">—</span>'); ?></td></tr>
            <?php endforeach; ?>
        </tbody></table></div>
        <?php if ($sch['ok'] && $totVos): ?>
        <p class="muted cl-aide">Un contrat précédé de clics sur plusieurs liens compte pour chacun : les parts ne s'additionnent pas.
            Au total, <b><?php echo $pc($vosPeriode, $totVos); ?></b> de votre production (<?php echo $nb($vosPeriode); ?> contrats sur <?php echo $nb($totVos); ?>) est passée par un clic sur la page partenaires.</p>
        <?php endif; ?>
        </div>

        <?php // Production de chaque société sur la période et part venue d'un clic (seulement les sociétés qui ont produit).
        $socProd = array(); foreach ($totSoc as $so => $n) { if ($n > 0 || $viaSoc[$so] > 0) { $socProd[$so] = $n; } } arsort($socProd);
        if ($sch['ok'] && $socProd): ?>
        <div class="box cl-box"><h2>Production par société</h2>
        <table data-m="serree"><thead><tr><th>Société</th><th class="num">Contrats de la période</th><th class="num">Après un clic</th><th class="num">Part</th></tr></thead><tbody>
            <?php foreach ($socProd as $so => $n): ?>
                <tr><td><?php echo h($so); ?></td><td class="num"><?php echo $nb($n); ?></td><td class="num"><?php echo $nb($viaSoc[$so]); ?></td><td class="num"><b><?php echo $n ? $pc($viaSoc[$so], $n) : '—'; ?></b></td></tr>
            <?php endforeach; ?>
        </tbody><?php if (count($socProd) > 1): ?><tfoot><tr><td><b>Total</b></td><td class="num"><b><?php echo $nb(array_sum($socProd)); ?></b></td><td class="num"><b><?php echo $nb(array_sum($viaSoc)); ?></b></td><td class="num"><b><?php echo $pc(array_sum($viaSoc), array_sum($socProd)); ?></b></td></tr></tfoot><?php endif; ?></table>
        <p class="muted cl-aide">Contrats demandés du <?php echo dateFr($clDeb); ?> au <?php echo dateFr($date_fin); ?>. « Après un clic » : signés depuis une adresse IP qui avait cliqué sur la page partenaires de jlassure.com dans les <?php echo $fenetres[$fenH]; ?> avant.</p>
        </div>
        <?php endif; ?>

        <?php if ($sch['ok']): ?>
        <div class="box cl-box"><h2>Vos contrats signés après un clic <span class="muted">(<?php echo count($vosContrats); ?>)</span></h2>
        <?php if (!$vosContrats): ?><p class="muted">Aucun contrat <?php echo $soc_filtre === 'TOUTES' ? 'de vos sociétés' : 'de ' . h($soc_filtre); ?> signé depuis une adresse IP qui a cliqué sur la période.</p>
        <?php else: ?>
        <div style="overflow:auto"><table data-m="cartes" data-titre="3" data-fort="6" data-large="5">
            <thead><tr><th>Signé le</th><th>Contrat</th><th>Client</th><th>Société</th><th>Clics avant la signature</th><th class="num">Délai</th></tr></thead><tbody>
            <?php foreach (array_reverse($vosContrats) as $s): ?>
                <tr><td><?php echo $hm($s['t']); ?></td><td><?php echo h($s['nc']); ?></td><td><?php echo h($s['client']); ?><br><small class="muted"><?php echo h($s['ip']); ?></small></td>
                    <td><?php echo h($nomApp($s['id_app'])); ?></td>
                    <td class="cl-parcours"><?php foreach ($s['parcours'] as $i) { echo $puce($clics[$i]); } ?></td>
                    <td class="num"><?php echo $duree($s['delai']); ?></td></tr>
            <?php endforeach; ?>
        </tbody></table></div>
        <?php endif; ?>
        </div>

        <?php
        // Visiteurs qui ont cliqué sur un de vos liens mais signé chez un autre apporteur.
        $perdus = array();
        if ($aVous) {
            foreach ($reliees as $s) {
                if ($s['nous']) { continue; }
                foreach ($s['parcours'] as $i) { if (isset($aVous[$clics[$i]['app']])) { $perdus[] = $s; break; } }
            }
        }
        if ($aVous): ?>
        <div class="box cl-box"><h2>Ont cliqué chez vous mais signé ailleurs <span class="muted">(<?php echo count($perdus); ?>)</span></h2>
        <?php if (!$perdus): ?><p class="muted">Aucun sur la période.</p><?php else: ?>
        <div style="overflow:auto"><table data-m="cartes" data-titre="2" data-fort="5" data-large="4">
            <thead><tr><th>Signé le</th><th>Signé chez</th><th>Contrat</th><th>Clics avant la signature</th><th class="num">Délai</th></tr></thead><tbody>
            <?php foreach (array_reverse($perdus) as $s): ?>
                <tr><td><?php echo $hm($s['t']); ?></td><td><b><?php echo h($nomApp($s['id_app'])); ?></b></td><td><?php echo h($s['nc']); ?></td>
                    <td class="cl-parcours"><?php foreach ($s['parcours'] as $i) { echo $puce($clics[$i]); } ?></td><td class="num"><?php echo $duree($s['delai']); ?></td></tr>
            <?php endforeach; ?>
        </tbody></table></div>
        <?php endif; ?></div>
        <?php endif; ?>
        <?php endif; /* sch ok */ ?>

        <div class="cl-grille">
        <?php foreach (array('zones' => array('Par zone de la page', 'Zone'), 'positions' => array('Par position dans le classement', 'Position'), 'appareils' => array('Par appareil', 'Appareil')) as $cle => $tt):
            $g = $A[$cle];
            if ($cle === 'positions') { uksort($g, function ($a, $b) { return ($a === '—') - ($b === '—') ?: (int) $a - (int) $b; }); } ?>
            <div class="box cl-box"><h2><?php echo $tt[0]; ?></h2>
            <table data-m="serree"><thead><tr><th><?php echo $tt[1]; ?></th><th class="num">Visiteurs</th><th class="num">Ont signé</th><th class="num">dont chez vous</th></tr></thead><tbody>
            <?php foreach ($g as $k => $v): ?>
                <tr><td><?php echo h($k === '—' ? ($cle === 'zones' ? 'sans zone' : 'hors classement') : $k); ?><br><small class="muted"><?php echo $nb($v['clics']); ?> clic<?php echo $v['clics'] > 1 ? 's' : ''; ?></small></td>
                    <td class="num"><?php echo $nb($v['visiteurs']); ?></td>
                    <td class="num"><?php echo $sch['ok'] ? $avecPc($v['signes'], $v['visiteurs']) : '—'; ?></td>
                    <td class="num"><?php echo $sch['ok'] ? $nb($v['nous']) : '—'; ?></td></tr>
            <?php endforeach; ?>
            </tbody></table></div>
        <?php endforeach; ?>
            <?php if ($sch['ok']): ?>
            <div class="box cl-box"><h2>Délai avant la signature</h2>
            <table data-m="serree"><thead><tr><th>Après le dernier clic</th><th class="num">Contrats</th><th class="num">dont chez vous</th></tr></thead><tbody>
            <?php foreach ($A['delaisT'] as $l => $v): if ($l === 'plus de 24 h' && $fenH <= 24) { continue; } ?>
                <tr><td><?php echo h($l); ?></td><td class="num"><?php echo $avecPc($v['tous'], $A['contrats']); ?></td><td class="num"><?php echo $nb($v['nous']); ?></td></tr>
            <?php endforeach; ?>
            </tbody></table>
            <p class="cl-aide muted">Si beaucoup de contrats tombent juste avant la limite, élargissez la fenêtre en haut de page.</p></div>
            <?php endif; ?>
            <div class="box cl-box"><h2>D'où viennent les clics</h2>
            <table data-m="serree"><thead><tr><th>Page de jlassure.com</th><th class="num">Clics</th></tr></thead><tbody>
            <?php foreach (array_slice($A['prov'], 0, 10, true) as $p => $n): ?><tr><td><?php echo h($p); ?></td><td class="num"><?php echo $avecPc($n, $A['clics']); ?></td></tr><?php endforeach; ?>
            </tbody></table></div>
            <div class="box cl-box"><h2>Heures des clics</h2>
            <?php $mx = max($A['heures']) ?: 1; echo '<div class="cl-heures">';
            foreach ($A['heures'] as $hh => $n) { echo '<div title="' . $hh . 'h : ' . $n . ' clic' . ($n > 1 ? 's' : '') . '"><i style="height:' . round($n / $mx * 100) . '%"></i><span>' . ($hh % 3 === 0 ? $hh . 'h' : '') . '</span></div>'; }
            echo '</div>'; ?>
            </div>
        </div>

        <?php if (count($A['jours']) > 1): $mxJ = 1; foreach ($A['jours'] as $j) { $mxJ = max($mxJ, $j['clics']); } ?>
        <div class="box cl-box"><h2><?php echo $A['parMois'] ? 'Mois par mois' : 'Jour par jour'; ?></h2>
        <div style="overflow:auto"><table data-m="serree" class="cl-jours">
            <thead><tr><th><?php echo $A['parMois'] ? 'Mois' : 'Jour'; ?></th><th>Clics</th><th class="num">Visiteurs</th><th class="num">Contrats après un clic</th><th class="num">dont chez vous</th></tr></thead><tbody>
            <?php foreach (array_reverse($A['jours'], true) as $k => $j): ?>
                <tr><td><?php echo $A['parMois'] ? h(substr($k, 5, 2) . '/' . substr($k, 0, 4)) : h(dateFr($k)); ?></td>
                    <td><span class="cl-barre"><i style="width:<?php echo round($j['clics'] / $mxJ * 100); ?>%"></i></span> <?php echo $nb($j['clics']); ?></td>
                    <td class="num"><?php echo $nb($j['visiteurs']); ?></td><td class="num"><?php echo $sch['ok'] ? $nb($j['contrats']) : '—'; ?></td><td class="num"><?php echo $sch['ok'] ? '<b>' . $nb($j['nous']) . '</b>' : '—'; ?></td></tr>
            <?php endforeach; ?>
        </tbody></table></div></div>
        <?php endif; ?>

        <?php
        // Parcours des visiteurs qui ont comparé plusieurs apporteurs (les 40 plus récents) et leur issue.
        $issue = array(); foreach ($reliees as $s) { $issue[$s['ip']][] = $s; }
        $comp = array(); foreach ($A['vis'] as $ip => $v) { if (count($v['apps']) > 1) { $comp[$ip] = $v; } }
        // Ceux qui ont signé d'abord (chez qui, après quels clics), puis les plus récents.
        $ipsComp = array_keys($comp);
        usort($ipsComp, function ($x, $y) use ($comp, $issue, $clics) {
            $sx = isset($issue[$x]) ? 1 : 0; $sy = isset($issue[$y]) ? 1 : 0;
            if ($sx !== $sy) { return $sy - $sx; }
            return $clics[end($comp[$y]['clics'])]['t'] - $clics[end($comp[$x]['clics'])]['t'];
        });
        $tri = array(); foreach ($ipsComp as $ip) { $tri[$ip] = $comp[$ip]; } $comp = $tri;
        $nbCompSig = 0; foreach ($comp as $ip => $v) { if (isset($issue[$ip])) { $nbCompSig++; } }
        if ($comp): ?>
        <div class="box cl-box"><h2>Visiteurs qui comparent <span class="muted">(<?php echo count($comp); ?><?php echo $sch['ok'] ? ', dont ' . $nbCompSig . ' ont signé' : ''; ?>)</span></h2>
        <p class="muted cl-aide">Les 30 premiers : ceux qui ont signé d'abord, puis les plus récents.</p>
        <div style="overflow:auto"><table data-m="cartes" data-titre="1" data-large="2,3">
            <thead><tr><th>Clics</th><th>Parcours</th><th>Issue</th></tr></thead><tbody>
            <?php foreach (array_slice($comp, 0, 30, true) as $ip => $v): $c0 = $clics[$v['clics'][0]]; $c1 = $clics[end($v['clics'])]; ?>
                <tr><td><?php echo $hm($c0['t']) . ($c1['t'] - $c0['t'] >= 60 ? ' → ' . date('H:i', $c1['t']) : ''); ?><br><small class="muted"><?php echo h($ip); ?></small></td>
                    <td class="cl-parcours"><?php foreach ($v['clics'] as $i) { echo $puce($clics[$i]); } ?></td>
                    <td><?php if (!$sch['ok']) { echo '—'; } elseif (isset($issue[$ip])) { $t = array(); foreach ($issue[$ip] as $s) { $t[] = 'signé chez <b>' . h($nomApp($s['id_app'])) . '</b>'; } echo implode('<br>', $t); } else { echo '<span class="muted">pas de contrat retrouvé</span>'; } ?></td></tr>
            <?php endforeach; ?>
        </tbody></table></div></div>
        <?php endif;
    }
    echo '<p class="tools">' . (strpos($src['origine'], 'http') === 0 ? 'Clics lus par <code>' . h($src['origine']) . '</code>' : 'Fichier <code>' . h($src['origine']) . '</code>') . ' · ' . number_format($lu['total'], 0, ',', ' ') . ' lignes'
       . ($lu['dernier'] !== '' ? ', dernier clic le ' . h(dateFr(substr($lu['dernier'], 0, 10)) . ' à ' . substr($lu['dernier'], 11, 5)) : '')
       . ($lu['ignorees'] ? ' · ' . $lu['ignorees'] . ' ligne(s) illisible(s) ignorée(s)' : '')
       . ($lu['robots'] ? ' · ' . $lu['robots'] . ' clic(s) de robots écarté(s)' : '')
       . ($partagees ? ' · ' . count($partagees) . ' adresse(s) IP partagée(s) (' . array_sum($partagees) . ' contrats de clients différents) écartée(s) du rapprochement' : '')
       . ($sch['ok'] ? ' · signatures : <a href="?t=' . h($sch['table']) . '">' . h($sch['table']) . '</a>.' . h($sch['ip']) . ' (IP), .' . h($sch['date']) . ' (date' . ($sch['dateType'] === 'unix' ? ' en secondes' : '') . '), .' . h($sch['lien'])
           . ' → jl_garantie.' . h($sch['cible']) . ' (' . $sch['retrouvees'] . ' des ' . $sch['echantillon'] . ' dernières signatures retrouvées)' : '')
       . ($decalage ? ' · heures du fichier décalées de ' . ($decalage > 0 ? '+' : '−') . '1 h par rapport aux signatures (fuseau horaire) : corrigé automatiquement' : '')
       . ' · une adresse IP peut être partagée (box, entreprise, réseau mobile) : un rapprochement est probable, pas certain.</p>';
    echo '</main></div></div></body></html>';
    exit;
}

// =================================================================
//  TABLEAU DE BORD (accueil) et BORDEREAU : la liste des contrats
//  (une ligne par règlement, rétro calculée comme le bordereau — calculs.php)
// =================================================================
$modeListe = ($vue === 'bordereau') ? 'bordereau' : 'tableau';
$lignes = contratsLignes($pdo, $idsUsed, $apMap, $date_deb, $date_fin);

if ($EXPORT === 'csv') {
    $sel = contratsFiltrer($lignes, isset($_GET['etat']) ? (string) $_GET['etat'] : '', isset($_GET['q']) ? (string) $_GET['q'] : '',
                           isset($_GET['tri']) ? (string) $_GET['tri'] : ($modeListe === 'bordereau' ? 'dr_desc' : 'dd_desc'));
    $csv = array(array('Etat', 'ID Gar', 'ID Reg', 'Regle le', 'Demande', 'N contrat', 'Duree', 'Client', 'Societe', 'Immatriculation',
                       'Banque', 'PV client', 'Retro RC DR', 'Retro Honoraires', 'Total retro', 'Info'));
    foreach ($sel as $l) {
        $csv[] = array($l['etat'], $l['gid'], $l['rid'], dateFr($l['dr']), dateFr($l['dd']), $l['nc'], $l['duree'], $l['client'], $l['soc'], $l['immat'],
                       $l['banque'], $l['pvc'], $l['rcdr'], $l['hono'], $l['rcdr'] + $l['hono'], $l['info']);
    }
    csvOut(($modeListe === 'bordereau' ? 'bordereau_' : 'contrats_') . $date_deb . '_' . $date_fin . '.csv', $csv);
}

$totListe = array('lignes' => count($lignes), 'banque' => 0.0, 'rcdr' => 0.0, 'hono' => 0.0);
foreach ($lignes as $l) { $totListe['banque'] += $l['banque']; $totListe['rcdr'] += $l['rcdr']; $totListe['hono'] += $l['hono']; }
$totListe['retro'] = $totListe['rcdr'] + $totListe['hono'];
$libSoc = $soc_filtre === 'TOUTES' ? 'toutes sociétés' : $soc_filtre;

// ── Tableau de bord : chiffres réels (contrats, rétro, règlements) d'aujourd'hui, de la semaine, du mois et de l'année ──
if ($modeListe === 'tableau') {
    $now = time();
    // Contrats validés (statut V) demandés depuis le début de chaque période jusqu'à maintenant, chacun compté une fois
    // (même comptage que l'onglet Activité). Pas de prévision : seulement la réalité.
    $debuts = array('jour' => date('Y-m-d', $now),
                    'semaine' => date('Y-m-d', mktime(0, 0, 0, (int) date('n', $now), (int) date('j', $now) - ((int) date('N', $now) - 1), (int) date('Y', $now))),
                    'mois' => date('Y-m-01', $now), 'annee' => date('Y-01-01', $now));
    $reelP = array('jour' => 0, 'semaine' => 0, 'mois' => 0, 'annee' => 0);
    if ($idsUsed) {
        $in = implode(',', array_fill(0, count($idsUsed), '?'));
        $st = $pdo->prepare("SELECT g.date_demande AS d FROM jl_garantie g WHERE g.id_app IN ($in) AND g.num_contrat <> '' AND g.status = 'V' AND g.date_demande >= ?");
        $p = $idsUsed; $p[] = min($debuts) . ' 00:00:00'; $st->execute($p);
        foreach ($st->fetchAll() as $r) {
            $t = strtotime($r['d']); if (!$t || $t > $now) { continue; }
            $j = date('Y-m-d', $t);
            foreach ($debuts as $k => $d0) { if ($j >= $d0) { $reelP[$k]++; } }
        }
    }

    // Rétro et règlements de chaque carte : exactement ceux du Bordereau sur la même période (mêmes lignes, mêmes bornes,
    // même calcul) ; le lien de la carte ouvre ce Bordereau. Le nombre de contrats de la carte, lui, compte chaque contrat
    // validé une seule fois (comme l'onglet Activité et la prévision).
    $cles = array('jour', 'semaine', 'mois', 'annee');
    $retroP = array(); $reglP = array();
    foreach ($cles as $k) { $retroP[$k] = 0.0; $reglP[$k] = 0; }
    if ($idsUsed) {
        $deb0 = $periodes['jour'][1]; $fin0 = $periodes['jour'][2];
        foreach ($cles as $k) { $deb0 = min($deb0, $periodes[$k][1]); $fin0 = max($fin0, $periodes[$k][2]); }
        $in = implode(',', array_fill(0, count($idsUsed), '?'));
        $st = $pdo->prepare("SELECT g.id_app, DATE(g.date_demande) AS d, g.prix_assitance, g.prix_pj, g.id_lb2,
                                    r.note3, r.pa, r.marge AS r_marge, r.honoraire AS r_hono, r.etat, v.categorie AS categorie
                             FROM jl_garantie g JOIN jl_reglement r ON r.id_garantie = g.id LEFT JOIN jl_vehicule v ON v.id = g.id_vehi
                             WHERE g.id_app IN ($in) AND g.num_contrat <> '' AND DATE(g.date_demande) BETWEEN ? AND ?");
        $p = $idsUsed; $p[] = $deb0; $p[] = $fin0; $st->execute($p);
        foreach ($st->fetchAll() as $r) {
            $v = retroLigne($r, isset($apMap[(int) $r['id_app']]) ? $apMap[(int) $r['id_app']]['mb'] : 0);
            foreach ($cles as $k) { if ($r['d'] >= $periodes[$k][1] && $r['d'] <= $periodes[$k][2]) { $retroP[$k] += $v; $reglP[$k]++; } }
        }
    }
    $jSem = array(1 => 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi', 'dimanche');
    $mNom = array(1 => 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre');
    $n0 = function ($v) { return number_format(round($v), 0, ',', "\xc2\xa0"); }; // espace insécable : pas de coupure dans un nombre
    $cartes = array(
        'jour'    => array('Aujourd\'hui', $jSem[(int) date('N', $now)] . ' ' . (int) date('j', $now) . ' ' . $mNom[(int) date('n', $now)]),
        'semaine' => array('Cette semaine', 'depuis lundi'),
        'mois'    => array('Ce mois-ci', $mNom[(int) date('n', $now)]),
        'annee'   => array('Cette année', 'depuis le 1er janvier'),
    );
    ?>
    <div class="tb-cartes">
    <?php foreach ($cartes as $k => $c): $nbC = $reelP[$k]; ?>
        <div class="tb-carte<?php echo $k === 'jour' ? ' une' : ''; ?>">
            <div class="tb-lib"><?php echo h($c[0]); ?> <span><?php echo h($c[1]); ?></span></div>
            <div class="tb-val"><?php echo $n0($nbC); ?> <small>contrat<?php echo $nbC > 1 ? 's' : ''; ?></small></div>
            <div class="tb-retro"><span>Rétro</span><b><?php echo euros($retroP[$k]); ?></b></div>
            <a class="tb-lien" href="?vue=bordereau&amp;per=<?php echo $k; ?>" title="Ouvrir le Bordereau sur la même période"><?php echo $n0($reglP[$k]); ?> règlement<?php echo $reglP[$k] > 1 ? 's' : ''; ?> au Bordereau <span aria-hidden="true">→</span></a>
        </div>
    <?php endforeach; ?>
    </div>
    <?php
} else {
    ?>
    <div class="stats" style="margin-top:0">
        <div class="stat"><b class="lc-somme" data-somme="lignes"><?php echo number_format($totListe['lignes'], 0, ',', ' '); ?></b><span>Lignes (règlements)</span></div>
        <div class="stat"><b class="lc-somme" data-somme="banque"><?php echo euros($totListe['banque']); ?></b><span>Total réglé (banque)</span></div>
        <div class="stat"><b class="lc-somme" data-somme="rcdr"><?php echo euros($totListe['rcdr']); ?></b><span>Rétro RC DR (commissions)</span></div>
        <div class="stat"><b class="lc-somme" data-somme="hono"><?php echo euros($totListe['hono']); ?></b><span>Rétro honoraires</span></div>
        <div class="stat hl"><b class="lc-somme" data-somme="retro"><?php echo euros($totListe['retro']); ?></b><span>Total à rétrocéder à <?php echo h($LABEL); ?></span></div>
    </div>
    <?php
}
$donnees = array();
foreach ($lignes as $l) { $l['note'] = noteFmt($l['note']); $donnees[] = $l; }
$exportBase = '?' . http_build_query(array('vue' => $vue, 'export' => 'csv'));
?>
<section class="lc" aria-label="Liste des contrats">
    <div class="lc-tete">
        <div><h2>Contrats</h2><p>Demandés du <?php echo dateFr($date_deb); ?> au <?php echo dateFr($date_fin); ?> · <?php echo h($libSoc); ?></p></div>
        <div class="lc-outils">
            <label class="lc-recherche"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-4-4"/></svg>
                <input id="lcQ" class="champ" type="search" placeholder="Client, plaque, n° de contrat…" aria-label="Rechercher un contrat" autocomplete="off"></label>
            <select id="lcTri" class="champ" aria-label="Trier">
                <option value="dd_desc">Plus récents</option><option value="dd_asc">Plus anciens</option><option value="dr_desc">Date de règlement</option>
                <option value="retro_desc">Rétro la plus haute</option><option value="client">Client (A → Z)</option><option value="soc">Société</option>
            </select>
            <a id="lcExport" class="btn btn-sec" href="<?php echo h($exportBase); ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 4v11M7 10l5 5 5-5M5 20h14"/></svg>CSV</a>
        </div>
    </div>
    <div class="lc-puces" id="lcPuces" role="group" aria-label="État du règlement"></div>
    <div style="overflow-x:auto">
        <table class="lc-table">
            <thead><tr><th>Date</th><th>Client</th><th>Contrat</th><th>Société</th><th>État</th><th class="num">Réglé</th><th class="num">Rétro</th><th></th></tr></thead>
            <tbody id="lcCorps">
            <?php // Sans JavaScript : la liste complète, rendue côté serveur.
            foreach (array_slice($lignes, 0, 200) as $l): ?>
                <tr><td><?php echo dateFr($l['dd']); ?></td><td><b><?php echo h($l['client']); ?></b></td><td><?php echo h($l['nc']); ?></td><td><?php echo h($l['soc']); ?></td>
                    <td><span class="badge b-<?php echo h($l['etat']); ?>"><?php echo h(isset($etatLabels[$l['etat']]) ? $etatLabels[$l['etat']] : $l['etat']); ?></span></td>
                    <td class="num"><?php echo euros($l['banque']); ?></td><td class="num"><?php echo euros($l['rcdr'] + $l['hono']); ?></td><td></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="lc-plus" id="lcPlus"></div>
    <div class="lc-pied" id="lcPied"></div>
</section>
<div class="fiche-voile" id="ficheVoile"></div>
<aside class="fiche" id="fiche" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="ficheTitre">
    <div class="fiche-tete"><div><h2 id="ficheTitre"></h2><p id="ficheSous"></p></div><button type="button" class="fiche-fermer" id="ficheFermer" aria-label="Fermer la fiche">×</button></div>
    <div class="fiche-corps" id="ficheCorps"></div>
</aside>
<p class="tools">Une ligne par règlement · rétro calculée comme le bordereau (commission RC DR + honoraires) · <a href="?t=jl_garantie">jl_garantie</a> · <a href="?t=jl_reglement">jl_reglement</a></p>
<script>window.CONTRATS = <?php echo json_encode(array('lignes' => $donnees, 'tri' => $modeListe === 'bordereau' ? 'dr_desc' : 'dd_desc', 'export' => $exportBase),
                                                 JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
<script src="contrats.js?v=<?php echo (int) @filemtime(dirname(__FILE__) . '/contrats.js'); ?>"></script>
</main></div></div>
</body></html>

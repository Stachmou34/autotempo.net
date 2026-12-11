<?php
/**
 * Clics des pages partenaires de jlassure.com (fichier partenaires_clics.log) rapprochés des signatures des contrats
 * (jl_signatures : IP du signataire). Compatible PHP 5.6 / 7.2. Utilisé par index.php (onglet « Clics partenaires »).
 *
 * Ligne du fichier : « 2026-12-11 14:04:20 | IP: 90.29.118.14 | Apporteur: TEMPO ASSURANCE | Position: 1 | Zone: voitures
 *                     | URL: … | Provenance: … | Page: … | UA: … »
 */
if (isset($_SERVER['SCRIPT_FILENAME']) && basename($_SERVER['SCRIPT_FILENAME']) === 'clics.php') { http_response_code(403); exit; }

define('CLICS_FICHIER', 'partenaires_clics.log');
define('CLICS_TOLERANCE', 300); // une signature jusqu'à 5 min AVANT le clic est acceptée (horloges des deux sites)

/** Fichier de réglage (hors public_html) : chemin du fichier de clics, ou adresse et clé de clics_export.php sur jlassure.com. */
function clicsReglage() { return dirname(dirname(__FILE__)) . '/mcj_api_data/clics.ini'; }
function clicsReglages() { $f = clicsReglage(); $c = is_file($f) ? @parse_ini_file($f) : false; return is_array($c) ? $c : array(); }
function clicsEcrireReglages($c) {
    $f = clicsReglage(); if (!is_dir(dirname($f))) { @mkdir(dirname($f), 0700, true); }
    $txt = ''; foreach ($c as $k => $v) { if ($v !== '' && $v !== null) { $txt .= $k . ' = "' . str_replace(array('"', "\n", "\r"), '', $v) . '"' . "\n"; } }
    if (@file_put_contents($f, $txt) === false) { return false; }
    @chmod($f, 0600); return true;
}
define('CLICS_URL_DEFAUT', 'https://www.jlassure.com/clics_export.php');

/** Pourquoi un chemin n'est pas lisible : absent, droits, ou hors des dossiers permis à ce compte (open_basedir). */
function clicsDiagChemin($f) {
    $ob = (string) ini_get('open_basedir');
    if ($ob !== '') {
        $permis = false;
        foreach (explode(PATH_SEPARATOR, $ob) as $d) { $d = rtrim($d, '/'); if ($d !== '' && strpos($f, $d . '/') === 0) { $permis = true; } }
        if (!$permis) { return 'hors des dossiers que ce site a le droit de lire (' . $ob . ')'; }
    }
    if (!@is_file($f)) { return @is_dir(dirname($f)) ? 'absent' : 'introuvable ou invisible depuis ce compte'; }
    if (!@is_readable($f)) { return 'illisible (droits du fichier)'; }
    return 'ok';
}

/**
 * Récupère le fichier de clics des jours $deb à $fin.
 * 1) sur le disque : chemin réglé, public_html du site, public_html des comptes du serveur ;
 * 2) sinon par jlassure.com : clics_export.php (déposé à côté du fichier) avec la clé réglée ; la réponse est gardée 5 min.
 * Renvoie array('chemin' (fichier local à lire), 'origine' (texte affiché), 'erreur', 'essais' => array(lieu => état)).
 */
function clicsSource($deb, $fin) {
    $essais = array(); $reg = clicsReglages();
    $essayer = function ($f) use (&$essais) {
        if (isset($essais[$f])) { return false; }
        $essais[$f] = clicsDiagChemin($f);
        return $essais[$f] === 'ok';
    };
    $proches = array();
    if (!empty($reg['chemin'])) { $proches[] = $reg['chemin']; }
    $proches[] = dirname(__FILE__) . '/' . CLICS_FICHIER;
    $proches[] = dirname(dirname(__FILE__)) . '/' . CLICS_FICHIER;
    foreach ($proches as $f) { if ($essayer($f)) { return array('chemin' => $f, 'origine' => $f, 'erreur' => '', 'essais' => $essais); } }
    if (!empty($reg['url']) && !empty($reg['cle'])) {
        $t = clicsTelecharger($reg['url'], $reg['cle'], $deb, $fin);
        $essais[$reg['url']] = $t['erreur'] === '' ? 'ok' : $t['erreur'];
        if ($t['erreur'] === '') { return array('chemin' => $t['fichier'], 'origine' => $reg['url'], 'erreur' => '', 'essais' => $essais); }
        return array('chemin' => '', 'origine' => '', 'erreur' => 'jlassure.com ne renvoie pas les clics : ' . $t['erreur'], 'essais' => $essais);
    }
    foreach (array('/home/*/public_html/', '/home/*/public_html/*/', '/home/*/*/') as $motif) {
        $g = @glob($motif . CLICS_FICHIER);
        if ($g) { foreach ($g as $f) { if ($essayer($f)) { return array('chemin' => $f, 'origine' => $f, 'erreur' => '', 'essais' => $essais); } } }
    }
    return array('chemin' => '', 'origine' => '', 'essais' => $essais,
                 'erreur' => in_array('illisible (droits du fichier)', $essais, true) ? 'Le fichier existe mais le site ne peut pas le lire.'
                                                                                     : 'Fichier ' . CLICS_FICHIER . ' introuvable depuis ce compte.');
}

/**
 * Demande à clics_export.php (jlassure.com) les lignes des jours $deb à $fin ; la clé part dans l'en-tête X-Cle.
 * Réponse gardée 5 min dans mcj_api_data/clics_cache (hors public_html). Renvoie array('fichier', 'erreur').
 */
function clicsTelecharger($url, $cle, $deb, $fin) {
    $dir = dirname(dirname(__FILE__)) . '/mcj_api_data/clics_cache';
    if (!is_dir($dir)) { @mkdir($dir, 0700, true); }
    $fichier = $dir . '/' . md5($url . '|' . $deb . '|' . $fin) . '.log';
    if (is_file($fichier) && filemtime($fichier) > time() - 300) { return array('fichier' => $fichier, 'erreur' => ''); }
    foreach ((array) @glob($dir . '/*.log') as $vieux) { if (is_file($vieux) && filemtime($vieux) < time() - 86400) { @unlink($vieux); } }
    if (!function_exists('curl_init')) { return array('fichier' => '', 'erreur' => 'curl absent du PHP de ce site'); }
    $u = parse_url($url);
    if (!$u || empty($u['host']) || !in_array(isset($u['scheme']) ? $u['scheme'] : '', array('http', 'https'), true)) { return array('fichier' => '', 'erreur' => 'adresse invalide'); }
    $tmp = $fichier . '.part'; $h = @fopen($tmp, 'w');
    if (!$h) { return array('fichier' => '', 'erreur' => 'impossible d\'écrire dans ' . $dir); }
    $opts = array(CURLOPT_FILE => $h, CURLOPT_HTTPHEADER => array('X-Cle: ' . $cle), CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 10,
                  CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4, CURLOPT_FOLLOWLOCATION => false);
    $port = isset($u['port']) ? (int) $u['port'] : ($u['scheme'] === 'https' ? 443 : 80);
    $ip = (filter_var($u['host'], FILTER_VALIDATE_IP) || !function_exists('qontoResoudre')) ? '' : qontoResoudre($u['host']);
    if ($ip !== '') { $opts[CURLOPT_RESOLVE] = array($u['host'] . ':' . $port . ':' . $ip); }
    $sep = strpos($url, '?') === false ? '?' : '&';
    $ch = curl_init($url . $sep . 'deb=' . rawurlencode($deb) . '&fin=' . rawurlencode($fin));
    curl_setopt_array($ch, $opts);
    $ok = curl_exec($ch); $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch);
    $vers = defined('CURLINFO_REDIRECT_URL') ? (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL) : '';
    curl_close($ch); fclose($h);
    if ($ok === false) { @unlink($tmp); return array('fichier' => '', 'erreur' => 'connexion impossible (' . $err . ')'); }
    if ($code !== 200) {
        $corps = substr((string) @file_get_contents($tmp), 0, 200); @unlink($tmp);
        if ($code === 403) { return array('fichier' => '', 'erreur' => 'clé refusée : le clics_export.php déposé ne correspond pas à la clé de ce site (téléchargez-le à nouveau)'); }
        if ($code === 404 && strpos($corps, 'partenaires_clics.log') !== false) { return array('fichier' => '', 'erreur' => 'clics_export.php répond, mais ne trouve pas ' . CLICS_FICHIER . ' à côté de lui'); }
        if ($code === 404) { return array('fichier' => '', 'erreur' => 'clics_export.php introuvable à cette adresse (HTTP 404)'); }
        if ($code >= 300 && $code < 400) { // pas de redirection suivie : la clé ne doit partir que vers l'adresse réglée
            return array('fichier' => '', 'erreur' => 'l\'adresse redirige' . ($vers !== '' ? ' vers ' . strtok($vers, '?') : '') . ' : indiquez cette adresse-là et téléchargez à nouveau le fichier');
        }
        return array('fichier' => '', 'erreur' => 'réponse HTTP ' . $code);
    }
    @rename($tmp, $fichier);
    return array('fichier' => $fichier, 'erreur' => '');
}

/** Script à déposer sur jlassure.com, à côté de partenaires_clics.log : renvoie les lignes demandées, seulement avec la clé. */
function clicsScriptExport($cle) {
    return "<?php\n"
        . "// Export des clics partenaires (partenaires_clics.log) pour l'onglet « Clics partenaires » d'autotempo.net.\n"
        . "// Lecture seule. Répond uniquement à une requête portant la clé ci-dessous dans l'en-tête X-Cle. A déposer à côté du fichier .log.\n"
        . "define('CLE', '" . preg_replace('/[^a-f0-9]/', '', $cle) . "');\n"
        . "header('X-Robots-Tag: noindex, nofollow'); header('Cache-Control: no-store');\n"
        . "\$cle = isset(\$_SERVER['HTTP_X_CLE']) ? (string) \$_SERVER['HTTP_X_CLE'] : '';\n"
        . "\$ok = strlen(CLE) >= 32 && strlen(\$cle) === strlen(CLE);\n"
        . "if (\$ok) { \$d = 0; for (\$i = 0; \$i < strlen(CLE); \$i++) { \$d |= ord(CLE[\$i]) ^ ord(\$cle[\$i]); } \$ok = (\$d === 0); }\n"
        . "if (!\$ok) { header('HTTP/1.1 403 Forbidden'); exit; }\n"
        . "\$f = dirname(__FILE__) . '/" . CLICS_FICHIER . "';\n"
        . "if (!is_readable(\$f)) { header('HTTP/1.1 404 Not Found'); echo '" . CLICS_FICHIER . " introuvable'; exit; }\n"
        . "\$jour = function (\$k, \$def) { return (isset(\$_GET[\$k]) && preg_match('/^\\\\d{4}-\\\\d{2}-\\\\d{2}\$/', \$_GET[\$k])) ? \$_GET[\$k] : \$def; };\n"
        . "\$deb = \$jour('deb', '0000-00-00'); \$fin = \$jour('fin', '9999-12-31');\n"
        . "header('Content-Type: text/plain; charset=utf-8');\n"
        . "\$h = fopen(\$f, 'r'); \$total = 0; \$dernier = '';\n"
        . "while ((\$l = fgets(\$h)) !== false) {\n"
        . "    if (trim(\$l) === '') { continue; }\n"
        . "    \$total++; \$j = substr(\$l, 0, 10);\n"
        . "    if (preg_match('/^\\\\d{4}-\\\\d{2}-\\\\d{2}\$/', \$j)) { \$dernier = substr(\$l, 0, 19); if (\$j >= \$deb && \$j <= \$fin) { echo \$l; } }\n"
        . "}\n"
        . "fclose(\$h);\n"
        . "echo '# total=' . \$total . ' dernier=' . \$dernier . \"\\n\";\n";
}

/** Découpe une ligne du fichier ; null si elle n'a pas le format attendu. */
function clicsLigne($ligne) {
    $p = explode(' | ', rtrim($ligne, "\r\n"));
    if (count($p) < 3 || !preg_match('/^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2}:\d{2})$/', trim($p[0]), $m)) { return null; }
    $t = strtotime($m[1] . ' ' . $m[2]);
    if (!$t) { return null; }
    $c = array('t' => $t, 'jour' => $m[1], 'ip' => '', 'app' => '', 'pos' => '', 'zone' => '', 'url' => '', 'prov' => '', 'page' => '', 'ua' => '');
    $cles = array('IP' => 'ip', 'Apporteur' => 'app', 'Position' => 'pos', 'Zone' => 'zone', 'URL' => 'url', 'Provenance' => 'prov', 'Page' => 'page', 'UA' => 'ua');
    for ($i = 1; $i < count($p); $i++) {
        $kv = explode(': ', $p[$i], 2);
        if (count($kv) === 2 && isset($cles[trim($kv[0])])) { $c[$cles[trim($kv[0])]] = trim($kv[1]); }
        elseif ($i === count($p) - 1 && $c['ua'] !== '') { $c['ua'] .= ' | ' . $p[$i]; } // « | » dans l'agent utilisateur
    }
    if ($c['ip'] === '' || $c['app'] === '') { return null; }
    $c['ip'] = strtolower($c['ip']);
    $c['pos'] = ($c['pos'] === '' || $c['pos'] === '-') ? '' : $c['pos'];
    $c['mobile'] = preg_match('/Mobile|iPhone|iPad|Android/i', $c['ua']) ? 1 : 0;
    return $c;
}

/** Clics du fichier dont le jour est entre $deb et $fin (AAAA-MM-JJ), dans l'ordre du fichier, et nombre de lignes ignorées. */
function clicsLire($chemin, $deb, $fin) {
    $out = array(); $ignorees = 0; $total = 0; $dernier = ''; $meta = null;
    $h = @fopen($chemin, 'r');
    if (!$h) { return array('clics' => array(), 'ignorees' => 0, 'total' => 0, 'dernier' => ''); }
    while (($l = fgets($h)) !== false) {
        if (trim($l) === '') { continue; }
        if (preg_match('/^# total=(\d+) dernier=(.*)$/', trim($l), $m)) { $meta = array((int) $m[1], trim($m[2])); continue; }
        $total++;
        $j = substr($l, 0, 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $j)) { $ignorees++; continue; }
        $dernier = substr($l, 0, 19);
        if ($j < $deb || $j > $fin) { continue; }
        $c = clicsLigne($l);
        if ($c === null) { $ignorees++; continue; }
        $out[] = $c;
    }
    fclose($h);
    if ($meta) { $total = $meta[0]; $dernier = $meta[1]; } // fichier venu de jlassure.com : chiffres du fichier complet
    usort($out, function ($a, $b) { return $a['t'] - $b['t']; });
    return array('clics' => $out, 'ignorees' => $ignorees, 'total' => $total, 'dernier' => $dernier);
}

/** Colonnes d'une table : array(nom => type) (MySQL ; SQLite pour les tests). Tableau vide si la table n'existe pas. */
function colonnesTable($pdo, $table) {
    $cols = array(); $safe = str_replace('`', '', $table);
    try {
        foreach ($pdo->query('SHOW COLUMNS FROM `' . $safe . '`') as $c) { $cols[$c['Field']] = strtolower($c['Type']); }
    } catch (Exception $e) {
        try { foreach ($pdo->query('PRAGMA table_info(' . $safe . ')') as $c) { $cols[$c['name']] = strtolower($c['type']); } } catch (Exception $e2) { }
    }
    return $cols;
}

/**
 * Reconnaît la table des signatures (jl_signatures) et ses colonnes utiles : IP du signataire, date de signature, lien vers la garantie.
 * Renvoie array('ok', 'ip', 'date', 'dateType' (date|unix), 'lien', 'cible' (colonne de jl_garantie), 'colonnes', 'manque').
 */
function signatureSchema($pdo) {
    // Nom de la table : jl_signatures (base JLASSURE), jl_signature, sinon une table dont le nom contient « signature ».
    $table = ''; $cols = array();
    foreach (array('jl_signatures', 'jl_signature') as $t) { $cols = colonnesTable($pdo, $t); if ($cols) { $table = $t; break; } }
    if (!$cols) {
        $noms = array();
        try { foreach ($pdo->query('SHOW TABLES') as $x) { $v = array_values($x); $noms[] = $v[0]; } }
        catch (Exception $e) { try { foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'") as $x) { $noms[] = $x['name']; } } catch (Exception $e2) { } }
        foreach ($noms as $t) { if (stripos($t, 'signature') !== false) { $cols = colonnesTable($pdo, $t); if ($cols) { $table = $t; break; } } }
    }
    $r = array('table' => $table !== '' ? $table : 'jl_signatures', 'ok' => false, 'ip' => '', 'date' => '', 'dateType' => 'date', 'lien' => '', 'cible' => '', 'colonnes' => $cols, 'manque' => array(),
               'retrouvees' => 0, 'echantillon' => 0, 'exemples' => array());
    if (!$cols) { $r['manque'][] = 'aucune table des signatures (jl_signatures) dans la base'; return $r; }
    $noms = array(); foreach ($cols as $n => $t) { $noms[strtolower($n)] = $n; }
    foreach (array('ip', 'adresse_ip', 'ip_client', 'ip_signature', 'ip_signataire', 'ip_address', 'ipaddress', 'adresseip', 'remote_addr') as $n) {
        if (isset($noms[$n])) { $r['ip'] = $noms[$n]; break; }
    }
    if ($r['ip'] === '') { foreach ($noms as $l => $n) { if (preg_match('/(^|_)ip($|_)/', $l)) { $r['ip'] = $n; break; } } }
    foreach (array('date_signature', 'date_sign', 'datesignature', 'date_signe', 'signe_le', 'date', 'date_creation', 'date_crea', 'created_at', 'created', 'horodatage', 'date_heure') as $n) {
        if (isset($noms[$n])) { $r['date'] = $noms[$n]; break; }
    }
    if ($r['date'] === '') { foreach ($cols as $n => $t) { if (preg_match('/date|time/', $t)) { $r['date'] = $n; break; } } }
    if ($r['date'] !== '' && preg_match('/int/', $cols[$r['date']])) { $r['dateType'] = 'unix'; }
    // Lien vers la garantie : colonne de la table des signatures, puis colonne de jl_garantie qui lui correspond, trouvée sur les données.
    foreach (array('id_garantie', 'id_gar', 'garantie_id', 'idgarantie', 'id_contrat', 'num_contrat', 'num_garantie', 'demande', 'id_demande',
                   'num_demande', 'ref_demande', 'reference', 'ref') as $n) {
        if (isset($noms[$n])) { $r['lien'] = $noms[$n]; break; }
    }
    if ($r['ip'] === '') { $r['manque'][] = 'aucune colonne d\'adresse IP'; }
    if ($r['date'] === '') { $r['manque'][] = 'aucune colonne de date de signature'; }
    if ($r['lien'] === '') { $r['manque'][] = 'aucune colonne qui renvoie à la garantie (id_garantie, num_contrat, demande…)'; }
    else {
        $c = signatureCible($pdo, $r['table'], $r['lien']);
        $r['cible'] = $c['cible']; $r['retrouvees'] = $c['retrouvees']; $r['echantillon'] = $c['echantillon']; $r['exemples'] = $c['exemples'];
        if ($r['cible'] === '') { $r['manque'][] = 'les valeurs de ' . $r['table'] . '.' . $r['lien'] . ' ne correspondent à aucune colonne de jl_garantie'; }
    }
    $r['ok'] = !$r['manque'];
    return $r;
}

/**
 * Colonne de jl_garantie à laquelle correspond la colonne $lien de la table des signatures : on prend les 200 dernières signatures et on
 * garde la colonne (num_garantie, num_contrat, id, ou une colonne au nom proche) qui en retrouve le plus. Résultat gardé en session.
 */
function signatureCible($pdo, $table, $lien) {
    $cle = 'clics_cible_' . $table . '.' . $lien;
    if (isset($_SESSION[$cle]) && is_array($_SESSION[$cle]) && $_SESSION[$cle]['cible'] !== '') { return $_SESSION[$cle]; }
    $q = function ($c) { return '`' . str_replace('`', '', $c) . '`'; };
    $res = array('cible' => '', 'retrouvees' => 0, 'echantillon' => 0, 'exemples' => array());
    $vals = array();
    try {
        $st = $pdo->query('SELECT ' . $q($lien) . ' AS v FROM ' . $q($table) . ' ORDER BY id DESC LIMIT 200');
        foreach ($st->fetchAll() as $x) { $v = trim((string) $x['v']); if ($v !== '') { $vals[$v] = 1; } }
    } catch (Exception $e) { return $res; }
    $vals = array_keys($vals); $res['echantillon'] = count($vals); $res['exemples'] = array_slice($vals, 0, 3);
    if (!$vals) { return $res; }
    $colsG = colonnesTable($pdo, 'jl_garantie');
    $cands = array('num_garantie', 'num_contrat', 'id');
    foreach ($colsG as $n => $t) {
        if (!in_array($n, $cands, true) && preg_match('/demande|ref|num|code|cle|token|uid/i', $n) && !preg_match('/text|blob/', $t)) { $cands[] = $n; }
    }
    $in = implode(',', array_fill(0, count($vals), '?'));
    foreach ($cands as $col) {
        if (!isset($colsG[$col])) { continue; }
        try {
            $st = $pdo->prepare('SELECT COUNT(DISTINCT ' . $q($col) . ') AS n FROM jl_garantie WHERE ' . $q($col) . ' IN (' . $in . ')');
            $st->execute($vals); $n = (int) $st->fetchColumn();
        } catch (Exception $e) { $n = 0; }
        if ($n > $res['retrouvees']) { $res['cible'] = $col; $res['retrouvees'] = $n; }
    }
    $_SESSION[$cle] = $res;
    return $res;
}

/**
 * Contrats signés depuis les IP $ips entre $tDeb et $tFin (horodatages) : une entrée par garantie (première signature).
 * Deux requêtes simples (signatures de la période, puis leurs garanties) plutôt qu'une jointure sur des colonnes non indexées.
 * Chaque entrée : ip, t (signature), gid, id_app, nc, client, dd (date de demande).
 */
function clicsSignatures($pdo, $sch, $ips, $tDeb, $tFin) {
    if (!$sch['ok'] || !$ips) { return array(); }
    $q = function ($c) { return '`' . str_replace('`', '', $c) . '`'; };
    $bornes = $sch['dateType'] === 'unix' ? array($tDeb, $tFin) : array(date('Y-m-d H:i:s', $tDeb), date('Y-m-d H:i:s', $tFin));
    $st = $pdo->prepare('SELECT ' . $q($sch['ip']) . ' AS sip, ' . $q($sch['date']) . ' AS sdate, ' . $q($sch['lien']) . ' AS slien
                         FROM ' . $q($sch['table']) . ' WHERE ' . $q($sch['date']) . ' BETWEEN ? AND ?');
    $st->execute($bornes);
    $voulues = array_flip($ips); $sigs = array(); // valeur du lien => première signature (ip, t)
    while ($r = $st->fetch()) {
        $ip = strtolower(trim((string) $r['sip']));
        if (!isset($voulues[$ip])) { continue; }
        $t = (is_numeric($r['sdate']) && $r['sdate'] > 100000000) ? (int) $r['sdate'] : strtotime((string) $r['sdate']);
        $k = trim((string) $r['slien']);
        if (!$t || $t < $tDeb || $t > $tFin || $k === '') { continue; }
        if (!isset($sigs[$k]) || $sigs[$k]['t'] > $t) { $sigs[$k] = array('ip' => $ip, 't' => $t); }
    }
    $parGid = array();
    foreach (array_chunk(array_keys($sigs), 500) as $lot) {
        $in = implode(',', array_fill(0, count($lot), '?'));
        $st = $pdo->prepare('SELECT g.id AS gid, g.id_app, g.num_contrat, g.date_demande, g.' . $q($sch['cible']) . ' AS cle, cl.nom AS cnom, cl.prenom AS cprenom
                             FROM jl_garantie g LEFT JOIN jl_client cl ON cl.id = g.id_cli
                             WHERE g.' . $q($sch['cible']) . ' IN (' . $in . ') AND g.num_contrat <> \'\'');
        $st->execute($lot);
        foreach ($st->fetchAll() as $r) {
            $k = trim((string) $r['cle']);
            if (!isset($sigs[$k])) { continue; }
            $s = $sigs[$k]; $gid = (int) $r['gid'];
            if (isset($parGid[$gid]) && $parGid[$gid]['t'] <= $s['t']) { continue; }
            $parGid[$gid] = array('ip' => $s['ip'], 't' => $s['t'], 'gid' => $gid, 'id_app' => (int) $r['id_app'], 'nc' => (string) $r['num_contrat'],
                                  'client' => trim($r['cnom'] . ' ' . $r['cprenom']), 'dd' => (string) $r['date_demande']);
        }
    }
    $out = array_values($parGid);
    usort($out, function ($a, $b) { return $a['t'] - $b['t']; });
    return $out;
}

/**
 * Rapproche clics et signatures par IP : une signature est reliée aux clics de la même IP faits dans les $fenetre secondes
 * qui la précèdent (tolérance CLICS_TOLERANCE après). Le dernier de ces clics porte la signature (« dernier clic »).
 * $nous : ids jl_app de vos apporteurs. Renvoie les signatures reliées (avec leur parcours) et les agrégats.
 */
function clicsRapprocher($clics, $signatures, $fenetre, $nous) {
    $parIp = array();
    foreach ($clics as $i => $c) { $parIp[$c['ip']][] = $i; }
    $nousSet = array_flip($nous);
    $reliees = array();
    foreach ($signatures as $s) {
        if (!isset($parIp[$s['ip']])) { continue; }
        $parcours = array();
        foreach ($parIp[$s['ip']] as $i) {
            $c = $clics[$i];
            if ($c['t'] <= $s['t'] + CLICS_TOLERANCE && $c['t'] >= $s['t'] - $fenetre) { $parcours[] = $i; }
        }
        if (!$parcours) { continue; }
        $dernier = $clics[$parcours[count($parcours) - 1]];
        $s['parcours'] = $parcours;
        $s['dernier'] = $dernier['app'];
        $s['delai'] = max(0, $s['t'] - $dernier['t']);
        $s['nous'] = isset($nousSet[$s['id_app']]) ? 1 : 0;
        $reliees[] = $s;
    }
    return $reliees;
}

/**
 * Contrôle du fuseau horaire : si le fichier de clics n'est pas écrit à la même heure que le site (une heure d'écart), on le voit
 * aux rapprochements faits dans l'heure. Renvoie le décalage à ajouter aux clics (-3600, 0 ou 3600 s) : celui qui relie nettement
 * le plus de signatures (au moins 50 % et 5 de plus que sans décalage), sinon 0.
 */
function clicsDecalage($clics, $sigs, $nous) {
    $n0 = count(clicsRapprocher($clics, $sigs, 3600, $nous)); $meilleur = 0; $nMax = $n0;
    foreach (array(-3600, 3600) as $d) {
        $c2 = $clics; foreach ($c2 as $i => $c) { $c2[$i]['t'] += $d; }
        $n = count(clicsRapprocher($c2, $sigs, 3600, $nous));
        if ($n >= max(1.5 * $n0, $n0 + 5) && $n > $nMax) { $meilleur = $d; $nMax = $n; }
    }
    return $meilleur;
}

/** Médiane d'une liste de nombres (null si vide). */
function clicsMediane($v) {
    if (!$v) { return null; }
    sort($v); $n = count($v);
    return $n % 2 ? $v[($n - 1) / 2] : ($v[$n / 2 - 1] + $v[$n / 2]) / 2;
}

/**
 * Agrégats de l'onglet : par apporteur cliqué, zone, position, provenance, appareil, heure ; visiteurs ; parcours.
 * $reliees : sortie de clicsRapprocher. $apNoms : id_app => nom affiché.
 */
function clicsAnalyse($clics, $reliees, $nous) {
    $nousSet = array_flip($nous);
    $vis = array(); // ip => array(clics (indices), apps)
    foreach ($clics as $i => $c) { $vis[$c['ip']]['clics'][] = $i; $vis[$c['ip']]['apps'][$c['app']] = 1; }
    $signeIp = array(); $signeNousIp = array();
    foreach ($reliees as $s) { $signeIp[$s['ip']] = 1; if ($s['nous']) { $signeNousIp[$s['ip']] = 1; } }

    $groupe = function ($cle) use ($clics, $vis, $signeIp) {
        $g = array();
        foreach ($clics as $i => $c) {
            $k = $c[$cle] === '' ? '—' : $c[$cle];
            if (!isset($g[$k])) { $g[$k] = array('clics' => 0, 'ips' => array(), 'pos' => array()); }
            $g[$k]['clics']++; $g[$k]['ips'][$c['ip']] = 1;
            if ($c['pos'] !== '') { $g[$k]['pos'][$c['pos']] = 1; }
        }
        foreach ($g as $k => $v) {
            $sig = 0; $comp = 0;
            foreach ($v['ips'] as $ip => $x) { if (isset($signeIp[$ip])) { $sig++; } if (count($vis[$ip]['apps']) > 1) { $comp++; } }
            $g[$k]['visiteurs'] = count($v['ips']); $g[$k]['signes'] = $sig; $g[$k]['compar'] = $comp;
            $p = array_keys($v['pos']); sort($p, SORT_NUMERIC); $g[$k]['positions'] = $p;
            unset($g[$k]['ips'], $g[$k]['pos']);
        }
        uasort($g, function ($a, $b) { return $b['clics'] !== $a['clics'] ? $b['clics'] - $a['clics'] : $b['visiteurs'] - $a['visiteurs']; });
        return $g;
    };
    $apps = $groupe('app');
    // Dernier clic avant chaque signature : chez qui le visiteur a signé.
    foreach ($apps as $k => $v) { $apps[$k]['dernier'] = 0; $apps[$k]['dernierNous'] = 0; $apps[$k]['chez'] = array(); }
    foreach ($reliees as $s) {
        $k = $s['dernier'];
        if (!isset($apps[$k])) { continue; }
        $apps[$k]['dernier']++; if ($s['nous']) { $apps[$k]['dernierNous']++; }
        $apps[$k]['chez'][$s['id_app']] = (isset($apps[$k]['chez'][$s['id_app']]) ? $apps[$k]['chez'][$s['id_app']] : 0) + 1;
    }
    foreach ($apps as $k => $v) {
        arsort($apps[$k]['chez']);
        // Apporteur « à vous » : au moins 3 contrats signés après un dernier clic sur lui, dont 60 % chez vos apporteurs.
        $apps[$k]['aVous'] = ($v['dernier'] >= 3 && $v['dernierNous'] >= 0.6 * $v['dernier']) ? 1 : 0;
    }
    $heures = array_fill(0, 24, 0); $mobile = 0;
    foreach ($clics as $c) { $heures[(int) date('G', $c['t'])]++; $mobile += $c['mobile']; }
    $prov = array();
    foreach ($clics as $c) {
        $p = preg_replace('#^https?://(www\.)?jlassure\.com#i', '', $c['prov']); $p = $p === '' ? '/' : $p;
        $prov[$p] = (isset($prov[$p]) ? $prov[$p] : 0) + 1;
    }
    arsort($prov);
    $comparateurs = 0; foreach ($vis as $v) { if (count($v['apps']) > 1) { $comparateurs++; } }
    $delais = array(); foreach ($reliees as $s) { $delais[] = $s['delai']; }
    return array(
        'clics' => count($clics), 'visiteurs' => count($vis), 'comparateurs' => $comparateurs, 'mobile' => $mobile,
        'signes' => count($signeIp), 'contrats' => count($reliees), 'contratsNous' => count(array_filter($reliees, function ($s) { return $s['nous']; })),
        'visNous' => count($signeNousIp), 'delaiMedian' => clicsMediane($delais),
        'apps' => $apps, 'zones' => $groupe('zone'), 'positions' => $groupe('pos'), 'prov' => $prov, 'heures' => $heures, 'vis' => $vis,
    );
}

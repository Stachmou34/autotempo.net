<?php
/**
 * Alerte « plus aucune vente » : lancée par cron_devis.php (toutes les 10 minutes), rien à programmer en plus.
 *
 * Pour chaque site, on prend le temps écoulé depuis l'arrivée du dernier contrat et on compte combien de contrats
 * ce site fait d'habitude sur le même créneau (mêmes jours, mêmes heures, 8 dernières semaines).
 * Si on en attendait au moins AV_SEUIL et qu'aucun n'est arrivé : un e-mail, puis un second quand les ventes reprennent.
 * Un petit site qui n'atteint jamais ce seuil en 7 jours n'est pas surveillé.
 */
if (php_sapi_name() !== 'cli') { http_response_code(403); exit("CLI only\n"); }

define('AV_SEMAINES', 8);  // semaines de comparaison
define('AV_SEUIL', 8);     // contrats attendus, sans en voir un seul, avant d'alerter
define('AV_PANNE', 3);     // passages de suite sans base de données avant d'alerter (3 x 10 minutes)

/** Décale un horodatage de $j jours, heure conservée (changements d'heure compris). */
function avDecale($t, $j) { return mktime((int) date('G', $t), (int) date('i', $t), (int) date('s', $t), (int) date('n', $t), (int) date('j', $t) + $j, (int) date('Y', $t)); }

/** Jour férié en France ? */
function avFerie($t) {
    if (in_array(date('d/m', $t), array('01/01', '01/05', '08/05', '14/07', '15/08', '01/11', '11/11', '25/12'), true)) { return true; }
    $a = (int) date('Y', $t); // dimanche de Pâques (calendrier grégorien)
    $g = $a % 19; $c = (int) ($a / 100); $h = ($c - (int) ($c / 4) - (int) ((8 * $c + 13) / 25) + 19 * $g + 15) % 30;
    $i = $h - (int) ($h / 28) * (1 - (int) (29 / ($h + 1)) * (int) ((21 - $g) / 11));
    $l = $i - ($a + (int) ($a / 4) + $i + 2 - $c + (int) ($c / 4)) % 7;
    $mois = 3 + (int) (($l + 40) / 44); $paques = mktime(12, 0, 0, $mois, $l + 28 - 31 * (int) ($mois / 4), $a);
    foreach (array(1, 39, 50) as $j) { if (date('Y-m-d', avDecale($paques, $j)) === date('Y-m-d', $t)) { return true; } }
    return false;
}

/**
 * Nombre de contrats attendus entre $debut et $fin (7 jours au plus), d'après les horodatages $ventes des semaines précédentes.
 * Ramené au rythme de la dernière semaine s'il est plus faible ; un jour férié compte pour moitié.
 */
function avAttendu($ventes, $debut, $fin) {
    $n = 0.0; $bornes = array(); $feries = array();
    for ($k = 1; $k <= AV_SEMAINES; $k++) { $bornes[$k] = array(avDecale($debut, -7 * $k), avDecale($fin, -7 * $k)); }
    $s1 = avDecale($debut, -7); $s0 = avDecale($debut, -7 * AV_SEMAINES); $derniere = 0; $toutes = 0;
    foreach ($ventes as $t) {
        if ($t >= $s0 && $t <= $debut) { $toutes++; if ($t > $s1) { $derniere++; } }
        foreach ($bornes as $k => $b) {
            if ($t > $b[0] && $t <= $b[1]) {
                $jour = avDecale($t, 7 * $k); $cle = date('Y-m-d', $jour);
                if (!isset($feries[$cle])) { $feries[$cle] = avFerie($jour); }
                $n += $feries[$cle] ? 0.5 : 1; break;
            }
        }
    }
    if (!$toutes) { return 0.0; }
    return $n / AV_SEMAINES * min(1, $derniere / ($toutes / AV_SEMAINES));
}

/** Durée lisible : « 3 h 20 », « 2 jours ». */
function avDuree($s) { $m = (int) round($s / 60); return $m >= 2880 ? floor($m / 1440) . ' jours' : ($m >= 60 ? floor($m / 60) . ' h ' . sprintf('%02d', $m % 60) : $m . ' min'); }
function avDate($t) { return date('d/m', $t) . ' à ' . date('H\hi', $t); }

function avFichier() { return __DIR__ . '/logs/alerte_ventes.json'; }
function avLire() { $e = is_file(avFichier()) ? json_decode(file_get_contents(avFichier()), true) : null; return is_array($e) ? $e : array(); }
function avEcrire($e) {
    if (!is_dir(__DIR__ . '/logs')) { @mkdir(__DIR__ . '/logs', 0755); }
    $tmp = avFichier() . '.tmp'; $json = json_encode($e);
    return $json !== false && @file_put_contents($tmp, $json) === strlen($json) && @rename($tmp, avFichier());
}

/**
 * Met l'état à jour et renvoie les messages à envoyer.
 * $etat : par site 'vus' (contrats déjà vus), 'derniere' (arrivée du dernier contrat), 'alerte' (alerte en cours).
 * $contrats : par site, id de contrat => horodatage de la demande.
 */
function avExaminer(&$etat, $contrats, $now) {
    $messages = array(); $recent = avDecale($now, -7);
    foreach ($contrats as $site => $liste) {
        $vus = array(); foreach ($liste as $id => $t) { if ($t > $recent) { $vus[] = $id; } }
        if (!isset($etat[$site])) { $etat[$site] = array('derniere' => min($now, max($liste)), 'alerte' => 0); }
        elseif (array_diff($vus, $etat[$site]['vus'])) { // un contrat est arrivé depuis le dernier passage
            if ($etat[$site]['alerte']) { $messages[] = array('type' => 'reprise', 'site' => $site, 'depuis' => $etat[$site]['derniere']); }
            $etat[$site]['derniere'] = $now; $etat[$site]['alerte'] = 0;
        }
        $etat[$site]['vus'] = $vus; $d = $etat[$site]['derniere'];
        if ($etat[$site]['alerte'] || $d <= $recent) { continue; } // déjà signalé, ou site arrêté depuis plus d'une semaine
        $attendu = avAttendu($liste, $d, $now);
        if ($attendu >= AV_SEUIL) {
            $etat[$site]['alerte'] = $now;
            $messages[] = array('type' => 'arret', 'site' => $site, 'depuis' => $d, 'attendu' => $attendu);
        }
    }
    return $messages;
}

/** Contrôle des ventes de tous les sites. Un e-mail confirme la mise en route au premier passage et à chaque changement d'adresse. */
function surveillerVentes($pdo, $ids, $apInfo, $to, $from) {
    $now = time(); $in = implode(',', array_fill(0, count($ids), '?')); $contrats = array(); $apSite = array();
    foreach ($ids as $id) { $apSite[$id] = trim($apInfo[$id]['societe']); }
    $st = $pdo->prepare("SELECT id, id_app, date_demande FROM jl_garantie WHERE id_app IN ($in) AND num_contrat <> '' AND date_demande >= ?");
    $st->execute(array_merge($ids, array(date('Y-m-d', avDecale($now, -7 * (AV_SEMAINES + 1))))));
    foreach ($st->fetchAll() as $r) {
        $t = strtotime($r['date_demande']);
        if ($t) { $contrats[$apSite[(int) $r['id_app']]][(int) $r['id']] = $t; }
    }
    $etat = avLire(); $confirmer = !isset($etat['adresse']) || $etat['adresse'] !== md5($to); unset($etat['panne']);
    $etat['adresse'] = md5($to); if (!isset($etat['sites'])) { $etat['sites'] = array(); }
    $avant = $etat; $messages = avExaminer($etat['sites'], $contrats, $now);
    // L'état est enregistré avant l'envoi : sans lui, le même e-mail repartirait toutes les 10 minutes.
    if (!avEcrire($etat)) { logCron('alerte_ventes', 'ECHEC : impossible d\'ecrire ' . avFichier() . ' (aucune alerte envoyee)'); return; }
    $ok = true;
    if ($confirmer) { $ok = envoyerMail($to, $from, 'Surveillance des ventes activée', gabaritMail('Surveillance des ventes activée', avMiseEnRoute($contrats, $now))); }
    foreach ($messages as $m) {
        $site = $m['site'];
        if ($m['type'] === 'reprise') {
            $sujet = 'Les ventes ont repris : ' . $site;
            $corps = '<p>Un contrat vient d\'arriver sur <b>' . hh($site) . '</b>, après ' . avDuree($now - $m['depuis']) . ' sans vente.</p>';
        } else {
            $app = array_keys($apSite, $site, true);
            $st = $pdo->prepare('SELECT COUNT(*) AS n FROM jl_garantie WHERE id_app IN (' . implode(',', array_fill(0, count($app), '?')) . ') AND date_demande > ?');
            $st->execute(array_merge($app, array(date('Y-m-d H:i:s', $m['depuis'])))); $l = $st->fetch(); $dem = (int) $l['n'];
            $sujet = 'ALERTE : plus aucune vente sur ' . $site . ' depuis ' . avDuree($now - $m['depuis']);
            $corps = '<p>Aucun contrat n\'est arrivé sur <b>' . hh($site) . '</b> depuis le <b>' . avDate($m['depuis']) . '</b>, soit ' . avDuree($now - $m['depuis']) . '.</p>'
                . '<p>D\'habitude, sur ce même créneau, il en arrive environ <b>' . round($m['attendu']) . '</b>.</p>'
                . ($dem ? '<p><b>' . $dem . ' demande(s) de devis</b> sont pourtant arrivées depuis : le site répond. Vérifie d\'abord le <b>paiement</b>.</p>'
                        : '<p><b>Aucune demande de devis</b> n\'est arrivée non plus : vérifie d\'abord que le <b>site s\'ouvre</b>.</p>')
                . '<p>Tu recevras un autre e-mail quand les ventes reprendront.</p>';
        }
        $envoye = envoyerMail($to, $from, $sujet, gabaritMail($m['type'] === 'reprise' ? 'Les ventes ont repris' : 'Plus aucune vente', $corps));
        if (!$envoye) { $etat['sites'][$site] = isset($avant['sites'][$site]) ? $avant['sites'][$site] : array('derniere' => $m['depuis'], 'alerte' => 0, 'vus' => array_keys($contrats[$site])); avEcrire($etat); }
        logCron('alerte_ventes', ($envoye ? 'Email envoye' : 'ECHEC envoi mail, nouvel essai dans 10 minutes') . ' : ' . $sujet);
    }
    if ($confirmer) {
        if (!$ok) { unset($etat['adresse']); avEcrire($etat); }
        logCron('alerte_ventes', $ok ? 'Surveillance activee' : 'ECHEC envoi du mail de mise en route, nouvel essai dans 10 minutes');
    }
}

/** Contenu de l'e-mail de mise en route : les sites surveillés et le délai d'alerte en journée. */
function avMiseEnRoute($contrats, $now) {
    $lignes = array(); $petits = array(); $debut = mktime(10, 0, 0, (int) date('n', $now), (int) date('j', $now) - 1, (int) date('Y', $now));
    foreach ($contrats as $site => $liste) {
        $n = 0; $s0 = avDecale($now, -7 * AV_SEMAINES); foreach ($liste as $t) { if ($t > $s0) { $n++; } }
        for ($h = 1; $h < 168 && avAttendu($liste, $debut, $debut + 3600 * $h) < AV_SEUIL; $h++) { }
        if ($h >= 168) { $petits[] = hh($site); continue; }
        $lignes[sprintf('%06d', $n) . $site] = '<li><b>' . hh($site) . '</b> : ' . number_format($n / 7 / AV_SEMAINES, 1, ',', ' ') . ' contrats par jour, alerte après environ ' . ($h >= 48 ? round($h / 24) . ' jours' : $h . ' h') . ' sans vente (arrêt à 10 h)</li>';
    }
    krsort($lignes);
    return '<p>Tu recevras un e-mail si un site s\'arrête de vendre, et un autre quand les ventes reprennent.</p>'
        . ($lignes ? '<ul>' . implode('', $lignes) . '</ul>' : '<p>Aucun site ne vend assez pour être surveillé.</p>')
        . ($petits ? '<p style="color:#666">Trop peu de ventes pour être surveillés : ' . implode(', ', $petits) . '.</p>' : '');
}

/** Appelée par cron_common.php quand la base ne répond pas : alerte au 3e passage de suite, une seule fois. */
function alerteBase($to, $from) {
    $etat = avLire(); $etat['panne'] = (isset($etat['panne']) ? $etat['panne'] : 0) + 1;
    if (!avEcrire($etat) || $etat['panne'] !== AV_PANNE) { return; }
    $ok = envoyerMail($to, $from, 'ALERTE : la base des contrats ne répond plus', gabaritMail('La base des contrats ne répond plus',
        '<p>La base JLASSURE ne répond plus depuis environ 30 minutes. Tes sites de vente sont peut-être arrêtés eux aussi : vérifie qu\'ils s\'ouvrent.</p>'));
    if (!$ok) { $etat['panne'] = AV_PANNE - 1; avEcrire($etat); }
    logCron('alerte_ventes', ($ok ? 'Email envoye' : 'ECHEC envoi mail') . ' : base injoignable');
}

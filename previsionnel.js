/*
 * MCJ-Courtage — Prévisionnel : où finit l'année ?
 * Données réelles et prévisions statistiques dans window.PV (index.php, vue "previsionnel").
 *
 * Rétro à venir du mois m : R_m = Σ des rétros des N_m contrats à venir.
 *   N_m : espérance et covariances données par le modèle statistique (prevision.php, comme l'onglet Activité).
 *   Rétro par contrat : moyenne r̄, écart-type s_r, estimées sur n_r contrats récents.
 *   E[R_m] = E[N_m]·r̄ ;  Cov(R_m, R_m') = r̄²·Cov(N_m, N_m') + [m = m']·E[N_m]·s_r² + E[N_m]·E[N_m']·s_r²/n_r.
 * Dépenses à venir : moyenne μ_D et écart-type s_D des derniers mois complets (6 au plus) ;
 *   Var(D_m) = w_m·s_D², Cov(D_m, D_m') = w_m·w_m'·s_D²/n_D (incertitude sur μ_D), w = part du mois à venir
 *   (mois en cours : part des dépenses qui tombe, d'habitude, après le jour d'aujourd'hui — loyer, abonnements…).
 * Trésorerie au 31/12 (encaissements, pas la rétro) : encaissements du mois t ≈ k × rétro du mois t − L,
 *   L et k ajustés sur l'historique Qonto ; la rétro des L derniers mois de l'année est encaissée après le 31/12.
 * Résultat avant impôt ~ loi normale (μ, σ²), σ² = Σ Cov(R) + Σ Cov(D).
 * Scénario = quantile : Prudent 10 %, Réaliste 50 %, Ambitieux 90 % (z = −1,2816 ; 0 ; +1,2816).
 * Répartition par mois d'un scénario = espérance conditionnelle sachant le résultat :
 *   E[R_m | résultat = μ + zσ] = E[R_m] + z·Cov(R_m, résultat)/σ (de même pour D_m, avec le signe opposé).
 * projeter() est exporté pour les tests (Node).
 */
(function (root) {
  'use strict';

  var MOIS = ['Jan', 'Fév', 'Mar', 'Avr', 'Mai', 'Juin', 'Juil', 'Août', 'Sep', 'Oct', 'Nov', 'Déc'];
  var Z80 = 1.2815515655446004;
  var SCENARIOS = {
    prudent:   { z: -Z80, aide: '9 chances sur 10 de faire au moins ce résultat (10e centile)' },
    realiste:  { z: 0,    aide: '1 chance sur 2 de faire mieux (médiane)' },
    ambitieux: { z: Z80,  aide: '1 chance sur 10 de faire mieux (90e centile)' }
  };

  function somme(a) { var s = 0; for (var i = 0; i < a.length; i++) { s += a[i]; } return s; }
  function moyenne(a) { return a.length ? somme(a) / a.length : 0; }
  function impotPME(r) { return r <= 0 ? 0 : 0.15 * Math.min(r, 42500) + 0.25 * Math.max(0, r - 42500); }
  function zeros(n) { var a = []; for (var i = 0; i < n; i++) { a.push(0); } return a; }
  function matrice(n) { var a = []; for (var i = 0; i < n; i++) { a.push(zeros(n)); } return a; }
  /** Fonction de répartition de la loi normale (Abramowitz & Stegun 7.1.26, erreur < 1,5·10⁻⁷). */
  function normale(x) {
    var t = 1 / (1 + 0.3275911 * Math.abs(x) / Math.SQRT2);
    var e = 1 - (((((1.061405429 * t - 1.453152027) * t) + 1.421413741) * t - 0.284496736) * t + 0.254829592) * t * Math.exp(-x * x / 2);
    return x >= 0 ? (1 + e) / 2 : (1 - e) / 2;
  }

  /** Dépenses : derniers mois complets (6 au plus), sans les mois d'avant le début des relevés. */
  function statsDepenses(D) {
    var serie = (D.depP || zeros(12)).concat(D.depN.slice(0, D.mc - 1)), debut = 0;
    while (debut < serie.length && !(serie[debut] > 0)) { debut++; }
    var fen = serie.slice(Math.max(debut, serie.length - 6));
    var mu = moyenne(fen), v = 0;
    fen.forEach(function (x) { v += (x - mu) * (x - mu); });
    return { mu: mu, sd: fen.length > 1 ? Math.sqrt(v / (fen.length - 1)) : 0, n: fen.length };
  }

  /** Projection au 31/12 pour le quantile z du résultat (z = 0 : médiane). depManuelle sert seulement sans Qonto. */
  function projeter(D, z, depManuelle) {
    var mc = D.mc - 1, f = (D.jm - D.jc) / D.jm, m, k, S = D.stat && D.stat.ok ? D.stat : null;
    var muR = zeros(12), muD = zeros(12), CR = matrice(12), CD = matrice(12), statut = [];
    for (m = 0; m < 12; m++) { statut.push(m < mc ? 'reel' : m === mc ? 'encours' : 'proj'); }

    // ── Rétro ──
    var baseRetro = 0, saisonDispo = false;
    if (S) {
      for (m = 0; m < 12; m++) { muR[m] = m < mc ? D.retroN[m] : (m === mc ? D.retroN[mc] : 0) + S.nMoy[m] * S.r; }
      for (m = mc; m < 12; m++) {
        for (k = mc; k < 12; k++) {
          CR[m][k] = S.r * S.r * S.nCov[m][k] + (m === k ? S.nMoy[m] * S.sr * S.sr : 0) + S.nMoy[m] * S.nMoy[k] * S.sr * S.sr / S.nr;
        }
      }
    } else {
      // Historique insuffisant pour le modèle : moyenne des 3 derniers mois complets × saisonnalité N-1 (sans fourchette).
      var fen = []; for (m = mc - 1; m >= 0 && fen.length < 3; m--) { fen.push(m); }
      var rythme = D.jc > 0 ? D.retroN[mc] / D.jc * D.jm : 0;
      baseRetro = fen.length ? moyenne(fen.map(function (i) { return D.retroN[i]; })) : rythme;
      saisonDispo = fen.length > 0 && D.retroP.every(function (v) { return v > 0; });
      var refP = saisonDispo ? moyenne(fen.map(function (i) { return D.retroP[i]; })) : 0;
      for (m = 0; m < 12; m++) {
        muR[m] = m < mc ? D.retroN[m] : m === mc ? Math.max(D.retroN[mc], rythme)
               : baseRetro * (refP > 0 ? Math.min(2, Math.max(0.5, D.retroP[m] / refP)) : 1);
      }
    }

    // ── Dépenses ──
    var dp = D.qonto ? statsDepenses(D) : { mu: depManuelle || 0, sd: 0, n: 0 };
    var fD = D.depReste !== undefined && D.depReste !== null ? D.depReste : f; // part des dépenses du mois encore à venir
    for (m = 0; m < 12; m++) {
      if (!D.qonto) { muD[m] = dp.mu; continue; }
      muD[m] = m < mc ? D.depN[m] : m === mc ? D.depN[mc] + fD * dp.mu : dp.mu;
    }
    if (D.qonto && dp.n > 0) {
      var w = function (i) { return i === mc ? fD : 1; };
      for (m = mc; m < 12; m++) {
        for (k = mc; k < 12; k++) { CD[m][k] = (m === k ? w(m) * dp.sd * dp.sd : 0) + w(m) * w(k) * dp.sd * dp.sd / dp.n; }
      }
    }

    // ── Résultat : loi normale (μ, σ²), puis répartition conditionnelle du scénario ──
    var lR = CR.map(somme), lD = CD.map(somme);
    var mu = somme(muR) - somme(muD), sigma = Math.sqrt(Math.max(0, somme(lR) + somme(lD)));
    var retro = [], dep = [];
    for (m = 0; m < 12; m++) {
      retro.push(Math.max(0, muR[m] + (sigma > 0 ? z * lR[m] / sigma : 0)));
      dep.push(Math.max(0, muD[m] - (sigma > 0 ? z * lD[m] / sigma : 0)));
    }
    var net = function (r) { return r - impotPME(r); };
    var retroReel = somme(D.retroN.slice(0, mc)) + D.retroN[mc];
    var depReel = D.qonto ? somme(D.depN.slice(0, mc)) + D.depN[mc] : 0;
    var ca = somme(retro), charges = somme(dep), resultat = ca - charges, impot = impotPME(resultat);
    var depP = somme(D.depP || []), retroP = somme(D.retroP);
    // N-1 comparable seulement si Qonto couvre les 12 mois de l'an dernier (sinon le résultat N-1 serait surévalué).
    var resP = D.qonto && D.depPComplet && depP > 0 ? retroP - depP : null;
    // Trésorerie : encaissements à venir d'ici le 31/12 = k × rétro décalée de L mois, moins ce qui est déjà arrivé ce mois-ci.
    var T = D.tresor || { L: 1, k: 1, estime: false }, encaisser = 0, aRecevoir = 0;
    var retroAbs = function (i) { return i >= 0 ? retro[i] : (D.retroP || zeros(12))[12 + i]; };
    for (m = mc; m < 12; m++) {
      var attendu = T.k * retroAbs(m - T.L);
      encaisser += m === mc ? Math.max(0, attendu - (D.encN ? D.encN[mc] : 0)) : attendu;
    }
    for (m = 12 - T.L; m < 12; m++) { aRecevoir += T.k * retro[m]; }
    var decaisser = (dep[mc] - (D.qonto ? D.depN[mc] : 0)) + somme(dep.slice(mc + 1));
    var proba = function (seuil) { return sigma > 0 ? 1 - normale((seuil - mu) / sigma) : (mu > seuil ? 1 : 0); };
    var nRest = S ? somme(S.nMoy) : null, nSd = S ? Math.sqrt(Math.max(0, somme(S.nCov.map(somme)))) : null;
    return {
      retro: retro, dep: dep, statut: statut,
      retroReel: retroReel, retroProj: ca - retroReel, depReel: depReel, depProj: charges - depReel,
      ca: ca, charges: charges, resultat: resultat, impot: impot, net: resultat - impot,
      mu: mu, sigma: sigma, netBas: net(mu - Z80 * sigma), netHaut: net(mu + Z80 * sigma),
      pMieux: resP === null ? null : proba(resP), pPositif: proba(0),
      tresoFin: D.qonto && D.solde !== null ? D.solde + encaisser - decaisser : null,
      encaisser: encaisser, decaisser: decaisser, aRecevoir: aRecevoir, tresor: T, fD: fD,
      retroP: retroP, resultatP: resP === null ? null : net(resP), // N-1 aussi après impôt
      stat: S, dep0: dp, nRest: nRest, nBas: S ? Math.max(0, nRest - Z80 * nSd) : null, nHaut: S ? nRest + Z80 * nSd : null,
      saisonDispo: saisonDispo, baseRetro: baseRetro
    };
  }

  if (typeof module !== 'undefined' && module.exports) {
    module.exports = { projeter: projeter, impotPME: impotPME, normale: normale, statsDepenses: statsDepenses, SCENARIOS: SCENARIOS, Z80: Z80 };
  }
  if (typeof document === 'undefined' || !root.PV) { return; }

  // ═══════════════════════════════ Interface ═══════════════════════════════
  var D = root.PV, CLE = 'mcj_previsionnel_scenario';
  var BLEU = '#2a78d6', ORANGE = '#eb6834';
  var eur = new Intl.NumberFormat('fr-FR', { style: 'currency', currency: 'EUR', maximumFractionDigits: 0 });
  function euros(v) { return eur.format(Math.round(v)); }
  function $(id) { return document.getElementById(id); }
  function texte(id, t) { var el = $(id); if (el) { el.textContent = t; } }

  var scenario = 'realiste';
  try { var s = root.localStorage.getItem(CLE); if (SCENARIOS[s]) { scenario = s; } } catch (e) { /* stockage indisponible */ }

  // Chiffres qui défilent jusqu'à leur nouvelle valeur.
  var affiches = {};
  var calme = root.matchMedia && root.matchMedia('(prefers-reduced-motion: reduce)').matches;
  function animer(id, cible) {
    var el = $(id); if (!el) { return; }
    var depart = id in affiches ? affiches[id] : 0; affiches[id] = cible;
    if (calme) { el.textContent = euros(cible); return; }
    var t0 = null;
    (function pas(t) {
      if (t0 === null) { t0 = t; }
      var k = Math.min(1, (t - t0) / 450);
      el.textContent = euros(depart + (cible - depart) * (1 - Math.pow(1 - k, 3)));
      if (k < 1 && affiches[id] === cible) { root.requestAnimationFrame(pas); }
    })(performance.now());
  }
  function evolution(id, valeur, reference) {
    var el = $(id); if (!el) { return; }
    if (!reference) { el.textContent = ''; return; }
    if (reference < 0) { // un pourcentage par rapport à une perte n'a pas de sens : écart en euros
      el.className = 'pv-evol ' + (valeur >= reference ? 'pv-bon' : 'pv-mauvais');
      el.textContent = (valeur >= reference ? '▲ +' : '▼ −') + euros(Math.abs(valeur - reference)) + ' vs ' + (D.annee - 1) + ' (perte de ' + euros(-reference) + ')';
      return;
    }
    var p = (valeur - reference) / reference * 100;
    el.className = 'pv-evol ' + (p >= 0 ? 'pv-bon' : 'pv-mauvais');
    el.textContent = (p >= 0 ? '▲ +' : '▼ ') + p.toLocaleString('fr-FR', { maximumFractionDigits: 0 }) + ' % vs ' + (D.annee - 1);
  }

  Chart.defaults.font.family = 'system-ui, -apple-system, "Segoe UI", sans-serif';
  Chart.defaults.color = '#898781';
  var dernier = null;
  var graphique = new Chart($('pvMois'), {
    type: 'bar',
    data: { labels: MOIS, datasets: [
      { label: 'Rétro', data: [], backgroundColor: [], borderRadius: 4, borderSkipped: 'start', maxBarThickness: 22 },
      { label: 'Dépenses', data: [], backgroundColor: [], borderRadius: 4, borderSkipped: 'start', maxBarThickness: 22 }
    ] },
    options: {
      responsive: true, maintainAspectRatio: false, interaction: { mode: 'index', intersect: false },
      plugins: {
        legend: { position: 'bottom', labels: { usePointStyle: true, pointStyle: 'rectRounded', boxWidth: 12,
          generateLabels: function (ch) { return ch.data.datasets.map(function (ds, i) {
            return { text: ds.label, fillStyle: i ? ORANGE : BLEU, strokeStyle: 'transparent', pointStyle: 'rectRounded', datasetIndex: i, hidden: !ch.isDatasetVisible(i) };
          }); } } },
        tooltip: { backgroundColor: '#fff', titleColor: '#52514e', bodyColor: '#0b0b0b', borderColor: 'rgba(11,11,11,.12)', borderWidth: 1, padding: 10,
          callbacks: {
            title: function (it) { var st = dernier.statut[it[0].dataIndex]; return it[0].label + (st === 'reel' ? ' — réel' : st === 'encours' ? ' — en cours' : ' — estimé'); },
            label: function (c) { return ' ' + c.dataset.label + ' : ' + euros(c.raw); },
            footer: function (it) { var i = it[0].dataIndex; return 'Résultat du mois : ' + euros(dernier.retro[i] - dernier.dep[i]); }
          } }
      },
      scales: {
        x: { grid: { display: false }, border: { color: '#c3c2b7' } },
        y: { beginAtZero: true, border: { display: false }, grid: { color: '#e1e0d9' },
             ticks: { callback: function (v) { return v >= 10000 ? Math.round(v / 1000) + ' k€' : v.toLocaleString('fr-FR') + ' €'; } } }
      }
    }
  });

  function teinte(hex, st) { return st === 'proj' ? hex + '59' : st === 'encours' ? hex + 'a6' : hex; }

  function pct(p) { return p > 0.995 ? 'plus de 99 %' : p < 0.005 ? 'moins de 1 %' : Math.round(p * 100).toLocaleString('fr-FR') + ' %'; }
  function nb(v) { return Math.round(v).toLocaleString('fr-FR'); }

  function rendre() {
    var champ = $('pvDepManuelle');
    var r = projeter(D, SCENARIOS[scenario].z, champ ? parseFloat(champ.value) || 0 : 0);
    dernier = r;

    animer('pvNet', r.net);
    evolution('pvNetEvol', r.net, r.resultatP);
    texte('pvPlage', r.sigma > 0 ? '80 % de chances entre ' + euros(r.netBas) + ' et ' + euros(r.netHaut) : '');
    texte('pvProba', r.sigma > 0 ? (r.pMieux !== null ? 'Probabilité de faire mieux qu\'en ' + (D.annee - 1) + ' : ' + pct(r.pMieux)
                                                       : 'Probabilité d\'être bénéficiaire : ' + pct(r.pPositif)) : '');
    texte('pvScenAide', SCENARIOS[scenario].aide);
    animer('pvCa', r.ca); evolution('pvCaEvol', r.ca, r.retroP);
    animer('pvCharges', r.charges);
    if (r.tresoFin !== null) { animer('pvTreso', r.tresoFin); }

    graphique.data.datasets[0].data = r.retro.map(Math.round);
    graphique.data.datasets[1].data = r.dep.map(Math.round);
    graphique.data.datasets[0].backgroundColor = r.statut.map(function (st) { return teinte(BLEU, st); });
    graphique.data.datasets[1].backgroundColor = r.statut.map(function (st) { return teinte(ORANGE, st); });
    graphique.update();

    // Bilan au 31/12, ligne par ligne.
    var lignes = [['Rétro réalisée', r.retroReel], ['Rétro estimée d\'ici fin décembre', r.retroProj]];
    if (D.qonto) { lignes.push(['Dépenses réalisées', -r.depReel], ['Dépenses estimées d\'ici fin décembre', -r.depProj]); }
    else { lignes.push(['Dépenses de l\'année (estimation)', -r.charges]); }
    lignes.push(['=Résultat avant impôt', r.resultat], ['Impôt sur les sociétés (estimation)', -r.impot], ['=Résultat net', r.net]);
    var tb = $('pvBilan'); tb.textContent = '';
    lignes.forEach(function (l) {
      var total = l[0].charAt(0) === '=', tr = document.createElement('tr');
      var a = document.createElement('td'), b = document.createElement('td');
      a.textContent = total ? l[0].slice(1) : l[0];
      var val = Math.round(l[1]) || 0; // pas de « −0 € »
      b.textContent = (!total && val > 0 && l !== lignes[0] ? '+ ' : '') + (val < 0 ? '− ' + euros(-val) : euros(val));
      b.className = 'num';
      if (total) { tr.className = 'pv-total'; }
      tr.appendChild(a); tr.appendChild(b); tb.appendChild(tr);
    });

    var S = r.stat, d0 = r.dep0, h;
    if (S) {
      h = 'Rétro à venir : ' + nb(r.nRest) + ' contrats prévus d\'ici le 31/12 (80 % de chances entre ' + nb(r.nBas) + ' et ' + nb(r.nHaut)
        + ', modèle statistique de l\'onglet Activité) × rétro moyenne de ' + euros(S.r) + ' par contrat (écart-type ' + euros(S.sr)
        + ', sur les ' + nb(S.nr) + ' contrats des 12 dernières semaines). ';
    } else {
      h = 'Historique insuffisant pour le modèle statistique : rétro projetée sur la moyenne des 3 derniers mois (' + euros(r.baseRetro) + ' par mois)'
        + (r.saisonDispo ? ', ajustée selon la saisonnalité de ' + (D.annee - 1) : '') + ', sans fourchette. ';
    }
    if (D.qonto) {
      h += 'Dépenses : moyenne de tes ' + d0.n + ' derniers mois complets (' + euros(d0.mu) + ' par mois, écart-type ' + euros(d0.sd) + ')'
        + (D.depReste !== null && D.depReste !== undefined ? ', dont ' + Math.round(r.fD * 100) + ' % tombent d\'habitude après le ' + D.jc + ' du mois' : '') + '. ';
      if (r.tresoFin !== null) {
        h += 'Trésorerie : solde Qonto ' + euros(D.solde) + ' + encaissements attendus ' + euros(r.encaisser) + ' − dépenses à venir ' + euros(r.decaisser)
          + (r.tresor.estime ? ' ; d\'après ton historique, la rétro d\'un mois arrive ' + (r.tresor.L === 0 ? 'le mois même' : r.tresor.L + ' mois plus tard')
              + ' (× ' + r.tresor.k.toLocaleString('fr-FR', { maximumFractionDigits: 2 }) + ', ' + r.tresor.n + ' mois)' : ' ; tes encaissements Qonto ne suivent pas assez nettement la rétro pour mesurer le délai : un mois de décalage est supposé')
          + (r.aRecevoir > 0 ? ', donc ' + euros(r.aRecevoir) + ' de rétro ' + D.annee + ' arriveront après le 31/12' : '') + '. ';
      }
      if (!D.depPComplet) { h += 'Comparaison avec ' + (D.annee - 1) + ' : Qonto ne couvre pas toute l\'année, le résultat ' + (D.annee - 1) + ' n\'est pas comparé. '; }
    }
    if (r.sigma > 0) {
      h += 'Le résultat suit une loi normale de moyenne ' + euros(r.mu) + ' et d\'écart-type ' + euros(r.sigma)
        + ' (variances et covariances additionnées) : Prudent = 10e centile, Réaliste = médiane, Ambitieux = 90e centile ; '
        + 'chaque mois est réparti selon son espérance sachant ce résultat. ';
    }
    texte('pvHyp', h + 'Impôt : estimation PME indicative.');

    Array.prototype.forEach.call(document.querySelectorAll('[data-scenario]'), function (b) {
      b.setAttribute('aria-pressed', b.getAttribute('data-scenario') === scenario ? 'true' : 'false');
    });
    try { root.localStorage.setItem(CLE, scenario); } catch (e) { /* ignore */ }
  }

  // Précision mesurée : chaque mois prévu le 1er avec les seules données d'avant (indépendant du scénario).
  (function () {
    var B = D.backtest || [], tb = $('pvPrec'); if (!tb) { return; }
    if (!B.length) { texte('pvPrecResume', 'Pas encore assez d\'historique pour mesurer la précision.'); return; }
    var nomsMois = ['janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];
    var ea = 0, es = 0, n = 0;
    B.forEach(function (b) {
      var tr = document.createElement('tr'), e = b.reel > 0 ? (b.prevu - b.reel) / b.reel : null;
      [nomsMois[parseInt(b.mois.slice(5), 10) - 1] + ' ' + b.mois.slice(0, 4), euros(b.prevu), euros(b.reel),
       e === null ? '—' : (e >= 0 ? '+' : '−') + Math.abs(e * 100).toLocaleString('fr-FR', { maximumFractionDigits: 1 }) + ' %'].forEach(function (v, i) {
        var td = document.createElement('td'); td.textContent = v; if (i) { td.className = 'num'; } tr.appendChild(td);
      });
      tb.appendChild(tr);
      if (e !== null) { ea += Math.abs(e); es += e; n++; }
    });
    if (n) {
      texte('pvPrecResume', 'La rétro de chacun des ' + n + ' derniers mois, prévue le 1er du mois avec les seules données d\'avant : écart moyen '
        + (ea / n * 100).toLocaleString('fr-FR', { maximumFractionDigits: 1 }) + ' %, biais moyen ' + (es >= 0 ? '+' : '−')
        + Math.abs(es / n * 100).toLocaleString('fr-FR', { maximumFractionDigits: 1 }) + ' % (positif = prévision trop haute).');
    }
  })();

  Array.prototype.forEach.call(document.querySelectorAll('[data-scenario]'), function (b) {
    b.addEventListener('click', function () { scenario = b.getAttribute('data-scenario'); rendre(); });
  });
  if ($('pvDepManuelle')) { $('pvDepManuelle').addEventListener('input', rendre); }
  rendre();
})(typeof window !== 'undefined' ? window : this);

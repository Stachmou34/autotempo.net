/*
 * MCJ-Courtage — liste des contrats (tableau de bord et bordereau) : recherche instantanée, filtres par état,
 * tri, affichage progressif, totaux de la sélection, export CSV identique à la sélection, fiche détaillée au clic.
 * Données dans window.CONTRATS (index.php). Les fonctions de calcul sont exportées pour les tests (Node).
 */
(function (root) {
  'use strict';

  var ETATS = { P: 'Payé', C: 'En cours', N: 'Non réglé', R: 'Remboursé', A: 'Annulé' };
  var ORDRE_ETATS = ['P', 'C', 'N', 'A', 'R'];

  /** Texte comparable : minuscules, sans accents, sans espaces, tirets ni points (plaques, numéros). */
  function norm(s) {
    s = String(s === null || s === undefined ? '' : s).toLowerCase();
    if (s.normalize) { s = s.normalize('NFD').replace(/[̀-ͯ]/g, ''); }
    return s.replace(/œ/g, 'oe').replace(/[\s\-.]+/g, '');
  }
  function retro(l) { return l.rcdr + l.hono; }
  /** Lignes correspondant à la recherche q (client, contrat, devis, plaque, ville, e-mail, mobile, société) et à l'état ('' = tous). */
  function filtrer(lignes, etat, q) {
    var qn = norm(q);
    return lignes.filter(function (l) {
      if (etat && l.etat !== etat) { return false; }
      if (!qn) { return true; }
      return norm([l.client, l.nc, l.ng, l.immat, l.vehicule, l.ville, l.mail, l.mobile, l.soc].join('|')).indexOf(qn) >= 0;
    });
  }
  // En cas d'égalité : plus récent d'abord, puis n° de règlement décroissant (même ordre que l'export CSV).
  var cmp = function (x, y) { return x < y ? -1 : x > y ? 1 : 0; };
  var recent = function (a, b) { return cmp(b.dd, a.dd) || b.rid - a.rid; };
  var TRIS = {
    dd_desc: recent,
    dd_asc: function (a, b) { return cmp(a.dd, b.dd) || a.rid - b.rid; },
    dr_desc: function (a, b) { return cmp(b.dr, a.dr) || recent(a, b); },
    retro_desc: function (a, b) { return Math.round((retro(b) - retro(a)) * 100) || recent(a, b); },
    client: function (a, b) { return cmp(norm(a.client), norm(b.client)) || recent(a, b); },
    soc: function (a, b) { return cmp(norm(a.soc), norm(b.soc)) || recent(a, b); }
  };
  function trier(lignes, tri) { return lignes.slice().sort(TRIS[tri] || TRIS.dd_desc); }
  /** Totaux d'une sélection : lignes, contrats distincts, banque, commission RC DR, honoraires, rétro. */
  function totaux(lignes) {
    var t = { lignes: lignes.length, contrats: 0, banque: 0, rcdr: 0, hono: 0, retro: 0 }, vus = {};
    lignes.forEach(function (l) {
      if (!vus[l.gid]) { vus[l.gid] = 1; t.contrats++; }
      t.banque += l.banque; t.rcdr += l.rcdr; t.hono += l.hono; t.retro += retro(l);
    });
    ['banque', 'rcdr', 'hono', 'retro'].forEach(function (k) { t[k] = Math.round(t[k] * 100) / 100; });
    return t;
  }
  /** Nombre de lignes par état (pour les puces), sur la sélection de la recherche. */
  function parEtat(lignes) { var n = {}; lignes.forEach(function (l) { n[l.etat] = (n[l.etat] || 0) + 1; }); return n; }

  /** Arrondi au centime comme PHP round() : demi-centime arrondi loin de zéro, erreurs binaires corrigées (1,005 → 1,01). */
  function centimes(v) {
    var a = Math.round(Number((Math.abs(v) * 100).toPrecision(15))) / 100;
    return v < 0 ? -a : a;
  }
  /**
   * Détail du calcul de la rétro d'une ligne, pas à pas, avec la formule du bordereau (calculs.php, retroDetail) et les montants
   * bruts de la ligne (l.calc) :
   *   cas général   : commission RC DR = réglé − prime escomptée − marge − honoraires du règlement − assistance − PJ ;
   *                   le réglé compte 0 si le règlement est annulé ou remboursé ; honoraires = 0 ;
   *   marque blanche : commission RC DR = (prix de vente − 1 € si camion − prime escomptée) × 47,64 % ;
   *                   honoraires = honoraires marque blanche ; l'état du règlement n'entre pas dans le calcul.
   * Chaque part est ramenée à 0 si elle est négative. Renvoie { mb, formule, lignes: [{ op, lib, v, cls }], rcdr, hono, ecart } :
   * ecart = true si le recalcul ne retrouve pas au centime la rétro de la liste (les montants de la liste restent la référence).
   */
  function detailRetro(l) {
    var c = l.calc || {}, L = [], rcdr, hono, brut;
    var pa = c.pa || 0, marge = c.marge || 0, honoR = c.hono || 0, pv = pa + marge + honoR;
    var annule = l.etat === 'A' || l.etat === 'R', nomEtat = l.etat === 'A' ? 'annulé' : 'remboursé';
    var ligne = function (op, lib, v, cls) { L.push({ op: op, lib: lib, v: v, cls: cls || '' }); };
    var note = function (lib) { L.push({ op: '', lib: lib, v: null, cls: 'note' }); };
    var mb = +l.mb === 1;
    if (mb) {
      ligne('', 'Prix de vente', pv);
      if (c.cam) { ligne('−', 'Règle camion' + (l.cat ? ' (' + l.cat + ')' : ''), 1); }
      ligne('−', 'Prime escomptée', pa);
      brut = (c.cam ? pv - 1 : pv) - pa;
      ligne('=', 'Marge brute', brut, 'sous');
      brut = centimes(brut * 0.4764);
      rcdr = Math.max(0, brut);
      ligne('×', 'Commission RC DR (47,64 %)', rcdr, 'res');
      if (brut < 0) { note('Résultat négatif (−' + (-brut).toFixed(2).replace('.', ',') + ' €), ramené à 0 €.'); }
      hono = Math.max(0, centimes(c.lb2 || 0));
      ligne('+', 'Honoraires marque blanche', hono);
      ligne('=', 'Rétro', rcdr + hono, 'tot');
      if (annule) { note('Règlement ' + nomEtat + ' : en marque blanche, l\'état n\'entre pas dans le calcul.'); }
    } else {
      var regle = annule ? 0 : (c.regle || 0);
      ligne('', annule ? 'Réglé (compté 0 €, règlement ' + nomEtat + ')' : 'Réglé (banque)', regle);
      ligne('−', 'Prime escomptée', pa);
      ligne('−', 'Marge', marge);
      if (honoR) { ligne('−', 'Honoraires du règlement', honoR); }
      if (c.ass) { ligne('−', 'Assistance', c.ass); }
      if (c.pj) { ligne('−', 'Protection juridique', c.pj); }
      brut = centimes(regle - pv - (c.ass || 0) - (c.pj || 0));
      rcdr = Math.max(0, brut); hono = 0;
      ligne('=', 'Rétro (commission RC DR)', rcdr, 'tot');
      if (brut < 0) { note('Résultat négatif (−' + (-brut).toFixed(2).replace('.', ',') + ' €), ramené à 0 €.'); }
    }
    var ecart = Math.abs(rcdr - (l.rcdr || 0)) > 0.004 || Math.abs(hono - (l.hono || 0)) > 0.004;
    return {
      mb: mb, lignes: L, rcdr: rcdr, hono: hono, ecart: ecart,
      formule: mb ? '(prix de vente − prime) × 47,64 % + honoraires' : 'réglé − prime − marge − honoraires − assistance − PJ'
    };
  }

  if (typeof module !== 'undefined' && module.exports) {
    module.exports = { norm: norm, filtrer: filtrer, trier: trier, totaux: totaux, parEtat: parEtat, centimes: centimes, detailRetro: detailRetro, ETATS: ETATS };
  }
  if (typeof document === 'undefined' || !root.CONTRATS) { return; }

  // ═══════════════════════════════ Interface ═══════════════════════════════
  var D = root.CONTRATS, $ = function (id) { return document.getElementById(id); };
  var eur = new Intl.NumberFormat('fr-FR', { style: 'currency', currency: 'EUR' });
  var euros = function (v) { return eur.format(v || 0); };
  var nb = function (v) { return v.toLocaleString('fr-FR'); };
  var esc = function (s) { return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
  var date = function (s) { return s && s.slice(0, 4) !== '0000' ? s.slice(8, 10) + '/' + s.slice(5, 7) + '/' + s.slice(0, 4) : '—'; };
  var heure = function (s) { return s && s.length > 15 && s.slice(11, 16) !== '00:00' ? s.slice(11, 13) + 'h' + s.slice(14, 16) : ''; };
  var badge = function (e) { return '<span class="badge b-' + esc(e) + '">' + esc(ETATS[e] || e || '?') + '</span>'; };
  var PAS = 60;
  var etat = '', q = '', tri = D.tri || 'dd_desc', limite = PAS, courant = [];

  function rendre() {
    cacherBulle();
    var trouves = filtrer(D.lignes, '', q), n = parEtat(trouves);
    courant = trier(etat ? trouves.filter(function (l) { return l.etat === etat; }) : trouves, tri);

    // Puces par état, avec leur nombre.
    var p = '<button type="button" class="puce' + (etat === '' ? ' on' : '') + '" data-etat="">Tous <b>' + nb(trouves.length) + '</b></button>';
    ORDRE_ETATS.forEach(function (e) {
      if (n[e]) { p += '<button type="button" class="puce' + (etat === e ? ' on' : '') + '" data-etat="' + e + '">' + ETATS[e] + ' <b>' + nb(n[e]) + '</b></button>'; }
    });
    $('lcPuces').innerHTML = p;

    // Lignes (affichage progressif).
    var h = '';
    courant.slice(0, limite).forEach(function (l, i) {
      var veh = [l.immat, l.vehicule].filter(Boolean).join(' · ');
      var contrat = l.formule || (l.duree ? l.duree + ' j' : '');
      h += '<tr tabindex="0" data-i="' + i + '">'
        + '<td class="c-date">' + date(l.dd) + '<small>' + heure(l.dd) + '</small></td>'
        + '<td class="c-client"><b>' + esc(l.client || '—') + '</b><small>' + esc(veh) + '</small></td>'
        + '<td class="c-contrat">' + esc(l.nc) + '<small><span class="m-only">' + date(l.dd).slice(0, 5) + ' · </span>' + esc(contrat) + '</small></td>'
        + '<td class="c-soc">' + esc(l.soc) + '</td>'
        + '<td class="c-etat">' + badge(l.etat) + '</td>'
        + '<td class="c-banque num">' + euros(l.banque) + '</td>'
        + '<td class="c-retro num"><span class="rt-m">' + euros(retro(l)) + '</span></td>'
        + '<td class="c-fl">›</td></tr>';
    });
    $('lcCorps').innerHTML = h || '<tr><td colspan="8" class="lc-vide">Aucun contrat ne correspond' + (q ? ' à « ' + esc(q) + ' »' : '') + ' sur cette période.</td></tr>';
    var reste = courant.length - limite;
    $('lcPlus').innerHTML = reste > 0 ? '<button type="button" class="btn btn-sec">Afficher ' + Math.min(PAS, reste) + ' de plus <span class="muted">(' + nb(reste) + ' restants)</span></button>' : '';

    // Totaux de la sélection (pied de liste et chiffres du bordereau).
    var t = totaux(courant);
    $('lcPied').innerHTML = '<span><b>' + nb(t.contrats) + '</b> contrat' + (t.contrats > 1 ? 's' : '') + (t.lignes !== t.contrats ? ' · ' + nb(t.lignes) + ' règlements' : '') + '</span>'
      + '<span>Réglé <b>' + euros(t.banque) + '</b></span><span>Commissions <b>' + euros(t.rcdr) + '</b></span>'
      + '<span>Honoraires <b>' + euros(t.hono) + '</b></span><span>Rétro <b>' + euros(t.retro) + '</b></span>';
    Array.prototype.forEach.call(document.querySelectorAll('[data-somme]'), function (el) {
      var k = el.getAttribute('data-somme'); el.textContent = (k === 'lignes' || k === 'contrats') ? nb(t[k]) : euros(t[k]);
    });
    var ex = $('lcExport');
    if (ex) { ex.href = D.export + '&etat=' + encodeURIComponent(etat) + '&q=' + encodeURIComponent(q) + '&tri=' + encodeURIComponent(tri); }
  }

  // ── Détail de la rétro : bulle au survol d'un contrat (souris, clavier) et bloc dans la fiche ──
  function htmlDetail(d) {
    var h = '<div class="rt-formule">' + esc(d.formule) + '</div>';
    d.lignes.forEach(function (x) {
      h += x.cls === 'note' ? '<div class="rt-note">' + esc(x.lib) + '</div>'
        : '<div class="rt-l ' + x.cls + '"><span class="rt-op">' + x.op + '</span><span>' + esc(x.lib) + '</span><b>' + euros(x.v) + '</b></div>';
    });
    if (d.ecart) { h += '<div class="rt-note">Le recalcul ne retombe pas au centime : la liste affiche la rétro enregistrée.</div>'; }
    return h;
  }
  function titreDetail(d) { return d.mb ? 'Marque blanche' : 'Cas général'; }
  var bulle = null, bulleTr = null, bulleCible = null, bulleMin = null;
  var pointeur = !!(root.matchMedia && root.matchMedia('(hover: hover) and (pointer: fine)').matches);
  function montrerBulle(tr) {
    var l = courant[+tr.getAttribute('data-i')];
    if (!l || !document.body.contains(tr)) { return; }
    if (!bulle) {
      bulle = document.createElement('div');
      bulle.className = 'rt-bulle'; bulle.id = 'rtBulle'; bulle.setAttribute('role', 'tooltip');
      document.body.appendChild(bulle);
    }
    var d = detailRetro(l);
    bulle.innerHTML = '<div class="rt-titre">Calcul de la rétro<span>' + titreDetail(d) + '</span></div>' + htmlDetail(d);
    if (bulleTr && bulleTr !== tr) { bulleTr.removeAttribute('aria-describedby'); }
    bulleTr = tr; tr.setAttribute('aria-describedby', 'rtBulle');
    // Juste sous la ligne, alignée à droite sur le montant de la rétro ; au-dessus de la ligne s'il n'y a pas la place en bas de l'écran.
    var r = (tr.querySelector('.c-retro .rt-m') || tr).getBoundingClientRect(), rl = tr.getBoundingClientRect(), lb = bulle.offsetWidth, hb = bulle.offsetHeight;
    var haut = rl.bottom + 4;
    if (haut + hb > root.innerHeight - 8) { haut = Math.max(8, rl.top - hb - 4); }
    bulle.style.top = Math.round(haut) + 'px';
    bulle.style.left = Math.round(Math.min(root.innerWidth - lb - 8, Math.max(8, r.right - lb + 12))) + 'px';
    bulle.classList.add('on');
  }
  function cacherBulle() {
    clearTimeout(bulleMin); bulleCible = null;
    if (bulle) { bulle.classList.remove('on'); }
    if (bulleTr) { bulleTr.removeAttribute('aria-describedby'); bulleTr = null; }
  }

  // ── Fiche ──
  var dernierFocus = null;
  function ligneFiche(lib, val) { return val === '' || val === null || val === undefined ? '' : '<dt>' + esc(lib) + '</dt><dd>' + val + '</dd>'; }
  function ouvrir(l) {
    var tel = function (n) { return n ? '<a href="tel:' + esc(String(n).replace(/[^0-9+]/g, '')) + '">' + esc(n) + '</a>' : ''; };
    var d = detailRetro(l);
    var b = '<div class="fiche-total"><span>Rétro totale</span><b>' + euros(retro(l)) + '</b></div>'
      + '<div class="rt-fiche"><div class="rt-titre">Détail du calcul<span>' + titreDetail(d) + '</span></div>' + htmlDetail(d) + '</div>';
    var actions = (l.mobile || l.tel ? '<a class="btn" href="tel:' + esc(String(l.mobile || l.tel).replace(/[^0-9+]/g, '')) + '">Appeler</a>' : '')
      + (l.mail ? '<a class="btn btn-sec" href="mailto:' + esc(l.mail) + '">Écrire</a>' : '');
    if (actions) { b += '<div class="fiche-actions">' + actions + '</div>'; }
    b += '<h3>Client</h3><dl>' + ligneFiche('Mobile', tel(l.mobile)) + ligneFiche('Téléphone', tel(l.tel))
      + ligneFiche('E-mail', l.mail ? '<a href="mailto:' + esc(l.mail) + '">' + esc(l.mail) + '</a>' : '') + ligneFiche('Adresse', esc(l.adresse)) + '</dl>';
    b += '<h3>Véhicule</h3><dl>' + ligneFiche('Immatriculation', esc(l.immat)) + ligneFiche('Véhicule', esc(l.vehicule)) + ligneFiche('Catégorie', esc(l.cat)) + '</dl>';
    b += '<h3>Contrat</h3><dl>' + ligneFiche('N° contrat', esc(l.nc)) + ligneFiche('N° devis', esc(l.ng)) + ligneFiche('Société', esc(l.soc))
      + ligneFiche('Formule', esc(l.formule)) + ligneFiche('Type', esc(l.type)) + ligneFiche('Durée', l.duree ? esc(l.duree) + ' j' : '')
      + ligneFiche('Demandé le', date(l.dd) + (heure(l.dd) ? ' à ' + heure(l.dd) : '')) + ligneFiche('Effet', date(l.de)) + ligneFiche('Fin', date(l.df)) + '</dl>';
    b += '<h3>Règlement</h3><dl>' + ligneFiche('État', badge(l.etat)) + ligneFiche('Réglé le', date(l.dr)) + ligneFiche('Réglé (banque)', euros(l.banque))
      + ligneFiche('Prix client', euros(l.pvc)) + ligneFiche('Prime escomptée', euros(l.pa)) + ligneFiche('Marge', euros(l.marge))
      + ligneFiche('Honoraires du règlement', euros(l.honoR)) + ligneFiche('Info', esc(l.info)) + '</dl>';
    if (l.note) { b += '<h3>Note</h3><p style="white-space:pre-line;font-size:14px;margin:0">' + esc(l.note) + '</p>'; }
    b += '<h3>Références</h3><dl>' + ligneFiche('ID garantie', esc(l.gid)) + ligneFiche('ID règlement', esc(l.rid)) + '</dl>';
    $('ficheTitre').textContent = l.client || 'Contrat ' + l.nc;
    $('ficheSous').innerHTML = esc(l.nc) + ' · ' + badge(l.etat);
    $('ficheCorps').innerHTML = b;
    $('ficheCorps').scrollTop = 0;
    cacherBulle();
    dernierFocus = document.activeElement;
    document.documentElement.classList.add('fiche-ouverte');
    $('fiche').setAttribute('aria-hidden', 'false');
    $('ficheFermer').focus();
  }
  function fermer() {
    if (!document.documentElement.classList.contains('fiche-ouverte')) { return; }
    document.documentElement.classList.remove('fiche-ouverte');
    $('fiche').setAttribute('aria-hidden', 'true');
    if (dernierFocus && dernierFocus.focus) { dernierFocus.focus(); }
  }

  // ── Événements ──
  var minuterie = null;
  $('lcQ').addEventListener('input', function (e) { clearTimeout(minuterie); minuterie = setTimeout(function () { q = e.target.value.trim(); limite = PAS; rendre(); }, 120); });
  $('lcTri').value = tri;
  $('lcTri').addEventListener('change', function (e) { tri = e.target.value; limite = PAS; rendre(); });
  $('lcPuces').addEventListener('click', function (e) { var b = e.target.closest('[data-etat]'); if (b) { etat = b.getAttribute('data-etat'); limite = PAS; rendre(); } });
  $('lcPlus').addEventListener('click', function (e) { if (e.target.closest('button')) { limite += PAS; rendre(); } });
  $('lcCorps').addEventListener('click', function (e) { var tr = e.target.closest('tr[data-i]'); if (tr) { ouvrir(courant[+tr.getAttribute('data-i')]); } });
  $('lcCorps').addEventListener('keydown', function (e) { if (e.key === 'Enter') { var tr = e.target.closest('tr[data-i]'); if (tr) { ouvrir(courant[+tr.getAttribute('data-i')]); } } });
  if (pointeur) {
    // Survol : petit délai pour ne pas faire clignoter la bulle en traversant la liste ; d'une ligne à l'autre, elle suit sans délai.
    $('lcCorps').addEventListener('mouseover', function (e) {
      var tr = e.target.closest('tr[data-i]');
      if (!tr || tr === bulleTr || tr === bulleCible) { return; }
      clearTimeout(bulleMin); bulleCible = tr;
      bulleMin = setTimeout(function () { bulleCible = null; montrerBulle(tr); }, bulleTr ? 0 : 250);
    });
    $('lcCorps').addEventListener('mouseleave', cacherBulle);
  }
  // Clavier : la bulle suit la ligne qui a le focus (Tab), sans gêner le clic qui ouvre la fiche.
  $('lcCorps').addEventListener('focusin', function (e) {
    var tr = e.target.closest('tr[data-i]'), clavier = false;
    try { clavier = tr && tr.matches(':focus-visible'); } catch (err) { clavier = false; }
    if (clavier) { clearTimeout(bulleMin); montrerBulle(tr); }
  });
  $('lcCorps').addEventListener('focusout', function () { if (!pointeur || !bulleTr || !bulleTr.matches(':hover')) { cacherBulle(); } });
  root.addEventListener('scroll', cacherBulle, true);
  root.addEventListener('resize', cacherBulle);
  $('ficheFermer').addEventListener('click', fermer);
  $('ficheVoile').addEventListener('click', fermer);
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { cacherBulle(); fermer(); } });
  rendre();
})(typeof window !== 'undefined' ? window : this);

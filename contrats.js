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

  if (typeof module !== 'undefined' && module.exports) {
    module.exports = { norm: norm, filtrer: filtrer, trier: trier, totaux: totaux, parEtat: parEtat, ETATS: ETATS };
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
        + '<td class="c-retro num">' + euros(retro(l)) + '</td>'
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

  // ── Fiche ──
  var dernierFocus = null;
  function ligneFiche(lib, val) { return val === '' || val === null || val === undefined ? '' : '<dt>' + esc(lib) + '</dt><dd>' + val + '</dd>'; }
  function ouvrir(l) {
    var tel = function (n) { return n ? '<a href="tel:' + esc(String(n).replace(/[^0-9+]/g, '')) + '">' + esc(n) + '</a>' : ''; };
    var b = '<div class="fiche-total"><span>Rétro totale</span><b>' + euros(retro(l)) + '</b></div><dl style="margin-top:10px">'
      + ligneFiche('Commission RC DR', euros(l.rcdr)) + ligneFiche(l.mb ? 'Honoraires (marque blanche)' : 'Honoraires', euros(l.hono)) + '</dl>';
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
  $('ficheFermer').addEventListener('click', fermer);
  $('ficheVoile').addEventListener('click', fermer);
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { fermer(); } });
  rendre();
})(typeof window !== 'undefined' ? window : this);

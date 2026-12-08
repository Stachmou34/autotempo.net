/*
 * MCJ-Courtage — comportements communs de l'interface (sans dépendance) :
 *  - barre latérale repliable (mémorisée dans le navigateur) ;
 *  - période et société : feuille dépliable sur téléphone, réglage personnalisé ;
 *  - tableaux marqués data-m="cartes" : chaque ligne devient une carte sur téléphone (libellés tirés de l'en-tête,
 *    colonnes data-titre / data-fort / data-cache / data-large, numéros à partir de 1), data-m="serree" : tableau resserré ;
 *  - menus et feuilles qui se referment au toucher ailleurs ou avec Échap.
 */
(function () {
  'use strict';
  var each = function (sel, fn, racine) { Array.prototype.forEach.call((racine || document).querySelectorAll(sel), fn); };
  var html = document.documentElement;

  // Barre latérale repliable.
  each('.side-bascule', function (b) {
    b.addEventListener('click', function () {
      var r = html.classList.toggle('side-reduite');
      b.setAttribute('aria-expanded', r ? 'false' : 'true');
      try { localStorage.setItem('mcj_side', r ? '1' : '0'); } catch (e) { /* stockage indisponible */ }
    });
  });

  // Téléphone : le bouton de période déplie la période et la société.
  var barre = document.querySelector('.barre'), btnPer = document.querySelector('.barre-per');
  if (barre && btnPer) {
    btnPer.addEventListener('click', function (e) {
      e.stopPropagation();
      var o = barre.classList.toggle('ouvert');
      btnPer.setAttribute('aria-expanded', o ? 'true' : 'false');
      if (o) { each('.per-perso', function (d) { d.open = true; }); }
    });
  }

  // Fermer les menus ouverts au clic ailleurs ou avec Échap.
  var fermer = function (cible) {
    var feuille = barre && barre.classList.contains('ouvert');
    if (feuille && (!cible || !barre.contains(cible))) {
      barre.classList.remove('ouvert'); feuille = false;
      if (btnPer) { btnPer.setAttribute('aria-expanded', 'false'); }
    }
    each('details.per-perso[open], details.navm-plus[open]', function (d) {
      if (cible && d.contains(cible)) { return; }
      if (feuille && d.classList.contains('per-perso')) { return; } // reste dépliée dans la feuille du téléphone
      d.open = false;
    });
  };
  document.addEventListener('click', function (e) { fermer(e.target); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { fermer(null); } });

  // Tableaux en cartes sur téléphone.
  each('table[data-m]', function (t) {
    if (t.getAttribute('data-m') !== 'cartes') { t.classList.add('t-serree'); return; }
    t.classList.add('t-cartes');
    if (t.getAttribute('data-col') === '3') { t.classList.add('t-c3'); }
    var liste = function (n) { return (t.getAttribute('data-' + n) || '').split(',').filter(Boolean).map(Number); };
    var titre = liste('titre'), fort = liste('fort'), cache = liste('cache'), large = liste('large'), libelles = [], i, r, col;
    for (i = 0; i < t.rows.length; i++) {
      r = t.rows[i];
      if (Array.prototype.every.call(r.cells, function (c) { return c.tagName === 'TH'; })) {
        r.classList.add('t-entete'); col = 1;
        Array.prototype.forEach.call(r.cells, function (c) { libelles[col] = c.textContent.trim(); col += c.colSpan; });
        break;
      }
    }
    for (i = 0; i < t.rows.length; i++) {
      r = t.rows[i];
      if (r.classList.contains('t-entete')) { continue; }
      if (r.cells.length === 1 && r.cells[0].colSpan > 1) { r.classList.add('t-groupe'); continue; }
      var titres = []; col = 1;
      Array.prototype.forEach.call(r.cells, function (c) {
        if (c.colSpan > 1) { c.classList.add(col === 1 ? 'm-titre' : 'm-large'); }
        else {
          c.setAttribute('data-label', libelles[col] || '');
          if (titre.indexOf(col) >= 0) { c.classList.add('m-titre'); titres.push(c); }
          if (fort.indexOf(col) >= 0) { c.classList.add('m-fort'); }
          if (cache.indexOf(col) >= 0) { c.classList.add('m-cache'); }
          if (large.indexOf(col) >= 0) { c.classList.add('m-large'); }
        }
        col += c.colSpan;
      });
      if (r.querySelector(':scope > .m-fort') && (titres.length || r.cells[0].classList.contains('m-titre'))) { r.classList.add('avec-fort'); }
      if (titres.length > 1) { // plusieurs colonnes de titre : un seul titre « a · b » sur téléphone
        var d = document.createElement('td'); d.className = 'm-titre m-seul';
        d.textContent = titres.map(function (x) { return x.textContent.trim(); }).filter(Boolean).join(' · ');
        r.insertBefore(d, r.firstChild);
        titres.forEach(function (x) { x.classList.remove('m-titre'); x.classList.add('m-cache'); });
      }
    }
  });
})();

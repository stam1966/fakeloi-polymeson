/* Φάκελοι Πολυμέσων – δέντρο φακέλων στη βιβλιοθήκη */
(function ($) {
  'use strict';
  var D = window.fakeloiPolymeson;
  if (!D) { return; }

  var tree = D.tree;
  var current = D.current || 0;      // 0 = όλα, -1 = χωρίς φάκελο, >0 = φάκελος
  var sub = false;                   // μαζί με τα αρχεία των υποφακέλων
  var stamp = 0;                     // αλλάζει μετά από κάθε μετακίνηση, ώστε να μη δείχνει παλιά αποτελέσματα
  var panels = [];
  var closed = {};
  var collator = new Intl.Collator('el', { numeric: true, sensitivity: 'base' });
  try { sub = localStorage.getItem('fp-sub') === '1'; } catch (e) { sub = false; }
  if (D.list && current > 0) { sub = D.sub; }
  try { closed = JSON.parse(localStorage.getItem('fp-closed')) || {}; } catch (e) { closed = {}; }

  /* ---------- Βοηθητικά ---------- */
  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) { n.className = cls; }
    if (text !== undefined) { n.textContent = text; }
    return n;
  }
  function button(cls, text, label) {
    var b = el('button', cls, text);
    b.type = 'button';
    if (label) { b.setAttribute('aria-label', label); b.title = label; }
    return b;
  }
  function icon(name) { var i = el('span', 'dashicons dashicons-' + name); i.setAttribute('aria-hidden', 'true'); return i; }
  function folder(id) { return tree.folders.filter(function (f) { return f.id === id; })[0]; }
  function children(id) {
    return tree.folders.filter(function (f) { return f.parent === id; })
      .sort(function (a, b) { return collator.compare(a.name, b.name); });
  }
  function inside(id, ancestor) {
    for (var f = folder(id), n = 0; f && n < 200; f = folder(f.parent), n++) { if (f.id === ancestor) { return true; } }
    return false;
  }
  function countOf(f) {
    if (!sub) { return f.count; }
    return tree.folders.reduce(function (n, x) { return n + (inside(x.id, f.id) ? x.count : 0); }, 0);
  }
  function plain(s) { return s.toLocaleLowerCase('el').normalize('NFD').replace(/[\u0300-\u036f]/g, ''); }
  function filesText(n) { return n === 1 ? '1 αρχείο' : n + ' αρχεία'; }

  function say(text, bad, undo) {
    var box = document.getElementById('fp-toast');
    if (!box) { box = el('div'); box.id = 'fp-toast'; box.setAttribute('role', 'status'); document.body.appendChild(box); }
    box.textContent = text;
    if (undo) {
      var b = button('', 'Αναίρεση');
      b.addEventListener('click', function () { b.disabled = true; undoMove(undo); });
      box.appendChild(b);
    }
    box.className = 'fp-show' + (bad ? ' fp-bad' : '');
    clearTimeout(say.t);
    say.t = setTimeout(function () { box.className = ''; }, undo ? 10000 : bad ? 6000 : 3000);
  }
  // Στην προβολή λίστας η σελίδα ξαναφορτώνει· το μήνυμα εμφανίζεται μετά.
  function sayAfter(text, undo) {
    if (!D.list) { say(text, false, undo); return; }
    try { sessionStorage.setItem('fp-say', JSON.stringify([text, undo || null])); } catch (e) { /* χωρίς μήνυμα */ }
  }
  function undoMove(from) {
    var keys = Object.keys(from);
    (function next() {
      if (!keys.length) { sayAfter('Η μετακίνηση αναιρέθηκε.'); drawAll(); if (D.list || current !== 0) { reloadFiles(); } return; }
      var k = keys.shift();
      post('move', { ids: from[k].join(','), folder: k }).then(next, fail);
    }());
  }

  function post(action, data) {
    return new Promise(function (ok, no) {
      $.post(D.ajax, $.extend({ action: 'fp_' + action, _ajax_nonce: D.nonce }, data)).done(function (r) {
        if (r && r.success) { tree = r.data; ok(r.data); } else { no(r && r.data ? r.data : 'Κάτι πήγε στραβά. Ανανεώστε τη σελίδα.'); }
      }).fail(function (x) {
        no(x.responseJSON && x.responseJSON.data ? x.responseJSON.data : 'Δεν έγινε σύνδεση. Ανανεώστε τη σελίδα και δοκιμάστε ξανά.');
      });
    });
  }
  function fail(m) { say(m, true); }

  function drawAll() {
    panels = panels.filter(function (p) { return !p.gone; });
    panels.forEach(function (p) { p.draw(); });
  }
  function reloadFiles() {
    stamp++;
    panels.forEach(function (p) { p.show(); });
  }
  function select(id) {
    current = id;
    drawAll();
    panels.forEach(function (p) { p.show(); });
  }

  /* ---------- Παράθυρο φακέλου (νέος / μετονομασία / θέση) ---------- */
  function editFolder(id, parent) {
    var f = id ? folder(id) : null;
    var dlg = el('dialog', 'fp-dialog');
    var form = el('form');
    var name = el('input');
    var where = el('select');
    var error = el('p', 'fp-error');
    error.setAttribute('role', 'alert');
    name.type = 'text'; name.required = true; name.maxLength = 190; name.id = 'fp-name'; name.value = f ? f.name : '';
    where.id = 'fp-parent';
    where.appendChild(new Option('— Πρώτο επίπεδο —', 0));
    (function add(pid, depth) {
      children(pid).forEach(function (c) {
        if (id && c.id === id) { return; }
        where.appendChild(new Option(new Array(depth + 1).join('\u00a0\u00a0\u00a0') + c.name, c.id));
        add(c.id, depth + 1);
      });
    }(0, 0));
    where.value = f ? f.parent : parent;

    form.appendChild(el('h2', '', f ? 'Επεξεργασία φακέλου' : 'Νέος φάκελος'));
    var l1 = el('label', '', 'Όνομα'); l1.htmlFor = name.id; form.appendChild(l1); form.appendChild(name);
    var l2 = el('label', '', 'Μέσα στον φάκελο'); l2.htmlFor = where.id; form.appendChild(l2); form.appendChild(where);
    form.appendChild(error);
    var row = el('p', 'fp-actions');
    var cancel = button('button', 'Άκυρο');
    var ok = el('button', 'button button-primary', f ? 'Αποθήκευση' : 'Δημιουργία'); ok.type = 'submit';
    row.appendChild(ok); row.appendChild(cancel); form.appendChild(row);
    dlg.appendChild(form); document.body.appendChild(dlg);

    cancel.addEventListener('click', function () { dlg.close(); });
    dlg.addEventListener('close', function () { dlg.remove(); });
    // Τα πλήκτρα να μη φτάνουν στο παράθυρο πολυμέσων που ίσως είναι από κάτω.
    dlg.addEventListener('keydown', function (e) { e.stopPropagation(); });
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      ok.disabled = true; error.textContent = '';
      post('save', { id: id || 0, name: name.value, parent: where.value }).then(function (r) {
        delete closed[+where.value];
        dlg.close();
        if (f) { drawAll(); } else { select(r.id); }
        say(f ? 'Ο φάκελος αποθηκεύτηκε.' : 'Ο φάκελος δημιουργήθηκε.');
      }, function (m) { ok.disabled = false; error.textContent = m; });
    });
    dlg.showModal();
    name.focus(); name.select();
  }

  function removeFolder(id) {
    var f = folder(id);
    if (!f || !window.confirm('Διαγραφή του φακέλου «' + f.name + '»;\n\nΤα αρχεία του ΔΕΝ διαγράφονται: πηγαίνουν στο «Χωρίς φάκελο». Οι υποφάκελοι ανεβαίνουν ένα επίπεδο.')) { return; }
    post('delete', { id: id }).then(function () {
      if (current === id) { current = 0; }
      drawAll(); reloadFiles(); say('Ο φάκελος διαγράφηκε.');
    }, fail);
  }

  function moveFiles(ids, target, panel) {
    if (!ids.length) { return; }
    post('move', { ids: ids.join(','), folder: Math.max(0, target) }).then(function (r) {
      drawAll();
      sayAfter((r.moved === 1 ? 'Μετακινήθηκε ' : 'Μετακινήθηκαν ') + filesText(r.moved) + ' → ' + (target > 0 ? folder(target).name : 'Χωρίς φάκελο'), r.from);
      if (panel && panel.moved) { panel.moved(); }
      if (D.list || current !== 0) { reloadFiles(); }
    }, fail);
  }

  function moveFolder(id, target) {
    var f = folder(id);
    target = Math.max(0, target);
    if (!f || f.parent === target || inside(target, id)) { return; }
    post('save', { id: id, name: f.name, parent: target }).then(function () {
      delete closed[target]; drawAll(); say('Ο φάκελος μετακινήθηκε.');
    }, fail);
  }

  /* ---------- Μενού «⋯» ---------- */
  function closeMenu() { var m = document.querySelector('.fp-menu'); if (m) { m.remove(); } }
  function openMenu(btn, id, panel) {
    var again = btn.getAttribute('aria-expanded') === 'true';
    closeMenu();
    document.querySelectorAll('.fp-more[aria-expanded]').forEach(function (b) { b.removeAttribute('aria-expanded'); });
    if (again) { return; }
    var menu = el('div', 'fp-menu');
    var picked = panel.selected();
    function item(text, run, cls) {
      var b = button(cls || '', text);
      b.addEventListener('click', function () { closeMenu(); btn.removeAttribute('aria-expanded'); btn.focus(); run(); });
      menu.appendChild(b);
    }
    if (id > 0) { item('Προσθήκη αρχείων εδώ', function () { panel.addFiles(id); }); }
    if (picked.length) { item('Μετακίνηση επιλεγμένων εδώ (' + picked.length + ')', function () { moveFiles(picked, id, panel); }); }
    if (D.manage && id > 0) {
      item('Νέος υποφάκελος', function () { editFolder(0, id); });
      item('Μετονομασία / αλλαγή θέσης', function () { editFolder(id); });
      item('Διαγραφή φακέλου', function () { removeFolder(id); }, 'fp-danger');
    }
    if (!menu.children.length) { menu.appendChild(el('p', '', 'Επιλέξτε πρώτα αρχεία για να τα μετακινήσετε εδώ.')); }
    document.body.appendChild(menu);
    var r = btn.getBoundingClientRect();
    menu.style.left = Math.max(8, Math.min(r.left, window.innerWidth - menu.offsetWidth - 8)) + 'px';
    menu.style.top = (r.bottom + menu.offsetHeight + 8 > window.innerHeight ? r.top - menu.offsetHeight : r.bottom) + 'px';
    btn.setAttribute('aria-expanded', 'true');
    if (menu.querySelector('button')) { menu.querySelector('button').focus(); }
  }
  document.addEventListener('mousedown', function (e) { if (!e.target.closest('.fp-menu, .fp-more')) { closeMenu(); } });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && document.querySelector('.fp-menu')) {
      e.stopPropagation(); closeMenu();
      var b = document.querySelector('.fp-more[aria-expanded]'); if (b) { b.removeAttribute('aria-expanded'); b.focus(); }
    }
  }, true);
  window.addEventListener('scroll', closeMenu, true);

  /* ---------- Το πλαίσιο ---------- */
  function Panel(opts) {
    var self = this;
    this.addFiles = opts.addFiles; this.selected = opts.selected; this.show = opts.show; this.moved = opts.moved;
    this.el = el('div', 'fp-panel');
    this.el.setAttribute('role', 'region'); this.el.setAttribute('aria-label', 'Φάκελοι πολυμέσων');

    this.toggle = button('button fp-toggle', '');
    this.toggle.setAttribute('aria-expanded', 'false');
    this.toggle.addEventListener('click', function () {
      self.toggle.setAttribute('aria-expanded', String(self.el.classList.toggle('fp-open')));
    });
    this.el.appendChild(this.toggle);

    this.body = el('div', 'fp-body');
    var head = el('div', 'fp-head');
    head.appendChild(el('strong', '', 'Φάκελοι'));
    if (D.manage) {
      var add = button('button button-small', 'Νέος φάκελος');
      add.addEventListener('click', function () { editFolder(0, Math.max(0, current)); });
      head.appendChild(add);
    }
    this.body.appendChild(head);
    var up = button('button button-primary fp-add', 'Προσθήκη αρχείων');
    up.addEventListener('click', function () { self.addFiles(Math.max(0, current)); });
    this.body.appendChild(up);
    this.search = el('input', 'fp-search');
    this.search.type = 'search'; this.search.placeholder = 'Αναζήτηση φακέλου'; this.search.setAttribute('aria-label', 'Αναζήτηση φακέλου');
    this.search.addEventListener('input', function () { self.draw(); });
    this.search.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); } e.stopPropagation(); });
    this.body.appendChild(this.search);
    this.tree = el('div', 'fp-tree');
    this.body.appendChild(this.tree);

    if (opts.sort) {
      var lab = el('label', 'fp-sort', 'Ταξινόμηση αρχείων');
      var s = el('select');
      [['date DESC', 'Νεότερα πρώτα'], ['date ASC', 'Παλαιότερα πρώτα'], ['title ASC', 'Τίτλος Α–Ω'], ['title DESC', 'Τίτλος Ω–Α']].forEach(function (o) { s.appendChild(new Option(o[1], o[0])); });
      s.addEventListener('change', function () { var v = s.value.split(' '); opts.sort(v[0], v[1]); });
      lab.appendChild(s); this.body.appendChild(lab);
    }
    var box = el('label', 'fp-sub');
    this.subBox = el('input'); this.subBox.type = 'checkbox';
    this.subBox.addEventListener('change', function () {
      sub = this.checked;
      try { localStorage.setItem('fp-sub', sub ? '1' : '0'); } catch (e) { /* δεν πειράζει */ }
      drawAll();
      if (current > 0) { reloadFiles(); }
    });
    box.appendChild(this.subBox); box.appendChild(document.createTextNode(' Μαζί και τα αρχεία των υποφακέλων'));
    this.body.appendChild(box);

    var help = el('details', 'fp-help');
    help.open = !tree.folders.length;
    help.appendChild(el('summary', '', 'Πώς λειτουργεί;'));
    var tips = el('ul');
    ['Σύρετε ένα αρχείο πάνω σε φάκελο για να το βάλετε μέσα.',
      'Για πολλά μαζί: επιλέξτε τα και πατήστε «⋯» δίπλα στον φάκελο.',
      '«Προσθήκη αρχείων»: ό,τι ανεβάζετε μπαίνει στον φάκελο που έχετε ανοιχτό.',
      'Οι σελίδες δεν επηρεάζονται: οι διευθύνσεις των αρχείων μένουν ίδιες.'].forEach(function (t) { tips.appendChild(el('li', '', t)); });
    help.appendChild(tips);
    this.body.appendChild(help);
    this.el.appendChild(this.body);
    this.el.addEventListener('mousedown', function (e) {
      var row = e.target.closest('.fp-row');
      if (row && D.manage && +row.dataset.id > 0 && !e.target.closest('.fp-more, .fp-arrow')) { startDrag(e, 'folder', [+row.dataset.id], self); }
    });
    panels.push(this);
    this.draw();
  }

  Panel.prototype.row = function (id, name, count, kids, open) {
    var self = this;
    var row = el('div', 'fp-row' + (id === current ? ' fp-current' : ''));
    row.dataset.id = id;
    if (kids) {
      var arrow = button('fp-arrow', '', (open ? 'Σύμπτυξη: ' : 'Ανάπτυξη: ') + name);
      arrow.setAttribute('aria-expanded', String(open));
      arrow.appendChild(icon(open ? 'arrow-down' : 'arrow-right'));
      arrow.addEventListener('click', function () { self.fold(id, open); });
      row.appendChild(arrow);
    } else { row.appendChild(el('span', 'fp-arrow')); }
    var main = button('fp-name', '');
    main.appendChild(icon(id === 0 ? 'admin-media' : id === -1 ? 'portfolio' : id === current ? 'open-folder' : 'category'));
    main.appendChild(el('span', 'fp-text', name));
    var c = el('span', 'fp-count', String(count)); c.setAttribute('aria-label', filesText(count)); main.appendChild(c);
    main.title = name;
    if (id === current) { main.setAttribute('aria-current', 'true'); }
    main.addEventListener('click', function () { self.focusId = id; select(id); });
    row.appendChild(main);
    if (id !== 0) {
      var more = button('fp-more', '⋯', 'Ενέργειες: ' + name);
      more.addEventListener('click', function () { openMenu(more, id, self); });
      row.appendChild(more);
    } else { row.appendChild(el('span', 'fp-more')); }
    return row;
  };

  Panel.prototype.fold = function (id, close) {
    if (close) { closed[id] = 1; } else { delete closed[id]; }
    try { localStorage.setItem('fp-closed', JSON.stringify(closed)); } catch (e) { /* δεν πειράζει */ }
    drawAll();
    var a = this.tree.querySelector('.fp-row[data-id="' + id + '"] .fp-arrow'); if (a) { a.focus(); }
  };

  Panel.prototype.draw = function () {
    var self = this;
    this.subBox.checked = sub;
    var find = plain(this.search.value.trim());
    var keep = null;
    if (find) {
      keep = {};
      tree.folders.forEach(function (f) {
        if (plain(f.name).indexOf(find) < 0) { return; }
        for (var x = f, n = 0; x && n < 200; x = folder(x.parent), n++) { keep[x.id] = 1; }
      });
    }
    var hadFocus = this.tree.contains(document.activeElement);
    var top = this.tree.scrollTop;
    this.tree.textContent = '';
    if (!find) {
      this.tree.appendChild(this.row(0, 'Όλα τα αρχεία', tree.total));
      this.tree.appendChild(this.row(-1, 'Χωρίς φάκελο', tree.none));
    }
    (function level(parent, host) {
      var list = children(parent).filter(function (f) { return !keep || keep[f.id]; });
      if (!list.length) { return; }
      var ul = el('ul');
      list.forEach(function (f) {
        var li = el('li');
        var kids = children(f.id).length > 0;
        var open = kids && (!!keep || !closed[f.id]);
        li.appendChild(self.row(f.id, f.name, countOf(f), kids, open));
        if (open) { level(f.id, li); }
        ul.appendChild(li);
      });
      host.appendChild(ul);
    }(0, this.tree));
    if (find && !Object.keys(keep).length) { this.tree.appendChild(el('p', 'fp-empty', 'Δεν βρέθηκε φάκελος.')); }
    if (!find && !tree.folders.length) { this.tree.appendChild(el('p', 'fp-empty', 'Δεν υπάρχουν ακόμη φάκελοι.')); }
    this.tree.scrollTop = top;
    if (hadFocus) { var b = this.tree.querySelector('.fp-current .fp-name'); if (b) { b.focus({ preventScroll: true }); } }

    var name = current === 0 ? 'Όλα τα αρχεία' : current === -1 ? 'Χωρίς φάκελο' : (folder(current) || { name: '' }).name;
    this.toggle.textContent = 'Φάκελος: ' + name + ' ▾';
    if (this.picker) { this.picker(); }
  };

  /* ---------- Μεταφορά και απόθεση με το ποντίκι ---------- */
  var drag = null;
  function startDrag(e, type, ids, panel) {
    if (e.button !== 0 || !ids.length) { return; }
    drag = { type: type, ids: ids, panel: panel, x: e.clientX, y: e.clientY, on: false };
  }
  function allowed(id) {
    if (drag.type === 'files') { return id !== 0; }
    return id !== -1 && !inside(id, drag.ids[0]);
  }
  function endDrag() {
    if (drag && drag.ghost) { drag.ghost.remove(); }
    if (drag) { clearTimeout(drag.timer); }
    document.querySelectorAll('.fp-over').forEach(function (n) { n.classList.remove('fp-over'); });
    document.body.classList.remove('fp-dragging');
    drag = null;
  }
  document.addEventListener('mousemove', function (e) {
    if (!drag) { return; }
    if (!drag.on) {
      if (Math.abs(e.clientX - drag.x) + Math.abs(e.clientY - drag.y) < 8) { return; }
      drag.on = true;
      drag.ghost = el('div', 'fp-ghost', drag.type === 'files' ? filesText(drag.ids.length) : (folder(drag.ids[0]) || {}).name);
      document.body.appendChild(drag.ghost);
      document.body.classList.add('fp-dragging');
      if (window.getSelection) { window.getSelection().removeAllRanges(); }
    }
    e.preventDefault();
    drag.ghost.style.transform = 'translate(' + (e.clientX + 12) + 'px,' + (e.clientY + 12) + 'px)';
    var hit = document.elementFromPoint(e.clientX, e.clientY);
    var row = hit && hit.closest('.fp-row');
    if (row !== drag.row) {
      if (drag.row) { drag.row.classList.remove('fp-over'); }
      clearTimeout(drag.timer);
      drag.row = row && allowed(+row.dataset.id) ? row : null;
      if (drag.row) {
        drag.row.classList.add('fp-over');
        var id = +row.dataset.id;
        if (closed[id]) { drag.timer = setTimeout(function () { delete closed[id]; if (drag) { drag.row = null; } drawAll(); }, 700); }
      }
    }
  });
  document.addEventListener('mouseup', function () {
    if (!drag) { return; }
    var d = drag;
    var target = d.on && d.row ? +d.row.dataset.id : null;
    var moved = d.on;
    endDrag();
    if (!moved) { return; }
    // Το κλικ που ακολουθεί την απόθεση να μην ανοίξει ή επιλέξει κάτι.
    var stop = function (ev) { ev.stopPropagation(); ev.preventDefault(); };
    document.addEventListener('click', stop, true);
    setTimeout(function () { document.removeEventListener('click', stop, true); }, 0);
    if (target === null) { return; }
    if (d.type === 'files') { moveFiles(d.ids, target, d.panel); } else { moveFolder(d.ids[0], target); }
  });
  document.addEventListener('keydown', function (e) { if (drag && drag.on && e.key === 'Escape') { e.stopPropagation(); endDrag(); } }, true);

  /* ---------- Προβολή λίστας ---------- */
  function listMode() {
    var form = document.getElementById('posts-filter');
    if (!form) { return; }
    function checked() { return $('#the-list input[name="media[]"]:checked').map(function () { return +this.value; }).get(); }
    var panel = new Panel({
      selected: checked,
      addFiles: function (id) { window.location.assign(D.upload + (id ? '?fp_folder=' + id : '')); },
      show: function () {
        var u = new URL(window.location.href);
        ['paged', 'fp_folder', 'trashed', 'untrashed', 'deleted', 'ids', '_wpnonce', '_wp_http_referer', 'action', 'action2'].forEach(function (k) { u.searchParams.delete(k); });
        if (current) { u.searchParams.set('fp_folder', current); }
        u.searchParams.delete('fp_sub');
        if (sub && current > 0) { u.searchParams.set('fp_sub', 1); }
        window.location.assign(u.toString());
      }
    });
    try {
      var m = JSON.parse(sessionStorage.getItem('fp-say'));
      sessionStorage.removeItem('fp-say');
      if (m) { say(m[0], false, m[1]); }
    } catch (e) { /* χωρίς μήνυμα */ }
    var wrap = el('div', 'fp-list');
    form.parentNode.insertBefore(wrap, form);
    wrap.appendChild(panel.el); wrap.appendChild(form);
    $('#the-list').on('mousedown', 'tr', function (e) {
      if ($(e.target).closest('input, button, .row-actions, .check-column').length) { return; }
      var id = +(this.id || '').replace('post-', '');
      var all = checked();
      startDrag(e, 'files', all.indexOf(id) >= 0 ? all : [id], panel);
    }).on('dragstart', function (e) { e.preventDefault(); });
  }

  /* ---------- Προβολή πλέγματος και παράθυρο επιλογής ---------- */
  function mediaMode() {
    var Browser = wp.media.view.AttachmentsBrowser;
    var init = Browser.prototype.initialize;
    Browser.prototype.initialize = function () {
      init.apply(this, arguments);
      var props = this.collection && this.collection.props;
      if (!props || !props.get('query')) { return; }
      attach(this, props);
    };

    function attach(browser, props) {
      function selection() { return browser.options.selection || browser.controller.state().get('selection'); }
      var grid = browser.controller.isModeActive && browser.controller.isModeActive('grid');
      // Ανοίγει την επιλογή αρχείων και τα δίνει στον κανονικό μηχανισμό μεταφόρτωσης του WordPress.
      function addFiles(id) {
        var view = browser.controller.uploader;
        var engine = view && view.uploader && view.uploader.uploader;
        if (!engine || !engine.addFile) { window.location.assign(D.upload + (id ? '?fp_folder=' + id : '')); return; }
        var input = el('input');
        input.type = 'file'; input.multiple = !(engine.settings && engine.settings.multi_selection === false);
        input.style.display = 'none';
        input.addEventListener('change', function () {
          if (current !== id && !(id === 0 && current === -1)) { select(id); }
          Array.prototype.forEach.call(input.files, function (f) { engine.addFile(f); });
          input.remove();
        });
        input.addEventListener('cancel', function () { input.remove(); });
        document.body.appendChild(input);
        input.click();
      }
      var panel = new Panel({
        addFiles: addFiles,
        selected: function () { return selection() ? selection().pluck('id').filter(Boolean) : []; },
        show: function () { props.set(current ? { fp_folder: current, fp_stamp: stamp, fp_sub: sub && current > 0 ? 1 : null } : { fp_folder: null, fp_stamp: null, fp_sub: null }); },
        sort: function (by, order) { props.set({ orderby: by, order: order }); },
        moved: function () { if (grid && selection()) { selection().reset(); } }
      });
      var View = wp.media.View.extend({
        dispose: function () { panel.gone = true; return wp.media.View.prototype.dispose.apply(this, arguments); }
      });
      browser.views.add(new View({ el: panel.el, controller: browser.controller }), { at: 0 });
      browser.$el.addClass('fp-has');

      // Σε στενή οθόνη, μέσα στο παράθυρο επιλογής, μια απλή λίστα αντί για το δέντρο.
      if (!grid) {
        var pick = el('select', 'attachment-filters fp-pick');
        pick.setAttribute('aria-label', 'Φάκελος');
        panel.picker = function () {
          pick.textContent = '';
          pick.appendChild(new Option('Όλα τα αρχεία', 0));
          pick.appendChild(new Option('Χωρίς φάκελο', -1));
          (function add(pid, depth) {
            children(pid).forEach(function (c) { pick.appendChild(new Option(new Array(depth + 1).join('\u00a0\u00a0') + c.name, c.id)); add(c.id, depth + 1); });
          }(0, 0));
          pick.value = current;
        };
        panel.picker();
        pick.addEventListener('change', function () { select(+pick.value); });
        browser.toolbar.set('fpPick', new wp.media.View({ el: pick, controller: browser.controller, priority: -70 }));
      }
      if (current) { panel.show(); }

      browser.$el.on('mousedown', '.attachments .attachment', function (e) {
        if ($(e.target).closest('.check, input, textarea').length) { return; }
        var id = +$(this).data('id');
        var all = panel.selected();
        if (id) { startDrag(e, 'files', all.length > 1 && all.indexOf(id) >= 0 ? all : [id], panel); }
      }).on('dragstart', '.attachments', function (e) { e.preventDefault(); });
    }

    // Τα νέα αρχεία μπαίνουν στον ανοιχτό φάκελο.
    if (wp.Uploader) {
      var upInit = wp.Uploader.prototype.init;
      wp.Uploader.prototype.init = function () {
        upInit.apply(this, arguments);
        this.uploader.bind('BeforeUpload', function (up) { up.settings.multipart_params.fp_folder = current > 0 ? current : ''; });
      };
      wp.Uploader.queue.on('reset', function () {
        if (current > 0 && folder(current)) { say('Τα νέα αρχεία μπήκαν στον φάκελο «' + folder(current).name + '».'); }
        refresh();
      });
    }
    // Το WordPress 7 ανεβάζει τα αρχεία με REST αντί για το παλιό async-upload.
    if (wp.apiFetch) {
      wp.apiFetch.use(function (options, next) {
        var path = decodeURIComponent(String(options.path || options.url || ''));
        if (current > 0 && String(options.method).toUpperCase() === 'POST' && options.body instanceof FormData &&
            /\/wp\/v2\/media\/?([?&]|$)/.test(path) && $('.media-frame:visible').length) {
          options.body.append('fp_folder', current);
        }
        return next(options);
      });
    }
    // Αλλαγή φακέλου από τα στοιχεία του αρχείου, ή διαγραφή αρχείου.
    $(document).ajaxSuccess(function (e, xhr, s) {
      if (typeof s.data === 'string' && /(^|&)action=(save-attachment-compat|delete-post)(&|$)/.test(s.data)) { refresh(); }
    });
    var wait = 0;
    function refresh() {
      clearTimeout(wait);
      wait = setTimeout(function () { post('tree').then(function () { drawAll(); if (current) { reloadFiles(); } }, function () { /* μένουν οι παλιοί αριθμοί */ }); }, 300);
    }
  }

  if (D.list) { $(listMode); }
  if (window.wp && wp.media && wp.media.view && wp.media.view.AttachmentsBrowser) { mediaMode(); }
}(jQuery));

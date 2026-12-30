(function () {
  'use strict';
  var boot = window.DNSREPORT, root = document.getElementById('dnsreport');
  var $ = function (id) { return document.getElementById(id); };
  var LABEL = { ok: 'OK', proxied: 'Cloudflare', warning: 'Warning', error: 'Problem', expired: 'Expired', unknown: 'No answer' };
  var STATUSES = ['expired', 'error', 'warning', 'unknown', 'proxied', 'ok']; // most urgent first
  var TYPE = { main: 'Main domain', addon: 'Addon domain', subdomain: 'Subdomain' };
  var PAGE = 200;
  var state = { reports: [], report: null, id: '', filter: '', q: '', shown: PAGE, job: null };
  var inline = false;

  // --- requests -----------------------------------------------------------
  function send(params) {
    var body = new FormData();
    body.append('csrf', boot.csrf);
    Object.keys(params).forEach(function (k) {
      [].concat(params[k]).forEach(function (v) { body.append(Array.isArray(params[k]) ? k + '[]' : k, v); });
    });
    if (inline) body.append('dnsreport_inline', '1');
    return fetch(inline ? 'index.php?module=dnsreport' : 'loader_ajax.php?ajax=dnsreport', {
      method: 'POST', body: body, credentials: 'same-origin'
    }).then(function (r) { return r.text(); }).then(function (text) {
      var m = inline && text.match(/<!--DNSREPORT:([A-Za-z0-9+\/=]+):DNSREPORT-->/);
      if (m) text = new TextDecoder().decode(Uint8Array.from(atob(m[1]), function (c) { return c.charCodeAt(0); }));
      try { return JSON.parse(text); } catch (e) { return null; }
    });
  }
  function call(params) {
    return send(params).then(function (r) {
      if (!r) throw new Error('The panel did not answer as expected. Reload the page and sign in again if needed.');
      if (!r.ok) throw new Error(r.error);
      return r;
    });
  }

  // --- helpers ------------------------------------------------------------
  function el(tag, cls, text) {
    var e = document.createElement(tag);
    if (cls) e.className = cls;
    if (text !== undefined) e.textContent = text;
    return e;
  }
  function msg(text, bad) {
    var m = $('dr-msg');
    m.hidden = !text;
    m.textContent = text || '';
    m.classList.toggle('bad', !!bad);
    if (text) m.scrollIntoView({ block: 'nearest' });
  }
  function fail(e) { msg(e.message, true); }
  function date(ts) { return new Date(ts * 1000).toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' }); }
  function day(ymd) { return new Date(ymd + 'T00:00:00Z').toLocaleDateString([], { dateStyle: 'medium', timeZone: 'UTC' }); }
  function plural(n, w) { return n.toLocaleString() + ' ' + w + (n === 1 ? '' : 's'); }

  function show(view) {
    root.querySelectorAll('[data-view]').forEach(function (s) { s.hidden = s.dataset.view !== view; });
    root.querySelectorAll('[data-tab]').forEach(function (b) {
      b.setAttribute('aria-selected', b.dataset.tab === (view === 'report' ? 'reports' : view));
    });
    msg('');
  }

  // --- report lists -------------------------------------------------------
  function list(target, items) {
    target.textContent = '';
    if (!items.length) {
      target.appendChild(el('div', 'dr-empty', 'No reports yet. Run a DNS check to create the first one.'));
      return;
    }
    items.forEach(function (r) {
      var row = el('div', 'dr-item'), info = el('div'), pills = el('div', 'dr-pills'), acts = el('div', 'dr-actions');
      info.appendChild(el('b', '', date(r.created)));
      info.appendChild(el('small', '', plural(r.summary.total, 'domain') + ' checked'));
      STATUSES.forEach(function (s) {
        if (r.summary[s]) pills.appendChild(el('span', 'dr-pill s-' + s, LABEL[s] + ' ' + r.summary[s]));
      });
      var open = el('button', 'dr-btn dr-line', 'View'), del = el('button', 'dr-btn dr-line', 'Delete');
      open.type = del.type = 'button';
      open.onclick = function () { openReport(r.id); };
      del.onclick = function () {
        if (!confirm('Delete the report from ' + date(r.created) + '?')) return;
        call({ do: 'delete', id: r.id }).then(function (x) { setReports(x.reports); }).catch(fail);
      };
      acts.appendChild(open); acts.appendChild(del);
      row.appendChild(info); row.appendChild(pills); row.appendChild(acts);
      target.appendChild(row);
    });
  }
  function setReports(items) {
    state.reports = items;
    list($('dr-recent'), items.slice(0, 5));
    list($('dr-all'), items);
  }

  // --- one report ---------------------------------------------------------
  function openReport(id) {
    return call({ do: 'report', id: id }).then(function (r) {
      r.report.rows.sort(function (a, b) { return STATUSES.indexOf(a.status) - STATUSES.indexOf(b.status); });
      state.report = r.report; state.id = id; state.filter = ''; state.q = ''; state.shown = PAGE;
      $('dr-q').value = '';
      $('dr-rtitle').textContent = 'Report from ' + date(r.report.created);
      show('report');
      filters(); rows();
    }).catch(fail);
  }
  function filters() {
    var box = $('dr-filters'), s = state.report.summary;
    box.textContent = '';
    [['', 'All domains', s.total]].concat(STATUSES.map(function (k) {
      return [k, LABEL[k], s[k] || 0];
    })).forEach(function (f) {
      var b = el('button');
      b.type = 'button';
      b.appendChild(el('b', '', f[2].toLocaleString()));
      b.appendChild(document.createTextNode(f[1]));
      b.setAttribute('aria-pressed', state.filter === f[0]);
      b.onclick = function () {
        state.filter = f[0]; state.shown = PAGE;
        box.querySelectorAll('button').forEach(function (x) { x.setAttribute('aria-pressed', x === b); });
        rows();
      };
      box.appendChild(b);
    });
  }
  function rows() {
    var body = $('dr-rows'), q = state.q.toLowerCase();
    var hits = state.report.rows.filter(function (r) {
      return (!state.filter || r.status === state.filter) &&
        (!q || [r.domain, r.username, r.reseller, r.ip].concat(r.a, r.aaaa, r.ns, r.mx).join(' ').toLowerCase().indexOf(q) !== -1);
    });
    body.textContent = '';
    hits.slice(0, state.shown).forEach(function (r) {
      var tr = el('tr'), c = [0, 1, 2, 3, 4, 5].map(function () { return tr.appendChild(el('td')); });
      c[0].appendChild(el('span', 'dr-pill s-' + r.status, LABEL[r.status]));
      var a = el('a', '', r.domain);
      a.href = 'http://' + encodeURI(r.domain) + '/'; a.target = '_blank'; a.rel = 'noopener noreferrer';
      c[1].appendChild(a);
      c[1].appendChild(el('small', '', TYPE[r.type] || r.type));
      if (state.report.expiry && r.type !== 'subdomain' && r.status !== 'expired') {
        c[1].appendChild(el('small', '', r.expires ? 'Expires ' + day(r.expires) : 'Expiry date not available'));
      }
      c[2].appendChild(document.createTextNode(r.username));
      if (r.reseller) c[2].appendChild(el('small', '', r.reseller === 'Reseller' ? 'Reseller account' : 'Reseller: ' + r.reseller));
      c[3].appendChild(el('span', 'dr-mono', r.ip || 'Not set'));
      r.a.concat(r.aaaa).forEach(function (ip) { c[4].appendChild(el('div', 'dr-mono', ip)); });
      if (r.note) c[4].appendChild(el('small', '', r.note));
      if (r.ns.length) c[5].appendChild(el('small', '', 'NS: ' + r.ns.join(', ')));
      if (r.mx.length) c[5].appendChild(el('small', '', 'MX: ' + r.mx.join(', ')));
      body.appendChild(tr);
    });
    if (!hits.length) {
      var t = body.appendChild(el('tr')).appendChild(el('td', 'dr-empty', 'No domains match.'));
      t.colSpan = 6;
    }
    $('dr-more').hidden = hits.length <= state.shown;
  }

  // --- running a check ----------------------------------------------------
  function busy(on) {
    $('dr-run').hidden = on;
    $('dr-progress').hidden = !on;
  }
  function progress(done, total, text) {
    $('dr-fill').style.width = (total ? Math.round(done / total * 100) : 0) + '%';
    $('dr-ptext').textContent = text;
  }
  function step(job) {
    if (state.job !== job) return;
    return call({ do: 'step', job: job }).then(function (r) {
      if (state.job !== job) return;
      if (r.finished) {
        state.job = null;
        busy(false);
        call({ do: 'reports' }).then(function (x) { setReports(x.reports); }).catch(fail);
        return openReport(r.report);
      }
      progress(r.done, r.total, r.done + ' of ' + plural(r.total, 'account') + ', ' + plural(r.domains, 'domain') + ' checked' +
        (r.wait ? '. Waiting ' + r.wait + 's for the API rate limit' : ''));
      return new Promise(function (ok) { setTimeout(ok, r.wait * 1000); }).then(function () { return step(job); });
    });
  }
  function stop(e) {
    state.job = null;
    busy(false);
    if (e) fail(e);
  }
  $('dr-form').addEventListener('submit', function (ev) {
    ev.preventDefault();
    var types = [].map.call(this.querySelectorAll('.dr-choices input:checked'), function (i) { return i.value; });
    if (!types.length) return msg('Choose at least one kind of domain.', true);
    msg('');
    busy(true);
    progress(0, 1, 'Reading the accounts…');
    call({ do: 'start', types: types, expiry: this.elements.expiry.checked ? '1' : '0' }).then(function (r) { state.job = r.job; return step(r.job); }).catch(stop);
  });
  $('dr-cancel').onclick = function () {
    var job = state.job;
    stop();
    if (job) call({ do: 'cancel', job: job }).catch(function () {});
  };

  // --- settings -----------------------------------------------------------
  function fill(s) {
    var f = $('dr-settings');
    boot.settings = s;
    ['host', 'port', 'resolvers', 'extra_ips'].forEach(function (k) { f.elements[k].value = s[k]; });
    f.elements.token.value = '';
    f.elements.token.placeholder = s.token_set ? 'Saved (' + s.token_hint + '). Leave empty to keep it.' : 'cwp2_…';
    $('dr-connect').hidden = s.token_set;
    $('dr-run').disabled = !s.token_set;
    $('dr-test').disabled = !s.token_set;
  }
  $('dr-settings').addEventListener('submit', function (ev) {
    ev.preventDefault();
    var p = { do: 'settings' };
    ['host', 'port', 'token', 'resolvers', 'extra_ips'].forEach(function (k) { p[k] = ev.target.elements[k].value; });
    call(p).then(function (r) { fill(r.settings); msg('Settings saved.'); }).catch(fail);
  });
  $('dr-test').onclick = function () {
    msg('Testing the saved connection…');
    call({ do: 'test' }).then(function (r) {
      msg('Connected to ' + r.server + ', CWP ' + r.version + ', ' + plural(r.accounts, 'account') + '. ' +
        (r.expires ? 'The token is valid until ' + date(r.expires) + '.' : 'The token has no end date.') +
        (r.owner && r.owner !== 'root' ? ' It belongs to the reseller ' + r.owner + ', so only that reseller’s accounts are checked.' : ''));
    }).catch(fail);
  };

  // --- updates ------------------------------------------------------------
  var update = null, checkedAt = 0, HOUR = 3600000;
  function checkUpdate(force) {
    checkedAt = Date.now();
    return call({ do: 'update_check', force: force ? '1' : '0' }).then(function (r) {
      update = r;
      $('dr-update').hidden = !r.available;
      $('dr-uver').textContent = 'Version ' + r.latest;
      return r;
    });
  }
  // Once an hour while the page is open, and when returning to the tab after longer than that.
  function autoCheck() {
    if (!document.hidden && !$('dr-update').disabled && Date.now() - checkedAt > HOUR) checkUpdate(false).catch(function () {});
  }
  setInterval(autoCheck, 60000);
  document.addEventListener('visibilitychange', autoCheck);
  $('dr-ucheck').onclick = function () {
    var b = this;
    b.disabled = true;
    msg('Checking GitHub…');
    checkUpdate(true).then(function (r) {
      if (r.error) msg(r.error, true);
      else msg(r.available ? 'Version ' + r.latest + ' is available. Click Update Available to install it.' : 'You have the latest version.');
    }).catch(fail).then(function () { b.disabled = false; });
  };
  $('dr-update').onclick = function () {
    if (state.job) return msg('A DNS check is running. Update when it has finished.', true);
    if (!confirm('Install version ' + update.latest + '?' + (update.changes ? '\n\nWhat is new:\n' + update.changes : ''))) return;
    var b = this, label = $('dr-utext').textContent;
    b.disabled = $('dr-run').disabled = true;
    $('dr-utext').textContent = 'Updating…';
    msg('');
    call({ do: 'update_apply' }).then(function (r) {
      $('dr-utext').textContent = 'Updated';
      msg('Version ' + r.version + ' is installed. Reloading…');
      setTimeout(function () { location.href = 'index.php?module=dnsreport'; }, 1500);
    }).catch(function (e) {
      b.disabled = false;
      $('dr-run').disabled = !boot.settings.token_set;
      $('dr-utext').textContent = label;
      fail(e);
    });
  };

  // --- start --------------------------------------------------------------
  root.querySelectorAll('[data-tab],[data-go]').forEach(function (b) {
    b.addEventListener('click', function () { show(b.dataset.tab || b.dataset.go); });
  });
  $('dr-q').addEventListener('input', function () { state.q = this.value.trim(); state.shown = PAGE; rows(); });
  $('dr-more').onclick = function () { state.shown += PAGE; rows(); };
  $('dr-csv').onclick = function () {
    call({ do: 'csv', id: state.id }).then(function (r) {
      var a = el('a'), url = URL.createObjectURL(new Blob([r.csv], { type: 'text/csv' }));
      a.href = url; a.download = r.name;
      document.body.appendChild(a); a.click(); a.remove();
      setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
    }).catch(fail);
  };
  fill(boot.settings);
  setReports([]);
  show('check');
  send({ do: 'ping' }).then(function (r) {
    if (!r) { inline = true; return call({ do: 'ping' }); }
    if (!r.ok) throw new Error(r.error);
    return r;
  }).then(function (r) {
    setReports(r.reports);
    checkUpdate(false).catch(function () {}); // quiet: only a click on the link reports problems
  }).catch(fail);
})();

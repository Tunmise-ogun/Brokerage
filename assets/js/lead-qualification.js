(function () {
  var root = document.getElementById('sk-qual');
  if (!root || !window.SKQ) return;

  var cfg = window.SKQ;
  var version = parseInt(cfg.version, 10) || 1;
  var inputs = {};
  root.querySelectorAll('[data-sk-field]').forEach(function (el) { inputs[el.dataset.skField] = el; });

  var statusEl = root.querySelector('[data-sk-status]');
  var errBox   = root.querySelector('[data-sk-errors]');
  var noteBox  = root.querySelector('[data-sk-notice]');
  var timer = null, saving = false, pendingResave = false;

  function isMoney(f) { return f === 'budget_min' || f === 'budget_max'; }
  function norm(f, v) { v = (v == null ? '' : String(v)).trim(); return isMoney(f) ? v.replace(/[^\d]/g, '') : v; }
  function fmt(f, v) { return (isMoney(f) && v !== '') ? Number(v).toLocaleString() : v; }
  function label(f) { return (cfg.labels && cfg.labels[f]) || f; }
  function display(f, v) {
    if (v === '' || v == null) return '(empty)';
    if (isMoney(f)) return (cfg.currencySymbol || '₦') + fmt(f, v);
    var opts = cfg.options && cfg.options[f];
    return (opts && opts[v]) ? opts[v] : v;
  }
  function setInput(f, v) { if (inputs[f]) inputs[f].value = fmt(f, v); }

  var loaded = {};
  Object.keys(inputs).forEach(function (f) { loaded[f] = norm(f, inputs[f].value); });

  function setStatus(text, cls) { statusEl.textContent = text; statusEl.className = 'sk-save ' + (cls || ''); }
  function clearErrors() { errBox.innerHTML = ''; Object.keys(inputs).forEach(function (f) { inputs[f].classList.remove('sk-field-error'); }); }
  function showErrors(errors) {
    clearErrors();
    var ul = document.createElement('ul'); ul.className = 'sk-errlist';
    Object.keys(errors).forEach(function (f) {
      var li = document.createElement('li');
      li.textContent = (inputs[f] ? label(f) + ': ' : '') + errors[f];
      ul.appendChild(li);
      if (inputs[f]) inputs[f].classList.add('sk-field-error');
    });
    errBox.appendChild(ul);
  }
  function notice(text) {
    noteBox.textContent = text; noteBox.style.display = '';
    clearTimeout(noteBox._t); noteBox._t = setTimeout(function () { noteBox.style.display = 'none'; }, 6000);
  }

  function changed() {
    var d = {};
    Object.keys(inputs).forEach(function (f) { var v = norm(f, inputs[f].value); if (v !== loaded[f]) d[f] = v; });
    return d;
  }
  function isDirty() { return Object.keys(changed()).length > 0; }

  // While an agent is still typing a budget, a half-typed maximum is often below
  // the minimum. Don't autosave (and flash an error) until the pair is valid or
  // the field loses focus; blur still saves and reports a real mistake.
  function budgetPairPending() {
    var a = document.activeElement;
    if (!a || !isMoney(a.dataset && a.dataset.skField)) return false;
    var lo = norm('budget_min', inputs.budget_min && inputs.budget_min.value);
    var hi = norm('budget_max', inputs.budget_max && inputs.budget_max.value);
    return lo !== '' && hi !== '' && Number(hi) < Number(lo);
  }
  function schedule() {
    clearTimeout(timer); setStatus('Unsaved changes', 'sk-save--dirty');
    timer = setTimeout(function () { if (budgetPairPending()) return; save(); }, 1200);
  }

  Object.keys(inputs).forEach(function (f) {
    var el = inputs[f];
    el.addEventListener('input', schedule);
    el.addEventListener('change', schedule);
    el.addEventListener('blur', function () { clearTimeout(timer); if (isMoney(f)) el.value = fmt(f, norm(f, el.value)); save(); });
  });

  window.addEventListener('beforeunload', function (e) {
    if (isDirty() || saving) { e.preventDefault(); e.returnValue = ''; }
  });

  function request(payload) {
    return fetch(cfg.rest, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce, 'X-HTTP-Method-Override': 'PATCH' },
      credentials: 'same-origin',
      body: JSON.stringify(payload)
    }).then(function (r) {
      return r.text().then(function (t) { var j = null; try { j = JSON.parse(t); } catch (e) {} return { status: r.status, ok: r.ok, j: j }; });
    });
  }

  function save(fields, resolution) {
    if (saving) { pendingResave = true; return; }
    var d = fields || changed();
    if (!Object.keys(d).length) { if (statusEl.textContent !== 'Saved') setStatus('Saved', 'sk-save--ok'); return; }

    saving = true; setStatus('Saving…', 'sk-save--saving'); clearErrors();
    var payload = Object.assign({}, d, { _version: version, _base: Object.assign({}, loaded) });
    if (resolution) payload._resolution = resolution;

    request(payload).then(function (res) {
      saving = false;
      if (res.ok && res.j) {
        version = res.j.version;
        Object.keys(d).forEach(function (f) { loaded[f] = d[f]; });
        applyServer(res.j.values, false);
        setStatus('Saved', 'sk-save--ok');
        if (pendingResave) { pendingResave = false; save(); }
        return;
      }
      if (res.status === 409 && res.j && res.j.data) { handleConflict(res.j.data, d); return; }
      if (res.status === 400 && res.j && res.j.data && res.j.data.errors) { showErrors(res.j.data.errors); setStatus('Save failed — fix errors', 'sk-save--err'); return; }
      setStatus('Save failed — retry', 'sk-save--err');
      showErrors({ _: (res.j && res.j.message) || ('Error ' + res.status) });
    }).catch(function () { saving = false; setStatus('Offline — changes not saved', 'sk-save--err'); });
  }

  // Update loaded values from server; only touch inputs that the user is not currently editing.
  function applyServer(values, force) {
    if (!values) return;
    Object.keys(values).forEach(function (f) {
      if (!inputs[f]) return;
      var v = norm(f, values[f]);
      if (force || norm(f, inputs[f].value) === loaded[f]) setInput(f, v);
      loaded[f] = v;
    });
  }

  function handleConflict(data, mine) {
    var conflicts = data.conflicts || [], safe = data.safe || {}, others = data.others_changed || [];
    var serverVersion = data.current_version, serverValues = data.server_values || {};

    // No overlapping edits: refresh what the other user changed, retry ours against the new version.
    if (!conflicts.length) {
      version = serverVersion;
      others.forEach(function (f) { if (inputs[f] && norm(f, inputs[f].value) === loaded[f]) setInput(f, norm(f, serverValues[f])); loaded[f] = norm(f, serverValues[f]); });
      if (others.length) notice('Refreshed from another user: ' + others.map(label).join(', '));
      save(mine);
      return;
    }

    setStatus('Conflict — action required', 'sk-save--err');
    openModal(conflicts, serverVersion, serverValues, mine, safe, others);
  }

  function openModal(conflicts, serverVersion, serverValues, mine, safe, others) {
    var old = document.getElementById('sk-conflict'); if (old) old.remove();

    var overlay = document.createElement('div'); overlay.id = 'sk-conflict'; overlay.className = 'sk-modal-overlay';
    var box = document.createElement('div'); box.className = 'sk-modal';
    overlay.appendChild(box);

    var h = document.createElement('h2'); h.textContent = 'This lead has changed'; box.appendChild(h);
    var p = document.createElement('p'); p.textContent = 'Another user updated this record while you were editing. Review the differences before deciding what to keep. Nothing is overwritten until you choose.'; box.appendChild(p);

    var table = document.createElement('table'); table.className = 'sk-diff';
    table.innerHTML = '<thead><tr><th>Field</th><th>Your version</th><th>Server version</th><th class="sk-merge-col" style="display:none">Keep</th></tr></thead>';
    var tb = document.createElement('tbody');
    conflicts.forEach(function (c) {
      var tr = document.createElement('tr');
      var tdF = document.createElement('td'); tdF.textContent = label(c.field);
      var tdY = document.createElement('td'); tdY.textContent = display(c.field, c.yours); tdY.className = 'sk-yours';
      var tdS = document.createElement('td'); tdS.textContent = display(c.field, c.server); tdS.className = 'sk-server';
      var tdM = document.createElement('td'); tdM.className = 'sk-merge-col'; tdM.style.display = 'none';
      tdM.innerHTML = '<label><input type="radio" name="skm_' + c.field + '" value="mine" checked> Mine</label> &nbsp; <label><input type="radio" name="skm_' + c.field + '" value="server"> Server</label>';
      tr.append(tdF, tdY, tdS, tdM); tb.appendChild(tr);
    });
    table.appendChild(tb); box.appendChild(table);

    var actions = document.createElement('div'); actions.className = 'sk-modal-actions';
    var bServer = btn('Use server version', 'button');
    var bMine   = btn('Keep my version', 'button');
    var bReview = btn('Review and merge', 'button button-primary');
    var bApply  = btn('Save merged result', 'button button-primary'); bApply.style.display = 'none';
    actions.append(bServer, bMine, bReview, bApply); box.appendChild(actions);
    document.body.appendChild(overlay);

    function refreshOthers() {
      others.forEach(function (f) { if (inputs[f] && norm(f, inputs[f].value) === loaded[f]) setInput(f, norm(f, serverValues[f])); loaded[f] = norm(f, serverValues[f]); });
    }
    function close() { overlay.remove(); }

    bServer.onclick = function () {
      version = serverVersion;
      conflicts.forEach(function (c) { setInput(c.field, norm(c.field, c.server)); loaded[c.field] = norm(c.field, c.server); });
      refreshOthers(); close();
      if (Object.keys(safe).length) save(safe, 'server'); else setStatus('Saved', 'sk-save--ok');
    };
    bMine.onclick = function () {
      version = serverVersion; refreshOthers(); close();
      save(mine, 'mine'); // if someone saved again meanwhile, the server returns 409 and this repeats.
    };
    bReview.onclick = function () {
      box.querySelectorAll('.sk-merge-col').forEach(function (el) { el.style.display = ''; });
      bReview.style.display = 'none'; bApply.style.display = '';
    };
    bApply.onclick = function () {
      var resolved = Object.assign({}, safe);
      conflicts.forEach(function (c) {
        var pick = box.querySelector('input[name="skm_' + c.field + '"]:checked').value;
        if (pick === 'mine') { resolved[c.field] = c.yours; }
        else { setInput(c.field, norm(c.field, c.server)); loaded[c.field] = norm(c.field, c.server); }
      });
      version = serverVersion; refreshOthers(); close();
      if (Object.keys(resolved).length) save(resolved, 'merge'); else setStatus('Saved', 'sk-save--ok');
    };
  }

  function btn(text, cls) { var b = document.createElement('button'); b.type = 'button'; b.className = cls; b.textContent = text; return b; }
})();

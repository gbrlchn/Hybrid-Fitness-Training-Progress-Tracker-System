/* Vanilla JS: dynamic logger (type switch, add/remove exercises, pace/speed), profile hints, confirms. */
document.addEventListener('DOMContentLoaded', () => {

  // ---------------- Workout logger ----------------
  const form = document.getElementById('log-form');
  if (form) {
    const groups  = form.querySelectorAll('.group');
    const rowsBox = document.getElementById('ex-rows');
    const tpl     = document.getElementById('ex-template');
    const addBtn  = document.getElementById('add-ex');
    const typeNow = () => form.querySelector('input[name="workout_type"]:checked')?.value;

    // Show only the fields for the chosen type. Disabled inputs are not submitted.
    const applyType = () => {
      const type = typeNow();
      groups.forEach(g => {
        const show = g.dataset.types.split(' ').includes(type);
        g.hidden = !show;
        g.querySelectorAll('input, select').forEach(i => { i.disabled = !show; });
      });
      // Weight field only for weightlifting (overrides the group-level enable above).
      form.querySelectorAll('.weight-field').forEach(w => {
        const on = type === 'weightlifting';
        w.hidden = !on;
        w.querySelector('input').disabled = !on;
      });
      updateRemoveButtons();
    };

    // Hide "Remove" when only one exercise row is left.
    const updateRemoveButtons = () => {
      const rows = rowsBox.querySelectorAll('.ex-row');
      rows.forEach(r => r.querySelector('.remove-row').hidden = rows.length < 2);
    };

    addBtn?.addEventListener('click', () => {
      rowsBox.appendChild(tpl.content.cloneNode(true));
      applyType();
      rowsBox.lastElementChild.querySelector('input')?.focus();
    });
    rowsBox.addEventListener('click', e => {
      if (e.target.classList.contains('remove-row')) {
        e.target.closest('.ex-row').remove();
        updateRemoveButtons();
      }
    });

    form.querySelectorAll('input[name="workout_type"]').forEach(r => r.addEventListener('change', applyType));
    applyType();

    // Live pace (running/walking) or speed (other activities) preview for cardio
    const paceOut = document.getElementById('pace-out'), rateLabel = document.getElementById('rate-label');
    const val = n => parseFloat(form.elements[n]?.value) || 0;
    const updatePace = () => {
      const km = val('distance_km'), secs = val('dur_h') * 3600 + val('dur_m') * 60 + val('dur_s');
      const act = form.elements['activity']?.value;
      const paced = act === 'Running' || act === 'Walking';
      rateLabel.textContent = paced ? 'Pace' : 'Avg speed';
      if (!km || !secs) { paceOut.textContent = km ? '—' : 'add a distance to see it'; return; }
      if (paced) {
        const p = Math.round(secs / km);
        paceOut.textContent = `${Math.floor(p / 60)}:${String(p % 60).padStart(2, '0')} /km`;
      } else {
        paceOut.textContent = `${(km / (secs / 3600)).toFixed(1)} km/h`;
      }
    };
    ['distance_km', 'dur_h', 'dur_m', 'dur_s', 'activity'].forEach(n =>
      ['input', 'change'].forEach(ev => form.elements[n]?.addEventListener(ev, updatePace)));
    updatePace();
  }

  // ---------------- Profile: suggest weekly cardio minutes from goal ----------------
  const goalInput = document.getElementById('cardio-goal');
  if (goalInput) {
    const setHint = () => {
      const g = document.querySelector('#profile-form input[name="goal_type"]:checked');
      if (g) goalInput.placeholder = `Auto: ${g.dataset.min} min`;
    };
    document.querySelectorAll('#profile-form input[name="goal_type"]').forEach(r => r.addEventListener('change', setHint));
    setHint();
  }

  // ---------------- Progress dialogs ----------------
  document.querySelectorAll('[data-dialog]').forEach(b =>
    b.addEventListener('click', () => document.getElementById(b.dataset.dialog)?.showModal()));
  document.querySelectorAll('dialog.pdialog').forEach(d =>
    d.addEventListener('click', e => { if (e.target === d) d.close(); }));   // click backdrop to close

  document.querySelectorAll('dialog[data-open]').forEach(d => d.showModal());   // re-open after a failed save

  // ---------------- Profile picture: saved the moment you pick it ----------------
  const fileIn = document.getElementById('avatar-input');
  if (fileIn) {
    document.querySelector('.profile-photo')?.addEventListener('keydown', e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); fileIn.click(); } });
    const img = document.getElementById('avatar-img'), ph = document.getElementById('avatar-ph');
    const rmBtn = document.getElementById('avatar-remove'), rmWrap = document.getElementById('avatar-remove-wrap');
    const csrf = document.querySelector('#profile-form input[name="csrf"]')?.value || '';
    const letter = ph.textContent.trim();

    const show = (src) => { if (src) { img.src = src; img.hidden = false; ph.hidden = true; } else { img.removeAttribute('src'); img.hidden = true; ph.hidden = false; } };
    // keep the small avatar in the top bar in sync
    const syncHeader = (v) => {
      const me = document.querySelector('.site-header a.me'); if (!me) return;
      me.querySelector('.avatar')?.remove();
      const el = v ? Object.assign(document.createElement('img'), { src: 'avatar.php?v=' + v, alt: '' })
                   : Object.assign(document.createElement('span'), { textContent: letter });
      el.className = 'avatar avatar-sm' + (v ? '' : ' avatar-ph'); me.prepend(el);
    };
    const send = async (fd) => {
      fd.append('form', 'avatar'); fd.append('csrf', csrf);
      const res = await fetch('profile.php', { method: 'POST', body: fd, headers: { Accept: 'application/json' } });
      let data = {}; try { data = await res.json(); } catch (_) {}
      if (!res.ok || !data.ok) throw new Error(data.error || 'Could not save the picture. Please try again.');
      return data;
    };

    fileIn.addEventListener('change', async () => {
      const f = fileIn.files[0];
      if (!f) return;
      if (f.size > 2 * 1024 * 1024) { alert('Picture is too large (max 2 MB).'); fileIn.value = ''; return; }
      const before = img.getAttribute('src'), wasHidden = img.hidden;
      show(URL.createObjectURL(f));                                    // instant preview
      img.style.opacity = .6;
      try {
        const fd = new FormData(); fd.append('avatar', f);
        const data = await send(fd);
        show('avatar.php?v=' + data.v); syncHeader(data.v);
        if (rmWrap) rmWrap.hidden = false;
      } catch (err) {                                                  // roll back the preview
        alert(err.message); wasHidden ? show(null) : show(before);
      } finally { img.style.opacity = ''; fileIn.value = ''; }          // never re-send it with the goals form
    });

    rmBtn?.addEventListener('click', async () => {
      if (!confirm('Remove your profile photo?')) return;
      try {
        const fd = new FormData(); fd.append('action', 'remove');
        await send(fd);
        show(null); syncHeader(0); rmWrap.hidden = true;
      } catch (err) { alert(err.message); }
    });
  }

  // ---------------- Profile numbers: clear messages, no accidental scroll-wheel changes ----------------
  document.querySelectorAll('#profile-form input[type="number"][data-what]').forEach(inp => {
    const say = () => {
      inp.setCustomValidity('');
      if (inp.validity.rangeUnderflow || inp.validity.rangeOverflow)
        inp.setCustomValidity('Enter your ' + inp.dataset.what + ' in ' + (inp.dataset.unit === 'cm' ? 'centimetres' : 'kilograms') +
                              ', between ' + inp.min + ' and ' + inp.max + ' ' + inp.dataset.unit + '.');
    };
    inp.addEventListener('input', say); inp.addEventListener('invalid', say);
    inp.addEventListener('wheel', () => inp.blur(), { passive: true });
  });

  // ---------------- History: select rows + bulk delete ----------------
  const bulk = document.getElementById('bulk-form');
  if (bulk) {
    const checks = () => [...document.querySelectorAll('.row-check')];
    const all = document.getElementById('select-all');
    const count = () => checks().filter(c => c.checked).length;
    const update = () => {
      const n = count();
      document.getElementById('bulk-btn').disabled = n === 0;
      document.getElementById('bulk-count').textContent = `${n} selected`;
      if (all) { all.checked = n > 0 && n === checks().length; all.indeterminate = n > 0 && n < checks().length; }
    };
    checks().forEach(c => c.addEventListener('change', update));
    all?.addEventListener('change', () => { checks().forEach(c => { c.checked = all.checked; }); update(); });
    bulk.addEventListener('submit', e => {
      const n = count();
      if (!n || !confirm(`Delete ${n} selected record${n === 1 ? '' : 's'}? This cannot be undone.`)) e.preventDefault();
    });
    update();
  }

  // ---------------- Confirm destructive actions ----------------
  document.querySelectorAll('form[data-confirm]').forEach(f =>
    f.addEventListener('submit', e => { if (!confirm(f.dataset.confirm)) e.preventDefault(); }));
});

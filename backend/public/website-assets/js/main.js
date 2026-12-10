/* Nazhoen Pelri School demo — progressive enhancement modules.
   Everything below is optional: the site is fully usable without JS. */

// --- mobile nav ---
(() => {
  const toggle = document.querySelector('.nav-toggle');
  const nav = document.querySelector('.nav');
  if (!toggle || !nav) return;
  toggle.addEventListener('click', () => {
    const open = nav.classList.toggle('open');
    toggle.setAttribute('aria-expanded', String(open));
  });
  document.addEventListener('keydown', e => {
    if (e.key === 'Escape' && nav.classList.contains('open')) {
      nav.classList.remove('open');
      toggle.setAttribute('aria-expanded', 'false');
      toggle.focus();
    }
  });
})();

// --- photo blocks: hide placeholder label once the real image loads ---
(() => {
  document.querySelectorAll('.photo[style*="background-image"]').forEach(el => {
    const m = el.style.backgroundImage.match(/url\(["']?([^"')]+)["']?\)/);
    if (!m) return;
    const img = new Image();
    /* 1×1 stand-ins fall back to the striped placeholder; only real photos display */
    img.onload = () => {
      if (img.naturalWidth > 4) el.classList.add('has-img');
      else el.style.backgroundImage = '';
    };
    img.onerror = () => { el.style.backgroundImage = ''; }; /* missing file → striped placeholder */
    img.src = m[1];
  });
})();

// --- testimonial carousel (quotes stack without JS) ---
(() => {
  const root = document.querySelector('[data-carousel]');
  if (!root) return;
  const quotes = [...root.querySelectorAll('.quote')];
  const dotsBox = root.querySelector('.dots');
  if (quotes.length < 2 || !dotsBox) return;
  let i = 0, timer;
  const dots = quotes.map((_, n) => {
    const d = document.createElement('button');
    d.type = 'button';
    d.className = 'dot';
    d.setAttribute('aria-label', `Quote ${n + 1}`);
    d.setAttribute('aria-pressed', 'false');
    d.addEventListener('click', () => { show(n); restart(); });
    dotsBox.appendChild(d);
    return d;
  });
  function show(n) {
    i = n;
    quotes.forEach((q, k) => {
      q.classList.toggle('current', k === n);
      q.setAttribute('aria-hidden', String(k !== n));
    });
    dots.forEach((d, k) => {
      d.classList.toggle('current', k === n);
      d.setAttribute('aria-pressed', String(k === n));
    });
  }
  function restart() { clearInterval(timer); timer = setInterval(() => show((i + 1) % quotes.length), 7000); }
  show(0); restart();
})();

// --- scroll reveal ---
(() => {
  const els = document.querySelectorAll('.reveal');
  if (!els.length || !('IntersectionObserver' in window)) {
    els.forEach(el => el.classList.add('visible'));
    return;
  }
  const io = new IntersectionObserver(entries => {
    entries.forEach(e => { if (e.isIntersecting) { e.target.classList.add('visible'); io.unobserve(e.target); } });
  }, { threshold: .15 });
  els.forEach(el => io.observe(el));
})();

// --- demo forms: validate required fields, show success, no network ---
(() => {
  document.querySelectorAll('[data-demo-form]').forEach(form => {
    form.querySelectorAll('[required]').forEach(f => {
      f.addEventListener('input', () => {
        if (f.value.trim()) { f.classList.remove('invalid'); f.setAttribute('aria-invalid', 'false'); }
      });
    });
    form.addEventListener('submit', e => {
      e.preventDefault();
      let ok = true;
      form.querySelectorAll('[required]').forEach(f => {
        const bad = !f.value.trim();
        f.classList.toggle('invalid', bad);
        f.setAttribute('aria-invalid', String(bad));
        if (bad) ok = false;
      });
      if (!ok) return;
      form.querySelector('.form-success').hidden = false;
      form.querySelector('[type="submit"]').disabled = true;
    });
  });
})();

// --- news category filter (JS off: all posts simply show) ---
(() => {
  const tabs = document.querySelectorAll('.filter-tabs .tab');
  const rows = document.querySelectorAll('#news-list .news-row');
  if (!tabs.length || !rows.length) return;
  tabs.forEach(tab => tab.addEventListener('click', () => {
    tabs.forEach(t => {
      t.classList.toggle('current', t === tab);
      t.setAttribute('aria-pressed', String(t === tab));
    });
    const f = tab.dataset.filter;
    rows.forEach(r => { r.hidden = f !== 'all' && r.dataset.cat !== f; });
  }));
})();

// --- gallery lightbox (JS off: links open the image file directly) ---
(() => {
  const box = document.getElementById('lightbox');
  if (!box) return;
  const img = box.querySelector('img');
  document.querySelectorAll('.album-item').forEach(a => {
    a.addEventListener('click', e => {
      e.preventDefault();
      img.src = a.getAttribute('href');
      img.alt = a.getAttribute('aria-label') || 'Gallery photo, full size';
      box.showModal();
    });
  });
  box.querySelector('.lightbox-close').addEventListener('click', () => box.close());
  box.addEventListener('click', e => {
    /* clicks on the img land on IMG, not DIALOG — detect the backdrop by coordinates */
    const r = box.getBoundingClientRect();
    if (e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom) box.close();
  });
})();

// --- events calendar (JS off: the event list alone is shown) ---
(() => {
  const cal = document.querySelector('[data-calendar]');
  const list = document.getElementById('event-list');
  if (!cal || !list) return;
  /* upcoming list rows + past-event cards: both appear on the calendar */
  const rows = [...document.querySelectorAll('#event-list .event-row[data-date], .past-event[data-date]')];
  const parse = s => { const [y, m, d] = s.split('-').map(Number); return new Date(y, m - 1, d); };
  const key = d => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
  const today = new Date(); today.setHours(0, 0, 0, 0);
  const byDay = {};
  rows.forEach(r => {
    (byDay[r.dataset.date] ||= []).push(r);
    if (parse(r.dataset.date) < today) r.classList.add('is-past');
  });
  const upcoming = rows.map(r => parse(r.dataset.date)).filter(d => d >= today).sort((a, b) => a - b)[0];
  const start = upcoming || today;
  let y = start.getFullYear(), m = start.getMonth();
  const grid = cal.querySelector('.cal-grid');
  const title = cal.querySelector('.cal-title');
  const monthFmt = new Intl.DateTimeFormat('en-GB', { month: 'long', year: 'numeric' });
  const dayFmt = new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'long' });

  function select(k, btn) {
    grid.querySelectorAll('.is-selected').forEach(b => b.classList.remove('is-selected'));
    rows.forEach(r => r.classList.toggle('is-highlight', r.dataset.date === k));
    if (btn) btn.classList.add('is-selected');
    const first = byDay[k] && byDay[k][0];
    /* past cards sit below the fold at every width; upcoming rows only on the stacked layout */
    const offscreen = first && (first.classList.contains('past-event') || window.matchMedia('(max-width: 899px)').matches);
    if (offscreen) first.scrollIntoView({ behavior: 'smooth', block: 'center' });
  }

  function render() {
    title.textContent = monthFmt.format(new Date(y, m, 1));
    grid.innerHTML = '';
    ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'].forEach(d => {
      const h = document.createElement('div');
      h.className = 'cal-dow'; h.textContent = d; h.setAttribute('aria-hidden', 'true');
      grid.appendChild(h);
    });
    const lead = (new Date(y, m, 1).getDay() + 6) % 7; // Monday-first
    for (let i = 0; i < lead; i++) {
      const e = document.createElement('span'); e.className = 'cal-day is-empty'; grid.appendChild(e);
    }
    const days = new Date(y, m + 1, 0).getDate();
    for (let d = 1; d <= days; d++) {
      const date = new Date(y, m, d), k = key(date), evs = byDay[k];
      const el = document.createElement(evs ? 'button' : 'span');
      el.className = 'cal-day';
      if (+date === +today) el.classList.add('is-today');
      el.innerHTML = `<span>${d}</span>`;
      if (evs) {
        el.type = 'button';
        el.classList.add('has-events');
        el.setAttribute('aria-label', `${dayFmt.format(date)}: ${evs.map(r => r.querySelector('strong, h3').textContent).join(', ')}`);
        const dots = document.createElement('span');
        dots.className = 'cal-dots';
        evs.forEach(r => { const i = document.createElement('i'); i.className = `dot-${r.dataset.type}`; dots.appendChild(i); });
        el.appendChild(dots);
        el.addEventListener('click', () => select(k, el));
      }
      grid.appendChild(el);
    }
  }

  cal.querySelector('[data-cal-prev]').addEventListener('click', () => { if (--m < 0) { m = 11; y--; } render(); });
  cal.querySelector('[data-cal-next]').addEventListener('click', () => { if (++m > 11) { m = 0; y++; } render(); });
  cal.hidden = false;
  render();
})();

// --- the layout's script guard (system change, plan N8 change 4): every block above ran ---
window.__siteReady = true;

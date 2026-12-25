(function () {
  var root = document.getElementById('dns-manager');
  if (!root) return;

  // Take the theme's main button colour, and find out whether the page is dark. A theme can
  // switch while the page is open, so look again when the page's own classes change.
  function rgb(c) {
    var m = /^rgba?\(([^)]+)\)/.exec(c || ''), g;
    if (m) m = m[1].split(/[ ,\/]+/).map(Number);
    else if (c) { // oklch(), lab(), color(): let the browser work it out
      g = document.createElement('canvas'); g.width = g.height = 1; g = g.getContext('2d');
      if (g) { g.fillStyle = 'transparent'; g.fillStyle = c; g.fillRect(0, 0, 1, 1); m = [].slice.call(g.getImageData(0, 0, 1, 1).data); m[3] /= 255; }
    }
    return m && (m.length < 4 || m[3] > 0.5) ? m : null;
  }
  function paint() {
    var probe = document.createElement('span'), c, ground = null, el = root;
    probe.className = 'btn btn-primary';
    probe.style.cssText = 'position:absolute;visibility:hidden;transition:none';
    root.appendChild(probe);
    c = getComputedStyle(probe);
    if (rgb(c.backgroundColor)) {
      root.style.setProperty('--d-accent', c.backgroundColor);
      root.style.setProperty('--d-on', c.color);
    }
    root.removeChild(probe);
    while (el && !ground) { ground = rgb(getComputedStyle(el).backgroundColor); el = el.parentElement; }
    ground = ground || [255, 255, 255];
    root.setAttribute('data-tone', (ground[0] * 299 + ground[1] * 587 + ground[2] * 114) / 1000 < 110 ? 'dark' : 'light');
  }
  paint();

  // On a phone the tabs slide sideways: show the current one.
  var tab = root.querySelector('.dnsm-tabs [aria-current]');
  if (tab) { var row = tab.closest('.dnsm-tabs'); row.scrollLeft = tab.offsetLeft - row.offsetLeft - 40; }
  if (window.MutationObserver) {
    var watch = new MutationObserver(paint);
    [document.documentElement, document.body].forEach(function (n) { watch.observe(n, { attributes: true, attributeFilter: ['class', 'style', 'data-theme', 'data-bs-theme'] }); });
  }

  // Read the result of the last action out first.
  var message = root.querySelector('[data-dnsm-message]');
  if (message) message.focus({ preventScroll: true });

  // A second click must not send the form again.
  root.addEventListener('submit', function (e) {
    if (e.target.getAttribute('data-sent')) { e.preventDefault(); return; }
    e.target.setAttribute('data-sent', '1');
  });
  window.addEventListener('pageshow', function () {
    root.querySelectorAll('form[data-sent]').forEach(function (f) { f.removeAttribute('data-sent'); });
  });

  // Email setup: a field that only one mail service needs is shown only for that one.
  root.querySelectorAll('[data-dnsm-mail]').forEach(function (field) {
    var services = field.closest('form').querySelectorAll('input[name=pdnsmail]');
    function show() {
      field.hidden = !Array.prototype.some.call(services, function (s) {
        return s.checked && s.value === field.getAttribute('data-dnsm-mail');
      });
    }
    services.forEach(function (s) { s.addEventListener('change', show); });
    show();
  });

  // The record form: what the chosen type needs, and an example of it.
  var form = root.querySelector('form[id^=pdns-record-]'), type = form && form.elements.type;
  if (!type) return;
  var example = form.querySelector('[id^=pdns-hint-]'), priority = form.querySelector('.pdns-priority');
  var value = form.querySelector('.pdns-value'), label = form.querySelector('.pdns-value-label'), sets = form.querySelectorAll('[data-dnsm-parts]');
  // SRV, CAA, TLSA and SSHFP have fields of their own instead of one value.
  function parts(name) {
    var any = false;
    sets.forEach(function (set) {
      var on = set.getAttribute('data-dnsm-parts') === name;
      set.hidden = set.disabled = !on;
      any = any || on;
    });
    if (value) value.hidden = value.querySelector('input,textarea').disabled = any;
  }
  if (!type.options) { parts(type.value); return; } // a type that cannot be changed here is not a list
  function show() {
    var chosen = type.options[type.selectedIndex];
    if (example) example.textContent = chosen.getAttribute('data-example');
    if (label) label.textContent = chosen.getAttribute('data-label');
    priority.hidden = !chosen.hasAttribute('data-priority');
    parts(chosen.value);
  }
  form.querySelector('[id^=pdns-prio-]').hidden = true; // it says what this script does
  type.addEventListener('change', show);
  show();
})();
